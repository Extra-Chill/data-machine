<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\CapturedPresentationAttributes;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMDocument;
use DOMElement;

/** Projects verified choice-group transitions into an editable companion marker. */
final class CapturedChoiceGroupProjector
{
    use \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDocumentScopes;

    /** On the native block of a scroll container: the key of the group whose choices scroll it. */
    public const SCROLLER_ATTRIBUTE = 'data-blocks-engine-choice-scroller';

    /**
     * Prefix of the class naming an element outside a group that its choices
     * hide, show or relabel. A source class, not a `blocks-engine-` marker, is
     * kept by every block and native control that can publish the element.
     */
    public const EFFECT_CLASS_PREFIX = 'captured-choice-effect-';

    /** On such an element while its source rests hidden; the theme publishes it as the native `hidden` attribute. */
    public const RESTS_HIDDEN_CLASS = 'captured-choice-rests-hidden';

    private const KIND = 'choice-group';
    private const MAX_GROUPS_PER_PAGE = 8;
    private const MAX_CHOICES = 32;
    private const MAX_STATES = 32;
    private const MAX_STATE_BYTES = 65536;
    private const MAX_GROUP_BYTES = 262144;
    private const MAX_RUNTIME_BYTES = 2097152;
    private const MAX_EFFECTS = 32;
    private const MAX_EFFECT_TEXT_BYTES = 1024;
    private const RUNTIME_CONFIG_START = '(function(){var configs=';
    private const RUNTIME_CONFIG_END = ';function configFor(';
    private const RUNTIME_EMPTY_CONFIG = '[]';

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>, diagnostics:array<int, array<string, mixed>>, projected_count:int}
     */
    public function project(array $files): array
    {
        $result = $this->projectReportFiles($files);
        $result['diagnostics'] = CapturedInteractionReport::mergeDiagnostics(CapturedInteractionReport::diagnostics($files), $result['diagnostics']);
        return $result;
    }

    private function projectReportFiles(array $files): array
    {
        $inline = $this->projectInline($files);
        $report = $this->projectReport($inline['files']);

        return array(
            'files' => $report['files'],
            'diagnostics' => array_merge($inline['diagnostics'], $report['diagnostics']),
            'projected_count' => $inline['projected_count'] + $report['projected_count'],
        );
    }

    /**
     * Projects the producer's inline contract: a group marked with
     * CHOICE_GROUP, its choices marked with CHOICE_INDEX, and one recognized
     * CHOICE_RUNTIME script whose `configs[key].transitions[index]` holds the
     * group's markup after selecting that choice. Capture plumbing is discarded
     * whether projection succeeds or is declined.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>, diagnostics:array<int, array<string, mixed>>, projected_count:int}
     */
    private function projectInline(array $files): array
    {
        $diagnostics = array();
        $projected = 0;
        foreach ($files as $index => $file) {
            $path = ArrayField::string($file, 'path');
            $content = $file['content'] ?? null;
            if (! preg_match('/\.html?$/i', $path) || ! is_string($content) || ! str_contains($content, CaptureEvidence::CHOICE_RUNTIME)) {
                continue;
            }
            $document = HtmlSerialization::parseFragment($content);
            $count = $this->projectInlinePage($document, $path, $diagnostics);
            $this->removeInlineEvidence($document);
            $output = HtmlSerialization::documentHtml($document);
            unset($document);
            if (is_string($output)) {
                $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $output);
                $projected += $count;
            }
        }

        return array('files' => $files, 'diagnostics' => $diagnostics, 'projected_count' => $projected);
    }

    /** @param array<int, array<string, mixed>> $diagnostics */
    private function projectInlinePage(DOMDocument $document, string $sourcePath, array &$diagnostics): int
    {
        $xpath = new \DOMXPath($document);
        $scripts = iterator_to_array($xpath->query('//script[@' . CaptureEvidence::CHOICE_RUNTIME . ']') ?: array());
        $configs = 1 === count($scripts) ? $this->inlineConfigs($scripts[0]) : null;
        $roots = array();
        foreach ($xpath->query('//*[@' . CaptureEvidence::CHOICE_GROUP . ']') ?: array() as $root) {
            if ($root instanceof DOMElement) {
                $roots[$root->getAttribute(CaptureEvidence::CHOICE_GROUP)][] = $root;
            }
        }
        if (null === $configs || array() === $roots) {
            $diagnostics[] = $this->diagnostic('captured_choice_group_invalid', 'warning', 'A captured choice group was omitted because its evidence shape is incomplete.', array('source_path' => $sourcePath));
            return 0;
        }
        if (count($roots) > self::MAX_GROUPS_PER_PAGE) {
            $diagnostics[] = $this->diagnostic('captured_choice_group_limit_exceeded', 'warning', 'A captured interaction page exceeded the choice-group limit.', array('source_path' => $sourcePath));
            return 0;
        }

        $projected = 0;
        foreach ($roots as $key => $regions) {
            $config = ctype_digit((string) $key) ? ($configs[(int) $key] ?? null) : null;
            $transitions = is_array($config) && is_array($config['transitions'] ?? null) ? $config['transitions'] : array();
            $groups = $this->groupedGroups($this->inlineStates($regions[0], $transitions, $config['scrollChildren'] ?? null), $sourcePath, $diagnostics);
            $count = 1 === count($groups) ? $this->projectGroup(reset($groups), $regions, $sourcePath, $diagnostics) : 0;
            if (0 === $count) {
                return 0;
            }
            $projected += $count;
        }

        return $projected;
    }

    /**
     * Marks the scroll containers a region's choices move and names them for
     * the runtime: their key and, per choice, the element child it scrolls to.
     * The containers stay native.
     *
     * @return array{key:string, children:list<int>}|null
     */
    private function markScrollers(DOMElement $region, mixed $children, int $choiceCount): ?array
    {
        $key = $region->getAttribute(CaptureEvidence::CHOICE_GROUP);
        if ('' === $key || ! is_array($children) || ! array_is_list($children) || count($children) !== $choiceCount) return null;
        foreach ($children as $child) if (! is_int($child) || $child < 0) return null;
        $scrollers = array_filter(
            iterator_to_array((new \DOMXPath($region->ownerDocument))->query('//*[@' . CaptureEvidence::CHOICE_SCROLLER . ']') ?: array()),
            static fn(mixed $node): bool => $node instanceof DOMElement && $key === $node->getAttribute(CaptureEvidence::CHOICE_SCROLLER)
        );
        foreach ($scrollers as $scroller) if ($scroller->childElementCount <= max($children)) return null;
        foreach ($scrollers as $scroller) $scroller->setAttribute(self::SCROLLER_ATTRIBUTE, $key);

        return array() === $scrollers ? null : array('key' => $key, 'children' => $children);
    }

    /**
     * Marks the elements outside a group that its choices hide, show or
     * relabel, and lists them for the runtime. Each viewport's copy of the
     * group has its own copy of every element: both share the element's class.
     *
     * @param array<int, DOMElement> $regions
     * @return list<array{class:string, hidden?:list<bool>, text?:list<string>, rest?:string}>
     */
    private function markEffects(array $regions, int $choiceCount): array
    {
        $key = $regions[0]->getAttribute(CaptureEvidence::CHOICE_GROUP);
        if (! ctype_digit($key)) return array();
        $elements = array();
        $effects = array();
        foreach ((new \DOMXPath($regions[0]->ownerDocument))->query('//*[@' . CaptureEvidence::CHOICE_EFFECT . ']') ?: array() as $element) {
            $effect = $element instanceof DOMElement ? json_decode($element->getAttribute(CaptureEvidence::CHOICE_EFFECT), true) : null;
            if (! is_array($effect) || $key !== (string) (is_scalar($effect['group'] ?? null) ? $effect['group'] : '')) continue;
            $element->removeAttribute(CaptureEvidence::CHOICE_EFFECT);
            $elements[] = $element;
            $effects[] = array_filter(array(
                'hidden' => $this->effectValues($effect['hidden'] ?? null, $choiceCount, 'is_bool'),
                'text' => $this->effectValues($effect['text'] ?? null, $choiceCount, static fn(mixed $text): bool => is_string($text) && strlen($text) <= self::MAX_EFFECT_TEXT_BYTES),
            ));
        }
        $perCopy = intdiv(count($elements), count($regions));
        if (0 === $perCopy || $perCopy > self::MAX_EFFECTS || $effects !== array_merge(...array_fill(0, count($regions), array_slice($effects, 0, $perCopy)))) return array();

        $result = array();
        foreach ($elements as $index => $element) {
            $effect = $effects[$index];
            if (array() === $effect) continue;
            $class = self::EFFECT_CLASS_PREFIX . $key . '-' . ($index % $perCopy);
            $element->setAttribute('class', trim($element->getAttribute('class') . ' ' . $class . ($element->hasAttribute('hidden') ? ' ' . self::RESTS_HIDDEN_CLASS : '')));
            if (isset($effect['text'])) $effect['rest'] = trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
            $result[$index % $perCopy] ??= array('class' => $class) + $effect;
        }

        return array_values($result);
    }

    /** @return array<int, mixed>|null One valid value per choice, or null. */
    private function effectValues(mixed $values, int $choiceCount, callable $valid): ?array
    {
        return is_array($values) && array_is_list($values) && $choiceCount === count($values) && $values === array_filter($values, $valid) ? $values : null;
    }

    /**
     * Whether an element's choices, once projected, write `hidden` after load.
     */
    public static function writesHidden(DOMElement $element): bool
    {
        return $element->hasAttribute('hidden') && str_contains($element->getAttribute('class'), self::EFFECT_CLASS_PREFIX);
    }

    /** Capture evidence is never retained as fallback site behavior. */
    private function removeInlineEvidence(DOMDocument $document): void
    {
        $xpath = new \DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//script[@' . CaptureEvidence::CHOICE_RUNTIME . ']') ?: array()) as $script) {
            $script->parentNode?->removeChild($script);
        }
        foreach (iterator_to_array($xpath->query('//*[@' . CaptureEvidence::CHOICE_GROUP . ' or @' . CaptureEvidence::CHOICE_INDEX . ' or @' . CaptureEvidence::CHOICE_SCROLLER . ' or @' . CaptureEvidence::CHOICE_EFFECT . ']') ?: array()) as $element) {
            if ($element instanceof DOMElement) {
                $element->removeAttribute(CaptureEvidence::CHOICE_GROUP);
                $element->removeAttribute(CaptureEvidence::CHOICE_INDEX);
                $element->removeAttribute(CaptureEvidence::CHOICE_SCROLLER);
                $element->removeAttribute(CaptureEvidence::CHOICE_EFFECT);
            }
        }
    }

    /**
     * Reads the config list from a choice runtime whose body, with an empty
     * config list in its place, is the published runtime.
     *
     * @return array<int, mixed>|null
     */
    private function inlineConfigs(DOMElement $script): ?array
    {
        $body = trim($script->textContent ?? '');
        $split = strrpos($body, self::RUNTIME_CONFIG_END);
        if (strlen($body) > self::MAX_RUNTIME_BYTES || ! str_starts_with($body, self::RUNTIME_CONFIG_START) || false === $split
            || CaptureEvidence::CHOICE_RUNTIME_SHA256 !== hash('sha256', self::RUNTIME_CONFIG_START . self::RUNTIME_EMPTY_CONFIG . substr($body, $split))) {
            return null;
        }
        $configs = json_decode(substr($body, strlen(self::RUNTIME_CONFIG_START), $split - strlen(self::RUNTIME_CONFIG_START)), true);

        return is_array($configs) && array_is_list($configs) ? $configs : null;
    }

    /**
     * Restates one inline group as report-shaped choice-group states, so it is
     * validated by the same bounds and sanitization as the report.
     *
     * @param array<mixed> $transitions
     * @return array<int, array<string, mixed>>
     */
    private function inlineStates(DOMElement $root, array $transitions, mixed $scrollChildren): array
    {
        $marked = array();
        foreach ((new \DOMXPath($root->ownerDocument))->query('.//*[@' . CaptureEvidence::CHOICE_INDEX . ']', $root) ?: array() as $node) {
            if ($node instanceof DOMElement) {
                $marked[$node->getAttribute(CaptureEvidence::CHOICE_INDEX)] = $node;
            }
        }
        ksort($marked);
        $choices = array();
        foreach ($marked as $index => $node) {
            $choices[] = array(
                'index' => ctype_digit((string) $index) ? (int) $index : -1,
                'selector' => SourceDom::elementSelector($node),
                'tag' => strtolower($node->tagName),
                'id' => $node->getAttribute('id'),
                'role' => $node->getAttribute('role'),
                'label' => $node->hasAttribute('aria-label') ? $node->getAttribute('aria-label') : (string) preg_replace('/\s+/', ' ', $node->textContent),
                'value' => $node->hasAttribute('value') ? $node->getAttribute('value') : null,
            );
        }
        $group = array(
            'selector' => SourceDom::elementSelector($root),
            'tag' => $root->tagName,
            'id' => $root->getAttribute('id'),
            'label' => $root->getAttribute('aria-label'),
        );
        $states = array();
        foreach ($transitions as $selectedIndex => $html) {
            $states[] = array(
                'status' => 'captured',
                'kind' => self::KIND,
                'choiceGroup' => array(
                    'group' => $group,
                    'choices' => $choices,
                    'transition' => array(
                        'selectedIndex' => ctype_digit((string) $selectedIndex) ? (int) $selectedIndex : -1,
                        'selected' => array_fill(0, count($choices), null),
                        'html' => is_string($html) ? $html : '',
                        'htmlBytes' => is_string($html) ? strlen($html) : -1,
                    ),
                    // The producer inlines only replayable, verified, complete groups.
                    'replay' => 'activation-determined',
                    'restoration' => 'verified',
                    'coverage' => 'complete',
                    'scroller' => array('children' => $scrollChildren),
                ),
            );
        }

        return $states;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>, diagnostics:array<int, array<string, mixed>>, projected_count:int}
     */
    private function projectReport(array $files): array
    {
        $report = CapturedInteractionReport::read($files);
        if (null === $report || !CapturedInteractionReport::valid($report) || ! is_array($report['pages'] ?? null)) {
            return array('files' => $files, 'diagnostics' => $report['_reader_diagnostics'] ?? array(), 'projected_count' => 0);
        }
        $diagnostics = array();

        $receipt = CaptureReceiptReport::read($files);
        if (null === $receipt || ! is_array($receipt['routes'] ?? null)) {
            return array('files' => $files, 'diagnostics' => $diagnostics, 'projected_count' => 0);
        }
        $routes = CaptureReceiptRoutes::forFiles($files, $receipt);

        $projected = 0;
        foreach ($report['pages'] as $page) {
            if (! is_array($page) || ! is_string($page['sourceUrl'] ?? null) || ! is_array($page['components'] ?? null)) {
                continue;
            }
            $groups = $this->groupedGroups(CapturedComponentStates::evidence($page['components'], array('choice-group')), $page['sourceUrl'], $diagnostics);
            if (array() === $groups) {
                continue;
            }
            if (count($groups) > self::MAX_GROUPS_PER_PAGE) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_limit_exceeded', 'warning', 'A captured interaction page exceeded the choice-group limit.', array('source_url' => $page['sourceUrl']));
                continue;
            }
            $path = $routes->path($page['sourceUrl']);
            $index = $routes->pathIndex($path);
            if (null === $index) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_source_unmatched', 'warning', 'A captured choice group did not match an artifact HTML document.', array('source_url' => $page['sourceUrl']));
                continue;
            }
            $result = $this->projectPage((string) $files[$index]['content'], $groups, $path);
            $diagnostics = array_merge($diagnostics, $result['diagnostics']);
            if (0 < $result['projected_count']) {
                $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $result['html']);
                $projected += $result['projected_count'];
            }
        }

        return array('files' => $files, 'diagnostics' => $diagnostics, 'projected_count' => $projected);
    }

    /**
     * @param array<int, mixed> $states
     * @param array<int, array<string, mixed>> $diagnostics
     * @return array<string, array<string, mixed>>
     */
    private function groupedGroups(array $states, string $sourceUrl, array &$diagnostics): array
    {
        $groups = array();
        foreach ($states as $state) {
            if (! is_array($state) || self::KIND !== ($state['kind'] ?? null) || 'captured' !== ($state['status'] ?? null)) {
                continue;
            }
            $evidence = $state['choiceGroup'] ?? null;
            if (! is_array($evidence) || ! is_array($evidence['group'] ?? null) || ! is_array($evidence['choices'] ?? null) || ! is_array($evidence['transition'] ?? null)) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_invalid', 'warning', 'A captured choice group was omitted because its evidence shape is incomplete.', array('source_url' => $sourceUrl));
                continue;
            }
            $selector = is_string($evidence['group']['selector'] ?? null) ? trim($evidence['group']['selector']) : '';
            $replay = $evidence['replay'] ?? null;
            $restoration = $evidence['restoration'] ?? null;
            $coverage = $evidence['coverage'] ?? null;
            $html = is_string($evidence['transition']['html'] ?? null) ? $evidence['transition']['html'] : '';
            $declaredBytes = is_int($evidence['transition']['htmlBytes'] ?? null) ? $evidence['transition']['htmlBytes'] : -1;
            $selectedIndex = is_int($evidence['transition']['selectedIndex'] ?? null) ? $evidence['transition']['selectedIndex'] : -1;
            $selected = $evidence['transition']['selected'] ?? null;
            if ('activation-determined' !== $replay || 'verified' !== $restoration || 'complete' !== $coverage) {
                $diagnostics[] = array_merge(
                    $this->diagnostic('captured_choice_group_ineligible', 'warning', 'A captured choice group was omitted because its producer replay, restoration, or coverage evidence is not eligible for offline replay.', array('source_url' => $sourceUrl, 'selector' => $selector)),
                    array(
                        'conversion_classification' => 'behavior_loss',
                        'loss_class' => 'unsupported_loss',
                        'diagnostic_class' => 'interactive_behavior_loss',
                    )
                );
                continue;
            }
            if ('' === $selector || '' === $html || ! empty($evidence['transition']['htmlTruncated']) || strlen($html) !== $declaredBytes || strlen($html) > self::MAX_STATE_BYTES || ! is_array($selected)) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_truncated', 'warning', 'A captured choice group was omitted because its bounded transition is incomplete.', array('source_url' => $sourceUrl));
                continue;
            }
            $sanitized = $this->safeHtml($html);
            if (null === $sanitized || '' === trim($sanitized)) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_markup_invalid', 'warning', 'A captured choice group was omitted because its transition markup could not be sanitized.', array('source_url' => $sourceUrl));
                continue;
            }
            $choices = $this->choices($evidence['choices']);
            if (count($choices) < 2 || count($choices) > self::MAX_CHOICES || $selectedIndex < 0 || $selectedIndex >= count($choices) || count($selected) !== count($choices)) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_invalid', 'warning', 'A captured choice group was omitted because its choices or selected transition are invalid.', array('source_url' => $sourceUrl));
                continue;
            }
            $key = $selector;
            if (! isset($groups[$key])) {
                $groups[$key] = array(
                    'group' => $this->boundedGroup($evidence['group']),
                    'choices' => $choices,
                    'scroll_children' => $evidence['scroller']['children'] ?? null,
                    'states' => array(),
                    'bytes' => 0,
                );
            }
            if ($groups[$key]['choices'] !== $choices) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_inconsistent', 'warning', 'A captured choice group was omitted because its repeated choice descriptors differ.', array('source_url' => $sourceUrl));
                unset($groups[$key]);
                continue;
            }
            if (isset($groups[$key]['states'][$selectedIndex])) {
                continue;
            }
            $stateBytes = strlen($sanitized);
            if ($groups[$key]['bytes'] + $stateBytes > self::MAX_GROUP_BYTES || count($groups[$key]['states']) >= self::MAX_STATES) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_bounded', 'warning', 'A captured choice group exceeded its transition budget.', array('source_url' => $sourceUrl));
                unset($groups[$key]);
                continue;
            }
            $groups[$key]['states'][$selectedIndex] = array(
                'selectedIndex' => $selectedIndex,
                'selected' => array_values(array_map(static fn(mixed $value): ?bool => is_bool($value) ? $value : null, $selected)),
                'html' => $sanitized,
            );
            $groups[$key]['bytes'] += $stateBytes;
        }

        foreach ($groups as $key => &$group) {
            ksort($group['states'], SORT_NUMERIC);
            if (count($group['states']) !== count($group['choices'])) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_incomplete', 'warning', 'A captured choice group was omitted because not every ordered choice has a replayable observed transition.', array('source_url' => $sourceUrl, 'selector' => $key));
                unset($groups[$key]);
                continue;
            }
            $group['states'] = array_values($group['states']);
            unset($group['bytes']);
        }
        unset($group);

        return $groups;
    }

    /** @param array<int, mixed> $choices @return array<int, array<string, mixed>> */
    private function choices(array $choices): array
    {
        $result = array();
        foreach ($choices as $choice) {
            if (! is_array($choice) || ! is_int($choice['index'] ?? null) || $choice['index'] !== count($result) || ! is_string($choice['selector'] ?? null) || '' === trim($choice['selector']) || ! is_string($choice['tag'] ?? null)) {
                return array();
            }
            $result[] = array_filter(array(
                'index' => $choice['index'],
                'selector' => trim($choice['selector']),
                'tag' => strtolower(trim($choice['tag'])),
                'id' => is_string($choice['id'] ?? null) ? trim($choice['id']) : '',
                'role' => is_string($choice['role'] ?? null) ? trim($choice['role']) : '',
                'label' => is_string($choice['label'] ?? null) ? trim($choice['label']) : '',
                'source_value' => array_key_exists('value', $choice) && null !== $choice['value'] && is_scalar($choice['value']) ? (string) $choice['value'] : null,
                'observed_choice_key' => 'choice-' . $choice['index'],
            ), static fn(mixed $value): bool => null !== $value && '' !== $value);
            if (! array_key_exists('source_value', $result[array_key_last($result)])) {
                $result[array_key_last($result)]['source_value'] = null;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $group @return array<string, mixed> */
    private function boundedGroup(array $group): array
    {
        return array_filter(array(
            'selector' => is_string($group['selector'] ?? null) ? trim($group['selector']) : '',
            'tag' => is_string($group['tag'] ?? null) ? strtolower(trim($group['tag'])) : '',
            'id' => is_string($group['id'] ?? null) ? trim($group['id']) : '',
            'label' => is_string($group['label'] ?? null) ? trim($group['label']) : '',
            'labelSelector' => is_string($group['labelSelector'] ?? null) ? trim($group['labelSelector']) : '',
            'formSelector' => is_string($group['formSelector'] ?? null) ? trim($group['formSelector']) : '',
        ), static fn(mixed $value): bool => '' !== $value);
    }

    /** @param array<string, array<string, mixed>> $groups @return array{html:string, diagnostics:array<int, array<string, mixed>>, projected_count:int} */
    private function projectPage(string $html, array $groups, string $sourcePath): array
    {
        $document = HtmlSerialization::parseFragment($html);

        $diagnostics = array();
        $projected = 0;
        foreach ($groups as $group) {
            $regions = $this->findRegions($document, (string) ($group['group']['selector'] ?? ''));
            if ('ambiguous' === $regions['status']) {
                // Each viewport's copy of an unpaired group sits at the same
                // address. Inline evidence already projected them all, or, when
                // the importer dropped its script, their shared key pairs them.
                $copies = $this->matchingRegions($document, (string) ($group['group']['selector'] ?? ''));
                if (array('true') === $this->attributeValues($copies, 'data-blocks-engine-choice-group')) continue;
                $keys = $this->attributeValues($copies, CaptureEvidence::CHOICE_GROUP);
                if (1 === count($keys) && '' !== $keys[0]) {
                    $projected += $this->projectGroup($group, $copies, $sourcePath, $diagnostics);
                    continue;
                }
                $diagnostics[] = $this->diagnostic('captured_choice_group_ambiguous', 'warning', 'A captured choice-group selector matched multiple source elements.', array('source_path' => $sourcePath, 'selector' => $group['group']['selector'] ?? ''));
                continue;
            }
            if (array() === $regions['elements']) {
                $diagnostics[] = $this->diagnostic('captured_choice_group_unmatched', 'warning', 'A captured choice-group selector did not match a source element.', array('source_path' => $sourcePath, 'selector' => $group['group']['selector'] ?? ''));
                continue;
            }
            $projected += $this->projectGroup($group, $regions['elements'], $sourcePath, $diagnostics);
        }

        $output = HtmlSerialization::documentHtml($document);
        return array('html' => is_string($output) ? $output : $html, 'diagnostics' => $diagnostics, 'projected_count' => $projected);
    }

    /**
     * Marks each region with the group's replay config; returns the number of
     * marked regions (0 when the states do not bind to the ordered choices).
     *
     * @param array<string, mixed> $group
     * @param array<int, DOMElement> $regions
     * @param array<int, array<string, mixed>> $diagnostics
     */
    private function projectGroup(array $group, array $regions, string $sourcePath, array &$diagnostics): int
    {
        $snapshots = array();
        $content = array();
        $groupContent = array();
        $configStates = array();
        foreach ($group['states'] as $state) {
            $stateRoot = $this->fragmentRoot((string) ($state['html'] ?? ''));
            if (! $stateRoot instanceof DOMElement) {
                return 0;
            }
            $groupContent[] = $this->nodeContentFingerprint($stateRoot);
            $snapshot = array();
            foreach ($group['choices'] as $index => $choice) {
                $nodes = $this->choiceNodes($stateRoot, $choice);
                if (!isset($nodes[$index])) return 0;
                $snapshot[$index] = $this->nodeSnapshot($nodes[$index]);
                $content[$index][] = $this->nodeContentFingerprint($nodes[$index]);
            }
            $snapshots[] = $snapshot;
            $configStates[] = array(
                'selectedIndex' => $state['selectedIndex'],
                'selected' => $state['selected'],
                'html' => $this->innerHtml($stateRoot),
            );
            unset($nodes, $stateRoot);
        }
        $bindings = $this->stateBindings($snapshots, $content, $groupContent, $group['choices']);
        if (null === $bindings) {
            $diagnostics[] = $this->diagnostic('captured_choice_group_state_invalid', 'warning', 'A captured choice group was omitted because a replay state did not contain its ordered choice controls.', array('source_path' => $sourcePath, 'selector' => $group['group']['selector'] ?? ''));
            return 0;
        }
        foreach ($configStates as $index => &$state) $state['bindings'] = $bindings[$index];
        unset($state);
        $config = array(
            'group' => $group['group'],
            'choices' => $group['choices'],
            'states' => $configStates,
        );
        $effects = $this->markEffects($regions, count($group['choices']));
        foreach ($regions as $region) {
            // The report repeats a group the inline evidence projected, after
            // that evidence and its markers were removed.
            $projected = json_decode($region->getAttribute('data-blocks-engine-choice-config'), true);
            $outside = array_filter(array(
                'scroller' => $this->markScrollers($region, $group['scroll_children'], count($group['choices'])) ?? $projected['scroller'] ?? null,
                'effects' => $effects ?: $projected['effects'] ?? null,
            ));
            $this->markRegion($region, json_encode($config + $outside, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        }

        return count($regions);
    }

    private function markRegion(DOMElement $region, string $config): void
    {
        $region->setAttribute('data-blocks-engine-choice-group', 'true');
        $region->setAttribute('data-blocks-engine-choice-config', $config);
    }

    /** Compare scalar snapshots without retaining the state documents. */
    private function stateBindings(array $snapshots, array $content, array $groupContent, array $choices): ?array
    {
        if (1 < count(array_unique($groupContent, SORT_STRING))) return null;
        foreach ($content as $fingerprints) if (1 < count(array_unique($fingerprints, SORT_STRING))) return null;

        $bindings = array_fill(0, count($snapshots), array());
        foreach ($choices as $choiceIndex => $_choice) {
            $paths = array();
            foreach ($snapshots as $snapshot) foreach ($snapshot[$choiceIndex] as $path => $attributes) {
                $pathKey = (string) $path;
                $paths[$pathKey] ??= array('path' => array_map('intval', '' === $pathKey ? array() : explode('.', $pathKey)), 'attributes' => array());
                foreach ($attributes as $name => $value) $paths[$pathKey]['attributes'][$name] = true;
            }
            foreach ($paths as $path => $descriptor) {
                foreach (array_keys($descriptor['attributes']) as $name) {
                    $values = array_map(static fn(array $snapshot): ?string => $snapshot[$choiceIndex][$path][$name] ?? null, $snapshots);
                    if (1 === count(array_unique($values, SORT_REGULAR))) continue;
                    foreach ($snapshots as $stateIndex => $snapshot) {
                        $nodeIndex = null;
                        foreach ($bindings[$stateIndex] as $candidateIndex => $candidate) if (($candidate['choiceIndex'] ?? null) === $choiceIndex) { $nodeIndex = $candidateIndex; break; }
                        if (null === $nodeIndex) { $bindings[$stateIndex][] = array('choiceIndex' => $choiceIndex, 'nodes' => array()); $nodeIndex = array_key_last($bindings[$stateIndex]); }
                        $bindings[$stateIndex][$nodeIndex]['nodes'][$path] ??= array('path' => $descriptor['path'], 'attributes' => array());
                        $bindings[$stateIndex][$nodeIndex]['nodes'][$path]['attributes'][$name] = $snapshot[$choiceIndex][$path][$name] ?? null;
                    }
                }
            }
        }
        foreach ($bindings as &$stateBindings) {
            foreach ($stateBindings as &$binding) $binding['nodes'] = array_values($binding['nodes']);
            unset($binding);
        }
        unset($stateBindings);
        return $bindings;
    }

    private function nodeContentFingerprint(DOMElement $root): string
    {
        $content = strtolower($root->tagName) . '>';
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) $content .= '<' . $this->nodeContentFingerprint($child) . '</' . strtolower($child->tagName) . '>';
            elseif (XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType) $content .= '#' . $child->textContent;
        }

        return $content;
    }

    /** @param array<string, mixed> $choice @return array<int, DOMElement> */
    private function choiceNodes(DOMElement $root, array $choice): array
    {
        $tag = strtolower((string) ($choice['tag'] ?? ''));
        $role = strtolower((string) ($choice['role'] ?? ''));
        if ('' === $tag) return array();
        $nodes = array();
        foreach ($root->getElementsByTagName($tag) as $node) {
            if ($node instanceof DOMElement && strtolower($node->getAttribute('role')) === $role) $nodes[] = $node;
        }
        return $nodes;
    }

    /** @return array<string, array<string, string>> */
    private function nodeSnapshot(DOMElement $root): array
    {
        $snapshot = array();
        $walk = function (DOMElement $node, array $path) use (&$walk, &$snapshot): void {
            $key = implode('.', $path);
            $snapshot[$key] = array();
            foreach ($node->attributes as $attribute) {
                $name = strtolower($attribute->name);
                if (CapturedPresentationAttributes::allowsChoice($name, $attribute->value)) {
                    $snapshot[$key][$name] = $attribute->value;
                }
            }
            $elementIndex = 0;
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) $walk($child, array_merge($path, array($elementIndex++)));
            }
        };
        $walk($root, array());
        return $snapshot;
    }

    private function fragmentRoot(string $html): ?DOMElement
    {
        $document = HtmlSerialization::parseFragment('<div data-choice-fragment="true">' . $html . '</div>');
        $wrapper = $document->getElementsByTagName('div')->item(0);
        foreach ($wrapper?->childNodes ?? array() as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }

        return null;
    }

    private function innerHtml(DOMElement $element): string
    {
        $html = '';
        foreach ($element->childNodes as $child) {
            $html .= $element->ownerDocument?->saveHTML($child) ?? '';
        }

        return $html;
    }

    /** @return array{status:'matched'|'unmatched'|'ambiguous', elements:array<int, DOMElement>} */
    private function findRegions(DOMDocument $document, string $selector): array
    {
        if ('' === $selector) {
            return array('status' => 'unmatched', 'elements' => array());
        }
        return $this->uniqueScopeMatches($document, static fn(DOMElement $scope): array => CapturedSelectorPath::matches($scope, $selector, skipsScopeTag: true));
    }

    /** @return list<DOMElement> */
    private function matchingRegions(DOMDocument $document, string $selector): array
    {
        return array_merge(...array_map(static fn(DOMElement $scope): array => CapturedSelectorPath::matches($scope, $selector, skipsScopeTag: true), $this->documentScopes($document)));
    }

    /** @param list<DOMElement> $elements @return list<string> */
    private function attributeValues(array $elements, string $name): array
    {
        return array_values(array_unique(array_map(static fn(DOMElement $element): string => $element->getAttribute($name), $elements)));
    }

    private function safeHtml(string $html): ?string
    {
        $document = HtmlSerialization::parseFragment('<div data-choice-root="true">' . $html . '</div>');
        $xpath = new \DOMXPath($document);
        foreach (array('script', 'style', 'noscript', 'iframe', 'object', 'embed', 'template') as $tag) {
            foreach ($xpath->query('//' . $tag) ?: array() as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        foreach ($xpath->query('//*') ?: array() as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->name);
                $value = trim($attribute->value);
                if (str_starts_with($name, 'on') || 'srcdoc' === $name || in_array($name, array(CaptureEvidence::CHOICE_GROUP, CaptureEvidence::CHOICE_INDEX), true) || (in_array($name, array('href', 'src'), true) && preg_match('/^\s*(?:javascript|data\s*:\s*text\/html)/i', $value))) {
                    $element->removeAttribute($attribute->name);
                }
            }
        }
        $root = $xpath->query('//*[@data-choice-root="true"]')?->item(0);
        if (! $root instanceof DOMElement) {
            return null;
        }
        \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::removeEvidenceAttributes($root);
        $result = '';
        foreach ($root->childNodes as $node) {
            $result .= $document->saveHTML($node);
        }
        return is_string($result) ? $result : null;
    }

    /** @param array<string, mixed> $context @return array<string, mixed> */
    private function diagnostic(string $code, string $severity, string $message, array $context = array()): array
    {
        return array_filter(array('code' => $code, 'severity' => $severity, 'message' => $message, 'source' => self::class, 'context' => $context), static fn(mixed $value): bool => array() !== $value);
    }
}
