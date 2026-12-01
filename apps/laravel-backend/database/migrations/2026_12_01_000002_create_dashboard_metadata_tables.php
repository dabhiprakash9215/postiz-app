<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('organizations', 'shortlink')) {
            Schema::table('organizations', function (Blueprint $table): void {
                $table->string('shortlink', 10)->default('NO')->after('allow_trial');
            });
        }

        if (! Schema::hasTable('tags')) {
            Schema::create('tags', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
                $table->string('name', 120);
                $table->string('color', 32);
                $table->softDeletes('deleted_at', 3);
                $table->timestamps(3);
                $table->index(['organization_id', 'deleted_at']);
            });
        }

        if (! Schema::hasTable('post_tag')) {
            Schema::create('post_tag', function (Blueprint $table): void {
                $table->foreignUuid('post_id')->constrained('posts')->cascadeOnDelete();
                $table->foreignUuid('tag_id')->constrained('tags')->cascadeOnDelete();
                $table->primary(['post_id', 'tag_id']);
            });
        }

        if (! Schema::hasTable('sets')) {
            Schema::create('sets', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
                $table->string('name', 255);
                $table->longText('content');
                $table->timestamps(3);
                $table->index('organization_id');
            });
        }

        if (! Schema::hasTable('signatures')) {
            Schema::create('signatures', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
                $table->text('content');
                $table->boolean('auto_add')->default(false);
                $table->softDeletes('deleted_at', 3);
                $table->timestamps(3);
                $table->index(['organization_id', 'deleted_at']);
            });
        }

        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('title', 255);
                $table->text('description');
                $table->string('color', 16)->default('INFO');
                $table->timestamps(3);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('third_parties')) {
            Schema::create('third_parties', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
                $table->string('identifier', 64);
                $table->string('name', 255);
                $table->string('internal_id', 191);
                $table->text('api_key');
                $table->softDeletes('deleted_at', 3);
                $table->timestamps(3);
                $table->unique(['organization_id', 'internal_id'], 'third_parties_org_internal_unique');
                $table->index(['organization_id', 'deleted_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('third_parties');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('signatures');
        Schema::dropIfExists('sets');
        Schema::dropIfExists('post_tag');
        Schema::dropIfExists('tags');
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('shortlink'));
    }
};
