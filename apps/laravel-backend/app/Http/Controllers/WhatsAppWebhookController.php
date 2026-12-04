<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppCloud;
use App\Services\WhatsAppChatbot;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WhatsAppWebhookController
{
    public function verify(Request $request, string $account)
    {
        $row = DB::table('whatsapp_webhooks')->where('id', $account)->firstOrFail();
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        abort_unless($request->query('hub_mode') === 'subscribe' && is_string($token)
            && is_string($challenge) && ctype_digit($challenge)
            && hash_equals(Crypt::decryptString($row->verify_token), $token), 403);
        DB::table('whatsapp_webhooks')->where('id', $account)->update(['verified_at' => now()]);

        return response($challenge)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, string $account, WhatsAppCloud $cloud, WhatsAppController $workspace, WhatsAppChatbot $chatbot)
    {
        $row = DB::table('whatsapp_webhooks')->where('id', $account)->firstOrFail();
        $secret = Crypt::decryptString($row->app_secret);
        $signature = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless(hash_equals($signature, $request->header('X-Hub-Signature-256', '')), 403);
        if ($request->input('object') !== 'whatsapp_business_account') {
            return response()->noContent();
        }

        foreach ($request->input('entry', []) as $entry) {
            $target = DB::table('whatsapp_accounts')->where('organization_id', $row->organization_id)
                ->where('waba_id', $entry['id'] ?? '')->where('webhook_id', $row->id)->first();
            if (! $target) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }
                $value = $change['value'];
                $number = $cloud->numberQuery()->where('n.account_id', $target->id)->where('n.enabled', true)
                    ->where('n.phone_number_id', $value['metadata']['phone_number_id'] ?? '')->first($cloud->senderFields());
                if (! $number) {
                    continue;
                }
                DB::table('whatsapp_numbers')->where('id', $number->id)->update(['last_event_at' => now()]);
                foreach ($value['messages'] ?? [] as $message) {
                    $this->receiveMessage($workspace, $cloud, $chatbot, $number, $message, $value['contacts'] ?? []);
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    $this->delivery($number, $status);
                }
            }
        }

        return response()->noContent();
    }

    private function receiveMessage(WhatsAppController $workspace, WhatsAppCloud $cloud, WhatsAppChatbot $chatbot, object $number, array $message, array $profiles): void
    {
        if (empty($message['from']) || empty($message['id'])) {
            return;
        }
        $kind = $message['type'] ?? 'unknown';
        $body = $message[$kind]['body'] ?? $message[$kind]['caption'] ?? $message[$kind]['button_reply']['title'] ?? null;
        $mediaId = in_array($kind, ['image', 'video', 'audio', 'document', 'sticker'], true) ? ($message[$kind]['id'] ?? null) : null;
        $profile = collect($profiles)->firstWhere('wa_id', $message['from']);
        $contact = $workspace->ensureContact($number->id, $message['from'], $profile['profile']['name'] ?? null);
        $time = Carbon::createFromTimestamp(min((int) ($message['timestamp'] ?? time()), time()), config('app.timezone'));
        $decision = DB::transaction(function () use ($contact, $kind, $body, $message, $time, $mediaId, $number, $chatbot): ?array {
            $thread = DB::table('whatsapp_contacts')->where('id', $contact->id);
            $current = $thread->lockForUpdate()->first();
            if (! DB::table('whatsapp_messages')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'contact_id' => $contact->id, 'meta_id' => $message['id'],
                'direction' => 'inbound', 'kind' => $kind, 'body' => $body, 'media_id' => $mediaId, 'status' => 'received',
                'occurred_at' => $time, 'created_at' => now(), 'updated_at' => now(),
            ])) {
                return null;
            }
            (clone $thread)->increment('unread');
            (clone $thread)->where(fn ($query) => $query->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<=', $time))
                ->update(['last_inbound_at' => $time, 'resolved' => false, 'updated_at' => now()]);
            if ($kind === 'text' && in_array(Str::lower(trim((string) $body)), ['stop', 'unsubscribe'], true)) {
                (clone $thread)->where(fn ($query) => $query->whereNull('opted_in_at')->orWhere('opted_in_at', '<=', $time))
                    ->update(['opted_out_at' => now()]);
                return null;
            }
            if (! is_string($body) || $kind !== 'text' || $time->lte(now()->subHours(24))
                || ($current->last_inbound_at && $time->lt(Carbon::parse($current->last_inbound_at)))) {
                return null;
            }
            return $chatbot->receive($number, $contact, $body, $time);
        });
        if ($decision === null) {
            return;
        }
        $reply = $decision['reply'];
        if (! $decision['handled']) {
            $reply = DB::table('whatsapp_automations')->where('number_id', $number->id)->where('enabled', true)
                ->where('keyword', Str::lower(trim($body)))->value('reply');
        }
        if ($reply !== null) {
            try {
                $cloud->send($number, $contact, 'text', ['body' => $reply], $reply);
            } catch (HttpException) {
                // The outbound record carries failed or unknown delivery state.
            }
        }
    }

    private function delivery(object $number, array $status): void
    {
        $state = $status['status'] ?? '';
        $prior = match ($state) {
            'sent' => ['submitting', 'submitted', 'unknown'],
            'failed' => ['submitting', 'submitted', 'unknown', 'sent'],
            'delivered' => ['submitting', 'submitted', 'unknown', 'sent', 'failed'],
            'read' => ['submitting', 'submitted', 'unknown', 'sent', 'failed', 'delivered'],
            default => [],
        };
        if ($prior === [] || empty($status['id'])) {
            return;
        }
        $fields = ['status' => $state, 'meta_id' => $status['id'], 'error_code' => $status['errors'][0]['code'] ?? null, 'updated_at' => now()];
        if (isset($status['pricing']['category'])) {
            $fields['pricing_category'] = $status['pricing']['category'];
        }
        if (isset($status['pricing']['billable'])) {
            $fields['billable'] = (bool) $status['pricing']['billable'];
        }
        DB::table('whatsapp_messages')->where('direction', 'outbound')->whereIn('status', $prior)
            ->whereIn('contact_id', DB::table('whatsapp_contacts')->select('id')->where('number_id', $number->id))
            ->where(function ($query) use ($status): void {
                $query->where('meta_id', $status['id']);
                if (! empty($status['biz_opaque_callback_data'])) {
                    $query->orWhere('id', $status['biz_opaque_callback_data']);
                }
            })->update($fields);
    }
}
