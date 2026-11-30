<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_sessions', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('expires_at')->index();
        });

        Schema::create('auth_challenges', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->enum('purpose', ['activate', 'reset']);
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at')->index();
            $table->primary(['user_id', 'purpose']);
        });

        Schema::create('organization_invites', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('issuer_id')->constrained('users')->cascadeOnDelete();
            $table->string('email', 254)->nullable();
            $table->enum('role', ['ADMIN', 'USER']);
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_invites');
        Schema::dropIfExists('auth_challenges');
        Schema::dropIfExists('auth_sessions');
    }
};
