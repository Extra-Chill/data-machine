<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMDocument;
use DOMElement;

/**
 * Block markup rendered as a document whose elements carry stable markers,
 * so a proof can compare which of the page's style rules select each element
 * before and after the markup moves.
 *
 * Each segment of the markup is marked on its own: a marker names the
 * segment and the element's ordinal in it, so an element keeps its marker
 * wherever its segment lands.
 */
final class MarkedRender
{
    public const MARKER = 'data-blocks-engine-flow-proof';
    /** Stands for a state that something inside the element, not its own markup, gives it. */
    public const PROBE = 'data-blocks-engine-state-proof';
    private const STATES = '/:(?:hover|focus(?:-visible|-within)?|active|visited|target|popover-open)(?![\w-])/i';

    private const STATE = ':(?:hover|active|focus|focus-within|focus-visible|visited|target|popover-open|disabled|enabled|checked|indeterminate|required|optional|valid|invalid|read-only|read-write|placeholder-shown|autofill|-(?:moz|ms|webkit)-[a-z-]+)(?![\w(-])';

    /** The template part markup in place of each reference, as the source rendered it. */
    public static function withParts(string $markup, array $parts): string
    {
        return (string) preg_replace_callback('/<!--\s*wp:template-part\s+(\{.*?\})\s*\/-->/s', static function (array $match) use ($parts): string {
            $attrs = json_decode($match[1], true);
            return $parts[(string) ($attrs['slug'] ?? '')] ?? $match[0];
        }, $markup);
    }

    /** Every start tag outside comments carries its segment and ordinal. */
    public static function marked(string $markup, string $prefix): string
    {
        $count = 0;
        return (string) preg_replace_callback('/<!--.*?-->|<([a-z][a-z0-9-]*)(?=[\s\/>])/is', static function (array $match) use ($prefix, &$count): string {
            if (!isset($match[1])) return $match[0];
            return $match[0] . ' ' . self::MARKER . '="' . $prefix . '-' . $count++ . '"';
        }, $markup);
    }

    /** @param array<string,mixed> $page */
    public static function document(string $markup, array $page): DOMDocument
    {
        $document = HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
        foreach (array('html' => 'root_attributes', 'body' => 'body_attributes') as $tag => $key) {
            $root = $document->getElementsByTagName($tag)->item(0);
            foreach ((array) ($page['document_metadata'][$key] ?? array()) as $name => $value) if ($root instanceof DOMElement) $root->setAttribute((string) $name, (string) $value);
        }
        return $document;
    }

    /** @return array<string,DOMElement> Elements by marker, plus html and body. */
    public static function elements(DOMDocument $document): array
    {
        $elements = array();
        foreach ($document->getElementsByTagName('*') as $element) {
            $marker = $element->getAttribute(self::MARKER);
            $elements['' !== $marker ? $marker : $element->tagName] = $element;
        }
        return $elements;
    }

