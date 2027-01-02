<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Grid tracks and gaps that a box in a form takes with another device's classes.
 *
 * The capture overlay swaps those classes on the source box. A provider form
 * lays its fields out on a box of its own, inside the source box, that has none
 * of them. The author rule therefore also declares its value as a custom
 * property, which the provider box inherits, and the layout graph states that
 * property with the desktop value as fallback. The property is named after its
 * device and value, so one inherited from further out cannot state another.
 */
final class DeviceClassLayout
{
    private const PROPERTIES = array( 'grid-template-columns', 'grid-template-rows', 'gap', 'row-gap', 'column-gap' );

    /** @var array<string, array<string, true>> Device to the classes some box has only there. */
    private array $classes = array();

    /** @var array<string, CssSelectorMatchCache> Device to a match memo that sees the document as that device does. */
    private array $matches = array();

    /** @var array<string, list<DOMElement>> Device to the boxes that take other classes there. */
    private array $boxes = array();

    /** @param iterable<DOMElement> $elements */
    public function __construct(iterable $elements)
    {
        foreach ( $elements as $element ) {
            if ( ! $element->hasAttribute(CaptureEvidence::DEVICE_CLASS) ) {
                continue;
            }
            $swapped = AuthorStyleAnalysis::swappedClasses($element) ?? array();
            if ( array() === $swapped ) {
                continue;
            }
            $own = SourceDom::classNames($element);
            foreach ( json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true) as $device => $recorded ) {
                if ( 'desktop' === $device || 1 !== preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', (string) $device) ) {
                    continue;
                }
                $tokens = SourceDom::tokens($recorded);
                $this->classes[$device] = ($this->classes[$device] ?? array()) + array_fill_keys(array_diff($tokens, $own), true);
                $this->boxes[$device][] = $element;
                $this->matches[$device] ??= self::deviceMatches($element, $device);
                $this->matches[$device]->assumeAttribute($element, 'class', implode(' ', array_unique(array_merge(array_diff($own, $swapped), $tokens))));
            }
        }
    }

    /** @return array<string, CssSelectorMatchCache> */
    public function matchesByDevice(): array
    {
        return $this->matches;
    }

    /**
     * The base layout facts with a live reference wherever a device's own
     * classes state another value.
     *
     * @param array<string, array<string, mixed>> $base
     * @param array<string, array<string, array<string, mixed>>> $deviceBases Device to the facts that hold there.
     * @return array<string, string> Property to value.
     */
    public function references(array $base, array $deviceBases): array
    {
        $references = array();
        foreach ( array_intersect_key($base, array_flip(self::PROPERTIES)) as $property => $fact ) {
            foreach ( $deviceBases as $device => $facts ) {
                $other = $facts[$property] ?? null;
                if ( null !== $other && $other['value'] !== $fact['value'] && $this->namesDeviceClass($device, $other['selector']) ) {
                    $references[$property] = 'var(' . self::name($device, $property, $other['value']) . ',' . ($references[$property] ?? $fact['value']) . ')';
                }
            }
        }
        return $references;
    }

    /** The custom properties to declare directly after the authored rule. */
    public function rules(string $prelude, string $body): string
    {
        if ( array() === $this->classes ) {
            return '';
        }
        $declarations = CssRuleAnalyzer::declarations($body, self::PROPERTIES);
        $css = '';
        foreach ( array() === $declarations ? array() : $this->classes as $device => $_ ) {
            $arms = array_filter(
                array_map('trim', CssStylesheetTransformer::splitSelectorList($prelude) ?? array()),
                fn (string $selector): bool => ! str_contains($selector, '::') && $this->namesDeviceClass($device, $selector) && $this->matchesBox($device, $selector)
            );
            if ( array() === $arms ) {
                continue;
            }
            $gate = ':where(html[' . CaptureEvidence::SELECTED_DOCUMENT . '="' . $device . '"] *)';
            $css .= implode(',', array_map(static fn (string $arm): string => $arm . $gate, $arms)) . '{'
                . implode(';', array_map(static function (array $declaration) use ($device): string {
                    $value = CssValueInspector::withoutImportant($declaration['value']);
                    return self::name($device, $declaration['name'], $value) . ':' . $value;
                }, $declarations)) . '}';
        }
        return $css;
    }

    private function namesDeviceClass(string $device, string $selector): bool
    {
        foreach ( CssSelectorMatcher::parse($selector)['compounds'] ?? array() as $compound ) {
            if ( array() !== array_intersect_key(array_flip($compound['classes'] ?? array()), $this->classes[$device]) ) {
                return true;
            }
        }
        return false;
    }

    private function matchesBox(string $device, string $selector): bool
    {
        $parsed = CssSelectorMatcher::parse($selector);
        foreach ( $this->boxes[$device] as $box ) {
            if ( $this->matches[$device]->matches($box, $selector, $parsed)['matches'] ) {
                return true;
            }
        }
        return false;
    }

    private static function name(string $device, string $property, string $value): string
    {
        return '--blocks-engine-device-' . substr(hash('sha256', $device . "\0" . $property . "\0" . trim($value)), 0, 12);
    }

    private static function deviceMatches(DOMElement $element, string $device): CssSelectorMatchCache
    {
        $matches = new CssSelectorMatchCache();
        $root = $element->ownerDocument?->documentElement;
        if ( null !== $root ) {
            $matches->assumeAttribute($root, CaptureEvidence::SELECTED_DOCUMENT, $device);
        }
        return $matches;
    }
}
