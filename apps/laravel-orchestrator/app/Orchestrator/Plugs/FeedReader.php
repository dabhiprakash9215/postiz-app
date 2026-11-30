<?php

namespace App\Orchestrator\Plugs;

use App\Orchestration\SafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SimpleXMLElement;

/**
 * Reads user supplied feed and page URLs for autopost (NestJS loadXML and
 * loadUrl). Every hop goes through SafeUrl: http(s) only, public addresses
 * only, pinned to the validated address; redirects are validated again and
 * bodies are capped.
 */
class FeedReader
{
    private const REDIRECTS = 3;

    public function __construct(private SafeUrl $safeUrl) {}

    /**
     * The newest item of an RSS 2.0, RSS 1.0 or Atom feed.
     *
     * @return array{date: string, url: string, description: string}|null
     */
    public function latest(string $url): ?array
    {
        $body = $this->fetch($url, ['User-Agent' => 'rss-parser', 'Accept' => 'application/rss+xml']);
        if ($body === null) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT and no DTD loading: entities are not expanded from outside.
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            return null;
        }

        $latest = null;
        $newest = now()->subYears(100)->getTimestamp();
        foreach ($this->items($xml) as $item) {
            $time = $item['date'] === '' ? false : strtotime($item['date']);
            if ($time !== false && $time > $newest) {
                $newest = $time;
                $latest = $item;
            }
        }
        if ($latest === null || $latest['url'] === '') {
            return null;
        }

        return [
            'date' => $latest['date'], 'url' => $latest['url'],
            'description' => trim(str_replace("\n", ' ', strip_tags($latest['content']))),
        ];
    }

    /** The visible text of a page, without scripts and styles. */
    public function page(string $url): string
    {
        $body = $this->fetch($url, ['Accept' => 'text/html']);
        if ($body === null) {
            return '';
        }
        $body = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $body) ?? '';
        if (preg_match('~<body\b[^>]*>(.*)</body>~is', $body, $match)) {
            $body = $match[1];
        }

        return trim(strip_tags($body));
    }

    /** @return list<array{date: string, url: string, content: string}> */
    private function items(SimpleXMLElement $xml): array
    {
        $content = 'http://purl.org/rss/1.0/modules/content/';
        $dc = 'http://purl.org/dc/elements/1.1/';
        $items = [];

        $rss = isset($xml->channel->item) ? $xml->channel->item : $xml->children('http://purl.org/rss/1.0/')->item;
        foreach ($rss as $item) {
            $encoded = trim((string) $item->children($content)->encoded);
            $items[] = [
                'date' => trim((string) $item->pubDate) ?: trim((string) $item->children($dc)->date),
                'url' => trim((string) $item->link),
                'content' => $encoded !== '' ? $encoded : (string) $item->description,
            ];
        }

        foreach ($xml->children('http://www.w3.org/2005/Atom')->entry as $entry) {
            $link = '';
            foreach ($entry->link as $candidate) {
                // Atom attributes have no namespace, unlike their elements.
                $attributes = $candidate->attributes();
                $rel = (string) $attributes['rel'];
                if ($rel === '' || $rel === 'alternate') {
                    $link = trim((string) $attributes['href']);
                    break;
                }
            }
            $body = trim((string) $entry->content);
            $items[] = [
                'date' => trim((string) $entry->published) ?: trim((string) $entry->updated),
                'url' => $link,
                'content' => $body !== '' ? $body : (string) $entry->summary,
            ];
        }

        return $items;
    }

    private function fetch(string $url, array $headers): ?string
    {
        for ($hop = 0; $hop <= self::REDIRECTS; $hop++) {
            $target = $this->safeUrl->resolve($url);
            if ($target === null) {
                return null;
            }
            try {
                $response = $this->safeUrl->client($target)->connectTimeout(5)->timeout(30)->withHeaders($headers)
                    ->withOptions(['curl' => $this->safeUrl->sizeLimit($this->limit())])->get($target['url']);
            } catch (ConnectionException) {
                return null;
            }
            if ($response->redirect()) {
                $location = $response->header('Location');
                if ($location === '') {
                    return null;
                }
                $url = $this->absolute($target['url'], $location);
                continue;
            }

            return $response->successful() ? $this->body($response) : null;
        }

        return null;
    }

    private function body(Response $response): ?string
    {
        $body = $response->body();

        return strlen($body) > $this->limit() ? null : $body;
    }

    private function limit(): int
    {
        return (int) config('plugs.feed_max_bytes', 5 * 1024 * 1024);
    }

    private function absolute(string $base, string $location): string
    {
        if (preg_match('~\A[a-z][a-z0-9+.-]*:~i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'].':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $path = $parts['path'] ?? '/';

        return $origin.substr($path, 0, strrpos($path, '/') + 1).$location;
    }
}
