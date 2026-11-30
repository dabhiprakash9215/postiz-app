<?php

// Plug and autopost settings are shared with the API.
return require (env('POSTIZ_BACKEND_PATH') ?: dirname(__DIR__, 2).'/laravel-backend').'/config/plugs.php';
