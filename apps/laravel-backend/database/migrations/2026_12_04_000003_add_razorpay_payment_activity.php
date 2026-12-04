<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('razorpay_orders', function (Blueprint $table): void {
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('razorpay_payment_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('razorpay_order_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('reference', 64);
            $table->string('source', 16);
            $table->string('reason', 64)->nullable();
            $table->unsignedInteger('amount')->nullable();
            $table->foreignUuid('email_outbox_id')->nullable()->constrained('email_outbox')->nullOnDelete();
            $table->dateTime('created_at', 3);
            $table->unique(['razorpay_order_id', 'type', 'reference'], 'razorpay_payment_event_unique');
        });

        DB::table('razorpay_orders')->chunkById(200, function ($orders): void {
            $events = [];
            foreach ($orders as $order) {
                foreach ([
                    'order_created' => [$order->order_id, $order->created_at],
                    'payment_captured' => [$order->payment_id, $order->paid_at],
                    'payment_refunded' => [$order->payment_id, $order->refunded_at],
                ] as $type => [$reference, $at]) {
                    if ($reference && $at) {
                        $events[] = [
                            'id' => (string) Str::uuid(),
                            'razorpay_order_id' => $order->id,
                            'type' => $type,
                            'reference' => $reference,
                            'source' => 'import',
                            'created_at' => $at,
                        ];
                    }
                }
            }
            if ($events !== []) {
                DB::table('razorpay_payment_events')->insertOrIgnore($events);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('razorpay_payment_events');
        Schema::table('razorpay_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by_user_id');
        });
    }
};
