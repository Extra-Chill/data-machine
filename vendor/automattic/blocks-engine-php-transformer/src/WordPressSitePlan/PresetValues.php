<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/** Matches CSS values and rendered observations against the design system. @internal */
final class PresetValues
{
    public const SPACING_SIDES = array('top', 'right', 'bottom', 'left');

    /** Refusal reasons for the `!` observations DesignUsageCollector records. */
    private const OBSERVATION_REASONS = array('!' => 'inconsistent_source', '!important' => 'important', '!alpha' => 'alpha', '!context' => 'contextual_source', '!state' => 'state_variant', '!breakpoint' => 'breakpoint_variant', '!value' => 'unresolved_value');

    /** @var array<string,string|false> Root custom properties; false when a value is scoped or conditional. */
    private array $variables = array();
    /** @var array<string,array<string,string>> Unconditional root values by selector and stylesheet scope. */
    private array $rootVariables = array();
    /** @var array<string,array<string,true>> Values custom properties take outside the root. */
    private array $scopedVariables = array();
    /** @var array<string,array<string,array<string,array<string,true>>>> Devices whose stylesheets set a root property, by name, value and document. */
    private array $deviceVariables = array();
    /** @var array<string,string> Custom properties every definition, all outside the root, sets to one value. */
    private array $uniformVariables = array();
    /** @var array<string,true> Custom properties changed by a capture overlay. */
    private array $deviceVariablesInUse = array();
    /** @var array<string,?float> The root font size each document renders (DesignSystem::renderedRoots()). */
    private array $documentRoots = array();
    /** The root every document renders, or null when they differ or one is unknown. */
    private ?float $siteRootPx = null;
    /**
     * The root that renders the markup or stylesheet being bound, which rem
     * values are measured against; null when its documents render different
     * or unknown roots, so a rem value names no token.
     */
    private ?float $rootPx = null;
    /** @var array<string,true> Documents that render text in the bare `monospace` family. */
    private array $monospaceDocuments = array();
    /** Whether the markup being bound may render bare `monospace` text. */
    private bool $rendersMonospace = false;

    /** @param array<string,array<string,mixed>> $usageBySource */
    public function __construct(private readonly DesignSystem $system, array $usageBySource)
    {
        $this->documentRoots = DesignSystem::renderedRoots($usageBySource);
        $this->siteRootPx = $this->rootPx = array() === $this->documentRoots ? $this->system->rootPx : $this->rootOf(array_map('strval', array_keys($this->documentRoots)));
        foreach ($usageBySource as $source => $usage) {
            $this->deviceVariablesInUse += array_fill_keys($usage['device_variables'] ?? array(), true);
            foreach ($usage['text'] ?? array() as $row) {
                if ('monospace' === DesignSystem::familyKey((string) ($row['font_family'] ?? ''))) $this->monospaceDocuments[(string) $source] = true;
            }
        }
        $this->selectMonospace(array());
    }

    /** @param list<string> $sources */
    public function selectRoot(array $sources = array()): void
    {
        $this->rootPx = $this->rootOf($sources);
        $this->selectMonospace($sources);
    }

    /** @param list<string> $sources Documents rendering the markup; every document when empty. */
    private function selectMonospace(array $sources): void
    {
        $this->rendersMonospace = array() !== (array() === $sources ? $this->monospaceDocuments : array_intersect_key($this->monospaceDocuments, array_flip($sources)));
    }

    /**
     * A font size with an absolute-size keyword (`x-small`) as the pixels it
     * renders, so it matches the preset the collector measured from it. Any
     * other value is returned as written. Browsers size keywords from a
     * smaller table in the bare `monospace` family, where a pixel preset
     * would change the text, so a keyword stays as written if the documents
     * being bound render that family.
     */
    public function keywordFontSize(string $value): string
    {
        $px = CssLength::FONT_SIZE_KEYWORDS[strtolower(self::withoutImportant($value))] ?? null;
        return null === $px || $this->rendersMonospace ? $value : CssLength::format($px);
    }

    public function hasVariable(string $name): bool
    {
        return array_key_exists($name, $this->variables);
    }

