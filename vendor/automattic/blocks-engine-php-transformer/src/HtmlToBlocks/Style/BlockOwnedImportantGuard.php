<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lets a block's own colour, font size and text, button or group padding win over an `!important` rule.
 *
 * The editor saves a block's text colour, background colour and font size as
 * an inline declaration (custom value) or a preset class, and marks colours
 * with `has-text-color` / `has-background`. An inline value loses to any
 * `!important` author rule, and a preset class loses to one with more class
 * weight, so an owner's edit never shows on a heading the source painted
 * with `h1{color:#123!important}`. Each such declaration moves to a copy of
 * its rule whose subject steps aside for that marker, as the native-button
 * restatements do (AuthorStylesheetProjector::nativeButtonEditedPropertyExclusion()).
 * The guard sits in `:where()`, so the rule keeps its specificity, and an
 * element without its own value matches exactly as before. A pseudo-element
 * subject is not the block, and the editor sets a resting value, not a hover
 * or focus one, so those subjects keep their declaration unguarded.
 *
 * The imported page must render as before, so an arm stays unguarded when an
 * emitted element that already sets the property matches it: the source rule
 * overrode that imported value (often at one breakpoint only) and still must.
 * The imported value of a button, or padding of a group, does not count when every important
 * rule reaching it gives that same value: whichever of them yields, it renders alike.
 *
 * Padding is guarded per side, on paragraphs, headings, button links and
 * groups. A group's guard names the group itself, so everything else the rule
 * selects keeps it as authored.
 */
final class BlockOwnedImportantGuard
{
    /** Property => the guard that excludes a block setting it itself. */
    private const OWNED_BY = array(
        'color' => ':not(.has-text-color)',
        'background-color' => ':not(.has-background)',
        // Custom sizes are inline only; presets are `has-<slug>-font-size`.
        'font-size' => ':not([style*="font-size"]):not([class*="-font-size"])',
        'padding-top' => ':not([style*="padding-top"])',
        'padding-right' => ':not([style*="padding-right"])',
        'padding-bottom' => ':not([style*="padding-bottom"])',
        'padding-left' => ':not([style*="padding-left"])',
    );

    /** Property => the emitted elements that already set it; a padding subject => every such emitted element. */
    private const OWNERS = array(
        'color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-text-color ")]',
        'background-color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-background ")]',
        'font-size' => '//*[contains(@style, "font-size") or contains(@class, "-font-size")]',
        'padding-top' => '//*[contains(@style, "padding-top")]',
        'padding-right' => '//*[contains(@style, "padding-right")]',
        'padding-bottom' => '//*[contains(@style, "padding-bottom")]',
        'padding-left' => '//*[contains(@style, "padding-left")]',
        self::TEXT_TAGS => '//p|//h1|//h2|//h3|//h4|//h5|//h6',
        self::BUTTON_LINK => '//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]',
        self::GROUP => '//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-group ")]',
    );

    /** The text blocks whose padding is guarded. */
    private const TEXT_TAGS = 'p,h1,h2,h3,h4,h5,h6';

    /** The element core/button saves its padding on, guarded as well. */
    private const BUTTON_LINK = '.wp-block-button__link';

    /** The container whose padding is guarded. */
    private const GROUP = '.wp-block-group';

    /** @var array<string, list<DOMElement>>|null */
    private ?array $owners = null;

    /** @var array<string, list<DOMElement>> Property => blocks with a captured inline value on any device. */
    private array $deviceStyled = array();

    /** @var array<string, list<DOMElement>> Selected profile => blocks with a captured inline font size. */
    private array $deviceSized = array();

    /** @var array<string, bool> */
    private array $selects = array();

    /**
     * @param Closure(DOMElement, string): bool $restatesSource
     * @param bool $fragment Whether `$document` is a part its pages share. They load its
     *     stylesheet too, so important padding also yields to the blocks only they hold.
     */
    private function __construct(
        private readonly DOMDocument $document,
        private readonly Closure $restatesSource,
        private readonly bool $fragment,
        private readonly bool $selectedDocumentVisibility
    ) {
    }

