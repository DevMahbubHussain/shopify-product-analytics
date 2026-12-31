<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Platform;
use App\Jobs\TouchMcpTokenLastUsed;
use App\Mcp\Support\McpPrincipal;
use App\Mcp\Support\McpTokenService;
use App\Models\McpOAuthGrant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Token;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateMcp
{
    private const CACHE_TTL_SECONDS = 60;

    private const LAST_USED_DEBOUNCE_SECONDS = 300; // 5 minutes

    private const MAX_FAILED_ATTEMPTS = 60;

    private const FAILED_DECAY_SECONDS = 60;

    public function __construct(
        private readonly McpTokenService $tokenService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $authHeader = (string) $request->header('Authorization', '');

        if (! preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            return $this->unauthorized($request, 'Missing or malformed Authorization header. Expected Bearer token.');
        }

        $plaintextToken = trim($matches[1]);

        if ($plaintextToken === '') {
            return $this->unauthorized($request, 'Empty Bearer token provided.');
        }

        // Branch 1: Static API Bearer Token
        if (Str::startsWith($plaintextToken, 'spa_mcp_')) {
            return $this->handleStaticToken($request, $next, $plaintextToken);
        }

        // Branch 2: OAuth 2.1 Access Token
        return $this->handleOAuthToken($request, $next);
    }

    private function handleStaticToken(Request $request, Closure $next, string $plaintextToken): Response
    {
        $tokenHash = $this->tokenService->hash($plaintextToken);
        $cacheKey = 'mcp:principal:'.$tokenHash;

        /**
         * @var array{shop_id: string, platform: string, staff_ref: string, connection_id: string, connection_type: string, expires_at: string|null}|null $cached
         */
        $cached = Cache::store('redis')->get($cacheKey);

        if ($cached !== null) {
            $principal = new McpPrincipal(
                shopId: $cached['shop_id'],
                platform: Platform::from($cached['platform']),
                staffRef: $cached['staff_ref'],
                connectionId: $cached['connection_id'],
                connectionType: $cached['connection_type'],
                expiresAt: isset($cached['expires_at']) && $cached['expires_at'] !== null
                    ? CarbonImmutable::parse($cached['expires_at'])
                    : null,
            );

            if ($principal->isExpired()) {
                Cache::store('redis')->forget($cacheKey);

                return $this->unauthorized($request, 'The access token is invalid, expired, or revoked.');
            }
        } else {
            $token = $this->tokenService->findValidToken($plaintextToken);

            if ($token === null) {
                return $this->unauthorized($request, 'The access token is invalid, expired, or revoked.');
            }

            $shop = $token->shop;

            if ($shop === null) {
                return $this->unauthorized($request, 'Associated store tenant could not be resolved.');
            }

            $principal = new McpPrincipal(
                shopId: $token->shop_id,
                platform: $shop->platform,
                staffRef: $token->created_by_staff_ref,
                connectionId: $token->id,
                connectionType: 'token',
                expiresAt: $token->expires_at,
            );

            if ($principal->isExpired()) {
                return $this->unauthorized($request, 'The access token is invalid, expired, or revoked.');
            }

            $ttl = self::CACHE_TTL_SECONDS;
            if ($principal->expiresAt !== null) {
                $secondsRemaining = (int) CarbonImmutable::now()->diffInSeconds($principal->expiresAt, false);
                if ($secondsRemaining <= 0) {
                    return $this->unauthorized($request, 'The access token is invalid, expired, or revoked.');
                }
                $ttl = min(self::CACHE_TTL_SECONDS, $secondsRemaining);
            }

            Cache::store('redis')->put(
                $cacheKey,
                [
                    'shop_id' => $principal->shopId,
                    'platform' => $principal->platform->value,
                    'staff_ref' => $principal->staffRef,
                    'connection_id' => $principal->connectionId,
                    'connection_type' => $principal->connectionType,
                    'expires_at' => $principal->expiresAt?->toIso8601String(),
                ],
                $ttl
            );
        }

        $this->recordLastUsedDebounced($principal->connectionId);

        $request->attributes->set('mcp_principal', $principal);
        $request->setUserResolver(static fn (): McpPrincipal => $principal);
        Context::add('mcp_shop_id', $principal->shopId);

        return $next($request);
    }

    private function handleOAuthToken(Request $request, Closure $next): Response
    {
        try {
            $validated = app(ResourceServer::class)->validateAuthenticatedRequest(
                (new PsrHttpFactory)->createRequest($request)
            );
        } catch (OAuthServerException) {
            return $this->unauthorized($request, 'The OAuth access token is invalid, expired, or revoked.');
        }

        $grantId = $validated->getAttribute('oauth_user_id');
        $clientId = $validated->getAttribute('oauth_client_id');
        $scopes = $validated->getAttribute('oauth_scopes');

        if (! is_string($grantId) || ! Str::isUuid($grantId)
            || ! is_array($scopes) || ! in_array(Registrar::OAUTH_SCOPE, $scopes, true)) {
            return $this->unauthorized($request, 'The OAuth access token is invalid, expired, or revoked.');
        }

        $grant = McpOAuthGrant::query()->whereKey($grantId)->connected()->with('shop')->first();

        if ($grant === null
            || ! hash_equals($grant->client_id, (string) $clientId)
            || $grant->resource !== rtrim((string) config('mcp.public_url'), '/')) {
            return $this->unauthorized($request, 'The OAuth grant is invalid or revoked.');
        }

        $shop = $grant->shop;

        if ($shop === null) {
            return $this->unauthorized($request, 'Associated store tenant could not be resolved.');
        }

        $passportToken = Token::query()->whereKey((string) $validated->getAttribute('oauth_access_token_id'))->first(['id', 'expires_at']);

        $principal = new McpPrincipal(
            shopId: $grant->shop_id,
            platform: $shop->platform,
            staffRef: $grant->created_by_staff_ref,
            connectionId: $grant->id,
            connectionType: 'oauth',
            expiresAt: $passportToken?->expires_at !== null ? CarbonImmutable::instance($passportToken->expires_at) : null,
        );

        $request->attributes->set('mcp_principal', $principal);
        $request->setUserResolver(static fn (): McpPrincipal => $principal);
        Context::add('mcp_shop_id', $principal->shopId);

        return $next($request);
    }

    private function recordLastUsedDebounced(string $tokenId): void
    {
        $debounceKey = 'mcp:last_used:'.$tokenId;

        if (Cache::store('redis')->add($debounceKey, true, self::LAST_USED_DEBOUNCE_SECONDS)) {
            dispatch(new TouchMcpTokenLastUsed($tokenId, CarbonImmutable::now()));
        }
    }

    private function unauthorized(Request $request, string $message): JsonResponse
    {
        $ip = $request->ip() ?? 'unknown';
        $ipKey = 'mcp:failed_ip:'.$ip;

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_FAILED_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($ipKey);

            return new JsonResponse(
                data: [
                    'error' => 'rate_limited',
                    'error_description' => 'Too many failed authentication attempts from this IP. Please retry in '.$seconds.' seconds.',
                ],
                status: Response::HTTP_TOO_MANY_REQUESTS,
                headers: [
                    'Retry-After' => (string) $seconds,
                    'X-RateLimit-Limit' => (string) self::MAX_FAILED_ATTEMPTS,
                    'X-RateLimit-Remaining' => '0',
                ],
            );
        }

        RateLimiter::hit($ipKey, self::FAILED_DECAY_SECONDS);

        $resourceMetadataUrl = app('router')->has('mcp.oauth.protected-resource.nested')
            ? route('mcp.oauth.protected-resource.nested', ['path' => $request->path()])
            : url('/.well-known/oauth-protected-resource');

        return new JsonResponse(
            data: [
                'error' => 'invalid_token',
                'error_description' => $message,
            ],
            status: Response::HTTP_UNAUTHORIZED,
            headers: [
                'WWW-Authenticate' => sprintf(
                    'Bearer realm="mcp", error="invalid_token", error_description="%s", resource_metadata="%s"',
                    addslashes($message),
                    $resourceMetadataUrl
                ),
            ],
        );
    }
}
