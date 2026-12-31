export type AiAppId = "claude" | "chatgpt" | "codex" | "vscode" | "other";

/** cloud: the app's maker connects to the link from its own servers, so the link must be public https. */
export type AiAppReach = "cloud" | "device" | "either";

export interface SetupStep {
  text: string;
  copy?: { label: string; value: string };
}

export interface AiAppGuide {
  id: AiAppId;
  name: string;
  reach: AiAppReach;
  steps: SetupStep[];
  note?: string;
}

export const CONNECTOR_NAME = "Product Analytics";
export const SERVER_KEY = "product-analytics";

export const AI_APP_OPTIONS: ReadonlyArray<{ id: AiAppId; name: string }> = [
  { id: "claude", name: "Claude (desktop or web)" },
  { id: "chatgpt", name: "ChatGPT (web)" },
  { id: "codex", name: "Codex (app or command line)" },
  { id: "vscode", name: "VS Code" },
  { id: "other", name: "Another AI app" },
];

const SIGN_IN_STEP: SetupStep = {
  text: "When asked to sign in, enter your store's Shopify address (for example my-store). Shopify admin opens: check the details and click Allow.",
};

const LOCAL_HOSTS = new Set(["localhost", "127.0.0.1", "[::1]"]);

export function aiAppGuide(id: AiAppId, connectionLink: string): AiAppGuide {
  const name = AI_APP_OPTIONS.find((option) => option.id === id)?.name ?? id;
  return { id, name, ...GUIDES[id](connectionLink) };
}

export function isPublicLink(link: string): boolean {
  try {
    const url = new URL(link);
    return url.protocol === "https:" && !LOCAL_HOSTS.has(url.hostname);
  } catch {
    return false;
  }
}

export function needsPublicLink(guide: AiAppGuide, connectionLink: string): boolean {
  return guide.reach === "cloud" && !isPublicLink(connectionLink);
}

/** POSIX single-quote quoting: the value is never interpreted by the shell. */
export function shellQuote(value: string): string {
  return `'${value.replaceAll("'", `'\\''`)}'`;
}

function copyName(): SetupStep["copy"] {
  return { label: "Copy name", value: CONNECTOR_NAME };
}

function copyLink(link: string): SetupStep["copy"] {
  return { label: "Copy link", value: link };
}

const GUIDES: Record<AiAppId, (link: string) => Omit<AiAppGuide, "id" | "name">> = {
  claude: (link) => ({
    reach: "cloud",
    steps: [
      { text: "In Claude, open Customize, then Connectors." },
      { text: "Click + Add, then Add custom connector." },
      { text: `Enter the name ${CONNECTOR_NAME}.`, copy: copyName() },
      { text: "Paste your connection link as the URL, then click Continue.", copy: copyLink(link) },
      { text: "Keep the sign-in settings Claude detects, click Continue, then Add." },
      SIGN_IN_STEP,
    ],
    note: "On Team or Enterprise plans, an owner first adds the connector in Organization settings, then Connectors. Free plans allow one custom connector.",
  }),
  chatgpt: (link) => ({
    reach: "cloud",
    steps: [
      { text: "Open ChatGPT in your browser and go to Plugins (chatgpt.com/plugins)." },
      { text: "Select the + button, then Add custom MCP server." },
      { text: `Enter the name ${CONNECTOR_NAME}.`, copy: copyName() },
      { text: "Under Connection, paste your connection link as the Server URL.", copy: copyLink(link) },
      { text: "Choose OAuth as the authentication, select I understand and want to continue, then Create as a plugin, and install it." },
      SIGN_IN_STEP,
    ],
    note: `In a chat, type @ and choose ${CONNECTOR_NAME} to use it.`,
  }),
  codex: (link) => ({
    reach: "device",
    steps: [
      { text: "Open a terminal: Terminal on Mac, PowerShell on Windows." },
      {
        text: "Paste this command and press Enter. It adds your store to Codex.",
        copy: {
          label: "Copy command",
          value: `codex mcp add ${SERVER_KEY} --url ${shellQuote(link)} --oauth-resource ${shellQuote(link)}`,
        },
      },
      {
        text: "Paste this command and press Enter. Your browser opens to sign in.",
        copy: { label: "Copy command", value: `codex mcp login ${SERVER_KEY}` },
      },
      SIGN_IN_STEP,
      { text: "Restart the Codex app. The app, the command line and the editor extension share this setup." },
    ],
  }),
  vscode: (link) => ({
    reach: "device",
    steps: [
      { text: "Open a terminal: Terminal on Mac, PowerShell on Windows." },
      {
        text: "Paste this command and press Enter. It adds your store to VS Code.",
        copy: {
          label: "Copy command",
          value: `code --add-mcp ${shellQuote(JSON.stringify({ name: SERVER_KEY, type: "http", url: link }))}`,
        },
      },
      { text: "Use the server in VS Code chat. On the first connection, a browser window opens to sign in." },
      SIGN_IN_STEP,
    ],
    note: "You can also add it inside VS Code: add an MCP server, choose HTTP (HTTP or Server-Sent Events), and enter your connection link.",
  }),
  other: (link) => ({
    reach: "either",
    steps: [
      { text: "In your AI app's settings, find connectors, integrations or MCP servers, and add a custom one." },
      { text: `Name it ${CONNECTOR_NAME} and paste your connection link.`, copy: copyLink(link) },
      { text: "If the app asks how to sign in, choose OAuth." },
      SIGN_IN_STEP,
    ],
    note: "If your app only accepts an access token, use Advanced: developer setup.",
  }),
};
