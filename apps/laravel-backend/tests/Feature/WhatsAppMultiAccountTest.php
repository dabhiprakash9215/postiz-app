<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateDashboard;
use App\Http\Middleware\CheckRequestOrigin;
use App\Models\Organization;
use App\Models\User;
use App\Services\WhatsAppCampaignRunner;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WhatsAppMultiAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);
        DB::purge('sqlite');
        foreach (glob(database_path('migrations/2026_11_29_00000[1-3]_*.php')) as $file) {
            (require $file)->up();
        }
        (require database_path('migrations/2026_12_04_000006_create_whatsapp_tables.php'))->up();
        (require database_path('migrations/2026_12_04_000007_create_whatsapp_chatbots.php'))->up();
        $this->withoutMiddleware([AuthenticateDashboard::class, CheckRequestOrigin::class]);
        Http::preventStrayRequests();
    }

    public function test_multiple_accounts_share_a_webhook_and_each_reply_uses_its_receiving_number(): void
    {
        $organization = Organization::create(['name' => 'WhatsApp workspace']);
        $this->actingAs($this->member($organization, 'owner@example.test', 'SUPERADMIN'));
        Http::fake([
            'graph.facebook.com/*/101/phone_numbers*' => Http::response(['data' => [
                ['id' => '1001', 'display_phone_number' => '+12025550101'],
                ['id' => '1002', 'display_phone_number' => '+12025550102'],
            ]]),
            'graph.facebook.com/*/102/phone_numbers*' => Http::response(['data' => [['id' => '2001', 'display_phone_number' => '+12025550201']]]),
            'graph.facebook.com/*/1002/messages' => Http::response(['messages' => [['id' => 'outbound-1002']]]),
        ]);
        $first = $this->postJson('/api/whatsapp/accounts', [
            'waba_id' => '101', 'name' => 'First account', 'access_token' => 'first-token', 'app_secret' => 'app-secret', 'numbers' => ['1001', '1002'],
        ])->assertOk()->json('accounts.0');
        $accounts = $this->postJson('/api/whatsapp/accounts', [
            'waba_id' => '102', 'name' => 'Second account', 'access_token' => 'second-token', 'app_secret' => 'app-secret', 'numbers' => ['2001'],
        ])->assertOk()->json('accounts');
        $this->assertCount(2, $accounts);
        $this->assertSame($accounts[0]['webhook_url'], $accounts[1]['webhook_url']);
        $this->assertStringNotContainsString('first-token', DB::table('whatsapp_accounts')->where('waba_id', '101')->value('access_token'));

        $path = parse_url($first['webhook_url'], PHP_URL_PATH);
        $this->get($path.'?'.http_build_query(['hub.mode' => 'subscribe', 'hub.verify_token' => $first['verify_token'], 'hub.challenge' => '123']))
            ->assertOk()->assertSeeText('123');
        $this->webhook($path, [[
            'id' => '101', 'changes' => [$this->inbound('1002', 'incoming-1')],
        ], [
            'id' => '102', 'changes' => [$this->inbound('2001', 'incoming-2')],
        ]], 'wrong-secret')->assertForbidden();
        $entries = [
            ['id' => '101', 'changes' => [$this->inbound('1002', 'incoming-1')]],
            ['id' => '102', 'changes' => [$this->inbound('2001', 'incoming-2')]],
        ];
        $this->webhook($path, $entries)->assertNoContent();
        $this->webhook($path, $entries)->assertNoContent();
        $threads = collect($this->getJson('/api/whatsapp/contacts?inbox=1')->assertOk()->json('data'))->keyBy('display_number');
        $this->assertCount(2, $threads);
        $this->assertSame(2, DB::table('whatsapp_messages')->count());

        $contact = $threads['+12025550102']['id'];
        $this->postJson("/api/whatsapp/contacts/$contact/messages", ['text' => 'Reply'])->assertCreated();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/1002/messages') && $request->hasHeader('Authorization', 'Bearer first-token'));
        $this->webhook($path, [['id' => '101', 'changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '1002'], 'statuses' => [
                ['id' => 'outbound-1002', 'status' => 'delivered'], ['id' => 'outbound-1002', 'status' => 'sent'],
            ],
        ]]]]])->assertNoContent();
        $this->assertSame('delivered', DB::table('whatsapp_messages')->where('meta_id', 'outbound-1002')->value('status'));

        $agent = $this->member($organization, 'agent@example.test', 'USER');
        $agentId = $agent->activeMemberships()->first()->id;
        $numberId = $threads['+12025550102']['number_id'];
        $this->patchJson("/api/whatsapp/numbers/$numberId", ['members' => [$agentId]])->assertOk();
        $this->patchJson("/api/whatsapp/contacts/$contact", ['assignee_id' => $agentId, 'mark_read' => true])->assertOk();
        $this->actingAs($agent)->getJson('/api/whatsapp/contacts?inbox=1')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/whatsapp/contacts/$contact/notes", ['text' => 'Internal follow-up'])->assertCreated();
        $this->getJson("/api/whatsapp/contacts/$contact/messages")->assertOk()->assertJsonFragment(['direction' => 'internal', 'body' => 'Internal follow-up']);
        $other = Organization::create(['name' => 'Separate workspace']);
        $this->actingAs($this->member($other, 'other@example.test', 'SUPERADMIN'))
            ->getJson("/api/whatsapp/contacts/$contact/messages")->assertNotFound();
    }

    public function test_campaign_sends_only_through_the_selected_number_and_rechecks_consent(): void
    {
        $organization = Organization::create(['name' => 'Campaign workspace']);
        $this->actingAs($this->member($organization, 'campaign@example.test', 'SUPERADMIN'));
        Http::fake([
            'graph.facebook.com/*/301/phone_numbers*' => Http::response(['data' => [['id' => '3001', 'display_phone_number' => '+12025550301']]]),
            'graph.facebook.com/*/301/message_templates*' => Http::response(['data' => [[
                'id' => 't1', 'name' => 'order_update', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY',
                'components' => [['type' => 'BODY', 'text' => 'Your order {{1}} is ready.']],
            ]]]),
            'graph.facebook.com/*/3001/messages' => Http::response(['messages' => [['id' => 'campaign-outbound']]]),
        ]);
        $number = $this->postJson('/api/whatsapp/accounts', [
            'waba_id' => '301', 'name' => 'Campaign account', 'access_token' => 'campaign-token', 'app_secret' => 'campaign-secret', 'numbers' => ['3001'],
        ])->assertOk()->json('accounts.0.numbers.0.id');
        $contactData = ['number_id' => $number, 'recipient' => '+12025550001', 'consent' => 'opt_in', 'consent_source' => 'Order checkout'];
        $first = $this->postJson('/api/whatsapp/contacts', $contactData)->assertOk()->json('id');
        $recipient = '+12025550002';
        $second = $this->postJson('/api/whatsapp/contacts', array_replace($contactData, ['recipient' => $recipient]))->assertOk()->json('id');
        $campaign = $this->postJson("/api/whatsapp/numbers/$number/campaigns", [
            'name' => 'Order updates', 'template' => 'order_update', 'language' => 'en_US', 'scheduled_at' => now()->subMinute()->toISOString(),
            'contacts' => [$first, $second], 'parameters' => ['A-123'],
        ])->assertCreated()->json('id');
        $this->postJson('/api/whatsapp/contacts', ['number_id' => $number, 'recipient' => $recipient, 'consent' => 'opt_out'])->assertOk();

        app(WhatsAppCampaignRunner::class)->run();
        app(WhatsAppCampaignRunner::class)->run();
        $attempts = Http::recorded(fn ($request) => str_ends_with($request->url(), '/3001/messages'));
        $this->assertCount(1, $attempts);
        $this->assertSame('12025550001', $attempts->first()[0]['to']);
        $this->assertSame('A-123', $attempts->first()[0]['template']['components'][0]['parameters'][0]['text']);
        $this->getJson("/api/whatsapp/numbers/$number/operations")->assertOk()
            ->assertJsonPath('campaigns.0.id', $campaign)->assertJsonPath('campaigns.0.counts.skipped', 1)
            ->assertJsonPath('campaigns.0.counts.submitted', 1);
    }

    public function test_chatbot_draft_preview_publish_and_human_handoff(): void
    {
        $organization = Organization::create(['name' => 'Bot workspace']);
        $this->actingAs($this->member($organization, 'bot-owner@example.test', 'SUPERADMIN'));
        $sequence = 0;
        Http::fake([
            'graph.facebook.com/*/401/phone_numbers*' => Http::response(['data' => [
                ['id' => '4001', 'display_phone_number' => '+12025550401'],
                ['id' => '4002', 'display_phone_number' => '+12025550402'],
            ]]),
            'graph.facebook.com/*/4001/messages' => function () use (&$sequence) {
                return Http::response(['messages' => [['id' => 'bot-outbound-'.++$sequence]]]);
            },
        ]);
        $account = $this->postJson('/api/whatsapp/accounts', [
            'waba_id' => '401', 'name' => 'Bot account', 'access_token' => 'bot-token', 'app_secret' => 'app-secret', 'numbers' => ['4001', '4002'],
        ])->assertOk()->json('accounts.0');
        $number = collect($account['numbers'])->firstWhere('phone_number_id', '4001')['id'];
        $endpoint = "/api/whatsapp/numbers/$number/chatbot";
        $menu = (string) Str::uuid();
        $help = (string) Str::uuid();
        $flow = [
            'name' => 'Support', 'trigger' => 'menu', 'start' => $menu,
            'fallback' => 'Choose an option.', 'handoff' => 'Our team will reply.', 'closing' => 'Thanks!',
            'steps' => [
                ['id' => $menu, 'name' => 'Menu', 'message' => 'Welcome!', 'options' => [
                    ['key' => '1', 'label' => 'Opening hours', 'action' => 'goto', 'target' => $help],
                ]],
                ['id' => $help, 'name' => 'Hours', 'message' => 'Open 9 to 5.', 'options' => [
                    ['key' => '1', 'label' => 'Talk to someone', 'action' => 'handoff'],
                ]],
            ],
        ];
        $this->putJson($endpoint, ['flow' => $flow])->assertOk()->assertJsonPath('enabled', false);
        $this->postJson($endpoint.'/preview', ['flow' => $flow, 'inputs' => ['menu', 'invalid', '1', 'agent']])->assertOk()
            ->assertJsonPath('turns.1.handoff', false)->assertJsonPath('turns.3.reply', 'Our team will reply.');
        $path = parse_url($account['webhook_url'], PHP_URL_PATH);
        $trigger = fn (string $id, string $text, string $sender = '4001') => $this->webhook($path, [
            ['id' => '401', 'changes' => [$this->inbound($sender, $id, $text)]],
        ]);
        $trigger('before-publish', 'menu')->assertNoContent();
        $this->assertSame(0, $sequence);
        $this->postJson($endpoint.'/publish')->assertOk()->assertJsonPath('revision', 1);
        $trigger('other-number', 'menu', '4002')->assertNoContent();
        $trigger('live-start', 'menu')->assertNoContent();
        $trigger('live-start', 'menu')->assertNoContent();
        $trigger('live-choice', '1')->assertNoContent();
        $trigger('live-handoff', '1')->assertNoContent();
        $trigger('with-agent', 'menu')->assertNoContent();
        $this->assertSame(3, $sequence);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/4001/messages') && $request['text']['body'] === 'Our team will reply.');
        $contacts = collect($this->getJson('/api/whatsapp/contacts?inbox=1')->assertOk()->json('data'));
        $contact = $contacts->firstWhere('number_id', $number)['id'];
        $this->getJson("/api/whatsapp/contacts/$contact/messages")->assertOk()->assertJsonPath('chatbot_handoff', true);
        $this->patchJson("/api/whatsapp/contacts/$contact/chatbot", ['handoff' => false])->assertOk()->assertJsonPath('handoff', false);
        $trigger('start-again', 'menu')->assertNoContent();
        $this->assertSame(4, $sequence);
        $this->postJson($endpoint.'/pause')->assertOk()->assertJsonPath('enabled', false);
        $trigger('paused', 'menu')->assertNoContent();
        $this->assertSame(4, $sequence);
    }

    public function test_direct_send_message_to_any_recipient(): void
    {
        $organization = Organization::create(['name' => 'Direct send workspace']);
        $this->actingAs($this->member($organization, 'sender@example.test', 'SUPERADMIN'));
        Http::fake([
            'graph.facebook.com/*/501/phone_numbers*' => Http::response(['data' => [['id' => '5001', 'display_phone_number' => '+12025550501']]]),
            'graph.facebook.com/*/501/message_templates*' => Http::response(['data' => [[
                'id' => 'tpl-1', 'name' => 'welcome_note', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY',
                'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, welcome aboard!']],
            ]]]),
            'graph.facebook.com/*/5001/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'direct-text-1']]])
                ->push(['messages' => [['id' => 'direct-tpl-1']]]),
        ]);

        $number = $this->postJson('/api/whatsapp/accounts', [
            'waba_id' => '501', 'name' => 'Direct account', 'access_token' => 'direct-token', 'app_secret' => 'app-secret', 'numbers' => ['5001'],
        ])->assertOk()->json('accounts.0.numbers.0.id');

        // 1. Direct text send to a formatted brand-new recipient
        $textResponse = $this->postJson('/api/whatsapp/messages', [
            'number_id' => $number,
            'recipient' => '+91 98765-43210',
            'name' => 'Prakash',
            'text' => 'Hello Prakash!',
        ])->assertCreated()
            ->assertJsonPath('contact.recipient', '919876543210')
            ->assertJsonPath('contact.name', 'Prakash');

        $contactId = $textResponse->json('contact.id');
        $this->getJson('/api/whatsapp/contacts?inbox=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/whatsapp/contacts/$contactId/messages")->assertOk()->assertJsonFragment(['body' => 'Hello Prakash!']);

        // 2. Approved template send with inline opt-in consent
        $this->postJson('/api/whatsapp/messages', [
            'number_id' => $number,
            'recipient' => '+15551381302',
            'template' => 'welcome_note',
            'language' => 'en_US',
            'parameters' => ['Alex'],
            'opt_in' => true,
        ])->assertCreated()->assertJsonPath('contact.recipient', '15551381302');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/5001/messages') && $request['to'] === '919876543210' && ($request['text']['body'] ?? null) === 'Hello Prakash!');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/5001/messages') && $request['to'] === '15551381302' && ($request['template']['name'] ?? null) === 'welcome_note');

        // 3. Opted-out contact cannot be messaged
        $this->postJson('/api/whatsapp/contacts', ['number_id' => $number, 'recipient' => '+919876543210', 'consent' => 'opt_out'])->assertOk();
        $this->postJson('/api/whatsapp/messages', [
            'number_id' => $number,
            'recipient' => '+919876543210',
            'text' => 'Should be blocked',
        ])->assertStatus(422);
    }

    private function member(Organization $organization, string $email, string $role): User
    {
        $user = User::create(['email' => $email, 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $membership = $organization->memberships()->create(['user_id' => $user->id]);
        $membership->forceFill(['role' => $role])->save();

        return $user;
    }

    private function inbound(string $number, string $message, string $body = 'Hello'): array
    {
        return ['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => $number],
            'messages' => [['id' => $message, 'from' => '12025550000', 'type' => 'text', 'text' => ['body' => $body], 'timestamp' => (string) time()]],
        ]];
    }

    private function webhook(string $path, array $entries, string $secret = 'app-secret')
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => $entries], JSON_THROW_ON_ERROR);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    }
}
