<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_chatbots', function (Blueprint $table): void {
            $table->foreignUuid('number_id')->primary()->constrained('whatsapp_numbers')->cascadeOnDelete();
            $table->json('draft');
            $table->json('published')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('whatsapp_chatbot_sessions', function (Blueprint $table): void {
            $table->foreignUuid('contact_id')->primary()->constrained('whatsapp_contacts')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('step_id', 36)->nullable();
            $table->boolean('handoff')->default(false);
            $table->timestamp('last_input_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_chatbot_sessions');
        Schema::dropIfExists('whatsapp_chatbots');
    }
};
