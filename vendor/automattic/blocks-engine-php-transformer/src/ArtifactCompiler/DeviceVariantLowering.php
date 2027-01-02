<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * Runs the HTML compiler on one device variant wrapper after shared chrome is
 * paired. The site plan does not depend on conversion, so it asks for the
 * group here instead of restating how a wrapper lowers.
 */
final class DeviceVariantLowering
{
    private readonly HtmlTransformer $transformer;

    public function __construct()
    {
        $this->transformer = new HtmlTransformer();
    }

    /**
     * @param array<string,mixed> $attributes The wrapper's `class`, `id`, `style` and device tags.
     * @param string $css Author stylesheets that dress the wrapper.
     * @param bool $selectsDocument Whether the capture's selected document, not a viewport, shows the variant.
     * @return array{markup:string,assets:array<int,array<string,mixed>>} Block markup around placeholder content, and its generated assets.
     */
    public function lower(string $tagName, array $attributes, bool $empty, string $css, bool $selectsDocument, string $source): array
    {
        $html = '<' . $tagName;
        foreach ($attributes as $name => $value) $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        // Two blocks keep the wrapper from folding into a sole child.
        $html .= '>' . ($empty ? '' : '<p>a</p><p>b</p>') . '</' . $tagName . '>';
        $gate = $selectsDocument ? '<style ' . CaptureEvidence::DEVICE_VISIBILITY . '="">html[' . CaptureEvidence::SELECTED_DOCUMENT . '] a{}</style>' : '';
        // The wrapper is the whole document here: an arm that requires a class,
        // ID, type or attribute it lacks matches nothing in it. Analyzing every
        // such arm of the site's stylesheets for each wrapper dominated the
        // compose heap. The placeholder text is no evidence, so it stays out.
        $document = '<html><head></head><body>' . str_replace(array('<p>a</p>', '<p>b</p>'), '<p></p>', $html) . '</body></html>';
        $reachableCss = UnreachableSelectorPruner::forDocument($document)->prune($css) . self::typeEvidence($css, $tagName);
        $result = $this->transformer->transform($html, array(
            'source' => 'device-variant:' . $source,
            'static_css' => $reachableCss,
            'declarative_state_html' => $gate . $html,
            'skip_author_stylesheet_materialization' => true,
            'shared_chrome_paired' => true,
        ))->toArray();

        return array('markup' => trim((string) ($result['serialized_blocks'] ?? '')), 'assets' => $result['assets'] ?? array());
    }

    /**
     * The compiler marks an element whose type any author arm selects by, even
     * one that matches nothing. The first such arm, without declarations,
     * keeps that marker while the arms themselves are pruned.
     */
    private static function typeEvidence(string $css, string $tagName): string
    {
        $evidence = '';
        $named = '/(?<![\w-])' . preg_quote($tagName, '/') . '(?![\w-])/i';
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use ($tagName, $named, &$evidence): void {
            if ('' !== $evidence || 1 !== preg_match($named, $prelude)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                if (1 !== preg_match($named, $selector)) continue;
                foreach (CssSelectorMatcher::parse($selector)['type_spans'] ?? array() as $span) {
                    if ($tagName !== strtolower($span['name'])) continue;
                    $evidence = "\n" . trim($selector) . '{}';
                    return;
                }
            }
        });
        return $evidence;
    }
}
