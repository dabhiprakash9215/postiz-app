<?php

namespace App\Social;

interface PageOAuth
{
    public function pages(string $token): array;

    public function pageCredentials(array $credentials, array $page): array;
}
