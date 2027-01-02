<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * Binds block colour, font size, font family and padding values that match a
 * design-system token to WordPress presets, so editing the token in Global
 * Styles restyles the block.
 *
 * - Text colour becomes `textColor` (`has-text-color has-{slug}-color`).
 * - Background colour becomes `backgroundColor`
 *   (`has-background has-{slug}-background-color`).
 * - Font size becomes `fontSize` (`has-{slug}-font-size`).
 * - Font family becomes `fontFamily` (`has-{slug}-font-family`).
 * - Padding, margin and block gap become `var:preset|spacing|{slug}`.
 * - A link colour control (`style.elements.link.color.text`) becomes
 *   `var:preset|color|{slug}`.
 *
 * A value reaches a block in one of two ways, and both are bound:
 *
 * - Literal: the conversion serialized it as a block style attribute with a
 *   matching inline declaration. The inline declaration is removed (or, for
 *   spacing, rewritten to the preset variable) so the saved markup is what
 *   core's save function produces for the new attributes. A `var()` literal is
 *   resolved through custom properties set once, unconditionally, on the
 *   document root, or else through the value the source rendered for the
 *   block's class list.
 * - Class-driven: the block carries the author's classes and an author rule
 *   for those classes sets the value; the block has no attribute for it. The
 *   source documents record, per class list, what the elements carrying it
 *   rendered (`class_styles` in `blocks-engine/design-usage/v1`). When every
 *   element with that class list rendered the same value and it matches a
 *   token, the preset attribute and its class are added. Padding is added as
 *   an inline preset variable, which is what core saves for it.
 *
 * Fonts equal to a projected root or heading default inherit that default,
 * without a block preset class. Matching source font rules yield on those
 * targets, so changing the Global Styles font reaches them.
 *
 * The author class stays on the block, and so does its projected rule: a
 * utility class usually sets more than the bound property (`text-sm` also
 * sets `line-height`). The preset wins without removing it: core's preset
 * classes are `!important`, and a spacing preset is inline. What could still
 * override a preset is another `!important` rule, which is why binding is
 * refused when one can reach the element and does not already outrank the
 * preset class. One that outranks it (`.booking h3`) wins over the bound
 * value exactly as it won over the inline literal. The projected native-button rules
 * that restate author classes on `.wp-block-button__link` with `!important`
 * step aside for `.has-text-color` and `.has-background` (see
 * AuthorStylesheetProjector and GeneratedBlockStyleProjector), the same way
 * they step aside for an inline value, so they do not block colour binding.
 * Button typography is not bound: core serializes it on the link, where
 * those rules reset `font` for every value that is not inline.
 *
 * Each block is rewritten on its own, from its delimiter and its own opening
 * tag, so the rewrite gives the same result on a whole page and on any
 * fragment that contains the block. It is idempotent: a bound value is no
 * longer a literal and a block that has a preset attribute is not rebound.
 *
 * A value is left alone when binding could change what renders:
 *
 * - the inline declaration is not exactly the attribute value WordPress
 *   serialized (the markup was not produced from these attributes);
 * - re-encoding the delimiter JSON would not reproduce it byte for byte;
 * - a stylesheet declares the property `!important` for a selector whose
 *   subject this block could match, unless the selector excludes the classes
 *   the bound block carries or is more specific than the single-class preset
 *   rule binding adds;
 * - a stylesheet selects on the inline style text (`[style*=…]`) for that
 *   property in a way the rewrite would change;
 * - a `:hover`, `:focus`, `:focus-visible`, `:focus-within` or `:active`
 *   rule sets the property on the block's classes or tags, flat
 *   (`.hover\:bg-x:hover`) or nested (`.hover\:bg-x{&:hover{…}}`). A
 *   button whose literal colour is the `button` element style's token, and
 *   whose state rule the element's `:hover` restates, drops the literal
 *   instead, as does a button painted by a matching bound author class
 *   (rendersThroughElement()). Any other inline literal colour equal to a
 *   token becomes an inline preset variable, which outranks the state
 *   rule exactly as the literal did;
 * - the source renders the property differently under a media condition
 *   (breakpoint or colour scheme), unless every such value matches the same
 *   token;
 * - elements with the block's class list render different values, when
 *   binding a class-driven value or resolving a non-plain literal. A plain
 *   inline colour is block-local evidence, independent of those observations.
 *   A paragraph or heading whose class list differs only between documents
 *   takes the text colour its own document agrees on.
 */
final class PresetBinding
{
    /**
     * Why a text or background colour stays a literal (see refusals()):
     *
     * - `no_matching_token`: an opaque colour no palette token represents;
     * - `alpha`: a translucent colour with no derived palette preset (its
     *   opaque colour is unmatched, or its alpha cannot be restated by
     *   translucentColor()); observed palette tints use ordinary preset
     *   attributes, keeping color-mix() out of inline styles;
     * - `important`: an `!important` rule could reach the element;
     * - `state_variant`: a `:hover`/`:focus` rule changes the property;
     * - `breakpoint_variant`: a media condition gives it another token or a
     *   value an observation cannot record;
     * - `unsupported_block`: the block type has no colour support for it;
     * - `inline_format_unsupported`: an inline element in rich text that
     *   core's text-colour format cannot carry (a link or other format tag,
     *   extra attributes, or an inline background, which core keeps as a
     *   literal);
     * - `inconsistent_source`: elements with the class list render
     *   different values, the links of a navigation render different
     *   colours (so no one `textColor` describes them), or the markup was
     *   not serialized from the block attributes;
     * - `style_selector`: a stylesheet reads the inline style text;
     * - `unresolved_value`: a `var()` that does not resolve to one colour,
     *   a gradient or another value that is not a plain colour;
     * - `background_padding`: a class-driven background would add
     *   `has-background` to a block whose core style pads that class, and
     *   the source does not set the padding the core rule would replace.
     */
    public const REFUSAL_REASONS = array('no_matching_token', 'alpha', 'important', 'state_variant', 'breakpoint_variant', 'unsupported_block', 'inline_format_unsupported', 'inconsistent_source', 'style_selector', 'unresolved_value', 'background_padding');

