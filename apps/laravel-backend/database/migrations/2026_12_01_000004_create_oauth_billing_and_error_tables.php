<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('oauth_apps')) {
            Schema::create('oauth_apps', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->string('picture', 512)->nullable();
                $table->string('client_id', 120)->unique('oauth_apps_client_id_unique');
                $table->string('client_secret_hash', 128);
                $table->json('redirect_uris');
                $table->boolean('is_dynamic')->default(false);
                $table->timestamps(3);
                $table->index('organization_id', 'oauth_apps_org_idx');
            });
        }

        if (! Schema::hasTable('oauth_authorizations')) {
            Schema::create('oauth_authorizations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('oauth_app_id')->constrained('oauth_apps')->cascadeOnDelete();
                $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $table->json('scopes');
                $table->string('access_token_hash', 128)->nullable()->unique('oauth_auth_access_unique');
                $table->string('refresh_token_hash', 128)->nullable()->unique('oauth_auth_refresh_unique');
                $table->dateTime('expires_at', 3)->nullable();
                $table->dateTime('revoked_at', 3)->nullable();
                $table->timestamps(3);
                $table->index(['user_id', 'revoked_at'], 'oauth_auth_user_revoked_idx');
            });
        }

        if (! Schema::hasTable('subscriptions')) {
            Schema::create('subscriptions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->unique('subscriptions_org_unique')->constrained()->cascadeOnDelete();
                $table->string('subscription_tier', 32)->default('STANDARD');
                $table->unsignedInteger('total_channels')->default(100);
                $table->string('period', 16)->default('MONTHLY');
                $table->string('identifier', 191)->nullable()->index('subscriptions_ident_idx');
                $table->string('customer_id', 191)->nullable();
                $table->string('payment_provider', 32)->default('stripe');
                $table->boolean('is_lifetime')->default(false);
                $table->dateTime('cancel_at', 3)->nullable();
                $table->softDeletes('deleted_at', 3);
                $table->timestamps(3);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('oauth_authorizations');
        Schema::dropIfExists('oauth_apps');
    }
};
