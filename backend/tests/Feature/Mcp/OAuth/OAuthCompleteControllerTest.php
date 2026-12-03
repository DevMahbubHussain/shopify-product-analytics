<?php

declare(strict_types=1);

use App\Enums\OAuthPendingStatus;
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

const COMPLETION_SHOP = 'complete-flow.myshopify.com';
const COMPLETION_REDIRECT = 'https://connector.example/callback';
const COMPLETION_STAFF = 'gid://shopify/StaffMember/3003';

beforeEach(function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    config()->set('mcp.shopify_app_handle', 'product-analytics');

    $this->shopId = installShop(COMPLETION_SHOP);

    DB::table('subscriptions')->insert([
        'id' => (string) Str::uuid(),
        'shop_id' => $this->shopId,
        'shopify_subscription_gid' => 'gid://shopify/AppSubscription/30030',
        'plan_key' => 'pro',
        'status' => 'ACTIVE',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    McpConsent::create([
        'shop_id' => $this->shopId,
        'platform' => 'shopify',
        'granted_by_staff_ref' => COMPLETION_STAFF,
        'policy_version' => 'v1.0',
        'granted_at' => now(),
    ]);

    $this->client = Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => [COMPLETION_REDIRECT],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * Runs the real authorize request and returns [pending, browser cookie, PKCE verifier].
 *
 * @return array{0: McpOAuthPendingAuthorization, 1: string, 2: string}
 */
function startCompletionFlow(Client $client): array
{
    $verifier = Str::random(64);

    $response = test()->get('/oauth/authorize?'.http_build_query([
        'client_id' => (string) $client->id,
        'redirect_uri' => COMPLETION_REDIRECT,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-xyz',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'resource' => 'https://mcp.example.test/mcp',
    ]))->assertOk();

    $cookie = (string) $response->getCookie('mcp_oauth_browser')?->getValue();

    return [McpOAuthPendingAuthorization::query()->latest('created_at')->firstOrFail(), $cookie, $verifier];
}

/**
 * Decides through the signed internal API and returns the completion token from complete_url.
 */
function decideCompletionFlow(McpOAuthPendingAuthorization $pending, string $decision = 'approve'): string
{
    $url = (string) s2sPost("/internal/v1/mcp/oauth/{$decision}", [
        'pending_id' => $pending->id,
        'staff_ref' => COMPLETION_STAFF,
    ], COMPLETION_SHOP)->assertOk()->json('complete_url');

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (string) $query['token'];
}

/**
 * @param  array<string, mixed>  $query
 */
function visitCompletion(array $query, ?string $cookie): TestResponse
{
    $cookies = $cookie === null ? [] : [
        'mcp_oauth_browser' => encrypt(CookieValuePrefix::create('mcp_oauth_browser', app('encrypter')->getKey()).$cookie, false),
    ];

    return test()->call('GET', '/oauth/authorize/complete?'.http_build_query($query), [], $cookies);
}

/**
 * @return array<string, string>
 */
function redirectQuery(TestResponse $response): array
{
    $response->assertStatus(302);
    $location = (string) $response->headers->get('Location');

    expect($location)->toStartWith(COMPLETION_REDIRECT.'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

function assertNoStore(TestResponse $response): void
{
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
}

function authCodeCount(): int
{
    return DB::table('oauth_auth_codes')->count();
}

describe('successful completion', function (): void {
    it('issues a code with state and iss, marks the request completed and caches nothing', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        $response = visitCompletion(['request' => $pending->id, 'token' => $token], $cookie);
        $query = redirectQuery($response);

        expect($query['code'] ?? '')->not->toBe('')
            ->and($query['state'] ?? null)->toBe('state-xyz')
            ->and($query['iss'] ?? null)->toBe(url('/'))
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Completed)
            ->and(DB::table('oauth_auth_codes')->value('user_id'))->toBe($pending->fresh()?->grant_id);

        assertNoStore($response);
    });

    it('exchanges the code with the PKCE verifier for tokens bound to the grant that reach /mcp', function (): void {
        [$pending, $cookie, $verifier] = startCompletionFlow($this->client);
        $code = redirectQuery(visitCompletion(['request' => $pending->id, 'token' => decideCompletionFlow($pending)], $cookie))['code'];

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $this->client->id,
            'redirect_uri' => COMPLETION_REDIRECT,
            'code_verifier' => $verifier,
            'code' => $code,
        ])->assertOk()->json();

        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $tokens['access_token'])[1], '-_', '+/')), true);
        $grant = McpOAuthGrant::query()->sole();

        expect($tokens['token_type'])->toBe('Bearer')
            ->and($tokens['refresh_token'] ?? '')->not->toBe('')
            ->and($tokens['expires_in'])->toBeLessThanOrEqual(3600)
            ->and($claims['sub'])->toBe($grant->id)
            ->and((array) $claims['aud'])->toBe([(string) $this->client->id])
            ->and($claims['scopes'])->toBe(['mcp:use']);

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'oauth-1',
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ]],
        ], [
            'Authorization' => 'Bearer '.$tokens['access_token'],
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ])->assertOk()->assertJsonPath('id', 'oauth-1');
    });

    it('refuses the code exchange with a wrong PKCE verifier', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $code = redirectQuery(visitCompletion(['request' => $pending->id, 'token' => decideCompletionFlow($pending)], $cookie))['code'];

        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $this->client->id,
            'redirect_uri' => COMPLETION_REDIRECT,
            'code_verifier' => Str::random(64),
            'code' => $code,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    });
});

