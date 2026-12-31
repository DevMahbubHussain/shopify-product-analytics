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
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

uses(RefreshDatabase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function pendingAuthorization(array $overrides = []): McpOAuthPendingAuthorization
{
    return McpOAuthPendingAuthorization::query()->create([
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => 'serialized-request',
        'resource' => 'https://mcp.example.test/mcp',
        'expires_at' => CarbonImmutable::now()->addMinutes(10),
        ...$overrides,
    ]);
}

it('stores the authorization request encrypted and reads it back', function (): void {
    $pending = pendingAuthorization(['auth_request' => 'secret-request-payload']);

    $raw = (string) DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value('auth_request');

    expect($raw)->not->toContain('secret-request-payload')
        ->and(Crypt::decryptString($raw))->toBe('secret-request-payload')
        ->and($pending->fresh()->auth_request)->toBe('secret-request-payload');
});

it('casts status to the lifecycle enum and defaults to pending', function (): void {
    $pending = pendingAuthorization()->fresh();

    expect($pending->status)->toBe(OAuthPendingStatus::Pending);

    $pending->update(['status' => OAuthPendingStatus::Approved]);

    expect($pending->fresh()->status)->toBe(OAuthPendingStatus::Approved)
        ->and(DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value('status'))->toBe('approved');
});

it('is expired at and after expires_at, not before', function (): void {
    $expiresAt = CarbonImmutable::parse('2026-11-25 10:10:00.000000', 'UTC');
    $pending = pendingAuthorization(['expires_at' => $expiresAt]);

    CarbonImmutable::setTestNow($expiresAt->subMicrosecond());
    expect($pending->isExpired())->toBeFalse();

    CarbonImmutable::setTestNow($expiresAt);
    expect($pending->isExpired())->toBeTrue();

    CarbonImmutable::setTestNow($expiresAt->addSecond());
    expect($pending->isExpired())->toBeTrue();
});

it('is pending and valid only when pending and not expired', function (): void {
    expect(pendingAuthorization()->isPendingAndValid())->toBeTrue()
        ->and(pendingAuthorization(['status' => OAuthPendingStatus::Approved])->isPendingAndValid())->toBeFalse()
        ->and(pendingAuthorization(['expires_at' => CarbonImmutable::now()->subSecond()])->isPendingAndValid())->toBeFalse();
});

it('scopes to requests still awaiting approval', function (): void {
    $waiting = pendingAuthorization();
    pendingAuthorization(['expires_at' => CarbonImmutable::now()->subMinute()]);
    pendingAuthorization(['status' => OAuthPendingStatus::Denied]);
    pendingAuthorization(['status' => OAuthPendingStatus::Completed]);

    expect(McpOAuthPendingAuthorization::query()->awaitingApproval()->pluck('id')->all())->toBe([$waiting->id]);
});

it('belongs to the approving shop', function (): void {
    $shopId = installShop('pending-model.myshopify.com');
    $pending = pendingAuthorization(['shop_id' => $shopId, 'status' => OAuthPendingStatus::Approved]);

    expect($pending->shop)->toBeInstanceOf(Shop::class)
        ->and($pending->shop->id)->toBe($shopId);
});

it('keeps microseconds on its timestamps', function (): void {
    $instant = CarbonImmutable::parse('2026-11-25 10:00:00.123456', 'UTC');
    CarbonImmutable::setTestNow($instant);

    $pending = pendingAuthorization(['expires_at' => $instant->addMinutes(10)]);

    $micros = DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)
        ->value(DB::raw("to_char(expires_at AT TIME ZONE 'UTC', 'US')"));

    expect($micros)->toBe('123456');
});

