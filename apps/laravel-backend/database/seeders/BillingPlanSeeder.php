<?php

namespace Database\Seeders;

use App\Services\Billing\RazorpayBilling;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BillingPlanSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('billing_plans')->upsert([[
            'code' => RazorpayBilling::PLAN,
            'name' => 'Socialite',
            'amount' => 19900,
            'currency' => 'INR',
            'access_days' => 30,
        ]], ['code'], ['name', 'amount', 'currency', 'access_days']);
    }
}
