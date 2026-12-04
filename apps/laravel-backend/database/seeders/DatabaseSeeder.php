<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo seed data is limited to local and testing environments.');
        }

        $this->call(BillingPlanSeeder::class);

        DB::transaction(function (): void {
            $organization = Organization::firstOrCreate(['name' => 'Postiz Demo Workspace']);
            $user = User::firstOrCreate(
                ['email' => 'demo@postiz.example', 'provider_name' => 'LOCAL'],
                ['name' => 'Postiz Demo', 'timezone' => 0],
            );

            $organization->memberships()->firstOrCreate(['user_id' => $user->id]);
        });
    }
}
