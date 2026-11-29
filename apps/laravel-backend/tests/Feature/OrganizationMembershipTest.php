<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;

class OrganizationMembershipTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_membership_links_a_user_and_an_organization(): void
    {
        $user = User::create(['email' => 'membership@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $organization = Organization::create(['name' => 'Membership test']);
        $membership = $organization->memberships()->create(['user_id' => $user->id])->refresh();

        $this->assertTrue($membership->user->is($user));
        $this->assertTrue($membership->organization->is($organization));
        $this->assertTrue($user->memberships()->firstOrFail()->is($membership));
        $this->assertSame('USER', $membership->role);
        $this->assertFalse($membership->disabled);

        $this->expectException(UniqueConstraintViolationException::class);

        OrganizationMembership::create(['user_id' => $user->id, 'organization_id' => $organization->id]);
    }

    public function test_email_is_unique_per_provider_regardless_of_case(): void
    {
        User::create(['email' => 'Account@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
        User::create(['email' => 'account@example.test', 'provider_name' => 'GOOGLE', 'timezone' => 0]);

        $this->expectException(UniqueConstraintViolationException::class);

        User::create(['email' => 'account@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
    }
}
