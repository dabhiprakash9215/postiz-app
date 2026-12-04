<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppChatbot
{
    public function advance(array $flow, ?string $step, bool $handoff, string $input): array
    {
        $input = Str::lower(trim($input));
        if ($handoff || in_array($input, ['stop', 'unsubscribe'], true)) {
            return ['step' => $step, 'reply' => null, 'handoff' => $handoff, 'handled' => true];
        }
        if (in_array($input, ['agent', 'human', 'support agent'], true)) {
            return ['step' => null, 'reply' => $flow['handoff'], 'handoff' => true, 'handled' => true];
        }
        $steps = collect($flow['steps'])->keyBy('id');
        if (! $step || $input === $flow['trigger']) {
            if ($input !== $flow['trigger']) {
                return ['step' => null, 'reply' => null, 'handoff' => false, 'handled' => false];
            }

            return $this->enter($steps->get($flow['start']));
        }
        $option = collect($steps->get($step)['options'])->first(fn ($option) => $option['key'] === $input);
        if (! $option) {
            $menu = $this->enter($steps->get($step));
            $menu['reply'] = $flow['fallback']."\n\n".$menu['reply'];

            return $menu;
        }
        if ($option['action'] === 'handoff') {
            return ['step' => null, 'reply' => $flow['handoff'], 'handoff' => true, 'handled' => true];
        }
        if ($option['action'] === 'end') {
            return ['step' => null, 'reply' => $flow['closing'], 'handoff' => false, 'handled' => true];
        }

        return $this->enter($steps->get($option['target']));
    }

    public function receive(object $number, object $contact, string $input, Carbon $time): array
    {
        $bot = DB::table('whatsapp_chatbots')->where('number_id', $number->id)->where('enabled', true)->first();
        $session = DB::table('whatsapp_chatbot_sessions')->where('contact_id', $contact->id)->first();
        if ($session?->handoff) {
            return ['handled' => true, 'reply' => null];
        }
        if (! $bot?->published || $time->lte(now()->subHours(24))) {
            return ['handled' => false, 'reply' => null];
        }
        if ($session && Carbon::parse($session->last_input_at)->gt($time)) {
            return ['handled' => true, 'reply' => null];
        }
        $step = $session && $session->revision === $bot->revision
            && Carbon::parse($session->last_input_at)->gt($time->copy()->subHours(24)) ? $session->step_id : null;
        $result = $this->advance(json_decode($bot->published, true, 512, JSON_THROW_ON_ERROR), $step, false, $input);
        if ($result['handled']) {
            DB::table('whatsapp_chatbot_sessions')->updateOrInsert(['contact_id' => $contact->id], [
                'revision' => $bot->revision, 'step_id' => $result['step'], 'handoff' => $result['handoff'], 'last_input_at' => $time,
            ]);
        }
        if ($result['handoff']) {
            DB::table('whatsapp_messages')->insert([
                'id' => (string) Str::uuid(), 'contact_id' => $contact->id, 'direction' => 'internal', 'kind' => 'note',
                'body' => 'The WhatsApp chatbot handed this conversation to the team.', 'status' => 'internal',
                'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $result;
    }

    private function enter(array $step): array
    {
        $options = collect($step['options'])->map(fn ($option) => $option['key'].' — '.$option['label'])->implode("\n");

        $reply = $step['message'].($options !== '' ? "\n\n".$options : '')."\n\nType agent for human support.";

        return ['step' => $options !== '' ? $step['id'] : null, 'reply' => $reply, 'handoff' => false, 'handled' => true];
    }
}
