# MCP Phase 5 (OAuth + Evals) — Progress & Resume Point

Working notes for Phase 5 branches (`mcp-oauth-evals`, `mcp-oauth-consent`, then `mcp-merchant-onboarding`, all cut from `ai-mcp-base`). Last updated 2026-12-03.
**Steps 16–35 merged (`5d23a07`); revocation R1–R11 + F1–F2 merged (`cd7f2f6`); consent screen G1–G8 merged (`aafea37`). Merchant onboarding M1–M12 + T1–T2 merged (`d24cbc0`; backend 808 passed; gateway 309 passed). Live OAuth verified from a local coding agent and from a cloud chat app through a public tunnel. Next: per-client OAuth rate limits (§7 item 5) or the eval suite (`McpEvalAgent`, 40–60 golden questions).**

---

## 1. Where Phase 5 Sits

MCP PRD §16 delivery plan: phases 1–4 are merged into `ai-mcp-base` (foundation, tools, resources/prompts/ops, Polaris UI incl. prompt library, commit `53a9bd2`). Phase 5 = Passport + `Mcp::oauthRoutes()`, embedded consent route, pending authorizations, OAuth end to end, eval suite (PRD §6 Journey 2, §15.4).

## 2. State of the Branch at Hand-off

- Backend suite: **580 passed, 0 failed** at the 2026-11-25 hand-off. OAuth + MCP migration subset on 2026-12-03: **62 passed** (223 assertions).
- Uncommitted. Nothing pushed.
- Dev database has: 5 Passport migrations, `mcp_oauth_grants` (+ `051941` alter), `000024` pending authorizations, `051942` Passport `user_id` → uuid.

### Kept from the earlier (pre-review) OAuth attempt
- `laravel/passport ^13`, `laravel/ai ^1` in `composer.json` / `composer.lock`
- 5 Passport migrations (`2026_11_25_051935` … `051939`) and `2026_11_25_051940_create_mcp_oauth_grants_table.php`
- `routes/ai.php`: `Mcp::oauthRoutes()` (discovery documents + client registration only)
- `AuthenticateMcp`: `resource_metadata` in the 401 `WWW-Authenticate` header
- `tests/Feature/Mcp/OAuth/OAuthDiscoveryTest.php`
- `docs/laravel-mcp/07_oauth_architecture.md`, `08_ai_evals_architecture.md` (to be rewritten at the end; currently name third-party clients, which C3 forbids)

## 3. Completed Steps

### Part A — made the earlier attempt safe
| Step | File | Result |
|---|---|---|
| 1 | `tests/Feature/Mcp/OAuth/OAuthTokenAudienceTest.php` | Test proving `Bearer oauth_<token id>` was accepted (got 200) |
| 2 | `app/Http/Middleware/AuthenticateMcp.php` | `oauth_` shortcut removed; non-static bearers accepted only via `ResourceServer::validateAuthenticatedRequest()` |
| 3 | `app/Http/Controllers/Internal/McpOAuthApprovalController.php` | Deleted (minted codes outside Passport, no PKCE, fake staff id, no route) |
| 4 | `tests/Feature/Internal/McpOAuthApprovalApiTest.php` | Deleted (tested the removed design) |
| 5 | `app/Models/McpOAuthGrant.php` | Pint formatting only |

Deleted files were backed up to the session scratchpad (`…/scratchpad/removed/`), which may already be cleared.

