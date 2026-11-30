<?php

// Provider credentials and limits are shared with the API, so the publishing
// adapters behave identically in both runtimes.
return require (env('POSTIZ_BACKEND_PATH') ?: dirname(__DIR__, 2).'/laravel-backend').'/config/postiz.php';
