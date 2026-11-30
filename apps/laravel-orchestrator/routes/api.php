<?php

use App\Orchestrator\Health;
use Illuminate\Support\Facades\Route;

// Liveness for an external monitor. Reports only booleans and counts.
Route::get('health', function (Health $health) {
    $report = $health->report(10);

    return response()->json([
        'status' => $report['ok'] ? 'ok' : 'error',
        'database' => $report['database'],
        'staleCron' => $report['staleCron'] ?? true,
        'stalePublishing' => $report['stalePublishing'] ?? true,
        'backlog' => $report['backlog'] ?? false,
    ], $report['ok'] ? 200 : 503);
});