### Part B — PRD Journey 2, done so far
| Step | File | Result |
|---|---|---|
| 6 | `tests/Feature/Database/McpOAuthPendingAuthorizationsMigrationTest.php` | 13 schema tests |
| 7 | `database/migrations/2026_11_25_000024_create_mcp_oauth_pending_authorizations_table.php` | Table + status CHECK + `(status, expires_at)` index; migrate → rollback → migrate verified |
| 7b | same test file | `ksort` before strict compare (Postgres returns columns in any order) |
| 8 | `tests/Feature/Mcp/OAuth/McpOAuthPendingAuthorizationModelTest.php` | 7 model tests |
| 9 | `app/Enums/OAuthPendingStatus.php` | `pending`, `approved`, `denied`, `completed` (matches CHECK) |
| 10 | `app/Models/McpOAuthPendingAuthorization.php` | Encrypted `auth_request`, enum status (default pending), `isExpired()` (≥ boundary), `isPendingAndValid()`, `awaitingApproval()` scope, `shop()` |
| 11 | `tests/Feature/Database/McpOAuthGrantsMigrationTest.php` | 8 schema tests: `oauth_access_token_id` nullable + no unique; `resource`; `pending_authorization_id`; FK cascade; `(shop_id, revoked_at)` index |
| 12 | `database/migrations/2026_11_25_051941_alter_mcp_oauth_grants_for_grant_identity.php` | Alter migration (named `051941`, not the planned `000025`) |
| 13 | `app/Models/McpOAuthGrant.php` | `resource`, `pending_authorization_id`, `pendingAuthorization()` |
| 13a | `tests/Feature/Database/PassportUserIdUuidMigrationTest.php` | Unplanned step: 3 tests (uuid type, nullability, indexes kept) |
| 13b | `database/migrations/2026_11_25_051942_alter_passport_user_ids_to_uuid.php` | `oauth_auth_codes`, `oauth_access_tokens`, `oauth_device_codes` `user_id` → uuid (grant id is the OAuth user id) |
| 14 | `tests/Feature/Mcp/OAuth/OAuthAuthorizeControllerTest.php` | 7 tests: pending stored encrypted, PKCE S256, RFC 8707 resource, unknown client/redirect, admin approval URL, inactive shop, expired pending |
| 15 | `app/Http/Controllers/Mcp/OAuthAuthorizeController.php` + `routes/ai.php` | `GET/POST /oauth/authorize` (route names `passport.authorizations.authorize/approve`) |

## 4. Review Findings (2026-12-03) — fix before Step 16

Fix in order: all High, then Medium, then Low. Each fix is still one file per step.

### High — done 2026-12-03 (suite 638 passed; Pint clean; migrate → rollback → migrate verified)
| # | Finding | Fix |
|---|---|---|
| H1 | No Passport configuration: default token lifetime is 1 year | **Done.** `AppServiceProvider::boot()`: access 1h, refresh 30d. Auth codes already 10 min (hard-coded `PT10M`, `PassportServiceProvider.php:194`). Test: `PassportLifetimesTest` |
| H2 | Authorization session swap: attacker starts a flow with a legitimate client and sends the merchant the admin link; approval delivers the code to the attacker's client session | **Done (bind side).** `051944` adds `browser_binding_hash char(64) null`; `show()` sets `mcp_oauth_browser` cookie (64 alnum, HttpOnly, SameSite=Lax, path `/oauth`, 10 min, Secure on https/production, reused across concurrent flows) and stores SHA-256 only; `matchesBrowserBinding()` fails closed on null. **Step 19 must call it** before issuing the code |
| H3 | `config/mcp.php` lacked `public_url`, `authorization_server`, `redirect_domains`, `shopify_app_handle`. Resource check fell back to Host-derived `url('/mcp')`; handle defaulted to unverified `product-analytics`. (Correction: `redirect_domains` was not empty — `laravel/mcp` merges its default `['*']`, so DCR accepted any redirect host) | **Done.** Keys added (`MCP_PUBLIC_URL` default `APP_URL/mcp`, `MCP_AUTHORIZATION_SERVER`, `MCP_OAUTH_REDIRECT_DOMAINS` default empty (deny all), `MCP_OAUTH_CUSTOM_SCHEMES`, `SHOPIFY_APP_HANDLE`); controller fails closed when `public_url`/handle missing. Local handle `product-analytics-19` (from the Admin URL). Redirect allow-list decided: placeholder `https://connector.example,http://localhost` locally; **real client callback hosts must be set before production**. Test: `McpOAuthConfigTest` |
| H4 | Middleware found grant by `oauth_access_token_id`; refresh issues a new token id → 401 after first refresh | **Done (Steps 20–21 pulled forward).** Grant resolved by `oauth_user_id` (uuid); requires `mcp:use` scope, active grant, token client = grant client, grant resource = `mcp.public_url`. Tests mint real RS256 tokens with Passport keys (8 rejection cases + refresh case) |
| H6 | Approval URL lacked the `/app` prefix: Admin loads `application_url` + path after the handle, and gateway routes live under `/app/…` → merchant would get 404 | **Done.** `https://admin.shopify.com/store/{store}/apps/{handle}/app/mcp/authorize?request={id}`. PRD §6 Journey 2 step 4 (local, gitignored) still shows the old path |
| H5 | Approve/complete race can create two grants per pending | **DB half done:** `051943` unique `mcp_oauth_grants_pending_authorization_unique`. **Open:** conditional `WHERE status = 'pending'` transition (or `lockForUpdate`) in Steps 16–19 |

