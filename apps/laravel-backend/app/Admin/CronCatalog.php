<?php

namespace App\Admin;

class CronCatalog
{
    private const TASKS = [
        'admin-token-digest' => ['backend', 'Admin OAuth expiry digest', 'hourly', '0 * * * *', 30],
        'backend-publish' => ['backend', 'Backend publishing', '1m', '* * * * *', 4],
        'backend-gmail' => ['backend', 'Gmail sync', '5m', '*/5 * * * *', 4],
        'backend-twitch' => ['backend', 'Twitch authorization checks', 'hourly', '0 * * * *', 60],
        'razorpay-payments' => ['backend', 'Razorpay payment reconciliation', '1m', '* * * * *', 4],
        'orchestrator-publish' => ['orchestrator', 'Orchestrator publishing', '1m', '* * * * *', 4],
        'orchestrator-work' => ['orchestrator', 'Workflow worker', '1m', '* * * * *', 4],
        'orchestrator-prune' => ['orchestrator', 'Prune expired workflow history', 'daily', '17 3 * * *', 60],
        'orchestrator-recover-publishing' => ['orchestrator', 'Recover missing publishing jobs', 'hourly', '0 * * * *', 30],
        'orchestrator-autopost' => ['orchestrator', 'Autopost sweep', 'hourly', '0 * * * *', 4],
        'orchestrator-send-email' => ['orchestrator', 'Send queued email', '1m', '* * * * *', 4],
        'orchestrator-notification-digest' => ['orchestrator', 'Workspace notification digest', '5m', '*/5 * * * *', 10],
        'orchestrator-close-clippings' => ['orchestrator', 'Close abandoned clippings', '10m', '*/10 * * * *', 10],
        'orchestrator-refresh-tokens' => ['orchestrator', 'Refresh integration tokens', '15m', '*/15 * * * *', 4],
    ];

    public const CADENCES = [
        '1m' => ['Every minute', '* * * * *'],
        '5m' => ['Every 5 minutes', '*/5 * * * *'],
        '10m' => ['Every 10 minutes', '*/10 * * * *'],
        '15m' => ['Every 15 minutes', '*/15 * * * *'],
        '30m' => ['Every 30 minutes', '*/30 * * * *'],
        'hourly' => ['Hourly', '0 * * * *'],
        'daily' => ['Daily at 03:17', '17 3 * * *'],
    ];

    public function all(): array
    {
        return array_keys(self::TASKS);
    }

    public function find(string $key): array
    {
        abort_unless(isset(self::TASKS[$key]), 404, 'Unknown scheduled task.');
        [$worker, $label, $defaultCadence, $expression, $overlap] = self::TASKS[$key];
        $allowed = array_slice(array_keys(self::CADENCES), array_search($defaultCadence, array_keys(self::CADENCES), true));

        return [
            'worker' => $worker,
            'label' => $label,
            'defaultExpression' => $expression,
            'cadences' => ['default' => 'Default ('.self::CADENCES[$defaultCadence][0].')']
                + array_map(fn (array $cadence) => $cadence[0], array_intersect_key(self::CADENCES, array_flip($allowed))),
            'overlap' => $overlap,
            'available' => ! str_starts_with($key, 'backend-') || (bool) config('postiz.backend_scheduler'),
            'confirm' => $key === 'orchestrator-prune',
        ];
    }

    public function expression(string $key, ?string $cadence): string
    {
        $definition = $this->find($key);

        return $cadence && isset($definition['cadences'][$cadence], self::CADENCES[$cadence])
            ? self::CADENCES[$cadence][1]
            : $definition['defaultExpression'];
    }

    public function timezone(): string
    {
        return config('app.schedule_timezone') ?? config('app.timezone', 'UTC');
    }
}