    /** Rich-text blocks whose inline colours bind to core's text-colour format. */
    private const RICH_TEXT_BLOCKS = array('paragraph', 'heading');

    /** Inline tags that can carry a colour in rich text. */
    private const INLINE_COLOR_TAG = '/<(mark|span|a|strong|em|b|i|small|code|s|u|sub|sup)\b([^>]*)>/i';

    /** Inherited text properties a conversion carrier may hand to the one inline element it wraps. */
    private const INHERITED_TEXT_PROPERTIES = array('font-family', 'font-size', 'font-style', 'font-weight', 'font-variant', 'letter-spacing', 'word-spacing', 'line-height', 'text-transform');

    /** Core's text-colour format background when none is chosen (format-library `transparentValue`). */
    private const INLINE_TRANSPARENT = 'rgba(0, 0, 0, 0)';

    private readonly PresetValues $values;
    private readonly PresetCascade $cascade;
    private readonly PresetThemeStyles $theme;
    private readonly PresetBlockBinding $blocks;
    private readonly PresetStylesheetBinding $stylesheets;
    private readonly PresetBindingTally $tally;
    /** @var array<string,array<string,true>> Every captured device by document. */
    private readonly array $devices;

    /**
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,array<string,mixed>> $usageBySource Design usage keyed by document source path.
     * @param list<string>|null $markups Block markup of every document, when
     *                                   known: tells which phrasing elements with their own font
     *                                   (`code`, `kbd`, ...) the site renders.
     * @param list<string> $bodyClasses Classes the documents put on `<body>`.
     * @param array{devices?:array<string,array<string,true>>,sheets?:array<int,array<string,array<string,true>>>} $deviceSheets PageStylesheets::deviceSheets() for `$assets`.
     */
    public function __construct(private readonly DesignSystem $system, array $assets, array $usageBySource = array(), ?array $markups = null, array $bodyClasses = array(), array $deviceSheets = array())
    {
        $this->tally = new PresetBindingTally();
        $this->values = new PresetValues($system, $usageBySource);
        $this->cascade = new PresetCascade($usageBySource);
        $this->theme = new PresetThemeStyles($this->values, $this->cascade, $usageBySource, $markups, is_array($system->root['raised'] ?? null) ? $system->root['raised'] : array(), $bodyClasses);
        $buttons = new PresetButtonStyles($system, $this->values, $this->cascade);
        $visitor = new CssStylesheetTransformer();
        $this->devices = $deviceSheets['devices'] ?? array();
        foreach ($assets as $index => $asset) {
            // A stylesheet kept by payload reference ships as it is.
            if ('css' === ($asset['kind'] ?? null) && isset($asset['payload_reference'])) $this->theme->keepCanvasPaint();
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $devices = $deviceSheets['sheets'][$index] ?? null;
            $conditional = !in_array(strtolower(trim((string) ($asset['media'] ?? ''))), array('', 'all'), true);
            $printOnly = $conditional && !MediaCondition::targetsScreen((string) $asset['media']);
            $visitor->visitStyleRules($asset['content'], function (string $prelude, string $body, array $ancestors = array()) use ($conditional, $printOnly, $asset, $buttons, $devices): void {
                // A rule that never renders on screen (print or speech
                // media) cannot override a screen preset, so it does not
                // block binding.
                if (!$printOnly && !PresetCascade::offScreen($ancestors)) {
                    $this->cascade->indexRule($prelude, $body);
                    $buttons->indexButtonLink($prelude, $body);
                }
                $this->values->indexVariables($prelude, $body, $conditional && null === $devices ? array_merge($ancestors, array('@media ' . $asset['media'])) : $ancestors, $asset['scopes'] ?? array(array('kind' => 'global')), $devices);
                $this->theme->indexFonts($prelude, $body, $ancestors);
                $this->theme->indexColors($prelude, $body, $ancestors);
                if (!$printOnly) $this->theme->indexCanvasPaint($prelude, $body, $conditional ? array_merge($ancestors, array('@media ' . $asset['media'])) : $ancestors);
                $this->cascade->indexClassColors($prelude, $body, $ancestors);
                if (null !== $devices) $this->cascade->indexDeviceClassColors($prelude, $body, $ancestors, $devices);
            });
        }
        $this->values->finishVariables($this->devices);
        $this->blocks = new PresetBlockBinding($system, $this->values, $this->cascade, $this->theme, $buttons, $this->tally);
        $this->stylesheets = new PresetStylesheetBinding($system, $this->values, $this->cascade, $buttons, $this->tally);
    }

    /**
     * Only the theme that will be written may own body paint and inherited
     * font defaults. Before projection, binding conservatively keeps them.
     *
     * @param array<string,mixed> $theme
     * @param bool $statesLinkColor Whether the written theme has a link colour `$theme` leaves out.
     */
    public function useThemeDefaults(array $theme, bool $statesLinkColor = false): void
    {
        $this->blocks->useProjectedFontDefaults();
        $this->theme->readThemeDefaults($theme, $statesLinkColor);
    }

    /** @param array<int,array<string,mixed>> $assets Every stylesheet of the site, before any is bound. */
    public function indexBodyBackgrounds(array $assets): void
    {
        $this->theme->indexBodyBackgrounds($assets);
    }

    /** Number of values bound to presets so far. */
    public function boundCount(): int
    {
        return $this->tally->bound;
    }

