<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/**
 * Which rules that make links look like their text (`.rich a{color:inherit}`)
 * can lose their weight, so a link colour chosen in Global Styles reaches the
 * links.
 *
 * WordPress prints that colour as `a:where(:not(.wp-element-button))`, below
 * any class rule. Without weight the rule still beats the browser's blue, but
 * it also loses to every other rule that colours one of its links. It keeps
 * its weight where the documents hold such a link.
 *
 * @internal
 */
final class InheritedLinkColors
{
    private const VALUES = array('inherit', 'unset', 'currentcolor');

    /** Marks the link that stands for those a block renders on the server. */
    private const RENDERED = 'data-blocks-engine-rendered-link';

    private const BUTTON = '/(?:^|\s)(?:wp-element-button|wp-block-button__link)(?:\s|$)/';

    private const STATE = '/(?<!:):(?:hover|focus-visible|focus-within|focus|active|visited|link|any-link)(?![\w-])/i';

    /** @var list<\DOMElement>|null */
    private ?array $links = null;

    /** @var array<string,bool> */
    private array $memo = array();

    /** @param list<string>|null $markups Block markup of every document. */
    public function __construct(private readonly ?array $markups)
    {
    }

    public static function inherits(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), self::VALUES, true);
    }

    /**
     * Whether the rule reaches links alone, and no weaker or equal rule gives
     * one of them another colour.
     *
     * @param list<array{selector:string,value:?string,layered:bool}> $colorRules Every author colour, null for one that is not plain.
     */
    public function yields(string $selector, array $colorRules): bool
    {
        return $this->memo[$selector] ??= $this->decide($selector, $colorRules);
    }

    /** @param list<array{selector:string,value:?string,layered:bool}> $colorRules */
    private function decide(string $selector, array $colorRules): bool
    {
        if (1 !== preg_match('/(?<![\w.#-])a(?![\w-])/i', PresetCascade::subjectCompound($selector)) || 1 === preg_match(self::STATE, $selector)) return false;
        $rule = self::parsed($selector);
        if (null === $rule) return false;
        $links = array();
        foreach ($this->links() as $link) {
            $match = CssSelectorMatcher::matches($link, $rule);
            if (!$match['supported']) return false;
            if (!$match['matches']) continue;
            // A block or button that stands for a link takes its colour elsewhere.
            if ('a' !== $link->tagName || 1 === preg_match(self::BUTTON, $link->getAttribute('class'))) return false;
            $links[$link->hasAttribute(self::RENDERED) ? self::RENDERED : $link->getAttribute('class')][] = $link;
        }
        if (array() === $links) return false;
        $weight = CssSelectorMatcher::specificityCounts($rule);
        $seen = array();
        foreach ($colorRules as $color) {
            if (self::inherits($color['value']) || 1 === preg_match('/!\s*important\s*$/i', (string) $color['value'])) continue;
            // Route copies of a stylesheet repeat its rules.
            $key = self::ungated($color['selector']) . ($color['layered'] ? '@layer' : '');
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $subject = PresetCascade::subjectCompound(self::ungated($color['selector']));
            if (CssStylesheetTransformer::namesPseudoElement($subject)) continue;
            $reachable = array();
            foreach ($links as $class => $group) {
                if (self::RENDERED === $class || self::mayReach($subject, (string) $class)) array_push($reachable, ...$group);
            }
            if (array() === $reachable) continue;
            // A rule that already outranks this one keeps winning.
            $authored = self::parsed($color['selector']);
            if (!$color['layered'] && null !== $authored && array_values(CssSelectorMatcher::specificityCounts($authored)) > array_values($weight)) continue;
            // A state can apply to any link.
            $other = self::parsed((string) preg_replace('/(^|[\s>+~])$/', '$1*', (string) preg_replace(self::STATE, '', $color['selector'])));
            if (null === $other) return false;
            foreach ($reachable as $link) {
                // WordPress adds classes to a rendered link that no document shows.
                if ($link->hasAttribute(self::RENDERED)) return false;
                $match = CssSelectorMatcher::matches($link, $other);
                if (!$match['supported'] || $match['matches']) return false;
            }
        }
        return true;
    }

    /** Whether a subject compound could select a link with these classes, by its tag and classes alone. */
    private static function mayReach(string $subject, string $class): bool
    {
        $classes = array_flip(preg_split('/\s+/', $class) ?: array());
        foreach (PresetThemeStyles::subjectArms($subject) as $arm) {
            if (1 === preg_match(PresetCascade::TYPE_SELECTOR, $arm, $type) && 'a' !== strtolower($type[1])) continue;
            if (array() === array_diff_key(array_flip(PresetThemeStyles::requiredSubjectClasses($arm)), $classes)) return true;
        }
        return false;
    }

    /** @return list<\DOMElement> Links, the blocks that stand for one, and one link per server-rendered block. */
    private function links(): array
    {
        if (null !== $this->links) return $this->links;
        $this->links = array();
        foreach ($this->markups ?? array() as $markup) {
            $html = '';
            $offset = 0;
            foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
                if (!$token['self_closing']) continue;
                $attributes = json_decode($token['attributes'], true);
                $class = 'wp-block-' . str_replace('/', '-', $token['name']) . ' ' . (is_array($attributes) && is_string($attributes['className'] ?? null) ? $attributes['className'] : '');
                $html .= substr($markup, $offset, $token['offset'] - $offset) . '<div class="' . htmlspecialchars($class, ENT_QUOTES) . '"><a ' . self::RENDERED . '=""></a></div>';
                $offset = $token['offset'] + strlen($token['token']);
            }
            $html .= substr($markup, $offset);
            $elements = (new \DOMXPath(HtmlSerialization::parseFragment($html)))->query('//a | //*[contains(concat(" ", @class, " "), " ' . EngineMarker::SUBJECT_TAG_PREFIX . 'a ")]');
            foreach ($elements ?: array() as $element) if ($element instanceof \DOMElement) $this->links[] = $element;
        }
        return $this->links;
    }

    /** @return array<string,mixed>|null */
    private static function parsed(string $selector): ?array
    {
        $parsed = CssSelectorMatcher::parse(self::ungated($selector));
        return ($parsed['supported'] ?? false) ? $parsed : null;
    }

    /** The arm without the zero-weight gates that name the documents it applies to. */
    private static function ungated(string $selector): string
    {
        return DocumentRootContext::withoutRouteGates(EngineMarker::withoutDeviceDocumentGate($selector));
    }
}
