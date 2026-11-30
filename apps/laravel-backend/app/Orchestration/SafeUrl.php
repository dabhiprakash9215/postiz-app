<?php

namespace App\Orchestration;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Guards outbound requests to user supplied URLs (webhooks) against SSRF:
 * only http(s), the host is resolved once and every address must be public,
 * and the request is pinned to the validated address so a DNS change between
 * the check and the connection cannot reach an internal service. Use
 * isSafe() at save time and client() at delivery time.
 */
class SafeUrl
{
    private const BLOCKED_IPV4 = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
        ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 3],
    ];

    private const BLOCKED_IPV6 = [
        ['::', 96], ['64:ff9b:1::', 48], ['100::', 64], ['2001::', 32], ['2001:db8::', 32],
        ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
    ];

    // IPv6 ranges that carry an IPv4 address, checked as that address:
    // [prefix, prefix length, byte offset of the embedded IPv4 address].
    private const EMBEDDED_IPV4 = [
        ['::ffff:0:0', 96, 12], ['::ffff:0:0:0', 96, 12], ['64:ff9b::', 96, 12], ['2002::', 16, 2],
    ];

    public function isSafe(mixed $url, bool $httpsOnly = false): bool
    {
        return $this->resolve($url, $httpsOnly) !== null;
    }

    /**
     * Validates the URL and resolves its host once.
     *
     * @return array{url: string, host: string, port: int, ip: string}|null null when the URL is not a safe public target
     */
    public function resolve(mixed $url, bool $httpsOnly = false): ?array
    {
        // Control characters, spaces and backslashes are where URL parsers
        // disagree; parse_url and curl must see the same host.
        if (! is_string($url) || strlen($url) > 2048 || preg_match('/[^\x21-\x7e]|\\\\/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, $httpsOnly ? ['https'] : ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || ! str_starts_with(substr($url, strlen($scheme)), '://')) {
            return null;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            return null;
        }

        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            if ($this->blocked($literal) || (str_contains($literal, ':') && ! str_starts_with($host, '['))) {
                return null;
            }
            $ip = $literal;
        } else {
            // A numeric or hex last label is an IPv4 shorthand to curl (2130706433, 0x7f.1).
            $host = rtrim($host, '.');
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || strlen($host) > 253
                || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host)
                || preg_match('/(?:\A|\.)0x[0-9a-f]*\z/', $host)) {
                return null;
            }
            $addresses = $this->lookup($host);
            if ($addresses === [] || array_filter($addresses, fn (string $address) => $this->blocked($address)) !== []) {
                return null;
            }
            usort($addresses, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));
            $ip = $addresses[0];
        }

        $authority = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;
        $target = $scheme.'://'.$authority.(isset($parts['port']) ? ':'.$port : '').($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        return ['url' => $target, 'host' => $authority, 'port' => $port, 'ip' => $ip];
    }

    /** A client pinned to the validated address: no redirects, no proxy, short timeouts. */
    public function client(array $target): PendingRequest
    {
        return Http::withoutRedirecting()->connectTimeout(3)->timeout(10)
            ->withOptions(['proxy' => '', 'protocols' => ['http', 'https'], 'curl' => $this->pin($target)]);
    }

    /**
     * curl options that abort a transfer once it passes $bytes. Use these, not
     * Guzzle's `stream` option: streaming switches to a handler that ignores
     * curl options, which would drop the address pin.
     */
    public function sizeLimit(int $bytes): array
    {
        return [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => fn ($handle, int $total, int $downloaded): int => $total > $bytes || $downloaded > $bytes ? 1 : 0,
        ];
    }

    /** curl options that connect the target's host and port to its validated address only. */
    public function pin(array $target): array
    {
        // An address literal is never looked up.
        if (filter_var(trim($target['host'], '[]'), FILTER_VALIDATE_IP) !== false) {
            return [];
        }
        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];

        return [CURLOPT_RESOLVE => [trim($target['host'], '[]').':'.$target['port'].':'.$ip]];
    }

    public function blocked(string $ip): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return true;
        }
        if (strlen($bytes) === 16) {
            foreach (self::EMBEDDED_IPV4 as [$network, $bits, $offset]) {
                if ($this->inRange($bytes, $network, $bits)) {
                    return $this->blocked((string) inet_ntop(substr($bytes, $offset, 4)));
                }
            }
        }
        foreach (strlen($bytes) === 16 ? self::BLOCKED_IPV6 : self::BLOCKED_IPV4 as [$network, $bits]) {
            if ($this->inRange($bytes, $network, $bits)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every address the host resolves to */
    protected function lookup(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = array_merge(
            array_column(array_filter($records, fn (array $record) => ($record['type'] ?? null) === 'A'), 'ip'),
            array_column(array_filter($records, fn (array $record) => ($record['type'] ?? null) === 'AAAA'), 'ipv6'),
        );
        if ($addresses === []) {
            $addresses = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique(array_filter($addresses, 'is_string')));
    }

    private function inRange(string $bytes, string $network, int $bits): bool
    {
        $prefix = inet_pton($network);
        if (strlen($prefix) !== strlen($bytes)) {
            return false;
        }
        $whole = intdiv($bits, 8);
        if (strncmp($bytes, $prefix, $whole) !== 0) {
            return false;
        }
        $mask = $bits % 8 === 0 ? 0 : (0xff << (8 - $bits % 8)) & 0xff;

        return $mask === 0 || (ord($bytes[$whole]) & $mask) === (ord($prefix[$whole]) & $mask);
    }
}
