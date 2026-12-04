<?php

namespace App\Admin;

use Illuminate\Support\Facades\DB;

class ConsoleAudit
{
    public function record(string $actor, string $action, ?string $target = null, ?string $reason = null): void
    {
        DB::table('admin_console_audit')->insert([
            'actor_id' => $actor,
            'action' => $action,
            'target_id' => $target,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }
}
