<?php

/*
 * Personal Google Gemini connections and the AI agent. There is deliberately
 * no shared or administrator Gemini API key: every request uses the
 * credentials of the user it runs for.
 */
return [
    // OAuth client of THIS deployment (Google Cloud Console > Credentials).
    // Users still bill their own Cloud project (x-goog-user-project).
    'gemini_client_id' => env('GOOGLE_GEMINI_CLIENT_ID'),
    'gemini_client_secret' => env('GOOGLE_GEMINI_CLIENT_SECRET'),
    // Defaults to <FRONTEND_URL>/integrations/gemini/callback.
    'gemini_redirect_uri' => env('GOOGLE_GEMINI_REDIRECT_URI'),

    // Base64 of 32 random bytes (AES-256-GCM). Generate with:
    //   php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
    // Rotate by moving the old key into AI_CREDENTIAL_PREVIOUS_KEYS as
    // "<version>:<base64>" and increasing AI_CREDENTIAL_KEY_VERSION.
    'encryption_key' => env('AI_CREDENTIAL_ENCRYPTION_KEY'),
    'encryption_key_version' => (int) env('AI_CREDENTIAL_KEY_VERSION', 1),
    'previous_keys' => env('AI_CREDENTIAL_PREVIOUS_KEYS', ''),

    'api_base' => env('GEMINI_API_BASE', 'https://generativelanguage.googleapis.com/v1beta'),
    'max_retries' => (int) env('AI_MAX_RETRIES', 3),
    'request_timeout_ms' => (int) env('AI_REQUEST_TIMEOUT_MS', 60000),
    'max_tool_iterations' => (int) env('AI_MAX_TOOL_ITERATIONS', 5),
    'rate_limit_per_minute' => (int) env('AI_RATE_LIMIT_PER_MINUTE', 20),
    // Turns of history sent with each message (older turns are dropped).
    'max_context_messages' => (int) env('AI_MAX_CONTEXT_MESSAGES', 30),
    // A write action proposed by the agent must be confirmed within this time.
    'confirmation_ttl_minutes' => (int) env('AI_CONFIRMATION_TTL_MINUTES', 15),
    // Minutes before publish time that an AI-written scheduled post is generated.
    'post_generation_lead_minutes' => (int) env('AI_POST_GENERATION_LEAD_MINUTES', 10),
    // Usage and action logs older than this are pruned by the orchestrator.
    'retention_days' => (int) env('AI_RETENTION_DAYS', 180),
];