    /**
     * Finalize the variable index after visiting the source stylesheets.
     *
     * @param array<string,array<string,true>> $devices Every captured device by document.
     */
    public function finishVariables(array $devices = array()): void
    {
        // One device's stylesheets apply at a time. A root value they all
        // set is as unconditional as one in an ordinary stylesheet.
        foreach ($this->deviceVariables as $name => $values) {
            if (1 !== count($values) || isset($this->rootVariables[$name])) continue;
            $covered = reset($values);
            foreach ($covered as $source => $named) if (array() !== array_diff_key($devices[$source] ?? array(), $named)) continue 2;
            $this->rootVariables[$name] = array((string) array_key_first($values));
        }
        foreach ($this->deviceVariablesInUse as $name => $_) $this->variables[$name] = false;
        foreach ($this->rootVariables as $name => $definitions) {
            $values = array_values(array_unique($definitions));
            if (false !== ($this->variables[$name] ?? null)) $this->variables[$name] = 1 === count($values) ? $values[0] : false;
        }
        foreach ($this->scopedVariables as $name => $values) {
            if (!array_key_exists($name, $this->variables) && 1 === count($values)) $this->uniformVariables[$name] = (string) array_key_first($values);
            if (is_string($this->variables[$name] ?? null) && array($this->variables[$name] => true) !== $values) $this->variables[$name] = false;
            if (!array_key_exists($name, $this->variables)) $this->variables[$name] = false;
        }
    }

    /**
     * The root the given documents render: theirs when they all render one,
     * the site's when none is named, otherwise null.
     *
     * @param list<string> $sources
     */
    private function rootOf(array $sources): ?float
    {
        $roots = array();
        foreach ($sources as $source) {
            $root = array_key_exists($source, $this->documentRoots) ? $this->documentRoots[$source] : $this->siteRootPx;
            $roots[null === $root ? '' : CssLength::format($root)] = $root;
        }
        if (array() === $roots) return $this->siteRootPx;
        return 1 === count($roots) ? reset($roots) : null;
    }

    /** Whether a colour value or observation paints a colour of its own. */
    public static function paints(?string $value): bool
    {
        return null !== $value && '' !== $value && '!transparent' !== $value && null !== self::unboundReason('color', $value);
    }

    /** @param list<array{0:string,1:string}> $declarations The last value declared for a property, or null. */
    public static function declared(array $declarations, string $property): ?string
    {
        $value = null;
        foreach ($declarations as [$name, $declared]) if ($name === $property) $value = $declared;
        return $value;
    }

    /** Compare complete stacks, not just the primary family. */
    public function presetHoldsFamily(string $slug, string $family): bool
    {
        foreach ($this->system->fontFamilies as $preset) {
            if ($preset['slug'] === $slug) return $this->sameFont($family, $preset['fontFamily']);
        }
        return false;
    }

    public function sameFont(string $a, string $b): bool
    {
        return '' !== DesignSystem::familyKey($a) && DesignSystem::familyKey($a) === DesignSystem::familyKey($b)
            && CssFontFamily::stackKey($a) === CssFontFamily::stackKey($b);
    }

    public function exactFontSizeSlug(string $value): ?string
    {
        $px = $this->lengthPx($value);
        if (null === $px) return null;
        $slug = $this->system->fontSizeSlug($value, $this->rootPx);
        foreach ($this->system->fontSizes as $size) if (0 !== $size['weight'] && abs($size['px'] - $px) < 0.01 && $size['slug'] === $slug) return $size['slug'];
        return null;
    }

    /** A length in px at the root being bound; null when it is a rem length and that root is unknown. */
    public function lengthPx(string $value): ?float
    {
        if (null === $this->rootPx && CssLength::rootRelative($value)) return null;
        return CssLength::toPx($value, $this->rootPx ?? $this->system->rootPx);
    }

    public function exactFontFamilySlug(string $value): ?string
    {
        $slug = $this->system->fontFamilySlug($this->resolve($value));
        foreach ($this->system->fontFamilies as $family) if ($family['slug'] === $slug && 0 === $family['weight']) return null;
        return $slug;
    }