### Medium — done 2026-12-03 (suite 672 passed; Pint clean)
| # | Finding | Fix |
|---|---|---|
| M1 | `GET /oauth/authorize` writes a row per call, unthrottled; no prune of expired pending rows; `/oauth/register` unthrottled (PRD §12.5) | **Done.** Named limiter `mcp-oauth` (`AppServiceProvider`): register 10/min, authorize (GET+POST) 30/min, other OAuth/discovery 60/min, per IP. `McpOAuthPendingAuthorization` is `MassPrunable` (expired > 24h ago); daily `model:prune` in `routes/console.php`. Tests: `OAuthRoutesTest`, model test, `ScheduledPruningTest` |
| M2 | Passport's own `DELETE oauth/authorize`, `oauth/device/*`, `oauth/token/refresh` still registered; our GET route wins only by registration order | **Done.** `Passport::ignoreRoutes()` in `AppServiceProvider::register()`; `POST /oauth/token` re-registered as `passport.token` (Passport `AccessTokenController@issueToken`). Only `GET/POST oauth/authorize`, `POST oauth/register`, `POST oauth/token` remain (device route → 404) |
| M3 | `(string) $request->query('resource')` with `resource[]=x` → array-to-string 500 | **Done.** `is_string` guard; array resource → `invalid_target` redirect |
| M4 | Shop domain normalization misses `https://x.myshopify.com/`, `admin.shopify.com/store/x` | **Done.** `App\Support\ShopifyStoreDomain::fromInput()` accepts slug, myshopify domain/URL, trailing dot, `admin.shopify.com/store/{slug}`; rejects custom domains, look-alikes, credentials, bad characters, > 63 chars. Unit test: `tests/Unit/Mcp/ShopifyStoreDomainTest.php` |
| M5 | Failed `submit()` redirects back to GET → new pending row each attempt, old one orphaned, errors never rendered | **Done.** Malformed input re-renders the same pending request (422, escaped value + error); JSON clients get 422 validation errors; no new pending row |
| M6 | "Store not found" reveals installed shops | **Done.** Every well-formed store gets the same Admin redirect; no shop lookup in `submit()` |
| M7 | PKCE / `invalid_target` errors return JSON 400 after redirect URI is already validated | **Done** for our own checks (non-S256 PKCE → `invalid_request`, resource → `invalid_target`) with `state` and `iss` (`mcp.authorization_server` ?? `url('/')`, same as discovery issuer). League's own errors without a redirect (e.g. missing `code_challenge` for public clients) stay 400 JSON — League decides when the redirect URI is trusted |

