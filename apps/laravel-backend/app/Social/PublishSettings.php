<?php

namespace App\Social;

interface PublishSettings
{
    public function settings(array $settings): array;

    public function publishSettingsError(array $settings): ?string;
}
