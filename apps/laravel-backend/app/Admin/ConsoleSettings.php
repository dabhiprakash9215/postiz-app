<?php

namespace App\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ConsoleSettings
{
    public function values(): array
    {
        $row = DB::table('admin_console_settings')->find(1);

        return [
            ...$this->defaults(),
            ...($row ? json_decode($row->values, true, flags: JSON_THROW_ON_ERROR) : []),
            'revision' => $row?->revision ?? 0,
        ];
    }

    public function enabled(string $setting): bool
    {
        // Scheduled publishing can also run while rolling out DB migrations.
        return (bool) (Schema::hasTable('admin_console_settings') ? $this->values()[$setting] : $this->defaults()[$setting]);
    }

    public function save(array $settings, int $revision): array
    {
        return DB::transaction(function () use ($settings, $revision): array {
            $values = json_encode($settings, JSON_THROW_ON_ERROR);
            $changed = $revision === 0
                ? DB::table('admin_console_settings')->insertOrIgnore(['id' => 1, 'values' => $values, 'revision' => 1])
                : DB::table('admin_console_settings')->where('id', 1)->where('revision', $revision)
                    ->update(['values' => $values, 'revision' => $revision + 1]);
            abort_unless($changed === 1, 409, 'Settings have changed. Reload the current version and try again.');

            return $this->values();
        }, attempts: 3);
    }

    private function defaults(): array
    {
        return ['appName' => 'Socialite Admin', 'supportEmail' => null, 'refreshIntervalSec' => 30, 'autoRetry' => true, 'tokenAlerts' => false, 'strictOrigin' => false];
    }
}
