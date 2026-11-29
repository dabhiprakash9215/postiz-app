<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_publish_jobs', function (Blueprint $table): void {
            $table->foreignUuid('post_id')->primary()->constrained()->cascadeOnDelete();
            $table->dateTime('available_at', 3);
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->uuid('lease_id')->nullable();
            $table->dateTime('leased_until', 3)->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps(3);
            $table->index(['status', 'available_at']);
            $table->index(['status', 'leased_until']);
        });

        Schema::create('publish_scheduler_activity', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->dateTime('last_started_at')->nullable();
            $table->dateTime('last_finished_at')->nullable();
        });
        DB::table('publish_scheduler_activity')->insert(['id' => 1]);

        Schema::table('social_connections', function (Blueprint $table): void {
            $table->uuid('credential_version')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->dateTime('access_expires_at')->nullable();
            $table->string('pds_endpoint')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->dropColumn(['credential_version', 'access_token', 'refresh_token', 'access_expires_at', 'pds_endpoint']);
        });
        Schema::dropIfExists('publish_scheduler_activity');
        Schema::dropIfExists('scheduled_publish_jobs');
    }
};
