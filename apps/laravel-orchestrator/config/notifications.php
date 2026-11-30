<?php

return [
    // Emails per second across every orchestrator (Resend allows 10/s per team;
    // NestJS used 3/s for 'top' plus 2/s for 'bottom').
    'mail_per_second' => (int) env('ORCHESTRATOR_MAIL_PER_SECOND', 5),
    'mail_max_attempts' => (int) env('ORCHESTRATOR_MAIL_MAX_ATTEMPTS', 5),
    // Seconds of each cron minute spent delivering emails.
    'mail_seconds' => (int) env('ORCHESTRATOR_MAIL_SECONDS', 10),
    // Hosts that allow proc_open can deliver for most of the minute in the
    // background (about 250 emails a minute at 5/s instead of 50).
    'mail_background' => (bool) env('ORCHESTRATOR_MAIL_BACKGROUND', false),
];
