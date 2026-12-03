<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Enums\OAuthPendingStatus;
use App\Enums\ShopStatus;
use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\User as BridgeUser;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class McpOAuthCompletionService
{
    public function __construct(
        private AuthorizationServer $server,
        private OAuthErrorRedirect $errors,
    ) {}

    /**
     * Requires both the browser that started the flow (cookie) and the browser that approved it (token).
     * Failures before both are proven are local pages; later refusals are sent back to the client.
     */
    public function complete(string $pendingId, ?string $token, ?string $browserBinding): RedirectResponse
    {
        $pending = Str::isUuid($pendingId) ? McpOAuthPendingAuthorization::query()->find($pendingId) : null;

        if ($pending === null) {
            throw new HttpException(404, 'This authorization link is not valid. Start the connection again from your MCP client.');
        }

        if (! $pending->matchesBrowserBinding($browserBinding)) {
            throw new HttpException(403, 'Finish the connection in the same browser where you started it.');
        }

        if (! $pending->matchesCompletionToken($token)) {
            throw new HttpException(403, 'This connection has not been approved from your store admin.');
        }

        return DB::transaction(fn (): RedirectResponse => $this->decide($pendingId), 5);
    }

    private function decide(string $pendingId): RedirectResponse
    {
        $pending = McpOAuthPendingAuthorization::query()->whereKey($pendingId)->lockForUpdate()->firstOrFail();

        if ($pending->status === OAuthPendingStatus::Completed) {
            throw new HttpException(410, 'This authorization link has already been used.');
        }

        if ($pending->status === OAuthPendingStatus::Pending) {
            throw new HttpException(409, 'This connection has not been approved yet.');
        }

        $authRequest = $pending->authorizationRequest();
        $grant = $pending->grant_id === null ? null : McpOAuthGrant::query()->with('shop')->find($pending->grant_id);
        $refusal = $this->refusal($pending, $grant);

        $pending->fill(['status' => OAuthPendingStatus::Completed])->save();

        if ($refusal !== null || $grant === null) {
            if ($grant !== null && $grant->isActive()) {
                $grant->forceFill(['revoked_at' => CarbonImmutable::now()])->save();
            }

            return $this->errors->forAuthorizationRequest($authRequest, 'access_denied', $refusal ?? 'The connection was not approved.');
        }

        $grant->forceFill(['activated_at' => CarbonImmutable::now()])->save();

        $authRequest->setUser(new BridgeUser($grant->id));
        $authRequest->setAuthorizationApproved(true);

        $location = $this->server
            ->completeAuthorizationRequest($authRequest, app(ResponseInterface::class))
            ->getHeaderLine('Location');

        return redirect()->away($location.'&'.http_build_query(['iss' => OAuthErrorRedirect::issuer()]));
    }

    private function refusal(McpOAuthPendingAuthorization $pending, ?McpOAuthGrant $grant): ?string
    {
        return match (true) {
            $pending->status === OAuthPendingStatus::Denied => 'The store owner denied the connection.',
            $pending->isExpired() => 'The authorization request expired before it was completed.',
            $grant === null, ! $grant->isActive() => 'The connection was revoked before it was completed.',
            $grant->shop?->status !== ShopStatus::Active => 'The store is no longer active.',
            $grant->resource !== rtrim((string) config('mcp.public_url'), '/') => 'The requested resource no longer matches this MCP server.',
            default => null,
        };
    }
}
