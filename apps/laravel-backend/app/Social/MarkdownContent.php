<?php

namespace App\Social;

use Illuminate\Support\Str;
use League\HTMLToMarkdown\HtmlConverter;

final class MarkdownContent
{
    public static function fromHtml(string $html): string
    {
        return trim((new HtmlConverter(['strip_tags' => true, 'remove_nodes' => 'script style iframe']))->convert($html));
    }

    public static function toHtml(string $markdown): string
    {
        return Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 50]);
    }
}
