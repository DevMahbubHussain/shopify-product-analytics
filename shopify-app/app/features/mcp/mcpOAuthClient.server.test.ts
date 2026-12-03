import { afterEach, describe, it } from "node:test";
import assert from "node:assert/strict";
import { BackendClient, BackendError } from "../../lib/backend/backendClient.server.ts";
import {
  approveAuthorization,
  denyAuthorization,
  getPendingAuthorization,
  InvalidCompletionUrlError,
  InvalidPendingAuthorizationIdError,
} from "./mcpOAuthClient.server.ts";

const secret = "test-secret-key-12345678901234567890";
const shop = "acme-test.myshopify.com";
const pendingId = "0b6f3c1e-2a4d-4c8e-9f10-1234567890ab";
const staffRef = "42";
const originalFetch = globalThis.fetch;

interface Captured {
  url: string;
  method: string;
  body: string;
}

function stubFetch(status: number, body: unknown): Captured[] {
  const calls: Captured[] = [];
  globalThis.fetch = (async (input: string | URL | Request, init?: RequestInit) => {
    calls.push({
      url: String(input),
      method: init?.method ?? "GET",
      body: typeof init?.body === "string" ? init.body : "",
    });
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

function completeUrl(base: string, request = pendingId, token = "t".repeat(64)): string {
  return `${base}/oauth/authorize/complete?${new URLSearchParams({ request, token }).toString()}`;
}

afterEach(() => {
  globalThis.fetch = originalFetch;
});

describe("getPendingAuthorization", () => {
  it("fetches the pending request and eligibility for the signed shop", async () => {
    const calls = stubFetch(200, {
      pending: {
        id: pendingId,
        status: "pending",
        client_name: "Connector",
        redirect_host: "connector.example",
        scopes: ["mcp:use"],
        expires_at: "2026-12-03T10:10:00+00:00",
      },
      eligibility: { plan_allows_mcp: true, has_consent: false },
    });

    const result = await getPendingAuthorization(backend(), shop, pendingId);

    assert.equal(calls.length, 1);
    assert.equal(calls[0].method, "GET");
    assert.match(calls[0].url, new RegExp(`/internal/v1/mcp/oauth/pending/${pendingId}$`));
    assert.equal(result.pending.redirect_host, "connector.example");
    assert.deepEqual(result.pending.scopes, ["mcp:use"]);
    assert.deepEqual(result.eligibility, { plan_allows_mcp: true, has_consent: false });
  });

  it("passes backend errors through with their status", async () => {
    stubFetch(410, { error: "expired", error_description: "This authorization request has expired." });

    await assert.rejects(getPendingAuthorization(backend(), shop, pendingId), (error: unknown) => {
      assert.ok(error instanceof BackendError);
      assert.equal(error.status, 410);
      return true;
    });
  });
});

describe("approveAuthorization and denyAuthorization", () => {
  for (const [name, decide, path] of [
    ["approve", approveAuthorization, "/internal/v1/mcp/oauth/approve"],
    ["deny", denyAuthorization, "/internal/v1/mcp/oauth/deny"],
  ] as const) {
    it(`${name} posts the pending id and staff ref and returns the completion URL`, async () => {
      const url = completeUrl("https://analytics.example.com");
      const calls = stubFetch(200, { complete_url: url });

      const result = await decide(backend(), shop, pendingId, staffRef);

      assert.equal(calls.length, 1);
      assert.equal(calls[0].method, "POST");
      assert.match(calls[0].url, new RegExp(`${path}$`));
      assert.deepEqual(JSON.parse(calls[0].body), { pending_id: pendingId, staff_ref: staffRef });
      assert.equal(result.completeUrl, url);
    });
  }

  it("accepts an http completion URL only on localhost", async () => {
    for (const base of ["http://localhost:8000", "http://127.0.0.1:8000"]) {
      const url = completeUrl(base);
      stubFetch(200, { complete_url: url });

      assert.equal((await approveAuthorization(backend(), shop, pendingId, staffRef)).completeUrl, url);
    }
  });

  it("refuses completion URLs it should never send the merchant's browser to", async () => {
    const unsafe: Record<string, unknown> = {
      "plain http": completeUrl("http://analytics.example.com"),
      "script scheme": "javascript:alert(1)//oauth/authorize/complete",
      "other path": "https://analytics.example.com/oauth/authorize?request=x",
      "other request id": completeUrl("https://analytics.example.com", "7d9c0a1e-2a4d-4c8e-9f10-1234567890ab"),
      "missing token": `https://analytics.example.com/oauth/authorize/complete?request=${pendingId}`,
      credentials: completeUrl("https://user:pass@analytics.example.com"),
      "not a URL": "not a url",
      "not a string": 42,
    };

    for (const [label, value] of Object.entries(unsafe)) {
      stubFetch(200, { complete_url: value });

      await assert.rejects(
        approveAuthorization(backend(), shop, pendingId, staffRef),
        InvalidCompletionUrlError,
        label,
      );
    }
  });

  it("passes conflicts through with their status", async () => {
    stubFetch(409, { error: "already_decided", error_description: "This request was already denied." });

    await assert.rejects(approveAuthorization(backend(), shop, pendingId, staffRef), (error: unknown) => {
      assert.ok(error instanceof BackendError);
      assert.equal(error.status, 409);
      return true;
    });
  });
});

describe("pending id guard", () => {
  it("rejects a malformed id before calling the backend", async () => {
    const calls = stubFetch(200, {});

    for (const id of ["", "abc", "../status", `${pendingId}/x`]) {
      await assert.rejects(getPendingAuthorization(backend(), shop, id), InvalidPendingAuthorizationIdError);
      await assert.rejects(approveAuthorization(backend(), shop, id, staffRef), InvalidPendingAuthorizationIdError);
      await assert.rejects(denyAuthorization(backend(), shop, id, staffRef), InvalidPendingAuthorizationIdError);
    }

    assert.equal(calls.length, 0);
  });
});
