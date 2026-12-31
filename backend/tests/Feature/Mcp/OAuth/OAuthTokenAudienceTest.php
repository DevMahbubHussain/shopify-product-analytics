<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateMcp;
use App\Mcp\Support\McpPrincipal;
use App\Models\McpConsent;
use App\Models\McpOAuthGrant;
use App\Models\Shop;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\AccessToken as BridgeAccessToken;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope as BridgeScope;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\ResourceServer;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->shopId = installShop('acme-oauth.myshopify.com');
    $this->shop = Shop::findOrFail($this->shopId);

    // Grant merchant consent
    McpConsent::create([
        'shop_id' => $this->shopId,
        'platform' => 'shopify',
        'granted_by_staff_ref' => 'gid://shopify/Staff/1',
        'policy_version' => 'v1.0',
        'granted_at' => CarbonImmutable::now(),
    ]);

    // Active Pro subscription
    Subscription::create([
        'shop_id' => $this->shopId,
        'plan_key' => 'pro',
        'status' => 'ACTIVE',
        'shopify_subscription_gid' => 'gid://shopify/AppSubscription/123',
    ]);
});

describe('OAuth Token Authentication & Audience Verification', function (): void {
    it('returns 401 with RFC 9728 resource_metadata in WWW-Authenticate header when unauthenticated', function (): void {
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'tools/list',
            'id' => 1,
        ]);

        $response->assertStatus(401);
        $wwwAuth = (string) $response->headers->get('WWW-Authenticate');

        expect($wwwAuth)->toContain('resource_metadata=')
            ->and($wwwAuth)->toContain('/.well-known/oauth-protected-resource');
    });

    it('rejects a bearer that is only an access token id, even for a valid token and active grant', function (): void {
        $client = Client::create([
            'id' => (string) Str::uuid(),
            'name' => 'Connector',
            'secret' => Str::random(40),
            'redirect_uris' => ['https://connector.example/callback'],
            'grant_types' => ['authorization_code'],
            'revoked' => false,
        ]);

        $tokenId = Str::random(80);
        Token::create([
            'id' => $tokenId,
            'client_id' => $client->id,
            'user_id' => null,
            'scopes' => json_encode(['mcp:use']),
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        McpOAuthGrant::create([
            'shop_id' => $this->shopId,
            'oauth_access_token_id' => $tokenId,
            'client_id' => (string) $client->id,
            'client_name' => 'Connector',
            'created_by_staff_ref' => 'staff-1',
            'resource' => 'https://mcp.example.test/mcp',
            'scopes' => ['mcp:use'],
            'revoked_at' => null,
        ]);

        $this->withHeaders(['Authorization' => 'Bearer oauth_'.$tokenId])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1])
            ->assertStatus(401);
    });

    it('rejects an arbitrary bearer that is neither a static token nor a signed access token', function (): void {
        $this->withHeaders(['Authorization' => 'Bearer '.Str::random(60)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1])
            ->assertStatus(401);
    });
});

/**
 * @param  list<string>  $scopes
 */
function mintOAuthAccessToken(Client $client, ?string $userId, array $scopes = ['mcp:use'], bool $revoked = false): string
{
    $tokenId = bin2hex(random_bytes(40));
    $expiresAt = CarbonImmutable::now()->addHour();

    Token::create([
        'id' => $tokenId,
        'client_id' => $client->id,
        'user_id' => Str::isUuid((string) $userId) ? $userId : null,
        'scopes' => $scopes,
        'revoked' => $revoked,
        'expires_at' => $expiresAt,
    ]);

    $entity = new BridgeAccessToken(
        $userId,
        array_map(static fn (string $scope): BridgeScope => new BridgeScope($scope), $scopes),
        new BridgeClient((string) $client->id, $client->name, $client->redirect_uris),
    );
    $entity->setIdentifier($tokenId);
    $entity->setExpiryDateTime(new DateTimeImmutable($expiresAt->toIso8601String()));
    $entity->setPrivateKey(new CryptKey('file://'.Passport::keyPath('oauth-private.key'), null, false));

    return $entity->toString();
}

function oauthTestClient(): Client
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

