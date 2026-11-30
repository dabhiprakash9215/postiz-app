<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class HealthTest extends TestCase
{
    public function test_liveness_does_not_require_the_database(): void
    {
        $this->useUnavailableDatabase();

        $this->getJson('/api/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_readiness_requires_the_database_and_tables(): void
    {
        $this->getJson('/api/ready')->assertOk()->assertExactJson(['status' => 'ready']);
    }

    public function test_readiness_fails_before_the_schema_is_installed(): void
    {
        config(['database.connections.mysql.prefix' => 'missing_schema_']);
        DB::purge();

        $this->getJson('/api/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    }

    public function test_readiness_http_response_does_not_expose_connection_errors(): void
    {
        $this->useUnavailableDatabase();

        $this->getJson('/api/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    }

    private function useUnavailableDatabase(): void
    {
        config(['database.connections.mysql.database' => 'postiz_phase1_missing_database']);
        DB::purge();
    }
}
