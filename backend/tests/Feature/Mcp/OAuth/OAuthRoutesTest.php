<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * @return list<string>
 */
function oauthRouteSignatures(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'oauth'))
        ->flatMap(static fn (RoutingRoute $route): array => array_map(
            static fn (string $method): string => "{$method} {$route->uri()}",
            array_diff($route->methods(), ['HEAD']),
        ))
        ->sort()
        ->values()
        ->all();
}

it('exposes only the OAuth endpoints the MCP flow uses', function (): void {
    expect(oauthRouteSignatures())->toBe([
        'GET oauth/authorize',
        'GET oauth/authorize/complete',
        'POST oauth/authorize',
        'POST oauth/register',
        'POST oauth/token',
    ]);
});

it('keeps the token endpoint named for discovery metadata and rate limited', function (): void {
    $route = Route::getRoutes()->getByName('passport.token');

    expect($route)->not->toBeNull()
        ->and($route?->uri())->toBe('oauth/token')
        ->and($route?->gatherMiddleware())->toContain('throttle:mcp-oauth');

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('token_endpoint', url('/oauth/token'));
});

it('rate limits authorize and registration per client IP', function (string $method, string $uri): void {
    expect(Route::getRoutes()->match(request()->create($uri, $method))->gatherMiddleware())
        ->toContain('throttle:mcp-oauth');
})->with([
    ['GET', '/oauth/authorize'],
    ['POST', '/oauth/authorize'],
    ['POST', '/oauth/register'],
]);

it('answers 429 once a client IP exceeds the registration limit', function (): void {
    config()->set('mcp.redirect_domains', ['https://connector.example']);
    $payload = ['client_name' => 'Connector', 'redirect_uris' => ['https://evil.example/callback']];

    foreach (range(1, 10) as $attempt) {
        $this->postJson('/oauth/register', $payload)->assertStatus(400);
    }

    $this->postJson('/oauth/register', $payload)->assertStatus(429);
});

it('answers 429 once a client IP exceeds the authorize limit', function (): void {
    foreach (range(1, 30) as $attempt) {
        $this->get('/oauth/authorize?client_id=unknown')->assertStatus(400);
    }

    $this->get('/oauth/authorize?client_id=unknown')->assertStatus(429);
});