### Low / conventions — done 2026-12-03 (suite 697 passed; Pint clean; migrate → rollback → migrate verified)
| # | Finding | Fix |
|---|---|---|
| L1 | OAuth branch catches every `Throwable` (DB outage → 401); no `mcp:use` scope check; no token client = grant client check; 3 queries per request, no cache | **Done.** Only `OAuthServerException` → 401; any other failure (e.g. database outage) surfaces as an error. Scope/client checks landed with H4. No principal cache for OAuth on purpose (PRD: revocation effective on next request); 3 indexed queries per request |
| L2 | `unauthorized()` builds root `resource_metadata` URL (resource `http://host`, not `/mcp`); runtime header is overwritten to `…/oauth-protected-resource/mcp` elsewhere | **Done.** `unauthorized()` uses the same nested URL as `laravel/mcp` (`/.well-known/oauth-protected-resource/{path}`). On `/mcp` the package's `AddWwwAuthenticateHeader` still replaces the header and drops `error="invalid_token"` (accepted; package behavior) |
| L3 | Published Passport migrations lack `declare(strict_types=1)`; `expires_at` is `dateTime`, not `timestampTz(6)` | **Done.** `declare(strict_types=1)` added to the 5 published Passport migrations; `051946` converts all 10 Passport timestamp columns to `timestamptz(6)` (`USING … AT TIME ZONE 'UTC'`, reversible) |
| L4 | `051941` adds `resource NOT NULL` without default (fails on non-empty table); its `down()` fails with null token ids; `051942` `down()` zeroes `user_id`; no index on `oauth_access_token_id` | **Done.** `051941` now adds `resource` nullable, backfills `mcp.public_url`, then sets NOT NULL; its `down()` refuses while grants have null token ids. `051942` `down()` refuses while any `user_id` is set (no more zeroing). Token-id index unnecessary since H4. Test: `McpOAuthMigrationSafetyTest` |
| L5 | Step 18 must `unserialize` `auth_request` with an explicit `allowed_classes` list | **Done (helper).** `McpOAuthPendingAuthorization::authorizationRequest()` unserializes with `allowed_classes` = League `AuthorizationRequest`, Passport Bridge `Client`, `Scope`; wraps `TypeError` from typed properties; rejects incomplete classes, scalars, garbage. **Step 19 must use it** |
| L7 | Prune query (`expires_at < now - 24h`) cannot use the `(status, expires_at)` index → seq scan (`EXPLAIN ANALYZE` 2026-12-03, near-empty table) | **Done.** `051945` index `mcp_oauth_pending_expires_idx`. Benchmark (`tests/Feature/Performance/McpOAuthPendingPruneBenchmarkTest.php`, 20,000 rows, 200 stale, natural planner): index scan, no seq scan, prune < 1 s |
| L6 | DCR `client_name` is self-asserted | **Done (Laravel side).** Control, format and bidi characters (`\p{Cc}`, `\p{Cf}`, e.g. U+202E) stripped from `client_name`; empty → redirect host. **Done (gateway, G3):** consent screen shows the redirect host in a warning banner |

### Recommendation applied (2026-12-03)
- League errors raised without a redirect (missing `code_challenge`, missing `response_type`, unsupported response type) are now redirected to the client **only** after `App\Mcp\Support\OAuthErrorRedirect` re-verifies the client is active and the redirect URI is registered (League `RedirectUriValidator`; single registered URI when omitted). `invalid_client` never redirects. `unsupported_grant_type` is reported as `unsupported_response_type` (RFC 6749 §4.1.2.1).

### Docs
- `07_oauth_architecture.md` describes the old design (token-id unique key, `/app/mcp/authorize?auth_request_id=`, approve issues code) and names third-party clients (C3).
- `08_ai_evals_architecture.md` vs PRD §15.4: `tool_called` (single) vs `tools_called[]` + `answer_values{}`; 20+ vs 40–60 questions; exact vs rounding-tolerance parity; CI wording vs C8 (no CI); names models (C3).

