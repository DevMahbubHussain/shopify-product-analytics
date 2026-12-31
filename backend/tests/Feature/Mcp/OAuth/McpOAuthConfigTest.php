<?php

declare(strict_types=1);

use App\Models\McpOAuthPendingAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Client;

uses(RefreshDatabase::class);

function configTestClient(): Client
{
    return Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => ['https://connector.example/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
}

/**
 * @return array<string, string>
 */
function configTestQuery(Client $client, string $resource): array
{
    $challenge = rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '=');

    return [
        'client_id' => (string) $client->id,
        'redirect_uri' => 'https://connector.example/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-xyz',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'resource' => $resource,
    ];
}

it('exposes the OAuth keys the MCP server depends on', function (): void {
    foreach (['public_url', 'authorization_server', 'redirect_domains', 'custom_schemes', 'shopify_app_handle'] as $key) {
        expect(array_key_exists($key, (array) config('mcp')))->toBeTrue("Missing config key [mcp.{$key}].");
    }

    expect(config('mcp.public_url'))->toBeString()->not->toBeEmpty()
        ->and(config('mcp.public_url'))->not->toEndWith('/')
        ->and(config('mcp.redirect_domains'))->toBeArray()
        ->and(config('mcp.custom_schemes'))->toBeArray();
});

it('checks the resource against the configured MCP URL, never the request Host header', function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    $client = configTestClient();

    $spoofed = $this->withHeader('Host', 'attacker.example')
        ->get('http://attacker.example/oauth/authorize?'.http_build_query(configTestQuery($client, 'http://attacker.example/mcp')))
        ->assertStatus(302);

    expect((string) $spoofed->headers->get('Location'))->toContain('error=invalid_target');

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(0);

    $this->withHeader('Host', 'attacker.example')
        ->get('http://attacker.example/oauth/authorize?'.http_build_query(configTestQuery($client, 'https://mcp.example.test/mcp')))
        ->assertOk();
});

it('builds the admin approval URL from the configured app handle', function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    config()->set('mcp.shopify_app_handle', 'custom-handle');
    installShop('acme-config.myshopify.com');
    $client = configTestClient();

    $this->get('/oauth/authorize?'.http_build_query(configTestQuery($client, 'https://mcp.example.test/mcp')))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'acme-config.myshopify.com'])
        ->assertRedirect("https://admin.shopify.com/store/acme-config/apps/custom-handle/app/mcp/authorize?request={$pending->id}");
});

it('fails closed when the app handle is not configured', function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    config()->set('mcp.shopify_app_handle', null);
    installShop('acme-config.myshopify.com');
    $client = configTestClient();

    $this->get('/oauth/authorize?'.http_build_query(configTestQuery($client, 'https://mcp.example.test/mcp')))->assertOk();
    $pending = McpOAuthPendingAuthorization::query()->firstOrFail();

    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/oauth/authorize', ['pending_id' => $pending->id, 'shop_domain' => 'acme-config.myshopify.com']))
        ->toThrow(RuntimeException::class, 'mcp.shopify_app_handle');
});

it('limits dynamic client registration to configured redirect domains', function (): void {
    config()->set('mcp.redirect_domains', ['https://allowed.example']);

    $this->postJson('/oauth/register', ['client_name' => 'Connector', 'redirect_uris' => ['https://evil.example/callback']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    $this->postJson('/oauth/register', ['client_name' => 'Connector', 'redirect_uris' => ['https://allowed.example/callback']])
        ->assertCreated();
});

it('rejects every external redirect host when no redirect domains are configured', function (): void {
    config()->set('mcp.redirect_domains', []);

    $this->postJson('/oauth/register', ['client_name' => 'Connector', 'redirect_uris' => ['https://connector.example/callback']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
});

it('allows localhost redirects for development only when localhost is listed', function (): void {
    config()->set('mcp.redirect_domains', ['https://connector.example', 'http://localhost']);

    $this->postJson('/oauth/register', ['client_name' => 'Local', 'redirect_uris' => ['http://localhost:6274/callback']])
        ->assertCreated();
    $this->postJson('/oauth/register', ['client_name' => 'Allowed', 'redirect_uris' => ['https://connector.example/callback']])
        ->assertCreated();
    $this->postJson('/oauth/register', ['client_name' => 'Other', 'redirect_uris' => ['https://other.example/callback']])
        ->assertStatus(400);
});
