<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

use function in_array;
use function is_array;
use function strlen;

/** Resolves source presentation for native media-text blocks. */
final class MediaTextPresentationResolver
{
    /** @var array<string, array{property: string, value: string, important: bool}> */
    private array $mediaTextDeclarationNormalizationCache = array();

    /** @param Closure(DOMElement, array, array, bool): array<string, mixed> $resolvedPresentationAttributes */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StylesheetRuleAnalyzer $stylesheetRuleAnalyzer,
        private readonly Closure $resolvedPresentationAttributes
    ) {}

    /**
     * Preserve inline-only geometry entirely in the generated carrier because
     * core/media-text cannot serialize arbitrary wrapper geometry inline.
     *
     * @return array<string, mixed>
     */
    public function mediaTextPresentationAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        return ($this->resolvedPresentationAttributes)($element, $excludedGeometryProperties, array(), true);
    }

    /**
     * Resolve media-text gate declarations without flattening CSS importance or
     * shorthand/longhand order or layer priority. Inline declarations outrank
     * matched stylesheet declarations at equal importance.
     *
     * @return array<string, string>
     */
    private function mediaTextPresentationDeclarations(DOMElement $element): array
    {
        $cascade = array();
        $sequence = 0;
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            foreach ($rule['mediaTextDeclarations'] ?? array() as $entry) {
                $this->applyMediaTextCascadeDeclaration(
                    $cascade,
                    $entry['property'],
                    $entry['value'] . ($entry['important'] ? ' !important' : ''),
                    false,
                    $rule['mediaTextSpecificity'] ?? array( 0, 0, 0 ),
                    ++$sequence,
                    $rule['layerRank'] ?? null
                );
            }
        }

        foreach ($this->mediaTextInlineDeclarationEntries(SourceDom::attr($element, 'style')) as $entry) {
            $this->applyMediaTextCascadeDeclaration(
                $cascade,
                $entry['property'],
                $entry['value'] . ($entry['important'] ? ' !important' : ''),
                true,
                array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ),
                ++$sequence
            );
        }

        $declarations = array();
        foreach ($cascade as $property => $entry) {
            if ("\0all" !== $property) {
                $declarations[$property] = $entry['value'] . ($entry['important'] ? ' !important' : '');
            }
        }

        return $declarations;
    }

    /**
     * @param array<string, array{value: string, important: bool, inline: bool, specificity: array{int, int, int}, sequence: int, layer: int|null}> $cascade
     * @param array{int, int, int} $specificity
     */
    public function applyMediaTextCascadeDeclaration(
        array &$cascade,
        string $property,
        string $rawValue,
        bool $inline,
        array $specificity,
        int $sequence,
        ?int $layer = null
    ): void {
        // Length-prefixed, so the pair stays unambiguous without serialize().
        $cacheKey = strlen($property) . ':' . $property . $rawValue;
        if (! isset($this->mediaTextDeclarationNormalizationCache[$cacheKey])) {
            $normalizedProperty = str_starts_with($property, '--') ? $property : strtolower($property);
            $important = 1 === preg_match('/\s*!\s*important\s*$/i', $rawValue);
            $value = trim(preg_replace('/\s*!\s*important\s*$/i', '', $rawValue) ?? $rawValue);

            if ('flex-flow' === $normalizedProperty) {
                $normalizedProperty = 'flex-direction';
                // A var() flow is statically unresolvable — keep it verbatim so the
                // strict gate declines on it instead of defaulting to row.
                if (1 !== preg_match('/var\s*\(/i', $value)) {
                    $flowDirection = null;
                    foreach (CssValueSplitter::splitTopLevelWhitespace(strtolower($value)) as $component) {
                        if (in_array($component, array('row', 'row-reverse', 'column', 'column-reverse'), true)) {
                            $flowDirection = $component;
                            break;
                        }
                    }
                    $value = $flowDirection ?? (in_array(strtolower($value), array('inherit', 'unset', 'revert', 'revert-layer'), true) ? strtolower($value) : 'row');
                }
            }

            // The strict gates only read the grow factor of the `flex` shorthand;
            // folding it into `flex-grow` lets source order decide between them.
            if ('flex' === $normalizedProperty) {
                $normalizedProperty = 'flex-grow';
                $value = $this->flexShorthandGrowFactor($value);
            }
            $this->mediaTextDeclarationNormalizationCache[$cacheKey] = array(
                'property' => $normalizedProperty,
                'value' => $value,
                'important' => $important,
            );
        }
        $normalized = $this->mediaTextDeclarationNormalizationCache[$cacheKey];
        $property = $normalized['property'];
        $value = $normalized['value'];
        $important = $normalized['important'];
        if ('' === $property || '' === $value) {
            return;
        }

        $incoming = array( 'important' => $important, 'inline' => $inline, 'specificity' => $specificity, 'sequence' => $sequence, 'layer' => $layer );
        $resetsAll = 'all' === $property && SourceDeclarations::isAllReset($value);
        // `all:unset|initial|revert` resets every longhand except custom
        // properties, direction and unicode-bidi. A winning reset removes the
        // weaker declarations and keeps blocking weaker later ones; the keyword
        // itself is never serialized.
        $resetExempt = str_starts_with($property, '--') || in_array($property, array( 'direction', 'unicode-bidi' ), true);
        if ( ! $resetsAll && ! $resetExempt && isset($cascade["\0all"]) && StyleResolver::mediaTextCascadeEntryOutranks($cascade["\0all"], $incoming) ) {
            return;
        }
        $current = $resetsAll ? ( $cascade["\0all"] ?? null ) : ( $cascade[$property] ?? null );
        if (is_array($current) && StyleResolver::mediaTextCascadeEntryOutranks($current, $incoming)) {
            return;
        }
        if ($resetsAll) {
            foreach ( $cascade as $existing => $entry ) {
                if ( "\0all" !== $existing && ! str_starts_with((string) $existing, '--') && ! in_array($existing, array( 'direction', 'unicode-bidi' ), true) && ! StyleResolver::mediaTextCascadeEntryOutranks($entry, $incoming) ) {
                    unset($cascade[$existing]);
                }
            }
            $cascade["\0all"] = $incoming + array( 'value' => $value );
            return;
        }

        // Shorthands reset their entire family, just as `all` does above.
        // Keep stronger descendants, but serialize them after the shorthand.
        $longhands = SourceDeclarations::WHITE_SPACE_SHORTHAND_LONGHANDS[$property] ?? StyleResolver::BOX_SHORTHAND_LONGHANDS[$property] ?? array();
        $strongerLonghands = array();
        foreach (self::shorthandsOf($property) as $shorthand) {
            if (isset($cascade[$shorthand]) && StyleResolver::mediaTextCascadeEntryOutranks($cascade[$shorthand], $incoming)) {
                return;
            }
        }
        if (array() !== $longhands) {
            foreach ($cascade as $existing => $entry) {
                if (in_array($existing, $longhands, true)) {
                    if (StyleResolver::mediaTextCascadeEntryOutranks($entry, $incoming)) {
                        $strongerLonghands[$existing] = $entry;
                    }
                    unset($cascade[$existing]);
                }
            }
        }
        // Replacing a key must also replace its serialization position.
        unset($cascade[$property]);
        $cascade[$property] = array(
            'value' => $value,
            'important' => $important,
            'inline' => $inline,
            'specificity' => $specificity,
            'sequence' => $sequence,
            'layer' => $layer,
        );
        // Preserve relative order among surviving descendants (including nested
        // border shorthands), rather than the order of the family map.
        $cascade += $strongerLonghands;
    }

    /** @var array<string, list<string>>|null Shorthands, from both families below, keyed by each longhand they reset. */
    private static ?array $shorthandsByLonghand = null;

    /** @return list<string> */
    private static function shorthandsOf(string $longhand): array
    {
        if (null === self::$shorthandsByLonghand) {
            self::$shorthandsByLonghand = array();
            foreach (SourceDeclarations::WHITE_SPACE_SHORTHAND_LONGHANDS + StyleResolver::BOX_SHORTHAND_LONGHANDS as $shorthand => $longhands) {
                foreach ($longhands as $member) {
                    self::$shorthandsByLonghand[$member][] = $shorthand;
                }
            }
        }

        return self::$shorthandsByLonghand[$longhand] ?? array();
    }

    /**
     * Grow factor of a `flex` shorthand value: `none` is 0, `auto` and a
     * basis-only value (`flex: 30px`) are 1, otherwise the first unitless
     * number (`flex: 30px 2` grows by 2). var() and CSS-wide keywords stay
     * verbatim for the gates to inspect.
     */
    private function flexShorthandGrowFactor(string $value): string
    {
        $value = strtolower($value);
        if (1 === preg_match('/var\s*\(/i', $value) || in_array($value, array('inherit', 'initial', 'revert', 'revert-layer', 'unset'), true)) {
            return $value;
        }
        if ('none' === $value) {
            return '0';
        }

        foreach (CssValueSplitter::splitTopLevelWhitespace($value) as $component) {
            if (is_numeric($component)) {
                return $component;
            }
        }

        return '1';
    }

    /**
     * @return list<array{property: string, value: string, important: bool}>
     */
    public function mediaTextInlineDeclarationEntries(string $style): array
    {
        $entries = array();
        foreach (CssRuleAnalyzer::declarationList($style) as ['name' => $property, 'value' => $rawValue]) {
            $important = 1 === preg_match('/\s*!\s*important\s*$/i', $rawValue);
            $value = trim(preg_replace('/\s*!\s*important\s*$/i', '', $rawValue) ?? $rawValue);
            $value = preg_replace('/\s+/', ' ', $value) ?? $value;
            if ('' === $property
                || '' === $value
                || array() === SourceDeclarations::parse($property . ':' . $value)
                || ! $this->isValidMediaTextDeclarationValue($property, $value)
            ) {
                continue;
            }

            $entries[] = array(
                'property' => $property,
                'value' => $value,
                'important' => $important,
            );
        }

        return $entries;
    }

    private function isValidMediaTextDeclarationValue(string $property, string $rawValue): bool
    {
        if (str_starts_with($property, '--')) {
            return true;
        }

        $value = strtolower(trim($rawValue));
        if (in_array($value, array('inherit', 'initial', 'revert', 'revert-layer', 'unset'), true)) {
            return true;
        }

        // var() values are valid CSS everywhere but statically unresolvable.
        // They must SURVIVE into the cascade so the strict gates can fail
        // closed on them — dropping them here makes the gate read "absent"
        // and convert with the default layout.
        if (1 === preg_match('/var\s*\(/i', $value)) {
            return true;
        }

        return CssValueInspector::isValidMediaTextLayoutValue($property, $value);
    }

    /**
     * Resolve full authored layout style for media-text strict gates, including
     * low-value direct children that general presentation resolution skips.
     */
    public function mediaTextPresentationStyle(DOMElement $element): string
    {
        $cache = $this->session->presentationResolutionCache();
        $cacheKey = $cache->elementKey($element);
        if ( isset($cache->mediaTextStyles[$cacheKey]) ) {
            return $cache->mediaTextStyles[$cacheKey];
        }

        $cache->mediaTextStyles[$cacheKey] = $this->stylesheetRuleAnalyzer->cssDeclarationString($this->mediaTextPresentationDeclarations($element));

        return $cache->mediaTextStyles[$cacheKey];
    }
}
