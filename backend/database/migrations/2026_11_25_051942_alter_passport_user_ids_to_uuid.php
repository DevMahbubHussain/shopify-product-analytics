<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'oauth_auth_codes',
        'oauth_access_tokens',
        'oauth_device_codes',
    ];

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        foreach ($this->tables as $table) {
            $connection->statement(
                "ALTER TABLE {$table} ALTER COLUMN user_id TYPE uuid USING lpad(to_hex(user_id), 32, '0')::uuid"
            );
        }
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection());

        foreach ($this->tables as $table) {
            if ($connection->table($table)->whereNotNull('user_id')->exists()) {
                throw new RuntimeException("Refusing to roll back: {$table}.user_id holds grant ids that bigint cannot store.");
            }
        }

        foreach ($this->tables as $table) {
            $connection->statement(
                "ALTER TABLE {$table} ALTER COLUMN user_id TYPE bigint USING 0::bigint"
            );
        }
    }
};
