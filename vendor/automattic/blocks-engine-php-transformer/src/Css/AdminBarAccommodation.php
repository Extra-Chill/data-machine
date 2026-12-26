<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;

/** Builds logged-in-only offsets for authored viewport-anchored layers. */
final class AdminBarAccommodation
{
    private const MAX_RULES = 100;

    public function supportCss(string $stylesheet): string
    {
        $rules = array();
        (new CssStylesheetTransformer())->visitStyleRules($stylesheet, static function (string $prelude, string $body, array $ancestors) use (&$rules): void {
            if (count($rules) >= self::MAX_RULES) {
                return;
            }

            [$positioned, $top] = self::positionAndTop($body);
            if (!$positioned || '' === $top || 'auto' === strtolower($top)) {
                return;
            }

            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $selectors) {
                return;
            }
            foreach ($selectors as $selector) {
                $selector = trim($selector);
                $key = implode("\0", $ancestors) . "\0" . $selector . "\0" . $top;
                if ('' === $selector || isset($rules[$key])) {
                    continue;
                }
                $rules[$key] = array('selector' => $selector, 'top' => $top, 'ancestors' => $ancestors);
                if (count($rules) >= self::MAX_RULES) {
                    break;
                }
            }
        });

        return self::renderRules($rules);
    }

    /**
     * Pair standalone position and top classes across delivered stylesheets,
     * but only when both tokens occur on the same element. Like the importer,
     * collect utility candidates across CSS groups without carrying their wrappers.
     *
     * @param iterable<string> $stylesheets
     * @param iterable<string> $markup
     */
    public function splitUtilityCss(iterable $stylesheets, iterable $markup): string
    {
        $positions = array();
        $tops = array();
        $directTops = array();
        $transformer = new CssStylesheetTransformer();
        foreach ($stylesheets as $stylesheet) {
            $transformer->visitStyleRules($stylesheet, static function (string $prelude, string $body) use (&$positions, &$tops, &$directTops): void {
                [$positioned, $top] = self::positionAndTop($body);
                if (!$positioned && '' === $top) {
                    return;
                }
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    if (1 !== preg_match('/^\.([a-zA-Z_][a-zA-Z0-9_-]*)$/D', trim($selector), $match)) {
                        continue;
                    }
                    if ($positioned) {
                        $positions[$match[1]] = true;
                    }
                    if ('' !== $top) {
                        $tops[$match[1]] = $top;
                        if ($positioned) {
                            $directTops[$match[1]][$top] = true;
                        }
                    }
                }
            });
        }
        // As in the importer, use the last top value for each class and
        // leave keyword and negative tops alone when pairing utilities.
        $tops = array_filter($tops, static fn (string $top): bool => 0 === preg_match('/[;{}]|^-|^(?:auto|inherit|initial|revert|unset)$/i', $top));
        if (array() === $positions || array() === $tops) {
            return '';
        }

        $rules = array();
        foreach ($markup as $document) {
            foreach (HtmlMarkupParser::htmlMarkupNodes($document) as $node) {
                $classList = $node['attributes']['class'] ?? '';
                if ('' === $classList) {
                    continue;
                }
                $classes = array_fill_keys(preg_split('/\s+/', html_entity_decode($classList, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: array(), true);
                $elementTopClasses = array_keys(array_intersect_key($classes, $tops));
                foreach (array_keys(array_intersect_key($classes, $positions)) as $position) {
                    foreach ($elementTopClasses as $topClass) {
                        $top = $tops[$topClass];
                        if ($position === $topClass && isset($directTops[$position][$top])) {
                            continue; // The direct rule already accommodates this class and top.
                        }
                        $selector = '.' . $position . '.' . $topClass;
                        $rules[$selector] = array('selector' => $selector, 'top' => $top, 'ancestors' => array());
                        if (count($rules) >= self::MAX_RULES) {
                            return self::renderRules($rules);
                        }
                    }
                }
            }
        }

        return self::renderRules($rules);
    }

    /** @return array{bool, string} Whether the position is fixed/sticky, and the authored top. */
    private static function positionAndTop(string $body): array
    {
        $values = array();
        foreach (CssRuleAnalyzer::declarations($body, array('position', 'top')) as $declaration) {
            $important = self::isImportant($declaration['value']);
            if (!isset($values[$declaration['name']]) || $important || !$values[$declaration['name']]['important']) {
                $values[$declaration['name']] = array('value' => self::withoutImportant($declaration['value']), 'important' => $important);
            }
        }

        return array(in_array(strtolower($values['position']['value'] ?? ''), array('fixed', 'sticky'), true), $values['top']['value'] ?? '');
    }

    /** @param array<string, array{selector: string, top: string, ancestors: list<string>}> $rules */
    private static function renderRules(array $rules): string
    {
        $css = array();
        foreach ($rules as $rule) {
            $top = in_array($rule['top'], array('0', '+0', '-0'), true) ? '0px' : $rule['top'];
            $selector = self::adminBarSelector($rule['selector']);
            // Core makes the admin bar absolute at this breakpoint; restore the authored inset.
            $ruleCss = $selector . '{top:calc((' . $top . ') + var(--wp-admin--admin-bar--height, 32px))!important}'
                . "\n" . '@media screen and (max-width: 600px){' . $selector . '{top:' . $rule['top'] . '!important}}';
            foreach (array_reverse($rule['ancestors']) as $ancestor) {
                $ruleCss = $ancestor . '{' . $ruleCss . '}';
            }
            $css[] = $ruleCss;
        }

        return implode("\n", $css);
    }

    /**
     * Scope a selector to `body.admin-bar` while keeping its subject: a leading
     * `body` compound gains `.admin-bar`, and a leading `html`/`:root` compound
     * keeps its place as the root ahead of the body scope.
     */
    public static function adminBarSelector(string $selector): string
    {
        $selector = trim($selector);
        [$first, $rest] = self::splitFirstCompound($selector);
        if (self::compoundStartsWith($first, 'body')) {
            return 'body.admin-bar' . substr($first, 4) . $rest;
        }
        if (!self::compoundStartsWith($first, 'html') && !self::compoundStartsWith($first, ':root')) {
            return 'body.admin-bar ' . $selector;
        }

        $trimmedRest = ltrim($rest);
        if ('' === $trimmedRest) {
            return $first . ':has(> body.admin-bar)';
        }
        $combinator = '';
        if (in_array($trimmedRest[0], array('>', '+', '~'), true)) {
            $combinator = $trimmedRest[0];
            $trimmedRest = ltrim(substr($trimmedRest, 1));
        }
        if ('' === $combinator || '>' === $combinator) {
            [$second, $after] = self::splitFirstCompound($trimmedRest);
            if (self::compoundStartsWith($second, 'body')) {
                return $first . ('' === $combinator ? ' ' : ' > ') . 'body.admin-bar' . substr($second, 4) . $after;
            }
        }

        return $first . ' body.admin-bar ' . ('' === $combinator ? '' : $combinator . ' ') . $trimmedRest;
    }

    /** @return array{0: string, 1: string} The leading compound and everything after it. */
    private static function splitFirstCompound(string $selector): array
    {
        $length = strlen($selector);
        $depth = 0;
        $quote = null;
        for ($offset = 0; $offset < $length; ++$offset) {
            $character = $selector[$offset];
            if ('\\' === $character) {
                ++$offset;
                continue;
            }
            if (null !== $quote) {
                if ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ('"' === $character || "'" === $character) {
                $quote = $character;
            } elseif ('(' === $character || '[' === $character) {
                ++$depth;
            } elseif ((')' === $character || ']' === $character) && $depth > 0) {
                --$depth;
            } elseif (0 === $depth && (ctype_space($character) || '>' === $character || '+' === $character || '~' === $character)) {
                return array(substr($selector, 0, $offset), substr($selector, $offset));
            }
        }

        return array($selector, '');
    }

    private static function compoundStartsWith(string $compound, string $name): bool
    {
        if (0 !== strncasecmp($compound, $name, strlen($name))) {
            return false;
        }
        $next = substr($compound, strlen($name), 1);

        return '' === $next || 1 !== preg_match('/[-_a-zA-Z0-9(\\\\]|[^\\x00-\\x7f]/', $next);
    }

    private static function withoutImportant(string $value): string
    {
        return trim((string) preg_replace('/\s*!important\s*$/i', '', $value));
    }

    private static function isImportant(string $value): bool
    {
        return 1 === preg_match('/\s*!important\s*$/i', $value);
    }
}
