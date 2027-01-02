<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * States a style set that repeats across blocks once, in theme.json, and drops
 * it from those blocks' inline style (#7120, #7274). The blocks get
 * `is-style-<slug>`, and `styles.blocks.<block>.css` holds
 * `&.is-style-<slug>{…}`: a named block style the editor offers, which reaches
 * only the blocks that carry its class.
 *
 * It is not a `variations` entry, because WordPress prints a variation's whole
 * rule again, with a second class, for each block that uses it, which is more
 * than the inline style it would replace. A block's `css` prints once, on the
 * views that have a block of that type.
 *
 * WordPress prints it at specificity 0-1-0 in Global Styles, on the frontend
 * and in the editor canvas. An inline value moves only when no delivered rule
 * could then decide it for the block (see candidates()). A rule whose every
 * element overrides it inline decides nothing, so it leaves its stylesheet
 * instead (see overridden()): that is the usual case, because the inline value
 * was read from such a rule. A block with its own value keeps it inline, which
 * still wins.
 *
 * @internal
 */
final class RepeatedBlockStyles
{
    /**
     * The blocks that can share a style, and what the type's selector reaches:
     * `p`, `.wp-block-list > li`, or the block class.
     */
    private const ROOTS = array(
        'core/paragraph' => array('tag' => 'p'),
        'core/heading' => array('class' => 'wp-block-heading'),
        'core/list' => array('class' => 'wp-block-list'),
        'core/list-item' => array('tag' => 'li', 'parent_class' => 'wp-block-list'),
        'core/image' => array('class' => 'wp-block-image'),
        'core/group' => array('class' => 'wp-block-group'),
        'core/details' => array('class' => 'wp-block-details'),
        'core/accordion-item' => array('class' => 'wp-block-accordion-item'),
        'core/accordion-heading' => array('class' => 'wp-block-accordion-heading'),
    );

    /** Group tags with no user-agent margin. */
    public const MARGINLESS_GROUP_TAGS = array('div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav');

    private const MIN_REPEATS = 3;

    /**
     * @param array<string,array{markup:string,shared?:bool}> $documents Emitted documents by key; a shared one prints in several views.
     * @param list<string> $observed Other emitted markup the theme renders, read but never rewritten.
     * @param list<array<string,mixed>> $assets Delivered stylesheet assets.
     * @param list<string> $anchors Block markup runtime bindings search for.
     * @param array<string,mixed> $theme The theme.json the hoisted styles merge into.
     * @param string $runtime What the theme renders at runtime, in any encoding: a class it names may reach other elements.
     * @return array{markup:array<string,string>,blocks:array<string,array<string,mixed>>,assets:list<array<string,mixed>>}
     */
    public static function hoist(array $documents, array $observed, array $assets, array $anchors = array(), array $theme = array(), string $runtime = ''): array
    {
        [$rules, $styleTests] = self::rules($assets);
        $inline = self::inlineStyles(array_merge(array_column($documents, 'markup'), $observed));
        $overridden = array();
        $dead = static function (int $index) use (&$overridden, $rules, $inline, $runtime): bool {
            return $overridden[$index] ??= self::overridden($rules[$index], $inline, $runtime);
        };
        $candidates = self::candidates($documents, $rules, $styleTests, $anchors, $theme, $dead);
        [$blocks, $slugs] = self::namedStyles($candidates, self::views($documents, $observed), $theme);
        $edits = array();
        $drops = array();
        foreach (array_intersect_key($candidates, $slugs) as $index => $block) {
            $edits[$block['document']][$block['offset']] = array($block, $slugs[$index]);
            foreach ($block['dead'] as $rule) $drops[$rules[$rule]['asset']][self::statement($rules[$rule])] = true;
        }
        $markup = array();
        foreach ($edits as $key => $changes) {
            krsort($changes);
            $markup[$key] = $documents[$key]['markup'];
            foreach ($changes as [$block, $slug]) $markup[$key] = self::withNamedStyle($markup[$key], $block, $slug);
        }
        foreach ($drops as $index => $statements) $assets[$index] = self::withoutStatements($assets[$index], $statements);
        return array('markup' => $markup, 'blocks' => $blocks, 'assets' => $assets);
    }

    /**
     * The distinct inline styles on the elements that carry each class.
     *
     * @param list<string> $markups
     * @return array<string,array<string,true>>
     */
    private static function inlineStyles(array $markups): array
    {
        $styles = array();
        foreach ($markups as $markup) {
            if (!preg_match_all('/<[a-z][a-z0-9-]*\s[^>]*>/i', $markup, $tags)) continue;
            foreach ($tags[0] as $tag) {
                $attributes = HtmlTagScanner::attributes($tag);
                foreach (self::classNames($attributes['class'] ?? '') as $class) $styles[$class][$attributes['style'] ?? ''] = true;
            }
        }
        return $styles;
    }

