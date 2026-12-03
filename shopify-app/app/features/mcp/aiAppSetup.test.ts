import { describe, it } from "node:test";
import assert from "node:assert/strict";
import type { AiAppGuide, AiAppId } from "./aiAppSetup.ts";
import {
  AI_APP_OPTIONS,
  aiAppGuide,
  CONNECTOR_NAME,
  isPublicLink,
  needsPublicLink,
  SERVER_KEY,
  shellQuote,
} from "./aiAppSetup.ts";

const PUBLIC_LINK = "https://analytics.example.com/mcp";
const LOCAL_LINK = "http://localhost:8000/mcp";

function copies(guide: AiAppGuide): string[] {
  return guide.steps.flatMap((step) => (step.copy ? [step.copy.value] : []));
}

describe("AI_APP_OPTIONS", () => {
  it("lists every supported app once, with a generic option last", () => {
    const ids = AI_APP_OPTIONS.map((option) => option.id);
    assert.deepEqual(ids, ["claude", "chatgpt", "codex", "vscode", "other"]);
    assert.equal(new Set(AI_APP_OPTIONS.map((option) => option.name)).size, ids.length);
  });
});

describe("aiAppGuide", () => {
  it("gives every app at least three steps and its display name", () => {
    for (const option of AI_APP_OPTIONS) {
      const guide = aiAppGuide(option.id, PUBLIC_LINK);
      assert.equal(guide.id, option.id);
      assert.equal(guide.name, option.name);
      assert.ok(guide.steps.length >= 3, `${option.id} has too few steps`);
      assert.ok(guide.steps.every((step) => step.text.trim() !== ""), `${option.id} has an empty step`);
    }
  });

  it("ends every guide with signing in to the store and allowing the connection", () => {
    for (const option of AI_APP_OPTIONS) {
      const text = aiAppGuide(option.id, PUBLIC_LINK).steps.map((step) => step.text).join(" ");
      assert.match(text, /Shopify address/, option.id);
      assert.match(text, /Allow/, option.id);
    }
  });

  it("lets connector-form apps copy the connector name and the link", () => {
    for (const id of ["claude", "chatgpt", "other"] as AiAppId[]) {
      const values = copies(aiAppGuide(id, PUBLIC_LINK));
      assert.ok(values.includes(PUBLIC_LINK), id);
    }
    for (const id of ["claude", "chatgpt"] as AiAppId[]) {
      assert.ok(copies(aiAppGuide(id, PUBLIC_LINK)).includes(CONNECTOR_NAME), id);
    }
  });

  it("builds the two Codex commands from the link", () => {
    assert.deepEqual(copies(aiAppGuide("codex", PUBLIC_LINK)), [
      `codex mcp add ${SERVER_KEY} --url 'https://analytics.example.com/mcp' --oauth-resource 'https://analytics.example.com/mcp'`,
      `codex mcp login ${SERVER_KEY}`,
    ]);
  });

  it("builds the VS Code command with an http server entry", () => {
    const [command] = copies(aiAppGuide("vscode", PUBLIC_LINK));
    assert.equal(
      command,
      `code --add-mcp '{"name":"${SERVER_KEY}","type":"http","url":"https://analytics.example.com/mcp"}'`,
    );
  });

  it("marks which apps connect from the maker's servers", () => {
    const reach = Object.fromEntries(AI_APP_OPTIONS.map((o) => [o.id, aiAppGuide(o.id, PUBLIC_LINK).reach]));
    assert.deepEqual(reach, { claude: "cloud", chatgpt: "cloud", codex: "device", vscode: "device", other: "either" });
  });
});

describe("isPublicLink", () => {
  it("accepts only https links to a non-local host", () => {
    assert.equal(isPublicLink(PUBLIC_LINK), true);
    assert.equal(isPublicLink(LOCAL_LINK), false);
    assert.equal(isPublicLink("https://localhost/mcp"), false);
    assert.equal(isPublicLink("https://127.0.0.1/mcp"), false);
    assert.equal(isPublicLink("http://analytics.example.com/mcp"), false);
    assert.equal(isPublicLink("not a url"), false);
  });
});

describe("needsPublicLink", () => {
  it("is true only for apps that connect from the maker's servers while the link is local", () => {
    assert.equal(needsPublicLink(aiAppGuide("claude", LOCAL_LINK), LOCAL_LINK), true);
    assert.equal(needsPublicLink(aiAppGuide("chatgpt", LOCAL_LINK), LOCAL_LINK), true);
    assert.equal(needsPublicLink(aiAppGuide("claude", PUBLIC_LINK), PUBLIC_LINK), false);
    assert.equal(needsPublicLink(aiAppGuide("codex", LOCAL_LINK), LOCAL_LINK), false);
    assert.equal(needsPublicLink(aiAppGuide("other", LOCAL_LINK), LOCAL_LINK), false);
  });
});

describe("shellQuote", () => {
  it("wraps in single quotes and escapes embedded single quotes", () => {
    assert.equal(shellQuote("https://a.example/mcp"), "'https://a.example/mcp'");
    assert.equal(shellQuote("it's"), "'it'\\''s'");
  });

  it("quotes a link that contains a single quote in the generated command", () => {
    const link = "https://a.example/m'cp";
    const [add] = copies(aiAppGuide("codex", link));
    assert.ok(add?.includes("--url 'https://a.example/m'\\''cp'"));
  });
});
