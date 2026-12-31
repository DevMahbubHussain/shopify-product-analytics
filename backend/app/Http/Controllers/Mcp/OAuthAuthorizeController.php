<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\Support\OAuthErrorRedirect;
use App\Models\McpOAuthPendingAuthorization;
use App\Support\ShopifyStoreDomain;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueOAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class OAuthAuthorizeController extends Controller
{
    use ConvertsPsrResponses;

    private const int PENDING_TTL_MINUTES = 10;

    public const string BROWSER_BINDING_COOKIE = 'mcp_oauth_browser';

    private const int BROWSER_BINDING_LENGTH = 64;

    public const string STORE_COOKIE = 'mcp_oauth_store';

    private const int STORE_COOKIE_DAYS = 365;

    private const int STORE_INPUT_MAX_LENGTH = 255;

    private const string INVALID_STORE_MESSAGE = 'We could not recognize that store. Enter its Shopify address, for example my-store or my-store.myshopify.com, or paste a link from your Shopify admin.';

    private const string DISPLAY_NAME_MESSAGE = 'That looks like your store\'s display name. Enter its Shopify address instead, for example my-store. You can see it in your browser\'s address bar in Shopify admin: admin.shopify.com/store/my-store.';

    public function __construct(
        private readonly AuthorizationServer $server,
        private readonly OAuthErrorRedirect $errors,
    ) {}

    public function show(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
    ): Response {
        try {
            $authRequest = $this->server->validateAuthorizationRequest($psrRequest);
        } catch (LeagueOAuthServerException $exception) {
            if ($exception->hasRedirect()) {
                return $this->convertResponse($exception->generateHttpResponse($psrResponse));
            }

            $redirect = $this->errors->forRejectedRequest($request, $exception);

            if ($redirect !== null) {
                return $redirect;
            }

            return response()->json([
                'error' => $exception->getErrorType(),
                'error_description' => $exception->getHint() ?? $exception->getMessage(),
            ], 400);
        }

        if ($authRequest->getCodeChallenge() === null || $authRequest->getCodeChallengeMethod() !== 'S256') {
            return $this->errors->forAuthorizationRequest($authRequest, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }

        $expectedResource = rtrim($this->requiredConfig('mcp.public_url'), '/');
        $resource = $request->query->has('resource') ? $request->query('resource') : $expectedResource;

        if (! is_string($resource) || rtrim($resource, '/') !== $expectedResource) {
            return $this->errors->forAuthorizationRequest($authRequest, 'invalid_target', 'A valid resource matching the MCP endpoint is required.');
        }

        $pending = McpOAuthPendingAuthorization::query()->create([
            'client_id' => $authRequest->getClient()->getIdentifier(),
            'client_name' => $this->displayableClientName($authRequest->getClient()->getName(), $redirectHost = $this->redirectHost($authRequest)),
            'redirect_host' => $redirectHost,
            'auth_request' => serialize($authRequest),
            'resource' => $expectedResource,
            'browser_binding_hash' => hash('sha256', $browserBinding = $this->browserBinding($request)),
            'expires_at' => CarbonImmutable::now()->addMinutes(self::PENDING_TTL_MINUTES),
        ]);

        return $this->shopPromptResponse($pending, $this->rememberedStore($request))
            ->withCookie($this->browserBindingCookie($request, $browserBinding));
    }

    public function submit(Request $request): RedirectResponse|Response
    {
        $pendingId = $request->input('pending_id');

        /** @var McpOAuthPendingAuthorization|null $pending */
        $pending = is_string($pendingId) && Str::isUuid($pendingId)
            ? McpOAuthPendingAuthorization::query()->find($pendingId)
            : null;

        if ($pending === null || ! $pending->isPendingAndValid()) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'Authorization request is missing, expired, or no longer pending.',
            ], 400);
        }

        $input = $request->input('shop_domain');
        $store = $this->storeFrom($input);

        if ($store === null) {
            $message = $this->invalidStoreMessage($input);

            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['shop_domain' => [$message]]);
            }

            return $this->shopPromptResponse($pending, is_string($input) ? $input : '', $message, 422);
        }

        return redirect()->away($this->approvalUrl($store, $pending))
            ->withCookie($this->storeCookie($request, $store));
    }

    private function storeFrom(mixed $input): ?ShopifyStoreDomain
    {
        return is_string($input) && mb_strlen($input) <= self::STORE_INPUT_MAX_LENGTH
            ? ShopifyStoreDomain::fromInput($input)
            : null;
    }

    /**
     * Shopify settings label the display name "Store name", so a value with inner spaces is almost always that.
     */
    private function invalidStoreMessage(mixed $input): string
    {
        return is_string($input) && preg_match('/\S\s+\S/u', $input) === 1
            ? self::DISPLAY_NAME_MESSAGE
            : self::INVALID_STORE_MESSAGE;
    }

    private function rememberedStore(Request $request): string
    {
        return $this->storeFrom($request->cookie(self::STORE_COOKIE))?->storeSlug ?? '';
    }

    /**
     * Pre-fills the store on later connections from this browser; it never decides where approval happens.
     */
    private function storeCookie(Request $request, ShopifyStoreDomain $store): Cookie
    {
        return Cookie::create(
            name: self::STORE_COOKIE,
            value: $store->storeSlug,
            expire: CarbonImmutable::now()->addDays(self::STORE_COOKIE_DAYS),
            path: '/oauth',
            secure: $request->isSecure() || app()->isProduction(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private function redirectHost(AuthorizationRequestInterface $authRequest): string
    {
        return mb_substr((string) (parse_url(OAuthErrorRedirect::redirectUriOf($authRequest), PHP_URL_HOST) ?: ''), 0, 255);
    }

    /**
     * Client names are self-asserted at registration: strip control, format and bidi characters that could disguise them.
     */
    private function displayableClientName(string $name, string $redirectHost): string
    {
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name));

        return mb_substr($clean !== '' ? $clean : $redirectHost, 0, 100);
    }

    private function browserBinding(Request $request): string
    {
        $existing = $request->cookie(self::BROWSER_BINDING_COOKIE);

        return is_string($existing) && strlen($existing) === self::BROWSER_BINDING_LENGTH && ctype_alnum($existing)
            ? $existing
            : Str::random(self::BROWSER_BINDING_LENGTH);
    }

    private function browserBindingCookie(Request $request, string $binding): Cookie
    {
        return Cookie::create(
            name: self::BROWSER_BINDING_COOKIE,
            value: $binding,
            expire: CarbonImmutable::now()->addMinutes(self::PENDING_TTL_MINUTES),
            path: '/oauth',
            secure: $request->isSecure() || app()->isProduction(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private function requiredConfig(string $key): string
    {
        $value = config($key);

        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Configuration [{$key}] is not set.");
        }

        return $value;
    }

    /**
     * Every well-formed store gets the same redirect, so the response never reveals which stores are installed.
     */
    private function approvalUrl(ShopifyStoreDomain $store, McpOAuthPendingAuthorization $pending): string
    {
        return sprintf(
            'https://admin.shopify.com/store/%s/apps/%s/app/mcp/authorize?request=%s',
            rawurlencode($store->storeSlug),
            rawurlencode($this->requiredConfig('mcp.shopify_app_handle')),
            rawurlencode($pending->id),
        );
    }

    private function shopPromptResponse(
        McpOAuthPendingAuthorization $pending,
        string $shopDomain = '',
        ?string $error = null,
        int $status = 200,
    ): Response {
        $action = e(url('/oauth/authorize'));
        $token = e((string) csrf_token());
        $pendingId = e($pending->id);
        $clientName = e($pending->client_name);
        $value = e($shopDomain);
        $errorHtml = $error === null ? '' : '<p id="shop_domain_error" class="error" role="alert">'.e($error).'</p>';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect your store</title>
    <style>
        body { margin: 0; background: #f1f1f1; color: #303030; font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        main { box-sizing: border-box; max-width: 440px; margin: 48px auto; padding: 24px; background: #fff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0, 0, 0, .12); }
        h1 { margin: 0 0 8px; font-size: 20px; }
        p { margin: 0 0 16px; color: #616161; }
        label { display: block; margin-bottom: 4px; font-weight: 600; }
        input[type="text"] { box-sizing: border-box; width: 100%; padding: 10px 12px; font-size: 16px; border: 1px solid #8a8a8a; border-radius: 8px; }
        .hint { margin: 6px 0 0; font-size: 13px; }
        .error { margin: 8px 0 0; color: #8e0b21; }
        button { width: 100%; margin-top: 20px; padding: 12px; font-size: 16px; font-weight: 600; color: #fff; background: #303030; border: 0; border-radius: 8px; cursor: pointer; }
        @media (max-width: 480px) { main { margin: 0; min-height: 100vh; border-radius: 0; box-shadow: none; } }
    </style>
</head>
<body>
    <main>
        <h1>Connect {$clientName} to your store</h1>
        <p>Next, your Shopify admin opens so you can review and allow the connection.</p>
        <form method="POST" action="{$action}">
            <input type="hidden" name="_token" value="{$token}">
            <input type="hidden" name="pending_id" value="{$pendingId}">
            <label for="shop_domain">Your store's Shopify address</label>
            <input id="shop_domain" type="text" name="shop_domain" value="{$value}" placeholder="my-store" aria-describedby="shop_domain_hint" autocapitalize="none" autocomplete="off" spellcheck="false" autofocus required>
            <p id="shop_domain_hint" class="hint">Find it in your browser's address bar in Shopify admin: admin.shopify.com/store/<strong>my-store</strong>. Enter my-store, or paste the whole link.</p>
            {$errorHtml}
            <button type="submit">Continue</button>
        </form>
    </main>
</body>
</html>
HTML;

        return response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
