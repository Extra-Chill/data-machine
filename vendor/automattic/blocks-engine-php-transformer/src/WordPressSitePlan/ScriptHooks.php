<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/** Decorate only the final saved markup, after all style and sharing decisions. */
final class ScriptHooks
{
    /** @param array<string,mixed> $plan @param array<string,mixed> $evidence @return array<string,mixed> */
    public static function project(array $plan, array $evidence): array
    {
        if (array() === $evidence) return $plan;
        $units = $refs = $roots = $taken = array();
        foreach (array('pages', 'templates', 'template_parts', 'synced_patterns', 'menus') as $group) {
            foreach ($plan[$group] ?? array() as $index => $document) {
                $field = 'menus' === $group ? 'block_markup' : 'canonical_block_markup';
                if (!is_string($document[$field] ?? null)) continue;
                $key = $group . ':' . $index;
                $markup = $document[$field];
                $units[$key] = array('group' => $group, 'index' => $index, 'field' => $field, 'markup' => $markup, 'nodes' => self::nodes($markup));
                foreach ($units[$key]['nodes'] as $node) foreach ($node['classes'] as $class) $taken[$class] = true;
                if ('pages' === $group || 'templates' === $group || 'template_parts' === $group) $roots[$document['source_path'] ?? ''][] = $key;
                if ('templates' === $group) $refs['template:' . $document['slug']] = $key;
                if ('template_parts' === $group) $refs['part:' . $document['slug']] = $key;
                if ('synced_patterns' === $group) $refs[WordPressSitePlan::SYNCED_PATTERN_TOKEN_PREFIX . SyncedPatternProjection::token($document['identity']) . '}}'] = $key;
                if ('menus' === $group && isset($document['token'])) $refs[WordPressSitePlan::NAVIGATION_TOKEN_PREFIX . $document['token'] . '}}'] = $key;
            }
        }
        $classes = $edits = $reports = array();
        ksort($evidence, SORT_STRING);
        foreach ($evidence as $source => $document) {
            $hooks = $unplaced = $candidates = $used = $matchedAnchors = $inlineOwners = $usedOwners = array();
            $published = $plan[ClassPublisher::MAP_KEY] ?? array();
            $sourceRoots = $roots[$source] ?? array();
            foreach ($plan['pages'] as $page) {
                if ($source !== $page['source_path']) continue;
                $slug = TemplateSlugs::forPage($page);
                $template = $refs['template:' . $slug] ?? (!empty($page['entrypoint']) ? ($refs['template:front-page'] ?? null) : null) ?? $refs['template:page'] ?? $refs['template:index'] ?? null;
                if (null !== $template && !in_array($template, $sourceRoots, true)) $sourceRoots[] = $template;
                break;
            }
            foreach ($sourceRoots as $root) self::expand($root, $units, $refs, $candidates);
            foreach ($document['rows'] as $ordinal => $row) {
                $anchor = $document['anchors'][$ordinal] ?? null;
                if (in_array($row['reason'], array('template', 'superseded_navigation_toggle'), true)) {
                    $unplaced[] = $row;
                    continue;
                }
                $anchorOrdinal = $anchor['ordinal'] ?? null;
                $owner = null === $anchor ? ($document['inline_owners'][$ordinal] ?? null) : null;
                $scope = null;
                if (null !== $owner) {
                    $ownerOrdinal = $owner['ordinal'];
                    if (!array_key_exists($ownerOrdinal, $inlineOwners)) {
                        $inlineOwners[$ownerOrdinal] = $matchedAnchors[$ownerOrdinal] ?? null;
                        $ownerScore = 0;
                        if (null === $inlineOwners[$ownerOrdinal]) foreach ($candidates as $at => [$unit, $nodeIndex]) {
                            if (isset($usedOwners[$at])) continue;
                            $node = $units[$unit]['nodes'][$nodeIndex];
                            $match = self::score(array_replace($row, array('tag' => $owner['tag'], 'id' => '', 'text' => $owner['text'], 'classes' => array(), 'attributes' => array())), $owner, $node, $published);
                            if ($match <= $ownerScore) continue;
                            $inlineOwners[$ownerOrdinal] = $at;
                            $ownerScore = $match;
                        }
                        if (null !== $inlineOwners[$ownerOrdinal]) $usedOwners[$inlineOwners[$ownerOrdinal]] = true;
                    }
                    $scope = $inlineOwners[$ownerOrdinal];
                }
                $scopeOffset = null;
                if (null !== $scope) {
                    [$scopeUnit, $scopeNode] = $candidates[$scope];
                    $scopeOffset = $units[$scopeUnit]['nodes'][$scopeNode]['token']['offset'] ?? null;
                }
                $best = $matchedAnchors[$anchorOrdinal] ?? null;
                if (null === $best) {
                    $score = 0;
                    foreach ($candidates as $candidateIndex => [$unit, $nodeIndex]) {
                        if (isset($used[$candidateIndex])) continue;
                        $node = $units[$unit]['nodes'][$nodeIndex];
                        $inScope = null !== $scopeOffset && $candidateIndex > $scope && $unit === $scopeUnit && ($node['owner'] ?? null) === $scopeOffset;
                        // A list item or other text owner can split into multiple
                        // blocks. Allow an explicit inline identity outside the
                        // guessed owner, but only when its visible text agrees.
                        $slot = $node['attributes'][EngineMarker::SCRIPT_HOOK_INLINE] ?? null;
                        if (null !== $slot && ($slot !== (string) $ordinal || $row['tag'] !== $node['tag'])) continue;
                        if (null === $slot && null !== $scopeOffset && !$inScope && !self::identifiesInline($row, $node)) continue;
                        $match = null !== $slot ? 5000 : self::score($row, $anchor, $node, $published, $inScope);
                        if ($inScope && $match > 0) $match += 3000;
                        // Keep the first equally good carrier, in document order.
                        if ($match <= $score) continue;
                        $best = $candidateIndex;
                        $score = $match;
                    }
                }
                if (null === $best) {
                    $unplaced[] = $row;
                    continue;
                }
                $used[$best] = true;
                if (null !== $anchorOrdinal) $matchedAnchors[$anchorOrdinal] = $best;
                [$unit, $nodeIndex] = $candidates[$best];
                $node = $units[$unit]['nodes'][$nodeIndex];
                $occurrence = 0;
                foreach ($candidates as $at => $candidate) {
                    if ($candidate === $candidates[$best]) ++$occurrence;
                    if ($at === $best) break;
                }
                // Shared definitions get one carrier per element and folded-source slot.
                $slot = count($classes[$unit][$nodeIndex][$source][$occurrence] ?? array());
                $class = $edits[$unit][$nodeIndex][$slot] ?? null;
                if (null === $class) {
                    $class = 'be-hook-' . substr(hash('sha256', $source . ':' . $ordinal), 0, 16);
                    while (isset($taken[$class])) $class .= '-x';
                    $taken[$class] = true;
                    $edits[$unit][$nodeIndex][$slot] = $class;
                }
                $classes[$unit][$nodeIndex][$source][$occurrence][] = $class;
                $record = array_diff_key($row, array('text' => true, 'reason' => true));
                if ($occurrence > 1 || in_array($units[$unit]['group'], array('synced_patterns', 'template_parts', 'menus'), true)) $record['occurrence'] = $occurrence;
                $hooks[isset($hooks[$class]) ? $class . ':' . $occurrence : $class] = $record + (isset($hooks[$class]) ? array('class' => $class) : array());
            }
            $reports[$source] = array('schema' => 'blocks-engine/script-hooks/v1', 'hooks' => $hooks, 'unplaced' => $unplaced);
        }
        $plan = self::apply($plan, $units, $edits);
        foreach ($plan['pages'] as &$page) {
            if (isset($reports[$page['source_path']])) $page['script_hooks'] = $reports[$page['source_path']];
        }
        unset($page);
        // Template-only and otherwise non-page documents also have source reports.
        $plan['script_hooks'] = $reports;
        return $plan;
    }

