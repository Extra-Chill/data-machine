<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;
use DOMDocument;
use DOMElement;

/**
 * Whether a source `data-*` attribute is addressed by anything on the page:
 * an author stylesheet selector or a document script (by attribute name or
 * `dataset` property). An unaddressed data attribute is inert, so a native
 * block that cannot carry it loses nothing by dropping it.
 */
final class DataAttributeReferences
{
    /** @var \WeakMap<AuthorStyleAnalysis, array<string, true>>|null */
    private static ?\WeakMap $stylesheetNames = null;

    public static function isReferenced(HtmlTransformerSession $session, DOMElement $element, string $attribute): bool
    {
        $attribute = strtolower($attribute);
        $author = $session->authorStyleAnalysis();
        self::$stylesheetNames ??= new \WeakMap();
        $names = self::$stylesheetNames[$author] ??= self::stylesheetNames($author->combinedCss());

        return isset($names[$attribute]) || self::isScriptReferenced($element, $attribute);
    }

    /** @return array<string, true> */
    private static function stylesheetNames(string $css): array
    {
        $names = array();
        foreach ( CssValueSplitter::ruleBlocks($css) as $rule ) {
            foreach ( RuntimeSelectorVocabulary::dataAttributeSelectorsFromCssSelector($rule['selector']) as $selector ) {
                // The vocabulary returns normalized presence selectors, optionally with a tag.
                $names[substr($selector, (int) strpos($selector, '[') + 1, -1)] = true;
            }
        }
        return $names;
    }

    /** Whether a document script names the data attribute or its `dataset` property. */
    public static function isScriptReferenced(DOMElement $element, string $attribute): bool
    {
        $attribute = strtolower($attribute);
        $document = $element->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return false;
        }
        $datasetName = preg_replace_callback('/-([a-z])/', static fn (array $match): string => strtoupper($match[1]), substr($attribute, 5));
        $references = '/\\b' . preg_quote($attribute, '/') . '\\b|\\bdataset\\s*\.\\s*' . preg_quote((string) $datasetName, '/') . '\\b/i';
        foreach ( $document->getElementsByTagName('script') as $script ) {
            if ( $script instanceof DOMElement && preg_match($references, (string) $script->textContent) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a stylesheet, or any script of the page, compiled out of the document or not, holds the data attribute's name or its `dataset` key. */
    public static function isNamedAnywhere(HtmlTransformerSession $session, DOMElement $element, string $attribute): bool
    {
        $key = preg_replace('/-(?=[a-z])/', '-?', preg_quote(substr(strtolower($attribute), 5), '/'));

        return self::isReferenced($session, $element, $attribute)
            || self::documentScriptsMatch($session, $element, '/(?<![a-z0-9])' . $key . '(?![a-z0-9])/i');
    }

    /** Whether a document script names the custom property. */
    public static function isPropertyScriptReferenced(HtmlTransformerSession $session, DOMElement $element, string $property): bool
    {
        return self::documentScriptsMatch($session, $element, '/' . preg_quote($property, '/') . '(?![\\w-])/');
    }

    /** Whether a document script names the id, as a whole string or in a selector. */
    public static function isIdScriptReferenced(HtmlTransformerSession $session, DOMElement $element, string $id): bool
    {
        $name = preg_quote($id, '/');

        return self::documentScriptsMatch($session, $element, '/(["\'`])' . $name . '\\1|["\'`\\s,>+~]#' . $name . '(?![\\w-])/');
    }

    /**
     * Whether a document script names the canvas in a string: its id, or a
     * selector for its id, a class of it or its tag. Unlike a recognized query,
     * this also sees a selector passed through a page's own helper.
     */
    public static function isCanvasScriptReferenced(HtmlTransformerSession $session, DOMElement $canvas): bool
    {
        $id = trim(SourceDom::attr($canvas, 'id'));
        if ( '' !== $id && self::isIdScriptReferenced($session, $canvas, $id) ) {
            return true;
        }
        // A canvas the script creates itself says nothing about this one.
        $subjects = array( '(?<!createElement\\()["\'`](?:[^"\'`\\r\\n;{}]{0,200}[\\s>+~,])?canvas' );
        foreach ( SourceDom::classNames($canvas) as $class ) {
            $subjects[] = '["\'`\\s,>+~]\\.' . preg_quote($class, '/');
        }

        return self::documentScriptsMatch($session, $canvas, '/(?:' . implode('|', $subjects) . ')(?![\\w-])/');
    }

    private static function documentScriptsMatch(HtmlTransformerSession $session, DOMElement $element, string $pattern): bool
    {
        return 1 === preg_match($pattern, self::documentScripts($session, $element));
    }

    /** The source of every script of the page, compiled out of the document or not. */
    public static function documentScripts(HtmlTransformerSession $session, DOMElement $element): string
    {
        // An artifact compile moves the page's scripts out of the document.
        $scripts = array_column($session->runtimeBehaviorState()->runtimeProjectionScriptAssets(), 'content');
        foreach ( $element->ownerDocument?->getElementsByTagName('script') ?? array() as $script ) {
            if ( ! str_contains(strtolower($script->getAttribute('type')), 'json') ) {
                $scripts[] = $script->textContent;
            }
        }

        return implode("\n", $scripts);
    }
}
