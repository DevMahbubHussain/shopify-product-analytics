# Laravel MCP Server: Shopify Polaris Embedded UI Architecture

This document details the embedded merchant user interface built with Shopify Polaris web components and App Bridge in the Shopify app (`shopify-app/app`):

| Route | File | Purpose |
|---|---|---|
| `/app/mcp` | `routes/app.mcp.tsx` + `app.mcp.server.ts` | Plan, data-sharing authorization, connected AI apps, how to connect, advanced developer setup (access tokens), audit trail (§2) |
| `/app/mcp/authorize?request={id}` | `routes/app.mcp_.authorize.tsx` + `app.mcp_.authorize.server.ts` | OAuth consent screen: allow or deny an AI app (§3) |
| `/app/mcp/prompts` | `routes/app.mcp_.prompts.tsx` + `app.mcp.prompts.server.ts` | Prompt library: ready-to-paste prompts for the store's dates and products (§4) |
| `/app/mcp/help` | `routes/app.mcp_.help.tsx` | Merchant help: connection steps, troubleshooting, what an AI app can and cannot do (§5) |

Merchant-facing text says **AI app** throughout (never "client", "OAuth" or "MCP server" outside the developer section), so merchants who are not developers can follow every page.

The trailing underscore in `app.mcp_.*` keeps those pages outside the `/app/mcp` page component while sharing its URL prefix.

---

## 1. Architectural Overview & Boundaries

The Model Context Protocol (MCP) interface requires administrative controls for Shopify merchants directly within Shopify Admin. In accordance with the application's strict trust boundaries (**Constraint C2**):
- The **Shopify Integration Layer (React Router)** exclusively authenticates merchant sessions via Shopify App Bridge, renders the Polaris UI, and executes signed S2S requests to Laravel.
- The **Data & Analytics Engine (Laravel REST API)** stores all tokens, consents, and audit logs in multi-tenant PostgreSQL tables (`mcp_tokens`, `mcp_consents`, `mcp_audit_logs`) and enforces Pro plan entitlement.
- **Shopify access tokens are NEVER shared with external AI clients.** Instead, merchants generate dedicated API bearer tokens with prefix `spa_mcp_` that grant scoped access to analytical tools and resources.

```
+───────────────────────────────────────────────────────────────────────────────────+
|                           Shopify Admin Embedded UI                               |
|               (React Router + Polaris Web Components at /app/mcp)                 |
+───────────────────────────────────────────────────────────────────────────────────+
                                          │
                   Authenticated App Bridge Admin Session
                                          │
                                          ▼
+───────────────────────────────────────────────────────────────────────────────────+
|                           React Router Route Loaders                              |
|                   Parallel S2S requests via BackendClient                         |
+───────────────────────────────────────────────────────────────────────────────────+
                                          │
                  HMAC-SHA256 Signed S2S Requests (/internal/v1/mcp/*)
                                          │
                                          ▼
+───────────────────────────────────────────────────────────────────────────────────+
|                              Laravel Backend API                                  |
|        VerifyS2SSignature ──► ResolveTenantShop ──► Internal Controllers          |
+───────────────────────────────────────────────────────────────────────────────────+
      │                                    │                                  │
      ▼                                    ▼                                  ▼
McpConsentController              McpTokenController                McpAuditLogController
(status, grant, withdraw)      (connections, tokens, destroy)           (audit-logs)
```

---

## 2. Component Design & Embedded UI Layout

The embedded page (`app.mcp.tsx`) integrates into the Shopify Admin App Bridge navigation via `<s-app-nav>` and renders standard Polaris elements. Main column order:

1. "Get started" checklist (hidden once plan, data sharing and a connection are in place; step 3 reads "Connect your AI app (steps below)").
2. Connected AI apps (§2.4).
3. How to connect your AI app (§2.5).
4. Advanced: developer setup, collapsed (§2.3).
5. Audit trail (§2.6).

The sidebar shows plan, data sharing, the connected AI app count (`status.counts.active_oauth_grants`) and, only when the store has any, the access token count.

