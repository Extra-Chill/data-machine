<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Block-axis sizes that a layout-neutral button takes only with another
 * device's classes.
 *
 * AuthorSelectorProjector gives the rule its link arm. A neutral link that
 * states no height at rest also carries an important `height:auto` reset, so
 * the device's own height has to be restated against it.
 */
final class DeviceClassButtonBox
{
    private const PROPERTIES = array( 'height', 'min-height', 'max-height', 'block-size', 'min-block-size', 'max-block-size' );

    /** @var array<string, true> Classes some element has only on another device. */
    private array $deviceOnlyClasses = array();

    /** @var list<DOMElement> Controls that change classes between devices. */
    private array $controls = array();

    /** Matches every element as if it had the classes of all its devices. */
    private readonly CssSelectorMatchCache $deviceMatches;

    public function __construct(
        private readonly AuthorSelectorProjector $selectors,
        private readonly AuthorStylesheetProjectionContext $context
    ) {
        $this->deviceMatches = new CssSelectorMatchCache();
        if ( ! $context->emits(SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS) ) {
            return;
        }
        foreach ( $context->authorStyles->sourceBody()->getElementsByTagName('*') as $element ) {
            $evidence = SourceDom::attr($element, CaptureEvidence::DEVICE_CLASS);
            $devices = '' === $evidence ? null : json_decode($evidence, true);
            if ( ! is_array($devices) ) {
                continue;
            }
            $classes = SourceDom::tokens(implode(' ', array_filter($devices, 'is_string')));
            $added = array_diff($classes, SourceDom::tokens(SourceDom::attr($element, 'class')));
            if ( array() === $added ) {
                continue;
            }
            $this->deviceMatches->assumeClasses($element, array_values($added));
            $this->deviceOnlyClasses += array_fill_keys($added, true);
            if ( in_array(strtolower($element->tagName), array( 'a', 'button' ), true)
                || '' !== $context->selectorProjections->controlMarker($element->getNodePath() ?? '')
            ) {
                $this->controls[] = $element;
            }
        }
    }

    /** The link rules to emit directly after the authored rule. */
    public function rules(string $prelude, string $body): string
    {
        if ( array() === $this->controls ) {
            return '';
        }
        $sizes = array_filter(
            CssRuleAnalyzer::declarationList($body),
            static fn (array $declaration): bool => in_array($declaration['name'], self::PROPERTIES, true)
        );
        if ( array() === $sizes ) {
            return '';
        }
        $arms = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $selector = trim($selector);
            $parsed = $this->context->sourceStyles->parsedSelector($selector);
            if ( ($parsed['supported'] ?? false) && $this->reachesControlOnAnotherDevice($selector, $parsed) ) {
                $arms[] = $this->selectors->rewriteSourceTagTypes($selector, $parsed, $this->context, '', self::subjectTypeOnWrapper($parsed));
            }
        }
        if ( array() === $arms ) {
            return '';
        }

        $neutral = '.' . SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS;
        $css = $this->rule($arms, $neutral, $sizes, false);
        // A button that states no height at rest carries an important
        // `height:auto` reset (EngineSupportCss). Only there must the device's
        // own height be important too.
        $heights = array_filter($sizes, static fn (array $declaration): bool => in_array($declaration['name'], array( 'height', 'block-size' ), true));
        if ( array() !== $heights ) {
            $css .= $this->rule($arms, $neutral . ':not(' . $neutral . '-author-height):not(' . $neutral . '-conditional-height)', $heights, true);
        }
        return $css;
    }

    /** @param array<string, mixed> $parsed */
    private function reachesControlOnAnotherDevice(string $selector, array $parsed): bool
    {
        $named = array_merge(...array_map(static fn (array $compound): array => $compound['classes'] ?? array(), $parsed['compounds'] ?? array()));
        if ( array() === array_intersect_key(array_fill_keys($named, true), $this->deviceOnlyClasses) ) {
            return false;
        }
        $resting = $this->selectors->restingSourceElements($selector, $parsed, $this->context);
        foreach ( $this->controls as $control ) {
            if ( ! in_array($control, $resting, true) && ($this->deviceMatches->matches($control, $selector, $parsed, true)['matches'] ?? false) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The wrapper is a `div` that names its source tag in a class. `:is()`
     * keeps the weight of the authored type.
     *
     * @param array<string, mixed> $parsed
     * @return array<int, array{end: int, value: string}>
     */
    private static function subjectTypeOnWrapper(array $parsed): array
    {
        $subject = (int) ($parsed['rightmost_compound_span']['start'] ?? 0);
        $replacements = array();
        foreach ( $parsed['type_spans'] ?? array() as $span ) {
            if ( (int) $span['start'] >= $subject ) {
                $replacements[(int) $span['start']] = array(
                    'end' => (int) $span['end'],
                    'value' => ':is(' . $span['name'] . ',:where(.' . EngineMarker::subjectTagClass((string) $span['name']) . '))',
                );
            }
        }
        return $replacements;
    }

    /**
     * @param list<string> $arms
     * @param array<array-key, array{name: string, value: string}> $declarations
     */
    private function rule(array $arms, string $wrapper, array $declarations, bool $important): string
    {
        $link = ':where(' . $wrapper . ')' . $this->selectors->buttonLinkTarget($this->context);
        $body = array_map(
            static fn (array $declaration): string => $declaration['name'] . ':'
                . ($important ? CssValueInspector::withoutImportant($declaration['value']) . '!important' : $declaration['value']),
            $declarations
        );
        return implode(',', array_map(static fn (string $arm): string => $arm . $link, $arms)) . '{' . implode(';', $body) . '}';
    }
}
