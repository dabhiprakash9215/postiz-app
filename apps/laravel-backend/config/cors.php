<?php

$frontend = env('FRONTEND_URL');

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $frontend ? [rtrim($frontend, '/')] : [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['auth', 'showorg', 'reload', 'onboarding', 'activate', 'logout'],
    'max_age' => 0,
    'supports_credentials' => true,
];