    /**
     * The preset slug for a literal value, a class-driven observation, or
     * both. A literal is resolved through root custom properties; when that
     * fails, the value the source rendered for the block's class list stands
     * in for it. When both are known they must agree. Every media-condition
     * variant in the observation must match the same token.
     *
     * The reason a value with no slug is not bound is set in `$reason`
     * (see REFUSAL_REASONS); it stays null when there is nothing to bind.
     *
     * @param 'color'|'font-size'|'font-family'|'spacing' $kind
     */
    public function matchBindingPresetSlug(string $kind, ?string $literal, ?string $observation, ?string &$reason = null): ?string
    {
        $reason = null;
        if (null !== $observation && str_starts_with($observation, '!')) {
            $reason = self::OBSERVATION_REASONS[$observation] ?? null;
            return null;
        }
        $values = null === $observation || '' === $observation ? array() : explode(';', $observation);
        $resting = $values[0] ?? null;
        if (null !== $literal) {
            $resolved = $this->resolve($literal);
            if ($this->comparable($kind, $resolved)) {
                if (null !== $resting && $this->matchValuePresetSlug($kind, $resolved) !== $this->matchValuePresetSlug($kind, $resting)) {
                    $reason = 'inconsistent_source';
                    return null;
                }
                $resting = $resolved;
            } elseif (null === $resting) {
                $reason = self::unboundReason($kind, $resolved);
                return null;
            }
        }
        if (null === $resting) return null;
        $slug = $this->matchValuePresetSlug($kind, $resting);
        if (null === $slug) {
            $reason = self::unboundReason($kind, $resting);
            return null;
        }
        foreach (array_slice($values, 1) as $variant) {
            if ($this->matchValuePresetSlug($kind, $variant) === $slug) continue;
            $reason = 'breakpoint_variant';
            return null;
        }
        return $slug;
    }

    /**
     * Slug of the derived colour outside the palette
     * (DesignSystem::derivedColorSlug()) that an observation paints at every
     * width, or null.
     */
    public function derivedBindingSlug(?string $observation): ?string
    {
        if (null === $observation || '' === $observation || str_starts_with($observation, '!')) return null;
        $slugs = array_unique(array_map(fn(string $value): ?string => $this->system->derivedColorSlug($this->resolve($value)), explode(';', $observation)));
        return 1 === count($slugs) ? $slugs[0] : null;
    }

    /** Why a value that names no token is not bound; null when it paints nothing of its own. */
    private static function unboundReason(string $kind, string $value): ?string
    {
        if ('color' !== $kind && 'block-color' !== $kind) return 'no_matching_token';
        if (1 === preg_match('/^(?:currentcolor|inherit|initial|unset|revert|revert-layer)$/i', trim($value))) return null;
        $color = CssColor::parse($value);
        if (null === $color) return 'unresolved_value';
        if ($color[3] <= 0.0) return null;
        return $color[3] < 1.0 ? 'alpha' : 'no_matching_token';
    }

    /** A literal colour other than the `transparent` keyword whose alpha is zero. */
    public static function paintsNothing(string $literal): bool
    {
        if ('transparent' === strtolower(trim($literal))) return false;
        $color = CssColor::parse($literal);
        return null !== $color && $color[3] <= 0.0;
    }

    public function comparable(string $kind, string $value): bool
    {
        return match ($kind) {
            'color', 'block-color' => null !== CssColor::parse($value),
            'font-family' => '' !== trim($value) && !str_contains($value, 'var(') && !in_array(strtolower(trim($value)), array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true),
            default => null !== CssLength::toPx($value),
        };
    }

    /** Match one CSS value to an existing preset, without resolving variables or checking observations. */
    public function matchValuePresetSlug(string $kind, string $value): ?string
    {
        if (!$this->comparable($kind, $value)) return null;
        switch ($kind) {
            case 'color':
                return $this->system->colorSlug($value);
            case 'block-color':
                // A block's text or inline background colour may also name a
                // near shade's derived token (DesignSystem::withBlockNearShades()).
                return $this->system->colorSlug($value) ?? $this->system->blockNearShadeSlug($value);
            case 'font-family':
                return $this->system->fontFamilySlug($value);
            default:
                // A binding cannot substitute the site root for an unknown document root.
                if (null === $this->rootPx && CssLength::rootRelative($value)) return null;
                return 'font-size' === $kind ? $this->system->fontSizeSlug($value, $this->rootPx) : $this->system->spacingSlug($value, $this->rootPx);
        }
    }

