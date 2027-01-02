<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * Estimates `restyle_coverage`: of the text, background and border colours rendered
 * on block-level content, the share that come from a preset reference, so a
 * Global Styles palette edit restyles them.
 *
 * The estimate reads the emitted block markup and stylesheets, without a
 * browser. Each text element (a block with text of its own, and each
 * authored inline element in it that sets a colour) and each block that
 * paints a background or sets border colours is one count per paint kind. A colour's source is, in cascade order:
 *
 * 1. the block's preset attribute (`textColor`, `backgroundColor`, a
 *    `var:preset|…` style value): a preset;
 * 2. a literal style value on the block: a literal;
 * 3. stylesheet rules for one of the element's own classes: a preset when
 *    every such value reads a `--wp--preset--color--…` variable, otherwise a
 *    literal;
 * 4. for text, the nearest ancestor block's text colour source, and at the
 *    root, Global Styles: a preset when the root text colour is a token.
 *
 * Classes WordPress adds for every block of a type (`wp-block-*`, `has-*`)
 * and the engine's role classes are not the element's own: they do not
 * identify an author rule. The browser test in
 * tests/integration/design-system-restyle.sh measures the same share on the
 * rendered site and is the ground truth.
 */
final class RestyleCoverage
{
    /** Blocks whose own content is text a reader sees. */
    private const TEXT_BLOCKS = array('paragraph', 'heading', 'list-item', 'button', 'navigation-link', 'navigation-submenu', 'site-title', 'site-tagline', 'preformatted', 'code', 'verse', 'pullquote', 'post-title', 'post-excerpt', 'query-title', 'table', 'details');

    /** Classes that do not identify an author rule (see the class comment). */
    private const SHARED_CLASS = '/^(?:wp-|has-|is-|align(?:wide|full|left|right|center)$|blocks-engine-(?:role-|subject$|subject-tag-|synthetic-|list-navigation|brand-navigation))/';

    private const INLINE_ELEMENT = '/<(a|span|strong|em|b|i|mark|small|code)\b([^>]*)>/i';

    /** @var array<string,array<string,bool>> Class => colour property => every value is a preset reference. */
    private array $classColors = array();

