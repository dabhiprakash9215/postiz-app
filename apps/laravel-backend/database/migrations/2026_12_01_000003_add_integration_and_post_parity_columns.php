<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customers')) {
            Schema::create('customers', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
                $table->string('name', 255);
                $table->timestamps(3);
                $table->index('organization_id', 'customers_org_idx');
            });
        }

        Schema::table('social_connections', function (Blueprint $table): void {
            if (! Schema::hasColumn('social_connections', 'custom_name')) {
                $table->string('custom_name', 255)->nullable()->after('handle');
            }
            if (! Schema::hasColumn('social_connections', 'group_name')) {
                $table->string('group_name', 120)->nullable()->after('custom_name');
            }
            if (! Schema::hasColumn('social_connections', 'customer_id')) {
                $table->uuid('customer_id')->nullable()->after('group_name');
                $table->index('customer_id', 'sc_customer_id_idx');
            }
            if (! Schema::hasColumn('social_connections', 'additional_settings')) {
                $table->text('additional_settings')->nullable()->after('provider_data');
            }
            if (! Schema::hasColumn('social_connections', 'posting_times')) {
                $table->json('posting_times')->nullable()->after('additional_settings');
            }
        });

        if (! Schema::hasTable('post_comments')) {
            Schema::create('post_comments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('post_id')->constrained('posts')->cascadeOnDelete();
                $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $table->uuid('parent_comment_id')->nullable();
                $table->text('content');
                $table->boolean('resolved')->default(false);
                $table->string('ip_address', 64)->nullable();
                $table->timestamps(3);
                $table->index(['post_id', 'created_at'], 'post_comments_post_idx');
                $table->index(['organization_id', 'resolved'], 'post_comments_org_res_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('post_comments');
        Schema::table('social_connections', function (Blueprint $table): void {
            foreach (['posting_times', 'additional_settings', 'customer_id', 'group_name', 'custom_name'] as $column) {
                if (Schema::hasColumn('social_connections', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::dropIfExists('customers');
    }
};