## 5. Remaining Plan (one file per step; test before code)

| Step | File / area | Purpose |
|---|---|---|
| ~~16–22~~ | Internal approve/deny API | **Done.** Test `tests/Feature/Internal/McpOAuthApprovalApiTest.php` (30 tests); `McpOAuthDecisionRequest` → `McpOAuthDecisionData`; `App\Mcp\Exceptions\McpOAuthDecisionException` (self-rendering, `ShouldntReport`); `App\Mcp\Support\McpOAuthApprovalService` (visibility, idempotent same-shop repeat, lock + re-check, eligibility); `McpOAuthPendingResource`; `Internal\McpOAuthApprovalController`; routes `GET internal/v1/mcp/oauth/pending/{id}`, `POST …/approve`, `POST …/deny`. `complete_url` = `(mcp.authorization_server ?: app.url)/oauth/authorize/complete?request={id}` |
| ~~23~~ | `docs/laravel-mcp/07_oauth_architecture.md` | **Done.** Full rewrite to current design; no third-party names (C3) |
| ~~24–30~~ | Completion token | **Done.** Cookie alone let the initiating attacker's browser finish a flow the merchant approved. Approve/deny now issue a 64-char token (encrypted column `completion_token`, migration `051947`, `matchesCompletionToken()` constant-time, fails closed); `complete_url` = `…/oauth/authorize/complete?request={id}&token={token}`; same token on idempotent repeat |
| ~~31–34~~ | Complete endpoint | **Done.** `tests/Feature/Mcp/OAuth/OAuthCompleteControllerTest.php` (18 tests incl. code → `/oauth/token` with PKCE → `/mcp` 200); `App\Mcp\Support\McpOAuthCompletionService` (cookie + token, lock, completed, League `completeAuthorizationRequest()` with grant id as user, `iss` appended; denied/expired/revoked grant/inactive shop/moved resource → `access_denied` and grant revoked); `App\Http\Controllers\Mcp\OAuthCompleteController` (HTML error pages, `no-store`, `no-referrer`); route `GET /oauth/authorize/complete` (`mcp.oauth.complete`). Also: `OAuthErrorRedirect::issuer()`, `OAuthRoutesTest` route list |
| ~~35~~ | `docs/laravel-mcp/07_oauth_architecture.md` | **Done.** §7.2 two proofs, §8.6 token in `complete_url`, new §8.7 completion, §10/§11/§12/§13/§14 updated |
| ~~open~~ | Approved but never completed | **Resolved by R1–R4**: `activated_at` set at completion; only connected grants authenticate, list or count |
| ~~20–21~~ | Middleware | Done as H4 |
| ~~22~~ | Passport routes | Done as M2 |
| ~~R1–R11~~ | Revocation | **Done 2026-12-03** (TDD pairs; table below) |
| ~~26–29~~ | Gateway | **Done as G1–G8** (table below) |
| ~~30~~ | End-to-end test | **Done**: automated in `OAuthCompleteControllerTest` / `McpOAuthGrantRevokerTest`; live in the development store (G3, G6) |
| 31+ | Evals | `McpEvalAgent` harness, fixture store, 40–60 golden questions, `::fake()` unit tests; excluded from default test run |
| last | Docs | Rewrite `07`/`08` (no third-party/model names, C3); add the missing prompt-library section to `06_polaris_ui_architecture.md`; feature explainer |

### Revocation pairs (2026-12-03)

