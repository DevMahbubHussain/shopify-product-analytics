<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->unique('pending_authorization_id', 'mcp_oauth_grants_pending_authorization_unique');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->dropUnique('mcp_oauth_grants_pending_authorization_unique');
        });
    }
};
