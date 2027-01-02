<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/**
 * Centralizes the distinction between document shell landmarks and content-local
 * semantic containers so transformer/materialization decisions stay aligned.
 */
final class ShellLandmarkPolicy
{
    /** @var array<string, string> */
    private const TEMPLATE_PART_AREA_TAGS = array(
        'uncategorized'      => 'div',
        'header'             => 'header',
        'footer'             => 'footer',
        'navigation-overlay' => 'div',
    );

    /**
     * The List View name each landmark kind carries (`metadata.name`).
     *
     * @var array<string, string>
     */
    public const LANDMARK_LABELS = array(
        'header' => 'Header',
        'nav'    => 'Navigation',
        'main'   => 'Main',
        'footer' => 'Footer',
    );

    /** @var array<int, string> */
    private const GLOBAL_SHELL_LANDMARK_TAGS = array( 'header', 'footer', 'nav' );

    /** @var array<int, string> */
    private const SEMANTIC_GROUP_TAGS = array( 'header', 'nav', 'search', 'section', 'article', 'aside', 'footer', 'main' );

    /**
     * Elements whose content model is flow content, so their children convert
     * through the ordinary container strategies. `fieldset` belongs here: HTML
     * defines its content model as an optional `legend` caption followed by flow
     * content, which makes it a grouping wrapper rather than a form control.
     *
     * @var array<int, string>
     */
    private const FLOW_CONTAINER_TAGS = array( 'article', 'aside', 'body', 'center', 'div', 'fieldset', 'footer', 'header', 'main', 'nav', 'search', 'section' );

    /** @var array<int, string> */
    private const WRAPPER_PRESERVING_TAGS = array( 'article', 'aside', 'div', 'footer', 'header', 'main', 'nav', 'search', 'section' );

    /** @var array<int, string> */
    private const INLINE_TOKEN_CONTAINER_TAGS = array( 'div', 'footer', 'header', 'main', 'nav', 'section' );

    /** @var array<int, string> */
    private const INLINE_CONTENT_WRAPPER_TAGS = array( 'article', 'center', 'div', 'footer', 'header', 'main', 'section' );

    public static function isGlobalShellLandmarkTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::GLOBAL_SHELL_LANDMARK_TAGS, true);
    }

    /**
     * Sectioning content regions own their header/footer: a landmark inside one
     * is section-level, never page chrome. `main` is not listed: whether it is
     * a content region depends on whether it also wraps the page header.
     */
    public static function isContentRegionTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), array( 'article', 'aside', 'section' ), true);
    }

    /**
     * A `<footer>` owned by an article, aside, nav, blockquote or
     * figure introduces or closes that content item (an entry's byline, a
     * card's actions, a quote's citation). HTML maps it to no landmark role,
     * so it is never page chrome: the same content-local ancestors
     * isDocumentEdgeLandmark() refuses. An explicit landmark role keeps it.
     */
    public static function isContentItemLandmarkTag(\DOMElement $element): bool
    {
        if ('footer' !== strtolower($element->tagName) || '' !== trim($element->getAttribute('role'))) return false;
        for ($ancestor = $element->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
            $tag = strtolower($ancestor->tagName);
            if (in_array($tag, array('article', 'aside', 'nav', 'blockquote', 'figure'), true)) return true;
            if ('body' === $tag) return false;
        }
        return false;
    }

    /**
     * A unique landmark at the document edge can be page chrome even inside
     * main or a top-level section. Article/aside landmarks remain content.
     */
    public static function isDocumentEdgeLandmark(\DOMElement $element): bool
    {
        $area = self::landmarkKind($element->tagName, $element->getAttribute('role'));
        if (!in_array($area, array('header', 'footer'), true)) return false;
        $root = $element;
        for ($ancestor = $element->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
            if (in_array(strtolower($ancestor->tagName), array('article', 'aside', 'nav', 'blockquote', 'figure'), true)) return false;
            $root = $ancestor;
            if ('body' === strtolower($ancestor->tagName)) break;
        }
        $count = 0;
        foreach ($root->getElementsByTagName('*') as $node) {
            if (self::landmarkKind($node->tagName, $node->getAttribute('role')) !== $area) continue;
            // Section-local landmarks (notably testimonial citations) do not
            // compete with the document's chrome for edge ownership.
            $local = false;
            for ($ancestor = $node->parentNode; $ancestor instanceof \DOMElement && $ancestor !== $root; $ancestor = $ancestor->parentNode) {
                if (in_array(strtolower($ancestor->tagName), array('article', 'aside', 'nav', 'blockquote', 'figure'), true)) { $local = true; break; }
            }
            if (!$local) ++$count;
        }
        if (1 !== $count) return false;
        for ($node = $element; $node !== $root; $node = $node->parentNode) {
            for ($sibling = 'header' === $area ? $node->previousSibling : $node->nextSibling; null !== $sibling; $sibling = 'header' === $area ? $sibling->previousSibling : $sibling->nextSibling) {
                if (self::hasDocumentEdgeContent($sibling)) return false;
            }
        }
        return true;
    }

    /**
     * Empty app containers (for example notification outlets) do not move a
     * landmark away from the document edge. Text, media and controls still do.
     */
    private static function hasDocumentEdgeContent(\DOMNode $node): bool
    {
        if (XML_TEXT_NODE === $node->nodeType) return '' !== trim($node->textContent);
        if (!$node instanceof \DOMElement) return false;
        // A closed dialog takes no place on the page.
        if ('dialog' === strtolower($node->tagName) && !$node->hasAttribute('open')) return false;
        // Only grouping containers are empty outlets. Keep other elements
        // (including media, controls and document resources) as boundaries.
        if (!self::isFlowContainerTag($node->tagName)) return true;
        foreach ($node->childNodes as $child) {
            if (self::hasDocumentEdgeContent($child)) return true;
        }
        return false;
    }

    /**
     * Whether an element comes after everything a page shows: the nearest
     * content before it is the page's own footer, and no content follows it.
     */
    public static function followsPageFooter(\DOMElement $element): bool
    {
        for ($node = $element; $node->parentNode instanceof \DOMElement; $node = $node->parentNode) {
            if (self::hasSiblingContent($node, 'nextSibling')) return false;
            if (self::hasSiblingContent($node, 'previousSibling')) return self::endsWithPageFooter($node->parentNode, $node);
        }
        return false;
    }

    /** Whether the last content of a box, or of the box before one of its children, is the page's footer. */
    private static function endsWithPageFooter(\DOMElement $box, ?\DOMElement $before = null): bool
    {
        for ($node = null === $before ? $box->lastChild : $before->previousSibling; null !== $node; $node = $node->previousSibling) {
            if (self::isDocumentResource($node) || !self::hasDocumentEdgeContent($node)) continue;
            if (!$node instanceof \DOMElement) return false;
            return 'footer' === self::elementLandmarkKind($node) ? !self::isInsideContentRegion($node) : self::endsWithPageFooter($node);
        }
        return false;
    }

    /** Whether a node loads or holds something for the document and has no box of its own. */
    public static function isDocumentResource(\DOMNode $node): bool
    {
        return $node instanceof \DOMElement && in_array(strtolower($node->tagName), array('script', 'style', 'template', 'link', 'meta', 'noscript'), true);
    }

    public static function isSemanticGroupTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::SEMANTIC_GROUP_TAGS, true);
    }

    public static function isFlowContainerTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::FLOW_CONTAINER_TAGS, true);
    }

    public static function isWrapperPreservingTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::WRAPPER_PRESERVING_TAGS, true);
    }

    public static function isColumnsWrapperTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::WRAPPER_PRESERVING_TAGS, true);
    }

    public static function isInlineTokenContainerTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::INLINE_TOKEN_CONTAINER_TAGS, true);
    }

    public static function isInlineContentWrapperTag(string $tagName): bool
    {
        return in_array(strtolower($tagName), self::INLINE_CONTENT_WRAPPER_TAGS, true);
    }

    /**
     * Whether a group records a landmark only through its List View name: the
     * source said `role="main"` (or banner, navigation, contentinfo) on a
     * generic element, and the saved tag does not carry the landmark.
     *
     * @param array<string, mixed> $attrs
     */
    public static function namesRoleOnlyLandmark(array $attrs): bool
    {
        $kind = array_search($attrs['metadata']['name'] ?? null, self::LANDMARK_LABELS, true);
        return false !== $kind && $kind !== self::landmarkKind((string) ($attrs['tagName'] ?? 'div'));
    }

    /**
     * Whether block markup holds a group named as the main landmark. This is
     * the only trace a `role="main"` region leaves (see namesRoleOnlyLandmark()).
     */
    public static function containsNamedMainLandmark(string $markup): bool
    {
        return 1 === preg_match('/"metadata":\{(?:[^{}]|\{[^{}]*\})*"name":"' . self::LANDMARK_LABELS['main'] . '"/', $markup);
    }

    public static function landmarkKind(string $tagName, string $role = '', bool $insideContentLocalCitation = false): string
    {
        $tagName = strtolower($tagName);
        if ( 'footer' === $tagName && $insideContentLocalCitation ) {
            return '';
        }

        if ( in_array($tagName, array( 'header', 'nav', 'main', 'footer' ), true) ) {
            return 'nav' === $tagName ? 'nav' : $tagName;
        }

        return match ( strtolower($role) ) {
            'banner' => 'header',
            'navigation' => 'nav',
            'main' => 'main',
            'contentinfo' => 'footer',
            default => '',
        };
    }

    /**
     * The landmark an element is in its document: landmarkKind(), except that
     * a role-only banner or contentinfo inside page content is none
     * (see isRoleOnlyContentLandmark()).
     */
    public static function elementLandmarkKind(\DOMElement $element, bool $insideContentLocalCitation = false): string
    {
        return self::isRoleOnlyContentLandmark($element) ? '' : self::landmarkKind($element->tagName, trim($element->getAttribute('role')), $insideContentLocalCitation);
    }

    /**
     * Whether only a role makes the element a banner or contentinfo while it is
     * nested in other content of a document whose page-level `<header>` or
     * `<footer>` already is that landmark. Without such a native landmark the
     * role names the page's own chrome. So it does on a device copy: beside the
     * native landmark, alone in its wrapper, or at the outer edge of a page
     * copy that also has the opposite landmark.
     */
    private static function isRoleOnlyContentLandmark(\DOMElement $element): bool
    {
        $area = self::landmarkKind($element->tagName, trim($element->getAttribute('role')));
        if (!in_array($area, array('header', 'footer'), true) || $area === strtolower($element->tagName) || self::isDeviceSpecific($element)) return false;
        $path = array($element);
        while (end($path)->parentNode instanceof \DOMElement) $path[] = end($path)->parentNode;
        foreach ($element->ownerDocument?->getElementsByTagName($area) ?? array() as $native) {
            if (self::isInsideContentRegion($native) || self::isDeviceSpecific($native)) continue;
            // The native landmark, with wrappers of its own, sits in a box that
            // also holds the element. A card's footer shares its box with the
            // card's content first.
            $branch = $native;
            while ($branch->parentNode instanceof \DOMElement && !in_array($branch->parentNode, $path, true)
                && !self::hasSiblingContent($branch, 'previousSibling') && !self::hasSiblingContent($branch, 'nextSibling')) $branch = $branch->parentNode;
            $common = array_search($branch->parentNode, $path, true);
            // Neither landmark may hold the other.
            if (!is_int($common) || $common < 2 || in_array($branch, $path, true)) continue;
            $nested = false;
            $edge = true;
            foreach (array_slice($path, 0, $common - 1) as $node) {
                $outer = self::hasSiblingContent($node, 'header' === $area ? 'previousSibling' : 'nextSibling');
                $edge = $edge && !$outer;
                $nested = $nested || $outer || self::hasSiblingContent($node, 'header' === $area ? 'nextSibling' : 'previousSibling');
            }
            if ($nested && !($edge && self::holdsPageLandmark($path[$common - 1], 'header' === $area ? 'footer' : 'header'))) return true;
        }
        return false;
    }

    /** Whether main, a sectioning region or a content item owns the element. */
    private static function isInsideContentRegion(\DOMElement $element): bool
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
            if (self::isContentRegionTag($ancestor->tagName) || in_array(strtolower($ancestor->tagName), array('main', 'nav', 'blockquote', 'figure'), true)) return true;
        }
        return false;
    }

    private static function holdsPageLandmark(\DOMElement $box, string $area): bool
    {
        foreach ($box->getElementsByTagName('*') as $node) {
            if ($area === self::landmarkKind($node->tagName, trim($node->getAttribute('role'))) && !self::isInsideContentRegion($node)) return true;
        }
        return false;
    }

    /** Whether capture showed the element, or a box around it, on some devices only. */
    private static function isDeviceSpecific(\DOMElement $element): bool
    {
        for ($node = $element; $node instanceof \DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute(CaptureEvidence::DEVICE_ONLY) || $node->hasAttribute(CaptureEvidence::DEVICE_HIDE)) return true;
        }
        return false;
    }

    /** @param 'previousSibling'|'nextSibling' $direction */
    private static function hasSiblingContent(\DOMNode $node, string $direction): bool
    {
        for ($sibling = $node->$direction; null !== $sibling; $sibling = $sibling->$direction) {
            if (self::isDocumentResource($sibling)) continue;
            if (self::hasDocumentEdgeContent($sibling)) return true;
        }
        return false;
    }

    public static function templatePartArea(string $path, string $role): string
    {
        return match ( self::templatePartKind($path, $role) ) {
            'header'     => 'header',
            'footer'     => 'footer',
            'navigation' => 'navigation-overlay',
            default      => 'uncategorized',
        };
    }

    public static function templatePartTagName(string $path, string $role): string
    {
        if ( 'sidebar' === self::templatePartKind($path, $role) ) {
            return 'aside';
        }

        return self::templatePartAreaTagName(self::templatePartArea($path, $role));
    }

    public static function templatePartAreaTagName(string $area): string
    {
        return self::TEMPLATE_PART_AREA_TAGS[$area] ?? self::TEMPLATE_PART_AREA_TAGS['uncategorized'];
    }

    /**
     * Drop capture-time responsive correspondence tokens from shell identity.
     *
     * Desktop/mobile document pairs stamp per-element correspondence classes and
     * source attributes that do not change the authored chrome. Identity
     * comparison must ignore them so equivalent nested headers still cluster.
     */
    public static function withoutResponsiveCorrespondenceMarkup(string $markup): string
    {
        $markup = preg_replace('/\s*(?:' . preg_quote(CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX, '/') . '|be-responsive-counterpart-)[a-f0-9]+/', '', $markup) ?? $markup;
        $markup = preg_replace('/\s*' . preg_quote(CaptureEvidence::RESPONSIVE_SOURCE, '/') . '="[^"]*"/', '', $markup) ?? $markup;
        $markup = preg_replace('/class="\s+/', 'class="', $markup) ?? $markup;
        $markup = preg_replace('/"className":"\s+/', '"className":"', $markup) ?? $markup;
        $markup = preg_replace('/\s*class="\s*"/', '', $markup) ?? $markup;
        $markup = preg_replace('/,"className":""/', '', $markup) ?? $markup;
        $markup = preg_replace('/"className":"",/', '', $markup) ?? $markup;
        $markup = preg_replace('/\{"className":""\}/', '{}', $markup) ?? $markup;
        return $markup;
    }

    /**
     * Subject classes restating a responsive correspondence class of the text.
     *
     * @return array<string,true>
     */
    public static function responsiveCounterpartSubjectClasses(string $text): array
    {
        if (!preg_match_all('/(?:' . preg_quote(CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX, '/') . '|be-responsive-counterpart-)[a-f0-9]+/', $text, $classes)) return array();
        $subjects = array();
        foreach (array_unique($classes[0]) as $class) $subjects[EngineMarker::subjectClassClass($class)] = true;
        return $subjects;
    }

    /** @param array<string,true> $subjects Subject classes to drop from the text. */
    public static function withoutSubjectClasses(string $text, array $subjects): string
    {
        if (array() === $subjects) return $text;
        // One fixed pattern for the subject-class token shape and a set lookup:
        // an alternation of every subject class outgrows PCRE's pattern size on
        // large sites.
        return preg_replace_callback('/\s*(' . preg_quote(EngineMarker::SUBJECT_CLASS_PREFIX, '/') . '[a-f0-9]{12})(?![\w-])/', static fn(array $match): string => isset($subjects[$match[1]]) ? '' : $match[0], $text) ?? $text;
    }

    private static function templatePartKind(string $path, string $role): string
    {
        if ( preg_match('/\b(header|footer|sidebar|navigation)\b/i', $path . ' ' . $role, $match) ) {
            return strtolower($match[1]);
        }

        return '';
    }
}