| Pair | Test | Code | Result |
|---|---|---|---|
| R1 | `McpOAuthGrantsMigrationTest` | migration `051948` `activated_at timestamptz(6)` + backfill (`EXISTS` access token) | Column, precision, backfill |
| R2 | `McpOAuthGrantModelTest` | `McpOAuthGrant` cast, `isConnected()`, `scopeConnected()` | |
| R3 | `OAuthCompleteControllerTest` | `McpOAuthCompletionService` sets `activated_at` on success | Refused/never completed stay null |
| R4 | `OAuthTokenAudienceTest` | `AuthenticateMcp` uses `connected()` | "never activated" → 401 |
| R5 | `McpOAuthGrantRevokerTest` (9) | `App\Mcp\Support\McpOAuthGrantRevoker` (`revoke`, `revokeAllForShop`, `purgeForShop`; set-based, 4 statements) | Real flow + refresh; `/mcp` 401, refresh/unused code `invalid_grant` |
| R6 | `McpOAuthConnectionsApiTest` (6) | `McpOAuthGrantResource`; `McpTokenController` `index` adds `oauth_grants` (subquery `last_token_issued_at`), `destroy` falls back to grant revoke | `redirect_host` dropped (pending row is pruned; `client_name` falls back to host) |
| R7 | `McpInternalApiTest` | `McpConsentController::withdraw` → `revokeAllForShop` in same transaction | Same microsecond as `withdrawn_at` |
| R7b | `McpInternalApiTest` | `status()` `counts.active_oauth_grants` = connected grants (was hard-coded 0) | |
| R8 | `McpOAuthLifecycleTest` | `RevokeMcpConnectionsOnTenantDeactivated` → `revokeAllForShop`; precision test resolves listener from container | Revoked at `uninstalled_at`; idempotent; reinstall stays revoked |
| R9 | `McpOAuthLifecycleTest` | new `PurgeMcpOAuthOnTenantPurge`; `EventListenerRegistrationTest` pins exact listener sets | No orphaned Passport rows |
| R10 | `McpOAuthRevocationBenchmarkTest` (9) | — | Listing p50 1.6 / p95 1.9 ms; typical revoke p50 2.0 / p95 2.7 ms; 500 grants p95 ~48 ms; heap < 2 MB |
| R10b | (R10) | Revoker: no `revoked = false` filter on auth codes | Filter made the planner seq-scan `oauth_auth_codes`; now `user_id` index |
| R11 | — | doc 07 (§4.2, §8.7, §9, §10.2, §10.4, new §11, §12–§15), this file | |

Follow-ups: **F1 done** — migration `051949` `mcp_oauth_pending_shop_idx (shop_id)`; **F2 done** — daily `passport:purge` in `routes/console.php` (`ScheduledPruningTest`). Still open: never-completed grants kept forever (harmless); `oauth_access_token_id` unused.

### Consent screen pairs (branch `mcp-oauth-consent`, 2026-12-03)

| Step | Test | Code | Result |
|---|---|---|---|
| 0 | — | — | shopify.dev: App Bridge `open(url, "_top")` leaves Admin (Navigation API); `s-button` click event, tones `auto/neutral/critical`; `s-badge` tones incl. `caution`. Admin deep link path mapping not documented → verified live |
| G1 | `features/mcp/mcpOAuthClient.server.test.ts` (8) | `features/mcp/mcpOAuthClient.server.ts` | Pending/approve/deny calls; UUID guard; completion-URL check |
| G2 | `routes/app.mcp_.authorize.server.test.ts` (11) | `routes/app.mcp_.authorize.server.ts` | Page states; approve/deny/grant_consent; merchant errors |
| G3 | — | `routes/app.mcp_.authorize.tsx` | Consent UI; redirect-host warning; inline data-sharing grant; top-window redirect. Live: Admin deep link loads, Allow → code + state + iss → token → `/mcp` 200 (6 tools) |
| G4 | `features/mcp/mcpClient.server.test.ts` | `features/mcp/mcpClient.server.ts` | `McpOAuthGrant`; `oauth_grants` defaults to `[]` |
| G5 | `routes/app.mcp.test.ts` | `routes/app.mcp.server.ts` + new `features/mcp/mcpErrors.server.ts` (shared with G2) | `oauthGrants`; `revoke_oauth_grant` |
| G6 | — | `routes/app.mcp.tsx` | Connected AI clients table, disconnect modal, counts, checklist, withdraw text. Live: revoke → grant + Passport rows revoked, old token 401, refresh `invalid_grant` |
| G7 | — | `docs/laravel-mcp/06_polaris_ui_architecture.md` | §2.4, new §3 consent screen, new §4 prompt library, §5/§6 updated |
| G8 | — | doc 07 §8.1/§14, this file | |

