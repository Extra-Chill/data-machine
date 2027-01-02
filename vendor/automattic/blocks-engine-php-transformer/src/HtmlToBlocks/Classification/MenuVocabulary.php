<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification;

use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use DOMElement;

use function count;
use function in_array;
use function strlen;

/**
 * The single owner of navigation/menu class token heuristics.
 *
 * Five copies of the menu token set had diverged:
 *   - NavigationPattern.php:271 used 'nav|navbar|navigation|menu|links'
 *   - NavigationPattern.php:2300 used 'nav|navbar|navigation|menu' (missing 'links')
 *   - SourceDom.php:498 used 'nav|navbar|navigation|menu|links'
 *   - WordPressCompatCss.php:225 used 'nav|navbar|navigation|menu' (missing 'links')
 *   - HighValueStyleBoundaryPolicy.php:41 used 'nav|menu' folded into a mega-regex
 *
 * This class consolidates them. The canonical set (MENU_TOKENS) includes
 * 'links' because the majority of sites (3 of 5) included it, and because
 * footer-links clusters are a real navigation pattern. Callers that only
 * need the narrower, always-on subset (no 'links') use
 * UNCONDITIONAL_MENU_TOKENS instead - that preserves every site's existing
 * 'links' behavior exactly (conditional at NavigationPattern.php:2300 via
 * containsLinksToken() + isContactLinkCluster(), absent entirely at
 * WordPressCompatCss.php and HighValueStyleBoundaryPolicy.php, which never
 * had a 'links' token to begin with).
 *
 * Reconciliation - where this consolidation changes prior behavior:
 *   - HighValueStyleBoundaryPolicy.php widens from 'nav|menu' to the full
 *     unconditional set 'nav|navbar|navigation|menu' ('navbar'/'navigation'
 *     are newly recognized as high-value style boundaries). Verified against
 *     the full `composer test` suite, including all 311 parity fixtures.
 *   - NavigationPattern.php:271 keeps its original '\s_-'-delimited word
 *     boundary (rather than the '[^a-z0-9]+' split every other site uses)
 *     because collapsing it into the looser tokenization regressed
 *     tests/unit/pattern-registry-staged-dispatch.php's punctuation case
 *     (class="nav.foo" must NOT read as a menu signal there). The token
 *     *list* is still sourced from this class via menuTokenRegexFragment();
 *     only the delimiter set stays call-site-specific.
 *   - The menu-landmark predicate below (isMenuLandmark) recognizes <nav> by
 *     tag in addition to role="navigation". NavigationPattern.php's two call
 *     sites already excluded/guarded the tag='nav' case before reaching
 *     their token check, and SourceDom.php's caller pre-filters to <ul>/<ol>,
 *     so this addition is a no-op at all three consolidated call sites.
 *
 * @see https://github.com/Automattic/blocks-engine/issues/1860
 */
final class MenuVocabulary
{
    /**
     * The canonical menu class/id token set.
     *
     * @var array<int, string>
     */
    public const MENU_TOKENS = array('nav', 'navbar', 'navigation', 'menu', 'links');

    /** Words that name a control which closes the panel it sits in. */
    public const CLOSE_WORDS = array('close', 'dismiss', 'cerrar', 'fechar', 'fermer', 'schließen', 'chiudi', 'sluiten', '×', '✕');

