<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_webhooks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->text('app_secret');
            $table->text('verify_token');
            $table->timestamp('verified_at')->nullable();
            $table->unique(['organization_id', 'fingerprint']);
        });

        Schema::create('whatsapp_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('waba_id', 32);
            $table->string('name');
            $table->text('access_token')->nullable();
            $table->foreignUuid('webhook_id')->nullable()->constrained('whatsapp_webhooks')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'waba_id']);
        });

        Schema::create('whatsapp_numbers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('phone_number_id', 32)->unique();
            $table->string('display_number');
            $table->string('label')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_number_members', function (Blueprint $table): void {
            $table->foreignUuid('number_id')->constrained('whatsapp_numbers')->cascadeOnDelete();
            $table->foreignUuid('membership_id')->constrained('organization_user')->cascadeOnDelete();
            $table->primary(['number_id', 'membership_id']);
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('number_id')->constrained('whatsapp_numbers')->cascadeOnDelete();
            $table->string('recipient', 32);
            $table->string('name')->nullable();
            $table->string('consent_source')->nullable();
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->foreignUuid('assignee_id')->nullable()->constrained('organization_user')->nullOnDelete();
            $table->unsignedInteger('unread')->default(0);
            $table->boolean('resolved')->default(false);
            $table->timestamps();
            $table->unique(['number_id', 'recipient']);
        });

        Schema::create('whatsapp_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('contact_id')->constrained('whatsapp_contacts')->cascadeOnDelete();
            $table->string('meta_id', 191)->nullable();
            $table->string('direction', 12);
            $table->string('kind', 24);
            $table->text('body')->nullable();
            $table->string('media_id', 48)->nullable();
            $table->string('status', 24);
            $table->string('error_code', 32)->nullable();
            $table->string('pricing_category', 32)->nullable();
            $table->boolean('billable')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->unique(['contact_id', 'meta_id']);
        });

        Schema::create('whatsapp_campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('number_id')->constrained('whatsapp_numbers')->cascadeOnDelete();
            $table->string('name');
            $table->string('template_name');
            $table->string('language', 24);
            $table->string('category', 24);
            $table->json('parameters');
            $table->timestamp('scheduled_at')->index();
            $table->boolean('paused')->default(false);
            $table->timestamps();
        });

        Schema::create('whatsapp_campaign_recipients', function (Blueprint $table): void {
            $table->foreignUuid('campaign_id')->constrained('whatsapp_campaigns')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('whatsapp_contacts')->cascadeOnDelete();
            $table->foreignUuid('message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('status', 24)->default('pending');
            $table->primary(['campaign_id', 'contact_id']);
        });

        Schema::create('whatsapp_automations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('number_id')->constrained('whatsapp_numbers')->cascadeOnDelete();
            $table->string('keyword', 100);
            $table->text('reply');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['number_id', 'keyword']);
        });
    }

    public function down(): void
    {
        foreach (['automations', 'campaign_recipients', 'campaigns', 'messages', 'contacts', 'number_members', 'numbers', 'accounts', 'webhooks'] as $table) {
            Schema::dropIfExists('whatsapp_'.$table);
        }
    }
};
