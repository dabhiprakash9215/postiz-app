<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaProcessingTest extends TestCase
{
    use DatabaseTransactions;

    private string $disk;

    protected function tearDown(): void
    {
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->disk);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // a root of its own: Storage::fake's shared directory is wiped by any other test run
        Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->disk = sys_get_temp_dir().'/postiz-media-test-'.Str::random(12)]));
    }

    public function test_an_upload_stays_ready_and_records_nothing_without_the_media_service(): void
    {
        $owner = $this->account('plain-upload@example.test');

        $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('plain.png')])
            ->assertCreated()->assertJsonPath('status', 'ready');

        $this->assertSame(0, OrchestratorJob::query()->where('type', Workflows::EVENT_PREFIX.Workflows::MEDIA_UPLOADED)->count());
    }

    public function test_an_upload_is_handed_to_processing_when_the_media_service_is_configured(): void
    {
        config([
            'postiz.cloudflare_endpoint' => 'https://r2.example.test', 'postiz.cloudflare_bucketname' => 'media',
            'postiz.cloudflare_access_key' => 'r2-access', 'postiz.cloudflare_secret_access_key' => 'r2-secret',
            'postiz.runpod_api_key' => 'runpod-key', 'postiz.runpod_endpoint_id' => 'normalize',
        ]);
        $owner = $this->account('processed-upload@example.test');

        $id = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('adjust.png')])
            ->assertCreated()->assertJsonPath('status', 'processing')->json('id');

        $media = Media::query()->findOrFail($id);
        $event = OrchestratorJob::query()->where('type', Workflows::EVENT_PREFIX.Workflows::MEDIA_UPLOADED)->sole();
        $this->assertSame(['media_id' => $id, 'organization_id' => $media->organization_id], $event->payload);
        $this->assertSame($media->organization_id, $event->organization_id);
        $this->withHeaders($owner)->getJson('/api/media/'.$id.'/status')->assertOk()->assertJsonPath('status', 'processing')->assertJsonMissingPath('processing_error');

        $media->update(['status' => 'failed', 'processing_error' => 'DECODE_FAILED: https://r2.example.test/x?X-Amz-Signature=abc']);
        $this->withHeaders($owner)->getJson('/api/media/'.$id.'/status')->assertJsonPath('status', 'failed')
            ->assertDontSee('X-Amz-Signature');
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Media workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }
}
