<?php

declare(strict_types=1);

use App\Mcp\Support\McpOAuthGrantRevoker;
use App\Models\McpConsent;
use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;

uses(RefreshDatabase::class);

const REVOKER_SHOP = 'revoker-a.myshopify.com';
const REVOKER_OTHER_SHOP = 'revoker-b.myshopify.com';
const REVOKER_REDIRECT = 'https://connector.example/callback';

beforeEach(function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    config()->set('mcp.shopify_app_handle', 'product-analytics');

    $this->shop = Shop::findOrFail(revokerEntitledShop(REVOKER_SHOP));
    $this->otherShop = Shop::findOrFail(revokerEntitledShop(REVOKER_OTHER_SHOP));
    $this->client = Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => [REVOKER_REDIRECT],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
    $this->revoker = app(McpOAuthGrantRevoker::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function revokerEntitledShop(string $domain): string
{
    $shopId = installShop($domain);

    DB::table('subscriptions')->insert([
        'id' => (string) Str::uuid(),
        'shop_id' => $shopId,
        'shopify_subscription_gid' => 'gid://shopify/AppSubscription/'.random_int(1, 999999),
        'plan_key' => 'pro',
        'status' => 'ACTIVE',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    McpConsent::create([
        'shop_id' => $shopId,
        'platform' => 'shopify',
        'granted_by_staff_ref' => 'gid://shopify/StaffMember/1',
        'policy_version' => 'v1.0',
        'granted_at' => now(),
    ]);

    return $shopId;
}

/**
 * Runs authorize → approve → complete and returns [grant, code, PKCE verifier].
 *
 * @return array{0: McpOAuthGrant, 1: string, 2: string}
 */
function revokerAuthorize(Client $client, string $shopDomain): array
{
    $verifier = Str::random(64);

    $authorize = test()->get('/oauth/authorize?'.http_build_query([
        'client_id' => (string) $client->id,
        'redirect_uri' => REVOKER_REDIRECT,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-1',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'resource' => 'https://mcp.example.test/mcp',
    ]))->assertOk();

    $cookie = (string) $authorize->getCookie('mcp_oauth_browser')?->getValue();
    $pending = McpOAuthPendingAuthorization::query()->latest('created_at')->firstOrFail();

    $completeUrl = (string) s2sPost('/internal/v1/mcp/oauth/approve', [
        'pending_id' => $pending->id,
        'staff_ref' => 'gid://shopify/StaffMember/1',
    ], $shopDomain)->assertOk()->json('complete_url');
    parse_str((string) parse_url($completeUrl, PHP_URL_QUERY), $completeQuery);

    $location = (string) test()->call('GET', '/oauth/authorize/complete?'.http_build_query([
        'request' => $pending->id,
        'token' => $completeQuery['token'],
    ]), [], [
        'mcp_oauth_browser' => encrypt(CookieValuePrefix::create('mcp_oauth_browser', app('encrypter')->getKey()).$cookie, false),
    ])->assertStatus(302)->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $redirectQuery);

    return [McpOAuthGrant::query()->findOrFail($pending->fresh()?->grant_id), (string) $redirectQuery['code'], $verifier];
}

function revokerExchangeCode(Client $client, string $code, string $verifier): TestResponse
{
    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => (string) $client->id,
        'redirect_uri' => REVOKER_REDIRECT,
        'code_verifier' => $verifier,
        'code' => $code,
    ]);
}

function revokerRefresh(Client $client, string $refreshToken): TestResponse
{
    return test()->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => (string) $client->id,
        'refresh_token' => $refreshToken,
    ]);
}

function revokerCallMcp(string $accessToken): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 'revoker-1',
        'method' => 'tools/list',
        'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ]],
    ], [
        'Authorization' => 'Bearer '.$accessToken,
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'tools/list',
    ]);
}

/**
 * Seeds one access token, its refresh token and one auth code for a grant, all unrevoked.
 */
