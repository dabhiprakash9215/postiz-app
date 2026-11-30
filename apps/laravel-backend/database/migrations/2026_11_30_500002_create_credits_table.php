<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Usage ledger of metered AI work (ai_videos, clipping_minutes). The
        // caller picks the id of a charge, so charging twice is one row and the
        // same id refunds it.
        Schema::create('credits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->integer('credits');
            $table->string('type', 32);
            $table->timestamps(3);
            $table->index(['organization_id', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credits');
    }
};
