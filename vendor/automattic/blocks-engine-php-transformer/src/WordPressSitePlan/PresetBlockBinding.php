<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Applies presets to a block's attributes and serialized style carrier. @internal */
final class PresetBlockBinding
{
    /** Blocks whose colour, font-size and spacing support serializes on the wrapper. */
    private const WRAPPER_BLOCKS = array('paragraph', 'heading', 'group', 'cover', 'columns', 'column', 'list', 'list-item', 'quote', 'buttons');

    /** core/button serializes colour and padding on its inner link. */
    public const LINK_BLOCKS = array('button');

    /** Blocks whose text colour support serializes on an element inside the wrapper: core/table's `<table>`. */
    private const INNER_COLOR_BLOCKS = array('table');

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
    public const CLASS_SUPPORTS = array(
        'paragraph' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'heading' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'group' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'list' => array('text', 'background', 'fontSize', 'fontFamily', 'padding'),
        'list-item' => array('text'),
        'quote' => array('text', 'background', 'fontSize', 'fontFamily'),
        'columns' => array('text', 'background', 'padding'),
        'column' => array('text', 'background', 'padding'),
        'button' => array('text', 'background', 'padding'),
        'table' => array('text'),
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
     * @param bool $colorsOnly Skip general typography and layout binding in provider-owned readable blocks.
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
        $className = is_string($attributes->className ?? null) ? $attributes->className : '';
        // What these classes give is one device's value where the capture
        // overlay swaps them; bound inline it would outrank the other device's.
        // A family every device's classes state is still the block's own.
        $observed = $this->cascade->classStyles[PresetCascade::authoredClassKey($className)] ?? array();
        $deviceClasses = $attributes->metadata->blocksEngineRuntimeAttributes->{CaptureEvidence::DEVICE_CLASS} ?? null;
        if (null !== $deviceClasses) $observed = isset($observed['font-family']) && is_string($deviceClasses) && $this->cascade->devicesShareFamily($deviceClasses) ? array('font-family' => $observed['font-family']) : array();
        $paintedBy = $className;
        if (array() === $observed && in_array($name, array('paragraph', 'heading', 'group'), true) && str_contains($className, 'be-inline-geometry-') && null === $deviceClasses) {
            // A geometry carrier states a block's box, never its colour or
            // family, so those are still what its authored classes render.
            $authored = preg_replace('/(?<!\S)be-inline-geometry-[a-f0-9]{16}(?:-[a-f0-9]{16})?(?!\S)/', '', $className) ?? $className;
            $paintedBy = $authored;
            $observed = array_intersect_key($this->cascade->classStyles[PresetCascade::authoredClassKey($authored)] ?? array(), array('color' => true, 'font-family' => true));
            // A group's own value may come from a wrapper folded into it.
            if ('group' === $name) {
                if (isset($attributes->style->color->text)) unset($observed['color']);
                if (isset($attributes->style->typography->fontFamily)) unset($observed['font-family']);
            }
        }
        $dependent = $attributes->metadata->{RenderMetadataVocabulary::DEVICE_DEPENDENT_PROPERTIES} ?? null;
        $blocked = is_string($dependent) ? array_fill_keys(explode(' ', $dependent), true) : array();
        if (isset($blocked['background'])) $blocked['background-color'] = true;
        $observed = array_diff_key($observed, $blocked);
        // Text blocks only: within one document, conversion gives just these
        // their own colour when their class list paints several.
        if (isset($observed['color']) && in_array($name, array('paragraph', 'heading'), true)) $observed['color'] = $this->cascade->textColorObservation($paintedBy);
        if (!isset($attributes->style) && array() === $observed) return null;
        if (isset($attributes->style) && !$attributes->style instanceof \stdClass) return null;

        $tag = $this->styledTag($name, $markup, $after);
        if (null === $tag) {
            $this->refuseLiteralColors($attributes);
            return null;
        }
        [$tagStart, $tagEnd, $html] = $tag;
        $source = substr($markup, $tagStart, $tagEnd - $tagStart);
        $classes = (string) PresetMarkup::attribute($html, 'class');
        $declarations = PresetValues::declarationPairs((string) PresetMarkup::attribute($html, 'style'));
        $tokens = $this->cascade->tagTokens($html, $classes . ' ' . (is_string($attributes->className ?? null) ? $attributes->className : ''), true);
        $supports = self::CLASS_SUPPORTS[$name] ?? array();
        $isLink = in_array($name, self::LINK_BLOCKS, true);
        $style = $attributes->style ?? new \stdClass();
        $deviceInline = $this->deviceInlineProperties($attributes, $declarations);

        $variation = $isLink && null !== $this->system->buttonVariationSlug() && $this->buttons->matchesButtonVariation($style);
        $buttonLook = $isLink && (isset($this->system->elements['button']) || $variation);
        $d = new PresetBlockDraft($name, $html, $classes, $attributes, $style, $declarations, $tokens, $observed, $supports, $isLink, $deviceInline, $buttonLook);
        if (!$colorsOnly && array() === $blocked) $this->buttons->bindButtonLook($d, $variation);
        $this->bindColorPresets($d, $blocked);
        if (!isset($blocked['background']) && !isset($blocked['background-color'])) $this->bindGradientPreset($d);
        if (!isset($blocked['color'])) $this->bindLinkColor($d);
        if (!$colorsOnly) {
            $bindWrapperOrLink = $isLink || in_array($name, self::WRAPPER_BLOCKS, true);
            if ($bindWrapperOrLink) $this->bindBorderColors($d);
            if ($bindWrapperOrLink || in_array($name, self::TYPOGRAPHY_BLOCKS, true)) $this->bindTypography($d, $blocked);
            if ($bindWrapperOrLink) $this->bindSpacing($d, $blocked);
        }
        if ($colorsOnly && in_array($name, self::WRAPPER_BLOCKS, true)) $this->bindReadableFontFamily($d);
        if (0 === $d->bound) return null;
        [$delimiter, $boundTag] = $this->boundBlock($d, $authoredKeys);
        return array($delimiter, $tagStart, $tagEnd, str_replace($html, $boundTag, $source));
    }