    /**
     * Colour values left as literals in block documents, by reason (every
     * key of REFUSAL_REASONS is present). The documents are bound again,
     * which changes nothing in bound markup since binding is idempotent, so
     * what is counted is exactly what binding refused. Navigation entities
     * are passed as their inner markup, as their links render.
     *
     * @param list<string> $markups
     * @param list<string> $navigationMarkups Inner block markup of each navigation entity.
     * @return array<string,int>
     */
    public function refusals(array $markups, array $navigationMarkups = array()): array
    {
        $bound = $this->tally->bound;
        $this->tally->refusals = array_fill_keys(self::REFUSAL_REASONS, 0);
        foreach ($markups as $markup) $this->bind($markup);
        foreach ($navigationMarkups as $markup) $this->navigationSlug($markup, array());
        $refusals = $this->tally->refusals;
        $this->tally->refusals = null;
        $this->tally->bound = $bound;
        return $refusals;
    }

    /** Bind the block markup of the document at `$source` (rem lengths resolve at its root). */
    public function bind(string $markup, ?string $source = null): string
    {
        if (!str_contains($markup, '<!-- wp:')) return $markup;
        $this->values->selectRoot(null === $source ? array() : array($source));
        $this->cascade->selectDocument($source);
        try {
            return $this->bindMarkup($markup);
        } finally {
            $this->values->selectRoot();
            $this->cascade->selectDocument(null);
        }
    }

    /**
     * Bind a parsed block tree a provider renders in place of page content
     * (a form fallback's `readable_blocks`). The provider serializes these
     * blocks itself, so they never pass through the page markup binding.
     * Colours bind as in page markup, and an inline font family can reference
     * a preset holding the same stack without changing the cascade. Only the
     * attributes and opening element change, not the block's contents. Other
     * typography, spacing and borders stay as compiled, owned by the provider.
     * Link blocks and a form control's subtree stay as compiled: the provider
     * rebuilds the control from its own facts.
     *
     * @param array<int|string,mixed> $blocks
     * @return array<int|string,mixed>
     */
    public function bindBlockTree(array $blocks, ?string $source = null): array
    {
        $this->values->selectRoot(null === $source ? array() : array($source));
        $this->cascade->selectDocument($source);
        try {
            return $this->bindTree($blocks);
        } finally {
            $this->values->selectRoot();
            $this->cascade->selectDocument(null);
        }
    }

