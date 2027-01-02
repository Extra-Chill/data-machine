<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/** Binds the shared button look in both block markup and author stylesheets. @internal */
final class PresetButtonStyles
{
    /** Bodies of unconditional-state rules that style core button links. @var list<string> */
    private array $buttonLinkBodies = array();

    /** Button-link properties some rule sets to a value other than the element's. @var array<string,true>|null */
    private ?array $buttonLinkCompetitors = null;

    public function __construct(private readonly DesignSystem $system, private readonly PresetValues $values, private readonly PresetCascade $cascade)
    {
    }

    public function indexButtonLink(string $prelude, string $body): void
    {
        if (str_contains($prelude, '.wp-block-button__link') && !preg_match('/:(?:hover|focus|active|disabled)/i', $prelude)) $this->buttonLinkBodies[] = $body;
    }

    /**
     * A link block whose look matches the theme button: it takes the button
     * variation class, and element-owned declarations leave its inline style.
     */
    public function bindButtonLook(PresetBlockDraft $d, bool $variation): void
    {
        $tokens = $d->tokens;
        $buttonLook = $d->buttonLook;
        $attributes = $d->attributes;
        $style = $d->style;
        if ($variation) {
            $class = 'is-style-' . $this->system->buttonVariationSlug();
            $attributes->className = trim(($attributes->className ?? '') . ' ' . $class);
            ++$d->bound;
        }
        if ($buttonLook) {
            foreach (array('fontFamily' => 'font-family', 'fontSize' => 'font-size', 'fontWeight' => 'font-weight', 'textTransform' => 'text-transform', 'letterSpacing' => 'letter-spacing') as $key => $property) {
                $value = $style->typography->{$key} ?? null;
                if (is_string($value) && $this->matchesButtonElement($property, $value) && PresetValues::removeDeclaration($d->declarations, $property, $value)) {
                    unset($style->typography->{$key});
                    if ('fontSize' === $key) $d->dropClasses[] = 'has-custom-font-size';
                    ++$d->bound;
                }
            }
            $value = $style->border->radius ?? null;
            if (is_string($value) && $this->matchesButtonElement('border-radius', $value) && !$this->controlRuleDeclares('border-radius', $tokens) && PresetValues::removeDeclaration($d->declarations, 'border-radius', $value)) {
                unset($style->border->radius);
                ++$d->bound;
            }
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $value = $style->spacing->padding->{$side} ?? null;
                if (is_string($value) && $this->matchesButtonElement('padding-' . $side, $value) && !$this->controlRuleDeclares('padding', $tokens) && PresetValues::removeDeclaration($d->declarations, 'padding-' . $side, str_starts_with($value, 'var:preset|spacing|') ? 'var(--wp--preset--spacing--' . substr($value, strlen('var:preset|spacing|')) . ')' : $value)) {
                    unset($style->spacing->padding->{$side});
                    ++$d->bound;
                }
            }
            foreach (array('text' => 'color', 'background' => 'background-color') as $key => $property) {
                $value = $style->color->{$key} ?? null;
                if (!is_string($value) || !$this->matchesButtonElement($property, $value)) continue;
                // A rule on this control that repeats the element's text
                // colour and stays in the stylesheet hides the element from
                // the control, so the block keeps the colour it can edit.
                if ('text' === $key && $this->controlRuleHidesColor($tokens)) continue;
                $slug = $this->values->matchBindingPresetSlug('color', $value, null);
                $added = null === $slug ? array() : array('text' === $key ? 'has-text-color' : 'has-background', 'has-' . $slug . ('text' === $key ? '-color' : '-background-color'));
                // Native button elements need explicit palette bindings; link
                // variants retain their existing element-default ownership.
                if ('button' === ($attributes->tagName ?? null) && null !== $slug && $this->cascade->safe($property, $tokens, $added)) continue;
                if (PresetValues::removeDeclaration($d->declarations, $property, $value)) {
                    unset($style->color->{$key});
                    $d->dropClasses[] = 'text' === $key ? 'has-text-color' : 'has-background';
                    ++$d->bound;
                }
            }
        }
    }

    /** Whether another unconditional button-link rule prevents yielding this property. */
    private function competesWithButtonElement(string $property): bool
    {
        if (null === $this->buttonLinkCompetitors) {
            $this->buttonLinkCompetitors = array();
            foreach ($this->buttonLinkBodies as $body) {
                foreach (PresetValues::declarationPairs($body) as [$name, $value]) {
                    if (str_starts_with($name, '--') || $this->matchesButtonElement($name, $value)) continue;
                    $this->buttonLinkCompetitors[$name] = true;
                    if ('font' === $name) $this->buttonLinkCompetitors['font-size'] = $this->buttonLinkCompetitors['font-weight'] = $this->buttonLinkCompetitors['font-family'] = true;
                }
            }
        }
        return isset($this->buttonLinkCompetitors[$property]);
    }

    /**
     * Yield only independent cascade families. A retained shorthand can reset
     * a matching longhand, so those declarations must travel together. Keeping
     * the original ordered family preserves its resolved per-longhand values,
     * including resets and values we cannot safely expand (variables, logical
     * properties and future shorthand syntax).
     *
     * @return array{list<string>, list<string>}
     */
    public function partitionButtonDeclarations(string $body): array
    {
        $declarations = CssValueSplitter::splitTopLevel($body, array(';'));
        $families = $matches = $retained = array();
        foreach ($declarations as $index => $declaration) {
            $pair = explode(':', $declaration, 2);
            $property = strtolower(trim($pair[0]));
            $family = str_starts_with($property, '--') ? $property : explode('-', $property)[0];
            $family = match ($family) {
                'top', 'right', 'bottom', 'left' => 'inset',
                'line' => 'font',
                default => $family,
            };
            $families[$index] = $family;
            // Another button-link rule that sets this property differently
            // outranks the element style, so yielding would hand it the paint.
            $matches[$index] = 2 === count($pair) && $this->matchesButtonElement($property, trim($pair[1])) && !$this->competesWithButtonElement($property);
            if (!$matches[$index]) $retained[$family] = true;
        }
        $shared = $kept = array();
        foreach ($declarations as $index => $declaration) {
            if ($matches[$index] && !isset($retained[$families[$index]]) && !isset($retained['all'])) $shared[] = $declaration;
            else $kept[] = $declaration;
        }
        return array($shared, $kept);
    }

    /** Only complete, exactly matching blocks opt into a variation. */
    public function matchesButtonVariation(\stdClass $style): bool
    {
        foreach (array('fontFamily' => 'font-family', 'fontSize' => 'font-size', 'fontWeight' => 'font-weight', 'textTransform' => 'text-transform', 'letterSpacing' => 'letter-spacing') as $key => $property) {
            if (in_array($key, array('textTransform', 'letterSpacing'), true) && !isset($this->system->buttonVariation['textTransform' === $key ? 'text_transform' : 'letter_spacing'])) continue;
            if (!$this->matchesButtonElement($property, (string) ($style->typography->{$key} ?? ''))) return false;
        }
        if (!$this->matchesButtonElement('border-radius', (string) ($style->border->radius ?? ''))) return false;
        foreach (PresetValues::SPACING_SIDES as $side) if (!$this->matchesButtonElement('padding-' . $side, (string) ($style->spacing->padding->{$side} ?? ''))) return false;
        foreach (array('text' => 'color', 'background' => 'background-color') as $key => $property) if (!$this->matchesButtonElement($property, (string) ($style->color->{$key} ?? ''))) return false;
        return true;
    }

    /** Equality only: yielding to Global Styles must never change paint. */
    public function matchesButtonElement(string $property, string $value): bool
    {
        $fields = array('color' => 'color', 'background' => 'background', 'background-color' => 'background', 'font-family' => 'font_family', 'font-size' => 'font_size', 'font-weight' => 'font_weight', 'text-transform' => 'text_transform', 'letter-spacing' => 'letter_spacing', 'border-radius' => 'radius', 'padding' => 'padding');
        $element = $this->system->elements['button'] ?? $this->system->buttonVariation;
        $expected = $element[$fields[$property] ?? ''] ?? null;
        if (str_starts_with($property, 'padding-') && isset($element['padding'])) {
            $padding = $this->system->buttonPadding($element['padding']);
            $expected = $padding[substr($property, 8)] ?? null;
            // Compare the preset identity too: both paths must use the same
            // spacing tolerance, not compare a bound block to a raw length.
            if (null !== $expected && str_starts_with($expected, 'var:preset|spacing|')) {
                $slug = substr($expected, strlen('var:preset|spacing|'));
                return $value === $expected || $value === 'var(--wp--preset--spacing--' . $slug . ')'
                    || $this->values->matchValuePresetSlug('spacing', $this->values->resolve($value)) === $slug;
            }
        }
        if (null === $expected || '' === $value) return false;
        $value = $this->values->resolve($value);
        if (in_array($property, array('color', 'background', 'background-color'), true)) return null !== CssColor::hex($value) && CssColor::hex($value) === CssColor::hex($expected);
        if ($value === $expected) return true;
        $a = $this->values->lengthPx($value);
        $b = CssLength::toPx($expected, $this->system->rootPx);
        return null !== $a && null !== $b && abs($a - $b) < 0.001;
    }

    /**
     * Whether an author rule projected onto this block's control declares
     * another value for the family. The theme's button element look is
     * weaker than that rule, so only the block's inline value keeps the
     * source's winner (`.btn-social{border-radius:100%}` over `.btn`).
     *
     * @param array<string,true> $tokens
     */
    private function controlRuleDeclares(string $family, array $tokens): bool
    {
        foreach ($this->cascade->controlBoxDeclarations($family) as $marker => $declarations) {
            if (!isset($tokens['class:' . $marker])) continue;
            foreach ($declarations as [$property, $value]) {
                if (!$this->matchesButtonElement($property, $value)) return true;
            }
        }
        return false;
    }

    /**
     * Whether a rule projected onto this block's control states a text colour
     * that cannot yield to the theme's button element.
     *
     * @param array<string,true> $tokens
     */
    private function controlRuleHidesColor(array $tokens): bool
    {
        if (!$this->competesWithButtonElement('color')) return false;
        foreach ($this->cascade->controlBoxDeclarations('color') as $marker => $_) if (isset($tokens['class:' . $marker])) return true;
        return false;
    }
}
