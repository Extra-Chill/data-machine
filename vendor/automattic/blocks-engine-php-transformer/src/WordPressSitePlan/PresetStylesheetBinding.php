<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/** Rewrites retained stylesheet rules to read editable WordPress presets. @internal */
final class PresetStylesheetBinding
{
    /** Set by bindColorTokens() when it derived a near shade (nearShadeColor()). */
    private bool $derivedNearShade = false;
    /**
     * Near-shade derivations of the rule being bound. They are emitted under
     * RELATIVE_COLOR_SUPPORTS after the declarations that keep the literal.
     *
     * @var list<string>
     */
    private array $derivedDeclarations = array();
    /**
     * A near-shade derivation reads a preset through var(), so a browser
     * without relative colours would accept it at parse time and compute it
     * as `unset`; a later declaration in the same block could never fall
     * back to the literal. The feature query keeps the literal for them.
     */
    private const RELATIVE_COLOR_SUPPORTS = '@supports (color:rgb(from red r g b))';

    public function __construct(
        private readonly DesignSystem $system,
        private readonly PresetValues $values,
        private readonly PresetCascade $cascade,
        private readonly PresetButtonStyles $buttons,
        private readonly PresetBindingTally $tally,
    ) {
    }

    public function bindStylesheetRules(CssStylesheetTransformer $transformer, string $css): string
    {
        return $transformer->transformStyleRules($css, function (string $prelude, string $body) use ($transformer): string {
            // Only projected button-link rules yield to the element. Variants
            // keep their selectors and the specificity fix from #3188.
            if (isset($this->system->elements['button']['padding']) && str_contains($prelude, '.wp-block-button__link')
                && array() === array_filter(CssValueSplitter::splitTopLevel($prelude, array(',')), static fn(string $arm): bool => !str_contains($arm, '.wp-block-button__link'))
                && !preg_match('/:(?:hover|focus|active|disabled)|!important|\{/i', $prelude . $body)) {
                [$shared, $kept] = $this->buttons->partitionButtonDeclarations($body);
                $body = implode(';', $kept);
            }
            if (null !== ($slug = $this->system->buttonVariationSlug()) && str_contains($prelude, '.wp-block-button__link') && !preg_match('/:(?:hover|focus|active|disabled)|!important|\{/i', $prelude . $body)
                && array() === array_filter(CssValueSplitter::splitTopLevel($prelude, array(',')), static fn(string $arm): bool => !str_contains($arm, '.wp-block-button__link'))) {
                [$shared, $kept] = $this->buttons->partitionButtonDeclarations($body);
                if (array() !== $shared) {
                    // Keep off-look controls unchanged, but let the registered
                    // variation beat both author rules and wp-element-button.
                    $excluded = implode(',', array_map(static fn(string $arm): string => trim($arm) . ':not(:where(.is-style-' . $slug . ' *))', CssValueSplitter::splitTopLevel($prelude, array(','))));
                    return $this->boundRule($transformer, $prelude, implode(';', $kept)) . $this->boundRule($transformer, $excluded, implode(';', $shared));
                }
            }
            return $this->boundRule($transformer, $prelude, $body, self::rootSelector($prelude), $prelude);
        });
    }

    /**
     * The bound rule, followed by a feature-queried copy of its selector
     * carrying any near-shade derivations: `.note{color:#151515}` becomes
     * `.note{color:#151515}@supports (color:rgb(from red r g b)){.note{color:rgb(from var(--wp--preset--color--contrast) calc(r + 4) calc(g + 4) calc(b + 4))}}`.
     * The copy directly follows the rule with the same selector and
     * importance, so it wins exactly where the literal would have.
     */
    private function boundRule(CssStylesheetTransformer $transformer, string $prelude, string $body, bool $rootSelector = false, string $selector = ''): string
    {
        $this->derivedDeclarations = array();
        $rule = $prelude . '{' . $this->bindRuleBody($transformer, $body, $rootSelector, $selector) . '}';
        $derived = $this->derivedDeclarations;
        $this->derivedDeclarations = array();
        return array() === $derived ? $rule : $rule . self::RELATIVE_COLOR_SUPPORTS . '{' . $prelude . '{' . implode(';', $derived) . '}}';
    }