    /**
     * @param array<int|string,mixed> $blocks
     * @return array<int|string,mixed>
     */
    private function bindTree(array $blocks): array
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block) || !is_string($block['blockName'] ?? null) || isset($block['form_control_index'])) continue;
            if (is_array($block['innerBlocks'] ?? null)) $block['innerBlocks'] = $this->bindTree($block['innerBlocks']);
            $blocks[$index] = $this->boundTreeBlock($block);
        }
        return $blocks;
    }

    /**
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    private function boundTreeBlock(array $block): array
    {
        // Page binding reads core blocks only: their delimiters carry no namespace.
        if (1 !== preg_match('~^core/([\w-]+)$~', (string) $block['blockName'], $match)) return $block;
        $name = $match[1];
        // A link block's look is the theme button's: binding its colours
        // alone would split the look the page binding keeps whole.
        if (in_array($name, PresetBlockBinding::LINK_BLOCKS, true)) return $block;
        $head = $block['innerContent'][0] ?? null;
        if (!is_string($head) || !is_array($block['attrs'] ?? null) || array() === $block['attrs']) return $block;
        $json = BlockAttributes::encode($block['attrs']);
        $opening = '<!-- wp:' . $name . ' ' . $json . ' -->';
        $bound = $this->blocks->bindBlock($name, $json, $opening . $head, strlen($opening), true);
        if (null === $bound) return $block;
        [$delimiter, $tagStart, $tagEnd, $tag] = $bound;
        $attrs = array();
        if (1 === preg_match('~^<!-- wp:\S+ (\{.*\}) -->$~s', $delimiter, $encoded)) {
            $attrs = json_decode($encoded[1], true);
            if (!is_array($attrs)) return $block;
        }
        $between = substr($head, 0, $tagStart - strlen($opening));
        $newHead = $between . $tag . substr($head, $tagEnd - strlen($opening));
        $block['attrs'] = $attrs;
        $block['innerContent'][0] = $newHead;
        if (is_string($block['innerHTML'] ?? null) && str_starts_with($block['innerHTML'], $head)) {
            $block['innerHTML'] = $newHead . substr($block['innerHTML'], strlen($head));
        }
        return $block;
    }

    private function bindMarkup(string $markup): string
    {
        $markup = $this->bindNavigations($markup);
        $markup = $this->bindSiteTitles($markup);
        $markup = $this->bindSocialIconColors($markup);
        $pattern = '/<!-- wp:([\w-]+) (\{.*?\}) (\/)?-->/s';
        $result = '';
        $offset = 0;
        while (1 === preg_match($pattern, $markup, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $result .= substr($markup, $offset, $start - $offset);
            $offset = $end;
            if (isset($match[3]) && '/' === $match[3][0]) {
                $result .= $match[0][0];
                continue;
            }
            $rewritten = $this->blocks->bindBlock($match[1][0], $match[2][0], $markup, $end);
            if (null === $rewritten) {
                $result .= $match[0][0];
                continue;
            }
            [$delimiter, $tagStart, $tagEnd, $tag] = $rewritten;
            $between = substr($markup, $end, $tagStart - $end);
            if ('button' === $match[1][0] && null !== ($slug = $this->system->buttonVariationSlug()) && str_contains($delimiter, 'is-style-' . $slug)) {
                $between = (string) preg_replace('/\bclass="/', 'class="is-style-' . $slug . ' ', $between, 1);
            }
            $result .= $delimiter . $between . $tag;
            $offset = $tagEnd;
        }
        $result = $this->bindInlineColors($result . substr($markup, $offset));
        if (null !== $this->tally->refusals) $this->refuseUnsupportedBlocks($result);
        return $result;
    }

    /**
     * A navigation whose links all render one token colour through their
     * author classes carries it as `textColor`: core's navigation-link has
     * no colour support, and its links take the navigation's colour. The
     * links keep the engine's per-link colour rules (which win over an
     * inherited colour), so nothing a reader sees changes; the attribute
     * names the colour in the editor and paints what inherits it in the
     * menu. A link that inherits its colour, a submenu or any other inner
     * block leaves the navigation alone, since the attribute would restyle
     * it.
     */
    private function bindNavigations(string $markup): string
    {
        if (!str_contains($markup, '<!-- wp:navigation ')) return $markup;
        $markup = (string) preg_replace_callback('/<!-- wp:navigation (\{(?:(?!-->).)*\}) (\/?-->)/s', function (array $match): string {
            $attributes = $this->navigationFontSize($match[1]);
            $json = null === $attributes ? $match[1] : BlockAttributes::encode($attributes);
            $attributes = $this->navigationColors($json) ?? $attributes;
            return null === $attributes ? $match[0] : '<!-- wp:navigation ' . BlockAttributes::encode($attributes) . ' ' . $match[2];
        }, $markup);
        return (string) preg_replace_callback('/<!-- wp:navigation (\{(?:(?!-->).)*\}) -->(.*?)<!-- \/wp:navigation -->/s', function (array $match): string {
            $attributes = json_decode($match[1], false);
            if (!$attributes instanceof \stdClass || BlockAttributes::encode($attributes) !== $match[1] || isset($attributes->textColor) || isset($attributes->customTextColor) || isset($attributes->style->color->text)) return $match[0];
            $classes = is_string($attributes->className ?? null) ? $attributes->className : '';
            $slug = $this->navigationSlug($match[2], $this->cascade->tagTokens('<nav>', $classes));
            if (null === $slug) return $match[0];
            $attributes->textColor = $slug;
            ++$this->tally->bound;
            return '<!-- wp:navigation ' . BlockAttributes::encode($attributes) . ' -->' . $match[2] . '<!-- /wp:navigation -->';
        }, $markup);
    }

    /**
     * Core renders a site title from its attributes alone (the block is
     * self-closing), so a palette colour carried as a literal binds there:
     * as `textColor`/`backgroundColor` where the `!important` preset class
     * would not change the cascade (safe()), otherwise as the preset
     * reference, which core renders as the same inline declaration now
     * following the token (so state rules cascade over it as over the literal). Only exact palette values bind. Shell extraction
     * promotes shared wordmarks after page binding, so header parts call this
     * directly.
     */
    public function bindSiteTitles(string $markup): string
    {
        if (!str_contains($markup, '<!-- wp:site-title ')) return $markup;
        return (string) preg_replace_callback('/<!-- wp:site-title (\{(?:(?!-->).)*\}) \/-->/s', function (array $match): string {
            $attributes = json_decode($match[1], false);
            $color = $attributes instanceof \stdClass ? ($attributes->style->color ?? null) : null;
            if (!$color instanceof \stdClass || BlockAttributes::encode($attributes) !== $match[1]) return $match[0];
            $classes = 'wp-block-site-title ' . (is_string($attributes->className ?? null) ? $attributes->className : '');
            $changed = false;
            $reason = null;
            foreach (array('text' => array('textColor', 'color', 'has-text-color', 'has-%s-color'), 'background' => array('backgroundColor', 'background-color', 'has-background', 'has-%s-background-color')) as $key => [$preset, $property, $marker, $class]) {
                $literal = $color->$key ?? null;
                if (isset($attributes->$preset) || !is_string($literal) || str_starts_with($literal, 'var')) continue;
                $slug = $this->values->matchValuePresetSlug('color', $literal);
                if (null === $slug) continue;
                $tokens = $this->cascade->tagTokens('<p>', $classes);
                if ($this->cascade->safe($property, $tokens, array($marker, sprintf($class, $slug)))) {
                    unset($color->$key);
                    $attributes->$preset = $slug;
                } elseif ($this->cascade->safe($property, $tokens, array(), true, false, $reason, true)) {
                    $color->$key = 'var:preset|color|' . $slug;
                } else {
                    continue;
                }
                ++$this->tally->bound;
                $changed = true;
            }
            if (!$changed) return $match[0];
            PresetMarkup::prune($attributes);
            return '<!-- wp:site-title ' . BlockAttributes::encode($attributes) . ' /-->';
        }, $markup);
    }

    /**
     * Core paints social icons with an inline copy of the chosen colour, and
     * only the preset class beside it follows the palette. A literal palette
     * colour therefore names its preset, as the editor's colour picker saves
     * it, where the `!important` class would not change the cascade of any of
     * the row's links (safe()). Only exact palette values bind.
     */
    private function bindSocialIconColors(string $markup): string
    {
        if (!str_contains($markup, 'customIcon')) return $markup;
        return (string) preg_replace_callback('/<!-- wp:social-links (\{(?:(?!-->).)*\}) -->(.*?)<!-- \/wp:social-links -->/s', function (array $match): string {
            $attributes = json_decode($match[1], false);
            if (!$attributes instanceof \stdClass || BlockAttributes::encode($attributes) !== $match[1]) return $match[0];
            preg_match_all('/<!-- wp:social-link (\{(?:(?!-->).)*\}) \/-->/s', $match[2], $links);
            $changed = false;
            foreach (array('customIconColor' => array('iconColor', 'iconColorValue', 'color', 'has-%s-color'), 'customIconBackgroundColor' => array('iconBackgroundColor', 'iconBackgroundColorValue', 'background-color', 'has-%s-background-color')) as $custom => [$preset, $value, $property, $class]) {
                if (isset($attributes->$preset) || !is_string($attributes->$custom ?? null) || $attributes->$custom !== ($attributes->$value ?? null)) continue;
                $slug = $this->system->colorSlug($attributes->$custom);
                if (null === $slug) continue;
                foreach ($links[1] as $json) {
                    $link = json_decode($json, true);
                    $classes = 'wp-social-link wp-social-link-' . ($link['service'] ?? '') . ' wp-block-social-link ' . ($link['className'] ?? '');
                    if (!$this->cascade->safe($property, $this->cascade->tagTokens('<li>', $classes), array(sprintf($class, $slug)))) continue 2;
                }
                unset($attributes->$custom);
                $attributes->$preset = $slug;
                ++$this->tally->bound;
                $changed = true;
            }
            return $changed ? '<!-- wp:social-links ' . BlockAttributes::encode($attributes) . substr($match[0], strlen('<!-- wp:social-links ' . $match[1])) : $match[0];
        }, $markup);
    }

    /**
     * Core renders overlay paint, and the text colour a navigation owns for
     * its links, from attributes, including on ref navigations; there is no
     * saved wrapper or inline style to rewrite. Bind only exact palette
     * values, never a nearest shade, and leave existing presets alone.
     */
    private function navigationColors(string $json): ?\stdClass
    {
        $attributes = json_decode($json, false);
        if (!$attributes instanceof \stdClass || BlockAttributes::encode($attributes) !== $json) return null;
        $changed = false;
        foreach (array('customTextColor' => 'textColor', 'customOverlayBackgroundColor' => 'overlayBackgroundColor', 'customOverlayTextColor' => 'overlayTextColor') as $custom => $preset) {
            if (isset($attributes->$preset) || !is_string($attributes->$custom ?? null)) continue;
            $slug = $this->system->colorSlug($attributes->$custom);
            if (null === $slug) continue;
            unset($attributes->$custom);
            $attributes->$preset = $slug;
            ++$this->tally->bound;
            $changed = true;
        }
        return $changed ? $attributes : null;
    }

    /**
     * The navigation's attributes with its literal `style.typography.fontSize`
     * bound to the exact font-size preset, or null when there is none to
     * bind. Core renders a navigation's typography from its attributes alone
     * (the block has no saved wrapper markup, open or as a `ref`), and turns
     * a `var:preset|font-size|…` reference into the `!important`
     * `has-{slug}-font-size` class. So the preset is bound as `fontSize` only
     * where that class would not change the cascade (safe()); otherwise the
     * literal becomes the preset's CSS variable, which core keeps as the same
     * inline declaration, now following the token.
     */
    private function navigationFontSize(string $json): ?\stdClass
    {
        $attributes = json_decode($json, false);
        if (!$attributes instanceof \stdClass || BlockAttributes::encode($attributes) !== $json || isset($attributes->fontSize)) return null;
        $typography = $attributes->style->typography ?? null;
        $literal = $typography instanceof \stdClass ? ($typography->fontSize ?? null) : null;
        if (!is_string($literal) || str_starts_with($literal, 'var')) return null;
        $slug = null;
        foreach ($this->system->fontSizes as $preset) if (0 === $preset['weight'] && $preset['size'] === $literal) $slug = $preset['slug'];
        $slug ??= $this->values->exactFontSizeSlug($this->values->keywordFontSize($this->values->resolve($literal)));
        if (null === $slug) return null;
        $tokens = $this->cascade->tagTokens('<nav>', is_string($attributes->className ?? null) ? $attributes->className : '');
        if ($this->cascade->safe('font-size', $tokens, array('has-' . $slug . '-font-size'))) {
            unset($typography->fontSize);
            $attributes->fontSize = $slug;
            PresetMarkup::prune($attributes);
        } elseif ($this->cascade->safe('font-size', $tokens, array(), true, false, $reason, true)) {
            $typography->fontSize = 'var(--wp--preset--font-size--' . $slug . ')';
        } else {
            return null;
        }
        ++$this->tally->bound;
        return $attributes;
    }

    /**
     * The token every link of a navigation renders, or null. Links that do
     * not render one are refusals (see refusals()).
     *
     * @param array<string,true> $tokens The navigation element's tokens; empty to only count refusals.
     */
    private function navigationSlug(string $inner, array $tokens): ?string
    {
        if (!preg_match_all('/<!-- wp:([a-z0-9\/-]+)(?: (\{(?:(?!-->).)*\}))? \/?-->/s', $inner, $blocks, PREG_SET_ORDER)) return null;
        $links = $reasons = array();
        $supported = true;
        foreach ($blocks as $block) {
            $name = (string) preg_replace('/^core\//', '', $block[1]);
            $supported = $supported && 'navigation-link' === $name;
            if (!in_array($name, array('navigation-link', 'navigation-submenu'), true)) continue;
            // The author's link classes ride on the item, or on the anchor
            // the item renders (`blocksEngineNavigationAnchor`).
            $attributes = json_decode($block[2] ?? '', true);
            $classes = (ArrayField::string($attributes, 'className')) . ' ' . (is_string($attributes['metadata']['blocksEngineNavigationAnchor']['className'] ?? null) ? $attributes['metadata']['blocksEngineNavigationAnchor']['className'] : '');
            $observation = $this->cascade->classStyles[PresetCascade::authoredClassKey($classes)]['color'] ?? null;
            $slug = $this->values->matchBindingPresetSlug('color', null, $observation, $reason);
            $links[] = $slug;
            $reasons[] = $reason;
        }
        $slugs = array_unique(array_filter($links, static fn(?string $slug): bool => null !== $slug));
        $bindable = $supported && array() !== $links && !in_array(null, $links, true) && 1 === count($slugs);
        $slug = $bindable ? (string) reset($slugs) : null;
        if (null !== $slug && array() !== $tokens && !$this->cascade->safe('color', $tokens, array('has-text-color', 'has-' . $slug . '-color'), false, false, $reason)) {
            $reasons = array_fill(0, count($links), $reason);
            $slug = null;
        }
        if (null !== $slug) return $slug;
        foreach ($links as $index => $linkSlug) {
            $reason = $reasons[$index] ?? null;
            if (null !== $linkSlug && null === $reason) $reason = $supported ? 'inconsistent_source' : 'unsupported_block';
            $this->tally->refuse($reason);
        }
        return null;
    }

    /**
     * Binds inline colours in paragraph, heading and button label rich text to core's
     * text-colour format: a `<mark>` (or a `<span>`, which becomes one)
     * whose colour is a token turns into
     * `<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-{slug}-color …">`,
     * what the format saves, and its literal colour is removed. The text,
     * the author's classes and other declarations stay. Core keeps an
     * inline background as a literal (it has no preset class for it), so
     * an inline background is kept and counted as a refusal.
     *
     * The format replaces the element that renders the colour; it never
     * wraps it. The conversion carries an author-styled inline element as a
     * marker `<mark>` (`--blocks-engine-richtext-marker`) whose style
     * restates what the element inherits, so an authored inline element
     * that is the whole content of such a carrier would otherwise be bound
     * twice: the carrier to the inherited colour, which renders nowhere,
     * and the element to its own. The carrier's other declarations move
     * onto the element (see collapsedCarrier()) and only the element is
     * bound, to the token it renders. When that colour is not a token,
     * both stay as they are and the element counts as one refusal.
     *
     * The format is skipped when an element has attributes other than `class`,
     * `style` and `role="none"`, when its colour is not an opaque token,
     * when an `!important`, state or style-text rule could reach it, when a
     * rule paints its background, which the format would hide, or,
     * for a `<span>`, when an author rule selects `mark` elements. Matching
     * literals on retained elements can still bind in place (bindInlineLiterals()).
     */
    private function bindInlineColors(string $markup): string
    {
        if (!str_contains($markup, ' style="')) return $markup;
        // A button's label is the RichText inside its link; the link's own style belongs to the block's attributes.
        $markup = (string) preg_replace_callback('/(<(a|button)\b[^>]*\bwp-block-button__link\b[^>]*>)(.*?)(<\/\2>)/s', fn(array $match): string => $match[1] . $this->bindInlineContent($match[3]) . $match[4], $markup);
        if (!preg_match('/<!-- wp:(?:' . implode('|', self::RICH_TEXT_BLOCKS) . ')\b/', $markup)) return $markup;
        $pattern = '/(<!-- wp:(' . implode('|', self::RICH_TEXT_BLOCKS) . ')(?: \{(?:(?!-->).)*\})? -->)(.*?)(<!-- \/wp:\2 -->)/s';
        return (string) preg_replace_callback($pattern, fn(array $match): string => $match[1] . $this->bindInlineLiterals($this->bindInlineContent($match[3])) . $match[4], $markup);
    }

    /**
     * Inline elements that cannot use core's colour format keep their tag and
     * attributes. Changing only a declaration's value to its preset variable
     * preserves specificity, importance and state overrides. Font families
     * have no rich-text preset format and always bind this way.
     */
    private function bindInlineLiterals(string $html): string
    {
        return (string) preg_replace_callback(self::INLINE_COLOR_TAG, function (array $tag): string {
            $values = PresetMarkup::tagAttributes($tag[2]);
            if (null === $values || !isset($values['style'])) return $tag[0];
            $declarations = PresetValues::declarationPairs($values['style']);
            $tokens = $this->cascade->tagTokens('<' . strtolower($tag[1]) . '>', $values['class'] ?? '');
            $changed = false;
            foreach ($declarations as &$declaration) {
                [$property, $value] = $declaration;
                if (!in_array($property, array('color', 'font-family'), true)) continue;
                // A colour may read the author's custom property; a value that
                // already reads a preset is bound.
                if (str_contains($value, 'color' === $property ? 'var(--wp--' : 'var(')) continue;
                if ('color' === $property && $this->cascade->colorVariesByDevice($tokens, $this->devices)) continue;
                $slug = $this->values->matchBindingPresetSlug($property, $value, null);
                $derived = null === $slug && 'color' === $property ? $this->system->derivedColorSlug($this->values->resolve($value)) : null;
                if ((null === $slug && null === $derived) || !$this->cascade->safe($property, $tokens, array(), true, false, $reason, true)) continue;
                $declaration[1] = null === $slug ? 'var(--wp--custom--color--' . $derived . ')' : 'var(--wp--preset--' . $property . '--' . $slug . ')';
                $changed = true;
                ++$this->tally->bound;
            }
            unset($declaration);
            return $changed ? PresetMarkup::withAttribute($tag[0], 'style', PresetValues::declarationText($declarations)) : $tag[0];
        }, $html);
    }

    private function bindInlineContent(string $html): string
    {
        if (!preg_match_all(self::INLINE_COLOR_TAG, $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $html;
        $edits = array();
        $skipUntil = 0;
        foreach ($tags as $tag) {
            if ($tag[0][1] < $skipUntil) continue;
            $carried = $this->collapsedCarrier($html, $tag[0][1], strlen($tag[0][0]));
            if (null !== $carried) {
                [$end, $name, $values, $inner, $contentStart] = $carried;
                $skipUntil = $end;
                if (null !== self::paintedBackground(PresetValues::declarationPairs((string) ($values['style'] ?? '')))) $this->tally->refuse('inline_format_unsupported');
                $bound = $this->inlineFormat($name, $values, $html, $contentStart, $reason);
                if (null === $bound) {
                    $this->tally->refuse($reason);
                    continue;
                }
                $edits[$tag[0][1]] = array($end - $tag[0][1], $bound[0] . $inner . '</mark>');
                continue;
            }
            $name = strtolower($tag[1][0]);
            $attributes = PresetMarkup::tagAttributes($tag[2][0]);
            $values = $attributes ?? array();
            $declarations = PresetValues::declarationPairs((string) ($values['style'] ?? ''));
            $color = PresetValues::declared($declarations, 'color');
            $background = self::paintedBackground($declarations);
            if (!PresetValues::paints($color)) {
                if (null !== $background) $this->tally->refuse('inline_format_unsupported');
                continue;
            }
            $classes = preg_split('/\s+/', trim((string) ($values['class'] ?? ''))) ?: array();
            if (in_array('has-inline-color', $classes, true) && !str_contains($values['style'], '--blocks-engine-richtext-marker:') && !self::isEmptyMark($html, $name, $tag[0][1] + strlen($tag[0][0]))) continue;
            $close = null !== $attributes && 'span' === $name ? self::closingTag($html, 'span', $tag[0][1] + strlen($tag[0][0])) : null;
            $bound = null === $attributes ? null : $this->inlineFormat($name, $values, $html, $tag[0][1] + strlen($tag[0][0]), $reason);
            if (null !== $background) $this->tally->refuse('inline_format_unsupported');
            if (null === $bound) {
                $replacement = $this->bindInlineLiterals($tag[0][0]);
                if (!str_contains($replacement, 'color:var(--wp--preset--color--')) $this->tally->refuse($reason ?? 'inline_format_unsupported');
                if ($tag[0][0] !== $replacement) $edits[$tag[0][1]] = array(strlen($tag[0][0]), $replacement);
                continue;
            }
            $edits[$tag[0][1]] = array(strlen($tag[0][0]), $bound[0]);
            if (null !== $close) $edits[$close[0]] = array($close[1], '</mark>');
        }
        krsort($edits);
        foreach ($edits as $offset => [$length, $replacement]) $html = substr_replace($html, $replacement, $offset, $length);
        return $html;
    }

    /**
     * The text-colour format opening tag for an inline element whose colour
     * is a token, or null with the reason it is not bound. `$html` and
     * `$after` locate the element's content, for a `<span>`'s closing tag.
     *
     * @param array<string,string> $values The element's attributes.
     * @return array{0:string}|null
     */
    private function inlineFormat(string $name, array $values, string $html, int $after, ?string &$reason = null): ?array
    {
        $reason = 'inline_format_unsupported';
        $declarations = PresetValues::declarationPairs((string) ($values['style'] ?? ''));
        $color = PresetValues::declared($declarations, 'color');
        $background = self::paintedBackground($declarations);
        $classes = preg_split('/\s+/', trim((string) ($values['class'] ?? ''))) ?: array();
        $carrier = in_array($name, array('mark', 'span'), true)
            && array() === array_diff(array_keys($values), array('class', 'style', 'role'))
            && 'none' === ($values['role'] ?? 'none')
            && !CssBackgroundShorthand::paints(PresetValues::declared($declarations, 'background') ?? '');
        if (!$carrier || null === $color || ('span' === $name && (null === self::closingTag($html, 'span', $after) || $this->cascade->selectsMarks()))) return null;
        $slug = $this->values->matchBindingPresetSlug('color', $color, null, $reason);
        $tokens = $this->cascade->tagTokens('<mark>', implode(' ', $classes)) + $this->cascade->tagTokens('<' . $name . '>', '');
        if (null !== $slug && $this->cascade->colorVariesByDevice($tokens, $this->devices)) {
            $reason = 'breakpoint_variant';
            return null;
        }
        // The format saves a transparent background, which would hide a class's own.
        if (null === PresetValues::declared($declarations, 'background-color') && null === PresetValues::declared($declarations, 'background')
            && $this->cascade->paintsBackground($this->cascade->tagTokens('<' . $name . '>', implode(' ', $classes)))) return null;
        $added = null === $slug ? array() : array('has-inline-color', 'has-' . $slug . '-color');
        if (null === $slug || !$this->cascade->safe('color', $tokens, $added, false, false, $reason)) return null;
        $kept = array_values(array_filter($declarations, static fn(array $declaration): bool => !in_array($declaration[0], array('color', 'background-color'), true)));
        $style = 'background-color:' . ($background ?? self::INLINE_TRANSPARENT) . (array() === $kept ? '' : ';' . PresetValues::declarationText($kept));
        $class = implode(' ', array_values(array_unique(array_filter(array_merge($added, $classes), static fn(string $class): bool => '' !== $class))));
        ++$this->tally->bound;
        $reason = null;
        return array('<mark style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '" class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' . (isset($values['role']) ? ' role="none"' : '') . '>');
    }

    /**
     * A conversion carrier (a `<mark>` whose style holds the
     * `--blocks-engine-richtext-marker` of an author-styled inline element)
     * whose whole content is one authored `<mark>` or `<span>` that sets its
     * own inline colour. The carrier's colour renders nowhere, so the two
     * are one element: the authored element, with the carrier's other
     * declarations (its marker and inherited text properties) and its role
     * and subject classes added. A carrier that paints a background, has
     * other classes or declares a property that is not inherited text
     * styling, or an element that has its own marker or redeclares one of
     * the carrier's properties, is not collapsed.
     *
     * @return array{0:int,1:string,2:array<string,string>,3:string,4:int}|null End offset of the carrier, the element's tag name and merged attributes, its content and where that starts.
     */
    private function collapsedCarrier(string $html, int $offset, int $length): ?array
    {
        if (1 !== preg_match('/\G<mark\b([^>]*)>/i', $html, $outer, 0, $offset)) return null;
        $outerValues = PresetMarkup::tagAttributes($outer[1]);
        if (null === $outerValues || array() !== array_diff(array_keys($outerValues), array('style', 'class')) || !str_contains((string) ($outerValues['style'] ?? ''), '--blocks-engine-richtext-marker:')) return null;
        // The carrier's role and subject classes go with its marker.
        $carrierClasses = array_values(array_filter(preg_split('/\s+/', trim((string) ($outerValues['class'] ?? ''))) ?: array(), static fn(string $class): bool => '' !== $class));
        foreach ($carrierClasses as $class) {
            if ('blocks-engine-role-richtext' !== $class && 'blocks-engine-subject' !== $class && !str_starts_with($class, 'blocks-engine-subject-')) return null;
        }
        if (1 !== preg_match('/\G<(mark|span)\b([^>]*)>/i', $html, $inner, 0, $offset + $length)) return null;
        $name = strtolower($inner[1]);
        $values = PresetMarkup::tagAttributes($inner[2]);
        $contentStart = $offset + $length + strlen($inner[0]);
        $innerClose = self::closingTag($html, $name, $contentStart);
        $outerClose = self::closingTag($html, 'mark', $offset + $length);
        if (null === $values || null === $innerClose || null === $outerClose || $innerClose[0] + $innerClose[1] !== $outerClose[0]) return null;
        $declarations = PresetValues::declarationPairs((string) ($values['style'] ?? ''));
        if (!PresetValues::paints(PresetValues::declared($declarations, 'color')) || str_contains((string) ($values['style'] ?? ''), '--blocks-engine-richtext-marker:')) return null;
        $own = array_flip(array_column($declarations, 0));
        $moved = array();
        foreach (PresetValues::declarationPairs($outerValues['style']) as [$property, $value]) {
            if ('color' === $property || (in_array($property, array('background', 'background-color'), true) && !CssBackgroundShorthand::paints($value))) continue;
            if (isset($own[$property]) || (!str_starts_with($property, '--') && !in_array($property, self::INHERITED_TEXT_PROPERTIES, true))) return null;
            $moved[] = array($property, $value);
        }
        $values['style'] = PresetValues::declarationText(array_merge($declarations, $moved));
        if (array() !== $carrierClasses) $values['class'] = trim((string) ($values['class'] ?? '') . ' ' . implode(' ', $carrierClasses));
        return array($outerClose[0] + $outerClose[1], $name, $values, substr($html, $contentStart, $innerClose[0] - $contentStart), $contentStart);
    }

    /** @param list<array{0:string,1:string}> $declarations An inline background colour that paints, or null. */
    private static function paintedBackground(array $declarations): ?string
    {
        $background = PresetValues::declared($declarations, 'background-color') ?? PresetValues::declared($declarations, 'background');
        return null !== $background && CssBackgroundShorthand::paints($background) ? $background : null;
    }

    /**
     * Literal colours on blocks binding cannot inspect: a namespaced
     * custom block, or a self-closing block without a serialized style tag.
     */
    private function refuseUnsupportedBlocks(string $markup): void
    {
        if (!preg_match_all('/<!-- wp:([a-z0-9\/-]+) (\{(?:(?!-->).)*\}) (\/)?-->/s', $markup, $blocks, PREG_SET_ORDER)) return;
        foreach ($blocks as $block) {
            $name = (string) preg_replace('/^core\//', '', $block[1]);
            if ('/' !== ($block[3] ?? '') && 1 === preg_match('/^[\w-]+$/', $name)) continue;
            $attributes = json_decode($block[2], true);
            foreach (array('text', 'background') as $key) {
                $literal = is_array($attributes) ? ($attributes['style']['color'][$key] ?? null) : null;
                if (is_string($literal) && !str_starts_with($literal, 'var:') && PresetValues::paints($literal)) $this->tally->refuse('unsupported_block');
            }
        }
    }

    /**
     * The conversion gives a text-less decoration mark `has-inline-color` so
     * RichText keeps it. That class alone does not mean the mark is already
     * in core's format, so its colour still binds like any other carrier.
     */
    private static function isEmptyMark(string $html, string $name, int $after): bool
    {
        if ('mark' !== $name) return false;
        $close = self::closingTag($html, 'mark', $after);
        return null !== $close && '' === trim(strip_tags(substr($html, $after, $close[0] - $after)));
    }

    /** @return array{0:int,1:int}|null Offset and length of the tag that closes an element opened before `$from`. */
    private static function closingTag(string $html, string $name, int $from): ?array
    {
        $depth = 1;
        if (!preg_match_all('/<(\/?)' . $name . '\b[^>]*>/i', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $from)) return null;
        foreach ($matches as $match) {
            $depth += '/' === $match[1][0] ? -1 : 1;
            if (0 === $depth) return array($match[0][1], strlen($match[0][0]));
        }
        return null;
    }

    /**
     * Binds the values a stylesheet sets that equal a design-system token to
     * the token's preset variable, keeping the literal as the fallback:
     * `color:#93a8ce` becomes
     * `color:var(--wp--preset--color--accent-1,#93a8ce)`.
     *
     * This reaches what block attributes cannot: links inside text,
     * navigation items, interaction states, and author classes whose value
     * the block does not carry. The declaration keeps its selector, its
     * place in the cascade and its `!important`, so the only thing that
     * changes is where the value comes from: it renders the token's value,
     * which is the literal itself, until a site owner edits the token in
     * Global Styles.
     *
     * - A colour (`color`, `background-color`, a lone-colour `background`,
     *   or a custom property whose whole value is a colour) binds when it is
     *   a token's exact colour. Compound custom properties and backgrounds
     *   also bind literal colour tokens, including gradient stops.
     *   A `var()` in a whole colour must resolve the same way as
     *   for a block literal, or have unanimous class-list rendering evidence
     *   for a class-only selector when global resolution is impossible.
     * - A literal near shade the palette omits (DesignSystem::nearShadeColor())
     *   keeps its literal, and a feature-queried copy of the rule right after
     *   it restates the shade relative to its family's representative:
     *   `.band{background:#f7f7f4}` gains `@supports (color:rgb(from red r g b))
     *   {.band{background:rgb(from var(--wp--preset--color--base) calc(r - 8)
     *   calc(g - 8) calc(b - 11))}}`. Both paint the source shade until the
     *   representative is edited; the derived value then follows it.
     * - A font size binds only when it is the preset's own length.
     *   Font-family longhands bind by primary family, retaining a differing
     *   source stack as the fallback. Shorthands and font-shorthand custom
     *   properties require an exactly matching complete stack, leaving the
     *   rest of the shorthand literal.
     * - A rem length is measured at the root of the documents that load the
     *   sheet (`$sources`), and names no token when they render different
     *   roots.
     *
     * @param list<string> $sources Source paths of the documents that load the stylesheet.
     */
    public function bindStylesheet(string $css, array $sources = array()): string
    {
        $this->values->selectRoot($sources);
        try {
            $transformer = new CssStylesheetTransformer();
            $css = $this->theme->yieldDefaults($css, $transformer, $sources);
            return $this->stylesheets->bindStylesheetRules($transformer, $css);
        } finally {
            $this->values->selectRoot();
        }
    }
}