    /**
     * `$css` with its important block-controlled declarations guarded, checked against the emitted markup's `$document`.
     *
     * @param Closure(DOMElement, string): bool $restatesSource Whether the value an emitted
     *     button link or group carries is that of every important source rule for it.
     */
    public static function stylesheet(string $css, DOMDocument $document, Closure $restatesSource, bool $fragment = false, bool $selectedDocumentVisibility = false): string
    {
        if ( ! str_contains($css, 'important') ) {
            return $css;
        }
        $guard = new self($document, $restatesSource, $fragment, $selectedDocumentVisibility);
        return ( new CssStylesheetTransformer() )->transformStyleRules($css, static fn (string $prelude, string $body): string => $guard->rule($prelude, $body));
    }

    /**
     * The prelude with each arm's subject stepping aside for a block that sets `$property`.
     *
     * @param (callable(string): bool)|null $keepsArm Whether an arm must stay unguarded.
     * @param (callable(string): list<string>)|null $deviceExceptions Profiles on which the arm still beats a captured inline value.
     */
    public static function prelude(string $prelude, string $property, ?callable $keepsArm = null, ?callable $deviceExceptions = null): string
    {
        $guard = self::OWNED_BY[$property] ?? null;
        $arms = null === $guard ? null : CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms ) {
            return $prelude;
        }
        foreach ( $arms as &$arm ) {
            $arm = trim($arm);
            $span = self::restingSubject($arm);
            if ( null === $span || ( null !== $keepsArm && $keepsArm($arm) ) ) {
                continue;
            }
            $conditions = array( $guard );
            foreach ( null === $deviceExceptions ? array() : $deviceExceptions($arm) as $profile ) {
                $conditions[] = 'html[' . CaptureEvidence::SELECTED_DOCUMENT . '="' . $profile . '"] *';
            }
            $arm = substr($arm, 0, $span['end']) . ':where(' . implode(',', $conditions) . ')' . substr($arm, $span['end']);
        }
        unset($arm);
        return implode(',', $arms);
    }

    /**
     * The span of an arm's subject compound when it selects a block at rest;
     * null for a pseudo-element, an interaction state or an unread selector.
     *
     * @return array{start:int,end:int}|null
     */
    private static function restingSubject(string $arm): ?array
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&') ) {
            return null;
        }
        $span = $tokens['compound_spans'][count($tokens['compound_spans']) - 1];
        $subject = substr($arm, $span['start'], $span['end'] - $span['start']);
        return 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked)(?![\w-])/i', $subject) ? null : $span;
    }

    private function rule(string $prelude, string $body): string
    {
        if ( str_contains($body, '{') ) {
            return $prelude . '{' . $body . '}';
        }
        $kept = array();
        $guarded = array();
        $padding = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( str_starts_with($name, 'padding') && CssValueInspector::isImportant($value) ) {
                $padding[] = array( $name, $value );
            } elseif ( isset(self::OWNED_BY[$name]) && CssValueInspector::isImportant($value) ) {
                $guarded[$name][] = $name . ':' . $value;
            } else {
                $kept[] = $name . ':' . $value;
            }
        }
        $paddingRules = array() === $padding ? null : $this->paddingRules($prelude, $padding);
        if ( null === $paddingRules ) {
            foreach ( $padding as [ $name, $value ] ) $kept[] = $name . ':' . $value;
        }
        if ( array() === $guarded && null === $paddingRules ) {
            return $prelude . '{' . $body . '}';
        }
        $css = array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}';
        foreach ( $guarded as $property => $declarations ) {
            // A captured inline size is not a saved block size. It needs the
            // important rule only where the runtime writes that device's overlay.
            $scoped = 'font-size' === $property && $this->selectedDocumentVisibility;
            $css .= self::prelude(
                $prelude,
                $property,
                fn (string $arm): bool => $this->reachesOwner($arm, $property, includeDeviceStyles: ! $scoped),
                $scoped ? $this->matchingSizeProfiles(...) : null
            ) . '{' . implode(';', $declarations) . '}';
        }
        return $css . $paddingRules;
    }

    /**
     * Important padding, guarded side by side on the text blocks, button links
     * and groups the rule can select and as authored on everything else; null when it stays whole.
     *
     * @param list<array{0:string,1:string}> $declarations
     */
    private function paddingRules(string $prelude, array $declarations): ?string
    {
        $sides = array();
        foreach ( $declarations as [ $name, $value ] ) {
            if ( 'padding' === $name && CssValueInspector::hasPositionalSides($value) ) {
                $values = CssValueInspector::expandBoxShorthand((string) preg_replace('/!\s*important\s*$/i', '', $value));
                foreach ( array( 'top', 'right', 'bottom', 'left' ) as $index => $side ) $sides['padding-' . $side][] = $values[$index] . '!important';
            } elseif ( isset(self::OWNED_BY[$name]) ) {
                $sides[$name][] = $value;
            } else {
                return null;
            }
        }
        $owned = array();
        $other = array();
        $groups = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
            $arm = trim($arm);
            $span = self::restingSubject($arm);
            $subject = null === $span ? '' : substr($arm, $span['start'], $span['end'] - $span['start']);
            // A restatement that yields to any inline padding needs no guard.
            if ( null === $span || str_contains($subject, ':not([style*="padding"])') ) {
                $other[] = $arm;
                continue;
            }
            $tag = 1 === preg_match('/^[a-z][a-z0-9-]*/i', $subject, $match) ? strtolower($match[0]) : null;
            if ( in_array($tag, explode(',', self::TEXT_TAGS), true) ) {
                $owned[] = $arm;
                continue;
            }
            // A rule none of these blocks meets stays whole: splitting it
            // guards nothing and grows the stylesheet every later pass reads.
            $reached = array_filter(
                null === $tag ? array( self::TEXT_TAGS, self::BUTTON_LINK ) : array( self::BUTTON_LINK ),
                fn (string $blocks): bool => $this->reachesOwner($arm, $blocks)
            );
            $rest = $arm;
            if ( array() === $reached ) {
                // Only groups are left to guard, below.
            } elseif ( str_contains($subject, self::BUTTON_LINK) ) {
                $owned[] = $arm;
                continue;
            } else {
                $scope = static fn (string $condition): string => substr($arm, 0, $span['end']) . $condition . substr($arm, $span['end']);
                foreach ( $reached as $blocks ) $owned[] = $scope(':where(' . $blocks . ')');
                $rest = $scope(':where(:not(' . implode(',', $reached) . '))');
            }
            // A guard on a subject that names nothing (`.card>:first-child`) could
            // read any group, which would stop them all taking that side as a setting.
            $named = 1 === preg_match('/^[a-z.#]/i', $subject);
            $free = array_filter(array_keys($sides), fn (string $side): bool => $named && ! $this->reachesOwner($arm, $side, ! $this->fragment));
            $yields = $this->fragment
                ? array_diff(null === $tag ? array( self::TEXT_TAGS, self::BUTTON_LINK, self::GROUP ) : array( self::BUTTON_LINK, self::GROUP ), $reached)
                : ( $this->reachesOwner($arm, self::GROUP) ? array( self::GROUP ) : array() );
            if ( array() !== $free && array() !== $yields ) {
                $groups[] = array( $rest, $free, implode(',', $yields) );
            } else {
                $other[] = $rest;
            }
        }
        if ( array() === $owned && array() === $groups ) {
            return null;
        }
        $css = array() === $other ? '' : implode(',', $other) . '{' . implode(';', array_map(static fn (array $declaration): string => implode(':', $declaration), $declarations)) . '}';
        foreach ( $sides as $side => $values ) {
            $arms = array() === $owned ? array() : array( self::prelude(implode(',', $owned), $side, fn (string $arm): bool => $this->reachesOwner($arm, $side)) );
            foreach ( $groups as [ $arm, $free, $blocks ] ) {
                $end = (int) ( self::restingSubject($arm)['end'] ?? strlen($arm) );
                $arms[] = in_array($side, $free, true) ? substr($arm, 0, $end) . ( self::GROUP === $blocks ? ':where(:not(' . $blocks . '[style*="' . $side . '"]))' : ':where(:not([style*="' . $side . '"]:is(' . $blocks . ')))' ) . substr($arm, $end) : $arm;
            }
            $css .= implode(',', $arms) . '{' . implode(';', array_map(static fn (string $value): string => $side . ':' . $value, $values)) . '}';
        }
        return $css;
    }

    /** Whether the arm can reach an emitted element, or `$groupsOnly` a group, that already sets `$property`; unknown counts as yes. */
    private function reachesOwner(string $arm, string $property, bool $groupsOnly = false, bool $includeDeviceStyles = true): bool
    {
        $owners = $this->owners($property);
        $deviceOwners = $includeDeviceStyles ? ( $this->deviceStyled[$property] ?? array() ) : array();
        $owners = array_merge($owners, $deviceOwners);
        if ( $groupsOnly ) {
            $owners = array_values(array_filter($owners, static fn (DOMElement $owner): bool => SourceDom::hasClass($owner, ltrim(self::GROUP, '.'))));
        }
        if ( array() === $owners ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse($arm);
        return ! ( $parsed['supported'] ?? false ) || array() !== CssSelectorMatcher::filterMatching($owners, $parsed)
            || $this->reachesDeviceStyledOwner($arm, $deviceOwners);
    }

    /**
     * Whether the arm can reach a device-styled block on that device. The capture's script also sets the
     * device's class on the page root (`.phone #title h1`), so a leading compound that selects nothing in the
     * markup may hold there, and the rest of the arm decides.
     *
     * @param list<DOMElement> $owners
     */
    private function reachesDeviceStyledOwner(string $arm, array $owners): bool
    {
        $spans = array() === $owners ? array() : CssSelectorTokenizer::tokenize($arm)['compound_spans'];
        if ( count($spans) < 2 ) {
            return false;
        }
        $root = substr($arm, $spans[0]['start'], $spans[0]['end'] - $spans[0]['start']);
        $this->selects[$root] ??= array() !== CssSelectorMatcher::filterMatching($this->document->getElementsByTagName('*'), CssSelectorMatcher::parse($root));
        if ( $this->selects[$root] ) {
            return false;
        }
        $rest = CssSelectorMatcher::parse(substr($arm, $spans[1]['start']));
        return ( $rest['supported'] ?? false ) && array() !== CssSelectorMatcher::filterMatching($owners, $rest);
    }

    /** @return list<string> */
    private function matchingSizeProfiles(string $arm): array
    {
        if ( array() === $this->deviceSized ) return array();
        $profiles = array();
        $parsed = CssSelectorMatcher::parse($arm);
        foreach ( $this->deviceSized as $profile => $owners ) {
            if ( ! ( $parsed['supported'] ?? false ) || array() !== CssSelectorMatcher::filterMatching($owners, $parsed) || $this->reachesDeviceStyledOwner($arm, $owners) ) {
                $profiles[] = $profile;
            }
        }
        return $profiles;
    }

    /** @return list<DOMElement> */
    private function owners(string $property): array
    {
        if ( null === $this->owners ) {
            $xpath = new DOMXPath($this->document);
            $this->owners = array();
            $this->indexDeviceStyles($xpath);
            foreach ( self::OWNERS as $name => $query ) {
                $nodes = $xpath->query($query);
                $this->owners[$name] = array();
                foreach ( false === $nodes ? array() : $nodes as $node ) {
                    if ( $node instanceof DOMElement && ! ( isset(self::OWNED_BY[$name]) && ( $this->restatesSource )($node, $name) ) ) $this->owners[$name][] = $node;
                }
            }
        }
        return $this->owners[$property] ?? array();
    }

    /**
     * The blocks whose captured inline style for another device sets each guarded property. The
     * capture's script writes it to `style` on that device, where the guard would take it for an owner's edit.
     */
    private function indexDeviceStyles(DOMXPath $xpath): void
    {
        foreach ( $xpath->query('//comment()[contains(., "' . CaptureEvidence::DEVICE_INLINE . '")]') ?: array() as $comment ) {
            if ( 1 !== preg_match('/^\s*wp:\S+\s+(\{.*\})\s*\/?$/s', (string) $comment->nodeValue, $match) ) continue;
            $attributes = json_decode($match[1], true);
            $inline = is_array($attributes) ? ( $attributes['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE] ?? null ) : null;
            $element = $comment->nextSibling;
            while ( null !== $element && ! $element instanceof DOMElement ) $element = $element->nextSibling;
            if ( ! is_string($inline) || null === $element ) continue;
            foreach ( self::OWNED_BY as $property => $guard ) {
                if ( str_contains($guard, '[style*=') && str_contains($inline, $property) ) $this->deviceStyled[$property][] = $element;
            }
            if ( ! $this->selectedDocumentVisibility ) continue;
            $profiles = json_decode($inline, true);
            foreach ( is_array($profiles) ? $profiles : array() as $profile => $style ) {
                if ( ! is_string($profile) || ! preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $profile) || ! is_string($style) ) continue;
                // The CSS guard reads the literal inline longhand, not a font shorthand.
                if ( isset(SourceDeclarations::verbatim($style)['font-size']) ) $this->deviceSized[$profile][] = $element;
            }
        }
    }
}
