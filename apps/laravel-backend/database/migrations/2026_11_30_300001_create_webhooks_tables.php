<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhooks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('url');
            $table->softDeletes('deleted_at', 3);
            $table->timestamps(3);
            $table->index(['organization_id', 'deleted_at']);
        });

        // No rows means the webhook fires for every channel of the organization.
        Schema::create('webhook_integrations', function (Blueprint $table): void {
            $table->foreignUuid('webhook_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('social_connection_id')->constrained()->cascadeOnDelete();
            $table->primary(['webhook_id', 'social_connection_id']);
            $table->index('social_connection_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_integrations');
        Schema::dropIfExists('webhooks');
    }
};
