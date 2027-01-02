<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\Support\DeterministicRowDeduplicator;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlAttributeName;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;
use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use WeakMap;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * The engine's shared DOM reading vocabulary.
 *
 * Reading an attribute, counting element children, serializing inner HTML,
 * building a selector for an element — the small, exact operations that every
 * part of the transformer performs constantly.
 *
 * These are pure functions of their arguments. They are static deliberately:
 * a pure function needs no instance, so a caller needs no constructor argument
 * and no injected closure to reach one, and the package keeps one copy of
 * each operation instead of private duplicates free to disagree.
 *
 * Operations needing transform state accept it as an explicit argument
 * instead of reading it off an instance ({@see self::safeFallbackHtml()}
 * takes its tag-marker map as a parameter, for example), so they stay pure
 * functions too. Only genuinely stateful concerns (the WordPress runtime)
 * remain on {@see DomHelpersTrait}.
 */
final class SourceDom
{
    /** @var WeakMap<DOMDocument, array<string, list<DOMElement>>>|null Label `for` indexes while {@see self::withLabelIndex()} runs. */
    private static ?WeakMap $labelIndexes = null;

    private static int $labelIndexDepth = 0;

    private static int $labelScanVisits = 0;

    /** Inline declarations that keep content readable but unpainted and out of flow. */
    public const VISUALLY_HIDDEN_STYLE = 'position:absolute;top:0;left:0;width:1px;height:1px;padding:0;margin:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0';

    /**
     * A text label that is read but not painted. It gives a text-less control
     * its accessible name as content, which core blocks require to render.
     * The clip is inline so it holds without theme CSS. The label is pinned to
     * its containing block's origin: left at its static position inside a
     * scroller that is not positioned, it would escape that clip and widen
     * the page.
     */
    public static function visuallyHiddenLabel(string $label): string
    {
        return '<span class="screen-reader-text" style="' . self::VISUALLY_HIDDEN_STYLE . '">'
            . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
    }

    public static function anchorIsHeadingWrapped(DOMElement $anchor, DOMElement $boundary): bool
    {
        for ( $node = $anchor; $node instanceof DOMElement && ! $node->isSameNode($boundary); $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            if ( preg_match('/^h[1-6]$/', strtolower($node->tagName)) ) {
                return true;
            }
        }

        return false;
    }

    public static function nearestPreviousHeadingText(DOMElement $element): string
    {
        for ( $node = $element->previousSibling; $node instanceof DOMNode; $node = $node->previousSibling ) {
            if ( $node instanceof DOMElement && preg_match('/^h[1-6]$/i', $node->tagName) ) {
                return trim(preg_replace('/\s+/', ' ', $node->textContent ?? '') ?? '');
            }
        }

        return '';
    }

    /**
     * Upper bound for an inline SVG data image kept in preserved HTML. Matches
     * the data URL budget the document head applies to embedded links.
     */
    public const MAX_SVG_DATA_IMAGE_URL_BYTES = 1048576;

