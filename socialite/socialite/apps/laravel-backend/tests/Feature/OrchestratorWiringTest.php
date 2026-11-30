<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Post;
use App\Social\Skool;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrchestratorWiringTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = '123456:wiring-test-token-abcdefghijkl';

    private string $base = 'https://api.telegram.org/bot'.self::TOKEN.'/';

    public function test_plug_settings_are_kept_for_any_channel_with_channel_ids_only(): void
    {
        $this->fakeTelegram();
        [$owner, $channel] = $this->channel('wiring-plugs@example.test');
        $other = (string) Str::uuid();

        $group = $this->postJson('/api/posts', $this->payload($channel, 'draft', [
            'plug--autoRepostPost--active' => true,
            'plug--autoRepostPost--delay' => '5',
            'plug--autoRepostPost--integrations' => [['id' => $other, 'name' => 'Another', 'picture' => 'https://cdn.example.test/a.png']],
            'unrelated' => 'dropped',
        ]))->assertOk()->json('0.group');

        $post = Post::query()->where('group_key', $group)->sole();
        $this->assertSame([
            'plug--autoRepostPost--active' => true,
            'plug--autoRepostPost--delay' => '5',
            'plug--autoRepostPost--integrations' => [['id' => $other]],
        ], $post->provider_settings);
        $this->getJson('/api/posts/group/'.$group, $owner)->assertOk()
            ->assertJsonPath('settings.plug--autoRepostPost--integrations.0.id', $other)
            ->assertJsonPath('settings.plug--autoRepostPost--active', true);

        $this->postJson('/api/posts', $this->payload($channel, 'draft', ['plug--bad--key--extra' => 'x']), $owner)->assertUnprocessable();
        $this->postJson('/api/posts', $this->payload($channel, 'draft', ['plug--autoRepostPost--integrations' => [['id' => '../x']]]), $owner)->assertUnprocessable();
        $this->postJson('/api/posts', $this->payload($channel, 'draft', ['plug--autoRepostPost--delay' => ['nested']]), $owner)->assertUnprocessable();
    }

    public function test_media_that_is_processing_or_failed_cannot_be_published_or_scheduled(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram();
        [$owner, $channel] = $this->channel('wiring-media@example.test');
        $draft = $this->postJson('/api/posts', $this->payload($channel, 'draft', []), $owner)->assertOk();
        $organization = Post::query()->findOrFail($draft->json('0.id'))->organization_id;
        $media = Media::query()->create([
            'organization_id' => $organization, 'disk_path' => 'wiring/'.Str::uuid().'.png', 'original_name' => 'photo.png',
            'mime_type' => 'image/png', 'width' => 10, 'height' => 10, 'status' => 'processing',
        ]);
        $withImage = fn (string $type) => ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'With image', 'image' => [['id' => $media->id]]]],
        ]]] + ($type === 'schedule' ? ['date' => now()->addHour()->toISOString()] : []);

        $this->postJson('/api/posts', $withImage('schedule'), $owner)->assertUnprocessable()
            ->assertSee('finishes processing');
        $this->postJson('/api/posts', $withImage('now'), $owner)->assertUnprocessable();
        $id = $this->postJson('/api/posts', $withImage('draft'), $owner)->assertOk()->json('0.id');

        $this->putJson('/api/posts/'.$id.'/date', ['date' => now()->addHour()->toISOString(), 'action' => 'schedule'], $owner)->assertUnprocessable();
        $media->update(['status' => 'failed']);
        $this->putJson('/api/posts/'.$id.'/date', ['date' => now()->addHour()->toISOString(), 'action' => 'schedule'], $owner)->assertUnprocessable();

        $media->update(['status' => 'ready']);
        $this->putJson('/api/posts/'.$id.'/date', ['date' => now()->addHour()->toISOString(), 'action' => 'schedule'], $owner)
            ->assertOk()->assertJsonPath('state', 'QUEUE');
    }

    public function test_skool_groups_are_limited_to_identifier_characters(): void
    {
        $skool = app(Skool::class);
        $this->assertSame('my-group_1', $skool->settings(['group' => 'my-group_1', 'title' => 'Title'])['group']);

        $this->expectException(ValidationException::class);
        $skool->settings(['group' => '../admin', 'title' => 'Title']);
    }

    private function fakeTelegram(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            $this->base.'getChat' => Http::response(['ok' => true, 'result' => ['id' => -1001234567890, 'type' => 'channel', 'title' => 'News']]),
            $this->base.'getMe' => Http::response(['ok' => true, 'result' => ['id' => 123456]]),
            $this->base.'getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]),
        ]);
    }

    private function channel(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Wiring test', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $owner = ['auth' => $response->getCookie('auth', false)->getValue()];
        $state = $this->getJson('/api/integrations/social/telegram', $owner)->assertOk()->json('url');
        $id = $this->postJson('/api/integrations/social-connect/telegram', ['state' => $state, 'chat' => '@example_news', 'token' => self::TOKEN], $owner)->assertOk()->json('id');
        $this->defaultHeaders = $owner;

        return [$owner, $id];
    }

    private function payload(string $channel, string $type, array $settings): array
    {
        return ['type' => $type, 'posts' => [['integration' => ['id' => $channel], 'value' => [['content' => 'Plug post']], 'settings' => $settings]]];
    }
}
