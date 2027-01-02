<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityProjection;
use DOMElement;

/**
 * Author selectors that read `details[open]`, or reach a row's answer through
 * the row, on rows core/accordion renders.
 *
 * core/accordion-item saves a `<div>` whose open state is the `is-open` class,
 * which core toggles on each click. `[open]` therefore becomes that class (an
 * attribute and a class weigh the same) wherever the compound holding it names
 * such a row. A compound that also names an element keeping its `open`
 * attribute, such as a lone core/details, accepts either.
 */
final class AccordionOpenStateSelector
{
    private const STATE = '/\[\s*open\s*\]/i';

    private const CLOSED = '/:not\(\s*\[\s*open\s*\]\s*\)/i';

    private const ITEM = '.wp-block-accordion-item';

    /** The label content of a row, which stood directly in its summary. */
    private const LABEL = ':where(.wp-block-accordion-heading)>:where(.wp-block-accordion-heading__toggle)>:where(.wp-block-accordion-heading__toggle-title)';

    public function __construct(private readonly AuthorSelectorSemanticPreparer $semanticPreparer)
    {
    }

    /**
     * How to restate a selector, or null when it reads no accordion row's state.
     *
     * `arms` are span replacements on the selector, one set per arm. `neutral`
     * is the selector without its state and `gate` the live condition that
     * restores it on a marker arm, which names its subject alone.
     *
     * @return array{arms: list<array<int, array{end: int, value: string}>>, neutral: string, gate: string}|null
     */
    public function plan(string $selector, AuthorStylesheetProjectionContext $context): ?array
    {
        if ( ! $context->selectorProjections->hasAccordionItems() || 1 !== preg_match(self::STATE, $selector) ) {
            return null;
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] ) {
            return null;
        }
        $last = count($tokens['compounds']) - 1;
        $union = array();
        $live = array();
        $native = false;
        $stateIndexes = array();
        foreach ( $tokens['compounds'] as $index => $compound ) {
            if ( 1 !== preg_match(self::STATE, $compound) ) {
                continue;
            }
            $start = $tokens['compound_spans'][$index]['start'];
            // A state inside another function (`:has(.row[open])`) belongs to
            // the compound written there, not to this one.
            $nested = false;
            preg_match_all(self::STATE, $compound, $states, PREG_OFFSET_CAPTURE);
            foreach ( $states[0] as [$text, $offset] ) {
                $before = (string) preg_replace('/:not\(\s*$/i', '', substr($compound, 0, $offset));
                if ( substr_count($before, '(') === substr_count($before, ')') ) {
                    continue;
                }
                $nested = true;
                preg_match('/[^\s>+~,()]*$/', $before, $holder);
                $parsed = $context->sourceStyles->parsedSelector('' === $holder[0] ? '*' : $holder[0]);
                foreach ( $parsed['supported'] ? $this->semanticPreparer->matchingSourceElements($context->authorStyles, '' === $holder[0] ? '*' : $holder[0], $parsed) : array() as $element ) {
                    if ( $context->selectorProjections->isAccordionItem($context->authorStyles->sourcePath($element)) ) {
                        $live[$start + $offset] = $union[$start + $offset] = array('end' => $start + $offset + strlen($text), 'value' => ':is([open],.is-open)');
                        break;
                    }
                }
            }
            if ( $nested ) {
                continue;
            }
            $named = $this->namedElements($tokens, $index, $context);
            $items = array_filter($named, static fn (DOMElement $element): bool => $context->selectorProjections->isAccordionItem($context->authorStyles->sourcePath($element)));
            if ( array() === $items ) {
                continue;
            }
            $keepsAttribute = array() !== array_filter(
                array_udiff($named, $items, static fn (DOMElement $a, DOMElement $b): int => spl_object_id($a) <=> spl_object_id($b)),
                static fn (DOMElement $element): bool => 'details' === strtolower($element->tagName) || $element->hasAttribute('open')
            );
            $native = $native || $keepsAttribute;
            $stateIndexes[] = $index;
            foreach ( $states[0] as [$text, $offset] ) {
                $span = array('end' => $start + $offset + strlen($text));
                $negated = 1 === preg_match('/:not\(\s*$/i', substr($compound, 0, $offset));
                $live[$start + $offset] = $span + array('value' => '.is-open');
                $union[$start + $offset] = $span + array('value' => ! $keepsAttribute ? '.is-open' : ( $negated ? '[open],.is-open' : ':is([open],.is-open)' ));
            }
            if ( 1 === preg_match('/^details(?![\w-])/i', $compound, $type) ) {
                $live[$start] = $union[$start] = array('end' => $start + strlen($type[0]), 'value' => ':is(' . $type[0] . ',:where(' . self::ITEM . '))');
            }
        }
        if ( array() === $stateIndexes ) {
            return array() === $union ? null : array('arms' => array($union), 'neutral' => '', 'gate' => '');
        }

