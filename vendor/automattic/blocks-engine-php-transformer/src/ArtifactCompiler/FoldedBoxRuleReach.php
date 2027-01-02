<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use DOMDocument;
use DOMElement;

/**
 * Keeps the rules a folded box must not take off it in every copy of a stylesheet.
 *
 * A wrapper that folds into its child may bring a rule the child must not
 * follow: the child then carries a marker, and the projection spares what
 * carries it (`.column:where(:not(.marker)){display:flex}`). Every page and
 * every shared part is projected on its own, though, and only those that hold
 * the box know the marker. The copies of the shared parts are in every page's
 * stylesheet, where a rule without the exception would reach the box after all
 * (#11030). So they get the exceptions all others know, and a page gets those
 * of the shared parts it shows. Another page's are not loaded there.
 *
 * A page names an element in its rules by a compiled class and a shared part
 * by the author's, so the same rule reads differently in each. The projection
 * that holds the box names the rule as the author's selector is written in the
 * others. Where a copy has no such selector, what counts is whether one can
 * select the box and that projection does not let it. It has every rule of the
 * box, so an exception too many takes nothing from it.
 */
final class FoldedBoxRuleReach
{
    /** Projection field: by marker, the properties kept off what carries it (null: every one, inside it, with the classes and ids it took over), and the selectors that bring them. */
    public const FIELD = 'folded_box_rules';

    private const EXCEPTION = '/:where\(:not\((\.[\w-]+(?:,\.[\w-]+)*)\)\)$/';
    private const CLASS_NAME = '/\.((?:[\w-]|[^\x00-\x7f]|\\\\.)+)/';
    /** The picture in a figure, which takes the sizes of the figure's rules. */
    private const PICTURE = '/(?:\.wp-block-image)?\s*>\s*(?:a\s*>\s*)?img$/';
    /** What an element matches by where it stands, which its start tag alone does not tell. */
    private const POSITION = '/:(?:first|last|only)-(?:child|of-type)(?![\w-])|:nth-[\w-]+\([^()]*\)|:empty(?![\w-])/i';

    /** @var array<string, array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>, shared: bool, css: string}>> By stylesheet path and marker, with the copy that knows it. */
    private array $markers = array();
    /** @var array<string, list<DOMElement>> The elements carrying each marker, alone. */
    private array $carriers = array();
    /** @var array<string, bool> */
    private array $selects = array();
    /** @var array<string, array<string, bool>> By the copy that knows a box, {@see self::isFollowed()}. */
    private array $followed = array();
    /** @var array<string, string> */
    private array $reconciled = array();
    private readonly CssStylesheetTransformer $transformer;

    /**
     * @param array<int, array<string, mixed>> $projections
     * @param array<array-key, string> $markups Every block markup that may hold a folded box.
     */
    public function __construct(array $projections, private readonly array $markups)
    {
        $this->transformer = new CssStylesheetTransformer();
        foreach ($projections as $projection) {
            if (! is_array($projection[self::FIELD] ?? null) || ! is_string($projection['path'] ?? null) || ! is_string($projection['content'] ?? null)) continue;
            foreach ($projection[self::FIELD] as $marker => $rule) {
                $known = $this->markers[$projection['path']][$marker] ?? null;
                if (null === $known || (! $known['shared'] && self::isShared($projection))) $this->markers[$projection['path']][$marker] = $rule + array('shared' => self::isShared($projection), 'css' => $projection['content']);
            }
        }
    }

    /**
     * The projection with the exceptions it needs of the others.
     *
     * @param array<string, mixed> $projection
     * @return array<string, mixed>
     */
    public function reconciled(array $projection): array
    {
        $path = $projection['path'] ?? null;
        if (! is_string($path) || ! isset($this->markers[$path]) || ! is_string($projection['content'] ?? null)) return $projection;
        $lacking = array_diff_key($this->markers[$path], is_array($projection[self::FIELD] ?? null) ? $projection[self::FIELD] : array());
        if (! self::isShared($projection)) $lacking = array_filter($lacking, static fn (array $rule): bool => $rule['shared']);
        if (array() === $lacking) return $projection;
        $key = $path . "\0" . implode(',', array_keys($lacking)) . "\0" . hash('xxh128', $projection['content']);
        $projection['content'] = $this->reconciled[$key] ??= $this->withExceptions($projection['content'], $lacking, $this->search($projection['content'], $lacking));
        return $projection;
    }

    /** @param array<string, mixed> $projection */
    private static function isShared(array $projection): bool
    {
        return '' === (string) ($projection['owner'] ?? '');
    }

