<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;

beforeEach(function (): void {
    config()->set('mcp.authorization_server', null);
});

it('keeps the request scheme when APP_URL is http', function (): void {
    config()->set('app.url', 'http://localhost:8000');
    (new AppServiceProvider($this->app))->boot();

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('token_endpoint', 'http://localhost:8000/oauth/token');
});

it('generates https URLs when APP_URL is https, even if the proxy does not forward the scheme', function (): void {
    config()->set('app.url', 'https://tunnel.example.test');
    (new AppServiceProvider($this->app))->boot();

    $this->withHeaders(['Host' => 'tunnel.example.test'])
        ->getJson('http://tunnel.example.test/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', 'https://tunnel.example.test')
        ->assertJsonPath('authorization_endpoint', 'https://tunnel.example.test/oauth/authorize')
        ->assertJsonPath('token_endpoint', 'https://tunnel.example.test/oauth/token')
        ->assertJsonPath('registration_endpoint', 'https://tunnel.example.test/oauth/register');

    $this->withHeaders(['Host' => 'tunnel.example.test'])
        ->getJson('http://tunnel.example.test/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', 'https://tunnel.example.test/mcp')
        ->assertJsonPath('authorization_servers.0', 'https://tunnel.example.test');
});
