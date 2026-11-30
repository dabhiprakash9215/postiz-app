<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            // A comment or thread reply points at the post before it; the root has none.
            $table->foreignUuid('parent_post_id')->nullable()->constrained('posts')->cascadeOnDelete();
            $table->unsignedInteger('delay')->default(0);
            $table->unsignedSmallInteger('interval_in_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_post_id');
            $table->dropColumn(['delay', 'interval_in_days']);
        });
    }
};
