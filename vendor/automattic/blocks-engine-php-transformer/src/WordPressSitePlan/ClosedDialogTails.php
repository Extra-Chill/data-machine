<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;
use DOMNode;

/**
 * The page tails after a footer that render nothing until a dialog opens.
 *
 * Block markup does not keep the attributes that say a dialog is closed: a
 * closed dialog and a visible note can lower to the same paragraph. So the
 * captured document decides what follows each of its footers, and the block
 * markup after the same footer is recorded with that answer. Every later
 * shell pass reads the answer by those bytes, however much of the page ahead
 * of them it has already moved.
 */
final class ClosedDialogTails
{
    /** Elements whose own footers introduce or close a content item, not the page. */
    private const CONTENT_ITEMS = array('article', 'aside', 'nav', 'blockquote', 'figure');
    /** Elements that never render a box. */
    private const UNRENDERED = array('script', 'style', 'template', 'link', 'meta', 'noscript');

    /** @var array<string,bool> Whether only closed dialogs are in a tail, or in one block of it, by the hash of its markup. */
    private array $tails = array();

    /**
     * Record every page's footer tails. The same bytes can be a closed dialog
     * on one page and visible content on another; those are never a closed tail.
     *
     * @param list<array{html:string,markup:string}> $pages
     */
    public function record(array $pages): void
    {
        $mayHoldDialog = static fn(array $page): bool => false !== stripos($page['html'], 'dialog') || false !== stripos($page['html'], 'aria-modal');
        if (array() === array_filter($pages, $mayHoldDialog)) return;
        foreach ($pages as $page) {
            $tails = self::blockTails($page['markup']);
            $closed = array() !== $tails && $mayHoldDialog($page) ? self::sourceTails($page['html']) : array();
            // Footers pair by position, so both documents must hold the same ones.
            if (count($closed) !== count($tails)) $closed = array();
            foreach ($tails as $position => $scopes) {
                foreach ($scopes as $scope => $tail) {
                    foreach (array($tail, ...array_column(self::followingBlocks($tail), 'markup')) as $bytes) {
                        $key = hash('xxh128', $bytes);
                        $this->tails[$key] = ($this->tails[$key] ?? true) && ($closed[$position][$scope] ?? false);
                    }
                }
            }
        }
    }

    public function holds(string $tail): bool
    {
        return array() !== $this->tails && ($this->tails[hash('xxh128', $tail)] ?? false);
    }

    /**
     * Keep each route's own closed dialogs in its content when its frame moves
     * to a template: templates serve other routes too. A dialog layer every
     * frame repeats stays in the frame.
     *
     * @param array<int,array{opening:string,content:string,closing:string}> $frames
     * @return array<int,array{opening:string,content:string,closing:string}>
     */
    public function withRouteDialogsInContent(array $frames): array
    {
        $layers = array_map(fn(array $frame): ?array => $this->dialogLayer($frame['closing']), $frames);
        if (1 === count(array_unique(array_map(static fn(?array $layer): string => $layer['markup'] ?? '', $layers)))) return $frames;
        foreach (array_filter($layers) as $index => $layer) {
            $frames[$index]['content'] .= $layer['markup'];
            $frames[$index]['closing'] = substr_replace($frames[$index]['closing'], '', $layer['offset'], strlen($layer['markup']));
        }
        return $frames;
    }

    /**
     * The closed blocks that follow the footer reference in a frame closing,
     * when nothing but the ends of the frame's wrappers follows them.
     *
     * @return array{offset:int,markup:string}|null
     */
    private function dialogLayer(string $closing): ?array
    {
        if (array() === $this->tails || !preg_match_all('/<!--\s*wp:template-part\s[^>]*"area":"footer"[^>]*\/-->/', $closing, $references, PREG_OFFSET_CAPTURE)) return null;
        $reference = $references[0][count($references[0]) - 1];
        $start = $reference[1] + strlen($reference[0]);
        $blocks = self::followingBlocks(substr($closing, $start));
        if (array() === $blocks || 1 !== count(array_unique(array_column($blocks, 'level')))) return null;
        foreach ($blocks as $block) if (!$this->holds($block['markup'])) return null;
        $first = $blocks[0]['offset'];
        $last = $blocks[count($blocks) - 1];
        return array('offset' => $start + $first, 'markup' => substr($closing, $start + $first, $last['offset'] + strlen($last['markup']) - $first));
    }

    /**
     * The outermost blocks of markup that starts inside open wrappers, each
     * with the number of wrappers that end before it.
     *
     * @return list<array{offset:int,level:int,markup:string}>
     */
    private static function followingBlocks(string $tail): array
    {
        $blocks = array();
        $depth = 0;
        $level = 0;
        $start = 0;
        foreach ((new BlockMarkupIndex($tail))->tokens() as $token) {
            if (!$token['closing']) {
                if (0 === $depth) $start = $token['offset'];
                if (!$token['self_closing']) ++$depth;
            } elseif (0 === $depth) {
                ++$level;
                continue;
            } else {
                --$depth;
            }
            if (0 === $depth) $blocks[] = array('offset' => $start, 'level' => $level, 'markup' => substr($tail, $start, $token['offset'] + strlen($token['token']) - $start));
        }
        return $blocks;
    }

