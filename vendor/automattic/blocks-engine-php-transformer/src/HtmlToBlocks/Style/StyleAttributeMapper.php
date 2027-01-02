<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;

/**
 * Translates a block element's resolved CSS declarations (inline style plus the
 * matched `<style>`/linked CSS rules the transformer already resolves) into the
 * canonical WordPress block style attribute OBJECT — never a raw `style` string.
 *
 * Core blocks expect a structured `style` object (style.typography / style.color /
 * style.spacing / style.border) plus the `layout` attribute, and they render that
 * object back to inline CSS + support classes in `save()`. Storing a raw inline
 * `style` STRING on a core block makes the stored HTML diverge from `save()`, so
 * the editor flags "unexpected or invalid content" for every styled element. This
 * generalizes the `ButtonStyleResolver` (#241) approach to all blocks (#261).
 *
 * Declarations that do not map to a block support (position, overflow, transform,
 * background images, etc.) are returned as `leftover` so the caller can drop them
 * and rely on the preserved `className` + carried CSS — they are NEVER emitted as
 * a raw `style` string. Declarations consumed by the block `layout` attribute
 * (display/flex/grid/gap) are dropped from the style object entirely.
 */
final class StyleAttributeMapper
{
    /**
     * CSS properties consumed by the block `layout` attribute rather than the
     * canonical `style` object. These are never emitted as inline style.
     */
    private const LAYOUT_PROPERTIES = array(
        'display',
        'flex-direction',
        'flex-flow',
        'flex-wrap',
        'justify-content',
        'justify-items',
        'align-content',
        'align-items',
        'place-content',
        'place-items',
        'gap',
        'row-gap',
        'column-gap',
        'grid-template-columns',
        'grid-template-rows',
        'grid-template-areas',
        'grid-auto-flow',
        'grid-auto-rows',
        'grid-auto-columns',
    );

    /**
     * Map resolved CSS declarations to canonical block style attributes.
     *
     * @param array<string, string> $declarations
     * @param null|callable(string): ?string $resolveValue
     * @return array{style: array<string, mixed>, attrs: array<string, string>, leftover: array<string, string>}
     */
    public function map(array $declarations, ?callable $resolveValue = null): array
    {
        $normalized = array();
        foreach ( $declarations as $name => $value ) {
            $name  = strtolower(trim((string) $name));
            $value = trim((string) $value);
            if ( '' !== $name && '' !== $value ) {
                $normalized[ $name ] = $value;
            }
        }

        $consumed = array();
        $style    = array();

        $typography = $this->typography($normalized, $consumed);
        if ( array() !== $typography ) {
            $style['typography'] = $typography;
        }

        $attrs = array();
        $color = $this->color($normalized, $consumed, $attrs, $resolveValue);
        if ( array() !== $color ) {
            $style['color'] = $color;
        }

        $spacing = array();
        $padding = $this->boxSides('padding', $normalized, $consumed);
        if ( array() !== $padding ) {
            $spacing['padding'] = $padding;
        }
        $margin = $this->boxSides('margin', $normalized, $consumed);
        if ( array() !== $margin ) {
            $spacing['margin'] = $margin;
        }
        if ( array() !== $spacing ) {
            $style['spacing'] = $spacing;
        }

        $dimensions = $this->dimensions($normalized, $consumed);
        if ( array() !== $dimensions ) {
            $style['dimensions'] = $dimensions;
        }

        $blockGap = $this->blockGap($normalized, $consumed);
        if ( '' !== $blockGap ) {
            $style['spacing']['blockGap'] = $blockGap;
        }

        $border = $this->border($normalized, $consumed, $resolveValue);
        if ( array() !== $border ) {
            $style['border'] = $border;
        }

        $shadow = trim((string) ($normalized['box-shadow'] ?? ''));
        if ( '' !== $shadow && $this->isSafeShadow($shadow) ) {
            $style['shadow'] = $shadow;
            $consumed['box-shadow'] = true;
        }

        $leftover = array();
        foreach ( $normalized as $name => $value ) {
            if ( isset($consumed[ $name ]) || in_array($name, self::LAYOUT_PROPERTIES, true) ) {
                continue;
            }
            $leftover[ $name ] = $value;
        }

        return array(
            'style'    => $style,
            'attrs'    => $attrs,
            'leftover' => $leftover,
        );
    }