### 2.1. Plan Section
- Reads `status.plan.can_use_mcp`, `rate_limit_per_minute`, `history_days`.
- Pro: success badge plus rate limit and history window.
- Not entitled: `Free` badge plus an `Upgrade to Pro` button to `/app/pricing`. No price is hard-coded in this page.
- Status unavailable (`status === null`): the sidebar shows "Unavailable"; a page-level critical banner names the failed sections and actions stay disabled.

### 2.2. Data-Sharing Authorization Section
- Reads `status.has_consent` and `status.consent`.
- Grant: submits `grant_consent`. The action sends `staff_ref = sessionToken.sub` (from `authenticate.admin()`, verified session token) and `policy_version = MCP_CONSENT_POLICY_VERSION`. Form fields named `staff_ref` or `policy_version` are ignored. No `sub` (or one over 64 characters) means the action is refused before any backend call.
- Withdraw: opens a confirmation modal; confirming submits `withdraw_consent`, which revokes every connection token (and evicts Redis principal caches) and every OAuth grant with its Passport credentials in one backend transaction.

### 2.3. Access Tokens (Advanced: developer setup)
- For tools that cannot sign in. The section is collapsed behind a Show/Hide `s-button` (`showDeveloperSetup` state). Polaris web components have no collapsible section (only `s-banner collapsible`, `@shopify/polaris-types` `polaris.d.ts:372`), so a button plus state is used.
- It starts open when the store already has tokens (`useState(tokens.length > 0)`), so existing token users find them without searching.
- `s-table` listing name, prefix, created, last used.
- Generate form: `s-text-field` (max 100 chars, matching `StoreMcpTokenRequest`) mirrored into a hidden `name` input so the value is part of the native form submission.
- One-time plaintext reveal banner with copy button; the token lives only in action data and is gone on the next navigation.
- Revoke: confirmation modal per row; submits `revoke_token`. `revokeMcpToken()` accepts only UUIDs (`InvalidMcpTokenIdError` otherwise) and URL-encodes the id.
- Below the table: token setup notes and the copyable JSON configuration (§2.5.2).
- The "Get started" checklist treats either kind of connection as done.

### 2.4. Connected AI Apps (OAuth)
- `loadMcpData()` returns `oauthGrants` from `GET /internal/v1/mcp/connections` (`oauth_grants`). `getMcpConnections()` defaults a missing list to `[]`; a failed load reports `connections` in `loadErrors` with both lists empty.
- `s-table`: AI app name, approving staff reference, connected date, last token issued (or "Never"), Disconnect.
- Only connected grants are listed (authorization completed and not revoked); approved-but-unfinished and revoked grants never appear.
- Disconnect: confirmation modal "Disconnect AI app?" ("loses access to your analytics immediately"); submits `revoke_oauth_grant` with `grantId`. The action reuses `revokeMcpToken()` (UUID guard), and the backend `DELETE /connections/{id}` revokes the shop's static token or OAuth grant with that id, including its refresh tokens. Success message: "AI app disconnected. It can no longer access your analytics."
- Empty state: "No AI apps connected yet. Follow the steps below to connect one."

### 2.5. How to Connect Your AI App
- The connection link comes from `MCP_PUBLIC_URL` via `resolveMcpPublicUrl()`: required, absolute, https (http only for `localhost`/`127.0.0.1`), trailing slash trimmed. The internal `BACKEND_API_URL` is never shown.
- **"Which AI app do you use?"** (`s-select`): the options and every step come from `features/mcp/aiAppSetup.ts` (§2.5.1); the page holds no app-specific text. A value not in `AI_APP_OPTIONS` is ignored.
- The chosen guide is rendered by `features/mcp/AiAppSteps.tsx`, shared with the help page (§5): public-link warning, numbered steps with copy buttons ("Copy name", "Copy link", "Copy command"; "Copied" for 2.5 s), and the guide's note.
- Every guide ends with the same sign-in step: enter the store's **Shopify address** (for example `my-store`), then click Allow in Shopify admin (§3).
- An example question ("What were my top 5 products last month?") and a link to the prompt library (§4).
- **Help** (`/app/mcp/help`, §5) in the section header.
- Not on Pro: an info banner "Connecting an AI app needs the Pro plan."

