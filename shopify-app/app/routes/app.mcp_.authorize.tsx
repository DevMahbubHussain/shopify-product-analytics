import { useEffect } from "react";
import type { ActionFunctionArgs, HeadersFunction, LoaderFunctionArgs } from "react-router";
import { useActionData, useLoaderData, useNavigation, useRouteError, useSubmit } from "react-router";
import { boundary } from "@shopify/shopify-app-react-router/server";
import { authenticate } from "../shopify.server.ts";
import { backendClient } from "../lib/backend/backendClient.server.ts";
import type { PendingAuthorization } from "../features/mcp/mcpOAuthClient.server.ts";
import type { ConsentPageData } from "./app.mcp_.authorize.server.ts";
import { handleConsentDecision, loadConsent } from "./app.mcp_.authorize.server.ts";

const SCOPE_LABELS: Record<string, string> = {
  "mcp:use": "Read your store's product sales analytics (read-only)",
};

const SHARED_DATA = [
  "Product and variant sales: gross sales, discounts, refunds, net sales, units and orders",
  "Rankings, trends and period comparisons in your store currency",
  "Sync status and the date range of imported history",
];

const HELP_PATH = "/app/mcp/help";

const NOT_SHARED = "No customer details, no access tokens, and no ability to change products, orders or inventory.";

export const loader = async ({ request }: LoaderFunctionArgs) => {
  const { session } = await authenticate.admin(request);
  return loadConsent(backendClient(), session.shop, new URL(request.url).searchParams);
};

export const action = async ({ request }: ActionFunctionArgs) => {
  const { session, sessionToken } = await authenticate.admin(request);
  return handleConsentDecision(backendClient(), session.shop, sessionToken?.sub, await request.formData());
};

function formatTime(iso: string): string {
  return new Date(iso).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
}

export default function McpAuthorizePage() {
  const data = useLoaderData<typeof loader>();
  const actionData = useActionData<typeof action>();
  const navigation = useNavigation();
  const submit = useSubmit();
  const busy = navigation.state !== "idle";
  const redirectTo = actionData && "redirectTo" in actionData ? actionData.redirectTo : null;

  useEffect(() => {
    if (redirectTo) {
      open(redirectTo, "_top");
    }
  }, [redirectTo]);

  const runIntent = (intent: "approve" | "deny" | "grant_consent", pendingId: string) => {
    submit({ intent, request: pendingId }, { method: "post" });
  };

  return (
    <s-page heading="Connect an AI app">
      <s-link slot="breadcrumb-actions" href="/app/mcp">
        AI & MCP
      </s-link>

      {actionData && "error" in actionData && (
        <s-banner heading="The request could not be completed" tone="critical">
          {actionData.error} <s-link href={HELP_PATH}>Need help?</s-link>
        </s-banner>
      )}

      {redirectTo && (
        <s-banner heading="Returning to your AI app" tone="info">
          Your browser is leaving Shopify admin to finish the connection.
        </s-banner>
      )}

      <ConsentBody data={data} busy={busy || redirectTo !== null} onIntent={runIntent} />
    </s-page>
  );
}

function ConsentBody({
  data,
  busy,
  onIntent,
}: {
  data: ConsentPageData;
  busy: boolean;
  onIntent: (intent: "approve" | "deny" | "grant_consent", pendingId: string) => void;
}) {
  switch (data.state) {
    case "invalid":
      return (
        <StateMessage heading="Invalid authorization link" tone="critical">
          Start the connection again from your AI app.
        </StateMessage>
      );
    case "not_found":
      return (
        <StateMessage heading="Request not found" tone="critical">
          This authorization request was not found for this store. Make sure you are signed in to the store you
          entered, then start the connection again from your AI app.
        </StateMessage>
      );
    case "expired":
      return (
        <StateMessage heading="Request expired" tone="warning">
          Authorization requests are valid for 10 minutes. Start the connection again from your AI app.
        </StateMessage>
      );
    case "error":
      return (
        <StateMessage heading="Something went wrong" tone="critical">
          The analytics service is unavailable. Try again shortly.
        </StateMessage>
      );
    case "decided":
      return <DecidedRequest pending={data.pending} busy={busy} onIntent={onIntent} />;
    case "ready":
      return (
        <ReadyRequest pending={data.pending} eligibility={data.eligibility} busy={busy} onIntent={onIntent} />
      );
  }
}