    /**
     * Serialize a canonical block style object back to the inline CSS string and
     * the has-* support classes WordPress emits in `save()`. Keeping the rendered
     * markup in sync with the stored attribute object is what makes the block
     * validate in the editor.
     *
     * @param array<string, mixed> $style
     * @param bool $forSave Omit layout-owned declarations from saved markup.
     *                     The default also serves generated stylesheet callers.
     * @return array{classes: string, style: string}
     */
    public function serialize(array $style, bool $forSave = false): array
    {
        $classes      = array();
        $declarations = array();

        $colorStyle = ArrayField::array($style, 'color');
        $text       = trim((string) ($colorStyle['text'] ?? ''));
        $background = trim((string) ($colorStyle['background'] ?? ''));
        $gradient   = trim((string) ($colorStyle['gradient'] ?? ''));
        if ( '' !== $text ) {
            $classes[]      = 'has-text-color';
            $declarations[] = 'color:' . $text;
        }
        if ( '' !== $background ) {
            $classes[]      = 'has-background';
            $declarations[] = 'background-color:' . $background;
        }
        if ( '' !== $gradient ) {
            $classes[]      = 'has-background';
            $declarations[] = 'background:' . $gradient;
        }
        // Core's save() marks a link colour; elements support paints it at render.
        if ( $forSave && '' !== trim((string) ($style['elements']['link']['color']['text'] ?? '')) ) {
            $classes[] = 'has-link-color';
        }

        $border = ArrayField::array($style, 'border');
        if ( '' !== trim((string) ($border['color'] ?? '')) ) {
            $classes[]      = 'has-border-color';
            $declarations[] = 'border-color:' . trim((string) $border['color']);
        }
        if ( '' !== trim((string) ($border['style'] ?? '')) ) {
            $declarations[] = 'border-style:' . trim((string) $border['style']);
        }
        if ( '' !== trim((string) ($border['width'] ?? '')) ) {
            $declarations[] = 'border-width:' . trim((string) $border['width']);
        }
        if ( '' !== trim((string) ($border['radius'] ?? '')) ) {
            $declarations[] = 'border-radius:' . trim((string) $border['radius']);
        }
        // No class for a per-side color. The core style engine gives `classnames`
        // to the uniform `border.color` definition only, and `has-border-color`
        // is an all-sides signal: core's block-library `common.css` ships
        // `html :where(.has-border-color){border-style:solid}`, which would paint
        // the three unauthored sides at the initial `medium` width in
        // `currentColor` and grow the box by 6px.
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            $sideBorder = is_array($border[ $side ] ?? null) ? $border[ $side ] : array();
            if ( '' !== trim((string) ($sideBorder['color'] ?? '')) ) {
                $declarations[] = 'border-' . $side . '-color:' . trim((string) $sideBorder['color']);
            }
            if ( '' !== trim((string) ($sideBorder['style'] ?? '')) ) {
                $declarations[] = 'border-' . $side . '-style:' . trim((string) $sideBorder['style']);
            }
            if ( '' !== trim((string) ($sideBorder['width'] ?? '')) ) {
                $declarations[] = 'border-' . $side . '-width:' . trim((string) $sideBorder['width']);
            }
        }

        // Match the core style engine: dimensions precede spacing in save().
        $dimensions = ArrayField::array($style, 'dimensions');
        if ( '' !== trim((string) ($dimensions['minHeight'] ?? '')) ) {
            $declarations[] = 'min-height:' . trim((string) $dimensions['minHeight']);
        }
        if ( '' !== trim((string) ($dimensions['maxWidth'] ?? '')) ) {
            $declarations[] = 'max-width:' . trim((string) $dimensions['maxWidth']);
        }

