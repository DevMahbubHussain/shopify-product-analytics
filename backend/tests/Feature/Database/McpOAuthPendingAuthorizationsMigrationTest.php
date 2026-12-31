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
function pendingAuthorizationRow(array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid(),
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'redirect_host' => 'connector.example',
        'auth_request' => 'encrypted-payload',
        'resource' => 'https://mcp.example.test/mcp',
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ];
}

test('mcp_oauth_pending_authorizations has the expected columns', function (): void {
    expect(Schema::hasTable('mcp_oauth_pending_authorizations'))->toBeTrue();

    foreach ([
        'id', 'client_id', 'client_name', 'redirect_host', 'auth_request', 'resource', 'status',
        'shop_id', 'approved_by_staff_ref', 'grant_id', 'expires_at', 'created_at', 'updated_at',
    ] as $column) {
        expect(Schema::hasColumn('mcp_oauth_pending_authorizations', $column))
            ->toBeTrue("Missing column [{$column}].");
    }
});

test('timestamps use microsecond precision', function (): void {
    $precisions = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_pending_authorizations')
        ->whereIn('column_name', ['expires_at', 'created_at', 'updated_at'])
        ->pluck('datetime_precision', 'column_name')
        ->all();
    ksort($precisions);

    expect($precisions)->toBe(['created_at' => 6, 'expires_at' => 6, 'updated_at' => 6]);
});

test('a new request defaults to pending with no shop, staff or grant', function (): void {
    $row = pendingAuthorizationRow();
    DB::table('mcp_oauth_pending_authorizations')->insert($row);

    $stored = DB::table('mcp_oauth_pending_authorizations')->where('id', $row['id'])->first();

    expect($stored->status)->toBe('pending')
        ->and($stored->shop_id)->toBeNull()
        ->and($stored->approved_by_staff_ref)->toBeNull()
        ->and($stored->grant_id)->toBeNull();
});

test('status only accepts the four lifecycle values', function (): void {
    foreach (['pending', 'approved', 'denied', 'completed'] as $status) {
        DB::table('mcp_oauth_pending_authorizations')->insert(pendingAuthorizationRow(['status' => $status]));
    }

    expect(fn () => DB::table('mcp_oauth_pending_authorizations')->insert(pendingAuthorizationRow(['status' => 'bogus'])))
        ->toThrow(QueryException::class, 'SQLSTATE[23514]');
});

test('shop_id must reference an existing shop', function (): void {
    expect(fn () => DB::table('mcp_oauth_pending_authorizations')->insert(pendingAuthorizationRow(['shop_id' => (string) Str::uuid()])))
        ->toThrow(QueryException::class, 'SQLSTATE[23503]');
});

test('requests are removed when their shop is deleted', function (): void {
    $shopId = installShop('pending-cascade.myshopify.com');
    $row = pendingAuthorizationRow(['shop_id' => $shopId, 'status' => 'approved']);
    DB::table('mcp_oauth_pending_authorizations')->insert($row);

    DB::table('shops')->where('id', $shopId)->delete();

    expect(DB::table('mcp_oauth_pending_authorizations')->where('id', $row['id'])->exists())->toBeFalse();
});

test('required fields cannot be null', function (string $column): void {
    expect(fn () => DB::table('mcp_oauth_pending_authorizations')->insert(pendingAuthorizationRow([$column => null])))
        ->toThrow(QueryException::class, 'SQLSTATE[23502]');
})->with(['client_id', 'client_name', 'redirect_host', 'auth_request', 'resource', 'expires_at']);

test('an index on (status, expires_at) supports expiry cleanup', function (): void {
    $definitions = DB::table('pg_indexes')
        ->where('tablename', 'mcp_oauth_pending_authorizations')
        ->pluck('indexdef')
        ->implode("\n");

    expect($definitions)->toContain('(status, expires_at)');
});

test('browser_binding_hash is a nullable char(64)', function (): void {
    $column = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_pending_authorizations')
        ->where('column_name', 'browser_binding_hash')
        ->first(['data_type', 'character_maximum_length', 'is_nullable']);

    expect($column)->not->toBeNull()
        ->and($column->data_type)->toBe('character')
        ->and($column->character_maximum_length)->toBe(64)
        ->and($column->is_nullable)->toBe('YES');
});

test('an expires_at index supports pruning', function (): void {
    $definition = DB::table('pg_indexes')
        ->where('tablename', 'mcp_oauth_pending_authorizations')
        ->where('indexname', 'mcp_oauth_pending_expires_idx')
        ->value('indexdef');

    expect($definition)->toContain('(expires_at)');
});

test('completion_token is a nullable text column for the encrypted one-time completion secret', function (): void {
    $column = DB::table('information_schema.columns')
        ->where('table_name', 'mcp_oauth_pending_authorizations')
        ->where('column_name', 'completion_token')
        ->first(['data_type', 'is_nullable']);

    expect($column)->not->toBeNull()
        ->and($column->data_type)->toBe('text')
        ->and($column->is_nullable)->toBe('YES');
});

test('a shop_id index supports the tenant purge delete', function (): void {
    $definition = DB::table('pg_indexes')
        ->where('tablename', 'mcp_oauth_pending_authorizations')
        ->where('indexname', 'mcp_oauth_pending_shop_idx')
        ->value('indexdef');

    expect($definition)->toContain('(shop_id)');
});
