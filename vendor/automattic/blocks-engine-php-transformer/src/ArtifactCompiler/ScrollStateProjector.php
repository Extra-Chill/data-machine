<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMDocument;
use DOMElement;

/**
 * Projects captured scroll-driven class/style toggle evidence (a header/logo
 * that shrinks or gains a background once the page scrolls past some offset)
 * into the matching source document, as a marker attribute pair consumed by
 * HtmlCompilation's scroll-state dispatch.
 *
 * The report and receipt sidecars are consumed structurally: this projector
 * validates the shape and value types it actually reads. Receipt identity is
 * validated by the shared reader. A capture tool
 * that marks one side of a responsive document pair with its own class
 * tokens (beyond this engine's own `ResponsiveDocumentVariants`-composed
 * `site-document-variant-*` classes) declares those tokens itself via the
 * receipt's optional `document_scope_classes` list.
 */
final class ScrollStateProjector
{
    private const MAX_PAGES = 128;
    private const MAX_TOGGLES_PER_PAGE = 8;
    private const MAX_STYLE_TARGETS_PER_TOGGLE = 4;
    private const MAX_DOCUMENT_SCOPE_CLASSES = 16;

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>, diagnostics:array<int, array<string, mixed>>, projected_count:int}
     */
    public function project(array $files): array
    {
        $result = $this->projectReportFiles($files);
        $result['diagnostics'] = array_merge(CaptureReceiptReport::diagnostics($files), $result['diagnostics']);
        return $result;
    }

    private function projectReportFiles(array $files): array
    {
        $report = $this->scrollReport($files);
        if (null === $report) {
            return array('files' => $files, 'diagnostics' => array(), 'projected_count' => 0);
        }
        if (! is_array($report['pages'] ?? null)) {
            return array('files' => $files, 'diagnostics' => array($this->diagnostic('captured_scroll_states_invalid', 'warning', 'The captured scroll-state report has a malformed or missing pages list.')), 'projected_count' => 0);
        }
        if (count($report['pages']) > self::MAX_PAGES) {
            return array('files' => $files, 'diagnostics' => array($this->diagnostic('captured_scroll_states_limit_exceeded', 'warning', 'The captured scroll-state report exceeded the page limit.', array('max_pages' => self::MAX_PAGES))), 'projected_count' => 0);
        }

        $receipt = CaptureReceiptReport::read($files);
        if (null === $receipt || ! is_array($receipt['routes'] ?? null)) {
            return array('files' => $files, 'diagnostics' => array($this->diagnostic('captured_scroll_states_route_map_missing', 'warning', 'Captured scroll states were not projected because the capture receipt route map is unavailable.')), 'projected_count' => 0);
        }

        $routes = CaptureReceiptRoutes::forFiles($files, $receipt);
        $documentScopeClasses = $this->documentScopeClasses($receipt['document_scope_classes'] ?? null);

        $diagnostics = array();
        $togglesByPath = array();
        foreach ($report['pages'] as $page) {
            if (! is_array($page) || ! is_string($page['sourceUrl'] ?? null) || ! is_array($page['toggles'] ?? null)) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_page_invalid', 'warning', 'A captured scroll-state page was ignored because its source URL or toggles are invalid.');
                continue;
            }
            if (count($page['toggles']) > self::MAX_TOGGLES_PER_PAGE) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_limit_exceeded', 'warning', 'A captured scroll-state page exceeded the toggle limit.', array('source_url' => $page['sourceUrl'], 'max_toggles' => self::MAX_TOGGLES_PER_PAGE));
                continue;
            }
            $path = $routes->path($page['sourceUrl']);
            if ('' === $path) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_source_unmatched', 'warning', 'A captured scroll-state page did not match an artifact HTML document.', array('source_url' => $page['sourceUrl']));
                continue;
            }
            $remaining = self::MAX_TOGGLES_PER_PAGE - count($togglesByPath[$path] ?? array());
            if (count($page['toggles']) > $remaining) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_limit_exceeded', 'warning', 'A routed document exceeded the toggle limit.', array('path' => $path, 'max_toggles' => self::MAX_TOGGLES_PER_PAGE));
                continue;
            }
            $togglesByPath[$path] = array_merge($togglesByPath[$path] ?? array(), $page['toggles']);
        }

        // A toggle is behavior of the element it targets. Capture can observe
        // it on only some routes, so every route whose document renders the
        // identical target element (shared chrome) receives it too; otherwise
        // the same chrome compiles to different structures per route.
        $togglesByPath = $this->withSharedTargetToggles($files, $routes, $togglesByPath, $documentScopeClasses);

        $projected = 0;
        foreach ($togglesByPath as $path => $toggles) {
            $index = (int) $routes->pathIndex($path);
            $projection = $this->projectPage((string) $files[$index]['content'], $toggles, $path, $documentScopeClasses);
            $diagnostics = array_merge($diagnostics, $projection['diagnostics']);
            if (0 < $projection['projected_count']) {
                $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $projection['html']);
                $projected += $projection['projected_count'];
            }
        }

        return array('files' => $files, 'diagnostics' => $diagnostics, 'projected_count' => $projected);
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<string, array<int, mixed>> $togglesByPath
     * @param array<int, string> $documentScopeClasses
     * @return array<string, array<int, mixed>>
     */
    private function withSharedTargetToggles(array $files, CaptureReceiptRoutes $routes, array $togglesByPath, array $documentScopeClasses): array
    {
        $documents = array();
        $document = function (string $path) use (&$documents, $files, $routes): ?DOMDocument {
            if (! array_key_exists($path, $documents)) {
                $index = $routes->pathIndex($path);
                $documents[$path] = is_int($index) && is_string($files[$index]['content'] ?? null) ? HtmlSerialization::parseFragment((string) $files[$index]['content']) : null;
            }
            return $documents[$path];
        };
        /** @var \SplObjectStorage<DOMElement,string|null> $digests */
        $digests = new \SplObjectStorage();
        $targetIdentity = function (DOMDocument $source, array $target) use ($documentScopeClasses, $digests): ?string {
            $found = $this->findTarget($source, $target, $documentScopeClasses);
            if ('matched' !== $found['status'] || array() === $found['elements']) {
                return null;
            }
            // One element per responsive document scope; identity covers all.
            $parts = array();
            foreach ($found['elements'] as $element) {
                if (!isset($digests[$element])) {
                    $markup = $element->C14N();
                    $digests[$element] = is_string($markup) && strlen($markup) <= 262144 ? hash('sha256', $markup) : null;
                }
                if (null === $digests[$element]) return null;
                $parts[] = $digests[$element];
            }
            return hash('sha256', implode('', $parts));
        };

        $shared = array();
        foreach ($togglesByPath as $path => $toggles) {
            $source = $document($path);
            foreach ($toggles as $toggle) {
                if (null === $source || ! is_array($toggle) || 'captured' !== ($toggle['status'] ?? null) || ! is_array($toggle['target'] ?? null)) {
                    continue;
                }
                $identity = $targetIdentity($source, $toggle['target']);
                if (null !== $identity) {
                    $shared[json_encode($toggle, JSON_UNESCAPED_SLASHES) . "\n" . $identity] = $toggle;
                }
            }
        }

        foreach ($routes->paths() as $path) {
            $own = array_map(static fn(mixed $toggle): string => (string) json_encode($toggle, JSON_UNESCAPED_SLASHES), $togglesByPath[$path] ?? array());
            foreach ($shared as $key => $toggle) {
                $encoded = substr($key, 0, (int) strpos($key, "\n"));
                if (in_array($encoded, $own, true) || count($own) >= self::MAX_TOGGLES_PER_PAGE) {
                    continue;
                }
                $source = $document($path);
                if (null !== $source && $targetIdentity($source, $toggle['target']) === substr($key, strlen($encoded) + 1)) {
                    $togglesByPath[$path][] = $toggle;
                    $own[] = $encoded;
                }
            }
        }

        return $togglesByPath;
    }

    /**
     * @param array<int, mixed> $toggles
     * @param array<int, string> $documentScopeClasses
     * @return array{html:string, diagnostics:array<int, array<string, mixed>>, projected_count:int}
     */
    private function projectPage(string $html, array $toggles, string $sourcePath, array $documentScopeClasses): array
    {
        $document = HtmlSerialization::parseFragment($html);

        $diagnostics = array();
        $projected = 0;
        foreach ($toggles as $toggle) {
            if (! is_array($toggle) || 'captured' !== ($toggle['status'] ?? null) || ! is_array($toggle['target'] ?? null)) {
                continue;
            }
            $target = $toggle['target'];
            $thresholdPx = is_numeric($toggle['thresholdPx'] ?? null) ? (float) $toggle['thresholdPx'] : 0.0;
            $classes = ArrayField::array($toggle, 'classes');
            $addClasses = $this->stringList($classes['add'] ?? null);
            $removeClasses = $this->stringList($classes['remove'] ?? null);
            $styleTargets = $this->normalizedStyleTargets($toggle['styleTargets'] ?? null);
            if (array() === $addClasses && array() === $removeClasses && array() === $styleTargets) {
                continue;
            }

            $found = $this->findTarget($document, $target, $documentScopeClasses);
            if ('ambiguous' === $found['status']) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_target_ambiguous', 'warning', 'A captured scroll-state target matched multiple source elements in the same route or responsive document scope.', array('source_path' => $sourcePath, 'selector' => (string) ($target['selector'] ?? '')));
                continue;
            }
            $elements = $found['elements'];
            if (array() === $elements) {
                $diagnostics[] = $this->diagnostic('captured_scroll_state_target_unmatched', 'warning', 'A captured scroll-state target did not match a bounded source element set.', array('source_path' => $sourcePath, 'selector' => (string) ($target['selector'] ?? '')));
                continue;
            }

            $config = array(
                'thresholdPx' => $thresholdPx,
                'addClasses' => $addClasses,
                'removeClasses' => $removeClasses,
                'styleTargets' => $styleTargets,
            );
            $encoded = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            foreach ($elements as $element) {
                $element->setAttribute('data-blocks-engine-scroll-state', 'true');
                $element->setAttribute('data-blocks-engine-scroll-state-config', $encoded);
                ++$projected;
            }
        }

        $output = HtmlSerialization::documentHtml($document);
        return array('html' => is_string($output) ? $output : $html, 'diagnostics' => $diagnostics, 'projected_count' => $projected);
    }

    /**
     * @param array<int, mixed>|null $targets
     * @return array<int, array{selector:string, properties:array<string, array{rest:string, scrolled:string}>}>
     */
    private function normalizedStyleTargets(?array $targets): array
    {
        if (null === $targets) {
            return array();
        }
        $normalized = array();
        foreach (array_slice($targets, 0, self::MAX_STYLE_TARGETS_PER_TOGGLE) as $target) {
            if (! is_array($target) || ! is_string($target['selector'] ?? null) ) {
                continue;
            }
            $selector = trim($target['selector']);
            if ( '' === $selector ) {
                continue;
            }
            if (! is_array($target['properties'] ?? null)) {
                continue;
            }
            $properties = array();
            foreach ($target['properties'] as $property => $values) {
                if (! is_string($property) || ! is_array($values) || ! is_string($values['rest'] ?? null) || ! is_string($values['scrolled'] ?? null)) {
                    continue;
                }
                $properties[$property] = array('rest' => $values['rest'], 'scrolled' => $values['scrolled']);
            }
            if (array() === $properties) {
                continue;
            }
            $normalized[] = array('selector' => $this->scopedStyleTargetSelector($selector), 'properties' => $properties);
        }
        return $normalized;
    }

    /**
     * A captured style-target selector is a child path relative to the toggle
     * target (`div:nth-of-type(2)` is the target's second direct `div` child),
     * the same grammar CapturedSelectorPath::matches() resolves. The runtime resolves it with
     * `element.querySelector()`, which searches every descendant, so an
     * unanchored path would bind the first deeper element that happens to fit
     * (for example the second `div` inside a nested logo link). Anchor child
     * paths to the target with `:scope >`; leave `:scope`, id selectors and
     * anything outside that grammar unchanged.
     */
    private function scopedStyleTargetSelector(string $selector): string
    {
        $part = '[a-z][a-z0-9]*(?:#[A-Za-z][A-Za-z0-9_.:-]*)?(?::nth-of-type\(\d+\))?';
        if (1 !== preg_match('/^' . $part . '(?:\s*>\s*' . $part . ')*$/i', $selector)) {
            return $selector;
        }
        $parts = preg_split('/\s*>\s*/', $selector);

        return ':scope > ' . implode(' > ', is_array($parts) ? $parts : array($selector));
    }

    /** @return array<int, string> */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return array();
        }
        return array_values(array_filter(array_map(
            static fn(mixed $item): string => is_string($item) ? $item : '',
            $value
        ), static fn(string $item): bool => '' !== $item));
    }

    /**
     * @param array<string, mixed> $target
     * @param array<int, string> $documentScopeClasses
     * @return array{status:'matched'|'unmatched'|'ambiguous', elements:array<int, DOMElement>}
     */
    private function findTarget(DOMDocument $document, array $target, array $documentScopeClasses): array
    {
        $scopes = $this->documentScopes($document, $documentScopeClasses);
        if (count($scopes) > self::MAX_TOGGLES_PER_PAGE) {
            return array('status' => 'ambiguous', 'elements' => array());
        }
        $elements = array();
        foreach ($scopes as $scope) {
            $matched = $this->matchInScope($scope, $target);
            if (count($matched) > 1) {
                return array('status' => 'ambiguous', 'elements' => array());
            }
            if (1 === count($matched)) {
                $elements[] = $matched[0];
            }
        }
        if (array() === $elements) {
            return array('status' => 'unmatched', 'elements' => array());
        }
        return array('status' => 'matched', 'elements' => $elements);
    }

    /**
     * @param array<int, string> $documentScopeClasses
     * @return array<int, DOMElement>
     */
    private function documentScopes(DOMDocument $document, array $documentScopeClasses): array
    {
        $body = $document->getElementsByTagName('body')->item(0) ?? $document->documentElement;
        if (! $body instanceof DOMElement) {
            return array();
        }
        $scopes = array();
        foreach ($body->childNodes as $child) {
            if ($child instanceof DOMElement && $this->isResponsiveDocumentWrapper($child, $documentScopeClasses)) {
                $scopes[] = $child;
            }
        }
        return array() === $scopes ? array($body) : $scopes;
    }

    /**
     * A responsive document scope is either this engine's own
     * `ResponsiveDocumentVariants`-composed wrapper, or a class the capture
     * tool declared itself via the receipt's `document_scope_classes` list.
     * This projector never assumes a class name belongs to any one tool.
     *
     * @param array<int, string> $documentScopeClasses
     */
    private function isResponsiveDocumentWrapper(DOMElement $element, array $documentScopeClasses): bool
    {
        foreach (SourceDom::tokens($element->getAttribute('class')) as $class) {
            if (str_starts_with($class, ResponsiveDocumentVariants::DOCUMENT_VARIANT_CLASS_PREFIX) || in_array($class, $documentScopeClasses, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Duck-typed: any array of non-empty strings is accepted as consumer-
     * declared document-scope class tokens. Absent or malformed input simply
     * yields no additional tokens (the engine's own prefix still applies).
     *
     * @return array<int, string>
     */
    private function documentScopeClasses(mixed $value): array
    {
        if (! is_array($value)) {
            return array();
        }
        $classes = array();
        foreach (array_slice($value, 0, self::MAX_DOCUMENT_SCOPE_CLASSES) as $class) {
            if (is_string($class) && '' !== trim($class)) {
                $classes[] = trim($class);
            }
        }
        return $classes;
    }

    /**
     * @param array<string, mixed> $target
     * @return array<int, DOMElement>
     */
    private function matchInScope(DOMElement $scope, array $target): array
    {
        $selector = is_string($target['selector'] ?? null) ? trim($target['selector']) : '';
        if (str_starts_with($selector, '#') && 1 === preg_match('/^#[A-Za-z][A-Za-z0-9_.:-]*$/', $selector)) {
            $matches = $this->byId($scope, substr($selector, 1));
            if (array() !== $matches) {
                return $matches;
            }
        }
        return CapturedSelectorPath::matches($scope, $selector, limit: self::MAX_TOGGLES_PER_PAGE);
    }

    /** @return array<int, DOMElement> */
    private function byId(DOMElement $scope, string $id): array
    {
        $document = $scope->ownerDocument;
        if (! $document instanceof DOMDocument) {
            return array();
        }
        $elements = array();
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && $element->getAttribute('id') === $id && $this->isWithin($scope, $element)) {
                $elements[] = $element;
            }
        }
        return $elements;
    }

    private function isWithin(DOMElement $scope, DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null) {
            if ($node === $scope) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, array<string, mixed>> $files @return array<string, mixed>|null */
    private function scrollReport(array $files): ?array
    {
        foreach ($files as $file) {
            if ('scroll-states.json' !== ($file['path'] ?? null) || ! is_string($file['content'] ?? null) || strlen($file['content']) > 2 * 1024 * 1024) {
                continue;
            }
            $decoded = json_decode($file['content'], true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    /** @param array<string, mixed> $context @return array<string, mixed> */
    private function diagnostic(string $code, string $severity, string $message, array $context = array()): array
    {
        return array_filter(array('code' => $code, 'severity' => $severity, 'message' => $message, 'source' => self::class, 'context' => $context), static fn(mixed $value): bool => array() !== $value);
    }
}
