<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('name')->nullable();
            $table->string('picture')->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->dateTime('token_expires_at', 3)->nullable();
            $table->string('last_history_id', 64)->nullable();
            $table->dateTime('last_synced_at', 3)->nullable();
            $table->timestamps(3);

            $table->unique(['organization_id', 'email'], 'gmail_org_email_unique');
            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('gmail_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('gmail_account_id')->constrained('gmail_accounts')->cascadeOnDelete();
            $table->string('gmail_message_id', 128);
            $table->string('thread_id', 128)->nullable();
            $table->string('from_email')->nullable();
            $table->string('from_name')->nullable();
            $table->string('to_email')->nullable();
            $table->string('subject', 512)->nullable();
            $table->text('snippet')->nullable();
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->json('labels')->nullable();
            $table->boolean('is_read')->default(true);
            $table->boolean('has_attachments')->default(false);
            $table->dateTime('received_at', 3)->nullable();
            $table->timestamps(3);

            $table->unique(['gmail_account_id', 'gmail_message_id'], 'gmail_acc_msg_unique');
            $table->index(['organization_id', 'received_at']);
            $table->index(['gmail_account_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gmail_messages');
        Schema::dropIfExists('gmail_accounts');
    }
};
