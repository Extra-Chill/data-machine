<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * Author declarations an element resolves to at a reference viewport, read
 * from the author analysis (every authored property, with its condition
 * stack) rather than the source-style allow-list. The rules are read once per
 * author rule set, and shared by the viewports where the same conditions hold.
 */
final class AuthorViewportDeclarations
{
    /** Rule sets kept at once: the resting rules, and those of a runtime state. */
    private const MAX_RULE_SETS = 2;

    /** @var list<array{source: list<array<string, mixed>>, queries: ContainerStyleQueries, rules: AuthorViewportRules}> The rule sets read, the latest first. */
    private array $ruleSets = array();
    /** @var list<array<string, mixed>>|null */
    private ?array $breakpointSource = null;
    /** @var list<float> */
    private array $breakpoints = array();
    private ?DeviceOverlayCascade $overlay = null;
    private ?AuthorStyleAnalysis $overlaySource = null;

    /** @return array<string,true> Values owned by the captured overlay, not native supports. */
    public function overlayDifferences(DOMElement $element): array
    {
        $author = $this->session->authorStyleAnalysis();
        if (!$author->hasDeviceOverlay) return array();
        if ($author !== $this->overlaySource) {
            $this->overlaySource = $author;
            $this->overlay = new DeviceOverlayCascade($this->cascade, $author, $this->session->sourceStyleResolutionState()->selectorMatchCache);
        }
        return $this->overlay?->differing($element) ?? array();
    }

    public function soleDeviceStylesNoBorder(DOMElement $element): bool
    {
        $this->overlayDifferences($element);
        return $this->session->authorStyleAnalysis()->hasDeviceOverlay && true === $this->overlay?->soleDeviceStylesNoBorder($element);
    }