    /** @return list<array<string,mixed>> */
    private static function nodes(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $ranges = array_column($index->ranges(), 'length', 'offset');
        $tags = HtmlTagScanner::scan($markup, '*');
        $nodes = array();
        $open = array();
        foreach ($index->tokens() as $token) {
            if ($token['closing'] || !isset($ranges[$token['offset']])) continue;
            $open[$token['offset']] = $token;
        }
        $events = $open;
        foreach ($tags as $tag) $events[$tag['offset']] = $tag;
        ksort($events, SORT_NUMERIC);
        $stack = array();
        foreach ($events as $offset => $event) {
            while (array() !== $stack && end($stack)[0] <= $offset) array_pop($stack);
            if (isset($event['token'])) {
                $attrs = json_decode($event['attributes'], true) ?: array();
                $name = $event['name'];
                $ref = match ($name) {
                    'template-part' => isset($attrs['slug']) ? 'part:' . $attrs['slug'] : null,
                    'navigation', 'block' => is_string($attrs['ref'] ?? null) ? $attrs['ref'] : null,
                    default => null,
                };
                $blockNode = array('block' => $name, 'token' => $event, 'attrs' => $attrs, 'ref' => $ref, 'tag' => '', 'classes' => self::tokens((string) ($attrs['className'] ?? '')), 'id' => (string) ($attrs['anchor'] ?? ''), 'text' => '', 'markup' => '', 'offset' => $offset);
                if ($event['self_closing']) {
                    if (null !== $ref || in_array($name, array('navigation', 'navigation-link', 'navigation-submenu'), true)) {
                        $blockNode['text'] = self::plain((string) ($attrs['label'] ?? ''));
                        $nodes[] = $blockNode;
                    }
                } else {
                    $stack[] = array($offset + $ranges[$offset], $blockNode, false);
                }
                continue;
            }
            if (!preg_match('/^<([\w:-]+)/', $event['tag'], $tag)) continue;
            $attributes = HtmlTagScanner::attributes($event['tag']);
            $tag = strtolower($tag[1]);
            $savedTag = $tag;
            $parent = array_key_last($stack);
            $fieldBlock = null !== $parent ? match (true) {
                str_ends_with($stack[$parent][1]['block'], '/authored-input') => array('input', 'output', 'progress', 'meter'),
                str_ends_with($stack[$parent][1]['block'], '/authored-select') => array('select'),
                str_ends_with($stack[$parent][1]['block'], '/authored-textarea') => array('textarea'),
                default => null,
            } : null;
            // The generated control's className is saved on the field, even
            // when an associated label is the outer HTML element.
            $root = null !== $parent && !$stack[$parent][2] && (null === $fieldBlock || in_array($tag, $fieldBlock, true));
            $node = $root ? $stack[$parent][1] : array('block' => '', 'ref' => null, 'classes' => array());
            if ($root) {
                $stack[$parent][2] = true;
                $metadata = $node['attrs']['metadata'] ?? array();
                $box = $metadata['blocksEngineControlBox'] ?? null;
                if (is_array($box)) {
                    $attributes = array_replace($attributes, $box);
                    $tag = $metadata['blocksEngineControlTagName'] ?? $tag;
                }
                $dialog = $metadata['blocksEngineDialog'] ?? null;
                if (is_array($dialog['attributes'] ?? null)) {
                    $attributes = array_replace($attributes, $dialog['attributes']);
                    $tag = $dialog['tagName'] ?? $tag;
                }
            }
            if (!$root && null !== $parent) {
                $node['owner'] = $stack[$parent][1]['token']['offset'];
                if ('html' === $stack[$parent][1]['block']) $node['raw_descendant'] = true;
            }
            if (!$root && null !== $parent && 'tab-list' === $stack[$parent][1]['block'] && 'button' === $tag && 'tab' === ($attributes['role'] ?? '')) {
                $node['tab_list'] = $stack[$parent][1]['token']['offset'];
                $node['tab_index'] = $stack[$parent][3] ?? 0;
                $stack[$parent][3] = $node['tab_index'] + 1;
            }
            $end = $offset + strlen($event['tag']);
            $close = stripos($markup, '</' . $savedTag, $end);
            $text = false !== $close && $close - $end < 8192 && (null === $parent || $close < $stack[$parent][0]) ? substr($markup, $end, $close - $end) : '';
            $nodes[] = array_replace($node, array('tag' => $tag, 'attributes' => $attributes, 'role' => $attributes['role'] ?? '', 'id' => $attributes['id'] ?? ($node['id'] ?? ''), 'classes' => array_values(array_unique(array_merge($node['classes'], self::tokens($attributes['class'] ?? '')))), 'text' => self::plain($text), 'markup' => $event['tag'], 'offset' => $offset));
        }
        return $nodes;
    }

