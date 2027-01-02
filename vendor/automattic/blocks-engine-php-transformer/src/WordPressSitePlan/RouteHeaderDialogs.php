<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use DOMDocument;
use DOMElement;

/**
 * Headers that differ only by the modal dialogs in them are one header.
 *
 * A closed modal shows nothing and opens in the top layer, so its place in the
 * header has no visual meaning. When routes carry the same header around
 * different dialogs (a route stylesheet restyles one, its form asks for other
 * fields), each route's dialogs move out of the header to the end of the
 * content beside it, before the footer, with the runtime bindings they hold.
 * Every later pass then reads one header.
 *
 * Dialogs move only when, by each route's own stylesheets, every rule selects
 * the same elements after the move, with the dialogs closed and open, and no
 * element they leave sets a value they would inherit. Anything the proof
 * cannot read leaves the headers as they are.
 */
final class RouteHeaderDialogs
{
    /** Candidate shapes whose recorded ranges a smaller header would not keep. */
    private const COMPOSED = array('additional_ranges', 'shared_leading', 'leading_spacers', 'inline_template_part_markup', 'device_document_bundle', 'device_copies', 'legacy_content_markup', 'legacy_container_opening');
    /** Properties of an ancestor that never reach a descendant in the top layer. */
    private const NOT_INHERITED = '/^(?:display|position|top|right|bottom|left|inset(?:-[a-z-]+)?|z-index|float|clear|flex(?:-[a-z]+)?|order|(?:align|justify|place)-(?:items|content|self)|(?:row-|column-)?gap|grid(?:-[a-z-]+)?|(?:min-|max-)?(?:width|height|inline-size|block-size)|aspect-ratio|(?:margin|padding)(?:-[a-z-]+)?|box-sizing|background(?:-[a-z-]+)?|border(?!-(?:collapse|spacing))(?:-[a-z-]+)?|outline(?:-[a-z-]+)?|box-shadow|overflow(?:-[a-z-]+)?|opacity|transform(?:-[a-z]+)?|translate|rotate|scale|perspective(?:-origin)?|(?:-webkit-)?(?:backdrop-)?filter|isolation|mix-blend-mode|clip-path|contain|will-change|transition(?:-[a-z-]+)?|animation(?:-[a-z-]+)?)$/';
    /** Core classes that set a value descendants inherit. */
    private const INHERITED_CLASS = '/^has-(?:text-align-.+|.+-font-(?:size|family)|text-color|link-color|(?!.*-background-color$).+-color)$/';

    /** @var array<string,list<array<string,mixed>>|null> Style rules by the stylesheets a route loads. */
    private array $rules = array();

    /** @param array<int,array<string,mixed>> $assets */
    public function __construct(private readonly array $assets)
    {
    }

    /**
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $declarations
     * @return array{pages:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>}
     */
    public function separated(array $pages, array $declarations): array
    {
        $unchanged = array('pages' => $pages, 'runtime_declarations' => $declarations);
        $groups = array();
        foreach ($pages as $index => $page) {
            $moved = self::withoutHeaderDialogs($page);
            if (null !== $moved) $groups[$moved['candidate']['identity_markup']][$index] = $moved;
        }
        $before = $after = $edits = array();
        foreach ($groups as $group) {
            // Routes that agree on the whole header, dialogs included, share it as it is.
            $whole = array_count_values(array_column($group, 'identity'));
            rsort($whole);
            if (count($whole) < 2 || ($whole[0] > 1 && $whole[0] > $whole[1])) continue;
            foreach ($group as $index => $moved) if (!$this->rendersAlike($pages[$index], $moved)) continue 2;
            foreach ($group as $index => $moved) {
                $page = $pages[$index];
                $path = $page['source_path'];
                $before[$path] = $page['canonical_block_markup'];
                $after[$path] = self::relocated($before[$path], $moved['dialogs'], $moved['at']);
                $edits[$path] = $moved;
                $length = array_sum(array_column($moved['dialogs'], 'length'));
                $end = $page['shell_candidates'][$moved['key']]['offset'] + $page['shell_candidates'][$moved['key']]['length'];
                $candidates = ShellExtraction::withShiftedCandidateOffsets($page['shell_candidates'], array(array('end' => $end, 'delta' => -$length), array('end' => $moved['at'], 'delta' => $length)));
                $candidates[$moved['key']] = $moved['candidate'];
                $pages[$index] = array('canonical_block_markup' => $after[$path], 'content_hash' => WordPressSitePlan::contentHash($after[$path]), 'shell_candidates' => $candidates) + $page;
            }
        }
        if (array() === $after) return $unchanged;
        $projection = BindingAnchors::reproject($declarations, array(), $before, $after, static fn(string $path, int $offset): array => array($path, self::landing($offset, $edits[$path]['dialogs'], $edits[$path]['at'])));
        return null === $projection ? $unchanged : array('pages' => $pages, 'runtime_declarations' => $projection['declarations']);
    }

