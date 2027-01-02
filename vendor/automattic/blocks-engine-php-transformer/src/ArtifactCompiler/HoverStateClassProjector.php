<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Gives a hovered look the source writes by script back to the browser.
 *
 * A component library can track the pointer itself and put a class on the
 * hovered element (`.entry.entry--isHovered{background:…}`). Source scripts do
 * not run after import, so such a rule would never apply. The class becomes
 * `:hover` on the element its rule already names. A menu entry whose item also
 * holds a submenu keeps the look while the pointer is anywhere in the item, as
 * the script does, so its rule gains a second arm from the hovered item.
 *
 * Only a class no captured element wears is rewritten, and only beside another
 * class or id of the same element: on its own it would match every hovered box.
 */
final class HoverStateClassProjector
{
    private const TOKEN = '\.(?:[A-Za-z0-9_-]*(?:--|__|-|_))?(?:is-?hover(?:ed)?|hovered)(?![A-Za-z0-9_-])';

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public static function project(array $files): array
    {
        $named = false;
        foreach ($files as $file) $named = $named || (is_string($file['content'] ?? null) && 1 === preg_match('~' . self::TOKEN . '~i', $file['content']));
        if (!$named) return $files;

        $documents = array();
        foreach ($files as $file) {
            if ('html' === ($file['kind'] ?? null) && is_string($file['content'] ?? null)) $documents[] = HtmlSerialization::parseFragment($file['content']);
        }
        $transformer = new CssStylesheetTransformer();
        $arms = array();
        $rewrite = static function (string $css) use ($transformer, $documents, &$arms): string {
            if (1 !== preg_match('~' . self::TOKEN . '~i', $css)) return $css;

            return $transformer->transform($css, static function (string $prelude) use ($documents, &$arms): string {
                if (1 !== preg_match('~' . self::TOKEN . '~i', $prelude)) return $prelude;
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $selectors) return $prelude;
                $rewritten = array();
                foreach ($selectors as $selector) array_push($rewritten, ...($arms[$selector] ??= self::arms($selector, $documents)));

                return implode(',', $rewritten);
            });
        };
        foreach ($files as $index => $file) {
            if (!is_string($file['content'] ?? null)) continue;
            if ('css' === ($file['kind'] ?? null)) {
                $css = $rewrite($file['content']);
                if ($css !== $file['content']) $files[$index] = AuthorStylesheetFiles::withContent($file, $css);
            } elseif ('html' === ($file['kind'] ?? null)) {
                $files[$index]['content'] = AuthorStylesheetFiles::withStyleElements($file['content'], $rewrite);
            }
        }

        return $files;
    }

    /**
     * @param list<DOMDocument> $documents
     * @return list<string>
     */
    private static function arms(string $selector, array $documents): array
    {
        // One hovered compound: the class and the other classes and ids beside it.
        $simple = '(?:[.#][A-Za-z0-9_-]+)';
        if (1 !== preg_match('~(?<![A-Za-z0-9_.#:()\[\]"=-])(' . $simple . '*)(' . self::TOKEN . ')(' . $simple . '*)~i', $selector, $match, PREG_OFFSET_CAPTURE)
            || 1 !== preg_match_all('~' . self::TOKEN . '~i', $selector)) return array($selector);
        $own = $match[1][0] . $match[3][0];
        if ('' === $own || self::wearers(substr($match[2][0], 1), '', $documents)) return array($selector);
        $before = substr($selector, 0, $match[0][1]);
        $after = substr($selector, $match[0][1] + strlen($match[0][0]));
        $arms = array($before . $own . ':hover' . $after);
        $path = self::submenuItemPath($own, $documents);
        if (null !== $path) $arms[] = $before . $path . $own . $after;

        return $arms;
    }

    /**
     * The child path from a menu item that holds a submenu to the entries
     * `$own` names, when every such item has the same one.
     *
     * @param list<DOMDocument> $documents
     */
    private static function submenuItemPath(string $own, array $documents): ?string
    {
        $paths = array();
        foreach (self::wearers('', $own, $documents) as $entry) {
            $path = '';
            for ($box = $entry->parentNode; $box instanceof DOMElement && 'li' !== strtolower($box->tagName); $box = $box->parentNode) {
                if (in_array(strtolower($box->tagName), array('ul', 'ol', 'nav', 'header', 'body'), true)) continue 2;
                $path = strtolower($box->tagName) . '>' . $path;
            }
            if (!$box instanceof DOMElement || 0 === $box->getElementsByTagName('ul')->length + $box->getElementsByTagName('ol')->length) continue;
            $paths['li:hover>' . $path] = true;
        }

        return 1 === count($paths) ? (string) array_key_first($paths) : null;
    }

    /**
     * @param list<DOMDocument> $documents
     * @return list<DOMElement>
     */
    private static function wearers(string $class, string $compound, array $documents): array
    {
        preg_match_all('~([.#])([A-Za-z0-9_-]+)~', '' === $class ? $compound : '.' . $class, $names, PREG_SET_ORDER);
        $test = implode(' and ', array_map(static fn (array $name): string => '#' === $name[1]
            ? '@id="' . $name[2] . '"'
            : 'contains(concat(" ",normalize-space(@class)," ")," ' . $name[2] . ' ")', $names));
        $found = array();
        foreach ($documents as $document) foreach ((new DOMXPath($document))->query('//*[' . $test . ']') ?: array() as $element) if ($element instanceof DOMElement) $found[] = $element;

        return $found;
    }
}
