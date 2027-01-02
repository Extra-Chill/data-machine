<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Binds a captured disclosure button to a panel that both states show with the
 * same content, where a press only changes the panel's class tokens: author CSS
 * reveals some of its children by that class. The panel and its children lower
 * to native blocks as usual; the button records the observed change, which the
 * theme's panel class runtime replays. A press can also open the panel through
 * a class on the element around both (`container`): the panel then rests
 * concealed, and the button records the container's change and the panel's
 * observed open display.
 */
final class CapturedPanelClassProjector
{
    use CapturedDocumentScopes;

    /**
     * JSON `{panel, closed, open, labels?, display?}`: the panel id and the class tokens (and labels) only that state has.
     * With `display`, the tokens belong to the nearest element around both, and the panel shows with that display while open.
     */
    public const ATTRIBUTE = 'data-blocks-engine-panel-class-toggle';

    /** Start of the capture's {@see CaptureEvidence::COMPONENT_DISCLOSURE} value on every copy of a control that expands a clipped panel. */
    private const COPY_KEY_PREFIX = 'clipped-';

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>, projected_count:int}
     */
    public function project(array $files): array
    {
        $projected = 0;
        $report = CapturedInteractionReport::read($files);
        $receipt = CaptureReceiptReport::read($files);
        if (! CapturedInteractionReport::valid($report) || null === $receipt) return array('files' => $files, 'projected_count' => 0);
        $routes = CaptureReceiptRoutes::forFiles($files, $receipt);
        foreach ($report['pages'] as $page) {
            $index = $routes->pathIndex($routes->path((string) ($page['sourceUrl'] ?? '')));
            if (null === $index || ! str_contains((string) $files[$index]['content'], CaptureEvidence::COMPONENT_DISCLOSURE . '=')) continue;
            $document = null;
            $count = 0;
            foreach ($page['components'] ?? array() as $component) {
                if (! is_array($component) || 'disclosure' !== ($component['kind'] ?? null) || 'captured' !== ($component['status'] ?? null)) continue;
                $document ??= HtmlSerialization::parseDocument((string) $files[$index]['content']);
                $count += match (true) {
                    true === ($component['clipped'] ?? null) => $this->bindCopies($document, $component),
                    is_array($component['container'] ?? null) => $this->bindContainer($document, $component),
                    default => $this->bind($document, $component),
                };
            }
            if (0 === $count || null === $document) continue;
            $html = HtmlSerialization::documentHtml($document);
            if (! is_string($html)) continue;
            $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $html);
            $projected += $count;
        }

        return array('files' => $files, 'projected_count' => $projected);
    }

    /**
     * The tokens a projected button's press adds to or removes from its panel.
     *
     * @return list<string>
     */
    public static function writtenClasses(DOMElement $trigger): array
    {
        $toggle = json_decode($trigger->getAttribute(self::ATTRIBUTE), true);
        return is_array($toggle) ? array_values(array_filter(array_merge((array) ($toggle['closed'] ?? array()), (array) ($toggle['open'] ?? array())), 'is_string')) : array();
    }

    /** @return list<string> The classes only the resting state of the scope's bound buttons has. */
    public static function restingClasses(DOMElement $scope): array
    {
        $classes = array();
        foreach ($scope->getElementsByTagName('button') as $button) {
            if (! $button->hasAttribute(self::ATTRIBUTE)) continue;
            $toggle = json_decode($button->getAttribute(self::ATTRIBUTE), true);
            array_push($classes, ...array_filter((array) (is_array($toggle) ? $toggle['closed'] ?? array() : array()), 'is_string'));
        }
        return array_values(array_unique($classes));
    }

    /** @param array<string, mixed> $component */
    private function bind(DOMDocument $document, array $component): int
    {
        $selector = $component['selector'] ?? null;
        $parsed = is_string($selector) && '' !== $selector ? CssSelectorMatcher::parse($selector) : array();
        if (array() === $parsed) return 0;
        $triggers = $this->uniqueScopeMatches($document, static fn (DOMElement $scope): array => array_values(array_filter(
            iterator_to_array($scope->getElementsByTagName('button')),
            static fn (DOMElement $button): bool => $button->hasAttribute(CaptureEvidence::COMPONENT_DISCLOSURE) && (CssSelectorMatcher::matches($button, $parsed)['matches'] ?? false)
        )));
        if (1 !== count($triggers['elements'])) return 0;
        $trigger = $triggers['elements'][0];
        $id = trim($trigger->getAttribute('aria-controls'));
        if ('' === $id || ! $this->elementById($document, $id) instanceof DOMElement) return 0;

        $observed = $this->observedToggle($component, $id);
        if (null === $observed) return 0;
        $trigger->setAttribute(self::ATTRIBUTE, self::encode($observed['toggle']));

        return 1;
    }

    /**
     * A clipped panel shows the start of its text until its button is pressed.
     * A listing repeats both under one id, and a page holds a copy per device, so
     * copies are recognized by the panel nearest to the button and its text.
     *
     * @param array<string, mixed> $component
     */
    private function bindCopies(DOMDocument $document, array $component): int
    {
        $id = '';
        foreach (is_array($component['states'] ?? null) ? $component['states'] : array() as $state) {
            if (! is_array($state) || 'closed' !== ($state['id'] ?? null) || ! is_string($state['html'] ?? null)) continue;
            foreach (HtmlSerialization::parseDocument($state['html'])->getElementsByTagName('button') as $button) {
                if ('' !== ($id = trim($button->getAttribute('aria-controls')))) break;
            }
        }
        $observed = '' === $id ? null : $this->observedToggle($component, $id);
        if (null === $observed || '' === $observed['text']) return 0;
        $count = 0;
        foreach ($document->getElementsByTagName('button') as $button) {
            if (! self::isCopy($button) || $button->hasAttribute(self::ATTRIBUTE)) continue;
            $panel = $this->nearestPanel($button);
            if (null === $panel || $id !== explode(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, $panel->getAttribute('id'))[0] || self::text($panel) !== $observed['text']) continue;
            $button->setAttribute(self::ATTRIBUTE, self::encode(array('panel' => $panel->getAttribute('id')) + $observed['toggle']));
            ++$count;
        }

        return $count;
    }

    /**
     * The captured addresses belong to the live page, so the button is found by
     * what it is: the one wired button with the observed name and panel content.
     *
     * @param array<string, mixed> $component
     */
    private function bindContainer(DOMDocument $document, array $component): int
    {
        $tokens = static fn (mixed $value): array => array_values(array_unique(array_filter(is_array($value) ? $value : array(), static fn (mixed $token): bool => is_string($token) && 1 === preg_match('/^\S+$/', $token))));
        $toggle = array('closed' => $tokens($component['container']['remove'] ?? null), 'open' => $tokens($component['container']['add'] ?? null));
        if (array() === $toggle['closed'] && array() === $toggle['open']) return 0;
        $observed = array();
        foreach (is_array($component['states'] ?? null) ? $component['states'] : array() as $state) {
            if (! is_array($state) || ! in_array($state['id'] ?? null, array('closed', 'open'), true) || ! is_string($state['html'] ?? null)) continue;
            $body = HtmlSerialization::parseDocument($state['html'])->getElementsByTagName('body')->item(0);
            $pair = $body instanceof DOMElement ? array_values(array_filter(iterator_to_array($body->childNodes), static fn (mixed $node): bool => $node instanceof DOMElement)) : array();
            if (2 !== count($pair) || 'button' !== strtolower($pair[0]->tagName)) return 0;
            $observed[$state['id']] = $pair;
        }
        // The panel's own attributes hold its resting concealment; what it contains must not change.
        if (! isset($observed['closed'], $observed['open']) || self::content($observed['closed'][1])[2] !== self::content($observed['open'][1])[2]) return 0;
        $display = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', SourceDeclarations::inline($observed['open'][1])['display'] ?? '')));
        if (1 !== preg_match('/^[a-z-]+$/', $display) || 'none' === $display) return 0;
        $matches = $this->uniqueScopeMatches($document, fn (DOMElement $scope): array => array_values(array_filter(
            iterator_to_array($scope->getElementsByTagName('button')),
            function (DOMElement $button) use ($observed): bool {
                if (! $button->hasAttribute(CaptureEvidence::COMPONENT_DISCLOSURE) || self::isCopy($button) || $button->hasAttribute(self::ATTRIBUTE)) return false;
                if ($button->getAttribute('aria-label') !== $observed['closed'][0]->getAttribute('aria-label') || self::text($button) !== self::text($observed['closed'][0])) return false;
                $panel = $this->nearestPanel($button);
                return null !== $panel && self::content($panel)[2] === self::content($observed['closed'][1])[2];
            }
        )));
        foreach ($matches['elements'] as $button) {
            $button->setAttribute(self::ATTRIBUTE, self::encode(array('panel' => trim($button->getAttribute('aria-controls'))) + $toggle + array('display' => $display)));
        }

        return count($matches['elements']);
    }

    /** The only element with the controlled id in the nearest ancestor that holds one. */
    private function nearestPanel(DOMElement $button): ?DOMElement
    {
        $id = trim($button->getAttribute('aria-controls'));
        if ('' === $id) return null;
        for ($root = $button->parentNode; $root instanceof DOMElement; $root = $root->parentNode) {
            $matches = array();
            foreach (SourceDom::descendantElements($root) as $element) {
                if ($id === $element->getAttribute('id')) $matches[] = $element;
            }
            if (array() !== $matches) return 1 === count($matches) ? $matches[0] : null;
        }

        return null;
    }

    /** Whether the theme replays the button's press on its panel, so no native disclosure may own it. */
    public static function keepsPanelVisible(DOMElement $button): bool
    {
        return $button->hasAttribute(self::ATTRIBUTE) || self::isCopy($button);
    }

    private static function isCopy(DOMElement $button): bool
    {
        return str_starts_with($button->getAttribute(CaptureEvidence::COMPONENT_DISCLOSURE), self::COPY_KEY_PREFIX);
    }

    /** @param array<string, mixed> $toggle */
    private static function encode(array $toggle): string
    {
        return (string) json_encode($toggle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * What the press was observed to change, when it is only class tokens (and the label).
     *
     * @param array<string, mixed> $component
     * @return array{toggle:array<string, mixed>, text:string}|null
     */
    private function observedToggle(array $component, string $id): ?array
    {
        $observed = array();
        foreach (is_array($component['states'] ?? null) ? $component['states'] : array() as $state) {
            if (! is_array($state) || ! in_array($state['id'] ?? null, array('closed', 'open'), true) || ! is_string($state['html'] ?? null)) continue;
            $fragment = HtmlSerialization::parseDocument($state['html']);
            $panel = $this->elementById($fragment, $id);
            if (! $panel instanceof DOMElement) return null;
            $controls = (new DOMXPath($fragment))->query('//button[@aria-controls]');
            $label = '';
            foreach ($controls ?: array() as $control) {
                if ($control instanceof DOMElement && $id === trim($control->getAttribute('aria-controls'))) { $label = self::text($control); break; }
            }
            $observed[$state['id']] = array('classes' => array_values(array_filter(SourceDom::tokens($panel->getAttribute('class')), static fn (string $class): bool => '' !== $class)), 'content' => self::content($panel, true), 'text' => self::text($panel), 'label' => $label);
        }
        if (! isset($observed['closed'], $observed['open']) || $observed['closed']['content'] !== $observed['open']['content']) return null;
        $toggle = array(
            'panel' => $id,
            'closed' => array_values(array_diff($observed['closed']['classes'], $observed['open']['classes'])),
            'open' => array_values(array_diff($observed['open']['classes'], $observed['closed']['classes'])),
        );
        if (array() === $toggle['closed'] && array() === $toggle['open']) return null;
        $labels = array($observed['closed']['label'], $observed['open']['label']);
        if (! in_array('', $labels, true) && $labels[0] !== $labels[1]) $toggle['labels'] = $labels;

        return array('toggle' => $toggle, 'text' => $observed['closed']['text']);
    }

    private function elementById(DOMDocument $document, string $id): ?DOMElement
    {
        $matches = array();
        foreach ((new DOMXPath($document))->query('//*[@id]') ?: array() as $element) {
            if ($element instanceof DOMElement && $id === $element->getAttribute('id')) $matches[] = $element;
        }
        return 1 === count($matches) ? $matches[0] : null;
    }

    private static function text(DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }

    /**
     * What a class change on the panel cannot explain: its other attributes and
     * everything below it. The capture's `data-*` bookkeeping, inline handlers
     * (which it drops from an observed state) and the panel's own inline style
     * (which it forces visible) are not content.
     *
     * @return array<int, mixed>
     */
    private static function content(DOMElement $element, bool $panel = false): array
    {
        $attributes = array();
        foreach ($element->attributes as $attribute) {
            if (str_starts_with($attribute->name, 'data-') || str_starts_with($attribute->name, 'on') || ($panel && in_array($attribute->name, array('class', 'style'), true))) continue;
            $attributes[$attribute->name] = $attribute->value;
        }
        ksort($attributes);
        $children = array();
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) $children[] = self::content($child);
            elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->nodeValue)) $children[] = trim((string) $child->nodeValue);
        }
        return array(strtolower($element->tagName), $attributes, $children);
    }
}
