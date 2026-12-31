<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->timestampTz('activated_at', 6)->nullable()->after('scopes');
        });

        // Grants that already hold an access token completed their authorization.
        DB::statement(
            'UPDATE mcp_oauth_grants g SET activated_at = g.created_at
             WHERE g.activated_at IS NULL
               AND EXISTS (SELECT 1 FROM oauth_access_tokens t WHERE t.user_id = g.id)'
        );
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->dropColumn('activated_at');
        });
    }
};
