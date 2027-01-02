<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * The delivered form of rich-text carrier selectors.
 *
 * While documents compile, a rule cannot know how its carrier will be
 * emitted, so RichTextMarkerSelector names each one three ways: a `<mark>`
 * whose style holds the marker (once before a `;`, once at the end, so that
 * `…-1` never selects `…-10`), and any element with the marker in a data
 * attribute. Once every marker of the site is known, a spelling no emitted
 * carrier has matches nothing and leaves; and a marker no other one extends
 * needs no style boundary: one `mark[style*="<marker>"]` selects the same
 * elements. Only a pair inside one `:where()` list is folded, so specificity
 * is unchanged. The data attribute holds nothing but a marker, so its test
 * leaves out the prefix every marker shares: the fixed-length hash after it
 * still ends no other marker. Run it after the passes that read carriers in their compiled
 * form (CssSelectorListCompactor::RICHTEXT_CARRIER).
 */
final class RichTextCarrierSelectors
{
    private const MARKER = 'blocks-engine-richtext-[a-f0-9]{12}-[0-9]+';

    private const MARK = '/^mark\[style([*$])="--blocks-engine-richtext-marker:(' . self::MARKER . ');?"\]$/D';

    private const STYLE = 'style';

    private const DATA = 'data';

    /** One carrier's attribute test, in either spelling. */
    private const ATTRIBUTE = '/\[(?:style[*$]="--blocks-engine-richtext-marker:(' . self::MARKER . ');?"|data-blocks-engine-richtext-marker="(' . self::MARKER . ')")\]/';

    /**
     * @param list<array<string,mixed>> $assets
     * @param string $emitted Every markup, declaration and record that can carry a marker.
     * @param bool $respelled Whether the importer can print a `<mark>` style marker as a data attribute (a live product price replacing its marked text). It never does the reverse.
     * @return list<array<string,mixed>>
     */
    public static function fold(array $assets, string $emitted, bool $respelled = false): array
    {
        $extended = self::extended($emitted);
        $spellings = self::spellings($emitted);
        if ($respelled) foreach ($spellings as $marker => $forms) if (isset($forms[self::STYLE])) $spellings[$marker][self::DATA] = true;
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference']) || !str_contains($asset['content'], 'blocks-engine-richtext-marker')) continue;
            // A marker only one spelling of which is emitted keeps that one.
            $content = self::withoutCarriers($asset['content'], static fn (string $marker, string $spelling): bool => isset($spellings[$marker]) && !isset($spellings[$marker][$spelling]));
            $content = (new CssStylesheetTransformer())->transform($content, static fn (string $prelude): string => self::foldPrelude($prelude, $extended));
            if ($content !== $asset['content']) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        return $assets;
    }

    /** @return array<string,true> Every marker the text names. */
    public static function markers(string $text): array
    {
        return preg_match_all('/' . self::MARKER . '/', $text, $matches) ? array_fill_keys($matches[0], true) : array();
    }

    /**
     * The stylesheet without selector arms that require a carrier of one of
     * $markers, in any spelling.
     *
     * @param array<string,true> $markers
     */
    public static function withoutMarkers(string $css, array $markers): string
    {
        return array() === $markers ? $css : self::withoutCarriers($css, static fn (string $marker): bool => isset($markers[$marker]));
    }

    /**
     * Each absent carrier test is read as a required stand-in class, which
     * weighs the same, so AbsentCarrierSelectors decides which arms and
     * alternatives leave exactly as it does for an absent class. Stand-ins it
     * leaves where they decide nothing (inside `:not()` or `:has()`) are
     * restored.
     *
     * @param callable(string,string):bool $absent
     */
    private static function withoutCarriers(string $css, callable $absent): string
    {
        $prefix = '.be-absent-carrier-' . substr(hash('sha256', $css), 0, 12) . '-';
        $tests = array();
        $marked = preg_replace_callback(self::ATTRIBUTE, static function (array $match) use ($absent, $prefix, &$tests): string {
            $marker = '' !== $match[1] ? $match[1] : $match[2];
            if (!$absent($marker, '' !== $match[1] ? self::STYLE : self::DATA)) return $match[0];
            $tests[] = $match[0];
            return $prefix . (count($tests) - 1);
        }, $css);
        if (null === $marked || array() === $tests) return $css;
        $standIn = '/' . preg_quote($prefix, '/') . '(\d+)(?![\w-])/';
        $pruned = AbsentCarrierSelectors::withoutArmsRequiring($marked, $standIn);
        return preg_replace_callback($standIn, static fn (array $match): string => $tests[(int) $match[1]], $pruned) ?? $css;
    }

    /**
     * How the emitted text spells each marker. A marker also named any other
     * way (a record a runtime reads and prints itself) is left out: how it
     * is rendered is not known here.
     *
     * @return array<string,array<string,true>>
     */
    private static function spellings(string $emitted): array
    {
        preg_match_all('/(?:((?:-|\\\\*u002d){2}blocks-engine-richtext-marker:\s*)|(data-blocks-engine-richtext-marker=(?:\\\\*"|\\\\*u0022)))?(' . self::MARKER . ')/', $emitted, $matches, PREG_SET_ORDER);
        $spellings = $unknown = array();
        foreach ($matches as $match) {
            if ('' !== $match[1]) $spellings[$match[3]][self::STYLE] = true;
            elseif ('' !== $match[2]) $spellings[$match[3]][self::DATA] = true;
            else $unknown[$match[3]] = true;
        }
        return array_diff_key($spellings, $unknown);
    }

    /** @param array<string,true> $extended */
    private static function foldPrelude(string $prelude, array $extended): string
    {
        $carrier = CssSelectorListCompactor::RICHTEXT_CARRIER;
        $folded = preg_replace_callback('/(?<=:where\()' . $carrier . '(?:,' . $carrier . ')+(?=\))/', static function (array $list) use ($extended): string {
            $carriers = explode(',', $list[0]);
            $forms = array();
            foreach ($carriers as $carrier) if (preg_match(self::MARK, $carrier, $mark)) $forms[$mark[2]][$mark[1]] = true;
            $folded = array();
            foreach ($carriers as $carrier) {
                if (preg_match(self::MARK, $carrier, $mark) && 2 === count($forms[$mark[2]]) && !isset($extended[$mark[2]])) $carrier = 'mark[style*="' . $mark[2] . '"]';
                $folded[$carrier] = true;
            }
            return implode(',', array_keys($folded));
        }, $prelude) ?? $prelude;
        return preg_replace('/\[data-blocks-engine-richtext-marker\K="blocks-engine-richtext-(?=[a-f0-9]{12}-[0-9]+"\])/', '$="', $folded) ?? $folded;
    }

    /**
     * Markers that are the beginning of another emitted marker.
     *
     * @return array<string,true>
     */
    private static function extended(string $emitted): array
    {
        preg_match_all('/' . self::MARKER . '/', $emitted, $matches);
        $extended = array();
        foreach (array_unique($matches[0]) as $marker) {
            for ($prefix = substr($marker, 0, -1); ctype_digit(substr($prefix, -1)) && 1 === preg_match('/^' . self::MARKER . '$/D', $prefix); $prefix = substr($prefix, 0, -1)) $extended[$prefix] = true;
        }
        return $extended;
    }
}
