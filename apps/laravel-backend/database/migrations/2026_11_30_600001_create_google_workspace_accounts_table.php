<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_workspace_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('name')->nullable();
            $table->string('picture')->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->dateTime('token_expires_at', 3)->nullable();
            $table->boolean('calendar_enabled')->default(true);
            $table->string('calendar_id')->default('primary');
            $table->boolean('sheets_enabled')->default(true);
            $table->string('spreadsheet_id', 128)->nullable();
            $table->string('spreadsheet_url', 512)->nullable();
            $table->string('last_error')->nullable();
            $table->dateTime('last_synced_at', 3)->nullable();
            $table->timestamps(3);

            // Each account belongs to the member who connected it; two admins
            // connecting the same Google address get separate, private rows.
            $table->unique(['organization_id', 'user_id', 'email'], 'google_ws_org_user_email_unique');
            $table->index(['organization_id', 'user_id', 'created_at'], 'google_ws_org_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_workspace_accounts');
    }
};