    /**
     * What to look for in the copy: the selectors it has of the rules, by
     * property with their markers ('' for what is spared inside a box), and for
     * those it does not have as they are, the markers by what they call the box.
     *
     * @param array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>, shared: bool, css: string}> $lacking
     * @return array{properties: string, selectors: array<string, array<string, array<string, true>>>, named: array<string, array<string, true>>}
     */
    private function search(string $css, array $lacking): array
    {
        $properties = $selectors = $named = $has = array();
        foreach ($lacking as $marker => $rule) {
            $properties += array_fill_keys($rule['properties'] ?? array('[\w-]+'), true);
            foreach ($rule['selectors'] as $selector => $keptOff) {
                if ($has[$selector] ??= self::states($css, (string) $selector, array())) {
                    foreach ($keptOff ?: array('') as $property) $selectors[$selector][$property][$marker] = true;
                    continue;
                }
                // Written another way, it still names the box as the author does.
                foreach ($this->names((string) $selector, null === $rule['properties']) as $name) $named[$name][$marker] = true;
            }
        }
        return array('properties' => '/(?<![\w-])(?:' . implode('|', array_keys($properties)) . ')\s*:/i', 'selectors' => $selectors, 'named' => $named);
    }

    /** @return list<string> The classes the selector names its subject by, or what is around it, without those that only add weight. */
    private function names(string $selector, bool $around): array
    {
        $tokens = CssSelectorTokenizer::tokenize(trim(substr($selector, 0, strlen($selector) - strlen(self::picture($selector)))));
        $compounds = $tokens['supported'] ? $tokens['compounds'] : array($selector);
        preg_match_all(self::CLASS_NAME, implode(' ', $around ? array_slice($compounds, 0, -1) : array_slice($compounds, -1)), $names);
        return array_values(array_filter($names[1], static fn (string $name): bool => ! str_starts_with($name, 'be-')));
    }

    /**
     * @param array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>, shared: bool, css: string}> $lacking
     * @param array{properties: string, selectors: array<string, array<string, array<string, true>>>, named: array<string, array<string, true>>} $search
     */
    private function withExceptions(string $css, array $lacking, array $search): string
    {
        if (array() === $search['selectors'] && array() === $search['named']) return $css;
        $changed = false;
        $reconciled = $this->transformer->transformStyleRules($css, function (string $prelude, string $body) use ($lacking, $search, &$changed): string {
            $rule = $prelude . '{' . $body . '}';
            if (1 !== preg_match($search['properties'], $body) || str_contains($body, '{')) return $rule;
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
            $known = array();
            foreach ($selectors as $index => $selector) {
                $text = self::withoutException(trim($selector))[0];
                if (isset($search['selectors'][$text])) $known[$index] = $search['selectors'][$text];
            }
            $markers = array();
            if (array() !== $search['named'] && preg_match_all(self::CLASS_NAME, $prelude, $names)) {
                foreach (array_intersect_key($search['named'], array_flip($names[1])) as $named) $markers += $named;
            }
            if (array() === $known && array() === $markers) return $rule;
            $spared = $this->sparing($selectors, $body, $known, array_intersect_key($lacking, $markers), $lacking);
            $changed = $changed || null !== $spared;
            return $spared ?? $rule;
        });
        return $changed ? $reconciled : $css;
    }

    /**
     * The rule split as the projection with the box splits it, or null when it selects none.
     *
     * @param list<string> $selectors
     * @param array<int, array<string, array<string, true>>> $known By selector, the markers by property.
     * @param array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>, shared: bool, css: string}> $possible The markers a selector may bring a property kept off them.
     * @param array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>, shared: bool, css: string}> $lacking
     */
    private function sparing(array $selectors, string $body, array $known, array $possible, array $lacking): ?string
    {
        $kept = array();
        $spared = array();
        foreach (CssValueSplitter::splitTopLevel($body, array(';')) as $declaration) {
            if ('' === trim($declaration)) continue;
            $properties = array_map(static fn (int|string $property): string => strtolower((string) $property), array_keys(SourceDeclarations::parse($declaration)));
            $arms = array();
            foreach ($selectors as $index => $selector) {
                $markers = array();
                foreach (isset($known[$index]) ? $properties : array() as $property) $markers += $known[$index][$property] ?? array();
                $inside = $known[$index][''] ?? array();
                foreach ($possible as $marker => $rule) {
                    if (isset($markers[$marker]) || isset($inside[$marker])) continue;
                    $keptOff = null === $rule['properties'] ? $properties : array_intersect($properties, $rule['properties']);
                    if (array() === $keptOff || (null !== $rule['properties'] && ! ($this->selects[$marker . $selector] ??= $this->maySelect($selector, $marker))) || $this->isFollowed($rule['css'], trim($selector), $keptOff)) continue;
                    if (null === $rule['properties']) $inside[$marker] = true;
                    else $markers[$marker] = true;
                }
                if (array() !== $inside) $selector = AuthorSelectorProjectionState::sparingSelector($selector, array_map(static fn (array $rule): array => $rule['tokens'], array_intersect_key($lacking, $inside))) ?? $selector;
                $arms[] = array() === $markers ? $selector : self::excepting($selector, array_map('strval', array_keys($markers)));
            }
            if ($arms === $selectors) $kept[] = $declaration;
            else $spared[implode(',', $arms)][] = $declaration;
        }
        if (array() === $spared) return null;
        $css = array() === $kept ? '' : implode(',', $selectors) . '{' . implode(';', $kept) . '}';
        foreach ($spared as $arms => $declarations) $css .= $arms . '{' . implode(';', $declarations) . '}';
        return $css;
    }

