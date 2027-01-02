<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use DOMDocument;
use DOMElement;

/**
 * Headers that differ only by a subtree nobody can see are one header.
 *
 * A source can print an element on some routes only and hide it on all of
 * them (an empty mini cart). The routes without it take the subtree into their
 * own header, with the runtime bindings it holds, before shells are compared.
 * Every later pass then reads one header, and the shared part keeps the
 * subtree.
 *
 * The subtree must render nothing on every route of both headers, read against
 * that route's own stylesheets:
 *
 * - its root's `display:none` wins over every declaration that reaches it
 *   under a media condition or an interaction state, or that would reach it
 *   once an ancestor or the root gains a class;
 * - no script names the subtree, or the selector that hides it;
 * - no other markup carries or references one of its ids;
 * - no selector selects another element differently because the subtree is
 *   there (`+`, `~`, `:nth-*`, `:last-child`, `:has()`).
 *
 * Anything the proof cannot read keeps the headers apart.
 */
final class HiddenShellSubtrees
{
    private const AREA = 'header';
    /** Candidate shapes whose recorded ranges a grown header would not keep. */
    private const COMPOSED = array('additional_ranges', 'shared_leading', 'leading_spacers', 'inline_template_part_markup', 'device_document_bundle', 'device_copies', 'legacy_content_markup', 'legacy_container_opening');
    /** Classes the engine or core writes; no author script names them. */
    private const GENERATED_CLASS = '/^(?:wp-|blocks-engine-|be-|has-|is-layout-)/';
    private const SEGMENT = 'p';

    /** @var array<string,list<array<string,mixed>>|null> Style rules by the stylesheets a route loads. */
    private array $rules = array();
    private ?string $scripts = null;

    /** @param array<int,array<string,mixed>> $assets */
    public function __construct(private array $assets, private readonly ShellRuntimeBindings $bindings)
    {
    }

    /**
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,assets:array<int,array<string,mixed>>}
     */
    public function shared(array $pages, array $runtimeDeclarations): array
    {
        do {
            $joined = $this->joinedOnce($pages, $runtimeDeclarations);
            if (null !== $joined) ['pages' => $pages, 'runtime_declarations' => $runtimeDeclarations] = $joined;
        } while (null !== $joined);
        return array('pages' => $pages, 'runtime_declarations' => $runtimeDeclarations, 'assets' => $this->assets);
    }

    /**
     * One header joined to another that holds one more hidden subtree, or null
     * when no pair qualifies. Each join leaves one header fewer.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $declarations
     * @return array{pages:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>}|null
     */
    private function joinedOnce(array $pages, array $declarations): ?array
    {
        $groups = array();
        foreach ($pages as $index => $page) {
            $key = self::headerKey($page);
            if (null !== $key) $groups[$page['shell_candidates'][$key]['identity_markup']][$index] = $key;
        }
        if (count($groups) < 2) return null;
        $blocks = array();
        foreach ($groups as $identity => $members) $blocks[$identity] = new BlockMarkupIndex($pages[array_key_first($members)]['shell_candidates'][reset($members)]['markup']);
        foreach ($groups as $fuller => $donors) foreach ($groups as $identity => $members) {
            $extra = count($blocks[$fuller]->ranges()) - count($blocks[$identity]->ranges());
            if ($extra < 1) continue;
            foreach (self::subtrees($blocks[$fuller], $extra, (string) $identity) as $subtree) {
                $joined = $this->joined($pages, $declarations, $donors, $members, $blocks[$fuller], $subtree);
                if (null !== $joined) return $joined;
            }
        }
        return null;
    }

