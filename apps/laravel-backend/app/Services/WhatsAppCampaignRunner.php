<?php

namespace App\Services;

use App\Http\Controllers\WhatsAppController;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WhatsAppCampaignRunner
{
    public function __construct(private WhatsAppCloud $cloud, private WhatsAppController $workspace) {}

    public function run(): void
    {
        $start = microtime(true);
        $stale = DB::table('whatsapp_campaign_recipients')->where('status', 'processing')->where('claimed_at', '<', now()->subMinutes(10));
        DB::table('whatsapp_messages')->where('status', 'submitting')->whereIn('id', (clone $stale)->select('message_id'))
            ->update(['status' => 'unknown', 'updated_at' => now()]);
        $stale->update(['status' => 'unknown']);
        $candidates = DB::table('whatsapp_campaign_recipients as r')->join('whatsapp_campaigns as c', 'c.id', '=', 'r.campaign_id')
            ->join('whatsapp_numbers as n', 'n.id', '=', 'c.number_id')->join('whatsapp_accounts as a', 'a.id', '=', 'n.account_id')
            ->where('n.enabled', true)->whereNotNull('a.access_token')->where('c.paused', false)->where('r.status', 'pending')
            ->where(fn ($query) => $query->whereNull('r.retry_at')->orWhere('r.retry_at', '<=', now()))
            ->where('c.scheduled_at', '<=', now())->orderBy('c.scheduled_at')->orderBy('c.id')->orderBy('r.contact_id')
            ->limit(20)->get(['r.contact_id', 'r.attempts', 'c.*']);
        $payloads = [];
        foreach ($candidates as $candidate) {
            if (microtime(true) - $start > 35) {
                break;
            }
            $job = DB::table('whatsapp_campaign_recipients')->where('campaign_id', $candidate->id)->where('contact_id', $candidate->contact_id);
            if (! (clone $job)->where('status', 'pending')->update(['status' => 'processing', 'claimed_at' => now()])) {
                continue;
            }
            $sender = $this->cloud->numberQuery()->where('n.id', $candidate->number_id)->first($this->cloud->senderFields());
            if (! $sender?->enabled || ! $sender->access_token || DB::table('whatsapp_campaigns')->where('id', $candidate->id)->value('paused')) {
                $job->update(['status' => 'pending', 'claimed_at' => null]);
                continue;
            }
            try {
                if (! isset($payloads[$candidate->id])) {
                    $template = $this->cloud->approvedTemplate($sender, $candidate->template_name, $candidate->language);
                    abort_if($template['category'] === 'AUTHENTICATION', 422, 'This template is no longer eligible for campaigns.');
                    $payloads[$candidate->id] = $this->workspace->templatePayload($template, json_decode($candidate->parameters, true, 512, JSON_THROW_ON_ERROR));
                }
            } catch (HttpException $error) {
                $job->update(['status' => 'pending', 'claimed_at' => null]);
                if (! in_array($error->getStatusCode(), [429, 503], true)) {
                    DB::table('whatsapp_campaigns')->where('id', $candidate->id)->update(['paused' => true]);
                }
                continue;
            }
            $contact = DB::table('whatsapp_contacts')->where('id', $candidate->contact_id)->where('number_id', $sender->id)
                ->whereNotNull('opted_in_at')->whereNull('opted_out_at')->first();
            if (! $contact) {
                $job->update(['status' => 'skipped']);
                continue;
            }
            try {
                $this->cloud->send($sender, $contact, 'template', $payloads[$candidate->id], $candidate->template_name,
                    fn (string $message) => $job->update(['message_id' => $message]));
                $job->update(['status' => 'submitted']);
            } catch (HttpException $error) {
                if ($error->getStatusCode() === 429 && $candidate->attempts < 3) {
                    $job->update([
                        'status' => 'pending', 'attempts' => $candidate->attempts + 1, 'message_id' => null, 'claimed_at' => null,
                        'retry_at' => now()->addMinutes(2 ** $candidate->attempts),
                    ]);
                } else {
                    $job->update(['status' => $error->getStatusCode() === 503 ? 'unknown' : 'failed']);
                }
            }
        }
    }
}