describe('OAuth grant resolution by subject', function (): void {
    beforeEach(function (): void {
        config()->set('mcp.public_url', 'https://mcp.example.test/mcp');

        Route::middleware([AuthenticateMcp::class])->post('/_test/mcp/oauth', function (Request $request) {
            /** @var McpPrincipal $principal */
            $principal = $request->attributes->get('mcp_principal');

            return response()->json([
                'shop_id' => $principal->shopId,
                'connection_id' => $principal->connectionId,
                'connection_type' => $principal->connectionType,
                'staff_ref' => $principal->staffRef,
            ]);
        });

        $this->client = oauthTestClient();
        $this->grant = McpOAuthGrant::create([
            'shop_id' => $this->shopId,
            'oauth_access_token_id' => null,
            'client_id' => (string) $this->client->id,
            'client_name' => 'Connector',
            'created_by_staff_ref' => 'staff-oauth',
            'resource' => 'https://mcp.example.test/mcp',
            'scopes' => ['mcp:use'],
            'activated_at' => now(),
        ]);
    });

    it('resolves the grant from the token subject and builds an oauth principal', function (): void {
        $jwt = mintOAuthAccessToken($this->client, $this->grant->id);

        $this->withHeaders(['Authorization' => 'Bearer '.$jwt])
            ->postJson('/_test/mcp/oauth')
            ->assertOk()
            ->assertExactJson([
                'shop_id' => $this->shopId,
                'connection_id' => $this->grant->id,
                'connection_type' => 'oauth',
                'staff_ref' => 'staff-oauth',
            ]);
    });

    it('keeps working after a refresh issues a new access token id for the same grant', function (): void {
        $first = mintOAuthAccessToken($this->client, $this->grant->id);
        $refreshed = mintOAuthAccessToken($this->client, $this->grant->id);

        $this->withHeaders(['Authorization' => 'Bearer '.$first])->postJson('/_test/mcp/oauth')->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer '.$refreshed])->postJson('/_test/mcp/oauth')->assertOk();
    });

    it('rejects tokens that cannot be tied to an active matching grant', function (string $case): void {
        $jwt = match ($case) {
            'revoked grant' => tap(mintOAuthAccessToken($this->client, $this->grant->id), fn () => $this->grant->update(['revoked_at' => now()])),
            'never activated' => tap(mintOAuthAccessToken($this->client, $this->grant->id), fn () => $this->grant->update(['activated_at' => null])),
            'revoked token' => mintOAuthAccessToken($this->client, $this->grant->id, revoked: true),
            'other client' => mintOAuthAccessToken(oauthTestClient(), $this->grant->id),
            'other resource' => tap(mintOAuthAccessToken($this->client, $this->grant->id), fn () => $this->grant->update(['resource' => 'https://other.example.test/mcp'])),
            'missing scope' => mintOAuthAccessToken($this->client, $this->grant->id, scopes: []),
            'no subject' => mintOAuthAccessToken($this->client, null),
            'non-uuid subject' => mintOAuthAccessToken($this->client, 'user-42'),
            'unknown grant' => mintOAuthAccessToken($this->client, (string) Str::uuid()),
        };

        $this->withHeaders(['Authorization' => 'Bearer '.$jwt])
            ->postJson('/_test/mcp/oauth')
            ->assertStatus(401)
            ->assertJson(['error' => 'invalid_token']);
    })->with([
        'revoked grant', 'never activated', 'revoked token', 'other client', 'other resource',
        'missing scope', 'no subject', 'non-uuid subject', 'unknown grant',
    ]);

    it('lets infrastructure failures surface as errors instead of asking clients to re-authenticate', function (): void {
        $failing = Mockery::mock(ResourceServer::class);
        $failing->shouldReceive('validateAuthenticatedRequest')->andThrow(new RuntimeException('database unavailable'));
        $this->app->instance(ResourceServer::class, $failing);
        $this->withoutExceptionHandling();

        expect(fn () => $this->withHeaders(['Authorization' => 'Bearer '.Str::random(60)])->postJson('/_test/mcp/oauth'))
            ->toThrow(RuntimeException::class, 'database unavailable');
    });

    it('points resource_metadata at the path-specific protected resource document and keeps the error code', function (): void {
        $header = (string) $this->withHeaders(['Authorization' => 'Bearer '.Str::random(60)])
            ->postJson('/_test/mcp/oauth')
            ->assertStatus(401)
            ->headers->get('WWW-Authenticate');

        expect($header)->toContain('error="invalid_token"')
            ->and($header)->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource/_test/mcp/oauth').'"');
    });
});
