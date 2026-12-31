<?php

declare(strict_types=1);

use App\Enums\OAuthPendingStatus;
use App\Models\McpConsent;
use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope as BridgeScope;
use Laravel\Passport\Client;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

uses(RefreshDatabase::class);

const APPROVAL_SHOP = 'acme.myshopify.com';
const OTHER_SHOP = 'other.myshopify.com';
const STAFF_REF = 'gid://shopify/StaffMember/1001';

beforeEach(function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:00:00.000000', 'UTC'));

    $this->shopId = installShop(APPROVAL_SHOP);
    $this->otherShopId = installShop(OTHER_SHOP);
    makeShopEligible($this->shopId);
    makeShopEligible($this->otherShopId);

    $this->client = Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => ['https://connector.example/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function makeShopEligible(string $shopId): void
{
    DB::table('subscriptions')->insert([
        'id' => (string) Str::uuid(),
        'shop_id' => $shopId,
        'shopify_subscription_gid' => 'gid://shopify/AppSubscription/'.random_int(10000, 99999),
        'plan_key' => 'pro',
        'status' => 'ACTIVE',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    McpConsent::create([
        'shop_id' => $shopId,
        'platform' => 'shopify',
        'granted_by_staff_ref' => STAFF_REF,
        'policy_version' => 'v1.0',
        'granted_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pendingRequest(Client $client, array $overrides = []): McpOAuthPendingAuthorization
{
    $authRequest = new AuthorizationRequest;
    $authRequest->setClient(new BridgeClient((string) $client->id, $client->name, $client->redirect_uris));
    $authRequest->setScopes([new BridgeScope('mcp:use')]);
    $authRequest->setState('state-xyz');
    $authRequest->setRedirectUri('https://connector.example/callback');
    $authRequest->setCodeChallenge(rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='));
    $authRequest->setCodeChallengeMethod('S256');

    return McpOAuthPendingAuthorization::query()->create([
        'client_id' => (string) $client->id,
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => serialize($authRequest),
        'resource' => 'https://mcp.example.test/mcp',
        'browser_binding_hash' => hash('sha256', Str::random(64)),
        'expires_at' => CarbonImmutable::now()->addMinutes(10),
        ...$overrides,
    ]);
}

/**
 * Expected URL for a decided request: built from the token stored at decision time.
 */
function completeUrlFor(McpOAuthPendingAuthorization $pending): string
{
    $token = (string) $pending->fresh()?->completion_token;

    expect($token)->toMatch('/^[A-Za-z0-9]{64}$/');

    return rtrim((string) config('app.url'), '/').'/oauth/authorize/complete?'.http_build_query([
        'request' => $pending->id,
        'token' => $token,
    ]);
}

function decide(string $decision, string $pendingId, string $shop = APPROVAL_SHOP, ?string $staffRef = STAFF_REF): TestResponse
{
    return s2sPost(
        "/internal/v1/mcp/oauth/{$decision}",
        array_filter(['pending_id' => $pendingId, 'staff_ref' => $staffRef], static fn (?string $v): bool => $v !== null),
        $shop,
    );
}

describe('GET /internal/v1/mcp/oauth/pending/{id}', function (): void {
    it('returns consent-screen data and eligibility without the stored authorization request', function (): void {
        $pending = pendingRequest($this->client);

        $response = s2sGet("/internal/v1/mcp/oauth/pending/{$pending->id}", APPROVAL_SHOP)
            ->assertOk()
            ->assertExactJson([
                'pending' => [
                    'id' => $pending->id,
                    'status' => 'pending',
                    'client_name' => 'Connector',
                    'redirect_host' => 'connector.example',
                    'scopes' => ['mcp:use'],
                    'expires_at' => '2026-12-03T12:10:00+00:00',
                ],
                'eligibility' => [
                    'plan_allows_mcp' => true,
                    'has_consent' => true,
                ],
            ]);

        expect((string) $response->getContent())
            ->not->toContain('auth_request')
            ->not->toContain('browser_binding')
            ->not->toContain('code_challenge');
    });

    it('reports eligibility gaps so the consent screen can explain them', function (): void {
        DB::table('subscriptions')->where('shop_id', $this->shopId)->delete();
        McpConsent::query()->where('shop_id', $this->shopId)->delete();
        $pending = pendingRequest($this->client);

        s2sGet("/internal/v1/mcp/oauth/pending/{$pending->id}", APPROVAL_SHOP)
            ->assertOk()
            ->assertJsonPath('eligibility.plan_allows_mcp', false)
            ->assertJsonPath('eligibility.has_consent', false);
    });

    it('answers 404 for unknown ids, malformed ids and requests bound to another shop', function (): void {
        $boundElsewhere = pendingRequest($this->client, [
            'status' => OAuthPendingStatus::Approved,
            'shop_id' => $this->otherShopId,
            'approved_by_staff_ref' => STAFF_REF,
        ]);

        s2sGet('/internal/v1/mcp/oauth/pending/'.Str::uuid(), APPROVAL_SHOP)->assertNotFound();
        s2sGet('/internal/v1/mcp/oauth/pending/not-a-uuid', APPROVAL_SHOP)->assertNotFound();
        s2sGet("/internal/v1/mcp/oauth/pending/{$boundElsewhere->id}", APPROVAL_SHOP)->assertNotFound();
    });

    it('answers 410 once the request has expired, at the exact boundary', function (): void {
        $pending = pendingRequest($this->client, ['expires_at' => CarbonImmutable::now()]);

        s2sGet("/internal/v1/mcp/oauth/pending/{$pending->id}", APPROVAL_SHOP)
            ->assertStatus(410)
            ->assertJsonPath('error', 'expired');
    });
});

describe('POST /internal/v1/mcp/oauth/approve', function (): void {
    it('binds the request to the shop and staff member and creates exactly one grant', function (): void {
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id)
            ->assertOk()
            ->assertExactJson(['complete_url' => completeUrlFor($pending)]);

        $pending->refresh();
        $grant = McpOAuthGrant::query()->sole();

        expect($pending->status)->toBe(OAuthPendingStatus::Approved)
            ->and($pending->shop_id)->toBe($this->shopId)
            ->and($pending->approved_by_staff_ref)->toBe(STAFF_REF)
            ->and($pending->grant_id)->toBe($grant->id)
            ->and($grant->shop_id)->toBe($this->shopId)
            ->and($grant->client_id)->toBe((string) $this->client->id)
            ->and($grant->client_name)->toBe('Connector')
            ->and($grant->created_by_staff_ref)->toBe(STAFF_REF)
            ->and($grant->resource)->toBe('https://mcp.example.test/mcp')
            ->and($grant->pending_authorization_id)->toBe($pending->id)
            ->and($grant->oauth_access_token_id)->toBeNull()
            ->and($grant->scopes)->toBe(['mcp:use'])
            ->and($grant->revoked_at)->toBeNull();
    });

    it('is idempotent when the same shop approves again', function (): void {
        $pending = pendingRequest($this->client);

        $first = decide('approve', $pending->id)->assertOk()->json('complete_url');
        decide('approve', $pending->id, staffRef: 'gid://shopify/StaffMember/2002')
            ->assertOk()
            ->assertExactJson(['complete_url' => $first]);

        expect($first)->toBe(completeUrlFor($pending))
            ->and(McpOAuthGrant::query()->count())->toBe(1)
            ->and($pending->fresh()?->approved_by_staff_ref)->toBe(STAFF_REF);
    });

    it('hides a request already approved by another shop', function (): void {
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id, OTHER_SHOP)->assertOk();
        decide('approve', $pending->id)->assertNotFound();

        expect(McpOAuthGrant::query()->sole()->shop_id)->toBe($this->otherShopId);
    });

    it('refuses to approve a request the same shop already denied', function (): void {
        $pending = pendingRequest($this->client);

        decide('deny', $pending->id)->assertOk();
        decide('approve', $pending->id)
            ->assertStatus(409)
            ->assertJsonPath('error', 'already_decided');

        expect(McpOAuthGrant::query()->count())->toBe(0)
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Denied);
    });

    it('refuses completed requests', function (): void {
        $pending = pendingRequest($this->client, [
            'status' => OAuthPendingStatus::Completed,
            'shop_id' => $this->shopId,
            'approved_by_staff_ref' => STAFF_REF,
        ]);

        decide('approve', $pending->id)->assertStatus(409)->assertJsonPath('error', 'already_decided');
    });

    it('answers 410 for expired requests at the boundary and accepts them one microsecond earlier', function (): void {
        $expired = pendingRequest($this->client, ['expires_at' => CarbonImmutable::now()]);
        $justValid = pendingRequest($this->client, ['expires_at' => CarbonImmutable::now()->addMicrosecond()]);

        decide('approve', $expired->id)->assertStatus(410)->assertJsonPath('error', 'expired');
        decide('approve', $justValid->id)->assertOk();

        expect($expired->fresh()?->status)->toBe(OAuthPendingStatus::Pending)
            ->and(McpOAuthGrant::query()->sole()->pending_authorization_id)->toBe($justValid->id);
    });

    it('requires a Pro plan', function (): void {
        DB::table('subscriptions')->where('shop_id', $this->shopId)->delete();
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id)->assertForbidden()->assertJsonPath('error', 'entitlement_denied');

        expect(McpOAuthGrant::query()->count())->toBe(0)
            ->and($pending->fresh()?->status)->toBe(OAuthPendingStatus::Pending);
    });

    it('requires active data-sharing consent', function (): void {
        McpConsent::query()->where('shop_id', $this->shopId)->update(['withdrawn_at' => now()]);
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id)->assertForbidden()->assertJsonPath('error', 'consent_required');

        expect(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('refuses when the client was revoked after the flow started', function (): void {
        $pending = pendingRequest($this->client);
        $this->client->forceFill(['revoked' => true])->save();

        decide('approve', $pending->id)->assertStatus(409)->assertJsonPath('error', 'client_revoked');

        expect(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('refuses when the stored resource no longer matches the MCP endpoint', function (): void {
        $pending = pendingRequest($this->client);
        config()->set('mcp.public_url', 'https://mcp.moved.example/mcp');

        decide('approve', $pending->id)->assertStatus(409)->assertJsonPath('error', 'resource_mismatch');

        expect(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('refuses uninstalled shops', function (): void {
        Shop::query()->whereKey($this->shopId)->update(['status' => 'uninstalled']);
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id)->assertForbidden();

        expect(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('validates pending_id and staff_ref', function (array $body): void {
        s2sPost('/internal/v1/mcp/oauth/approve', $body, APPROVAL_SHOP)->assertUnprocessable();

        expect(McpOAuthGrant::query()->count())->toBe(0);
    })->with([
        'missing pending_id' => [['staff_ref' => STAFF_REF]],
        'malformed pending_id' => [['pending_id' => 'abc', 'staff_ref' => STAFF_REF]],
        'missing staff_ref' => [['pending_id' => '00000000-0000-4000-8000-000000000000']],
        'blank staff_ref' => [['pending_id' => '00000000-0000-4000-8000-000000000000', 'staff_ref' => '   ']],
        'staff_ref too long' => [['pending_id' => '00000000-0000-4000-8000-000000000000', 'staff_ref' => str_repeat('s', 65)]],
        'array staff_ref' => [['pending_id' => '00000000-0000-4000-8000-000000000000', 'staff_ref' => ['x']]],
    ]);

    it('ignores any shop identifier in the body and uses the signed shop only', function (): void {
        $pending = pendingRequest($this->client);

        s2sPost('/internal/v1/mcp/oauth/approve', [
            'pending_id' => $pending->id,
            'staff_ref' => STAFF_REF,
            'shop_id' => $this->otherShopId,
            'shop_domain' => OTHER_SHOP,
        ], APPROVAL_SHOP)->assertOk();

        expect(McpOAuthGrant::query()->sole()->shop_id)->toBe($this->shopId);
    });

    it('rejects unsigned requests', function (): void {
        $pending = pendingRequest($this->client);

        $this->postJson('/internal/v1/mcp/oauth/approve', ['pending_id' => $pending->id, 'staff_ref' => STAFF_REF])
            ->assertUnauthorized();

        expect(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('stores decision timestamps with microsecond precision', function (): void {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:00:00.123456', 'UTC'));
        $pending = pendingRequest($this->client);

        decide('approve', $pending->id)->assertOk();

        $grantId = (string) McpOAuthGrant::query()->value('id');

        expect(DB::table('mcp_oauth_grants')->where('id', $grantId)->value(DB::raw("to_char(created_at AT TIME ZONE 'UTC', 'US')")))->toBe('123456')
            ->and(DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value(DB::raw("to_char(updated_at AT TIME ZONE 'UTC', 'US')")))->toBe('123456');
    });
});

describe('POST /internal/v1/mcp/oauth/deny', function (): void {
    it('marks the request denied for the shop and staff member without creating a grant', function (): void {
        $pending = pendingRequest($this->client);

        decide('deny', $pending->id)
            ->assertOk()
            ->assertExactJson(['complete_url' => completeUrlFor($pending)]);

        $pending->refresh();

        expect($pending->status)->toBe(OAuthPendingStatus::Denied)
            ->and($pending->shop_id)->toBe($this->shopId)
            ->and($pending->approved_by_staff_ref)->toBe(STAFF_REF)
            ->and($pending->grant_id)->toBeNull()
            ->and(McpOAuthGrant::query()->count())->toBe(0);
    });

    it('lets merchants deny without a Pro plan or consent', function (): void {
        DB::table('subscriptions')->where('shop_id', $this->shopId)->delete();
        McpConsent::query()->where('shop_id', $this->shopId)->delete();
        $pending = pendingRequest($this->client);

        decide('deny', $pending->id)->assertOk();

        expect($pending->fresh()?->status)->toBe(OAuthPendingStatus::Denied);
    });

    it('is idempotent for the same shop and refuses to deny an approved request', function (): void {
        $denied = pendingRequest($this->client);
        $approved = pendingRequest($this->client);

        decide('deny', $denied->id)->assertOk();
        decide('deny', $denied->id)->assertOk()->assertExactJson(['complete_url' => completeUrlFor($denied)]);

        decide('approve', $approved->id)->assertOk();
        decide('deny', $approved->id)->assertStatus(409)->assertJsonPath('error', 'already_decided');

        expect($approved->fresh()?->status)->toBe(OAuthPendingStatus::Approved)
            ->and(McpOAuthGrant::query()->count())->toBe(1);
    });

    it('hides requests decided by another shop and answers 410 when expired', function (): void {
        $elsewhere = pendingRequest($this->client);
        $expired = pendingRequest($this->client, ['expires_at' => CarbonImmutable::now()->subSecond()]);

        decide('deny', $elsewhere->id, OTHER_SHOP)->assertOk();
        decide('deny', $elsewhere->id)->assertNotFound();
        decide('deny', $expired->id)->assertStatus(410);
    });
});

describe('approval performance (C12, C16)', function (): void {
    it('approves with a constant, small query count', function (): void {
        decide('approve', pendingRequest($this->client)->id)->assertOk();
        $counts = [];

        foreach (range(1, 3) as $run) {
            $pending = pendingRequest($this->client);
            $executed = 0;
            DB::listen(function () use (&$executed): void {
                $executed++;
            });
            decide('approve', $pending->id)->assertOk();
            $counts[] = $executed;
            DB::getEventDispatcher()?->forget(QueryExecuted::class);
        }

        expect(array_unique($counts))->toHaveCount(1)
            ->and($counts[0])->toBeLessThanOrEqual(8);
    });

    it('approves with p50 < 30ms and p95 < 60ms', function (): void {
        $pendings = collect(range(1, 31))->map(fn (): McpOAuthPendingAuthorization => pendingRequest($this->client));
        decide('approve', $pendings->shift()->id)->assertOk();

        $samples = $pendings->map(function (McpOAuthPendingAuthorization $pending): float {
            $start = hrtime(true);
            decide('approve', $pending->id)->assertOk();

            return (hrtime(true) - $start) / 1e6;
        })->sort()->values();

        expect($samples->get((int) floor($samples->count() * 0.5)))->toBeLessThan(30.0)
            ->and($samples->get((int) ceil($samples->count() * 0.95) - 1))->toBeLessThan(60.0);
    });
});

describe('completion token', function (): void {
    it('is issued once per decision, stored encrypted and never in the clear', function (string $decision): void {
        $pending = pendingRequest($this->client);

        $url = (string) decide($decision, $pending->id)->assertOk()->json('complete_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $raw = (string) DB::table('mcp_oauth_pending_authorizations')->where('id', $pending->id)->value('completion_token');

        expect($query['request'] ?? null)->toBe($pending->id)
            ->and($query['token'] ?? '')->toMatch('/^[A-Za-z0-9]{64}$/')
            ->and($raw)->not->toBe('')
            ->and($raw)->not->toContain((string) $query['token'])
            ->and($pending->fresh()?->matchesCompletionToken((string) $query['token']))->toBeTrue();
    })->with(['approve', 'deny']);

    it('differs between requests', function (): void {
        $one = pendingRequest($this->client);
        $two = pendingRequest($this->client);

        decide('approve', $one->id)->assertOk();
        decide('approve', $two->id)->assertOk();

        expect($one->fresh()?->completion_token)->not->toBe($two->fresh()?->completion_token);
    });

    it('is not issued to undecided or refused requests', function (): void {
        $undecided = pendingRequest($this->client);
        $refused = pendingRequest($this->client);
        DB::table('subscriptions')->where('shop_id', $this->shopId)->delete();

        decide('approve', $refused->id)->assertForbidden();

        expect($undecided->fresh()?->completion_token)->toBeNull()
            ->and($refused->fresh()?->completion_token)->toBeNull();
    });
});
