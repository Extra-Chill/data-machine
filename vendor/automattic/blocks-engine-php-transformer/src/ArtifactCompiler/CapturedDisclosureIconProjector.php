<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SvgDisclosureIndicator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedDisclosureIcon;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/**
 * Gives a disclosure control's icon the one the capture saw replace it, and
 * the control the classes script gave it while its panel was open.
 *
 * The page only holds the icon of the state it was saved in. A page can hold a
 * copy of the control per device, and the captured addresses belong to the live
 * page, so controls are found by what they show: the same label and icons.
 */
final class CapturedDisclosureIconProjector
{
    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function project(array $files): array
    {
        $report = CapturedInteractionReport::read($files);
        $receipt = CaptureReceiptReport::read($files);
        if (! CapturedInteractionReport::valid($report) || null === $receipt) return $files;
        $routes = CaptureReceiptRoutes::forFiles($files, $receipt);
        foreach ($report['pages'] as $page) {
            $index = $routes->pathIndex($routes->path((string) ($page['sourceUrl'] ?? '')));
            if (null === $index || ! str_contains((string) $files[$index]['content'], CaptureEvidence::COMPONENT_DISCLOSURE . '=')) continue;
            $controls = self::observedControls($page['components'] ?? array());
            $observed = self::observedIcons($controls);
            $classes = self::observedClasses($controls);
            if (array() === $observed && array() === $classes) continue;
            $document = HtmlSerialization::parseDocument((string) $files[$index]['content']);
            $attached = false;
            foreach ($document->getElementsByTagName('*') as $control) {
                if (! $control->hasAttribute(CaptureEvidence::COMPONENT_DISCLOSURE)) continue;
                $open = 'true' === strtolower(trim($control->getAttribute('aria-expanded')));
                $svgs = SvgDisclosureIndicator::svgs($control);
                $state = $open ? array() : $classes[self::key($control, false)] ?? array();
                if (array() !== $state) {
                    CapturedDisclosureIcon::attachStateClasses($control, $state['open'], $state['focus']);
                    $attached = true;
                }
                foreach ($observed[self::key($control, $open)] ?? array() as $position => $markup) {
                    CapturedDisclosureIcon::attach($svgs[$position], $open ? 'closed' : 'open', $markup);
                    $attached = true;
                }
            }
            $html = $attached ? HtmlSerialization::documentHtml($document) : null;
            if (is_string($html)) $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $html);
        }

        return $files;
    }

    /**
     * The icons each observed control has in its other state, by what the
     * control shows in one state and by the icon's position in it. Controls
     * that look the same and disagree about the other state prove nothing.
     *
     * @param list<array{closed: DOMElement, open: DOMElement}> $observedControls
     * @return array<string, array<int, string>>
     */
    private static function observedIcons(array $observedControls): array
    {
        $observed = array();
        foreach ($observedControls as $controls) {
            foreach (array(false, true) as $open) {
                $shown = SvgDisclosureIndicator::svgs($controls[$open ? 'open' : 'closed']);
                $other = SvgDisclosureIndicator::svgs($controls[$open ? 'closed' : 'open']);
                if (array() === $shown) continue;
                $icons = array();
                foreach (count($shown) === count($other) ? $shown : array() as $position => $svg) {
                    if (self::drawing($svg) !== self::drawing($other[$position])) $icons[$position] = SourceDom::outerHtml($other[$position]);
                }
                $observed[self::key($controls[$open ? 'open' : 'closed'], $open)][] = $icons;
            }
        }

        return array_map(static fn (array $all): array => 1 === count(array_unique($all, SORT_REGULAR)) ? $all[0] : array(), $observed);
    }

    /**
     * The classes each observed closed control gained when it was opened, by
     * what the closed control shows. A press also focuses the control: a class
     * named for that belongs to the focus, which leaves while the panel stays.
     *
     * @param list<array{closed: DOMElement, open: DOMElement}> $observedControls
     * @return array<string, array{open: list<string>, focus: list<string>}>
     */
    private static function observedClasses(array $observedControls): array
    {
        $observed = array();
        foreach ($observedControls as $controls) {
            $gained = array_values(array_diff(SourceDom::tokens($controls['open']->getAttribute('class')), SourceDom::tokens($controls['closed']->getAttribute('class')), array('')));
            $focus = array_values(preg_grep('/(?:^|[-_])focus(?:ed)?(?:$|[-_])/i', $gained) ?: array());
            $observed[self::key($controls['closed'], false)][] = array('open' => array_values(array_diff($gained, $focus)), 'focus' => $focus);
        }

        return array_filter(array_map(
            static fn (array $all): array => 1 === count(array_unique($all, SORT_REGULAR)) ? $all[0] : array(),
            $observed
        ), static fn (array $classes): bool => array() !== array_merge(...array_values($classes)));
    }

    /**
     * Each captured disclosure's control in its closed and its open state.
     *
     * @return list<array{closed: DOMElement, open: DOMElement}>
     */
    private static function observedControls(mixed $components): array
    {
        $observed = array();
        foreach (is_array($components) ? $components : array() as $component) {
            if (! is_array($component) || 'disclosure' !== ($component['kind'] ?? null) || 'captured' !== ($component['status'] ?? null)) continue;
            $controls = array();
            foreach (is_array($component['states'] ?? null) ? $component['states'] : array() as $state) {
                if (! is_array($state) || ! in_array($state['id'] ?? null, array('closed', 'open'), true) || ! is_string($state['html'] ?? null)) continue;
                $body = HtmlSerialization::parseDocument($state['html'])->getElementsByTagName('body')->item(0);
                $control = $body?->firstElementChild;
                if ($control instanceof DOMElement) $controls[$state['id']] = $control;
            }
            if (isset($controls['closed'], $controls['open'])) $observed[] = $controls;
        }

        return $observed;
    }

    /** What a control shows in a state: its label and its icons. */
    private static function key(DOMElement $control, bool $open): string
    {
        return serialize(array($open, trim((string) preg_replace('/\s+/u', ' ', $control->textContent)), array_map(self::drawing(...), SvgDisclosureIndicator::svgs($control))));
    }

    /**
     * An icon without what differs between copies of it: ids, which a device
     * copy suffixes, and `data-*` bookkeeping.
     *
     * @return array<int, mixed>
     */
    private static function drawing(DOMElement $element): array
    {
        $attributes = array();
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            if ('id' === $name || str_starts_with($name, 'data-')) continue;
            $attributes[$name] = preg_replace('/' . preg_quote(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, '/') . '\w+/', '', $attribute->value);
        }
        ksort($attributes);

        return array(strtolower($element->tagName), $attributes, array_map(self::drawing(...), array_values(array_filter(iterator_to_array($element->childNodes), static fn (\DOMNode $child): bool => $child instanceof DOMElement))));
    }
}