    private function bindRuleBody(CssStylesheetTransformer $transformer, string $body, bool $rootSelector = false, string $selector = ''): string
    {
        $result = '';
        $restateBackground = false;
        foreach ($transformer->splitStyleRuleBody($body) as $part) {
            if (!isset($part['declarations'])) {
                $nested = '' === $part['at_rule'] || in_array($part['at_rule'], array('media', 'supports', 'container', 'layer', 'scope'), true);
                $outer = $this->derivedDeclarations;
                $this->derivedDeclarations = array();
                $inner = $nested ? $this->bindRuleBody($transformer, $part['body'], $rootSelector) : $part['body'];
                // A nested rule's derivations stay nested in it: bare
                // declarations in a nested feature query apply to its selector.
                if (array() !== $this->derivedDeclarations) $inner = rtrim($inner) . ('' === trim($inner) || preg_match('/[;}]\s*$/', $inner) ? '' : ';') . self::RELATIVE_COLOR_SUPPORTS . '{' . implode(';', $this->derivedDeclarations) . '}';
                $this->derivedDeclarations = $outer;
                $result .= $part['prelude'] . '{' . $inner . '}';
                continue;
            }
            $declarations = $part['declarations'];
            $changed = false;
            $rewritten = array();
            foreach (CssValueSplitter::splitTopLevel($declarations, array(';')) as $declaration) {
                $derivedCount = count($this->derivedDeclarations);
                $bound = $this->bindDeclaration($declaration, $rootSelector, $selector);
                // Only source bytes are projected. Newly emitted preset reads
                // must keep WordPress's namespace so Global Styles owns them.
                $bound = $bound === $declaration ? self::sourcePresets($declaration) : $bound;
                $hasDerivation = count($this->derivedDeclarations) !== $derivedCount;
                if ($restateBackground || $hasDerivation) {
                    [$name, $value] = array_pad(explode(':', CssSyntaxScanner::withoutComments($declaration), 2), 2, '');
                    $property = strtolower(trim($name));
                    // A derived shorthand can contain gradient stops, not just
                    // background-color. Replay later background declarations in
                    // order so its resets don't win over the source overrides.
                    if ($hasDerivation && 'background' === $property) $restateBackground = true;
                    if ($restateBackground && !$hasDerivation) {
                        if ('background' === $property || (str_starts_with($property, 'background-') && 'background-blend-mode' !== $property)) {
                            $this->derivedDeclarations[] = $bound;
                        } elseif ('all' === $property && preg_match('/^\s*(?:initial|inherit|unset|revert(?:-layer)?)(?:\s*!\s*important)?\s*$/i', $value)) {
                            // Replay an all reset only for the background longhands.
                            $this->derivedDeclarations[] = 'background:' . $value;
                        }
                    }
                }
                $changed = $changed || $bound !== $declaration;
                $rewritten[] = $bound;
            }
            // An untouched run keeps its source bytes.
            $result .= $changed ? implode(';', $rewritten) . (str_ends_with(rtrim($declarations), ';') ? ';' : '') : $declarations;
        }
        return $result;
    }

    /**
     * Class-list evidence can prove a class-only selector's colour even when
     * scoped custom properties cannot resolve globally. Context, state and
     * attribute selectors cannot be reconstructed from class lists, so abstain.
     *
     * Every matching class list must supply the same exact palette token.
     */
    private function observedSelectorColorSlug(string $selector, string $property): ?string
    {
        $arms = CssStylesheetTransformer::splitSelectorList($selector);
        if (null === $arms || array() === $arms) return null;
        $slug = null;
        foreach ($arms as $arm) {
            // Projection excludes generated roles, and a body class
            // restatement excludes the body (PresetThemeStyles::yieldBodyRestatement()),
            // without changing what the remaining elements observed.
            $arm = preg_replace('/(?::not\(:where\((?:\.blocks-engine-role-control|body)\)\))+$/', '', trim($arm)) ?? $arm;
            if (!preg_match('/^(?:\.[a-zA-Z_][a-zA-Z0-9_-]*)+$/', $arm)) return null;
            $classes = explode('.', substr($arm, 1));
            $matched = false;
            foreach ($this->cascade->classStyles as $key => $properties) {
                if (array() !== array_diff($classes, explode(' ', $key))) continue;
                $matched = true;
                $observed = $this->values->matchBindingPresetSlug('color', null, $properties[$property] ?? null);
                // This fallback is still a stylesheet binding, not a block
                // attribute. Scoped variables must obey the same palette
                // boundary as directly resolved declarations.
                if (null !== $observed) {
                    foreach ($this->system->colors as $color) {
                        if ($color['slug'] === $observed && null === $this->system->stylesheetColorSlug($color['color'])) return null;
                    }
                }
                if (null === $observed || (null !== $slug && $slug !== $observed)) return null;
                $slug = $observed;
            }
            if (!$matched) return null;
        }
        return $slug;
    }