    /** Whether an accessible name says the control closes something. */
    public static function namesCloseAction(string $name): bool
    {
        $words = preg_split('/[^\p{L}\p{N}×✕]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);

        return array() !== array_intersect(false === $words ? array() : $words, self::CLOSE_WORDS);
    }

    /**
     * Tokens that always indicate menu context, without conditional checks.
     *
     * @var array<int, string>
     */
    public const UNCONDITIONAL_MENU_TOKENS = array('nav', 'navbar', 'navigation', 'menu');

    /**
     * Test whether an attribute value contains any menu token.
     *
     * Word boundaries use the same pattern as the original sites: splits on
     * non-alphanumeric characters.
     */
    public static function containsMenuToken(string $value): bool
    {
        foreach (preg_split('/[^a-z0-9]+/', strtolower($value)) ?: array() as $token) {
            if (in_array($token, self::MENU_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Test whether an attribute value contains an unconditional menu token.
     *
     * This excludes 'links', which some callers treat conditionally (e.g.
     * excluding contact link clusters).
     */
    public static function containsUnconditionalMenuToken(string $value): bool
    {
        foreach (preg_split('/[^a-z0-9]+/', strtolower($value)) ?: array() as $token) {
            if (in_array($token, self::UNCONDITIONAL_MENU_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Test whether a class or id names a navigation item's current state,
     * such as `active`, `is-current` or `menu-item--selected`.
     */
    public static function containsCurrentStateToken(string $value): bool
    {
        return SourceClassIdentity::containsCurrentStateToken($value);
    }

    /**
     * Test whether an attribute value contains the 'links' token.
     */
    public static function containsLinksToken(string $value): bool
    {
        foreach (preg_split('/[^a-z0-9]+/', strtolower($value)) ?: array() as $token) {
            if ('links' === $token) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the element is a menu landmark (<nav> or role="navigation").
     */
    public static function isMenuLandmark(DOMElement $element): bool
    {
        if ('nav' === strtolower($element->tagName)) {
            return true;
        }

        $role = $element->hasAttribute('role') ? $element->getAttribute('role') : '';

        return 'navigation' === strtolower($role);
    }

    /**
     * Whether the element is a header landmark (<header> or role="banner").
     *
     * Delegates to ShellLandmarkPolicy for tag/role semantics.
     */
    public static function isHeaderLandmark(DOMElement $element): bool
    {
        return 'header' === ShellLandmarkPolicy::elementLandmarkKind($element);
    }

    /**
     * A listless source element that becomes the core/navigation root itself:
     * a `<nav>` of bare links or a current-page link run. Its author rules reach
     * that root, whose Core baseline they restate with `.wp-block-navigation`.
     */
    public static function isDirectNavigationHost(DOMElement $element): bool
    {
        return ( 'nav' === strtolower($element->tagName) && 0 === $element->getElementsByTagName('ul')->length && 0 === $element->getElementsByTagName('ol')->length )
            || self::isCurrentPageLinkRun($element);
    }

    /**
     * A current-page attribute or class identifies a short, listless internal menu at
     * the document's leading edge. Keep the signal structural, not vocabulary-
     * based. Link-bearing children must each be one simple label link; controls
     * and separators without links may accompany the run.
     */
    public static function isCurrentPageLinkRun(DOMElement $element): bool
    {
        if (!self::hasCurrentPageLinkRunShape($element, !$element->hasAttribute('data-blocks-engine-navigation-run'))) return false;
        return self::isAtLeadingEdge($element);
    }

    /**
     * Ordered destinations and labels identify a run independently of route state.
     * Resolve relative destinations against the capture, preserving query/fragment.
     */
    public static function linkRunSignature(DOMElement $element, string $sourcePath): ?string
    {
        if (!self::hasCurrentPageLinkRunShape($element, false)) return null;
        $items = array();
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement || 'a' !== strtolower($child->tagName)) continue;
            $href = trim($child->getAttribute('href'));
            $path = ArtifactPath::stripQueryAndFragment($href);
            $target = ArtifactPath::resolveRelativePath(ltrim($path, '/'), str_starts_with($path, '/') ? '' : $sourcePath);
            $items[] = array($target . substr($href, strlen($path)), trim(preg_replace('/\s+/u', ' ', $child->textContent) ?? ''));
        }
        return (string) json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A header's own menu written as a plain run of menu items, outside any
     * menu landmark: three or more sibling items inside `<header>` or
     * `role="banner"`, each a wrapper holding one simple internal label link
     * (`div.item > a`) to a distinct route and nothing else visible. The
     * header landmark and the item structure stand in for the route state a
     * current-page run needs. Bare links stay with that current-page run, so
     * a row of loose links (a brand link beside call-to-action buttons, an
     * open dropdown panel) keeps its own lowering.
     */
    public static function isHeaderLinkRun(DOMElement $element): bool
    {
        $routes = array();
        foreach ($element->childNodes as $child) {
            if (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent)) return false;
            if (!$child instanceof DOMElement) continue;
            if ('a' === strtolower($child->tagName) || 1 !== $child->getElementsByTagName('a')->length || self::hasVisibleContent($child, true)) return false;
            $link = $child->getElementsByTagName('a')->item(0);
            if (!$link instanceof DOMElement || !self::isPlainInternalLabelLink($link)) return false;
            $route = trim((string) preg_replace('~(?:^|/)index\.html?$~i', '', ArtifactPath::stripQueryAndFragment(trim($link->getAttribute('href')))), '/');
            if (isset($routes[$route])) return false;
            $routes[$route] = true;
        }
        if (count($routes) < 3) return false;
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            // A menu landmark already lowers its runs as navigation.
            if (self::isMenuLandmark($ancestor)) return false;
            if (self::isHeaderLandmark($ancestor)) return true;
            if (in_array(strtolower($ancestor->tagName), array('main', 'article', 'section', 'aside', 'footer'), true)) return false;
        }
        return false;
    }

    private static function hasCurrentPageLinkRunShape(DOMElement $element, bool $requireCurrent = true): bool
    {
        $count = 0;
        $current = false;
        foreach ($element->childNodes as $child) {
            if (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent)) return false;
            if (!$child instanceof DOMElement) continue;
            if ('a' !== strtolower($child->tagName)) {
                if (0 !== $child->getElementsByTagName('a')->length) return false;
                continue;
            }
            if (!self::isPlainInternalLabelLink($child)) return false;
            $current = $current || 'page' === strtolower(trim($child->getAttribute('aria-current'))) || self::containsCurrentStateToken($child->getAttribute('class'));
            ++$count;
        }
        return $count >= 3 && (!$requireCurrent || $current);
    }

    /** One short text label linking within the site, as a menu item carries. */
    private static function isPlainInternalLabelLink(DOMElement $link): bool
    {
        $href = trim($link->getAttribute('href'));
        if ('' === $href || str_starts_with($href, '#') || str_starts_with($href, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) return false;
        $label = trim(preg_replace('/\s+/u', ' ', $link->textContent) ?? '');
        if ('' === $label || mb_strlen($label) > 80) return false;
        // A single block label may contain inline text, but never multiple
        // paragraphs, media or other content-card structure.
        $blocks = 0;
        foreach ($link->getElementsByTagName('*') as $part) {
            $tag = strtolower($part->tagName);
            if ('p' === $tag) { ++$blocks; continue; }
            if (!in_array($tag, array('span', 'strong', 'em', 'b', 'i', 'small'), true)) return false;
        }
        return $blocks <= 1;
    }

    private static function isAtLeadingEdge(DOMElement $element): bool
    {
        // A menu landmark already establishes navigation. A header row can
        // have a brand or another responsive copy before the run.
        // Bound the leading-edge check at the row before main content,
        // rather than treating its own chrome as preceding page content.
        $edge = $element;
        for ($ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if (self::isHeaderLandmark($ancestor) || self::isMenuLandmark($ancestor)) return true;
            if (in_array(strtolower($ancestor->tagName), array('main', 'article', 'section', 'aside', 'footer', 'body'), true)) break;
            for ($next = $ancestor->nextSibling; null !== $next; $next = $next->nextSibling) {
                if ($next instanceof DOMElement && ('main' === strtolower($next->tagName) || 'main' === strtolower($next->getAttribute('role')))) {
                    $edge = $ancestor;
                    break 2;
                }
                if (self::hasVisibleContent($next)) break;
            }
        }
        for ($node = $edge; $node instanceof DOMElement; $node = $node->parentNode) {
            if (self::isHeaderLandmark($node)) return true;
            if (in_array(strtolower($node->tagName), array('main', 'article', 'section', 'aside', 'footer', 'nav'), true)) return false;
            if ('body' === strtolower($node->tagName)) return true;
            // Linked media or text before the run (a brand link) and a responsive
            // copy of the run are header chrome; unlinked text or media is content.
            for ($sibling = $node->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling) {
                if ($sibling instanceof DOMElement && self::hasCurrentPageLinkRunShape($sibling, !$sibling->hasAttribute('data-blocks-engine-navigation-run'))) continue;
                if (self::hasVisibleContent($sibling, true)) return false;
            }
        }
        return false;
    }

    /** Resource-only embeds and empty wrappers do not displace the leading edge. */
    private static function hasVisibleContent(\DOMNode $node, bool $ignoreLinks = false): bool
    {
        if (XML_TEXT_NODE === $node->nodeType) return '' !== trim($node->textContent);
        if (!$node instanceof DOMElement) return false;
        $tag = strtolower($node->tagName);
        if ($ignoreLinks && 'a' === $tag) return false;
        if (in_array($tag, array('style', 'script', 'link', 'meta', 'title', 'head'), true)) return false;
        if (in_array($tag, array('img', 'svg', 'picture', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed', 'input', 'button', 'select', 'textarea', 'hr'), true)) return true;
        foreach ($node->childNodes as $child) {
            if (self::hasVisibleContent($child, $ignoreLinks)) return true;
        }
        return false;
    }

    /**
     * Returns the regex fragment for unconditional menu tokens.
     *
     * For use in compound regexes where word boundaries are handled by the
     * caller. Does NOT include 'links' - use menuTokenRegexFragment() for that.
     */
    public static function unconditionalMenuTokenRegexFragment(): string
    {
        return implode('|', self::UNCONDITIONAL_MENU_TOKENS);
    }

    /**
     * Returns the regex fragment for all menu tokens.
     *
     * For use in compound regexes where word boundaries are handled by the
     * caller.
     */
    public static function menuTokenRegexFragment(): string
    {
        return implode('|', self::MENU_TOKENS);
    }
}