    /**
     * The markup after each outermost footer that a block follows: up to the
     * end of its top-level block, and up to the end of the page when more
     * blocks follow there.
     *
     * @return list<array{root?:string,page?:string}>
     */
    private static function blockTails(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $attributes = array_column(array_filter($index->tokens(), static fn(array $token): bool => !$token['closing']), 'attributes', 'offset');
        $rootEnds = array();
        foreach ($index->topLevel() as $root) $rootEnds[] = $root['offset'] + $root['length'];
        $holdsBlock = static fn(string $tail): bool => 1 === preg_match('/<!--\s*wp:/', $tail);
        $tails = array();
        $skipTo = 0;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $skipTo) continue;
            $attrs = json_decode($attributes[$range['offset']] ?? '', true);
            $attrs = is_array($attrs) ? $attrs : array();
            $boxes = array(array($attrs['tagName'] ?? '', $attrs['role'] ?? '', $attrs['className'] ?? '', $attrs['anchor'] ?? ''));
            foreach ((array) ($attrs['wrappers'] ?? array()) as $wrapper) {
                if (is_array($wrapper)) $boxes[] = array($wrapper['tagName'] ?? '', $wrapper['attributes']['role'] ?? '', $wrapper['attributes']['class'] ?? '', $wrapper['attributes']['id'] ?? '');
            }
            $boxes = array_map(static fn(array $box): array => array_map(static fn(mixed $value): string => is_string($value) ? $value : '', $box), $boxes);
            $end = $range['offset'] + $range['length'];
            if (array() !== array_intersect(array_column($boxes, 0), self::CONTENT_ITEMS)) {
                $skipTo = $end;
                continue;
            }
            if (array() === array_filter($boxes, static fn(array $box): bool => self::isFooter(...$box))) continue;
            $skipTo = $end;
            $rootEnd = min(array_filter($rootEnds, static fn(int $rootEnd): bool => $rootEnd >= $end));
            $root = substr($markup, $end, $rootEnd - $end);
            $tails[] = ($holdsBlock($root) ? array('root' => $root) : array())
                + ($holdsBlock(substr($markup, $rootEnd)) ? array('page' => substr($markup, $end)) : array());
        }
        return $tails;
    }

    /**
     * Whether only closed dialogs follow each outermost footer of the captured
     * document, inside its body-level element and in the whole body.
     *
     * @return list<array{root:bool,page:bool}>
     */
    private static function sourceTails(string $html): array
    {
        $body = HtmlSerialization::parseDocument($html)->getElementsByTagName('body')->item(0);
        $tails = array();
        $visit = static function (DOMElement $parent) use (&$visit, &$tails, $body): void {
            foreach ($parent->childNodes as $element) {
                if (!$element instanceof DOMElement || in_array(strtolower($element->tagName), array_merge(self::CONTENT_ITEMS, self::UNRENDERED), true)) continue;
                if (!self::isFooter($element->tagName, $element->getAttribute('role'), $element->getAttribute('class'), $element->getAttribute('id'))) {
                    $visit($element);
                    continue;
                }
                $following = array();
                for ($node = $element; !$node->parentNode?->isSameNode($body); $node = $node->parentNode) array_push($following, ...self::siblingsAfter($node));
                $tails[] = array('root' => self::holdsOnlyClosedDialogs($following), 'page' => self::holdsOnlyClosedDialogs(array_merge($following, self::siblingsAfter($node))));
            }
        };
        if ($body instanceof DOMElement) $visit($body);
        return $tails;
    }

    private static function isFooter(string $tagName, string $role, string $className, string $anchor): bool
    {
        return 'footer' === ShellLandmarkPolicy::landmarkKind($tagName, $role) || 'footer' === ShellCandidateDiscovery::footerAreaFromName($className, $anchor);
    }

    /** @return list<DOMNode> */
    private static function siblingsAfter(DOMNode $node): array
    {
        $siblings = array();
        while (null !== ($node = $node->nextSibling)) $siblings[] = $node;
        return $siblings;
    }

    /** @param list<DOMNode> $nodes */
    private static function holdsOnlyClosedDialogs(array $nodes): bool
    {
        $dialogs = 0;
        foreach ($nodes as $node) if (!self::isClosedLayer($node, $dialogs)) return false;
        return $dialogs > 0;
    }

    /** A closed dialog, a container of nothing else, or a node that renders nothing. */
    private static function isClosedLayer(DOMNode $node, int &$dialogs): bool
    {
        if (!$node instanceof DOMElement) return XML_COMMENT_NODE === $node->nodeType || '' === trim((string) $node->textContent);
        if (in_array(strtolower($node->tagName), self::UNRENDERED, true)) return true;
        $attributes = array();
        foreach ($node->attributes as $attribute) $attributes[strtolower($attribute->nodeName)] = (string) $attribute->nodeValue;
        if (PostChrome::isClosedDialog($node->tagName, $attributes)) {
            ++$dialogs;
            return true;
        }
        if (!ShellLandmarkPolicy::isFlowContainerTag($node->tagName)) return false;
        // An open dialog shows its box even when what it holds is closed.
        if ('dialog' === strtolower(trim($attributes['role'] ?? ''))) return false;
        // An empty box that a class or style can paint may be visible.
        if (0 === $node->childElementCount && (isset($attributes['class']) || isset($attributes['style']))) return false;
        foreach ($node->childNodes as $child) if (!self::isClosedLayer($child, $dialogs)) return false;
        return true;
    }
}