### Merchant onboarding (branch `mcp-merchant-onboarding`, 2026-12-03)

Goal: merchants who are not developers can connect an AI app without help.

| Step | Test | Code | Result |
|---|---|---|---|
| M1 | `tests/Feature/Mcp/OAuth/OAuthAuthorizeControllerTest.php` (+5, 7 cases) | `app/Http/Controllers/Mcp/OAuthAuthorizeController.php` | Store page in plain language with inline styles; `mcp_oauth_store` cookie remembers the store and pre-fills it; invalid cookie values ignored. Live probe on localhost |
| M2 | — | `shopify-app/app/routes/app.mcp.tsx` | Connected AI apps first; numbered "How to connect" steps; tokens and JSON config in collapsed "Advanced: developer setup" |
| M3 | — | `shopify-app/app/routes/app.mcp_.help.tsx` (new) | `/app/mcp/help`: steps, troubleshooting per real message, what an AI app can and cannot do |
| M4 | — | `shopify-app/app/routes/app.mcp_.authorize.tsx` (+ `.server.ts` 410 text) | "AI app" wording; help link on every error state |
| M5 | — | `docs/mcp-directory-listing.md` (new) (+ wording in `app.mcp_.prompts.tsx`, `app.mcp.server.ts`) | Readiness checklist for connector directories; found per-IP OAuth limits (§7 item 5) |
| M6 | — | `docs/laravel-mcp/06_polaris_ui_architecture.md`, this file | Route table, page order, §2.3–2.5, §3.1 store page + cookie, §3.3 help links, new §5 help page, verification |
| M7 | `OAuthAuthorizeControllerTest.php` (+1) | `OAuthAuthorizeController.php` | Label "Your store's Shopify address"; display-name input (inner spaces) gets its own message. Found live: a merchant typed the settings display name |
| M8 | `features/mcp/aiAppSetup.test.ts` (11) | `features/mcp/aiAppSetup.ts` (new) | Per-app setup data: options, steps, copy values, generated commands, `reach`, `needsPublicLink`, `shellQuote`. Steps checked against each maker's docs; one editor left out (docs unverifiable) |
| M9 | — | `routes/app.mcp.tsx` | "Which AI app do you use?" picker; steps from M8 |
| M10 | — | `routes/app.mcp_.help.tsx` | One section per app; display-name and public-link troubleshooting; "Shopify address" wording |
| M10b | — | `features/mcp/AiAppSteps.tsx` (new) + both pages | Shared steps component; duplicate markup removed |
| M11 | `OAuthAuthorizeControllerTest.php` (resource cases) | `OAuthAuthorizeController.php` | Missing `resource` key defaults to `mcp.public_url`; empty, wrong and array values still `invalid_target`. Live probe: 200 / 302 / 302 |
| M12 | — | doc 06 §2.5, §3.1, §5, §7; doc 07 §2, §7.2–7.3; `docs/mcp-directory-listing.md`; this file | Docs for M7–M11 |
| T1 | `tests/Feature/Infrastructure/TrustedProxiesTest.php` (4) | `config/trustedproxy.php` (new) | `TRUSTED_PROXIES` read by Laravel's global `TrustProxies`; none trusted by default |
| T2 | `tests/Feature/Infrastructure/HttpsUrlSchemeTest.php` (2) | `AppServiceProvider` | `URL::forceHttps()` when `APP_URL` is https: tunnels without `X-Forwarded-Proto` still give https OAuth URLs |
| T3 | — | `phpunit.xml` | Pins `APP_URL`, `MCP_PUBLIC_URL`, `MCP_OAUTH_REDIRECT_DOMAINS`, `TRUSTED_PROXIES` so local `.env` changes cannot reach tests |
| T4 | — | doc 07 §3.1.1, §6, §13; `docs/mcp-directory-listing.md` §2–3; `backend/.env.example`; doc 08 (generic provider wording); this file | Docs for T1–T3, live callback forms, live client results |