    /** HTML void elements: never an empty inline box with CSS geometry. */
    private const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );
    /** SVG definition elements that never render where they appear (SVG 2, 5.6 and 14). */
    private const NEVER_RENDERED_SVG_DEFINITIONS = array( 'clippath', 'filter', 'lineargradient', 'marker', 'mask', 'pattern', 'radialgradient', 'symbol' );

    public static function innerHtml(DOMElement $element, ?callable $inlineStyleFor = null, bool $keepEvidence = false): string
    {
        $element = self::canonicalizedSerializationClone($element, $inlineStyleFor, $keepEvidence);
        $html = '';
        foreach ( $element->childNodes as $child ) {
            $html .= $element->ownerDocument->saveHTML($child);
        }

        return trim($html);
    }

    /**
     * Serialize inner markup destined for a block attribute, carrying the author
     * selector markers the projected stylesheet already targets.
     *
     * Markup inlined into an attribute (a navigation label, a logo lockup) never
     * reaches the block tree, so {@see SourceBlockAttributeProjector} never merges
     * its projected marker classes into a `className`. The author rules for those
     * elements have already been rewritten onto those markers, so without this the
     * rewritten rule matches nothing and the element renders unstyled.
     *
     * Markers are stamped on the serialization clone, never on the source DOM, so
     * later selector matching still sees the authored classes.
     *
     * @param callable(DOMElement): list<string> $markersFor
     * @param (callable(DOMElement, DOMElement): void)|null $projectClone Adjusts the clone against its source.
     */
    public static function innerHtmlWithProjectedMarkers(DOMElement $element, callable $markersFor, ?callable $inlineStyleFor = null, ?callable $projectClone = null): string
    {
        $sourceDescendants = array();
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement ) {
                $sourceDescendants[] = $descendant;
            }
        }

        $clone = self::canonicalizedSerializationClone($element, $inlineStyleFor);
        if ( null !== $projectClone ) {
            $projectClone($element, $clone);
        }
        $index = 0;
        foreach ( $clone->getElementsByTagName('*') as $cloned ) {
            if ( ! $cloned instanceof DOMElement ) {
                continue;
            }
            $source = $sourceDescendants[$index] ?? null;
            ++$index;
            if ( ! $source instanceof DOMElement ) {
                continue;
            }
            $markers = array_values(array_filter($markersFor($source), static fn (string $marker): bool => '' !== $marker));
            if ( array() === $markers ) {
                continue;
            }
            $cloned->setAttribute('class', self::mergeClassNames($cloned->getAttribute('class'), ...$markers));
        }

        $html = '';
        foreach ( $clone->childNodes as $child ) {
            $html .= $clone->ownerDocument->saveHTML($child);
        }

        return trim($html);
    }

    public static function innerHtmlPreservingWhitespace(DOMElement $element, ?callable $inlineStyleFor = null): string
    {
        $element = self::canonicalizedSerializationClone($element, $inlineStyleFor);
        $html = '';
        foreach ( $element->childNodes as $child ) {
            $html .= $element->ownerDocument->saveHTML($child);
        }

        return $html;
    }

    /**
     * The element, or a detached clone of it without the whitespace that its
     * flex and grid containers never paint.
     *
     * A flex or grid container blockifies its children: each contiguous text
     * run becomes an anonymous item, and white space at the start and end of
     * an item is not rendered. RichText edits under `white-space: pre-wrap`,
     * so a serialized boundary space would be painted in the editor only.
     * Applies to the element itself and to each descendant container;
     * inline-layout content keeps its whitespace.
     *
     * Text that sits next to an empty inline box (a CSS-painted dot or rule
     * between two words) keeps one space on that side: the box is lowered to
     * an inline RichText carrier inside one paragraph, so dropping the space
     * would glue the words to it ("Paws<mark></mark>Whiskers").
     *
     * @param callable(DOMElement): bool $blockifiesChildren
     */
    public static function withoutBlockifiedBoundaryWhitespace(DOMElement $element, callable $blockifiesChildren): DOMElement
    {
        $sources = array( $element );
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            $sources[] = $descendant;
        }
        $clone = null;
        foreach ( $sources as $index => $source ) {
            $trims = array();
            foreach ( $source->childNodes as $position => $child ) {
                if ( ! $child instanceof DOMText || $child instanceof \DOMCdataSection ) {
                    continue;
                }
                $text = $child->data;
                $keepsCarrierSpace = '' !== trim($text, " \t\n\r\f");
                if ( ! self::adjacentTextRun($child, 'previousSibling') ) {
                    $trimmed = ltrim($text, " \t\n\r\f");
                    $text = $keepsCarrierSpace && $trimmed !== $text && self::adjacentEmptyInlineBox($child, 'previousSibling') ? ' ' . $trimmed : $trimmed;
                }
                if ( ! self::adjacentTextRun($child, 'nextSibling') ) {
                    $trimmed = rtrim($text, " \t\n\r\f");
                    $text = $keepsCarrierSpace && $trimmed !== $text && self::adjacentEmptyInlineBox($child, 'nextSibling') ? $trimmed . ' ' : $trimmed;
                }
                if ( $text !== $child->data ) {
                    $trims[$position] = $text;
                }
            }
            if ( array() === $trims || ! $blockifiesChildren($source) ) {
                continue;
            }
            $clone ??= $element->cloneNode(true);
            $target = 0 === $index ? $clone : $clone->getElementsByTagName('*')->item($index - 1);
            foreach ( $trims as $position => $text ) {
                $node = $target?->childNodes->item($position);
                if ( $node instanceof DOMText ) {
                    $node->data = $text;
                }
            }
        }

        return $clone instanceof DOMElement ? $clone : $element;
    }

    /** Whether a text node continues into a sibling text node (comments are transparent). */
    private static function adjacentTextRun(DOMText $text, string $direction): bool
    {
        for ( $node = $text->{$direction}; $node instanceof DOMNode; $node = $node->{$direction} ) {
            if ( XML_COMMENT_NODE !== $node->nodeType ) {
                return $node instanceof DOMText;
            }
        }

        return false;
    }

    /** Whether the nearest non-comment sibling is an empty inline box. */
    private static function adjacentEmptyInlineBox(DOMText $text, string $direction): bool
    {
        for ( $node = $text->{$direction}; $node instanceof DOMNode; $node = $node->{$direction} ) {
            if ( XML_COMMENT_NODE !== $node->nodeType ) {
                return $node instanceof DOMElement && self::isEmptyInlineBox($node);
            }
        }

        return false;
    }

    /**
     * Whether an element is an empty inline box: a non-void element holding
     * no text or elements (only whitespace and comments), which only CSS
     * sizes and paints, such as a dot between two words.
     */
    public static function isEmptyInlineBox(DOMElement $element): bool
    {
        if ( in_array(strtolower($element->tagName), self::VOID_TAGS, true) ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE !== $child->nodeType && ! ( $child instanceof DOMText && '' === trim($child->data, " \t\n\r\f") ) ) {
                return false;
            }
        }

        return true;
    }

    public static function outerHtml(DOMElement $element): string
    {
        $element = self::canonicalizedSerializationClone($element);
        return trim($element->ownerDocument->saveHTML($element) ?: '');
    }

    /** @param bool $keepEvidence Keep capture node identity, for a source document read against box-tree evidence. */
    public static function canonicalizedSerializationClone(DOMElement $element, ?callable $inlineStyleFor = null, bool $keepEvidence = false): DOMElement
    {
        $clone = $element->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) {
            throw new \LogicException('Cloning a DOMElement must produce a DOMElement.');
        }
        self::canonicalizeLinkUrls($clone);
        if (null !== $inlineStyleFor) self::projectInlineStyles($element, $clone, $inlineStyleFor);
        // Capture node identity binds evidence to the source document, not the output.
        if ( $keepEvidence ) return $clone;
        BoxTree::removeEvidenceAttributes($clone);
        return $clone;
    }

    /** Project against the original ancestry, never the detached serialization clone.
     * @param callable(DOMElement): string $inlineStyleFor
     */
    public static function projectInlineStyles(DOMElement $source, DOMElement $clone, callable $inlineStyleFor): void
    {
        $sources = self::subtreeElements($source);
        $targets = self::subtreeElements($clone);
        foreach ($sources as $index => $element) {
            if (!$element->hasAttribute('style')) continue;
            $style = $inlineStyleFor($element);
            if ($style === $element->getAttribute('style')) continue;
            if ('' === trim($style)) {
                $targets[$index]->removeAttribute('style');
            } else {
                $targets[$index]->setAttribute('style', $style);
            }
        }
    }

    /** Normalize inert CTA placeholders while the whole source document is available. */
    public static function normalizeHashbangPlaceholders(DOMElement $root): void
    {
        $xpath = new \DOMXPath($root->ownerDocument);
        // Do not rewrite a real authored section named "!".
        if ( 0 !== $xpath->query('//*[@id="!"] | //a[@name="!"]')->length ) {
            return;
        }
        foreach ( $root->getElementsByTagName('a') as $anchor ) {
            if ( '#!' === trim($anchor->getAttribute('href')) ) {
                // Keep the link editable without publishing a dangling target.
                $anchor->setAttribute('href', '#');
            }
        }
    }

    public static function canonicalizeLinkUrls(DOMElement $element): void
    {
        $anchors = 'a' === strtolower($element->tagName) ? array( $element ) : array();
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement ) {
                $anchors[] = $anchor;
            }
        }

        foreach ( $anchors as $anchor ) {
            if ( ! $anchor->hasAttribute('href') ) {
                continue;
            }

            if ( self::hasBlankHref($anchor) ) {
                $anchor->setAttribute('href', '');
                continue;
            }

            $href = LinkUrlSanitizer::sanitize($anchor->getAttribute('href'));
            if ( '' === $href ) {
                $anchor->removeAttribute('href');
                continue;
            }
            if ( $href !== $anchor->getAttribute('href') ) {
                $anchor->setAttribute('href', $href);
            }
        }
    }

    /**
     * A present but blank `href` is a same-document reference, which is not
     * the same thing as a missing or unsafe destination. Script-driven
     * controls commonly use it, and it keeps the link focusable.
     */
    public static function hasBlankHref(DOMElement $element): bool
    {
        return $element->hasAttribute('href') && '' === trim($element->getAttribute('href'), " \t\n\r\f");
    }

    /**
     * The `<map>` an image's `usemap` names, resolved as the HTML spec's
     * hash-name reference: the text after the first `#` names the first map
     * in tree order whose id or name equals it, case-sensitively.
     */
    public static function imageMap(DOMElement $image): ?DOMElement
    {
        $reference = self::attr($image, 'usemap');
        $hash = strpos($reference, '#');
        $name = false === $hash ? '' : substr($reference, $hash + 1);
        if ( '' === $name || null === $image->ownerDocument ) {
            return null;
        }
        foreach ( $image->ownerDocument->getElementsByTagName('map') as $map ) {
            if ( $name === $map->getAttribute('id') || $name === $map->getAttribute('name') ) {
                return $map;
            }
        }

        return null;
    }

    public static function attr(DOMElement $element, string $name): string
    {
        // getAttribute() already answers '' for an absent attribute.
        return $element->getAttribute($name);
    }

    /** Author naming only: capture plumbing must never feed identity heuristics. */
    public static function authorIdentityAttribute(DOMElement $element, string $name): string
    {
        $value = self::attr($element, $name);
        if ( 'id' === $name ) {
            return str_starts_with($value, CaptureEvidence::ATTRIBUTE_PREFIX) ? '' : $value;
        }
        if ( 'class' !== $name ) {
            return $value;
        }
        return implode(' ', array_values(array_filter(
            self::classNames($element),
            static fn (string $class): bool => ! str_starts_with($class, CaptureEvidence::ATTRIBUTE_PREFIX)
        )));
    }

    public static function safeAnchor(string $id): string
    {
        $id = trim($id);
        if ( '' === $id || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id) ) {
            return '';
        }

        return $id;
    }

    /**
     * A source id preserved onto Gutenberg's generic "HTML anchor" block
     * support (the `anchor` attribute, rendered as the block wrapper's `id`).
     *
     * Unlike {@see self::safeAnchor()} — which additionally requires a
     * CSS-identifier shape because its callers build `#id` selectors or
     * `class` tokens from the result — the `anchor` support has no such
     * constraint. `save()` writes it as a literal HTML attribute value, which
     * the block materializer already escapes with `htmlspecialchars()`
     * ({@see HtmlSerialization::attributes()}), so any non-empty,
     * control-character-free string round-trips safely and validates.
     *
     * This distinction matters because a same-document navigation target's id
     * is exactly the text a captured `href="#…"` fragment decodes to, and that
     * text is authored content, not a generated identifier — a human- or
     * builder-assigned name ("Section 10", "Contact Us") that commonly starts
     * with a digit or contains a space. Routing it through the CSS-identifier
     * rules of {@see self::safeAnchor()} silently drops it, which strands the
     * fragment link with nothing on the page for it to reach: the anchor
     * survives on the link but not on its target.
     */
    public static function anchorAttributeValue(string $id): string
    {
        $id = trim($id);
        if ( '' === $id || preg_match('/[\x00-\x1F\x7F]/', $id) ) {
            return '';
        }

        return $id;
    }

    /**
     * Identifier of an in-page jump target: `id`, or `name` on an `<a>` when
     * `id` is absent. HTML fragment navigation treats those as the same.
     */
    public static function namedFragmentTargetId(DOMElement $element): string
    {
        $id = self::anchorAttributeValue(self::attr($element, 'id'));
        if ( '' !== $id ) {
            return $id;
        }

        if ( 'a' !== strtolower($element->tagName) ) {
            return '';
        }

        return self::anchorAttributeValue(self::attr($element, 'name'));
    }

    /**
     * An empty, href-less `<a>` whose only job is to be a fragment target.
     */
    public static function isEmptyNamedFragmentTarget(DOMElement $element): bool
    {
        if ( 'a' !== strtolower($element->tagName)
            || 0 !== self::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            || '' !== LinkUrlSanitizer::sanitize(self::attr($element, 'href'))
        ) {
            return false;
        }

        return '' !== self::namedFragmentTargetId($element);
    }

    /**
     * An anchor that renders nothing and goes nowhere: no `href` to navigate,
     * no `id`/`name` to be a fragment target, no children, no text. Beside
     * the empty inline scaffolding it usually accompanies (an empty `<span>`
     * from the same widget), it is a non-rendering inline element, not a
     * lost link.
     */
    public static function isEmptyNonNavigatingAnchor(DOMElement $element): bool
    {
        if ( 'a' !== strtolower($element->tagName)
            || 0 !== self::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            || '' !== LinkUrlSanitizer::sanitize(self::attr($element, 'href'))
            || '' !== self::namedFragmentTargetId($element)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Whether this anchor is the document's skip link: a fragment link to the
     * document's first main landmark or its first element descendant. Only the
     * first keyboard-focusable element, ahead of main, is eligible. A
     * WordPress block template renders its own skip link to the template's
     * first <main> (keeping that element's id), so the authored one would be
     * a second.
     */
    public static function isMainSkipLink(DOMElement $element, string $sourcePath = ''): bool
    {
        $href = trim(self::attr($element, 'href'));
        if ( 'a' !== strtolower($element->tagName) || 1 !== preg_match('/^([^#]*)#(.+)$/', $href, $match) ) {
            return false;
        }
        if ( '' !== $match[1] ) {
            // Artifact paths use website/ as an optional packaging root, not a
            // public URL prefix. Resolve relative links before comparing routes.
            $documentPath = preg_replace('~^/?website/~', '', $sourcePath) ?? $sourcePath;
            $reference = parse_url($match[1]);
            if ( false === $reference || isset($reference['scheme']) || isset($reference['host']) || isset($reference['query']) ) return false;
            $path = (string) ($reference['path'] ?? '');
            $resolved = \Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath::resolveRelativePath(
                ltrim($path, '/'), str_starts_with($path, '/') ? '' : ltrim($documentPath . ( str_ends_with($documentPath, '/') ? 'index.html' : '' ), '/')
            );
            $normalize = static fn (string $value): string => trim(preg_replace('~(?:^|/)index\.html$~', '', trim($value, '/')) ?? $value, '/');
            if ( $normalize($resolved) !== $normalize($documentPath) ) return false;
        }
        $root = $element->ownerDocument?->documentElement;
        if ( ! $root instanceof DOMElement ) {
            return false;
        }
        $main = null;
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( 'main' === strtolower($candidate->tagName) || 'main' === strtolower(self::attr($candidate, 'role')) ) {
                $main = $candidate;
                break;
            }
        }
        $target = rawurldecode($match[2]);
        // A fragment no element owns (a page with no main) only scrolls to the
        // top: the link is a skip link whose target the source left out.
        $dangling = ! self::documentHasOtherFragmentTarget($element, $target);
        if ( ! $dangling && ( ! $main instanceof DOMElement || ( $target !== self::attr($main, 'id')
            && $target !== ($main->firstElementChild?->getAttribute('id') ?? '') ) ) ) {
            return false;
        }
        foreach ( $root->getElementsByTagName('*') as $node ) {
            if ( $node === $main ) return false;
            $tabindex = trim(self::attr($node, 'tabindex'));
            if ( $node->hasAttribute('hidden') || $node->hasAttribute('disabled') || ( '' !== $tabindex && (int) $tabindex < 0 ) ) continue;
            $tag = strtolower($node->tagName);
            $focusable = '' !== $tabindex || ( in_array($tag, array('a', 'area'), true) && $node->hasAttribute('href') )
                || in_array($tag, array('button', 'select', 'textarea', 'summary'), true)
                || ( 'input' === $tag && 'hidden' !== strtolower(self::attr($node, 'type')) )
                || $node->hasAttribute('contenteditable');
            if ( $focusable ) return $node === $element;
        }
        return false;
    }

    /**
     * Whether another element in the same document already owns this fragment
     * identifier, so emitting it again would duplicate the id.
     */
    public static function documentHasOtherFragmentTarget(DOMElement $element, string $id): bool
    {
        if ( '' === $id ) {
            return false;
        }

        $root = $element->ownerDocument?->documentElement;
        if ( ! $root instanceof DOMElement ) {
            return false;
        }

        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || $candidate->isSameNode($element) ) {
                continue;
            }

            if ( $id === self::anchorAttributeValue(self::attr($candidate, 'id')) ) {
                return true;
            }

            if ( 'a' === strtolower($candidate->tagName) && $id === self::anchorAttributeValue(self::attr($candidate, 'name')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a link to this fragment identifier reaches this element: no
     * element before it in the same captured document variant carries it.
     */
    public static function isFirstFragmentTarget(DOMElement $element, string $id): bool
    {
        $root = self::documentVariantRoot($element) ?? $element->ownerDocument?->documentElement;
        foreach ( $root?->getElementsByTagName('*') ?? array() as $candidate ) {
            if ( $candidate->isSameNode($element) ) {
                return true;
            }
            if ( $id === self::anchorAttributeValue(self::attr($candidate, 'id'))
                || ( 'a' === strtolower($candidate->tagName) && $id === self::anchorAttributeValue(self::attr($candidate, 'name')) ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The identifiers an href's fragment can address: a browser looks for the
     * fragment as written first, then for its percent-decoded form.
     *
     * @return list<string>
     */
    public static function hrefFragmentIds(string $href): array
    {
        $hash = strpos($href, '#');
        if ( false === $hash ) {
            return array();
        }
        $fragment = substr($href, $hash + 1);

        return array_values(array_unique(array( self::anchorAttributeValue($fragment), self::anchorAttributeValue(rawurldecode($fragment)) )));
    }

    /**
     * Whether another element in the same document addresses this fragment
     * identifier: a hash href, a label `for`, or an ARIA idref. An unused
     * `id` is not an address — it is a name with no reader.
     */
    public static function documentReferencesFragmentId(DOMElement $element, string $id, bool $ignoreCopiedSymbolUses = false): bool
    {
        if ( '' === $id ) {
            return false;
        }

        $root = $element->ownerDocument?->documentElement;
        if ( ! $root instanceof DOMElement ) {
            return false;
        }

        $index = DocumentReferenceIndex::forDocument($element->ownerDocument);
        if (null !== $index) return $index->referencesFragment($element, $id, $ignoreCopiedSymbolUses);

        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || $candidate->isSameNode($element) || ($ignoreCopiedSymbolUses && self::isCopiedSymbolUse($candidate, $element)) ) {
                continue;
            }

            if ( in_array($id, self::hrefFragmentIds(self::attr($candidate, 'href')), true) ) {
                return true;
            }

            foreach ( array( 'aria-labelledby', 'aria-describedby', 'aria-controls' ) as $attribute ) {
                if ( in_array($id, self::tokens(self::attr($candidate, $attribute)), true) ) {
                    return true;
                }
            }

            if ( $id === self::attr($candidate, 'for') ) {
                return true;
            }
        }

        return false;
    }

    /** Local symbol uses carry a copy of the definition in their emitted SVG. */
    public static function isCopiedSymbolUse(DOMElement $candidate, DOMElement $definition): bool
    {
        if ('symbol' !== strtolower($definition->tagName) || 'use' !== strtolower($candidate->tagName)
            || !self::hasAncestorTag($candidate, array('svg'))) {
            return false;
        }
        $id = self::attr($definition, 'id');
        $href = self::attr($candidate, 'href');
        if ('' === $href) $href = self::attr($candidate, 'xlink:href');
        if ('#' . $id !== $href) return false;
        // Other references on the same use still require the page-local id.
        foreach (array('aria-labelledby', 'aria-describedby', 'aria-controls', 'for') as $attribute) {
            if (in_array($id, self::tokens(self::attr($candidate, $attribute)), true)) return false;
        }
        return true;
    }

    /** The element's ARIA role, trimmed and lowercased; empty when it has none. */
    public static function role(DOMElement $element): string
    {
        return strtolower(trim(self::attr($element, 'role')));
    }

    /**
     * The level a `role="heading"` element is announced at, or null for any
     * other element and for native headings. ARIA's default is 2, and a block
     * has no level above 6.
     */
    public static function roleHeadingLevel(DOMElement $element): ?int
    {
        if ( 'heading' !== self::role($element) || 1 === preg_match('/^h[1-6]$/i', $element->tagName) ) {
            return null;
        }
        $level = filter_var(trim(self::attr($element, 'aria-level')), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ));

        return false === $level ? 2 : min(6, $level);
    }

    /** Whether the element declares `aria-hidden="true"`, in any case or padding. */
    public static function isAriaHidden(DOMElement $element): bool
    {
        return 'true' === strtolower(trim(self::attr($element, 'aria-hidden')));
    }

    public static function hasClass(DOMElement $element, string $className): bool
    {
        return in_array($className, self::tokens(self::attr($element, 'class')), true);
    }

    /**
     * Captured desktop/mobile documents reuse control ids. A `for` lookup that
     * walks the whole document would bind a mobile control to the desktop label
     * and drop the mobile-scoped presentation that actually sizes that label.
     */
    public static function documentVariantRoot(DOMElement $element): ?DOMElement
    {
        $index = DocumentReferenceIndex::forDocument($element->ownerDocument);
        if (null !== $index && $element->isConnected) return $index->documentVariantRoot($element);
        return self::uncachedDocumentVariantRoot($element);
    }

    public static function uncachedDocumentVariantRoot(DOMElement $element): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            if ( self::isDocumentVariantRoot($node) ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * A folded device variant whose visibility the capture runtime CSS owns
     * through its device-only/device-hide markers.
     */
    public static function isDeviceVisibilityCarrier(DOMElement $element): bool
    {
        return $element->hasAttribute(CaptureEvidence::DEVICE_ONLY) || $element->hasAttribute(CaptureEvidence::DEVICE_HIDE);
    }

    /**
     * Drop a capture's device-only class from elements inside one that already
     * has it. A capture may tag every element of a device copy, not only its
     * root, but the root alone decides where the copy shows. A pass that shows
     * the copy at more widths then leaves nothing inside it hidden.
     */
    public static function dropNestedDeviceIslandClasses(DOMElement $root): void
    {
        $xpath = new \DOMXPath($root->ownerDocument);
        foreach (array(CaptureEvidence::DESKTOP_ONLY_CLASS, CaptureEvidence::MOBILE_ONLY_CLASS) as $class) {
            $tagged = '[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]';
            foreach (iterator_to_array($xpath->query('.//*' . $tagged . '//*' . $tagged, $root) ?: array()) as $element) {
                $names = array_diff(self::classNames($element), array($class));
                if (array() === $names) $element->removeAttribute('class');
                else $element->setAttribute('class', implode(' ', $names));
            }
        }
    }

    /**
     * A captured responsive document variant stands in for the source `<body>`
     * inside its own viewport branch, so it carries the body's classes without
     * being a content element of its own.
     */
    public static function isDocumentVariantRoot(DOMElement $element): bool
    {
        // A document scope is a declared source-body boundary, independent of
        // presentation classes or a fixed set of device/profile names.
        if ($element->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && 1 === preg_match('/^[a-z][a-z0-9_-]{0,63}$/', trim(EngineMarker::deviceScopeValue($element)))) return true;
        $classes = $element->getAttribute('class');
        // Nearly every element on an ancestor walk carries none of the
        // variant classes; skip tokenizing those.
        if ( ! str_contains($classes, 'site-document-variant-') && ! str_contains($classes, CaptureEvidence::ATTRIBUTE_PREFIX) ) {
            return false;
        }
        foreach ( self::tokens($classes) as $class ) {
            // Any captured device profile (desktop, mobile, or a middle width
            // band) roots its own document, not only the desktop/mobile pair.
            if ( str_starts_with($class, 'site-document-variant-') || CaptureEvidence::isDeviceDocumentClass($class) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The suffix distinguishing a non-default responsive document variant's
     * copy of a shared source id from its default-variant counterpart, so an
     * id compiled onto both copies of the same wrapper does not collide on
     * the page. Empty for the default (desktop) variant, or for an element
     * outside any declared variant, which both keep the bare source id.
     *
     * Uses the capture-evidence variant id convention
     * ({@see CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX}) for pairing a
     * mobile-specific identity with its desktop counterpart
     * (`dataItem-kooetu6x` / `dataItem-kooetu6x--data-blocks-engine-capture-mobile`),
     * instead of inventing a second convention for the same kind of pairing. The
     * convention itself lives in {@see DocumentVariantIds}, which also keeps the
     * delivered author stylesheets pointing at the suffixed ids.
     */
    public static function documentVariantIdSuffix(DOMElement $element): string
    {
        $root = self::documentVariantRoot($element);
        if ( ! $root instanceof DOMElement ) {
            return '';
        }

        foreach ( self::tokens(self::attr($root, 'class')) as $class ) {
            $suffix = DocumentVariantIds::suffixForClass($class);
            if ( null !== $suffix ) {
                return $suffix;
            }
        }

        $declared = trim(EngineMarker::deviceScopeValue($root));
        if ($root->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && 1 === preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $declared)) return CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . $declared;

        return '';
    }

    /** Explicit labels take precedence; callers may opt into wrapping labels. */
    public static function associatedLabel(DOMElement $control, bool $includeImplicit = false): ?DOMElement
    {
        return self::associatedLabels($control, $includeImplicit)[0] ?? null;
    }

    /** @return list<DOMElement> Explicit labels in source order, followed by an implicit wrapping label. */
    public static function associatedLabels(DOMElement $control, bool $includeImplicit = true): array
    {
        $implicit = null;
        if ( $includeImplicit ) {
            for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
                if ( 'label' === strtolower($parent->tagName) ) {
                    $implicit = $parent;
                    break;
                }
            }
        }
        $id = self::attr($control, 'id');
        if ( '' === $id || ! $control->ownerDocument instanceof DOMDocument ) {
            return $implicit instanceof DOMElement ? array($implicit) : array();
        }

        $labels = self::labelsFor($control->ownerDocument, $id);
        // A single label is the result whether or not it shares the control's
        // variant scope, so the scope is read only to choose among several.
        if ( 1 < count($labels) ) {
            $scope = self::documentVariantRoot($control);
            $inScope = array();
            foreach ( $labels as $label ) {
                $labelScope = self::documentVariantRoot($label);
                if ( ( null === $scope && null === $labelScope ) || ( $scope instanceof DOMElement && $labelScope instanceof DOMElement && $scope->isSameNode($labelScope) ) ) {
                    $inScope[] = $label;
                }
            }
            $labels = array() !== $inScope ? $inScope : $labels;
        }
        if ( $implicit instanceof DOMElement && ! in_array($implicit, $labels, true) ) {
            $labels[] = $implicit;
        }
        return $labels;
    }

    /** The element an {@see elementSelector()} path names below $body. */
    public static function elementAtSelector(DOMElement $body, string $selector): ?DOMElement
    {
        $current = $body;
        foreach ( explode(' > ', $selector) as $step ) {
            if ( 1 !== preg_match('/^([a-z0-9-]+):nth-of-type\((\d+)\)$/', $step, $match) ) {
                return null;
            }
            $index = (int) $match[2];
            $next = null;
            foreach ( $current->childNodes as $child ) {
                if ( $child instanceof DOMElement && strtolower($child->tagName) === $match[1] && 0 === --$index ) {
                    $next = $child;
                    break;
                }
            }
            if ( null === $next ) {
                return null;
            }
            $current = $next;
        }
        return $current === $body ? null : $current;
    }

    /**
     * Run `$work` with each document's `label[for]` elements indexed once,
     * instead of scanned once per control lookup (#6752). Callers scope it to
     * work that adds no label and changes no `for`, such as one form's
     * dispatch, so every lookup answers as the scan would.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function withLabelIndex(Closure $work): mixed
    {
        if ( 0 === self::$labelIndexDepth++ ) {
            self::$labelIndexes = new WeakMap();
        }
        try {
            return $work();
        } finally {
            if ( 0 === --self::$labelIndexDepth ) {
                self::$labelIndexes = null;
            }
        }
    }

    /**
     * Document labels scanned for `for` targets since process start;
     * observable for tests. Inside {@see self::withLabelIndex()} a document's
     * labels are scanned once, not once per control lookup.
     */
    public static function labelScanVisits(): int
    {
        return self::$labelScanVisits;
    }

    /** @return list<DOMElement> The document's labels whose `for` is `$id`, in source order. */
    private static function labelsFor(DOMDocument $document, string $id): array
    {
        if ( null === self::$labelIndexes ) {
            $labels = array();
            foreach ( $document->getElementsByTagName('label') as $label ) {
                ++self::$labelScanVisits;
                if ( $label instanceof DOMElement && $id === self::attr($label, 'for') ) {
                    $labels[] = $label;
                }
            }

            return $labels;
        }
        if ( ! isset(self::$labelIndexes[$document]) ) {
            $index = array();
            foreach ( $document->getElementsByTagName('label') as $label ) {
                ++self::$labelScanVisits;
                if ( $label instanceof DOMElement && $label->hasAttribute('for') ) {
                    $index[$label->getAttribute('for')][] = $label;
                }
            }
            self::$labelIndexes[$document] = $index;
        }

        return self::$labelIndexes[$document][$id] ?? array();
    }

    /** `$value` as an XPath 1.0 string literal, whatever quotes it holds. */
    public static function xpathLiteral(string $value): string
    {
        if ( ! str_contains($value, '"') ) {
            return '"' . $value . '"';
        }
        if ( ! str_contains($value, "'") ) {
            return "'" . $value . "'";
        }

        return 'concat("' . str_replace('"', '", \'"\', "', $value) . '")';
    }

    public static function elementSelector(DOMElement $element): string
    {
        $parts = array();
        $current = $element;
        while ( $current instanceof DOMElement && 'body' !== ( $tagName = strtolower($current->tagName) ) ) {
            $index = 1;
            for ( $sibling = $current->previousElementSibling; null !== $sibling; $sibling = $sibling->previousElementSibling ) {
                if ( strtolower($sibling->tagName) === $tagName ) {
                    ++$index;
                }
            }
            $parts[] = $tagName . ':nth-of-type(' . $index . ')';
            $current = $current->parentNode;
        }

        return implode(' > ', array_reverse($parts));
    }

    /**
     * Names that would be int keys are skipped, so every key is a string
     * ({@see HtmlAttributeName}).
     *
     * @return array<string, string>
     */
    public static function htmlAttributes(DOMElement $element): array
    {
        $attributes = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( HtmlAttributeName::isIntegerKey($attribute->nodeName) || BoxTree::isEvidenceAttribute($attribute->nodeName) ) {
                continue;
            }
            $attributes[$attribute->nodeName] = $attribute->nodeValue ?? '';
        }

        // Keep the published evidence for runtime consumers, and materialize
        // its compact alias for projected zero-specificity document gates.
        if (isset($attributes[CaptureEvidence::DEVICE_DOCUMENT])) {
            $attributes[EngineMarker::DEVICE_SCOPE_ATTRIBUTE] = $attributes[CaptureEvidence::DEVICE_DOCUMENT];
        }
        ksort($attributes);
        return $attributes;
    }

    /** Replaces an element with its children, in place. */
    public static function unwrapElement(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMNode ) {
            return;
        }

        while ( null !== $element->firstChild ) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    public static function hasDirectText(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function directChildTags(DOMElement $element): array
    {
        $tags = array();
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) continue;
            $tag = strtolower($child->tagName);
            $tags[] = 'svg' === $tag ? 'img' : $tag;
        }
        return $tags;
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    public static function hasWordPressTemplateParts(DOMElement $root): bool
    {
        $areas = array();
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if (self::hasClass($child, 'wp-block-template-part')) $areas[strtolower($child->tagName)] = true;
        }
        return isset($areas['header'], $areas['footer']);
    }

    /**
     * Unwraps links whose only content is line breaks: an image link whose
     * image was deleted (`<a href="photo.jpg"><br></a>`, common in Blogger
     * posts) renders as the break alone, with nothing to see or click. Links
     * carrying `id` or `name` stay, as fragment targets.
     */
    public static function unwrapLineBreakOnlyLinks(DOMElement $root): void
    {
        $document = $root->ownerDocument;
        if ( ! $document instanceof \DOMDocument ) return;
        $links = (new \DOMXPath($document))->query('.//a[br][not(@id)][not(@name)][not(*[not(self::br)])][normalize-space() = ""]', $root);
        if ( false === $links ) return;
        foreach ( iterator_to_array($links) as $link ) {
            $parent = $link->parentNode;
            if ( null === $parent ) continue;
            while ( null !== $link->firstChild ) $parent->insertBefore($link->firstChild, $link);
            $parent->removeChild($link);
        }
    }

    /**
     * Removes invalid XML attribute names (including int array keys) and
     * invalid xml:space values from the parsed subtree.
     *
     * Parser recovery varies across libxml versions. Discard these inert
     * attributes before any reader, serializer or SVG classifier sees them;
     * they cannot be carried into a standalone SVG document.
     */
    public static function removeIntegerKeyAttributes(DOMElement $root): void
    {
        // XML 1.0 NameStartChar and NameChar. Keep Unicode names and namespace
        // colons; an ASCII-only identifier rule would discard valid attributes.
        $nameStart = ':A-Z_a-z\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{2FF}\x{370}-\x{37D}\x{37F}-\x{1FFF}\x{200C}-\x{200D}\x{2070}-\x{218F}\x{2C00}-\x{2FEF}\x{3001}-\x{D7FF}\x{F900}-\x{FDCF}\x{FDF0}-\x{FFFD}\x{10000}-\x{EFFFF}';
        $xmlName = '/\A[' . $nameStart . '][' . $nameStart . '\-.0-9\x{B7}\x{0300}-\x{036F}\x{203F}-\x{2040}]*\z/u';
        $removals = array();
        foreach ( array_merge(array( $root ), iterator_to_array($root->getElementsByTagName('*'), false)) as $element ) {
            foreach ( $element->attributes ?? array() as $attribute ) {
                if ( 1 !== preg_match($xmlName, $attribute->nodeName)
                    || ('xml:space' === $attribute->nodeName && ! in_array($attribute->nodeValue, array('default', 'preserve'), true)) ) {
                    $removals[] = $attribute;
                }
            }
        }
        foreach ( $removals as $attribute ) {
            $attribute->ownerElement?->removeAttributeNode($attribute);
        }
    }

    /**
     * Removes attributes that SVG does not define and browsers ignore when
     * rendering the `<svg>` element, such as the `size` prop that Lucide's
     * runtime leaves on every icon it renders. The icon box still comes from
     * width/height/CSS. Dropping them before SVG sanitization lets the icon
     * convert the same way as it would without them.
     */
    public static function removeNonRenderingSvgAttributes(DOMElement $root): void
    {
        foreach ( $root->getElementsByTagName('svg') as $svg ) {
            foreach ( array( 'size' ) as $name ) {
                if ( $svg->hasAttribute($name) ) {
                    $svg->removeAttribute($name);
                }
            }
        }
    }

    public static function ancestorElement(DOMElement $element, string $tagName): ?DOMElement
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( $tagName === strtolower($parent->tagName) ) {
                return $parent;
            }
        }
        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function ancestorTags(DOMElement $element): array
    {
        $tags = array();
        for ( $parent = $element->parentNode; $parent instanceof DOMElement && 'body' !== strtolower($parent->tagName); $parent = $parent->parentNode ) {
            $tags[] = strtolower($parent->tagName);
        }

        return $tags;
    }

    /**
     * A whitespace-separated attribute value, such as `class`, split into tokens.
     * A blank value yields one empty token.
     *
     * @return list<string>
     */
    public static function tokens(string $value): array
    {
        $value = trim($value);
        // Most attributes asked about are absent or a single word.
        if ( strlen($value) === strcspn($value, " \t\n\r\f\v") ) {
            return array( $value );
        }
        if ( ! str_contains($value, '  ') && strlen($value) === strcspn($value, "\t\n\r\f\v") ) {
            return explode(' ', $value);
        }
        return preg_split('/\s+/', $value) ?: array();
    }

    /**
     * @return array<int, string>
     */
    public static function classNames(DOMElement $element): array
    {
        return array_values(array_filter(self::tokens(self::attr($element, 'class'))));
    }

    /**
     * Whitespace-delimited class tokens that a receipt may retain.
     *
     * Tokens that need CSS escaping are still tokens. Callers must escape
     * identifiers in selectors and attribute values in HTML. Length and count
     * stay bounded so metadata stays finite.
     *
     * @return list<string>
     */
    public static function boundedClassTokens(string $classAttribute, int $maxCount = 8, int $maxLength = 80): array
    {
        $tokens = array();
        foreach ( self::tokens($classAttribute) as $token ) {
            if ( ! self::isBoundedClassToken($token, $maxLength) ) {
                continue;
            }
            $tokens[] = $token;
            if ( count($tokens) >= $maxCount ) {
                break;
            }
        }

        return $tokens;
    }

    public static function isBoundedClassToken(string $token, int $maxLength = 80): bool
    {
        return '' !== $token
            && strlen($token) <= $maxLength
            && 0 === preg_match('/[\x09-\x0D\x20"\'<>\x5C]/', $token);
    }

    /**
     * The element followed by all of its descendant elements, in document order.
     *
     * @return array<int, DOMElement>
     */
    public static function subtreeElements(DOMElement $element): array
    {
        $out = array( $element );
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement ) {
                $out[] = $descendant;
            }
        }

        return $out;
    }

    public static function childElementCount(DOMElement $element): int
    {
        $count = 0;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                ++$count;
            }
        }

        return $count;
    }

    public static function closestTagName(DOMElement $element): ?string
    {
        return $element->parentNode instanceof DOMElement ? strtolower($element->parentNode->tagName) : null;
    }

    public static function firstChildElement(DOMElement $element, string $tagName): ?DOMElement
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && strtolower($child->tagName) === $tagName ) {
                return $child;
            }
        }
        return null;
    }

    public static function onlyChildElement(DOMElement $element, string $tagName): ?DOMElement
    {
        $match = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( ! $child instanceof DOMElement || strtolower($child->tagName) !== $tagName || null !== $match ) {
                return null;
            }

            $match = $child;
        }

        return $match;
    }

    /** A heading is the whole content surface, not one part of a composite link. */
    public static function onlyChildHeading(DOMElement $element): ?DOMElement
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && 1 === preg_match('/^h[1-6]$/i', $child->tagName) ) {
                return self::onlyChildElement($element, strtolower($child->tagName));
            }
        }
        return null;
    }

    /** A passive inline mark through which an image can use its native route. */
    public static function isInlineImageMark(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'span', 'font', 'strong', 'em', 'b', 'i', 'small', 'mark', 'sub', 'sup', 'u', 's', 'del', 'ins', 'abbr', 'cite', 'code', 'kbd', 'samp', 'time', 'var' ), true)
            && ! $element->hasAttribute('role')
            && self::hasOnlySafeFallbackAttributes($element);
    }

    /**
     * An element with `role="img"` whose content is only images is one named
     * graphic (ARIA makes its descendants presentational), not phrasing
     * content: it becomes a group of native images carrying the accessible
     * name, never inline RichText.
     */
    public static function isImageOnlyNamedGraphic(DOMElement $element): bool
    {
        if ( 'img' !== self::role($element) || 'img' === strtolower($element->tagName) || '' !== trim($element->textContent ?? '') ) {
            return false;
        }

        $images = 0;
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( 'img' !== strtolower($descendant->tagName) ) {
                return false;
            }
            ++$images;
        }

        return 0 < $images;
    }

    /**
     * Whether a link's only content is empty inline markup, the icon, and an
     * `aria-label` on the link or on an exposed icon element names it. Such a
     * link is a working control although it holds no text.
     */
    public static function isNamedIconLink(DOMElement $element): bool
    {
        if ( 'a' !== strtolower($element->tagName) || '' !== trim($element->textContent ?? '')
            || ( ! self::hasBlankHref($element) && '' === self::safeNavigationUrl(self::attr($element, 'href'))) ) {
            return false;
        }

        $icons = self::descendantElements($element);
        $named = '' !== trim(self::attr($element, 'aria-label'));
        foreach ( $icons as $icon ) {
            if ( 'img' === strtolower($icon->tagName) || ! RichTextInlineTags::isAllowed($icon->tagName) ) {
                return false;
            }
            $named = $named || ('' !== trim(self::attr($icon, 'aria-label')) && ! self::hasAriaHiddenAncestor($icon));
        }

        return $named && array() !== $icons;
    }

    /** Whether an element holds a {@see isNamedIconLink()} link, which must survive without visible text. */
    public static function containsNamedIconLink(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('a') as $link ) {
            if ( self::isNamedIconLink($link) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a text element's every `<img>` is an inline image that RichText
     * carries as its `core/image` object format: a real, safe source sitting
     * directly in the element or inside links and inline formatting. This also
     * covers image-only runs; single images get the native media route first.
     * Interactive elements keep their own routes.
     * An image inside any other host (a custom element, a `<picture>`) keeps
     * the host's own semantics, so the element does not qualify.
     */
    public static function carriesOnlyRichTextInlineImages(DOMElement $element): bool
    {
        $images = $element->getElementsByTagName('img');
        // Buttons, role-bearing controls, and anchors without a navigation
        // target keep their own routes. Links can carry inline image objects.
        if ( 0 === $images->length
            || $element->hasAttribute('role')
            || ('a' === strtolower($element->tagName) && '' === self::safeNavigationUrl(self::attr($element, 'href')))
            || in_array(strtolower($element->tagName), array( 'button', 'label', 'summary' ), true) ) {
            return false;
        }

        foreach ( $images as $image ) {
            if ( ! self::isRichTextImageObject($image) || ! self::hasOnlySafeFallbackAttributes($image) ) {
                return false;
            }
            for ( $parent = $image->parentNode; $parent !== $element; $parent = $parent->parentNode ) {
                if ( ! $parent instanceof DOMElement
                    || ( ! self::isInlineImageMark($parent)
                        && ( 'a' !== strtolower($parent->tagName) || ! self::hasOnlySafeFallbackAttributes($parent) ) ) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * An `<img>` that RichText can carry as-is: a real, safe `src` (including
     * raster data images) and no lazy-load source attribute that still has
     * to be resolved into it.
     */
    private static function isRichTextImageObject(DOMElement $image): bool
    {
        if ( 'img' !== strtolower($image->tagName) ) {
            return false;
        }

        $src = trim(self::attr($image, 'src'));
        if ( '' === $src || ! self::safeFallbackUrl($src, 'src', 'img') ) {
            return false;
        }

        foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'data-image-src', 'data-srcset', 'data-lazy-srcset' ) as $lazySource ) {
            if ( $image->hasAttribute($lazySource) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when {@see self::safeFallbackHtmlString()} would keep every
     * attribute as is: no event handler and no unsafe URL. Markup that would
     * need that cleaning keeps the sanitized core/html fallback instead of
     * entering RichText unchanged.
     */
    private static function hasOnlySafeFallbackAttributes(DOMElement $element): bool
    {
        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( self::safeSourceAttribute($element, $attribute->nodeName, (string) $attribute->nodeValue) !== $attribute->nodeValue ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<int, string> $excludedTags
     */
    public static function innerHtmlWithoutTags(DOMElement $element, array $excludedTags): string
    {
        $html = '';
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), $excludedTags, true) ) {
                continue;
            }
            $html .= $element->ownerDocument->saveHTML($child);
        }
        return trim($html);
    }

    /**
     * Serialize an element as safe fallback HTML: unsafe URLs/attributes
     * stripped, missing image sources recovered from host metadata, and
     * (when the caller supplies them) projected author tag-selector markers
     * materialized onto matching tags so rewritten author CSS still targets
     * the fallback markup. Path markers (semantic leaves) are stamped the same
     * way: author CSS is rewritten onto them, and preserved HTML otherwise
     * keeps only the source class.
     *
     * @param array<string, string>          $tagMarkers  Lowercased tag name => marker class name.
     * @param Closure(DOMElement): list<string>|null $pathMarkers Original element => marker classes.
     */
    /**
     * The rendition the capture recorded a `<picture>`'s image rendering
     * (CaptureEvidence::CURRENT_SOURCE), or '' without usable evidence. The
     * browser already resolved that picture's source selection.
     */
    public static function capturedPictureRendition(DOMElement $image): string
    {
        $picture = $image->parentNode;
        if ( ! $picture instanceof DOMElement || 'picture' !== strtolower($picture->tagName) ) {
            return '';
        }
        return self::capturedImageRendition($image);
    }

    public static function capturedImageRendition(DOMElement $image): string
    {
        $url = trim(self::attr($image, CaptureEvidence::CURRENT_SOURCE));

        return '' !== $url && ! str_starts_with(strtolower($url), 'data:') && self::safeFallbackUrl($url, 'src', 'img', true) ? $url : '';
    }

    public static function safeFallbackHtml(DOMElement $element, array $tagMarkers = array(), ?Closure $pathMarkers = null): string
    {
        $clone = $element->cloneNode(true);
        if ( $clone instanceof DOMElement ) {
            self::materializeFallbackProjectionMarkers($element, $clone, $tagMarkers, $pathMarkers);
            self::materializeMissingImageSources($clone);
            $clone = DeviceImageSources::unfold($clone);
            return self::safeFallbackHtmlString(trim($clone->ownerDocument->saveHTML($clone) ?: '') . self::outsideImageMapsHtml($element));
        }

        return self::safeFallbackHtmlString(self::outerHtml($element) . self::outsideImageMapsHtml($element));
    }

    /** @var \WeakMap<DOMElement, array{0: string, 1: array{digest: string, bytes: int, excerpt: string}, 2: string|null}>|null The last array item is the {@see divNames()} the summary was built with. */
    private static ?\WeakMap $fallbackSummaries = null;

    /** Elements whose {@see safeFallbackHtml()} was built for {@see fallbackSummary()}, not counting remembered ones. */
    public static int $fallbackSummariesBuilt = 0;

    /**
     * What identifies an element's {@see safeFallbackHtml()}: its digest, its
     * length and a safe excerpt. Every wrapper around an element asks for the
     * element's again, so it is kept until the element's own markup changes.
     *
     * @param array<string, string> $tagMarkers
     * @return array{digest: string, bytes: int, excerpt: string}
     */
    public static function fallbackSummary(DOMElement $element, array $tagMarkers): array
    {
        self::$fallbackSummaries ??= new \WeakMap();
        $source = hash_init('xxh128');
        hash_update($source, $element->ownerDocument->saveHTML($element) ?: '');
        hash_update($source, "\0" . self::outsideImageMapsHtml($element) . "\0" . serialize($tagMarkers));
        $source = hash_final($source, true);
        $known = self::$fallbackSummaries[$element] ?? null;
        if ( null !== $known && $source === $known[0] ) {
            return $known[1];
        }
        ++self::$fallbackSummariesBuilt;
        $html = self::safeFallbackHtml($element, $tagMarkers);
        $excerpt = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $excerpt = preg_replace('/\s+(href|src)\s*=\s*("\s*javascript:[^"]*"|\'\s*javascript:[^\']*\'|javascript:[^\s>]+)/i', '', $excerpt) ?? '';
        $summary = array(
            'digest' => hash('sha256', $html),
            'bytes' => strlen($html),
            'excerpt' => strlen($excerpt) > 500 ? Utf8Text::prefix($excerpt, 500) . '...' : $excerpt,
        );
        self::$fallbackSummaries[$element] = array( $source, $summary, self::divNames($element, $tagMarkers) );
        return $summary;
    }

    /**
     * Whether the digest of the element's {@see fallbackSummary()} is this one.
     *
     * Where `$summarized` is the element the digest was taken of and both are
     * divs with another id or class, their safe markup differs in its first
     * tag, and the element's need not be built.
     *
     * @param array<string, string> $tagMarkers
     */
    public static function hasFallbackDigest(DOMElement $element, array $tagMarkers, string $digest, ?DOMElement $summarized): bool
    {
        $known = null === $summarized ? null : ( self::$fallbackSummaries[$summarized] ?? null );
        if ( null !== $known && $digest === $known[1]['digest'] && null !== $known[2] ) {
            $names = self::divNames($element, $tagMarkers);
            if ( null !== $names && $names !== $known[2] ) {
                return false;
            }
        }

        return $digest === self::fallbackSummary($element, $tagMarkers)['digest'];
    }

    /**
     * The id and class a div's {@see safeFallbackHtml()} starts with, or null
     * where parsing or sanitizing that markup could write them differently:
     * they hold more than plain characters, or its start tag holds a `<`.
     *
     * @param array<string, string> $tagMarkers
     */
    private static function divNames(DOMElement $element, array $tagMarkers): ?string
    {
        $div = 'div' === $element->tagName ? $element->cloneNode(false) : null;
        if ( ! $div instanceof DOMElement ) {
            return null;
        }
        self::materializeFallbackSourceTagMarker($div, $tagMarkers);
        $names = self::attr($div, 'id') . "\n" . self::attr($div, 'class');

        return 0 === preg_match('/["&<>]|[^\n -~]/', $names) && 2 === substr_count((string) $div->ownerDocument->saveHTML($div), '<') ? $names : null;
    }

    /**
     * Raw markup keeps an image's `usemap`, but the `<map>` it names often
     * sits outside the element, after it. The map follows the markup so its
     * links still work; a map the element already holds is not repeated.
     */
    private static function outsideImageMapsHtml(DOMElement $element): string
    {
        $images = 'img' === strtolower($element->tagName) ? array( $element ) : iterator_to_array($element->getElementsByTagName('img'));
        $maps = array();
        foreach ( $images as $image ) {
            $map = self::imageMap($image);
            if ( null !== $map && ! self::elementContains($element, $map) && ! in_array($map, $maps, true) ) {
                $maps[] = $map;
            }
        }

        return implode('', array_map(static fn (DOMElement $map): string => self::outerHtml($map), $maps));
    }

    /** @param array<string, string> $tagMarkers @param Closure(DOMElement): list<string>|null $pathMarkers */
    private static function materializeFallbackProjectionMarkers(DOMElement $original, DOMElement $clone, array $tagMarkers, ?Closure $pathMarkers): void
    {
        if ( null === $pathMarkers ) {
            self::materializeFallbackSourceTagMarkers($clone, $tagMarkers);
            return;
        }
        self::materializeFallbackSourceTagMarker($clone, $tagMarkers);
        if ( null !== $pathMarkers ) {
            $markers = array_values(array_filter($pathMarkers($original), static fn (string $marker): bool => '' !== $marker));
            if ( array() !== $markers ) {
                $clone->setAttribute('class', self::mergeClassNames(self::attr($clone, 'class'), ...$markers));
            }
        }
        $originalChildren = array();
        $cloneChildren = array();
        foreach ( $original->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $originalChildren[] = $child;
            }
        }
        foreach ( $clone->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $cloneChildren[] = $child;
            }
        }
        foreach ( $originalChildren as $index => $child ) {
            if ( isset($cloneChildren[$index]) ) {
                self::materializeFallbackProjectionMarkers($child, $cloneChildren[$index], $tagMarkers, $pathMarkers);
            }
        }
    }

    /** @param array<string, string> $tagMarkers */
    private static function materializeFallbackSourceTagMarkers(DOMElement $clone, array $tagMarkers): void
    {
        if ( array() === $tagMarkers ) {
            return;
        }
        self::materializeFallbackSourceTagMarker($clone, $tagMarkers);
        foreach ( $clone->getElementsByTagName('*') as $element ) {
            self::materializeFallbackSourceTagMarker($element, $tagMarkers);
        }
    }

    /** @param array<string, string> $tagMarkers */
    private static function materializeFallbackSourceTagMarker(DOMElement $element, array $tagMarkers): void
    {
        $marker = $tagMarkers[strtolower($element->tagName)] ?? '';
        if ( '' !== $marker ) {
            $element->setAttribute('class', self::mergeClassNames(self::attr($element, 'class'), $marker));
        }
    }

    /** @internal Strip source directives from a serialization clone without changing its topology. */
    public static function removeInteractivityAttributes(DOMElement $root): void
    {
        $strip = static function (DOMElement $element): void {
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (self::isInteractivityAttribute($attribute->name)) $element->removeAttributeNode($attribute);
            }
        };
        $strip($root);
        foreach ($root->getElementsByTagName('*') as $element) $strip($element);
    }

    private static function isInteractivityAttribute(string $name): bool
    {
        return str_starts_with(strtolower($name), 'data-wp-');
    }

    /** Fragments sanitized, not counting remembered ones. */
    public static int $fragmentsSanitized = 0;

    public static function safeFallbackHtmlString(string $html, bool $trim = true, bool $richText = false, bool $stripComments = false): string
    {
        if ( ! str_contains($html, '<') ) {
            return $trim ? trim($html) : $html;
        }
        // Wrapper provenance and chain matching often sanitize the very same
        // fragment. Key on the actual serialization (including external maps
        // and markers), not DOM identity: lowering can mutate the source.
        // The key is a digest and an unchanged fragment is remembered without
        // its text, so nested wrappers around large markup do not evict each other.
        static $cache = array();
        static $bytes = 0;
        $key = (string) ((int) $trim | ((int) $richText << 1) | ((int) $stripComments << 2)) . hash('sha256', $html, true);
        if (isset($cache[$key])) return true === $cache[$key] ? $html : $cache[$key];
        ++self::$fragmentsSanitized;
        $document = HtmlSerialization::parseFragment('<body>' . $html . '</body>');
        $changed = false;
        self::cleanSourceMarkup($document, $changed, $richText, $stripComments);
        $output = $html;
        // A fragment can contain document tags discarded by the parser. Do
        // not return the original attributes of those discarded wrappers.
        if ( $changed || preg_match('/<(?:html|head|body)(?=[\s\/>])/i', $html) ) {
            $output = '';
            $body = $document->getElementsByTagName('body')->item(0);
            foreach ( $body?->childNodes ?? array() as $child ) {
                $output .= $document->saveHTML($child) ?: '';
            }
        }

        // WordPress recognizes delimiters even inside attributes and raw text.
        $output = preg_replace('/<(?=!--\s*\/?wp:|\?)/i', '&lt;', $output) ?? '';
        $output = $trim ? trim($output) : $output;
        $unchanged = $output === $html;
        $size = strlen($key) + ($unchanged ? 0 : strlen($output));
        if ($size <= 1024 * 1024) {
            if ($bytes + $size > 16 * 1024 * 1024 || count($cache) >= 4096) {
                $cache = array();
                $bytes = 0;
            }
            $cache[$key] = $unchanged ? true : $output;
            $bytes += $size;
        }
        return $output;
    }

    private static function cleanSourceMarkup(DOMNode $parent, bool &$changed, bool $richText, bool $stripComments): void
    {
        foreach ( iterator_to_array($parent->childNodes) as $node ) {
            $comment = $node instanceof \DOMComment;
            if ( $comment && ! $stripComments && ! preg_match('/<!--|<\?|^\s*[?]|^\s*\/?wp:/i', $node->data) ) {
                continue;
            }
            if ( $comment || XML_PI_NODE === $node->nodeType || XML_DOCUMENT_TYPE_NODE === $node->nodeType ) {
                $parent->removeChild($node);
                $changed = true;
                continue;
            }
            if ( ! $node instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($node->tagName);
            // Keep addressable JSON data and implicit SVG geometry animation;
            // neither can change a URL or run as source JavaScript.
            $staticJson = 'script' === $tag && ! $richText && self::isStaticJsonScript($node);
            $geometryAnimation = 'animatetransform' === $tag && 'transform' === strtolower(trim($node->getAttribute('attributename')))
                && ! $node->hasAttribute('href') && ! $node->hasAttribute('xlink:href');
            if ( ! $staticJson && ! $geometryAnimation && in_array($tag, array('script', 'style', 'base', 'meta', 'link', 'object', 'embed', 'applet', 'frame', 'frameset', 'template', 'noscript', 'xmp', 'noembed', 'noframes', 'plaintext', 'animate', 'animatemotion', 'animatetransform', 'set', 'discard', 'foreignobject'), true) ) {
                if ( 'embed' === $tag ) {
                    // HTML treats embed as void, but libxml can attach the
                    // following siblings to it. Clean them before lifting.
                    self::cleanSourceMarkup($node, $changed, $richText, $stripComments);
                    while ( null !== $node->firstChild ) {
                        $parent->insertBefore($node->firstChild, $node);
                    }
                }
                $parent->removeChild($node);
                $changed = true;
                continue;
            }
            foreach ( iterator_to_array($node->attributes ?? array()) as $attribute ) {
                $value = (string) $attribute->nodeValue;
                $safe = ! $richText || 'body' === $tag || self::isRichTextAttribute($tag, strtolower($attribute->nodeName))
                    ? self::safeSourceAttribute($node, $attribute->nodeName, $value)
                    : null;
                if ( null === $safe ) {
                    $node->removeAttributeNode($attribute);
                    $changed = true;
                } elseif ( $safe !== $value ) {
                    $node->setAttribute($attribute->nodeName, $safe);
                    $changed = true;
                }
            }
            self::cleanSourceMarkup($node, $changed, $richText, $stripComments);
            if ( $richText && ! in_array($tag, array( 'html', 'head', 'body' ), true) && ! RichTextInlineTags::isAllowed($tag) && ! in_array($tag, array( 'big', 'strike', 'tt', 'acronym', 'ruby', 'rb', 'rp', 'rt', 'rtc', 'marquee' ), true) ) {
                while ( null !== $node->firstChild ) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                $changed = true;
            }
        }
    }

    private static function isStaticJsonScript(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->getAttribute('type')), array('application/json', 'application/ld+json'), true)
            || $element->hasAttribute('src') || $element->hasAttribute('href') || $element->hasAttribute('xlink:href')
            || '' === $element->getAttribute('id') ) {
            return false;
        }
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array( 'svg', 'math' ), true) ) {
                return false;
            }
        }
        json_decode($element->textContent);
        return JSON_ERROR_NONE === json_last_error();
    }

    private static function isRichTextAttribute(string $tag, string $name): bool
    {
        return str_starts_with($name, 'aria-') || str_starts_with($name, 'data-')
            || in_array($name, array( 'class', 'id', 'style', 'title', 'dir', 'lang', 'role', 'hidden', 'tabindex' ), true)
            || in_array($name, match ($tag) {
                'a' => array( 'href', 'rel', 'target', 'download', 'hreflang', 'type', 'name' ),
                'img' => array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority', 'usemap', 'ismap', 'crossorigin', 'referrerpolicy' ),
                'time', 'del', 'ins' => array( 'datetime', 'cite' ),
                'cite' => array( 'cite' ),
                'marquee' => array( 'behavior', 'direction', 'scrollamount', 'scrolldelay', 'loop', 'truespeed', 'width', 'height', 'hspace', 'vspace', 'bgcolor' ),
                default => array(),
            }, true);
    }

    /** Apply the preserved source policy to an already-decoded DOM attribute. */
    public static function safeSourceAttribute(DOMElement $element, string $name, string $value): ?string
    {
        $name = strtolower($name);
        if ( str_starts_with($name, 'on') || self::isInteractivityAttribute($name) || 'srcdoc' === $name
            || CaptureEvidence::CURRENT_SOURCE === $name || CaptureEvidence::NATIVE_LOSSES === $name
            || CaptureEvidence::COMMENT_FORM === $name || BoxTree::isEvidenceAttribute($name) ) {
            return null;
        }
        $srcset = 'srcset' === $name || 'imagesrcset' === $name;
        if ( ! $srcset && ! self::isFallbackUrlAttribute($name) ) {
            return $value;
        }
        $tag = strtolower($element->tagName);
        $picture = self::isInsidePicture($element);
        if ( $srcset ) {
            foreach ( SrcsetParser::parse($value) as $candidate ) {
                if ( ! self::safeFallbackUrl($candidate['url'], 'srcset', $tag, $picture) ) {
                    $safe = self::safeFallbackSrcset($value, $tag, $picture);
                    return '' === $safe ? null : $safe;
                }
            }
            return $value;
        }
        return self::safeFallbackUrl($value, $name, $tag, $picture) ? $value : null;
    }

    public static function isFallbackUrlAttribute(string $attribute): bool
    {
        return in_array($attribute, array(
            'action', 'archive', 'background', 'cite', 'codebase', 'data', 'formaction',
            'href', 'longdesc', 'manifest', 'ping', 'poster', 'profile', 'src', 'usemap', 'xlink:href',
        ), true);
    }

    /**
     * Keep only safe srcset candidates while retaining their source-selection
     * descriptors. The URL policy deliberately matches fallback image `src`.
     */
    public static function safeFallbackSrcset(string $srcset, string $tag = '', bool $insidePicture = false): string
    {
        $candidates = array();
        foreach ( SrcsetParser::parse($srcset) as $candidate ) {
            if ( self::safeFallbackUrl($candidate['url'], 'srcset', $tag, $insidePicture) ) {
                $candidates[] = $candidate['url'] . ( '' !== $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '' );
            }
        }

        return implode(', ', $candidates);
    }

    /**
     * The single URL policy for attributes kept on preserved source HTML.
     *
     * `$tag` and `$insidePicture` name the element that owns the attribute.
     * Image-loading attributes ({@see self::isImageLoadingUrlAttribute()})
     * additionally accept a bounded `data:image/svg+xml` URL: an SVG loaded
     * as an image renders in secure static mode, with no script and no
     * external fetch. Every other attribute or element (iframe, object,
     * embed, links, form actions) keeps rejecting it. Raster base64 data
     * images keep their existing `src`/`srcset` policy.
     */
    public static function safeFallbackUrl(string $url, string $attribute, string $tag = '', bool $insidePicture = false): bool
    {
        $attribute = strtolower($attribute);
        $normalized = strtolower(UrlSafety::canonicalize($url));
        for ( $index = 0; $index < 2 && str_contains($normalized, '%'); ++$index ) {
            $normalized = rawurldecode($normalized);
        }

        $normalized = preg_replace('/[\x00-\x20\x7f]+/', '', $normalized) ?? '';
        if ( '' === $normalized || '' !== UrlSafety::sanitize($normalized) ) {
            return true;
        }

        if ( self::isImageLoadingUrlAttribute($tag, $attribute, $insidePicture) && self::isSafeSvgDataImageUrl($url) ) {
            return true;
        }

        // An SVG <image>/<feImage> only paints its reference as an image.
        $svgImageHref = in_array(strtolower($tag), array( 'image', 'feimage' ), true) && in_array($attribute, array( 'href', 'xlink:href' ), true);

        return (self::isImageLoadingUrlAttribute($tag, $attribute, $insidePicture) || ('' === $tag && 'src' === $attribute) || $svgImageHref) && (bool) preg_match('#^data:image/(?:avif|gif|jpeg|png|webp);base64,[a-z0-9+/=]+$#i', $normalized);
    }

    /**
     * Attributes whose URL the browser only ever loads as an image: `img`
     * src/srcset, and `source` src/srcset when the source feeds a `picture`.
     */
    public static function isImageLoadingUrlAttribute(string $tag, string $attribute, bool $insidePicture = false): bool
    {
        if ( ! in_array(strtolower($attribute), array( 'src', 'srcset' ), true) ) {
            return false;
        }
        $tag = strtolower($tag);

        return 'img' === $tag || ( 'source' === $tag && $insidePicture );
    }

    /**
     * A size-bounded `data:image/svg+xml` URL, percent-encoded or base64.
     */
    public static function isSafeSvgDataImageUrl(string $url): bool
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ( '' === $url || strlen($url) > self::MAX_SVG_DATA_IMAGE_URL_BYTES ) {
            return false;
        }
        if ( ! preg_match('#^data:image/svg\+xml((?:;[a-z0-9._+-]+(?:=[a-z0-9._+-]+)?)*),(.+)$#is', $url, $parts) ) {
            return false;
        }
        if ( preg_match('/;base64$/i', $parts[1]) ) {
            $payload = (string) preg_replace('/\s+/', '', $parts[2]);
            return 1 === preg_match('#^[a-z0-9+/]+={0,2}$#i', $payload) && false !== base64_decode($payload, true);
        }
        if ( str_contains(strtolower($parts[1]), 'base64') ) {
            return false;
        }

        // Percent-encoded payloads may not carry raw control characters.
        return 1 !== preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $parts[2]);
    }

    /** True when a `<source>` (or any element) sits directly in a `<picture>`. */
    public static function isInsidePicture(DOMElement $element): bool
    {
        $parent = $element->parentNode;

        return $parent instanceof DOMElement && 'picture' === strtolower($parent->tagName);
    }

    /**
     * @return array{html: string, bytes: int, truncated: bool}
     */
    public static function boundedFallbackHtml(string $html): array
    {
        $bytes = strlen($html);
        if ( $bytes > 2000 ) {
            return array(
                'html'      => mb_strcut($html, 0, 2000, 'UTF-8') . '...',
                'bytes'     => $bytes,
                'truncated' => true,
            );
        }

        return array(
            'html'      => $html,
            'bytes'     => $bytes,
            'truncated' => false,
        );
    }

    /**
     * @return array{text: string, bytes: int, truncated: bool}
     */
    public static function boundedFallbackText(string $text): array
    {
        $bytes = strlen($text);
        if ( $bytes > 2000 ) {
            return array(
                'text'      => mb_strcut($text, 0, 2000, 'UTF-8') . '...',
                'bytes'     => $bytes,
                'truncated' => true,
            );
        }

        return array(
            'text'      => $text,
            'bytes'     => $bytes,
            'truncated' => false,
        );
    }

    public static function mergeClassNames(string ...$classNames): string
    {
        $classes = array();
        foreach ( $classNames as $className ) {
            foreach ( self::tokens($className) as $class ) {
                if ( '' !== $class && ! in_array($class, $classes, true) ) {
                    $classes[] = $class;
                }
            }
        }

        return implode(' ', $classes);
    }

    public static function htmlAttributeString(array $attrs): string
    {
        $html = '';
        foreach ( $attrs as $name => $value ) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }

    /**
     * @param array<int, string> $tagNames
     */
    public static function hasAncestorTag(DOMElement $element, array $tagNames): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement && 'body' !== ( $tag = strtolower($node->tagName) ); $node = $node->parentNode ) {
            if ( in_array($tag, $tagNames, true) ) {
                return true;
            }
        }

        return false;
    }

    /** Inert metadata descendants are not authored page content. */
    public static function hasNonAuthoredAncestor(DOMElement $element): bool
    {
        return self::hasAncestorTag($element, array( 'template', 'script', 'style', 'noscript' ));
    }

    public static function hasSourceNavigationSignal(DOMElement $element): bool
    {
        if ( MenuVocabulary::isMenuLandmark($element) ) {
            return true;
        }

        return MenuVocabulary::containsMenuToken(self::attr($element, 'class') . ' ' . self::attr($element, 'id'));
    }

    /**
     * Sanitize a navigation URL, dropping control characters and javascript: schemes.
     */
    public static function safeNavigationUrl(string $url): string
    {
        return LinkUrlSanitizer::sanitize($url);
    }

    public static function runtimeIslandSelector(DOMElement $element): string
    {
        $id = trim(self::attr($element, 'id'));
        if ( '' !== $id ) {
            return '#' . $id;
        }

        foreach ( self::tokens(self::attr($element, 'class')) as $class ) {
            if ( '' !== $class ) {
                return '.' . $class;
            }
        }

        return self::elementSelector($element);
    }

    /**
     * Whether the element is a standalone run of text: it holds only text, and
     * some of it, with no inline event handlers, and its parent holds no loose
     * text beside it, so it stands alone as one block's content.
     */
    public static function isStandaloneTextLeaf(DOMElement $element): bool
    {
        if ( '' === trim($element->textContent) || array() !== self::eventMetadata($element) ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return false;
            }
        }
        foreach ( $element->parentNode?->childNodes ?? array() as $sibling ) {
            if ( $sibling instanceof DOMText && '' !== trim($sibling->textContent) ) {
                return false;
            }
        }
        return true;
    }

    public static function eventMetadata(DOMElement $element): array
    {
        $events = array();
        foreach ( self::htmlAttributes($element) as $name => $value ) {
            if ( preg_match('/^on([a-z]+)$/i', $name, $matches) ) {
                $events[] = array(
                    'type'      => strtolower($matches[1]),
                    'attribute' => strtolower($name),
                );
            }
            if ( \Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute::hasDeclaredEvent($name, $value) ) {
                $events[] = array(
                    'type'      => 'declared',
                    'attribute' => $name,
                );
            }
        }

        return $events;
    }

    public static function isSafeSvgContent(string $content): bool
    {
        $document = SvgSanitizer::parse($content);
        return null !== $document && SvgSanitizer::accepts($document, false);
    }

    /**
     * Validate markup intended for a trusted inline SVG rendering surface.
     *
     * This deliberately accepts a small, passive SVG subset instead of trying
     * to clean caller-controlled markup. XML parsing makes entity decoding and
     * the single-root requirement part of the boundary rather than regexes.
     */
    public static function isSafeInlineSvgMarkup(string $markup): bool
    {
        if ( str_contains($markup, "\0") || str_contains($markup, '<?') ) {
            return false;
        }
        $document = SvgSanitizer::parse($markup);
        return null !== $document && SvgSanitizer::accepts($document, standalone: false, localReferencesOnly: true);
    }

    /**
     * A resource carrier with no layout footprint or remaining page-local consumers.
     * Local symbol uses are copied into their consumer SVGs by SvgMaterializer.
     *
     * A zero width or height, or inline absolute/fixed positioning, proves no
     * layout footprint. Otherwise even definitions-only SVGs occupy space.
     * An inline display:none carrier is not enough: conditional author styles
     * can still give it visibility in document context.
     */
    public static function isUnreferencedDefinitionsSvg(DOMElement $element, bool $knownOutOfFlow = false): bool
    {
        if ('svg' !== strtolower($element->tagName) || 0 === self::childElementCount($element)) {
            return false;
        }
        $zero = static fn (string $value): bool => 1 === preg_match('/^\s*[+-]?(?:0+(?:\.0+)?|\.0+)(?:px|em|rem|%)?\s*$/i', $value);
        $inline = self::attr($element, 'style');
        $hasZeroBox = false;
        foreach (array('width', 'height') as $axis) {
            $declaration = CssRuleAnalyzer::declarations($inline, array($axis))[0] ?? null;
            $styled = null !== $declaration ? (string) preg_replace('/\s*!\s*important\s*$/i', '', $declaration['value']) : null;
            $hasZeroBox = $hasZeroBox || (null !== $styled ? $zero($styled) : $zero(self::attr($element, $axis)));
        }
        $hasNoLayoutFootprint = $knownOutOfFlow || $hasZeroBox
            || array() !== array_filter(CssRuleAnalyzer::declarations($inline, array('position')), static fn (array $declaration): bool => in_array(strtolower((string) preg_replace('/\s*!\s*important\s*$/i', '', $declaration['value'])), array('absolute', 'fixed'), true));
        if (! $hasNoLayoutFootprint) {
            return false;
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && !in_array(strtolower($child->tagName), array('defs', 'symbol', 'style', 'title', 'desc', 'metadata'), true)) {
                return false;
            }
            if (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '')) {
                return false;
            }
        }

        $ids = array();
        foreach (array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'), false)) as $descendant) {
            $id = self::attr($descendant, 'id');
            if ('' !== $id) {
                if (self::documentReferencesFragmentId($descendant, $id, true)
                    || (DocumentReferenceIndex::forDocument($element->ownerDocument)?->referencesCssFragment($id) ?? false)) {
                    return false;
                }
                $ids[$id] = $descendant;
            }
        }
        foreach ($element->ownerDocument?->getElementsByTagName('*') ?? array() as $candidate) {
            // The shared fragment helper covers HTML href/idrefs; SVG also uses
            // xlink:href and CSS URLs in stylesheets and presentation attributes.
            $href = trim(self::attr($candidate, 'xlink:href'));
            if (str_starts_with($href, '#') && isset($ids[rawurldecode(substr($href, 1))])
                && !self::isCopiedSymbolUse($candidate, $ids[rawurldecode(substr($href, 1))])) {
                return false;
            }
            $values = 'style' === strtolower($candidate->tagName) ? array($candidate->textContent) : array();
            foreach ($candidate->attributes as $attribute) {
                if (in_array(strtolower($attribute->name), array('style', 'mask', 'filter', 'clip-path', 'fill', 'stroke', 'marker', 'marker-start', 'marker-mid', 'marker-end'), true)) {
                    $values[] = $attribute->value;
                }
            }
            foreach ($values as $value) {
                if (preg_match_all('/\burl\s*\(\s*["\']?#([^\s"\')]+)["\']?\s*\)/i', $value, $matches)) {
                    foreach ($matches[1] as $id) {
                        if (isset($ids[rawurldecode($id)])) {
                            return false;
                        }
                    }
                }
            }
        }
        return true;
    }

    /** Referenced definitions-only SVGs must stay in the page, not in an image document. */
    public static function isDefinitionsOnlySvg(DOMElement $element): bool
    {
        if ('svg' !== strtolower($element->tagName)) {
            return false;
        }
        $hasDefinitions = false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ('defs' === $tag) {
                    $hasDefinitions = $hasDefinitions || 0 < $child->getElementsByTagName('*')->length;
                } elseif (in_array($tag, self::NEVER_RENDERED_SVG_DEFINITIONS, true)) {
                    // SVG never renders these directly, inside <defs> or not.
                    $hasDefinitions = true;
                } elseif (!in_array($tag, array('style', 'title', 'desc', 'metadata'), true)) {
                    return false;
                }
            } elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '')) {
                return false;
            }
        }
        return $hasDefinitions;
    }

    /**
     * Whether an inline SVG carries any drawable artwork worth preserving.
     *
     * Returns true when the SVG has at least one shape/structure element
     * (path/circle/rect/text/g/...) outside of any foreignObject subtree.
     * Elements that carry no visual artwork on their own — script/style/
     * foreignObject (all stripped during sanitization) and the metadata-only
     * title/desc/metadata — do not count. An SVG whose only content is unsafe
     * has nothing left to render once sanitized, so callers fall back to the
     * bounded diagnostic instead of emitting an empty graphic.
     */
    public static function svgHasDrawableContent(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ( in_array($tag, array( 'script', 'style', 'foreignobject', 'title', 'desc', 'metadata', 'defs' ), true) ) {
                continue;
            }
            if ( self::hasAncestorTag($child, array( 'foreignobject' )) ) {
                continue;
            }
            // A <use> that points at an external sprite file (href="sprite.svg#id"
            // rather than a local "#id") cannot be inlined: the referenced symbol
            // lives in another file that does not travel with the imported markup,
            // so the emitted <use> would render nothing. It carries no drawable
            // artwork of its own, so it does not, by itself, make the SVG
            // preservable — the SVG falls through to the bounded fallback
            // diagnostic instead of emitting a broken external reference. A local
            // <use href="#id"> (resolved against an in-document symbol/defs) and
            // any real shape element still count as drawable.
            if ( 'use' === $tag && self::isExternalSpriteUse($child) ) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** Phrasing content a foreignObject-wrapped text label may hold. */
    private const FIT_TEXT_PHRASING = array( 'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr' );

    /** The native text tags a foreignObject-wrapped label may lower through. */
    private const FIT_TEXT_TAGS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span' );

    /**
     * The one text element an SVG holds inside a sole foreignObject, or null
     * when the SVG is not that shape.
     *
     * The "fit text" technique renders a line of text at its measured width by
     * wrapping it in an SVG sizing box: `<svg viewBox="..."><foreignObject
     * width="100%" height="100%"><p>Label</p></foreignObject></svg>`. The SVG
     * itself paints nothing; the text element's own phrasing content is the
     * whole rendering. A matching SVG holds one foreignObject child whose only
     * element is a p, h1-h6, or phrasing-only div/span with visible text — no
     * stray content, no second element, no painted SVG content. Anything else
     * (forms, several elements, nested SVG) keeps the inline-SVG fallback.
     */
    public static function foreignObjectSoleTextElement(DOMElement $svg): ?DOMElement
    {
        if ( 'svg' !== strtolower($svg->tagName) ) {
            return null;
        }
        $object = null;
        foreach ( $svg->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $object || 'foreignobject' !== strtolower($child->tagName) ) {
                    return null;
                }
                $object = $child;
                continue;
            }
            if ( ( XML_TEXT_NODE === $child->nodeType && '' === trim((string) $child->textContent) ) || XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            return null;
        }
        if ( null === $object ) {
            return null;
        }

        $text = null;
        foreach ( $object->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $text || ! self::isFitTextElement($child) ) {
                    return null;
                }
                $text = $child;
                continue;
            }
            if ( ( XML_TEXT_NODE === $child->nodeType && '' === trim((string) $child->textContent) ) || XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            return null;
        }

        return null !== $text && '' !== trim($text->textContent ?? '') ? $text : null;
    }

    /** Whether the element is a text tag whose content is phrasing-only. */
    private static function isFitTextElement(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), self::FIT_TEXT_TAGS, true) ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || ! in_array(strtolower($descendant->tagName), self::FIT_TEXT_PHRASING, true) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a <use> element references an external sprite file rather than an
     * in-document fragment. An external reference is any href/xlink:href whose
     * target is not a bare local "#id" fragment.
     */
    public static function isExternalSpriteUse(DOMElement $element): bool
    {
        $href = trim(self::attr($element, 'href'));
        if ( '' === $href ) {
            $href = trim(self::attr($element, 'xlink:href'));
        }

        return '' !== $href && '#' !== substr($href, 0, 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function dedupeArrayRows(array $rows): array
    {
        return DeterministicRowDeduplicator::dedupe($rows);
    }

    /**
     * Whether the element is the opener of a projected native dialog: its id is
     * named by a captured dialog's `data-blocks-engine-triggers`. Such a control
     * owns that dialog and is never redundant hamburger or navigation chrome.
     */
    public static function isBoundCapturedDialogTrigger(DOMElement $element): bool
    {
        return self::isBoundCapturedDialogControl($element, 'data-blocks-engine-triggers');
    }

    /**
     * Whether the element is a declared close control of a projected native
     * dialog (a popover's `popovertargetaction="hide"` button): its id is named
     * by a captured dialog's `data-blocks-engine-closers`. The dialog's view
     * script closes from it by id, so it is dialog chrome that must render,
     * never a redundant menu toggle, whatever its label or icon.
     */
    public static function isBoundCapturedDialogCloser(DOMElement $element): bool
    {
        return self::isBoundCapturedDialogControl($element, 'data-blocks-engine-closers');
    }

    /**
     * Whether a native button inside a dialog is one the dialog's view script
     * closes from by name: an accessible label saying "close", or a `close`,
     * `x` or `×` text. That name survives on core/button, so the control needs
     * no capture binding of its own. Mirrors `closeControl()` in
     * {@see \Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract}.
     */
    public static function isNamedDialogCloseControl(DOMElement $element): bool
    {
        if ( 'button' !== strtolower($element->tagName) || $element->hasAttribute('hidden') ) {
            return false;
        }
        // core/button keeps one label: the aria-label, or else the title.
        $label = trim(self::attr($element, 'aria-label'));
        if ( '' === $label ) {
            $label = trim(self::attr($element, 'title'));
        }
        if ( ! str_contains(strtolower($label), 'close') && ! in_array(strtolower(trim($element->textContent)), array( 'close', 'x', '×' ), true) ) {
            return false;
        }
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'dialog' === strtolower($node->tagName) || 'true' === self::attr($node, 'data-blocks-engine-captured-dialog') ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a dialog the engine projected from the capture, and drives with its own view script, holds the element. */
    public static function isInsideProjectedDialog(DOMElement $element): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'true' === self::attr($node, 'data-blocks-engine-captured-dialog') ) {
                return true;
            }
        }

        return false;
    }

    private static function isBoundCapturedDialogControl(DOMElement $element, string $binding): bool
    {
        $id = trim(self::attr($element, 'id'));
        $document = $element->ownerDocument;
        if ( '' === $id || null === $document ) {
            return false;
        }
        $index = DocumentReferenceIndex::forDocument($document);
        if (null !== $index) return $index->bindsDialogControl($binding, $id);
        foreach ( $document->getElementsByTagName('*') as $dialog ) {
            if ( $dialog instanceof DOMElement
                && 'true' === self::attr($dialog, 'data-blocks-engine-captured-dialog')
                && in_array($id, self::tokens(self::attr($dialog, $binding)), true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ids a disclosure control names: its `aria-controls`, then the target its
     * toggle script opens. A copied `aria-controls` can go stale unnoticed,
     * because the browser toggles by the script's target.
     *
     * @return list<string>
     */
    public static function controlledIds(DOMElement $control): array
    {
        $target = trim(self::attr($control, 'data-bs-target') ?: self::attr($control, 'data-target'));
        if ( '' === $target && 'collapse' === strtolower(trim(self::attr($control, 'data-bs-toggle') ?: self::attr($control, 'data-toggle'))) ) {
            $target = trim(self::attr($control, 'href'));
        }
        $ids = self::tokens(self::attr($control, 'aria-controls'));
        if ( 1 === preg_match('/^#([^\s.#:>+~,\[]+)$/', $target, $match) ) {
            $ids[] = $match[1];
        }

        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => '' !== $id)));
    }

    /** The element inside $scope that a disclosure control opens. */
    public static function controlledPanel(DOMElement $control, DOMElement $scope): ?DOMElement
    {
        foreach ( self::controlledIds($control) as $id ) {
            foreach ( $scope->getElementsByTagName('*') as $candidate ) {
                if ( $candidate->getAttribute('id') === $id && ! self::elementContains($candidate, $control) ) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** Whether an id-referenced control target owns a navigation landmark. */
    public static function controlsSourceNavigation(DOMElement $control): bool
    {
        $document = $control->ownerDocument;
        $targetId = trim(self::attr($control, 'aria-controls'));
        if ( null === $document || '' === $targetId || preg_match('/\s/', $targetId) ) return false;
        $target = $document->getElementById($targetId);
        return $target instanceof DOMElement
            && ( 'nav' === strtolower($target->tagName) || 0 < $target->getElementsByTagName('nav')->length );
    }

    /**
     * The single image an autonomous custom element host renders, when the host
     * contains nothing but that image (optionally inside picture/source).
     * Such hosts are owned by the media path: promoted to core/image when the
     * host is provably inert, otherwise kept verbatim as responsive media.
     */
    public static function imageOnlyCustomElement(DOMElement $element): ?DOMElement
    {
        if ( ! str_contains($element->tagName, '-') || '' !== trim($element->textContent ?? '') ) {
            return null;
        }

        $images = $element->getElementsByTagName('img');
        if ( 1 !== $images->length || ! $images->item(0) instanceof DOMElement ) {
            return null;
        }

        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && ! in_array(strtolower($descendant->tagName), array( 'img', 'picture', 'source' ), true) ) {
                return null;
            }
        }

        return $images->item(0);
    }

    /** Whether a subtree contains native media with a captured source. */
    public static function hasCapturedIframe(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('iframe') as $iframe ) {
            if ( '' !== trim(self::attr($iframe, 'src')) ) {
                return true;
            }
        }

        return false;
    }

    public static function hasRenderableMediaContent(DOMElement $element): bool
    {
        if ( self::hasCapturedIframe($element) ) {
            return true;
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            $tag = strtolower($descendant->tagName);
            if ( 'picture' === $tag && self::pictureHasRenderableSource($descendant) ) {
                return true;
            }
            if ( in_array($tag, array( 'img', 'video' ), true) ) {
                if ( '' !== trim(self::attr($descendant, 'src'))
                    || ( 'img' === $tag && '' !== trim(self::attr($descendant, 'srcset')) )
                ) {
                    return true;
                }
                if ( 'video' === $tag ) {
                    foreach ( $descendant->childNodes as $source ) {
                        if ( $source instanceof DOMElement && 'source' === strtolower($source->tagName) && '' !== trim(self::attr($source, 'src')) ) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** Whether a subtree holds nothing but native media or media-support
     * markup (`img`, `video`, `picture`, `source`, `track`, `iframe`) and at least one
     * of them carries a captured source, or only passive static graphics,
     * so the host renders all of its content without a script.
     */
    public static function hasOnlyRenderableMediaContent(DOMElement $element): bool
    {
        if ( self::staticGraphicOnlyCustomElement($element) ) {
            return true;
        }
        if ( ! self::hasRenderableMediaContent($element) ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && ! in_array(strtolower($descendant->tagName), array( 'img', 'video', 'picture', 'source', 'track', 'iframe' ), true) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an autonomous custom element is empty light DOM whose only
     * rendered output is its own inline background image or colour, so it
     * already paints exactly what the equivalent `div` would.
     */
    public static function backgroundPaintOnlyCustomElement(DOMElement $element): bool
    {
        if ( ! str_contains($element->tagName, '-') ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE !== $child->nodeType && ( XML_TEXT_NODE !== $child->nodeType || '' !== trim($child->textContent ?? '') ) ) {
                return false;
            }
        }

        $style = self::attr($element, 'style');
        if ( '' !== ( new BackgroundImageExtractor() )->urlFromStyle($style) ) {
            return true;
        }
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $value ] ) {
            if ( in_array($name, array( 'background', 'background-color' ), true)
                && ! str_contains(strtolower($value), 'url(')
                && 1 !== preg_match('/^(?:|none|transparent|initial|inherit|unset|revert(?:-layer)?)$/i', preg_replace('/\s*!important$/i', '', $value) ?? '')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a textless custom host contains only nonempty graphics. Its SVG
     * passes the same safety boundary as a standalone SVG, because the host is
     * transparent and the SVG converter materializes that SVG either way.
     * Plain span/div chains may wrap a single graphic; branching or
     * configuration-bearing wrappers are not evidence of passive content.
     */
    public static function staticGraphicOnlyCustomElement(DOMElement $element): bool
    {
        if ( ! str_contains($element->tagName, '-') || '' !== trim($element->textContent ?? '') ) {
            return false;
        }

        $hasGraphic = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            while ( in_array(strtolower($child->tagName), array( 'span', 'div' ), true) ) {
                foreach ( $child->attributes as $attribute ) {
                    if ( ! BoxTree::isEvidenceAttribute($attribute->nodeName) && ! in_array(strtolower($attribute->nodeName), array( 'class', 'id', 'style' ), true) ) {
                        return false;
                    }
                }
                if ( 1 !== $child->childElementCount || ! $child->firstElementChild instanceof DOMElement ) {
                    return false;
                }
                $child = $child->firstElementChild;
            }
            $tag = strtolower($child->tagName);
            if ( 'svg' === $tag ) {
                if ( ! self::svgHasDrawableContent($child) || ! self::isSafeSvgContent(self::outerHtml($child)) ) {
                    return false;
                }
            } elseif ( 'img' === $tag ) {
                if ( '' === trim(self::attr($child, 'src')) && '' === trim(self::attr($child, 'srcset')) ) {
                    return false;
                }
            } elseif ( 'picture' === $tag ) {
                if ( ! self::pictureHasRenderableSource($child) ) {
                    return false;
                }
                foreach ( $child->getElementsByTagName('*') as $descendant ) {
                    if ( ! in_array(strtolower($descendant->tagName), array( 'img', 'source' ), true) ) {
                        return false;
                    }
                }
            } else {
                return false;
            }
            $hasGraphic = true;
        }

        return $hasGraphic;
    }

    /**
     * Whether $container is $element or one of its ancestors. Shared DOM
     * ancestry helper; consumed by form dispatch and navigation suppression.
     */
    /**
     * Copy into each `<svg>` of a detached clone the page-level definitions
     * (a sprite `<symbol>`, gradients) it references by fragment, so markup
     * serialized from the clone paints without the page store it leaves behind.
     */
    public static function copyReferencedSvgDefinitions(DOMElement $clone): DOMElement
    {
        $document = $clone->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return $clone;
        }
        $svgs = 'svg' === strtolower($clone->tagName) ? array( $clone ) : iterator_to_array($clone->getElementsByTagName('svg'), false);
        foreach ( $svgs as $svg ) {
            $references = array();
            foreach ( $svg->getElementsByTagName('*') as $node ) {
                foreach ( array( 'href', 'xlink:href' ) as $attribute ) {
                    $value = trim(self::attr($node, $attribute));
                    if ( str_starts_with($value, '#') && strlen($value) > 1 ) {
                        $references[substr($value, 1)] = true;
                    }
                }
            }
            foreach ( $svg->getElementsByTagName('*') as $node ) {
                unset($references[self::attr($node, 'id')]);
            }
            if ( array() === $references ) {
                continue;
            }
            $defs = null;
            // The first element with a referenced id is its definition, as in the browser.
            foreach ( $document->getElementsByTagName('*') as $definition ) {
                $id = $definition instanceof DOMElement ? self::attr($definition, 'id') : '';
                if ( '' === $id || ! isset($references[$id]) || ! in_array(strtolower($definition->tagName), array( 'symbol', 'lineargradient', 'radialgradient', 'clippath', 'mask', 'pattern', 'filter', 'g', 'path' ), true) ) {
                    continue;
                }
                unset($references[$id]);
                $defs ??= $svg->appendChild($document->createElement('defs'));
                $defs->appendChild($definition->cloneNode(true));
            }
        }

        return $clone;
    }

    /**
     * Replace an icon's one `<use>` of an in-document symbol with the shapes it
     * draws, so the SVG's own markup is its artwork. The SVG takes a symbol's
     * viewBox, because the symbol fills it. A positioned or unresolved `<use>` stays.
     */
    public static function inlineSpriteUses(DOMElement $svg): void
    {
        $document = $svg->ownerDocument;
        $uses = iterator_to_array($svg->getElementsByTagName('use'), false);
        if ( ! $document instanceof DOMDocument || 1 !== count($uses) ) {
            return;
        }
        $use = $uses[0];
        $href = trim(self::attr($use, 'href') ?: self::attr($use, 'xlink:href'));
        if ( ! str_starts_with($href, '#') || '' !== self::attr($use, 'x') . self::attr($use, 'y') . self::attr($use, 'width') . self::attr($use, 'height') . self::attr($use, 'transform') ) {
            return;
        }
        // The first element with the id is its definition, as in the browser.
        foreach ( $document->getElementsByTagName('*') as $definition ) {
            if ( self::attr($definition, 'id') !== substr($href, 1) ) {
                continue;
            }
            if ( 'symbol' !== strtolower($definition->tagName) ) {
                return;
            }
            // Each group keeps the paint its source element passes down.
            $groups = array();
            foreach ( array( $use, $definition ) as $source ) {
                $group = $document->createElement('g');
                foreach ( $source->attributes as $attribute ) {
                    if ( ! in_array(strtolower($attribute->nodeName), array( 'id', 'href', 'xlink:href', 'viewbox', 'preserveaspectratio', 'width', 'height', 'xmlns' ), true) ) {
                        $group->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
                    }
                }
                $groups[] = $group;
            }
            foreach ( $definition->childNodes as $child ) {
                $groups[1]->appendChild($child->cloneNode(true));
            }
            $groups[0]->appendChild($groups[1]);
            $viewBox = self::attr($definition, 'viewBox') ?: self::attr($definition, 'viewbox');
            if ( '' !== $viewBox ) {
                $svg->removeAttribute('viewbox');
                $svg->setAttribute('viewBox', $viewBox);
            }
            $use->parentNode?->replaceChild($groups[0], $use);
            return;
        }
    }

    public static function elementContains(DOMElement $container, DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->isSameNode($container) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recover a missing image URL from ancestor host metadata such as
     * `data-image-info` JSON. Non-JSON values are ignored.
     */
    public static function imageUrlFromHostMetadata(DOMElement $image): string
    {
        for ( $node = $image; $node instanceof DOMElement; $node = $node->parentNode ) {
            $url = self::imageUrlFromInfoValue(trim(self::attr($node, 'data-image-info')));
            if ( '' !== $url ) {
                return $url;
            }
        }

        return '';
    }

    public static function materializeMissingImageSources(DOMElement $root): void
    {
        $images = array();
        if ( 'img' === strtolower($root->tagName) ) {
            $images[] = $root;
        }
        foreach ( $root->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement ) {
                $images[] = $image;
            }
        }
        foreach ( $images as $image ) {
            if ( '' !== trim(self::attr($image, 'src')) ) {
                continue;
            }
            $url = self::imageUrlFromHostMetadata($image);
            if ( '' !== $url ) {
                $image->setAttribute('src', $url);
            }
        }
        self::dropSourcelessPictures($root);
    }

    private static function dropSourcelessPictures(DOMElement $root): void
    {
        $pictures = array();
        foreach ( $root->getElementsByTagName('picture') as $picture ) {
            if ( $picture instanceof DOMElement ) {
                $pictures[] = $picture;
            }
        }
        foreach ( $pictures as $picture ) {
            if ( self::pictureHasRenderableSource($picture) || $picture === $root || ! $picture->parentNode ) {
                continue;
            }
            $picture->parentNode->removeChild($picture);
        }
    }

    private static function pictureHasRenderableSource(DOMElement $picture): bool
    {
        foreach ( $picture->getElementsByTagName('source') as $source ) {
            if ( $source instanceof DOMElement && ( '' !== trim(self::attr($source, 'srcset')) || '' !== trim(self::attr($source, 'src')) ) ) {
                return true;
            }
        }
        foreach ( $picture->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement && ( '' !== trim(self::attr($image, 'src')) || '' !== trim(self::attr($image, 'srcset')) ) ) {
                return true;
            }
        }

        return false;
    }

    private static function imageUrlFromInfoValue(string $value): string
    {
        $decoded = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ( '' === $decoded || ( ! str_starts_with($decoded, '{') && ! str_starts_with($decoded, '[') ) ) {
            return '';
        }
        $data = json_decode($decoded, true);
        if ( ! is_array($data) ) {
            return '';
        }
        $stack = array( $data );
        $depth = 0;
        while ( array() !== $stack && $depth < 8 ) {
            $node = array_pop($stack);
            ++$depth;
            if ( ! is_array($node) ) {
                continue;
            }
            foreach ( $node as $key => $item ) {
                if ( is_string($item) && is_string($key) && 1 === preg_match('/(?:url|src)$/i', $key) && self::isSafeImageSourceUrl($item) ) {
                    return $item;
                }
                if ( is_array($item) ) {
                    $stack[] = $item;
                }
            }
        }

        return '';
    }

    private static function isSafeImageSourceUrl(string $url): bool
    {
        if ( self::isSafeSvgDataImageUrl($url) ) {
            return true;
        }
        if ( ! self::safeFallbackUrl($url, 'src', 'img') ) {
            return false;
        }
        $normalized = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        for ( $index = 0; $index < 2 && str_contains($normalized, '%'); ++$index ) {
            $normalized = rawurldecode($normalized);
        }
        if ( '' === $normalized ) {
            return false;
        }
        $parts = parse_url($url);
        if ( is_array($parts) && ( isset($parts['user']) || isset($parts['pass']) ) ) {
            return false;
        }
        if ( ! preg_match('/^([a-z][a-z0-9+.-]*):/i', $normalized, $scheme) ) {
            return true;
        }

        return in_array($scheme[1], array( 'http', 'https' ), true)
            || (bool) preg_match('#^data:image/(?:avif|gif|jpeg|png|webp);base64,[a-z0-9+/=]+$#i', $normalized);
    }

    public static function hasAriaHiddenAncestor(DOMElement $element): bool
    {
        for ( $candidate = $element; $candidate instanceof DOMElement; $candidate = $candidate->parentNode instanceof DOMElement ? $candidate->parentNode : null ) {
            if ( self::isAriaHidden($candidate) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int, DOMElement>
     */
    public static function descendantElements(DOMElement $element): array
    {
        $descendants = array();
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            self::collectElements($child, $descendants);
        }

        return $descendants;
    }

    /**
     * Append the element and its descendants, in document order, to one list:
     * returning a list per level would copy deep elements once per ancestor.
     *
     * @param list<DOMElement> $elements
     */
    private static function collectElements(DOMElement $element, array &$elements): void
    {
        $elements[] = $element;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                self::collectElements($child, $elements);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public static function safeDataAttributes(DOMElement $element): array
    {
        $data = array();
        foreach ( self::htmlAttributes($element) as $name => $value ) {
            if ( DeviceImageSources::ATTRIBUTE !== $name && preg_match('/^data-[a-z0-9_-]+$/i', $name) && strlen($value) <= 300 && ! preg_match('/javascript\s*:/i', $value) ) {
                $data[$name] = $value;
            }
        }

        return $data;
    }

    public static function belongsToTable(DOMElement $element, DOMElement $table): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'table' !== strtolower($node->tagName) ) {
                continue;
            }

            return $node->isSameNode($table);
        }

        return false;
    }

    public static function sourceElementIdentity(DOMElement $element): string
    {
        return $element->getNodePath() ?? '';
    }

    public static function figureMediaElement(DOMElement $figure, string $tagName): ?DOMElement
    {
        // The figure is that media's figure only when the media (directly or
        // inside one plain wrapper) is its sole content besides a figcaption.
        // Any other sibling — an overlay card, a label — is content a lone
        // media block has nowhere to keep, so the figure is not claimed.
        $content = null;
        foreach ( $figure->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }

            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'figcaption', 'script', 'style', 'template', 'noscript' ), true) ) {
                continue;
            }

            if ( ! $child instanceof DOMElement && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( ! $child instanceof DOMElement || null !== $content ) {
                return null;
            }

            $content = $child;
        }

        if ( ! $content instanceof DOMElement ) {
            return null;
        }

        if ( strtolower($content->tagName) === strtolower($tagName) ) {
            return $content;
        }

        if ( ! in_array(strtolower($content->tagName), array( 'div', 'span', 'p' ), true) ) {
            return null;
        }

        return self::onlyChildElement($content, $tagName);
    }

    public static function imageOnlyCarrierElement(DOMElement $element): ?DOMElement
    {
        $customImage = SourceDom::imageOnlyCustomElement($element);
        if ( $customImage instanceof DOMElement ) {
            return $customImage;
        }
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span' ), true) || '' !== trim($element->textContent ?? '') ) {
            return null;
        }

        $image = null;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
                continue;
            }

            $candidate = 'img' === strtolower($child->tagName) ? $child : self::imageOnlyCarrierElement($child);
            if ( ! $candidate instanceof DOMElement || $image instanceof DOMElement ) {
                return null;
            }
            $image = $candidate;
        }

        return $image;
    }

    public static function renderedTextContent(DOMElement $element): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                $text .= $child->textContent ?? '';
                continue;
            }

            if ( ! $child instanceof DOMElement || in_array(strtolower($child->tagName), array( 'script', 'style', 'template' ), true) ) {
                continue;
            }

            $text .= self::renderedTextContent($child);
        }

        return trim($text);
    }

    /**
     * Whether an anchor points at a destination rather than driving an in-page
     * control. A menu toggle authored as an anchor targets a fragment, a
     * `javascript:` URL or nothing at all, and usually declares `aria-controls`
     * or `aria-expanded`; a language or theme switcher targets a real URL.
     */
    public static function navigatesToDestination(DOMElement $anchor): bool
    {
        if ( $anchor->hasAttribute('aria-controls') || $anchor->hasAttribute('aria-expanded') ) {
            return false;
        }

        $href = trim(self::attr($anchor, 'href'));
        if ( '' === $href || str_starts_with($href, '#') ) {
            return false;
        }

        return ! str_starts_with(strtolower($href), 'javascript:');
    }

    /**
     * @return list<DOMElement>
     */
    public static function elementElementChildren(DOMElement $element): array
    {
        return array_values(array_filter(
            iterator_to_array($element->childNodes),
            static fn (mixed $child): bool => $child instanceof DOMElement
        ));
    }

    /** Capture runtime CSS owns these hosts, outside author selector analysis. */
    public static function isCaptureDeviceVisibilityCarrier(DOMElement $element): bool
    {
        return ($element->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && SourceDom::isDocumentVariantRoot($element))
            || SourceDom::isDeviceVisibilityCarrier($element);
    }

    public static function hasRouteBearingDataAttributes(DOMElement $element): bool
    {
        foreach ( $element->attributes as $attribute ) {
            if ( preg_match('/^data-[a-z0-9_-]*url$/i', $attribute->name) && '' !== trim($attribute->value) ) {
                return true;
            }
        }

        return false;
    }

    public static function normalizeHtml5VoidElements(string $html): string
    {
        return preg_replace('/<source\b([^>]*?)(?<!\/)\s*>/i', '<source$1></source>', $html) ?? $html;
    }
}