    public function readsDeviceVariable(string $value): bool
    {
        return array() !== $this->deviceVariablesInUse
            && preg_match_all('/var\(\s*(--[\w-]+)/', $value, $matches)
            && array() !== array_intersect_key($this->deviceVariablesInUse, array_flip($matches[1]));
    }

    /**
     * A value with its `var(--name)` references resolved through custom
     * properties whose final unconditional definitions agree on the document root
     * (`:root`, `html`, `:host`). Any other definition could give the
     * variable a different value under some block, so a value that reads
     * such a property stays as written, except that a fallback
     * (`var(--tw-text-opacity, 1)`) stands in for a property that every
     * definition sets to that same value: the element renders the fallback
     * whether or not one of them reaches it.
     */
    public function resolve(string $value): string
    {
        for ($depth = 0; $depth < 5 && str_contains($value, 'var('); $depth++) {
            $unresolved = false;
            $value = (string) preg_replace_callback('/var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*([^()]*?)\s*)?\)/', function (array $match) use (&$unresolved): string {
                $resolved = $this->variables[$match[1]] ?? false;
                $fallback = $match[2] ?? '';
                if (false === $resolved && '' !== $fallback && ($this->uniformVariables[$match[1]] ?? null) === $fallback) return $fallback;
                if (false === $resolved) {
                    $unresolved = true;
                    return $match[0];
                }
                return $resolved;
            }, $value);
            if ($unresolved) break;
        }
        return $value;
    }

    /**
     * resolve() with the rule's own custom properties substituted first
     * (`.x{--alpha:1;color:rgba(0,0,0,var(--alpha))}`): the rule sets them on
     * every element it styles, so they are not root variables.
     *
     * @param list<array{0:string,1:string}> $declarations The rule's declarations.
     */
    public function resolveInRule(string $value, array $declarations): string
    {
        $own = array();
        foreach ($declarations as [$name, $declared]) {
            if (str_starts_with($name, '--') && !str_contains($declared, 'var(')) $own[$name] = trim((string) preg_replace('/!\s*important\s*$/i', '', $declared));
        }
        if (array() !== $own) $value = (string) preg_replace_callback('/var\(\s*(--[\w-]+)\s*(?:,[^()]*)?\)/', static fn(array $match): string => $own[$match[1]] ?? $match[0], $value);
        return $this->resolve($value);
    }

