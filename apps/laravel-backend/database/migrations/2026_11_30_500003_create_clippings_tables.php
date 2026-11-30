<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clippings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->text('url');
            $table->string('status', 20)->default('analysing');
            $table->text('error')->nullable();
            $table->string('title')->nullable();
            $table->text('thumbnail')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->unsignedTinyInteger('max_clips')->default(5);
            $table->string('fit', 8)->default('blur');
            $table->json('integrations');
            $table->uuid('credits_id')->nullable();
            $table->timestamps(3);
            $table->softDeletes('deleted_at', 3);
            $table->index(['organization_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('clipping_clips', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('clipping_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('content');
            $table->double('start');
            $table->double('end');
            $table->unsignedInteger('trim_start')->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('error')->nullable();
            $table->foreignUuid('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->dateTime('drafted_at', 3)->nullable();
            $table->timestamps(3);
            $table->index(['clipping_id', 'start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clipping_clips');
        Schema::dropIfExists('clippings');
    }
};
