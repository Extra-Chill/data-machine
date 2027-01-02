<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\EditorCanvasBodyBackground;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/** Tracks emitted Global Styles defaults and the author fonts that can compete with them. @internal */
final class PresetThemeStyles
{
    /** Properties that paint the page canvas from `html` or `body`. */
    private const CANVAS_PAINT = array('background', 'background-color', 'background-image');

    /** Longhands a `background` shorthand that only states a colour resets, with their initial values. */
    private const BACKGROUND_RESETS = array(
        'background-image' => 'none',
        'background-position' => '0% 0%',
        'background-size' => 'auto',
        'background-repeat' => 'repeat',
        'background-attachment' => 'scroll',
        'background-origin' => 'padding-box',
        'background-clip' => 'border-box',
    );

    /** Elements whose user-agent style sets their own font-family instead of inheriting it. */
    private const FONT_RESET_TAGS = array('button', 'input', 'select', 'textarea', 'code', 'kbd', 'samp', 'pre');

    /** A class rule-match compilation puts on the elements a selector matched (ten hash digits, extended on collision). */
    private const COMPILED_CLASS = '/^be-m-[0-9a-f]{10}(?:[0-9a-f]{6}){0,9}$/D';

    /** A class restating a dropped device copy on an element kept for both copies. */
    private const DEVICE_COPY_CARRIER = '/^' . EngineMarker::DEVICE_COPY_CLASS_PREFIX . '[0-9a-f]{16}$/D';

    /**
     * A route-variant gate (RouteStylesheetDeliveries): `:where()` listing
     * the root, with or without its descendants, by route or route-set class.
     * It narrows a rule to some routes, never to some elements.
     */
    private const ROUTE_GATE = ':where\((?::root(?:\.be-rs?-[0-9a-f]+|:(?:not|is)\(\.be-rs?-[0-9a-f]+\))?(?:\s+\*)?(?:\s*,\s*(?=:root))?)+\)';

    /** A selector with a condition the static documents cannot prove (`:hover`). */
    private const STATE_SELECTOR = '/(?<!:):(?!:|(?:where|is|not|root|first-child|last-child|nth-child)(?![\w-]))/i';

    /** CSS-wide keywords a link element colour may state instead of a colour. */
    private const CSS_WIDE_KEYWORDS = array('inherit', 'initial', 'revert', 'revert-layer', 'unset');

    /**
     * Longhands a `font` shorthand resets without stating them, with their
     * initial values (`font-variant: normal` covers its own longhands).
     */
    private const SHORTHAND_RESETS = array(
        'font-stretch' => 'normal',
        'font-size-adjust' => 'none',
        'font-kerning' => 'auto',
        'font-optical-sizing' => 'auto',
        'font-feature-settings' => 'normal',
        'font-variation-settings' => 'normal',
    );

    /** FONT_RESET_TAGS that block markup always serializes (form controls render server-side). */
    private const OWN_FONT_PHRASING_TAGS = array('code', 'kbd', 'samp', 'pre');

    /** @var array<string,true> Classes that only a page wrapper setting the root font carries, on every document that uses them. */
    private array $rootFontWrapperClasses = array();

    /** @var array<string,array<string,true>> Per root font wrapper class, the classes setting the other fonts it also returns from. */
    private array $rootFontWrapperContexts = array();

    /** @var array<string,bool> Primary family other than the root font => whether, on some document, it meets an element stating the root font. */
    private array $otherFontFamilies = array();

    /** Projected font defaults, keyed by the HTML target that inherits them. @var array<string,string> */
    private array $fontDefaults = array();
    /** Preset slugs of the projected font defaults, keyed like $fontDefaults. @var array<string,string> */
    private array $fontDefaultSlugs = array();

    /** @var array<string,true> Classes the documents put on `<body>`. */
    private array $bodyClasses = array();

    /** @var array<string,string> Concrete body colours owned by the emitted theme. */
    private array $bodyColorDefaults = array();

    /** @var array<string,?string> Body text colour each document renders, as hex. */
    private array $documentBodyColors = array();

    /** @var array<string,array{owner:?string,background:?string}> Element painting each document's canvas (null when its rules cannot all yield) and the colour, as hex. */
    private array $documentCanvases = array();

    /** Whether a rule may paint `html` or `body` in a way yieldCanvas() cannot drop. */
    private bool $scopedCanvasPaint = false;

    /** Rules that set more than a colour of the `body` background, with the documents that load them (empty when unknown). @var list<array{selector:string,layered:bool,image:bool,placement:bool,sources:list<string>}> */
    private array $bodyBackgrounds = array();

    /** The emitted link element text colour: a concrete colour or a CSS-wide keyword such as `inherit`. */
    private ?string $linkColorDefault = null;

    /** Whether the emitted theme states no link colour of its own, so one the owner chooses is the only one. */
    private bool $linkColorUnstated = false;

    private readonly InheritedLinkColors $inheritedLinkColors;

    /** @var array<string,string> Emitted heading element text colours, as hex keyed by level (`h2`). */
    private array $headingColorDefaults = array();
    /** Colours author rules give a heading level at a bare `h2` rule's weight, as hex; null for any other value. @var array<string,list<?string>> */
    private array $headingColorRules = array();

    /** Author colours by selector; null where a nested rule may state another. @var list<array{selector:string,value:?string,layered:bool}> */
    private array $colorRules = array();
    /** Class lists of the links the documents render. @var list<array<string,true>> */
    private array $linkClassLists = array();
    /** Classes that are on another element than a link, or on a link with its own colour or role. @var array<string,true> */
    private array $otherThanLinkClasses = array();

    /** Author font rules that may compete with a heading default. @var list<array{selector:string,value:?string,inherits:bool,unconditional:bool,stated:bool}> */
    private array $fontRules = array();
    /** Fonts the author's bare heading rules state, null for one that is not a plain family. @var array<string,list<?string>> */
    private array $elementFonts = array();
    /** @var array<string,true> SHORTHAND_RESETS properties some author rule or inline style sets. */
    private array $declaredShorthandResets = array();
    /** @var array<string,true>|null OWN_FONT_PHRASING_TAGS the documents render; null when unknown. */
    private ?array $renderedOwnFontTags = null;
    /**
     * Classes the documents render, on any element and on headings, and
     * each heading's class list; null when the markup is unknown. A font
     * rule requiring a class the site renders but never on a heading cannot
     * reach a heading, and one requiring a class never on a heading beside
     * another class cannot reach a heading carrying that other class.
     *
     * @var array{all:array<string,true>,headings:array<string,true>,heading_lists:list<array<string,true>>}|null
     */
    private ?array $renderedClasses = null;
    /**
     * Rendered classes with the FONT_RESET_TAGS carrying them. A class named
     * in the attributes of a block the server renders may be on any of them.
     *
     * @var array<string,array<string,true>>
     */
    private array $fontResetClasses = array();
    /** Rendered classes keyed by their subject class. @var array<string,string>|null */
    private ?array $renderedSubjectClasses = null;
    /** The theme's button element font family, resolved from its preset. */
    private ?string $buttonFontDefault = null;
    /** Memo of hasInheritedFontCompetitor() for the current theme defaults. */
    private ?bool $inheritedFontCompetitor = null;

