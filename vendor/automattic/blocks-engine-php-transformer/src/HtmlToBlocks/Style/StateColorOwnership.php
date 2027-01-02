<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssNestingFlattener;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use DOMElement;

/**
 * A control that saves one style per state (a filter button at rest and
 * selected) owns the text colour of each state as an inline value its block
 * edits. An inline colour outranks the author's rules, so it reads them first:
 *
 *     color: var(--blocks-engine-state-color, var(--blocks-engine-resting-color, #614b54))
 *
 * Every author rule that colours the control also sets these properties. An
 * interaction rule (`:hover`) sets the first to its colour. A resting rule
 * sets the second to its colour and the first to `initial`. They follow the
 * colour through the same selectors, so the author's cascade still decides
 * which rule paints, at every width, and the resting colour still follows the
 * palette its rule is bound to. An edit replaces the inner value, so it paints
 * at rest while the author's interaction colours still answer. The literal
 * names the colour where the author's rules are out of reach, as in the
 * block's inspector.
 */
final class StateColorOwnership
{
    public const STATE = '--blocks-engine-state-color';
    public const RESTING = '--blocks-engine-resting-color';

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly SourceStyleResolutionState $sourceStyles,
        private readonly AuthorSelectorProjectionState $projections
    ) {
    }

    /**
     * The inline colour `$control` owns in each state, or an empty list when
     * one of them has no single resting value to own.
     *
     * @param array<string, array<string, string>> $states State name => the attributes it renders; '' is absent.
     * @return array<string, string>
     */
    public function claim(DOMElement $control, array $states): array
    {
        $colors = array();
        foreach ( $states as $name => $attributes ) {
            $color = self::inState($control, $attributes, $this->restingColor(...));
            if ( '' === $color ) {
                return array();
            }
            $colors[$name] = 'var(' . self::STATE . ', var(' . self::RESTING . ', ' . $color . '))';
        }
        $this->projections->recordStateColorOwner($control, array_values($states));

        return $colors;
    }

    /**
     * `$body` with the owned colour's properties beside its colour, when the rule may colour an owner.
     */
    public static function projectedBody(string $prelude, string $body, AuthorSelectorProjectionState $projections): string
    {
        $owners = $projections->stateColorOwners();
        if ( array() === $owners || ! str_contains(strtolower($body), 'color') ) {
            return $body;
        }
        if ( str_contains($body, '{') ) {
            $projected = '';
            foreach ( (new CssStylesheetTransformer())->splitStyleRuleBody($body) as $part ) {
                if ( isset($part['declarations']) ) {
                    $projected .= str_contains($part['declarations'], '{') ? $part['declarations'] : self::projectedBody($prelude, $part['declarations'], $projections) . ';';
                    continue;
                }
                $selector = '' === $part['at_rule'] ? CssNestingFlattener::resolve($prelude, $part['prelude']) : $prelude;
                $projected .= $part['prelude'] . '{' . (null === $selector ? $part['body'] : self::projectedBody($selector, $part['body'], $projections)) . '}';
            }

            return $projected;
        }
        $value = CssValueInspector::withoutImportant(trim((string) (SourceDeclarations::verbatim($body)['color'] ?? '')));
        if ( '' === $value ) {
            return $body;
        }
        $states = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $selector = $projections->sourceSelector($selector);
            if ( str_contains($selector, '::') || ! self::mayMatch($selector, $owners) ) {
                continue;
            }
            $states[(int) StyleResolver::selectorCarriesPseudoState($selector)] = true;
        }
        if ( array() === $states ) {
            return $body;
        }
        // A list that names the control at rest and in a state (`.tab,.tab:hover`)
        // keeps its resting colour in that state, edited or not.
        $properties = isset($states[0]) ? self::RESTING . ':' . $value . ';' . self::STATE . ':initial' : self::STATE . ':' . $value;

        return rtrim($body, "; \n\r\t") . ';' . $properties;
    }

    /** The colour the author's resting rules paint at the reference viewport; '' when a property cannot stand for them. */
    private function restingColor(DOMElement $control): string
    {
        if ( isset(SourceDeclarations::inline($control)['color']) ) {
            return '';
        }
        $color = $everywhere = '';
        foreach ( $this->styles->conditionalStyle()->declaringRules($control, 'color') as $rule ) {
            $conditions = array_filter($rule['queries'], static fn (string $condition): bool => ! ConditionalStyleResolver::conditionResolvesStatically($condition));
            if ( $rule['important'] || (array() !== $conditions && self::followsParent($rule['value'])) ) {
                return '';
            }
            if ( array() === $conditions ) {
                $everywhere = $rule['value'];
            }
            foreach ( $conditions as $condition ) {
                if ( 1 !== preg_match('/^@media\s*(.*)$/is', $condition, $media) || ! CssCascade::mediaConditionApplies($media[1], StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                    continue 2;
                }
            }
            $color = $rule['value'];
        }
        // A custom property cannot carry a CSS-wide keyword as a colour.
        if ( self::followsParent($everywhere) || self::followsParent($color) ) {
            return '';
        }
        foreach ( $this->sourceStyles->navigationStateRules() as $rule ) {
            if ( self::followsParent((string) ($rule['declarations']['color'] ?? 'none')) && CssSelectorMatcher::matches($control, $this->sourceStyles->parsedSelector((string) $rule['base_selector']))['matches'] ) {
                return '';
            }
        }
        $resolved = $this->styles->customProperties->resolveCascaded($color, $control);

        return '' === $resolved ? $color : $resolved;
    }

    private static function followsParent(string $color): bool
    {
        return in_array(strtolower(CssValueInspector::withoutImportant($color)), array( '', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'currentcolor' ), true);
    }

    /** @param list<array{control: DOMElement, states: list<array<string, string>>}> $owners */
    private static function mayMatch(string $selector, array $owners): bool
    {
        $parsed = CssSelectorMatcher::parse(trim((string) preg_replace(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, '', $selector)));
        // The property paints nothing by itself, so a selector the matcher cannot read is marked too.
        if ( ! ($parsed['supported'] ?? false) ) {
            return true;
        }
        foreach ( $owners as $owner ) {
            foreach ( $owner['states'] as $attributes ) {
                if ( self::inState($owner['control'], $attributes, static fn (DOMElement $control): bool => CssSelectorMatcher::matches($control, $parsed)['matches']) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What `$read` finds on the control in one state. A copy stands in its
     * place, so matches remembered for the control itself stay true.
     *
     * @template T
     * @param array<string, string> $attributes
     * @param callable(DOMElement): T $read
     * @return T
     */
    private static function inState(DOMElement $control, array $attributes, callable $read): mixed
    {
        $copy = $control->cloneNode(true);
        assert($copy instanceof DOMElement);
        foreach ( $attributes as $name => $value ) {
            if ( '' === $value ) {
                $copy->removeAttribute($name);
            } else {
                $copy->setAttribute($name, $value);
            }
        }
        $control->parentNode?->replaceChild($copy, $control);
        try {
            return $read($copy);
        } finally {
            $copy->parentNode?->replaceChild($control, $copy);
        }
    }
}
