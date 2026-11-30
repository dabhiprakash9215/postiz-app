<?php

namespace App\Services\Media;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The AI providers behind clipping and video generation (OpenaiService
 * pickClips/generateSlidesFromText, DeepgramService, FalService, ElevenLabs).
 * Keys only come from config and errors never echo a request.
 */
class MediaAi
{
    /**
     * The model answers with line numbers and not times, so a clip can only
     * start and end where the transcript really has a boundary.
     *
     * @param  list<array{start: float, end: float, text: string}>  $segments
     * @return list<array{from: mixed, to: mixed, title: string, content: string}>
     */
    public function pickClips(string $title, string $language, array $segments, int $maxClips): array
    {
        $lines = collect($segments)->map(fn (array $p, int $index) => $index.' ['.number_format((float) $p['start'], 1, '.', '').' - '.number_format((float) $p['end'], 1, '.', '').'] '.$p['text'])->implode("\n");
        $parsed = $this->structured([
            ['role' => 'system', 'content' => "You are an assistant that takes the transcript of a video and picks the parts that will work best as short vertical clips for social media.\nEvery line of the transcript is \"number [start seconds - end seconds] text\".\nPick up to {$maxClips} clips, best first. A clip is a range of consecutive lines that starts with a hook, makes one complete point and is understandable without the rest of the video.\nThe length of a clip is the end of its last line minus the start of its first line: it must be between 20 and 90 seconds, never longer, so check the numbers before answering.\nClips must not overlap. Write the title and the post in this language, whatever the language of these instructions: {$language}."],
            ['role' => 'user', 'content' => "title: {$title}\n\n{$lines}"],
        ], 'clipsPrompt', [
            'clips' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['from', 'to', 'title', 'content'], 'properties' => [
                'from' => ['type' => 'number', 'description' => 'Number of the first line of the clip'],
                'to' => ['type' => 'number', 'description' => 'Number of the last line of the clip'],
                'title' => ['type' => 'string', 'description' => 'Short title of the clip'],
                'content' => ['type' => 'string', 'description' => 'Social media post to publish the clip with, no hashtags'],
            ]]],
        ], 480);

        return array_values(array_filter($parsed['clips'] ?? [], 'is_array'));
    }

    /** @return list<array{imagePrompt: string, voiceText: string}> */
    public function slides(string $text): array
    {
        $parsed = $this->structured([
            ['role' => 'system', 'content' => 'You are an assistant that takes a text and break it into slides, each slide should have an image prompt and voice text to be later used to generate a video and voice, image prompt should capture the essence of the slide and also have a back dark gradient on top, image prompt should not contain text in the picture, generate between 3-5 slides maximum'],
            ['role' => 'user', 'content' => $text],
        ], 'slides', [
            'slides' => ['type' => 'array', 'description' => 'an array of slides', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['imagePrompt', 'voiceText'], 'properties' => [
                'imagePrompt' => ['type' => 'string'], 'voiceText' => ['type' => 'string'],
            ]]],
        ], 120);

        return array_slice(array_values(array_filter($parsed['slides'] ?? [], fn ($slide) => is_array($slide) && is_string($slide['imagePrompt'] ?? null) && is_string($slide['voiceText'] ?? null))), 0, 5);
    }

    /**
     * Deepgram fetches the file itself, so media bytes never pass through here.
     * The answer comes back on the same request: an hour of audio takes about a
     * minute.
     */
    public function transcribeUrl(string $url): array
    {
        throw_unless(filled(config('postiz.deepgram_api_key')), RuntimeException::class, 'Transcription is not configured.');
        $response = Http::withHeaders(['Authorization' => 'Token '.config('postiz.deepgram_api_key')])->acceptJson()->asJson()
            ->connectTimeout(10)->timeout(540)->withoutRedirecting()
            ->post('https://api.deepgram.com/v1/listen?model=nova-3&smart_format=true&utterances=true&detect_language=true&mip_opt_out=true', ['url' => $url]);
        $this->ensure($response, 'Deepgram');
        $channel = $response->json('results.channels.0') ?? [];

        return [
            'version' => 1,
            'language' => $channel['detected_language'] ?? 'en',
            'origin' => 'transcribed',
            'word_level' => true,
            'segments' => array_map(fn (array $p) => ['start' => $p['start'], 'end' => $p['end'], 'text' => $p['transcript']], $response->json('results.utterances') ?? []),
            'words' => array_map(fn (array $p) => ['text' => $p['punctuated_word'] ?? $p['word'], 'start' => $p['start'], 'end' => $p['end']], $channel['alternatives'][0]['words'] ?? []),
        ];
    }

    /** Returns the URL of the generated image (or video) on fal's CDN. */
    public function falImage(string $model, string $prompt, bool $vertical): string
    {
        throw_unless(filled(config('postiz.fal_key')), RuntimeException::class, 'Image generation is not configured.');
        $response = Http::withHeaders(['Authorization' => 'Key '.config('postiz.fal_key')])->acceptJson()->asJson()
            ->connectTimeout(10)->timeout(240)->withoutRedirecting()
            ->post('https://fal.run/fal-ai/'.$model, [
                'prompt' => $prompt, 'aspect_ratio' => $vertical ? '9:16' : '16:9', 'resolution' => '720p',
                'num_images' => 1, 'output_format' => 'jpeg', 'expand_prompt' => true,
            ]);
        $this->ensure($response, 'fal');
        $url = $response->json('video.url') ?? $response->json('images.0.url');
        throw_unless(is_string($url) && $url !== '', RuntimeException::class, 'fal returned no image');

        return $url;
    }

    /** ElevenLabs text to speech, mp3 at 44.1 kHz and a constant 128 kbps. */
    public function speech(string $voice, string $text): string
    {
        throw_unless(filled(config('postiz.elevenlabs_api_key')), RuntimeException::class, 'Voice generation is not configured.');
        $response = Http::withHeaders(['xi-api-key' => config('postiz.elevenlabs_api_key')])->asJson()
            ->connectTimeout(10)->timeout(60)->withoutRedirecting()
            ->post('https://api.elevenlabs.io/v1/text-to-speech/'.rawurlencode($voice).'?output_format=mp3_44100_128', [
                'text' => $text, 'model_id' => 'eleven_multilingual_v2',
            ]);
        if (! $response->successful()) {
            // quota and permission problems come back as 401 with the reason in the body
            $detail = $response->json('detail');
            throw new RuntimeException('ElevenLabs '.$response->status().': '.Str::limit(is_string($detail) ? $detail : (string) ($detail['message'] ?? $detail['status'] ?? $response->reason()), 300));
        }

        return $response->body();
    }

    private function structured(array $messages, string $name, array $properties, int $timeout): array
    {
        throw_unless(filled(config('postiz.openai_api_key')), RuntimeException::class, 'OpenAI is not configured.');
        $response = Http::withToken(config('postiz.openai_api_key'))->acceptJson()->asJson()
            ->connectTimeout(10)->timeout($timeout)->withoutRedirecting()
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => config('postiz.openai_model') ?: 'gpt-6.2-sol',
                'messages' => $messages,
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => $name, 'strict' => true, 'schema' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties), 'properties' => $properties,
                ]]],
            ]);
        $this->ensure($response, 'OpenAI');
        $content = $response->json('choices.0.message.content');
        $parsed = is_string($content) ? json_decode($content, true) : null;

        return is_array($parsed) ? $parsed : [];
    }

    private function ensure(Response $response, string $provider): void
    {
        throw_unless($response->successful(), RuntimeException::class, $provider.' '.$response->status().': '.Str::limit($response->body(), 500));
    }
}