    private static function plain(string $markup): string
    {
        $text = html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strcut(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 0, 512, 'UTF-8');
    }

    /** @return list<string> */
    private static function tokens(string $classes): array
    {
        return preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /** @param array<string,mixed> $units @param array<string,string> $refs @param list<array{string,int}> $result @param array<string,true> $active */
    private static function expand(string $unit, array $units, array $refs, array &$result, array $active = array()): void
    {
        if (isset($active[$unit]) || count($active) >= 32 || count($result) >= 20000) return;
        $active[$unit] = true;
        foreach ($units[$unit]['nodes'] as $index => $node) {
            $result[] = array($unit, $index);
            if (isset($refs[$node['ref']])) self::expand($refs[$node['ref']], $units, $refs, $result, $active);
            if (count($result) >= 20000) break;
        }
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $node */
    private static function identifiesInline(array $row, array $node): bool
    {
        return !isset($node['token']) && $row['tag'] === $node['tag'] && (
            ('' !== $row['id'] && $row['id'] === $node['id'])
            || ('' !== $row['text'] && $row['text'] === $node['text'] && array_intersect($row['classes'], $node['classes']))
        );
    }

    /** @param array<string,mixed> $row @param array<string,mixed>|null $anchor @param array<string,mixed> $node @param array<string,string> $published */
    private static function score(array $row, ?array $anchor, array $node, array $published, bool $scoped = false): int
    {
        $block = '' !== $node['block'] ? 'core/' . $node['block'] : '';
        if (str_contains($node['block'], '/')) $block = $node['block'];
        $sameBlock = null !== $anchor && $block === $anchor['name'];
        $sameTag = $row['tag'] === $node['tag'];
        $text = '' !== $node['text'] && ($row['text'] === $node['text'] || ($anchor['text'] ?? '') === $node['text']);
        $id = '' !== $node['id'] && ($row['id'] === $node['id'] || ($anchor['anchor'] ?? '') === $node['id']);
        $sourceClasses = array_merge($row['classes'], array_map(static fn(string $class): string => $published[$class] ?? $class, $anchor['classes'] ?? array()));
        $common = count(array_intersect($sourceClasses, $node['classes']));
        $sameRole = '' !== ($row['attributes']['role'] ?? '') && $row['attributes']['role'] === ($node['role'] ?? '');
        $matchingAttributes = count(array_intersect_assoc($row['attributes'], $node['attributes'] ?? array()));
        $inline = 'flattened_inline_text' === $row['reason'] && null === $anchor;
        $sameFormat = $sameTag || in_array(array($row['tag'], $node['tag']), array(array('b', 'strong'), array('strong', 'b'), array('i', 'em'), array('em', 'i')), true);
        $inlineFormat = $inline && ($sameFormat || ('mark' === $node['tag'] && (0 < $common || 0 < $matchingAttributes || $id)));
        $raw = !empty($node['raw_descendant']);
        if ($raw && (!$sameTag || !($id || $matchingAttributes || $common || $text))) return 0;
        if ('' === $node['block'] && !$raw && !isset($node['tab_list']) && !RichTextInlineTags::isAllowed($node['tag']) && !in_array($node['tag'], array('td', 'th'), true)) return 0;
        // A control lowered to descriptive text has no interactive carrier.
        if ('paragraph' === $node['block'] && in_array($row['tag'], array('input', 'select', 'textarea', 'output'), true)) return 0;
        if ('dialog' === $row['tag'] && !$sameTag) return 0;
        if (null === $anchor && 'inert_live_region_scaffolding' === $row['reason'] && !($sameTag && ($id || $matchingAttributes > (int) $sameRole))) return 0;
        // A stand-alone link can borrow its synthetic paragraph's provenance,
        // but the retained inline anchor is what visitors actually press.
        if ('a' === $row['tag'] && 'a' === $node['tag'] && 'core/paragraph' === ($anchor['name'] ?? null) && ($id || $common || $matchingAttributes || $text)) {
            return 2000 + 500 * (int) $id + 40 * (int) $text + min(19, $common + $matchingAttributes);
        }
        if ($inline && (!$inlineFormat || (!$id && isset($node['token'])))) return 0;
        // A provenance anchor is evidence of retention on its own. The other
        // signals distinguish surviving blocks of that type, or recover an
        // identity when site composition changed the block (e.g. navigation).
        $emptyInline = $scoped && $sameFormat && '' === $row['text'] && '' === $node['text'];
        $compatibleTag = $sameTag || $sameRole || $inlineFormat;
        $matchingIdentity = $text || $common > 0 || $matchingAttributes > 0 || $sameRole || $emptyInline;
        if (!$sameBlock && !$id && (!$compatibleTag || !$matchingIdentity)) return 0;
        if (null === $anchor && isset($node['token']) && !$id && !$sameRole && 0 === $common && 0 === $matchingAttributes) return 0;
        return 1000 * (int) $sameBlock + 500 * (int) $id + 40 * (int) $text + 20 * (int) $sameTag + min(19, $common + $matchingAttributes) + (int) $sameRole;
    }

    /** @param array<string,mixed> $token */
    private static function withBlockClasses(array $token, string $classes): string
    {
        // Don't decode and re-encode unrelated attributes: that changes their
        // escaping and can turn nested empty JSON objects into arrays.
        $json = $token['attributes'];
        if ('' === $json) {
            $json = BlockAttributes::encode(array('className' => $classes));
        } else {
            preg_match_all('~"(?:\\\\.|[^"\\\\])*"|[{}\\[\\]:]~s', $json, $matches, PREG_OFFSET_CAPTURE);
            $depth = 0;
            $found = false;
            foreach ($matches[0] as $i => [$part, $offset]) {
                if ('{' === $part || '[' === $part) ++$depth;
                elseif ('}' === $part || ']' === $part) --$depth;
                if (1 !== $depth || '"className"' !== $part || ':' !== ($matches[0][$i + 1][0] ?? '')) continue;
                [$value, $start] = $matches[0][$i + 2];
                $addition = substr(BlockAttributes::encode(array($classes)), 2, -2);
                $separator = '""' === $value ? '' : ' ';
                $json = substr_replace($json, $separator . $addition, $start + strlen($value) - 1, 0);
                $found = true;
                break;
            }
            if (!$found) $json = substr($json, 0, -1) . ('{}' === $json ? '' : ',') . substr(BlockAttributes::encode(array('className' => $classes)), 1);
        }
        return '<!-- wp:' . $token['name'] . ' ' . $json . ($token['self_closing'] ? ' /-->' : ' -->');
    }

    private static function withoutInlineSlot(string $tag): string
    {
        return preg_replace('/\s' . EngineMarker::SCRIPT_HOOK_INLINE . '="\d+"/', '', $tag) ?? $tag;
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $units @param array<string,mixed> $edits @return array<string,mixed> */
    private static function apply(array $plan, array $units, array $edits): array
    {
        $before = $after = $positions = $writes = array();
        $buttonClasses = $groupClasses = array();
        $tabHooks = false;
        foreach ($units as $key => $unit) {
            $byNode = $edits[$key] ?? array();
            if (!$byNode && !str_contains($unit['markup'], EngineMarker::SCRIPT_HOOK_INLINE)) continue;
            $changes = $tabClasses = array();
            foreach ($unit['nodes'] as $node) {
                if (!isset($node['attributes'][EngineMarker::SCRIPT_HOOK_INLINE])) continue;
                $tag = $node['markup'];
                $changes[$node['offset']] = array(strlen($tag), self::withoutInlineSlot($tag));
            }
            foreach ($byNode as $index => $classes) {
                $node = $unit['nodes'][$index];
                $added = implode(' ', $classes);
                if (isset($node['tab_list'])) {
                    $tabClasses[$node['tab_list']]['tab-' . $node['tab_index']] = $added;
                    continue;
                }
                if ('button' === $node['block']) foreach ($classes as $class) $buttonClasses[$class] = true;
                if (isset($node['attrs']['metadata']['blocksEngineControlBox'])) foreach ($classes as $class) $groupClasses[$class] = true;
                // Raw HTML has no className support. Its saved tag is the
                // carrier; leave the block delimiter byte-for-byte alone.
                if (isset($node['token']) && 'html' !== $node['block']) {
                    $token = $node['token'];
                    $changes[$token['offset']] = array(strlen($token['token']), self::withBlockClasses($token, $added));
                }
                if ('' !== $node['markup']) {
                    $tag = $changes[$node['offset']][1] ?? $node['markup'];
                    $replacement = preg_replace('/(\sclass\s*=\s*)(["\'])(.*?)\2/is', '$1$2$3 ' . $added . '$2', $tag, 1, $count);
                    if (0 === $count) $replacement = preg_replace('/\s*\/?>$/', ' class="' . $added . '"$0', $tag);
                    $changes[$node['offset']] = array(strlen($node['markup']), $replacement ?? $tag);
                }
            }
            if ($tabClasses) {
                $tabHooks = true;
                foreach ((new BlockMarkupIndex($unit['markup']))->tokens() as $token) {
                    $offset = $token['offset'];
                    if (!isset($tabClasses[$offset])) continue;
                    $attrs = json_decode($token['attributes'], true) ?: array();
                    if (isset($changes[$offset])) {
                        $updated = (new BlockMarkupIndex($changes[$offset][1]))->tokens()[0];
                        $attrs = json_decode($updated['attributes'], true) ?: array();
                    }
                    $attrs['metadata']['blocksEngineScriptHookTabs'] = $tabClasses[$offset];
                    $changes[$offset] = array(strlen($token['token']), '<!-- wp:tab-list ' . BlockAttributes::encode($attrs) . ' -->');
                }
            }
            krsort($changes, SORT_NUMERIC);
            $markup = $unit['markup'];
            foreach ($changes as $offset => [$length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
            $document = &$plan[$unit['group']][$unit['index']];
            $document[$unit['field']] = $markup;
            if (isset($document['content_hash'])) $document['content_hash'] = WordPressSitePlan::contentHash($markup);
            $target = $document['target_path'] ?? ('template_parts' === $unit['group'] ? 'parts/' . $document['slug'] . '.html' : null);
            if (null !== $target) $writes[$target] = $markup;
            if ('menus' !== $unit['group']) foreach (array_merge(array($document['source_path'] ?? ''), array_column($document['shared_tag_archives'] ?? array(), 'source_path')) as $source) {
                $before[$source] = $unit['markup'];
                $after[$source] = $markup;
                $positions[$source] = $changes;
            }
            unset($document);
        }
        if (array() !== $before) {
            $move = static function (string $source, int $offset) use ($positions): int {
                $moved = $offset;
                foreach ($positions[$source] as $at => [$length, $replacement]) if ($at < $offset) $moved += strlen($replacement) - $length;
                return $moved;
            };
            $projection = BindingAnchors::reproject(RuntimeDeclarations::materialize($plan['runtime_declarations'], $plan['runtime_records']), $plan['runtime_entity_records'], $before, $after,
                static fn(string $source, int $offset): array => array($source, $move($source, $offset)),
                rewriteSearch: static fn(string $source, int $offset, string $search): string => substr($after[$source], $move($source, $offset), $move($source, $offset + strlen($search)) - $move($source, $offset))
            );
            if (null === $projection) throw new \InvalidArgumentException('Script hooks could not preserve an existing runtime binding.');
            $factored = RuntimeDeclarations::factor($projection['declarations']);
            $plan['runtime_declarations'] = $factored['declarations'];
            $plan['runtime_records'] = $factored['records'];
            $plan['runtime_entity_records'] = RuntimeEntityManifest::referencedRecords($projection['declarations'], RuntimeEntityManifest::normalizeRecords(array_merge($projection['records'], $factored['entity_records'])));
            $plan['pages'] = WholePageCandidates::attach(array_map(static function (array $page): array {
                unset($page['whole_page_candidates']);
                return $page;
            }, $plan['pages']), RuntimeDeclarations::materialize($plan['runtime_declarations'], $plan['runtime_records']), $plan['runtime_entity_records']);
        }
        foreach ($plan['writes'] as &$write) {
            if ('functions.php' === $write['target_path'] && ($buttonClasses || $groupClasses || $tabHooks)) {
                ksort($buttonClasses, SORT_STRING);
                if ($buttonClasses) {
                    $write['payload']['data'] .= self::buttonRuntime(array_keys($buttonClasses));
                    $plan['theme']['bootstrap_units'][] = array('hook' => 'render_block_core/button', 'feature' => 'script_hooks');
                }
                if ($groupClasses) {
                    ksort($groupClasses, SORT_STRING);
                    $write['payload']['data'] .= self::groupRuntime(array_keys($groupClasses));
                    $plan['theme']['bootstrap_units'][] = array('hook' => 'render_block_core/group', 'feature' => 'script_hooks');
                }
                if ($tabHooks) {
                    $write['payload']['data'] .= self::tabRuntime();
                    $plan['theme']['bootstrap_units'][] = array('hook' => 'render_block_core/tab-list', 'feature' => 'script_hooks');
                }
                $write['payload_hash'] = WordPressSitePlan::contentHash($write['payload']['data']);
                continue;
            }
            if (!isset($writes[$write['target_path']])) continue;
            $markup = $writes[$write['target_path']];
            $write['payload']['data'] = $markup;
            $write['payload_hash'] = WordPressSitePlan::contentHash($markup);
        }
        unset($write);
        return $plan;
    }

    /** @param array<string,mixed> $plan */
    public static function bootstrapSuffix(array $plan): string
    {
        if (!isset($plan['script_hooks'])) return '';
        $classes = $groups = array();
        $tabHooks = false;
        foreach (array('pages', 'templates', 'template_parts', 'synced_patterns') as $group) {
            foreach ($plan[$group] ?? array() as $document) {
                $markup = $document['canonical_block_markup'];
                if (!str_contains($markup, 'be-hook-')) continue;
                foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
                    if ($token['closing'] || !in_array($token['name'], array('button', 'group', 'tab-list'), true)) continue;
                    $attrs = json_decode($token['attributes'], true);
                    if ('tab-list' === $token['name']) {
                        $tabHooks = $tabHooks || isset($attrs['metadata']['blocksEngineScriptHookTabs']);
                        continue;
                    }
                    if ('group' === $token['name'] && !isset($attrs['metadata']['blocksEngineControlBox'])) continue;
                    foreach (self::tokens((string) ($attrs['className'] ?? '')) as $class) {
                        if (!preg_match('/^be-hook-[a-f0-9]{16}(?:-x)*$/D', $class)) continue;
                        if ('group' === $token['name']) $groups[$class] = true;
                        else $classes[$class] = true;
                    }
                }
            }
        }
        ksort($classes, SORT_STRING);
        ksort($groups, SORT_STRING);
        return ($classes ? self::buttonRuntime(array_keys($classes)) : '') . ($groups ? self::groupRuntime(array_keys($groups)) : '') . ($tabHooks ? self::tabRuntime() : '');
    }

    /** @param list<string> $classes */
    private static function groupRuntime(array $classes): string
    {
        // The generic render_block filter restores a control box's authored
        // attributes. Restore the generated classes after that replacement.
        return "\n" . '$blocks_engine_group_hooks = ' . BootstrapData::literal(array_fill_keys($classes, true)) . ";\n" . <<<'PHP'
add_filter( 'render_block_core/group', static function ( string $content, array $block ) use ( $blocks_engine_group_hooks ): string {
    if ( ! isset( $block['attrs']['metadata']['blocksEngineControlBox'] ) ) return $content;
    $classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
    $hooks = array_intersect_key( array_fill_keys( $classes, true ), $blocks_engine_group_hooks );
    if ( ! $hooks ) return $content;
    $tags = new WP_HTML_Tag_Processor( $content );
    if ( ! $tags->next_tag() ) return $content;
    foreach ( $hooks as $class => $_ ) $tags->add_class( $class );
    return $tags->get_updated_html();
}, 20, 2 );
PHP
        . "\n";
    }

    private static function tabRuntime(): string
    {
        // Core saves bare tab buttons; metadata keeps the editor's save shape valid.
        return "\n" . <<<'PHP'
add_filter( 'render_block_core/tab-list', static function ( string $content, array $block ): string {
    $hooks = $block['attrs']['metadata']['blocksEngineScriptHookTabs'] ?? null;
    if ( ! is_array( $hooks ) ) return $content;
    $tags = new WP_HTML_Tag_Processor( $content );
    $index = 0;
    while ( $tags->next_tag( 'button' ) ) {
        if ( 'tab' !== $tags->get_attribute( 'role' ) ) continue;
        $classes = $hooks[ 'tab-' . $index++ ] ?? '';
        foreach ( explode( ' ', $classes ) as $class ) {
            if ( preg_match( '/^be-hook-[a-f0-9]{16}(?:-x)*$/D', $class ) ) $tags->add_class( $class );
        }
    }
    return $tags->get_updated_html();
}, 20, 2 );
PHP
        . "\n";
    }

    /** @param list<string> $classes */
    private static function buttonRuntime(array $classes): string
    {
        return "\n/* blocks-engine script hook carriers */\n" . '$blocks_engine_button_hooks = ' . BootstrapData::literal(array_fill_keys($classes, true)) . ";\n" . <<<'PHP'
add_filter( 'render_block_core/button', static function ( string $content, array $block ) use ( $blocks_engine_button_hooks ): string {
    $classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
    $hooks = array_intersect_key( array_fill_keys( $classes, true ), $blocks_engine_button_hooks );
    if ( ! $hooks ) return $content;
    $tags = new WP_HTML_Tag_Processor( $content );
    if ( ! $tags->next_tag( array( 'class_name' => 'wp-block-button' ) ) ) return $content;
    foreach ( $hooks as $class => $_ ) $tags->remove_class( $class );
    if ( ! $tags->next_tag( array( 'class_name' => 'wp-block-button__link' ) ) ) return $content;
    foreach ( $hooks as $class => $_ ) $tags->add_class( $class );
    return $tags->get_updated_html();
}, 20, 2 );
PHP
        . "\n";
    }
}
