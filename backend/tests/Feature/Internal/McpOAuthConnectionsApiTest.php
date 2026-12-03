<?php

declare(strict_types=1);

use App\Models\McpOAuthGrant;
use App\Models\McpToken;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CONNECTIONS_SHOP = 'connections-a.myshopify.com';
const CONNECTIONS_OTHER_SHOP = 'connections-b.myshopify.com';

beforeEach(function (): void {
    $this->shopId = installShop(CONNECTIONS_SHOP);
    $this->otherShopId = installShop(CONNECTIONS_OTHER_SHOP);
    $this->clientId = (string) Str::uuid();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function connectionsDelete(string $id, string $shopDomain = CONNECTIONS_SHOP): TestResponse
{
    config()->set('services.s2s.secret', INGESTION_TEST_SECRET);

    $path = '/internal/v1/mcp/connections/'.$id;
    $timestamp = (string) time();
    $nonce = (string) Str::uuid();
    $canonical = implode("\n", ['DELETE', $path, $timestamp, $nonce, $shopDomain, hash('sha256', '')]);

    return test()->call('DELETE', $path, [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_APP_SHOP_DOMAIN' => $shopDomain,
        'HTTP_X_APP_TIMESTAMP' => $timestamp,
        'HTTP_X_APP_NONCE' => $nonce,
        'HTTP_X_APP_SIGNATURE' => hash_hmac('sha256', $canonical, INGESTION_TEST_SECRET),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function connectionsGrant(string $shopId, string $clientId, array $overrides = []): McpOAuthGrant
{
    return McpOAuthGrant::create([
        'shop_id' => $shopId,
        'client_id' => $clientId,
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'gid://shopify/StaffMember/7',
        'resource' => 'https://mcp.example.test/mcp',
        'scopes' => ['mcp:use'],
        'activated_at' => now(),
        ...$overrides,
    ]);
}

function connectionsAccessToken(string $grantId, string $clientId, string $issuedAt, bool $revoked = false): string
{
    $tokenId = Str::random(80);

    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId,
        'user_id' => $grantId,
        'client_id' => $clientId,
        'revoked' => $revoked,
        'created_at' => $issuedAt,
        'updated_at' => $issuedAt,
        'expires_at' => CarbonImmutable::parse($issuedAt)->addHour(),
    ]);

    return $tokenId;
}

describe('listing OAuth connections', function (): void {
    it('lists only connected grants of the shop, newest first, with the latest token issue time', function (): void {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $older = connectionsGrant($this->shopId, $this->clientId, ['client_name' => 'Older']);
        CarbonImmutable::setTestNow('2026-12-02 08:00:00');
        $newer = connectionsGrant($this->shopId, $this->clientId, ['client_name' => 'Newer']);
        CarbonImmutable::setTestNow();

        connectionsGrant($this->shopId, $this->clientId, ['client_name' => 'Abandoned', 'activated_at' => null]);
        connectionsGrant($this->shopId, $this->clientId, ['client_name' => 'Revoked', 'revoked_at' => now()]);
        connectionsGrant($this->otherShopId, $this->clientId, ['client_name' => 'Foreign']);

        connectionsAccessToken($older->id, $this->clientId, '2026-12-01 09:00:00+00');
        connectionsAccessToken($older->id, $this->clientId, '2026-12-03 07:30:00+00', revoked: true);

        s2sGet('/internal/v1/mcp/connections', CONNECTIONS_SHOP)
            ->assertOk()
            ->assertJsonPath('tokens', [])
            ->assertExactJson([
                'tokens' => [],
                'oauth_grants' => [
                    [
                        'id' => $newer->id,
                        'client_name' => 'Newer',
                        'created_by_staff_ref' => 'gid://shopify/StaffMember/7',
                        'scopes' => ['mcp:use'],
                        'created_at' => '2026-12-02T08:00:00+00:00',
                        'last_token_issued_at' => null,
                    ],
                    [
                        'id' => $older->id,
                        'client_name' => 'Older',
                        'created_by_staff_ref' => 'gid://shopify/StaffMember/7',
                        'scopes' => ['mcp:use'],
                        'created_at' => '2026-12-01T08:00:00+00:00',
                        'last_token_issued_at' => '2026-12-03T07:30:00+00:00',
                    ],
                ],
            ]);
    });

    it('returns an empty oauth_grants list for a shop without connections', function (): void {
        s2sGet('/internal/v1/mcp/connections', CONNECTIONS_SHOP)
            ->assertOk()
            ->assertExactJson(['tokens' => [], 'oauth_grants' => []]);
    });

    it('uses the same number of queries for 1 grant and for 25', function (): void {
        $count = function (string $shopDomain): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            s2sGet('/internal/v1/mcp/connections', $shopDomain)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        connectionsAccessToken(connectionsGrant($this->shopId, $this->clientId)->id, $this->clientId, '2026-12-01 09:00:00+00');
        foreach (range(1, 25) as $ignored) {
            connectionsAccessToken(connectionsGrant($this->otherShopId, $this->clientId)->id, $this->clientId, '2026-12-01 09:00:00+00');
        }

        $count(CONNECTIONS_SHOP);

        expect($count(CONNECTIONS_OTHER_SHOP))->toBe($count(CONNECTIONS_SHOP));
    });
});

describe('revoking an OAuth connection', function (): void {
    it('revokes the grant and its Passport credentials, then answers 404 on repeat', function (): void {
        $grant = connectionsGrant($this->shopId, $this->clientId);
        $tokenId = connectionsAccessToken($grant->id, $this->clientId, '2026-12-01 09:00:00+00');

        connectionsDelete($grant->id)
            ->assertOk()
            ->assertExactJson(['status' => 'revoked', 'message' => 'Connection revoked successfully.']);

        expect($grant->fresh()?->revoked_at)->not->toBeNull()
            ->and(DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTrue();

        connectionsDelete($grant->id)->assertStatus(404)->assertJson(['error' => 'not_found']);
        s2sGet('/internal/v1/mcp/connections', CONNECTIONS_SHOP)->assertJsonPath('oauth_grants', []);
    });

    it('answers 404 for another shop\'s grant and leaves it connected', function (): void {
        $grant = connectionsGrant($this->otherShopId, $this->clientId);

        connectionsDelete($grant->id)->assertStatus(404)->assertJson(['error' => 'not_found']);

        expect($grant->fresh()?->isConnected())->toBeTrue();
    });

    it('still revokes static tokens through the same endpoint', function (): void {
        $token = McpToken::create([
            'shop_id' => $this->shopId,
            'name' => 'Static',
            'token_prefix' => 'spa_mcp_abcdefgh',
            'token_hash' => hash('sha256', Str::random(40)),
            'created_by_staff_ref' => 'staff-1',
        ]);

        connectionsDelete($token->id)->assertOk()->assertJson(['status' => 'revoked']);

        expect($token->fresh()?->isRevoked())->toBeTrue();
    });
});
