<?php

namespace App\Http\Controllers;

use App\Ai\AiAgent;
use App\Ai\AiConnections;
use App\Ai\AiTools;
use App\Ai\GeminiError;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Services\Media\Credits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CopilotController
{
    public function __construct(
        private Credits $credits,
        private AiAgent $agent,
        private AiConnections $connections,
        private AiTools $tools,
    ) {}

    public function credits(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['nullable', 'in:ai_images,ai_videos,clipping_minutes']]);
        $type = $data['type'] ?? Credits::AI_IMAGES;
        $organization = $request->attributes->get('organization')->id;
        $balance = $this->credits->balance($organization, $type);

        return response()->json(['credits' => $balance ?? 1000]);
    }

    public function threads(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $threads = AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->where('organization_id', $organization)
            ->orderByDesc('updated_at')
            ->get(['id', 'title']);

        return response()->json(['threads' => $threads->map(static fn (AiConversation $thread) => [
            'id' => $thread->id,
            'title' => $thread->title,
        ])->values()->all()]);
    }

    public function messages(Request $request, string $thread): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $conversation = AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->where('organization_id', $organization)
            ->find($thread);

        if (! $conversation) {
            return response()->json(['messages' => []]);
        }

        $messages = AiMessage::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json(['messages' => $messages->map(static fn (AiMessage $message) => $message->toPublicArray())->values()->all()]);
    }

    public function chat(Request $request): Response
    {
        return $this->runAgent($request, tools: false);
    }

    public function agent(Request $request): Response
    {
        return $this->runAgent($request, tools: true);
    }

    public function connections(Request $request): JsonResponse
    {
        $items = $this->connections->list($request->user());

        return response()->json([
            'connections' => $items->map(static fn (AiConnection $connection) => $connection->toPublicArray())->values()->all(),
        ]);
    }

    public function connectApiKey(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apiKey' => ['required', 'string', 'max:512'],
            'model' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $connection = $this->connections->connectApiKey($request->user(), $data['apiKey'], $data['model'] ?? null);

            return response()->json(['connection' => $connection->toPublicArray()]);
        } catch (GeminiError $error) {
            return response()->json($error->toArray(), $error->httpStatus());
        }
    }

    public function confirmAction(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $log = $this->tools->confirm($request->user(), $organization, $id);

        return response()->json(['action' => $log->toPublicArray()]);
    }

    public function cancelAction(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $log = $this->tools->cancel($request->user(), $organization, $id);

        return response()->json(['action' => $log->toPublicArray()]);
    }

    private function runAgent(Request $request, bool $tools): Response
    {
        $user = $request->user();
        $organization = $request->attributes->get('organization')->id;
        $text = $this->extractText($request);
        $regenerate = (bool) $request->input('regenerate', false);

        if ($text === '' && ! $regenerate && ! $request->hasFile('files')) {
            return response()->json(['message' => 'Enter a message for the AI assistant.'], 422);
        }

        $conversationId = $request->input('conversationId') ?? $request->input('threadId');
        if ($conversationId !== null && ! Str::isUuid((string) $conversationId)) {
            return response()->json(['message' => 'Invalid conversation id.'], 422);
        }

        $connectionId = $request->input('connectionId');
        if ($connectionId !== null && ! Str::isUuid((string) $connectionId)) {
            return response()->json(['message' => 'Invalid AI connection id.'], 422);
        }

        $requestId = (string) ($request->input('requestId') ?: Str::uuid());
        $options = [
            'request_id' => $requestId,
            'connection_id' => $connectionId,
            'model' => $request->input('model'),
            'regenerate' => $regenerate,
            'tools' => $tools,
        ];

        try {
            $this->connections->resolve($user, $connectionId);
        } catch (GeminiError $error) {
            return response()->json($error->toArray(), $error->httpStatus());
        }

        $files = $request->hasFile('files') ? (array) $request->file('files') : [];

        if ($request->boolean('stream', true) === false || ! str_contains((string) $request->header('Accept'), 'text/event-stream')) {
            $events = [];
            $this->agent->chat(
                $user,
                $organization,
                $conversationId,
                $text,
                $files,
                $options,
                static function (string $event, array $payload) use (&$events): void {
                    $events[] = ['event' => $event, 'data' => $payload];
                },
                static fn () => false,
            );

            $done = collect($events)->last(fn (array $item) => $item['event'] === 'done');
            $error = collect($events)->last(fn (array $item) => $item['event'] === 'error');
            $reply = collect($events)->where('event', 'delta')->map(fn (array $item) => $item['data']['text'] ?? '')->implode('');

            if ($error && $reply === '') {
                return response()->json($error['data'], 422);
            }

            return response()->json([
                'conversationId' => $done['data']['conversation_id'] ?? $conversationId,
                'message' => $reply,
                'events' => $events,
            ]);
        }

        return new StreamedResponse(function () use ($user, $organization, $conversationId, $text, $files, $options, $requestId): void {
            $this->agent->chat(
                $user,
                $organization,
                $conversationId,
                $text,
                $files,
                $options,
                static function (string $event, array $payload): void {
                    echo "event: {$event}\n";
                    echo 'data: '.json_encode($payload, JSON_THROW_ON_ERROR)."\n\n";
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                },
                static fn () => connection_aborted() === 1 || Cache::has(AiAgent::STOP_KEY.$user->id.':'.$requestId),
            );
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, private',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function extractText(Request $request): string
    {
        $direct = $request->input('message') ?? $request->input('text') ?? $request->input('prompt');
        if (is_string($direct) && trim($direct) !== '') {
            return trim($direct);
        }

        $messages = $request->input('messages');
        if (is_array($messages)) {
            for ($i = count($messages) - 1; $i >= 0; $i--) {
                $item = $messages[$i] ?? null;
                if (is_array($item) && ($item['role'] ?? null) === 'user' && is_string($item['content'] ?? null)) {
                    return trim($item['content']);
                }
            }
        }

        return '';
    }
}
