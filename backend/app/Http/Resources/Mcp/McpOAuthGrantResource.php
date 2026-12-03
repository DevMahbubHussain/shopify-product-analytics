<?php

declare(strict_types=1);

namespace App\Http\Resources\Mcp;

use App\Models\McpOAuthGrant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property McpOAuthGrant $resource */
final class McpOAuthGrantResource extends JsonResource
{
    public function __construct(McpOAuthGrant $grant)
    {
        parent::__construct($grant);
    }

    /**
     * @return array<string, string|list<string>|null>
     */
    public function toArray(Request $request): array
    {
        $grant = $this->resource;
        $lastTokenIssuedAt = $grant->getAttribute('last_token_issued_at');

        return [
            'id' => $grant->id,
            'client_name' => $grant->client_name,
            'created_by_staff_ref' => $grant->created_by_staff_ref,
            'scopes' => array_values($grant->scopes),
            'created_at' => $grant->created_at->toIso8601String(),
            'last_token_issued_at' => $lastTokenIssuedAt instanceof CarbonImmutable ? $lastTokenIssuedAt->toIso8601String() : null,
        ];
    }
}