    /** Keep source preset definitions and unbound reads out of core's namespace. */
    private static function sourcePresets(string $css): string
    {
        // Possessive runs keep PCRE from recursing per character, so a large
        // quoted value such as an SVG data URL is skipped instead of failing.
        return preg_replace_callback(
            '~/\*.*?\*/|"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'|--wp--preset--[a-zA-Z0-9_-]+~s',
            static fn(array $match): string => str_starts_with($match[0], '--wp--preset--')
                ? '--be--source--preset--' . substr($match[0], strlen('--wp--preset--')) : $match[0],
            $css
        ) ?? $css;
    }

    private function bindDeclaration(string $declaration, bool $rootSelector = false, string $selector = ''): string
    {
        $parts = explode(':', $declaration, 2);
        if (2 !== count($parts)) return $declaration;
        $property = strtolower(trim($parts[0]));
        $value = trim($parts[1]);
        $important = '';
        if (1 === preg_match('/\s*!\s*important\s*$/i', $value, $match)) {
            $important = '!important';
            $value = trim(substr($value, 0, -strlen($match[0])));
        }
        // An overlay can redefine a source variable outside the stylesheet index.
        if ($this->values->readsDeviceVariable($value)) return self::sourcePresets($declaration);
        // Token binding is optional; keep oversized or deeply nested values intact.
        if ('' === $value || strlen($value) > 16384 || !self::withinFunctionDepth($value)) return $declaration;
        if ('font' === $property) {
            // Bind only the family tail: expanding the shorthand into longhands
            // would lose its resets and could change the source cascade.
            CssFontShorthand::expand($value, true, $familyOffset);
            if (null !== $familyOffset) {
                $family = substr($value, $familyOffset);
                $slug = $this->values->exactFontFamilySlug($family);
                // A primary-family match is insufficient: when that face is
                // unavailable, the preset's fallback stack determines paint.
                // The var() fallback only protects against a missing preset,
                // not a defined preset with a different stack.
                if (null !== $slug && $this->values->presetHoldsFamily($slug, $this->values->resolve($family))) {
                    ++$this->tally->bound;
                    // Retained CSS can also render without theme.json (previews
                    // and standalone consumers); keep the source family then.
                    $fallback = ',' . self::sourcePresets($family);
                    return $parts[0] . ':' . self::sourcePresets(substr($value, 0, $familyOffset))
                        . 'var(--wp--preset--font-family--' . $slug . $fallback . ')' . $important;
                }
            }
        }
        if (str_starts_with($property, '--')) {
            CssFontShorthand::expand($value, false, $familyOffset);
            // Without a shorthand prefix, the whole value may be a family stack.
            $familyOffset ??= 0;
            $family = substr($value, $familyOffset);
            $slug = $this->values->exactFontFamilySlug($family);
            foreach ($this->system->fontFamilies as $preset) {
                if (null !== $slug && $preset['slug'] === $slug && $this->values->sameFont($family, $preset['fontFamily'])) {
                    ++$this->tally->bound;
                    // The stack is the preset's own value, which theme.json
                    // always defines: a fallback would restate it.
                    return self::sourcePresets($parts[0]) . ':' . self::sourcePresets(substr($value, 0, $familyOffset))
                        . 'var(--wp--preset--font-family--' . $slug . ')' . $important;
                }
            }
        }
        // Borders may carry a colour alongside width/style tokens, or several
        // colours in a longhand. Reuse the author-CSS token binder so only
        // the colour changes and its original bytes remain the fallback.
        $source = self::sourcePresets($parts[0]) . ':' . self::sourcePresets($value) . $important;
        if (1 === preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-color)?$/', $property)) {
            $this->derivedNearShade = false;
            $bound = $this->bindColorTokens($value);
            return $this->boundTokens($declaration, $parts[0], $value, $bound, $important, $source);
        }
        // A light-dark() pair binds each scheme's colour on its own, so the
        // dark argument keeps rendering under a dark preference.
        $schemeColor = null !== CssColor::lightDark($this->values->resolve($value)) && in_array($property, array('color', 'background-color', 'background'), true);
        if ($schemeColor || ((str_starts_with($property, '--') || in_array($property, array('background', 'background-image'), true)) && null === CssColor::parse($this->values->resolve($value)))) {
            $this->derivedNearShade = false;
            $bound = $this->bindColorTokens($value);
            return $this->boundTokens($declaration, $parts[0], $value, $bound, $important, $source);
        }
        $kind = match (true) {
            in_array($property, array('color', 'background-color', 'background'), true), str_starts_with($property, '--') => 'color',
            'font-size' === $property => 'font-size',
            'font-family' === $property => 'font-family',
            default => null,
        };
        if (null === $kind) return $declaration;
        $slug = match ($kind) {
            'color' => $this->values->comparable('color', $this->values->resolve($value)) ? $this->system->stylesheetColorSlug($this->values->resolve($value)) : null,
            'font-size' => $this->values->exactFontSizeSlug($value),
            default => $this->values->exactFontFamilySlug($value),
        };
        if (null === $slug && 'color' === $kind && str_contains($value, 'var(') && in_array($property, array('color', 'background-color'), true)) {
            $slug = $this->observedSelectorColorSlug($selector, $property);
        }
        if (null === $slug && 'color' === $kind) {
            // A near shade the palette omits keeps its literal here and is
            // restated as a relative colour of its representative under a
            // feature query (boundRule()), exact at the default palette.
            $derived = $this->nearShade($value);
            if (null !== $derived) {
                ++$this->tally->bound;
                $this->derivedDeclarations[] = self::sourcePresets($parts[0]) . ':' . $derived . $important;
                return $source;
            }
            $mix = $this->translucentMix($value);
            if (null === $mix) return $declaration;
            ++$this->tally->bound;
            return self::sourcePresets($parts[0]) . ':' . $mix . $important;
        }
        if (null === $slug) return $declaration;
        // Root-relative units on the root element resolve against the initial
        // font size, not the document's root, so such a preset would rescale it.
        if ($rootSelector && 'font-size' === $kind && self::rootRelativePreset($this->system->fontSizes, $slug)) return $declaration;
        ++$this->tally->bound;
        // A font stack the preset already holds needs no fallback: theme.json
        // defines every font-family preset, so the restated stack is dead
        // weight repeated on every rule. A different stack stays the fallback.
        $fallback = 'font-family' === $kind && $this->values->presetHoldsFamily($slug, $value) ? '' : ',' . self::sourcePresets($value);
        return self::sourcePresets($parts[0]) . ':var(--wp--preset--' . ('color' === $kind ? 'color' : $kind) . '--' . $slug . $fallback . ')' . $important;
    }

    /**
     * A declaration whose colour tokens bindColorTokens() rewrote. When a
     * token is a near-shade derivation the rewritten value moves under the
     * feature query (boundRule()) and the declaration keeps its source value.
     */
    private function boundTokens(string $declaration, string $property, string $value, string $bound, string $important, string $source): string
    {
        if ($bound === self::sourcePresets($value)) return $declaration;
        $rewritten = self::sourcePresets($property) . ':' . $bound . $important;
        if (!$this->derivedNearShade) return $rewritten;
        $this->derivedDeclarations[] = $rewritten;
        return $source;
    }

    private static function withinFunctionDepth(string $value): bool
    {
        $depth = 0;
        $quote = '';
        for ($index = 0, $length = strlen($value); $index < $length; ++$index) {
            $byte = $value[$index];
            if ('\\' === $byte) {
                ++$index;
            } elseif ('' !== $quote) {
                if ($quote === $byte) $quote = '';
            } elseif ('"' === $byte || "'" === $byte) {
                $quote = $byte;
            } elseif ('(' === $byte) {
                if (++$depth > 16) return false;
            } elseif (')' === $byte) {
                $depth = max(0, $depth - 1);
            }
        }
        return true;
    }

    /**
     * Bind literal colour tokens, descending only into gradients. Functions
     * such as var() and url() are indivisible: their contents are not stops.
     * Source fragments are projected before inserting generated preset reads.
     */
    private function bindColorTokens(string $value): string
    {
        $result = '';
        $offset = 0;
        foreach (CssValueSplitter::splitTopLevel($value, array(',')) as $part) {
            foreach (CssValueSplitter::splitTopLevelWhitespace($part) as $token) {
                $start = strpos($value, $token, $offset);
                if (false === $start) continue;
                $result .= self::sourcePresets(substr($value, $offset, $start - $offset));
                $replacement = null;
                // Resolve for membership just as whole-colour declarations do,
                // but retain the authored token as the rendering fallback.
                $resolved = $this->values->resolve($token);
                if (1 === preg_match('/^light-dark\((.*)\)$/is', $token, $match) && null !== CssColor::lightDark($token)) {
                    $replacement = 'light-dark(' . $this->bindColorTokens($match[1]) . ')';
                } elseif (null !== CssColor::parse($resolved)) {
                    $slug = $this->system->stylesheetColorSlug($resolved);
                    $replacement = null !== $slug ? 'var(--wp--preset--color--' . $slug . ',' . self::sourcePresets($token) . ')' : $this->translucentMix($token, true);
                    if (null === $replacement && null !== ($replacement = $this->nearShade($token))) $this->derivedNearShade = true;
                    if (null !== $replacement) ++$this->tally->bound;
                } elseif (1 === preg_match('/^((?:repeating-)?(?:linear|radial|conic)-gradient)\((.*)\)$/is', $token, $match) && CssValueSplitter::hasBalancedParens($token)) {
                    $replacement = $match[1] . '(' . $this->bindColorTokens($match[2]) . ')';
                }
                $result .= $replacement ?? self::sourcePresets($token);
                $offset = $start + strlen($token);
            }
        }
        return $result . self::sourcePresets(substr($value, $offset));
    }

    /**
     * A literal near shade the palette omits as a relative colour of its
     * family's representative preset (DesignSystem::nearShadeColor()). A
     * value that reads a custom property is left alone: the property's own
     * definition carries the derivation.
     */
    private function nearShade(string $value): ?string
    {
        if (str_contains($value, 'var(') || !$this->values->comparable('color', $value)) return null;
        return $this->system->nearShadeColor($value);
    }

    /**
     * A translucent colour whose opaque colour is a token, restated as the
     * token mixed with transparency: `rgb(245 241 232 / .7)` becomes
     * `color-mix(in srgb, var(--wp--preset--color--contrast,#f5f1e8) 70%, transparent)`.
     * Mixing with `transparent` in sRGB keeps the colour and scales its
     * alpha, so this renders the literal until the token is edited.
     */
    private function translucentMix(string $value, bool $includeTransparent = false): ?string
    {
        $resolved = $this->values->resolve($value);
        $color = CssColor::parse($resolved);
        if (null === $color) return null;
        $opaque = sprintf('#%02x%02x%02x', (int) round($color[0]), (int) round($color[1]), (int) round($color[2]));
        $translucent = $this->values->comparable('color', $resolved) && null !== $this->system->stylesheetColorSlug($opaque) ? $this->system->translucentColor($resolved) : null;
        // Transparent gradient stops still carry the palette colour's RGB.
        // Keep whole-value transparent declarations on their existing path.
        if ($includeTransparent && 0.0 === $color[3]) {
            $slug = $this->system->stylesheetColorSlug($opaque);
            if (null !== $slug) $translucent = array('slug' => $slug, 'percent' => 0);
        }
        if (null === $translucent) return null;
        return 'color-mix(in srgb, var(--wp--preset--color--' . $translucent['slug'] . ',' . $opaque . ') ' . $translucent['percent'] . '%, transparent)';
    }

    /** Whether any selector in the list matches the root element itself (`html`, `:root`, optionally qualified). */
    private static function rootSelector(string $selector): bool
    {
        foreach (CssValueSplitter::splitTopLevel($selector, array(',')) as $part) {
            if (1 === preg_match('/^(?:html|:root)(?:\\[[^\\]]*\\]|::?[\\w-]+(?:\\([^)]*\\))?|[.#][\\w-]+)*$/i', trim($part))) return true;
        }
        return false;
    }

    /** @param list<array{slug:string,size:string}> $sizes */
    private static function rootRelativePreset(array $sizes, string $slug): bool
    {
        foreach ($sizes as $size) if ($size['slug'] === $slug) return 1 === preg_match('/\\d(?:r?em|%)/i', $size['size']);
        return false;
    }
}