#### 2.5.1. Per-app setup data (`features/mcp/aiAppSetup.ts`)
Pure functions with no React or network access, covered by `aiAppSetup.test.ts` (11 tests).

| Export | Role |
|---|---|
| `AI_APP_OPTIONS` | Picker entries: two cloud-connected chat apps, one coding agent (app and command line), one code editor, and "Another AI app" last |
| `aiAppGuide(id, link)` | `{ id, name, reach, steps, note? }`; each step is text plus an optional `{ label, value }` to copy |
| `needsPublicLink(guide, link)` | `true` when `reach === "cloud"` and the link is not public https (`isPublicLink`: `https:` and not `localhost`, `127.0.0.1`, `[::1]`) |
| `shellQuote(value)` | POSIX single quoting (`'` → `'\''`) for every value placed in a generated command |
| `CONNECTOR_NAME`, `SERVER_KEY` | `Product Analytics` (shown in connector forms) and `product-analytics` (key in command-line configs) |

| Route | `reach` | What the merchant does |
|---|---|---|
| Connector form in a chat app's settings | `cloud` | Copy name and link into the app's add-connector form, keep the detected sign-in settings, sign in |
| Coding agent | `device` | Paste two generated commands: add the server with `--url` and `--oauth-resource` set to the link, then the agent's login command (opens the browser) |
| Code editor | `device` | Paste one generated command that adds an `http` server entry with the link; sign-in opens on first connection |
| Another AI app | `either` | Generic add-connector steps, choose OAuth, token fallback note |

`cloud` apps connect from their maker's servers, so they need a public https link on port 443; with a local link the picker and help page show a warning. Every route signs in through the OAuth flow (doc 07), so no token is copied. Each step was checked against the app maker's current documentation on 2026-12-03 (the coding-agent commands also against its installed `--help` and a live login); an editor whose documentation could not be verified is left out. App names appear only in merchant-facing strings in this file (project decision 2026-12-03).

#### 2.5.2. Token setup (inside Advanced)
- Copyable remote MCP client block:
  ```json
  {
    "mcpServers": {
      "commerce-analytics": {
        "url": "https://<public-mcp-host>/mcp",
        "headers": {
          "Authorization": "Bearer <YOUR_MCP_TOKEN>"
        }
      }
    }
  }
  ```
