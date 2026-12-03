<?php

declare(strict_types=1);

use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function oauthGrant(string $shopId, array $overrides = []): McpOAuthGrant
{
    return McpOAuthGrant::query()->create([
        'shop_id' => $shopId,
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff_1',
        'resource' => 'https://mcp.example.test/mcp',
        'scopes' => ['mcp:use'],
        ...$overrides,
    ]);
}

it('creates a grant without an access token and keeps resource and scopes', function (): void {
    $shopId = installShop('grant-model.myshopify.com');
    $grant = oauthGrant($shopId)->fresh();

    expect(Str::isUuid($grant->id))->toBeTrue()
        ->and($grant->oauth_access_token_id)->toBeNull()
        ->and($grant->resource)->toBe('https://mcp.example.test/mcp')
        ->and($grant->pending_authorization_id)->toBeNull()
        ->and($grant->scopes)->toBe(['mcp:use']);
});

it('belongs to a shop and optionally a pending authorization', function (): void {
    $shopId = installShop('grant-relations.myshopify.com');
    $pending = McpOAuthPendingAuthorization::query()->create([
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => 'serialized-request',
        'resource' => 'https://mcp.example.test/mcp',
        'shop_id' => $shopId,
        'expires_at' => CarbonImmutable::now()->addMinutes(10),
    ]);

    $linked = oauthGrant($shopId, ['pending_authorization_id' => $pending->id]);
    $unlinked = oauthGrant($shopId);

    expect($linked->shop)->toBeInstanceOf(Shop::class)
        ->and($linked->shop->id)->toBe($shopId)
        ->and($linked->pendingAuthorization)->toBeInstanceOf(McpOAuthPendingAuthorization::class)
        ->and($linked->pendingAuthorization->id)->toBe($pending->id)
        ->and($unlinked->pendingAuthorization)->toBeNull();
});

it('scopes active grants and reports active status', function (): void {
    $shopId = installShop('grant-active.myshopify.com');
    $active = oauthGrant($shopId);
    $revoked = oauthGrant($shopId, ['revoked_at' => CarbonImmutable::now()]);

    expect($active->isActive())->toBeTrue()
        ->and($revoked->isActive())->toBeFalse()
        ->and(McpOAuthGrant::query()->active()->pluck('id')->all())->toBe([$active->id]);
});

it('keeps microseconds on its timestamps', function (): void {
    $shopId = installShop('grant-micros.myshopify.com');
    $instant = CarbonImmutable::parse('2026-11-25 10:00:00.123456', 'UTC');
    CarbonImmutable::setTestNow($instant);

    $grant = oauthGrant($shopId, ['revoked_at' => $instant]);

    $micros = DB::table('mcp_oauth_grants')->where('id', $grant->id)
        ->value(DB::raw("to_char(revoked_at AT TIME ZONE 'UTC', 'US')"));

    expect($micros)->toBe('123456');
});

it('is connected only once activated and while not revoked', function (): void {
    $shopId = installShop('grant-connected.myshopify.com');
    $now = CarbonImmutable::parse('2026-12-03 12:00:00.654321', 'UTC');

    $connected = oauthGrant($shopId, ['activated_at' => $now]);
    $abandoned = oauthGrant($shopId);
    $revoked = oauthGrant($shopId, ['activated_at' => $now, 'revoked_at' => $now]);
    $revokedBeforeActivation = oauthGrant($shopId, ['revoked_at' => $now]);

    expect(McpOAuthGrant::query()->connected()->pluck('id')->all())->toBe([$connected->id])
        ->and($connected->fresh()?->isConnected())->toBeTrue()
        ->and($abandoned->fresh()?->isConnected())->toBeFalse()
        ->and($revoked->fresh()?->isConnected())->toBeFalse()
        ->and($revokedBeforeActivation->fresh()?->isConnected())->toBeFalse()
        ->and($connected->fresh()?->activated_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and(DB::table('mcp_oauth_grants')->where('id', $connected->id)->value(DB::raw("to_char(activated_at AT TIME ZONE 'UTC', 'US')")))->toBe('654321');
});

it('keeps active() meaning not revoked, so revocation still reaches abandoned grants', function (): void {
    $shopId = installShop('grant-active-scope.myshopify.com');

    $abandoned = oauthGrant($shopId);
    oauthGrant($shopId, ['revoked_at' => now()]);

    expect(McpOAuthGrant::query()->active()->pluck('id')->all())->toBe([$abandoned->id]);
});
