<?php

return [
    // NestJS disables the X like-based plugs with DISABLE_X_ANALYTICS.
    'disable_x_analytics' => (bool) env('DISABLE_X_ANALYTICS', false),
    'feed_max_bytes' => (int) env('AUTOPOST_FEED_MAX_BYTES', 5 * 1024 * 1024),
];