        $label = array();
        $summary = array();
        $panel = array();
        for ( $index = $stateIndexes[0] + 1; $index <= $last; ++$index ) {
            $span = $tokens['compound_spans'][$index];
            $compound = $tokens['compounds'][$index];
            $named = $this->namedElements($tokens, $index, $context);
            $summaries = array_filter($named, static fn (DOMElement $element): bool => 'summary' === strtolower($element->tagName));
            if ( ! self::namesElement($compound) ) {
                if ( array() === $summaries && array() !== $named ) {
                    // `:not(summary)` left the source summary out. Its heading
                    // carries neither the tag nor the summary's classes.
                    $union[$span['end']] = $live[$span['end']] = array('end' => $span['end'], 'value' => ':not(:where(.wp-block-accordion-heading,.wp-block-accordion-heading *))');
                }
                continue;
            }
            if ( $index < $last && array() !== $summaries && count($summaries) === count($named) ) {
                $weight = $context->authorStyles;
                $parsed = $context->sourceStyles->parsedSelector($compound);
                $shims = CssSpecificityProjection::shims($parsed, $weight->specificityShim(), $weight->classSpecificityShim(), $weight->idSpecificityShim());
                $label[$span['start']] = array('end' => $span['end'], 'value' => self::LABEL . $shims);
                $summary[$span['start']] = array('end' => $span['end'], 'value' => ':where(summary)' . $shims);
                continue;
            }
            $combinator = $tokens['combinator_spans'][$index - 1];
            if ( '>' === $tokens['combinators'][$index - 1] && in_array($index - 1, $stateIndexes, true) && array() === $summaries
                && 1 === preg_match('/^[.#a-z]/i', $compound) ) {
                // A child of the row now stands in core's panel.
                $panel[$combinator['start']] = array('end' => $combinator['end'], 'value' => '>:where(.wp-block-accordion-panel)>');
            }
        }
        if ( array() !== $label ) {
            $arms = array($label + $live);
            if ( $native ) $arms[] = $summary;
            return array('arms' => $arms, 'neutral' => '', 'gate' => '');
        }

        $plan = array('arms' => array($union), 'neutral' => '', 'gate' => '');
        if ( array() !== $panel ) {
            $plan['arms'][] = $panel + $live;
        }
        // A marker arm drops the row it stands in, so its state is asked of
        // the subject's own ancestors. That needs one state and a descendant.
        $index = $stateIndexes[0];
        $compound = $tokens['compounds'][$index];
        $closed = 1 === preg_match(self::CLOSED, $compound);
        $neutral = (string) preg_replace(array(self::CLOSED, self::STATE), '', $compound, -1, $removed);
        if ( 1 !== count($stateIndexes) || 1 !== $removed || $index === $last || str_contains($selector, '::')
            || 1 === preg_match('/\(\s*\)|\([^()]*$/', $neutral) || array() !== array_diff(array_slice($tokens['combinators'], $index), array(' ', '>')) ) {
            return $plan;
        }
        $span = $tokens['compound_spans'][$index];
        $plan['neutral'] = substr($selector, 0, $span['start']) . ( '' === $neutral ? '*' : $neutral ) . substr($selector, $span['end']);
        $plan['gate'] = ':where(' . self::ITEM . ( $closed ? ':not(.is-open)' : '.is-open' ) . ' *'
            . ( $native ? ',.wp-block-details' . ( $closed ? ':not([open])' : '[open]' ) . ' *' : '' ) . '):not(.' . $context->authorStyles->classSpecificityShim() . ')';

