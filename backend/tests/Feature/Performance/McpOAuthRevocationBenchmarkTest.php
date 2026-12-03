<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Mcp\Support\McpOAuthGrantRevoker;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const OAUTH_BENCH_NOISE_SHOPS = 200;
const OAUTH_BENCH_NOISE_GRANTS_PER_SHOP = 50;
const OAUTH_BENCH_LARGE_SHOP_GRANTS = 500;
const OAUTH_BENCH_LISTED_SHOP_GRANTS = 25;
const OAUTH_BENCH_TOKENS_PER_GRANT = 3;

beforeEach(function (): void {
    $this->largeShopId = installShop('oauth-bench-large.myshopify.com');
    $this->listedShopId = installShop('oauth-bench-listed.myshopify.com');
    $this->singleShopId = installShop('oauth-bench-single.myshopify.com');

    DB::statement(
        "INSERT INTO shops (id, shop_domain, shopify_shop_gid, currency_code, timezone, status, platform, installed_at, created_at, updated_at)
         SELECT gen_random_uuid(), 'oauth-noise-' || g || '.myshopify.com', 'gid://shopify/Shop/8' || g, 'USD', 'UTC', 'active', 'shopify', now(), now(), now()
         FROM generate_series(1, ?) g",
        [OAUTH_BENCH_NOISE_SHOPS],
    );

    $insertGrants = "INSERT INTO mcp_oauth_grants (id, shop_id, client_id, client_name, created_by_staff_ref, resource, scopes, activated_at, revoked_at, created_at, updated_at)
        SELECT gen_random_uuid(), s.id, gen_random_uuid(), 'Bench', 'staff-1', 'https://mcp.example.test/mcp', '[\"mcp:use\"]',
               now(), CASE WHEN g % 10 = 0 THEN now() END, now() - (g || ' minutes')::interval, now()
        FROM shops s CROSS JOIN generate_series(1, ?) g
        WHERE s.shop_domain {filter}";

    DB::statement(str_replace('{filter}', "LIKE 'oauth-noise-%'", $insertGrants), [OAUTH_BENCH_NOISE_GRANTS_PER_SHOP]);
    DB::statement(str_replace('{filter}', "= 'oauth-bench-large.myshopify.com'", $insertGrants), [OAUTH_BENCH_LARGE_SHOP_GRANTS]);
    DB::statement(str_replace('{filter}', "= 'oauth-bench-listed.myshopify.com'", $insertGrants), [OAUTH_BENCH_LISTED_SHOP_GRANTS]);
    DB::statement(str_replace('{filter}', "= 'oauth-bench-single.myshopify.com'", $insertGrants), [1]);

    DB::statement(
        "INSERT INTO oauth_access_tokens (id, user_id, client_id, scopes, revoked, created_at, updated_at, expires_at)
         SELECT md5(gr.id::text || n) || md5(n || gr.id::text), gr.id, gr.client_id, '[\"mcp:use\"]', n < ?,
                now() - (n || ' hours')::interval, now(), now() + interval '1 hour'
         FROM mcp_oauth_grants gr CROSS JOIN generate_series(1, ?) n",
        [OAUTH_BENCH_TOKENS_PER_GRANT, OAUTH_BENCH_TOKENS_PER_GRANT],
    );
    DB::statement(
        "INSERT INTO oauth_refresh_tokens (id, access_token_id, revoked, expires_at)
         SELECT md5(t.id || 'refresh') || md5('refresh' || t.id), t.id, t.revoked, now() + interval '30 days'
         FROM oauth_access_tokens t"
    );
    DB::statement(
        "INSERT INTO oauth_auth_codes (id, user_id, client_id, scopes, revoked, expires_at)
         SELECT md5(gr.id::text || 'code') || md5('code' || gr.id::text), gr.id, gr.client_id, '[\"mcp:use\"]', true, now() + interval '10 minutes'
         FROM mcp_oauth_grants gr"
    );

    foreach (['mcp_oauth_grants', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes', 'shops'] as $table) {
        DB::statement("ANALYZE {$table}");
    }

    $this->revoker = app(McpOAuthGrantRevoker::class);
});

/**
 * Runs the callback in a savepoint that is rolled back, returning every executed statement.
 *
 * @return list<array{query: string, bindings: array<int, mixed>}>
 */
function oauthBenchCapture(Closure $callback): array
{
    DB::beginTransaction();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return array_map(
            static fn (array $entry): array => ['query' => $entry['query'], 'bindings' => $entry['bindings']],
            DB::getQueryLog(),
        );
    } finally {
        DB::disableQueryLog();
        DB::rollBack();
    }
}

/**
 * @return array{p50: float, p95: float}
 */
