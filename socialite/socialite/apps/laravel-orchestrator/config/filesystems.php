<?php

// Media bytes are written by the API. The orchestrator reads and writes the
// same private disk so providers upload the stored files.
$backend = env('POSTIZ_BACKEND_PATH') ?: dirname(__DIR__, 2).'/laravel-backend';

return [
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => env('POSTIZ_STORAGE_PATH') ?: $backend.'/storage/app/private',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
    ],
];
