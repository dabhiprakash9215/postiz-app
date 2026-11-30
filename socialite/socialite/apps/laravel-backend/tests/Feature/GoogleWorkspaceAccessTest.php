<?php

namespace Tests\Feature;

use App\Auth\SessionTokens;
use App\Models\GoogleWorkspaceAccount;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;

class GoogleWorkspaceAccessTest extends TestCase
{
    use DatabaseTransactions;

    private string $org;

    private array $owner;

    private GoogleWorkspaceAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        config(['postiz.google_client_id' => 'client', 'postiz.google_client_secret' => 'secret']);
        $response = $this->postJson('/api/auth/register', [
            'email' => 'google-owner@example.test', 'company' => 'Google access', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $this->org = $response->getCookie('showorg', false)->getValue();
        $this->owner = ['auth' => $response->getCookie('auth', false)->getValue(), 'showorg' => $this->org];

        $this->account = new GoogleWorkspaceAccount([
            'organization_id' => $this->org, 'user_id' => User::query()->where('email', 'google-owner@example.test')->value('id'),
            'email' => 'owner@gmail.test', 'token_expires_at' => now()->addHour(),
        ]);
        $this->account->setRawTokens('google-token', 'google-refresh');
        $this->account->save();
    }

    public function test_every_member_can_connect_and_use_their_own_google_account(): void
    {
        Http::fake(['www.googleapis.com/calendar/*' => Http::response(['items' => []])]);
        $member = $this->member('google-member@example.test', 'USER');
        $memberId = User::query()->where('email', 'google-member@example.test')->value('id');
        $own = new GoogleWorkspaceAccount([
            'organization_id' => $this->org, 'user_id' => $memberId, 'email' => 'member@gmail.test', 'token_expires_at' => now()->addHour(),
        ]);
        $own->setRawTokens('member-token', 'member-refresh');
        $own->save();

        $this->getJson('/api/google-workspace/connect', $member)->assertOk()->assertJsonStructure(['url']);
        $this->getJson('/api/google-workspace/accounts', $member)
            ->assertOk()->assertJsonCount(1, 'accounts')->assertJsonPath('accounts.0.id', $own->id)
            ->assertJsonMissingPath('accounts.0.access_token');
        $this->getJson("/api/google-workspace/accounts/{$own->id}/events", $member)->assertOk()->assertJsonPath('events', []);
        $this->putJson("/api/google-workspace/accounts/{$own->id}", ['sheets_enabled' => false], $member)->assertOk();

        // The owner (a superadmin) sees only their own account, not the member's.
        $this->getJson('/api/google-workspace/accounts', $this->owner)
            ->assertOk()->assertJsonCount(1, 'accounts')->assertJsonPath('accounts.0.id', $this->account->id);
        $this->getJson("/api/google-workspace/accounts/{$own->id}/events", $this->owner)->assertNotFound();
    }

    public function test_a_disabled_member_cannot_use_google_workspace(): void
    {
        $member = $this->member('google-disabled@example.test', 'USER');
        OrganizationMembership::query()->where('organization_id', $this->org)
            ->whereHas('user', fn ($user) => $user->where('email', 'google-disabled@example.test'))->update(['disabled' => true]);

        // A disabled membership is not selectable, so the request never reaches the controller.
        $this->getJson('/api/google-workspace/accounts', $member)->assertForbidden();
    }

    /** Nobody else (a plain user or another admin) can see or use someone's account. */
    public function test_an_account_is_private_to_the_member_who_connected_it(): void
    {
        foreach (['USER', 'ADMIN'] as $role) {
            $this->assertCannotTouchOwnersAccount($this->member("google-$role@example.test", $role));
        }
    }

    private function assertCannotTouchOwnersAccount(array $other): void
    {
        Http::fake();
        $id = $this->account->id;

        $this->getJson('/api/google-workspace/accounts', $other)->assertOk()->assertJsonCount(0, 'accounts');
        $this->putJson("/api/google-workspace/accounts/$id", ['calendar_enabled' => false], $other)->assertNotFound();
        $this->postJson("/api/google-workspace/accounts/$id/sync", [], $other)->assertNotFound();
        $this->getJson("/api/google-workspace/accounts/$id/events", $other)->assertNotFound();
        $this->postJson("/api/google-workspace/accounts/$id/events", [
            'summary' => 'Meeting', 'start' => now()->addDay()->toISOString(), 'end' => now()->addDay()->addHour()->toISOString(),
        ], $other)->assertNotFound();
        $this->deleteJson("/api/google-workspace/accounts/$id/events/abc123", [], $other)->assertNotFound();
        $this->deleteJson("/api/google-workspace/accounts/$id", [], $other)->assertNotFound();

        Http::assertNothingSent();
        $this->assertTrue($this->account->refresh()->calendar_enabled);
    }

    public function test_the_owner_manages_events_but_not_those_of_scheduled_posts(): void
    {
        Http::fake(['www.googleapis.com/calendar/*' => Http::response([
            'id' => 'abc123', 'summary' => 'Meeting', 'start' => ['dateTime' => '2026-12-01T10:00:00Z'], 'end' => ['dateTime' => '2026-12-01T11:00:00Z'],
            'reminders' => ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 15]]],
        ])]);
        $id = $this->account->id;

        $this->postJson("/api/google-workspace/accounts/$id/events", [
            'summary' => 'Meeting', 'start' => '2026-12-01T10:00:00Z', 'end' => '2026-12-01T11:00:00Z',
            'time_zone' => 'Asia/Kolkata', 'reminder_minutes' => 15,
        ], $this->owner)->assertCreated()->assertJsonPath('event.id', 'abc123')->assertJsonPath('event.reminder_minutes', 15);

        $this->deleteJson("/api/google-workspace/accounts/$id/events/p".str_repeat('a', 32), [], $this->owner)->assertStatus(409);
    }

    /** A member of the owner's organization with the given role, as request headers. */
    private function member(string $email, string $role): array
    {
        $user = User::create(['email' => $email, 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $user->forceFill(['activated' => true])->save();
        OrganizationMembership::create(['user_id' => $user->id, 'organization_id' => $this->org])->forceFill(['role' => $role])->save();

        return ['auth' => app(SessionTokens::class)->issue($user), 'showorg' => $this->org];
    }
}
