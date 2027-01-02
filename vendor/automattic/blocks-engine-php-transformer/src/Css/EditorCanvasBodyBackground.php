<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/**
 * Restores source body defaults suppressed by core's body rule.
 *
 * Core also resets the UA's 8px body margin on the frontend and in the editor.
 * Restore only sides the resolved author cascade leaves unset; an authored
 * margin, including zero, must remain in control. The obsolete margin attributes
 * of `<body>` (`marginwidth`, `topmargin`, ...) replace the 8px default.
 *
 * Gutenberg's editor iframe document starts with an unlayered fallback,
 * `:where(body){margin:0;background-color:white}`. Unlayered declarations win
 * over every layered one whatever their specificity, so an author who paints
 * the document inside a cascade layer (Tailwind's `@layer base{body{…}}`) gets
 * the right ground on the frontend, where nothing competes, and a white canvas
 * in the editor, where everything drawn for a dark ground disappears.
 *
 * `revert-layer` in an unlayered rule rolls the property back to the layered
 * author cascade, which restores the frontend's precedence. It is emitted only
 * when a layered author rule paints `body` and no unlayered author rule does:
 * an unlayered author background already beats the zero-specificity fallback,
 * and without any layered background the fallback is the right answer.
 *
 * A source may paint the canvas on `html` and leave `body` transparent. Core
 * still paints the theme's root background on `body`; the html background then
 * no longer propagates past it, so body's box covers every negative-z layer of
 * the root stacking context (a fixed `body::before` backdrop). The source body
 * stays transparent, on the frontend and on the editor's canvas body.
 * Site planning drops this rule again when Global Styles can own that canvas
 * (PresetThemeStyles::yieldCanvas()).
 *
 * The import nests a page's content in core/post-content, which core makes a
 * `flow-root` formatting context. The source has no such wrapper, so the post
 * content rendered by the page goes back to `block`. A new formatting context
 * changes layout in two ways the source never shows. A body with a block-axis
 * margin and no padding or border there shares that margin with its first and
 * last in-flow children: `body{margin:8px}` above `.content{margin:35px auto}`
 * starts the content at y=35, but the margins stack to 43 through flow-root.
 * And a float the header leaves in the root flow (a floated full-width column
 * that overhangs its header by a pixel) pushes a formatting context beside it,
 * into the page gutter, where the source content just flows under it. Post
 * content inside a query loop card keeps core's containment.
 *
 * A body that is a flex column at least a viewport high hands its spare height
 * to the header, content or footer that asks for it (`main{flex:1}`, a footer
 * with `margin-top:auto`). The import puts `.wp-site-blocks` and post content
 * between them, and neither passes the height on: a short page ends in a gap
 * below its footer. On the front end `.wp-site-blocks` takes over the body's
 * flex container, and post content gives up its box as the template part
 * wrappers do, so the source's flex items are flex items of one container
 * again. The values are inherited from body, so an author rule that changes
 * its layout under a condition changes the wrapper's too.
 */
final class EditorCanvasBodyBackground
{
    public const RULE = ':root body.editor-styles-wrapper{background-color:revert-layer}';
    public const TRANSPARENT_BODY_RULE = ':root body{background-color:transparent;background-image:none}';
    public const POST_CONTENT_FLOW_RULE = '.wp-site-blocks .wp-block-post-content:where(:not(.wp-block-post *)){display:block}';
    private const FRONTEND_SITE_BLOCKS = 'body:not(.editor-styles-wrapper):not(.wp-admin)>.wp-site-blocks';
    public const VIEWPORT_SHELL_RULES = self::FRONTEND_SITE_BLOCKS . '{display:inherit;flex-direction:inherit;align-items:inherit;justify-content:inherit;gap:inherit;align-self:stretch;flex:auto}'
        . self::FRONTEND_SITE_BLOCKS . '>.wp-block-post-content{display:contents}';

