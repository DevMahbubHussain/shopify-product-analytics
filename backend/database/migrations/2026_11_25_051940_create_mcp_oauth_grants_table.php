<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->char('oauth_access_token_id', 80);
            $table->uuid('client_id');
            $table->string('client_name', 100);
            $table->string('created_by_staff_ref', 64);
            $table->jsonb('scopes')->default('["mcp:use"]');
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);

            $table->unique('oauth_access_token_id', 'mcp_oauth_grants_token_id_unique');
            $table->index(['shop_id', 'revoked_at'], 'mcp_oauth_grants_shop_revoked_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_grants');
    }
};
