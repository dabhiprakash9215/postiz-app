<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->boolean('refresh_needed')->default(false);
            $table->boolean('in_between_steps')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->dropColumn(['refresh_needed', 'in_between_steps']);
        });
    }
};