function oauthBenchPercentiles(Closure $callback, int $runs = 30): array
{
    $callback();

    $samples = [];
    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $callback();
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    sort($samples);

    return [
        'p50' => $samples[(int) floor(($runs - 1) * 0.50)],
        'p95' => $samples[(int) ceil(($runs - 1) * 0.95)],
    ];
}

it('keeps a constant statement count for 1 grant and for 500', function (string $operation): void {
    $run = fn (string $shopId): array => oauthBenchCapture(fn () => match ($operation) {
        'revokeAllForShop' => $this->revoker->revokeAllForShop($shopId, CarbonImmutable::now()),
        'purgeForShop' => $this->revoker->purgeForShop($shopId),
    });

    expect(count($run($this->largeShopId)))->toBe(count($run($this->singleShopId)));
})->with(['revokeAllForShop', 'purgeForShop']);

it('plans every revocation and purge statement for a typical shop on indexes without sequential scans', function (string $operation): void {
    $statements = oauthBenchCapture(fn () => match ($operation) {
        'revokeAllForShop' => $this->revoker->revokeAllForShop($this->listedShopId, CarbonImmutable::now()),
        'purgeForShop' => $this->revoker->purgeForShop($this->listedShopId),
    });

    expect($statements)->not->toBeEmpty();

    foreach ($statements as $statement) {
        $plan = collect(DB::select('EXPLAIN '.$statement['query'], $statement['bindings']))->pluck('QUERY PLAN')->implode("\n");

        expect($plan)->not->toContain('Seq Scan on mcp_oauth_grants')
            ->and($plan)->not->toContain('Seq Scan on oauth_access_tokens')
            ->and($plan)->not->toContain('Seq Scan on oauth_refresh_tokens')
            ->and($plan)->not->toContain('Seq Scan on oauth_auth_codes');
    }
})->with(['revokeAllForShop', 'purgeForShop']);

it('plans the connections listing on the grant and token indexes', function (): void {
    $statements = oauthBenchCapture(fn () => s2sGet('/internal/v1/mcp/connections', 'oauth-bench-listed.myshopify.com')->assertOk());
    $listing = collect($statements)->first(fn (array $statement): bool => str_contains($statement['query'], 'last_token_issued_at'));

    $plan = collect(DB::select('EXPLAIN ANALYZE '.$listing['query'], $listing['bindings']))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain('mcp_oauth_grants_shop_revoked_idx')
        ->and($plan)->toContain('oauth_access_tokens_user_id_index')
        ->and($plan)->not->toContain('Seq Scan');
});

it('serves the connections listing with p50 < 30ms and p95 < 60ms', function (): void {
    $timings = oauthBenchPercentiles(
        fn () => s2sGet('/internal/v1/mcp/connections', 'oauth-bench-listed.myshopify.com')
            ->assertOk()
            ->assertJsonCount(OAUTH_BENCH_LISTED_SHOP_GRANTS - intdiv(OAUTH_BENCH_LISTED_SHOP_GRANTS, 10), 'oauth_grants'),
    );

    expect($timings['p50'])->toBeLessThan(30.0)
        ->and($timings['p95'])->toBeLessThan(60.0);
});

it('revokes a typical shop\'s grants and credentials with p50 < 30ms and p95 < 60ms', function (): void {
    $timings = oauthBenchPercentiles(fn () => oauthBenchCapture(
        fn () => expect($this->revoker->revokeAllForShop($this->listedShopId, CarbonImmutable::now()))
            ->toBe(OAUTH_BENCH_LISTED_SHOP_GRANTS - intdiv(OAUTH_BENCH_LISTED_SHOP_GRANTS, 10)),
    ));

    expect($timings['p50'])->toBeLessThan(30.0)
        ->and($timings['p95'])->toBeLessThan(60.0);
});

it('revokes 500 grants and their 3,000 credentials with p95 under 250ms', function (): void {
    $timings = oauthBenchPercentiles(fn () => oauthBenchCapture(
        fn () => expect($this->revoker->revokeAllForShop($this->largeShopId, CarbonImmutable::now()))->toBe(450),
    ), runs: 10);

    expect($timings['p95'])->toBeLessThan(250.0);
});

it('holds engine heap flat across sequential revocations and listings', function (): void {
    $cycle = function (): void {
        oauthBenchCapture(fn () => $this->revoker->revokeAllForShop($this->largeShopId, CarbonImmutable::now()));
        s2sGet('/internal/v1/mcp/connections', 'oauth-bench-listed.myshopify.com')->assertOk();
    };

    $cycle();
    gc_collect_cycles();
    $before = memory_get_usage(false);

    for ($i = 0; $i < 20; $i++) {
        $cycle();
    }

    gc_collect_cycles();

    expect((memory_get_usage(false) - $before) / (1024 * 1024))->toBeLessThan(2.0);
});
