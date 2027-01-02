<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * The site's stylesheet for the editor's canvas.
 *
 * The page uses the source's stylesheet untouched. In the editor WordPress puts
 * boxes of its own between a tag and what is in it, so "directly inside", "next
 * to" and "first child" need a second form, and `html` and `body` rules must win
 * over the editor's. This writes those forms beside the original ones.
 */
final class EditorStylesheet
{
    private const BOXES = ':where(wp-inner-block-slot,.block-editor-inner-content,.block-library-html__edit,.wp-block-image,.is-inline-text,.wp-block-template-part)';
    private const SLOT = ':where(wp-inner-block-slot,.block-library-html__edit)';
    private const CHILD = '/:not\(:(?:first|last|only|nth|nth-last)-child(?:\([^)]*\))?\)|:(?:first|last|only|nth|nth-last)-child(?:\([^)]*\))?/';
    private const NESTING = '/^@(media|supports|layer|container|scope|starting-style)/';

    /** Matches a selector's last part when it names a photo. */
    private ?string $photoPattern;

    /** @param list<string> $photoSelectors Classes and ids of photos, such as `.hero`. */
    public function __construct(array $photoSelectors)
    {
        $this->photoPattern = array() === $photoSelectors ? null : '~(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '~'), $photoSelectors)) . ')(?![\w-])~';
    }

    public function convert(string $css): string
    {
        $css = CssSyntaxScanner::withoutComments($css);
        // Stylesheets a stylesheet loads have an editor form too.
        $css = (string) (preg_replace('~(@import\s+(?:url\(\s*)?["\']?(?![a-z]+:|//)[^"\')\s;]+?)(?<!\.editor)\.css(?=["\')\s;?])~i', '$1.editor.css', $css) ?? $css);

        return $this->rules($css, true);
    }

    private function rules(string $css, bool $selectors): string
    {
        $output = '';
        $start = $offset = 0;
        $length = strlen($css);
        $state = CssSyntaxScanner::state();
        while (($offset = CssSyntaxScanner::inertEnd($css, $offset, $state, '{;')) < $length) {
            if ('{' !== $css[$offset] || !CssSyntaxScanner::isTopLevel($state)) {
                if (';' === $css[$offset] && CssSyntaxScanner::isTopLevel($state)) {
                    $output .= substr($css, $start, $offset + 1 - $start);
                    $start = $offset + 1;
                }
                $offset = CssSyntaxScanner::consume($css, $offset, $state) ?? $offset + 1;
                continue;
            }
            $head = trim(substr($css, $start, $offset - $start));
            $end = CssSyntaxScanner::matchingBrace($css, $offset) ?? $length;
            $body = substr($css, $offset + 1, $end - $offset - 1);
            if (preg_match(self::NESTING, $head)) $output .= $head . '{' . $this->rules($body, $selectors) . '}';
            elseif (str_starts_with($head, '@')) $output .= $head . '{' . $body . '}';
            else $output .= ($selectors ? $this->selectors($head) : $head) . '{' . $this->rules($body, false) . "}\n";
            $start = $offset = min($length, $end + 1);
        }

        return $output . substr($css, $start);
    }

    private function selectors(string $list): string
    {
        $forms = array();
        foreach (CssValueSplitter::splitTopLevel($list, array(',')) as $selector) array_push($forms, ...$this->forms($selector));

        return implode(',', $forms);
    }

    /** The selector itself, then the forms the editor's extra boxes need. @return list<string> */
    private function forms(string $selector): array
    {
        $written = self::parts($selector);
        $base = array();
        foreach ($written as $index => $part) $base[] = 0 === $index % 2 ? self::compound($part) : $part;
        $forms = array($base);
        for ($index = 1, $count = count($written); $index < $count; $index += 2) {
            if ('>' === $written[$index]) {
                $form = $base;
                $form[$index] = '>' . self::BOXES . ' ';
                $forms[] = $form;
            } elseif ('+' === $written[$index] || '~' === $written[$index]) {
                $form = $base;
                $form[$index - 1] = self::SLOT . ':has(>' . $base[$index - 1] . ',>*>' . $base[$index - 1] . ')';
                $form[$index] = $written[$index] . self::SLOT . ' ';
                $forms[] = $form;
            }
        }
        for ($index = 0, $count = count($written); $index < $count; $index += 2) {
            if (!preg_match(self::CHILD, $written[$index], $position)) continue;
            $form = $base;
            $subject = self::compound((string) preg_replace(self::CHILD, '', $written[$index], 1));
            $form[$index] = self::SLOT . $position[0] . ' ' . ('' === $subject ? '*' : $subject);
            $forms[] = $form;
            if ($index > 0 && '>' === $form[$index - 1]) {
                $form[$index - 1] = '>:where(*,*) ';
                $forms[] = $form;
            }
        }
        $last = $written[count($written) - 1];
        if (null !== $this->photoPattern && preg_match($this->photoPattern, $last)) {
            $state = preg_match('/::?(?:before|after|hover|focus)[^:]*$/', $last, $found) ? $found[0] : '';
            foreach ($forms as $form) {
                $end = count($form) - 1;
                $form[$end] = substr($form[$end], 0, strlen($form[$end]) - strlen($state)) . '>img' . $state;
                $forms[] = $form;
            }
        }

        return array_map(static fn(array $form): string => self::scoped(implode('', $form)), $forms);
    }

    /** One element's part of a selector, told apart from the blocks around it. */
    private static function compound(string $part): string
    {
        $part = (string) preg_replace('/(^|\()p(?![\w-])/', '$1p:not(:where(.is-inline-text))', $part);
        // A core photo is in a figure the source does not have.
        $part = (string) preg_replace('/(^|\()figure(?![\w-])/', '$1figure:not(:where(.wp-block-image))', $part);
        $part = (string) preg_replace('/^main(?![\w-])/', ':is(main,.is-root-container)', $part);

        return (string) preg_replace(self::CHILD, '$0:not(:where(wp-inner-block-slot,.block-editor-inner-content,.block-library-html__edit,.wp-block-image)>*)', $part, 1);
    }

    private static function scoped(string $selector): string
    {
        return preg_match('/^(html|:root)(?![\w-])/', $selector, $root) ? ':is(#k,' . $root[1] . ')' . substr($selector, strlen($root[1])) : ':is(#k,html) ' . $selector;
    }

    /** Compounds at even places, the combinators between them at odd ones. What is no selector stays in one piece. @return list<string> */
    private static function parts(string $selector): array
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if (!$tokens['supported']) return array($selector);
        $parts = array($tokens['compounds'][0]);
        foreach ($tokens['combinators'] as $index => $combinator) array_push($parts, $combinator, $tokens['compounds'][$index + 1]);

        return $parts;
    }
}
