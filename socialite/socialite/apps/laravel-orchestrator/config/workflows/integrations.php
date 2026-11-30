<?php

use App\Orchestrator\Integrations\RefreshToken;
use App\Orchestrator\Integrations\RefreshTokens;
use App\Orchestrator\Integrations\SendWebhooks;

return [
    RefreshTokens::TYPE => RefreshTokens::class,
    RefreshToken::TYPE => RefreshToken::class,
    SendWebhooks::TYPE => SendWebhooks::class,
];
