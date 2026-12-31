<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function loadMigration(string $file): Migration
{
    return require database_path("migrations/{$file}");
}

test('the grant identity migration backfills resource on existing grants', function (): void {
    config()->set('mcp.public_url', 'https://mcp.example.test/mcp');
    $shopId = installShop('migration-backfill.myshopify.com');
    $grantIdentity = loadMigration('2026_11_25_051941_alter_mcp_oauth_grants_for_grant_identity.php');
    $uniquePending = loadMigration('2026_11_25_051943_add_unique_pending_authorization_to_mcp_oauth_grants.php');

    $uniquePending->down();
    $grantIdentity->down();

    $grantId = (string) Str::uuid();
    DB::table('mcp_oauth_grants')->insert([
        'id' => $grantId,
        'shop_id' => $shopId,
        'oauth_access_token_id' => Str::random(80),
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff_1',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $grantIdentity->up();
    $uniquePending->up();

    expect(DB::table('mcp_oauth_grants')->where('id', $grantId)->value('resource'))->toBe('https://mcp.example.test/mcp')
        ->and(DB::table('information_schema.columns')
            ->where('table_name', 'mcp_oauth_grants')
            ->where('column_name', 'resource')
            ->value('is_nullable'))->toBe('NO');
});

test('the grant identity rollback refuses to run while grants have no access token id', function (): void {
    $shopId = installShop('migration-guard.myshopify.com');
    DB::table('mcp_oauth_grants')->insert([
        'id' => (string) Str::uuid(),
        'shop_id' => $shopId,
        'oauth_access_token_id' => null,
        'client_id' => (string) Str::uuid(),
        'client_name' => 'Connector',
        'created_by_staff_ref' => 'staff_1',
        'resource' => 'https://mcp.example.test/mcp',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => loadMigration('2026_11_25_051941_alter_mcp_oauth_grants_for_grant_identity.php')->down())
        ->toThrow(RuntimeException::class, 'oauth_access_token_id')
        ->and(Schema::hasColumn('mcp_oauth_grants', 'resource'))->toBeTrue();
});

test('the Passport uuid rollback refuses to discard grant user ids', function (): void {
    DB::table('oauth_clients')->insert([
        'id' => $clientId = (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => '[]',
        'grant_types' => '[]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('oauth_access_tokens')->insert([
        'id' => Str::random(80),
        'user_id' => (string) Str::uuid(),
        'client_id' => $clientId,
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => loadMigration('2026_11_25_051942_alter_passport_user_ids_to_uuid.php')->down())
        ->toThrow(RuntimeException::class, 'user_id');

    expect(DB::table('information_schema.columns')
        ->where('table_name', 'oauth_access_tokens')
        ->where('column_name', 'user_id')
        ->value('data_type'))->toBe('uuid');
});
