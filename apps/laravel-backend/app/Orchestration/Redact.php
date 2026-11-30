<?php

namespace App\Orchestration;

/**
 * Removes credentials from an exception message before it is logged or
 * stored (orchestrator_jobs.last_error). Some providers put the access token
 * in the request URL, and HTTP client errors quote the whole URL.
 */
class Redact
{
    public static function message(string $message, int $limit = 1000): string
    {
        $message = preg_replace('#https?://[^\s"\'\\\\]+#i', '[url]', $message) ?? '';
        $message = preg_replace('#\b(Bearer|Basic|OAuth)\s+[A-Za-z0-9._~+/=-]+#i', '$1 [redacted]', $message) ?? '';
        $message = preg_replace('#\b(access_token|refresh_token|client_secret|token|key|secret|password|signature)=[^&\s"\']+#i', '$1=[redacted]', $message) ?? '';

        return mb_substr($message, 0, $limit);
    }
}