    /**
     * @param array<string,array<string,mixed>> $usageBySource
     * @param list<string>|null $markups
     * @param array<string,list<string>> $raisedRoot Per root usage key, the documents whose own body or bare link declarations outrank its Global Styles default (DesignSystem::dominantRoot()).
     * @param list<string> $bodyClasses Classes the documents put on `<body>`.
     */
    public function __construct(private readonly PresetValues $values, private readonly PresetCascade $cascade, array $usageBySource, ?array $markups, private readonly array $raisedRoot = array(), array $bodyClasses = array())
    {
        $this->bodyClasses = array_fill_keys($bodyClasses, true);
        $this->inheritedLinkColors = new InheritedLinkColors($markups);
        foreach ($usageBySource as $source => $usage) {
            $root = ArrayField::array($usage, 'root');
            $this->documentBodyColors[(string) $source] = CssColor::hex((string) ($root['color'] ?? ''));
            $this->documentCanvases[(string) $source] = array('owner' => $root['canvas_owner'] ?? null, 'background' => CssColor::hex((string) ($root['background'] ?? '')));
        }
        if (null !== $markups) {
            $this->renderedOwnFontTags = array();
            foreach ($markups as $markup) {
                $this->indexShorthandResets($markup);
                if (preg_match_all('/<(' . implode('|', self::OWN_FONT_PHRASING_TAGS) . ')\b/i', $markup, $tags)) {
                    foreach ($tags[1] as $tag) $this->renderedOwnFontTags[strtolower($tag)] = true;
                }
            }
            $this->renderedClasses = array('all' => array(), 'headings' => array(), 'heading_lists' => array());
            foreach ($markups as $markup) {
                preg_match_all('/<!-- wp:\S+ (\{(?:(?!-->).)*\}) \/-->/s', $markup, $dynamic);
                // `"className":"field"`, or `class="field"` in an HTML attribute.
                preg_match_all('/class(?:Name|es)?"?\s*[:=]\s*"([^"]*)"/i', stripcslashes(implode("\n", $dynamic[1])), $values);
                foreach (preg_split('/\s+/', implode(' ', $values[1]), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
                    $this->fontResetClasses[$class] = array_fill_keys(self::FONT_RESET_TAGS, true);
                    $this->otherThanLinkClasses[$class] = true;
                }
                if (!preg_match_all('/<([a-z][a-z0-9-]*)\b[^>]*?\sclass\s*=\s*("[^"]*"|\'[^\']*\')/i', $markup, $elements, PREG_SET_ORDER)) continue;
                foreach ($elements as [$element, $tag, $classes]) {
                    $tag = strtolower($tag);
                    $heading = 1 === preg_match('/^h[1-6]$/', $tag);
                    $resets = in_array($tag, self::FONT_RESET_TAGS, true);
                    $list = array();
                    foreach (preg_split('/\s+/', trim(html_entity_decode(substr($classes, 1, -1), ENT_QUOTES))) ?: array() as $class) {
                        if ('' === $class) continue;
                        $this->renderedClasses['all'][$class] = true;
                        if ($heading) $this->renderedClasses['headings'][$class] = $list[$class] = true;
                        if ($resets) $this->fontResetClasses[$class][$tag] = true;
                    }
                    if ($heading && array() !== $list) $this->renderedClasses['heading_lists'][] = $list;
                    $names = array_fill_keys(preg_split('/\s+/', trim(html_entity_decode(substr($classes, 1, -1), ENT_QUOTES)), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
                    if ('a' === $tag && !isset($names['wp-element-button']) && !str_contains($element, 'style=')) $this->linkClassLists[] = $names;
                    else $this->otherThanLinkClasses += $names;
                }
            }
        }
        $this->indexRootFontWrapperClasses($usageBySource);
        foreach ($usageBySource as $usage) {
            foreach (ArrayField::array($usage, 'other_font_families') as $family => $meets) $this->otherFontFamilies[$family] = ($this->otherFontFamilies[$family] ?? false) || true === $meets;
        }
    }

    /** Records which SHORTHAND_RESETS properties a rule body or markup sets. */
    private function indexShorthandResets(string $text): void
    {
        foreach (self::SHORTHAND_RESETS as $property => $_) {
            if (false !== stripos($text, $property)) $this->declaredShorthandResets[$property] = true;
        }
    }

    /** @param list<string> $ancestors */
    public function indexFonts(string $prelude, string $body, array $ancestors): void
    {
        $this->indexShorthandResets($body);
        $font = PresetValues::declared(PresetValues::declarationPairs($body), 'font-family');
        $shorthand = PresetValues::declared(PresetValues::declarationPairs($body), 'font');
        if (null !== $font || null !== $shorthand || str_contains($body, '{')) {
            // `font: inherit` (a reset's form controls) passes the
            // parent's font on rather than introducing one.
            $inheritsKeyword = static fn(?string $value): bool => null === $value || in_array(strtolower(trim($value)), array('inherit', 'unset'), true);
            $inherits = !str_contains($body, '{') && $inheritsKeyword($font) && $inheritsKeyword($shorthand);
            $unconditional = array() === array_filter($ancestors, static fn(string $ancestor): bool => 1 !== preg_match('/^@layer(?:\s|$)/', $ancestor));
            // A lone shorthand states its family as the longhand would.
            $value = str_contains($body, '{') ? null : (null === $shorthand ? $font : (null === $font ? self::shorthandFamily($body) : null));
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                // Unconditional element defaults yield in bindStylesheet().
                if (array() === $ancestors && preg_match('/^(?:body|h[1-6])$/i', trim($selector))) {
                    if (!$inherits) $this->elementFonts[strtolower(trim($selector))][] = $value;
                    continue;
                }
                $this->fontRules[] = array('selector' => $selector, 'value' => $value, 'inherits' => $inherits, 'unconditional' => $unconditional, 'stated' => !str_contains($body, '{'));
            }
        }
    }

    /**
     * Records every author colour, and those stated for a heading level at
     * the weight of a bare `h2` rule, in any condition: one that differs from
     * the element default would show where a matching rule yields.
     *
     * @param list<string> $ancestors
     */
    public function indexColors(string $prelude, string $body, array $ancestors): void
    {
        $color = PresetValues::declared(PresetValues::declarationPairs($body), 'color');
        if (null === $color && !str_contains($body, '{')) return;
        $stated = str_contains($body, '{') ? null : $color;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $this->colorRules[] = array('selector' => trim($selector), 'value' => $stated, 'layered' => array() !== preg_grep('/^@layer(?![\w-])/i', $ancestors));
            if (1 !== preg_match('/^(h[1-6])(?![\w-])/i', PresetCascade::subjectCompound(trim($selector)), $level)) continue;
            $parsed = CssSelectorMatcher::parse(trim($selector));
            $weight = ($parsed['supported'] ?? false) ? CssSelectorMatcher::specificityCounts($parsed) : null;
            if (null !== $weight && 0 < $weight['ids'] + $weight['classes'] + $weight['types'] - 1) continue;
            $this->headingColorRules[strtolower($level[1])][] = null === $color || str_contains($body, '{') ? null : CssColor::hex($this->values->resolve($color));
        }
    }

    /** Leaves `html` and `body` backgrounds to the source stylesheets. */
    public function keepCanvasPaint(): void
    {
        $this->scopedCanvasPaint = true;
    }

    /**
     * Records whether a screen rule paints `html` or `body` under a condition,
     * a layer, a state or a scope, or with `!important`.
     *
     * @param list<string> $ancestors
     */
    public function indexCanvasPaint(string $prelude, string $body, array $ancestors): void
    {
        if ($this->scopedCanvasPaint || !str_contains(strtolower($body), 'background') || PresetCascade::offScreen($ancestors)) return;
        $nested = str_contains($body, '{');
        $paints = array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => in_array($pair[0], self::CANVAS_PAINT, true));
        if (!$nested && array() === $paints) return;
        $plain = !$nested && array() === $ancestors && array() === array_filter($paints, static fn(array $pair): bool => 1 === preg_match('/!\s*important\s*$/i', $pair[1]));
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            if ($plain && EditorCanvasBodyBackground::isCanvasArm($selector)) continue;
            $subject = PresetCascade::subjectCompound(trim($selector));
            if (1 === preg_match('/^(?:html|:root|body)(?![\w-])/i', $subject) && !CssStylesheetTransformer::namesPseudoElement($subject)) $this->keepCanvasPaint();
        }
    }

    /**
     * Records the rules that set more than a colour of the `body` background:
     * a `background` shorthand that wins over them resets that, even where its
     * own colour only restates Global Styles.
     *
     * @param array<int,array<string,mixed>> $assets Every stylesheet of the site, with its instances.
     */
    public function indexBodyBackgrounds(array $assets): void
    {
        $this->bodyBackgrounds = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || false === stripos($asset['content'], 'background')) continue;
            $sources = array_column($asset['stylesheet_instances'] ?? array(), 'source_path');
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], function (string $prelude, string $body, array $ancestors) use ($sources): void {
                foreach ($this->bodyBackgroundArms($prelude, $body, $ancestors) as $background) $this->bodyBackgrounds[] = $background + array('sources' => $sources);
            });
        }
    }

    /**
     * The arms of a rule that set more than a colour of the `body` background:
     * whether it paints an image, and whether it states where one goes.
     *
     * @param list<string> $ancestors
     * @return list<array{selector:string,layered:bool,image:bool,placement:bool}>
     */
    private function bodyBackgroundArms(string $prelude, string $body, array $ancestors): array
    {
        if (false === stripos($body, 'background') || PresetCascade::offScreen($ancestors)) return array();
        $image = $placement = false;
        foreach (PresetValues::declarationPairs($body) as [$property, $value]) {
            // An image, or a variable that may still resolve to one.
            $paints = in_array($property, array('background', 'background-image'), true) && 1 === preg_match('/(?:url|gradient|image|image-set|cross-fade|element|paint|var)\(/i', $this->values->resolve($value));
            $image = $image || $paints;
            $placement = $placement || ('background-image' !== $property && ($paints || isset(self::BACKGROUND_RESETS[$property])));
        }
        if (!$image && !$placement) return array();
        $arms = array();
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $subject = PresetCascade::subjectCompound(trim($selector));
            if (CssStylesheetTransformer::namesPseudoElement($subject)) continue;
            foreach (self::subjectArms($subject) as $arm) {
                if (preg_match(PresetCascade::TYPE_SELECTOR, $arm, $type) ? 'body' !== strtolower($type[1]) : self::selectsDocumentRoot($arm)) continue;
                if (array() !== array_diff_key(array_flip(self::requiredSubjectClasses($arm)), $this->bodyClasses + array('editor-styles-wrapper' => true))) continue;
                $arms[] = array('selector' => trim($selector), 'layered' => array() !== preg_grep('/^@layer(?![\w-])/i', $ancestors), 'image' => $image, 'placement' => $placement);
                break;
            }
        }
        return $arms;
    }

    /**
     * What is left of a `background` shorthand once Global Styles own its
     * colour: the longhands it resets where a document also loads a rule it
     * can beat. They keep its place in the cascade, so a rule that wins over
     * it still does. Placing no image paints nothing, so
     * `background-image:none` is enough unless another rule states an image
     * without placing it.
     *
     * @param list<string> $sources Source paths of the documents that load the stylesheet.
     * @return list<array{0:string,1:string}>
     */
    private function backgroundResets(string $selector, string $value, array $sources): array
    {
        $important = PresetValues::isImportant($value);
        $weight = self::weight($selector);
        $image = $placement = $unplaced = false;
        foreach ($this->bodyBackgrounds as $background) {
            if (array() !== $sources && array() !== $background['sources'] && array() === array_intersect($sources, $background['sources'])) continue;
            $unplaced = $unplaced || !$background['placement'];
            // A heavier rule wins over the shorthand, unless it is layered or the shorthand important.
            if (!$important && !$background['layered'] && null !== $weight && self::weight($background['selector']) > $weight) continue;
            $image = $image || $background['image'];
            $placement = $placement || $background['placement'];
        }
        $resets = $placement && $unplaced ? self::BACKGROUND_RESETS : ($image ? array('background-image' => 'none') : array());
        return array_map(static fn(string $property, string $initial): array => array($property, $initial . ($important ? ' !important' : '')), array_keys($resets), $resets);
    }

    /**
     * Only the theme that will be written may own body paint and inherited
     * font defaults. Before projection, binding conservatively keeps them.
     *
     * @param array<string,mixed> $theme
     */
    public function readThemeDefaults(array $theme, bool $statesLinkColor = false): void
    {
        $this->inheritedFontCompetitor = null;
        $button = $theme['styles']['elements']['button']['typography']['fontFamily'] ?? null;
        $families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
        $this->buttonFontDefault = is_string($button) ? ($families[str_replace('var:preset|font-family|', '', $button)] ?? $button) : null;
        $this->fontDefaults = $this->fontDefaultSlugs = array();
        $styles = $theme['styles'] ?? array();
        $this->bodyColorDefaults = array();
        $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
        foreach (array('color' => 'text', 'background-color' => 'background') as $property => $key) {
            $value = $styles['color'][$key] ?? null;
            if (!is_string($value)) continue;
            $value = $palette[str_replace('var:preset|color|', '', $value)] ?? $value;
            if (null !== CssColor::hex($value)) $this->bodyColorDefaults[$property] = $value;
        }
        $this->linkColorDefault = null;
        $link = $styles['elements']['link']['color']['text'] ?? null;
        if (is_string($link)) {
            $link = strtolower(trim($palette[str_replace('var:preset|color|', '', $link)] ?? $link));
            if (in_array($link, self::CSS_WIDE_KEYWORDS, true) || null !== CssColor::hex($link)) $this->linkColorDefault = $link;
        }
        $this->linkColorUnstated = !$statesLinkColor && (null === $link || InheritedLinkColors::inherits($this->linkColorDefault));
        $this->headingColorDefaults = array();
        foreach (array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $level) {
            $color = $styles['elements'][$level]['color']['text'] ?? $styles['elements']['heading']['color']['text'] ?? null;
            $hex = is_string($color) ? CssColor::hex($palette[str_replace('var:preset|color|', '', $color)] ?? $color) : null;
            if (null !== $hex && array() === array_diff(array_map(static fn(?string $value): string => $value ?? '', $this->headingColorRules[$level] ?? array()), array($hex))) $this->headingColorDefaults[$level] = $hex;
        }
        foreach (array('body', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag) {
            $value = 'body' === $tag ? ($styles['typography']['fontFamily'] ?? null)
                : ($styles['elements'][$tag]['typography']['fontFamily'] ?? $styles['elements']['heading']['typography']['fontFamily'] ?? null);
            // Inheritance exposes an editable element default but does not
            // own a concrete font: scoped author declarations must survive.
            if (!is_string($value) || in_array(strtolower(trim($value)), array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)) continue;
            $this->fontDefaults[$tag] = $families[str_replace('var:preset|font-family|', '', $value)] ?? $value;
            if (1 === preg_match('/^var:preset\|font-family\|([A-Za-z0-9_-]+)$/', $value, $slug)) $this->fontDefaultSlugs[$tag] = $slug[1];
        }
    }

    /**
     * Whether Global Styles can paint a canvas the source paints on `html`:
     * every document renders the emitted background, and all of its root and
     * body backgrounds can yield.
     */
    private function ownsHtmlCanvas(): bool
    {
        $default = CssColor::hex($this->bodyColorDefaults['background-color'] ?? '');
        $owners = array_column($this->documentCanvases, 'owner');
        return null !== $default && !$this->scopedCanvasPaint && in_array('html', $owners, true)
            && !in_array(null, $owners, true) && array($default) === array_values(array_unique(array_column($this->documentCanvases, 'background')));
    }

    /**
     * Drops every background of `html` and `body`, together. Global Styles
     * paints body, and only while `html` has no background does that reach
     * the canvas, below negative z-index layers (`body::before`). One left on
     * `html` would keep it on body's own box, which covers them.
     */
    private static function yieldCanvas(string $css, CssStylesheetTransformer $transformer): string
    {
        return $transformer->transform($css, static function (string $prelude, string $body, array $ancestors): string|array {
            if (array() !== $ancestors || str_contains($body, '{')) return $prelude;
            $declarations = PresetValues::declarationPairs($body);
            $retained = array_values(array_filter($declarations, static fn(array $pair): bool => !in_array($pair[0], self::CANVAS_PAINT, true)));
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude);
            if (count($retained) === count($declarations) || array() === array_filter($selectors, EditorCanvasBodyBackground::isCanvasArm(...))) return $prelude;
            return array_map(static fn(string $selector): array => array('prelude' => trim($selector), 'body' => EditorCanvasBodyBackground::isCanvasArm($selector) ? PresetValues::declarationText($retained) : $body), $selectors);
        });
    }

    /** @param list<string> $sources Source paths of the documents that load the stylesheet. */
    public function yieldDefaults(string $css, CssStylesheetTransformer $transformer, array $sources = array()): string
    {
        if ($this->ownsHtmlCanvas()) $css = self::yieldCanvas($css, $transformer);
        $raised = $this->raisedProperties($sources);
        if (array() !== $raised) $css = self::raiseDeclarations($css, $transformer, $raised);
        $defaultColor = $this->rendersBodyColorDefault($sources);
        // Yield unconditional body paint to matching emitted defaults.
        // Split selector arms so a shared utility still owns its font on
        // non-heading targets, including class arms that AuthorStylesheetProjector
        // scoped away from engine roles. Keep that exclusion; :where preserves
        // the original specificity.
        return $transformer->transform($css, function (string $prelude, string $body, array $ancestors) use ($raised, $defaultColor, $sources): string|array {
            if (str_contains($body, '{')) return $prelude;
            $value = PresetValues::declared(PresetValues::declarationPairs($body), 'font-family');
            $conditional = false;
            foreach ($ancestors as $ancestor) {
                if (preg_match('/^@layer(?:\s|$)/', $ancestor)) continue;
                if (!preg_match('/^@(?:media|supports|container)(?![\w-])/i', $ancestor)) return $prelude;
                $conditional = true;
            }
            if ($conditional) {
                // A lone shorthand yields its family like the longhand here too.
                $family = null === $value ? self::shorthandFamily($body) : null;
                if (null !== $family && $this->rendersDefaultFont('body', $family)) return $this->yieldConditionalRootFont($prelude, $this->expandDefaultFontShorthand('body', $body), $family);
                return $this->yieldConditionalRootFont($prelude, $body, $value);
            }
            // A lone `font` shorthand restating the root font or a heading
            // element font yields its family like the longhand, from its
            // expanded longhands.
            $longhands = $body;
            if (null === $value && null !== ($family = self::shorthandFamily($body))) {
                foreach (array_keys($this->fontDefaults) as $target) {
                    if (!$this->rendersDefaultFont($target, $family)) continue;
                    $longhands = $this->expandDefaultFontShorthand($target, $body);
                    $value = $family;
                    break;
                }
            }
            if (null === $value && (array() === $this->bodyColorDefaults && null === PresetValues::declared(PresetValues::declarationPairs($body), 'font') || !preg_match('/(?:^|,)\s*(?:body|(?::root\s+)?body\.editor-styles-wrapper)\s*(?:,|$)/', $prelude)) && !$this->hasLinkArm($prelude) && !$this->hasInheritedLinkArm($prelude, $body) && (isset($raised['a']['color']) || !$this->hasLinkClassArm($prelude, $body)) && !$this->hasHeadingColorArm($prelude) && !$this->restatesBodyPaint($body)) return $prelude;
            $rawValue = $value ?? '';
            $rules = array();
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                $selector = trim($selector);
                $tag = strtolower($selector);
                // Captured-body box materialization uses :root body. It is
                // still the document body, not a component font override.
                if (1 === preg_match('/^(?::root\s+)?body(?:\.editor-styles-wrapper)?$/', $tag)) $tag = 'body';
                $kept = $body;
                // A matching body paint belongs to Global Styles just like its
                // font. Preset binding alone would keep the author declaration
                // winning when the user edits styles.color rather than a preset.
                // Never lift route/state/conditional selectors or a shorthand reset.
                // A `background` shorthand is that paint only when it is the
                // rule's sole background declaration and paints one colour and
                // no image. It keeps clearing another rule's image
                // (backgroundResets()), as does one that says more than the
                // colour (`none`, a position).
                if ('body' === $tag) {
                    $declarations = PresetValues::declarationPairs($kept);
                    $hasReset = null !== PresetValues::declared($declarations, 'all');
                    $backgrounds = count(array_filter($declarations, static fn(array $pair): bool => str_starts_with($pair[0], 'background')));
                    $resets = array();
                    $retained = array_values(array_filter($declarations, function (array $pair) use ($declarations, $hasReset, $backgrounds, $defaultColor, $selector, $sources, &$resets): bool {
                        [$property, $literal] = $pair;
                        // A colour the default's own source rule overrides
                        // would resurface once that rule yields.
                        if ('color' === $property && $defaultColor && !$hasReset && 1 !== preg_match('/!\s*important\s*$/i', $literal)) return false;
                        $expected = 'background' === $property && 1 === $backgrounds ? ($this->bodyColorDefaults['background-color'] ?? null) : ($this->bodyColorDefaults[$property] ?? null);
                        if ($hasReset || null === $expected || ('background-color' === $property && null !== PresetValues::declared($declarations, 'background'))) return true;
                        if ('background' === $property && array(array('background-image', 'none')) === ($this->backgroundWithoutColor($literal, $expected)['longhands'] ?? null)) {
                            $resets = $this->backgroundResets($selector, $literal, $sources) ?: array(array('background-image', 'none'));
                            return false;
                        }
                        if (CssColor::hex($this->values->resolve($literal)) !== CssColor::hex($expected)) return true;
                        if ('background' === $property) $resets = $this->backgroundResets($selector, $literal, $sources);
                        return false;
                    }));
                    if (count($retained) !== count($declarations)) $kept = PresetValues::declarationText(array(...$retained, ...$resets));
                }
                // A bare link rule's colour is the link element default
                // (ThemeJsonProjection states it as `elements.link`). Global
                // Styles prints that element as `a:where(:not(.wp-element-button))`,
                // at the author rule's specificity and before the theme
                // stylesheet, so a retained matching author colour would win
                // over every Global Styles link-colour edit.
                // A class only links carry that repeats that colour yields it too.
                if ($this->isLinkArm($selector) || (!isset($raised['a']['color']) && $this->isLinkClassArm($selector, $body))) {
                    $declarations = PresetValues::declarationPairs($kept);
                    if (null === PresetValues::declared($declarations, 'all')) {
                        $retained = array_values(array_filter($declarations, fn(array $pair): bool => 'color' !== $pair[0] || !$this->rendersLinkColorDefault($pair[1])));
                        if (count($retained) !== count($declarations)) $kept = PresetValues::declarationText($retained);
                    }
                }
                // A rule that makes links look like their text keeps doing so
                // without weight, until the owner gives links a colour.
                if ($this->isInheritedLinkArm($selector, $body)) {
                    $rules[] = array('prelude' => ':where(' . $selector . ')', 'body' => 'color:inherit');
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($kept), static fn(array $pair): bool => 'color' !== $pair[0])));
                    if ('' === $kept) continue;
                }
                // A bare heading rule's colour is likewise the heading element
                // default, which Global Styles prints as a bare `h2` rule.
                if (null !== ($default = $this->headingColorDefaults[self::headingArm($selector)] ?? null)) {
                    // The whole colour goes, with any fallback the winning
                    // declaration overrides.
                    $declarations = PresetValues::declarationPairs($kept);
                    $colors = array_column(array_filter($declarations, static fn(array $pair): bool => 'color' === $pair[0]), 1);
                    if (array() !== $colors && 1 !== preg_match('/!\s*important/i', implode(' ', $colors)) && null === PresetValues::declared($declarations, 'all') && CssColor::hex($this->values->resolve(end($colors))) === $default) {
                        $kept = PresetValues::declarationText(array_values(array_filter($declarations, static fn(array $pair): bool => 'color' !== $pair[0])));
                    }
                }
                // A raised document's own canvas font differs from the default.
                if (isset($this->fontDefaults[$tag]) && !('body' === $tag && array() === $ancestors && isset($raised['body']['font-family']))) {
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($this->expandDefaultFontShorthand($tag, $kept)), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                } elseif (1 === preg_match('/^h[1-6]$/i', $subjectTag = PresetCascade::subjectCompound($selector)) && $this->rendersDefaultFont(strtolower($subjectTag), $rawValue) && !$this->hasCompetingFont(strtolower($subjectTag))) {
                    // A descendant heading rule (`.hero h1`) restating the
                    // heading element font yields it to Global Styles, as
                    // the plain `h1` rule does above.
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($longhands), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                } elseif (!isset($raised['body']['font-family']) && $this->restatesBodyFontOnStandIn($selector, $rawValue)) {
                    // Nothing sits between body and the group that stands
                    // for a captured document's body, so it inherits the
                    // font. Its own rule would stop a Global Styles edit
                    // above everything the document holds.
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($longhands), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                } elseif ($this->mayYieldRootFont($selector, $rawValue) && (!$this->hasInheritedFontCompetitor() || $this->selectsRootFontWrapper($selector))) {
                    // The rule restates the root Global Styles font, and no
                    // other author font can sit between its elements and
                    // body: they inherit that font, so the rule yields it
                    // to Global Styles. A class that only states the root font
                    // qualifies even beside other author fonts; inside
                    // those it keeps it. Targets that would render another
                    // font without it keep it (rootFontKeepers()); a rule
                    // on elements with their own font (`code`, `button`)
                    // is what gives them the root font, so it stays. The
                    // root element's own font stays too: it is what body
                    // inherits where editor-only defaults out-weigh Global
                    // Styles on the canvas body.
                    [$yielded, $selector, $kept] = $this->yieldRootFont($selector, $longhands, $rawValue);
                    if (null !== $yielded) $rules[] = $yielded;
                } elseif (null !== ($ownClass = $this->soleClassArm(trim($selector)))
                    // A rule proven to style no heading has nothing to yield:
                    // keep its shorthand, or its compiled selector, whole.
                    && !(($longhands !== $body || 1 === preg_match(self::COMPILED_CLASS, $ownClass)) && $this->classNeverOnHeading('.' . $ownClass))) {
                    $excluded = array();
                    foreach ($this->fontDefaults as $target => $font) {
                        if ('body' !== $target && $this->rendersDefaultFont($target, $rawValue) && !$this->hasCompetingFont($target, $ownClass)) $excluded[] = $target;
                    }
                    if (array() !== $excluded) {
                        $other = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($longhands), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                        if ('' !== $other) $rules[] = array('prelude' => $selector, 'body' => $other);
                        $kept = 'font-family:' . $rawValue;
                        $selector .= ':not(:where(' . implode(',', $excluded) . '))';
                    }
                }
                $rules[] = array('prelude' => $selector, 'body' => $kept);
            }
            // No arm yielded the shorthand's family: leave the rule as it was.
            if ($longhands !== $body && array() === array_filter($rules, static fn(array $rule): bool => $rule['body'] !== $body)) return $prelude;
            return array_merge(...array_map(fn(array $rule): array => $this->yieldBodyRestatement($rule['prelude'], $rule['body'], $raised, $sources), $rules));
        });
    }

    /**
     * A rule in a condition restating the root font (`@media (min-width:768px)
     * {.card .text{...}}`) yields it only when no other author font can reach
     * its elements: they then render the root font whether it applies or not.
     *
     * @return string|list<array{prelude:string,body:string}>
     */
    private function yieldConditionalRootFont(string $prelude, string $body, ?string $value): string|array
    {
        if (null === $value || !$this->rendersDefaultFont('body', $value) || $this->hasInheritedFontCompetitor()) return $prelude;
        $rules = array();
        $yields = false;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $selector = trim($selector);
            if (1 === preg_match('/(?:^|\s)body(?:\.editor-styles-wrapper)?$/i', $selector) || !$this->mayYieldRootFont($selector, $value)) {
                $rules[] = array('prelude' => $selector, 'body' => $body);
                continue;
            }
            $yields = true;
            [$yielded, $selector, $kept] = $this->yieldRootFont($selector, $body, $value);
            if (null !== $yielded) $rules[] = $yielded;
            $rules[] = array('prelude' => $selector, 'body' => $kept);
        }
        return $yields ? $rules : $prelude;
    }

    /**
     * Whether a selector is only the gate of a captured device document and
     * the font it states there is the body's. The group carrying that gate
     * stands for the captured `<body>`, so a capture copies the body rule
     * onto it. It keeps the font where another rule states a different one
     * there, which the yield would expose. Its fallbacks may differ from the
     * theme's, as they may on `body`, whose rule yields the same way.
     */
    private function restatesBodyFontOnStandIn(string $selector, string $value): bool
    {
        if ('' === trim($selector) || '' !== EngineMarker::withoutDeviceDocumentGate($selector) || !$this->rendersDefaultTypeface('body', $value)) return false;
        foreach ($this->fontRules as $rule) {
            if ($rule['inherits'] || '' !== EngineMarker::withoutDeviceDocumentGate($rule['selector'])) continue;
            if (null === $rule['value'] || !$this->rendersDefaultTypeface('body', $rule['value'])) return false;
        }
        return true;
    }

    /** Whether a selector restating the root font styles elements that can inherit it instead. */
    private function mayYieldRootFont(string $selector, string $value): bool
    {
        $subject = PresetCascade::subjectCompound($selector);
        return !CssStylesheetTransformer::namesPseudoElement($subject)
            && 1 !== preg_match('/^(?:html|:root|:host)(?![\w-])|\.editor-styles-wrapper(?![\w-])/i', $subject)
            && !(preg_match(PresetCascade::TYPE_SELECTOR, $subject, $type) && in_array(strtolower($type[1]), self::FONT_RESET_TAGS, true))
            && $this->rendersDefaultFont('body', $value);
    }

    /**
     * Splits a rule restating the root font: its other declarations, and the
     * font on the targets that would not render it by inheritance.
     *
     * @return array{0:?array{prelude:string,body:string},1:string,2:string} The
     *     rule without the font when a second one keeps it, and the last
     *     rule's selector and body.
     */
    private function yieldRootFont(string $selector, string $body, string $value): array
    {
        $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => 'font-family' !== $pair[0])));
        $subject = PresetCascade::subjectCompound($selector);
        $keepers = array_values(array_filter($this->rootFontKeepers($value), fn(string $keeper): bool => 1 !== preg_match('/^[a-z]+/', $keeper, $tag)
            || !in_array($tag[0], self::FONT_RESET_TAGS, true) || !$this->classNeverOnFontReset($subject, $tag[0])));
        // A subject naming its type can only match keepers of that type.
        if (preg_match(PresetCascade::TYPE_SELECTOR, $subject, $type)) {
            $keepers = array_values(array_filter($keepers, static fn(string $keeper): bool => '.' === $keeper[0] || 1 === preg_match('/^' . preg_quote($type[1], '/') . '(?![\w-])/i', $keeper)));
        }
        $keepers = array_merge($keepers, $this->rootFontReturnKeepers($selector));
        if (array() === $keepers) return array(null, $selector, $kept);
        return array('' === $kept ? null : array('prelude' => $selector, 'body' => $kept), $selector . ':where(' . implode(',', $keepers) . ')', 'font-family:' . $value);
    }

    /**
     * Whether every document loading a stylesheet (all documents when its
     * loaders are unknown) renders the theme's body text colour.
     *
     * @param list<string> $sources
     */
    private function rendersBodyColorDefault(array $sources): bool
    {
        $default = CssColor::hex($this->bodyColorDefaults['color'] ?? '');
        if (null === $default || array() === $this->documentBodyColors) return false;
        foreach (array() === $sources ? array_keys($this->documentBodyColors) : $sources as $source) {
            if ($default !== ($this->documentBodyColors[$source] ?? null)) return false;
        }
        return true;
    }

    /** Whether a rule may restate a body colour the emitted theme owns on a body class (yieldBodyRestatement()). */
    private function restatesBodyPaint(string $body): bool
    {
        if (array() === $this->bodyClasses) return false;
        $declarations = PresetValues::declarationPairs($body);
        foreach ($declarations as [$property, $literal]) {
            $expected = $this->bodyColorDefaults['background' === $property ? 'background-color' : $property] ?? null;
            if ('background' === $property && null !== $expected && null !== $this->backgroundWithoutColor($literal, $expected)) return true;
            if (null !== $expected && CssColor::hex($this->values->resolveInRule($literal, $declarations)) === CssColor::hex($expected)) return true;
        }
        return false;
    }

    /**
     * A class rule restating a root Global Styles value (the body colours or
     * font) reaches the body when the source put its class on `<body>`, as
     * the document root carries that class into WordPress. There the class
     * outranks Global Styles' `body` rule, so a Styles edit never reaches the
     * page while the body only repeats the default. The restated declarations
     * leave the body (`:not(:where(body))` keeps the arm's specificity) and
     * keep applying to every other element wearing the class; an editor
     * restatement on the canvas root (`.x.editor-styles-wrapper`) only
     * reaches the body, so it drops them. A document raising its own root
     * value keeps it.
     *
     * @param array<string,array<string,true>> $raised
     * @param list<string> $sources
     * @return list<array{prelude:string,body:string}>
     */
    private function yieldBodyRestatement(string $selector, string $body, array $raised, array $sources): array
    {
        $rule = array(array('prelude' => $selector, 'body' => $body));
        $subject = PresetCascade::subjectCompound($selector);
        // The subject's leading classes must all be ones a body wears.
        if (array() === $this->bodyClasses || str_contains($subject, '::') || 1 !== preg_match('/^(?:\.(?:\\\\.|[\w-])+)+/', $subject, $lead)) return $rule;
        preg_match_all('/\.((?:\\\\.|[\w-])+)/', $lead[0], $classes);
        $classes = array_map('stripslashes', $classes[1]);
        $canvas = in_array('editor-styles-wrapper', $classes, true);
        $classes = array_diff($classes, array('editor-styles-wrapper'));
        if (array() === $classes || array() !== array_diff_key(array_flip($classes), $this->bodyClasses)) return $rule;
        $declarations = PresetValues::declarationPairs($body);
        $backgrounds = count(array_filter($declarations, static fn(array $pair): bool => str_starts_with($pair[0], 'background')));
        $restated = $retained = array();
        foreach ($declarations as $pair) {
            [$property, $literal] = $pair;
            // A background shorthand that says more than a colour keeps the
            // rest on the body as longhands, which leave its colour to
            // Global Styles; the colour still applies to other elements.
            $split = 'background' === $property && 1 === $backgrounds && !isset($raised['body']['background']) && 1 !== preg_match('/!\s*important\s*$/i', $literal) && isset($this->bodyColorDefaults['background-color']) ? $this->backgroundWithoutColor($literal, $this->bodyColorDefaults['background-color']) : null;
            if (null !== $split) {
                $restated[] = array('background-color', $split['color']);
                array_push($retained, ...$split['longhands']);
                continue;
            }
            $owned = !isset($raised['body'][$property]) && 1 !== preg_match('/!\s*important\s*$/i', $literal) && match ($property) {
                'color', 'background-color' => isset($this->bodyColorDefaults[$property]) && ('color' === $property || 1 === $backgrounds) && CssColor::hex($this->values->resolveInRule($literal, $declarations)) === CssColor::hex($this->bodyColorDefaults[$property]),
                'background' => 1 === $backgrounds && isset($this->bodyColorDefaults['background-color']) && CssColor::hex($this->values->resolveInRule($literal, $declarations)) === CssColor::hex($this->bodyColorDefaults['background-color']),
                'font-family' => $this->rendersDefaultFont('body', $literal),
                default => false,
            };
            if ($owned) $restated[] = $pair;
            else $retained[] = $pair;
            if ($owned && 'background' === $property) array_push($retained, ...$this->backgroundResets($selector, $literal, $sources));
        }
        if (array() === $restated) return $rule;
        $rules = array() === $retained ? array() : array(array('prelude' => $selector, 'body' => PresetValues::declarationText($retained)));
        if (!$canvas) $rules[] = array('prelude' => $selector . ':not(:where(body))', 'body' => PresetValues::declarationText($restated));
        return $rules;
    }

    /**
     * A single-layer `background` shorthand that says more than `$color`,
     * split into that colour and the longhands that restate the rest of the
     * shorthand (omitted parts at their initial values), which leave
     * `background-color` alone. Without an image only `background-image:none`
     * is left to restate: placing no image paints nothing. Null when the
     * colour differs, it is all there is, or a token is not one the split
     * can place.
     *
     * @return array{color:string,longhands:list<array{0:string,1:string}>}|null
     */
    private function backgroundWithoutColor(string $value, string $color): ?array
    {
        if (count(CssValueSplitter::splitTopLevel($value, array(','))) !== 1) return null;
        $parts = array('color' => null, 'image' => array(), 'position' => array(), 'size' => array(), 'repeat' => array(), 'attachment' => array(), 'box' => array());
        $segments = CssValueSplitter::splitTopLevel($value, array('/'));
        if (count($segments) > 2) return null;
        $sized = false;
        foreach (array_merge(CssValueSplitter::splitTopLevelWhitespace($segments[0]), isset($segments[1]) ? array('/', ...CssValueSplitter::splitTopLevelWhitespace($segments[1])) : array()) as $token) {
            $part = match (true) {
                '/' === $token => null,
                1 === preg_match('/^none$|^(?:url|(?:repeating-)?(?:linear|radial|conic)-gradient|(?:-webkit-)?image-set)\(/i', $token) => 'image',
                1 === preg_match('/^(?:repeat-[xy]|repeat|space|round|no-repeat)$/i', $token) => 'repeat',
                1 === preg_match('/^(?:scroll|fixed|local)$/i', $token) => 'attachment',
                1 === preg_match('/^(?:border|padding|content)-box$/i', $token) => 'box',
                1 === preg_match('/^(?:left|right|top|bottom|center|auto|cover|contain|0|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)|calc\(.*\))$/i', $token) => $sized ? 'size' : 'position',
                null === $parts['color'] && CssColor::hex($this->values->resolve($token)) === CssColor::hex($color) => 'color',
                default => false,
            };
            if (false === $part) return null;
            if (null === $part) $sized = true;
            elseif ('color' === $part) $parts['color'] = $token;
            else $parts[$part][] = $token;
        }
        if (null === $parts['color'] || $parts['color'] === trim($value) || count($parts['image']) > 1 || count($parts['box']) > 2 || count($parts['attachment']) > 1) return null;
        if ('none' === strtolower($parts['image'][0] ?? 'none')) {
            // `background-clip` also clips the colour, so keep that whole.
            return array() === $parts['box'] ? array('color' => $parts['color'], 'longhands' => array(array('background-image', 'none'))) : null;
        }
        return array('color' => $parts['color'], 'longhands' => array(
            array('background-image', $parts['image'][0]),
            array('background-position', implode(' ', $parts['position']) ?: '0% 0%'),
            array('background-size', implode(' ', $parts['size']) ?: 'auto'),
            array('background-repeat', implode(' ', $parts['repeat']) ?: 'repeat'),
            array('background-attachment', $parts['attachment'][0] ?? 'scroll'),
            array('background-origin', $parts['box'][0] ?? 'padding-box'),
            array('background-clip', $parts['box'][1] ?? $parts['box'][0] ?? 'border-box'),
        ));
    }

    /**
     * The class an arm selects when nothing else narrows it but engine
     * scoping: `.cls`, optionally kept off engine roles
     * (`:not(:where(.blocks-engine-role-richtext))`), gated to some routes
     * (ROUTE_GATE, as a suffix or as the root ancestor), and listed in an
     * `:is()` beside its engine subject twin
     * (`:where(.blocks-engine-role-richtext.blocks-engine-subject.blocks-engine-subject-class-…)`).
     * Route variants and role projection spell a source class rule this way;
     * every element it selects carries the class or stands for it. A builder
     * scoping utilities under the document (`.x .cls` with `x` on `<body>`,
     * or `html`/`:root`/`body .cls`) and a repeated class restating that
     * scope's specificity (`.cls.cls`) select the same elements. So does a
     * compiled match class with the `:not()` shims of its own name that
     * restate the weight of the types and ids it replaced
     * (`.hero h1` as `.be-m-<hash>:not(be-m-<hash>)`).
     */
    private function soleClassArm(string $selector): ?string
    {
        if (1 === preg_match('/^(html|:root|body)?((?:\.[a-zA-Z_][a-zA-Z0-9_-]*)*)\s+(?=\.)/i', $selector, $scope) && '' !== $scope[1] . $scope[2]) {
            preg_match_all('/\.([a-zA-Z_][a-zA-Z0-9_-]*)/', $scope[2], $classes);
            $bodyScope = '' === $scope[2] || (('' === $scope[1] || 'body' === strtolower($scope[1])) && array() === array_diff_key(array_flip($classes[1]), $this->bodyClasses));
            if (!$bodyScope) return null;
            $selector = substr($selector, strlen($scope[0]));
        }
        $roles = '(?:' . implode('|', EngineMarker::ROLE_KINDS) . ')';
        $class = '\.([a-zA-Z_][a-zA-Z0-9_-]*)(?:\.\1(?![\w-]))*(?::not\(#?(?=be-m-[0-9a-f]+\))\1\))*(?::not\(:where\(\.blocks-engine-role-' . $roles . '(?:\s*,\s*\.blocks-engine-role-' . $roles . ')*\)\))?';
        $twin = ':where\(\.blocks-engine-role-' . $roles . '\.' . EngineMarker::SUBJECT_BASE_CLASS . '\.' . EngineMarker::SUBJECT_CLASS_PREFIX . '[0-9a-f]+\)(?::not\(\.be-c-\d+\))*';
        $gate = '(?:' . self::ROUTE_GATE . ')';
        if (1 === preg_match('/^' . $class . $gate . '?$/', $selector, $match)) return $match[1];
        if (1 === preg_match('/^' . $gate . '\s+:is\(' . $class . '\s*,\s*' . $twin . '\)$/', $selector, $match)) return $match[1];
        return null;
    }

    /**
     * A `font` shorthand whose family renders the element's Global Styles
     * font states that default as a `font-family` longhand does. Expand it in
     * place into its longhands so the family can yield like the longhand
     * while size, weight, style and line height keep rendering as authored.
     */
    private function expandDefaultFontShorthand(string $tag, string $body): string
    {
        $declarations = PresetValues::declarationPairs($body);
        $expanded = array();
        foreach ($declarations as $pair) {
            $longhands = 'font' === $pair[0] ? CssFontShorthand::expand($pair[1], true) : array();
            if (!isset($longhands['font-family']) || !$this->rendersDefaultFont($tag, trim((string) preg_replace('/\s*!important\s*$/i', '', $longhands['font-family'])))) {
                $expanded[] = $pair;
                continue;
            }
            // The shorthand also resets longhands it cannot state. That shows
            // only where some rule sets one (`body{font-feature-settings:…}`).
            $important = str_ends_with($longhands['font-family'], ' !important') ? ' !important' : '';
            foreach (array_intersect_key(self::SHORTHAND_RESETS, $this->declaredShorthandResets) as $property => $initial) $longhands[$property] = $initial . $important;
            foreach ($longhands as $property => $value) $expanded[] = array($property, $value);
        }
        return $expanded === $declarations ? $body : PresetValues::declarationText($expanded);
    }

    /**
     * The family of a rule's only font declaration when it is a `font`
     * shorthand that expands (a fluid size allowed) without `!important`;
     * null otherwise.
     */
    private static function shorthandFamily(string $body): ?string
    {
        $fonts = array_values(array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => str_starts_with($pair[0], 'font')));
        if (1 !== count($fonts) || 'font' !== $fonts[0][0] || 1 === preg_match('/!\s*important\s*$/i', $fonts[0][1])) return null;
        return CssFontShorthand::expand($fonts[0][1], true)['font-family'] ?? null;
    }

    /** Whether a selector list has an arm isLinkArm() accepts. */
    private function hasLinkArm(string $prelude): bool
    {
        if (null === $this->linkColorDefault) return false;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if ($this->isLinkArm($selector)) return true;
        return false;
    }

    /** Whether a selector list has an arm isInheritedLinkArm() accepts. */
    private function hasInheritedLinkArm(string $prelude, string $body): bool
    {
        if (!$this->linkColorUnstated || !InheritedLinkColors::inherits(PresetValues::declared(PresetValues::declarationPairs($body), 'color'))) return false;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if ($this->isInheritedLinkArm(trim($selector), $body)) return true;
        return false;
    }

    /** Whether a rule passes the text colour on to links, and can do so without weight (InheritedLinkColors). */
    private function isInheritedLinkArm(string $selector, string $body): bool
    {
        $declarations = PresetValues::declarationPairs($body);
        return $this->linkColorUnstated && InheritedLinkColors::inherits(PresetValues::declared($declarations, 'color'))
            && null === PresetValues::declared($declarations, 'all') && !$this->isLinkArm($selector)
            && $this->inheritedLinkColors->yields($selector, $this->colorRules);
    }

    /** Whether a selector list has a bare heading arm whose level has an emitted colour. */
    private function hasHeadingColorArm(string $prelude): bool
    {
        if (array() === $this->headingColorDefaults) return false;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if (isset($this->headingColorDefaults[self::headingArm($selector)])) return true;
        return false;
    }

    /** The level a bare heading arm selects, read through its route gate, or an empty string. */
    private static function headingArm(string $selector): string
    {
        $selector = strtolower(trim(DocumentRootContext::routeGate($selector)['selector'] ?? $selector));
        return 1 === preg_match('/^h[1-6]$/', $selector) ? $selector : '';
    }

    /**
     * Whether a selector arm states the link element default
     * (RootStyleOwnership::isLinkArm()), while the emitted theme states a
     * link colour.
     */
    private function isLinkArm(string $selector): bool
    {
        return null !== $this->linkColorDefault && RootStyleOwnership::isLinkArm($selector);
    }

    /** Whether a selector list has an arm isLinkClassArm() accepts. */
    private function hasLinkClassArm(string $prelude, string $body): bool
    {
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if ($this->isLinkClassArm(trim($selector), $body)) return true;
        return false;
    }

    /**
     * Whether a rule on one class repeats the emitted link colour on plain
     * links only, and no rule with another colour can reach those links: they
     * then render the same colour from the link element.
     */
    private function isLinkClassArm(string $selector, string $body): bool
    {
        $color = PresetValues::declared(PresetValues::declarationPairs($body), 'color');
        if (null === $color || null === CssColor::hex((string) $this->linkColorDefault) || !$this->rendersLinkColorDefault($color)) return false;
        $class = $this->soleClassArm($selector);
        if (null === $class || isset($this->otherThanLinkClasses[$class])) return false;
        $lists = array_filter($this->linkClassLists, static fn(array $list): bool => isset($list[$class]));
        if (array() === $lists) return false;
        $weight = self::weight($selector);
        foreach ($this->colorRules as $rule) {
            if (null !== $rule['value'] && $this->rendersLinkColorDefault($rule['value'])) continue;
            // A rule that already outranks this one keeps winning without it.
            if (!$rule['layered'] && null !== $weight && self::weight($rule['selector']) > $weight) continue;
            foreach (self::subjectArms(PresetCascade::subjectCompound($rule['selector'])) as $arm) {
                if (preg_match(PresetCascade::TYPE_SELECTOR, $arm, $type) && 'a' !== strtolower($type[1])) continue;
                $required = array_flip(self::requiredSubjectClasses($arm));
                foreach ($lists as $list) if (array() === array_diff_key($required, $list)) return false;
            }
        }
        return true;
    }

    /** @return array{int,int,int}|null Specificity, or null for a selector the matcher cannot read. */
    private static function weight(string $selector): ?array
    {
        $parsed = CssSelectorMatcher::parse(trim($selector));
        if (!($parsed['supported'] ?? false)) return null;
        $counts = CssSelectorMatcher::specificityCounts($parsed);
        return array($counts['ids'], $counts['classes'], $counts['types']);
    }

    /** Whether an author link colour renders the emitted link element colour. */
    private function rendersLinkColorDefault(string $literal): bool
    {
        $literal = strtolower(trim($literal));
        if (null === $this->linkColorDefault) return false;
        if (in_array($this->linkColorDefault, self::CSS_WIDE_KEYWORDS, true)) return $literal === $this->linkColorDefault;
        $hex = CssColor::hex($this->values->resolve($literal));
        return null !== $hex && $hex === CssColor::hex($this->linkColorDefault);
    }

    /**
     * A document rendering its own root value instead of the Global Styles
     * default keeps it: its unconditional bare `body` declarations of that
     * value move above the Global Styles body rule, right after their rule,
     * with the specificity shim the projected body margin uses
     * (`body:not(.be-c-0)`). Its bare link colour moves above the
     * `elements.link` rule, `a:where(:not(.wp-element-button))` (0,0,1), with
     * one type shim (`a:not(be-t-0)`, 0,0,2): a class rule that beats the
     * author link colour today (`.button{color:white}`) still beats the
     * raised copy (RootStyleOwnership). The rest of the rule keeps its place
     * and specificity.
     *
     * @param array<string,array<string,true>> $raised Raised properties per subject (`body`, `a`).
     */
    private static function raiseDeclarations(string $css, CssStylesheetTransformer $transformer, array $raised): string
    {
        return $transformer->transform($css, static function (string $prelude, string $body, array $ancestors) use ($raised): string|array {
            if (array() !== $ancestors || str_contains($body, '{')) return $prelude;
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude);
            $declarations = PresetValues::declarationPairs($body);
            $lifted = array();
            foreach ($selectors as $index => $selector) {
                $subject = 'body' === strtolower(trim($selector)) ? 'body' : (RootStyleOwnership::isLinkArm($selector) ? 'a' : null);
                if (null === $subject || !isset($raised[$subject])) continue;
                $pairs = array_values(array_filter($declarations, static fn(array $pair): bool => isset($raised[$subject][$pair[0]]) && 1 !== preg_match('/!\s*important\s*$/i', $pair[1])));
                if (array() !== $pairs) $lifted[$index] = array($subject, $pairs);
            }
            if (array() === $lifted) return $prelude;
            $rules = $raisedRules = array();
            foreach ($selectors as $index => $selector) {
                if (!isset($lifted[$index])) {
                    $rules[] = array('prelude' => trim($selector), 'body' => $body);
                    continue;
                }
                [$subject, $pairs] = $lifted[$index];
                $stay = PresetValues::declarationText(array_values(array_filter($declarations, static fn(array $pair): bool => !in_array($pair, $pairs, true))));
                if ('' !== $stay) $rules[] = array('prelude' => trim($selector), 'body' => $stay);
                $raisedRules[] = array('prelude' => 'body' === $subject ? 'body:not(.be-c-0)' : trim($selector) . ':not(be-t-0)', 'body' => PresetValues::declarationText($pairs));
            }
            return array_merge($rules, $raisedRules);
        });
    }

    /**
     * Properties whose declarations this stylesheet raises, per subject
     * (`body`, `a`): those setting a root value whose Global Styles default
     * every loading document overrides with its own.
     *
     * @param list<string> $sources
     * @return array<string,array<string,true>>
     */
    private function raisedProperties(array $sources): array
    {
        if (array() === $sources || array() === $this->raisedRoot) return array();
        $properties = array();
        foreach (array('body' => array('background', 'background-color', 'color', 'font', 'font-family', 'font-size', 'line-height'), 'a' => array('color')) as $subject => $candidates) {
            foreach ($candidates as $property) {
                foreach (RootStyleOwnership::keys($property, $subject) as $key) {
                    if (array() === array_diff($sources, $this->raisedRoot[$key] ?? array())) $properties[$subject][$property] = true;
                }
            }
        }
        return $properties;
    }

    /**
     * Dropping an explicit class font is safe only when no different author
     * font can replace it. Class overlap is not known here, so ambiguous,
     * conditional and shorthand rules conservatively retain the class rule,
     * unless class-list rendering evidence shows the other font always won.
     */
    private function hasCompetingFont(string $tag, ?string $withClass = null): bool
    {
        foreach ($this->fontRules as $rule) {
            $subject = PresetCascade::subjectCompound($rule['selector']);
            if (self::selectsDocumentRoot($subject)) continue;
            $tokens = PresetCascade::subjectTokens($rule['selector']);
            if (null === $tokens) continue;
            // Another block's class (`wp-block-navigation-link`,
            // `wp-block-navigation__responsive-container-open`) never selects
            // a core/heading, whose only block class is `wp-block-heading`.
            if (array() !== preg_grep('/^class:wp-block-(?!heading$)[a-z0-9_-]+$/', $tokens['tokens'])) continue;
            // The rule competes through an arm that can select this heading: not
            // one of another type, nor a RichText carrier, which is an inline
            // format inside a block.
            $reaches = fn(string $arm): bool => !(preg_match(PresetCascade::TYPE_SELECTOR, $arm, $match) && strtolower($match[1]) !== $tag)
                && 1 !== preg_match('/^' . CssSelectorListCompactor::RICHTEXT_CARRIER . '/', $arm)
                && !$this->classNeverOnHeading($arm);
            if (array() === array_filter(self::subjectArms($subject), $reaches)) continue;
            // Yielding `$withClass` on headings only changes headings that
            // carry it: a rule needing a class never rendered on such a
            // heading (`.font-serif` on other headings than `.font-heading`'s)
            // renders the same font with or without the yield.
            if (null !== $withClass && $this->classNeverOnHeadingWith($subject, $withClass)) continue;
            if (null !== $rule['value'] && $this->rendersDefaultTypeface($tag, $rule['value'])) continue;
            if (null !== $rule['value'] && $this->classRendersOwnFont($rule['selector'], $rule['value'])) continue;
            return true;
        }
        return false;
    }

    /**
     * Whether a subject compound cannot select a heading of the documents: it
     * requires a class, or tests the class attribute for a text, that no
     * heading has (`.font-logo` on a brand span, `[class^=icon-]` on icons).
     * Classes inside functional pseudo-classes (`:not()`, `:is()`) are not
     * required. A class named only by a block the server renders proves
     * nothing, unless the compiler generated it for given elements.
     */
    private function classNeverOnHeading(string $subject): bool
    {
        if (null === $this->renderedClasses) return false;
        foreach (self::requiredSubjectClasses($subject) as $class) {
            if (!isset($this->renderedClasses['headings'][$class]) && (isset($this->renderedClasses['all'][$class]) || isset($this->bodyClasses[$class]) || !isset($this->fontResetClasses[$class]))) return true;
            // A compiled match class is put only on the captured elements its
            // selector matched: when no document renders it (their blocks
            // dropped it), it reaches nothing, and is never published later.
            if (1 === preg_match(self::COMPILED_CLASS, $class) && !isset($this->renderedClasses['all'][$class])) return true;
            // A device-copy carrier is likewise only on kept elements. A
            // navigation box holds it in block attributes, not in the markup.
            if (1 === preg_match(self::DEVICE_COPY_CARRIER, $class) && !isset($this->renderedClasses['headings'][$class])) return true;
        }
        // `[class^=icon-]`, `[class*=" icon-"]`: whatever the operator, the element
        // has a class holding the text.
        foreach (CssSelectorMatcher::parse($subject)['compounds'][0]['attributes'] ?? array() as $test) {
            $text = trim((string) ($test['value'] ?? ''));
            if ('class' !== $test['name'] || '' === $text || 1 === preg_match('/\s/', $text) || null !== $test['flag']) continue;
            $held = static fn(array $classes): bool => array() !== array_filter(array_keys($classes), static fn(int|string $class): bool => str_contains((string) $class, $text));
            if (!$held($this->renderedClasses['headings']) && ($held($this->renderedClasses['all']) || !$held($this->fontResetClasses))) return true;
        }
        return false;
    }

    /**
     * Whether a subject compound requires a class the documents render, but
     * never on a heading that also carries `$withClass` (itself rendered).
     * A subject that is a list (`:is(.a, :where(.b))`) must fail on every
     * arm. A subject class (`blocks-engine-subject-class-<hash>`) stands for
     * the source class token it hashes. A class the markup never shows
     * proves nothing, as above.
     */
    private function classNeverOnHeadingWith(string $subject, string $withClass): bool
    {
        if (null === $this->renderedClasses || '' === $withClass || !isset($this->renderedClasses['all'][$withClass])) return false;
        foreach (self::subjectArms($subject) as $arm) {
            $excluded = false;
            foreach (self::requiredSubjectClasses($arm) as $class) {
                $class = $this->sourceClass($class);
                if ($class === $withClass || !isset($this->renderedClasses['all'][$class])) continue;
                $excluded = true;
                foreach ($this->renderedClasses['heading_lists'] as $list) {
                    if (isset($list[$class], $list[$withClass])) { $excluded = false; break; }
                }
                if ($excluded) break;
            }
            if (!$excluded) return false;
        }
        return true;
    }

    /**
     * Whether every arm of a subject compound requires a class the documents
     * render, but never on this FONT_RESET_TAGS element. A class the markup
     * never shows proves nothing, as above.
     */
    private function classNeverOnFontReset(string $subject, string $tag): bool
    {
        $rendered = $this->renderedClasses['all'] ?? array();
        foreach (self::subjectArms($subject) as $arm) {
            foreach (self::requiredSubjectClasses($arm) as $class) {
                $class = $this->sourceClass($class);
                if (isset($rendered[$class]) && !isset($this->fontResetClasses[$class][$tag])) continue 2;
            }
            return false;
        }
        return true;
    }

    /** The rendered class a subject class stands for, or the class itself. */
    private function sourceClass(string $class): string
    {
        if (null === $this->renderedSubjectClasses) {
            $this->renderedSubjectClasses = array();
            foreach ($this->renderedClasses['all'] ?? array() as $rendered => $_) $this->renderedSubjectClasses[EngineMarker::subjectClassClass((string) $rendered)] = (string) $rendered;
        }
        return $this->renderedSubjectClasses[$class] ?? $class;
    }

    /**
     * A subject compound's alternatives: the arms of a leading `:is()` or
     * `:where()` list, each with the compound's remaining conditions, or
     * the compound itself.
     *
     * @return list<string>
     */
    public static function subjectArms(string $subject): array
    {
        $subject = trim($subject);
        if (1 !== preg_match('/^:(?:is|where)\(/', $subject, $open)) return array($subject);
        $start = strlen($open[0]);
        for ($i = $start, $depth = 1, $length = strlen($subject); $i < $length; $i++) {
            if ('\\' === $subject[$i]) { $i++; continue; }
            if ('(' === $subject[$i]) $depth++;
            elseif (')' === $subject[$i] && 0 === --$depth) break;
        }
        if (0 !== $depth) return array($subject);
        $rest = substr($subject, $i + 1);
        $arms = array();
        foreach (CssValueSplitter::splitTopLevel(substr($subject, $start, $i - $start), array(',')) as $arm) {
            $arms[] = PresetCascade::subjectCompound(trim($arm)) . $rest;
        }
        return $arms;
    }

    /**
     * The classes a subject compound requires. Classes inside functional
     * pseudo-classes (`:not()`, `:is()`) and attribute selectors are not
     * required; a single-compound `:where()`/`:is()` still requires its own.
     *
     * @return list<string>
     */
    public static function requiredSubjectClasses(string $subject): array
    {
        // A single-compound `:where()`/`:is()` still requires its classes.
        $subject = (string) preg_replace('/:(?:where|is)\(\s*((?:[^\s(),\\\\]|\\\\.)+)\s*\)/', '$1', $subject);
        $required = '';
        for ($i = 0, $depth = 0, $length = strlen($subject); $i < $length; $i++) {
            if ('\\' === $subject[$i]) { if (0 === $depth) $required .= substr($subject, $i, 2); $i++; continue; }
            if ('(' === $subject[$i] || '[' === $subject[$i]) $depth++;
            elseif (')' === $subject[$i] || ']' === $subject[$i]) $depth = max(0, $depth - 1);
            elseif (0 === $depth) $required .= $subject[$i];
        }
        if (!preg_match_all('/\.((?:\\\\.|[\w-])+)/', $required, $classes)) return array();
        return array_map('stripslashes', $classes[1]);
    }

    /**
     * Whether a declared `font-family` renders the font Global Styles gives
     * `$tag`: the same stack once custom properties resolve, or that
     * element's own preset variable when the source never defines it (in
     * WordPress the preset alone defines it).
     */
    private function rendersDefaultFont(string $tag, string $value): bool
    {
        $default = $this->fontDefaults[$tag] ?? null;
        if (null === $default || '' === trim($value)) return false;
        if ($this->values->sameFont($this->values->resolve($value), $default)) return true;
        $slug = $this->fontDefaultSlugs[$tag] ?? null;
        return null !== $slug && 1 === preg_match('/^var\(\s*(--wp--preset--font-family--' . preg_quote($slug, '/') . ')\s*(?:,[^;{}!]*)?\)$/', trim($value), $match)
            && !$this->values->hasVariable($match[1]);
    }

    /**
     * Whether another rule's `font-family` renders the typeface Global
     * Styles gives `$tag`: rendersDefaultFont(), or a stack with the same
     * primary family that only differs in its fallbacks (DesignSystem::familyKey()).
     * Such a rule cannot put another typeface between an element and that
     * default, so it never competes with a yield.
     */
    private function rendersDefaultTypeface(string $tag, string $value): bool
    {
        if ($this->rendersDefaultFont($tag, $value)) return true;
        $key = DesignSystem::familyKey($this->values->resolve($value));
        return '' !== $key && $key === DesignSystem::familyKey($this->fontDefaults[$tag] ?? '');
    }

    /**
     * A class-only rule with another font never displaced by the dropped
     * declaration: every observed element carrying its classes, on every
     * document, rendered that rule's own font. Where both rules met, this one
     * already won, so yielding the other changes nothing.
     */
    private function classRendersOwnFont(string $selector, string $value): bool
    {
        $selector = preg_replace('/' . preg_quote(':not(:where(.blocks-engine-role-control))', '/') . '$/', '', trim($selector)) ?? $selector;
        if (!preg_match('/^(?:\.[a-zA-Z_][a-zA-Z0-9_-]*)+$/', $selector)) return false;
        $classes = explode('.', substr($selector, 1));
        $font = $this->values->resolve($value);
        $matched = false;
        foreach ($this->cascade->classStyles as $key => $properties) {
            if (array() !== array_diff($classes, explode(' ', $key))) continue;
            $observed = $properties['font-family'] ?? '';
            if (str_starts_with($observed, '!') || !$this->values->sameFont($observed, $font)) return false;
            $matched = true;
        }
        return $matched;
    }

    /**
     * Whether every element a rule selects carries a class that only states
     * the root font (indexRootFontWrapperClasses()), so other author fonts
     * reach it in known places only (rootFontReturnKeepers()).
     */
    private function selectsRootFontWrapper(string $selector): bool
    {
        if (array() === $this->rootFontWrapperClasses) return false;
        foreach (self::subjectArms(PresetCascade::subjectCompound($selector)) as $arm) {
            foreach (self::requiredSubjectClasses($arm) as $class) if (isset($this->rootFontWrapperClasses[$class])) continue 2;
            return false;
        }
        return true;
    }

    /**
     * Indexes classes that only state the root font: a page wrapper's own
     * class, or one restating the body font (DesignUsageCollector), less any
     * class a document renders otherwise. Where such a class also returns to
     * the root font inside another one, the classes setting that other font
     * must be in the published markup, so the rule can stay there. Subject
     * classes stand for the same elements.
     *
     * @param array<string,array<string,mixed>> $usageBySource
     */
    private function indexRootFontWrapperClasses(array $usageBySource): void
    {
        $wrappers = $used = $contexts = array();
        foreach ($usageBySource as $usage) {
            $places = ArrayField::array($usage, 'root_font_wrapper_contexts');
            $own = array_fill_keys(array_map('strval', ArrayField::array($usage, 'root_font_wrapper_classes')), true);
            $wrappers += $own;
            foreach ($places as $class => $lists) foreach ($lists as $setters) {
                $published = array_filter($setters, fn(string $setter): bool => isset($this->renderedClasses['all'][$setter]) && 1 === preg_match('/^-?[a-zA-Z_][\w-]*$/D', $setter));
                if (array() === $published) $used[$class] = true;
                foreach ($published as $setter) $contexts[$class][$setter] = true;
            }
            foreach (ArrayField::array($usage, 'class_styles') as $row) {
                if (array() === ArrayField::array($row, 'properties')) continue;
                foreach (explode(' ', (string) ($row['classes'] ?? '')) as $class) if ('' !== $class && !isset($own[$class]) && !isset($places[$class])) $used[$class] = true;
            }
        }
        foreach (array_keys(array_diff_key($wrappers, $used)) as $class) {
            foreach (array((string) $class, EngineMarker::subjectClassClass((string) $class)) as $name) {
                $this->rootFontWrapperClasses[$name] = true;
                $this->rootFontWrapperContexts[$name] = $contexts[$class] ?? array();
            }
        }
    }

    /**
     * Descendant selectors of the other fonts a rule's root font wrapper
     * classes return from: there its elements do not inherit the root font.
     *
     * @return list<string>
     */
    private function rootFontReturnKeepers(string $selector): array
    {
        $setters = array();
        foreach (self::subjectArms(PresetCascade::subjectCompound($selector)) as $arm) {
            foreach (self::requiredSubjectClasses($arm) as $class) $setters += $this->rootFontWrapperContexts[$class] ?? array();
        }
        ksort($setters, SORT_STRING);
        return array_map(static fn(int|string $class): string => '.' . $class . ' *', array_keys($setters));
    }

    /**
     * Whether some author font other than the root Global Styles font can
     * reach an element by inheritance. Rules whose subject never holds block
     * text (headings, code, form controls, button links, pseudo-elements),
     * rules restating the root font and `font: inherit` resets cannot, nor
     * can a font the documents never put on or around an element stating the
     * root font (an icon font on empty `<i>` elements); any
     * other font rule, including shorthand, conditional or nested ones,
     * conservatively can.
     */
    private function hasInheritedFontCompetitor(): bool
    {
        return $this->inheritedFontCompetitor ??= $this->findInheritedFontCompetitor();
    }

    /**
     * Whether a rule's font never meets an element that states the root font,
     * on any document (DesignUsageCollector::observeOtherFonts()): yielding
     * the root font there cannot expose it.
     *
     * @param array{selector:string,value:?string,inherits:bool,unconditional:bool} $rule
     */
    private function staysApartFromRootFont(array $rule): bool
    {
        return null !== $rule['value'] && false === ($this->otherFontFamilies[DesignSystem::familyKey($this->values->resolve($rule['value']))] ?? true)
            && 1 !== preg_match(self::STATE_SELECTOR, (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', $rule['selector']));
    }

    /**
     * Whether a heading level renders the root font once a rule stating it
     * yields: neither its element default nor a bare heading rule sets
     * another font, no other font can be inherited, and every rule that may
     * reach a heading passes its parent's font on, restates the root font or
     * stays apart from it.
     */
    private function headingInheritsRootFont(string $tag): bool
    {
        if ($this->hasInheritedFontCompetitor() || (isset($this->fontDefaults[$tag]) && !$this->rendersDefaultFont('body', $this->fontDefaults[$tag]))) return false;
        foreach ($this->elementFonts[$tag] ?? array() as $font) if (null === $font || !$this->rendersDefaultFont('body', $font)) return false;
        foreach ($this->fontRules as $rule) {
            if ($rule['inherits'] || (null !== $rule['value'] && $this->rendersDefaultTypeface('body', $rule['value'])) || $this->staysApartFromRootFont($rule)) continue;
            $subject = PresetCascade::subjectCompound($rule['selector']);
            if (CssStylesheetTransformer::namesPseudoElement($subject) || self::selectsDocumentRoot($subject)) continue;
            if (preg_match(PresetCascade::TYPE_SELECTOR, $subject, $type) && strtolower($type[1]) !== $tag) continue;
            return false;
        }
        return true;
    }

    private function findInheritedFontCompetitor(): bool
    {
        foreach ($this->fontRules as $rule) {
            if ($rule['inherits'] || (null !== $rule['value'] && $this->rendersDefaultTypeface('body', $rule['value']))) continue;
            if ($this->staysApartFromRootFont($rule)) continue;
            $subject = PresetCascade::subjectCompound($rule['selector']);
            // A button's link holds its label's inline text, never blocks.
            if (CssStylesheetTransformer::namesPseudoElement($subject) || 1 === preg_match('/\.wp-block-button__link(?![\w-])/', $subject) || self::selectsDocumentRoot($subject)) continue;
            if (preg_match(PresetCascade::TYPE_SELECTOR, $subject, $match) && in_array(strtolower($match[1]), array_merge(array('html', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'), self::FONT_RESET_TAGS), true)) continue;
            return true;
        }
        return false;
    }

    /**
     * Targets of a rule restating the root font that would not render it
     * once the rule yields: headings whose element default differs, and
     * elements with their own font (form controls, code, button links)
     * that the site renders, unless the author or theme already gives them
     * the root font.
     *
     * @return list<string> Type and class selectors to keep the font on.
     */
    private function rootFontKeepers(string $value): array
    {
        $keepers = array();
        foreach (array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag) {
            if ($this->headingKeepsRootFont($tag, $value)) $keepers[] = $tag;
        }
        foreach (self::FONT_RESET_TAGS as $tag) {
            // A phrasing element no document renders cannot carry the rule's classes.
            if (null !== $this->renderedOwnFontTags && in_array($tag, self::OWN_FONT_PHRASING_TAGS, true) && !isset($this->renderedOwnFontTags[$tag])) continue;
            if ($this->tagRendersRootFont($tag)) continue;
            // Global Styles' button element reaches core's button elements;
            // when it inherits the root font, only other buttons keep it.
            $keepers[] = 'button' === $tag && $this->buttonInheritsRootFont() ? 'button:not(.wp-element-button,.wp-block-button__link)' : $tag;
        }
        if (null !== $this->buttonFontDefault && !$this->buttonInheritsRootFont()) $keepers[] = '.wp-block-button__link';
        return $keepers;
    }

    /** Whether a heading would not render the root font once a class rule restating it yields. */
    private function headingKeepsRootFont(string $tag, string $value): bool
    {
        return !$this->headingInheritsRootFont($tag) && (!$this->rendersDefaultFont($tag, $value) || $this->hasCompetingFont($tag));
    }

    /** Whether the theme's button element renders the root font: it inherits it or states it. */
    private function buttonInheritsRootFont(): bool
    {
        $button = $this->buttonFontDefault;
        return null !== $button && (in_array(strtolower(trim($button)), array('inherit', 'unset'), true) || $this->values->sameFont($button, $this->fontDefaults['body'] ?? ''));
    }

    /**
     * Whether an unconditional author rule gives every `$tag` element the
     * root font (`button{font:inherit}`, or a stack restating it), and no
     * other rule on that type gives it another font.
     */
    private function tagRendersRootFont(string $tag): bool
    {
        $covered = false;
        foreach ($this->fontRules as $rule) {
            if (!preg_match(PresetCascade::TYPE_SELECTOR, PresetCascade::subjectCompound($rule['selector']), $match) || strtolower($match[1]) !== $tag) continue;
            $root = $rule['inherits'] || (null !== $rule['value'] && $this->rendersDefaultFont('body', $rule['value']));
            if (!$root) return false;
            // `code:not(.weight)`: engine specificity guards still select every
            // element; the one keeping author buttons off core's menu toggles
            // excludes only their icons.
            if ($rule['unconditional'] && strtolower(trim((string) preg_replace('/:not\((?:[^()]*|:where\(\s*\.wp-block-navigation__responsive-container-[^()]*\))\)/', '', $rule['selector']))) === $tag) $covered = true;
        }
        return $covered;
    }

    /**
     * Whether a block renders this font from Global Styles alone, so it needs
     * no preset of its own.
     *
     * @param array<string,true> $tokens The element's tokens (PresetCascade::tagTokens()).
     * @param bool $contextual Whether the block states this font itself, which it does for one that a rule gives it by its place (`.brand h1`).
     */
    public function inheritsFont(string $html, string $value, array $tokens, bool $contextual = false): bool
    {
        if (!preg_match('/^<(h[1-6]|p|div|ul|ol|li|blockquote)\b/i', $html, $match)) return false;
        $tag = strtolower($match[1]);
        $default = $this->fontDefaults[$tag] ?? (str_starts_with($tag, 'h') ? null : ($this->fontDefaults['body'] ?? null));
        // Paragraph utilities keep their declarations in bindStylesheet(),
        // so equality with the root font does not prove inheritance. Retain
        // their block preset, but do not pin containers (groups, lists and
        // quotes): their font participates in the cascade of descendant blocks,
        // not just this text. Heading defaults have their own projection.
        if ('p' === $tag && array() !== $this->fontRules) return false;
        return null !== $default && $this->values->sameFont($value, $default) && !$this->classKeepsFont($tag, $tokens, $contextual);
    }

    /**
     * The heading element's font preset when a heading's own stack renders the
     * same typeface with other fallbacks: no preset holds that stack.
     */
    public function headingTypefaceSlug(string $html, string $value): ?string
    {
        if (!preg_match('/^<(h[1-6])\b/i', $html, $match)) return null;
        $tag = strtolower($match[1]);
        return $this->rendersDefaultTypeface($tag, $value) ? $this->fontDefaultSlugs[$tag] ?? null : null;
    }

    /**
     * Whether a rule on one of the element's classes still states its default
     * font in the published stylesheet, because yieldDefaults() cannot prove
     * that dropping it renders the same. It would hide a Global Styles edit
     * from the element, so the block has to state the font to own it. A
     * descendant rule on the heading level itself (`.brand h1`) names no class
     * to match, so it counts for a font the block has by its place.
     *
     * @param array<string,true> $tokens
     */
    private function classKeepsFont(string $tag, array $tokens, bool $contextual): bool
    {
        $target = isset($this->fontDefaults[$tag]) ? $tag : 'body';
        $heading = 1 === preg_match('/^h[1-6]$/', $tag);
        foreach ($this->fontRules as $rule) {
            $unread = $this->statesUnreadFont($rule);
            if (!$unread && (null === $rule['value'] || $rule['inherits'] || !$this->rendersDefaultFont($target, $rule['value']))) continue;
            $matches = false;
            foreach (self::subjectArms(PresetCascade::subjectCompound($rule['selector'])) as $arm) {
                $classes = self::requiredSubjectClasses($arm);
                $matches = $matches || (array() !== $classes && array() === array_filter($classes, static fn(string $class): bool => !isset($tokens['class:' . $class])));
            }
            if ($contextual && !$matches && $heading && $tag === strtolower(PresetCascade::subjectCompound($rule['selector'])) && $tag !== strtolower(trim($rule['selector']))) {
                // bindStylesheet() yields it as it does the bare heading rule.
                if (!$unread && $rule['unconditional'] && $this->rendersDefaultFont($tag, $rule['value']) && !$this->hasCompetingFont($tag)) continue;
                $matches = true;
            }
            if (!$matches) continue;
            if ($unread) return true;
            if ($this->mayYieldRootFont($rule['selector'], $rule['value']) && (!$this->hasInheritedFontCompetitor() || ($rule['unconditional'] && $this->selectsRootFontWrapper($rule['selector'])))) {
                if ($heading && $this->headingKeepsRootFont($tag, $rule['value'])) return true;
                continue;
            }
            $class = $this->soleClassArm(trim($rule['selector']));
            if ('body' !== $target && $rule['unconditional'] && null !== $class && !$this->hasCompetingFont($tag, $class)) continue;
            return true;
        }
        return false;
    }

    /**
     * Whether a rule sets a resting font bindStylesheet() cannot read: a
     * shorthand held whole in a custom property (`font:var(--title)`), or a
     * family behind a property no root definition settles. Such a rule never
     * yields, whatever font it renders.
     *
     * @param array{selector:string,value:?string,inherits:bool,unconditional:bool,stated:bool} $rule
     */
    private function statesUnreadFont(array $rule): bool
    {
        if (!$rule['stated'] || $rule['inherits'] || !$rule['unconditional']) return false;
        if (null !== $rule['value'] && !str_contains($this->values->resolve($rule['value']), 'var(')) return false;
        return !CssStylesheetTransformer::namesPseudoElement(PresetCascade::subjectCompound($rule['selector']))
            && 1 !== preg_match(self::STATE_SELECTOR, (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', $rule['selector']));
    }

    /**
     * Whether a subject compound only ever selects the document root
     * (`html`, `:root`, `:host`, which no light-DOM element matches) or its
     * editor canvas mirror (`.editor-styles-wrapper`). Such a rule reaches
     * block text only by inheritance through body, never past an element
     * or body font Global Styles states.
     */
    private static function selectsDocumentRoot(string $subject): bool
    {
        return 1 === preg_match('/^(?:html|:root|:host)(?![\w-])|\.editor-styles-wrapper(?![\w-])/i', trim($subject));
    }
}
