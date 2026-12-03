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
            $table->dropUnique('mcp_oauth_grants_token_id_unique');
            $table->char('oauth_access_token_id', 80)->nullable()->change();
            $table->string('resource', 255)->nullable()->after('created_by_staff_ref');
            $table->uuid('pending_authorization_id')->nullable()->after('resource');
        });

        DB::table('mcp_oauth_grants')->whereNull('resource')->update(['resource' => (string) config('mcp.public_url')]);

        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->string('resource', 255)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('mcp_oauth_grants')->whereNull('oauth_access_token_id')->exists()) {
            throw new RuntimeException('Refusing to roll back: grants without oauth_access_token_id cannot satisfy the restored NOT NULL constraint.');
        }

        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->dropColumn(['resource', 'pending_authorization_id']);
            $table->char('oauth_access_token_id', 80)->nullable(false)->change();
            $table->unique('oauth_access_token_id', 'mcp_oauth_grants_token_id_unique');
        });
    }
};
