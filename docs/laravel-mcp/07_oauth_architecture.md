# Laravel MCP Server: OAuth 2.1 Authorization Architecture

This document describes how MCP clients obtain access to a store's analytics through OAuth 2.1: discovery, client registration, the authorization request, merchant approval inside Shopify Admin, token validation on `POST /mcp`, and the data that ties every OAuth connection to exactly one tenant.

It reflects the code on branch `mcp-oauth-evals` as of 2026-12-03. Parts not built yet are marked **Planned** and listed in §14.

---

## 1. Why OAuth, and Where Each Responsibility Lives

Static bearer tokens (`spa_mcp_…`, see `06_polaris_ui_architecture.md`) suit clients configured by hand. Connector-style MCP clients instead discover the server, register themselves and run the OAuth authorization code flow with PKCE. OAuth also lets a merchant approve a connection without ever copying a secret.

The flow follows the trust boundary in AGENTS.md **C2**:

| Layer | Owns |
|---|---|
| **Laravel** (`laravel/passport` + `laravel/mcp`) | Authorization server and resource server: discovery documents, client registration, the `/oauth/authorize` entry point, pending authorizations, grants, code and token issuance, token validation on `/mcp` |
| **React Router (Shopify app)** | Proving who the merchant is. The consent screen runs inside Shopify Admin; the staff user is identified by the App Bridge session token. It tells Laravel the decision through a signed S2S request |
| **Shopify** | Admin session and staff identity only. Shopify access tokens never reach Laravel or any MCP client |

Laravel never asks for a password and never trusts a shop domain typed into a form. Shop identity is proven only by the signed S2S request that carries the merchant's Admin session context.

---

## 2. Standards

| Specification | How it applies |
|---|---|
| RFC 6749 (OAuth 2.0) | Authorization code grant through Passport / `league/oauth2-server`. Error responses per §4.1.2.1 |
| OAuth 2.1 draft | Authorization code + PKCE only; no implicit or password grants |
| RFC 7636 (PKCE) | `code_challenge_method=S256` required; `plain` is refused |
| RFC 7591 (Dynamic Client Registration) | `POST /oauth/register` from `Mcp::oauthRoutes()`, limited by a redirect-domain allow-list |
| RFC 8252 (native apps) | Private-use redirect schemes only when listed in `mcp.custom_schemes`; loopback redirects only when `http://localhost` is allowed |
| RFC 8414 (AS metadata) | `GET /.well-known/oauth-authorization-server` |
| RFC 8707 (Resource Indicators) | `resource`, when sent, must equal the configured MCP URL; when absent it defaults to that URL (this server has one resource). The grant stores it and the resource server re-checks it on every call |
| RFC 9207 (`iss` parameter) | Every authorization error redirect carries `iss` |
| RFC 9728 (Protected Resource Metadata) | `GET /.well-known/oauth-protected-resource/mcp`; advertised in the 401 `WWW-Authenticate` header |

---

## 3. Configuration

### 3.1 `config/mcp.php`

`laravel/mcp` merges its own defaults into this file; the keys below override them.

| Key | Env | Default | Purpose |
|---|---|---|---|
| `public_url` | `MCP_PUBLIC_URL` | `APP_URL` + `/mcp` | Canonical resource URI (RFC 8707). Never derived from the request `Host` header |
| `authorization_server` | `MCP_AUTHORIZATION_SERVER` | `null` → `url('/')` inside `laravel/mcp` | Issuer (RFC 8414, RFC 9207); base of `complete_url` (falls back to `app.url`) |
| `redirect_domains` | `MCP_OAUTH_REDIRECT_DOMAINS` (comma list) | empty → **every** redirect host refused | Prefixes allowed at client registration. `*` allows any host; `http://localhost` enables loopback redirects |
| `custom_schemes` | `MCP_OAUTH_CUSTOM_SCHEMES` | empty | Private-use URI schemes for native clients |
| `shopify_app_handle` | `SHOPIFY_APP_HANDLE` | `null` → authorize fails closed | App handle in `admin.shopify.com/store/{store}/apps/{handle}/…` |

`OAuthAuthorizeController` throws if `public_url` or `shopify_app_handle` is empty instead of guessing.

The handle is the path segment after `/apps/` in the app's Admin URL, for example `admin.shopify.com/store/{store}/apps/product-analytics-19/app`.

### 3.1.1 Public URLs behind a proxy or tunnel

Discovery documents, endpoint URLs and the issuer are built from the request (`url()`, `route()` inside `laravel/mcp`), so the scheme and host Laravel sees must be the public ones.

