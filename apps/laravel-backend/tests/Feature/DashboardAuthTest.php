<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

class DashboardAuthTest extends TestCase
{
    use DatabaseTransactions;

    public function test_register_login_expire_and_logout_using_the_frontend_contract(): void
    {
        $created = $this->register('phase2@example.test', 'First Workspace');
        $created->assertExactJson(['register' => true])->assertHeader('onboarding', 'true');
        $activeToken = $this->token($created);
        $this->assertTrue($created->getCookie('auth', false)->isHttpOnly());
        $this->assertDatabaseHas('auth_sessions', ['token_hash' => hash('sha256', $activeToken)]);
        $this->register('PHASE2@example.test', 'Duplicate Workspace')->assertStatus(400)->assertContent('Email already exists');
        $this->assertDatabaseMissing('organizations', ['name' => 'Duplicate Workspace']);

        $this->postJson('/api/auth/login', ['provider' => 'LOCAL', 'email' => 'phase2@example.test', 'password' => 'wrong'])
            ->assertStatus(400)->assertContent('Invalid user name or password');
        $login = $this->login('PHASE2@example.test')->assertOk()->assertHeader('reload', 'true')->assertExactJson(['login' => true]);
        $headers = ['auth' => $this->token($login)];
        $this->getJson('/api/user/self', $headers)->assertOk()->assertJsonPath('role', 'SUPERADMIN')->assertJsonMissingPath('password');

        $this->postJson('/api/user/logout', [], $headers)->assertOk()->assertHeader('logout', 'true')->assertCookieExpired('auth');
        $this->getJson('/api/user/self', $headers)->assertUnauthorized();

        DB::table('auth_sessions')->where('token_hash', hash('sha256', $activeToken))->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/user/self', ['auth' => $activeToken])->assertUnauthorized();
    }

    public function test_organization_switching_invites_and_revocation_are_scoped(): void
    {
        $first = $this->register('owner@example.test', 'Owner Workspace');
        $second = $this->register('member@example.test', 'Member Workspace');
        $owner = ['auth' => $this->token($first)];
        $member = ['auth' => $this->token($second)];
        $ownerOrg = $first->getCookie('showorg', false)->getValue();
        $memberOrg = $second->getCookie('showorg', false)->getValue();

        $this->getJson('/api/user/self', $member + ['showorg' => $ownerOrg])->assertForbidden()->assertHeader('reload', 'true');
        $this->postJson('/api/user/change-org', ['id' => $ownerOrg], $member)->assertForbidden();
        $this->getJson('/api/user/organizations', $member)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $memberOrg);

        $invite = $this->postJson('/api/settings/team', ['role' => 'USER', 'sendEmail' => false], $owner)->assertOk()->json('url');
        parse_str(parse_url($invite, PHP_URL_QUERY), $query);
        $this->postJson('/api/user/join-org', ['org' => $query['org']], $member)->assertOk()->assertJsonPath('id', $ownerOrg);
        $this->postJson('/api/user/join-org', ['org' => $query['org']], $member)->assertOk()->assertExactJson(['id' => null]);
        $switched = $this->postJson('/api/user/change-org', ['id' => $ownerOrg], $member)->assertOk();
        $this->assertSame($ownerOrg, $switched->getCookie('showorg', false)->getValue());

        $selected = $member + ['showorg' => $ownerOrg];
        $this->getJson('/api/user/self', $selected)->assertOk()->assertJsonPath('orgId', $ownerOrg)->assertJsonPath('role', 'USER');
        $this->getJson('/api/settings/team', $selected)->assertForbidden();
        $this->postJson('/api/settings/team', ['role' => 'ADMIN', 'sendEmail' => false], $selected)->assertForbidden();
        $memberId = User::where('email', 'member@example.test')->firstOrFail()->id;
        DB::table('organization_user')->where('user_id', $memberId)->where('organization_id', $ownerOrg)->update(['role' => 'ADMIN']);
        $this->postJson('/api/settings/team', ['role' => 'ADMIN', 'sendEmail' => false], $selected)->assertOk();
        $ownerId = User::where('email', 'owner@example.test')->firstOrFail()->id;
        $this->deleteJson("/api/settings/team/$ownerId", [], $selected)->assertForbidden();
        $this->deleteJson("/api/settings/team/$memberId", [], $owner)->assertOk();
        $this->getJson('/api/user/self', $selected)->assertForbidden();
        $this->getJson('/api/user/organizations', $member)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $memberOrg);
    }

    public function test_email_activation_and_password_reset_tokens_only_work_once(): void
    {
        config(['postiz.auth_mail' => true, 'mail.default' => 'array', 'postiz.frontend_url' => 'http://localhost:4200']);
        $this->register('activation@example.test', 'Activation Workspace')
            ->assertExactJson(['activate' => true])->assertHeader('activate', 'true');
        $this->login('activation@example.test')->assertStatus(400)->assertContent('User is not activated');

        $code = $this->latestEmailToken('activate');
        $active = $this->postJson('/api/auth/activate', ['code' => $code])->assertOk()->assertExactJson(['can' => true]);
        $this->postJson('/api/auth/activate', ['code' => $code])->assertExactJson(['can' => false]);
        $this->postJson('/api/auth/forgot', ['email' => 'activation@example.test'])->assertExactJson(['forgot' => true]);
        $reset = ['token' => $this->latestEmailToken('forgot'), 'password' => 'A new passphrase', 'repeatPassword' => 'A new passphrase'];
        $this->postJson('/api/auth/forgot-return', $reset)->assertExactJson(['reset' => true]);
        $this->postJson('/api/auth/forgot-return', $reset)->assertExactJson(['reset' => false]);
        $this->getJson('/api/user/self', ['auth' => $this->token($active)])->assertUnauthorized();
        $this->login('activation@example.test')->assertStatus(400);
        $this->login('activation@example.test', 'A new passphrase')->assertOk();
    }

    public function test_an_untrusted_browser_origin_cannot_submit_credentials(): void
    {
        $this->postJson('/api/auth/register', [
            'email' => 'blocked@example.test', 'company' => 'Blocked Workspace', 'password' => 'Example password', 'provider' => 'LOCAL',
        ], ['Origin' => 'https://foreign.example'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'blocked@example.test']);
    }

    private function register(string $email, string $company): TestResponse
    {
        return $this->postJson('/api/auth/register', ['email' => $email, 'company' => $company, 'password' => 'Example password', 'provider' => 'LOCAL']);
    }

    private function login(string $email, string $password = 'Example password'): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password, 'provider' => 'LOCAL']);
    }

    private function token(TestResponse $response): string
    {
        return $response->getCookie('auth', false)->getValue();
    }

    private function latestEmailToken(string $path): string
    {
        $email = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        preg_match("~/auth/$path/([a-f0-9]{64})~", $email->getTextBody(), $matches);
        $this->assertArrayHasKey(1, $matches);

        return $matches[1];
    }
}
