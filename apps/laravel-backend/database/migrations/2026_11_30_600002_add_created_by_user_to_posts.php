<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The member who created (or first scheduled) a post, so each member's Google
 * Calendar and Sheets sync only their own posts. Nullable: existing posts,
 * public API posts and clipping drafts have no author until a member saves
 * them from the dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->foreignUuid('created_by_user_id')->nullable()->after('social_connection_id')
                ->constrained('users')->nullOnDelete();
            $table->index(['organization_id', 'created_by_user_id', 'publish_date'], 'posts_org_author_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->dropIndex('posts_org_author_date_index');
            $table->dropConstrainedForeignId('created_by_user_id');
        });
    }
};
