<?php

declare(strict_types=1);

use App\Enums\OAuthPendingStatus;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    config()->set('mcp.shopify_app_handle', 'product-analytics');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function createOAuthClient(string $redirectUri = 'https://connector.example/callback'): Client
{
    return Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => [$redirectUri],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validAuthorizeQuery(Client $client, array $overrides = []): array
{
    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $query = [
        'client_id' => (string) $client->id,
        'redirect_uri' => 'https://connector.example/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-xyz',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'resource' => 'https://mcp.example.test/mcp',
        ...$overrides,
    ];

    return array_filter($query, static fn (mixed $value): bool => $value !== null);
}

it('validates the request, stores an encrypted pending authorization, and asks only for the shop domain', function (): void {
    $now = CarbonImmutable::parse('2026-12-02 10:00:00', 'UTC');
    CarbonImmutable::setTestNow($now);
    $client = createOAuthClient();

    $response = $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)));

    $response->assertOk()
        ->assertSee('name="shop_domain"', false)
        ->assertSee('name="pending_id"', false)
        ->assertDontSee('type="password"', false);

    $pending = McpOAuthPendingAuthorization::query()->first();

    expect($pending)->not->toBeNull()
        ->and($pending->client_id)->toBe((string) $client->id)
        ->and($pending->client_name)->toBe('Connector')
        ->and($pending->redirect_host)->toBe('connector.example')
        ->and($pending->resource)->toBe('https://mcp.example.test/mcp')
        ->and($pending->status)->toBe(OAuthPendingStatus::Pending)
        ->and($pending->shop_id)->toBeNull()
        ->and($pending->expires_at->equalTo($now->addMinutes(10)))->toBeTrue();

    $rawEncrypted = (string) DB::table('mcp_oauth_pending_authorizations')
        ->where('id', $pending->id)
        ->value('auth_request');

    expect($rawEncrypted)->not->toContain('connector.example');
    $unserialized = unserialize(Crypt::decryptString($rawEncrypted));
    expect($unserialized)->toBeInstanceOf(AuthorizationRequestInterface::class);
});

/**
 * @return array<string, string>
 */
function assertClientErrorRedirect(TestResponse $response, string $error): array
{
    $response->assertStatus(302);
    $location = (string) $response->headers->get('Location');

    expect($location)->toStartWith('https://connector.example/callback?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($query['error'] ?? null)->toBe($error)
        ->and($query['error_description'] ?? '')->not->toBe('')
        ->and($query['state'] ?? null)->toBe('state-xyz')
        ->and($query['iss'] ?? null)->toBe(url('/'));

    return $query;
}

it('redirects errors the authorization server raises after the redirect uri is trusted', function (array $overrides, string $error): void {
    $client = createOAuthClient();

    assertClientErrorRedirect(
        $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client, $overrides))),
        $error,
    );

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(0);
})->with([
    'missing code_challenge' => [['code_challenge' => null, 'code_challenge_method' => null], 'invalid_request'],
    'missing response_type' => [['response_type' => null], 'invalid_request'],
    'unsupported response_type' => [['response_type' => 'token'], 'unsupported_response_type'],
]);

it('stores a client name stripped of control and bidi characters, falling back to the redirect host', function (string $name, string $expected): void {
    $client = createOAuthClient();
    $client->forceFill(['name' => $name])->save();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();

    expect(McpOAuthPendingAuthorization::query()->firstOrFail()->client_name)->toBe($expected);
})->with([
    'bidi override' => ["\u{202E}Store Admin\u{202C} Connector", 'Store Admin Connector'],
    'control characters' => ["Conn\u{0007}ector\n", 'Connector'],
    'zero width only' => ["\u{200B}\u{200D}", 'connector.example'],
]);

it('redirects non-S256 PKCE back to the client with invalid_request, state and iss', function (array $overrides): void {
    $client = createOAuthClient();

    assertClientErrorRedirect(
        $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client, $overrides))),
        'invalid_request',
    );

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(0);
})->with([
    'missing code_challenge_method' => [['code_challenge_method' => null]],
    'plain code_challenge_method' => [['code_challenge_method' => 'plain']],
]);

