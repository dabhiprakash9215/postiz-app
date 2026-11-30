<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personal AI (Google Gemini) connections, the AI agent's conversations,
 * usage and audited actions, and posts whose content Gemini writes at
 * publish time. Every credential column holds AES-256-GCM ciphertext
 * (App\Ai\CredentialCipher); nothing is stored in plaintext.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Credentials belong to one user, never to the organization.
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('auth_type', 16);
            $table->string('google_account_id', 128)->nullable();
            $table->string('google_email', 254)->nullable();
            $table->text('api_key')->nullable();
            $table->string('api_key_hint', 16)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->unsignedSmallInteger('key_version')->default(1);
            $table->dateTime('token_expires_at', 3)->nullable();
            $table->text('scopes')->nullable();
            $table->string('quota_project_id', 64)->nullable();
            $table->string('status', 32);
            $table->string('status_message', 500)->nullable();
            $table->string('selected_model', 128)->nullable();
            $table->boolean('is_active')->default(false);
            $table->dateTime('data_consent_at', 3)->nullable();
            $table->dateTime('connected_at', 3)->nullable();
            $table->dateTime('last_verified_at', 3)->nullable();
            $table->dateTime('last_used_at', 3)->nullable();
            $table->timestamps(3);

            // One OAuth and one API key connection per user and provider.
            $table->unique(['user_id', 'provider', 'auth_type'], 'ai_conn_user_provider_type_unique');
            $table->index(['user_id', 'provider', 'is_active']);
        });

        Schema::create('ai_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('provider', 32);
            $table->string('model', 128)->nullable();
            $table->string('status', 16)->default('active');
            $table->timestamps(3);

            $table->index(['user_id', 'organization_id', 'updated_at']);
        });

        Schema::create('ai_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('conversation_id')->constrained('ai_conversations')->cascadeOnDelete();
            $table->string('role', 16);
            $table->mediumText('content');
            // The provider's raw parts (function calls, thought signatures) replayed on the next turn.
            $table->json('parts')->nullable();
            $table->json('attachments')->nullable();
            $table->json('tool_calls')->nullable();
            $table->json('tool_results')->nullable();
            $table->string('status', 24);
            $table->string('error_category', 32)->nullable();
            $table->string('model', 128)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->timestamps(3);

            $table->index(['conversation_id', 'created_at']);
            $table->unique(['conversation_id', 'request_id', 'role'], 'ai_messages_request_unique');
        });

        Schema::create('ai_usage', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('connection_id')->nullable()->constrained('ai_connections')->nullOnDelete();
            $table->string('provider', 32);
            $table->string('auth_type', 16)->nullable();
            $table->string('quota_project_id', 64)->nullable();
            $table->string('model', 128)->nullable();
            $table->string('request_id', 64);
            $table->string('purpose', 24);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status', 16);
            $table->string('error_category', 32)->nullable();
            $table->dateTime('created_at', 3);

            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('ai_action_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('ai_conversations')->nullOnDelete();
            $table->string('tool', 64);
            $table->json('arguments');
            $table->char('arguments_hash', 64);
            $table->boolean('requires_confirmation');
            $table->string('status', 24);
            $table->json('result')->nullable();
            $table->string('error', 500)->nullable();
            $table->dateTime('expires_at', 3)->nullable();
            $table->dateTime('confirmed_at', 3)->nullable();
            $table->dateTime('executed_at', 3)->nullable();
            $table->timestamps(3);

            $table->index(['user_id', 'status', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('ai_post_generations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('post_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            // Whose personal Gemini connection writes the post. Nobody else's is ever used.
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('connection_id')->nullable()->constrained('ai_connections')->nullOnDelete();
            $table->text('prompt');
            $table->string('model', 128)->nullable();
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->foreignUuid('fallback_post_id')->nullable()->constrained('posts')->nullOnDelete();
            $table->string('error_category', 32)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('generated_at', 3)->nullable();
            $table->timestamps(3);

            $table->index(['status', 'updated_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_post_generations');
        Schema::dropIfExists('ai_action_logs');
        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
        Schema::dropIfExists('ai_connections');
    }
};
