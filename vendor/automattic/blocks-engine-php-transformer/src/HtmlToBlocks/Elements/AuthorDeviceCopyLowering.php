<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationLinkDeviceCopies;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutGeometryState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;
use DOMXPath;

/**
 * One document can ship the same content twice, a desktop copy and a mobile
 * copy, with media queries showing exactly one copy at each width. Lowered
 * as written, the page holds two editable blocks, and editing one leaves the
 * other width's copy stale.
 *
 * Sibling copies with the same structure, text and image sources whose own
 * `display` never shows both at one width become one: the copy shown
 * at rest stays (the first when both or neither are), and at the widths only
 * the dropped copy showed, each kept element takes the declarations the
 * dropped copy resolved to there, as conditional carrier rules. Copies visible
 * at the same width are repeated content and stay separate. So do copies with
 * other content between them: one block cannot hold both places in the reading
 * order. When only one copy breaks its text with `<br>`, the kept copy holds
 * the breaks and hides them where the other copy showed. A rule that hides a
 * box the carrier cannot show again keeps both copies. The kept copy gives up a
 * capture's device-only class; variants a capture tags with device attributes
 * are owned elsewhere.
 *
 * Inside a `<nav>`, copies of one link become one too, even when their wrappers
 * differ ({@see NavigationLinkDeviceCopies}). There the copy hidden at rest
 * stays when only its boxes can carry both presentations, and both stay when
 * neither copy's can. Whole menus are left to navigation.
 */
final class AuthorDeviceCopyLowering
{
    /**
     * Elements whose block renders them as its own box, which holds the carrier
     * class. A rule for any other element (an image, a caption, a button, a
     * table cell, a lone span) is projected onto a box the block generates.
     */
    private const CARRIER_TAGS = array(
        'address', 'article', 'aside', 'blockquote', 'div', 'figure', 'footer', 'header', 'main', 'section',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'ol', 'p', 'ul',
    );

    private readonly NavigationLinkDeviceCopies $navigationLinks;

