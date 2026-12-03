<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Models\McpOAuthPendingAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const LIVE_PENDING_ROWS = 19_800;
const STALE_PENDING_ROWS = 200;

beforeEach(function (): void {
    $insert = "INSERT INTO mcp_oauth_pending_authorizations
        (id, client_id, client_name, redirect_host, auth_request, resource, status, expires_at, created_at, updated_at)
        SELECT gen_random_uuid(), gen_random_uuid(), 'Bench', 'connector.example', 'payload', 'https://mcp.example.test/mcp',
               CASE WHEN g % 3 = 0 THEN 'completed' ELSE 'pending' END,
               now() - ({offset}), now(), now()
        FROM generate_series(1, ?) g";

    DB::statement(str_replace('{offset}', "((g % 1380) || ' minutes')::interval", $insert), [LIVE_PENDING_ROWS]);
    DB::statement(str_replace('{offset}', "interval '25 hours' + ((g % 600) || ' minutes')::interval", $insert), [STALE_PENDING_ROWS]);
    DB::statement('ANALYZE mcp_oauth_pending_authorizations');
});

it('selects prunable rows through the expires_at index without a sequential scan', function (): void {
    $query = (new McpOAuthPendingAuthorization)->prunable();

    $plan = collect(DB::select('EXPLAIN ANALYZE '.$query->toSql(), $query->getBindings()))
        ->pluck('QUERY PLAN')
        ->implode("\n");

    expect($plan)->toContain('mcp_oauth_pending_expires_idx')
        ->and($plan)->not->toContain('Seq Scan on mcp_oauth_pending_authorizations')
        ->and((new McpOAuthPendingAuthorization)->prunable()->count())->toBe(STALE_PENDING_ROWS);
});

it('prunes only stale rows in well under a second', function (): void {
    $start = hrtime(true);
    $this->artisan('model:prune', ['--model' => [McpOAuthPendingAuthorization::class]])->assertSuccessful();
    $elapsedMs = (hrtime(true) - $start) / 1e6;

    expect(McpOAuthPendingAuthorization::query()->count())->toBe(LIVE_PENDING_ROWS)
        ->and(McpOAuthPendingAuthorization::query()
            ->where('expires_at', '<', CarbonImmutable::now()->subHours(McpOAuthPendingAuthorization::RETENTION_HOURS_AFTER_EXPIRY))
            ->exists())->toBeFalse()
        ->and($elapsedMs)->toBeLessThan(1000.0);
});