| Setting | Effect |
|---|---|
| `TRUSTED_PROXIES` (`config/trustedproxy.php`, read by Laravel's global `TrustProxies` middleware) | Unset or empty: no proxy trusted, `X-Forwarded-*` ignored. `*`: any caller trusted (local tunnels only). Comma-separated addresses: only those callers. Production lists the load balancer's addresses |
| `APP_URL` starting with `https://` | `AppServiceProvider::boot()` calls `URL::forceHttps(true)`, so every generated URL is `https` even when the proxy or tunnel does not send `X-Forwarded-Proto`. An `http` `APP_URL` leaves the request scheme unchanged |

Testing with a cloud-connected client needs a public https address: set `APP_URL` and `MCP_PUBLIC_URL` to it and add the client's callback origin to `MCP_OAUTH_REDIRECT_DOMAINS`. `phpunit.xml` pins `APP_URL`, `MCP_PUBLIC_URL`, `MCP_OAUTH_REDIRECT_DOMAINS` and `TRUSTED_PROXIES` (`force="true"`), so these local changes never reach the test suite.

### 3.2 Passport (`AppServiceProvider`)

| Setting | Value | Where |
|---|---|---|
| Access token lifetime | 1 hour | `Passport::tokensExpireIn(CarbonInterval::hour())` |
| Refresh token lifetime | 30 days | `Passport::refreshTokensExpireIn(CarbonInterval::days(30))` |
| Authorization code lifetime | 10 minutes | Passport default (`PassportServiceProvider::buildAuthCodeGrant()`, `PT10M`) |
| Passport's own routes | Disabled | `Passport::ignoreRoutes()` in `register()` |

### 3.3 Rate limiting

Named limiter `mcp-oauth`, applied to every OAuth and discovery route, keyed by client IP:

| Path | Limit |
|---|---|
| `POST oauth/register` | 10 / minute |
| `GET` and `POST oauth/authorize` | 30 / minute (shared) |
| Everything else in the group (`oauth/token`, discovery) | 60 / minute |

---

## 4. Endpoint Inventory

### 4.1 Public (MCP host), registered in `routes/ai.php`

| Method | Path | Handler |
|---|---|---|
| POST | `/mcp` | `AnalyticsServer` behind `mcp.audit → mcp.auth → mcp.tenant → mcp.consent → mcp.entitlement → throttle:mcp` |
| GET | `/.well-known/oauth-protected-resource[/{path}]` | `Mcp::oauthRoutes()` |
| GET | `/.well-known/oauth-authorization-server[/{path}]` | `Mcp::oauthRoutes()` |
| POST | `/oauth/register` | `Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController` |
| GET | `/oauth/authorize` | `App\Http\Controllers\Mcp\OAuthAuthorizeController@show` (route name `passport.authorizations.authorize`) |
| POST | `/oauth/authorize` | `OAuthAuthorizeController@submit` (route name `passport.authorizations.approve`) |
| POST | `/oauth/token` | `Laravel\Passport\Http\Controllers\AccessTokenController@issueToken` (route name `passport.token`, re-registered by hand because the metadata document calls `route('passport.token')`) |
| GET | `/oauth/authorize/complete` | `App\Http\Controllers\Mcp\OAuthCompleteController` (route name `mcp.oauth.complete`; §8.7) |

No other `oauth/*` route exists: Passport's device-code, token-refresh-by-session and session-based approve/deny routes are not registered (`tests/Feature/Mcp/OAuth/OAuthRoutesTest.php` pins the exact list).

### 4.2 Internal (React Router → Laravel), registered in `routes/api.php` under `s2s`

| Method | Path | Purpose |
|---|---|---|
| GET | `/internal/v1/mcp/oauth/pending/{id}` | Consent-screen data and eligibility |
| POST | `/internal/v1/mcp/oauth/approve` | Merchant allowed the connection |
| POST | `/internal/v1/mcp/oauth/deny` | Merchant refused the connection |
| GET | `/internal/v1/mcp/connections` | Static tokens (`tokens`) and connected OAuth grants (`oauth_grants`); §11.1 |
| DELETE | `/internal/v1/mcp/connections/{id}` | Revoke a static token or an OAuth grant of the signed shop; §11.2 |
| DELETE | `/internal/v1/mcp/consent` | Withdraw consent; revokes every static token and OAuth grant of the shop; §11.4 |
| GET | `/internal/v1/mcp/status` | `counts.active_oauth_grants` = connected grants of the shop |

---

## 5. Discovery and the 401 Challenge

1. A client calls `POST /mcp` without a token, or with an invalid one.
2. `AuthenticateMcp` answers `401` with `{"error":"invalid_token","error_description":…}`.
3. On `/mcp`, `laravel/mcp`'s `AddWwwAuthenticateHeader` middleware sets the final header:
   ```http
   WWW-Authenticate: Bearer realm="mcp", resource_metadata="https://<mcp-host>/.well-known/oauth-protected-resource/mcp"
   ```
   `AuthenticateMcp` builds the same path-specific URL itself (so routes outside the MCP server group also point at the right document), but on `/mcp` the package replaces the header and drops `error="invalid_token"`. This is accepted package behavior.
4. The client reads the protected-resource document (`resource` = `…/mcp`, `authorization_servers`, `scopes_supported: ["mcp:use"]`), then the authorization-server document (`authorization_endpoint`, `token_endpoint`, `registration_endpoint`, `code_challenge_methods_supported: ["S256"]`).

---

## 6. Client Registration

`POST /oauth/register` (RFC 7591) creates a **public** Passport client (no secret) with the `authorization_code` and `refresh_token` grants and the `mcp:use` scope.

- Every `redirect_uris` entry must start with a prefix in `mcp.redirect_domains`, unless the list contains `*`.
- Loopback (`http://localhost`, `127.0.0.1`, `[::1]`) is accepted only when a localhost entry is listed.
- URIs with embedded credentials are refused.
- Refusals answer `400 {"error":"invalid_redirect_uri"}`.

Callbacks observed in live tests (2026-12-03): a coding agent registered a loopback URI on an ephemeral port (`http://127.0.0.1:<port>/callback/<id>`), accepted through the `http://localhost` entry; a cloud chat app registered `https://<its domain>/connector/oauth/<per-connector id>`, accepted through its origin prefix. Allow-listing the origin covers the per-connector path.

The client name is self-asserted. It is cleaned when the authorization request is stored (§7.1) and must never be the only identity shown to the merchant: the consent screen also shows the redirect host.

---

## 7. Authorization Request (`GET /oauth/authorize`)

### 7.1 Validation order in `OAuthAuthorizeController::show()`

| # | Check | On failure |
|---|---|---|
| 1 | `league/oauth2-server` `AuthorizationServer::validateAuthorizationRequest()`: `response_type`, client, `redirect_uri`, scopes, PKCE presence | League's own redirect when it built one; otherwise `OAuthErrorRedirect::forRejectedRequest()` (§7.4) |
| 2 | `code_challenge_method` is `S256` | Redirect `error=invalid_request` |
| 3 | `resource`, if the key is present, is a string equal to `mcp.public_url` (trailing slash ignored); empty values and arrays are refused. A missing key means `mcp.public_url`, so clients that omit it still connect; the stored resource is always `mcp.public_url` | Redirect `error=invalid_target` |
| 4 | Store a pending authorization (§10.1) and set the browser-binding cookie (§7.2) | — |
| 5 | Render the store-domain form (HTML, CSRF token, escaped client name) | — |

The stored `client_name` has control, format and bidi characters (`\p{Cc}`, `\p{Cf}`, for example U+202E) removed. If nothing remains, the redirect host is shown instead. It is truncated to 100 characters.

### 7.2 Browser binding and completion token

An attacker could start a flow with a legitimate client, then send a merchant the approval link. If the merchant approves, a code must never reach the attacker's client session. Completion therefore proves two different browsers are the same one:

| Proof | Shows | Delivered to |
|---|---|---|
| Browser-binding cookie (below) | The completing browser **started** the flow | The browser that opened `/oauth/authorize` |
| Completion token (§8.6) | The completing browser **approved** the flow | Only the approving Admin session, inside `complete_url` |

The cookie alone is not enough: the attacker's own browser holds a matching cookie and knows the pending id from the link it sent, so it could finish a flow the merchant approved. The token alone is not enough either: the merchant's browser would finish a flow the attacker started, delivering the code to the client under the attacker's `state`. Requiring both means only a browser that both started and approved the flow can finish it.

The cookie:

| Property | Value |
|---|---|
| Cookie | `mcp_oauth_browser` |
| Value | 64 random alphanumeric characters; an existing valid value is reused so concurrent flows in one browser share it; malformed values are replaced |
| Attributes | `HttpOnly`, `SameSite=Lax`, `Path=/oauth`, 10 minutes, `Secure` on HTTPS and in production; encrypted by the `web` middleware group |
| Stored | SHA-256 of the value in `browser_binding_hash` only |
| Check | `McpOAuthPendingAuthorization::matchesBrowserBinding()`: constant-time compare, `false` when either side is missing |

`SameSite=Lax` lets the cookie travel on the top-level navigation that returns the merchant from Shopify Admin to `/oauth/authorize/complete`, which refuses any browser whose cookie does not match (§8.7).

### 7.3 Store-domain form (`POST /oauth/authorize`)

The form asks for the store only, to route the merchant to the right Admin. It proves nothing about identity.

- `App\Support\ShopifyStoreDomain::fromInput()` accepts a store slug, a `*.myshopify.com` domain or URL (any scheme, path or trailing dot), or a pasted `admin.shopify.com/store/{slug}/…` URL.
- It refuses custom domains, look-alike domains (`x.myshopify.com.evil.example`), embedded credentials, invalid characters and slugs longer than 63 characters.
- Every well-formed store receives the same redirect, whether or not the store has the app installed, so the form never reveals which stores are customers.
- Malformed input re-renders the same pending request with an error (`422`, input escaped). JSON callers receive a `422` validation error. No new pending row is created.
- An unknown, expired or already-decided `pending_id` answers `400`.
- The page asks for the store's **Shopify address** (not "store name", which Shopify settings use for the display name). Input with inner spaces gets a message explaining the difference; other bad input gets the general message. Both re-render with `422`.
- **Remembered store:** a valid submission sets `mcp_oauth_store` = store slug (`HttpOnly`, `SameSite=Lax`, path `/oauth`, 365 days, `Secure` on https or in production, encrypted by `EncryptCookies`). `show()` pre-fills the field from it after the same `ShopifyStoreDomain::fromInput()` check; invalid values pre-fill nothing. The redirect always uses the submitted field, never the cookie.

The redirect target is the embedded consent route:

```
https://admin.shopify.com/store/{slug}/apps/{shopify_app_handle}/app/mcp/authorize?request={pending_id}
```

Shopify Admin loads the app URL plus the path after the handle. All Shopify app routes live under `/app/…`, so the `/app` segment is required.

### 7.4 Error responses

Errors go back to the client's `redirect_uri` only when that URI is trusted (RFC 6749 §4.1.2.1). `App\Mcp\Support\OAuthErrorRedirect` decides:

| Situation | Response |
|---|---|
| League built a redirect itself (for example `invalid_scope`) | League's redirect |
| League error without a redirect, client active **and** `redirect_uri` registered (League `RedirectUriValidator`), or omitted while the client has exactly one URI | `302` to the client with `error`, `error_description`, `state`, `iss` |
| `invalid_client`, unknown client or unregistered redirect URI | `400` JSON; never redirected |
| Our own checks (PKCE method, resource) | `302` to the client |

`unsupported_grant_type` from League is reported as `unsupported_response_type`, the code RFC 6749 defines for the authorization endpoint. `iss` is `mcp.authorization_server`, or `url('/')` when unset (the same value as the metadata issuer).

---

## 8. Merchant Approval (Internal API)

### 8.1 Sequence

```
Merchant browser                 Shopify Admin (React Router)            Laravel
      │  opens admin.shopify.com/…/app/mcp/authorize?request={id}
      │─────────────────────────────▶│ routes/app.mcp_.authorize.tsx
      │                              │ authenticate.admin(): shop, sessionToken.sub
      │                              │ GET /internal/v1/mcp/oauth/pending/{id}  (signed)
      │                              │──────────────────────────────────────────▶│ pending + eligibility
      │      consent screen          │◀──────────────────────────────────────────│
      │  (optional) Grant data sharing│ POST /internal/v1/mcp/consent  (signed)
      │─────────────────────────────▶│──────────────────────────────────────────▶│ consent recorded
      │  Allow / Deny                │ POST /internal/v1/mcp/oauth/approve|deny  (signed)
      │─────────────────────────────▶│ {pending_id, staff_ref = sub}
      │                              │──────────────────────────────────────────▶│ lock, decide, grant
      │                              │◀──────────────── {complete_url} ──────────│
      │                              │ complete_url checked (https, path, request id, token)
      │  App Bridge open(complete_url, "_top"): whole window leaves Admin
      │──────────────────────────────────────────────────────────────────────────▶│ cookie + token → code (§8.7)
      │◀──────────── 302 to client redirect_uri: code | access_denied, state, iss ─│
```

The Shopify app side (page states, eligibility, inline data-sharing grant, error messages, completion-URL checks) is described in `06_polaris_ui_architecture.md` §3.

### 8.2 Components

| File | Role |
|---|---|
| `app/Http/Requests/Internal/McpOAuthDecisionRequest.php` | Validates `pending_id` (uuid) and `staff_ref` (1–64 chars). Overwrites any body `shop_domain` with the signed one |
| `app/Data/Mcp/McpOAuthDecisionData.php` | Readonly DTO: `shopDomain`, `pendingId`, `staffRef` |
| `app/Mcp/Support/McpOAuthApprovalService.php` | `pending()`, `approve()`, `deny()`, `planAllowsMcp()`, `hasConsent()` |
| `app/Mcp/Exceptions/McpOAuthDecisionException.php` | Self-rendering refusals; `ShouldntReport` so expected outcomes are not logged as errors |
| `app/Http/Resources/Mcp/McpOAuthPendingResource.php` | Consent-screen response; allow-listed fields only |
| `app/Http/Controllers/Internal/McpOAuthApprovalController.php` | `show`, `approve`, `deny`; resolves the shop with `ResolvesTenantShop` |

### 8.3 Visibility and state rules

- A request not yet bound to a shop is visible to every shop. Once a shop approves or denies it, only that shop can see it; every other shop receives `404`.
- States: `pending → approved` (grant created) or `pending → denied`, then `→ completed` when the browser returns (§8.7), whatever the outcome.
- Repeating the **same** decision from the same shop is idempotent: same `complete_url`, no second grant, first `staff_ref` kept.
- The opposite decision, or any decision on a `completed` request, answers `409 already_decided`.
- A request still `pending` at or after `expires_at` (≥ boundary) answers `410 expired`.

### 8.4 Approve

1. Find the request and apply the visibility and state rules (fast path, no lock).
2. Eligibility, in this order: Pro plan (`403 entitlement_denied`), active consent (`403 consent_required`), Passport client still active (`409 client_revoked`), stored resource still equals `mcp.public_url` (`409 resource_mismatch`). State is checked before eligibility, so a Free shop probing another shop's request still receives `404`.
3. `DB::transaction(…, 5)`:
   - `SELECT … FOR UPDATE` on the pending row.
   - Re-apply the visibility and state rules under the lock (two concurrent approvals cannot both pass).
   - Create the `mcp_oauth_grants` row (`pending_authorization_id` unique: a database-level backstop), with scopes read from the stored request through `authorizationRequest()`.
   - Set `status = approved`, `shop_id`, `approved_by_staff_ref`, `grant_id`, and a new 64-character `completion_token`.

### 8.5 Deny

The same flow without step 2, so a merchant can always refuse, even on the Free plan or without consent. The staff reference is stored in `approved_by_staff_ref` (the table's single decision-maker column). Deny also issues a completion token, so the client receives `access_denied` through the same completion step.

### 8.6 Responses

`GET …/pending/{id}`:

```json
{
  "pending": {
    "id": "…", "status": "pending", "client_name": "…", "redirect_host": "connector.example",
    "scopes": ["mcp:use"], "expires_at": "2026-12-03T12:10:00+00:00"
  },
  "eligibility": { "plan_allows_mcp": true, "has_consent": true }
}
```

The stored request, PKCE challenge, browser-binding hash, `shop_id` and staff references are never returned.

`POST …/approve` and `POST …/deny`:

```json
{ "complete_url": "https://<issuer>/oauth/authorize/complete?request={id}&token={completion_token}" }
```

The merchant's browser follows `complete_url`, so it is built from `mcp.authorization_server` (fallback `app.url`), never from the host the Shopify app used to reach Laravel.

The completion token is generated only inside the locked transaction, so refused or concurrent requests never receive one. It is stored with the `encrypted` cast, not hashed, because a repeated decision must return the **identical** URL (a double-click must not invalidate the first navigation). It is hidden from serialization and compared with `hash_equals` in `matchesCompletionToken()`, which returns `false` when either side is missing.

| Status | `error` | When |
|---|---|---|
| 401 | — | Unsigned or badly signed request |
| 403 | — | Signed shop uninstalled (`ResolvesTenantShop`) |
| 403 | `entitlement_denied` / `consent_required` | Approve only |
| 404 | `not_found` | Unknown, malformed or another shop's request |
| 409 | `already_decided` / `client_revoked` / `resource_mismatch` | See §8.3–8.4 |
| 410 | `expired` | Pending past `expires_at` |
| 422 | validation errors | Bad `pending_id` / `staff_ref` |

### 8.7 Completion (`GET /oauth/authorize/complete`)

`App\Http\Controllers\Mcp\OAuthCompleteController` reads `request`, `token` (non-strings count as missing) and the `mcp_oauth_browser` cookie, and calls `App\Mcp\Support\McpOAuthCompletionService::complete()`.

**Until both proofs pass, nothing is sent to the client.** These failures are local HTML pages, because the browser may belong to someone other than the person the client expects:

| # | Check | Failure |
|---|---|---|
| 1 | `request` is a uuid and the row exists | `404` |
| 2 | `matchesBrowserBinding(cookie)` | `403` "finish in the same browser where you started" |
| 3 | `matchesCompletionToken(token)` | `403` "not approved from your store admin" (also covers undecided requests, which have no token) |
| 4 | Under `SELECT … FOR UPDATE`: status is not `completed` | `410` (link already used; a double-click's second request lands here) |
| 5 | Under the lock: status is not `pending` | `409` (defensive; a pending request has no token) |

**After both proofs pass**, the row is set to `completed` in the same transaction and the outcome goes back to the client:

| Situation | Response to the client | Grant |
|---|---|---|
| Merchant denied | `error=access_denied`, `state`, `iss` | — |
| Now ≥ `expires_at` (the 10-minute window from §10.1, not extended by approval) | `error=access_denied` | Revoked |
| Grant revoked, store no longer active, or stored resource ≠ `mcp.public_url` | `error=access_denied` | Revoked |
| Approved and still valid | `code`, `state`, `iss` | `activated_at` set; stays active |

A grant becomes usable only here: `activated_at` is written (microseconds) in the same transaction that issues the code. A grant that was approved but never completed keeps `activated_at = null`, so `/mcp` rejects it and the connections list hides it (§11.1). Revoking the grant on a refused completion also clears it out of the active set.

On success the stored request is rebuilt with `authorizationRequest()`, its user is set to `new Laravel\Passport\Bridge\User($grant->id)`, it is marked approved, and League's `AuthorizationServer::completeAuthorizationRequest()` issues the encrypted, PKCE-bound code (10-minute lifetime, row in `oauth_auth_codes` with `user_id` = grant id). League's redirect carries only `code` and `state`, so `iss` (`OAuthErrorRedirect::issuer()`) is appended. Refusals use `OAuthErrorRedirect::forAuthorizationRequest()`, which also includes `state` and `iss`.

Every completion response, success or failure, carries `Cache-Control: no-store` and `Referrer-Policy: no-referrer`, because the `Location` header holds the code.

The client then exchanges the code at `POST /oauth/token` with its `code_verifier`. Public clients need no secret (League checks a secret only for confidential clients). The access token's `sub` is the grant id, which is how §9 finds the grant.

---

## 9. Token Validation on `POST /mcp`

`AuthenticateMcp` routes bearers that start with `spa_mcp_` to the static-token path. Every other bearer goes to the OAuth path:

1. `League\OAuth2\Server\ResourceServer::validateAuthenticatedRequest()` checks the RS256 signature with Passport's public key, `exp`/`nbf`, and revocation (the `oauth_access_tokens` row must exist and not be revoked).
2. Only `OAuthServerException` becomes `401`. Any other failure (for example a database outage) surfaces as a server error so clients are not told to re-authenticate.
3. `oauth_user_id` (JWT `sub`) must be a UUID. It is the **grant id**, not a Laravel user.
4. `oauth_scopes` must contain `mcp:use`.
5. The grant must exist and be connected: `activated_at IS NOT NULL AND revoked_at IS NULL` (`McpOAuthGrant::scopeConnected()`). A token that somehow exists for a grant whose authorization never completed is refused.
6. The token's client (`aud`) must equal the grant's `client_id`.
7. The grant's `resource` must equal `mcp.public_url` (RFC 8707 audience binding).
8. The grant's shop must resolve. Shop status, consent and plan are enforced by the next middleware (`mcp.tenant`, `mcp.consent`, `mcp.entitlement`).
9. `McpPrincipal` is built with `connectionType = 'oauth'` and `connectionId = grant id`.

Because the grant is resolved from `sub`, refreshed access tokens (new `jti`) keep working. No principal is cached on this path, so revocation takes effect on the next request. The cost is three indexed queries per call.

---

## 10. Data Model

All timestamps `timestamptz(6)`; MCP models use `StoresMicrosecondTimestamps`.

### 10.1 `mcp_oauth_pending_authorizations`

| Column | Type | Notes |
|---|---|---|
| `id` | uuid PK | Travels in the Admin URL as `request` |
| `client_id` | uuid | Passport client |
| `client_name` | varchar(100) | Cleaned (§7.1) |
| `redirect_host` | varchar(255) | Shown on the consent screen |
| `auth_request` | text | Serialized League `AuthorizationRequest`, `encrypted` cast; read back only through `authorizationRequest()`, which allows exactly League `AuthorizationRequest`, Passport Bridge `Client` and `Scope`, and converts `TypeError` from typed properties into a `RuntimeException` |
| `resource` | varchar(255) | Equals `mcp.public_url` at creation |
| `browser_binding_hash` | char(64) null | SHA-256 of the cookie value |
| `completion_token` | text null | One-time completion secret, `encrypted` cast; set on approve and deny |
| `status` | varchar(16) | CHECK `pending, approved, denied, completed` |
| `shop_id` | uuid null | FK `shops`, cascade; set by the decision |
| `approved_by_staff_ref` | varchar(64) null | Staff member who decided |
| `grant_id` | uuid null | Set on approve |
| `expires_at` | timestamptz(6) | Creation + 10 minutes |

Indexes: `(status, expires_at)`, `(expires_at)`, `(shop_id)` (tenant purge). Hidden from serialization: `auth_request`, `browser_binding_hash`, `completion_token`.

Pruning: `MassPrunable` deletes rows that expired more than 24 hours ago. A daily `model:prune` runs from `routes/console.php`.

Passport housekeeping: a daily `passport:purge` (defaults: revoked items, and items expired for more than 168 hours) deletes used codes, revoked tokens and old expired tokens. Passport keeps an access token while its refresh token is still valid, so `last_token_issued_at` (§11.1) stays correct for live connections.

### 10.2 `mcp_oauth_grants`

| Column | Type | Notes |
|---|---|---|
| `id` | uuid PK | Also the OAuth user identifier (`sub`) |
| `shop_id` | uuid | FK `shops`, cascade |
| `oauth_access_token_id` | char(80) null | Not unique; currently unused (tokens are found by `oauth_access_tokens.user_id` = grant id) |
| `client_id` | uuid | Passport client |
| `client_name` | varchar(100) | |
| `created_by_staff_ref` | varchar(64) | Approving staff member |
| `resource` | varchar(255) | Audience for this grant |
| `pending_authorization_id` | uuid null | **Unique**: one grant per pending authorization |
| `scopes` | jsonb | Default `["mcp:use"]` |
| `activated_at` | timestamptz(6) null | Set when completion issues the code (§8.7) |
| `revoked_at` | timestamptz(6) null | Active when null |

States: **active** = `revoked_at IS NULL` (`scopeActive`, `isActive()`); **connected** = activated and active (`scopeConnected`, `isConnected()`). Only connected grants authenticate, are listed and are counted.

Indexes: `(shop_id, revoked_at)`, unique `pending_authorization_id`.

### 10.3 Passport tables

- `user_id` in `oauth_auth_codes`, `oauth_access_tokens`, `oauth_device_codes` is `uuid`, because the OAuth user is the grant id.
- Every Passport timestamp column is `timestamptz(6)`; existing values were read as UTC.

### 10.4 Migrations

| Migration | Change |
|---|---|
| `2026_11_25_000024_create_mcp_oauth_pending_authorizations_table` | Pending table, status CHECK, `(status, expires_at)` |
| `2026_11_25_051935` … `051939` | Passport tables (published; `declare(strict_types=1)` added) |
| `2026_11_25_051940_create_mcp_oauth_grants_table` | Grants table |
| `2026_11_25_051941_alter_mcp_oauth_grants_for_grant_identity` | Token id nullable and not unique; `resource` added nullable, backfilled from `mcp.public_url`, then NOT NULL; `pending_authorization_id`. `down()` refuses while any grant has no token id |
| `2026_11_25_051942_alter_passport_user_ids_to_uuid` | `user_id` → uuid. `down()` refuses while any `user_id` is set |
| `2026_11_25_051943_add_unique_pending_authorization_to_mcp_oauth_grants` | Unique `pending_authorization_id` |
| `2026_11_25_051944_add_browser_binding_to_mcp_oauth_pending_authorizations` | `browser_binding_hash` |
| `2026_11_25_051945_add_expires_at_index_to_mcp_oauth_pending_authorizations` | `(expires_at)` for pruning |
| `2026_11_25_051946_convert_passport_timestamps_to_timestamptz` | 10 Passport columns → `timestamptz(6)` |
| `2026_11_25_051947_add_completion_token_to_mcp_oauth_pending_authorizations` | `completion_token` |
| `2026_11_25_051948_add_activated_at_to_mcp_oauth_grants` | `activated_at timestamptz(6) null`; backfills `activated_at = created_at` for grants that already hold an access token (`EXISTS` on `oauth_access_tokens.user_id`) |
| `2026_11_25_051949_add_shop_index_to_mcp_oauth_pending_authorizations` | `mcp_oauth_pending_shop_idx (shop_id)` for the purge delete |

---

## 11. Revocation and Tenant Lifecycle

### 11.1 Listing connections

`McpTokenController::index` returns `tokens` (unchanged) and `oauth_grants`: the signed shop's connected grants, newest first, through `App\Http\Resources\Mcp\McpOAuthGrantResource`:

```json
{ "id": "…", "client_name": "…", "created_by_staff_ref": "gid://shopify/StaffMember/7",
  "scopes": ["mcp:use"], "created_at": "2026-12-02T08:00:00+00:00",
  "last_token_issued_at": "2026-12-03T07:30:00+00:00" }
```

`last_token_issued_at` is `max(oauth_access_tokens.created_at)` for the grant, computed by a correlated subquery in the same statement (`addSelect` + `withCasts`), so the list costs one query regardless of size. It counts revoked tokens too, because a refresh revokes the previous token. `client_id`, `resource` and the redirect host are not returned; the client name already falls back to the redirect host (§7.1), and the pending row that held the host is pruned.

### 11.2 Revoking one connection

`DELETE /internal/v1/mcp/connections/{id}` tries the static token first, then `McpOAuthGrantRevoker::revoke($shop, $id)`. Both are scoped to the signed shop. `200 {status: revoked}` when either succeeds; otherwise `404 not_found` (unknown id, another shop's id, or already revoked).

### 11.3 `App\Mcp\Support\McpOAuthGrantRevoker`

| Method | Used by | Effect |
|---|---|---|
| `revoke(Shop, grantId): bool` | Connections `DELETE` | Revokes one active grant of the shop and its credentials; `false` if nothing changed |
| `revokeAllForShop(shopId, at): int` | `McpConsentController::withdraw`, `RevokeMcpConnectionsOnTenantDeactivated` | Revokes every active grant of the shop (connected or never completed) at `at`; returns the count |
| `purgeForShop(shopId): void` | `PurgeMcpOAuthOnTenantPurge` | Deletes the shop's Passport rows, grants and pending authorizations |

Revocation is set-based inside `DB::transaction(…, 5)`, never row by row:

1. `UPDATE mcp_oauth_grants SET revoked_at, updated_at` for the active grants (microseconds via `microsecondTimestamp()`); grants revoked earlier keep their first time.
2. `UPDATE oauth_refresh_tokens SET revoked = true` where `access_token_id IN (tokens of the shop's grants)`.
3. `UPDATE oauth_access_tokens SET revoked = true` where `user_id IN (grants)`.
4. `UPDATE oauth_auth_codes SET revoked = true` where `user_id IN (grants)`. This statement has no `revoked = false` filter: nearly every stored code is already used, so that filter makes the planner expect one row and scan the whole table instead of using `oauth_auth_codes_user_id_index`.

The grant set is a subquery, so the statement count is constant (4) for 1 or 500 grants. After revocation, `/mcp` answers `401` (§9 step 5 and League's revoked-token check), refresh answers `400 invalid_grant`, and an issued but unused code answers `400 invalid_grant`. OAuth clients are left alone because a registered client is not tied to a shop. No cache needs clearing: §9 reads the grant on every request.

Purge deletes in dependency order: refresh tokens (found through their access tokens), access tokens, auth codes, grants, pending rows. Passport rows refer to a grant only through `user_id`, so the shop cascade would leave them behind. Running it twice is a no-op.

### 11.4 Lifecycle hooks

| Trigger | Where | OAuth effect |
|---|---|---|
| Consent withdrawn | `McpConsentController::withdraw`, same transaction as the consent and static-token updates | `revokeAllForShop($shop->id, $now)`; one timestamp for all three |
| App uninstalled (`TenantDeactivated`) | `RevokeMcpConnectionsOnTenantDeactivated`, same transaction | `revokeAllForShop($event->shopId, $event->deactivatedAt)`; a duplicate event keeps the first time; reinstalling does not reactivate |
| Shop redacted (`TenantPurgeRequested`) | New listener `App\Listeners\PurgeMcpOAuthOnTenantPurge`, synchronous inside the purge transaction | `purgeForShop($event->shopId)` |

Listeners are registered only by event auto-discovery. `EventListenerRegistrationTest` pins the exact listener set per event (`TenantPurgeRequested` → `PurgeMcpCacheOnTenantPurge`, `PurgeMcpOAuthOnTenantPurge`), so a duplicate registration fails.

---

## 12. Security Properties

| Threat | Defense |
|---|---|
| Shop impersonation through the store form | Form only routes; approval needs a signed S2S request from the shop's own Admin session |
| Authorization session swap (link phishing) | Completion needs both the browser-binding cookie (started here) and the completion token (approved here) |
| Code leaking through caches or `Referer` | `Cache-Control: no-store`, `Referrer-Policy: no-referrer` on every completion response |
| Completion link replay | Row locked, `completed` once; second use answers `410`; codes are single-use in League |
| Token for another audience | Grant `resource` must equal `mcp.public_url`; client must match grant |
| Host-header spoofing | Resource, issuer and `complete_url` come from configuration |
| Double approval | Row lock + re-check + unique `pending_authorization_id` |
| Store enumeration | Uniform redirect from the store form; `404` for another shop's request |
| Errors sent to an attacker-chosen URI | Redirect only to a verified, registered URI |
| Unsafe deserialization of the stored request | Encrypted column + `allowed_classes` allow-list |
| Display-name spoofing | Control/bidi characters stripped; redirect host shown |
| Endpoint abuse | `mcp-oauth` rate limits; pending rows pruned daily |
| Long-lived tokens | 1-hour access tokens, 30-day refresh tokens |
| Infrastructure failure misreported as bad token | Only `OAuthServerException` becomes `401` |
| Grant approved but never completed | Not usable until `activated_at` is set at completion |
| Merchant disconnects a client | Grant and all its access tokens, refresh tokens and codes revoked in one transaction |
| Consent withdrawn or app uninstalled | Every grant of the shop revoked with its credentials |
| Orphaned credentials after shop redaction | Passport rows deleted with the grants inside the purge transaction |
| Cross-shop revoke | Revocation and listing are scoped to the signed shop; another shop's id answers `404` |

---

## 13. Verification

| Suite | Covers |
|---|---|
| `tests/Feature/Mcp/OAuth/OAuthAuthorizeControllerTest.php` | Pending storage, encryption, PKCE, resource (missing defaults to `public_url`; empty, wrong, array refused), error redirects with `state`/`iss`, browser binding, store form normalization and uniform redirect, Shopify-address wording, display-name message, remembered-store cookie, client-name cleaning |
| `tests/Feature/Infrastructure/TrustedProxiesTest.php` | Default trusts none; forwarded headers ignored untrusted; `*` gives https tunnel URLs in both discovery documents; listed addresses only |
| `tests/Feature/Infrastructure/HttpsUrlSchemeTest.php` | `http` `APP_URL` keeps the request scheme; `https` `APP_URL` gives https issuer, endpoints and resource without forwarded headers |
| `tests/Feature/Mcp/OAuth/McpOAuthConfigTest.php` | Config keys, Host-header independence, app handle, fail-closed handle, registration allow-list |
| `tests/Feature/Mcp/OAuth/OAuthRoutesTest.php` | Exact `oauth/*` route list, `passport.token`, throttling, `429` after limits |
| `tests/Feature/Mcp/OAuth/OAuthTokenAudienceTest.php` | Real RS256 tokens: grant by `sub`, refresh, eight rejection cases, infrastructure errors not masked, `resource_metadata` URL |
| `tests/Feature/Mcp/OAuth/PassportLifetimesTest.php` | Token lifetimes |
| `tests/Feature/Mcp/OAuth/McpOAuthPendingAuthorizationModelTest.php` | Expiry, binding match, completion-token encryption and match, safe deserialization, pruning |
| `tests/Feature/Mcp/OAuth/OAuthCompleteControllerTest.php` | Real flow (authorize → signed approve/deny → complete): code with `state`/`iss`, code → `/oauth/token` with PKCE → `/mcp` 200, wrong verifier, wrong/missing token or cookie, array token, undecided, unknown/malformed/missing id, replay `410`, denied, expiry boundary, grant revoked / store uninstalled / resource moved, `no-store` and `no-referrer` |
| `tests/Feature/Internal/McpOAuthApprovalApiTest.php` | Show/approve/deny contracts, idempotency (identical `complete_url`), completion token issued per decision and encrypted, visibility, eligibility, boundaries, validation, signed-shop only, microseconds, 8 queries per approve, p50 < 30 ms / p95 < 60 ms |
| `tests/Feature/Database/*OAuth*`, `PassportUserIdUuidMigrationTest`, `PassportTimestampsMigrationTest`, `McpOAuthMigrationSafetyTest` | Schema, constraints, backfill, rollback guards |
| `tests/Feature/Performance/McpOAuthPendingPruneBenchmarkTest.php` | 20,000 rows: prune selects through `mcp_oauth_pending_expires_idx` with the natural planner, under 1 s |
| `tests/Unit/Mcp/ShopifyStoreDomainTest.php` | 17 input forms |
| `tests/Feature/Mcp/OAuth/McpOAuthGrantModelTest.php` | `active`/`connected` scopes and helpers |
| `tests/Feature/Mcp/OAuth/McpOAuthGrantRevokerTest.php` | Real flow + refresh: revoke cuts `/mcp`, refresh and unused codes; shop scoping; first revocation time kept; revoke-all includes never-completed grants; purge leaves no Passport rows; constant statements for 1 vs 50 grants |
| `tests/Feature/Internal/McpOAuthConnectionsApiTest.php` | `oauth_grants` contract, connected-only, ordering, `last_token_issued_at`, constant queries, revoke via `DELETE`, cross-shop `404`, static tokens unchanged |
| `tests/Feature/Internal/McpInternalApiTest.php` | Consent withdrawal revokes grants at the same microsecond; `counts.active_oauth_grants` |
| `tests/Feature/Mcp/OAuth/McpOAuthLifecycleTest.php` | Uninstall revokes at `uninstalled_at`; duplicate event; reinstall; purge through `TenantPurgeService` |
| `tests/Feature/Performance/McpOAuthRevocationBenchmarkTest.php` | 200 noise shops (~10,000 grants, 30,000 tokens): constant statements 1 vs 500 grants; every revoke/purge statement and the listing on indexes with the natural planner; listing p50 1.6 ms / p95 1.9 ms; typical-shop revoke p50 2.0 ms / p95 2.7 ms; 500-grant revoke p95 < 250 ms (measured ~48 ms); heap delta < 2 MB |

Backend suite on 2026-12-03: 808 passed.

A live run over HTTP against the development server (register → authorize → signed approve → complete → `/oauth/token` → `/mcp tools/list`) returned `201, 200, 200, 302, 200, 200`; completing without the cookie or with a wrong token returned `403`, and a replay returned `410`.

Live clients (2026-12-03):
- A coding agent on the same machine: register (loopback callback) → store page → Admin consent → Allow → token → tool calls.
- A cloud chat app through a public https tunnel: discovery (it also probes `/.well-known/openid-configuration`, which answers 404, and repeats discovery several times) → registration → store page → Admin consent → Allow → completion → `/oauth/token` → `server/discover`, `tools/list` and a `tools/call` recorded as `success` in the audit trail.

---

## 14. Planned Work

| Item | Notes |
|---|---|
| Never-completed grants | Harmless (not connected, not listed, revoked on withdrawal/uninstall) but kept forever; optional cleanup with pending pruning. Decide whether to drop the unused `oauth_access_token_id` |

---

## 15. Source References

| Behavior | Source |
|---|---|
| Discovery and registration routes | `vendor/laravel/mcp/src/Server/Registrar.php` (`oauthRoutes()`, `authorizationServerMetadata()`, `protectedResourceMetadata()`) |
| 401 header on `/mcp` | `vendor/laravel/mcp/src/Server/Middleware/AddWwwAuthenticateHeader.php` |
| Registration validation | `vendor/laravel/mcp/src/Server/Http/Controllers/OAuthRegisterController.php` |
| Authorization request validation | `vendor/league/oauth2-server/src/AuthorizationServer.php` (`validateAuthorizationRequest()`), `src/Grant/AuthCodeGrant.php` |
| Redirect URI matching | `vendor/league/oauth2-server/src/RedirectUriValidators/RedirectUriValidator.php` |
| Bearer validation attributes | `vendor/league/oauth2-server/src/AuthorizationValidators/BearerTokenValidator.php` |
| Passport route switch, lifetimes | `vendor/laravel/passport/src/Passport.php` (`ignoreRoutes()`, `tokensExpireIn()`, `refreshTokensExpireIn()`) |
| Auth code lifetime | `vendor/laravel/passport/src/PassportServiceProvider.php` (`buildAuthCodeGrant()`) |
| Client lookup | `vendor/laravel/passport/src/ClientRepository.php` (`findActive()`, memoized with `once()`) |
| Exceptions not reported | `vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/Handler.php` (`ShouldntReport`) |
| Code issuance; success redirect without `iss` | `vendor/league/oauth2-server/src/Grant/AuthCodeGrant.php` (`completeAuthorizationRequest()`) |
| Secret checked only for confidential clients | `vendor/league/oauth2-server/src/Grant/AbstractGrant.php` (`validateClient()`) |
| Passport model factories used by the revoker | `vendor/laravel/passport/src/Passport.php` (`token()`, `refreshToken()`, `authCode()`); tables in `Token.php`, `RefreshToken.php`, `AuthCode.php` |
| Subquery column and cast on a query | `vendor/laravel/framework/src/Illuminate/Database/Query/Builder.php` (`addSelect()`), `Eloquent/Builder.php` (`withCasts()` → model `mergeCasts()`) |
| PSR-7 response from the container | `vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php` (`registerPsrResponse()`) |
