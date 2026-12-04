<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_console_sessions', function (Blueprint $table): void {
            $table->string('token_hash', 64)->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('identity_hash', 64);
            $table->dateTime('expires_at')->index();
        });

        Schema::create('admin_console_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('values');
            $table->unsignedInteger('revision')->default(1);
        });

        Schema::create('admin_console_audit', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('actor_id')->nullable()->index();
            $table->string('action', 64);
            $table->uuid('target_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('created_at')->index();
        });

        Schema::create('admin_console_invitations', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('issuer_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
        });

        Schema::create('admin_console_digests', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->dateTime('sent_at')->nullable();
        });

        Schema::create('admin_console_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('verifier', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_console_challenges');
        Schema::dropIfExists('admin_console_digests');
        Schema::dropIfExists('admin_console_invitations');
        Schema::dropIfExists('admin_console_audit');
        Schema::dropIfExists('admin_console_settings');
        Schema::dropIfExists('admin_console_sessions');
    }
};
