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
            $table->text('completion_token')->nullable()->after('browser_binding_hash');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_pending_authorizations', function (Blueprint $table): void {
            $table->dropColumn('completion_token');
        });
    }
};
