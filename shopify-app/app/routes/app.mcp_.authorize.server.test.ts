import { afterEach, describe, it } from "node:test";
import assert from "node:assert/strict";
import { BackendClient } from "../lib/backend/backendClient.server.ts";
import { MCP_CONSENT_POLICY_VERSION } from "../features/mcp/mcpClient.server.ts";
import { handleConsentDecision, loadConsent } from "./app.mcp_.authorize.server.ts";

const secret = "test-secret-key-12345678901234567890";
const shop = "acme-test.myshopify.com";
const pendingId = "0b6f3c1e-2a4d-4c8e-9f10-1234567890ab";
const staffSub = "42";
const completeUrl = `https://analytics.example.com/oauth/authorize/complete?request=${pendingId}&token=${"t".repeat(64)}`;
const originalFetch = globalThis.fetch;

interface Captured {
  url: string;
  method: string;
  body: string;
}

type Reply = { status: number; body: unknown };

function stubFetch(reply: Reply | ((url: string) => Reply)): Captured[] {
  const calls: Captured[] = [];
  globalThis.fetch = (async (input: string | URL | Request, init?: RequestInit) => {
    const url = String(input);
    calls.push({ url, method: init?.method ?? "GET", body: typeof init?.body === "string" ? init.body : "" });
    const { status, body } = typeof reply === "function" ? reply(url) : reply;
    return new Response(typeof body === "string" ? body : JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json" },
    });
  }) as typeof globalThis.fetch;
  return calls;
}

function backend(): BackendClient {
  return new BackendClient({ baseUrl: "http://backend:8000", secret });
}

function params(query: Record<string, string>): URLSearchParams {
  return new URLSearchParams(query);
}

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) {
    data.set(key, value);
  }
  return data;
}

function pendingBody(status: string, eligibility = { plan_allows_mcp: true, has_consent: true }) {
  return {
    pending: {
      id: pendingId,
      status,
      client_name: "Connector",
      redirect_host: "connector.example",
      scopes: ["mcp:use"],
      expires_at: "2026-12-03T10:10:00+00:00",
    },
    eligibility,
  };
}

afterEach(() => {
  globalThis.fetch = originalFetch;
});

describe("loadConsent", () => {
  it("returns invalid without calling the backend when the request id is missing or malformed", async () => {
    const calls = stubFetch({ status: 200, body: {} });

    for (const query of [{}, { request: "" }, { request: "abc" }, { request: "../status" }] as Array<Record<string, string>>) {
      assert.deepEqual(await loadConsent(backend(), shop, params(query)), { state: "invalid" });
    }

    assert.equal(calls.length, 0);
  });

  it("returns ready with the request and eligibility for a pending request", async () => {
    stubFetch({ status: 200, body: pendingBody("pending", { plan_allows_mcp: true, has_consent: false }) });

    const data = await loadConsent(backend(), shop, params({ request: pendingId }));

    assert.equal(data.state, "ready");
    assert.ok(data.state === "ready");
    assert.equal(data.pending.redirect_host, "connector.example");
    assert.deepEqual(data.eligibility, { plan_allows_mcp: true, has_consent: false });
  });

  it("returns decided for approved, denied and completed requests", async () => {
    for (const status of ["approved", "denied", "completed"] as const) {
      stubFetch({ status: 200, body: pendingBody(status) });

      const data = await loadConsent(backend(), shop, params({ request: pendingId }));

      assert.equal(data.state, "decided");
      assert.ok(data.state === "decided");
      assert.equal(data.pending.status, status);
    }
  });

  it("maps 404 to not_found, 410 to expired and other failures to error", async () => {
    const cases: Array<[Reply, string]> = [
      [{ status: 404, body: { error: "not_found" } }, "not_found"],
      [{ status: 410, body: { error: "expired" } }, "expired"],
      [{ status: 500, body: "<html>boom</html>" }, "error"],
      [{ status: 401, body: { error: "invalid_signature" } }, "error"],
    ];

    for (const [reply, state] of cases) {
      stubFetch(reply);
      assert.equal((await loadConsent(backend(), shop, params({ request: pendingId }))).state, state);
    }
  });
});

