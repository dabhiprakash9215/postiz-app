<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orchestrator_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 64);
            // Mirrors a Temporal workflow id: one live job per key.
            $table->string('unique_key', 191)->nullable()->unique();
            $table->uuid('organization_id')->nullable()->index();
            // Identifiers only. Credentials never go into a job row.
            $table->json('payload');
            $table->json('state')->nullable();
            $table->string('status', 16);
            $table->dateTime('available_at', 3);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->uuid('lease_id')->nullable();
            $table->dateTime('leased_until', 3)->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('finished_at', 3)->nullable();
            $table->timestamps(3);
            $table->index(['status', 'available_at']);
            $table->index(['status', 'leased_until']);
            $table->index(['type', 'status']);
        });

        Schema::create('orchestrator_activity', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->dateTime('last_started_at', 3)->nullable();
            $table->dateTime('last_finished_at', 3)->nullable();
        });
        DB::table('orchestrator_activity')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('orchestrator_activity');
        Schema::dropIfExists('orchestrator_jobs');
    }
};
