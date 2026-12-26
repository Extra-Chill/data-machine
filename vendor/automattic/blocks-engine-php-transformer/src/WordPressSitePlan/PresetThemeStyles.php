<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/** Tracks emitted Global Styles defaults and the author fonts that can compete with them. @internal */
final class PresetThemeStyles
{
    /** Elements whose user-agent style sets their own font-family instead of inheriting it. */
    private const FONT_RESET_TAGS = array('button', 'input', 'select', 'textarea', 'code', 'kbd', 'samp', 'pre');

    /** CSS-wide keywords a link element colour may state instead of a colour. */
    private const CSS_WIDE_KEYWORDS = array('inherit', 'initial', 'revert', 'revert-layer', 'unset');

    /** FONT_RESET_TAGS that block markup always serializes (form controls render server-side). */
    private const OWN_FONT_PHRASING_TAGS = array('code', 'kbd', 'samp', 'pre');

    /** @var array<string,true> Classes that only a page wrapper setting the root font carries, on every document that uses them. */
    private array $rootFontWrapperClasses = array();

    /** Projected font defaults, keyed by the HTML target that inherits them. @var array<string,string> */
    private array $fontDefaults = array();
    /** Preset slugs of the projected font defaults, keyed like $fontDefaults. @var array<string,string> */
    private array $fontDefaultSlugs = array();

    /** @var array<string,string> Concrete body colours owned by the emitted theme. */
    private array $bodyColorDefaults = array();

    /** The emitted link element text colour: a concrete colour or a CSS-wide keyword such as `inherit`. */
    private ?string $linkColorDefault = null;

    /** Author font rules that may compete with a heading default. @var list<array{selector:string,value:?string,inherits:bool,unconditional:bool}> */
    private array $fontRules = array();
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
     */
    public function __construct(private readonly PresetValues $values, private readonly PresetCascade $cascade, array $usageBySource, ?array $markups, private readonly array $raisedRoot = array())
    {
        if (null !== $markups) {
            $this->renderedOwnFontTags = array();
            foreach ($markups as $markup) {
                if (preg_match_all('/<(' . implode('|', self::OWN_FONT_PHRASING_TAGS) . ')\b/i', $markup, $tags)) {
                    foreach ($tags[1] as $tag) $this->renderedOwnFontTags[strtolower($tag)] = true;
                }
            }
            $this->renderedClasses = array('all' => array(), 'headings' => array(), 'heading_lists' => array());
            foreach ($markups as $markup) {
                if (!preg_match_all('/<([a-z][a-z0-9-]*)\b[^>]*?\sclass\s*=\s*("[^"]*"|\'[^\']*\')/i', $markup, $elements, PREG_SET_ORDER)) continue;
                foreach ($elements as [, $tag, $classes]) {
                    $tag = strtolower($tag);
                    $heading = 1 === preg_match('/^h[1-6]$/', $tag);
                    $list = array();
                    foreach (preg_split('/\s+/', trim(html_entity_decode(substr($classes, 1, -1), ENT_QUOTES))) ?: array() as $class) {
                        if ('' === $class) continue;
                        $this->renderedClasses['all'][$class] = true;
                        if ($heading) $this->renderedClasses['headings'][$class] = $list[$class] = true;
                    }
                    if ($heading && array() !== $list) $this->renderedClasses['heading_lists'][] = $list;
                }
            }
        }
        $this->rootFontWrapperClasses = self::rootFontWrapperClasses($usageBySource);
    }