- Client formats (checked against each client's published MCP configuration docs):
  - Config-file tools using `mcpServers` → server entry with `url` + `headers`, no `type` field: the block above works as is.
  - Config-file tools whose current format requires `"type": "http"` in the entry (same `mcpServers`, `url`, `headers` shape): the page tells merchants to add it.
  - Connector-form tools (no JSON file): connection link plus a fixed `Authorization: Bearer <token>` request header entered in the form. They connect from the vendor's cloud, so the endpoint must be public https on port 443; a `localhost` `MCP_PUBLIC_URL` only works for clients on the same machine.
- No `MCP-Protocol-Version` header is pinned: clients negotiate it. The installed `laravel/mcp` serves `2026-07-28` (`ProtocolVersion::serverSupported()`) and accepts `2025-11-25`, `2025-06-18`, `2025-03-26` through the initialize handshake (`ProtocolVersion::initializeSupported()`, `vendor/laravel/mcp/src/Enums/ProtocolVersion.php`).

### 2.6. Audit Trail
- `s-table` with timestamp, method, target, client, latency, status badge.
- Pagination via `?page=`; `parseAuditPage()` maps anything other than a positive safe integer to 1.
- Page past the end (empty data, `total > 0`): shows "Go to first page" instead of the empty state.

### 2.7. Action Error Mapping
| Backend outcome | Shown to merchant |
|---|---|
| 4xx JSON with `error_description` / `message` | That text |
| 4xx non-JSON | Generic "request was rejected" |
| 5xx / network | Generic "service is unavailable" |
| `InvalidMcpTokenIdError` | "Invalid token id." |

Raw bodies are logged with `console.error`, never rendered. The shared pieces live in `features/mcp/mcpErrors.server.ts` and are used by both `/app/mcp` and the consent screen: `validStaffRef()` (≤ 64 characters), `backendErrorDescription()` (JSON `error_description`, then `message`, otherwise `null`) and the three generic messages.

---

## 3. OAuth Consent Screen (`/app/mcp/authorize`)

### 3.1. How the merchant arrives
The AI app opens the backend's store page (`GET /oauth/authorize`, doc 07 §7.3). It is written for merchants:
- Heading "Connect {client} to your store", field **Your store's Shopify address**, hint "Find it in your browser's address bar in Shopify admin: admin.shopify.com/store/**my-store**. Enter my-store, or paste the whole link." A small inline stylesheet makes it a centered card, full width on phones, with a 16px input (no zoom on iOS). The label avoids "store name" because Shopify's settings use that for the display name.
- Input with inner spaces (for example "Product Analytics Demo") gets: "That looks like your store's display name. Enter its Shopify address instead, for example my-store. You can see it in your browser's address bar in Shopify admin: admin.shopify.com/store/my-store." The address is never guessed from the display name.
- Any other unrecognized input: "We could not recognize that store. Enter its Shopify address, for example my-store or my-store.myshopify.com, or paste a link from your Shopify admin."
- **Remembered store.** After a valid submission the response sets `mcp_oauth_store` = store slug (`HttpOnly`, `SameSite=Lax`, path `/oauth`, 365 days, `Secure` on https or in production; encrypted by the `web` group's `EncryptCookies`). The next connection from that browser pre-fills the field. The cookie is parsed with the same `ShopifyStoreDomain::fromInput()` as typed input; anything invalid pre-fills nothing. It only pre-fills: the redirect always comes from the submitted field, so a tampered cookie cannot change where approval happens. It holds no personal data.

The backend's store-domain form (`POST /oauth/authorize`, doc 07 §7.3) redirects to `https://admin.shopify.com/store/{store}/apps/{SHOPIFY_APP_HANDLE}/app/mcp/authorize?request={pending_id}`. Shopify Admin loads the app inside its iframe with that path and query, and `authenticate.admin()` establishes the session. This mapping is not stated on shopify.dev; it was verified in the development store on 2026-12-03.

### 3.2. Files
| File | Role |
|---|---|
| `features/mcp/mcpOAuthClient.server.ts` | Typed S2S calls: `getPendingAuthorization()`, `approveAuthorization()`, `denyAuthorization()`; UUID guard (`InvalidPendingAuthorizationIdError`, no backend call); completion-URL check (`InvalidCompletionUrlError`) |
| `routes/app.mcp_.authorize.server.ts` | `loadConsent()` → one page state; `handleConsentDecision()` for `approve`, `deny`, `grant_consent` |
| `routes/app.mcp_.authorize.tsx` | Thin route: `authenticate.admin()`, loader/action, Polaris UI, top-window redirect, `ErrorBoundary`/`headers` via `boundary` |

### 3.3. Page states (`ConsentPageData`)
| State | Cause | Page |
|---|---|---|
| `invalid` | `request` missing or not a UUID | "Invalid authorization link"; start again from the AI app |
| `not_found` | Backend `404` (unknown id, or bound to another store) | Check you are signed in to the store you entered |
| `expired` | Backend `410` | Requests last 10 minutes; start again |
| `error` | 5xx, signature failure, network | Service unavailable |
| `decided` | Status `approved` / `denied` | "You allowed/denied this connection" + **Continue to {client}**, which re-submits the same decision (idempotent; same `complete_url`) |
| `decided` | Status `completed` | "Connection already finished" |
| `ready` | Status `pending` | Client summary, eligibility, Allow / Deny |

The page heading is "Connect an AI app". Every error state (`invalid`, `not_found`, `expired`, `error`) shows a **Need help connecting?** link to `/app/mcp/help`, and a failed decision's critical banner ends with **Need help?** to the same page.

### 3.4. Ready page
- Heading "{client} wants to access your store's analytics".
- Warning banner naming the **redirect host** ("only continue if you started this connection and recognize {host}"), because the client name is self-declared at registration.
- Requested scopes (`mcp:use` → read-only product sales analytics), the data the AI app can read, what is never shared (customer details, tokens, write access), the expiry time, and that the connection can be revoked from AI & MCP.
- Eligibility from the backend:
  - Plan does not allow MCP → warning plus "View plans" (`/app/pricing`); Allow disabled; Deny still works.
  - Plan allows but no data-sharing authorization → **Grant data-sharing authorization** submits `grant_consent` on this page (same staff and policy-version rules as §2.2), so the merchant does not leave the 10-minute window. After it succeeds the loader revalidates and Allow becomes available.
- Allow (`variant="primary"`) and Deny; all buttons are disabled while a request is running or a redirect is in progress.

### 3.5. Decision and top-window redirect
1. The action posts `approve` or `deny` to `/internal/v1/mcp/oauth/{decision}` with `{pending_id, staff_ref: sessionToken.sub}`.
2. The returned `complete_url` is accepted only if it is `https` (or `http` on `localhost` / `127.0.0.1`), has no credentials, its path ends in `/oauth/authorize/complete`, its `request` equals this pending id, and it carries a non-empty `token`. Anything else is refused with an error instead of navigating.
3. The page calls App Bridge `open(url, "_top")` (Navigation API: "The browser leaves the Shopify admin and loads the external page"). A top-level navigation is required: the backend's `mcp_oauth_browser` cookie is `SameSite=Lax` and is only sent on top-level requests, and completion needs it (doc 07 §7.2).
4. The backend completes and redirects the browser to the client with `code` (or `error=access_denied`), `state` and `iss`.

### 3.6. Error mapping for decisions
| Outcome | Message |
|---|---|
| `404` | "This authorization request was not found for this store." |
| `410` | "This authorization request expired. Start the connection again from your AI app." |
| `409` / `403` JSON | Backend `error_description` (for example "already been decided", plan or consent required) |
| Other 4xx | Description if JSON, otherwise "request was rejected" |
| 5xx / network | "service is unavailable" |
| Bad id / bad completion URL | The guard's own message |

---

## 4. Prompt Library (`/app/mcp/prompts`)

### 4.1. Purpose
Ready-to-paste prompts that name the exact MCP tool, store-local dates, currency and products, so a merchant's client calls the right tool with valid arguments instead of guessing.

### 4.2. Files
| File | Role |
|---|---|
| `routes/app.mcp.prompts.server.ts` | `loadPromptLibrary()` → `ready`, `locked` (`plan` / `consent`) or `error` |
| `features/mcp/promptDates.ts` | `resolvePromptRange()`, `presetOptions()`: store-local, inclusive ranges, comparison period, grouping interval |
| `features/mcp/promptLibrary.ts` | `PROMPT_TEMPLATES` and `renderPrompt()` |
| `routes/app.mcp_.prompts.tsx` | Preset/custom range, product picker, refund threshold, copy buttons, sync warnings |

### 4.3. Loading
- `GET /internal/v1/mcp/status` first. Failure → `error`; plan without MCP → `locked: plan`; no consent → `locked: consent`.
- Store context from `status.store`: timezone (invalid → `UTC`), currency, `history_start`. "Today" is computed in the store timezone (`getStoreToday`).
- Range from `?preset=` (default `30d`) or `?preset=custom&from&to`.
- In parallel: up to 100 products (`PRODUCT_PICKER_LIMIT`, sorted by title, optional `?q=` search ≤ 255 characters) and sync status. A product-list failure sets `productsError` without failing the page; `productsTruncated` tells the merchant to search.

### 4.4. Range rules (`resolvePromptRange`)
| Rule | Rejection |
|---|---|
| Dates must be valid `YYYY-MM-DD` | `malformed` |
| Start ≤ end | `reversed` |
| End ≤ store today | `future` |
| Length ≤ plan `history_days` | `too_long` |
| End ≥ `history_start` | `before_history` |

Accepted ranges carry `days`, `interval` (day ≤ 31 days, week ≤ 120, otherwise month), `partialToday`, `startsBeforeHistory` and a comparison period (equal length; calendar months compare with the previous calendar month). The comparison is `null` when it ends before imported history and flagged when it starts before it. `presetOptions()` disables presets that would be rejected and shows why.

### 4.5. Templates (`PROMPT_TEMPLATES`, 13)
| Category | Templates |
|---|---|
| Data health | Data freshness (`get_sync_status`) |
| Overview | Performance vs previous period |
| Trends | Sales trend |
| Rankings | Top products by net sales, Top products by units, Slowest sellers, Vendor ranking (`list_product_performance` with fixed `sort`, `direction`, `limit`) |
| Product | Product deep dive (needs a product) |
| Refunds | High-refund products, Refund anomaly audit (need a refund-rate threshold) |
| Discounts | Discount reliance |
| Briefs | Weekly executive brief |
| Multi-step analysis | Why did net sales change? |

`renderPrompt()` refuses unknown ids, range-based prompts without a valid range, products whose handle is not a lowercase slug (≤ 255 characters), and thresholds outside 0–100. Product titles are quoted after stripping control and format characters, replacing double quotes and truncating to 120 characters, so a title cannot inject instructions into the prompt. Every prompt states the period in store time, the currency, history gaps, and ends with the exact tool call line.

### 4.6. Warnings
Sync states `syncing`, `never_synced`, `failed`, `stalled` and `backend_error` show a banner that numbers may be incomplete or out of date.

---

## 5. Connection Help (`/app/mcp/help`)

### 5.1. Purpose
A plain-language page for merchants who are not developers. Linked from the How to connect section (§2.5) and from every consent-screen error (§3.3).

### 5.2. Loading
`authenticate.admin()`, then `{ connectionLink: resolveMcpPublicUrl() }`, so the link shown here is always the one on `/app/mcp`. No backend call.

### 5.3. Content
| Section | Content |
|---|---|
| Before you start | Pro plan; an AI app that supports custom connectors; data sharing (can also be authorized while connecting) |
| Your connection link | The link with a Copy button |
| One section per AI app | `AiAppSteps` for every entry in `AI_APP_OPTIONS`, the same data and component as the picker (§2.5) |
| If something goes wrong | One entry per merchant-visible message: "Request expired", "Request not found", "We could not recognize that store", "That looks like your store's display name"; plus Allow greyed out, a cloud-connected app cannot reach the link (needs public https), AI app does not offer sign-in (→ Advanced: developer setup), empty or stale answers (→ sync status) |
| What the AI app can and cannot do | Read-only sales data; no customer details; no changes to products, orders or inventory; Disconnect per app or withdraw data sharing for all |

No screenshots: AI apps change their menus. When one changes, only its entry in `aiAppSetup.ts` is updated.

---

## 6. Service-to-Service (S2S) Endpoints Reference

The Polaris routes communicate with the following private endpoints under `/internal/v1/mcp`:

| HTTP Verb | Path | Controller Action | Purpose |
|---|---|---|---|
| `GET` | `/internal/v1/mcp/status` | `McpConsentController@status` | Consent status, plan tier, rate limits, store context, `counts.active_tokens` and `counts.active_oauth_grants`. |
| `POST` | `/internal/v1/mcp/consent` | `McpConsentController@grant` | Records explicit merchant data-sharing consent. |
| `DELETE` | `/internal/v1/mcp/consent` | `McpConsentController@withdraw` | Withdraws consent and atomically revokes all active tokens and OAuth grants. |
| `GET` | `/internal/v1/mcp/connections` | `McpTokenController@index` | `tokens` (active static tokens) and `oauth_grants` (connected OAuth clients with `last_token_issued_at`). |
| `POST` | `/internal/v1/mcp/tokens` | `McpTokenController@store` | Generates a new 256-bit token; returns plaintext once. |
| `DELETE` | `/internal/v1/mcp/connections/{id}` | `McpTokenController@destroy` | Revokes the shop's static token (and evicts its Redis cache) or OAuth grant (with its Passport credentials) with that id; `404` otherwise. |
| `GET` | `/internal/v1/mcp/oauth/pending/{id}` | `McpOAuthApprovalController@show` | Consent-screen data and eligibility (`404` unknown/other store, `410` expired). |
| `POST` | `/internal/v1/mcp/oauth/approve` | `McpOAuthApprovalController@approve` | `{pending_id, staff_ref}` → `{complete_url}`; idempotent. |
| `POST` | `/internal/v1/mcp/oauth/deny` | `McpOAuthApprovalController@deny` | Same contract; the client receives `access_denied`. |
| `GET` | `/internal/v1/mcp/audit-logs` | `McpAuditLogController@index` | Paginated audit metadata. `ListMcpAuditLogsRequest` → `McpAuditLogQueryData`: `page` integer >= 1, `per_page` integer 1–100 (default 25), invalid → 422. Ordered `created_at DESC, id DESC`. Unknown shop 404, inactive shop 403. |

---

## 7. Verification & Testing

1. **Audit endpoint:** `backend/tests/Feature/Internal/McpAuditLogApiTest.php` (auth, isolation, ordering, 422 bounds, page past end, tie ordering, 404/403 shops).
2. **Audit benchmark:** `backend/tests/Feature/Performance/McpAuditLogBenchmarkTest.php` (index use on first page, deep page and count over 41 shops / 42,000 rows; constant query count; p50 < 30 ms, p95 < 60 ms; heap delta < 2 MB via `memory_get_usage(false)`).
3. **Gateway client:** `shopify-app/app/features/mcp/mcpClient.server.test.ts` (incl. UUID guard, `oauth_grants` default) and `shopify-app/app/lib/backend/backendClient.server.test.ts`.
4. **Gateway route:** `shopify-app/app/routes/app.mcp.test.ts` (identity source, policy version, error mapping, load failures, page parsing, public URL rules, OAuth list and `revoke_oauth_grant`).
5. **OAuth client:** `shopify-app/app/features/mcp/mcpOAuthClient.server.test.ts` (paths, bodies, UUID guard before any call, completion-URL acceptance and eight refused forms, status pass-through).
6. **Consent route:** `shopify-app/app/routes/app.mcp_.authorize.server.test.ts` (every page state, approve/deny/grant_consent, staff and id guards, merchant error messages, unexpected completion URL).
7. **Prompt library:** `shopify-app/app/routes/app.mcp.prompts.server.test.ts`, `features/mcp/promptDates.test.ts`, `features/mcp/promptLibrary.test.ts`.
8. **Store page (backend):** `backend/tests/Feature/Mcp/OAuth/OAuthAuthorizeControllerTest.php`: Shopify-address label and stylesheet, display-name message (HTML and JSON, no cookie), `mcp_oauth_store` set only after a valid store (value, `HttpOnly`, `lax`, path, 365-day expiry), not set on a rejected store, pre-fill on the next request, and three invalid cookie values (markup, other domain, 300 characters) pre-filling nothing. Backend suite on 2026-12-03: 802 passed.
9. **Per-app setup:** `shopify-app/app/features/mcp/aiAppSetup.test.ts` (option order and names, steps for every app, sign-in step in every guide, copy values, exact generated commands, `reach`, `isPublicLink`, `needsPublicLink`, `shellQuote` including a link with a single quote).
10. **Typecheck, lint & build:** `npm run typecheck`, `npm run lint`, `npm run build` clean; the build registers `routes/app.mcp_.help` at `mcp/help` under `routes/app`. Gateway suite on 2026-12-03: 309 passed.
11. **Live check, store page (localhost, 2026-12-03):** register → authorize (empty field) → submit a pasted `admin.shopify.com/store/acme-oauth/…` link → `302` to the Admin consent URL → next authorize shows `value="acme-oauth"`; the browser's stored cookie value is encrypted (the slug does not appear in it). Probe client and pending rows deleted afterwards.
12. **Live check, coding agent (development store, 2026-12-03):** server added with `--url` and `--oauth-resource`, login → store page → Admin consent → Allow → callback "Authentication complete"; grant activated with the agent's self-registered name, one live access token, auth code spent, agent lists the server with OAuth auth.
13. **Live check (development store, 2026-12-03):** register → authorize → store form → Admin consent page loaded → Allow → whole window left Admin → `code`, matching `state`, `iss` → code + PKCE verifier → token (`sub` = grant id) → `/mcp tools/list` 200 with 6 tools. Revoking from the Connected AI clients table → grant revoked to the microsecond, access/refresh/code rows revoked, the old access token → `401 invalid_token`, the old refresh token → `400 invalid_grant`.