it('redirects an empty, mismatched or malformed resource back to the client with invalid_target', function (array $overrides): void {
    $client = createOAuthClient();

    assertClientErrorRedirect(
        $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client, $overrides))),
        'invalid_target',
    );

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(0);
})->with([
    'empty resource' => [['resource' => '']],
    'wrong resource' => [['resource' => 'https://other.example.test/mcp']],
    'array resource' => [['resource' => ['https://mcp.example.test/mcp']]],
]);

it('treats a missing resource as this MCP server, so clients that omit it can still connect', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client, ['resource' => null])))
        ->assertOk()
        ->assertSee('name="pending_id"', false);

    expect(McpOAuthPendingAuthorization::query()->sole()->resource)->toBe('https://mcp.example.test/mcp');
});

it('rejects unknown clients and unregistered redirect uris', function (array $overrides): void {
    $client = createOAuthClient();

    $response = $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client, $overrides)));

    $response->assertStatus(400);
    expect(McpOAuthPendingAuthorization::query()->count())->toBe(0);
})->with([
    'unknown client' => [['client_id' => (string) Str::uuid()]],
    'wrong redirect_uri' => [['redirect_uri' => 'https://evil.example/callback']],
]);

it('redirects to the embedded Shopify Admin approval URL without trusting form shop_id', function (): void {
    $shopId = installShop('acme-oauth.myshopify.com');
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $response = $this->post('/oauth/authorize', [
        'pending_id' => $pending->id,
        'shop_domain' => 'acme-oauth.myshopify.com',
    ]);

    $response->assertRedirect(
        "https://admin.shopify.com/store/acme-oauth/apps/product-analytics/app/mcp/authorize?request={$pending->id}"
    );

    $pending->refresh();
    expect($pending->shop_id)->toBeNull()
        ->and($pending->status)->toBe(OAuthPendingStatus::Pending)
        ->and(Shop::query()->whereKey($shopId)->exists())->toBeTrue();
});

it('redirects every well-formed store to the admin approval URL so store existence is not revealed', function (string $input, string $slug): void {
    $uninstalledShopId = installShop('closed-oauth.myshopify.com');
    Shop::query()->whereKey($uninstalledShopId)->update(['status' => 'uninstalled']);
    installShop('acme-oauth.myshopify.com');
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => $input])
        ->assertRedirect("https://admin.shopify.com/store/{$slug}/apps/product-analytics/app/mcp/authorize?request={$pending->id}");
})->with([
    'active shop' => ['acme-oauth.myshopify.com', 'acme-oauth'],
    'unknown shop' => ['unknown-store.myshopify.com', 'unknown-store'],
    'uninstalled shop' => ['closed-oauth.myshopify.com', 'closed-oauth'],
    'pasted admin url' => ['https://admin.shopify.com/store/acme-oauth/apps/product-analytics-19/app', 'acme-oauth'],
]);

it('re-renders the same request with an error when the store domain is malformed', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'shop.example.com'])
        ->assertStatus(422)
        ->assertSee('name="pending_id" value="'.$pending->id.'"', false)
        ->assertSee('value="shop.example.com"', false)
        ->assertSee('myshopify.com', false);

    $this->postJson('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'shop.example.com'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['shop_domain']);

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(1);
});

it('escapes the submitted store domain when re-rendering the form', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => '"><script>alert(1)</script>'])
        ->assertStatus(422)
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('rejects expired or non-pending requests on submission', function (): void {
    installShop('acme-oauth.myshopify.com');

    $expired = McpOAuthPendingAuthorization::query()->create([
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => 'serialized-request',
        'resource' => 'https://mcp.example.test/mcp',
        'expires_at' => CarbonImmutable::now()->subSecond(),
    ]);

    $approved = McpOAuthPendingAuthorization::query()->create([
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => 'serialized-request',
        'resource' => 'https://mcp.example.test/mcp',
        'status' => OAuthPendingStatus::Approved,
        'expires_at' => CarbonImmutable::now()->addMinutes(5),
    ]);

    expect($this->post('/oauth/authorize', [
        'pending_id' => $expired->id,
        'shop_domain' => 'acme-oauth.myshopify.com',
    ])->status())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);

    expect($this->post('/oauth/authorize', [
        'pending_id' => $approved->id,
        'shop_domain' => 'acme-oauth.myshopify.com',
    ])->status())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
});

