<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/** Applies presets to a block's attributes and serialized style carrier. @internal */
final class PresetBlockBinding
{
    /** Blocks whose colour, font-size and spacing support serializes on the wrapper. */
    private const WRAPPER_BLOCKS = array('paragraph', 'heading', 'group', 'cover', 'columns', 'column', 'list', 'list-item', 'quote', 'buttons');

    /** core/button serializes colour and padding on its inner link. */
    public const LINK_BLOCKS = array('button');

    /**
     * Blocks that serialize font-size and font-family support on their
     * wrapper but have no colour-wrapper, border or spacing binding here.
     */
    private const TYPOGRAPHY_BLOCKS = array('accordion-heading');

    /**
     * Blocks whose author class and inline style sit on one element, so a
     * colour the class paints renders without the duplicate literal
     * (rendersThroughClass()).
     */
    private const CLASS_RENDERED_BLOCKS = array('paragraph', 'heading', 'group', 'list', 'list-item', 'column', 'columns');

    /** Supports a block type has for values it carries only through classes. */
    private const CLASS_SUPPORTS = array(
        'paragraph' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'heading' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'group' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'list' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'quote' => array('text', 'background', 'fontSize', 'fontFamily'),
        'columns' => array('text', 'background', 'padding'),
        'column' => array('text', 'background', 'padding'),
        'button' => array('text', 'background', 'padding'),
    );

    /** Attributes binding writes, in the one order it emits them (see withBoundOrder()). */
    private const BOUND_ATTRIBUTES = array('style', 'textColor', 'backgroundColor', 'borderColor', 'fontSize', 'fontFamily');

    /**
     * Blocks whose core style pads `.has-background` (`1.25em 2.375em` in
     * block-library: paragraph, heading, list, columns).
     */
    private const BACKGROUND_PADDED_BLOCKS = array('paragraph', 'heading', 'list', 'columns');

    private bool $themeDefaultsReady = false;

    public function __construct(
        private readonly DesignSystem $system,
        private readonly PresetValues $values,
        private readonly PresetCascade $cascade,
        private readonly PresetThemeStyles $theme,
        private readonly PresetButtonStyles $buttons,
        private readonly PresetBindingTally $tally,
    ) {
    }

    public function useProjectedFontDefaults(): void
    {
        $this->themeDefaultsReady = true;
    }

    /** Counts the literal colours of a block binding cannot rewrite. */
    private function refuseLiteralColors(mixed $attributes): void
    {
        foreach (array('text', 'background') as $key) {
            $literal = $attributes instanceof \stdClass ? ($attributes->style->color->{$key} ?? null) : null;
            if (is_string($literal) && !str_starts_with($literal, 'var:') && PresetValues::paints($literal)) $this->tally->refuse('inconsistent_source');
        }
    }

