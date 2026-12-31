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
            $table->index('expires_at', 'mcp_oauth_pending_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_pending_authorizations', function (Blueprint $table): void {
            $table->dropIndex('mcp_oauth_pending_expires_idx');
        });
    }
};