it('binds the pending authorization to the initiating browser with an http-only cookie and stores only its hash', function (): void {
    $client = createOAuthClient();

    $response = $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();

    $cookie = $response->getCookie('mcp_oauth_browser');
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getPath())->toBe('/oauth');

    $binding = (string) $cookie->getValue();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();
    $raw = (string) DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value('browser_binding_hash');

    expect(strlen($binding))->toBe(64)
        ->and($raw)->toBe(hash('sha256', $binding))
        ->and($raw)->not->toBe($binding)
        ->and($pending->matchesBrowserBinding($binding))->toBeTrue();
});

it('reuses the browser binding across concurrent authorization requests from the same browser', function (): void {
    $client = createOAuthClient();
    $binding = Str::random(64);

    $this->withCookie('mcp_oauth_browser', $binding)
        ->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $this->withCookie('mcp_oauth_browser', $binding)
        ->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();

    $pendings = McpOAuthPendingAuthorization::query()->get();

    expect($pendings)->toHaveCount(2)
        ->and($pendings->every(fn (McpOAuthPendingAuthorization $p): bool => $p->matchesBrowserBinding($binding)))->toBeTrue();
});

it('replaces a malformed browser binding cookie with a fresh one', function (): void {
    $client = createOAuthClient();

    $response = $this->withCookie('mcp_oauth_browser', 'short')
        ->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();

    $binding = (string) $response->getCookie('mcp_oauth_browser')?->getValue();

    expect(strlen($binding))->toBe(64)
        ->and(McpOAuthPendingAuthorization::query()->firstOrFail()->matchesBrowserBinding($binding))->toBeTrue();
});

it('asks for the store in plain language', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))
        ->assertOk()
        ->assertSee("Your store's Shopify address", false)
        ->assertSee('admin.shopify.com/store/')
        ->assertSee('<style>', false);
});

it('explains the difference when a store display name is entered', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $response = $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'Product Analytics Demo'])
        ->assertStatus(422)
        ->assertSee('looks like your store', false)
        ->assertSee('display name')
        ->assertSee('value="Product Analytics Demo"', false);

    expect($response->getCookie('mcp_oauth_store'))->toBeNull();

    $this->postJson('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'Product Analytics Demo'])
        ->assertStatus(422)
        ->assertJsonPath('errors.shop_domain.0', fn (string $message): bool => str_contains($message, 'display name'));
});

it('remembers the store on this browser after a valid submission', function (): void {
    $now = CarbonImmutable::parse('2026-12-03 10:00:00', 'UTC');
    CarbonImmutable::setTestNow($now);
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $response = $this->post('/oauth/authorize', [
        'pending_id' => $pending->id,
        'shop_domain' => 'https://admin.shopify.com/store/acme-oauth/apps/product-analytics',
    ]);

    $cookie = $response->getCookie('mcp_oauth_store');
    expect($cookie)->not->toBeNull()
        ->and($cookie->getValue())->toBe('acme-oauth')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getPath())->toBe('/oauth')
        ->and($cookie->getExpiresTime())->toBe($now->addDays(365)->getTimestamp());
});

it('does not remember a store that was rejected', function (): void {
    $client = createOAuthClient();

    $this->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $response = $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'shop.example.com'])
        ->assertStatus(422);

    expect($response->getCookie('mcp_oauth_store'))->toBeNull();
});

it('pre-fills the remembered store on the next connection', function (): void {
    $client = createOAuthClient();

    $this->withCookie('mcp_oauth_store', 'acme-oauth')
        ->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))
        ->assertOk()
        ->assertSee('name="shop_domain" value="acme-oauth"', false);
});

it('ignores a remembered store that is not a valid store name', function (string $value): void {
    $client = createOAuthClient();

    $this->withCookie('mcp_oauth_store', $value)
        ->get('/oauth/authorize?'.http_build_query(validAuthorizeQuery($client)))
        ->assertOk()
        ->assertSee('name="shop_domain" value=""', false)
        ->assertDontSee('<script>alert(1)</script>', false);
})->with([
    'markup' => ['"><script>alert(1)</script>'],
    'other domain' => ['shop.example.com'],
    'too long' => [str_repeat('a', 300)],
]);
