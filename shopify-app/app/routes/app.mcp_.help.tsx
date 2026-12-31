import { useState } from "react";
import type { HeadersFunction, LoaderFunctionArgs } from "react-router";
import { useLoaderData, useRouteError } from "react-router";
import { boundary } from "@shopify/shopify-app-react-router/server";
import { authenticate } from "../shopify.server.ts";
import { resolveMcpPublicUrl } from "./app.mcp.server.ts";
import { AI_APP_OPTIONS, aiAppGuide } from "../features/mcp/aiAppSetup.ts";
import { AiAppSteps } from "../features/mcp/AiAppSteps.tsx";

const TROUBLESHOOTING: Array<{ problem: string; fix: string }> = [
  {
    problem: "“Request expired”",
    fix: "A connection request is valid for 10 minutes. Start again from your AI app.",
  },
  {
    problem: "“Request not found”",
    fix: "Your browser is signed in to a different store than the one you entered. Switch to the right store in Shopify admin, or check the Shopify address, then start again from your AI app.",
  },
  {
    problem: "“We could not recognize that store”",
    fix: "Enter only your store's Shopify address (the part before .myshopify.com), or paste a link from your Shopify admin.",
  },
  {
    problem: "\u201cThat looks like your store's display name\u201d",
    fix: "The name in your store settings, such as My Store, is not the address. Open Shopify admin and look at your browser's address bar: admin.shopify.com/store/my-store. Enter the part after /store/.",
  },
  {
    problem: "Claude or ChatGPT cannot reach the link",
    fix: "These apps connect from their own servers, so the connection link must be a public https address. Ask whoever runs this app for the public link.",
  },
  {
    problem: "The Allow button is greyed out",
    fix: "Connecting needs the Pro plan and data-sharing authorization. You can authorize data sharing on the same page, then click Allow.",
  },
  {
    problem: "Your AI app does not ask you to sign in",
    fix: "Some tools cannot sign in and need an access token instead. Use Advanced: developer setup on the AI & MCP page.",
  },
  {
    problem: "Answers are empty or out of date",
    fix: "Check the sync status on the dashboard. Reports cover the order history imported from your store.",
  },
];

export const loader = async ({ request }: LoaderFunctionArgs) => {
  await authenticate.admin(request);
  return { connectionLink: resolveMcpPublicUrl() };
};

export default function McpHelpPage() {
  const { connectionLink } = useLoaderData<typeof loader>();
  const [copiedKey, setCopiedKey] = useState<string | null>(null);

  const copy = async (value: string, key: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedKey(key);
      setTimeout(() => setCopiedKey(null), 2500);
    } catch {
      console.warn("Clipboard access failed");
    }
  };

  return (
    <s-page heading="How to connect an AI app">
      <s-link slot="breadcrumb-actions" href="/app/mcp">
        AI & MCP
      </s-link>

      <s-section heading="Before you start">
        <s-unordered-list>
          <s-list-item>Your store is on the Pro plan.</s-list-item>
          <s-list-item>You use an AI app that supports custom connectors.</s-list-item>
          <s-list-item>
            Data sharing is authorized on the AI & MCP page. You can also authorize it while connecting.
          </s-list-item>
        </s-unordered-list>
      </s-section>

      <s-section heading="Your connection link">
        <s-stack direction="inline" gap="small" alignItems="center">
          <s-box background="subdued" padding="small" borderRadius="base">
            <code style={{ wordBreak: "break-all" }}>{connectionLink}</code>
          </s-box>
          <s-button icon="clipboard" onClick={() => copy(connectionLink, "link")}>
            {copiedKey === "link" ? "Copied" : "Copy link"}
          </s-button>
        </s-stack>
      </s-section>

      {AI_APP_OPTIONS.map((option) => (
        <s-section key={option.id} heading={option.name}>
          <AiAppSteps
            guide={aiAppGuide(option.id, connectionLink)}
            connectionLink={connectionLink}
            copiedKey={copiedKey}
            onCopy={copy}
          />
        </s-section>
      ))}

      <s-section heading="If something goes wrong">
        <s-stack gap="base">
          {TROUBLESHOOTING.map((item) => (
            <s-stack key={item.problem} gap="small-200">
              <s-text type="strong">{item.problem}</s-text>
              <s-text color="subdued">{item.fix}</s-text>
            </s-stack>
          ))}
        </s-stack>
      </s-section>

      <s-section heading="What the AI app can and cannot do">
        <s-unordered-list>
          <s-list-item>It can read product and variant sales, trends, rankings and sync status.</s-list-item>
          <s-list-item>It cannot see customer details or change products, orders or inventory.</s-list-item>
          <s-list-item>
            To stop it, open AI & MCP and click Disconnect next to the app. Withdrawing data sharing
            disconnects every app at once.
          </s-list-item>
        </s-unordered-list>
      </s-section>
    </s-page>
  );
}

export function ErrorBoundary() {
  return boundary.error(useRouteError());
}

export const headers: HeadersFunction = (headersArgs) => {
  return boundary.headers(headersArgs);
};
