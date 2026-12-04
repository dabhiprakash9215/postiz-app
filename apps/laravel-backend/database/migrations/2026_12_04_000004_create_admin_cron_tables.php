<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_cron_tasks', function (Blueprint $table): void {
            $table->string('task', 64)->primary();
            $table->boolean('enabled')->default(true);
            $table->string('cadence', 16)->nullable();
            $table->dateTime('requested_at')->nullable();
            $table->uuid('requested_by')->nullable();
            $table->uuid('active_run')->nullable();
            $table->dateTime('leased_until')->nullable();
            $table->dateTime('last_started_at')->nullable();
        });
        Schema::create('admin_cron_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('task', 64);
            $table->string('trigger', 16);
            $table->string('status', 16);
            $table->uuid('requested_by')->nullable();
            $table->smallInteger('exit_code')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->index(['task', 'started_at']);
        });
        Schema::create('admin_cron_workers', function (Blueprint $table): void {
            $table->string('worker', 16)->primary();
            $table->dateTime('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_cron_workers');
        Schema::dropIfExists('admin_cron_runs');
        Schema::dropIfExists('admin_cron_tasks');
    }
};
