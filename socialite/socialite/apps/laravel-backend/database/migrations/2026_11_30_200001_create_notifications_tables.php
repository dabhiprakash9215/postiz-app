<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In-app notifications. Read state is per user: users.last_read_notifications.
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->text('content');
            $table->string('link')->nullable();
            $table->timestamps(3);
            $table->softDeletes('deleted_at', 3);
            $table->index('created_at');
            $table->index(['organization_id', 'created_at', 'deleted_at']);
        });

        // Emails waiting for the orchestrator's rate-limited sender.
        Schema::create('email_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('to', 254);
            $table->string('subject');
            $table->mediumText('html');
            $table->string('reply_to', 254)->nullable();
            // 'top' (notifications, invites) is sent before 'bottom' (digests, streaks).
            $table->string('priority', 8);
            $table->string('status', 16);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('available_at', 3);
            $table->uuid('lease_id')->nullable();
            $table->dateTime('leased_until', 3)->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('sent_at', 3)->nullable();
            $table->timestamps(3);
            $table->index(['status', 'priority', 'available_at']);
            $table->index(['status', 'leased_until']);
        });

        // Notifications waiting for the hourly digest email of their organization.
        Schema::create('notification_digest_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('title')->nullable();
            $table->text('message');
            $table->string('type', 8);
            $table->timestamps(3);
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_digest_items');
        Schema::dropIfExists('email_outbox');
        Schema::dropIfExists('notifications');
    }
};