Decision 2026-12-03 (C3): AI app names are allowed only in merchant-facing strings in `features/mcp/aiAppSetup.ts` and its test; comments, docs and commits stay generic.

## 6. Verified Facts (C1) to Reuse

- `Mcp::oauthRoutes()` — `vendor/laravel/mcp/src/Server/Registrar.php:128`: only `/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`, nested variants, and `POST oauth/register`.
- Passport `AuthorizationController::authorize` needs a logged-in user (`AuthorizationController.php:78`, throws at `:168`) → cannot be used as-is; build our own authorize controller.
- League `AuthorizationServer::validateAuthorizationRequest()` (`AuthorizationServer.php:114`) and `completeAuthorizationRequest()` (`:132`) keep PKCE/state and produce Passport-compatible encrypted codes.
- `BearerTokenValidator` sets `oauth_access_token_id` (jti), `oauth_client_id` (aud[0]), `oauth_user_id` (sub), `oauth_scopes`.
- `Laravel\Passport\Events\AccessTokenCreated(tokenId, userId, clientId)` — hook to record the last issued token on the grant.
- Eloquent `encrypted` cast uses `encrypt($value, false)` (`HasAttributes.php:1473`).
- Passport model factories `Passport::token()`, `refreshToken()`, `authCode()` (`vendor/laravel/passport/src/Passport.php:467-600`); Passport rows link to grants only via `user_id` (no FK), so shop cascade does not remove them.
- Query-builder `update()` / `where()` with Carbon drops microseconds (grammar format `Y-m-d H:i:s`); MCP models use `StoresMicrosecondTimestamps::microsecondTimestamp()`.

## 7. Open Items Outside Phase 5

0. Ingestion exceptions (`InactiveShop`, `UnknownShop`, …) are reported to the error log on every occurrence (`shouldReport` true); consider `ShouldntReport` (separate step).
0. Passport `ClientRepository::find()` memoizes with `once()` for the process lifetime; harmless under per-request processes, but a long-lived worker could see a revoked client as active.

1. Dev data: one active consent and older tokens carry the fake `gid://shopify/Staff/1` (withdraw + re-authorize from the UI to replace).
2. Dashboard loaders never pass the store timezone, so dashboard "today" uses UTC (possible existing bug; not changed).
3. `MCP_PUBLIC_URL` is required in root `.env` and `shopify-app/.env` (compose fails fast without it); local value `http://localhost:8000/mcp`.
4. `backend/vendor/` is shared across branches; run `docker compose exec backend composer install` after switching branches.
5. OAuth rate limits are per IP (`AppServiceProvider`, limiter `mcp-oauth`: register 10/min, token 60/min). A directory-listed AI app calls from shared server addresses for every merchant, so key `/oauth/token` and `/oauth/register` by `client_id` before applying for any listing (`docs/mcp-directory-listing.md` §4).
6. Cloud-connected chat apps cannot reach a local link; testing them needs a public https tunnel (doc 07 §3.1.1). Quick tunnels from one provider returned `429` on this machine; an SSH tunnel provider without `X-Forwarded-Proto` works since T2. The local `backend/.env` may still point at such a tunnel; restore `APP_URL`, `MCP_PUBLIC_URL`, `MCP_OAUTH_REDIRECT_DOMAINS` and remove `TRUSTED_PROXIES` when done.
