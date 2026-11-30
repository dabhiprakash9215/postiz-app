<?php

namespace Tests\Feature;

use App\Orchestration\SafeUrl;
use Illuminate\Foundation\Testing\TestCase;

class SafeUrlTest extends TestCase
{
    public function test_private_loopback_link_local_reserved_and_multicast_addresses_are_blocked(): void
    {
        $safeUrl = new SafeUrl();
        $blocked = [
            '0.0.0.0', '10.1.2.3', '100.64.0.1', '127.0.0.1', '127.255.255.254', '169.254.169.254', '172.16.0.1', '172.31.255.255',
            '192.168.1.1', '198.18.0.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
            '::', '::1', 'fe80::1', 'fc00::1', 'fd12:3456::1', 'ff02::1', 'fec0::1', '2001:db8::1',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:169.254.169.254', '::ffff:0:a00:1', '64:ff9b::7f00:1', '2002:7f00:1::',
            '::127.0.0.1', 'not-an-ip',
        ];
        foreach ($blocked as $ip) {
            $this->assertTrue($safeUrl->blocked($ip), $ip.' must be blocked.');
        }
        foreach (['8.8.8.8', '1.1.1.1', '172.32.0.1', '2606:4700:4700::1111', '::ffff:8.8.8.8', '64:ff9b::808:808', '2002:808:808::'] as $ip) {
            $this->assertFalse($safeUrl->blocked($ip), $ip.' is public.');
        }
    }

    public function test_urls_are_rejected_before_any_lookup_when_they_are_not_plain_public_http_urls(): void
    {
        $safeUrl = $this->resolver(['hooks.example.com' => ['93.184.216.34']]);
        $rejected = [
            null, '', 'ftp://hooks.example.com/x', 'file:///etc/passwd', 'gopher://hooks.example.com', 'http:/hooks.example.com',
            'http://127.0.0.1/', 'http://localhost:8080/', 'http://api.localhost/', 'http://0.0.0.0/', 'http://169.254.169.254/latest/meta-data',
            'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[::ffff:7f00:1]/', 'http://[fd00::1]/',
            'http://2130706433/', 'http://0x7f.1/', 'http://017700000001/', 'http://127.1/',
            'http://user:pass@hooks.example.com/', 'http://hooks.example.com\\@127.0.0.1/', "http://hooks.example.com/\r\nHost: x",
            'http://hooks.example.com:0/', 'http://hooks.example.com:99999/', 'http://unknown.example.com/',
        ];
        foreach ($rejected as $url) {
            $this->assertNull($safeUrl->resolve($url), var_export($url, true).' must be rejected.');
        }
        $this->assertNull($safeUrl->resolve('http://hooks.example.com/', httpsOnly: true));
    }

    public function test_a_host_resolving_to_any_private_address_is_rejected(): void
    {
        $safeUrl = $this->resolver([
            'internal.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.216.34', '127.0.0.1'],
            'v6.example.com' => ['::1'], 'mapped.example.com' => ['::ffff:169.254.169.254'],
        ]);

        foreach (['internal', 'mixed', 'v6', 'mapped'] as $host) {
            $this->assertNull($safeUrl->resolve("https://$host.example.com/hook"), $host);
            $this->assertFalse($safeUrl->isSafe("https://$host.example.com/hook"), $host);
        }
    }

    public function test_a_public_url_is_rebuilt_and_pinned_to_the_validated_address_without_redirects(): void
    {
        $safeUrl = $this->resolver(['hooks.example.com' => ['2606:2800:220:1::248', '93.184.216.34']]);

        $target = $safeUrl->resolve('https://Hooks.Example.com./in/1?a=b#frag');
        $this->assertSame(['url' => 'https://hooks.example.com/in/1?a=b', 'host' => 'hooks.example.com', 'port' => 443, 'ip' => '93.184.216.34'], $target);
        $this->assertSame([CURLOPT_RESOLVE => ['hooks.example.com:443:93.184.216.34']], $safeUrl->pin($target));
        $this->assertSame([CURLOPT_RESOLVE => ['h:8080:[2606:2800:220:1::248]']], $safeUrl->pin(['host' => 'h', 'port' => 8080, 'ip' => '2606:2800:220:1::248']));

        $options = $safeUrl->client($target)->getOptions();
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $this->assertSame($safeUrl->pin($target), $options['curl']);
        $this->assertLessThanOrEqual(10, $options['timeout']);

        $literal = $safeUrl->resolve('http://[2606:4700:4700::1111]:8080/x');
        $this->assertSame(['url' => 'http://[2606:4700:4700::1111]:8080/x', 'host' => '[2606:4700:4700::1111]', 'port' => 8080, 'ip' => '2606:4700:4700::1111'], $literal);
        $this->assertSame([], $safeUrl->pin($literal), 'An address literal needs no pin.');
        $this->assertTrue($safeUrl->isSafe('https://hooks.example.com', httpsOnly: true));
    }

    private function resolver(array $hosts): SafeUrl
    {
        return new class($hosts) extends SafeUrl
        {
            public function __construct(private array $hosts) {}

            protected function lookup(string $host): array
            {
                return $this->hosts[$host] ?? [];
            }
        };
    }
}