    /**
     * @param bool $colorsOnly Provider-owned readable blocks keep their typography, spacing and borders.
     * @return array{0:string,1:int,2:int,3:string}|null New delimiter, tag offsets in the source markup, and the new tag.
     */
    public function bindBlock(string $name, string $json, string $markup, int $after, bool $colorsOnly = false): ?array
    {
        $attributes = json_decode($json, false);
        $authoredKeys = $attributes instanceof \stdClass ? array_keys(get_object_vars($attributes)) : array();
        if (!$attributes instanceof \stdClass || BlockAttributes::encode($attributes) !== $json) {
            $this->refuseLiteralColors($attributes);
            return null;
        }
        $observed = $this->cascade->classStyles[PresetCascade::authoredClassKey(is_string($attributes->className ?? null) ? $attributes->className : '')] ?? array();
        if (!isset($attributes->style) && array() === $observed) return null;
        if (isset($attributes->style) && !$attributes->style instanceof \stdClass) return null;

        $tag = $this->styledTag($name, $markup, $after);
        if (null === $tag) {
            $this->refuseLiteralColors($attributes);
            return null;
        }
        [$tagStart, $tagEnd, $html] = $tag;
        $classes = (string) PresetMarkup::attribute($html, 'class');
        $declarations = PresetValues::declarationPairs((string) PresetMarkup::attribute($html, 'style'));
        $tokens = $this->cascade->tagTokens($html, $classes . ' ' . (is_string($attributes->className ?? null) ? $attributes->className : ''), true);
        $supports = self::CLASS_SUPPORTS[$name] ?? array();
        $isLink = in_array($name, self::LINK_BLOCKS, true);
        $style = $attributes->style ?? new \stdClass();
        $deviceOverridden = $this->deviceOverriddenProperties($attributes, $declarations);

        $variation = $isLink && null !== $this->system->buttonVariationSlug() && $this->buttons->matchesButtonVariation($style);
        $buttonLook = $isLink && (isset($this->system->elements['button']) || $variation);
        $d = new PresetBlockDraft($name, $html, $classes, $attributes, $style, $declarations, $tokens, $observed, $supports, $isLink, $deviceOverridden, $buttonLook);
        if (!$colorsOnly) $this->buttons->bindButtonLook($d, $variation);
        $this->bindColorPresets($d);
        $this->bindLinkColor($d);
        if (!$colorsOnly) {
            $bindWrapperOrLink = $isLink || in_array($name, self::WRAPPER_BLOCKS, true);
            if ($bindWrapperOrLink) $this->bindBorderColors($d);
            if ($bindWrapperOrLink || in_array($name, self::TYPOGRAPHY_BLOCKS, true)) $this->bindTypography($d);
            if ($bindWrapperOrLink) $this->bindSpacing($d);
        }
        if (0 === $d->bound) return null;
        return $this->boundBlock($d, $authoredKeys, $tagStart, $tagEnd);
    }

