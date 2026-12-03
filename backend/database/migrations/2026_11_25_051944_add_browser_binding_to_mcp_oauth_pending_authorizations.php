<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_oauth_pending_authorizations', function (Blueprint $table): void {
            $table->char('browser_binding_hash', 64)->nullable()->after('resource');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_pending_authorizations', function (Blueprint $table): void {
            $table->dropColumn('browser_binding_hash');
        });
    }
};