    /**
     * Whether every element a rule can match sets its property inline, so that
     * the declaration decides nothing. Its subject must name a class, which is
     * how those elements are found.
     */
    private static function overridden(array $rule, array $inline, string $runtime): bool
    {
        if (null === $rule['selectors'] || null === $rule['longhands'] || str_contains($rule['value'], '!')) return false;
        foreach ($rule['selectors'] as $selector) {
            $class = self::plainClass($selector);
            if (null === $class || CssStylesheetTransformer::namesPseudoElement($selector) || !isset($inline[$class]) || str_contains($runtime, $class)) return false;
            foreach (array_keys($inline[$class]) as $style) {
                $stated = array();
                foreach (CssRuleAnalyzer::declarationList((string) $style) as $declaration) $stated += self::longhands($declaration['name']) ?? array();
                if (array() !== array_diff_key($rule['longhands'], $stated)) return false;
            }
        }
        return true;
    }

    /** A class in a selector's subject, if it has one. */
    private static function plainClass(string $selector): ?string
    {
        return 1 === preg_match('/\.([\w-]+)$/', self::subject($selector), $match) ? $match[1] : null;
    }

    /** Identifies one declaration of one rule in a stylesheet. */
    private static function statement(array $rule): string
    {
        return $rule['prelude'] . '{' . $rule['property'] . ':' . $rule['value'];
    }

    /** @param array<string,true> $statements From statement(). */
    private static function withoutStatements(array $asset, array $statements): array
    {
        $content = (new CssStylesheetTransformer())->transformStyleRules($asset['content'], static function (string $prelude, string $body) use ($statements): string {
            $declarations = CssRuleAnalyzer::declarationList($body);
            $kept = array_filter($declarations, static fn(array $declaration): bool => !isset($statements[self::statement(array('prelude' => trim($prelude), 'property' => $declaration['name'], 'value' => $declaration['value']))]));
            if (count($kept) === count($declarations)) return $prelude . '{' . $body . '}';
            return array() === $kept ? '' : $prelude . '{' . implode(';', array_map(static fn(array $declaration): string => $declaration['name'] . ':' . $declaration['value'], $kept)) . '}';
        });
        return CompiledAssets::withRewrittenTextContent($asset, $content);
    }

    /** @return array<string,int> How many views print each block type's styles, at most. */
    private static function views(array $documents, array $observed): array
    {
        $pages = array_filter($documents, static fn(array $document): bool => !($document['shared'] ?? false));
        $shared = implode('', array_merge(array_column(array_diff_key($documents, $pages), 'markup'), $observed));
        $views = array();
        foreach (array_keys(self::ROOTS) as $type) {
            $opening = '/<!--\s+wp:(?:core\/)?' . substr($type, 5) . '\s/';
            $views[$type] = 1 === preg_match($opening, $shared) ? count($pages) : count(array_filter($pages, static fn(array $page): bool => 1 === preg_match($opening, $page['markup'])));
        }
        return $views;
    }

