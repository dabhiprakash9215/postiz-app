<?php

return [
    // Long-lived access tokens (Threads, Instagram Standalone) are renewed by
    // a sweep every 15 minutes once they expire within this window. It matches
    // the window publishing renews them in, so a provider outage leaves a day
    // of retries before the token dies.
    'refresh_lead_seconds' => (int) env('TOKEN_REFRESH_LEAD_SECONDS', 86400),
    'refresh_batch' => (int) env('TOKEN_REFRESH_BATCH', 50),
];
