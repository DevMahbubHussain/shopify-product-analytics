<?php

declare(strict_types=1);

namespace App\Http\Resources\Mcp;

use App\Models\McpOAuthPendingAuthorization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Consent-screen data only: the stored authorization request, PKCE challenge and browser binding never leave Laravel.
 *
 * @property McpOAuthPendingAuthorization $resource
 */
final class McpOAuthPendingResource extends JsonResource
{
    public function __construct(
        McpOAuthPendingAuthorization $pending,
        private readonly bool $planAllowsMcp,
        private readonly bool $hasConsent,
    ) {
        parent::__construct($pending);
    }

    /**
     * @return array{pending: array<string, string|list<string>>, eligibility: array{plan_allows_mcp: bool, has_consent: bool}}
     */
    public function toArray(Request $request): array
    {
        $pending = $this->resource;

        return [
            'pending' => [
                'id' => $pending->id,
                'status' => $pending->status->value,
                'client_name' => $pending->client_name,
                'redirect_host' => $pending->redirect_host,
                'scopes' => array_values(array_map(
                    static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                    $pending->authorizationRequest()->getScopes(),
                )),
                'expires_at' => $pending->expires_at->toIso8601String(),
            ],
            'eligibility' => [
                'plan_allows_mcp' => $this->planAllowsMcp,
                'has_consent' => $this->hasConsent,
            ],
        ];
    }
}