    /**
     * Whether the copy that knows the box has the selector without an
     * exception too, for one of the properties: then the box follows it.
     *
     * @param array<array-key, string> $properties
     */
    private function isFollowed(string $css, string $selector, array $properties): bool
    {
        return $this->followed[$css][implode(',', $properties) . ' ' . $selector] ??= self::states($css, $selector, $properties);
    }

    /**
     * Whether a rule of the stylesheet has the selector, just so, and one of the properties, when given.
     *
     * @param array<array-key, string> $properties
     */
    private static function states(string $css, string $selector, array $properties): bool
    {
        $declares = '/(?<![\w-])(?:' . implode('|', array_map(static fn (string $property): string => preg_quote($property, '/'), $properties)) . ')\s*:/i';
        $length = strlen($selector);
        for ($offset = 0; false !== ($start = strpos($css, $selector, $offset)); $offset = $start + $length) {
            for ($before = $start - 1; $before >= 0 && ctype_space($css[$before]); --$before);
            if ($before >= 0 && ! str_contains('{},;/', $css[$before])) continue;
            $after = $start + $length + strspn($css, " \t\r\n\f", $start + $length);
            if (! in_array($css[$after] ?? '', array(',', '{'), true)) continue;
            $open = strpos($css, '{', $after);
            if (false !== $open && (array() === $properties || 1 === preg_match($declares, substr($css, $open, (strpos($css, '}', $open) ?: strlen($css)) - $open)))) return true;
        }
        return false;
    }

    /**
     * The selector without what carries the markers, in the exception it may have already.
     *
     * @param list<string> $markers
     */
    private static function excepting(string $selector, array $markers): string
    {
        $picture = self::picture($selector);
        [$selector, $excepted] = self::withoutException(rtrim(substr($selector, 0, strlen($selector) - strlen($picture))));
        $markers = array_values(array_unique(array(...$excepted, ...$markers)));
        sort($markers, SORT_STRING);
        return $selector . AuthorSelectorProjectionState::restatedExclusionGuard($markers) . $picture;
    }

    /** @return array{0: string, 1: list<string>} The selector, and the markers its subject may not carry. */
    private static function withoutException(string $selector): array
    {
        if (! str_ends_with($selector, '))') || 1 !== preg_match(self::EXCEPTION, $selector, $exception)) return array($selector, array());
        return array(substr($selector, 0, -strlen($exception[0])), explode(',.', substr($exception[1], 1)));
    }

    private static function picture(string $selector): string
    {
        return 1 === preg_match(self::PICTURE, $selector, $picture) ? $picture[0] : '';
    }

    /** Whether the selector's subject can be an element carrying the marker, or the picture in one, whatever stands around it and whatever its state. */
    private function maySelect(string $selector, string $marker): bool
    {
        $tokens = CssSelectorTokenizer::tokenize(trim(substr($selector, 0, strlen($selector) - strlen(self::picture($selector)))));
        $subject = $tokens['supported'] ? (string) end($tokens['compounds']) : '';
        if ('' === $subject || null !== CssStylesheetTransformer::pseudoElementOffset($subject)) return false;
        $subject = (string) preg_replace(array(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, self::POSITION), '', $subject);
        $parsed = CssSelectorMatcher::parse('' === $subject ? '*' : $subject);
        foreach ($this->carriers($marker) as $carrier) {
            $match = CssSelectorMatcher::matches($carrier, $parsed);
            if (! $match['supported'] || $match['matches']) return true;
        }
        return false;
    }

    /** @return list<DOMElement> */
    private function carriers(string $marker): array
    {
        if (isset($this->carriers[$marker])) return $this->carriers[$marker];
        $document = new DOMDocument();
        $carriers = array();
        foreach ($this->markups as $markup) {
            if (! str_contains($markup, $marker)) continue;
            preg_match_all('/<([a-z][\w-]*)\s[^<>]*?(?<=\s)class="([^"]*(?<![\w-])' . preg_quote($marker, '/') . '(?![\w-])[^"]*)"[^<>]*>/i', $markup, $tags, PREG_SET_ORDER);
            foreach ($tags as [$tag, $name, $class]) {
                $id = 1 === preg_match('/\sid="([^"]*)"/', $tag, $match) ? $match[1] : '';
                if (isset($carriers[$name . ' ' . $class . ' ' . $id])) continue;
                $carrier = $document->createElement(strtolower($name));
                $carrier->setAttribute('class', $class);
                if ('' !== $id) $carrier->setAttribute('id', $id);
                $carriers[$name . ' ' . $class . ' ' . $id] = $carrier;
            }
        }
        return $this->carriers[$marker] = array_values($carriers);
    }
}