    /** Keep the provider's inline cascade slot and the complete fallback stack. */
    private function bindReadableFontFamily(PresetBlockDraft $d): void
    {
        $family = $d->style->typography->fontFamily ?? null;
        if (!is_string($family) || isset($d->attributes->fontFamily)) return;
        $stack = PresetValues::withoutImportant($family);
        foreach ($this->system->fontFamilies as $preset) {
            // A quoted family name and an unquoted generic keyword need
            // not render alike; compare the CSS, not just the family names.
            if ($preset['fontFamily'] !== $stack) continue;
            if (!$this->cascade->safe('font-family', $d->tokens, array(), true, false, $reason, true)) return;
            // The provider can write the attribute value directly into CSS.
            $variable = 'var(--wp--preset--font-family--' . $preset['slug'] . ')' . (PresetValues::isImportant($family) ? ' !important' : '');
            if (!PresetValues::replaceDeclaration($d->declarations, 'font-family', $family, $variable)) return;
            $d->style->typography->fontFamily = $variable;
            ++$d->bound;
            return;
        }
    }

    /**
     * Text and background colours as palette attributes and preset classes,
     * or as inline preset variables when a class would mask a state rule.
     * @param array<string,true> $blocked Properties owned by device replay.
     */
    private function bindColorPresets(PresetBlockDraft $d, array $blocked): void
    {
        $name = $d->name;
        $html = $d->html;
        $classes = $d->classes;
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $deviceInline = $d->deviceInline;
        $buttonLook = $d->buttonLook;
        $attributes = $d->attributes;
        $style = $d->style;
        $presets = array(
            'text' => array('textColor', 'color', 'color', 'has-text-color', 'has-%s-color'),
            'background' => array('backgroundColor', 'background-color', 'background-color', 'has-background', 'has-%s-background-color'),
        );
        foreach ($presets as $key => [$attribute, $property, $observedProperty, $flagClass, $presetClass]) {
            if (isset($attributes->{$attribute})) continue;
            $literal = $style->color->{$key} ?? null;
            // A core preset class is !important and would mask the value the
            // device-inline runtime writes for another device. A literal
            // binds in the inline slot that runtime replaces.
            $perDevice = isset($deviceInline[$property]) || ('background' === $key && isset($deviceInline['background']));
            // An ancestor-driven value cannot be frozen on this block. A
            // literal in the block's own replaceable slot can bind in place.
            if ($perDevice && !is_string($literal)) continue;
            if (isset($blocked[$property]) && (!$perDevice || str_contains((string) $literal, 'var('))) continue;
            // Text, and a background the block carries itself or no author
            // class on it paints, may name a near shade's derived token: the
            // block's own declaration masks a class rule's derivation. A
            // background only a class paints keeps its stylesheet derivation.
            $kind = 'text' === $key || is_string($literal) || !$this->classDeclaresColor($property, $tokens) ? 'block-color' : 'color';
            if ($buttonLook && null === $literal && $this->buttons->matchesButtonElement($property, (string) ($observed[$observedProperty] ?? ''))) continue;
            if (is_string($literal) && str_starts_with($literal, 'var:')) continue;
            if (is_string($literal) && $this->cascade->safe($property, $tokens, array(), true, false, $derivedReason, true) && $this->values->inlineDerivedColor($style->color, $key, $d->declarations, $property, $literal)) {
                ++$d->bound;
                continue;
            }
            if (!in_array($name, array_merge(self::WRAPPER_BLOCKS, self::LINK_BLOCKS, self::INNER_COLOR_BLOCKS), true)) {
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
                // author class on this block declares otherwise is that
                // class's value, not block-only evidence, and stays as
                // authored. Text that only repeats its class's own paint is
                // that paint serialized on the block (withBlockColors() made
                // the token from it), so it binds; class-painted backgrounds
                // stay under stylesheet ownership.
                if ($this->classDeclaresColor($property, $tokens, 'text' === $key ? $literal : null)) continue;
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
            if (null !== $slug && ($inlineOnly || (is_string($literal) && $perDevice))) {
                // Resolving custom properties proves the colour, not that an
                // !important preset class is equivalent to the authored inline
                // declaration. Keep its cascade slot (and avoid adding core's
                // background presentation) when binding that evidence. Backgrounds
                // retain the existing class/element ownership checks below.
                // A literal another device's inline style replaces needs the
                // same slot: a class would keep painting on that device.
                if ($this->cascade->safe($property, $tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) ++$d->bound;
                else $this->tally->refuse($reason ?? 'inconsistent_source');
                continue;
            }
            if (isset($blocked[$property])) continue;
            if (null === $slug && null === $literal && 'text' === $key && $this->stateDerivedClassColor($d, $this->values->derivedBindingSlug($observation))) continue;
            if (null === $slug && null === $literal && 'text' === $key && 'no_matching_token' === $reason && $this->stateClassColor($d, (string) $observation)) continue;
            $safe = null !== $slug && $this->cascade->safe($property, $tokens, array_map(static fn(string $class): string => sprintf($class, $slug), $added), false, false, $reason);
            if (null === $slug && is_string($literal) && 'text' === $key && 'no_matching_token' === $reason && $this->ownsClassColor($d, $literal)) {
                // The block's own literal is what its colour control edits;
                // it stays even where a class paints the same.
                $this->tally->refuse($reason);
                continue;
            }
            // A state rule that declares this same token repeats the resting
            // colour. The block can then state it (below) and masks nothing.
            $repeated = !$safe && 'state_variant' === $reason && null !== $slug && is_string($literal)
                && $this->cascade->statesRepeat($property, $tokens, fn(string $value): bool => $this->values->matchValuePresetSlug('color', $this->values->resolve($value)) === $slug);
            if (!$safe && !$repeated && is_string($literal) && ($this->rendersThroughClass($name, $property, $literal, $tokens, $classes) || ('state_variant' === $reason && $this->rendersThroughElement($name, $key, $slug ?? $this->values->matchValuePresetSlug('color', $this->values->resolve($literal)) ?? '', $property, $tokens)))) {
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
            if (!$safe && 'important' === $reason && null !== $slug && is_string($literal) && $this->importantRulesPaint($property, $slug, $tokens, array_map(static fn(string $class): string => sprintf($class, $slug), $added))
                && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) {
                // The `!important` rules restate this block's own colour (a
                // capture's phone rule, a generated geometry carrier), and
                // bindStylesheet() reads them from the same token. The inline
                // preset variable keeps the literal's cascade slot, so every
                // width and state paints as before and all follow the token.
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
            if (!$safe && 'style_selector' === $reason && null !== $slug && is_string($literal)
                && null === CssColor::lightDark($literal) && $slug === $this->values->matchValuePresetSlug('color', $literal)
                && PresetMarkup::attribute($html, 'style') === PresetValues::declarationText($d->declarations)
                && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true)
                && $this->values->inlinePreset($style->color, $key, 'color', $slug, $d->declarations, $property, $literal)) {
                // A selector that reads the declaration's presence still sees
                // it in the same inline slot. A reader of its value (or an
                // unproven literal) must keep the original declaration.
                ++$d->bound;
                continue;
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
     * State on a paragraph or heading the text colour only a class paints and
     * no palette colour names, so its colour control shows and edits it.
     */
    private function stateClassColor(PresetBlockDraft $d, string $color): bool
    {
        return $this->ownsClassColor($d, $color) && $this->stateTextColor($d, $color);
    }

    /**
     * State on any block the tint or near shade only its class paints and the
     * palette has no room for (DesignSystem::withinOwnerScale()). It has no
     * preset class, so the block holds its custom property, which still
     * follows the palette colour. State and `!important` rules keep the
     * colour in the stylesheet.
     */
    private function stateDerivedClassColor(PresetBlockDraft $d, ?string $slug): bool
    {
        return null !== $slug && $this->cascade->safe('color', $d->tokens, array('has-text-color'), false, true)
            && $this->stateTextColor($d, 'var(--wp--custom--color--' . $slug . ')');
    }

    /** Add a text colour to a block that declares none. */
    private function stateTextColor(PresetBlockDraft $d, string $color): bool
    {
        if (array() !== array_filter($d->declarations, static fn(array $declaration): bool => 'color' === $declaration[0])) return false;
        if (!($d->style->color ?? null) instanceof \stdClass) $d->style->color = new \stdClass();
        $d->style->color->text = $color;
        $d->declarations[] = array('color', $color);
        $d->addClasses[] = 'has-text-color';
        ++$d->bound;
        return true;
    }

    /** Whether a text block may state a colour no palette colour names: no state or `!important` rule repaints it. */
    private function ownsClassColor(PresetBlockDraft $d, string $color): bool
    {
        return in_array($d->name, array('paragraph', 'heading'), true) && CssColor::opaque($color)
            && $this->cascade->safe('color', $d->tokens, array('has-text-color'), false, true);
    }

    /**
     * Whether every `!important` rule that keeps a preset class off the
     * element paints this token itself. A rule with another value would
     * hide the token, so its block keeps the literal.
     *
     * @param array<string,true> $tokens
     * @param list<string> $addedClasses
     */
    private function importantRulesPaint(string $property, string $slug, array $tokens, array $addedClasses): bool
    {
        foreach ($this->cascade->importantValues($property, $tokens, $addedClasses) as $value) {
            if ($this->values->matchValuePresetSlug('color', $this->values->resolve($value)) !== $slug) return false;
        }
        return true;
    }

    /**
     * A block gradient equal to a gradient preset (DesignSystem::
     * withBlockGradients()) as its inline preset variable
     * (`var:preset|gradient|<slug>`). The declaration keeps its place in the
     * cascade and paints the same gradient, so state, media and class rules
     * resolve exactly as before; no `!important` preset class is added.
     */
    private function bindGradientPreset(PresetBlockDraft $d): void
    {
        if (!in_array($d->name, array_merge(self::WRAPPER_BLOCKS, self::LINK_BLOCKS), true)) return;
        $literal = $d->style->color->gradient ?? null;
        if (!is_string($literal) || str_starts_with($literal, 'var:')) return;
        $slug = $this->system->gradientSlug($literal);
        if (null === $slug) return;
        if ($this->cascade->safe('background', $d->tokens, array(), true, false, $reason, true) && $this->values->inlinePreset($d->style->color, 'gradient', 'gradient', $slug, $d->declarations, 'background', $literal)) ++$d->bound;
        else $this->tally->refuse($reason ?? 'inconsistent_source');
    }

    /**
     * A link colour control, at rest or on hover, equal to a palette preset names that preset.
     * Core prints the control as its own elements rule, never in the saved
     * markup, so the reference paints the same value from the same rule.
     */
    private function bindLinkColor(PresetBlockDraft $d): void
    {
        $link = $d->style->elements->link ?? null;
        foreach (array($link->color ?? null, $link->{':hover'}->color ?? null) as $color) {
            $literal = $color instanceof \stdClass ? ($color->text ?? null) : null;
            if (!is_string($literal) || str_starts_with($literal, 'var:')) continue;
            $slug = $this->values->matchBindingPresetSlug('color', $literal, null);
            $derived = null === $slug ? $this->system->derivedColorSlug($this->values->resolve($literal)) : null;
            if (null === $slug && null === $derived) continue;
            $color->text = null === $slug ? 'var(--wp--custom--color--' . $derived . ')' : 'var:preset|color|' . $slug;
            ++$d->bound;
        }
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
            if (null !== $slug ? $this->values->inlinePreset($group, 'color', 'color', $slug, $d->declarations, $property, $literal) : $this->values->inlineDerivedColor($group, 'color', $d->declarations, $property, $literal)) ++$d->bound;
        }
    }

    /**
     * Font size and family as preset attributes and classes, or as inline
     * preset variables where a class would change the cascade.
     * @param array<string,true> $blocked
     */
    private function bindTypography(PresetBlockDraft $d, array $blocked): void
    {
        $html = $d->html;
        $classes = $d->classes;
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $isLink = $d->isLink;
        $deviceInline = $d->deviceInline;
        $attributes = $d->attributes;
        $style = $d->style;
        $typography = array(
            'fontSize' => array('fontSize', 'font-size', 'has-%s-font-size'),
            'fontFamily' => array('fontFamily', 'font-family', 'has-%s-font-family'),
        );
        foreach ($typography as $key => [$attribute, $property, $presetClass]) {
            if ('fontFamily' === $key && !$this->themeDefaultsReady) continue;
            $literal = $style->typography->{$key} ?? null;
            // As with colours, keep replay-dependent values under source
            // ownership except for literals in the runtime's replaceable slot.
            if (isset($deviceInline[$property]) && !is_string($literal)) continue;
            if (isset($blocked[$property]) && (!isset($deviceInline[$property]) || str_contains((string) $literal, 'var('))) continue;
            $supplemental = 'fontSize' === $key ? $this->system->fontSizes : $this->system->fontFamilies;
            foreach ($supplemental as $preset) {
                if (0 !== $preset['weight'] || !is_string($literal) || isset($attributes->{$attribute})) continue;
                // Bound by an earlier pass. A page is bound again once the theme
                // is settled, while the markup a runtime binding quotes from it is
                // bound once; a second pass must not write the size another way.
                if ('fontSize' === $key && PresetValues::withoutImportant($literal) === 'var(--wp--preset--font-size--' . $preset['slug'] . ')') continue 2;
                $value = 'fontSize' === $key ? $preset['size'] : $preset['fontFamily'];
                if (PresetValues::withoutImportant($literal) !== $value) continue;
                if ($this->cascade->safe($property, $tokens, array(), true) && $this->values->inlinePreset($style->typography, $key, $property, $preset['slug'], $d->declarations, $property, $literal)) ++$d->bound;
                continue 2;
            }
            if ($isLink) {
                // Keep button typography inline: preset classes would change
                // priority and the link's font reset. An exact variable in the
                // existing declaration preserves compact variants too; it does
                // not need a matching class rule to prove its resting value.
                if (isset($attributes->{$attribute})) continue;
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
                $slug = is_string($literal) && !str_starts_with($literal, 'var:') ? ('fontSize' === $key ? $this->values->exactFontSizeSlug($this->values->keywordFontSize($this->values->resolve($literal))) : $this->values->matchBindingPresetSlug($property, $literal, null)) : null;
                if (null !== $slug && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $slug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            if (isset($attributes->{$attribute})) continue;
            // The responsive typography carrier owns the base and media
            // declarations. A core size class is !important and would freeze
            // it at one step; bind its stylesheet declarations instead.
            if ('fontSize' === $key && str_contains($classes, 'blocks-engine-responsive-typography-')) continue;
            if (is_string($literal) && str_starts_with($literal, 'var:')) continue;
            if (!is_string($literal) && !in_array($key, $supports, true)) continue;
            $observation = $observed[$property] ?? null;
            // A family serialized on this block is its own, whatever other
            // elements with its class list render in their contexts. safe()
            // below still refuses state and `!important` rules. Nor can an
            // ordinary breakpoint rule replace an inline family; an
            // `!important` one keeps winning over the inline preset.
            if ('fontFamily' === $key && is_string($literal) && in_array($observation, array('!', '!context', '!breakpoint'), true)) $observation = null;
            $slug = $this->values->matchBindingPresetSlug($property, 'fontSize' === $key && is_string($literal) ? $this->values->keywordFontSize($this->values->resolve($literal)) : $literal, $observation);
            if (null === $slug && 'fontFamily' === $key && is_string($literal)) $slug = $this->theme->headingTypefaceSlug($html, $this->values->resolve($literal));
            if (null === $slug) {
                // Class observations may vary across media or elements. An
                // existing inline size can still name an exact preset without
                // adding an important class or changing that cascade.
                $inlineSlug = 'fontSize' === $key && is_string($literal) ? $this->values->exactFontSizeSlug($this->values->keywordFontSize($this->values->resolve($literal))) : null;
                if (null !== $inlineSlug && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $inlineSlug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            // An `!important` inline literal outranks every author rule; a
            // preset class does not, so it keeps its inline slot.
            $important = is_string($literal) && PresetValues::isImportant($literal);
            // Nor may a class outlive the inline style another device swaps
            // out, unless the block needs none and inherits the family.
            $perDevice = is_string($literal) && isset($deviceInline[$property])
                && (isset($blocked[$property]) || 'fontFamily' !== $key || !$this->theme->inheritsFont($html, $this->values->resolve($literal), $tokens, true));
            if ($important || $perDevice || !$this->cascade->safe($property, $tokens, array(sprintf($presetClass, $slug)))) {
                if (is_string($literal) && $this->cascade->safe($property, $tokens, array(), true, false, $inlineReason, true) && $this->values->inlinePreset($style->typography, $key, $property, $slug, $d->declarations, $property, $literal)) ++$d->bound;
                continue;
            }
            if (is_string($literal)) {
                if (!PresetValues::removeDeclaration($d->declarations, $property, $literal)) continue;
                unset($style->typography->{$key});
            }
            // Element defaults own matching fonts; a preset class would pin
            // the block to the imported font after a Global Styles change.
            if ('fontFamily' !== $key || !$this->theme->inheritsFont($html, $this->values->resolve($literal ?? $observed[$property] ?? ''), $tokens, is_string($literal))) {
                $attributes->{$attribute} = $slug;
                $d->addClasses[] = sprintf($presetClass, $slug);
            }
            ++$d->bound;
        }
    }

    /**
     * Padding, margin and block gap as inline spacing preset variables.
     * @param array<string,true> $blocked
     */
    private function bindSpacing(PresetBlockDraft $d, array $blocked): void
    {
        $tokens = $d->tokens;
        $observed = $d->observed;
        $supports = $d->supports;
        $isLink = $d->isLink;
        $style = $d->style;
        foreach (array('padding', 'margin') as $box) {
            if (isset($blocked[$box]) || ($isLink && 'margin' === $box)) continue;
            $sides = $style->spacing->{$box} ?? null;
            if ($sides instanceof \stdClass) {
                foreach (PresetValues::SPACING_SIDES as $side) {
                    $value = $sides->{$side} ?? null;
                    if (!is_string($value) || str_starts_with($value, 'var:')) continue;
                    $property = $box . '-' . $side;
                    if (isset($blocked[$property])) continue;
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
        if (!$isLink && !isset($blocked['gap']) && !isset($blocked['row-gap']) && !isset($blocked['column-gap']) && is_string($gap) && !str_starts_with($gap, 'var:')) {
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
    private function boundBlock(PresetBlockDraft $d, array $authoredKeys): array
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
        return array($delimiter, $newHtml);
    }

    /**
     * The opening tag that carries the block's style support output, and the
     * range of markup to rewrite it in: core/tab-list repeats one tag for
     * every tab.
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
        if ('table' === $name) {
            if (1 !== preg_match('/\G\s*<figure\b[^>]*>\s*(<table\b[^>]*>)/', $markup, $match, PREG_OFFSET_CAPTURE, $after)) return null;
            return array($match[1][1], $match[1][1] + strlen($match[1][0]), $match[1][0]);
        }
        if ('tab-list' === $name) {
            $end = strpos($markup, '<!-- /wp:tab-list -->', $after);
            if (false === $end || 1 !== preg_match('/\G\s*<div\b[^>]*>\s*(<button\b[^>]*>)/', $markup, $match, PREG_OFFSET_CAPTURE, $after)) return null;
            return array($match[1][1], $end, $match[1][0]);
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
        if ($throughClass && 'color' === $property && !$this->paintsLinkText($tokens, fn(string $value): bool => $this->values->matchValuePresetSlug('color', $this->values->resolve($value)) === $slug)) return false;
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
    private function classDeclaresColor(string $property, array $tokens, ?string $except = null): bool
    {
        // A declaration painting exactly $except (an opaque literal) is
        // ignored: it is the value the caller already holds.
        $same = null !== $except && CssColor::opaque($this->values->resolve($except)) ? CssColor::hex($this->values->resolve($except)) : null;
        foreach ($this->cascade->classColorDeclarations() as $class => $properties) {
            if (!isset($tokens['class:' . $class]) && !isset($tokens['class:' . EngineMarker::subjectClassClass($class)])) continue;
            foreach ('background-color' === $property ? array('background-color', 'background') : array($property) as $candidate) {
                foreach ($properties[$candidate] ?? array() as $value) {
                    if (null === $same || $same !== CssColor::hex($this->values->resolve((string) $value))) return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a delivered rule paints this text colour on the button's link.
     *
     * @param array<string,true> $tokens
     * @param \Closure(string): bool $same
     */
    private function paintsLinkText(array $tokens, \Closure $same): bool
    {
        foreach ($this->cascade->buttonLinkTextColors($tokens) as $value) if ($same($value)) return true;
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
        if ($button && 'color' === $property && !$this->paintsLinkText($tokens, fn(string $value): bool => CssColor::parse($this->values->resolve($value)) === $color)) return false;
        return $found && $this->cascade->safe($property, $tokens, array(), false, false, $reason, true);
    }

    /**
     * Properties the capture's device runtime changes on another device by
     * replacing the block's whole inline style: the device writes another
     * value or drops the declaration. A literal of theirs binds in its inline
     * slot, which the runtime replaces as it replaced the literal. A preset
     * class would outlive the swap.
     *
     * @param list<array{0:string,1:string}> $declarations
     * @return array<string,true>
     */
    private function deviceInlineProperties(\stdClass $attributes, array $declarations): array
    {
        $evidence = $attributes->metadata->blocksEngineRuntimeAttributes->{CaptureEvidence::DEVICE_INLINE} ?? null;
        $devices = is_string($evidence) ? json_decode($evidence, true) : null;
        if (!is_array($devices)) return array();
        $base = array_column($declarations, 1, 0);
        $dropped = $attributes->metadata->{RenderMetadataVocabulary::DEVICE_DROPPED_INLINE} ?? null;
        $properties = is_string($dropped) ? array_fill_keys(explode(' ', $dropped), true) : array();
        foreach ($devices as $deviceStyle) {
            if (!is_string($deviceStyle)) continue;
            $device = array();
            foreach (PresetValues::declarationPairs($deviceStyle) as [$property, $value]) {
                // A shorthand that cannot be expanded still writes both.
                if ('font' === $property) $device = array_merge($device, CssFontShorthand::expand($value) ?: array('font-size' => null, 'font-family' => null));
                $device[$property] = $value;
            }
            foreach ($device as $property => $value) {
                if (null === $value || ($base[$property] ?? null) !== $value) $properties[$property] = true;
            }
            $properties += array_fill_keys(array_keys(array_diff_key($base, $device)), true);
        }
        return $properties;
    }

    /**
     * Font families bind only once the theme defaults are known, so a block
     * can be bound in two passes. The attributes binding writes take one
     * order, at the place the first of them was authored, so the bytes do not
     * depend on how many passes bound the block: a runtime anchor bound once
     * still finds the page block bound twice. That place holds when binding
     * empties the authored `style`, as one pass can where two do not.
     *
     * @param list<string> $authoredKeys
     */
    private static function withBoundOrder(\stdClass $attributes, array $authoredKeys): \stdClass
    {
        $keys = array_keys(get_object_vars($attributes));
        $bound = array_values(array_intersect(self::BOUND_ATTRIBUTES, $keys));
        $order = array();
        foreach (array_merge($authoredKeys, array_diff($keys, $authoredKeys)) as $key) {
            if (in_array($key, self::BOUND_ATTRIBUTES, true)) {
                if (array() !== $bound && !in_array($bound[0], $order, true)) array_push($order, ...$bound);
            } elseif (in_array($key, $keys, true)) $order[] = $key;
        }
        $result = new \stdClass();
        foreach ($order as $key) $result->{$key} = $attributes->{$key};
        return $result;
    }
}