    /**
     * @param list<string> $ancestors
     * @param array<int,array<string,mixed>> $scopes
     * @param array<string,array<string,true>>|null $devices For a device stylesheet, the devices it
     *                                                      renders on at every width, by document.
     */
    public function indexVariables(string $prelude, string $body, array $ancestors, array $scopes, ?array $devices = null): void
    {
        $declarations = CssRuleAnalyzer::customProperties($body);
        if (array() === $declarations) return;
        $selectors = array_map(static fn(string $selector): string => strtolower(trim($selector)), CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude));
        $root = array() === array_diff($selectors, array(':root', 'html', ':host')) && array() === array_filter($ancestors, static fn(string $ancestor): bool => 1 !== preg_match('/^@layer(?:\s|$)/', $ancestor));
        foreach ($declarations as ['name' => $name, 'value' => $value]) {
            // Only the same unconditional selector and applicability has a
            // source-order winner. Other selectors and at-rules still compete.
            if (str_contains(strtolower($value), '!important')) $this->variables[$name] = false;
            if ($root && null !== $devices) {
                // Also a scoped value until finishVariables() proves coverage.
                $this->scopedVariables[$name][$value] = true;
                foreach ($devices as $source => $named) $this->deviceVariables[$name][$value][$source] = ($this->deviceVariables[$name][$value][$source] ?? array()) + $named;
            } elseif ($root) {
                $context = implode(',', $selectors) . "\n" . json_encode($scopes);
                if (array() === $ancestors) $this->rootVariables[$name][$context] = $value;
                else $this->rootVariables[$name][$context . "\n" . json_encode($ancestors) . "\n" . $value] = $value;
            } else $this->scopedVariables[$name][$value] = true;
        }
    }

    /** @return list<array{0:string,1:string}> Declaration pairs in source order, including repeated properties. */
    public static function declarationPairs(string $style): array
    {
        return array_map(static fn (array $declaration): array => array($declaration['name'], $declaration['value']), CssRuleAnalyzer::declarationList($style));
    }

    /** @param list<array{0:string,1:string}> $declarations */
    public static function declarationText(array $declarations): string
    {
        return implode(';', array_map(static fn(array $declaration): string => $declaration[0] . ':' . $declaration[1], $declarations));
    }

    /** @param list<array{0:string,1:string}> $declarations */
    public static function removeDeclaration(array &$declarations, string $property, string $value): bool
    {
        $matches = array_keys(array_filter($declarations, static fn(array $declaration): bool => $declaration[0] === $property));
        if (1 !== count($matches) || $declarations[$matches[0]][1] !== $value) return false;
        array_splice($declarations, $matches[0], 1);
        return true;
    }

    /** @param list<array{0:string,1:string}> $declarations */
    public static function replaceDeclaration(array &$declarations, string $property, string $value, string $replacement): bool
    {
        $matches = array_keys(array_filter($declarations, static fn(array $declaration): bool => $declaration[0] === $property));
        if (1 !== count($matches) || $declarations[$matches[0]][1] !== $value) return false;
        $declarations[$matches[0]][1] = $replacement;
        return true;
    }

    /**
     * Rewrites an inline literal that equals a token to the token's inline
     * preset variable (`var:preset|color|primary`, which core serializes as
     * `var(--wp--preset--color--primary)`). Unlike a preset class this adds
     * no `!important` and keeps the declaration where it was, so it renders
     * exactly as before until the token changes in Global Styles. Font sizes
     * use the CSS variable form in attributes too, for core's editor hook.
     * An `!important` literal outranks every author rule, so the variable
     * keeps the flag, as a literal value core serializes unchanged.
     *
     * @param list<array{0:string,1:string}> $declarations
     */
    public function inlinePreset(\stdClass $group, string $key, string $kind, string $slug, array &$declarations, string $property, string $literal): bool
    {
        if ('color' === $kind && null === CssColor::parse($this->resolve($literal))) return false;
        $type = 'color' === $kind ? 'color' : $kind;
        $variable = 'var(--wp--preset--' . $type . '--' . $slug . ')';
        $important = self::isImportant($literal);
        if ($important) $variable .= ' !important';
        if (!self::replaceDeclaration($declarations, $property, $literal, $variable)) return false;
        // Core's editor passes custom font sizes straight to inline CSS;
        // its internal preset syntax is only resolved by frontend serialization.
        $group->{$key} = 'font-size' === $kind || $important ? $variable : 'var:preset|' . $type . '|' . $slug;
        return true;
    }

    /**
     * Rewrites an inline tint or near shade the palette has no room for to
     * its custom property (DesignSystem::derivedColorSlug()), in its cascade
     * slot, so the block still follows the palette colour it derives from.
     * The attribute holds the CSS variable: core's style engine resolves the
     * `var:` syntax for presets only.
     *
     * @param list<array{0:string,1:string}> $declarations
     */
    public function inlineDerivedColor(\stdClass $group, string $key, array &$declarations, string $property, string $literal): bool
    {
        $slug = $this->system->derivedColorSlug(self::withoutImportant($this->resolve($literal)));
        if (null === $slug) return false;
        $variable = 'var(--wp--custom--color--' . $slug . ')' . (self::isImportant($literal) ? ' !important' : '');
        if (!self::replaceDeclaration($declarations, $property, $literal, $variable)) return false;
        $group->{$key} = $variable;
        return true;
    }

    public static function isImportant(string $value): bool
    {
        return 1 === preg_match('/!\s*important\s*$/i', $value);
    }

    /** The value without a trailing `!important`: the size or colour it names. */
    public static function withoutImportant(string $value): string
    {
        return trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
    }
}
