<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Token;

uses(RefreshDatabase::class);

test('every Passport timestamp column is timestamptz(6)', function (): void {
    $columns = DB::table('information_schema.columns')
        ->where('table_name', 'like', 'oauth\_%')
        ->where('data_type', 'like', 'timestamp%')
        ->orderBy('table_name')
        ->orderBy('column_name')
        ->get(['table_name', 'column_name', 'data_type', 'datetime_precision'])
        ->map(fn (object $c): string => "{$c->table_name}.{$c->column_name}:{$c->data_type}({$c->datetime_precision})")
        ->all();

    expect($columns)->toBe([
        'oauth_access_tokens.created_at:timestamp with time zone(6)',
        'oauth_access_tokens.expires_at:timestamp with time zone(6)',
        'oauth_access_tokens.updated_at:timestamp with time zone(6)',
        'oauth_auth_codes.expires_at:timestamp with time zone(6)',
        'oauth_clients.created_at:timestamp with time zone(6)',
        'oauth_clients.updated_at:timestamp with time zone(6)',
        'oauth_device_codes.expires_at:timestamp with time zone(6)',
        'oauth_device_codes.last_polled_at:timestamp with time zone(6)',
        'oauth_device_codes.user_approved_at:timestamp with time zone(6)',
        'oauth_refresh_tokens.expires_at:timestamp with time zone(6)',
    ]);
});

test('Passport still reads and writes token expiry in UTC', function (): void {
    $client = Client::create([
        'id' => (string) Str::uuid(),
        'name' => 'Connector',
        'secret' => null,
        'redirect_uris' => ['https://connector.example/callback'],
        'grant_types' => ['authorization_code'],
        'revoked' => false,
    ]);
    $expiresAt = CarbonImmutable::parse('2026-12-03 10:00:00', 'UTC');

    $token = Token::create([
        'id' => Str::random(80),
        'client_id' => $client->id,
        'user_id' => null,
        'scopes' => ['mcp:use'],
        'revoked' => false,
        'expires_at' => $expiresAt,
    ]);

    expect(DB::table('oauth_access_tokens')->where('id', $token->id)->value(DB::raw("to_char(expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')")))
        ->toBe('2026-12-03 10:00:00')
        ->and($token->fresh()?->expires_at?->equalTo($expiresAt))->toBeTrue();
});

test('published Passport migrations declare strict types', function (string $file): void {
    expect(file_get_contents(database_path("migrations/{$file}")))->toContain('declare(strict_types=1);');
})->with([
    '2026_11_25_051935_create_oauth_auth_codes_table.php',
    '2026_11_25_051936_create_oauth_access_tokens_table.php',
    '2026_11_25_051937_create_oauth_refresh_tokens_table.php',
    '2026_11_25_051938_create_oauth_clients_table.php',
    '2026_11_25_051939_create_oauth_device_codes_table.php',
]);
