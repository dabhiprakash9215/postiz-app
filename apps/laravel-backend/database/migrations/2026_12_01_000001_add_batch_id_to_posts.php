<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->uuid('batch_id')->nullable()->after('group_key');
            $table->index(['organization_id', 'batch_id'], 'posts_org_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->dropIndex('posts_org_batch_idx');
            $table->dropColumn('batch_id');
        });
    }
};
