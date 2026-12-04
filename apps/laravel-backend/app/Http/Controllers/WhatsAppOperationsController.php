<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppCloud;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppOperationsController
{
    public function __construct(private WhatsAppController $workspace, private WhatsAppCloud $cloud) {}

    public function index(Request $request, string $number): JsonResponse
    {
        $sender = $this->workspace->number($request, $number);
        $campaigns = DB::table('whatsapp_campaigns')->where('number_id', $sender->id)->latest()->limit(50)->get();
        $stats = DB::table('whatsapp_campaign_recipients as r')->leftJoin('whatsapp_messages as m', 'm.id', '=', 'r.message_id')
            ->whereIn('r.campaign_id', $campaigns->pluck('id'))->groupBy('r.campaign_id', 'r.status', 'm.status')
            ->get(['r.campaign_id', DB::raw('COALESCE(m.status, r.status) as status'), DB::raw('COUNT(*) as total')]);
        $messages = DB::table('whatsapp_messages as m')->join('whatsapp_contacts as c', 'c.id', '=', 'm.contact_id')
            ->where('c.number_id', $sender->id)->where('m.direction', '!=', 'internal');
        $counts = (clone $messages)->groupBy('m.status')->selectRaw('m.status, COUNT(*) as total')->pluck('total', 'status');
        $billable = $messages->where('m.billable', true)->whereIn('m.status', ['delivered', 'read'])->whereNotNull('m.pricing_category')
            ->groupBy('m.pricing_category')->selectRaw('m.pricing_category, COUNT(*) as total')->pluck('total', 'pricing_category');

        return response()->json([
            'campaigns' => $campaigns->map(fn ($campaign) => (array) $campaign + ['counts' => $stats->where('campaign_id', $campaign->id)->groupBy('status')->map->sum('total')]),
            'counts' => (object) $counts->all(),
            'billable' => (object) $billable->all(),
            'automations' => DB::table('whatsapp_automations')->where('number_id', $sender->id)->orderBy('keyword')->get(),
        ]);
    }

    public function adminChannels(): JsonResponse
    {
        $numbers = $this->cloud->numberQuery()->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->leftJoin('whatsapp_webhooks as w', 'w.id', '=', 'a.webhook_id')
            ->orderByDesc('n.updated_at')->orderBy('n.id')->paginate(25, [
                'n.id', 'n.display_number', 'n.label', 'n.enabled', 'n.last_event_at',
                'a.waba_id', 'a.name as account', 'w.verified_at', 'o.name as workspace',
            ]);
        $ids = $numbers->getCollection()->pluck('id');
        $failures = DB::table('whatsapp_messages as m')->join('whatsapp_contacts as c', 'c.id', '=', 'm.contact_id')
            ->whereIn('c.number_id', $ids)->whereIn('m.status', ['failed', 'unknown'])
            ->where('m.occurred_at', '>=', now()->subDay())->groupBy('c.number_id')->selectRaw('c.number_id, COUNT(*) as total')->pluck('total', 'c.number_id');
        $backlog = DB::table('whatsapp_campaign_recipients as r')->join('whatsapp_campaigns as c', 'c.id', '=', 'r.campaign_id')
            ->whereIn('c.number_id', $ids)->whereIn('r.status', ['pending', 'processing'])
            ->groupBy('c.number_id')->selectRaw('c.number_id, COUNT(*) as total')->pluck('total', 'c.number_id');
        $numbers->through(fn ($row) => (array) $row + ['failures' => $failures[$row->id] ?? 0, 'queued' => $backlog[$row->id] ?? 0]);

        return response()->json(['items' => $numbers->items(), 'page' => $numbers->currentPage(), 'pages' => $numbers->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    public function createCampaign(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        abort_unless($sender->enabled, 422, 'Reconnect this sender before scheduling a campaign.');
        $data = $request->validate([
            'name' => 'required|string|max:120', 'template' => 'required|string|max:512',
            'language' => 'required|string|max:24', 'scheduled_at' => 'required|date',
            'parameters' => 'sometimes|array|max:30', 'parameters.*' => 'required|string|max:1024',
            'contacts' => 'required|array|min:1|max:500', 'contacts.*' => 'required|uuid|distinct',
        ]);
        $template = $this->cloud->approvedTemplate($sender, $data['template'], $data['language']);
        $this->workspace->templatePayload($template, $data['parameters'] ?? []);
        abort_if($template['category'] === 'AUTHENTICATION', 422, 'Authentication templates are for individual verification messages.');
        $id = DB::transaction(function () use ($sender, $data, $template): string {
            $contacts = DB::table('whatsapp_contacts')->where('number_id', $sender->id)->whereIn('id', $data['contacts'])
                ->whereNotNull('opted_in_at')->whereNull('opted_out_at')->pluck('id');
            abort_unless($contacts->count() === count($data['contacts']), 422, 'Select opted-in contacts belonging to this sender.');
            $id = (string) Str::uuid();
            DB::table('whatsapp_campaigns')->insert([
                'id' => $id, 'number_id' => $sender->id, 'name' => $data['name'], 'template_name' => $data['template'],
                'language' => $data['language'], 'category' => $template['category'],
                'parameters' => json_encode(array_values($data['parameters'] ?? []), JSON_THROW_ON_ERROR),
                'scheduled_at' => Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone')),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('whatsapp_campaign_recipients')->insert($contacts->map(fn ($contact) => ['campaign_id' => $id, 'contact_id' => $contact])->all());

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function updateCampaign(Request $request, string $campaign): JsonResponse
    {
        $this->workspace->manage($request);
        $data = $request->validate(['paused' => 'required|boolean']);
        $row = DB::table('whatsapp_campaigns')->where('id', $campaign)->firstOrFail();
        $this->workspace->number($request, $row->number_id);
        DB::table('whatsapp_campaigns')->where('id', $campaign)->update($data + ['updated_at' => now()]);

        return response()->json(['updated' => true]);
    }

    public function saveAutomation(Request $request, string $number): JsonResponse
    {
        $this->workspace->manage($request);
        $sender = $this->workspace->number($request, $number);
        $data = $request->validate(['keyword' => 'required|string|max:100', 'reply' => 'required|string|max:4096', 'enabled' => 'required|boolean']);
        $keyword = Str::lower(trim($data['keyword']));
        abort_if(in_array($keyword, ['', 'stop', 'unsubscribe'], true), 422, 'This keyword is reserved for opt-outs.');
        DB::table('whatsapp_automations')->upsert([[
            'id' => (string) Str::uuid(), 'number_id' => $sender->id, 'keyword' => $keyword, 'reply' => $data['reply'],
            'enabled' => $data['enabled'], 'created_at' => now(), 'updated_at' => now(),
        ]], ['number_id', 'keyword'], ['reply', 'enabled', 'updated_at']);

        return response()->json(['updated' => true]);
    }

    public function deleteAutomation(Request $request, string $automation): JsonResponse
    {
        $this->workspace->manage($request);
        $row = DB::table('whatsapp_automations')->where('id', $automation)->firstOrFail();
        $this->workspace->number($request, $row->number_id);
        DB::table('whatsapp_automations')->where('id', $automation)->delete();

        return response()->json(['deleted' => true]);
    }
}
