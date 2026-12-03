import type { BackendClient } from "../lib/backend/backendClient.server.ts";
import { BackendError } from "../lib/backend/backendClient.server.ts";
import { grantMcpConsent, MCP_CONSENT_POLICY_VERSION } from "../features/mcp/mcpClient.server.ts";
import type {
  PendingAuthorization,
  PendingAuthorizationResponse,
} from "../features/mcp/mcpOAuthClient.server.ts";
import {
  approveAuthorization,
  denyAuthorization,
  getPendingAuthorization,
  InvalidCompletionUrlError,
  InvalidPendingAuthorizationIdError,
} from "../features/mcp/mcpOAuthClient.server.ts";
import {
  BACKEND_UNAVAILABLE,
  backendErrorDescription,
  REQUEST_REJECTED,
  UNKNOWN_STAFF,
  validStaffRef,
} from "../features/mcp/mcpErrors.server.ts";

const NOT_FOUND = "This authorization request was not found for this store.";
const EXPIRED = "This authorization request expired. Start the connection again from your AI client.";

export type ConsentPageData =
  | { state: "invalid" }
  | { state: "not_found" }
  | { state: "expired" }
  | { state: "error" }
  | { state: "decided"; pending: PendingAuthorization }
  | {
      state: "ready";
      pending: PendingAuthorization;
      eligibility: PendingAuthorizationResponse["eligibility"];
    };

export type ConsentActionResult =
  | { redirectTo: string }
  | { consentGranted: true }
  | { error: string };

export async function loadConsent(
  backend: BackendClient,
  shop: string,
  searchParams: URLSearchParams,
): Promise<ConsentPageData> {
  try {
    const { pending, eligibility } = await getPendingAuthorization(
      backend,
      shop,
      searchParams.get("request") ?? "",
    );

    return pending.status === "pending"
      ? { state: "ready", pending, eligibility }
      : { state: "decided", pending };
  } catch (error) {
    if (error instanceof InvalidPendingAuthorizationIdError) {
      return { state: "invalid" };
    }
    if (error instanceof BackendError && error.status === 404) {
      return { state: "not_found" };
    }
    if (error instanceof BackendError && error.status === 410) {
      return { state: "expired" };
    }

    console.error("Failed to load MCP authorization request:", error);
    return { state: "error" };
  }
}

export async function handleConsentDecision(
  backend: BackendClient,
  shop: string,
  staffSub: string | undefined,
  formData: FormData,
): Promise<ConsentActionResult> {
  const intent = formString(formData, "intent");
  const pendingId = formString(formData, "request");

  if (!["approve", "deny", "grant_consent"].includes(intent)) {
    return { error: "Unknown action." };
  }

  const staffRef = validStaffRef(staffSub);
  if (staffRef === null) {
    return { error: UNKNOWN_STAFF };
  }

  try {
    switch (intent) {
      case "approve":
        return { redirectTo: (await approveAuthorization(backend, shop, pendingId, staffRef)).completeUrl };
      case "deny":
        return { redirectTo: (await denyAuthorization(backend, shop, pendingId, staffRef)).completeUrl };
      default:
        await grantMcpConsent(backend, shop, { staff_ref: staffRef, policy_version: MCP_CONSENT_POLICY_VERSION });
        return { consentGranted: true };
    }
  } catch (error) {
    return { error: toMerchantError(error) };
  }
}

function formString(formData: FormData, key: string): string {
  const value = formData.get(key);
  return typeof value === "string" ? value.trim() : "";
}

function toMerchantError(error: unknown): string {
  if (error instanceof InvalidPendingAuthorizationIdError || error instanceof InvalidCompletionUrlError) {
    return error.message;
  }

  console.error("MCP authorization decision failed:", error);

  if (!(error instanceof BackendError) || error.status >= 500) {
    return BACKEND_UNAVAILABLE;
  }
  if (error.status === 404) {
    return NOT_FOUND;
  }
  if (error.status === 410) {
    return EXPIRED;
  }

  return backendErrorDescription(error) ?? REQUEST_REJECTED;
}
