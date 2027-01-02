<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMDocument;
use DOMElement;
use DOMText;

/** Projects corroborated local predicates without replacing the editable tree. */
final class CapturedCollectionProjector
{
    public function project(array $files): array
    {
        $result = $this->projectReportFiles($files);
        $result['diagnostics'] = CapturedInteractionReport::mergeDiagnostics(CapturedInteractionReport::diagnostics($files), $result['diagnostics']);
        return $result;
    }

    private function projectReportFiles(array $files): array
    {
        $report = CapturedInteractionReport::read($files);
        $receipt = CaptureReceiptReport::read($files);
        if (!CapturedInteractionReport::valid($report)
            || null === $receipt
            || !is_array($report['pages'] ?? null) || !is_array($receipt['routes'] ?? null)) {
            return array('files' => $files, 'diagnostics' => $report['_reader_diagnostics'] ?? array(), 'projected_count' => 0);
        }
        $routes = CaptureReceiptRoutes::forFiles($files, $receipt);
        $count = 0;
        $diagnostics = array();
        $retired = array();
        $consumed = array();
        foreach (($report['pages'] ?? array()) as $page) {
            if (!is_array($page) || !is_string($page['sourceUrl'] ?? null) || !is_array($page['components'] ?? null)) continue;
            $index = $routes->pathIndex($routes->path($page['sourceUrl']));
            if (null === $index) continue;
            $document = null;
            $pageCount = 0;
            foreach ($page['components'] as $component) {
                if ('collection' !== ($component['kind'] ?? null)) continue;
                if (!$this->hasBoundedCollectionEvidence($component)) {
                    $diagnostics[] = $this->diagnostic('Collection coverage or control membership is incomplete; source controls remain unsupported.');
                    continue;
                }
                $document ??= HtmlSerialization::parseDocument($files[$index]['content']);
                // Membership exposed by opening a panel does not prove a
                // collection predicate. Leave that content and its toggle alone.
                if ($this->isDisclosureMembership($document, $component, $page['components'])) continue;
                $candidate = clone $document;
                if (!$this->materializeCollection($candidate, $component)) {
                    $diagnostics[] = $this->diagnostic('Collection coverage or control membership is incomplete; source controls remain unsupported.');
                    continue;
                }
                $document = $candidate;
                $count++;
                $pageCount++;
            }
            foreach (array_slice(CapturedComponentStates::evidence($page['components'], array('filter')), 0, 128) as $state) {
                if (!is_array($state)) continue;
                if ('typed-search' !== ($state['kind'] ?? null)) continue;
                $evidence = $state['collectionFilter'] ?? null;
                if ('captured' !== ($state['status'] ?? null) || !is_array($evidence)) {
                    $diagnostics[] = $this->diagnostic('Captured collection evidence is incomplete; native local filtering remains unproven.');
                    continue;
                }
                if ($this->presentStatusInvalid($evidence)) {
                    $diagnostics[] = $this->diagnostic('Present collection status is not portable; native filtering is not claimed. Observed unsupported status ' . $this->statusUnsupportedAttribute($evidence) . '.');
                    continue;
                }
                if (!$this->verified($evidence)) {
                    $diagnostics[] = $this->diagnostic('Captured collection evidence is incomplete; native local filtering remains unproven.');
                    continue;
                }
                $document ??= HtmlSerialization::parseDocument($files[$index]['content']);
                $candidate = clone $document;
                $added = $this->annotateAvailable($candidate, $evidence, $files[$index]['path']);
                if ($added < 1) {
                    $diagnostics[] = $this->diagnostic('Verified collection evidence did not match one bounded canonical source tree.');
                    continue;
                }
                $document = $candidate;
                $count += $added;
                $pageCount += $added;
                $this->rememberConsumedBindings($consumed, (string) $files[$index]['path'], $evidence);
            }
            if ($pageCount && $document instanceof DOMDocument) {
                // These portable shims are superseded only after the owning
                // native collection was established. Keep unrelated scripts.
                $portableRemaining = false;
                foreach ($document->getElementsByTagName('*') as $node) {
                    if ($node->hasAttribute(CaptureEvidence::COLLECTION) && !$node->hasAttribute('data-blocks-engine-collection-target')) $portableRemaining = true;
                }
                $shims = $portableRemaining ? array() : array('script' => CaptureEvidence::COLLECTION_RUNTIME, 'style' => CaptureEvidence::COLLECTION_VISIBILITY);
                if (!$portableRemaining && $this->localDisclosuresAreNative($document)) $shims['script-disclosure'] = CaptureEvidence::LOCAL_DISCLOSURE_RUNTIME;
                foreach ($shims as $tag => $attribute) {
                    $tag = str_starts_with($tag, 'script') ? 'script' : $tag;
                    foreach (iterator_to_array($document->getElementsByTagName($tag)) as $node) {
                        if (!$node instanceof DOMElement || !$node->hasAttribute($attribute)) continue;
                        $body = trim($node->textContent ?? '');
                        if ('' !== $body) {
                            $retired[$files[$index]['path']][] = array(
                                'kind' => 'script' === $tag ? 'inline-script' : 'inline-style',
                                'body' => $body,
                                'attribute' => $attribute,
                                'reason' => str_contains($attribute, 'disclosure') ? 'native_disclosure_replaces_capture_runtime' : 'native_collection_replaces_capture_runtime',
                            );
                        }
                        $node->parentNode?->removeChild($node);
                    }
                }
                $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], HtmlSerialization::documentHtml($document) ?? '');
            }
        }
        $superseded = $this->omitRetiredRuntimeFiles($files, $retired);
        return array('files' => $files, 'diagnostics' => $diagnostics, 'projected_count' => $count, 'superseded_runtime_scripts' => $superseded, 'consumed_selectable_bindings' => $consumed);
    }

    /**
     * Drop only the extracted inline copies of runtime tags this page proved
     * native. A sibling region that still needs the capture script keeps it.
     *
     * @param array<int,array<string,mixed>> $files
     * @param array<string,array<int,array{kind:string,body:string,attribute:string,reason:string}>> $retired
     * @return array<int,array<string,mixed>>
     */
    private function omitRetiredRuntimeFiles(array &$files, array $retired): array
    {
        $proofs = array();
        $kept = array();
        foreach (ArtifactNormalizer::inlineOccurrences($files) as $file) {
            $sourcePath = (string) ($file['source_path'] ?? '');
            $body = trim((string) ($file['content'] ?? ''));
            $matched = null;
            if ('' !== $sourcePath && '' !== $body) {
                foreach ($retired[$sourcePath] ?? array() as $row) {
                    if ($row['kind'] === ($file['source'] ?? null) && $row['body'] === $body) {
                        $matched = $row;
                        break;
                    }
                }
            }
            if (null === $matched) {
                $kept[] = $file;
                continue;
            }
            $proofs[] = array(
                'schema' => 'blocks-engine/native-runtime-replacement/v1',
                'source_path' => $sourcePath,
                'selector' => (string) ($file['selector'] ?? ''),
                'asset_source_path' => (string) ($file['path'] ?? ''),
                'body_hash' => hash('sha256', $body),
                'attribute' => $matched['attribute'],
                'reason' => $matched['reason'],
            );
        }
        $files = (new ArtifactNormalizer())->contentAddressInlineFiles($kept);
        usort($proofs, static fn (array $left, array $right): int => strcmp($left['asset_source_path'] . $left['body_hash'], $right['asset_source_path'] . $right['body_hash']));
        return $proofs;
    }

    /** @param array<string, array<int, array{target:string, categories:array<int, string>}>> $consumed */
    private function rememberConsumedBindings(array &$consumed, string $path, array $evidence): void
    {
        $target = trim((string) ($evidence['target']['selector'] ?? ''));
        $categories = array();
        foreach ($evidence['categories'] ?? array() as $category) {
            $selector = is_array($category) ? trim((string) ($category['selector'] ?? '')) : '';
            if ('' === $selector) return;
            $categories[$selector] = $selector;
        }
        if ('' === $target || array() === $categories) return;
        $row = array('target' => $target, 'categories' => array_values($categories));
        foreach ($consumed[$path] ?? array() as $existing) if ($existing === $row) return;
        $consumed[$path][] = $row;
    }

    private function verified(mixed $evidence): bool
    {
        if (!is_array($evidence) || strlen(json_encode($evidence) ?: '') > 524288) return false;
        if (array_key_exists('finiteBootstrap', $evidence)) return $this->verifiedFinite($evidence);
        return $this->verifiedWard($evidence);
    }

    private function verifiedWard(mixed $evidence): bool
    {
        if (!is_array($evidence)
            || 'verified' !== ($evidence['restoration'] ?? null) || 'verified' !== ($evidence['replay'] ?? null)
            || 'normalized-text-includes' !== ($evidence['predicate'] ?? null)
            || 'blocked' !== ($evidence['network']['dataRequests'] ?? null)
            || !is_string($evidence['field']['selector'] ?? null) || !is_string($evidence['target']['selector'] ?? null)
            || !is_string($evidence['emptyHtml'] ?? null) || !in_array($evidence['emptyPlacement'] ?? null, array('inside', 'after'), true)
            || '' !== ($evidence['field']['value'] ?? null)
            || !is_array($evidence['items'] ?? null) || count($evidence['items']) < 2 || count($evidence['items']) > 100
            || !is_array($evidence['categories'] ?? null) || count($evidence['categories']) < 2 || count($evidence['categories']) > 32
            || !is_int($evidence['initialCategory'] ?? null)
            || !isset($evidence['categories'][$evidence['initialCategory']])
            || !is_array($evidence['probes'] ?? null) || count($evidence['probes']) < 3) return false;
        $keys = array();
        foreach ($evidence['items'] as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || '' === $item['key'] || isset($keys[$item['key']])
                || !is_string($item['text'] ?? null) || '' === trim($item['text']) || !is_array($item['categories'] ?? null)
                || !in_array($evidence['initialCategory'], $item['categories'], true)) return false;
            foreach ($item['categories'] as $category) if (!is_int($category) || !isset($evidence['categories'][$category])) return false;
            $keys[$item['key']] = true;
        }
        foreach ($evidence['categories'] as $index => $category) {
            if ($index !== ($category['index'] ?? null) || !is_string($category['selector'] ?? null)
                || !is_string($category['activeHtml'] ?? null) || !is_string($category['inactiveHtml'] ?? null)) return false;
        }
        foreach ($evidence['probes'] as $probe) {
            if (!is_string($probe['query'] ?? null) || !is_int($probe['category'] ?? null)
                || !isset($evidence['categories'][$probe['category']]) || !is_array($probe['keys'] ?? null)) return false;
            $expected = array();
            foreach ($evidence['items'] as $item) {
                if (in_array($probe['category'], $item['categories'], true)
                    && str_contains(mb_strtolower($item['text']), mb_strtolower($probe['query']))) $expected[] = $item['key'];
            }
            if ($expected !== $probe['keys']) return false;
        }
        return true;
    }

    private function verifiedFinite(array $evidence): bool
    {
        $bootstrap = $evidence['finiteBootstrap'] ?? null;
        $network = $evidence['network'] ?? null;
        $order = is_array($bootstrap) ? ($bootstrap['order'] ?? null) : null;
        $probes = is_array($bootstrap) ? ($bootstrap['probes'] ?? null) : null;
        if (!is_array($bootstrap) || !is_array($network) || !is_array($order) || !is_array($probes)
            || 'verified' !== ($evidence['restoration'] ?? null) || 'verified' !== ($evidence['replay'] ?? null)
            || 'normalized-text-includes' !== ($evidence['predicate'] ?? null)
            || 'category-or-global-search' !== ($evidence['mode'] ?? null)
            || 'observed-response-replay' !== ($network['dataRequests'] ?? null)
            || 'intercepted-observed-responses' !== ($network['verification'] ?? null)
            || CaptureEvidence::FINITE_BOOTSTRAP_SCHEMA !== ($bootstrap['schema'] ?? null)
            || 'category-or-global-search' !== ($bootstrap['mode'] ?? null)
            || true !== ($bootstrap['queryIndependent'] ?? null)
            || 'declared-finite' !== ($bootstrap['completeness'] ?? null)
            || 'complete' !== ($bootstrap['coverage'] ?? null)
            || 'intercepted-observed-responses' !== ($bootstrap['verification'] ?? null)
            || true !== ($bootstrap['unmatchedProbeBlocked'] ?? null)
            || 'hidden' !== ($bootstrap['categoryControlsDuringSearch'] ?? null)
            || true !== ($bootstrap['emptyQueryRestoresCategory'] ?? null)
            || 'text-only' !== ($bootstrap['resources'] ?? null)
            || 'universal-query' !== ($order['proof'] ?? null)
            || !is_string($evidence['field']['selector'] ?? null) || '' !== ($evidence['field']['value'] ?? null)
            || !is_string($evidence['target']['selector'] ?? null)
            || !is_string($evidence['emptyHtml'] ?? null) || '' === trim($evidence['emptyHtml'])
            || !in_array($evidence['emptyPlacement'] ?? null, array('inside', 'after'), true)
            || !is_array($evidence['items'] ?? null) || count($evidence['items']) < 1 || count($evidence['items']) > 100
            || !is_array($evidence['categories'] ?? null) || count($evidence['categories']) < 2 || count($evidence['categories']) > 32
            || !is_int($evidence['initialCategory'] ?? null) || !isset($evidence['categories'][$evidence['initialCategory']])
            || !is_int($bootstrap['declaredCount'] ?? null) || !is_int($bootstrap['observedItemCount'] ?? null)
            || !is_int($bootstrap['replayedResponses'] ?? null) || $bootstrap['replayedResponses'] < 1
            || !is_int($bootstrap['blockedFollowUps'] ?? null) || !is_int($bootstrap['sourceFollowUpsBlocked'] ?? null)
            || $bootstrap['sourceFollowUpsBlocked'] < 0 || $bootstrap['blockedFollowUps'] <= $bootstrap['sourceFollowUpsBlocked']
            || !is_string($order['query'] ?? null) || '' === $order['query']
            || !is_array($order['keys'] ?? null) || !is_array($order['categoryKeys'] ?? null)
            || !is_bool($order['categoriesAgree'] ?? null)
            || !is_array($probes['global'] ?? null) || !is_array($probes['categories'] ?? null)
            || !is_array($evidence['probes'] ?? null)) return false;
        $depth = $evidence['itemDepth'] ?? 0;
        if (!is_int($depth) || $depth < 0 || $depth > 8) return false;
        $count = count($evidence['items']);
        if ($bootstrap['declaredCount'] !== $count || $bootstrap['observedItemCount'] !== $count) return false;
        if (!$this->finiteItems($evidence) || !$this->finiteCategories($evidence)) return false;
        $texts = array_column($evidence['items'], 'text');
        if ($this->sharedOrderQuery($texts) !== $order['query']) return false;
        if ($order['keys'] !== array_column($evidence['items'], 'key') || count($order['keys']) !== count(array_unique($order['keys']))) return false;
        if (!$this->finiteCategoryLists($evidence, $order['categoryKeys'])) return false;
        $agree = true;
        foreach ($order['categoryKeys'] as $keys) if (!$this->isOrderedSubsequence($order['keys'], $keys)) $agree = false;
        if ($order['categoriesAgree'] !== $agree) return false;
        if (!$this->finiteGlobalProbes($evidence, $probes['global'], $order) || !$this->finiteCategoryProbes($evidence, $probes['categories'], $order['categoryKeys'])) return false;
        $answers = $this->answersState($evidence['items']);
        if ($bootstrap['answers'] !== $answers || $bootstrap['answerOnly'] !== $this->answerOnlyState($evidence['items'], $answers)) return false;
        foreach ($evidence['items'] as $item) if ($this->hasResource((string) $item['html'])) return false;
        return $this->verifiedStatus($evidence);
    }

    private function presentStatusInvalid(array $evidence): bool
    {
        $bootstrap = $evidence['finiteBootstrap'] ?? null;
        return is_array($bootstrap) && array_key_exists('status', $bootstrap) && !$this->verifiedStatus($evidence);
    }

    private function statusUnsupportedAttribute(array $evidence): string
    {
        $nodes = $evidence['finiteBootstrap']['status']['nodes'] ?? null;
        if (!is_array($nodes)) return 'schema';
        foreach ($nodes as $node) {
            if (!is_array($node) || !is_string($node['html'] ?? null)) return 'schema';
            $imported = $this->importStatusNode(HtmlSerialization::parseDocument('<div></div>'), $node['html']);
            if (!$imported) return 'html';
            $attribute = $this->firstUnsafeStatusAttribute($imported);
            if (null !== $attribute) return $attribute;
        }
        return 'schema';
    }

    private function firstUnsafeStatusAttribute(DOMElement $element): ?string
    {
        foreach ($element->attributes ?? array() as $attribute) {
            $name = strtolower($attribute->name);
            if (str_starts_with($name, 'on')) return $name;
            if ('aria-hidden' === $name && !in_array($attribute->value, array('true', 'false'), true)) return $name;
            if (!in_array($name, array('class', 'id', 'style', 'role', 'aria-live', 'aria-atomic', 'aria-hidden', 'data-hook', CaptureEvidence::STATUS_TEMPLATE, CaptureEvidence::COLLECTION_STATUS, CaptureEvidence::STATUS_HIDE_ZERO, 'data-blocks-engine-collection-status', 'data-blocks-engine-status-hide-zero', 'hidden'), true)) return $name;
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $found = $this->firstUnsafeStatusAttribute($child);
                if (null !== $found) return $found;
            }
        }
        return null;
    }

    private function verifiedStatus(array $evidence): bool
    {
        $bootstrap = $evidence['finiteBootstrap'] ?? null;
        if (!is_array($bootstrap) || !array_key_exists('status', $bootstrap)) return true;
        $status = $bootstrap['status'];
        if (!is_array($status) || array('nodes', 'schema') !== $this->sortedKeys($status)
            || CaptureEvidence::COLLECTION_STATUS_SCHEMA !== ($status['schema'] ?? null)
            || !is_array($status['nodes'] ?? null) || array() === $status['nodes'] || count($status['nodes']) > 4
            || !array_is_list($status['nodes'])) return false;
        foreach ($status['nodes'] as $node) if (!$this->verifiedStatusNode($node)) return false;
        return true;
    }

    private function verifiedStatusNode(mixed $node): bool
    {
        if (!is_array($node) || array('binds', 'hidesAtZero', 'html', 'placement', 'template') !== $this->sortedKeys($node)) return false;
        if (!is_string($node['html']) || strlen($node['html']) > 4096 || !is_string($node['template']) || strlen($node['template']) > 240
            || !in_array($node['placement'], array('before-items', 'after-items'), true) || true !== $node['hidesAtZero']) return false;
        $tokens = $this->statusTokens($node['template']);
        if (null === $tokens || $tokens !== $node['binds']) return false;
        if (str_contains($node['template'], CaptureEvidence::NO_MATCH_PROBE) || str_contains($node['template'], CaptureEvidence::FINITE_PROBE)) return false;
        $imported = $this->importStatusNode(HtmlSerialization::parseDocument('<div></div>'), $node['html']);
        if (!$imported || $this->text($imported) !== $node['template'] || 1 !== $this->markStatusTemplates($imported)) return false;
        return $this->statusTemplateValue($imported) === $node['template'] && !$this->unsafeStatus($imported);
    }

    /** @return array<int, string>|null */
    private function statusTokens(string $template): ?array
    {
        if (1 === preg_match('/\{(?!count\}|query\})/', $template) || substr_count($template, '{count}') > 1 || substr_count($template, '{query}') > 1) return null;
        $tokens = array();
        if (str_contains($template, '{count}')) $tokens[] = 'count';
        if (str_contains($template, '{query}')) $tokens[] = 'query';
        return $tokens ?: null;
    }

    /** @return array<int, string> */
    private function sortedKeys(array $value): array
    {
        $keys = array_keys($value);
        sort($keys);
        return $keys;
    }

    private function finiteItems(array $evidence): bool
    {
        $keys = array();
        foreach ($evidence['items'] as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || '' === $item['key'] || isset($keys[$item['key']])
                || !is_string($item['text'] ?? null) || '' === $this->normalize($item['text']) || $item['text'] !== $this->normalize($item['text'])
                || !is_string($item['html'] ?? null) || !is_array($item['categories'] ?? null) || array() === $item['categories']) return false;
            foreach ($item['categories'] as $category) if (!is_int($category) || !isset($evidence['categories'][$category])) return false;
            $keys[$item['key']] = $item['categories'];
        }
        return count($keys) === count($evidence['items']);
    }

    private function finiteCategories(array $evidence): bool
    {
        foreach ($evidence['categories'] as $index => $category) {
            if (!is_array($category) || $index !== ($category['index'] ?? null) || !is_string($category['selector'] ?? null)
                || !is_string($category['label'] ?? null) || !is_string($category['activeHtml'] ?? null) || !is_string($category['inactiveHtml'] ?? null)) return false;
        }
        return true;
    }

    private function finiteCategoryLists(array $evidence, array $lists): bool
    {
        if (count($lists) !== count($evidence['categories'])) return false;
        foreach ($lists as $index => $keys) {
            if (!is_array($keys) || count($keys) !== count(array_unique($keys))) return false;
            $expected = array();
            foreach ($evidence['items'] as $item) if (in_array($index, $item['categories'], true)) $expected[] = $item['key'];
            $actual = $keys;
            sort($expected);
            sort($actual);
            if ($expected !== $actual) return false;
        }
        return true;
    }

    private function finiteGlobalProbes(array $evidence, array $global, array $order): bool
    {
        $sawUniverse = false;
        foreach ($global as $probe) {
            if (!is_array($probe) || !is_string($probe['query'] ?? null) || !is_array($probe['keys'] ?? null)) return false;
            if ($this->filteredKeys($evidence['items'], $probe['query']) !== $probe['keys']) return false;
            if ($probe['query'] === $order['query'] && $probe['keys'] === $order['keys']) $sawUniverse = true;
        }
        return $sawUniverse;
    }

    private function finiteCategoryProbes(array $evidence, array $categories, array $lists): bool
    {
        if (count($categories) !== count($lists) || count($evidence['probes']) !== count($lists)) return false;
        $seen = array();
        foreach ($categories as $probe) {
            if (!is_array($probe) || !is_int($probe['category'] ?? null) || !isset($lists[$probe['category']]) || isset($seen[$probe['category']])
                || !is_array($probe['keys'] ?? null) || $probe['keys'] !== $lists[$probe['category']]) return false;
            $seen[$probe['category']] = true;
        }
        foreach ($evidence['probes'] as $probe) {
            if (!is_array($probe) || '' !== ($probe['query'] ?? null) || !is_int($probe['category'] ?? null) || !isset($lists[$probe['category']])
                || !is_array($probe['keys'] ?? null) || $probe['keys'] !== $lists[$probe['category']]) return false;
        }
        return count($seen) === count($lists);
    }

    private function filteredKeys(array $items, string $query): array
    {
        $needle = mb_strtolower($query);
        $keys = array();
        foreach ($items as $item) if (str_contains(mb_strtolower($item['text']), $needle)) $keys[] = $item['key'];
        return $keys;
    }

    private function answersState(array $items): string
    {
        foreach ($items as $item) if ($this->disclosureLabel((string) $item['html']) === mb_strtolower($item['text'])) return 'pending-disclosure-integration';
        return 'observed';
    }

    private function answerOnlyState(array $items, string $answers): string
    {
        if ('observed' !== $answers) return 'pending-disclosure-integration';
        $tokens = array();
        foreach ($items as $item) {
            preg_match_all('/[\p{L}]{5,}/u', mb_strtolower($item['text']), $matches);
            foreach ($matches[0] as $token) $tokens[$token] = true;
        }
        foreach (array_keys($tokens) as $token) {
            $count = 0;
            foreach ($items as $item) if (str_contains(mb_strtolower($item['text']), $token)) $count++;
            if ($count < 1 || $count >= count($items)) continue;
            foreach ($items as $item) {
                if (str_contains(mb_strtolower($item['text']), $token) && !str_contains($this->disclosureLabel((string) $item['html']), $token)) return 'verified';
            }
        }
        return 'pending-disclosure-integration';
    }

    private function disclosureLabel(string $html): string
    {
        $document = HtmlSerialization::parseDocument($html);
        foreach (array('button', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag) {
            $node = $document->getElementsByTagName($tag)->item(0);
            if ($node instanceof DOMElement) return mb_strtolower($this->normalize($node->textContent ?? ''));
        }
        foreach ($document->getElementsByTagName('*') as $node) {
            if ($node instanceof DOMElement && 'button' === strtolower($node->getAttribute('role'))) return mb_strtolower($this->normalize($node->textContent ?? ''));
        }
        return '';
    }

    private function sharedOrderQuery(array $texts): ?string
    {
        if (count($texts) < 2) return null;
        $normalized = array_map(static fn (string $text): string => mb_strtolower($text), $texts);
        $characters = preg_split('//u', $normalized[0], -1, PREG_SPLIT_NO_EMPTY) ?: array();
        $seen = array();
        $shared = array();
        foreach ($characters as $character) {
            if (isset($seen[$character]) || '' === trim($character)) continue;
            $seen[$character] = true;
            foreach ($normalized as $text) if (!str_contains($text, $character)) continue 2;
            $shared[] = $character;
        }
        foreach ($shared as $character) if (1 === preg_match('/\p{L}/u', $character)) return $character;
        return $shared[0] ?? null;
    }

    private function isOrderedSubsequence(array $order, array $subset): bool
    {
        $index = 0;
        $total = count($subset);
        foreach ($order as $key) {
            if ($index < $total && $key === $subset[$index]) $index++;
            if ($index === $total) return true;
        }
        return $index === $total;
    }

    private function hasResource(string $html): bool
    {
        return 1 === preg_match('/<(?:img|video|audio|source|iframe|embed|object|picture)\b/i', $html)
            || 1 === preg_match('/\s(?:src|srcset|poster)\s*=\s*["\'](?!data:|#)/i', $html)
            || 1 === preg_match('/url\s*\(\s*[\'"]?(?!data:)/i', $html);
    }

    private function annotateAvailable(DOMDocument $document, array $evidence, string $path): int
    {
        $copies = $this->portableCopies($document, $evidence);
        if ($copies) {
            $added = 0;
            foreach ($copies as $copy) if ($this->annotate($document, $evidence, $path, $copy)) ++$added;
            return $added;
        }
        return $this->annotate($document, $evidence, $path) ? 1 : 0;
    }

    private function portableCopies(DOMDocument $document, array $evidence): array
    {
        $targets = array();
        foreach ($document->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || !$node->hasAttribute(CaptureEvidence::COLLECTION)) continue;
            $id = $node->getAttribute(CaptureEvidence::COLLECTION);
            if (1 !== preg_match('/^[0-9]{1,4}$/', $id) || isset($targets[$id])) return array();
            $targets[$id] = $node;
        }
        $copies = array();
        foreach ($targets as $id => $target) {
            $id = (string) $id;
            $field = $this->marked($document, CaptureEvidence::COLLECTION_FIELD, $id);
            if (!$field || 'input' !== strtolower($field->tagName)) continue;
            $controls = array();
            foreach ($evidence['categories'] as $index => $category) {
                $control = $this->marked($document, CaptureEvidence::COLLECTION_CATEGORY_CONTROL, $id, $index);
                if (!$control || !$this->isChoiceControl($control)) continue 2;
                $controls[] = $control;
            }
            if (!$this->portableItemsMatch($target, $evidence)) continue;
            $copies[] = array('id' => $id, 'field' => $field, 'target' => $target, 'controls' => $controls);
        }
        return $copies;
    }

    private function marked(DOMDocument $document, string $attribute, string $id, ?int $index = null): ?DOMElement
    {
        $found = null;
        foreach ($document->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || $node->getAttribute($attribute) !== $id) continue;
            if (null !== $index && (string) $index !== $node->getAttribute(CaptureEvidence::COLLECTION_INDEX)) continue;
            if ($found) return null;
            $found = $node;
        }
        return $found;
    }

    private function portableItemsMatch(DOMElement $target, array $evidence): bool
    {
        $found = array();
        foreach ($target->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || !$node->hasAttribute(CaptureEvidence::COLLECTION_ITEM)) continue;
            $key = $node->getAttribute(CaptureEvidence::COLLECTION_ITEM);
            if (isset($found[$key])) return false;
            $members = json_decode($node->getAttribute(CaptureEvidence::COLLECTION_MEMBERS), true);
            $found[$key] = $members;
        }
        foreach ($evidence['items'] as $item) {
            if (!isset($found[$item['key']]) || $found[$item['key']] !== $item['categories']) return false;
        }
        return count($found) === count($evidence['items']);
    }

    private function isChoiceControl(DOMElement $element): bool
    {
        $role = strtolower($element->getAttribute('role'));
        return 'button' === strtolower($element->tagName) || in_array($role, array('button', 'tab'), true);
    }

    private function annotate(DOMDocument $document, array $evidence, string $path, ?array $resolved = null): bool
    {
        $copyId = is_array($resolved) ? (string) ($resolved['id'] ?? '') : '';
        $field = $resolved['field'] ?? $this->one($document, $evidence['field']['selector'] ?? '');
        $target = $resolved['target'] ?? $this->one($document, $evidence['target']['selector'] ?? '');
        if (!$field || !$target || 'input' !== strtolower($field->tagName) || str_contains($field->getAttribute('style'), '!important')) return false;
        $controls = array();
        $states = array();
        foreach ($evidence['categories'] as $index => $category) {
            $control = is_array($resolved) ? ($resolved['controls'][$index] ?? null) : $this->one($document, $category['selector']);
            $active = null === $resolved ? $this->buttonAttributes($category['activeHtml']) : $this->controlAttributes($category['activeHtml']);
            $inactive = null === $resolved ? $this->buttonAttributes($category['inactiveHtml']) : $this->controlAttributes($category['inactiveHtml']);
            if (!$control || (null === $resolved && 'button' !== strtolower($control->tagName)) || (null !== $resolved && !$this->isChoiceControl($control)) || null === $active || null === $inactive) return false;
            if (str_contains($active['style'], '!important') || str_contains($inactive['style'], '!important')) return false;
            $controls[] = $control;
            $states[] = array('active' => $active, 'inactive' => $inactive);
        }
        $root = $target->parentNode;
        while ($root instanceof DOMElement && !$this->containsAll($root, array_merge(array($field, $target), $controls))) $root = $root->parentNode;
        if (!$root instanceof DOMElement || !in_array(strtolower($root->tagName), array('div', 'section', 'main', 'article'), true)
            || $root->hasAttribute('data-blocks-engine-collection-root') || str_contains($root->getAttribute('style'), '!important')) return false;
        $finite = is_array($evidence['finiteBootstrap'] ?? null);
        $container = $finite ? $this->itemContainer($target, $evidence['itemDepth'] ?? 0) : $target;
        if (null !== $resolved) {
            $container = $target;
            $marked = array();
            foreach ($target->getElementsByTagName('*') as $node) {
                if ($node instanceof DOMElement && $node->hasAttribute(CaptureEvidence::COLLECTION_ITEM)) $marked[$node->getAttribute(CaptureEvidence::COLLECTION_ITEM)] = $node;
            }
            $items = array();
            foreach ($evidence['items'] as $item) {
                if (!isset($marked[$item['key']])) return false;
                $items[] = $marked[$item['key']];
            }
        } else {
            if (!$container instanceof DOMElement) return false;
            $items = array_values(array_filter(iterator_to_array($container->childNodes), static fn ($node): bool => $node instanceof DOMElement && !$node->hasAttribute(CaptureEvidence::COLLECTION_EMPTY)));
        }
        if (!$container instanceof DOMElement) return false;
        if ($finite && null === $resolved) {
            $items = $this->finiteNodes($document, $container, $items, $evidence['items']);
            if (null === $items) return false;
        } elseif (count($items) !== count($evidence['items'])) {
            return false;
        } else {
            foreach ($items as $index => $node) {
                if ($this->text($node) !== $evidence['items'][$index]['text']) return false;
                if ($node->hasAttribute(CaptureEvidence::COLLECTION_ITEM) && $node->getAttribute(CaptureEvidence::COLLECTION_ITEM) !== $evidence['items'][$index]['key']) return false;
            }
        }
        if ($finite && !$this->collectChoices($document, $root, $controls, $field, $target)) return false;
        $identity = substr(hash('sha256', $path . "\n" . $evidence['target']['selector'] . ('' === $copyId ? '' : "\n" . $copyId)), 0, 16);
        $members = array();
        $markerByKey = array();
        foreach ($items as $index => $node) {
            $marker = 'blocks-engine-collection-item-' . $identity . '-' . $index;
            $node->setAttribute('class', SourceDom::mergeClassNames($node->getAttribute('class'), $marker));
            $node->setAttribute('data-blocks-engine-collection-item-marker', $marker);
            $members[] = array('marker' => $marker, 'categories' => $evidence['items'][$index]['categories']);
            $markerByKey[$evidence['items'][$index]['key']] = $marker;
        }
        $payload = array('items' => $members, 'initialCategory' => $evidence['initialCategory'], 'mode' => $finite ? 'category-or-global-search' : 'category-and-query', 'order' => array(), 'categoryOrders' => array());
        if ($finite) {
            $payload['order'] = array_column($members, 'marker');
            foreach ($evidence['finiteBootstrap']['order']['categoryKeys'] as $keys) {
                $row = array();
                foreach ($keys as $key) $row[] = $markerByKey[$key];
                $payload['categoryOrders'][] = $row;
            }
        }
        $root->setAttribute('data-blocks-engine-collection-root', json_encode($payload, JSON_THROW_ON_ERROR));
        $target->setAttribute('data-blocks-engine-collection-target', $identity);
        $field->setAttribute('data-blocks-engine-collection-field', 'true');
        foreach ($controls as $index => $control) {
            $control->setAttribute('data-blocks-engine-collection-choice', json_encode(array_merge(array('index' => $index, 'initial' => $index === $evidence['initialCategory']), $states[$index]), JSON_THROW_ON_ERROR));
        }
        $empty = null;
        foreach ($root->getElementsByTagName('*') as $node) {
            if ($node instanceof DOMElement && $node->hasAttribute(CaptureEvidence::COLLECTION_EMPTY)) {
                if ($empty) return false;
                $empty = $node;
            }
        }
        if (!$empty) {
            $empty = $document->createElement('div');
            $fragment = HtmlSerialization::parseDocument('<div>' . $evidence['emptyHtml'] . '</div>');
            $body = $fragment->getElementsByTagName('body')->item(0);
            $container = $body?->firstChild;
            if ($container) foreach (iterator_to_array($container->childNodes) as $node) $empty->appendChild($document->importNode($node, true));
            if ('after' === ($evidence['emptyPlacement'] ?? 'inside')) $target->parentNode?->insertBefore($empty, $target->nextSibling);
            else $target->appendChild($empty);
        }
        $empty->setAttribute('data-blocks-engine-collection-empty', 'true');
        $empty->removeAttribute('hidden');
        $this->bindZeroCountStatus($empty, $evidence);
        return $this->projectStatus($document, $root, $target, $evidence, $copyId);
    }

    private function bindZeroCountStatus(DOMElement $empty, array $evidence): void
    {
        $nodes = $evidence['finiteBootstrap']['status']['nodes'] ?? null;
        if (!is_array($nodes)) return;
        $countNode = null;
        foreach ($nodes as $node) {
            if (!is_array($node) || !in_array('count', $node['binds'] ?? array(), true) || true !== ($node['hidesAtZero'] ?? null)) continue;
            $countNode = $node;
            break;
        }
        if (!is_array($countNode) || !is_string($countNode['template'] ?? null) || str_contains($countNode['template'], '{query}')) return;
        $zero = str_replace('{count}', '0', $countNode['template']);
        $source = $this->importStatusNode(HtmlSerialization::parseDocument('<div></div>'), (string) ($countNode['html'] ?? ''));
        foreach ($empty->childNodes as $child) {
            if (!$child instanceof DOMElement || $this->text($child) !== $zero || !$this->sameStatusIdentity($child, $source)) continue;
            $child->setAttribute('data-blocks-engine-collection-status', 'true');
            $child->setAttribute(CaptureEvidence::STATUS_TEMPLATE, $countNode['template']);
            $child->setAttribute('data-blocks-engine-status-bound', 'empty');
            return;
        }
    }

    private function sameStatusIdentity(DOMElement $candidate, ?DOMElement $source): bool
    {
        if (!$source instanceof DOMElement) return false;
        foreach (array('role', 'aria-live', 'aria-atomic', 'class') as $name) {
            if ($candidate->getAttribute($name) !== $source->getAttribute($name)) return false;
        }
        return strtolower($candidate->tagName) === strtolower($source->tagName);
    }

    private function projectStatus(DOMDocument $document, DOMElement $root, DOMElement $target, array $evidence, string $copyId): bool
    {
        $status = $evidence['finiteBootstrap']['status'] ?? null;
        if (!is_array($status)) return true;
        $existing = $this->existingStatus($document, $root, $copyId);
        if ($existing) {
            if (count($existing) !== count($status['nodes'])) return false;
            foreach ($existing as $index => $element) if (!$this->markNativeStatus($element, $status['nodes'][$index])) return false;
            return true;
        }
        $after = array();
        foreach ($status['nodes'] as $node) {
            $imported = $this->importStatusNode($document, $node['html']);
            if (!$imported || !$this->markNativeStatus($imported, $node)) return false;
            if ('before-items' === $node['placement']) {
                if (!$target->parentNode) return false;
                $target->parentNode->insertBefore($imported, $target);
            } else {
                $after[] = $imported;
            }
        }
        $cursor = $target->nextSibling;
        foreach ($after as $imported) {
            if (!$target->parentNode) return false;
            $target->parentNode->insertBefore($imported, $cursor);
            $cursor = $imported->nextSibling;
        }
        return $this->containsAll($root, $this->nativeStatusNodes($root));
    }

    /** @return array<int, DOMElement> */
    private function existingStatus(DOMDocument $document, DOMElement $root, string $copyId): array
    {
        if (!preg_match('/^[0-9]{1,4}$/', $copyId)) return array();
        $found = array();
        foreach ($document->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || $node->getAttribute(CaptureEvidence::COLLECTION_STATUS) !== $copyId || !$this->containsAll($root, array($node))) continue;
            $found[] = $node;
        }
        return $found;
    }

    /** @param array<string, mixed> $node */
    private function markNativeStatus(DOMElement $element, array $node): bool
    {
        if ($this->text($element) !== $node['template'] || $this->unsafeStatus($element) || 1 !== $this->markStatusTemplates($element)) return false;
        if ($this->statusTemplateValue($element) !== $node['template']) return false;
        $element->setAttribute('data-blocks-engine-collection-status', 'true');
        $element->setAttribute('hidden', 'hidden');
        $element->setAttribute('data-blocks-engine-status-hide-zero', 'true');
        return true;
    }

    private function markStatusTemplates(DOMElement $element): int
    {
        $count = 0;
        $own = '';
        foreach ($element->childNodes as $child) if (XML_TEXT_NODE === $child->nodeType) $own .= $child->textContent;
        $own = $this->normalize($own);
        if (str_contains($own, '{count}') || str_contains($own, '{query}')) {
            $element->setAttribute(CaptureEvidence::STATUS_TEMPLATE, $own);
            $count++;
        }
        foreach ($element->childNodes as $child) if ($child instanceof DOMElement) $count += $this->markStatusTemplates($child);
        return $count;
    }

    private function statusTemplateValue(DOMElement $element): ?string
    {
        $found = null;
        $walk = static function (DOMElement $node) use (&$walk, &$found): void {
            if ($node->hasAttribute(CaptureEvidence::STATUS_TEMPLATE)) $found = $node->getAttribute(CaptureEvidence::STATUS_TEMPLATE);
            foreach ($node->childNodes as $child) if ($child instanceof DOMElement) $walk($child);
        };
        $walk($element);
        return is_string($found) ? $found : null;
    }

    private function unsafeStatus(DOMElement $element): bool
    {
        $walk = function (DOMElement $node) use (&$walk): bool {
            if (!in_array(strtolower($node->tagName), array('div', 'span', 'p', 'output'), true)) return true;
            if ($this->hasResource($node->ownerDocument?->saveHTML($node) ?: '')) return true;
            foreach ($node->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->name);
                if (str_starts_with($name, 'on') || str_contains(strtolower($attribute->value), 'javascript:')) return true;
                if (!in_array($name, array('class', 'id', 'style', 'role', 'aria-live', 'aria-atomic', 'aria-hidden', 'data-hook', CaptureEvidence::STATUS_TEMPLATE, CaptureEvidence::COLLECTION_STATUS, CaptureEvidence::STATUS_HIDE_ZERO, 'data-blocks-engine-collection-status', 'data-blocks-engine-status-hide-zero', 'hidden'), true)) return true;
                if ('aria-hidden' === $name && !in_array($attribute->value, array('true', 'false'), true)) return true;
                if ('data-hook' === $name && 1 !== preg_match('/^[A-Za-z0-9_-]{1,80}$/', $attribute->value)) return true;
                if ('style' === $name && (str_contains($attribute->value, '!important') || $this->hasResource($attribute->value))) return true;
                if (str_contains($attribute->value, '<')) return true;
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $walk($child)) return true;
                if (!$child instanceof DOMElement && !$child instanceof DOMText) return true;
            }
            return false;
        };
        return $walk($element);
    }

    private function importStatusNode(DOMDocument $document, string $html): ?DOMElement
    {
        $fragment = HtmlSerialization::parseDocument('<div>' . $html . '</div>');
        $body = $fragment->getElementsByTagName('body')->item(0);
        $holder = $body?->firstChild;
        if (!$holder instanceof DOMElement) return null;
        $elements = array();
        foreach ($holder->childNodes as $node) {
            if ($node instanceof DOMText && '' === trim($node->textContent ?? '')) continue;
            if (!$node instanceof DOMElement) return null;
            $elements[] = $node;
        }
        if (1 !== count($elements)) return null;
        $imported = $document->importNode($elements[0], true);
        return $imported instanceof DOMElement ? $imported : null;
    }

    /** @return array<int, DOMElement> */
    private function nativeStatusNodes(DOMElement $root): array
    {
        $found = array();
        foreach ($root->getElementsByTagName('*') as $node) {
            if ($node instanceof DOMElement && 'true' === $node->getAttribute('data-blocks-engine-collection-status')) $found[] = $node;
        }
        return $found;
    }

    private function itemContainer(DOMElement $target, int $depth): ?DOMElement
    {
        $node = $target;
        for ($step = 0; $step < $depth; $step++) {
            $children = array_values(array_filter(iterator_to_array($node->childNodes), static fn ($child): bool => $child instanceof DOMElement));
            if (1 !== count($children)) return null;
            $node = $children[0];
        }
        return $node;
    }

    private function finiteNodes(DOMDocument $document, DOMElement $container, array $nodes, array $items): ?array
    {
        $used = array();
        $byKey = array();
        foreach ($nodes as $node) {
            if ($this->hasResource($node->ownerDocument?->saveHTML($node) ?: '')) return null;
            $text = $this->text($node);
            $match = null;
            foreach ($items as $item) {
                if (isset($used[$item['key']]) || $item['text'] !== $text) continue;
                if (null !== $match) return null;
                $match = $item;
            }
            if (null === $match) return null;
            $used[$match['key']] = $node;
            $byKey[$match['key']] = $node;
        }
        foreach ($items as $item) {
            if (isset($byKey[$item['key']])) continue;
            if ($this->hasResource((string) $item['html'])) return null;
            $imported = $this->importItem($document, (string) $item['html']);
            if (!$imported instanceof DOMElement || $this->text($imported) !== $item['text'] || $this->hasResource($imported->ownerDocument?->saveHTML($imported) ?: '')) return null;
            $container->appendChild($imported);
            $byKey[$item['key']] = $imported;
        }
        if (count($byKey) !== count($items)) return null;
        $ordered = array();
        foreach ($items as $item) {
            $node = $byKey[$item['key']] ?? null;
            if (!$node instanceof DOMElement || !$node->parentNode?->isSameNode($container)) return null;
            $container->appendChild($node);
            $ordered[] = $node;
        }
        return $ordered;
    }

    private function importItem(DOMDocument $document, string $html): ?DOMElement
    {
        $fragment = HtmlSerialization::parseDocument('<div>' . $html . '</div>');
        $body = $fragment->getElementsByTagName('body')->item(0);
        $holder = $body?->firstChild;
        if (!$holder instanceof DOMElement) return null;
        foreach ($holder->childNodes as $node) {
            if ($node instanceof DOMElement) return $document->importNode($node, true);
        }
        return null;
    }

    private function collectChoices(DOMDocument $document, DOMElement $root, array $controls, DOMElement $field, DOMElement $target): bool
    {
        $parent = $controls[0]->parentNode ?? null;
        $siblings = $parent instanceof DOMElement;
        foreach ($controls as $control) $siblings = $siblings && $control->parentNode instanceof DOMElement && $control->parentNode->isSameNode($parent);
        $wrapper = $siblings && $parent instanceof DOMElement && !$this->containsAll($parent, array($field)) && !$this->containsAll($parent, array($target)) ? $parent : null;
        if (!$wrapper instanceof DOMElement) {
            $wrapper = $document->createElement('div');
            $controls[0]->parentNode?->insertBefore($wrapper, $controls[0]);
            foreach ($controls as $control) $wrapper->appendChild($control);
        }
        if ($this->containsAll($wrapper, array($field)) || $this->containsAll($wrapper, array($target)) || !$this->containsAll($root, array($wrapper))) return false;
        $wrapper->setAttribute('data-blocks-engine-collection-choices', 'true');
        return true;
    }

    private function buttonAttributes(string $html): ?array
    {
        $document = HtmlSerialization::parseDocument($html);
        $buttons = $document->getElementsByTagName('button');
        if (1 !== $buttons->length) return null;
        return $this->controlState($buttons->item(0));
    }

    private function controlAttributes(string $html): ?array
    {
        $document = HtmlSerialization::parseDocument($html);
        $body = $document->getElementsByTagName('body')->item(0);
        $element = null;
        if ($body) foreach ($body->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if ($element) return null;
            $element = $child;
        }
        return $element && $this->isChoiceControl($element) ? $this->controlState($element) : null;
    }

    private function controlState(DOMElement $element): array
    {
        $state = array('className' => $element->getAttribute('class'), 'style' => $element->getAttribute('style'), 'selected' => $element->hasAttribute('aria-selected') ? $element->getAttribute('aria-selected') : null, 'dataState' => $element->hasAttribute('data-state') ? $element->getAttribute('data-state') : null);
        $role = SourceDom::role($element);
        if (in_array($role, array('tab', 'button'), true)) $state['role'] = $role;
        if (preg_match('/^-?[0-9]{1,4}$/', trim($element->getAttribute('tabindex')))) $state['tabIndex'] = (int) $element->getAttribute('tabindex');
        return $state;
    }

    private function localDisclosuresAreNative(DOMDocument $document): bool
    {
        $found = false;
        foreach ($document->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || 'true' !== strtolower($node->getAttribute(CaptureEvidence::LOCAL_DISCLOSURE))) continue;
            $found = true;
            $item = $node->parentNode;
            while ($item instanceof DOMElement && !$item->hasAttribute('data-blocks-engine-collection-item-marker')) $item = $item->parentNode;
            if (!$item instanceof DOMElement) return false;
        }
        return $found;
    }

    private function containsAll(DOMElement $root, array $nodes): bool
    {
        foreach ($nodes as $node) {
            for ($parent = $node; $parent && !$parent->isSameNode($root); $parent = $parent->parentNode) {}
            if (!$parent) return false;
        }
        return true;
    }

    /** A collection inside a disclosure panel cannot claim its sole toggle. */
    private function isDisclosureMembership(DOMDocument $document, array $component, array $components): bool
    {
        $controls = $component['collection']['controls'] ?? array();
        if (1 !== count($controls)) return false;
        $selector = $controls[0];
        $trigger = $this->one($document, $selector);
        $target = $this->one($document, $component['selector'] ?? '');
        if (!$trigger || !$target) return false;
        $panelId = trim($trigger->getAttribute('aria-controls'));
        if ('' === $panelId) return false;
        $panel = $document->getElementById($panelId);
        if (!$panel || !$this->containsAll($panel, array($target))) return false;
        foreach ($components as $disclosure) {
            if ('disclosure' !== ($disclosure['kind'] ?? null)
                || !in_array($disclosure['status'] ?? null, array('captured', 'partial'), true)) continue;
            foreach ($disclosure['transitions'] ?? array() as $transition) {
                if ($selector === ($transition['trigger']['selector'] ?? null)
                    && 'click' === ($transition['trigger']['action'] ?? null)) return true;
            }
        }
        return false;
    }

    private function hasBoundedCollectionEvidence(array $component): bool
    {
        $evidence = $component['collection'] ?? null;
        return 'captured' === ($component['status'] ?? null) && 'complete' === ($evidence['coverage'] ?? null)
            && is_array($evidence['members'] ?? null) && count($evidence['members']) > 0 && count($evidence['members']) < 200
            && is_array($evidence['controls'] ?? array()) && count($evidence['controls'] ?? array()) < 24
            && is_array($evidence['states'] ?? array()) && count($evidence['states'] ?? array()) <= 64
            && is_string($component['selector'] ?? null) && strlen((string) json_encode($evidence)) <= 2097152;
    }

    /** Collection probes prove membership, not source pagination or a search predicate. */
    private function materializeCollection(DOMDocument $document, array $component): bool
    {
        $evidence = $component['collection'];
        $target = $this->one($document, $component['selector'] ?? '');
        if (!$target) return false;
        $keys = array_column($evidence['members'], 'key');
        if (count($keys) !== count(array_unique($keys))) return false;
        $controls = $pages = $memberships = array();
        foreach ($evidence['states'] ?? array() as $state) {
            if (preg_match('/-page-([0-9]+)$/', $state['id'] ?? '', $match) && (int) $match[1] >= 19) return false;
        }
        foreach ($evidence['states'] ?? array() as $state) {
            if (!is_array($state['members'] ?? null) || array_diff($state['members'], $keys)) return false;
            $trigger = $state['trigger'] ?? null;
            if (!$trigger) continue;
            $selector = $trigger['selector'] ?? '';
            $node = $this->one($document, $selector);
            if (!$node) return false;
            if (preg_match('/-page-[0-9]+$/', $state['id'] ?? '')) { $pages[$selector] = $node; continue; }
            if ('fill' === ($trigger['action'] ?? null)) { $controls[$selector] = array('node' => $node, 'search' => true); continue; }
            if (!in_array($trigger['action'] ?? '', array('click', 'select'), true)) return false;
            $controls[$selector]['node'] = $node;
            $controls[$selector]['values'][] = array('action' => $trigger['action'], 'value' => $trigger['value'] ?? null, 'keys' => $state['members']);
        }
        $root = $target->parentNode;
        while ($root instanceof DOMElement) {
            foreach (array_merge(array_column($controls, 'node'), array_values($pages)) as $node) {
                for ($ancestor = $node; $ancestor && !$ancestor->isSameNode($root); $ancestor = $ancestor->parentNode) {}
                if (!$ancestor) { $root = $root->parentNode; continue 2; }
            }
            break;
        }
        if (!$root instanceof DOMElement || in_array(strtolower($root->tagName), array('html', 'body'), true)) return false;
        $category = 1;
        $initialCategory = 0;
        $initialMembers = null;
        foreach ($evidence['states'] ?? array() as $state) {
            if (($state['id'] ?? null) === ($component['initial'] ?? 'initial')) $initialMembers = $state['members'];
        }
        $table = $target->parentNode;
        $toggle = count($controls) === 1 ? reset($controls) : null;
        $expansion = 'tbody' === strtolower($target->tagName)
            && $table instanceof DOMElement && 'table' === strtolower($table->tagName)
            && 1 === $root->getElementsByTagName('table')->length
            && 1 === $table->getElementsByTagName('tbody')->length
            && !$pages && array_keys($controls) === ($evidence['controls'] ?? array())
            && isset($toggle['values']) && count($toggle['values']) === 1
            && 'click' === $toggle['values'][0]['action']
            && 'button' === strtolower($toggle['node']->tagName)
            && 'false' === $toggle['node']->getAttribute('aria-expanded')
            && $initialMembers && count($initialMembers) < count($keys)
            && $initialMembers === array_slice($keys, 0, count($initialMembers))
            && $toggle['values'][0]['keys'] === $keys;
        $chosen = $this->capturedChosenButton($controls, $initialMembers);
        foreach ($controls as $control) {
            $node = $control['node'];
            $node->removeAttribute(CaptureEvidence::UNSUPPORTED);
            if ($control['search'] ?? false) { $node->setAttribute('data-blocks-engine-collection-field', 'true'); continue; }
            $isSelect = 'select' === strtolower($node->tagName);
            $selectedValue = $isSelect ? $this->capturedSelectValue($node, $control['values'], $initialMembers) : null;
            $group = $isSelect ? $this->selectChoiceGroup($document, $node) : null;
            foreach ($control['values'] as $value) {
                $button = $node;
                if ('select' === strtolower($node->tagName)) {
                    $button = $document->createElement('button');
                    foreach ($node->getElementsByTagName('option') as $option) if ($option->getAttribute('value') === $value['value']) $button->textContent = $option->textContent;
                    $button->setAttribute('type', 'button');
                    $group->appendChild($button);
                }
                if ($button !== $node && '' === $button->textContent) return false;
                $index = $category++;
                // Only the expansion button has one stable appearance. A filter class can encode selection.
                $state = array(($expansion ? 'className' : 'class') => $button->getAttribute('class'), 'style' => $button->getAttribute('style'));
                if ($expansion) $state['expansion'] = true;
                $initial = 0 === $initialCategory && ($isSelect ? $selectedValue === $value['value'] : $node === $chosen);
                if ($initial) $initialCategory = $index;
                $button->setAttribute('data-blocks-engine-collection-choice', json_encode(array('index' => $index, 'initial' => $initial, 'active' => $state, 'inactive' => $state)));
                // An observed empty/reset value restores the complete captured union.
                $memberships[$index] = '' === $value['value'] ? $keys : $value['keys'];
            }
            if ('select' === strtolower($node->tagName)) $node->parentNode->removeChild($node);
        }
        foreach ($pages as $node) $node->parentNode?->removeChild($node);
        foreach ($evidence['controls'] ?? array() as $selector) {
            if (isset($controls[$selector]) || isset($pages[$selector])) continue;
            $node = $this->one($document, $selector);
            if (!$node || !preg_match('/^(next(?: page)?|previous(?: page)?|prev|load more|show more|older|›|»|→|‹|«|←)$/i', trim($node->textContent))) return false;
            $node->parentNode?->removeChild($node);
        }
        while ($target->firstChild) $target->removeChild($target->firstChild);
        $items = array();
        $identity = substr(hash('sha256', $component['selector']), 0, 16);
        foreach ($evidence['members'] as $offset => $member) {
            if (!is_string($member['html'] ?? null)) return false;
            $fragment = HtmlSerialization::parseDocument($member['html']);
            $body = $fragment->getElementsByTagName('body')->item(0);
            $children = array_values(array_filter(iterator_to_array($body->childNodes), static fn($node) => $node instanceof DOMElement));
            if (1 !== count($children)) return false;
            $node = $document->importNode($children[0], true);
            $marker = 'blocks-engine-collection-item-' . $identity . '-' . $offset;
            $node->setAttribute('class', SourceDom::mergeClassNames($node->getAttribute('class'), $marker));
            $node->setAttribute('data-blocks-engine-collection-item-marker', $marker);
            $node->removeAttribute('hidden');
            $target->appendChild($node);
            $categories = $expansion && $offset >= count($initialMembers) ? array() : array(0);
            foreach ($memberships as $index => $set) if (in_array($member['key'], $set, true)) $categories[] = $index;
            $items[] = array('marker' => $marker, 'categories' => $categories);
        }
        $root->setAttribute('data-blocks-engine-collection-root', json_encode(array('items' => $items, 'initialCategory' => $initialCategory, 'mode' => $expansion ? 'table-expansion' : 'captured-union')));
        if ($expansion) return true;
        $target->setAttribute('data-blocks-engine-collection-target', $identity);
        return true;
    }

    /**
     * The one button the source marks chosen on load. Its click must show the
     * members shown on load: a pressed on/off toggle shows others when clicked.
     */
    private function capturedChosenButton(array $controls, ?array $initialMembers): ?DOMElement
    {
        if (null === $initialMembers) return null;
        $chosen = array();
        foreach ($controls as $control) {
            $node = $control['node'];
            if (($control['search'] ?? false) || 'select' === strtolower($node->tagName)) continue;
            if ('true' === $node->getAttribute('aria-pressed') || 'true' === $node->getAttribute('aria-selected')) $chosen[] = $control;
        }
        if (1 !== count($chosen) || 1 !== count($chosen[0]['values'])) return null;
        $members = $chosen[0]['values'][0]['keys'];
        sort($members);
        sort($initialMembers);
        return $members === $initialMembers ? $chosen[0]['node'] : null;
    }

    /** Prefer captured native selection; an explicitly unselected control keeps the union. */
    private function capturedSelectValue(DOMElement $node, array $values, ?array $initialMembers): ?string
    {
        if ($node->hasAttribute(CaptureEvidence::NATIVE_CONTROL_STATE)) {
            $state = json_decode($node->getAttribute(CaptureEvidence::NATIVE_CONTROL_STATE), true);
            foreach ($node->getElementsByTagName('option') as $index => $option) {
                if (true === ($state['options'][$index]['selected'] ?? false)) return $option->getAttribute('value');
            }
            return null;
        }
        if (null === $initialMembers) return null;
        sort($initialMembers);
        foreach ($values as $value) {
            $members = $value['keys'];
            sort($members);
            if ($members === $initialMembers) return $value['value'];
        }
        return null;
    }

    /** A native label cannot own multiple independently named choice buttons. */
    private function selectChoiceGroup(DOMDocument $document, DOMElement $select): DOMElement
    {
        $label = $select->parentNode;
        while ($label instanceof DOMElement && 'label' !== strtolower($label->tagName)) $label = $label->parentNode;
        $group = $document->createElement('div');
        $group->setAttribute('role', 'group');
        $group->setAttribute('data-blocks-engine-collection-choices', 'true');
        if ($label instanceof DOMElement) {
            $name = $label->cloneNode(true);
            foreach (iterator_to_array($name->getElementsByTagName('select')) as $control) $control->parentNode->removeChild($control);
            foreach ($label->attributes as $attribute) {
                if ('for' !== $attribute->name) $group->setAttribute($attribute->name, $attribute->value);
            }
            $group->setAttribute('role', 'group');
            $group->setAttribute('aria-label', $this->text($name));
            $label->parentNode->replaceChild($group, $label);
            while ($label->firstChild) $group->appendChild($label->firstChild);
        } else {
            $select->parentNode->insertBefore($group, $select);
            foreach ($document->getElementsByTagName('label') as $externalLabel) {
                if ('' !== $select->getAttribute('id') && $externalLabel->getAttribute('for') === $select->getAttribute('id')) {
                    $group->setAttribute('aria-label', $this->text($externalLabel));
                    break;
                }
            }
        }
        return $group;
    }

    private function one(DOMDocument $document, string $selector): ?DOMElement
    {
        if (strlen($selector) > 2048 || '' === $selector) return null;
        $parsed = CssSelectorMatcher::parse($selector);
        $found = null;
        foreach ($document->getElementsByTagName('*') as $node) {
            if (!(CssSelectorMatcher::matches($node, $parsed)['matches'] ?? false)) continue;
            if ($found) return null;
            $found = $node;
        }
        return $found;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function text(\DOMNode $node): string
    {
        $parts = array();
        $walk = static function (\DOMNode $node) use (&$walk, &$parts): void {
            if (XML_TEXT_NODE === $node->nodeType) $parts[] = $node->textContent;
            foreach ($node->childNodes as $child) $walk($child);
        };
        $walk($node);
        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
    }

    private function diagnostic(string $message): array
    {
        return array('code' => 'captured_collection_unproven', 'severity' => 'warning', 'message' => $message);
    }
}
