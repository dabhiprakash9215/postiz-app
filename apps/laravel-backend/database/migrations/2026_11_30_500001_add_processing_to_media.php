<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing rows were never processed, so they are ready as they are.
        Schema::table('media', function (Blueprint $table): void {
            $table->string('status', 16)->default('ready')->after('alt');
            $table->text('processing_error')->nullable()->after('status');
            $table->string('processing_job_id', 128)->nullable()->after('processing_error');
            $table->unsignedBigInteger('file_size')->default(0)->after('height');
        });
    }

    public function down(): void
    {
        Schema::table('media', fn (Blueprint $table) => $table->dropColumn(['status', 'processing_error', 'processing_job_id', 'file_size']));
    }
};