    /** @var list<array{0: DOMElement, 1: string}> Every element with its node path from before the first fold. */
    private array $sourcePaths = array();

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly LayoutGeometryState $geometry,
        private readonly AuthorSelectorProjectionState $projections
    ) {
        $this->navigationLinks = new NavigationLinkDeviceCopies($styleResolver->conditionalStyle());
    }

    /** Whether any copy was dropped. */
    public function lower(DOMElement $root, string $authorCss): bool
    {
        // Without a media query no copy can be hidden at some width only.
        if (false === stripos($authorCss, '@media')) return false;
        $folded = false;
        $this->sourcePaths = array();
        $parents = array();
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && $element->childElementCount > 1) $parents[] = $element;
        }
        foreach ($parents as $parent) {
            if (!$parent->isConnected) continue;
            $copies = array();
            foreach (iterator_to_array($parent->childNodes) as $child) {
                if (!$child instanceof DOMElement || $child->hasAttribute('hidden') || SourceDom::isDeviceVisibilityCarrier($child) || SourceDom::isDocumentVariantRoot($child)) continue;
                $signature = $this->signature($child);
                $isLink = null === $signature;
                $signature ??= $this->navigationLinks->signature($child);
                if (null === $signature) continue;
                foreach ($copies[$signature] ?? array() as $index => $kept) {
                    if (self::separated($kept, $child)) continue;
                    // The copy shown at rest stays: the editor and the design
                    // system read an element's resting presentation.
                    $keepLater = !$this->showsAtRest($kept) && $this->showsAtRest($child);
                    $folds = $keepLater ? $this->fold($child, $kept, $isLink) : $this->fold($kept, $child, $isLink);
                    if (!$folds && $isLink) {
                        $keepLater = !$keepLater;
                        $folds = $keepLater ? $this->fold($child, $kept, true) : $this->fold($kept, $child, true);
                    }
                    if ($folds) {
                        if ($keepLater) $copies[$signature][$index] = $child;
                        $folded = true;
                        continue 2;
                    }
                }
                $copies[$signature][] = $child;
            }
        }

        // Selector markers are recorded by node path, and dropping a copy
        // renumbers the elements after it.
        if ($folded) {
            $moves = array();
            foreach ($this->sourcePaths as [$element, $path]) $moves[$path] = $element->isConnected ? $element->getNodePath() : null;
            $this->projections->moveSourcePaths($moves);
            $this->sourcePaths = array();
        }

        return $folded;
    }

    private function rememberSourcePaths(DOMElement $element): void
    {
        if (array() !== $this->sourcePaths) return;
        foreach ($element->ownerDocument->getElementsByTagName('*') as $node) $this->sourcePaths[] = array($node, $node->getNodePath() ?? '');
    }

    /**
     * Structure, text and image sources, or null for a copy with neither text
     * nor media. Copies holding links are menus and chrome, which navigation
     * and global shell normalization own; a single navigation link has its own
     * signature.
     */
    private function signature(DOMElement $element): ?string
    {
        $text = self::text($element, ' ');
        $parts = array(strtolower($element->tagName));
        $media = false;
        foreach (array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'))) as $index => $descendant) {
            $tag = strtolower($descendant->tagName);
            if ('nav' === $tag || ('a' === $tag && $descendant->hasAttribute('href'))) return null;
            if (0 < $index && 'br' !== $tag) $parts[] = $tag;
            if ('img' === $tag) {
                $parts[] = $descendant->getAttribute('src');
                $media = true;
            }
        }

        return '' === $text && !$media ? null : $text . "\0" . implode("\0", $parts);
    }

    /** Whitespace-normalized text with `$break` for each line break. */
    private static function text(DOMElement $element, string $break): string
    {
        $text = '';
        foreach ((new DOMXPath($element->ownerDocument))->query('.//text()|.//br', $element) ?: array() as $node) {
            $text .= $node instanceof DOMElement ? $break : $node->nodeValue;
        }

        return trim((string) preg_replace(array('/\s+/u', '/ ?\x00 ?/'), array(' ', "\0"), $text));
    }

    /** @return list<DOMElement> The element and its descendants, line breaks only on request. */
    private static function elements(DOMElement $element, bool $breaks): array
    {
        return array_values(array_filter(
            array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'))),
            static fn (DOMElement $node): bool => $breaks || 'br' !== strtolower($node->tagName)
        ));
    }

    /** Whether the element's own unconditional `display` draws a box. */
    private function showsAtRest(DOMElement $element): bool
    {
        return 'none' !== CssValueInspector::declared($this->styleResolver->resolvedPresentationDeclarations($element), 'display');
    }

    /** Whether an element or text stands between two siblings, `$first` leading. */
    private static function separated(DOMElement $first, DOMElement $second): bool
    {
        for ($node = $first->nextSibling; null !== $node && $node !== $second; $node = $node->nextSibling) {
            if ($node instanceof DOMElement) {
                if (!in_array(strtolower($node->tagName), array('script', 'style', 'template'), true)) return true;
            } elseif (XML_COMMENT_NODE !== $node->nodeType && '' !== trim((string) $node->textContent)) {
                return true;
            }
        }

        return false;
    }

    /** Drop `$copy` into `$kept` when their visibility never overlaps. */
    private function fold(DOMElement $kept, DOMElement $copy, bool $isLink): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $keptBreaks = !$isLink && 0 < $kept->getElementsByTagName('br')->length;
        $copyBreaks = !$isLink && 0 < $copy->getElementsByTagName('br')->length;
        $sameBreaks = $keptBreaks === $copyBreaks;
        if ($sameBreaks && $keptBreaks && self::text($kept, "\0") !== self::text($copy, "\0")) return false;
        $pairs = $isLink ? $this->navigationLinks->pairs($kept, $copy) : array_map(
            static fn (DOMElement $keptElement, DOMElement $copyElement): array => array($keptElement, $copyElement, '', false),
            self::elements($kept, $sameBreaks),
            self::elements($copy, $sameBreaks)
        );
        if (null === $pairs) return false;
        // The kept copy can take the breaks only into plain text.
        $broken = $sameBreaks || !$copyBreaks ? array() : array_filter($pairs, static fn (array $pair): bool => 0 < (new DOMXPath($pair[1]->ownerDocument))->query('br', $pair[1])->length);
        foreach ($broken as [$keptElement]) {
            if (0 < $keptElement->childElementCount) return false;
        }
        $widths = array(StyleResolver::MOBILE_REFERENCE_WIDTH);
        foreach ($pairs as [$keptElement, $copyElement]) {
            foreach (array_filter(array($keptElement, $copyElement)) as $element) {
                array_push($widths, ...$conditional->propertyViewportWidths($element, array_keys($conditional->authorDeclaredValuesAtAnyViewport($element, null))));
            }
        }
        $widths = array_values(array_unique($widths, SORT_REGULAR));
        sort($widths, SORT_NUMERIC);

        // Per width the dropped copy shows at, what each kept element must restate.
        $restated = $unbroken = array();
        $keptShows = $copyShows = false;
        foreach ($widths as $index => $width) {
            $keptVisible = $conditional->displaysAtWidth($kept, $width);
            $copyVisible = $conditional->displaysAtWidth($copy, $width);
            if ($keptVisible && $copyVisible) return false;
            $keptShows = $keptShows || $keptVisible;
            $copyShows = $copyShows || $copyVisible;
            if (!$sameBreaks && ($keptBreaks ? $copyVisible : $keptVisible)) $unbroken[$index] = array('display' => 'none');
            if (!$copyVisible) continue;
            foreach ($pairs as $path => [$keptElement, $copyElement, $display]) {
                if (!$isLink
                    && !in_array(strtolower($keptElement->tagName), self::CARRIER_TAGS, true)
                    && !$conditional->displaysAtWidth($keptElement, $width)
                    && $conditional->displaysAtWidth($copyElement, $width)
                ) return false;
                // A declaration only the kept copy makes is reverted to what
                // the dropped copy had without it.
                $keptDeclarations = $conditional->resolvedDeclarationsAtWidth($keptElement, $width);
                $declarations = array_diff_assoc(
                    (null === $copyElement ? array('display' => $display) : $conditional->resolvedDeclarationsAtWidth($copyElement, $width))
                        + array_fill_keys(array_keys($keptDeclarations), 'revert'),
                    $keptDeclarations
                );
                if (array() !== $declarations) $restated[$path][$index] = $declarations;
            }
        }
        if (!$keptShows || !$copyShows) return false;
        if ($isLink && !$this->restatesSafely($pairs, $restated)) return false;

        $this->rememberSourcePaths($kept);
        foreach ($broken as [$keptElement, $copyElement]) {
            $keptElement->textContent = '';
            foreach (iterator_to_array($copyElement->childNodes) as $child) $keptElement->appendChild($child->cloneNode(true));
        }
        if (!$sameBreaks) {
            // A hidden break must still separate the words around it.
            foreach (iterator_to_array($kept->getElementsByTagName('br')) as $break) $break->parentNode?->insertBefore($break->ownerDocument->createTextNode(' '), $break);
        }

        // The kept copy now stands for both devices.
        $kept->setAttribute('class', implode(' ', array_filter(SourceDom::classNames($kept), static fn (string $class): bool => !CaptureEvidence::isDeviceIslandClass($class))));

        $breakRules = $this->css($widths, $unbroken, static fn (array $declarations): string => ".\0 br{" . self::important($declarations) . '}');
        foreach ($restated + array(0 => array()) as $path => $byWidth) {
            $element = $pairs[$path][0];
            $isAnchor = $isLink && 'a' === strtolower($element->tagName);
            $css = $this->css($widths, $byWidth, static fn (array $declarations): string => ".\0{" . self::important($declarations) . '}' . ($isAnchor ? self::bareLinkContentRule($declarations) : ''));
            if (0 === $path) $css .= $breakRules;
            if ('' === $css) continue;
            // Source classes pass into className; generated geometry carriers do not.
            $carrier = EngineMarker::DEVICE_COPY_CLASS_PREFIX . substr(hash('sha256', $css), 0, 16);
            // The rule loads before author styles, so it needs an ID's weight to
            // win over an `!important` rule that hides the kept copy.
            $this->geometry->registerRule($carrier, str_replace("\0", $carrier . ':not(#' . $carrier . ')', $css));
            $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $carrier));
        }
        $copy->parentNode?->removeChild($copy);
        if ($isLink) $this->navigationLinks->dropNestedEmptyBoxes($kept);

        return true;
    }

    /** @param array<string, string> $declarations */
    private static function important(array $declarations): string
    {
        return implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . preg_replace('/\s*!important\s*$/i', '', $value) . '!important', array_keys($declarations), $declarations));
    }

    /**
     * Whether a link's restated presentation renders and leaves its states
     * working. The carrier outranks every normal rule, so it must not restate a
     * property a shared `:hover` rule changes, and a state or generated box
     * only one copy has cannot be restated at all. A label element author
     * styles never address loses its class when the label is reduced.
     *
     * @param list<array{0: DOMElement, 1: ?DOMElement, 2: string, 3: bool}> $pairs
     * @param array<int, array<int, array<string, string>>> $restated
     */
    private function restatesSafely(array $pairs, array $restated): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        foreach ($pairs as $path => [$keptElement, $copyElement, , $isLabel]) {
            $states = $conditional->stateAndPseudoElementDeclarations($keptElement);
            if ($states !== (null === $copyElement ? array() : $conditional->stateAndPseudoElementDeclarations($copyElement))) return false;
            if (!isset($restated[$path])) continue;
            if ($isLabel && !$this->navigationLinks->isStyled($keptElement)) return false;
            if (array() !== array_intersect_key(array_merge(...array_values($restated[$path])), array_merge(...array_values($states)))) return false;
        }

        return true;
    }

    /**
     * A bare link's class lands on the navigation item, while the kept copy's
     * padding, background and text styles also reach the link inside it. The
     * item paints the restated box, so the link gives those up.
     *
     * @param array<string, string> $declarations
     */
    private static function bareLinkContentRule(array $declarations): string
    {
        $content = array();
        foreach (array_keys($declarations) as $property) {
            if (1 === preg_match('/^(?:padding|background)/', $property)) $content[$property] = 'initial';
            elseif (1 === preg_match('/^(?:color|font|letter-spacing|line-height|text-|white-space|word-)/', $property)) $content[$property] = 'inherit';
        }

        return array() === $content ? '' : ".wp-block-navigation-item.\0>.wp-block-navigation-item__content{" . self::important($content) . '}';
    }

    /**
     * The rules restating each width's declarations, in their media queries.
     *
     * @param list<float> $widths
     * @param array<int, array<string, string>> $byWidth
     * @param callable(array<string, string>): string $rules
     */
    private function css(array $widths, array $byWidth, callable $rules): string
    {
        $css = '';
        foreach ($this->ranges($widths, $byWidth) as [$query, $declarations]) {
            $css .= '' === $query ? $rules($declarations) : '@media ' . $query . '{' . $rules($declarations) . '}';
        }

        return $css;
    }

    /**
     * Consecutive sampled widths restating the same declarations, as media
     * queries. A range ends just before the next sampled width.
     *
     * @param list<float> $widths
     * @param array<int, array<string, string>> $byWidth
     * @return list<array{0: string, 1: array<string, string>}>
     */
    private function ranges(array $widths, array $byWidth): array
    {
        $ranges = array();
        $last = count($widths) - 1;
        foreach ($byWidth as $index => $declarations) {
            $previous = array() === $ranges ? null : $ranges[ count($ranges) - 1 ];
            if (null !== $previous && $previous[1] === $index - 1 && $previous[2] === $declarations) {
                $ranges[ count($ranges) - 1 ][1] = $index;
                continue;
            }
            $ranges[] = array($index, $index, $declarations);
        }

        return array_map(static function (array $range) use ($widths, $last): array {
            $features = array();
            if (0 < $range[0]) $features[] = '(min-width:' . $widths[ $range[0] ] . 'px)';
            if ($last > $range[1]) $features[] = '(max-width:' . ($widths[ $range[1] + 1 ] - 0.02) . 'px)';
            return array(implode(' and ', $features), $range[2]);
        }, $ranges);
    }
}
