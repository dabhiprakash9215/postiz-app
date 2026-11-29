<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PDOException;

class HealthController
{
    public function health(): JsonResponse
    {
        return response()->json(['status' => 'ok'], 200, ['Cache-Control' => 'no-store']);
    }

    public function ready(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
            $ready = Schema::hasTable('users')
                && Schema::hasTable('organizations')
                && Schema::hasTable('organization_user')
                && Schema::hasTable('auth_sessions')
                && Schema::hasTable('auth_challenges')
                && Schema::hasTable('organization_invites')
                && Schema::hasTable('social_connections')
                && Schema::hasTable('media')
                && Schema::hasTable('posts')
                && Schema::hasTable('post_media')
                && Schema::hasTable('scheduled_publish_jobs')
                && Schema::hasTable('publish_scheduler_activity')
                && Schema::hasColumn('social_connections', 'publish_blocked_until')
                && Schema::hasColumn('social_connections', 'service_origin')
                && Schema::hasColumn('social_connections', 'provider_data')
                && Schema::hasColumn('posts', 'provider_settings')
                && Schema::hasColumn('organizations', 'api_key_hash');
        } catch (PDOException $exception) {
            Log::warning('Database readiness check failed', ['code' => $exception->getCode()]);
            $ready = false;
        }

        return response()->json(
            ['status' => $ready ? 'ready' : 'unavailable'],
            $ready ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }
}