    /** @return array<string,mixed> A block's `style` attribute. */
    private static function styleOf(array $block): array
    {
        return json_decode(json_encode($block['attributes']->style ?? new \stdClass(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The blocks whose inline style set (colours aside) a theme.json style
     * renders the same. Only root style supports with a proven inline
     * serialization are eligible, and only on blocks whose root tag the type's
     * selector reaches. Colours stay on the block (their `has-*` marker classes
     * are part of its saved markup), and an unknown property leaves the entire
     * set inline.
     *
     * Core prints a named style as `:root :where(<block selector>.is-style-slug)`
     * (0-1-0) after the block type's own style, so it wins over:
     *
     * - top-level element styles, which core prints bare (`h2{…}`,
     *   `h1, h2, h3, h4, h5, h6{…}`, 0-0-1): only block-scoped element
     *   styles (`styles.blocks.<x>.elements.h2`, 0-1-0, printed in another
     *   block's node) compete with a heading's;
     * - root layout margins (`:root :where(.is-layout-flow) > *`), printed
     *   before every block node. Root `> :first-child` rules are 0-2-0, so
     *   margins move only when the theme suppresses the root block gap
     *   (`styles.spacing.blockGap: false`), and only where `layoutAllows()`
     *   proves no per-container gap rule or alignment reaches the block.
     *
     * Delivered rules are compared per longhand: a rule that reaches the block,
     * can outrank the shared style and sets a moved longhand keeps the set
     * inline unless overridden() proves that the rule can go. Delivered route
     * CSS follows Global Styles in the editor: equal specificity competes, but
     * non-important rules below 0-1-0 cannot. A rule that tests the `style`
     * attribute itself must match as before.
     *
     * @param array<string,mixed> $theme
     * @return list<array<string,mixed>> Blocks with their `document` and `moved` style.
     */
    private static function candidates(array $documents, array $rules, array $styleTests, array $anchors, array $theme, callable $dead): array
    {
        $candidates = array();
        $margins = false === ($theme['styles']['spacing']['blockGap'] ?? null);
        $headingCompetitors = self::headingCompetitors($theme);
        // A page has hundreds of blocks and a theme thousands of rules, and only
        // a rule about one of a block's properties can contest it.
        $rulesOf = array();
        $openRules = array();
        foreach ($rules as $index => $rule) {
            if ($rule['loses']) continue;
            if (null === $rule['longhands']) $openRules[$index] = true;
            else foreach ($rule['longhands'] as $property => $_) $rulesOf[$property][$index] = true;
        }
        foreach ($documents as $key => $document) {
            $protected = self::protectedRanges($document['markup'], $anchors);
            foreach (self::blocks($document['markup']) as $block) {
                $root = self::ROOTS[$block['name']] ?? null;
                $attrs = $block['attributes'];
                if (null === $root || !$attrs instanceof \stdClass || null === $block['tag'] || !self::selectorReaches($block, $root)) continue;
                if (BlockAttributes::encode($attrs) !== $block['json']) continue;
                if (isset($attrs->align) || isset($attrs->metadata->blocksEngineRuntimeAttributes) || str_contains((string) ($attrs->className ?? ''), 'is-style-')) continue;
                $blocked = false;
                foreach ($protected as [$start, $end]) if ($block['offset'] >= $start && $block['offset'] < $end) $blocked = true;
                if ($blocked) continue;
                // Preset attributes stay on the block: they serialize as `has-*`
                // classes, not inline declarations a shared style could replace.
                $moved = self::partition(self::styleOf($block))[0];
                if (array() === $moved) continue;
                $declarations = self::styleDeclarations($moved);
                if (null === $declarations || array() === $declarations) continue;
                $classes = self::classes($block['tag']['html']);
                $inline = CssRuleAnalyzer::declarationList(HtmlTagScanner::attribute($block['tag']['html'], 'style'));
                $longhands = array();
                foreach ($declarations as $property => $value) {
                    $matches = array_values(array_filter($inline, static fn(array $d): bool => $d['name'] === $property));
                    if (array(array('name' => $property, 'value' => $value)) !== $matches) $blocked = true;
                    if (str_starts_with($property, 'margin-') && (!$margins || !self::layoutAllows($block, substr($property, 7)))) $blocked = true;
                    // Core draws a border with no style of its own as solid
                    // where the `style` attribute names its width or colour.
                    if (1 === preg_match('/^(border-(?:[a-z]+-)?)(?:width|color)$/', $property, $edge) && !isset($declarations[$edge[1] . 'style'])) $blocked = true;
                    // `:root :where(p.has-background)` and
                    // `h2:where(.wp-block-heading).has-background` set padding;
                    // a group's `:where(.wp-block-group.has-background)` always loses.
                    if (str_starts_with($property, 'padding-') && !in_array($block['name'], array('core/group', 'core/accordion-item'), true) && in_array('has-background', $classes, true)) $blocked = true;
                    if (in_array($block['name'], array('core/heading', 'core/accordion-heading'), true) && isset($headingCompetitors[$property])) $blocked = true;
                    $longhands += self::longhands($property) ?? array($property => true);
                }
                $overridden = array();
                $contenders = $blocked ? array() : $openRules;
                foreach ($blocked ? array() : $longhands as $property => $_) $contenders += $rulesOf[$property] ?? array();
                ksort($contenders);
                foreach ($contenders as $index => $_) {
                    if ($blocked) break;
                    $rule = $rules[$index];
                    if (null === $rule['longhands'] && array() === array_filter(array_keys($declarations), static fn(string $property): bool => self::competes($property, $rule['property']))) continue;
                    if (!self::ruleReaches($block, $rule)) continue;
                    if ($dead($index)) $overridden[] = $index;
                    else $blocked = true;
                }
                if ($blocked || self::testsStyle($block, $styleTests, $declarations)) continue;
                $candidates[] = array('document' => $key, 'moved' => $moved, 'dead' => $overridden) + $block;
            }
        }
        return $candidates;
    }

    /**
     * Whether a delivered selector testing the `style` attribute would match
     * another set of elements once the declarations leave the block.
     */
    private static function testsStyle(array $block, array $styleTests, array $declarations): bool
    {
        if (!isset($block['element']) || array() === $styleTests) return false;
        $element = $block['element'];
        $style = $element->getAttribute('style');
        $kept = self::styleWithout($style, $declarations);
        foreach ($styleTests as [$selector, $subject]) {
            // The type and classes alone rule out an element whose state
            // pseudo-classes cannot be evaluated here.
            if (null !== $subject && !CssSelectorMatcher::matches($element, $subject)['matches']) continue;
            $before = CssSelectorMatcher::matches($element, $selector);
            '' === $kept ? $element->removeAttribute('style') : $element->setAttribute('style', $kept);
            $after = CssSelectorMatcher::matches($element, $selector);
            $element->setAttribute('style', $style);
            if (!$before['supported'] || !$after['supported'] || $before['matches'] !== $after['matches']) return true;
        }
        return false;
    }

    /** @param array<string,string> $declarations */
    private static function styleWithout(string $style, array $declarations): string
    {
        $kept = array_filter(CssRuleAnalyzer::declarationList($style), static fn(array $d): bool => !isset($declarations[$d['name']]));
        return implode(';', array_map(static fn(array $d): string => $d['name'] . ':' . $d['value'], $kept));
    }

    /**
     * Named block styles for the exact style sets that repeat.
     *
     * @return array{0:array<string,array<string,mixed>>,1:array<int,string>} Styles by block, and each moved candidate's slug.
     */
    private static function namedStyles(array $candidates, array $views, array $theme): array
    {
        $groups = array();
        foreach ($candidates as $index => $block) {
            self::sortStyle($block['moved']);
            $signature = $block['name'] . ':' . json_encode($block['moved'], JSON_THROW_ON_ERROR);
            $groups[$signature]['style'] = $block['moved'];
            $groups[$signature]['blocks'][$index] = $block;
        }
        $styles = array();
        $slugs = array();
        // Names core gives styles of its own.
        $used = array_fill_keys(array_keys(self::ROOTS), array('default' => true, 'rounded' => true));
        // Allocate site-wide names in type/signature order, independent of
        // route traversal order (including types such as list/list-item).
        uksort($groups, static fn(string $a, string $b): int => strcmp(explode(':', $a, 2)[0], explode(':', $b, 2)[0]) ?: strcmp($a, $b));
        foreach ($groups as $group) {
            if (count($group['blocks']) < self::MIN_REPEATS) continue;
            $type = reset($group['blocks'])['name'];
            $base = self::sharedClass($group['blocks'], static fn(array $block): array => self::classes($block['tag']['html']))
                ?? self::sharedClass($group['blocks'], static fn(array $block): array => ($block['element'] ?? null)?->parentNode instanceof \DOMElement ? preg_split('/\s+/', $block['element']->parentNode->getAttribute('class')) ?: array() : array())
                ?? substr($type, 5);
            $slug = $base;
            $suffix = 2;
            while (isset($used[$type][$slug])) $slug = $base . '-' . $suffix++;
            $css = array();
            foreach (self::styleDeclarations($group['style']) ?? array() as $property => $value) $css[] = $property . ':' . $value;
            $css = implode(';', $css);
            if (!self::shrinks($type, count($group['blocks']), $views[$type], $slug, $css)) continue;
            $used[$type][$slug] = true;
            $styles[$type]['css'] = ($styles[$type]['css'] ?? $theme['styles']['blocks'][$type]['css'] ?? '') . '&.is-style-' . $slug . '{' . $css . '}';
            $slugs += array_fill_keys(array_keys($group['blocks']), $slug);
        }
        return array($styles, $slugs);
    }

    /** The first authored class every block of the group reads. */
    private static function sharedClass(array $blocks, callable $read): ?string
    {
        $shared = null;
        foreach ($blocks as $block) {
            $classes = array_values(array_filter($read($block), static fn(string $class): bool => 1 === preg_match('/^(?!be-|wp-|has-|is-|blocks-engine-)[a-z][a-z0-9-]{0,39}$/', $class)));
            $shared = null === $shared ? $classes : array_values(array_intersect($shared, $classes));
        }
        return $shared[0] ?? null;
    }

    /**
     * Whether the site's documents get lighter in total: every view with a
     * block of the type prints the rule, whether or not it uses the style.
     */
    private static function shrinks(string $type, int $blocks, int $views, string $slug, string $css): bool
    {
        $class = strlen(' is-style-' . $slug);
        return $blocks * (strlen($css) - $class) > $views * (strlen(':root :where(.wp-block-){}' . $type) + $class + strlen($css));
    }

    /**
     * Delivered rules that can set a property a style moves, and the selectors
     * that test the `style` attribute.
     *
     * @return array{0:list<array<string,mixed>>,1:list<array{0:array<string,mixed>,1:?array<string,mixed>}>}
     */
    private static function rules(array $assets): array
    {
        // A rule can block a set only through a property a shared style moves:
        // one of the style map's declarations or the longhands they expand
        // to. Every other declaration of every delivered sheet (layout,
        // custom properties, each device's gated copy) is never compared, so
        // it is not collected or parsed.
        $movable = array_fill_keys(self::styleMap(), true);
        $movedLonghands = $movable;
        foreach ($movable as $property => $_) $movedLonghands += self::longhands($property) ?? array();
        $styleTests = array();
        $rules = self::deliveredRules($assets, $styleTests, static function (string $property) use ($movable, $movedLonghands): bool {
            $longhands = self::longhands($property);
            if (null !== $longhands) return array() !== array_intersect_key($longhands, $movedLonghands);
            foreach ($movable as $moved => $_) if (self::competes((string) $moved, $property)) return true;
            return false;
        });
        foreach ($rules as $index => $rule) {
            $rules[$index]['longhands'] = self::longhands($rule['property']);
            // Unsupported selectors remain competitors; their zero counts are
            // not proof of low specificity. Conditional/layered rules remain
            // conservative too (important layers reverse cascade order).
            $counts = CssSelectorMatcher::specificityCounts($rule['parsed']);
            $rules[$index]['loses'] = $rule['unconditional'] && ($rule['parsed']['supported'] ?? false)
                && 0 === $counts['ids'] && 0 === $counts['classes']
                && 1 !== preg_match('/!\s*important\s*$/i', $rule['value']);
        }
        return array($rules, array_values($styleTests));
    }

    /** Whether the type's selector reaches the block's root tag. */
    private static function selectorReaches(array $block, array $root): bool
    {
        if (isset($root['tag']) && $root['tag'] !== $block['tag']['name']) return false;
        if (isset($root['class']) && !in_array($root['class'], self::classes($block['tag']['html']), true)) return false;
        if (!isset($root['parent_class'])) return true;
        $parent = isset($block['element']) ? $block['element']->parentNode : null;
        return $parent instanceof \DOMElement && in_array($root['parent_class'], preg_split('/\s+/', trim($parent->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }

    /**
     * Splits a block style into the values a shared style can carry and the ones
     * that stay on the block. Text, background and top-level border colours
     * add `has-text-color`, `has-background` and `has-border-color` to the
     * saved markup, which the block would no longer reproduce without them.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private static function partition(array $style): array
    {
        $kept = array();
        if (isset($style['color'])) {
            $kept['color'] = $style['color'];
            unset($style['color']);
        }
        if (isset($style['border']['color'])) {
            $kept['border']['color'] = $style['border']['color'];
            unset($style['border']['color']);
            if (array() === $style['border']) unset($style['border']);
        }
        return array($style, $kept);
    }

    /**
     * CSS properties block-scoped heading element styles set. Core prints
     * those as `:root :where(.wp-block-x h2)` (0-1-0) in another block's node,
     * which may follow `core/heading`'s own; top-level element styles
     * print bare (`h2`, 0-0-1) and always lose to it.
     *
     * @return array<string,true>
     */
    private static function headingCompetitors(array $theme): array
    {
        $properties = array();
        foreach ($theme['styles']['blocks'] ?? array() as $styles) {
            foreach (array('heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $element) {
                $style = $styles['elements'][$element] ?? null;
                if (!is_array($style)) continue;
                unset($style[':hover'], $style[':focus'], $style[':active'], $style[':visited'], $style[':focus-visible']);
                $declarations = self::styleDeclarations($style);
                // Unknown element styles compete for every property.
                if (null === $declarations) return array_fill_keys(array_values(self::styleMap()), true) + array('margin-top' => true, 'margin-bottom' => true, 'margin-left' => true, 'margin-right' => true);
                foreach (array_keys($declarations) as $property) {
                    $properties += (self::longhands($property) ?? array()) + array($property => true);
                }
            }
        }
        return $properties;
    }

    private static function sortStyle(array &$style): void
    {
        ksort($style);
        foreach ($style as &$value) if (is_array($value)) self::sortStyle($value);
    }

    /** @return array<string,string> theme.json style paths and the declarations core serializes inline. */
    private static function styleMap(): array
    {
        $map = array(
            'typography.fontWeight' => 'font-weight', 'typography.fontStyle' => 'font-style',
            'typography.fontSize' => 'font-size', 'typography.fontFamily' => 'font-family',
            'typography.lineHeight' => 'line-height', 'typography.letterSpacing' => 'letter-spacing',
            'typography.textTransform' => 'text-transform', 'typography.textDecoration' => 'text-decoration',
            'shadow' => 'box-shadow',
            'color.text' => 'color', 'color.background' => 'background-color',
            'border.color' => 'border-color', 'border.style' => 'border-style', 'border.width' => 'border-width', 'border.radius' => 'border-radius',
        );
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            foreach (array('margin', 'padding') as $box) $map['spacing.' . $box . '.' . $side] = $box . '-' . $side;
            foreach (array('color', 'style', 'width') as $part) $map['border.' . $side . '.' . $part] = 'border-' . $side . '-' . $part;
        }
        return $map;
    }

    /** @return array<string,string>|null */
    private static function styleDeclarations(array $style, string $prefix = ''): ?array
    {
        $map = self::styleMap();
        $result = array();
        foreach ($style as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                $nested = self::styleDeclarations($value, $path . '.');
                if (null === $nested) return null;
                $result += $nested;
            } else {
                if (!isset($map[$path]) || !is_string($value)) return null;
                $result[$map[$path]] = self::declaration('', $value)[1];
            }
        }
        return $result;
    }

    /** Conservative overlap for declarations `longhands()` cannot expand. */
    private static function competes(string $property, string $other): bool
    {
        if (in_array($other, array('all', 'font', 'background', 'border', 'margin', 'padding'), true)) return 'all' === $other || str_starts_with($property, $other) || ('font' === $other && in_array($property, array('line-height', 'letter-spacing'), true));
        if ($property === $other) return true;
        if (str_starts_with($property, 'border-') && str_starts_with($other, 'border-')) return true;
        if (str_starts_with($property, 'margin-') && str_starts_with($other, 'margin-')) return true;
        return str_starts_with($property, 'padding-') && str_starts_with($other, 'padding-');
    }

    /**
     * The physical longhands a property sets (horizontal, left-to-right
     * writing), or null for one that is not expanded here.
     *
     * @return array<string,true>|null
     */
    private static function longhands(string $property): ?array
    {
        if (in_array($property, array('all', 'font', 'background', 'border-image', 'border-block', 'border-inline'), true) || str_starts_with($property, 'border-block-') || str_starts_with($property, 'border-inline-') || str_contains($property, 'radius') && 'border-radius' !== $property) return null;
        $sides = array('top', 'right', 'bottom', 'left');
        $logical = array('block' => array('top', 'bottom'), 'block-start' => array('top'), 'block-end' => array('bottom'), 'inline' => array('left', 'right'), 'inline-start' => array('left'), 'inline-end' => array('right'));
        $names = array($property);
        if (1 === preg_match('/^(margin|padding)(?:-(block|inline)(-start|-end)?)?$/', $property, $match)) {
            $names = array_map(static fn(string $side): string => $match[1] . '-' . $side, isset($match[2]) ? $logical[$match[2] . ($match[3] ?? '')] : $sides);
        } elseif (1 === preg_match('/^border-(width|style|color)$/', $property, $match)) {
            $names = array_map(static fn(string $side): string => 'border-' . $side . '-' . $match[1], $sides);
        } elseif (1 === preg_match('/^border(?:-(top|right|bottom|left))?$/', $property, $match)) {
            $names = array();
            foreach (isset($match[1]) ? array($match[1]) : $sides as $side) foreach (array('width', 'style', 'color') as $part) $names[] = 'border-' . $side . '-' . $part;
        }
        return array_fill_keys($names, true);
    }

    /** The document with one block's shared style replaced by the block style that holds it. */
    private static function withNamedStyle(string $markup, array $block, string $slug): string
    {
        $attrs = $block['attributes'];
        $kept = self::partition(self::styleOf($block))[1];
        unset($attrs->style);
        if (array() !== $kept) $attrs->style = json_decode(json_encode($kept, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $class = 'is-style-' . $slug;
        $attrs->className = trim(($attrs->className ?? '') . ' ' . $class);
        $html = $block['tag']['html'];
        $classes = trim(HtmlTagScanner::attribute($html, 'class') . ' ' . $class);
        $tag = str_contains($html, 'class="')
            ? (string) preg_replace_callback('/class="[^"]*"/', static fn(): string => 'class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"', $html, 1)
            : substr_replace($html, ' class="' . $class . '"', strlen($block['tag']['name']) + 1, 0);
        $style = self::styleWithout(HtmlTagScanner::attribute($html, 'style'), self::styleDeclarations($block['moved']) ?? array());
        $tag = (string) preg_replace_callback('/\sstyle="[^"]*"/i', static fn(): string => '' === $style ? '' : ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"', $tag, 1);
        $delimiter = '<!-- wp:' . substr($block['name'], 5) . ' ' . BlockAttributes::encode($attrs) . ' -->';
        $between = substr($markup, $block['offset'] + strlen($block['delimiter']), $block['tag']['offset'] - $block['offset'] - strlen($block['delimiter']));
        return substr($markup, 0, $block['offset']) . $delimiter . $between . $tag . substr($markup, $block['tag']['offset'] + strlen($html));
    }

    /**
     * Each block's opening delimiter, attributes, root tag and parent.
     *
     * @return list<array<string,mixed>>
     */
    private static function blocks(string $markup): array
    {
        $blocks = array();
        $stack = array();
        if (!preg_match_all('/<!--\s+(\/)?wp:([a-z0-9-]+(?:\/[a-z0-9-]+)?)(?:\s+(\{.*?\}))?\s+(\/)?-->/s', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return array();
        foreach ($matches as $match) {
            if ('/' === ($match[1][0] ?? '')) { array_pop($stack); continue; }
            $name = str_contains($match[2][0], '/') ? $match[2][0] : 'core/' . $match[2][0];
            $json = (string) ($match[3][0] ?? '');
            $attributes = '' === $json ? new \stdClass() : json_decode($json, false);
            $end = $match[0][1] + strlen($match[0][0]);
            $selfClosing = '/' === ($match[4][0] ?? '');
            $tag = null;
            if (!$selfClosing && 1 === preg_match('/\G\s*(<([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>)/', $markup, $tagMatch, PREG_OFFSET_CAPTURE, $end)) {
                $tag = array('offset' => $tagMatch[1][1], 'html' => $tagMatch[1][0], 'name' => strtolower($tagMatch[2][0]));
            }
            $parent = array() === $stack ? null : $blocks[end($stack)];
            $margin = $attributes instanceof \stdClass && isset($attributes->style->spacing->margin) && $attributes->style->spacing->margin instanceof \stdClass ? array_filter(get_object_vars($attributes->style->spacing->margin), 'is_string') : array();
            $blocks[] = array(
                'name' => $name,
                'offset' => $match[0][1],
                'delimiter' => $match[0][0],
                'json' => $json,
                'attributes' => $attributes instanceof \stdClass ? $attributes : null,
                'tag' => $tag,
                'margin' => $margin,
                'parent_gap' => null === $parent ? null : ($parent['attributes']->style->spacing->blockGap ?? null),
            );
            if (!$selfClosing) $stack[] = count($blocks) - 1;
        }
        // Match delivered selectors against the actual tree, not against every
        // class mentioned anywhere in a selector (including :not() and ancestors).
        $html = '';
        $from = 0;
        foreach ($blocks as $index => $block) {
            if (null === $block['tag']) continue;
            $at = $block['tag']['offset'] + strlen($block['tag']['name']) + 1;
            $html .= substr($markup, $from, $at - $from) . ' data-be-hoist="' . $index . '"';
            $from = $at;
        }
        $html .= substr($markup, $from);
        $dom = HtmlSerialization::parseDocument('<!doctype html><html><body>' . $html . '</body></html>');
        foreach ((new \DOMXPath($dom))->query('//*[@data-be-hoist]') as $element) {
            $blocks[(int) $element->getAttribute('data-be-hoist')]['element'] = $element;
        }
        return $blocks;
    }

    /** @return list<string> */
    private static function classes(string $tag): array
    {
        return self::classNames(HtmlTagScanner::attribute($tag, 'class'));
    }

    /** @return list<string> */
    private static function classNames(string $attribute): array
    {
        return preg_split('/\s+/', trim($attribute), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /**
     * Whether no layout rule outranks a 0-1-0 style for the block's margin
     * side: its parent has no block gap (core prints the per-container gap rule
     * after global styles) unless both are zero, and alignment does not float
     * the box or set its inline margins.
     */
    private static function layoutAllows(array $block, string $side): bool
    {
        $attributes = $block['attributes'];
        $value = $block['margin'][$side] ?? null;
        if (null !== $block['parent_gap'] && (!in_array($side, array('top', 'bottom'), true) || !is_string($block['parent_gap']) || !is_string($value) || !self::sameValue($block['parent_gap'], '0px') || !self::sameValue($value, '0px'))) return false;
        return !(isset($attributes->align) && (!in_array($side, array('top', 'bottom'), true) || !in_array($attributes->align, array('center', 'wide', 'full'), true)));
    }

    /** @return array{0:string,1:string} The inline declaration core serializes for a margin side. */
    private static function declaration(string $side, string $value): array
    {
        $css = (string) preg_replace_callback('/var:preset\|([a-z0-9-]+)\|([a-z0-9-]+)/i', static fn(array $match): string => 'var(--wp--preset--' . $match[1] . '--' . $match[2] . ')', $value);
        return array('margin-' . $side, $css);
    }

    /**
     * Delivered rules, retaining selectors and values for conservative matching.
     *
     * @param array<string,array{0:array<string,mixed>,1:?array<string,mixed>}> $styleTests Selectors that test the `style` attribute, with their plain subject.
     * @param callable(string):bool $relevant The properties to keep.
     */
    private static function deliveredRules(array $assets, array &$styleTests, callable $relevant): array
    {
        $rules = array();
        // One parse per distinct selector, shared by every declaration row and
        // every sheet repeating it. The matcher's own cache is bounded and may
        // already be full, so rows would otherwise each hold a separate copy.
        $parsed = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $rewritable = !isset($asset['payload_reference']);
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use (&$rules, &$parsed, &$styleTests, $relevant, $index, $rewritable): void {
                $prelude = trim($prelude);
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                $whole = $rewritable && !str_contains($body, '{') && !str_contains($body, '/*') ? $selectors : null;
                foreach ($selectors ?? array($prelude) as $selector) {
                    if (str_contains($selector, '[style')) $styleTests[$selector] = array($parsed[$selector] ??= CssSelectorMatcher::parse($selector), self::plainSubject($selector));
                    foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                        if (!$relevant($declaration['name'])) continue;
                        $rules[] = array('selector' => $selector, 'parsed' => $parsed[$selector] ??= CssSelectorMatcher::parse($selector), 'matcher' => $parsed[self::ungated($selector)] ??= CssSelectorMatcher::parse(self::ungated($selector)), 'property' => $declaration['name'], 'value' => $declaration['value'], 'unconditional' => array() === $ancestors, 'asset' => $index, 'prelude' => $prelude, 'selectors' => $whole);
                    }
                }
            });
        }
        return $rules;
    }

    /**
     * The selector without its conditions on the document root (a route gate
     * such as `:where(:root.be-rs-… *)`) and the editor canvas. Block markup
     * is matched on its own, where neither exists, so a rule is taken to reach
     * a block on every route.
     */
    private static function ungated(string $selector): string
    {
        if (!str_contains($selector, ':root') && !str_contains($selector, '.editor-styles-wrapper')) return $selector;
        $group = '(\((?:[^()]++|(?1))*\))';
        $plain = (string) preg_replace_callback('/:(?:where|is)' . $group . '/i', static fn(array $match): string => str_contains($match[1], ':root') ? '' : $match[0], $selector);
        $plain = (string) preg_replace(array('/:root(?:\.[\w-]+|:[a-z-]+' . $group . '?)*/i', '/\.editor-styles-wrapper/'), '', $plain);
        $plain = ltrim($plain, " \t\n>+~");
        return '' === $plain ? $selector : $plain;
    }

    /** A selector's rightmost type and classes, as text. */
    private static function subject(string $selector): string
    {
        // A single compound in `:where()` or `:is()` is part of the subject.
        $plain = (string) preg_replace('/:(?:where|is)\((\.[\w.-]+)\)/i', '$1', self::ungated($selector));
        $plain = (string) preg_replace(array('/\[[^\]]*\]/', '/::?[a-z-]+(\((?:[^()]++|(?1))*\))?/i'), '', $plain);
        return 1 === preg_match('/[\w-]*(?:\.[\w-]+)*$/', rtrim($plain), $match) ? $match[0] : '';
    }

    /** A selector's subject, which matches at least every element it matches. */
    private static function plainSubject(string $selector): ?array
    {
        $subject = self::subject($selector);
        return '' === $subject ? null : CssSelectorMatcher::parse($subject);
    }

    /** Equivalent zero units are safe even for a shorthand with several sides. */
    private static function sameValue(string $css, string $value): bool
    {
        $css = trim((string) preg_replace('/\s*!important\s*$/i', '', $css));
        if ($css === $value) return true;
        return 1 === preg_match('/^0(?:\.0+)?(?:px|em|rem|%)?$/', $value)
            && 1 === preg_match('/^0(?:\.0+)?(?:px|em|rem|%)?(?:\s+0(?:\.0+)?(?:px|em|rem|%)?){0,3}$/', $css);
    }

    private static function ruleReaches(array $block, array $rule): bool
    {
        // A pseudo-element box inherits the element's computed values, which
        // moving a declaration from inline to a shared style does not change.
        if (1 === preg_match('/::?(?:before|after|marker|placeholder|selection|backdrop|first-line|first-letter|file-selector-button)\s*$/i', (string) ($rule['selector'] ?? ''))) return false;
        if (!isset($block['element'])) return true;
        $match = CssSelectorMatcher::matches($block['element'], $rule['matcher']);
        if ($match['supported']) return $match['matches'];
        $subject = self::plainSubject((string) $rule['selector']);
        return null === $subject || CssSelectorMatcher::matches($block['element'], $subject)['matches'];
    }

    /**
     * Byte ranges of a document that runtime bindings anchor on by exact markup.
     *
     * @param list<string> $anchors
     * @return list<array{0:int,1:int}>
     */
    private static function protectedRanges(string $markup, array $anchors): array
    {
        $ranges = array();
        foreach ($anchors as $anchor) {
            if ('' === $anchor) continue;
            for ($offset = strpos($markup, $anchor); false !== $offset; $offset = strpos($markup, $anchor, $offset + 1)) $ranges[] = array($offset, $offset + strlen($anchor));
        }
        return $ranges;
    }
}