    /** @param list<string> $ancestors */
    public function indexFonts(string $prelude, string $body, array $ancestors): void
    {
        $font = PresetValues::declared(PresetValues::declarationPairs($body), 'font-family');
        $shorthand = PresetValues::declared(PresetValues::declarationPairs($body), 'font');
        if (null !== $font || null !== $shorthand || str_contains($body, '{')) {
            // `font: inherit` (a reset's form controls) passes the
            // parent's font on rather than introducing one.
            $inheritsKeyword = static fn(?string $value): bool => null === $value || in_array(strtolower(trim($value)), array('inherit', 'unset'), true);
            $inherits = !str_contains($body, '{') && $inheritsKeyword($font) && $inheritsKeyword($shorthand);
            $unconditional = array() === array_filter($ancestors, static fn(string $ancestor): bool => 1 !== preg_match('/^@layer(?:\s|$)/', $ancestor));
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                // Unconditional element defaults yield in bindStylesheet().
                if (array() === $ancestors && preg_match('/^(?:body|h[1-6])$/i', trim($selector))) continue;
                $this->fontRules[] = array('selector' => $selector, 'value' => null !== $shorthand || str_contains($body, '{') ? null : $font, 'inherits' => $inherits, 'unconditional' => $unconditional);
            }
        }
    }

    /**
     * Only the theme that will be written may own body paint and inherited
     * font defaults. Before projection, binding conservatively keeps them.
     *
     * @param array<string,mixed> $theme
     */
    public function readThemeDefaults(array $theme): void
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

    /** @param list<string> $sources Source paths of the documents that load the stylesheet. */
    public function yieldDefaults(string $css, CssStylesheetTransformer $transformer, array $sources = array()): string
    {
        $raised = $this->raisedProperties($sources);
        if (array() !== $raised) $css = self::raiseDeclarations($css, $transformer, $raised);
        // Yield unconditional body paint to matching emitted defaults.
        // Split selector arms so a shared utility still owns its font on
        // non-heading targets, including class arms that AuthorStylesheetProjector
        // scoped away from engine roles. Keep that exclusion; :where preserves
        // the original specificity.
        return $transformer->transform($css, function (string $prelude, string $body, array $ancestors) use ($raised): string|array {
            foreach ($ancestors as $ancestor) {
                if (!preg_match('/^@layer(?:\s|$)/', $ancestor)) return $prelude;
            }
            $value = PresetValues::declared(PresetValues::declarationPairs($body), 'font-family');
            if (str_contains($body, '{')) return $prelude;
            if (null === $value && (array() === $this->bodyColorDefaults && null === PresetValues::declared(PresetValues::declarationPairs($body), 'font') || !preg_match('/(?:^|,)\s*(?:body|(?::root\s+)?body\.editor-styles-wrapper)\s*(?:,|$)/', $prelude)) && !$this->hasLinkArm($prelude)) return $prelude;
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
                // rule's sole background declaration and resolves to one colour
                // (CssColor::hex rejects images, gradients and layer lists), so
                // dropping it cannot reset or reveal another background longhand.
                if ('body' === $tag) {
                    $declarations = PresetValues::declarationPairs($kept);
                    $hasReset = null !== PresetValues::declared($declarations, 'all');
                    $backgrounds = count(array_filter($declarations, static fn(array $pair): bool => str_starts_with($pair[0], 'background')));
                    $retained = array_values(array_filter($declarations, function (array $pair) use ($declarations, $hasReset, $backgrounds): bool {
                        [$property, $literal] = $pair;
                        $expected = 'background' === $property && 1 === $backgrounds ? ($this->bodyColorDefaults['background-color'] ?? null) : ($this->bodyColorDefaults[$property] ?? null);
                        if ($hasReset || null === $expected || ('background-color' === $property && null !== PresetValues::declared($declarations, 'background'))) return true;
                        return CssColor::hex($this->values->resolve($literal)) !== CssColor::hex($expected);
                    }));
                    if (count($retained) !== count($declarations)) $kept = PresetValues::declarationText($retained);
                }
                // A bare link rule's colour is the link element default
                // (ThemeJsonProjection states it as `elements.link`). Global
                // Styles prints that element as `a:where(:not(.wp-element-button))`,
                // at the author rule's specificity and before the theme
                // stylesheet, so a retained matching author colour would win
                // over every Global Styles link-colour edit.
                if ($this->isLinkArm($selector)) {
                    $declarations = PresetValues::declarationPairs($kept);
                    if (null === PresetValues::declared($declarations, 'all')) {
                        $retained = array_values(array_filter($declarations, fn(array $pair): bool => 'color' !== $pair[0] || !$this->rendersLinkColorDefault($pair[1])));
                        if (count($retained) !== count($declarations)) $kept = PresetValues::declarationText($retained);
                    }
                }
                // A raised document's own canvas font differs from the default.
                if (isset($this->fontDefaults[$tag]) && !('body' === $tag && array() === $ancestors && isset($raised['body']['font-family']))) {
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($this->expandDefaultFontShorthand($tag, $kept)), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                } elseif (1 === preg_match('/^h[1-6]$/i', $subjectTag = PresetCascade::subjectCompound($selector)) && $this->rendersDefaultFont(strtolower($subjectTag), $rawValue) && !$this->hasCompetingFont(strtolower($subjectTag))) {
                    // A descendant heading rule (`.hero h1`) restating the
                    // heading element font yields it to Global Styles, as
                    // the plain `h1` rule does above.
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($kept), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                } elseif (!str_contains($subject = PresetCascade::subjectCompound($selector), '::') && 1 !== preg_match('/^(?:html|:root|:host)(?![\w-])|\.editor-styles-wrapper(?![\w-])/i', $subject) && !(preg_match(PresetCascade::TYPE_SELECTOR, $subject, $subjectType) && in_array(strtolower($subjectType[1]), self::FONT_RESET_TAGS, true))
                    && $this->rendersDefaultFont('body', $rawValue) && (!$this->hasInheritedFontCompetitor() || $this->selectsRootFontWrapper($selector))) {
                    // The rule restates the root Global Styles font, and no
                    // other author font can sit between its elements and
                    // body: they inherit that font, so the rule yields it
                    // to Global Styles. A page wrapper's own class qualifies
                    // even beside other author fonts: it only selects that
                    // wrapper, which sits directly under body. Targets that would render another
                    // font without it keep it (rootFontKeepers()); a rule
                    // on elements with their own font (`code`, `button`)
                    // is what gives them the root font, so it stays. The
                    // root element's own font stays too: it is what body
                    // inherits where editor-only defaults out-weigh Global
                    // Styles on the canvas body.
                    $keepers = $this->rootFontKeepers($rawValue);
                    $kept = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                    if (array() !== $keepers) {
                        if ('' !== $kept) $rules[] = array('prelude' => $selector, 'body' => $kept);
                        $kept = 'font-family:' . $rawValue;
                        $selector .= ':where(' . implode(',', $keepers) . ')';
                    }
                } elseif (preg_match('/^\.[a-zA-Z_][a-zA-Z0-9_-]*(?::not\(:where\(\.blocks-engine-role-(?:' . implode('|', EngineMarker::ROLE_KINDS) . ')(?:\s*,\s*\.blocks-engine-role-(?:' . implode('|', EngineMarker::ROLE_KINDS) . '))*\)\))?$/', trim($selector))) {
                    $excluded = array();
                    $ownClass = substr((string) strtok(trim($selector), ':'), 1);
                    foreach ($this->fontDefaults as $target => $font) {
                        if ('body' !== $target && $this->rendersDefaultFont($target, $rawValue) && !$this->hasCompetingFont($target, $ownClass)) $excluded[] = $target;
                    }
                    if (array() !== $excluded) {
                        $other = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => 'font-family' !== $pair[0])));
                        if ('' !== $other) $rules[] = array('prelude' => $selector, 'body' => $other);
                        $kept = 'font-family:' . PresetValues::declared(PresetValues::declarationPairs($body), 'font-family');
                        $selector .= ':not(:where(' . implode(',', $excluded) . '))';
                    }
                }
                $rules[] = array('prelude' => $selector, 'body' => $kept);
            }
            return $rules;
        });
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
            foreach ($longhands as $property => $value) $expanded[] = array($property, $value);
        }
        return $expanded === $declarations ? $body : PresetValues::declarationText($expanded);
    }

    /** Whether a selector list has an arm isLinkArm() accepts. */
    private function hasLinkArm(string $prelude): bool
    {
        if (null === $this->linkColorDefault) return false;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if ($this->isLinkArm($selector)) return true;
        return false;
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
            if (preg_match(PresetCascade::TYPE_SELECTOR, $subject, $match) && strtolower($match[1]) !== $tag) continue;
            if (self::selectsDocumentRoot($subject)) continue;
            $tokens = PresetCascade::subjectTokens($rule['selector']);
            if (null === $tokens) continue;
            // Another block's class (`wp-block-navigation-link`,
            // `wp-block-navigation__responsive-container-open`) never selects
            // a core/heading, whose only block class is `wp-block-heading`.
            if (array() !== preg_grep('/^class:wp-block-(?!heading$)[a-z0-9_-]+$/', $tokens['tokens'])) continue;
            if ($this->classNeverOnHeading($subject)) continue;
            // Yielding `$withClass` on headings only changes headings that
            // carry it: a rule needing a class never rendered on such a
            // heading (`.font-serif` on other headings than `.font-heading`'s)
            // renders the same font with or without the yield.
            if (null !== $withClass && $this->classNeverOnHeadingWith($subject, $withClass)) continue;
            if (null !== $rule['value'] && $this->rendersDefaultFont($tag, $rule['value'])) continue;
            if (null !== $rule['value'] && $this->classRendersOwnFont($rule['selector'], $rule['value'])) continue;
            return true;
        }
        return false;
    }

    /**
     * Whether a subject compound requires a class the documents render on
     * some element but never on a heading (`.font-logo` on a brand span). Classes inside functional pseudo-classes (`:not()`, `:is()`)
     * and attribute selectors are not required. A class the markup never shows may still be
     * published later, so it proves nothing.
     */
    private function classNeverOnHeading(string $subject): bool
    {
        if (null === $this->renderedClasses) return false;
        foreach (self::requiredSubjectClasses($subject) as $class) {
            if (isset($this->renderedClasses['all'][$class]) && !isset($this->renderedClasses['headings'][$class])) return true;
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
        if (null === $this->renderedSubjectClasses) {
            $this->renderedSubjectClasses = array();
            foreach ($this->renderedClasses['all'] as $class => $_) $this->renderedSubjectClasses[EngineMarker::subjectClassClass((string) $class)] = (string) $class;
        }
        foreach (self::subjectArms($subject) as $arm) {
            $excluded = false;
            foreach (self::requiredSubjectClasses($arm) as $class) {
                $class = $this->renderedSubjectClasses[$class] ?? $class;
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
     * A subject compound's alternatives: the arms of a leading `:is()` or
     * `:where()` list, each with the compound's remaining conditions, or
     * the compound itself.
     *
     * @return list<string>
     */
    private static function subjectArms(string $subject): array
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
    private static function requiredSubjectClasses(string $subject): array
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
     * Whether a class-only rule selects nothing but page wrappers that set
     * the root font (DesignUsageCollector::pageWrapperFont()): its targets
     * inherit from body, so no other author font can reach them.
     */
    private function selectsRootFontWrapper(string $selector): bool
    {
        if (!preg_match('/^(?:\.[a-zA-Z_][a-zA-Z0-9_-]*)+$/', trim($selector))) return false;
        foreach (explode('.', substr(trim($selector), 1)) as $class) if (isset($this->rootFontWrapperClasses[$class])) return true;
        return false;
    }

    /**
     * Page wrapper classes from every document's usage, less any class a
     * document renders on another element.
     *
     * @param array<string,array<string,mixed>> $usageBySource
     * @return array<string,true>
     */
    private static function rootFontWrapperClasses(array $usageBySource): array
    {
        $wrappers = $used = array();
        foreach ($usageBySource as $usage) {
            $own = array_fill_keys(array_map('strval', ArrayField::array($usage, 'root_font_wrapper_classes')), true);
            $wrappers += $own;
            foreach (ArrayField::array($usage, 'class_styles') as $row) {
                foreach (explode(' ', (string) ($row['classes'] ?? '')) as $class) if ('' !== $class && !isset($own[$class])) $used[$class] = true;
            }
        }
        return array_diff_key($wrappers, $used);
    }

    /**
     * Whether some author font other than the root Global Styles font can
     * reach an element by inheritance. Rules whose subject never holds block
     * text (headings, code, form controls, button links, pseudo-elements),
     * rules restating the root font and `font: inherit` resets cannot; any
     * other font rule, including shorthand, conditional or nested ones,
     * conservatively can.
     */
    private function hasInheritedFontCompetitor(): bool
    {
        return $this->inheritedFontCompetitor ??= $this->findInheritedFontCompetitor();
    }

    private function findInheritedFontCompetitor(): bool
    {
        foreach ($this->fontRules as $rule) {
            if ($rule['inherits'] || (null !== $rule['value'] && $this->rendersDefaultFont('body', $rule['value']))) continue;
            $subject = PresetCascade::subjectCompound($rule['selector']);
            // A button's link holds its label's inline text, never blocks.
            if (str_contains($subject, '::') || 1 === preg_match('/\.wp-block-button__link(?![\w-])/', $subject) || self::selectsDocumentRoot($subject)) continue;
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
            if (!$this->rendersDefaultFont($tag, $value) || $this->hasCompetingFont($tag)) $keepers[] = $tag;
        }
        foreach (self::FONT_RESET_TAGS as $tag) {
            // A phrasing element no document renders cannot carry the rule's classes.
            if (null !== $this->renderedOwnFontTags && in_array($tag, self::OWN_FONT_PHRASING_TAGS, true) && !isset($this->renderedOwnFontTags[$tag])) continue;
            if (!$this->tagRendersRootFont($tag)) $keepers[] = $tag;
        }
        $button = $this->buttonFontDefault;
        if (null !== $button && !in_array(strtolower(trim($button)), array('inherit', 'unset'), true) && !$this->values->sameFont($button, $this->fontDefaults['body'] ?? '')) $keepers[] = '.wp-block-button__link';
        return $keepers;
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
            // `code:not(.weight)`: engine specificity guards still select every element.
            if ($rule['unconditional'] && strtolower(trim((string) preg_replace('/:not\([^()]*\)/', '', $rule['selector']))) === $tag) $covered = true;
        }
        return $covered;
    }

    public function inheritsFont(string $html, string $value): bool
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
        return null !== $default && $this->values->sameFont($value, $default);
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
