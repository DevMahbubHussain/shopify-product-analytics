<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $shop_id
 * @property string|null $oauth_access_token_id
 * @property string $client_id
 * @property string $client_name
 * @property string $created_by_staff_ref
 * @property string $resource
 * @property string|null $pending_authorization_id
 * @property array<int, string> $scopes
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Shop $shop
 * @property-read McpOAuthPendingAuthorization|null $pendingAuthorization
 */
final class McpOAuthGrant extends Model
{
    use HasUuids;
    use StoresMicrosecondTimestamps;

    protected $table = 'mcp_oauth_grants';

    protected $fillable = [
        'id',
        'shop_id',
        'oauth_access_token_id',
        'client_id',
        'client_name',
        'created_by_staff_ref',
        'resource',
        'pending_authorization_id',
        'scopes',
        'activated_at',
        'revoked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'activated_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    /**
     * Usable for MCP access: authorization completed and not revoked.
     */
    public function isConnected(): bool
    {
        return $this->activated_at !== null && $this->isActive();
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * @return BelongsTo<McpOAuthPendingAuthorization, $this>
     */
    public function pendingAuthorization(): BelongsTo
    {
        return $this->belongsTo(McpOAuthPendingAuthorization::class, 'pending_authorization_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeConnected(Builder $query): void
    {
        $query->whereNotNull('activated_at')->whereNull('revoked_at');
    }
}
