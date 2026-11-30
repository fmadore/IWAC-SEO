<?php
declare(strict_types=1);

namespace IwacSeo\Service;

final class PageIndexability
{
    public const ROBOTS = ['', 'index, follow', 'noindex, follow'];

    public static function allows(?string $robots): bool
    {
        return !preg_match('/(?:^|[\s,])(?:noindex|none)(?:$|[\s,])/i', $robots ?? '');
    }

    /**
     * Whether the large-image hint may join these directives: not on a page
     * kept out of the index, and not beside a directive that already sizes
     * or forbids previews (`max-image-preview:none`, `noimageindex` …) —
     * the stricter one is what was meant.
     */
    public static function allowsLargePreview(?string $robots): bool
    {
        return self::allows($robots)
            && !preg_match('/(?:^|[\s,])(?:max-image-preview|noimageindex)(?:$|[\s,:])/i', $robots ?? '');
    }

    /**
     * Several robots directives as one tag's content, each kept once, the
     * restrictive side winning a contradiction (crawlers apply the most
     * restrictive rule anyway): `noindex` drops `index`, `nofollow` drops
     * `follow`, and `none` drops both.
     */
    public static function merge(?string ...$directives): string
    {
        $tokens = [];
        foreach ($directives as $directive) {
            foreach (explode(',', (string) $directive) as $token) {
                $token = trim($token);
                if ($token !== '' && !in_array(strtolower($token), array_map('strtolower', $tokens), true)) {
                    $tokens[] = $token;
                }
            }
        }
        $lower = array_map('strtolower', $tokens);
        $drop = [];
        if (in_array('noindex', $lower, true) || in_array('none', $lower, true)) {
            $drop[] = 'index';
        }
        if (in_array('nofollow', $lower, true) || in_array('none', $lower, true)) {
            $drop[] = 'follow';
        }
        $kept = array_filter($tokens, static fn (string $token): bool => !in_array(strtolower($token), $drop, true));
        return implode(', ', $kept);
    }
}
