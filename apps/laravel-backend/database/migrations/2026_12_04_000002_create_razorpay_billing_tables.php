<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_plans', function (Blueprint $table): void {
            $table->string('code', 40)->primary();
            $table->string('name');
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('access_days');
        });

        Schema::create('razorpay_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('plan_code', 40);
            $table->foreign('plan_code')->references('code')->on('billing_plans');
            $table->string('mode', 4);
            $table->string('order_id', 64)->unique();
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('access_days');
            $table->string('payment_id', 64)->nullable()->unique();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('access_until')->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'mode', 'access_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('razorpay_orders');
        Schema::dropIfExists('billing_plans');
    }
};
