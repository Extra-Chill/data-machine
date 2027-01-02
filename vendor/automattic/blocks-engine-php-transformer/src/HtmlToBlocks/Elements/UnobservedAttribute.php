<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMDocument;
use DOMElement;

/**
 * Whether an author stylesheet can tell an element's attribute apart.
 *
 * An attribute is observable to CSS only through selectors that test it
 * (`[name]`, `[name=value]`, `:not([name])`). It is unobserved when no such
 * selector matches a single element of the page differently with and without
 * it. Unlike a name-only reference check, a rule testing another value of the
 * attribute (`[data-hook^=figure-]`) does not observe this element's value: each
 * of its tests fails here with the attribute as it does without, whatever else
 * the selector says, readable or not.
 */
final class UnobservedAttribute
{
    public static function isUnobserved(HtmlTransformerSession $session, DOMElement $element, string $name): bool
    {
        $name = strtolower($name);
        if ( ! $element->hasAttribute($name) ) {
            return true;
        }
        $document = $element->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return false;
        }

        $test = '/\[\s*' . preg_quote($name, '/') . '(?![a-z0-9_-])/i';
        $selectors = array();
        foreach ( CssValueSplitter::ruleBlocks($session->authorStyleAnalysis()->combinedCss()) as $rule ) {
            if ( 1 !== preg_match($test, $rule['selector']) ) {
                continue;
            }
            $list = CssStylesheetTransformer::splitSelectorList($rule['selector']);
            if ( null === $list ) {
                return false;
            }
            foreach ( $list as $selector ) {
                if ( 1 === preg_match($test, $selector) && self::mayTestTrue($selector, $name, $element->getAttribute($name)) ) {
                    $selector = trim($selector);
                    $parsed = CssSelectorMatcher::parse($selector);
                    $state = $parsed['pseudo_state_suffix_span'] ?? null;
                    if ( ! ($parsed['supported'] ?? false)
                        || (null !== $state && 1 === preg_match($test, substr($selector, $state['start']))) ) {
                        return false;
                    }
                    // A state (`:focus`) only narrows the elements the rest of
                    // the selector matches, so that rest decides.
                    $selectors[] = array_replace($parsed, array('pseudo_state_suffix_span' => null));
                }
            }
        }
        if ( array() === $selectors ) {
            return true;
        }

        // Keep separate candidate and match state for the two DOM snapshots.
        $elements = $document->getElementsByTagName('*');
        $withAttribute = new CssElementCandidateIndex($elements);
        $withoutAttribute = null;
        $value = $element->getAttribute($name);
        foreach ( $selectors as $parsed ) {
            $with = $withAttribute->matching($parsed);
            $element->removeAttribute($name);
            try {
                $withoutAttribute ??= new CssElementCandidateIndex($elements);
                $without = $withoutAttribute->matching($parsed);
            } finally {
                $element->setAttribute($name, $value);
            }
            if ( array_map('spl_object_id', $with) !== array_map('spl_object_id', $without) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether a test of the attribute in the selector holds for the value, or cannot be read. */
    private static function mayTestTrue(string $selector, string $name, string $value): bool
    {
        $tests = preg_match_all(
            '/\[\s*' . preg_quote($name, '/') . '(?![a-z0-9_-])(?:\s*([~|^$*]?=)\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\'|([\w-]+))(?:\s*[is])?\s*\])?/i',
            $selector,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        if ( ! $tests ) {
            return true;
        }
        // A letter case the document ignores only adds elements a test holds for.
        $value = strtolower($value);
        foreach ( $matches as $match ) {
            $tested = strtolower($match[2] ?? $match[3] ?? $match[4] ?? '');
            $holds = match ( $match[1] ?? null ) {
                null => true,
                '=' => $value === $tested,
                '^=' => '' !== $tested && str_starts_with($value, $tested),
                '$=' => '' !== $tested && str_ends_with($value, $tested),
                '*=' => '' !== $tested && str_contains($value, $tested),
                '~=' => in_array($tested, preg_split('/\s+/', trim($value)) ?: array(), true),
                '|=' => $value === $tested || str_starts_with($value, $tested . '-'),
                default => true,
            };
            if ( $holds ) {
                return true;
            }
        }

        return false;
    }
}
