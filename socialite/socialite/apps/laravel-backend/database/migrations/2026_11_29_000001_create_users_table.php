<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email', 254);
            $table->string('password')->nullable();
            $table->enum('provider_name', ['LOCAL', 'GITHUB', 'GOOGLE', 'APPLE', 'FARCASTER', 'WALLET', 'GENERIC']);
            $table->string('provider_id')->nullable();
            $table->string('name')->nullable();
            $table->string('last_name')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->text('bio')->nullable();
            $table->integer('audience')->default(0);
            $table->uuid('picture_id')->nullable();
            $table->integer('timezone');
            $table->string('timezone_name')->nullable();
            $table->dateTime('last_read_notifications', 3)->useCurrent();
            $table->string('invite_id')->nullable();
            $table->boolean('activated')->default(true);
            $table->string('account')->nullable();
            $table->boolean('connected_account')->default(false);
            $table->dateTime('last_online', 3)->useCurrent();
            $table->string('ip', 45)->nullable();
            $table->text('agent')->nullable();
            $table->boolean('send_success_emails')->default(true);
            $table->boolean('send_failure_emails')->default(true);
            $table->boolean('send_streak_emails')->default(true);
            $table->timestamps(3);
            $table->softDeletes('deleted_at', 3);

            $table->unique(['email', 'provider_name']);
            $table->index(['provider_id', 'provider_name']);
            $table->index('account');
            $table->index('invite_id');
            $table->index('last_online');
            $table->index('last_read_notifications');
            $table->index('picture_id');
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
