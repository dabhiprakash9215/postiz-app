<?php

namespace App\Orchestrator\Engine;

use App\Orchestration\Workflows;

class Registry
{
    /** @return array<string, class-string<Workflow>> */
    public function workflows(): array
    {
        return array_merge(...array_values(config('workflows', [])) ?: [[]]);
    }

    /** @return list<string> workflow keys subscribed to the event */
    public function subscribers(string $event): array
    {
        $keys = [];
        foreach (config('events', []) as $events) {
            array_push($keys, ...($events[$event] ?? []));
        }

        return array_values(array_unique($keys));
    }

    public function resolve(string $type): ?Workflow
    {
        if (str_starts_with($type, Workflows::EVENT_PREFIX)) {
            return app(EventFanout::class);
        }
        $class = $this->workflows()[$type] ?? null;

        return $class ? app($class) : null;
    }
}