    /**
     * A record of the inline style each device has, where a width without any
     * border style says that it draws nothing. WordPress gives every element
     * whose inline style names a border width a solid border.
     */
    public function withUnstyledBordersStated(DOMElement $element, string $record): string
    {
        $devices = json_decode($record, true);
        if (!is_array($devices) || !str_contains($record, '-width')) return $record;
        $this->overlayDifferences($element);
        $stated = $devices;
        foreach ($devices as $device => $style) {
            if (!is_string($style) || !str_contains($style, '-width')
                || array() === array_intersect(array_keys(SourceDeclarations::verbatim($style)), array('border-width', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width'))
                || true !== $this->overlay?->stylesNoBorder($element, (string) $device)) continue;
            $stated[$device] = rtrim($style, "; \n\r\t") . ';border-style:none';
        }

        return $stated === $devices ? $record : (string) json_encode($stated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> */
    public function overlayChangingVariables(): array
    {
        return $this->overlay?->changingVariables() ?? array();
    }

    public function releaseOverlay(): void
    {
        $this->overlay = $this->overlaySource = null;
    }

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly SourceCascade $cascade
    ) {
    }

    /**
     * {@see SourceCascade::collapsedViewportDeclarations()} read from the author analysis
     * instead of the source-style collections.
     *
     * The source-style collections keep only the classification allow-list,
     * which leaves out the transform family (runtime-animatable, so kept out
     * of the resting cascade) and the logical inset and margin properties. An
     * element's placement needs those, and the author analysis keeps every
     * declaration together with its condition stack. The cascade rules are
     * the same: author importance, layer and specificity priority, authored
     * declaration order, inline style last, conditions evaluated at
     * {@see StyleResolver::MOBILE_REFERENCE_WIDTH}.
     *
     * `$stateClasses` resolves the element in a runtime state, matching it as
     * if script had added those classes (an opened menu panel).
     *
     * @param list<string> $properties
     * @param list<string> $stateClasses
     * @return array<string, string>
     */
    public function collapsed(DOMElement $element, array $properties, array $stateClasses = array()): array
    {
        return $this->atViewport($element, $properties, StyleResolver::MOBILE_REFERENCE_WIDTH, stateClasses: $stateClasses);
    }

    /**
     * The class whose rules show an element that is hidden at rest at the
     * collapsed viewport (`.panel{width:0} .panel.active{width:100%}`), so the
     * state script puts it in can be read with {@see self::collapsed()}.
     * Empty when the element shows at rest, or no single class shows it.
     *
     * @return list<string>
     */
    public function openingClasses(DOMElement $element): array
    {
        if ( ! self::hides($this->collapsed($element, self::HIDING_PROPERTIES)) ) {
            return array();
        }
        $own = SourceDom::tokens(SourceDom::attr($element, 'class'));
        $candidates = array();
        foreach ( $this->session->authorStyleAnalysis()->stateStyleRules() as $rule ) {
            if ( array() === array_intersect_key(ArrayField::array($rule, 'declarations'), array_flip(self::HIDING_PROPERTIES)) ) {
                continue;
            }
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                $compounds = $record['parsed']['compounds'] ?? array();
                $subject = $compounds[count($compounds) - 1] ?? array();
                $added = array_values(array_diff($subject['classes'] ?? array(), $own));
                if ( 1 !== count($added) ) {
                    continue;
                }
                // The class has to make this rule reach the element: `.card
                // .button{display:flex}` says nothing about a menu elsewhere.
                $worn = new CssSelectorMatchCache();
                $worn->assumeClasses($element, $added);
                // A rule that already matches an element elsewhere at rest
                // (`.menu-button{display:block}`, `nav.active`) is about it.
                if ( CssSelectorMatcher::matches($element, $record['parsed'], cache: $worn)['matches'] && ! $this->matchesElsewhereAtRest($element, $added[0], $record['parsed']) ) {
                    $candidates[$added[0]] = true;
                }
            }
        }
        foreach ( array_keys($candidates) as $class ) {
            if ( ! self::hides($this->collapsed($element, self::HIDING_PROPERTIES, array( (string) $class ))) ) {
                return array( (string) $class );
            }
        }

        return array();
    }

    /** @param array<string, mixed> $parsed A selector whose subject has the class. */
    private function matchesElsewhereAtRest(DOMElement $element, string $class, array $parsed): bool
    {
        foreach ( $this->session->authorStyleAnalysis()->sourceElementsByClass($class) as $other ) {
            if ( ! SourceDom::elementContains($element, $other) && ( CssSelectorMatcher::matches($other, $parsed, true)['matches'] ?? false ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The state the page's script puts it in to show an element that is hidden
     * at rest at the collapsed viewport: the class, and the element that takes
     * it, which is the element itself or a box around it
     * (`header.open nav{display:flex}`).
     *
     * @return array{0: DOMElement, 1: list<string>}|null
     */
    public function openingState(DOMElement $element): ?array
    {
        if ( ! self::hides($this->collapsed($element, self::HIDING_PROPERTIES)) ) {
            return null;
        }
        $authorStyles = $this->session->authorStyleAnalysis();
        $classes = array();
        foreach ( $authorStyles->stateStyleRules() as $rule ) {
            if ( array() === array_intersect_key(ArrayField::array($rule, 'declarations'), array_flip(self::HIDING_PROPERTIES)) ) {
                continue;
            }
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                foreach ( $record['parsed']['compounds'] ?? array() as $compound ) {
                    foreach ( $compound['classes'] ?? array() as $class ) {
                        if ( $authorStyles->isToggledClass($class) ) $classes[$class] = true;
                    }
                }
            }
        }
        for ( $box = $element; $box instanceof DOMElement && array() !== $classes; $box = $box->parentNode ) {
            foreach ( array_map('strval', array_keys($classes)) as $class ) {
                if ( ! self::hides($this->atViewport($element, self::HIDING_PROPERTIES, StyleResolver::MOBILE_REFERENCE_WIDTH, stateClasses: array( $class ), stateElement: $box)) ) {
                    return array( $box, array( $class ) );
                }
            }
        }

        return null;
    }

    private const HIDING_PROPERTIES = array( 'display', 'visibility', 'opacity', 'width', 'height', 'max-width', 'max-height' );

    /** @param array<string, string> $declarations */
    private static function hides(array $declarations): bool
    {
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        if ( 'none' === CssValueInspector::declared($declarations, 'display')
            || in_array(CssValueInspector::declared($declarations, 'visibility'), array( 'hidden', 'collapse' ), true)
            || ( is_numeric($opacity) && 0.0 === (float) $opacity ) ) {
            return true;
        }
        foreach ( array( 'width', 'height', 'max-width', 'max-height' ) as $property ) {
            if ( CssValueInspector::isZeroLength(CssValueInspector::declared($declarations, $property)) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same author-analysis cascade as
     * {@see self::collapsed()}, with conditions evaluated at
     * the desktop reference viewport ({@see StyleResolver::DESKTOP_REFERENCE_WIDTH}).
     * Unlike the source-style collections it sees every authored property
     * (`float`, `white-space`, `word-spacing`, …), so a caller can ask how an
     * element lays out where the allow-list is silent. A value is the declared
     * one, not an inherited one: a caller walks the ancestors itself.
     *
     * Capture disclosure CSS remains available for presentation, but callers
     * judging source visibility can exclude the producer's runtime rules.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    public function reference(DOMElement $element, array $properties, bool $excludeCaptureDisclosure = false): array
    {
        return $this->atViewport($element, $properties, StyleResolver::DESKTOP_REFERENCE_WIDTH, $excludeCaptureDisclosure);
    }

    /**
     * `$pseudoElement` (`before` or `after`) resolves that generated box of
     * the element instead: only rules whose subject is that pseudo-element
     * apply, and the element's inline style and presentational hints do not.
     *
     * @param list<string> $properties
     * @param list<string> $stateClasses
     * @param ?callable(string): bool $excludeSelector Rules whose selector it accepts do not apply.
     * @param bool $inline Whether the element's own style attribute applies.
     * @param ?DOMElement $stateElement The element script adds `$stateClasses` to, when it is an ancestor of this one.
     * @return array<string, string>
     */
    public function atViewport(DOMElement $element, array $properties, float $viewportWidth, bool $excludeCaptureDisclosure = false, array $stateClasses = array(), string $pseudoElement = '', ?float $viewportHeight = null, ?callable $excludeSelector = null, bool $inline = true, ?DOMElement $stateElement = null): array
    {
        $pseudoElement = strtolower($pseudoElement);
        // A runtime state has a cache of its own, and a callback is opaque.
        if ( array() !== $stateClasses || null !== $excludeSelector ) {
            return $this->resolveAtViewport($element, $properties, $viewportWidth, $excludeCaptureDisclosure, $stateClasses, $pseudoElement, $viewportHeight, $excludeSelector, $inline, $stateElement);
        }
        $question = implode(',', $properties) . '|' . $viewportWidth . '|' . $viewportHeight . '|' . $pseudoElement . ( $excludeCaptureDisclosure ? '|x' : '|' ) . ( $inline ? 'i' : '' );

        return $this->answered($element, 'viewport', $question, fn (): array => $this->resolveAtViewport($element, $properties, $viewportWidth, $excludeCaptureDisclosure, array(), $pseudoElement, $viewportHeight, null, $inline, null));
    }

    private const MAX_ANSWERS = 65536;

    /** @var array<string, array<string, array<int|string, string>>> Answers per element, by what was asked. */
    private array $answers = array();

    private int $answerCount = 0;

    /** @var list<array<string, mixed>>|null The rules {@see $answers} were read from. */
    private ?array $answersRules = null;

    /** A new match cache counts its revisions and element keys anew. */
    private ?CssSelectorMatchCache $answersMatches = null;

    private int $answersRevision = -1;

    /**
     * The answer to a question about an element's author styles, kept as long
     * as the selector matches it rests on. What a conversion step can write on
     * the element without dropping those matches is part of the question.
     *
     * @param \Closure(): array<int|string, string> $answer
     * @return array<int|string, string>
     */
    private function answered(DOMElement $element, string $kind, string $question, \Closure $answer): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        $matches = $authorStyles->selectorMatchCache();
        $rules = $authorStyles->styleRules();
        if ( $matches !== $this->answersMatches || $rules !== $this->answersRules || $matches->revision() !== $this->answersRevision || $this->answerCount >= self::MAX_ANSWERS ) {
            $this->answers = array();
            $this->answerCount = 0;
            $this->answersMatches = $matches;
            $this->answersRules = $rules;
            $this->answersRevision = $matches->revision();
        }
        if ( ! $element->isConnected ) {
            return $answer();
        }
        $key = $matches->elementKey($element);
        $question = $kind . '|' . $question;
        foreach ( self::ANSWER_ATTRIBUTES as $attribute ) {
            $question .= "\0" . $element->getAttribute($attribute);
        }
        if ( ! isset($this->answers[$key][$question]) ) {
            $this->answers[$key][$question] = $answer();
            ++$this->answerCount;
        }

        return $this->answers[$key][$question];
    }

    private const ANSWER_ATTRIBUTES = array( 'style', 'align', 'valign', CaptureEvidence::DEVICE_CLASS, CaptureEvidence::DEVICE_INLINE );

    /**
     * @param list<string> $properties
     * @param list<string> $stateClasses
     * @param ?callable(string): bool $excludeSelector
     * @return array<string, string>
     */
    private function resolveAtViewport(DOMElement $element, array $properties, float $viewportWidth, bool $excludeCaptureDisclosure, array $stateClasses, string $pseudoElement, ?float $viewportHeight, ?callable $excludeSelector, bool $inline, ?DOMElement $stateElement): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        $styleRules = array() === $stateClasses ? $authorStyles->styleRules() : $authorStyles->stateStyleRules();
        $ruleSet = $this->ruleSet($styleRules);
        $declaring = $ruleSet->declaring($ruleSet->conditionsHolding($viewportWidth, $viewportHeight), $properties, $pseudoElement, $excludeCaptureDisclosure);
        $selectorCache = $authorStyles->selectorMatchCache();
        if ( array() !== $stateClasses ) {
            $selectorCache = new CssSelectorMatchCache();
            $selectorCache->assumeClasses($stateElement ?? $element, $stateClasses);
        }
        // Only rules one of whose selectors' subject the element could match
        // are matched; every other rule is a supported non-match (#6752).
        $rules = $selectorCache->styleRuleCandidates($element, $declaring['collection'], $declaring['index']);
        $matches = static function (string $selector) use ($element, $selectorCache, $ruleSet, $excludeSelector): bool {
            $match = $selectorCache->matches($element, $selector, $ruleSet->parsedSelector($selector));

            return ( $match['supported'] ?? false ) && ( $match['matches'] ?? false )
                && ( null === $excludeSelector || ! $excludeSelector($selector) );
        };

        return $this->cascade->declarationsAtViewport($element, $properties, $rules, $matches, $viewportWidth, $inline && '' === $pseudoElement, $viewportHeight);
    }

    /**
     * Whether a captured device's own stylesheets give the element another
     * value than the desktop ones. The capture limits such a sheet to a device
     * by attribute, not by media, so its rules carry no condition.
     */
    public function differsByCaptureDevice(DOMElement $element, string $property): bool
    {
        return array() !== $this->propertiesDifferingByCaptureDevice($element, array( $property ));
    }

    /**
     * The given properties {@see differsByCaptureDevice()} holds for, reading
     * the element's rules once for all of them.
     *
     * @param list<string> $properties
     * @return list<string>
     */
    public function propertiesDifferingByCaptureDevice(DOMElement $element, array $properties): array
    {
        return $this->answered($element, 'devices', implode(',', $properties), fn (): array => array_values(array_unique(array_merge(
            $this->propertiesOfSwappedClasses($element, $properties),
            array_values(array_filter($properties, fn(string $property): bool => $this->overlayChanges($element, $property))),
            $this->propertiesDifferingByDeviceSheet($element, $properties)
        ))));
    }

    public function overlayChanges(DOMElement $element, string $property): bool
    {
        $differences = $this->overlayDifferences($element);
        if (isset($differences[$property])) return true;
        if (str_starts_with($property, '--')) return false;
        foreach ($differences as $changed => $_) {
            if (str_starts_with($changed, '--')) continue;
            if (str_starts_with($property, $changed . '-') || str_starts_with($changed, $property . '-')) return true;
        }
        return false;
    }

    /**
     * Prove a resting text colour is the same when each captured device supplies
     * both its own stylesheet and its own classes. Testing a phone stylesheet
     * against the desktop classes can instead see no colour declaration at all.
     */
    public function sharedSwappedTextColor(DOMElement $element, string $resting): ?string
    {
        $devices = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        if (!is_array($devices) || count($devices) < 2 || $devices !== array_filter($devices, 'is_string')) return null;
        $expected = CssColor::parse($resting);
        if (null === $expected || null !== CssColor::lightDark($resting)) return null;
        $analysis = $this->session->authorStyleAnalysis();
        foreach (array_unique(array_merge(array_keys($devices), $analysis->captureDevices())) as $device) {
            // A device-specific inline declaration could change a token
            // or the colour itself. Leave that cascade to the stylesheet.
            for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
                if ($node->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return null;
            }
            $matches = self::matchesWithDeviceClasses($element, (string) $device);
            $color = $this->deviceRestingDeclaration($element, 'color', $device, $matches);
            if (null === $color || '' === $color || CssValueInspector::isImportant($color)) return null;
            $uncertain = false;
            $steps = 128;
            $resolve = function (DOMElement $start, string $value, array $reading = array()) use (&$resolve, &$uncertain, &$steps, $device, $matches): ?string {
                return CssVariableExpander::expand($value, function (string $name) use ($start, $reading, &$resolve, &$uncertain, &$steps, $device, $matches): ?string {
                    if ($uncertain || --$steps < 0 || isset($reading[$name])) {
                        $uncertain = true;
                        return null;
                    }
                    for ($node = $start; $node instanceof DOMElement; $node = $node->parentNode) {
                        $declared = $this->deviceRestingDeclaration($node, $name, $device, $matches);
                        if (null === $declared) {
                            $uncertain = true;
                            return null;
                        }
                        $declared = CssValueInspector::withoutImportant($declared);
                        if ('' === $declared || in_array(strtolower($declared), array('inherit', 'unset'), true)) continue;
                        if ('initial' === strtolower($declared)) return null;
                        if (in_array(strtolower($declared), array('revert', 'revert-layer'), true)) {
                            $uncertain = true;
                            return null;
                        }
                        return $resolve($node, $declared, $reading + array($name => true));
                    }
                    return null;
                });
            };
            $resolved = $resolve($element, $color);
            if ($uncertain || null === $resolved || null !== CssColor::lightDark($resolved) || CssColor::parse($resolved) !== $expected) return null;
        }
        return $resting;
    }

    /**
     * Prove that the winning font family is the resting one with each captured
     * device's own stylesheet and classes. A rule for a class only one device
     * has (`.title.compact{font:14px serif}`) may name another family and lose
     * to a later rule. A family read from a custom property is left to the
     * stylesheet.
     */
    public function keepsFontFamilyAcrossSwappedClasses(DOMElement $element, string $family): bool
    {
        $devices = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        if (!is_array($devices) || count($devices) < 2 || $devices !== array_filter($devices, 'is_string') || $this->overlayChanges($element, 'font-family')) return false;
        foreach (array_unique(array_merge(array_keys($devices), $this->session->authorStyleAnalysis()->captureDevices())) as $device) {
            $matches = self::matchesWithDeviceClasses($element, (string) $device);
            // A shorthand that still reads a token has no family of its own.
            if ('' !== $this->deviceRestingDeclaration($element, 'font', $device, $matches)) return false;
            $declared = $this->deviceRestingDeclaration($element, 'font-family', $device, $matches);
            if (null === $declared || str_contains($declared, 'var(') || CssValueInspector::comparable($declared) !== CssValueInspector::comparable($family)) return false;
        }
        return true;
    }

    /**
     * Selector matches with the classes one captured device gives the element
     * and those around it. The capture replay leaves the served classes on a
     * device the record does not name.
     */
    private static function matchesWithDeviceClasses(DOMElement $element, string $device): CssSelectorMatchCache
    {
        $matches = new CssSelectorMatchCache();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $swapped = AuthorStyleAnalysis::swappedClasses($node);
            if (!$swapped) continue;
            $record = json_decode($node->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
            if (!isset($record[$device])) continue;
            $classes = array_merge(array_diff(SourceDom::classNames($node), $swapped), SourceDom::tokens($record[$device]));
            $matches->assumeAttribute($node, 'class', implode(' ', array_unique($classes)));
        }
        return $matches;
    }

    /** Null when the declaration can vary beyond the device's resting rules. */
    private function deviceRestingDeclaration(DOMElement $element, string $property, string $device, CssSelectorMatchCache $matches): ?string
    {
        $rules = array();
        foreach ($this->session->authorStyleAnalysis()->subjectRuleCandidates($element, attributeValues: true, matches: $matches) as $rule) {
            if (!isset($rule['declarations'][$property]) || ( !empty($rule['capture_devices']) && !in_array($device, $rule['capture_devices'], true) )) continue;
            $selectors = array();
            foreach ($rule['selectors'] as $record) {
                $selector = $record['selector'];
                $state = StyleResolver::selectorCarriesPseudoState($selector);
                $match = $matches->matches($element, $selector, $record['parsed'], $state);
                if (!$match['matches']) continue;
                if ($state || !empty($rule['conditions'])) return null;
                $selectors[] = $selector;
            }
            if (array() !== $selectors) {
                $rules[] = array_replace($rule, array('selectors' => $selectors, 'conditions' => array()));
            }
        }
        return $this->cascade->declarationsAtViewport($element, array($property), $rules, static fn (string $selector): bool => true)[$property] ?? '';
    }

    /**
     * The given properties that a rule sets on the element with the classes of
     * one captured device only ({@see CaptureEvidence::DEVICE_CLASS}). The
     * overlay swaps the classes, which a value written inline would outrank.
     *
     * @param list<string> $properties
     * @return list<string>
     */
    private function propertiesOfSwappedClasses(DOMElement $element, array $properties): array
    {
        $swapped = $element->hasAttribute(CaptureEvidence::DEVICE_CLASS) ? AuthorStyleAnalysis::swappedClasses($element) ?? array() : array();
        if ( array() === $swapped ) {
            return array();
        }
        $record = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        $devices = array_map(static fn (string $classes): array => SourceDom::tokens($classes), $record);
        $copies = $this->session->sourceStyleResolutionState()->deviceCopies();
        $painting = in_array('color', $properties, true) ? array_filter($devices, static fn (string $device): bool => $copies->paintsText($element, $device), ARRAY_FILTER_USE_KEY) : $devices;
        $inline = array_keys(SourceDeclarations::inline($element));
        $related = static fn (string $property, string $declared): bool => $property === $declared || str_starts_with($property, $declared . '-') || str_starts_with($declared, $property . '-');
        $differing = array();
        $partial = array();
        foreach ( $swapped as $class ) {
            foreach ( $this->session->authorStyleAnalysis()->swappedClassRules($class) as [ $selector, $declarations ] ) {
                if ( StyleResolver::selectorCarriesPseudoState($selector) ) {
                    continue;
                }
                $compounds = CssSelectorMatcher::parse($selector)['compounds'] ?? array();
                $subject = array() === $compounds ? array() : $compounds[ array_key_last($compounds) ]['classes'] ?? array();
                $having = array_filter($devices, static fn (array $classes): bool => array() === array_diff($subject, $classes));
                if ( ! in_array($class, $subject, true) || array() === $having || count($having) === count($devices) ) {
                    continue;
                }
                if ( in_array(count(array_intersect_key($having, $painting)), array( 0, count($painting) ), true) ) {
                    unset($declarations['color']);
                }
                // A rule the desktop classes match gives the resting value itself.
                $partial[] = array( isset($having['desktop']), $declarations );
            }
        }
        foreach ( $properties as $property ) {
            foreach ( $partial as [ , $declarations ] ) {
                foreach ( array_keys($declarations) as $declared ) {
                    if ( $related($property, (string) $declared) && ( $property !== $declared || ! $this->restatesRestingValue($element, $property, $partial) ) ) {
                        $differing[ $property ] = true;
                    }
                }
            }
        }

        return array_values(array_filter(
            array_keys($differing),
            static fn (string $property): bool => array() === array_filter($inline, static fn (string $declared): bool => $related($property, $declared))
        ));
    }

    /**
     * Whether every rule for another device's classes gives the property the
     * value the element has at rest, down to the custom properties it reads.
     *
     * @param list<array{0: bool, 1: array<string, mixed>}> $partial Rules only some devices' classes match: whether the desktop's do, and their declarations.
     * @param array<string, true> $reading Custom properties being compared, to end a cycle.
     */
    private function restatesRestingValue(DOMElement $element, string $property, array $partial, array $reading = array()): bool
    {
        if ( isset($reading[ $property ]) ) {
            return false;
        }
        $reading[ $property ] = true;
        $resting = null;
        foreach ( $partial as [ $isDesktop, $declarations ] ) {
            if ( ! isset($declarations[ $property ]) ) {
                continue;
            }
            $value = $declarations[ $property ];
            $resting ??= $this->reference($element, array( $property ))[ $property ] ?? '';
            if ( $isDesktop || ! is_string($value) || '' === $resting || CssValueInspector::comparable($value) !== CssValueInspector::comparable($resting) ) {
                return false;
            }
        }
        if ( null === $resting ) {
            // Read by a compared value, and no per-device class sets it.
            return true;
        }
        preg_match_all('/var\(\s*(--[\w-]+)/', $resting, $variables);
        foreach ( array_unique($variables[1]) as $variable ) {
            if ( ! $this->restatesRestingValue($element, $variable, $partial, $reading) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $properties
     * @return list<string>
     */
    private function propertiesDifferingByDeviceSheet(DOMElement $element, array $properties): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        $devices = $authorStyles->captureDevices();
        if ( array() === $devices ) {
            return array();
        }
        $requested = array_flip($properties);
        // Only a rule limited to a device or a condition can make devices
        // differ. Most elements have none that sets a requested property, so
        // look before matching every rule that does.
        if ( array() === array_intersect_key($requested, $authorStyles->subjectVariantProperties($element)) ) {
            return array();
        }
        $declaring = array();
        foreach ( $authorStyles->subjectRuleCandidates($element, attributeValues: true) as $rule ) {
            // Read the few requested keys first: most rules declare none.
            $declares = false;
            foreach ( $properties as $property ) {
                if ( isset($rule['declarations'][ $property ]) ) {
                    $declares = true;
                    break;
                }
            }
            if ( $declares ) {
                $declaring[] = array( $rule, array_intersect_key($rule['declarations'], $requested) );
            }
        }
        // A device the element is not shown on gives it no value at all.
        $captured = $devices;
        $copies = $this->session->sourceStyleResolutionState()->deviceCopies();
        $devices = $copies->showing($element, $devices);
        [ $reference, $elsewhere ] = $copies->of($element, $devices);
        if ( array() !== $devices && ! in_array($reference, $devices, true) ) {
            $reference = $devices[0];
        }
        $selectorCache = $authorStyles->selectorMatchCache();
        $rules = array();
        // Only a matching rule limited to a device or a condition can make devices differ.
        $candidates = array();
        // A device sheet's rule that names no device document reaches every copy.
        $ungated = array();
        foreach ( $declaring as [ $rule, $declarations ] ) {
            $selectors = array();
            foreach ( $rule['selectors'] as $record ) {
                if ( ( $selectorCache->matches($element, $record['selector'], $record['parsed'])['matches'] ?? false )
                    && ! StyleResolver::selectorCarriesPseudoState($record['selector'])
                ) {
                    $selectors[] = $record['selector'];
                }
            }
            if ( array() === $selectors ) {
                continue;
            }
            $ruleDevices = $rule['capture_devices'] ?? array();
            $conditions = $rule['conditions'] ?? array();
            if ( array() !== $ruleDevices || array() !== $conditions ) {
                $candidates += $declarations;
                foreach ( $selectors as $selector ) {
                    if ( ! str_contains($selector, CaptureEvidence::DEVICE_DOCUMENT) ) {
                        $ungated += $declarations;
                    }
                }
            }
            $rules[] = array(
                'selectors' => $selectors,
                'declarations' => $declarations,
                'conditions' => $conditions,
                'layer' => $rule['layer'] ?? null,
                'capture_devices' => $ruleDevices,
            );
        }
        $candidates = array_keys($candidates);
        if ( array() === $candidates ) {
            return array();
        }
        $values = fn (string $device, bool $everySheet = false): array => $this->cascade->declarationsAtViewport(
            $element,
            $candidates,
            $everySheet ? $rules : array_filter($rules, static fn (array $rule): bool => array() === $rule['capture_devices'] || in_array($device, $rule['capture_devices'], true)),
            static fn (string $selector): bool => true,
            'mobile' === $device ? StyleResolver::MOBILE_REFERENCE_WIDTH : StyleResolver::DESKTOP_REFERENCE_WIDTH
        );
        $resting = $values($reference);
        $differing = array();
        $compare = static function (array $current, array $compared) use ($element, $resting, &$differing): void {
            foreach ( $compared as $property ) {
                $unstated = self::unstatedValue($element, $property);
                if ( CssValueInspector::comparable($resting[ $property ] ?? $unstated) !== CssValueInspector::comparable($current[ $property ] ?? $unstated) ) {
                    $differing[ $property ] = true;
                }
            }
        };
        // Blocks take their values from every device's sheets together, so one
        // for a device that never shows the element can still win there.
        if ( count($devices) < count($captured) ) {
            $compare($values($reference, true), $candidates);
        }
        foreach ( $devices as $device ) {
            $compared = in_array($device, $elsewhere, true) ? array_intersect($candidates, array_keys($ungated)) : $candidates;
            if ( in_array('color', $compared, true) && ! $copies->paintsText($element, $device) ) {
                $compared = array_diff($compared, array( 'color' ));
            }
            if ( $device !== $reference && array() !== $compared ) {
                $compare($values($device), $compared);
            }
        }

        return array_keys($differing);
    }

    /**
     * What a property computes to where no author rule states it, when that is
     * known. A link has no user-agent padding or margin, so a reset such as
     * `a{padding:0}` that only one device's sheet carries changes nothing.
     */
    private static function unstatedValue(DOMElement $element, string $property): string
    {
        return 'a' === strtolower($element->tagName) && 1 === preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', $property) ? '0' : '';
    }

    /**
     * Viewport widths at which an author `@media` condition can switch, in
     * pixels, ascending. Between two consecutive breakpoints every author
     * declaration resolves the same, so a caller can sample them to find
     * where the author's cascade changes.
     *
     * @return list<float>
     */
    public function widthBreakpoints(): array
    {
        $styleRules = $this->session->authorStyleAnalysis()->styleRules();
        if ( $styleRules === $this->breakpointSource ) {
            return $this->breakpoints;
        }
        $this->breakpointSource = $styleRules;

        return $this->breakpoints = self::breakpointsOf($styleRules);
    }

    /**
     * {@see widthBreakpoints()} of the given rules only.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<float>
     */
    private static function breakpointsOf(array $rules): array
    {
        $widths = array();
        foreach ( $rules as $rule ) {
            foreach ( ArrayField::array($rule, 'conditions') as $condition ) {
                $condition = (string) $condition;
                if ( ! preg_match('/^\s*(?:\/\*.*?\*\/\s*)*@media\b/is', $condition) || ! preg_match_all('/(\d*\.?\d+)\s*(px|r?em)\b/i', $condition, $matches, PREG_SET_ORDER) ) {
                    continue;
                }
                foreach ( $matches as $match ) {
                    $width = (float) $match[1] * ( 'px' === strtolower($match[2]) ? 1.0 : 16.0 );
                    $widths[ (string) $width ] = $width;
                }
            }
        }
        sort($widths);

        return array_values($widths);
    }

    /**
     * Widths on both sides of every breakpoint, with the reference widths and
     * the extremes: each range the author's cascade can differ on is sampled.
     *
     * A caller that knows which rules can decide its answer passes them: no
     * other rule's breakpoint can change it, so none of those is sampled.
     *
     * @param list<array<string, mixed>>|null $deciding Every author rule when null.
     * @return list<float>
     */
    public function sampleWidths(?array $deciding = null): array
    {
        $widths = array( StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH, 320.0, 2560.0 );
        foreach ( null === $deciding ? $this->widthBreakpoints() : self::breakpointsOf($deciding) as $breakpoint ) {
            array_push($widths, $breakpoint - 0.5, $breakpoint, $breakpoint + 0.5);
        }

        return array_values(array_filter($widths, static fn (float $width): bool => 0 < $width));
    }

    /**
     * The first of the given widths for each set of author conditions that hold.
     * {@see self::atViewport()}, asked without state classes, exclusions or a
     * viewport height, answers the same at every width this leaves out.
     *
     * @param list<float> $widths
     * @return list<float>
     */
    public function distinctWidths(array $widths): array
    {
        $ruleSet = $this->ruleSet($this->session->authorStyleAnalysis()->styleRules());
        $distinct = array();
        foreach ( $widths as $width ) {
            $distinct[ $ruleSet->conditionsHolding($width) ] ??= $width;
        }

        return array_values($distinct);
    }

    /**
     * A rule set read once: callers alternate between the resting rules and
     * those of a runtime state, so both are kept. Which conditions hold also
     * rests on the document's container style queries.
     *
     * @param list<array<string, mixed>> $styleRules
     */
    private function ruleSet(array $styleRules): AuthorViewportRules
    {
        $queries = $this->session->sourceStyleResolutionState()->containerStyleQueries();
        foreach ( $this->ruleSets as $read ) {
            if ( $read['queries'] === $queries && $read['source'] === $styleRules ) {
                return $read['rules'];
            }
        }
        $rules = new AuthorViewportRules($styleRules, $this->cascade);
        $this->ruleSets = array_slice(array( array( 'source' => $styleRules, 'queries' => $queries, 'rules' => $rules ), ...$this->ruleSets ), 0, self::MAX_RULE_SETS);

        return $rules;
    }
}