describe('browser binding and completion token', function (): void {
    it('refuses the initiating browser without the approval token', function (?string $token): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        decideCompletionFlow($pending);

        $response = visitCompletion(array_filter(['request' => $pending->id, 'token' => $token]), $cookie)->assertForbidden();

        expect((string) $response->headers->get('Content-Type'))->toContain('text/html')
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Approved)
            ->and(authCodeCount())->toBe(0);
        assertNoStore($response);
    })->with([
        'wrong token' => [Str::random(64)],
        'missing token' => [null],
    ]);

    it('treats an array token as missing', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        visitCompletion(['request' => $pending->id, 'token' => [$token]], $cookie)->assertForbidden();

        expect(authCodeCount())->toBe(0);
    });

    it('refuses the approving browser without the initiating cookie', function (?string $cookie): void {
        [$pending] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        visitCompletion(['request' => $pending->id, 'token' => $token], $cookie)->assertForbidden();

        expect($pending->fresh()?->status)->toBe(OAuthPendingStatus::Approved)
            ->and(authCodeCount())->toBe(0);
    })->with([
        'other browser' => [Str::random(64)],
        'no cookie' => [null],
    ]);

    it('refuses a request that was never decided', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);

        visitCompletion(['request' => $pending->id, 'token' => Str::random(64)], $cookie)->assertForbidden();

        expect($pending->fresh()?->status)->toBe(OAuthPendingStatus::Pending);
    });

    it('answers 404 for unknown, malformed or missing request ids', function (array $query): void {
        [, $cookie] = startCompletionFlow($this->client);

        visitCompletion($query, $cookie)->assertNotFound();
    })->with([
        'unknown' => [['request' => '00000000-0000-4000-8000-000000000000', 'token' => 'x']],
        'malformed' => [['request' => 'abc', 'token' => 'x']],
        'missing' => [['token' => 'x']],
    ]);

    it('answers 410 when the link is used a second time', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        redirectQuery(visitCompletion(['request' => $pending->id, 'token' => $token], $cookie));
        visitCompletion(['request' => $pending->id, 'token' => $token], $cookie)->assertStatus(410);

        expect(authCodeCount())->toBe(1);
    });
});

describe('refusals sent back to the client', function (): void {
    it('returns access_denied with state and iss when the merchant denied', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending, 'deny');

        $response = visitCompletion(['request' => $pending->id, 'token' => $token], $cookie);
        $query = redirectQuery($response);

        expect($query['error'] ?? null)->toBe('access_denied')
            ->and($query['state'] ?? null)->toBe('state-xyz')
            ->and($query['iss'] ?? null)->toBe(url('/'))
            ->and($query)->not->toHaveKey('code')
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Completed)
            ->and(authCodeCount())->toBe(0);
        assertNoStore($response);
    });

    it('returns access_denied and revokes the grant when completion arrives at the expiry boundary', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);
        CarbonImmutable::setTestNow($pending->fresh()?->expires_at);

        $query = redirectQuery(visitCompletion(['request' => $pending->id, 'token' => $token], $cookie));

        expect($query['error'] ?? null)->toBe('access_denied')
            ->and(McpOAuthGrant::query()->sole()->revoked_at)->not->toBeNull()
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Completed)
            ->and(authCodeCount())->toBe(0);
    });

    it('returns access_denied when the grant, store or resource changed after approval', function (string $change): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        match ($change) {
            'grant revoked' => McpOAuthGrant::query()->update(['revoked_at' => now()]),
            'store uninstalled' => Shop::query()->whereKey($this->shopId)->update(['status' => 'uninstalled']),
            'resource moved' => config()->set('mcp.public_url', 'https://mcp.moved.example/mcp'),
        };

        $query = redirectQuery(visitCompletion(['request' => $pending->id, 'token' => $token], $cookie));

        expect($query['error'] ?? null)->toBe('access_denied')
            ->and(McpOAuthGrant::query()->sole()->revoked_at)->not->toBeNull()
            ->and(authCodeCount())->toBe(0);
    })->with(['grant revoked', 'store uninstalled', 'resource moved']);
});

describe('grant activation', function (): void {
    it('activates the grant with microsecond precision when completion succeeds', function (): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond()->setMicrosecond(424242));

        redirectQuery(visitCompletion(['request' => $pending->id, 'token' => $token], $cookie));

        $grant = McpOAuthGrant::query()->sole();

        expect($grant->isConnected())->toBeTrue()
            ->and(DB::table('mcp_oauth_grants')->where('id', $grant->id)->value(DB::raw("to_char(activated_at AT TIME ZONE 'UTC', 'US')")))->toBe('424242');
    });

    it('leaves the grant unactivated when completion is refused or never happens', function (string $outcome): void {
        [$pending, $cookie] = startCompletionFlow($this->client);
        $token = decideCompletionFlow($pending);

        match ($outcome) {
            'expired' => CarbonImmutable::setTestNow($pending->fresh()?->expires_at),
            'store uninstalled' => Shop::query()->whereKey($this->shopId)->update(['status' => 'uninstalled']),
            'wrong token' => $token = Str::random(64),
            'never completed' => null,
        };

        if ($outcome !== 'never completed') {
            visitCompletion(['request' => $pending->id, 'token' => $token], $cookie);
        }

        expect(McpOAuthGrant::query()->sole()->activated_at)->toBeNull()
            ->and(McpOAuthGrant::query()->connected()->count())->toBe(0);
    })->with(['expired', 'store uninstalled', 'wrong token', 'never completed']);
});
