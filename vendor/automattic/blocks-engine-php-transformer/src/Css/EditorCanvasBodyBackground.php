<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Restores source body defaults suppressed by core's body rule.
 *
 * Core also resets the UA's 8px body margin on the frontend and in the editor.
 * Restore only sides the resolved author cascade leaves unset; an authored
 * margin, including zero, must remain in control.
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
 *
 * A body with a block-axis margin and no padding or border there shares that
 * margin with its first and last in-flow children: `body{margin:8px}` above
 * `.content{margin:35px auto}` starts the content at y=35, not 43. The import
 * nests the content in core/post-content, which core makes a `flow-root`
 * formatting context, so the two margins stack instead. The source has no such
 * wrapper, so the post content rendered by the page goes back to `block`,
 * letting the margins collapse through it as they do in the source. Post
 * content inside a query loop card keeps core's containment.
 */
final class EditorCanvasBodyBackground
{
    public const RULE = ':root body.editor-styles-wrapper{background-color:revert-layer}';
    public const TRANSPARENT_BODY_RULE = ':root body{background-color:transparent;background-image:none}';
    public const COLLAPSING_POST_CONTENT_RULE = '.wp-site-blocks .wp-block-post-content:where(:not(.wp-block-post *)){display:block}';

    /**
     * @param array<string, string>|null $bodyDeclarations Resolved source author declarations.
     * @param bool $ownsBody Whether this compile's body is the route's document body. A shared
     *                       shell is compiled in a synthetic document that keeps only the
     *                       stylesheets common to its member routes, so the margin its body
     *                       resolves is no member's; each member route restores its own.
     */
    public function supportCss(string $stylesheet, ?array $bodyDeclarations = null, bool $htmlOwnedCanvas = false, bool $ownsBody = true): string
    {
        if ($htmlOwnedCanvas) {
            return self::TRANSPARENT_BODY_RULE . $this->supportCss($stylesheet, $bodyDeclarations, false, $ownsBody);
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
        if ($ownsBody && null !== $bodyDeclarations && self::collapsesBlockMargins($bodyDeclarations)) {
            $css .= self::COLLAPSING_POST_CONTENT_RULE;
        }
        if ($ownsBody && null !== $bodyDeclarations && ! isset($bodyDeclarations['margin'])) {
            $margin = '';
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $property = 'margin-' . $side;
                if (! isset($bodyDeclarations[$property])) {
                    $margin .= $property . ':8px;';
                }
            }
            if ('' !== $margin) {
                $css .= 'body,body.editor-styles-wrapper{' . rtrim($margin, ';') . '}';
            }
        }

        return $css;
    }

    /**
     * Whether the source body shares a nonzero top or bottom margin with its
     * children: it stays a block box without nonzero padding or border on
     * that side. An unset margin side is the UA's 8px.
     *
     * @param array<string, string> $declarations
     */
    private static function collapsesBlockMargins(array $declarations): bool
    {
        if (! in_array(strtolower(trim($declarations['display'] ?? 'block')), array('block', 'list-item'), true)) {
            return false;
        }
        $unimportant = static fn (string $value): string => trim((string) preg_replace('/!\s*important\s*$/i', '', $value));
        $margin = CssValueSplitter::splitTopLevelWhitespace($unimportant($declarations['margin'] ?? '8px'));
        foreach (array('top' => $margin[0] ?? '', 'bottom' => $margin[2] ?? $margin[0] ?? '') as $side => $shorthand) {
            if (1 === preg_match('/^0(?:\.0*)?[a-z%]*$/i', $unimportant($declarations['margin-' . $side] ?? $shorthand))) {
                continue;
            }
            $boxed = false;
            foreach ($declarations as $property => $declared) {
                if (1 !== preg_match('/^(?:0(?:\.0*)?[a-z%]*|none|hidden)$/i', $unimportant($declared)) && 1 === preg_match('/^(?:padding|border)(?:-' . $side . '|-block(?:-' . ('top' === $side ? 'start' : 'end') . ')?)?(?:-width|-style)?$|^border-(?:width|style)$/', $property)) {
                    $boxed = true;
                    break;
                }
            }
            if (! $boxed) {
                return true;
            }
        }

        return false;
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
