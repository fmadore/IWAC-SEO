<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Omeka\Api\Representation\SitePageRepresentation;

/**
 * The opening text of a static page: what describes a page whose editor wrote
 * no description. Read from its HTML blocks alone; the other blocks (a
 * visualisation, a gallery) hold settings, not prose.
 */
final class PageExcerpt
{
    /** Anything shorter ("Historique du projet") is a caption, not a description. */
    private const MIN_LENGTH = 50;

    public static function of(SitePageRepresentation $page): ?string
    {
        foreach ($page->blocks() as $block) {
            $html = $block->layout() === 'html' ? $block->dataValue('html') : null;
            $text = is_string($html) ? self::text($html) : '';
            if (mb_strlen($text) >= self::MIN_LENGTH) {
                return $text;
            }
        }
        return null;
    }

    /** The prose of an HTML fragment: no headings, captions or code, one line. */
    public static function text(string $html): string
    {
        $html = preg_replace('#<(h[1-6]|script|style|figure|table)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? '';
        // A block ends a word; an inline element ("the <em>CIAO</em>, …") does not.
        $html = preg_replace('#</?(?:p|div|br|hr|li|ul|ol|dl|dt|dd|blockquote|section|article)\b[^>]*>#i', ' ', $html) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', Text::clean($text)) ?? '');
    }
}
