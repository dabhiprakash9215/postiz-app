<?php

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FarcasterPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://api.neynar.com/v2/farcaster/';
    private const SIGNER = '19d0c5fd-9b33-4a48-a0e2-bc7b0555baec';
    private const HASH = '0x71d5225f77e0164388b1d4c120825f3a2c1f131c';

    public function test_approved_signer_publishes_a_scheduled_cast_with_a_stable_idempotency_key(): void
    {
        $this->freezeSecond();
        $this->configure();
        Http::fake($this->approvedSigner() + [
            self::API.'cast/' => Http::sequence()->push([], 429, ['Retry-After' => '60'])
                ->push(['success' => true, 'cast' => ['hash' => self::HASH, 'author' => ['fid' => 123]]]),
        ]);
        $owner = $this->account();
        $channel = $this->connect($owner)->assertOk()->json('id');
        $connection = SocialConnection::findOrFail($channel);
        $this->assertSame('123', $connection->account_id);
        $this->assertSame(self::SIGNER, $connection->access_token);
        $this->assertStringNotContainsString(self::SIGNER, $connection->getRawOriginal('access_token'));
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()->assertJsonPath('allowsAttachments', false)
            ->assertJsonMissingPath('access_token');
        $payload = ['type' => 'schedule', 'date' => now()->addMinute()->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => '<p>New cast</p>']],
            'settings' => ['channel' => 'farcaster', 'embed1' => 'https://example.test/image.png', 'embed2' => 'https://example.test/article'],
        ]]];
        $oversize = $payload;
        $oversize['posts'][0]['value'][0]['content'] = str_repeat('界', 107);
        $this->postJson('/api/posts', $oversize, $owner)->assertUnprocessable();
        $id = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(2)->minutes();
        $scheduler = app(ScheduledPublishing::class);
        $this->assertSame('retry', $scheduler->run($id));
        $this->travel(2)->minutes();
        $this->assertSame('published', $scheduler->run($id));
        $this->assertDatabaseHas('posts', ['id' => $id, 'release_id' => self::HASH, 'release_url' => 'https://farcaster.xyz/fixture/'.self::HASH]);
        $calls = Http::recorded(fn (Request $request) => $request->url() === self::API.'cast/')->values();
        $this->assertCount(2, $calls);
        $first = $calls[0][0];
        $second = $calls[1][0];
        $this->assertSame($first['idem'], $second['idem']);
        $this->assertSame(16, strlen($second['idem']));
        $this->assertSame(self::SIGNER, $second['signer_uuid']);
        $this->assertSame('farcaster', $second['channel_id']);
        $this->assertSame('New cast', $second['text']);
        $this->assertSame([['url' => 'https://example.test/image.png'], ['url' => 'https://example.test/article']], $second['embeds']);
        $this->assertTrue($second->hasHeader('x-api-key', 'fixture-neynar-key'));
    }

    public function test_unapproved_signers_and_receipts_from_another_author_are_rejected(): void
    {
        $this->configure();
        Http::fake([
            self::API.'signer/?*' => Http::sequence()
                ->push(['status' => 'pending_approval', 'signer_uuid' => self::SIGNER, 'fid' => 123])
                ->push(['status' => 'approved', 'signer_uuid' => self::SIGNER, 'fid' => 123]),
            self::API.'cast/' => Http::response(['success' => true, 'cast' => ['hash' => self::HASH, 'author' => ['fid' => 999]]]),
        ] + $this->approvedSigner());
        $owner = $this->account();
        $this->connect($owner)->assertUnprocessable();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'user/bulk'));
        $channel = $this->connect($owner)->assertOk()->json('id');
        $payload = ['type' => 'now', 'posts' => [[
            'group' => 'unconfirmed-cast', 'integration' => ['id' => $channel], 'value' => [['content' => 'New cast']],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Neynar did not return a usable cast receipt for the connected account.');
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Check Farcaster for this post before sending it again.');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::API.'cast/'));
    }

    private function configure(): void
    {
        config(['postiz.neynar_secret_key' => 'fixture-neynar-key']);
        Http::preventStrayRequests();
    }

    private function approvedSigner(): array
    {
        return [
            self::API.'signer/?*' => Http::response(['status' => 'approved', 'signer_uuid' => self::SIGNER, 'fid' => 123]),
            self::API.'user/bulk/?fids=123' => Http::response(['users' => [['fid' => 123, 'username' => 'fixture']]]),
        ];
    }

    private function account(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => 'farcaster@example.test', 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $owner): \Illuminate\Testing\TestResponse
    {
        $state = $this->getJson('/api/integrations/social/wrapcast', $owner)->assertOk()->assertJsonPath('directConnect', true)->json('url');

        return $this->postJson('/api/integrations/social-connect/wrapcast', ['state' => $state, 'signerUuid' => self::SIGNER, 'fid' => '999'], $owner);
    }
}
