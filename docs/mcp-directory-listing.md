# MCP Connector Directory Listing Readiness

Checklist for listing the MCP server in the connector directories that AI apps offer, so merchants can connect with one click instead of pasting a link. Listing is an application to each directory; it cannot be done in code. This document covers what must be true on our side before applying, and what each application needs.

Each directory publishes its own submission guide and review rules. Read the current guide before applying and treat this checklist as the minimum, not the full list.

---

## 1. What Changes for the Merchant

| | Custom connector (today) | Directory listing |
|---|---|---|
| Find the app | Copy the link from AI & MCP | Search the app name in the AI app's directory |
| Add it | Settings → add custom connector → paste link | Click Connect |
| Sign in and allow | Store name → Admin consent screen → Allow | Same |
| Disconnect | AI & MCP → Disconnect | Same, or remove it in the AI app |

The sign-in and consent flow does not change: it is the OAuth 2.1 flow in `docs/laravel-mcp/07_oauth_architecture.md` and the consent screen in `docs/laravel-mcp/06_polaris_ui_architecture.md` §3.

---

## 2. Production Hosting

- [ ] MCP endpoint on a public `https` address on port 443 with a valid certificate.
- [ ] `backend/.env`: `APP_URL` and `MCP_PUBLIC_URL` set to the production addresses; `MCP_AUTHORIZATION_SERVER` set if the authorization server is on a different origin.
- [ ] Gateway env `MCP_PUBLIC_URL` identical to the backend value (`resolveMcpPublicUrl()` refuses non-https outside localhost).
- [ ] `SHOPIFY_APP_HANDLE` (config `mcp.shopify_app_handle`) matches the production app handle, so the store page sends merchants to the right Admin consent screen.
- [ ] Discovery metadata reachable without authentication: `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server` (registered by `laravel/mcp`).
- [ ] `TRUSTED_PROXIES` lists the load balancer's addresses (never `*` in production), and `APP_URL` is the public `https` address, so discovery documents and endpoints are generated as `https` (doc 07 §3.1.1).
- [ ] Passport keys present in production storage, never committed.
- [ ] Scheduler running (`passport:purge` daily, audit and pending-request pruning).

## 3. OAuth Compatibility

- [ ] **Redirect allow-list.** Add each directory client's callback origin to `MCP_OAUTH_REDIRECT_DOMAINS` (comma-separated, matched as a prefix with a trailing `/`). Never use `*`. Registration from an unlisted origin is rejected. Clients may register a per-connector path under their origin (seen live: `https://<client domain>/connector/oauth/<id>`); the origin entry covers it. Callback URLs are often not documented: register once against a test server and read `oauth_clients.redirect_uris`.
- [ ] **Dynamic client registration** works for the client (`POST /oauth/register`, 201 with `client_id`).
- [ ] **PKCE S256** is sent by the client; other methods are rejected.
- [ ] **`resource` parameter**: if the client sends it, it must equal `MCP_PUBLIC_URL` (otherwise `invalid_target`). A client that omits it gets `MCP_PUBLIC_URL`.
- [ ] **Refresh tokens** work: access token expiry, refresh, and a revoked connection returning `invalid_grant`.
- [ ] Full flow tested from the client against production: connect, Allow, tool call, Disconnect from AI & MCP, next call returns 401.

## 4. Rate Limits Under Shared Client Traffic (open)

A directory client calls our OAuth endpoints from a small set of shared server addresses on behalf of every merchant. The current limits are per IP (`AppServiceProvider`, limiter `mcp-oauth`):

| Endpoint | Limit per IP |
|---|---|
| `/oauth/register` | 10 / minute |
| `/oauth/authorize` | 30 / minute (merchant browsers, not shared) |
| `/oauth/token` and other OAuth routes | 60 / minute |
| `/mcp` before authentication | 60 / minute |

`/oauth/token` and `/oauth/register` will throttle once many merchants use the same client. Before applying, key these limits by client (`client_id`) instead of IP, or raise them for allow-listed client addresses, and load-test token refresh at the expected merchant count. Authenticated `/mcp` traffic is already limited per connection and per shop and is not affected.

## 5. Listing Material

- [ ] App name and short description. The name must follow Shopify's app naming rules (no "Shopify" in the name).
- [ ] Logo in the sizes each directory asks for.
- [ ] Privacy policy URL covering the data shared with AI apps: product and variant sales aggregates, sync status; no customer personal data.
- [ ] Terms of service URL and support contact.
- [ ] Plain description of the permission (`mcp:use`): read-only analytics, cannot change products, orders or inventory.
- [ ] Plan requirement stated: connecting needs the Pro plan.
- [ ] Tool list with descriptions. All six tools are marked read-only (`#[IsReadOnly]`).
- [ ] Help link: the in-app page `/app/mcp/help`, or a public copy of it.
- [ ] Setup steps for the client added to `shopify-app/app/features/mcp/aiAppSetup.ts` (checked against the client's current documentation), so the AI & MCP picker and the help page cover it.

## 6. Reviewer Access

- [ ] A development store on the Pro plan with synced sample orders and refunds, so every tool returns data.
- [ ] Data sharing authorized on that store.
- [ ] Reviewer instructions: install the app, store name to enter, expected consent screen, example questions from the prompt library.
- [ ] Reviewer staff account with access limited to that store.

## 7. Operations

- [ ] Error and uptime monitoring on `/mcp` and `/oauth/*`.
- [ ] Audit trail retained (90 days) and visible to merchants on AI & MCP.
- [ ] Revocation paths verified in production: Disconnect, data-sharing withdrawal, app uninstall, shop purge.
- [ ] Incident contact registered with each directory.

---

## 8. After Listing

- Keep each client's callback origin in `MCP_OAUTH_REDIRECT_DOMAINS` while the listing is live; removing it breaks new connections.
- Re-test the full flow after any change to OAuth routes, discovery metadata, tool names, or `MCP_PUBLIC_URL`.
- Update the help page if the merchant steps change.