        $spacing = ArrayField::array($style, 'spacing');
        foreach ( array( 'margin', 'padding' ) as $box ) {
            $sides = is_array($spacing[ $box ] ?? null) ? $spacing[ $box ] : array();
            foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
                $value = trim((string) ($sides[ $side ] ?? ''));
                if ( '' !== $value ) {
                    $declarations[] = $box . '-' . $side . ':' . $value;
                }
            }
        }
        // blockGap is rendered by layout support as scoped CSS, never by save().
        $blockGap = trim((string) ($spacing['blockGap'] ?? ''));
        if ( ! $forSave && '' !== $blockGap ) {
            $declarations[] = 'gap:' . $blockGap;
        }

        $typography    = ArrayField::array($style, 'typography');
        $typographyMap = array(
            'fontFamily'    => 'font-family',
            'fontSize'      => 'font-size',
            'fontWeight'    => 'font-weight',
            'lineHeight'    => 'line-height',
            'letterSpacing' => 'letter-spacing',
            'textTransform' => 'text-transform',
            'textDecoration' => 'text-decoration',
            'fontStyle'     => 'font-style',
        );
        foreach ( $typographyMap as $attrName => $cssName ) {
            $value = trim((string) ($typography[ $attrName ] ?? ''));
            if ( '' !== $value ) {
                $declarations[] = $cssName . ':' . $value;
            }
        }
        if ( '' !== trim((string) ($style['shadow'] ?? '')) ) {
            $declarations[] = 'box-shadow:' . trim((string) $style['shadow']);
        }

        return array(
            'classes' => implode(' ', array_values(array_unique($classes))),
            'style'   => implode(';', $declarations),
        );
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     * @return array<string, string>
     */
    private function typography(array $declarations, array &$consumed): array
    {
        $typography = array();
        $map = array(
            'font-family'     => 'fontFamily',
            'font-size'       => 'fontSize',
            'font-weight'     => 'fontWeight',
            'line-height'     => 'lineHeight',
            'letter-spacing'  => 'letterSpacing',
            'text-transform'  => 'textTransform',
            'text-decoration' => 'textDecoration',
            'font-style'      => 'fontStyle',
        );

        foreach ( $map as $cssName => $attrName ) {
            $value = trim((string) ($declarations[ $cssName ] ?? ''));
            if ( '' !== $value ) {
                $typography[ $attrName ] = $value;
                $consumed[ $cssName ]    = true;
            }
        }

        return $typography;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     * @return array<string, string>
     */
    private function color(array $declarations, array &$consumed, array &$attrs, ?callable $resolveValue): array
    {
        $color = array();

        if ( isset($declarations['color']) ) {
            $text = $this->cssColor($declarations['color'], $resolveValue);
            if ( '' !== $text ) {
                $consumed['color'] = true;
                $preset = $this->presetColorSlug($text);
                if ( '' !== $preset ) {
                    $attrs['textColor'] = $preset;
                } else {
                    $color['text'] = $text;
                }
            }
        }

        $textClippedBackground = in_array(strtolower(trim((string) ($declarations['background-clip'] ?? ''))), array('text'), true)
            || in_array(strtolower(trim((string) ($declarations['-webkit-background-clip'] ?? ''))), array('text'), true);
        $gradient = $textClippedBackground ? '' : $this->gradient($declarations, $consumed);
        $background = $this->backgroundColor($declarations, $consumed, $resolveValue);
        if ( '' !== $background ) {
            $preset = $this->presetColorSlug($background);
            if ( '' !== $preset ) {
                $attrs['backgroundColor'] = $preset;
            } else {
                $color['background'] = $background;
            }
        }
        if ( '' !== $gradient ) {
            $color['gradient'] = $gradient;
        }

        return $color;
    }

    /**
     * Gutenberg stores preset colors as top-level block attrs, not custom inline
     * style values. Accept both serialized support syntax and CSS custom props.
     */
    private function presetColorSlug(string $value): string
    {
        $value = trim($value);
        if ( preg_match('/^var:preset\|color\|([a-z0-9_-]+)$/i', $value, $match) ) {
            return $this->safePresetColorSlug(strtolower($match[1]));
        }
        if ( preg_match('/^var\(\s*--wp--preset--color--([a-z0-9_-]+)\s*\)$/i', $value, $match) ) {
            return $this->safePresetColorSlug(strtolower($match[1]));
        }

        return '';
    }

    private function safePresetColorSlug(string $slug): string
    {
        return 'text' === $slug ? '' : $slug;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     */
    private function blockGap(array $declarations, array &$consumed): string
    {
        $row = trim((string) ($declarations['row-gap'] ?? ''));
        $column = trim((string) ($declarations['column-gap'] ?? ''));
        if ( '' === trim((string) ($declarations['gap'] ?? '')) && '' !== $row && '' !== $column && $row !== $column
            && ! CssValueInspector::isImportant($row) && ! CssValueInspector::isImportant($column) ) {
            // One value would stand for both axes, so state the shorthand the
            // two longhands make, as an authored two-value `gap` is kept.
            $consumed['row-gap'] = $consumed['column-gap'] = true;
            return $row . ' ' . $column;
        }
        foreach ( array( 'gap', 'row-gap', 'column-gap' ) as $name ) {
            $value = trim((string) ($declarations[ $name ] ?? ''));
            if ( '' !== $value ) {
                $consumed[ $name ] = true;
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     * @return array<string, string>
     */
    private function dimensions(array $declarations, array &$consumed): array
    {
        $dimensions = array();

        $minHeight = trim((string) ($declarations['min-height'] ?? ''));
        if ( '' !== $minHeight && $this->isCssLengthLike($minHeight) ) {
            $dimensions['minHeight'] = $minHeight;
            $consumed['min-height']  = true;
        }

        $maxWidth = trim((string) ($declarations['max-width'] ?? ''));
        if ( '' !== $maxWidth && $this->isCssLengthLike($maxWidth) ) {
            $dimensions['maxWidth'] = $maxWidth;
            $consumed['max-width']  = true;
        }

        return $dimensions;
    }

    private function isCssLengthLike(string $value): bool
    {
        $value = trim($value);
        if ( '' === $value ) {
            return false;
        }

        if ( preg_match('/^(?:calc|min|max|clamp)\s*\(/i', $value) ) {
            return CssValueSplitter::hasBalancedParens($value);
        }

        if ( preg_match('/^var\s*\(\s*--[a-z0-9_-]+/i', $value) ) {
            return str_ends_with($value, ')') && CssValueSplitter::hasBalancedParens($value);
        }

        return (bool) preg_match('/^(?:0|[0-9]*\.?[0-9]+(?:px|em|rem|%|vh|vw|svh|svw|lvh|lvw|dvh|dvw|vmin|vmax|ch|ex|lh|rlh))$/i', $value);
    }

    private function isSafeShadow(string $value): bool
    {
        if ( preg_match('/[{}<>;]/', $value) || ! CssValueSplitter::hasBalancedParens($value) || str_ends_with($value, '\\') ) {
            return false;
        }
        $quote = '';
        for ( $index = 0, $length = strlen($value); $index < $length; ++$index ) {
            $character = $value[ $index ];
            if ( '' !== $quote ) {
                if ( $character === $quote && '\\' !== ($value[ $index - 1 ] ?? '') ) $quote = '';
            } elseif ( '"' === $character || "'" === $character ) {
                $quote = $character;
            }
        }
        return '' === $quote;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     */
    private function backgroundColor(array $declarations, array &$consumed, ?callable $resolveValue): string
    {
        if ( isset($declarations['background-color']) ) {
            $color = trim($declarations['background-color']);
            $color = 'transparent' === strtolower($color) ? $color : $this->cssColor($color, $resolveValue);
            if ( '' !== $color ) {
                $consumed['background-color'] = true;
            }
            return $color;
        }

        $value = trim((string) ($declarations['background'] ?? ''));
        if ( '' === $value || preg_match('/\b(?:url\s*\(|gradient\s*\()/i', $value) ) {
            return '';
        }

        $color = trim(CssValueSplitter::splitTopLevelWhitespace($value)[0] ?? '');
        $color = 'transparent' === strtolower($color) ? $color : $this->cssColor($color, $resolveValue);
        if ( '' !== $color ) {
            $consumed['background'] = true;
        }
        return $color;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     */
    private function gradient(array $declarations, array &$consumed): string
    {
        // Core saves a gradient as the `background` shorthand, which resets
        // every other background longhand. A gradient the author sized,
        // positioned or tiled (a 1px underline stripe) stays in author CSS.
        foreach ( array( 'size', 'position', 'position-x', 'position-y', 'repeat', 'origin', 'clip', 'attachment' ) as $longhand ) {
            if ( '' !== trim((string) ($declarations[ 'background-' . $longhand ] ?? '')) ) {
                return '';
            }
        }
        foreach ( array( 'background', 'background-image' ) as $name ) {
            $value = trim((string) ($declarations[ $name ] ?? ''));
            if ( '' !== $value && preg_match('/\bgradient\s*\(/i', $value) && CssValueSplitter::hasBalancedParens($value) ) {
                $consumed[ $name ] = true;
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     * @return array<string, string>
     */
    private function boxSides(string $property, array $declarations, array &$consumed): array
    {
        $sides = array( 'top' => '', 'right' => '', 'bottom' => '', 'left' => '' );

        $shorthand = trim(CssValueInspector::withoutImportant((string) ($declarations[ $property ] ?? '')));
        if ( '' !== $shorthand && ! CssValueInspector::hasPositionalSides($shorthand) ) {
            // Left to the author CSS on the retained class.
            $shorthand = '';
        }
        if ( '' !== $shorthand ) {
            $consumed[ $property ] = true;
            [ $sides['top'], $sides['right'], $sides['bottom'], $sides['left'] ] = CssValueInspector::expandBoxShorthand($shorthand);
        }

        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            $longhand = trim(CssValueInspector::withoutImportant((string) ($declarations[ $property . '-' . $side ] ?? '')));
            if ( '' !== $longhand ) {
                $sides[ $side ]                       = $longhand;
                $consumed[ $property . '-' . $side ]  = true;
            }
        }

        // An axis shorthand still spelled as one (`padding-block:var(--x)`) has
        // a value only the browser knows. The sides it sets after an earlier
        // declaration are the author CSS's to paint, not that earlier value's.
        $positions = array_flip(array_keys($declarations));
        foreach ( array( 'block' => array( 'top', 'bottom' ), 'inline' => array( 'left', 'right' ) ) as $axis => $axisSides ) {
            $pending = $property . '-' . $axis;
            if ( ! isset($positions[ $pending ]) ) continue;
            foreach ( $axisSides as $side ) {
                $owner = isset($positions[ $property . '-' . $side ]) ? $property . '-' . $side : $property;
                if ( isset($positions[ $owner ]) && $positions[ $owner ] < $positions[ $pending ]
                    && ( ! CssValueInspector::isImportant($declarations[ $owner ]) || CssValueInspector::isImportant($declarations[ $pending ]) )
                ) {
                    $sides[ $side ] = '';
                }
            }
        }

        return array_filter($sides, static fn (string $value): bool => '' !== trim($value));
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, bool> $consumed
     * @return array<string, string>
     */
    private function border(array $declarations, array &$consumed, ?callable $resolveValue): array
    {
        $border    = array();
        $positions = array_flip(array_keys($declarations));
        foreach ( array_keys($declarations) as $name ) {
            if ( $this->isMappedBorderProperty($name) ) {
                $consumed[ $name ] = true;
            }
        }
        foreach ( $declarations as $name => $value ) {
            if ( preg_match('/^border(?:-(?:top|right|bottom|left))?-color$/', $name)
                && '' === $this->cssColor($value, $resolveValue)
            ) {
                unset($consumed[ $name ]);
            }
            if ( preg_match('/^border(?:-(?:top|right|bottom|left))?$/', $name)
                && isset($this->parseBorderShorthand($value)['color'])
                && ! isset($this->parseBorderShorthand($value, $resolveValue)['color'])
            ) {
                unset($consumed[ $name ]);
            }
        }

        $sideColorFromGlobal = '';
        $global = array();
        foreach ( array( 'width', 'style', 'color' ) as $component ) {
            $global[ $component ] = $this->borderComponentCandidate($declarations, $positions, $component, '', $resolveValue);
        }

        // A color alone is invisible in CSS (the initial border style is none).
        // Core's has-border-color class supplies solid, so only lower the color
        // when at least one resolved side already paints without that class.
        $paintingSides = array();
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $sideIndex => $side ) {
            $resolved = array();
            foreach ( array( 'width', 'style' ) as $component ) {
                $candidate = $this->borderComponentCandidate($declarations, $positions, $component, $side, $resolveValue);
                $winner = $candidate['index'] > $global[ $component ]['index'] ? $candidate : $global[ $component ];
                $values = CssValueInspector::expandBoxShorthand($winner['value']);
                $resolved[ $component ] = strtolower(trim($values[ $sideIndex ]));
            }
            $paintingSides[ $side ] = in_array($resolved['style'], array( 'solid', 'dotted', 'dashed', 'double', 'groove', 'ridge', 'inset', 'outset' ), true)
                && ( '' === $resolved['width'] || ! preg_match('/^[+-]?0*(?:\.0+)?(?:[a-z%]+)?$/i', $resolved['width']) );
        }

        // A zero-width reset paints no border, regardless of style or color.
        // Keep radius independent; omitting inert support here also lets plain
        // wrappers fold without special cases in the wrapper coalescer.
        if ( $this->allBorderWidthsZero($declarations, $resolveValue) ) {
            $radius = trim((string) ($declarations['border-radius'] ?? ''));
            return '' === $radius ? array() : array( 'radius' => $radius );
        }

        $width      = trim($global['width']['value']);
        $style      = strtolower(trim($global['style']['value']));
        $colorValue = $this->cssColor($global['color']['value'], $resolveValue);

        $noBorder = 'none' === $style || ( '' !== $width && (float) $width === 0.0 && '' === $colorValue && '' === $style );
        if ( ! $noBorder ) {
            if ( $global['width']['declared'] && '' !== $width && (float) $width !== 0.0 ) {
                $border['width'] = $width;
            }
            if ( $global['style']['declared'] && '' !== $style && 'none' !== $style ) {
                $border['style'] = $style;
            }
            // Without a global style, Core's has-border-color class turns every
            // side solid, so a global color would paint sides whose source style
            // is none. When some sides do not paint, carry the color on the
            // painting sides only.
            if ( $global['color']['declared'] && '' !== $colorValue && in_array(true, $paintingSides, true) ) {
                if ( ! isset($border['style']) && in_array(false, $paintingSides, true) ) {
                    $sideColorFromGlobal = $colorValue;
                } else {
                    $border['color'] = $colorValue;
                }
            }
        }
        $hasGlobalBorder = isset($border['width']) || isset($border['style']) || isset($border['color']);

        $radius = trim((string) ($declarations['border-radius'] ?? ''));
        if ( '' !== $radius ) {
            $border['radius'] = $radius;
        }

        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            $sideComponents = array();
            $sideDeclared   = array();
            foreach ( array( 'width', 'style', 'color' ) as $component ) {
                $candidate = $this->borderComponentCandidate($declarations, $positions, $component, $side, $resolveValue);
                if ( $candidate['index'] > $global[ $component ]['index'] ) {
                    $sideComponents[ $component ] = $candidate['value'];
                    $sideDeclared[ $component ]   = $candidate['declared'];
                }
            }

            $sideWidth = trim((string) ($sideComponents['width'] ?? ''));
            $sideStyle = strtolower(trim((string) ($sideComponents['style'] ?? '')));
            $sideColor = $this->cssColor((string) ($sideComponents['color'] ?? ''), $resolveValue);
            // The stylesheet keeps an unpainted side, where a state rule can
            // still colour it, unless the block's own border colour covers it.
            if ( '' === $sideColor && isset($border['color']) && CssValueInspector::isTransparentColor((string) ($sideComponents['color'] ?? '')) ) {
                $sideColor = 'transparent';
            }

            $sideValues = array();
            $noSideBorder = 'none' === $sideStyle || ( '' !== $sideWidth && (float) $sideWidth === 0.0 && '' === $sideColor && '' === $sideStyle );
            if ( ! $noSideBorder || $hasGlobalBorder ) {
                if ( ( ($sideDeclared['width'] ?? false) || $hasGlobalBorder ) && '' !== $sideWidth && ( (float) $sideWidth !== 0.0 || $hasGlobalBorder ) ) {
                    $sideValues['width'] = $sideWidth;
                }
                if ( ( ($sideDeclared['style'] ?? false) || $hasGlobalBorder ) && '' !== $sideStyle && ( 'none' !== $sideStyle || $hasGlobalBorder ) ) {
                    $sideValues['style'] = $sideStyle;
                }
                if ( ( ($sideDeclared['color'] ?? false) || $hasGlobalBorder ) && '' !== $sideColor && $paintingSides[ $side ] ) {
                    $sideValues['color'] = $sideColor;
                }
            }
            if ( '' !== $sideColorFromGlobal && ! isset($sideComponents['color']) && $paintingSides[ $side ] ) {
                $sideValues['color'] = $sideColorFromGlobal;
            }
            if ( array() !== $sideValues ) {
                $border[ $side ] = $sideValues;
            }
        }

        $this->collapseUniformBorderSideComponent($border, 'width');

        return $border;
    }

    /**
     * Return the last authored global or per-side value for one border component.
     * A shorthand participates even when it omits the component because CSS
     * shorthands reset omitted values to their initial state. Such a substituted
     * initial value is reported as `declared: false`: it settles precedence and
     * cancels a border this mapper itself emits, but it is never authored, so
     * callers must not serialize it. Materializing one would place an inline
     * declaration the author never wrote above their own state rules — a
     * `border: 2px solid transparent` base plus a `:hover { border-color }` rule
     * would freeze at `currentColor`.
     *
     * @param array<string, string> $declarations
     * @param array<string, int> $positions
     * @return array{value: string, index: int, declared: bool}
     */
    private function borderComponentCandidate(array $declarations, array $positions, string $component, string $side = '', ?callable $resolveValue = null): array
    {
        $shorthandName = '' === $side ? 'border' : 'border-' . $side;
        $longhandName  = $shorthandName . '-' . $component;
        $candidate     = array( 'value' => '', 'index' => -1, 'declared' => false );

        if ( isset($declarations[ $shorthandName ]) ) {
            $shorthand = $this->parseBorderShorthand($declarations[ $shorthandName ], $resolveValue);
            $initialValues = array(
                'width' => 'medium',
                'style' => 'none',
                'color' => 'currentColor',
            );
            $authored = array() !== $shorthand && isset($shorthand[ $component ]);
            $candidate = array(
                'value'    => array() === $shorthand ? '' : (string) ($shorthand[ $component ] ?? $initialValues[ $component ]),
                'index'    => $positions[ $shorthandName ],
                'declared' => $authored,
            );
        }

        if ( isset($declarations[ $longhandName ]) && $positions[ $longhandName ] > $candidate['index'] ) {
            $candidate = array(
                'value'    => $declarations[ $longhandName ],
                'index'    => $positions[ $longhandName ],
                'declared' => true,
            );
        }

        return $candidate;
    }

    /**
     * Whether cascade-resolved declarations explicitly give every side zero
     * width. Missing/unknown widths are not zero (CSS initially uses medium).
     * Shared with wrapper neutrality checks so inert style/color cannot veto
     * folding after being omitted from block support.
     *
     * @param array<string, string> $declarations
     */
    public function allBorderWidthsZero(array $declarations, ?callable $resolveValue = null): bool
    {
        $positions = array_flip(array_keys($declarations));
        $global = $this->borderComponentCandidate($declarations, $positions, 'width', '', $resolveValue);
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $index => $side ) {
            $candidate = $this->borderComponentCandidate($declarations, $positions, 'width', $side, $resolveValue);
            $winner = $candidate['index'] > $global['index'] ? $candidate : $global;
            $value = null !== $resolveValue ? $resolveValue($winner['value']) : $winner['value'];
            $width = trim(CssValueInspector::expandBoxShorthand($value)[ $index ]);
            if ( '' === $width || 1 !== preg_match('/^[+-]?(?:0+(?:\.0+)?|\.0+)(?:[a-z%]+)?$/i', $width) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Button paint must not expose root chrome unless every side paints equally.
     * Reuse the mapper's cascade candidates, including shorthand resets, rather
     * than inferring visibility from the presence of a border declaration.
     *
     * @param array<string, string> $declarations
     * @return array<string, mixed>
     */
    public function paintedBorder(array $declarations): array
    {
        $positions = array_flip(array_keys($declarations));
        $global = array();
        foreach (array('width', 'style', 'color') as $component) {
            $global[$component] = $this->borderComponentCandidate($declarations, $positions, $component);
        }
        $painted = array();
        foreach (array('top', 'right', 'bottom', 'left') as $index => $side) {
            $values = array();
            foreach ($global as $component => $root) {
                $candidate = $this->borderComponentCandidate($declarations, $positions, $component, $side);
                $winner = $candidate['index'] > $root['index'] ? $candidate : $root;
                $value = trim('color' !== $component && $candidate['index'] <= $root['index']
                    ? CssValueInspector::expandBoxShorthand($winner['value'])[$index]
                    : $winner['value']);
                if ($winner['declared'] && '' !== $value) {
                    $values[$component] = 'color' === $component ? $this->cssColor($value, null) : $value;
                }
            }
            $style = strtolower((string) ($values['style'] ?? 'none'));
            $width = (string) ($values['width'] ?? 'medium');
            if (!in_array($style, array('none', 'hidden'), true) && 0.0 !== CssLength::toPx($width, 16.0, 16.0)) {
                $painted[$side] = array_filter($values, static fn (string $value): bool => '' !== $value);
            }
        }
        $border = $painted;
        if (4 === count($painted) && $painted['top'] === $painted['right'] && $painted['top'] === $painted['bottom'] && $painted['top'] === $painted['left']) {
            $border = $painted['top'];
        }
        $radius = trim((string) ($declarations['border-radius'] ?? ''));
        if ('' !== $radius) {
            $border['radius'] = $radius;
        }
        return $border;
    }

    private function isMappedBorderProperty(string $name): bool
    {
        if ( in_array($name, array( 'border', 'border-width', 'border-style', 'border-color', 'border-radius' ), true) ) {
            return true;
        }

        return (bool) preg_match('/^border-(?:top|right|bottom|left)(?:-(?:width|style|color))?$/', $name);
    }

    /**
     * Collapse four equal physical side values into one canonical component and
     * remove the now-redundant side objects.
     *
     * @param array<string, mixed> $border
     */
    private function collapseUniformBorderSideComponent(array &$border, string $component): void
    {
        $sides  = array( 'top', 'right', 'bottom', 'left' );
        $values = array();
        foreach ( $sides as $side ) {
            $sideBorder = is_array($border[ $side ] ?? null) ? $border[ $side ] : array();
            $value      = trim((string) ($sideBorder[ $component ] ?? ''));
            if ( '' === $value ) {
                return;
            }
            $values[] = $value;
        }

        if ( 1 !== count(array_unique($values)) ) {
            return;
        }

        foreach ( $sides as $side ) {
            unset($border[ $side ][ $component ]);
            if ( array() === $border[ $side ] ) {
                unset($border[ $side ]);
            }
        }
        unset($border[ $component ]);
        $border = array( $component => $values[0] ) + $border;
    }

    /**
     * @return array{width?: string, style?: string, color?: string}
     */
    private function parseBorderShorthand(string $value, ?callable $resolveValue = null): array
    {
        $value = trim($value);
        if ( '' === $value ) {
            return array();
        }

        $parsed = array();
        foreach ( CssValueSplitter::splitTopLevelWhitespace($value) as $token ) {
            $lower = strtolower($token);
            if ( in_array($lower, array( 'none', 'hidden', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset' ), true) ) {
                $parsed['style'] = $lower;
                continue;
            }
            if ( CssValueInspector::isBorderWidthToken($token) ) {
                $parsed['width'] = $token;
                continue;
            }
            // An omitted border colour is currentColor, so `transparent` counts as stated.
            if ( CssValueInspector::isTransparentColor($token) || '' !== $this->cssColor($token, $resolveValue) ) {
                $parsed['color'] = $token;
            }
        }

        return $parsed;
    }

    /**
     * Return the value when it is a usable CSS color, otherwise an empty string.
     */
    private function cssColor(string $value, ?callable $resolveValue = null): string
    {
        $value = trim($value);
        if ( '' === $value ) {
            return '';
        }

        $lower = strtolower($value);
        if ( in_array($lower, array( 'transparent', 'none', 'inherit', 'initial', 'unset', 'revert', 'auto' ), true) ) {
            return '';
        }

        if ( preg_match('/^#[0-9a-f]{3,8}$/i', $value) ) {
            return $value;
        }

        // Functional color notation must be syntactically complete: a truncated
        // value such as `rgba(251,` (produced by a non-paren-aware split) still
        // matches the `rgb(`/`var(` prefix but is invalid CSS. WordPress drops
        // the inline style for it while keeping the has-* support class, so the
        // saved markup diverges from the block attributes ("unexpected or invalid
        // content"). Require balanced parentheses and a closing `)` so only
        // values WordPress will actually render are stored.
        if ( str_contains($value, '(') ) {
            if ( ! str_ends_with($value, ')') || ! CssValueSplitter::hasBalancedParens($value) ) {
                return '';
            }
        }

        // Substituting a whole colour into `rgba(var(--x), .75)` leaves a value
        // the browser discards, so the text keeps the colour it inherits.
        if ( CssColor::takesColorAsChannel($value) ) {
            return '';
        }

        // `color-mix()` and `color()` belong here with the other functional
        // notations. Tailwind v4 writes every opacity-modified colour as
        // `color-mix(in oklab, var(--x) 70%, transparent)`, so rejecting the
        // notation dropped the declaration, and the cascade fell back to the
        // opaque value the framework only emits for browsers without it.
        if ( preg_match('/^(?:rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch|color-mix|color)\s*\(/i', $value) ) {
            return $value;
        }
        if ( preg_match('/^var\s*\(\s*--[a-z0-9_-]+/i', $value) ) {
            if ( preg_match('/^var\s*\(\s*--wp--preset--color--[a-z0-9_-]+\s*\)$/i', $value) ) {
                return $value;
            }
            if ( null !== $resolveValue ) {
                $substitution = $resolveValue($value);
                if (null === $substitution) return $value;
                $resolved = trim($substitution);
                if ( $resolved === $value || str_contains($resolved, 'var(') || '' === $this->cssColor($resolved) ) {
                    return '';
                }
                // Carry the colour computed at the source element's scope so
                // preset matching does not need to reconstruct its ancestors.
                return $resolved;
            }
            return $value;
        }
        if ( 'currentcolor' === $lower ) {
            return 'currentColor';
        }
        if ( preg_match('/^[a-z]+$/', $lower) ) {
            return $value;
        }

        return '';
    }
}
