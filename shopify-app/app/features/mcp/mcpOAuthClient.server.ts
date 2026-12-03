import type { BackendClient } from "../../lib/backend/backendClient.server.ts";

const UUID_PATTERN =
  /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const COMPLETE_PATH = "/oauth/authorize/complete";
const LOCAL_HOSTS = new Set(["localhost", "127.0.0.1"]);

export class InvalidPendingAuthorizationIdError extends Error {
  public constructor() {
    super("Invalid authorization link.");
    this.name = "InvalidPendingAuthorizationIdError";
  }
}

export class InvalidCompletionUrlError extends Error {
  public constructor() {
    super("The analytics service returned an unexpected completion link.");
    this.name = "InvalidCompletionUrlError";
  }
}

export type PendingAuthorizationStatus = "pending" | "approved" | "denied" | "completed";

export interface PendingAuthorization {
  id: string;
  status: PendingAuthorizationStatus;
  client_name: string;
  redirect_host: string;
  scopes: string[];
  expires_at: string;
}

export interface PendingAuthorizationResponse {
  pending: PendingAuthorization;
  eligibility: {
    plan_allows_mcp: boolean;
    has_consent: boolean;
  };
}

export interface AuthorizationDecision {
  completeUrl: string;
}

export async function getPendingAuthorization(
  backend: BackendClient,
  shopDomain: string,
  pendingId: string,
): Promise<PendingAuthorizationResponse> {
  assertPendingId(pendingId);

  return backend.getInternal<PendingAuthorizationResponse>(
    `/internal/v1/mcp/oauth/pending/${pendingId}`,
    shopDomain,
  );
}

export async function approveAuthorization(
  backend: BackendClient,
  shopDomain: string,
  pendingId: string,
  staffRef: string,
): Promise<AuthorizationDecision> {
  return decide(backend, shopDomain, "approve", pendingId, staffRef);
}

export async function denyAuthorization(
  backend: BackendClient,
  shopDomain: string,
  pendingId: string,
  staffRef: string,
): Promise<AuthorizationDecision> {
  return decide(backend, shopDomain, "deny", pendingId, staffRef);
}

async function decide(
  backend: BackendClient,
  shopDomain: string,
  decision: "approve" | "deny",
  pendingId: string,
  staffRef: string,
): Promise<AuthorizationDecision> {
  assertPendingId(pendingId);

  const response = await backend.postInternal<{ complete_url?: unknown }>(
    `/internal/v1/mcp/oauth/${decision}`,
    shopDomain,
    { pending_id: pendingId, staff_ref: staffRef },
  );

  return { completeUrl: safeCompletionUrl(response.complete_url, pendingId) };
}

function assertPendingId(pendingId: string): void {
  if (!UUID_PATTERN.test(pendingId)) {
    throw new InvalidPendingAuthorizationIdError();
  }
}

/**
 * The merchant's whole browser window is sent to this URL, so only the backend's
 * completion endpoint for this exact request is accepted.
 */
function safeCompletionUrl(raw: unknown, pendingId: string): string {
  if (typeof raw !== "string") {
    throw new InvalidCompletionUrlError();
  }

  let url: URL;
  try {
    url = new URL(raw);
  } catch {
    throw new InvalidCompletionUrlError();
  }

  const secureScheme =
    url.protocol === "https:" || (url.protocol === "http:" && LOCAL_HOSTS.has(url.hostname));

  if (
    !secureScheme ||
    url.username !== "" ||
    url.password !== "" ||
    !url.pathname.endsWith(COMPLETE_PATH) ||
    url.searchParams.get("request") !== pendingId ||
    !url.searchParams.get("token")
  ) {
    throw new InvalidCompletionUrlError();
  }

  return raw;
}
