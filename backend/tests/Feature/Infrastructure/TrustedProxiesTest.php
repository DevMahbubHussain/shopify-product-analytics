<?php

declare(strict_types=1);

/**
 * @return array<string, string>
 */
function forwardedHeaders(): array
{
    return [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'tunnel.example.test',
        'X-Forwarded-Port' => '443',
    ];
}

beforeEach(function (): void {
    config()->set('mcp.authorization_server', null);
});

it('reads trusted proxies from TRUSTED_PROXIES and trusts none by default', function (): void {
    expect(require base_path('config/trustedproxy.php'))->toBe(['proxies' => null]);
});

it('ignores forwarded headers when no proxy is trusted', function (): void {
    config()->set('trustedproxy.proxies', null);

    $this->withHeaders(forwardedHeaders())
        ->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', rtrim((string) config('app.url'), '/'));
});

it('builds https OAuth URLs from forwarded headers when every proxy is trusted', function (): void {
    config()->set('trustedproxy.proxies', '*');

    $this->withHeaders(forwardedHeaders())
        ->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', 'https://tunnel.example.test/mcp')
        ->assertJsonPath('authorization_servers.0', 'https://tunnel.example.test');

    $this->withHeaders(forwardedHeaders())
        ->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('authorization_endpoint', 'https://tunnel.example.test/oauth/authorize')
        ->assertJsonPath('token_endpoint', 'https://tunnel.example.test/oauth/token');
});

it('trusts forwarded headers only from listed proxy addresses', function (): void {
    config()->set('trustedproxy.proxies', '10.0.0.1, 10.0.0.2');

    $this->withHeaders(forwardedHeaders())
        ->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', rtrim((string) config('app.url'), '/'));

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
        ->withHeaders(forwardedHeaders())
        ->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', 'https://tunnel.example.test');
});
