<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_publish_jobs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('pending_checks')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_publish_jobs', function (Blueprint $table): void {
            $table->dropColumn('pending_checks');
        });
    }
};
