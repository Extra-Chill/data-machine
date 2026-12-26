<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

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
 * attribute (`[data-hook^=figure-]`) does not observe this element's value.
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
                if ( 1 === preg_match($test, $selector) ) {
                    $parsed = CssSelectorMatcher::parse(trim($selector));
                    if ( ! ($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null) ) {
                        return false;
                    }
                    $selectors[] = $parsed;
                }
            }
        }
        if ( array() === $selectors ) {
            return true;
        }

        $elements = array();
        foreach ( $document->getElementsByTagName('*') as $candidate ) {
            $elements[] = $candidate;
        }
        $value = $element->getAttribute($name);
        foreach ( $selectors as $parsed ) {
            $with = CssSelectorMatcher::filterMatching($elements, $parsed);
            $element->removeAttribute($name);
            try {
                $without = CssSelectorMatcher::filterMatching($elements, $parsed);
            } finally {
                $element->setAttribute($name, $value);
            }
            if ( array_map('spl_object_id', $with) !== array_map('spl_object_id', $without) ) {
                return false;
            }
        }

        return true;
    }
}
