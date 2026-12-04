<?php

namespace App\Services;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WhatsAppCloud
{
    public function request(string $token, string $method, string $path, array $data = []): array
    {
        try {
            $response = Http::baseUrl('https://graph.facebook.com/'.config('whatsapp.graph_version'))
                ->withToken($token)->acceptJson()->connectTimeout(3)->timeout(8)
                ->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new HttpException(503, 'Meta did not respond. Check delivery before attempting another send.');
        }

        if (! $response->successful()) {
            if ($response->serverError()) {
                throw new HttpException(503, 'Meta could not confirm the request. Check delivery before attempting another send.');
            }
            $code = (int) $response->json('error.code');
            $detail = $response->json('error.error_user_msg') ?: $response->json('error.message');
            if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 130429], true)) {
                throw new HttpException(429, 'Meta is rate limiting this sender. Try again shortly.');
            }
            throw new HttpException(422, match ($code) {
                190 => 'Meta rejected the access token (190). Replace or renew it.',
                10, 200 => "Meta denied access ({$code}). Check WhatsApp permissions and asset assignment.",
                default => $detail
                    ? "Meta rejected the WhatsApp request (code {$code}): {$detail}"
                    : "Meta rejected the WhatsApp request (code {$code}).",
            });
        }

        return $response->json() ?? [];
    }

    public function list(string $token, string $path, string $fields): array
    {
        $items = [];
        $after = null;
        do {
            $page = $this->request($token, 'get', $path, array_filter([
                'fields' => $fields, 'limit' => 100, 'after' => $after,
            ]));
            array_push($items, ...($page['data'] ?? []));
            $next = isset($page['paging']['next']) ? ($page['paging']['cursors']['after'] ?? null) : null;
            if ($next === $after) {
                break;
            }
            $after = $next;
        } while ($after);

        return $items;
    }

    public function numbers(string $token, string $waba): array
    {
        return $this->list($token, "$waba/phone_numbers", 'id,display_phone_number,verified_name');
    }

    public function templates(object $number): array
    {
        return $this->list($this->token($number), "$number->waba_id/message_templates", 'id,name,language,category,status,components,parameter_format');
    }

    public function token(object $connection): string
    {
        abort_unless($connection->access_token, 422, 'Reconnect the WhatsApp account.');

        return Crypt::decryptString($connection->access_token);
    }

    public function approvedTemplate(object $number, string $name, string $language): array
    {
        foreach ($this->templates($number) as $template) {
            if ($template['name'] === $name && $template['language'] === $language && $template['status'] === 'APPROVED') {
                return $template;
            }
        }

        abort(422, 'Select an approved template from the sender’s WhatsApp account.');
    }

    public function send(object $number, object $contact, string $kind, array $content, string $body, ?Closure $onRecorded = null, bool $requireWindow = true): string
    {
        $number = $this->numberQuery()->where('n.id', $number->id)->firstOrFail($this->senderFields());
        $contact = DB::table('whatsapp_contacts')->where('id', $contact->id)->where('number_id', $number->id)->firstOrFail();
        abort_unless($number->enabled, 422, 'This sender is disconnected.');
        abort_if((bool) $contact->opted_out_at, 422, 'This recipient has opted out of WhatsApp messages.');
        if ($kind === 'template') {
            abort_unless($contact->opted_in_at && ! $contact->opted_out_at, 422, 'Record recipient consent before sending a template.');
        } elseif ($requireWindow) {
            abort_unless($contact->last_inbound_at && Carbon::parse($contact->last_inbound_at)->gt(now()->subHours(24)), 422, 'The reply window is closed. Use an approved template.');
        }
        $token = $this->token($number);
        $id = (string) Str::uuid();
        $now = now();
        DB::transaction(function () use ($id, $contact, $kind, $body, $content, $now, $onRecorded): void {
            DB::table('whatsapp_messages')->insert([
                'id' => $id, 'contact_id' => $contact->id, 'direction' => 'outbound', 'kind' => $kind,
                'body' => $body, 'media_id' => $content['id'] ?? null, 'status' => 'submitting', 'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['updated_at' => $now]);
            $onRecorded?->__invoke($id);
        });

        try {
            $result = $this->request($token, 'post', "$number->phone_number_id/messages", [
                'messaging_product' => 'whatsapp', 'to' => $contact->recipient, 'type' => $kind,
                'biz_opaque_callback_data' => $id, $kind => $content,
            ]);
            $metaId = $result['messages'][0]['id'] ?? null;
            abort_unless($metaId, 503, 'Meta did not confirm submission. Check delivery before attempting another send.');
            DB::table('whatsapp_messages')->where('id', $id)->where('status', 'submitting')
                ->update(['meta_id' => $metaId, 'status' => 'submitted', 'updated_at' => now()]);
        } catch (HttpException $error) {
            DB::table('whatsapp_messages')->where('id', $id)->where('status', 'submitting')->update([
                'status' => $error->getStatusCode() === 503 ? 'unknown' : 'failed', 'updated_at' => now(),
            ]);
            throw $error;
        }

        return $id;
    }

    public function numberQuery()
    {
        return DB::table('whatsapp_numbers as n')->join('whatsapp_accounts as a', 'a.id', '=', 'n.account_id');
    }

    public function upload(object $number, UploadedFile $file): string
    {
        $token = $this->token($number);
        $handle = fopen($file->getRealPath(), 'rb');
        abort_unless($handle, 422, 'Could not read the attachment.');
        try {
            $response = Http::withToken($token)->acceptJson()->connectTimeout(3)->timeout(25)
                ->attach('file', $handle, $file->getClientOriginalName(), ['Content-Type' => $file->getMimeType()])
                ->post('https://graph.facebook.com/'.config('whatsapp.graph_version')."/$number->phone_number_id/media", [
                    'messaging_product' => 'whatsapp', 'type' => $file->getMimeType(),
                ]);
        } catch (ConnectionException) {
            abort(503, 'Meta did not respond while uploading the attachment.');
        } finally {
            fclose($handle);
        }
        abort_unless($response->successful() && $response->json('id'), 422, 'Meta did not accept the attachment.');

        return $response->json('id');
    }

    public function download(object $number, string $mediaId)
    {
        $token = $this->token($number);
        $media = $this->request($token, 'get', $mediaId, ['phone_number_id' => $number->phone_number_id]);
        $url = $media['url'] ?? '';
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https'
            && in_array($host, ['lookaside.fbsbx.com', 'lookaside.facebook.com'], true), 502, 'Meta returned an unexpected media URL.');
        try {
            $response = Http::withToken($token)->connectTimeout(3)->timeout(30)->withoutRedirecting()
                ->withOptions(['stream' => true])->get($url);
        } catch (ConnectionException) {
            abort(503, 'The attachment is temporarily unavailable.');
        }
        abort_unless($response->successful(), 404, 'Meta no longer has this attachment.');
        $stream = $response->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($stream): void {
            try {
                while (! $stream->eof()) {
                    echo $stream->read(65536);
                }
            } finally {
                $stream->close();
            }
        }, 'whatsapp-attachment', ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function senderFields(): array
    {
        return ['n.*', 'a.waba_id', 'a.access_token'];
    }
}
