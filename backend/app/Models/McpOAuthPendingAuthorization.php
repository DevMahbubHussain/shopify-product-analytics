<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OAuthPendingStatus;
use App\Models\Concerns\StoresMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope as BridgeScope;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use RuntimeException;
use Throwable;

/**
 * @property string $id
 * @property string $client_id
 * @property string $client_name
 * @property string $redirect_host
 * @property string $auth_request
 * @property string $resource
 * @property string|null $browser_binding_hash
 * @property string|null $completion_token
 * @property OAuthPendingStatus $status
 * @property string|null $shop_id
 * @property string|null $approved_by_staff_ref
 * @property string|null $grant_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Shop|null $shop
 */
final class McpOAuthPendingAuthorization extends Model
{
    use HasUuids;
    use MassPrunable;
    use StoresMicrosecondTimestamps;

    /** Expired requests are kept one day for diagnosis, then pruned. */
    public const int RETENTION_HOURS_AFTER_EXPIRY = 24;

    protected $table = 'mcp_oauth_pending_authorizations';

    protected $fillable = [
        'client_id',
        'client_name',
        'redirect_host',
        'auth_request',
        'resource',
        'browser_binding_hash',
        'completion_token',
        'status',
        'shop_id',
        'approved_by_staff_ref',
        'grant_id',
        'expires_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'auth_request',
        'browser_binding_hash',
        'completion_token',
    ];

    /** @var array<string, string> */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * @return array<string, string|class-string>
     */
    protected function casts(): array
    {
        return [
            'auth_request' => 'encrypted',
            'completion_token' => 'encrypted',
            'status' => OAuthPendingStatus::class,
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function isExpired(): bool
    {
        return CarbonImmutable::now()->greaterThanOrEqualTo($this->expires_at);
    }

    public function isPendingAndValid(): bool
    {
        return $this->status === OAuthPendingStatus::Pending && ! $this->isExpired();
    }

    public function authorizationRequest(): AuthorizationRequestInterface
    {
        try {
            $restored = @unserialize($this->auth_request, [
                'allowed_classes' => [AuthorizationRequest::class, BridgeClient::class, BridgeScope::class],
            ]);
        } catch (Throwable $exception) {
            throw new RuntimeException('The stored authorization request is invalid.', previous: $exception);
        }

        if (! $restored instanceof AuthorizationRequest || str_contains(serialize($restored), '__PHP_Incomplete_Class')) {
            throw new RuntimeException('The stored authorization request is invalid.');
        }

        return $restored;
    }

    public function matchesBrowserBinding(?string $binding): bool
    {
        if ($this->browser_binding_hash === null || $binding === null || $binding === '') {
            return false;
        }

        return hash_equals($this->browser_binding_hash, hash('sha256', $binding));
    }

    public function matchesCompletionToken(?string $token): bool
    {
        if ($this->completion_token === null || $this->completion_token === '' || $token === null || $token === '') {
            return false;
        }

        return hash_equals($this->completion_token, $token);
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->where(
            'expires_at',
            '<',
            self::microsecondTimestamp(CarbonImmutable::now()->subHours(self::RETENTION_HOURS_AFTER_EXPIRY)),
        );
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeAwaitingApproval(Builder $query): void
    {
        $query->where('status', OAuthPendingStatus::Pending)
            ->where('expires_at', '>', self::microsecondTimestamp(CarbonImmutable::now()));
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