    /**
     * The page's screen style rules that can match in a static render: rules
     * behind an interaction state or an open popover are dropped, `:only-child`
     * is read as the `:first-child:last-child` it is, a popover's
     * `:not(:popover-open)` matches as it does while no popover is shown, and a
     * pseudo-element rule is read on its host element. Null when a rule stays
     * unreadable.
     *
     * With `$properties` (a pattern of property names) only the rules that
     * declare one are read, and a rule behind a state the static render does
     * not have (`:disabled`, a vendor state) is read without that test under a
     * `state` condition: it may match wherever the rest of it does. With
     * `$states` the rules behind an interaction state or an open popover are
     * read that way too instead of dropped.
     *
     * With `$probed` a state an element takes from its content (any state
     * inside `:has()`, and `:hover`, `:active` and `:focus-within`) is read as
     * the {@see self::PROBE} attribute, so a caller can compare the matches
     * for each place the state can hold.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return list<array<string,mixed>>|null
     */
    public static function rules(array $assets, ?string $properties = null, bool $states = false, bool $probed = false): ?array
    {
        $sheets = array_values(array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)));
        $declaresOne = null === $properties ? null : static fn(array $declarations): bool => array() !== preg_grep($properties, array_map('strtolower', array_column($declarations, 'name')));
        $analysis = (new CssRuleAnalyzer())->analyze($sheets, '', array('*'), 8000000, 100000, 100000, 8, keepRule: $declaresOne);
        if ($analysis['truncated']) return null;
        $rules = array();
        foreach ($analysis['rules'] as $rule) {
            if (self::printOnly($rule['condition'] ?? null)) continue;
            $selector = (string) $rule['selector'];
            $element = true;
            if (1 === preg_match('/^(.*?)(?:::?(?:before|after|first-line|first-letter)|::[a-z-]+(?:\([^()]*\))?)$/is', trim($selector), $host)) {
                $selector = '' === trim($host[1]) ? '*' : $host[1];
                $element = false;
            }
            if (1 === preg_match('/^:host\b/i', $selector)) continue;
            $parsed = $rule['parsed_selector'];
            if ($probed && $selector !== ($probe = self::probed($selector))) {
                $selector = $probe;
                $parsed = array('supported' => false);
                $rule['condition'] = array('kind' => 'state');
            }
            if (!$element || !($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null)) {
                if (!$states && self::outsideArguments($selector, self::STATES)) continue;
                $parsed = CssSelectorMatcher::parse((string) preg_replace(array('/:only-child(?![\w-])/i', '/:only-of-type(?![\w-])/i', '/:not\(\s*:popover-open\s*\)/i'), array(':first-child:last-child', ':first-of-type:last-of-type', ':not([' . self::MARKER . '-popover-open])'), $selector));
                if (null !== $properties && (!($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null))) {
                    $selector = (string) preg_replace(array('/:not\(\s*' . self::STATE . '\s*\)/i', '/' . self::STATE . '/i'), '', $selector, -1, $dropped);
                    if (0 === $dropped) return null;
                    $parsed = CssSelectorMatcher::parse(1 === preg_match('/(?:^|[\s>+~])$/', $selector) ? $selector . '*' : $selector);
                    $rule['condition'] = array('kind' => 'state');
                }
                if (!($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null)) return null;
            }
            $rules[] = array('parsed_selector' => $parsed, 'element' => $element) + $rule;
        }
        return $rules;
    }

    /** The selector with each state an element takes from its content read as the probe attribute. */
    private static function probed(string $selector): string
    {
        $probe = '[' . self::PROBE . ']';
        $selector = (string) preg_replace_callback('/:has(\((?:[^()]++|(?1))*\))/i', static fn(array $has): string => ':has' . preg_replace('/' . self::STATE . '/i', $probe, $has[1]), $selector);
        return (string) preg_replace('/(?<!:not\():(?:hover|active|focus-within)(?![\w(-])/i', ':is(' . $probe . ',:has(' . $probe . '))', $selector);
    }

    /** Whether a pattern occurs outside any parenthesised argument, where it constrains the subject chain itself. */
    private static function outsideArguments(string $selector, string $pattern): bool
    {
        $depth = 0;
        $top = '';
        foreach (str_split($selector) as $character) {
            if (')' === $character) $depth = max(0, $depth - 1);
            $top .= 0 === $depth ? $character : ' ';
            if ('(' === $character) ++$depth;
        }
        return 1 === preg_match($pattern, $top);
    }

    /** @param array<string,mixed>|null $condition */
    private static function printOnly(?array $condition): bool
    {
        if (null === $condition) return false;
        if ('all' === ($condition['kind'] ?? null)) {
            foreach ($condition['conditions'] ?? array() as $part) if (is_array($part) && self::printOnly($part)) return true;
            return false;
        }
        return 'media' === ($condition['kind'] ?? null) && 1 === preg_match('/^\s*(?:only\s+)?print\s*$/i', (string) ($condition['query'] ?? ''));
    }

    /** @param array<string,mixed> $rule @return list<string> */
    public static function matching(CssElementCandidateIndex $candidates, array $rule): array
    {
        $found = array();
        foreach ($candidates->matching($rule['parsed_selector'], true) as $element) $found[] = '' !== $element->getAttribute(self::MARKER) ? $element->getAttribute(self::MARKER) : $element->tagName;
        sort($found);
        return $found;
    }

    /** @param array<string,mixed> $rule */
    public static function matches(DOMElement $element, array $rule): bool
    {
        return CssSelectorMatcher::matches($element, $rule['parsed_selector'], true)['matches'];
    }
}
