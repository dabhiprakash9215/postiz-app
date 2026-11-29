<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('api_key')->nullable()->index();
            $table->string('payment_id')->nullable()->index();
            $table->dateTime('streak_since', 3)->nullable()->index();
            $table->boolean('allow_trial')->default(false);
            $table->boolean('is_trailing')->default(false);
            $table->enum('shortlink', ['ASK', 'YES', 'NO'])->default('ASK');
            $table->timestamps(3);
            $table->softDeletes('deleted_at', 3);
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};
