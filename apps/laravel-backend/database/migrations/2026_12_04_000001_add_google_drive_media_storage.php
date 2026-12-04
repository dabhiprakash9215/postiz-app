<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('google_workspace_accounts', function (Blueprint $table): void {
            $table->boolean('drive_granted')->default(false);
        });
        DB::table('google_workspace_accounts')->where('sheets_enabled', true)->update(['drive_granted' => true]);

        Schema::table('media', function (Blueprint $table): void {
            $table->string('drive_file_id', 160)->nullable();
            $table->uuid('drive_owner_id')->nullable();
            $table->string('drive_account_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media', fn (Blueprint $table) => $table->dropColumn(['drive_file_id', 'drive_owner_id', 'drive_account_email']));
        Schema::table('google_workspace_accounts', fn (Blueprint $table) => $table->dropColumn('drive_granted'));
    }
};
