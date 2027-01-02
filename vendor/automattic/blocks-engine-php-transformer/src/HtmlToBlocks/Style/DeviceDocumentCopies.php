<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Which captured devices show an element, and which of them show another
 * device's document in its place.
 */
final class DeviceDocumentCopies
{
    /** The look of a wrapper that only gives what it holds a place over the box around it ({@see self::paintsText()}). */
    public const COVERING_BOX = 'position:absolute;inset:0';

    /** @var \WeakMap<DOMElement, array{showing: array<string, list<string>>, document: string|null}> */
    private \WeakMap $ancestry;

    /** @var \WeakMap<\DOMDocument, list<string>> Devices with a captured document of their own. */
    private \WeakMap $deviceDocuments;

    public function __construct()
    {
        $this->deviceDocuments = new \WeakMap();
        $this->ancestry = new \WeakMap();
    }

    /**
     * The devices that show the element. The capture marks markup only some
     * devices have with the ones that show it or the ones that do not.
     *
     * @param list<string> $devices
     * @return list<string>
     */
    public static function devicesShowing(DOMElement $element, array $devices): array
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $only = SourceDom::attr($node, CaptureEvidence::DEVICE_ONLY);
            if ( '' !== $only ) {
                $devices = array_intersect($devices, SourceDom::tokens($only));
            }
            $devices = array_diff($devices, SourceDom::tokens(SourceDom::attr($node, CaptureEvidence::DEVICE_HIDE)));
        }

        return array_values($devices);
    }

    /**
     * The devices the element's static cascade is read on: the device whose
     * document holds it, the desktop for markup the devices share, or the
     * devices that show it when neither does. A sheet limited to none of them
     * does not style the element there. The answer walks every ancestor and
     * is the same for every rule, so ask once per element.
     *
     * @return list<string>
     */
    public function devicesReading(DOMElement $element): array
    {
        $showing = $this->showing($element, EngineMarker::CORE_VIEWPORTS);
        $reading = $this->documentDevice($element) ?? 'desktop';

        return in_array($reading, $showing, true) || array() === $showing ? array( $reading ) : $showing;
    }

    /**
     * Apply only this element's gates to the devices its parent shows.
     * The caller drops this index when source selector inputs change.
     *
     * @param list<string> $devices
     * @return list<string>
     */
    public function showing(DOMElement $element, array $devices): array
    {
        $key = implode("\0", $devices);
        if (isset($this->ancestry[$element]['showing'][$key])) {
            return $this->ancestry[$element]['showing'][$key];
        }
        $parent = $element->parentNode;
        $showing = $parent instanceof DOMElement ? $this->showing($parent, $devices) : $devices;
        $only = $element->getAttribute(CaptureEvidence::DEVICE_ONLY);
        if ('' !== $only) {
            $showing = array_intersect($showing, SourceDom::tokens($only));
        }
        $showing = array_values(array_diff($showing, SourceDom::tokens($element->getAttribute(CaptureEvidence::DEVICE_HIDE))));
        if ($element->isConnected) {
            $this->ancestry[$element] ??= array('showing' => array(), 'document' => $this->documentDevice($element));
            $this->ancestry[$element]['showing'][$key] = $showing;
        }
        return $showing;
    }

    /**
     * Whether a device can show anything in the element's text colour. It
     * cannot where the element is a wrapper without classes or a look of its
     * own there, and all it holds is hidden or fully transparent: a colour
     * the device replaces on it is then no other look.
     */
    public function paintsText(DOMElement $element, string $device): bool
    {
        if ( ! $element->hasAttribute(CaptureEvidence::DEVICE_INLINE) ) {
            return true;
        }
        $style = $this->deviceInline($element, $device);
        $classes = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        $classes = is_array($classes) ? $classes[$device] ?? null : $element->getAttribute('class');
        if ( ( 'contents' !== ( $style['display'] ?? '' ) && array( 'position' => 'absolute', 'inset' => '0' ) !== $style ) || ! is_string($classes) || '' !== trim($classes) ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( array() !== $this->showing($child, array( $device ))
                    && ! ( is_numeric($opacity = $this->deviceInline($child, $device)['opacity'] ?? '') && 0.0 === (float) $opacity )
                    && $this->paintsText($child, $device) ) {
                    return true;
                }
            } elseif ( $child instanceof \DOMText && '' !== trim($child->data) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> The declarations of the inline style a device replaces the element's with. */
    private function deviceInline(DOMElement $element, string $device): array
    {
        $record = json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        $style = is_array($record) ? $record[$device] ?? null : null;

        return is_string($style) ? array_map(CssValueInspector::comparable(...), SourceDeclarations::parse($style)) : array();
    }

    private function documentDevice(DOMElement $element): ?string
    {
        if (isset($this->ancestry[$element])) {
            return $this->ancestry[$element]['document'];
        }
        if ($element->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT)) {
            return $element->getAttribute(CaptureEvidence::DEVICE_DOCUMENT);
        }
        $parent = $element->parentNode;
        return $parent instanceof DOMElement ? $this->documentDevice($parent) : null;
    }

    /**
     * The device whose document holds the element, and the devices that show
     * another document instead: their own, or the desktop's when they have
     * none. A sheet gated to another document never matches this copy, so its
     * silence here is not another value. Markup the devices share has no such
     * document and is read as the desktop's.
     *
     * @param list<string> $devices
     * @return array{0: string, 1: list<string>}
     */
    public function of(DOMElement $element, array $devices): array
    {
        $own = '';
        for ( $node = $element; $node instanceof DOMElement && '' === $own; $node = $node->parentNode ) {
            $own = SourceDom::attr($node, CaptureEvidence::DEVICE_DOCUMENT);
        }
        $document = $element->ownerDocument;
        if ( '' === $own || null === $document ) {
            return array( 'desktop', array() );
        }
        if ( ! isset($this->deviceDocuments[ $document ]) ) {
            $documents = array();
            foreach ( $document->getElementsByTagName('*') as $candidate ) {
                if ( $candidate->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) ) {
                    $documents[ $candidate->getAttribute(CaptureEvidence::DEVICE_DOCUMENT) ] = true;
                }
            }
            $this->deviceDocuments[ $document ] = array_keys($documents);
        }

        $documents = $this->deviceDocuments[ $document ];

        return array( $own, array_values(array_filter(
            $devices,
            static fn (string $device): bool => $own !== ( in_array($device, $documents, true) ? $device : 'desktop' )
        )) );
    }
}
