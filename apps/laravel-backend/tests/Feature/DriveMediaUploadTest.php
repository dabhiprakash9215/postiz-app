<?php

namespace Tests\Feature;

use App\Models\GoogleWorkspaceAccount;
use App\Models\Media;
use App\Models\User;
use App\Services\GoogleWorkspaceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class DriveMediaUploadTest extends TestCase
{
    use DatabaseTransactions;

    public function test_drive_upload_registers_only_verified_metadata_and_reads_from_google(): void
    {
        $headers = $this->register('drive-media-owner@example.test');
        $other = $this->register('drive-media-other@example.test');
        $account = new GoogleWorkspaceAccount([
            'organization_id' => $headers['showorg'],
            'user_id' => User::where('email', 'drive-media-owner@example.test')->value('id'),
            'email' => 'personal-drive@example.test',
            'token_expires_at' => now()->addHour(),
        ]);
        $account->drive_granted = true;
        $account->setRawTokens('drive-test-token');
        $account->save();
        Storage::fake('local');
        config(['postiz.legacy_dashboard_uploads' => false]);

        $location = 'https://www.googleapis.com/upload/drive/v3/files?upload_id=drive-test';
        $uploadId = null;
        $content = 'fake image bytes';
        Http::preventStrayRequests();
        Http::fake([
            'www.googleapis.com/upload/drive/v3/files*' => function (Request $request) use (&$uploadId, $location, $content) {
                $this->assertSame('POST', $request->method());
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer drive-test-token'));
                $this->assertTrue($request->hasHeader('X-Upload-Content-Length', (string) strlen($content)));
                $this->assertSame('photo.jpg', $request['name']);
                $this->assertStringNotContainsString($content, $request->body());
                $uploadId = $request['appProperties']['postizUpload'];

                return Http::response([], 200, ['Location' => $location]);
            },
            'www.googleapis.com/drive/v3/files/*' => function (Request $request) use (&$uploadId, $content) {
                if (str_contains($request->url(), 'alt=media')) {
                    return Http::response($content, 200, ['Content-Length' => strlen($content)]);
                }

                return Http::response([
                    'id' => 'drive-file', 'ownedByMe' => true, 'trashed' => false, 'mimeType' => 'image/jpeg',
                    'size' => (string) strlen($content), 'appProperties' => ['postizUpload' => $uploadId],
                    'imageMediaMetadata' => ['width' => 500, 'height' => 500],
                ]);
            },
        ]);
        $file = ['name' => 'photo.jpg', 'mimeType' => 'image/jpeg', 'size' => strlen($content), 'accountId' => $account->id];
        $this->getJson('/api/media/drive/accounts', $headers)->assertExactJson([
            'accounts' => [['id' => $account->id, 'email' => $account->email]],
        ]);
        $this->getJson('/api/media/drive/accounts', $other)->assertExactJson(['accounts' => []]);
        $this->postJson('/api/media/drive/uploads', $file, $other)->assertNotFound();
        $this->post('/api/media/upload-server', ['file' => UploadedFile::fake()->create('photo.jpg')], $headers)
            ->assertGone();
        Http::assertNothingSent();

        $this->postJson('/api/media/drive/uploads', $file, $headers)->assertCreated()->assertJsonPath('url', $location);
        $endpoint = "/api/media/drive/uploads/{$uploadId}";
        $this->postJson($endpoint, ['fileId' => 'drive-file'], $other)->assertNotFound();
        $this->postJson($endpoint, ['fileId' => 'other-file'], $headers)->assertUnprocessable();
        $saved = $this->postJson($endpoint, ['fileId' => 'drive-file'], $headers)
            ->assertCreated()->assertJsonPath('storage', 'google-drive')->assertJsonMissingPath('drive_file_id');
        $id = $saved->json('id');
        $this->postJson($endpoint, ['fileId' => 'drive-file'], $headers)->assertOk()->assertJsonPath('id', $id);
        $this->getJson("/api/media/{$id}/file", $other)->assertNotFound();
        $this->get("/api/media/{$id}/file", $headers)->assertOk()->assertStreamedContent($content);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame('drive-file', Media::findOrFail($id)->drive_file_id);
    }

    public function test_media_connect_requests_drive_and_returns_to_media(): void
    {
        config(['postiz.google_client_id' => 'google-client', 'postiz.google_client_secret' => 'google-secret']);
        $headers = $this->register('drive-media-oauth@example.test');
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access', 'scope' => GoogleWorkspaceService::DRIVE_SCOPE]),
            'www.googleapis.com/oauth2/v2/userinfo' => Http::response(['email' => 'drive-owner@example.test']),
        ]);
        $url = $this->getJson('/api/google-workspace/connect?drive=1', $headers)->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertStringContainsString(GoogleWorkspaceService::DRIVE_SCOPE, $params['scope']);
        $this->assertStringNotContainsString('calendar.events', $params['scope']);
        $this->postJson('/api/google-workspace/callback', ['code' => 'test', 'state' => $params['state']], $headers)
            ->assertOk()->assertJsonPath('returnTo', '/media')->assertJsonPath('account.drive_granted', true)
            ->assertJsonPath('account.calendar_enabled', false);
    }

    private function register(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Drive Media', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return [
            'auth' => $response->getCookie('auth', false)->getValue(),
            'showorg' => $response->getCookie('showorg', false)->getValue(),
        ];
    }
}
