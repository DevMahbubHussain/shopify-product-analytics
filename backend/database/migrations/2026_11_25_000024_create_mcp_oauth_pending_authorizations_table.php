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
        Schema::create('mcp_oauth_pending_authorizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('client_id');
            $table->string('client_name', 100);
            $table->string('redirect_host', 255);
            $table->text('auth_request');
            $table->string('resource', 255);
            $table->string('status', 16)->default('pending');
            $table->foreignUuid('shop_id')->nullable()->constrained('shops')->cascadeOnDelete();
            $table->string('approved_by_staff_ref', 64)->nullable();
            $table->uuid('grant_id')->nullable();
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('created_at', 6)->nullable();
            $table->timestampTz('updated_at', 6)->nullable();

            $table->index(['status', 'expires_at'], 'mcp_oauth_pending_status_expires_idx');
        });

        DB::statement(
            "ALTER TABLE mcp_oauth_pending_authorizations ADD CONSTRAINT mcp_oauth_pending_status_check
             CHECK (status IN ('pending', 'approved', 'denied', 'completed'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_pending_authorizations');
    }
};
