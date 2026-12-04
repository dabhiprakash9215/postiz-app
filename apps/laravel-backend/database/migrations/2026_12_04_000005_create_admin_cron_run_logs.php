<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_cron_run_logs', function (Blueprint $table): void {
            $table->foreignUuid('run_id')->constrained('admin_cron_runs')->cascadeOnDelete();
            $table->primary('run_id');
            $table->text('output');
            $table->unsignedInteger('withheld_lines')->default(0);
            $table->boolean('truncated')->default(false);
            $table->string('exception_type', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_cron_run_logs');
    }
};