    /**
     * A route's one header candidate without its modal dialogs, and where they
     * go. Null when it holds none, or when no content follows the header.
     *
     * @param array<string,mixed> $page
     * @return array{key:int,candidate:array<string,mixed>,identity:string,dialogs:list<array{offset:int,length:int}>,at:int}|null
     */
    private static function withoutHeaderDialogs(array $page): ?array
    {
        if (!empty($page['synthetic'])) return null;
        $headers = array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'header' === ($candidate['area'] ?? null));
        if (1 !== count($headers)) return null;
        $key = (int) array_key_first($headers);
        $candidate = $headers[$key];
        foreach (self::COMPOSED as $field) if (!empty($candidate[$field])) return null;
        $markup = $page['canonical_block_markup'];
        if (!is_int($candidate['offset'] ?? null) || !is_string($candidate['identity_markup'] ?? null) || $candidate['markup'] !== substr($markup, $candidate['offset'], strlen($candidate['markup']))) return null;
        $dialogs = self::dialogs($candidate['markup']);
        if (array() === $dialogs) return null;
        $identity = $candidate['identity_markup'];
        foreach (array('markup', 'template_part_markup', 'identity_markup') as $field) {
            $held = self::dialogs($candidate[$field]);
            if (count($held) !== count($dialogs)) return null;
            $candidate[$field] = self::relocated($candidate[$field], $held, null);
        }
        $candidate['length'] = strlen($candidate['markup']);
        foreach ($dialogs as &$dialog) $dialog['offset'] += $headers[$key]['offset'];
        unset($dialog);
        $at = self::contentEnd($page, $headers[$key]);
        return null === $at ? null : compact('key', 'candidate', 'identity', 'dialogs', 'at');
    }

    /** @return list<array{offset:int,length:int}> The outermost modal dialogs inside a header block. */
    private static function dialogs(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $dialogs = array();
        $end = 0;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $end || null === $index->parent($range) || !ShellCandidateDiscovery::isCapturedModalDialogBlock(substr($markup, $range['offset'], $range['length']))) continue;
            $dialogs[] = array('offset' => $range['offset'], 'length' => $range['length']);
            $end = $range['offset'] + $range['length'];
        }
        return $dialogs;
    }

    /**
     * The end of the content beside the header: before the footer when that is
     * a sibling, else after the last sibling. A header alone in its wrapper
     * takes the wrapper's siblings.
     *
     * @param array<string,mixed> $page @param array<string,mixed> $header
     */
    private static function contentEnd(array $page, array $header): ?int
    {
        $index = new BlockMarkupIndex($page['canonical_block_markup']);
        $footers = array_column(array_filter($page['shell_candidates'], static fn(array $candidate): bool => 'footer' === ($candidate['area'] ?? null)), 'offset');
        $range = array_values(array_filter($index->ranges(), static fn(array $range): bool => $range['offset'] === $header['offset'] && $range['length'] === strlen($header['markup'])))[0] ?? null;
        while (null !== $range) {
            $parent = $index->parent($range);
            $following = array_filter(null === $parent ? $index->topLevel() : $index->children($parent), static fn(array $sibling): bool => $sibling['offset'] > $range['offset']);
            $at = null;
            foreach ($following as $sibling) {
                if (in_array($sibling['offset'], $footers, true)) break;
                $at = $sibling['offset'] + $sibling['length'];
            }
            if (null !== $at || array() !== $following) return $at;
            $range = $parent;
        }
        return null;
    }

    /** @param list<array{offset:int,length:int}> $dialogs Ranges before `$at`, in order; dropped when it is null. */
    private static function relocated(string $markup, array $dialogs, ?int $at): string
    {
        $held = '';
        foreach ($dialogs as $dialog) $held .= substr($markup, $dialog['offset'], $dialog['length']);
        if (null !== $at) $markup = substr($markup, 0, $at) . $held . substr($markup, $at);
        foreach (array_reverse($dialogs) as $dialog) $markup = substr($markup, 0, $dialog['offset']) . substr($markup, $dialog['offset'] + $dialog['length']);
        return $markup;
    }

    /** @param list<array{offset:int,length:int}> $dialogs */
    private static function landing(int $offset, array $dialogs, int $at): int
    {
        $total = array_sum(array_column($dialogs, 'length'));
        if ($offset >= $at) return $offset;
        $passed = 0;
        foreach ($dialogs as $dialog) {
            if ($offset < $dialog['offset']) break;
            if ($offset < $dialog['offset'] + $dialog['length']) return $at - $total + $passed + $offset - $dialog['offset'];
            $passed += $dialog['length'];
        }
        return $offset - $passed;
    }

    /**
     * Whether the route's stylesheets treat the page alike with its dialogs in
     * and out of the header.
     *
     * @param array<string,mixed> $page @param array{dialogs:list<array{offset:int,length:int}>,at:int} $moved
     */
    private function rendersAlike(array $page, array $moved): bool
    {
        $sheets = array_filter($this->assets, static fn(array $asset): bool => HiddenShellSubtrees::loads($asset, $page));
        $key = implode(',', array_keys($sheets));
        if (!array_key_exists($key, $this->rules)) $this->rules[$key] = MarkedRender::rules($sheets, '/./', true, true);
        $rules = $this->rules[$key];
        if (null === $rules) return false;
        foreach (array(' ', ' open ') as $state) {
            [$before, $after, $roots] = self::renders($page, $moved, $state);
            $beforeElements = MarkedRender::elements($before);
            $afterElements = MarkedRender::elements($after);
            // A state the content gives an element may hold nowhere, only in
            // the dialogs, or everywhere.
            foreach (array(null, '/^d/', '/^/') as $holding) {
                foreach (array($beforeElements, $afterElements) as $elements) foreach ($elements as $marker => $element) if (null !== $holding && 1 === preg_match($holding, (string) $marker)) $element->setAttribute(MarkedRender::PROBE, '');
                $beforeIndex = new CssElementCandidateIndex($beforeElements);
                $afterIndex = new CssElementCandidateIndex($afterElements);
                foreach ($rules as $rule) {
                    if (null !== $holding && !str_contains((string) json_encode($rule['parsed_selector']), MarkedRender::PROBE)) continue;
                    if (MarkedRender::matching($beforeIndex, $rule) !== MarkedRender::matching($afterIndex, $rule)) return false;
                }
            }
            foreach ($roots as $root) {
                if (!isset($beforeElements[$root], $afterElements[$root])) return false;
                $kept = array();
                for ($node = $afterElements[$root]->parentNode; $node instanceof DOMElement; $node = $node->parentNode) $kept[$node->getAttribute(MarkedRender::MARKER)] = true;
                $own = array_fill_keys(array_column(self::declarations($beforeElements[$root], $rules, true), 'name'), true);
                for ($node = $beforeElements[$root]->parentNode; $node instanceof DOMElement && !isset($kept[$node->getAttribute(MarkedRender::MARKER)]); $node = $node->parentNode) {
                    if (array() !== preg_grep(self::INHERITED_CLASS, preg_split('/\s+/', $node->getAttribute('class')) ?: array())) return false;
                    foreach (self::declarations($node, $rules) as $declaration) if (1 !== preg_match(self::NOT_INHERITED, $declaration['name']) && !isset($own[$declaration['name']])) return false;
                }
            }
        }
        return true;
    }

    /**
     * The page before and after the move, its dialogs rendered as the elements
     * they become, with the marker of each.
     *
     * @param array<string,mixed> $page @param array{dialogs:list<array{offset:int,length:int}>,at:int} $moved
     * @return array{0:DOMDocument,1:DOMDocument,2:list<string>}
     */
    private static function renders(array $page, array $moved, string $state): array
    {
        $markup = $page['canonical_block_markup'];
        $pieces = array();
        $cursor = 0;
        foreach ($moved['dialogs'] as $dialog) {
            $pieces[] = array('p', substr($markup, $cursor, $dialog['offset'] - $cursor));
            $block = (string) preg_replace('/<div\b/', '<dialog' . rtrim($state), substr($markup, $dialog['offset'], $dialog['length']), 1);
            $close = strrpos($block, '</div>');
            $pieces[] = array('d', false === $close ? $block : substr_replace($block, '</dialog>', $close, 6));
            $cursor = $dialog['offset'] + $dialog['length'];
        }
        $pieces[] = array('p', substr($markup, $cursor, $moved['at'] - $cursor));
        $rest = MarkedRender::marked(substr($markup, $moved['at']), 'r');
        $before = $kept = $held = '';
        $roots = array();
        foreach ($pieces as $position => [$kind, $piece]) {
            $marked = MarkedRender::marked($piece, $kind . $position);
            $before .= $marked;
            if ('d' === $kind) {
                $held .= $marked;
                $roots[] = $kind . $position . '-0';
            } else {
                $kept .= $marked;
            }
        }
        return array(MarkedRender::document($before . $rest, $page), MarkedRender::document($kept . $held . $rest, $page), $roots);
    }

    /**
     * The declarations that can reach an element. With `$certain` only those
     * that always do, and give it a value of its own.
     *
     * @param list<array<string,mixed>> $rules @return list<array{name:string,value:string}>
     */
    private static function declarations(DOMElement $element, array $rules, bool $certain = false): array
    {
        $found = CssRuleAnalyzer::declarationList($element->getAttribute('style'));
        foreach ($rules as $rule) if ($rule['element'] && (!$certain || null === $rule['condition']) && MarkedRender::matches($element, $rule)) array_push($found, ...$rule['declarations']);
        foreach ($found as &$declaration) $declaration['name'] = strtolower($declaration['name']);
        unset($declaration);
        return $certain ? array_values(array_filter($found, static fn(array $declaration): bool => 1 !== preg_match('/^\s*(?:inherit|unset|revert|revert-layer)\b/i', $declaration['value']))) : $found;
    }
}