function revokerSeedPassportRows(string $grantId, string $clientId): void
{
    $tokenId = Str::random(80);
    $row = ['revoked' => false, 'expires_at' => now()->addHour()];

    DB::table('oauth_access_tokens')->insert([...$row, 'id' => $tokenId, 'user_id' => $grantId, 'client_id' => $clientId, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('oauth_refresh_tokens')->insert([...$row, 'id' => Str::random(80), 'access_token_id' => $tokenId]);
    DB::table('oauth_auth_codes')->insert([...$row, 'id' => Str::random(80), 'user_id' => $grantId, 'client_id' => $clientId]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function revokerGrant(string $shopId, string $clientId, array $overrides = []): McpOAuthGrant
{
    return McpOAuthGrant::create([
        'shop_id' => $shopId,
        'client_id' => $clientId,
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff-1',
        'resource' => 'https://mcp.example.test/mcp',
        'scopes' => ['mcp:use'],
        'activated_at' => now(),
        ...$overrides,
    ]);
}

/**
 * @param  list<string>  $grantIds
 * @return array{access: int, refresh: int, codes: int}
 */
function revokerUnrevokedCounts(array $grantIds): array
{
    $tokenIds = DB::table('oauth_access_tokens')->whereIn('user_id', $grantIds)->pluck('id');

    return [
        'access' => DB::table('oauth_access_tokens')->whereIn('user_id', $grantIds)->where('revoked', false)->count(),
        'refresh' => DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->where('revoked', false)->count(),
        'codes' => DB::table('oauth_auth_codes')->whereIn('user_id', $grantIds)->where('revoked', false)->count(),
    ];
}

function revokerCountQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

describe('revoke', function (): void {
    it('revokes the grant and every credential issued for it, so /mcp and refresh stop working', function (): void {
        [$grant, $code, $verifier] = revokerAuthorize($this->client, REVOKER_SHOP);
        $tokens = revokerExchangeCode($this->client, $code, $verifier)->assertOk()->json();
        $refreshed = revokerRefresh($this->client, (string) $tokens['refresh_token'])->assertOk()->json();
        revokerCallMcp((string) $refreshed['access_token'])->assertOk();

        CarbonImmutable::setTestNow('2026-12-03 10:00:00.123456');
        expect($this->revoker->revoke($this->shop, $grant->id))->toBeTrue();

        $revokedAt = DB::table('mcp_oauth_grants')->where('id', $grant->id)
            ->value(DB::raw("to_char(revoked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')"));

        expect($revokedAt)->toBe('2026-12-03 10:00:00.123456')
            ->and(revokerUnrevokedCounts([$grant->id]))->toBe(['access' => 0, 'refresh' => 0, 'codes' => 0])
            ->and(DB::table('oauth_access_tokens')->where('user_id', $grant->id)->count())->toBe(2);

        CarbonImmutable::setTestNow();
        revokerCallMcp((string) $refreshed['access_token'])->assertStatus(401);
        revokerRefresh($this->client, (string) $refreshed['refresh_token'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    });

    it('makes an issued but unused authorization code unusable', function (): void {
        [$grant, $code, $verifier] = revokerAuthorize($this->client, REVOKER_SHOP);

        $this->revoker->revoke($this->shop, $grant->id);

        revokerExchangeCode($this->client, $code, $verifier)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        expect(DB::table('oauth_access_tokens')->where('user_id', $grant->id)->exists())->toBeFalse();
    });

    it('returns false and changes nothing for another shop\'s grant', function (): void {
        $grant = revokerGrant($this->otherShop->id, (string) $this->client->id);
        revokerSeedPassportRows($grant->id, (string) $this->client->id);

        expect($this->revoker->revoke($this->shop, $grant->id))->toBeFalse()
            ->and($grant->fresh()?->revoked_at)->toBeNull()
            ->and(revokerUnrevokedCounts([$grant->id]))->toBe(['access' => 1, 'refresh' => 1, 'codes' => 1]);
    });

    it('returns false for an unknown or already revoked grant and keeps the first revocation time', function (): void {
        $grant = revokerGrant($this->shop->id, (string) $this->client->id);

        CarbonImmutable::setTestNow('2026-12-03 10:00:00.000001');
        expect($this->revoker->revoke($this->shop, $grant->id))->toBeTrue();

        CarbonImmutable::setTestNow('2026-12-03 11:00:00');
        expect($this->revoker->revoke($this->shop, $grant->id))->toBeFalse()
            ->and($this->revoker->revoke($this->shop, (string) Str::uuid()))->toBeFalse()
            ->and($grant->fresh()?->revoked_at?->format('Y-m-d H:i:s.u'))->toBe('2026-12-03 10:00:00.000001');
    });
});

describe('revokeAllForShop', function (): void {
    it('revokes connected and abandoned grants of the shop and leaves other shops untouched', function (): void {
        $clientId = (string) $this->client->id;
        $connected = revokerGrant($this->shop->id, $clientId);
        $abandoned = revokerGrant($this->shop->id, $clientId, ['activated_at' => null]);
        $earlier = revokerGrant($this->shop->id, $clientId, ['revoked_at' => CarbonImmutable::parse('2026-12-01 09:00:00')]);
        $foreign = revokerGrant($this->otherShop->id, $clientId);
        foreach ([$connected, $abandoned, $earlier, $foreign] as $grant) {
            revokerSeedPassportRows($grant->id, $clientId);
        }

        $at = CarbonImmutable::parse('2026-12-03 12:00:00.654321');

        expect($this->revoker->revokeAllForShop($this->shop->id, $at))->toBe(2)
            ->and($connected->fresh()?->revoked_at?->format('Y-m-d H:i:s.u'))->toBe('2026-12-03 12:00:00.654321')
            ->and($abandoned->fresh()?->revoked_at?->format('Y-m-d H:i:s.u'))->toBe('2026-12-03 12:00:00.654321')
            ->and($earlier->fresh()?->revoked_at?->format('Y-m-d H:i:s'))->toBe('2026-12-01 09:00:00')
            ->and(revokerUnrevokedCounts([$connected->id, $abandoned->id, $earlier->id]))->toBe(['access' => 0, 'refresh' => 0, 'codes' => 0])
            ->and($foreign->fresh()?->revoked_at)->toBeNull()
            ->and(revokerUnrevokedCounts([$foreign->id]))->toBe(['access' => 1, 'refresh' => 1, 'codes' => 1]);
    });

    it('is a no-op for a shop without grants', function (): void {
        expect($this->revoker->revokeAllForShop($this->shop->id, CarbonImmutable::now()))->toBe(0);
    });
});

describe('purgeForShop', function (): void {
    it('deletes the shop\'s grants, pending requests and Passport credentials, and is safe to repeat', function (): void {
        [$grant, $code, $verifier] = revokerAuthorize($this->client, REVOKER_SHOP);
        $tokens = revokerExchangeCode($this->client, $code, $verifier)->assertOk()->json();
        revokerRefresh($this->client, (string) $tokens['refresh_token'])->assertOk();
        $abandoned = revokerGrant($this->shop->id, (string) $this->client->id, ['activated_at' => null]);
        revokerSeedPassportRows($abandoned->id, (string) $this->client->id);
        $foreign = revokerGrant($this->otherShop->id, (string) $this->client->id);
        revokerSeedPassportRows($foreign->id, (string) $this->client->id);

        $this->revoker->purgeForShop($this->shop->id);
        $this->revoker->purgeForShop($this->shop->id);

        $grantIds = [$grant->id, $abandoned->id];

        expect(McpOAuthGrant::query()->where('shop_id', $this->shop->id)->exists())->toBeFalse()
            ->and(McpOAuthPendingAuthorization::query()->where('shop_id', $this->shop->id)->exists())->toBeFalse()
            ->and(DB::table('oauth_access_tokens')->whereIn('user_id', $grantIds)->exists())->toBeFalse()
            ->and(DB::table('oauth_auth_codes')->whereIn('user_id', $grantIds)->exists())->toBeFalse()
            ->and(DB::table('oauth_refresh_tokens')->count())->toBe(1)
            ->and(revokerUnrevokedCounts([$foreign->id]))->toBe(['access' => 1, 'refresh' => 1, 'codes' => 1])
            ->and(DB::table('oauth_clients')->where('id', $this->client->id)->exists())->toBeTrue();
    });
});

describe('query cost', function (): void {
    it('uses the same number of queries for 1 grant and for 50', function (string $operation): void {
        $clientId = (string) $this->client->id;
        $run = fn (Shop $shop): int => revokerCountQueries(fn () => match ($operation) {
            'revokeAllForShop' => $this->revoker->revokeAllForShop($shop->id, CarbonImmutable::now()),
            'purgeForShop' => $this->revoker->purgeForShop($shop->id),
        });

        revokerSeedPassportRows(revokerGrant($this->shop->id, $clientId)->id, $clientId);
        foreach (range(1, 50) as $ignored) {
            revokerSeedPassportRows(revokerGrant($this->otherShop->id, $clientId)->id, $clientId);
        }

        $single = $run($this->shop);
        $many = $run($this->otherShop);

        expect($many)->toBe($single)->and($single)->toBeLessThanOrEqual(7);
    })->with(['revokeAllForShop', 'purgeForShop']);
});
