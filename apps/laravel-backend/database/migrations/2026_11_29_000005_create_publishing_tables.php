<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('account_id', 128);
            $table->string('handle');
            $table->text('app_password')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps(3);
            $table->unique(['organization_id', 'provider', 'account_id'], 'social_org_provider_account_unique');
        });

        Schema::create('media', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('disk_path')->unique();
            $table->string('original_name');
            $table->string('mime_type', 64);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->text('alt')->nullable();
            $table->timestamps(3);
            $table->index(['organization_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreign('picture_id')->references('id')->on('media')->nullOnDelete();
        });

        Schema::create('posts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('social_connection_id')->constrained()->restrictOnDelete();
            $table->string('group_key', 64);
            $table->text('content');
            $table->string('state', 20)->default('DRAFT');
            $table->dateTime('publish_date', 3);
            $table->dateTime('published_at', 3)->nullable();
            $table->dateTime('publish_started_at', 3)->nullable();
            $table->char('record_key', 13)->nullable()->unique();
            $table->string('release_id')->nullable();
            $table->string('release_url')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps(3);
            $table->unique(['organization_id', 'group_key']);
            $table->index(['organization_id', 'publish_date']);
        });

        Schema::create('post_media', function (Blueprint $table): void {
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('media_id')->constrained('media')->restrictOnDelete();
            $table->unsignedTinyInteger('position');
            $table->text('alt')->nullable();
            $table->primary(['post_id', 'media_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_media');
        Schema::dropIfExists('posts');
        Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['picture_id']));
        Schema::dropIfExists('media');
        Schema::dropIfExists('social_connections');
    }
};