describe("handleConsentDecision", () => {
  it("approves and returns the completion URL to open in the top window", async () => {
    const calls = stubFetch({ status: 200, body: { complete_url: completeUrl } });

    const result = await handleConsentDecision(backend(), shop, staffSub, form({ intent: "approve", request: pendingId }));

    assert.deepEqual(result, { redirectTo: completeUrl });
    assert.match(calls[0].url, /\/internal\/v1\/mcp\/oauth\/approve$/);
    assert.deepEqual(JSON.parse(calls[0].body), { pending_id: pendingId, staff_ref: staffSub });
  });

  it("denies and returns the completion URL so the client receives access_denied", async () => {
    const calls = stubFetch({ status: 200, body: { complete_url: completeUrl } });

    const result = await handleConsentDecision(backend(), shop, staffSub, form({ intent: "deny", request: pendingId }));

    assert.deepEqual(result, { redirectTo: completeUrl });
    assert.match(calls[0].url, /\/internal\/v1\/mcp\/oauth\/deny$/);
  });

  it("grants data-sharing authorization with the current policy version", async () => {
    const calls = stubFetch({ status: 201, body: { status: "granted", consent: {} } });

    const result = await handleConsentDecision(backend(), shop, staffSub, form({ intent: "grant_consent", request: pendingId }));

    assert.deepEqual(result, { consentGranted: true });
    assert.match(calls[0].url, /\/internal\/v1\/mcp\/consent$/);
    assert.deepEqual(JSON.parse(calls[0].body), { staff_ref: staffSub, policy_version: MCP_CONSENT_POLICY_VERSION });
  });

  it("refuses to act without an identifiable staff member", async () => {
    const calls = stubFetch({ status: 200, body: { complete_url: completeUrl } });

    for (const sub of [undefined, "", "x".repeat(65)]) {
      for (const intent of ["approve", "deny", "grant_consent"]) {
        const result = await handleConsentDecision(backend(), shop, sub, form({ intent, request: pendingId }));
        assert.ok("error" in result, `${intent} with ${String(sub)}`);
      }
    }

    assert.equal(calls.length, 0);
  });

  it("rejects unknown intents and malformed request ids without calling the backend", async () => {
    const calls = stubFetch({ status: 200, body: { complete_url: completeUrl } });

    assert.ok("error" in (await handleConsentDecision(backend(), shop, staffSub, form({ intent: "delete", request: pendingId }))));
    assert.ok("error" in (await handleConsentDecision(backend(), shop, staffSub, form({ intent: "approve", request: "abc" }))));
    assert.ok("error" in (await handleConsentDecision(backend(), shop, staffSub, form({ intent: "approve" }))));
    assert.equal(calls.length, 0);
  });

  it("explains backend refusals in merchant terms", async () => {
    const cases: Array<[Reply, RegExp]> = [
      [{ status: 404, body: { error: "not_found" } }, /not found/i],
      [{ status: 410, body: { error: "expired" } }, /expired/i],
      [{ status: 409, body: { error: "already_decided", error_description: "Authorization request has already been decided." } }, /already been decided/],
      [{ status: 403, body: { error: "consent_required", error_description: "Cannot approve connections without active merchant data-sharing authorization." } }, /data-sharing authorization/],
      [{ status: 409, body: "<html>proxy</html>" }, /rejected/i],
      [{ status: 503, body: { error_description: "internal detail" } }, /unavailable/i],
    ];

    for (const [reply, expected] of cases) {
      stubFetch(reply);
      const result = await handleConsentDecision(backend(), shop, staffSub, form({ intent: "approve", request: pendingId }));
      assert.ok("error" in result);
      assert.match(result.error, expected);
      assert.doesNotMatch(result.error, /internal detail|proxy|Backend S2S/);
    }
  });

  it("refuses to redirect to an unexpected completion URL", async () => {
    stubFetch({ status: 200, body: { complete_url: "https://evil.example/elsewhere" } });

    const result = await handleConsentDecision(backend(), shop, staffSub, form({ intent: "approve", request: pendingId }));

    assert.ok("error" in result);
    assert.match(result.error, /unexpected completion link/);
  });
});
