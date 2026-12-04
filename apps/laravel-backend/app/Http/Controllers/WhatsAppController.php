<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppCloud;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppController
{
    public function __construct(private WhatsAppCloud $cloud) {}

    public function index(Request $request): JsonResponse
    {
        $manager = $this->canManage($request);
        $accounts = $this->accounts($request)->orderBy('name')->get(['id', 'name', 'waba_id', 'webhook_id', DB::raw('CASE WHEN access_token IS NULL THEN 0 ELSE 1 END as connected')]);
        $numbers = $this->numbers($request)->orderBy('n.display_number')->get(['n.*']);
        $hooks = DB::table('whatsapp_webhooks')->whereIn('id', $accounts->pluck('webhook_id')->filter())->get()->keyBy('id');
        $memberIds = $manager ? DB::table('whatsapp_number_members')->whereIn('number_id', $numbers->pluck('id'))->get()->groupBy('number_id') : collect();

        return response()->json(['can_manage' => $manager, 'accounts' => $accounts->map(function ($account) use ($manager, $numbers, $hooks, $memberIds) {
            $hook = $hooks->get($account->webhook_id);
            return [
                'id' => $account->id, 'name' => $account->name, 'waba_id' => $account->waba_id,
                'verified_at' => $hook?->verified_at, 'connected' => (bool) $account->connected,
                'webhook_url' => $manager && $hook ? rtrim(config('app.url'), '/').route('whatsapp.webhook', ['account' => $hook->id], false) : null,
                'verify_token' => $manager && $hook ? Crypt::decryptString($hook->verify_token) : null,
                'numbers' => $numbers->where('account_id', $account->id)->values()->map(fn ($number) => (array) $number + [
                    'members' => $memberIds->get($number->id)?->pluck('membership_id') ?? [],
                ]),
            ];
        })->filter(fn ($account) => $manager || $account['numbers']->isNotEmpty())->values(),
            'members' => $manager ? $this->members($request)->where('ou.role', 'USER')->orderBy('u.email')->get(['ou.id', 'u.email']) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function discover(Request $request): JsonResponse
    {
        $this->manage($request);
        $data = $request->validate(['waba_id' => 'required|digits_between:1,32', 'access_token' => 'required|string|max:4096']);

        return response()->json(['numbers' => $this->cloud->numbers($data['access_token'], $data['waba_id'])]);
    }

    public function connect(Request $request): JsonResponse
    {
        $this->manage($request);
        $data = $request->validate([
            'waba_id' => 'required|digits_between:1,32', 'access_token' => 'required|string|max:4096',
            'app_secret' => 'nullable|string|max:256', 'name' => 'required|string|max:120',
            'numbers' => 'required|array|min:1|max:100', 'numbers.*' => 'required|digits_between:1,32|distinct',
        ]);
        $available = collect($this->cloud->numbers($data['access_token'], $data['waba_id']))->keyBy('id');
        $existing = $this->accounts($request)->where('waba_id', $data['waba_id'])->first();
        $activeIds = $existing ? DB::table('whatsapp_numbers')->where('account_id', $existing->id)->where('enabled', true)->pluck('phone_number_id')->all() : [];
        foreach (array_merge($data['numbers'], $activeIds) as $number) {
            abort_unless($available->has($number), 422, 'The token must cover every selected and active number on this account.');
        }
        abort_unless(! empty($data['app_secret']) || $existing?->webhook_id, 422, 'Enter the Meta App Secret for signed webhooks.');

        try {
            DB::transaction(function () use ($request, $data, $available): void {
                DB::table('organizations')->where('id', $this->organization($request))->lockForUpdate()->first();
                $account = $this->accounts($request)->where('waba_id', $data['waba_id'])->first();
                $id = $account->id ?? (string) Str::uuid();
                $currentNumbers = DB::table('whatsapp_numbers')->where('account_id', $id)->where('enabled', true)->pluck('phone_number_id');
                abort_unless($currentNumbers->every(fn ($number) => $available->has($number)), 422, 'The token must cover all active numbers.');
                $fields = ['name' => $data['name'], 'access_token' => Crypt::encryptString($data['access_token']), 'updated_at' => now()];
                if (! empty($data['app_secret'])) {
                    $fields['webhook_id'] = $this->webhook($request, $data['app_secret']);
                }
                abort_unless(isset($fields['webhook_id']) || $account?->webhook_id, 422, 'Enter the Meta App Secret for signed webhooks.');
                if ($account) {
                    $this->accounts($request)->where('id', $id)->update($fields);
                } else {
                    DB::table('whatsapp_accounts')->insert($fields + [
                        'id' => $id, 'organization_id' => $this->organization($request), 'waba_id' => $data['waba_id'],
                        'created_at' => now(),
                    ]);
                }
                foreach ($data['numbers'] as $numberId) {
                    $this->saveNumber($id, $available[$numberId]);
                }
                $this->removeUnusedWebhook($account?->webhook_id);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A selected number is already registered to another connection.');
        }

        return $this->index($request);
    }

    public function available(Request $request, string $account): JsonResponse
    {
        $this->manage($request);
        $row = $this->accounts($request)->where('id', $account)->firstOrFail();

        return response()->json(['numbers' => $this->cloud->numbers($this->cloud->token($row), $row->waba_id)]);
    }

    public function addNumber(Request $request, string $account): JsonResponse
    {
        $this->manage($request);
        $data = $request->validate(['phone_number_id' => 'required|digits_between:1,32']);
        $row = $this->accounts($request)->where('id', $account)->firstOrFail();
        $available = collect($this->cloud->numbers($this->cloud->token($row), $row->waba_id))->keyBy('id');
        abort_unless($available->has($data['phone_number_id']), 422, 'The number does not belong to this account.');
        try {
            DB::transaction(function () use ($request, $row, $available, $data): void {
                DB::table('organizations')->where('id', $this->organization($request))->lockForUpdate()->first();
                $current = $this->accounts($request)->where('id', $row->id)->firstOrFail();
                abort_unless($current->access_token === $row->access_token, 409, 'The account changed. Refresh and try again.');
                $this->saveNumber($row->id, $available[$data['phone_number_id']]);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This number is already registered to another connection.');
        }

        return $this->index($request);
    }

    public function updateNumber(Request $request, string $number): JsonResponse
    {
        $this->manage($request);
        $data = $request->validate(['label' => 'nullable|string|max:120', 'enabled' => 'sometimes|declined', 'members' => 'sometimes|array|max:250', 'members.*' => 'required|uuid|distinct']);
        $row = $this->number($request, $number);
        $changes = array_intersect_key($data, ['label' => null]);
        if (array_key_exists('enabled', $data)) {
            $changes['enabled'] = false;
        }
        DB::transaction(function () use ($request, $data, $changes, $row): void {
            DB::table('whatsapp_numbers')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
            if (array_key_exists('enabled', $changes)) {
                DB::table('whatsapp_campaigns')->where('number_id', $row->id)->update(['paused' => true, 'updated_at' => now()]);
                DB::table('whatsapp_automations')->where('number_id', $row->id)->update(['enabled' => false, 'updated_at' => now()]);
                DB::table('whatsapp_chatbots')->where('number_id', $row->id)->update(['enabled' => false, 'updated_at' => now()]);
            }
            if (array_key_exists('members', $data)) {
                $members = $this->members($request)->where('ou.role', 'USER')->whereIn('ou.id', $data['members'])->pluck('ou.id');
                abort_unless($members->count() === count($data['members']), 422, 'Choose active members of this workspace.');
                DB::table('whatsapp_number_members')->where('number_id', $row->id)->delete();
                DB::table('whatsapp_number_members')->insert($members->map(fn ($id) => ['membership_id' => $id, 'number_id' => $row->id])->all());
            }
        });

        return $this->index($request);
    }

    public function disconnect(Request $request, string $account): JsonResponse
    {
        $this->manage($request);
        DB::transaction(function () use ($request, $account): void {
            DB::table('organizations')->where('id', $this->organization($request))->lockForUpdate()->first();
            $row = $this->accounts($request)->where('id', $account)->firstOrFail();
            $numberIds = DB::table('whatsapp_numbers')->select('id')->where('account_id', $row->id);
            DB::table('whatsapp_campaigns')->whereIn('number_id', $numberIds)->update(['paused' => true, 'updated_at' => now()]);
            DB::table('whatsapp_automations')->whereIn('number_id', $numberIds)->update(['enabled' => false, 'updated_at' => now()]);
            DB::table('whatsapp_chatbots')->whereIn('number_id', $numberIds)->update(['enabled' => false, 'updated_at' => now()]);
            DB::table('whatsapp_numbers')->where('account_id', $row->id)->update(['enabled' => false, 'updated_at' => now()]);
            $this->accounts($request)->where('id', $row->id)->update([
                'access_token' => null, 'webhook_id' => null, 'updated_at' => now(),
            ]);
            $this->removeUnusedWebhook($row->webhook_id);
        });

        return $this->index($request);
    }

    public function templates(Request $request, string $number): JsonResponse
    {
        return response()->json(['templates' => $this->cloud->templates($this->number($request, $number))]);
    }

    public function createTemplate(Request $request, string $number): JsonResponse
    {
        $this->manage($request);
        $sender = $this->number($request, $number);
        $data = $request->validate([
            'name' => 'required|string|max:512|regex:/^[a-z0-9_]+$/',
            'language' => 'required|string|max:24|regex:/^[a-zA-Z_]+$/',
            'category' => 'required|in:UTILITY,MARKETING', 'body' => 'required|string|max:1024',
        ]);
        abort_if(str_contains($data['body'], '{{'), 422, 'Create templates with variables in Meta WhatsApp Manager, then refresh here.');
        $result = $this->cloud->request($this->cloud->token($sender), 'post', "$sender->waba_id/message_templates", [
            'name' => $data['name'], 'language' => $data['language'], 'category' => $data['category'],
            'components' => [['type' => 'BODY', 'text' => $data['body']]],
        ]);

        return response()->json(['id' => $result['id'] ?? null, 'status' => $result['status'] ?? null], 201);
    }

    public function contacts(Request $request): JsonResponse
    {
        $data = $request->validate(['number_id' => 'nullable|uuid', 'page' => 'sometimes|integer|min:1', 'inbox' => 'sometimes|boolean', 'consented' => 'sometimes|boolean']);
        $query = $this->contactQuery($request);
        if (! empty($data['number_id'])) {
            $query->where('c.number_id', $data['number_id']);
        }
        if ($request->boolean('inbox')) {
            $query->whereExists(fn ($messages) => $messages->selectRaw('1')->from('whatsapp_messages as m')->whereColumn('m.contact_id', 'c.id'));
        }
        if ($request->boolean('consented')) {
            $query->whereNotNull('c.opted_in_at')->whereNull('c.opted_out_at');
        }

        return response()->json($query->leftJoin('organization_user as assigned', 'assigned.id', '=', 'c.assignee_id')
            ->leftJoin('users as assigned_user', 'assigned_user.id', '=', 'assigned.user_id')
            ->leftJoin('whatsapp_chatbot_sessions as bot_session', 'bot_session.contact_id', '=', 'c.id')
            ->orderByDesc('c.updated_at')->orderBy('c.id')->paginate(50, [
                'c.*', 'n.display_number', 'n.label', 'a.name as account_name', 'assigned_user.email as assignee', 'bot_session.handoff as chatbot_handoff',
            ]));
    }

    public function saveContact(Request $request): JsonResponse
    {
        $this->manage($request);
        $data = $request->validate([
            'number_id' => 'required|uuid', 'recipient' => 'required|regex:/^\+?[1-9][0-9]{6,14}$/',
            'name' => 'nullable|string|max:120', 'consent' => 'required|in:unchanged,opt_in,opt_out',
            'consent_source' => 'required_if:consent,opt_in|nullable|string|max:200',
        ]);
        $number = $this->number($request, $data['number_id']);
        $contact = $this->ensureContact($number->id, ltrim($data['recipient'], '+'));
        $fields = match ($data['consent']) {
            'opt_in' => ['opted_in_at' => now(), 'opted_out_at' => null, 'consent_source' => $data['consent_source']],
            'opt_out' => ['opted_out_at' => now()],
            default => [],
        };
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update($fields + ['name' => $data['name'] ?? $contact->name, 'updated_at' => now()]);

        return response()->json(['id' => $contact->id]);
    }

    public function messages(Request $request, string $contact): JsonResponse
    {
        $thread = $this->contactQuery($request)->where('c.id', $contact)->first(['c.*']);
        abort_unless($thread, 404);

        $messages = DB::table('whatsapp_messages')->where('contact_id', $contact)->orderByDesc('occurred_at')->orderByDesc('id')->paginate(50);
        $assignees = $this->canManage($request) ? $this->assignees($request, $thread->number_id)->orderBy('u.email')->get(['ou.id', 'u.email']) : [];

        $handoff = DB::table('whatsapp_chatbot_sessions')->where('contact_id', $contact)->value('handoff');

        return response()->json($messages->toArray() + ['assignees' => $assignees, 'can_assign' => $this->canManage($request), 'chatbot_handoff' => (bool) $handoff]);
    }

    public function updateContact(Request $request, string $contact): JsonResponse
    {
        $data = $request->validate(['resolved' => 'sometimes|boolean', 'assignee_id' => 'sometimes|nullable|uuid', 'mark_read' => 'sometimes|accepted']);
        $thread = $this->contactQuery($request)->where('c.id', $contact)->first(['c.*']);
        abort_unless($thread, 404);
        if (array_key_exists('assignee_id', $data)) {
            $this->manage($request);
            abort_unless($data['assignee_id'] === null || $this->assignees($request, $thread->number_id)->where('ou.id', $data['assignee_id'])->exists(), 422, 'Choose a member with access to this number.');
        }
        $changes = array_diff_key($data, ['mark_read' => null]);
        if (isset($data['mark_read'])) {
            $changes['unread'] = 0;
        }
        if ($changes !== []) {
            DB::table('whatsapp_contacts')->where('id', $contact)->update($changes);
        }

        return response()->json(['updated' => true]);
    }

    public function note(Request $request, string $contact): JsonResponse
    {
        $data = $request->validate(['text' => 'required|string|max:4096']);
        abort_unless($this->contactQuery($request)->where('c.id', $contact)->exists(), 404);
        $id = (string) Str::uuid();
        DB::table('whatsapp_messages')->insert([
            'id' => $id, 'contact_id' => $contact, 'direction' => 'internal', 'kind' => 'note',
            'body' => $data['text'], 'status' => 'internal', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['id' => $id], 201);
    }

    public function chatbotHandoff(Request $request, string $contact): JsonResponse
    {
        $data = $request->validate(['handoff' => 'required|boolean']);
        abort_unless($this->contactQuery($request)->where('c.id', $contact)->exists(), 404);
        DB::transaction(function () use ($contact, $data): void {
            DB::table('whatsapp_contacts')->where('id', $contact)->lockForUpdate()->firstOrFail();
            $sessions = DB::table('whatsapp_chatbot_sessions');
            if ($data['handoff']) {
                $sessions->updateOrInsert(['contact_id' => $contact], ['revision' => 0, 'step_id' => null, 'handoff' => true, 'last_input_at' => now()]);
            } else {
                $sessions->where('contact_id', $contact)->delete();
            }
        });

        return response()->json(['handoff' => (bool) $data['handoff']]);
    }

    public function send(Request $request, string $contact): JsonResponse
    {
        $data = $request->validate([
            'text' => 'required_without:template|string|max:4096|prohibits:template', 'template' => 'required_without:text|string|max:512',
            'language' => 'required_with:template|string|max:24', 'parameters' => 'sometimes|array|max:30',
            'parameters.*' => 'required|string|max:1024',
        ]);
        $thread = $this->contactQuery($request)->where('c.id', $contact)->first(['c.*']);
        abort_unless($thread, 404);
        $number = $this->number($request, $thread->number_id);
        if (isset($data['text'])) {
            abort_unless($thread->last_inbound_at && Carbon::parse($thread->last_inbound_at)->gt(now()->subHours(24)), 422, 'The reply window is closed. Use an approved template.');
            $id = $this->cloud->send($number, $thread, 'text', ['body' => $data['text']], $data['text']);
        } else {
            abort_unless($thread->opted_in_at && ! $thread->opted_out_at, 422, 'Record recipient consent before sending a template.');
            $template = $this->cloud->approvedTemplate($number, $data['template'], $data['language']);
            $content = $this->templatePayload($template, $data['parameters'] ?? []);
            $id = $this->cloud->send($number, $thread, 'template', $content, $data['template']);
        }

        return response()->json(['id' => $id], 201);
    }

    public function sendDirect(Request $request): JsonResponse
    {
        $rawRecipient = preg_replace('/[\s\-()]+/', '', (string) $request->input('recipient', ''));
        $request->merge(['recipient' => $rawRecipient]);

        $data = $request->validate([
            'number_id' => 'required|uuid',
            'recipient' => ['required', 'string', 'regex:/^\+?[1-9][0-9]{6,14}$/'],
            'name' => 'nullable|string|max:120',
            'text' => 'required_without:template|string|max:4096|prohibits:template',
            'template' => 'required_without:text|string|max:512',
            'language' => 'required_with:template|string|max:24',
            'parameters' => 'sometimes|array|max:30',
            'parameters.*' => 'required|string|max:1024',
            'opt_in' => 'sometimes|boolean',
            'consent_source' => 'nullable|string|max:200',
        ]);

        $number = $this->number($request, $data['number_id']);
        abort_unless($number->enabled, 422, 'This sender is disconnected.');

        $contact = $this->ensureContact(
            $number->id,
            ltrim($data['recipient'], '+'),
            ! empty($data['name']) ? trim($data['name']) : null
        );
        if (! empty($data['name']) && trim($data['name']) !== $contact->name) {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update([
                'name' => trim($data['name']),
                'updated_at' => now(),
            ]);
        }

        abort_if((bool) $contact->opted_out_at, 422, 'This recipient has opted out of WhatsApp messages.');

        if (isset($data['template'])) {
            if ($request->boolean('opt_in') && ! $contact->opted_in_at) {
                DB::table('whatsapp_contacts')->where('id', $contact->id)->update([
                    'opted_in_at' => now(),
                    'consent_source' => ! empty($data['consent_source']) ? $data['consent_source'] : 'Direct compose send',
                    'updated_at' => now(),
                ]);
                $contact = DB::table('whatsapp_contacts')->where('id', $contact->id)->firstOrFail();
            }
            abort_unless($contact->opted_in_at && ! $contact->opted_out_at, 422, 'Confirm recipient consent before sending a template.');
            $template = $this->cloud->approvedTemplate($number, $data['template'], $data['language']);
            $content = $this->templatePayload($template, $data['parameters'] ?? []);
            $id = $this->cloud->send($number, $contact, 'template', $content, $this->renderTemplateBody($template, $data['parameters'] ?? []));
        } else {
            $id = $this->cloud->send($number, $contact, 'text', ['body' => $data['text']], $data['text'], null, false);
        }

        $hydrated = $this->contactQuery($request)
            ->leftJoin('organization_user as assigned', 'assigned.id', '=', 'c.assignee_id')
            ->leftJoin('users as assigned_user', 'assigned_user.id', '=', 'assigned.user_id')
            ->leftJoin('whatsapp_chatbot_sessions as bot_session', 'bot_session.contact_id', '=', 'c.id')
            ->where('c.id', $contact->id)
            ->first([
                'c.*', 'n.display_number', 'n.label', 'a.name as account_name',
                'assigned_user.email as assignee', 'bot_session.handoff as chatbot_handoff',
            ]);

        return response()->json(['id' => $id, 'contact' => $hydrated], 201);
    }

    public function sendMedia(Request $request, string $contact): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|max:16384|mimetypes:image/jpeg,image/png,application/pdf,video/mp4',
            'caption' => 'nullable|string|max:1024',
        ]);
        $thread = $this->contactQuery($request)->where('c.id', $contact)->first(['c.*']);
        abort_unless($thread, 404);
        $number = $this->number($request, $thread->number_id);
        abort_unless($number->enabled, 422, 'This sender is disconnected.');
        abort_unless($thread->last_inbound_at && Carbon::parse($thread->last_inbound_at)->gt(now()->subHours(24)), 422, 'The reply window is closed.');
        $file = $data['file'];
        $kind = match ($file->getMimeType()) {
            'image/jpeg', 'image/png' => 'image', 'video/mp4' => 'video', default => 'document',
        };
        abort_if($kind === 'image' && $file->getSize() > 5 * 1024 * 1024, 422, 'WhatsApp images must be 5 MB or smaller.');
        $mediaId = $this->cloud->upload($number, $file);
        $content = ['id' => $mediaId];
        if (! empty($data['caption'])) {
            $content['caption'] = $data['caption'];
        }
        if ($kind === 'document') {
            $content['filename'] = $file->getClientOriginalName();
        }
        $id = $this->cloud->send($number, $thread, $kind, $content, $data['caption'] ?? $file->getClientOriginalName());

        return response()->json(['id' => $id], 201);
    }

    public function downloadMedia(Request $request, string $contact, string $message)
    {
        $thread = $this->contactQuery($request)->where('c.id', $contact)->first(['c.*']);
        abort_unless($thread, 404);
        $row = DB::table('whatsapp_messages')->where('contact_id', $thread->id)->where('id', $message)->firstOrFail();
        abort_unless($row->media_id && ctype_digit($row->media_id), 404);

        return $this->cloud->download($this->number($request, $thread->number_id), $row->media_id);
    }

    public function templatePayload(array $template, array $values): array
    {
        $content = ['name' => $template['name'], 'language' => ['code' => $template['language']]];
        $components = collect($template['components'] ?? []);
        $body = $components->firstWhere('type', 'BODY')['text'] ?? '';
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $body, $matches);
        $parameters = array_values(array_unique($matches[1]));
        $unsupported = $components->contains(fn ($component) =>
            ($component['type'] === 'HEADER' && (($component['format'] ?? 'TEXT') !== 'TEXT' || str_contains($component['text'] ?? '', '{{')))
            || ($component['type'] === 'BUTTONS' && collect($component['buttons'] ?? [])->contains(fn ($button) =>
                ! in_array($button['type'] ?? '', ['QUICK_REPLY', 'PHONE_NUMBER', 'URL'], true) || str_contains($button['url'] ?? '', '{{'))));
        abort_if($unsupported || count($parameters) !== count($values), 422, 'Use a template with supported components and provide all body variables.');
        if ($parameters !== []) {
            if (($template['parameter_format'] ?? 'POSITIONAL') === 'POSITIONAL') {
                sort($parameters, SORT_NUMERIC);
            }
            $content['components'] = [['type' => 'body', 'parameters' => array_map(
                fn ($parameter, $value) => ['type' => 'text', 'text' => $value] + (ctype_digit((string) $parameter) ? [] : ['parameter_name' => $parameter]),
                $parameters, array_values($values),
            )]];
        }

        return $content;
    }

    private function renderTemplateBody(array $template, array $values): string
    {
        $body = collect($template['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? '';
        if ($body === '') {
            return '[Template] '.$template['name'];
        }
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $body, $matches);
        $parameters = array_values(array_unique($matches[1]));
        if (($template['parameter_format'] ?? 'POSITIONAL') === 'POSITIONAL') {
            sort($parameters, SORT_NUMERIC);
        }
        $rendered = $body;
        foreach (array_values($parameters) as $index => $key) {
            if (array_key_exists($index, array_values($values))) {
                $rendered = preg_replace('/\{\{\s*'.preg_quote((string) $key, '/').'\s*\}\}/', (string) array_values($values)[$index], $rendered) ?? $rendered;
            }
        }

        return $rendered;
    }

    public function ensureContact(string $number, string $recipient, ?string $name = null): object
    {
        DB::table('whatsapp_contacts')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'number_id' => $number, 'recipient' => $recipient,
            'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('whatsapp_contacts')->where('number_id', $number)->where('recipient', $recipient)->firstOrFail();
    }

    public function number(Request $request, string $id): object
    {
        return $this->numbers($request)->where('n.id', $id)->firstOrFail($this->cloud->senderFields());
    }

    public function numbers(Request $request): Builder
    {
        $query = $this->cloud->numberQuery()->where('a.organization_id', $this->organization($request));
        if (! $this->canManage($request)) {
            $query->whereExists(fn ($access) => $access->selectRaw('1')->from('whatsapp_number_members as access')
                ->whereColumn('access.number_id', 'n.id')->where('access.membership_id', $request->attributes->get('membership')->id));
        }

        return $query;
    }

    public function manage(Request $request): void
    {
        abort_unless($this->canManage($request), 403, 'Only workspace owners and admins can manage WhatsApp.');
    }

    private function canManage(Request $request): bool
    {
        return in_array($request->attributes->get('membership')?->role, ['SUPERADMIN', 'ADMIN'], true);
    }

    private function members(Request $request): Builder
    {
        return DB::table('organization_user as ou')->join('users as u', 'u.id', '=', 'ou.user_id')
            ->where('ou.organization_id', $this->organization($request))->where('ou.disabled', false);
    }

    private function assignees(Request $request, string $number): Builder
    {
        return $this->members($request)->where(fn ($members) => $members->whereIn('ou.role', ['ADMIN', 'SUPERADMIN'])
            ->orWhereExists(fn ($access) => $access->selectRaw('1')->from('whatsapp_number_members as assigned_access')
                ->whereColumn('assigned_access.membership_id', 'ou.id')->where('assigned_access.number_id', $number)));
    }

    private function webhook(Request $request, string $secret): string
    {
        $key = ['organization_id' => $this->organization($request), 'fingerprint' => hash_hmac('sha256', $secret, config('app.key'))];
        $existing = DB::table('whatsapp_webhooks')->where($key)->value('id');
        if ($existing) {
            return $existing;
        }
        $id = (string) Str::uuid();
        DB::table('whatsapp_webhooks')->insert($key + [
            'id' => $id, 'app_secret' => Crypt::encryptString($secret), 'verify_token' => Crypt::encryptString(Str::random(48)),
        ]);

        return $id;
    }

    private function removeUnusedWebhook(?string $id): void
    {
        if ($id && ! DB::table('whatsapp_accounts')->where('webhook_id', $id)->exists()) {
            DB::table('whatsapp_webhooks')->where('id', $id)->delete();
        }
    }

    private function accounts(Request $request): Builder
    {
        return DB::table('whatsapp_accounts')->where('organization_id', $this->organization($request));
    }

    private function contactQuery(Request $request): Builder
    {
        return $this->numbers($request)->join('whatsapp_contacts as c', 'c.number_id', '=', 'n.id');
    }

    private function organization(Request $request): string
    {
        return $request->attributes->get('organization')->id;
    }

    private function saveNumber(string $account, array $number): void
    {
        $existing = DB::table('whatsapp_numbers')->where('phone_number_id', $number['id'])->first();
        abort_if($existing && $existing->account_id !== $account, 409, 'This number is already registered to another connection.');
        $fields = [
            'display_number' => $number['display_phone_number'] ?? $number['id'], 'enabled' => true, 'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('whatsapp_numbers')->where('id', $existing->id)->update($fields);
        } else {
            DB::table('whatsapp_numbers')->insert($fields + [
                'phone_number_id' => $number['id'], 'id' => (string) Str::uuid(), 'account_id' => $account, 'created_at' => now(),
            ]);
        }
    }
}