    /**
     * @param array<string, string>|null $bodyDeclarations Resolved source author declarations.
     * @param bool $ownsBody Whether this compile's body is the route's document body. A shared
     *                       shell is compiled in a synthetic document that keeps only the
     *                       stylesheets common to its member routes, so the margin its body
     *                       resolves is no member's; each member route restores its own.
     * @param bool $viewportShell Whether the body is a flex column with a viewport minimum height.
     * @param array<string, int> $marginHints Side => px from the body's own margin attributes.
     */
    public function supportCss(string $stylesheet, ?array $bodyDeclarations = null, bool $htmlOwnedCanvas = false, bool $ownsBody = true, bool $viewportShell = false, array $marginHints = array()): string
    {
        if ($htmlOwnedCanvas) {
            return self::TRANSPARENT_BODY_RULE . $this->supportCss($stylesheet, $bodyDeclarations, false, $ownsBody, $viewportShell, $marginHints);
        }
        $layered = false;
        $unlayered = false;
        (new CssStylesheetTransformer())->visitStyleRules($stylesheet, static function (string $prelude, string $body, array $ancestors) use (&$layered, &$unlayered): void {
            if (array() === CssRuleAnalyzer::declarations($body, array('background', 'background-color')) || ! self::targetsBody($prelude)) {
                return;
            }
            foreach ($ancestors as $ancestor) {
                if (1 === preg_match('/^@layer\b/i', $ancestor)) {
                    $layered = true;
                    return;
                }
            }
            $unlayered = true;
        });

        $css = $layered && ! $unlayered ? self::RULE : '';
        if ($ownsBody && null !== $bodyDeclarations) {
            $css .= self::POST_CONTENT_FLOW_RULE . ($viewportShell ? self::VIEWPORT_SHELL_RULES : '');
        }
        if ($ownsBody && null !== $bodyDeclarations && ! isset($bodyDeclarations['margin'])) {
            $margin = '';
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $property = 'margin-' . $side;
                if (! isset($bodyDeclarations[$property])) {
                    $margin .= $property . ':' . ($marginHints[$side] ?? 8) . 'px;';
                }
            }
            if ('' !== $margin) {
                $css .= 'body,body.editor-styles-wrapper{' . rtrim($margin, ';') . '}';
            }
        }

        return $css;
    }

    /**
     * The page margin `<body>` states in attributes (HTML "The page").
     *
     * @return array<string, int> Side => px.
     */
    public static function marginHints(string $html): array
    {
        $body = 1 === preg_match('/<body\b[^>]*\b(?:marginwidth|marginheight|(?:top|right|bottom|left)margin)\s*=/i', $html)
            ? HtmlSerialization::parseDocument($html)->getElementsByTagName('body')->item(0)
            : null;
        if (null === $body) {
            return array();
        }
        $hints = array();
        $attributes = array(
            'top' => array('marginheight', 'topmargin'),
            'right' => array('marginwidth', 'rightmargin'),
            'bottom' => array('marginheight', 'bottommargin'),
            'left' => array('marginwidth', 'leftmargin'),
        );
        foreach ($attributes as $side => $names) {
            foreach ($names as $name) {
                if (1 === preg_match('/^\s*\+?(\d+)/', $body->getAttribute($name), $match)) {
                    $hints[$side] = (int) $match[1];
                    break;
                }
            }
        }

        return $hints;
    }

    /**
     * Whether a selector arm is the bare document root or body, also as engine
     * support CSS and the editor canvas spell it.
     */
    public static function isCanvasArm(string $selector): bool
    {
        return 1 === preg_match('/^(?:html|:root|(?:(?:html|:root)\s+)?body(?:\.editor-styles-wrapper)?)$/i', trim($selector));
    }

    /** Whether a selector list contains a selector whose subject is the document body. */
    private static function targetsBody(string $prelude): bool
    {
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            if (1 === preg_match('/^(?:(?:html|:root)\s*>?\s*)?body(?=$|[.#:\[])/i', trim($selector))) {
                return true;
            }
        }

        return false;
    }
}