    /**
     * Text and background colours as palette attributes and preset classes,
     * or as inline preset variables when a class would mask a state rule.
     */
    private function bindColorPresets(PresetBlockDraft $d): void
    {
        $name = $d->name;
        $html = $d->html;
        $classes = $d->classes;
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $deviceOverridden = $d->deviceOverridden;
        $buttonLook = $d->buttonLook;
        $attributes = $d->attributes;
        $style = $d->style;
        $presets = array(
            'text' => array('textColor', 'color', 'color', 'has-text-color', 'has-%s-color'),
            'background' => array('backgroundColor', 'background-color', 'background-color', 'has-background', 'has-%s-background-color'),
        );
        foreach ($presets as $key => [$attribute, $property, $observedProperty, $flagClass, $presetClass]) {
            if (isset($attributes->{$attribute})) continue;
            // Text, and a background no author class on the block paints, may
            // name a near shade's derived token; a class-painted background
            // keeps its stylesheet derivation.
            $kind = 'text' === $key || !$this->classDeclaresColor($property, $tokens) ? 'block-color' : 'color';
            // A core preset class is !important and would mask the value the
            // device-inline runtime writes for another device.
            if (isset($deviceOverridden[$property]) || ('background' === $key && isset($deviceOverridden['background']))) continue;
            $literal = $style->color->{$key} ?? null;
            if ($buttonLook && null === $literal && $this->buttons->matchesButtonElement($property, (string) ($observed[$observedProperty] ?? ''))) continue;
            if (is_string($literal) && str_starts_with($literal, 'var:')) continue;
            if (!in_array($name, array_merge(self::WRAPPER_BLOCKS, self::LINK_BLOCKS), true)) {
                // Observed paint can reach any block after authored-style
                // projection. Bind only a proven inline literal here: unlike
                // adding a preset class, this preserves its cascade slot and
                // does not assume anything about the block's class supports.
                if (!is_string($literal)) continue;
                $slug = $this->system->blockColorSlug($this->values->resolve($literal)) ?? $this->values->matchBindingPresetSlug($kind, $literal, null, $reason);
                if (null !== $slug && $this->cascade->safe($property, $tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) ++$d->bound;
                else $this->tally->refuse($reason ?? 'unsupported_block');
                continue;
            }
            $blockSlug = is_string($literal) ? $this->system->blockColorSlug($this->values->resolve($literal)) : null;
            if (null !== $blockSlug) {
                // A block-only token names this literal where it stands: the
                // inline declaration keeps its cascade slot, so state, media
                // and class rules resolve exactly as before. A literal an
                // author class on this block declares is that class's value,
                // not block-only evidence, and stays as authored.
                if ($this->classDeclaresColor($property, $tokens)) continue;
                if ($this->cascade->safe($property, $tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $blockSlug, $d->declarations, $property, $literal)) ++$d->bound;
                else $this->tally->refuse($reason ?? 'inconsistent_source');
                continue;
            }
            if (!is_string($literal) && !in_array($key, $supports, true)) continue;
            $added = array($flagClass, sprintf($presetClass, '%s'));
            $observation = $observed[$observedProperty] ?? null;
            $resolvedInline = 'text' === $key && is_string($literal) && str_contains($literal, 'var(') && null !== CssColor::parse($this->values->resolve($literal));
            $inlineOnly = $resolvedInline && null === $this->values->matchBindingPresetSlug($kind, $literal, $observation);
            if (is_string($literal) && (null !== CssColor::parse($literal) || $inlineOnly)) {
                // A proven inline colour belongs to this block, not every
                // element sharing its author classes. Ordinary breakpoint
                // rules cannot override it. safe() still checks all reachable
                // !important, state and style-text rules; removeDeclaration()
                // below proves that the literal really is serialized inline.
                $observation = null;
            }
            $slug = $this->values->matchBindingPresetSlug($kind, $literal, $observation, $reason);
            if (null === $slug && is_string($literal) && PresetValues::paintsNothing($literal)) {
                // A zero-alpha colour (a computed `rgba(255, 255, 255, 0)`)
                // is no design value: it is the `transparent` keyword in
                // effect, which paints and interpolates the same. Keep the
                // declaration in its cascade slot, spelled as the keyword.
                if (PresetValues::replaceDeclaration($d->declarations, $property, $literal, 'transparent')) {
                    $style->color->{$key} = 'transparent';
                    ++$d->bound;
                }
                continue;
            }
            if (null !== $slug && $inlineOnly) {
                // Resolving custom properties proves the colour, not that an
                // !important preset class is equivalent to the authored inline
                // declaration. Keep its cascade slot (and avoid adding core's
                // background presentation) when binding that evidence. Backgrounds
                // retain the existing class/element ownership checks below.
                if ($this->cascade->safe($property, $tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) ++$d->bound;
                else $this->tally->refuse($reason ?? 'inconsistent_source');
                continue;
            }
            $safe = null !== $slug && $this->cascade->safe($property, $tokens, array_map(static fn(string $class): string => sprintf($class, $slug), $added), false, false, $reason);
            if (!$safe && is_string($literal) && ($this->rendersThroughClass($name, $property, $literal, $tokens, $classes) || ('state_variant' === $reason && $this->rendersThroughElement($name, $key, $slug ?? $this->values->matchValuePresetSlug('color', $this->values->resolve($literal)) ?? '', $property, $tokens)))) {
                // A preset class would mask the hover colour; the button
                // element or author class renders this value with its state, so the
                // literal only duplicated it.
                if (!PresetValues::removeDeclaration($d->declarations, $property, $literal)) {
                    $this->tally->refuse('inconsistent_source');
                    continue;
                }
                unset($style->color->{$key});
                $d->dropClasses[] = $flagClass;
                ++$d->bound;
                continue;
            }
            if (!$safe && 'state_variant' === $reason && null !== $slug && is_string($literal) && $this->cascade->safe($property, $tokens, array(), false, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) {
                // A preset class is !important and would mask the state
                // rule. The inline literal already outranks that rule, and
                // the inline preset variable keeps its place in the cascade
                // and paints the same colour, so only where the value comes
                // from changes.
                ++$d->bound;
                continue;
            }
            if (!$safe && 'important' === $reason && $d->isLink && isset($tokens['class:blocks-engine-role-control']) && null !== $slug && is_string($literal)) {
                // Projected native controls can carry competing base and variant
                // paints. Neither class alone proves the rendered colour, and a
                // preset class would change which projected rules yield. Bind the
                // inline value in place instead: important and interaction rules
                // still outrank it, in precisely the same cascade slot. Style-text
                // observers must still be checked before changing the value.
                if ($this->cascade->safe($property, $tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) {
                    ++$d->bound;
                    continue;
                }
                $reason ??= 'inconsistent_source';
            }
            if (!$safe) {
                $this->tally->refuse($reason);
                continue;
            }
            if ('background' === $key && !is_string($literal) && !$this->keepsPaddingWithBackground($name, $classes, $d->declarations, $observed)) {
                $this->tally->refuse('background_padding');
                continue;
            }
            if (is_string($literal)) {
                if (!PresetValues::removeDeclaration($d->declarations, $property, $literal)) {
                    $this->tally->refuse('inconsistent_source');
                    continue;
                }
                unset($style->color->{$key});
            }
            $attributes->{$attribute} = $slug;
            array_push($d->addClasses, ...array_map(static fn(string $class): string => sprintf($class, $slug), $added));
            ++$d->bound;
        }
    }

    /**
     * A link colour control equal to a palette preset names that preset.
     * Core prints the control as its own elements rule, never in the saved
     * markup, so the reference paints the same value from the same rule.
     */
    private function bindLinkColor(PresetBlockDraft $d): void
    {
        $color = $d->style->elements->link->color ?? null;
        $literal = $color instanceof \stdClass ? ($color->text ?? null) : null;
        if (!is_string($literal) || str_starts_with($literal, 'var:')) return;
        $slug = $this->values->matchBindingPresetSlug('color', $literal, null);
        if (null === $slug) return;
        $color->text = 'var:preset|color|' . $slug;
        ++$d->bound;
    }

    /**
     * Border colours: a link block's preset attribute, and inline preset
     * variables for every border and border side.
     */
    private function bindBorderColors(PresetBlockDraft $d): void
    {
        $tokens = $d->tokens;
        $isLink = $d->isLink;
        $attributes = $d->attributes;
        $style = $d->style;
        // core/button's border preset is serialized on the same inner element
        // as its text and background, including tagName: button.
        $border = $style->border->color ?? null;
        if ($isLink && !isset($attributes->borderColor) && is_string($border) && !str_starts_with($border, 'var:')) {
            $slug = $this->values->matchBindingPresetSlug('color', $border, null, $reason);
            $added = null === $slug ? array() : array('has-border-color', 'has-' . $slug . '-border-color');
            if (null !== $slug && $this->cascade->safe('border-color', $tokens, $added, false, false, $reason)) {
                if (PresetValues::removeDeclaration($d->declarations, 'border-color', $border)) {
                    unset($style->border->color);
                    $attributes->borderColor = $slug;
                    array_push($d->addClasses, ...$added);
                    ++$d->bound;
                } else $this->tally->refuse('inconsistent_source');
            } else $this->tally->refuse($reason);
        }

        // Border sides have no preset class: keep their declarations in place,
        // just as inline text presets do when a class would change the cascade.
        foreach (array('', 'top', 'right', 'bottom', 'left') as $side) {
            $group = '' === $side ? ($style->border ?? null) : ($style->border->{$side} ?? null);
            $literal = $group->color ?? null;
            if (!is_string($literal) || str_starts_with($literal, 'var:')) continue;
            $property = '' === $side ? 'border-color' : 'border-' . $side . '-color';
            // Without the colour core's `has-border-color` no longer supplies
            // a solid style, so another block must declare its own.
            if ('' === $side && ('button' === $d->name || is_string($group->style ?? null)) && $this->rendersThroughClass($d->name, $property, $literal, $tokens, $d->classes)) {
                // As with a button's text and background (bindColorPresets()):
                // the author class renders this border colour with its
                // states, so the literal only duplicated it, outside the
                // editable design system, and masked the class's hover rule.
                if (PresetValues::removeDeclaration($d->declarations, $property, $literal)) {
                    unset($group->color);
                    $d->dropClasses[] = 'has-border-color';
                    ++$d->bound;
                    continue;
                }
            }
            $slug = $this->values->matchBindingPresetSlug('color', $literal, null);
            if (null !== $slug && $this->values->inlinePreset($group, 'color', 'color', $slug, $d->declarations, $property, $literal)) ++$d->bound;
        }
    }

    /**
     * Font size and family as preset attributes and classes, or as inline
     * preset variables where a class would change the cascade.
     */
    private function bindTypography(PresetBlockDraft $d): void
    {
        $html = $d->html;
        $classes = $d->classes;
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $isLink = $d->isLink;
        $deviceOverridden = $d->deviceOverridden;
        $attributes = $d->attributes;
        $style = $d->style;
        $typography = array(
            'fontSize' => array('fontSize', 'font-size', 'has-%s-font-size'),
            'fontFamily' => array('fontFamily', 'font-family', 'has-%s-font-family'),
        );
        foreach ($typography as $key => [$attribute, $property, $presetClass]) {
            if ('fontFamily' === $key && !$this->themeDefaultsReady) continue;
            $literal = $style->typography->{$key} ?? null;
            $supplemental = 'fontSize' === $key ? $this->system->fontSizes : $this->system->fontFamilies;
            foreach ($supplemental as $preset) {
                if (0 !== $preset['weight'] || !is_string($literal) || isset($attributes->{$attribute}) || isset($deviceOverridden[$property])) continue;
                $value = 'fontSize' === $key ? $preset['size'] : $preset['fontFamily'];
                if ($literal !== $value) continue;
                if ($this->cascade->safe($property, $tokens, array(), true) && $this->values->inlinePreset($style->typography, $key, $property, $preset['slug'], $d->declarations, $property, $literal)) ++$d->bound;
                continue 2;
            }
            if ($isLink) {
                // Keep button typography inline: preset classes would change
                // priority and the link's font reset. An exact variable in the
                // existing declaration preserves compact variants too; it does
                // not need a matching class rule to prove its resting value.
                if (isset($attributes->{$attribute}) || isset($deviceOverridden[$property])) continue;
                $literal = $style->typography->{$key} ?? null;
                // A class-owned button family has no inline declaration to
                // rewrite. Hand the exact, invariant stack to the block, but
                // only when a preset class cannot mask state/important rules.
                // Sizes stay inline: their relative units and reset semantics
                // are not interchangeable with an important preset class.
                if ('fontFamily' === $key && null === $literal) {
                    $family = $observed[$property] ?? null;
                    $slug = $this->values->matchBindingPresetSlug($property, null, $family);
                    if (null !== $slug && is_string($family) && $this->values->presetHoldsFamily($slug, $family)
                        && $this->cascade->safe($property, $tokens, array(sprintf($presetClass, $slug)), false, false, $familyReason, false, true)) {
                        $attributes->{$attribute} = $slug;
                        $d->addClasses[] = sprintf($presetClass, $slug);
                        ++$d->bound;
                    }
                    continue;
                }
                $slug = is_string($literal) && !str_starts_with($literal, 'var:') ? ('fontSize' === $key ? $this->values->exactFontSizeSlug($this->values->resolve($literal)) : $this->values->matchBindingPresetSlug($property, $literal, null)) : null;
                if (null !== $slug && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $slug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            if (isset($attributes->{$attribute})) continue;
            // The responsive typography carrier owns the base and media
            // declarations. A core size class is !important and would freeze
            // it at one step; bind its stylesheet declarations instead.
            if ('fontSize' === $key && str_contains($classes, 'blocks-engine-responsive-typography-')) continue;
            if (isset($deviceOverridden[$property])) continue;
            $literal = $style->typography->{$key} ?? null;
            if (is_string($literal) && str_starts_with($literal, 'var:')) continue;
            if (!is_string($literal) && !in_array($key, $supports, true)) continue;
            $slug = $this->values->matchBindingPresetSlug($property, $literal, $observed[$property] ?? null);
            if (null === $slug) {
                // Class observations may vary across media or elements. An
                // existing inline size can still name an exact preset without
                // adding an important class or changing that cascade.
                $inlineSlug = 'fontSize' === $key && is_string($literal) ? $this->values->exactFontSizeSlug($this->values->resolve($literal)) : null;
                if (null !== $inlineSlug && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $inlineSlug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            if (!$this->cascade->safe($property, $tokens, array(sprintf($presetClass, $slug)))) {
                if (is_string($literal) && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $slug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            if (is_string($literal)) {
                if (!PresetValues::removeDeclaration($d->declarations, $property, $literal)) continue;
                unset($style->typography->{$key});
            }
            // Element defaults own matching fonts; a preset class would pin
            // the block to the imported font after a Global Styles change.
            if ('fontFamily' !== $key || !$this->theme->inheritsFont($html, $this->values->resolve($literal ?? $observed[$property] ?? ''))) {
                $attributes->{$attribute} = $slug;
                $d->addClasses[] = sprintf($presetClass, $slug);
            }
            ++$d->bound;
        }
    }

    /**
     * Padding, margin and block gap as inline spacing preset variables.
     */
    private function bindSpacing(PresetBlockDraft $d): void
    {
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $isLink = $d->isLink;
        $style = $d->style;
        foreach (array('padding', 'margin') as $box) {
            if ($isLink && 'margin' === $box) continue;
            $sides = $style->spacing->{$box} ?? null;
            if ($sides instanceof \stdClass) {
                foreach (PresetValues::SPACING_SIDES as $side) {
                    $value = $sides->{$side} ?? null;
                    if (!is_string($value) || str_starts_with($value, 'var:')) continue;
                    $property = $box . '-' . $side;
                    $slug = $this->values->matchBindingPresetSlug('spacing', $value, 'padding' === $box ? ($observed[$property] ?? null) : null);
                    if (null === $slug || !$this->cascade->safe($property, $tokens, array(), true) || !PresetValues::replaceDeclaration($d->declarations, $property, $value, 'var(--wp--preset--spacing--' . $slug . ')')) continue;
                    $sides->{$side} = 'var:preset|spacing|' . $slug;
                    ++$d->bound;
                }
            } elseif ('padding' === $box && in_array('padding', $supports, true) && !isset($style->spacing->padding)) {
                // Class-driven padding is added side by side, in core's
                // serialization order, as inline preset variables.
                $padding = new \stdClass();
                foreach (PresetValues::SPACING_SIDES as $side) {
                    $property = 'padding-' . $side;
                    $slug = $this->values->matchBindingPresetSlug('spacing', null, $observed[$property] ?? null);
                    if (null === $slug || array() !== array_filter($d->declarations, static fn(array $declaration): bool => str_starts_with($declaration[0], 'padding')) || !$this->cascade->safe($property, $tokens, array(), true, true)) continue;
                    $padding->{$side} = 'var:preset|spacing|' . $slug;
                }
                if (array() !== get_object_vars($padding)) {
                    if (!isset($style->spacing) || !$style->spacing instanceof \stdClass) $style->spacing = new \stdClass();
                    $style->spacing->padding = $padding;
                    foreach (get_object_vars($padding) as $side => $value) {
                        $d->declarations[] = array('padding-' . $side, 'var(--wp--preset--spacing--' . substr((string) $value, strlen('var:preset|spacing|')) . ')');
                        ++$d->bound;
                    }
                }
            }
        }
        $gap = $style->spacing->blockGap ?? null;
        if (!$isLink && is_string($gap) && !str_starts_with($gap, 'var:')) {
            $slug = $this->values->matchBindingPresetSlug('spacing', $gap, null);
            if (null !== $slug && $this->cascade->safe('gap', $tokens, array(), true)) {
                $style->spacing->blockGap = 'var:preset|spacing|' . $slug;
                ++$d->bound;
            }
        }
    }

    /**
     * The bound block delimiter and its rewritten tag.
     *
     * @param list<string> $authoredKeys
     * @return array{0:string,1:int,2:int,3:string}
     */
    private function boundBlock(PresetBlockDraft $d, array $authoredKeys, int $tagStart, int $tagEnd): array
    {
        $name = $d->name;
        $html = $d->html;
        $classes = $d->classes;
        $attributes = $d->attributes;
        $style = $d->style;
        $this->tally->bound += $d->bound;
        if (array() !== get_object_vars($style)) $attributes->style = $style;
        if (isset($attributes->style)) PresetMarkup::prune($attributes);
        $attributes = self::withBoundOrder($attributes, $authoredKeys);
        $newStyle = PresetValues::declarationText($d->declarations);
        $newHtml = PresetMarkup::withAttribute($html, 'style', '' === $newStyle ? null : $newStyle);
        if (array() !== $d->addClasses || array() !== $d->dropClasses) {
            $current = array_diff(preg_split('/\s+/', trim($classes)) ?: array(), $d->dropClasses);
            $newHtml = PresetMarkup::withAttribute($newHtml, 'class', implode(' ', array_values(array_unique(array_filter(array_merge($current, $d->addClasses), static fn(string $class): bool => '' !== $class)))));
        }
        $delimiter = '<!-- wp:' . $name . (array() === get_object_vars($attributes) ? '' : ' ' . BlockAttributes::encode($attributes)) . ' -->';
        return array($delimiter, $tagStart, $tagEnd, $newHtml);
    }

    /**
     * The opening tag that carries the block's style support output.
     *
     * @return array{0:int,1:int,2:string}|null
     */
    private function styledTag(string $name, string $markup, int $after): ?array
    {
        if (in_array($name, self::LINK_BLOCKS, true)) {
            // The wrapper div comes first; the styled link must be its first
            // child, before any nested block delimiter.
            if (1 !== preg_match('/\G\s*<div\b[^>]*>\s*(<(?:a|button)\b[^>]*\bwp-block-button__link\b[^>]*>)/', $markup, $match, PREG_OFFSET_CAPTURE, $after)) return null;
            return array($match[1][1], $match[1][1] + strlen($match[1][0]), $match[1][0]);
        }
        if (1 !== preg_match('/\G\s*(<[a-z][a-z0-9-]*\b[^>]*>)/i', $markup, $match, PREG_OFFSET_CAPTURE, $after)) return null;
        return array($match[1][1], $match[1][1] + strlen($match[1][0]), $match[1][0]);
    }

    /**
     * Whether adding `has-background` keeps the block's padding: the block
     * already has the class, its core style does not pad it, or every side
     * is set by an inline declaration or an author rule for its class list.
     *
     * @param list<array{0:string,1:string}> $declarations
     * @param array<string,string> $observed
     */
    private function keepsPaddingWithBackground(string $name, string $classes, array $declarations, array $observed): bool
    {
        if (!in_array($name, self::BACKGROUND_PADDED_BLOCKS, true) || in_array('has-background', preg_split('/\s+/', $classes) ?: array(), true)) return true;
        foreach (PresetValues::SPACING_SIDES as $side) {
            $inline = array() !== array_filter($declarations, static fn(array $declaration): bool => in_array($declaration[0], array('padding', 'padding-' . $side), true));
            if (!$inline && '' === ($observed['padding-' . $side] ?? '')) return false;
        }
        return true;
    }

    /**
     * Whether a button's literal colour is exactly what the `button` element
     * style renders (DesignSystem::unanimousElements()), so the block can
     * drop it and render through Global Styles. That needs the element value
     * to be this token and, when an interaction-state rule restyles the
     * colour, the element's `:hover` value too. An unconditional author class
     * that bindStylesheet() will bind to the same token also renders the
     * value, without requiring unanimous button colours. In either case a
     * preset class (`!important`) would mask the state rule; the other
     * checks of safe() still apply.
     *
     * @param array<string,true> $tokens
     */
    private function rendersThroughElement(string $name, string $key, string $slug, string $property, array $tokens): bool
    {
        if ('button' !== $name) return false;
        $element = $this->system->elements['button'] ?? array();
        $field = 'text' === $key ? 'color' : 'background';
        if ('' === $slug) return false;
        $throughClass = false;
        foreach ($this->cascade->classColorDeclarations() as $class => $properties) {
            if (!isset($tokens['class:' . $class]) && !isset($tokens['class:' . EngineMarker::subjectClassClass($class)])) continue;
            foreach ('background-color' === $property ? array('background-color', 'background') : array($property) as $candidate) {
                foreach ($properties[$candidate] ?? array() as $value) {
                    // The same resolver and token lookup as bindStylesheet():
                    // only a rule that will read this exact preset is evidence.
                    if ($this->values->matchValuePresetSlug('color', $this->values->resolve($value)) !== $slug) return false;
                    $throughClass = true;
                }
            }
        }
        if (!$throughClass) {
            if (!isset($element[$field]) || $this->system->colorSlug($element[$field]) !== $slug) return false;
            $stated = false;
            foreach (PresetCascade::families($property) as $family) $stated = $stated || $this->cascade->stateMatches($family, $tokens);
            if ($stated && !isset($element['hover_' . $field])) return false;
        }
        return $this->cascade->safe($property, $tokens, array(), false, false, $reason, true);
    }

    /**
     * Whether an unconditional single-class rule for one of this block's
     * author classes declares the colour property.
     *
     * @param array<string,true> $tokens
     */
    private function classDeclaresColor(string $property, array $tokens): bool
    {
        foreach ($this->cascade->classColorDeclarations() as $class => $properties) {
            if (!isset($tokens['class:' . $class]) && !isset($tokens['class:' . EngineMarker::subjectClassClass($class)])) continue;
            foreach ('background-color' === $property ? array('background-color', 'background') : array($property) as $candidate) {
                if (array() !== ($properties[$candidate] ?? array())) return true;
            }
        }
        return false;
    }

    /**
     * Whether the block's own author class paints exactly this literal, so
     * the literal only duplicates it. A button's colours sit on its link,
     * which carries the author class or its subject class. Other blocks
     * qualify only for text and border colour, and only through a class on
     * the very element that carries the inline style (`$classes`): their
     * background preset class also changes core padding.
     *
     * @param array<string,true> $tokens
     */
    private function rendersThroughClass(string $name, string $property, string $literal, array $tokens, string $classes = ''): bool
    {
        // Source classes remain analysis evidence, but their ordinary rules
        // are not delivered on captured routes. They cannot replace inline paint.
        $button = 'button' === $name;
        if (!$button && (!in_array($name, self::CLASS_RENDERED_BLOCKS, true) || !in_array($property, array('color', 'border-color'), true))) return false;
        $color = CssColor::parse($this->values->resolve($literal));
        if (null === $color) return false;
        $own = array_flip(preg_split('/\s+/', trim($classes)) ?: array());
        $found = false;
        foreach ($this->cascade->classColorDeclarations() as $class => $properties) {
            if ($button ? !isset($tokens['class:' . $class]) && !isset($tokens['class:' . EngineMarker::subjectClassClass($class)]) : !isset($own[$class])) continue;
            foreach ('background-color' === $property ? array('background-color', 'background') : array($property) as $candidate) {
                foreach ($properties[$candidate] ?? array() as $value) {
                    if (CssColor::parse($this->values->resolve($value)) !== $color) return false;
                    $found = true;
                }
            }
        }
        return $found && $this->cascade->safe($property, $tokens, array(), false, false, $reason, true);
    }

    /**
     * Properties whose value another device document writes inline through
     * capture device-inline evidence. They stay inline declarations, which
     * the runtime's per-device style can replace.
     *
     * @param list<array{0:string,1:string}> $declarations
     * @return array<string, true>
     */
    private function deviceOverriddenProperties(\stdClass $attributes, array $declarations): array
    {
        $evidence = $attributes->metadata->blocksEngineRuntimeAttributes->{CaptureEvidence::DEVICE_INLINE} ?? null;
        $devices = is_string($evidence) ? json_decode($evidence, true) : null;
        if (!is_array($devices)) return array();
        $base = array_column($declarations, 1, 0);
        $overridden = array();
        foreach ($devices as $deviceStyle) {
            if (!is_string($deviceStyle)) continue;
            $device = array_column(PresetValues::declarationPairs($deviceStyle), 1, 0);
            foreach (array_keys($base + $device) as $property) {
                if (($base[$property] ?? null) !== ($device[$property] ?? null)) $overridden[$property] = true;
            }
        }
        return $overridden;
    }

    /**
     * Font families bind only once the theme defaults are known, so a block
     * can be bound in two passes. The attributes binding writes take one
     * order, at the place the first of them was authored, so the bytes do not
     * depend on how many passes bound the block: a runtime anchor bound once
     * still finds the page block bound twice.
     *
     * @param list<string> $authoredKeys
     */
    private static function withBoundOrder(\stdClass $attributes, array $authoredKeys): \stdClass
    {
        $keys = array_keys(get_object_vars($attributes));
        $bound = array_values(array_intersect(self::BOUND_ATTRIBUTES, $keys));
        $order = array();
        foreach (array_merge(array_intersect($authoredKeys, $keys), array_diff($keys, $authoredKeys)) as $key) {
            if (!in_array($key, $bound, true)) $order[] = $key;
            elseif (!in_array($bound[0], $order, true)) array_push($order, ...$bound);
        }
        $result = new \stdClass();
        foreach ($order as $key) $result->{$key} = $attributes->{$key};
        return $result;
    }
}
