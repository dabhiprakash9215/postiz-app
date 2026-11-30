<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Prisma Plugs: a provider plug (auto repost, auto plug comment) enabled on a channel.
        Schema::create('plugs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('social_connection_id')->constrained()->cascadeOnDelete();
            $table->string('plug_function', 64);
            // The plug fields as saved by the editor: [{name, value}].
            $table->json('data');
            $table->boolean('activated')->default(true);
            $table->timestamps(3);
            $table->unique(['plug_function', 'social_connection_id']);
            $table->index('organization_id');
        });

        // Prisma ExisingPlugData: provider actions a plug already performed,
        // recorded before the call so a retry never repeats it.
        Schema::create('existing_plug_data', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('social_connection_id')->constrained()->cascadeOnDelete();
            $table->string('method_name', 64);
            $table->string('value', 191);
            $table->timestamps(3);
            $table->unique(['social_connection_id', 'method_name', 'value'], 'existing_plug_data_unique');
        });

        // Prisma AutoPost: an RSS feed that creates drafts for new items.
        Schema::create('autoposts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('content')->nullable();
            $table->boolean('on_slot')->default(false);
            $table->boolean('sync_last')->default(false);
            $table->string('url', 2048);
            $table->string('last_url', 2048)->default('');
            $table->boolean('active')->default(true);
            $table->boolean('add_picture')->default(false);
            $table->boolean('generate_content')->default(false);
            // The selected channels: [{id}], or [] for every channel.
            $table->json('integrations');
            $table->timestamps(3);
            $table->softDeletes('deleted_at', 3);
            $table->index('deleted_at');
            $table->index(['active', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('autoposts');
        Schema::dropIfExists('existing_plug_data');
        Schema::dropIfExists('plugs');
    }
};
