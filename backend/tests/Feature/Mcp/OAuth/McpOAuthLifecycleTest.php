<?php

declare(strict_types=1);

use App\Events\TenantDeactivated;
use App\Models\McpOAuthGrant;
use App\Services\TenantPurgeService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const LIFECYCLE_SHOP = 'lifecycle-a.myshopify.com';

beforeEach(function (): void {
    $this->shopId = installShop(LIFECYCLE_SHOP);
    $this->otherShopId = installShop('lifecycle-b.myshopify.com');
    $this->clientId = (string) Str::uuid();
});

/**
 * Creates a grant with one unrevoked access token, refresh token and auth code.
 */
function lifecycleGrant(string $shopId, string $clientId, ?CarbonImmutable $activatedAt): McpOAuthGrant
{
    $grant = McpOAuthGrant::create([
        'shop_id' => $shopId,
        'client_id' => $clientId,
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff-1',
        'resource' => 'https://mcp.example.test/mcp',
        'scopes' => ['mcp:use'],
        'activated_at' => $activatedAt,
    ]);

    $tokenId = Str::random(80);
    $row = ['revoked' => false, 'expires_at' => now()->addHour()];
    DB::table('oauth_access_tokens')->insert([...$row, 'id' => $tokenId, 'user_id' => $grant->id, 'client_id' => $clientId, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('oauth_refresh_tokens')->insert([...$row, 'id' => Str::random(80), 'access_token_id' => $tokenId]);
    DB::table('oauth_auth_codes')->insert([...$row, 'id' => Str::random(80), 'user_id' => $grant->id, 'client_id' => $clientId]);

    return $grant;
}

function lifecycleHasLiveCredentials(string $grantId): bool
{
    $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $grantId)->pluck('id');

    return DB::table('oauth_access_tokens')->where('user_id', $grantId)->where('revoked', false)->exists()
        || DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->where('revoked', false)->exists()
        || DB::table('oauth_auth_codes')->where('user_id', $grantId)->where('revoked', false)->exists();
}

function lifecycleRevokedAt(string $grantId): ?string
{
    return DB::table('mcp_oauth_grants')->where('id', $grantId)
        ->value(DB::raw("to_char(revoked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')"));
}

describe('tenant deactivation', function (): void {
    it('revokes every OAuth grant of an uninstalled shop and its credentials at the uninstall time', function (): void {
        $connected = lifecycleGrant($this->shopId, $this->clientId, CarbonImmutable::now());
        $abandoned = lifecycleGrant($this->shopId, $this->clientId, null);
        $foreign = lifecycleGrant($this->otherShopId, $this->clientId, CarbonImmutable::now());
        $uninstalledAt = CarbonImmutable::now()->addMinute()->setMicrosecond(135790)->utc();

        s2sPost('/internal/v1/ingestion/shop-uninstall', [
            'shopify_shop_gid' => 'gid://shopify/Shop/1',
            'uninstalled_at' => $uninstalledAt->format('Y-m-d\TH:i:s.uP'),
        ], LIFECYCLE_SHOP)->assertOk();

        $expected = $uninstalledAt->format('Y-m-d H:i:s.u');

        expect(lifecycleRevokedAt($connected->id))->toBe($expected)
            ->and(lifecycleRevokedAt($abandoned->id))->toBe($expected)
            ->and(lifecycleHasLiveCredentials($connected->id))->toBeFalse()
            ->and(lifecycleHasLiveCredentials($abandoned->id))->toBeFalse()
            ->and($foreign->fresh()?->isConnected())->toBeTrue()
            ->and(lifecycleHasLiveCredentials($foreign->id))->toBeTrue();
    });

    it('keeps the first revocation time when the event is delivered again', function (): void {
        $grant = lifecycleGrant($this->shopId, $this->clientId, CarbonImmutable::now());

        event(new TenantDeactivated($this->shopId, CarbonImmutable::parse('2026-12-03 10:00:00.111111')));
        event(new TenantDeactivated($this->shopId, CarbonImmutable::parse('2026-12-03 11:00:00.222222')));

        expect(lifecycleRevokedAt($grant->id))->toBe('2026-12-03 10:00:00.111111');
    });

    it('does not bring revoked grants back when the shop reinstalls', function (): void {
        $grant = lifecycleGrant($this->shopId, $this->clientId, CarbonImmutable::now());

        event(new TenantDeactivated($this->shopId, CarbonImmutable::now()));
        installShop(LIFECYCLE_SHOP);

        expect($grant->fresh()?->isConnected())->toBeFalse()
            ->and(lifecycleHasLiveCredentials($grant->id))->toBeFalse();
    });
});

describe('tenant purge', function (): void {
    it('removes the shop\'s grants, pending requests and Passport credentials and keeps other shops', function (): void {
        $connected = lifecycleGrant($this->shopId, $this->clientId, CarbonImmutable::now());
        $abandoned = lifecycleGrant($this->shopId, $this->clientId, null);
        $foreign = lifecycleGrant($this->otherShopId, $this->clientId, CarbonImmutable::now());
        DB::table('oauth_clients')->insert([
            'id' => $this->clientId, 'name' => 'Connector', 'secret' => null, 'redirect_uris' => '[]',
            'grant_types' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mcp_oauth_pending_authorizations')->insert([
            'id' => (string) Str::uuid(), 'shop_id' => $this->shopId, 'client_id' => $this->clientId,
            'client_name' => 'Connector', 'redirect_host' => 'connector.example', 'resource' => 'https://mcp.example.test/mcp',
            'auth_request' => encrypt('unused'), 'status' => 'pending', 'expires_at' => now()->addMinutes(10),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(TenantPurgeService::class)->purgeByDomain(LIFECYCLE_SHOP);
        app(TenantPurgeService::class)->purgeByDomain(LIFECYCLE_SHOP);

        $purged = [$connected->id, $abandoned->id];

        expect(DB::table('shops')->where('id', $this->shopId)->exists())->toBeFalse()
            ->and(DB::table('mcp_oauth_grants')->whereIn('id', $purged)->exists())->toBeFalse()
            ->and(DB::table('mcp_oauth_pending_authorizations')->where('shop_id', $this->shopId)->exists())->toBeFalse()
            ->and(DB::table('oauth_access_tokens')->whereIn('user_id', $purged)->exists())->toBeFalse()
            ->and(DB::table('oauth_auth_codes')->whereIn('user_id', $purged)->exists())->toBeFalse()
            ->and(DB::table('oauth_refresh_tokens')->count())->toBe(1)
            ->and($foreign->fresh()?->isConnected())->toBeTrue()
            ->and(lifecycleHasLiveCredentials($foreign->id))->toBeTrue()
            ->and(DB::table('oauth_clients')->where('id', $this->clientId)->exists())->toBeTrue();
    });
});