function StateMessage({
  heading,
  tone,
  children,
}: {
  heading: string;
  tone: "critical" | "warning";
  children: React.ReactNode;
}) {
  return (
    <s-section>
      <s-stack gap="base">
        <s-banner heading={heading} tone={tone}>
          {children}
        </s-banner>
        <s-link href={HELP_PATH}>Need help connecting?</s-link>
      </s-stack>
    </s-section>
  );
}

function ClientSummary({ pending }: { pending: PendingAuthorization }) {
  return (
    <s-section heading={`${pending.client_name} wants to access your store's analytics`}>
      <s-stack gap="base">
        <s-banner heading={`You will be sent back to ${pending.redirect_host}`} tone="warning">
          Only continue if you started this connection yourself and recognize {pending.redirect_host}.
        </s-banner>

        <s-heading>Permissions requested</s-heading>
        <s-unordered-list>
          {pending.scopes.map((scope) => (
            <s-list-item key={scope}>{SCOPE_LABELS[scope] ?? scope}</s-list-item>
          ))}
        </s-unordered-list>

        <s-heading>Data the AI app can read</s-heading>
        <s-unordered-list>
          {SHARED_DATA.map((item) => (
            <s-list-item key={item}>{item}</s-list-item>
          ))}
        </s-unordered-list>
        <s-text color="subdued">{NOT_SHARED}</s-text>

        <s-text color="subdued">
          This request expires at {formatTime(pending.expires_at)}. You can disconnect it at any time from AI &
          MCP.
        </s-text>
      </s-stack>
    </s-section>
  );
}

function ReadyRequest({
  pending,
  eligibility,
  busy,
  onIntent,
}: {
  pending: PendingAuthorization;
  eligibility: { plan_allows_mcp: boolean; has_consent: boolean };
  busy: boolean;
  onIntent: (intent: "approve" | "deny" | "grant_consent", pendingId: string) => void;
}) {
  const canAllow = eligibility.plan_allows_mcp && eligibility.has_consent;

  return (
    <>
      <ClientSummary pending={pending} />

      {!eligibility.plan_allows_mcp && (
        <s-section>
          <s-banner heading="Your plan does not include AI connections" tone="warning">
            Upgrade to Pro to connect AI apps. You can still deny this request.
          </s-banner>
          <s-link href="/app/pricing">View plans</s-link>
        </s-section>
      )}

      {eligibility.plan_allows_mcp && !eligibility.has_consent && (
        <s-section heading="Data-sharing authorization required">
          <s-stack gap="base">
            <s-text>
              Before any AI app can read your analytics, authorize data sharing for this store. You can withdraw it at
              any time, which disconnects every AI app.
            </s-text>
            <s-button disabled={busy} onClick={() => onIntent("grant_consent", pending.id)}>
              Grant data-sharing authorization
            </s-button>
          </s-stack>
        </s-section>
      )}

      <s-section>
        <s-stack direction="inline" gap="base">
          <s-button
            variant="primary"
            disabled={!canAllow || busy}
            loading={busy}
            onClick={() => onIntent("approve", pending.id)}
          >
            Allow
          </s-button>
          <s-button disabled={busy} onClick={() => onIntent("deny", pending.id)}>
            Deny
          </s-button>
        </s-stack>
      </s-section>
    </>
  );
}

function DecidedRequest({
  pending,
  busy,
  onIntent,
}: {
  pending: PendingAuthorization;
  busy: boolean;
  onIntent: (intent: "approve" | "deny" | "grant_consent", pendingId: string) => void;
}) {
  if (pending.status === "completed") {
    return (
      <s-section>
        <s-banner heading="Connection already finished" tone="info">
          This request has been completed. Manage connected AI apps from AI & MCP.
        </s-banner>
      </s-section>
    );
  }

  const approved = pending.status === "approved";

  return (
    <s-section>
      <s-stack gap="base">
        <s-banner heading={approved ? "You allowed this connection" : "You denied this connection"} tone="info">
          Continue to return to {pending.redirect_host} and finish.
        </s-banner>
        <s-button
          variant="primary"
          disabled={busy}
          loading={busy}
          onClick={() => onIntent(approved ? "approve" : "deny", pending.id)}
        >
          Continue to {pending.client_name}
        </s-button>
      </s-stack>
    </s-section>
  );
}

export function ErrorBoundary() {
  return boundary.error(useRouteError());
}

export const headers: HeadersFunction = (headersArgs) => {
  return boundary.headers(headersArgs);
};