    /**
     * @param array<int,array<string,mixed>> $assets
     * @param list<string> $markups
     */
    private function __construct(array $assets, array $markups)
    {
        $declared = self::declaredProperties($assets, $markups);
        $visitor = new CssStylesheetTransformer();
        $rules = array();
        $derivations = array();
        $variables = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use (&$rules, &$derivations, &$variables, $visitor): void {
                $relative = in_array('@supports (color:rgb(from red r g b))', $ancestors, true);
                $context = array_values(array_diff($ancestors, array('@supports (color:rgb(from red r g b))')));
                $key = json_encode(array($context, trim($prelude)));
                $declarations = '';
                foreach ($visitor->splitStyleRuleBody($body) as $part) {
                    if (isset($part['declarations'])) $declarations .= $part['declarations'];
                    elseif ('@supports (color:rgb(from red r g b))' === trim($part['prelude'])) {
                        foreach (CssRuleAnalyzer::declarationList($part['body']) as $declaration) {
                            $derivations[$key][$declaration['name']] = $declaration['value'];
                        }
                    }
                }
                foreach (CssRuleAnalyzer::declarationList($declarations) as $declaration) {
                    if ($relative) $derivations[$key][$declaration['name']] = $declaration['value'];
                    if (str_starts_with($declaration['name'], '--') && in_array(trim($prelude), array(':root', 'html'), true)) {
                        $variables[$declaration['name']] = $declaration['value'];
                    }
                }
                $rules[] = array($prelude, $declarations, $key);
            });
        }
        // Evaluate the feature-queried derivation, not both it and its literal
        // fallback. Other selectors/conditions remain separate observations.
        foreach ($rules as [$prelude, $body, $key]) {
            $effective = '';
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                $value = $derivations[$key][$declaration['name']] ?? $declaration['value'];
                if (str_contains($value, 'var(')) {
                    $value = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssVariableExpander::expand(
                        $value,
                        static fn (string $name): ?string => $variables[$name] ?? null,
                        // A property not defined at the root may be set by the
                        // element's own cascade. Its fallback is not evidence
                        // that the element paints a literal color. One nothing
                        // declares, WordPress neither, leaves the fallback.
                        keep: static fn (string $name): bool => !isset($variables[$name]) && (isset($declared[$name]) || str_starts_with($name, '--wp--'))
                    ) ?? $value;
                }
                $effective .= $declaration['name'] . ':' . $value . ';';
            }
            $this->indexRule($prelude, $effective);
        }
    }

    /**
     * @param list<string> $markups Every emitted block document.
     * @param array<int,array<string,mixed>> $assets
     * @return array{share:float,text_elements:int,text_preset:int,backgrounds:int,backgrounds_preset:int,borders:int,borders_preset:int}
     */
    public static function measure(array $markups, array $assets, bool $rootTextIsPreset): array
    {
        $coverage = new self($assets, $markups);
        $counts = array('text' => 0, 'text_preset' => 0, 'background' => 0, 'background_preset' => 0, 'border' => 0, 'border_preset' => 0);
        foreach ($markups as $markup) $coverage->walk($markup, $rootTextIsPreset, $counts);
        $total = $counts['text'] + $counts['background'] + $counts['border'];
        return array(
            'share' => 0 === $total ? 1.0 : round(($counts['text_preset'] + $counts['background_preset'] + $counts['border_preset']) / $total, 4),
            'text_elements' => $counts['text'],
            'text_preset' => $counts['text_preset'],
            'backgrounds' => $counts['background'],
            'backgrounds_preset' => $counts['background_preset'],
            'borders' => $counts['border'],
            'borders_preset' => $counts['border_preset'],
        );
    }

    /**
     * Every custom property a stylesheet, an inline style or a block attribute sets.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param list<string> $markups
     * @return array<string,true>
     */
    private static function declaredProperties(array $assets, array $markups): array
    {
        $declared = array();
        foreach ($assets as $asset) {
            if (is_string($asset['content'] ?? null)) $markups[] = $asset['content'];
        }
        foreach ($markups as $text) {
            preg_match_all('/--[\w-]+(?=["\']?\s*:)|@property\s+\K--[\w-]+/i', $text, $names);
            foreach ($names[0] as $name) $declared[$name] = true;
        }
        return $declared;
    }

    /** @param array<string,int> $counts */
    private function walk(string $markup, bool $rootTextIsPreset, array &$counts): void
    {
        if (!preg_match_all('/<!--\s+(\/)?wp:([a-z0-9\/-]+)(?:\s+(\{.*?\}))?\s+(\/)?-->/s', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return;
        // Each open block: its name, whether its text colour is a preset, and
        // where its own content starts.
        $stack = array(array('name' => '', 'preset' => $rootTextIsPreset, 'start' => 0, 'own' => ''));
        foreach ($matches as $match) {
            $offset = $match[0][1];
            $end = $offset + strlen($match[0][0]);
            $parent = &$stack[count($stack) - 1];
            $parent['own'] .= substr($markup, $parent['start'], $offset - $parent['start']);
            unset($parent);
            if ('' !== ($match[1][0] ?? '')) {
                $closed = array_pop($stack);
                if (null !== $closed && count($stack) > 0) $this->count($closed, $counts);
                if (count($stack) === 0) $stack[] = array('name' => '', 'preset' => $rootTextIsPreset, 'start' => $end, 'own' => '');
                $stack[count($stack) - 1]['start'] = $end;
                continue;
            }
            $name = preg_replace('/^core\//', '', $match[2][0]);
            $attributes = json_decode($match[3][0] ?? '', true);
            $attributes = is_array($attributes) ? $attributes : array();
            $block = array('name' => (string) $name, 'attributes' => $attributes, 'inherited' => $stack[count($stack) - 1]['preset'], 'start' => $end, 'own' => '');
            $block['preset'] = $this->textSource($block) ?? $block['inherited'];
            if ('/' === ($match[4][0] ?? '')) {
                $this->count($block, $counts);
                $stack[count($stack) - 1]['start'] = $end;
                continue;
            }
            $stack[] = $block;
        }
    }

    /**
     * Whether the block's own text colour is a preset, or null when it
     * inherits.
     *
     * @param array<string,mixed> $block
     */
    private function textSource(array $block): ?bool
    {
        $attributes = $block['attributes'];
        if (is_string($attributes['textColor'] ?? null)) return true;
        $literal = $attributes['style']['color']['text'] ?? null;
        if (is_string($literal)) return self::inherits($literal) ? null : self::followsPalette($literal);
        return $this->classSource($this->classes($attributes), 'color');
    }

    /** Whether a text colour is the one around it. */
    private static function inherits(string $value): bool
    {
        return in_array(strtolower(trim((string) preg_replace('/!\s*important\s*$/i', '', $value))), array('inherit', 'unset', 'currentcolor'), true);
    }

    /** @param array<string,mixed> $block @param array<string,int> $counts */
    private function count(array $block, array &$counts): void
    {
        $attributes = $block['attributes'] ?? array();
        $literal = $attributes['style']['color']['background'] ?? null;
        if (is_string($attributes['backgroundColor'] ?? null)) $background = true;
        elseif (is_string($literal) && self::followsPalette($literal)) $background = true;
        elseif (is_string($literal)) $background = CssColor::opaque($literal) ? false : null;
        else $background = $this->classSource($this->classes($attributes), 'background');
        if (null !== $background) {
            $counts['background']++;
            if ($background) $counts['background_preset']++;
        }
        $border = $this->classSource($this->classes($attributes), 'border');
        $borderStyles = $attributes['style']['border'] ?? array();
        $borderValues = array();
        if (is_string($attributes['borderColor'] ?? null)) $borderValues[] = true;
        foreach (array($borderStyles, $borderStyles['top'] ?? array(), $borderStyles['right'] ?? array(), $borderStyles['bottom'] ?? array(), $borderStyles['left'] ?? array()) as $side) {
            if (!is_string($side['color'] ?? null)) continue;
            $borderValues[] = self::followsPalette($side['color']);
        }
        if (array() !== $borderValues) $border = !in_array(false, $borderValues, true);
        if (null !== $border) {
            $counts['border']++;
            if ($border) $counts['border_preset']++;
        }
        if (!in_array($block['name'], self::TEXT_BLOCKS, true)) return;
        $own = (string) ($block['own'] ?? '');
        // Authored inline elements that set their own colour are text
        // elements of their own; the block counts for the text outside them.
        if (preg_match_all(self::INLINE_ELEMENT, $own, $elements, PREG_SET_ORDER)) {
            foreach ($elements as $element) {
                $source = $this->inlineSource($element[2]);
                if (null === $source) continue;
                $counts['text']++;
                if ($source) $counts['text_preset']++;
                $own = (string) preg_replace('/' . preg_quote($element[0], '/') . '.*?<\/' . $element[1] . '>/is', '', $own, 1);
            }
        }
        $hasText = '' !== trim(html_entity_decode(strip_tags($own), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{a0}") || '' !== trim((string) ($attributes['label'] ?? ''));
        if (!$hasText) return;
        $counts['text']++;
        if ($block['preset']) $counts['text_preset']++;
    }

    /** Whether a block value reads a palette preset, directly or through a derived tint or shade (DesignSystem::derivedColorSlug()). */
    private static function followsPalette(string $value): bool
    {
        return str_starts_with($value, 'var:preset|') || str_contains($value, '--wp--preset--color--') || str_contains($value, '--wp--custom--color--');
    }

    /** Whether an inline element's own colour is a preset, or null when it inherits. */
    private function inlineSource(string $tagAttributes): ?bool
    {
        $style = preg_match('/\sstyle="([^"]*)"/i', $tagAttributes, $match) ? html_entity_decode($match[1], ENT_QUOTES) : '';
        $classes = preg_match('/\sclass="([^"]*)"/i', $tagAttributes, $match) ? (preg_split('/\s+/', trim($match[1])) ?: array()) : array();
        if (array() !== preg_grep('/^has-(?!text-color$|inline-color$|border-color$).+(?<!-background|-border)-color$/', $classes)) return true;
        $color = CssRuleAnalyzer::declarations($style, array('color'))[0] ?? null;
        if (null !== $color) return self::inherits($color['value']) ? null : self::followsPalette($color['value']);
        return $this->classSource($classes, 'color');
    }

    /**
     * @param array<string,mixed> $attributes
     * @return list<string>
     */
    private function classes(array $attributes): array
    {
        $classes = ArrayField::string($attributes, 'className');
        $anchor = $attributes['metadata']['blocksEngineNavigationAnchor']['className'] ?? null;
        if (is_string($anchor)) $classes .= ' ' . $anchor;
        return preg_split('/\s+/', trim($classes)) ?: array();
    }

    /**
     * Whether stylesheet rules on the element's own classes set the colour
     * from a preset, or null when none sets it.
     *
     * @param list<string> $classes
     */
    private function classSource(array $classes, string $property): ?bool
    {
        $source = null;
        foreach ($classes as $class) {
            if ('' === $class || !isset($this->classColors[$class][$property]) || 1 === preg_match(self::SHARED_CLASS, $class) || EngineMarker::isSpecificityShim($class)) continue;
            $source = ($source ?? true) && $this->classColors[$class][$property];
        }
        return $source;
    }

    private function indexRule(string $prelude, string $body): void
    {
        $values = array();
        foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
            $name = $declaration['name'];
            $property = match ($name) {
                'color' => 'color',
                'background-color', 'background' => 'background',
                default => null,
            };
            $value = trim((string) preg_replace('/!\s*important\s*$/i', '', $declaration['value']));
            if (1 === preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-color)?$/', $name)) {
                foreach (CssValueSplitter::splitTopLevelWhitespace($value) as $token) {
                    $preset = str_contains($token, '--wp--preset--color--');
                    if (!$preset && null === CssColor::parse($token)) continue;
                    $values['border'] = ($values['border'] ?? true) && $preset;
                }
                continue;
            }
            if (null === $property || 1 === preg_match('/^(?:inherit|initial|unset|revert|revert-layer|currentcolor|transparent|none)$/i', $value)) continue;
            if ('background' === $property && !str_contains($value, '--wp--preset--color--') && null === CssColor::parse($value)) continue;
            $values[$property] = ($values[$property] ?? true) && str_contains($value, '--wp--preset--color--');
        }
        if (array() === $values) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $selector = (string) preg_replace('/:not\((?:[^()]|\([^()]*\))*\)/', '', $selector);
            if (!preg_match_all('/\.((?:\\\\.|[\w-])+)/', $selector, $classes)) continue;
            foreach (array_unique($classes[1]) as $class) {
                $class = stripslashes($class);
                foreach ($values as $property => $preset) $this->classColors[$class][$property] = ($this->classColors[$class][$property] ?? true) && $preset;
            }
        }
    }
}