    /**
     * The key of a route's one header candidate, while its range still holds
     * the recorded markup. Null when the header is composed of several ranges.
     *
     * @param array<string,mixed> $page
     */
    private static function headerKey(array $page): ?int
    {
        if (!empty($page['synthetic'])) return null;
        $headers = array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => self::AREA === ($candidate['area'] ?? null));
        if (1 !== count($headers)) return null;
        $candidate = reset($headers);
        foreach (self::COMPOSED as $key) if (!empty($candidate[$key])) return null;
        if (!is_int($candidate['offset'] ?? null) || !is_int($candidate['length'] ?? null) || !is_string($candidate['identity_markup'] ?? null)) return null;
        return $candidate['markup'] === substr($page['canonical_block_markup'], $candidate['offset'], $candidate['length']) ? (int) array_key_first($headers) : null;
    }

    /**
     * The blocks of a header without which it is the other header, by their
     * position among its blocks.
     *
     * @return list<int>
     */
    private static function subtrees(BlockMarkupIndex $header, int $blocks, string $identity): array
    {
        $found = array();
        foreach ($header->ranges() as $position => $range) {
            if (null === $header->parent($range)) continue;
            $end = $range['offset'] + $range['length'];
            if ($blocks !== count(array_filter($header->ranges(), static fn(array $inner): bool => $inner['offset'] >= $range['offset'] && $inner['offset'] < $end))) continue;
            if ($identity === ChromeIdentity::markup(substr($header->markup, 0, $range['offset']) . substr($header->markup, $end))) $found[] = $position;
        }
        return $found;
    }

    /**
     * Both headers' routes with the subtree in place, or null when some route
     * could show it or could tell that it is there.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $declarations
     * @param array<int,int> $donors @param array<int,int> $members Header candidate key by page index.
     * @return array{pages:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>}|null
     */
    private function joined(array $pages, array $declarations, array $donors, array $members, BlockMarkupIndex $header, int $position): ?array
    {
        $range = $header->ranges()[$position];
        $subtree = substr($header->markup, $range['offset'], $range['length']);
        // Style and script elements act from inside a hidden box, and a
        // namespaced block brings its own view script.
        if (1 === preg_match('/<(?:style|script|link|iframe)\b|<!--\s*wp:[a-z0-9-]+\/|"blocksEngine(?!RuntimeAttributes")/i', $subtree)) return null;
        $donor = array_key_first($donors);
        $source = $pages[$donor]['shell_candidates'][$donors[$donor]];
        foreach ($donors as $index => $key) {
            $candidate = $pages[$index]['shell_candidates'][$key];
            $own = (new BlockMarkupIndex($candidate['markup']))->ranges()[$position] ?? null;
            if (null === $own || !$this->rendersNothing($pages[$index], $candidate['offset'] + $own['offset'], $own['length'], $pages)) return null;
        }
        $held = $this->bindings->runtimeBindingsInRanges($declarations, $pages[$donor], array(array('offset' => $source['offset'] + $range['offset'], 'length' => $range['length'])));
        if ($held['blocked']) return null;
        $carried = $this->generatedSheets($pages[$donor], $subtree);
        $grown = $pages;
        $before = $after = $insertions = array();
        foreach ($members as $index => $key) {
            $page = $pages[$index];
            $candidate = $page['shell_candidates'][$key];
            $local = self::landing($header, $position, new BlockMarkupIndex($candidate['markup']));
            if (null === $local) return null;
            $markup = substr($candidate['markup'], 0, $local) . $subtree . substr($candidate['markup'], $local);
            if (ChromeIdentity::markup($markup) !== $source['identity_markup']) return null;
            $offset = $candidate['offset'] + $local;
            $path = $page['source_path'];
            $before[$path] = $page['canonical_block_markup'];
            $after[$path] = substr($before[$path], 0, $offset) . $subtree . substr($before[$path], $offset);
            $insertions[$path] = $offset;
            $candidates = ShellExtraction::withShiftedCandidateOffsets($page['shell_candidates'], array(array('end' => $offset, 'delta' => strlen($subtree))));
            $candidates[$key] = array('markup' => $markup, 'template_part_markup' => $source['template_part_markup'], 'identity_markup' => $source['identity_markup'], 'length' => strlen($markup)) + $candidates[$key];
            $grown[$index] = array('canonical_block_markup' => $after[$path], 'content_hash' => WordPressSitePlan::contentHash($after[$path]), 'shell_candidates' => $candidates) + $page;
            if (!$this->rendersNothing($grown[$index], $offset, strlen($subtree), $pages, $carried) || !$this->changesNoMatch($grown[$index], $offset, strlen($subtree), $carried)) return null;
        }
        $projection = BindingAnchors::reproject($declarations, array(), $before, $after, static fn(string $path, int $offset): array => array($path, $offset + ($offset >= $insertions[$path] ? strlen($subtree) : 0)));
        if (null === $projection) return null;
        $declarations = self::withHeldBindings($projection['declarations'], $held['refs'], $source['offset'] + $range['offset'], $after, $insertions);
        if (null === $declarations) return null;
        foreach ($carried as $key) foreach (array_keys($members) as $index) {
            if (!self::loads($this->assets[$key], $pages[$index])) $this->assets[$key]['scopes'][] = PageStylesheets::documentScope($pages[$index]);
        }
        return array('pages' => $grown, 'runtime_declarations' => $declarations);
    }

    /**
     * The stylesheets the engine wrote for its own classes in the subtree (an
     * inline style lowered to a rule). They go wherever the subtree goes.
     *
     * @param array<string,mixed> $page @return list<int>
     */
    private function generatedSheets(array $page, string $subtree): array
    {
        preg_match_all('/(?<![\w-])be-[a-z0-9-]+/', $subtree, $classes);
        $sheets = array();
        foreach ($this->assets as $key => $asset) {
            if ('engine-support' !== ($asset['source'] ?? null) || !self::loads($asset, $page)) continue;
            foreach (array_unique($classes[0]) as $class) if (self::mentions((string) ($asset['content'] ?? ''), $class)) { $sheets[] = $key; break; }
        }
        return $sheets;
    }

    /** @param array<string,mixed> $asset @param array<string,mixed> $page */
    public static function loads(array $asset, array $page): bool
    {
        if ('css' !== ($asset['kind'] ?? null)) return false;
        foreach ($asset['scopes'] ?? array(array('kind' => 'global')) as $scope) if ('global' === $scope['kind'] || $page['source_path'] === ($scope['source_path'] ?? null)) return true;
        return false;
    }

    /**
     * Where the subtree goes in a header that lacks it: beside the same
     * sibling. Null when it is its parent's only block.
     */
    private static function landing(BlockMarkupIndex $header, int $position, BlockMarkupIndex $target): ?int
    {
        $range = $header->ranges()[$position];
        $siblings = $header->children($header->parent($range) ?? $range);
        $place = array_search($range, $siblings, true);
        if (!is_int($place)) return null;
        $previous = $siblings[$place - 1] ?? null;
        if (null !== $previous) {
            $landed = $target->ranges()[array_search($previous, $header->ranges(), true)] ?? null;
            return null === $landed ? null : $landed['offset'] + $landed['length'];
        }
        // The next sibling takes the subtree's own position once it is gone.
        return isset($siblings[$place + 1]) ? ($target->ranges()[$position]['offset'] ?? null) : null;
    }

    /**
     * Each route that took the subtree binds the entities in it as the routes
     * that already had it do, so the shared part keeps one of them.
     *
     * @param array<int,array<string,mixed>> $declarations @param list<array<string,mixed>> $refs
     * @param array<string,string> $markups @param array<string,int> $insertions By source path.
     * @return array<int,array<string,mixed>>|null
     */
    private static function withHeldBindings(array $declarations, array $refs, int $start, array $markups, array $insertions): ?array
    {
        if (array() === $refs) return $declarations;
        foreach ($markups as $path => $markup) {
            $index = new BlockMarkupIndex($markup);
            foreach ($refs as $ref) {
                $declaration = $declarations[$ref['declaration']];
                $entity = $declaration['payload']['entities'][$ref['entity']];
                if (null === EntityEquivalence::key($entity, (string) ($declaration['type'] ?? ''))) return null;
                $binding = BindingAnchors::atOffset(array('source_path' => $path) + $entity['bindings'][$ref['binding']], $index, $insertions[$path] + $ref['offset'] - $start);
                if (null === $binding) return null;
                $binding['projected_anchor'] = EntityBindings::projectedAnchor($binding);
                $entity['bindings'] = array($binding);
                if (isset($entity['source_path'])) $entity['source_path'] = $path;
                $declarations[$ref['declaration']]['payload']['entities'][] = $entity;
            }
        }
        return $declarations;
    }

    /**
     * Whether nothing on the route can show the block at this range.
     *
     * @param array<string,mixed> $page @param array<int,array<string,mixed>> $pages @param list<int> $carried Stylesheets that arrive with the subtree.
     */
    private function rendersNothing(array $page, int $offset, int $length, array $pages, array $carried = array()): bool
    {
        $rules = $this->rulesOf($page, $carried);
        if (null === $rules) return false;
        $markup = $page['canonical_block_markup'];
        $document = self::document($page, $markup);
        [$first, $end] = self::markerRange($markup, $offset, $length);
        $elements = MarkedRender::elements($document);
        $root = $elements[self::SEGMENT . '-' . $first] ?? null;
        if (!$root instanceof DOMElement) return false;
        $names = $ids = array();
        // Attributes core markup cannot hold are written back at render time.
        foreach ((new BlockMarkupIndex(substr($markup, $offset, $length)))->tokens() as $ordinal => $token) {
            $attributes = json_decode($token['attributes'], true)['metadata']['blocksEngineRuntimeAttributes'] ?? array();
            foreach (is_array($attributes) ? $attributes : array() as $name => $value) {
                if (0 === $ordinal) $root->setAttribute((string) $name, is_scalar($value) ? (string) $value : '');
                if ('id' === $name) $ids[] = (string) $value;
                if (str_starts_with((string) $name, 'data-')) $names[$name] = true;
            }
        }
        for ($marker = $first; $marker < $end; ++$marker) {
            $element = $elements[self::SEGMENT . '-' . $marker] ?? null;
            if (!$element instanceof DOMElement) return false;
            $names += self::names($element);
            if ('' !== $element->getAttribute('id')) $ids[] = $element->getAttribute('id');
        }
        $outside = substr($markup, 0, $offset) . substr($markup, $offset + $length);
        foreach ($ids as $id) if (self::mentions($outside, $id)) return false;
        $names += array_fill_keys($ids, true);
        $scripts = $this->scripts ??= $this->scriptText($pages);
        $hiding = $this->hidingSelector($root, $rules, self::classesOf($document), $scripts);
        if (null === $hiding) return false;
        // Without a name to look for, no script can be ruled out.
        if (array() === $names) return '' === trim($scripts);
        foreach (array_keys($names + $hiding) as $name) if (self::mentions($scripts, (string) $name)) return false;
        return true;
    }

    /**
     * The names in the selector whose `display:none` wins on the element under
     * every condition. Null when another value can win, or when the winning
     * selector stops matching in some state.
     *
     * @param list<array<string,mixed>> $rules @param array<string,true> $present Classes the page carries.
     * @return array<string,true>|null
     */
    private function hidingSelector(DOMElement $root, array $rules, array $present, string $scripts): ?array
    {
        $facts = array();
        foreach ($rules as $rule) {
            if (!$rule['element']) continue;
            $values = array_filter($rule['declarations'], static fn(array $declaration): bool => in_array(strtolower($declaration['name']), array('display', 'all'), true));
            if (array() === $values) continue;
            $matches = MarkedRender::matches($root, $rule);
            if (!$matches && !$this->mayComeToMatch($root, $rule['parsed_selector'], $present, $scripts)) continue;
            $condition = $matches ? $rule['condition'] : array('kind' => 'state');
            // A state's own weight is not always read, so it counts as the most specific.
            $specificity = 'state' === ($condition['kind'] ?? null) ? PHP_INT_MAX : $rule['specificity'];
            foreach ($values as $declaration) self::declare($facts, $declaration, array('inline' => false, 'layer' => $rule['layer'], 'specificity' => $specificity, 'order' => $rule['order'], 'condition' => $condition, 'selector' => $rule['parsed_selector']));
        }
        foreach (CssRuleAnalyzer::declarationList($root->getAttribute('style')) as $declaration) {
            if (in_array(strtolower($declaration['name']), array('display', 'all'), true)) self::declare($facts, $declaration, array('inline' => true, 'layer' => null, 'specificity' => 0, 'order' => PHP_INT_MAX, 'condition' => null, 'selector' => null));
        }
        if (!isset($facts['display'])) return $root->hasAttribute('hidden') && 'until-found' !== strtolower($root->getAttribute('hidden')) ? array('hidden' => true) : null;
        $winner = $facts['display'];
        if ('none' !== $winner['value'] || null !== $winner['condition']) return null;
        $names = array();
        foreach ($winner['selector']['compounds'] ?? array() as $compound) {
            // A negation or a list holds only until some element changes.
            if (array() !== $compound['not'] || array() !== $compound['any'] || !empty($compound['has']) || 0 < $compound['resting_state_negations']) return null;
            $names += self::compoundNames($compound);
        }
        return $names;
    }

    /** @param array<string,array<string,mixed>> $facts @param array{name:string,value:string} $declaration @param array<string,mixed> $origin */
    private static function declare(array &$facts, array $declaration, array $origin): void
    {
        $value = strtolower(trim($declaration['value']));
        $plain = trim((string) preg_replace('/\s*!\s*important\s*$/', '', $value));
        // Hiding it once more under some condition shows it nowhere.
        if ('none' === $plain && null !== $origin['condition']) return;
        DeclarationCascade::apply($facts, 'display', array('value' => 'all' === strtolower($declaration['name']) ? 'all ' . $plain : $plain, 'important' => $plain !== $value) + $origin);
    }

    /**
     * Whether a selector that does not match the element now is written for
     * it in another state: its subject carries one of the element's own names
     * (`.cart.open`, `.cart-open .cart`), or fits any such element while a
     * script names a class the selector waits for (`.open > div`).
     *
     * @param array<string,mixed> $selector @param array<string,true> $present
     */
    private function mayComeToMatch(DOMElement $root, array $selector, array $present, string $scripts): bool
    {
        $subject = $selector['compounds'][array_key_last($selector['compounds'])];
        $own = self::names($root);
        $named = self::compoundNames($subject);
        foreach ($subject['any'] as $group) foreach ($group['alternatives'] ?? array() as $alternative) {
            $named += self::compoundNames($alternative['compounds'][array_key_last($alternative['compounds'])]);
        }
        // A class the compiler gave the element stands for its authored selector.
        foreach (preg_split('/\s+/', $root->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) if (1 === preg_match('/^(?:be-|blocks-engine-source-)/', $class)) $own[$class] = true;
        if (array() !== array_intersect_key($named, $own)) return true;
        $authored = array_filter(array_keys($named), static fn(int|string $name): bool => 1 !== preg_match(self::GENERATED_CLASS, (string) $name));
        if (array() !== $authored || (null !== $subject['type'] && strtolower($subject['type']) !== strtolower($root->tagName))) return false;
        foreach ($selector['compounds'] as $compound) {
            foreach (array_keys(self::compoundNames($compound)) as $name) if (!isset($present[$name]) && self::mentions($scripts, (string) $name)) return true;
        }
        return false;
    }

    /**
     * Whether every selector selects the same other elements with and without
     * the subtree.
     *
     * @param array<string,mixed> $page Page that holds the subtree at this range. @param list<int> $carried
     */
    private function changesNoMatch(array $page, int $offset, int $length, array $carried): bool
    {
        $rules = $this->rulesOf($page, $carried);
        if (null === $rules) return false;
        $markup = $page['canonical_block_markup'];
        [$first, $end] = self::markerRange($markup, $offset, $length);
        $with = self::document($page, $markup);
        $without = self::document($page, $markup);
        $root = MarkedRender::elements($without)[self::SEGMENT . '-' . $first] ?? null;
        if (null === $root || null === $root->parentNode) return false;
        $root->parentNode->removeChild($root);
        $within = array();
        for ($marker = $first; $marker < $end; ++$marker) $within[] = self::SEGMENT . '-' . $marker;
        $withIndex = new CssElementCandidateIndex(MarkedRender::elements($with));
        $withoutIndex = new CssElementCandidateIndex(MarkedRender::elements($without));
        foreach ($rules as $rule) {
            if (CssSelectorMatcher::dependsOnlyOnAncestors($rule['parsed_selector'])) continue;
            if (array_values(array_diff(MarkedRender::matching($withIndex, $rule), $within)) !== MarkedRender::matching($withoutIndex, $rule)) return false;
        }
        return true;
    }

    /**
     * The rules of the stylesheets a route loads, those behind an interaction
     * state included as conditional ones.
     *
     * @param array<string,mixed> $page @param list<int> $carried @return list<array<string,mixed>>|null
     */
    private function rulesOf(array $page, array $carried): ?array
    {
        $sheets = array_filter($this->assets, static fn(array $asset, int $key): bool => in_array($key, $carried, true) || self::loads($asset, $page), ARRAY_FILTER_USE_BOTH);
        $key = implode(',', array_keys($sheets));
        if (!array_key_exists($key, $this->rules)) $this->rules[$key] = MarkedRender::rules($sheets, '/./', true);
        return $this->rules[$key];
    }

    /** @param array<string,mixed> $page */
    private static function document(array $page, string $markup): DOMDocument
    {
        return MarkedRender::document(MarkedRender::marked($markup, self::SEGMENT), $page);
    }

    /** @return array{0:int,1:int} First and end ordinal of the elements in a range of marked markup. */
    private static function markerRange(string $markup, int $offset, int $length): array
    {
        $count = static fn(string $part): int => substr_count(MarkedRender::marked($part, self::SEGMENT), ' ' . MarkedRender::MARKER . '="');
        $first = $count(substr($markup, 0, $offset));
        return array($first, $first + $count(substr($markup, $offset, $length)));
    }

    /**
     * What an author stylesheet or script can call the element by.
     *
     * @return array<string,true>
     */
    private static function names(DOMElement $element): array
    {
        $names = array();
        foreach (preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) if (1 !== preg_match(self::GENERATED_CLASS, $class)) $names[$class] = true;
        if ('' !== $element->getAttribute('id')) $names[$element->getAttribute('id')] = true;
        foreach ($element->attributes as $attribute) if (str_starts_with($attribute->nodeName, 'data-') && MarkedRender::MARKER !== $attribute->nodeName) $names[$attribute->nodeName] = true;
        return $names;
    }

    /** @param array<string,mixed> $compound @return array<string,true> */
    private static function compoundNames(array $compound): array
    {
        return array_fill_keys(array_merge($compound['classes'], $compound['ids'], array_column($compound['attributes'], 'name')), true);
    }

    /** @return array<string,true> */
    private static function classesOf(DOMDocument $document): array
    {
        $classes = array();
        foreach ($document->getElementsByTagName('*') as $element) foreach (preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $classes[$class] = true;
        return $classes;
    }

    private static function mentions(string $text, string $name): bool
    {
        return 1 === preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/', $text);
    }

    /**
     * Every script the site ships, with the scripts and event handlers page
     * markup still carries.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    private function scriptText(array $pages): string
    {
        $text = array();
        foreach ($this->assets as $asset) if ('js' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null)) $text[] = $asset['content'];
        foreach ($pages as $page) {
            preg_match_all('/<script\b[^>]*>.*?<\/script>|\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\')/is', (string) $page['canonical_block_markup'], $found);
            array_push($text, ...$found[0]);
        }
        return implode("\n", $text);
    }
}
