<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Source-declared excerpt ownership, independent of full article content. */
final class ListingExcerptProjection
{
    /** @param array<string,mixed> $post */
    public static function description(array $post): ?string
    {
        if (is_string($post['metadata']['excerpt'] ?? null) && '' !== trim($post['metadata']['excerpt'])) return $post['metadata']['excerpt'];
        foreach (array('description', 'og:description', 'twitter:description') as $key) {
            $values = array();
            foreach ($post['document_metadata']['meta'] ?? array() as $meta) {
                if ($key === strtolower((string) ($meta['name'] ?? $meta['property'] ?? '')) && is_string($meta['content'] ?? null) && '' !== trim($meta['content'])) $values[$meta['content']] = true;
            }
            if (1 === count($values)) return (string) array_key_first($values);
            if (count($values) > 1) return null;
        }
        return null;
    }

    public static function text(string $markup): string
    {
        return self::normalize(html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * A clipped run of plain text spanning the start of the article body.
     *
     * @param list<string> $paragraphs Normalized body leaves in document order.
     */
    public static function isFlattenedBodyPrefix(string $text, array $paragraphs): bool
    {
        $prefix = trim(preg_replace('/(?:…|\.\.\.)$/u', '', self::normalize($text)) ?? '');
        $paragraphs = array_values(array_filter($paragraphs, static fn(string $part): bool => '' !== $part));
        // Whole paragraphs alone are not evidence of a flattened excerpt.
        return isset($paragraphs[1]) && str_starts_with($prefix, $paragraphs[0] . ' ')
            && strlen($prefix) < strlen($body = implode(' ', $paragraphs))
            && str_starts_with($body, $prefix);
    }

    /** @param array<string,mixed> $post */
    public static function matches(string $markup, array $post): bool
    {
        $description = self::description($post);
        return null !== $description && self::text($markup) === trim(preg_replace('/\s+/u', ' ', $description) ?? $description);
    }

    /**
     * A summary the card cut from the post's own text: from the start of one
     * of the post's paragraphs, or of a description it declares (an
     * `og:description` can be the post's excerpt while `description` is
     * written for search), stopping inside a paragraph with or without an
     * ellipsis. A cut may join paragraphs with or without a space, so
     * whitespace is not compared. A whole declared description is a summary
     * too; whole paragraphs are the article itself, and a short line is not
     * evidence of a cut.
     *
     * @param array<string,mixed> $post
     * @param list<string> $paragraphs Visible texts of the post's leaf blocks, in order.
     */
    public static function isCutSummary(string $text, array $post, array $paragraphs): bool
    {
        $compact = static fn(string $value): string => preg_replace('/\s+/u', '', $value) ?? $value;
        $summary = $compact(preg_replace('/(?:…|\.\.\.)$/u', '', $text) ?? $text);
        if ('' === $summary) return false;
        foreach ($post['document_metadata']['meta'] ?? array() as $meta) {
            if (!in_array(strtolower((string) ($meta['name'] ?? $meta['property'] ?? '')), array('description', 'og:description', 'twitter:description'), true) || !is_string($meta['content'] ?? null)) continue;
            $description = $compact(html_entity_decode($meta['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($description === $compact($text) || (mb_strlen($summary) >= 80 && str_starts_with($description, $summary))) return true;
        }
        if (mb_strlen($summary) < 80) return false;
        $paragraphs = array_values(array_filter(array_map($compact, $paragraphs), static fn(string $paragraph): bool => '' !== $paragraph));
        foreach (array_keys($paragraphs) as $start) {
            $body = '';
            foreach (array_slice($paragraphs, $start) as $paragraph) {
                $body .= $paragraph;
                if (strlen($body) < strlen($summary)) continue;
                if (strlen($body) > strlen($summary) && str_starts_with($body, $summary)) return true;
                break;
            }
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $cards */
    public static function length(array $cards): int
    {
        $length = 0;
        foreach ($cards as $card) {
            $description = self::description($card['post']);
            if (null !== $description) $length = max($length, count(preg_split('/\s+/u', trim($description), -1, PREG_SPLIT_NO_EMPTY) ?: array()));
        }
        return $length;
    }
}
