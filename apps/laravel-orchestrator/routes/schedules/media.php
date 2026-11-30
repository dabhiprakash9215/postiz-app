<?php

use App\Services\Media\Clipping\ClippingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// A clipping whose workflow was cancelled (or failed before it could close the
// record) is closed and refunded, as the stale check of the NestJS service did.
Artisan::command('media:close-abandoned-clippings {--limit=50}', function (ClippingService $clipping): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    if ($limit === false) {
        $this->error('Use a limit of 1 to 500 clippings.');

        return 1;
    }

    $this->line(json_encode(['closed' => $clipping->closeAbandoned($limit)], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Close and refund clippings whose workflow is gone');

Schedule::command('media:close-abandoned-clippings')->everyTenMinutes()->withoutOverlapping(10);
