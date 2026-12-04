<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppChatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WhatsAppChatbotController
{
    public function __construct(private WhatsAppController $workspace, private WhatsAppChatbot $chatbot) {}

    public function show(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        $bot = DB::table('whatsapp_chatbots')->where('number_id', $sender->id)->first();

        return response()->json([
            'draft' => $bot ? json_decode($bot->draft, true, 512, JSON_THROW_ON_ERROR) : null,
            'enabled' => (bool) $bot?->enabled, 'revision' => $bot?->revision ?? 0,
            'unpublished_changes' => $bot && $bot->draft !== $bot->published,
        ]);
    }

    public function save(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        $draft = $this->flow($request);
        DB::table('whatsapp_chatbots')->upsert([[
            'number_id' => $sender->id, 'draft' => json_encode($draft, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]], ['number_id'], ['draft', 'updated_at']);

        return $this->show($request, $number);
    }

    public function publish(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        DB::transaction(function () use ($sender): void {
            $current = DB::table('whatsapp_numbers')->where('id', $sender->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->enabled && $sender->access_token, 422, 'Connect this WhatsApp number before publishing.');
            $bot = DB::table('whatsapp_chatbots')->where('number_id', $sender->id)->lockForUpdate()->first();
            abort_unless($bot, 422, 'Save a bot draft before publishing.');
            DB::table('whatsapp_chatbots')->where('number_id', $sender->id)->update([
                'published' => $bot->draft, 'enabled' => true, 'updated_at' => now(),
                'revision' => $bot->draft === $bot->published ? $bot->revision : $bot->revision + 1,
            ]);
        });

        return $this->show($request, $number);
    }

    public function pause(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        DB::table('whatsapp_chatbots')->where('number_id', $sender->id)->update(['enabled' => false, 'updated_at' => now()]);

        return $this->show($request, $number);
    }

    public function preview(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $this->workspace->number($request, $number);
        $flow = $this->flow($request);
        $inputs = $request->validate(['inputs' => 'required|array|max:30', 'inputs.*' => 'required|string|max:4096'])['inputs'];
        $step = null;
        $handoff = false;
        $turns = [];
        foreach ($inputs as $input) {
            $result = $this->chatbot->advance($flow, $step, $handoff, $input);
            $step = $result['step'];
            $handoff = $result['handoff'];
            $turns[] = ['input' => $input, 'reply' => $result['reply'], 'handoff' => $handoff];
        }

        return response()->json(['turns' => $turns]);
    }

    private function flow(Request $request): array
    {
        $data = $request->validate([
            'flow' => 'required|array:name,trigger,start,fallback,handoff,closing,steps',
            'flow.name' => 'required|string|max:120', 'flow.trigger' => 'required|string|max:60',
            'flow.start' => 'required|uuid', 'flow.fallback' => 'required|string|max:400',
            'flow.handoff' => 'required|string|max:1000', 'flow.closing' => 'required|string|max:1000',
            'flow.steps' => 'required|array|min:1|max:20',
            'flow.steps.*' => 'required|array:id,name,message,options', 'flow.steps.*.id' => 'required|uuid|distinct',
            'flow.steps.*.name' => 'required|string|max:80', 'flow.steps.*.message' => 'required|string|max:2500',
            'flow.steps.*.options' => 'present|array|max:8',
            'flow.steps.*.options.*' => 'required|array:key,label,action,target',
            'flow.steps.*.options.*.key' => 'required|string|regex:/^[a-zA-Z0-9_-]{1,20}$/',
            'flow.steps.*.options.*.label' => 'required|string|max:100',
            'flow.steps.*.options.*.action' => 'required|in:goto,handoff,end',
            'flow.steps.*.options.*.target' => 'nullable|uuid',
        ])['flow'];
        $data['trigger'] = Str::lower(trim($data['trigger']));
        $reserved = ['agent', 'human', 'support agent', 'stop', 'unsubscribe'];
        $this->check(! in_array($data['trigger'], $reserved, true), 'Choose a trigger other than the reserved support and opt-out keywords.');
        $ids = array_column($data['steps'], 'id');
        $this->check(in_array($data['start'], $ids, true), 'Choose an existing first step.');
        foreach ($data['steps'] as &$step) {
            $keys = [...$reserved, $data['trigger']];
            $step['options'] = array_values($step['options']);
            foreach ($step['options'] as &$option) {
                $option['key'] = Str::lower($option['key']);
                $this->check(! in_array($option['key'], $keys, true), 'Use unique option keys within each step. Support, opt-out and start keywords are reserved.');
                $keys[] = $option['key'];
                if ($option['action'] === 'goto') {
                    $this->check(in_array($option['target'] ?? null, $ids, true), 'Choose a destination for each option that opens another step.');
                } else {
                    $option['target'] = null;
                }
            }
            unset($option);
        }
        unset($step);
        $data['steps'] = array_values($data['steps']);

        return $data;
    }

    private function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['flow' => [$message]]);
        }
    }
}
