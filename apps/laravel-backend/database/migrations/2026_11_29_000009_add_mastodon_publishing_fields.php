<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', fn (Blueprint $table) => $table->string('service_origin')->nullable());
        Schema::table('posts', fn (Blueprint $table) => $table->dateTime('provider_write_started_at', 3)->nullable());
    }

    public function down(): void
    {
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn('provider_write_started_at'));
        Schema::table('social_connections', fn (Blueprint $table) => $table->dropColumn('service_origin'));
    }
};
