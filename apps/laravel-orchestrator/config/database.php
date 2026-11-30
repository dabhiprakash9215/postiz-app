<?php

// The orchestrator works on the API's database: same connection settings, and
// the schema is owned by apps/laravel-backend migrations.
return require (env('POSTIZ_BACKEND_PATH') ?: dirname(__DIR__, 2).'/laravel-backend').'/config/database.php';
