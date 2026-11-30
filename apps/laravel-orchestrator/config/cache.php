<?php

// Overlap locks (schedule withoutOverlapping, the runner and the publisher)
// use the cache. The API's migrations do not create Laravel's cache tables, so
// the default is the file store instead of the framework's database store.
return [
    'default' => env('CACHE_STORE', 'file'),
];