        return $plan;
    }

    /**
     * The arms of a selector that reaches content through a row, following it
     * to where core/accordion puts that content: the row is a `<div>`, and what
     * stood directly in it is a child of its panel.
     *
     * Rules on the row or its summary are not followed: their box and type are
     * restated on the item and the toggle. A `*` subject is left alone too, as
     * it would reach core's own heading.
     *
     * @param array<int, string> $arms
     * @param \Closure(string): bool $matchesMarkup Whether a selector reaches the emitted blocks.
     * @return array<int, string>
     */
    public function withRowDescendants(string $selector, array $arms, AuthorStylesheetProjectionContext $context, \Closure $matchesMarkup): array
    {
        if ( ! $context->selectorProjections->hasAccordionItems() || 1 === preg_match(self::STATE, $selector) ) {
            return $arms;
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $last = count($tokens['compounds']) - 1;
        if ( ! $tokens['supported'] || $last < 1 || ! self::namesElement($tokens['compounds'][$last]) ) {
            return $arms;
        }
        $rows = array();
        for ( $index = 0; $index < $last; ++$index ) {
            foreach ( $this->namedElements($tokens, $index, $context) as $element ) {
                if ( $context->selectorProjections->isAccordionItem($context->authorStyles->sourcePath($element)) ) {
                    $rows[$tokens['compounds'][$index]] = true;
                    break;
                }
            }
        }
        if ( array() === $rows ) {
            return $arms;
        }
        $followed = array();
        foreach ( $arms as $arm ) {
            $tokens = CssSelectorTokenizer::tokenize($arm);
            $row = array();
            $panel = array();
            for ( $index = 0; $tokens['supported'] && $index < count($tokens['compounds']) - 1; ++$index ) {
                $compound = $tokens['compounds'][$index];
                if ( ! isset($rows[$compound]) ) {
                    continue;
                }
                $start = $tokens['compound_spans'][$index]['start'];
                if ( 1 === preg_match('/^details(?![\w-])/i', $compound, $type) ) {
                    $row[$start] = array('end' => $start + strlen($type[0]), 'value' => ':is(' . $type[0] . ',:where(' . self::ITEM . '))');
                }
                if ( '>' === $tokens['combinators'][$index] ) {
                    $combinator = $tokens['combinator_spans'][$index];
                    $panel[$combinator['start']] = array('end' => $combinator['end'], 'value' => '>:where(.wp-block-accordion-panel)>');
                }
            }
            $reached = array();
            foreach ( array( $row, array() === $panel ? array() : $row + $panel ) as $spans ) {
                if ( array() === $spans ) {
                    continue;
                }
                $subject = $tokens['compound_spans'][count($tokens['compounds']) - 1]['start'];
                if ( 1 === preg_match('/\G(?:span|button)(?![\w-])/i', $arm, $type, 0, $subject) ) {
                    // Core builds the toggle from the same elements.
                    $spans[$subject + strlen($type[0])] = array('end' => $subject + strlen($type[0]), 'value' => ':not(:where(.wp-block-accordion-heading__toggle,.wp-block-accordion-heading__toggle-title,.wp-block-accordion-heading__toggle-icon))');
                }
                krsort($spans);
                $target = $arm;
                foreach ( $spans as $start => $span ) {
                    $target = substr($target, 0, $start) . $span['value'] . substr($target, $span['end']);
                }
                $resting = (string) preg_replace(array('/::?(?:before|after|marker|first-line|first-letter)$/i', AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN), '', $target);
                if ( $matchesMarkup($resting) ) {
                    $reached[] = $target;
                }
            }
            // `:is(details,...)` still names a lone core/details.
            if ( array() === $reached || array() === $row || array() !== $panel ) {
                $followed[] = $arm;
            }
            array_push($followed, ...$reached);
        }

        return $followed;
    }

    /**
     * The source elements a compound names in any state of its rows.
     *
     * @param array<string, mixed> $tokens
     * @return list<DOMElement>
     */
    private function namedElements(array $tokens, int $index, AuthorStylesheetProjectionContext $context): array
    {
        $resting = static function (string $compound): string {
            $compound = (string) preg_replace(array(self::CLOSED, self::STATE, '/::?(?:before|after|marker|first-line|first-letter)$/i', AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN), '', $compound);
            return '' === $compound ? '*' : $compound;
        };
        $selector = '';
        for ( $i = 0; $i <= $index; ++$i ) {
            $selector .= ( 0 === $i ? '' : $tokens['combinators'][$i - 1] ) . $resting($tokens['compounds'][$i]);
        }
        foreach ( array($selector, $resting($tokens['compounds'][$index])) as $candidate ) {
            $parsed = $context->sourceStyles->parsedSelector($candidate);
            if ( $parsed['supported'] ) {
                return $this->semanticPreparer->matchingSourceElements($context->authorStyles, $candidate, $parsed);
            }
        }

        return array();
    }

    /** Whether a compound states a type, class or id of its own, outside any function. */
    private static function namesElement(string $compound): bool
    {
        return 1 === preg_match('/^[^*:\[]/', $compound) || 1 === preg_match('/[.#]/', (string) preg_replace('/\((?:[^()]|(?R))*\)|\[[^\]]*\]/', '', $compound));
    }
}