it('matches only the browser binding it was created with and fails closed without one', function (): void {
    $binding = Str::random(64);
    $bound = pendingAuthorization(['browser_binding_hash' => hash('sha256', $binding)]);
    $unbound = pendingAuthorization();

    expect($bound->matchesBrowserBinding($binding))->toBeTrue()
        ->and($bound->matchesBrowserBinding(Str::random(64)))->toBeFalse()
        ->and($bound->matchesBrowserBinding(null))->toBeFalse()
        ->and($bound->matchesBrowserBinding(''))->toBeFalse()
        ->and($unbound->matchesBrowserBinding($binding))->toBeFalse()
        ->and($bound->toArray())->not->toHaveKey('browser_binding_hash');
});

it('prunes requests that expired more than a day ago and keeps the rest', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:00:00', 'UTC'));

    $stale = pendingAuthorization(['expires_at' => CarbonImmutable::now()->subDay()->subSecond()]);
    $staleCompleted = pendingAuthorization(['status' => OAuthPendingStatus::Completed, 'expires_at' => CarbonImmutable::now()->subDays(3)]);
    $recentlyExpired = pendingAuthorization(['expires_at' => CarbonImmutable::now()->subHour()]);
    $live = pendingAuthorization();

    $this->artisan('model:prune', ['--model' => [McpOAuthPendingAuthorization::class]])->assertSuccessful();

    expect(McpOAuthPendingAuthorization::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$recentlyExpired->id, $live->id])->sort()->values()->all());
});

it('restores the stored authorization request with only the expected classes', function (): void {
    $request = new AuthorizationRequest;
    $request->setClient(new Client((string) Str::uuid(), 'Connector', ['https://connector.example/callback']));
    $request->setScopes([new Scope('mcp:use')]);
    $request->setState('state-xyz');
    $request->setCodeChallenge('challenge');
    $request->setCodeChallengeMethod('S256');

    $restored = pendingAuthorization(['auth_request' => serialize($request)])->fresh()?->authorizationRequest();

    expect($restored)->toBeInstanceOf(AuthorizationRequestInterface::class)
        ->and($restored?->getState())->toBe('state-xyz')
        ->and($restored?->getClient()->getName())->toBe('Connector')
        ->and($restored?->getScopes()[0]->getIdentifier())->toBe('mcp:use');
});

it('refuses stored payloads that are not a clean authorization request', function (string $payload): void {
    expect(fn () => pendingAuthorization(['auth_request' => $payload])->fresh()?->authorizationRequest())
        ->toThrow(RuntimeException::class, 'authorization request');
})->with([
    'foreign class' => [serialize(new ArrayObject(['x' => 1]))],
    'foreign class nested in request' => [str_replace(
        'O:'.strlen(Client::class).':"'.Client::class.'"',
        'O:11:"ArrayObject"',
        serialize(tap(new AuthorizationRequest, fn ($r) => $r->setClient(new Client('id', 'n', ['https://x/cb']))))
    )],
    'scalar' => [serialize('just a string')],
    'garbage' => ['not-serialized'],
]);

it('stores the completion token encrypted and hides it from serialization', function (): void {
    $token = Str::random(64);
    $pending = pendingAuthorization(['completion_token' => $token]);

    $raw = (string) DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value('completion_token');

    expect($raw)->not->toContain($token)
        ->and(Crypt::decryptString($raw))->toBe($token)
        ->and($pending->fresh()?->completion_token)->toBe($token)
        ->and($pending->toArray())->not->toHaveKey('completion_token');
});

it('matches only the issued completion token and fails closed without one', function (): void {
    $token = Str::random(64);
    $issued = pendingAuthorization(['completion_token' => $token])->fresh();
    $notIssued = pendingAuthorization()->fresh();

    expect($issued?->matchesCompletionToken($token))->toBeTrue()
        ->and($issued?->matchesCompletionToken(Str::random(64)))->toBeFalse()
        ->and($issued?->matchesCompletionToken(substr($token, 0, 63)))->toBeFalse()
        ->and($issued?->matchesCompletionToken(null))->toBeFalse()
        ->and($issued?->matchesCompletionToken(''))->toBeFalse()
        ->and($notIssued?->matchesCompletionToken($token))->toBeFalse()
        ->and($notIssued?->matchesCompletionToken(''))->toBeFalse();
});
