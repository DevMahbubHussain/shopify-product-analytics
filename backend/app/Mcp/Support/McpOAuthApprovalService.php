<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Data\Mcp\McpOAuthDecisionData;
use App\Enums\OAuthPendingStatus;
use App\Mcp\Exceptions\McpOAuthDecisionException;
use App\Models\McpConsent;
use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use App\Services\PlanEntitlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

final readonly class McpOAuthApprovalService
{
    private const int COMPLETION_TOKEN_LENGTH = 64;

    public function __construct(
        private PlanEntitlementService $plans,
        private ClientRepository $clients,
    ) {}

    public function pending(Shop $shop, string $pendingId): McpOAuthPendingAuthorization
    {
        $pending = $this->findVisible($shop, $pendingId);

        if ($pending->status === OAuthPendingStatus::Pending && $pending->isExpired()) {
            throw McpOAuthDecisionException::expired();
        }

        return $pending;
    }

    public function planAllowsMcp(Shop $shop): bool
    {
        return $this->plans->resolvePlan($shop)->canUseMcp();
    }

    public function hasConsent(Shop $shop): bool
    {
        return McpConsent::query()->where('shop_id', $shop->id)->active()->exists();
    }

    public function approve(Shop $shop, McpOAuthDecisionData $decision): McpOAuthPendingAuthorization
    {
        $pending = $this->findVisible($shop, $decision->pendingId);

        if ($this->alreadyDecidedAs($pending, OAuthPendingStatus::Approved)) {
            return $pending;
        }

        $this->assertApprovable($shop, $pending);

        return DB::transaction(function () use ($shop, $decision): McpOAuthPendingAuthorization {
            $locked = $this->lockVisible($shop, $decision->pendingId);

            if ($this->alreadyDecidedAs($locked, OAuthPendingStatus::Approved)) {
                return $locked;
            }

            $grant = McpOAuthGrant::query()->create([
                'shop_id' => $shop->id,
                'client_id' => $locked->client_id,
                'client_name' => $locked->client_name,
                'created_by_staff_ref' => $decision->staffRef,
                'resource' => $locked->resource,
                'pending_authorization_id' => $locked->id,
                'scopes' => $this->requestedScopes($locked),
            ]);

            $locked->fill([
                'status' => OAuthPendingStatus::Approved,
                'shop_id' => $shop->id,
                'approved_by_staff_ref' => $decision->staffRef,
                'grant_id' => $grant->id,
                'completion_token' => Str::random(self::COMPLETION_TOKEN_LENGTH),
            ])->save();

            return $locked;
        }, 5);
    }

    public function deny(Shop $shop, McpOAuthDecisionData $decision): McpOAuthPendingAuthorization
    {
        $pending = $this->findVisible($shop, $decision->pendingId);

        if ($this->alreadyDecidedAs($pending, OAuthPendingStatus::Denied)) {
            return $pending;
        }

        return DB::transaction(function () use ($shop, $decision): McpOAuthPendingAuthorization {
            $locked = $this->lockVisible($shop, $decision->pendingId);

            if ($this->alreadyDecidedAs($locked, OAuthPendingStatus::Denied)) {
                return $locked;
            }

            $locked->fill([
                'status' => OAuthPendingStatus::Denied,
                'shop_id' => $shop->id,
                'approved_by_staff_ref' => $decision->staffRef,
                'completion_token' => Str::random(self::COMPLETION_TOKEN_LENGTH),
            ])->save();

            return $locked;
        }, 5);
    }

    /**
     * True when this shop already made the same decision (idempotent repeat); throws when the request cannot be decided.
     */
    private function alreadyDecidedAs(McpOAuthPendingAuthorization $pending, OAuthPendingStatus $decision): bool
    {
        if ($pending->status === $decision) {
            return true;
        }

        if ($pending->status !== OAuthPendingStatus::Pending) {
            throw McpOAuthDecisionException::alreadyDecided();
        }

        if ($pending->isExpired()) {
            throw McpOAuthDecisionException::expired();
        }

        return false;
    }

    private function assertApprovable(Shop $shop, McpOAuthPendingAuthorization $pending): void
    {
        if (! $this->planAllowsMcp($shop)) {
            throw McpOAuthDecisionException::entitlementDenied();
        }

        if (! $this->hasConsent($shop)) {
            throw McpOAuthDecisionException::consentRequired();
        }

        if ($this->clients->findActive($pending->client_id) === null) {
            throw McpOAuthDecisionException::clientRevoked();
        }

        if ($pending->resource !== rtrim((string) config('mcp.public_url'), '/')) {
            throw McpOAuthDecisionException::resourceMismatch();
        }
    }

    private function findVisible(Shop $shop, string $pendingId): McpOAuthPendingAuthorization
    {
        return $this->visibleTo($shop, Str::isUuid($pendingId)
            ? McpOAuthPendingAuthorization::query()->find($pendingId)
            : null);
    }

    private function lockVisible(Shop $shop, string $pendingId): McpOAuthPendingAuthorization
    {
        return $this->visibleTo($shop, McpOAuthPendingAuthorization::query()->whereKey($pendingId)->lockForUpdate()->first());
    }

    /**
     * Unbound requests are visible to any shop; once bound, only to that shop.
     */
    private function visibleTo(Shop $shop, ?McpOAuthPendingAuthorization $pending): McpOAuthPendingAuthorization
    {
        if ($pending === null || ($pending->shop_id !== null && $pending->shop_id !== $shop->id)) {
            throw McpOAuthDecisionException::notFound();
        }

        return $pending;
    }

    /**
     * @return list<string>
     */
    private function requestedScopes(McpOAuthPendingAuthorization $pending): array
    {
        return array_values(array_map(
            static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $pending->authorizationRequest()->getScopes(),
        ));
    }
}
