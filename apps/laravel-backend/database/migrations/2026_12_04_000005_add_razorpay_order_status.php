<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table): void {
            $table->string('status', 16)->default('pending')->index();
        });

        DB::table('razorpay_orders')->whereNotNull('refunded_at')->update(['status' => 'refunded']);
        DB::table('razorpay_orders')->whereNotNull('paid_at')->whereNull('refunded_at')->update(['status' => 'captured']);
    }

    public function down(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table): void {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};
