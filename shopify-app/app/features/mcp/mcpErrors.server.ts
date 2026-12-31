import type { BackendError } from "../../lib/backend/backendClient.server.ts";

const STAFF_REF_MAX_LENGTH = 64;

export const BACKEND_UNAVAILABLE = "The analytics service is unavailable. Try again shortly.";
export const REQUEST_REJECTED = "The request was rejected. Refresh the page and try again.";
export const UNKNOWN_STAFF = "Could not identify the signed-in staff member. Reload the app and try again.";

export function validStaffRef(staffSub: string | undefined): string | null {
  return staffSub && staffSub.length <= STAFF_REF_MAX_LENGTH ? staffSub : null;
}

/**
 * The backend's merchant-facing text from a JSON 4xx body; null for anything else
 * (proxy or HTML pages are never shown).
 */
export function backendErrorDescription(error: BackendError): string | null {
  try {
    const parsed = JSON.parse(error.message.replace(/^Backend S2S call failed \(\d+\): /, "")) as {
      error_description?: unknown;
      message?: unknown;
    };
    for (const candidate of [parsed.error_description, parsed.message]) {
      if (typeof candidate === "string" && candidate !== "") {
        return candidate;
      }
    }
  } catch {
    // Non-JSON body.
  }

  return null;
}
