<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, list<string>> */
    private array $columns = [
        'oauth_auth_codes' => ['expires_at'],
        'oauth_access_tokens' => ['created_at', 'updated_at', 'expires_at'],
        'oauth_refresh_tokens' => ['expires_at'],
        'oauth_clients' => ['created_at', 'updated_at'],
        'oauth_device_codes' => ['user_approved_at', 'last_polled_at', 'expires_at'],
    ];

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    public function up(): void
    {
        $this->alter("TYPE timestamptz(6) USING %s AT TIME ZONE 'UTC'");
    }

    public function down(): void
    {
        $this->alter("TYPE timestamp(0) without time zone USING %s AT TIME ZONE 'UTC'");
    }

    private function alter(string $clause): void
    {
        $connection = DB::connection($this->getConnection());

        foreach ($this->columns as $table => $columns) {
            $changes = array_map(
                static fn (string $column): string => "ALTER COLUMN {$column} ".sprintf($clause, $column),
                $columns,
            );

            $connection->statement("ALTER TABLE {$table} ".implode(', ', $changes));
        }
    }
};
