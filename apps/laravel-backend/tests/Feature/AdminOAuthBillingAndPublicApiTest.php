<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use App\Orchestration\SafeUrl;
use App\Services\Media\Credits;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminOAuthBillingAndPublicApiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->app->instance(SafeUrl::class, new class extends SafeUrl
        {
            protected function lookup(string $host): array
            {
                return match ($host) {
                    'assets.postiz.test' => ['93.184.216.34'],
                    'private.postiz.test' => ['127.0.0.1'],
                    default => [],
                };
            }
        });
    }

    public function test_admin_monitor_and_team_add(): void
    {
        [$auth, $org] = $this->account('admin-check@example.test');
        [$otherAuth, $otherOrg] = $this->account('teammate-existing@example.test');
        $user = User::query()->where('email', 'admin-check@example.test')->firstOrFail();

        $channel = SocialConnection::query()->create([
            'organization_id' => $org,
            'provider' => 'telegram',
            'account_id' => '-100111222',
            'handle' => '-100111222',
            'access_token' => '123:abc',
            'disabled' => false,
            'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);

        Post::query()->create([
            'organization_id' => $org,
            'social_connection_id' => $channel->id,
            'group_key' => (string) Str::uuid(),
            'content' => 'Failed test post',
            'publish_date' => now(),
            'state' => 'ERROR',
            'last_error' => 'Simulated rate limit',
        ]);

        $this->getJson('/api/admin/errors', $auth)->assertForbidden();
        $this->getJson('/api/monitor/queue/publish', $auth)->assertForbidden();

        $user->forceFill(['is_super_admin' => true])->save();

        $this->getJson('/api/admin/errors?platform=telegram', $auth)
            ->assertOk()
            ->assertJsonPath('total', 1);
        $this->getJson('/api/admin/errors/platforms', $auth)
            ->assertOk()
            ->assertJsonFragment(['platform' => 'telegram']);
        $this->getJson('/api/admin/stats', $auth)
            ->assertOk()
            ->assertJsonPath('failedPostsCount', 1);
        $this->getJson('/api/monitor/queue/publish', $auth)
            ->assertOk()
            ->assertJsonPath('queue', 'publish');

        $this->postJson('/api/settings/team/add', [
            'email' => 'teammate-existing@example.test',
            'role' => 'USER',
        ], $auth)->assertCreated()->assertJsonPath('user.email', 'teammate-existing@example.test');
    }

    public function test_oauth2_app_server_approved_apps_and_public_api(): void
    {
        Storage::fake('local');
        Http::fake([
            'https://assets.postiz.test/banner.png' => Http::response(
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='),
                200,
                ['Content-Type' => 'image/png'],
            ),
        ]);

        [$auth, $org] = $this->account('oauth-owner@example.test');

        $app = $this->postJson('/api/user/oauth-app', [
            'name' => 'Canva Companion',
            'description' => 'Publishes Canva designs to Postiz',
            'redirectUris' => ['https://canva.example.test/callback'],
        ], $auth)->assertCreated();
        $clientId = $app->json('clientId');
        $clientSecret = $app->json('clientSecret');

        $this->putJson('/api/user/oauth-app', [
            'name' => 'Canva Companion v2',
            'redirectUris' => ['https://canva.example.test/callback'],
        ], $auth)->assertOk()->assertJsonPath('name', 'Canva Companion v2');

        $rotated = $this->postJson('/api/user/oauth-app/rotate-secret', [], $auth)->assertOk();
        $clientSecret = $rotated->json('clientSecret');

        $verifier = 'verifier_test_string_1234567890_abcdefghijklmnopqrstuvwxyz';
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $this->getJson('/api/oauth/authorize?client_id='.$clientId.'&redirect_uri='.urlencode('https://canva.example.test/callback').'&response_type=code&scope=read+write')
            ->assertOk()->assertJsonPath('app.name', 'Canva Companion v2');

        $approved = $this->postJson('/api/oauth/authorize', [
            'client_id' => $clientId,
            'redirect_uri' => 'https://canva.example.test/callback',
            'approve' => true,
            'scope' => 'read write',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], $auth)->assertOk();
        $code = $approved->json('code');

        $token = $this->postJson('/api/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => 'https://canva.example.test/callback',
            'code_verifier' => $verifier,
        ])->assertOk();
        $bearer = ['Authorization' => 'Bearer '.$token->json('access_token')];

        $this->getJson('/api/oauth/userinfo', $bearer)
            ->assertOk()->assertJsonPath('email', 'oauth-owner@example.test');

        $approvedList = $this->getJson('/api/user/approved-apps', $auth)->assertOk()->json();
        $this->assertCount(1, $approvedList);

        // Use OAuth Bearer token against /public/v1/*
        $this->getJson('/api/public/v1/me', $bearer)
            ->assertOk()->assertJsonPath('organization.id', $org);

        $this->postJson('/api/public/v1/upload-from-url', ['url' => 'https://private.postiz.test/hack.png'], $bearer)
            ->assertStatus(422);

        $uploaded = $this->postJson('/api/public/v1/upload-from-url', ['url' => 'https://assets.postiz.test/banner.png'], $bearer)
            ->assertCreated();
        $mediaId = $uploaded->json('id');

        $channel = SocialConnection::query()->create([
            'organization_id' => $org,
            'provider' => 'telegram',
            'account_id' => '-100555666',
            'handle' => '-100555666',
            'group_name' => 'Marketing',
            'access_token' => '123:tg',
            'disabled' => false,
            'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);

        $this->getJson('/api/public/v1/groups', $bearer)->assertOk()->assertJsonPath('groups.0', 'Marketing');
        $this->getJson('/api/public/v1/integration-settings/'.$channel->id, $bearer)->assertOk();
        $this->getJson('/api/public/v1/find-slot/'.$channel->id, $bearer)->assertOk()->assertJsonStructure(['date']);

        $post = Post::query()->create([
            'organization_id' => $org,
            'social_connection_id' => $channel->id,
            'group_key' => (string) Str::uuid(),
            'content' => 'Public API post',
            'publish_date' => now()->addDay(),
            'state' => 'DRAFT',
        ]);

        $this->putJson('/api/public/v1/posts/'.$post->id.'/settings', ['settings' => ['__type' => 'telegram']], $bearer)
            ->assertOk();
        $this->putJson('/api/public/v1/posts/'.$post->id.'/attachments', ['attachments' => [$mediaId]], $bearer)
            ->assertOk()->assertJsonPath('attachments.0', $mediaId);
        $this->putJson('/api/public/v1/posts/'.$post->id.'/status', ['state' => 'QUEUE'], $bearer)
            ->assertOk()->assertJsonPath('state', 'QUEUE');

        $this->getJson('/api/public/posts/'.$post->id)
            ->assertOk()->assertJsonPath('id', $post->id);

        // Dynamic registration + revoke approved app
        $this->postJson('/api/oauth/register', [
            'client_name' => 'Dynamic Client',
            'redirect_uris' => ['https://dyn.example.test/cb'],
        ])->assertCreated()->assertJsonStructure(['client_id', 'client_secret']);

        $this->deleteJson('/api/user/approved-apps/'.$approvedList[0]['id'], [], $auth)->assertOk();
        $this->getJson('/api/oauth/userinfo', $bearer)->assertStatus(401);
        $this->deleteJson('/api/user/oauth-app', [], $auth)->assertOk();
    }

    public function test_billing_stripe_webhook_and_user_account_parity(): void
    {
        config()->set('postiz.stripe_webhook_secret', 'whsec_test_secret_value');
        config()->set('postiz.ai_image_credits', 10);

        [$auth, $org] = $this->account('billing-owner@example.test');
        $user = User::query()->where('email', 'billing-owner@example.test')->firstOrFail();

        $this->getJson('/api/user/subscription/tiers', $auth)->assertOk()->assertJsonStructure(['STANDARD', 'PRO']);

        $this->postJson('/api/billing/sync', ['billing' => 'PRO', 'period' => 'YEARLY'], $auth)
            ->assertOk()->assertJsonPath('subscriptionTier', 'PRO')->assertJsonPath('totalChannels', 30);

        $this->getJson('/api/user/self', $auth)
            ->assertOk()->assertJsonPath('tier', 'PRO')->assertJsonPath('totalChannels', 30);
        $this->getJson('/api/user/delete-account-info', $auth)
            ->assertOk()->assertJsonPath('hasSubscription', true);

        $this->postJson('/api/billing/cancel', ['feedback' => 'Testing'], $auth)
            ->assertOk()->assertJsonStructure(['cancelAt']);

        // Signed Stripe webhook updates tier to ULTIMATE
        $payload = json_encode([
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_1',
                    'subscription' => 'sub_test_1',
                    'customer' => 'cus_test_1',
                    'client_reference_id' => $org,
                    'metadata' => ['organizationId' => $org, 'tier' => 'ULTIMATE', 'period' => 'MONTHLY'],
                ],
            ],
        ]);
        $ts = (string) now()->timestamp;
        $sig = hash_hmac('sha256', $ts.'.'.$payload, 'whsec_test_secret_value');

        $this->call('POST', '/api/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$ts.',v1='.$sig,
        ], $payload)->assertOk();

        $this->getJson('/api/billing', $auth)
            ->assertOk()->assertJsonPath('subscriptionTier', 'ULTIMATE');

        $this->call('POST', '/api/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$ts.',v1=bad_signature',
        ], $payload)->assertStatus(400);

        $user->forceFill(['is_super_admin' => true])->save();
        $this->postJson('/api/billing/grant-credits', ['type' => 'ai_images', 'amount' => 50], $auth)
            ->assertOk();
        $this->assertSame(60, app(Credits::class)->balance($org, Credits::AI_IMAGES));

        $this->postJson('/api/billing/cancel-subscription', [], $auth)->assertOk();
        $this->postJson('/api/user/delete-account', [], $auth)->assertOk()->assertJsonPath('deleted', true);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Billing OAuth Workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $org = User::query()->where('email', $email)->firstOrFail()->activeMemberships()->firstOrFail()->organization_id;

        return [['auth' => $response->getCookie('auth', false)->getValue()], $org];
    }
}
