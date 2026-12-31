<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function oauthGrantRow(string $shopId, array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid(),
        'shop_id' => $shopId,
        'oauth_access_token_id' => null,
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff_1',
        'resource' => 'https://mcp.example.test/mcp',
        'pending_authorization_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ];
}

test('mcp_oauth_grants has the expected columns', function (): void {
    expect(Schema::hasTable('mcp_oauth_grants'))->toBeTrue();

    foreach ([
        'id', 'shop_id', 'oauth_access_token_id', 'client_id', 'client_name',
        'created_by_staff_ref', 'resource', 'pending_authorization_id',
        'scopes', 'revoked_at', 'created_at', 'updated_at',
    ] as $column) {
        expect(Schema::hasColumn('mcp_oauth_grants', $column))
            ->toBeTrue("Missing column [{$column}].");
    }
});

test('resource is varchar(255) not null and pending_authorization_id is nullable uuid', function (): void {
    $columns = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_grants')
        ->whereIn('column_name', ['oauth_access_token_id', 'resource', 'pending_authorization_id'])
        ->get(['column_name', 'data_type', 'character_maximum_length', 'is_nullable'])
        ->keyBy('column_name');

    expect($columns->get('oauth_access_token_id')?->is_nullable)->toBe('YES')
        ->and($columns->get('resource')?->data_type)->toBe('character varying')
        ->and($columns->get('resource')?->character_maximum_length)->toBe(255)
        ->and($columns->get('resource')?->is_nullable)->toBe('NO')
        ->and($columns->get('pending_authorization_id')?->data_type)->toBe('uuid')
        ->and($columns->get('pending_authorization_id')?->is_nullable)->toBe('YES');
});

test('timestamps use microsecond precision', function (): void {
    $precisions = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_grants')
        ->whereIn('column_name', ['revoked_at', 'created_at', 'updated_at'])
        ->pluck('datetime_precision', 'column_name')
        ->all();
    ksort($precisions);

    expect($precisions)->toBe(['created_at' => 6, 'revoked_at' => 6, 'updated_at' => 6]);
});

test('oauth_access_token_id is nullable and no longer unique', function (): void {
    $shopId = installShop('grant-nullable-token.myshopify.com');
    $pendingId = (string) Str::uuid();

    DB::table('mcp_oauth_grants')->insert([
        oauthGrantRow($shopId, ['pending_authorization_id' => $pendingId]),
        oauthGrantRow($shopId),
        oauthGrantRow($shopId, ['oauth_access_token_id' => 'shared-token-id']),
        oauthGrantRow($shopId, ['oauth_access_token_id' => 'shared-token-id']),
    ]);

    $indexes = DB::table('pg_indexes')
        ->where('tablename', 'mcp_oauth_grants')
        ->pluck('indexdef', 'indexname')
        ->all();

    expect($indexes)->not->toHaveKey('mcp_oauth_grants_token_id_unique')
        ->and(DB::table('mcp_oauth_grants')->where('shop_id', $shopId)->count())->toBe(4);
});

test('required fields cannot be null', function (string $column): void {
    $shopId = installShop('grant-required.myshopify.com');

    expect(fn () => DB::table('mcp_oauth_grants')->insert(oauthGrantRow($shopId, [$column => null])))
        ->toThrow(QueryException::class, 'SQLSTATE[23502]');
})->with(['shop_id', 'client_id', 'client_name', 'created_by_staff_ref', 'resource']);

test('shop_id must reference an existing shop', function (): void {
    expect(fn () => DB::table('mcp_oauth_grants')->insert(oauthGrantRow((string) Str::uuid())))
        ->toThrow(QueryException::class, 'SQLSTATE[23503]');
});

test('grants are removed when their shop is deleted', function (): void {
    $shopId = installShop('grant-cascade.myshopify.com');
    $row = oauthGrantRow($shopId);
    DB::table('mcp_oauth_grants')->insert($row);

    DB::table('shops')->where('id', $shopId)->delete();

    expect(DB::table('mcp_oauth_grants')->where('id', $row['id'])->exists())->toBeFalse();
});

test('the (shop_id, revoked_at) index is preserved', function (): void {
    $definitions = DB::table('pg_indexes')
        ->where('tablename', 'mcp_oauth_grants')
        ->pluck('indexdef')
        ->implode("\n");

    expect($definitions)->toContain('(shop_id, revoked_at)');
});

test('a pending authorization can produce at most one grant', function (): void {
    $shopId = installShop('grant-one-per-pending.myshopify.com');
    $pendingId = (string) Str::uuid();

    DB::table('mcp_oauth_grants')->insert([
        oauthGrantRow($shopId, ['pending_authorization_id' => $pendingId]),
        oauthGrantRow($shopId),
        oauthGrantRow($shopId),
    ]);

    expect(DB::table('mcp_oauth_grants')->where('shop_id', $shopId)->count())->toBe(3)
        ->and(fn () => DB::table('mcp_oauth_grants')->insert(oauthGrantRow($shopId, ['pending_authorization_id' => $pendingId])))
        ->toThrow(QueryException::class, 'SQLSTATE[23505]');
});

test('activated_at is a nullable timestamptz(6) marking grants whose authorization completed', function (): void {
    $column = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_grants')
        ->where('column_name', 'activated_at')
        ->first(['data_type', 'datetime_precision', 'is_nullable']);

    expect($column)->not->toBeNull()
        ->and($column->data_type)->toBe('timestamp with time zone')
        ->and($column->datetime_precision)->toBe(6)
        ->and($column->is_nullable)->toBe('YES');
});

test('the activation migration marks grants that already hold access tokens as activated', function (): void {
    $shopId = installShop('grant-activation-backfill.myshopify.com');
    $migration = require database_path('migrations/2026_11_25_051948_add_activated_at_to_mcp_oauth_grants.php');
    $migration->down();

    $clientId = (string) Str::uuid();
    DB::table('oauth_clients')->insert([
        'id' => $clientId, 'name' => 'Connector', 'secret' => null, 'redirect_uris' => '[]',
        'grant_types' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $completed = oauthGrantRow($shopId, ['client_id' => $clientId, 'created_at' => '2026-11-30 10:00:00.123456+00']);
    $abandoned = oauthGrantRow($shopId, ['client_id' => $clientId]);
    DB::table('mcp_oauth_grants')->insert([$completed, $abandoned]);
    DB::table('oauth_access_tokens')->insert([
        'id' => Str::random(80), 'user_id' => $completed['id'], 'client_id' => $clientId,
        'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration->up();

    $activated = DB::table('mcp_oauth_grants')
        ->selectRaw("id, to_char(activated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS activated")
        ->pluck('activated', 'id');

    expect($activated[$completed['id']])->toBe('2026-11-30 10:00:00.123456')
        ->and($activated[$abandoned['id']])->toBeNull();
});
