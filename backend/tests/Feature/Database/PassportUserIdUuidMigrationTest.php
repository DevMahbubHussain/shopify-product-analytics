<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('passport user_id columns use uuid with preserved nullability', function (string $table, string $expectedNullable): void {
    $column = DB::table('information_schema.columns')
        ->where('table_name', $table)
        ->where('column_name', 'user_id')
        ->first(['data_type', 'is_nullable']);

    expect($column)->not->toBeNull()
        ->and($column->data_type)->toBe('uuid')
        ->and($column->is_nullable)->toBe($expectedNullable);
})->with([
    'oauth_auth_codes' => ['oauth_auth_codes', 'NO'],
    'oauth_access_tokens' => ['oauth_access_tokens', 'YES'],
    'oauth_device_codes' => ['oauth_device_codes', 'YES'],
]);

test('passport tables accept uuid grant identifiers as user_id', function (): void {
    $grantId = (string) Str::uuid();
    $clientId = (string) Str::uuid();

    $authCodeId = Str::random(80);
    DB::table('oauth_auth_codes')->insert([
        'id' => $authCodeId,
        'user_id' => $grantId,
        'client_id' => $clientId,
        'scopes' => '["mcp:use"]',
        'revoked' => false,
        'expires_at' => now()->addMinutes(10),
    ]);

    $tokenId = Str::random(80);
    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId,
        'user_id' => $grantId,
        'client_id' => $clientId,
        'scopes' => '["mcp:use"]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
        'expires_at' => now()->addHour(),
    ]);

    $deviceCodeId = Str::random(80);
    DB::table('oauth_device_codes')->insert([
        'id' => $deviceCodeId,
        'user_id' => $grantId,
        'client_id' => $clientId,
        'user_code' => Str::upper(Str::random(8)),
        'scopes' => '["mcp:use"]',
        'revoked' => false,
        'expires_at' => now()->addMinutes(10),
    ]);

    expect(DB::table('oauth_auth_codes')->where('id', $authCodeId)->value('user_id'))->toBe($grantId)
        ->and(DB::table('oauth_access_tokens')->where('id', $tokenId)->value('user_id'))->toBe($grantId)
        ->and(DB::table('oauth_device_codes')->where('id', $deviceCodeId)->value('user_id'))->toBe($grantId);
});

test('passport user_id indexes are preserved', function (string $table, string $indexName): void {
    $indexes = DB::table('pg_indexes')
        ->where('tablename', $table)
        ->pluck('indexdef', 'indexname')
        ->all();

    expect($indexes)->toHaveKey($indexName);
})->with([
    'oauth_auth_codes' => ['oauth_auth_codes', 'oauth_auth_codes_user_id_index'],
    'oauth_access_tokens' => ['oauth_access_tokens', 'oauth_access_tokens_user_id_index'],
    'oauth_device_codes' => ['oauth_device_codes', 'oauth_device_codes_user_id_index'],
]);
