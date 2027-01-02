<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\NavigationBlockNormalizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/**
 * Compiles a document's header and footer landmarks into reusable
 * template-part artifacts.
 */
final class GlobalShellArtifacts
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly Runtime $runtime,
        private readonly HtmlTransformerSession $session,
        private readonly NavigationBlockNormalizer $navigationBlockNormalizer
    ) {
    }

    /**
     * Convert reusable document shell interiors through the same transformer
     * state as the full page so projected selector identities remain canonical.
     *
     * @return array<int, array<string, mixed>>
     */
    public function globalShellArtifacts(DOMElement $body, string $source, bool $removeFromContent = false, int $contextDepth = 0): array
    {
        $artifacts = array();
        $removals = array();
        // A shell compiled inside its source ancestor context sits below that
        // many single-child wrappers; the wrappers only supply style context.
        $container = $body;
        for ( $depth = 0; $depth < $contextDepth; ++$depth ) {
            $children = array();
            foreach ( $container->childNodes as $child ) if ( $child instanceof DOMElement ) $children[] = $child;
            if ( 1 !== count($children) ) return $artifacts;
            $container = $children[0];
        }
        $masthead = false;
        foreach ( $container->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $area = ShellLandmarkPolicy::elementLandmarkKind($child);
            if ( ! in_array($area, array( 'header', 'footer' ), true) ) {
                continue;
            }
            if ( 'header' === $area ) {
                $navigates = self::holdsNavigation($child);
                // A document heading makes this a page introduction, not reusable chrome.
                // It remains editable with the page even when authored in a header landmark.
                // So is a header without navigation after the masthead that has it:
                // a section heading (a hero, a call-out band) between page sections.
                if ( ! $navigates && ( $masthead || 0 < $child->getElementsByTagName('h1')->length ) ) {
                    continue;
                }
                $masthead = $masthead || $navigates;
            }

            // The landmark converts like any other element, so its group
            // carries the same resolved block supports and carrier classes on
            // every route whether or not an app frame wraps it. That group is
            // the landmark box: the template part renders exactly it.
            $shellFallbacks = array();
            $convert = function () use ($child, &$shellFallbacks): mixed {
                return $this->tree->element($child, $shellFallbacks, true);
            };
            // The page converts a landmark it keeps a second time. A control
            // the first pass marked retained would lose its subject classes
            // in the page copy, and a binding on that copy its anchor.
            $converted = $removeFromContent
                ? $convert()
                : $this->session->authorSelectorProjectionState()->withoutRetainingSourcePaths($convert);
            $converted = null === $converted ? array() : (isset($converted['blockName']) ? array($converted) : $converted);
            $converted = $this->navigationBlockNormalizer->normalize($converted, $this->session->transformationProvenanceState()->sources(), $this->session->transformationProvenanceState()->sourceBaseHiddenStates(), $this->session->transformationProvenanceState()->sourceCollapsedWrapperHiddenStates());
            if ( 1 === count($converted) && (
                ('core/group' !== ($converted[0]['blockName'] ?? null) && $area === ($converted[0]['attrs']['tagName'] ?? null))
                || self::isDeviceTaggedBox($child, $converted[0])
            ) ) {
                // A landmark block of its own (a scroll-state carrier, or the
                // layout shell of a device-tagged landmark) is the box.
                $bindingBlocks = $converted;
                $markup = $this->runtime->serializeBlocks($bindingBlocks);
            } else {
                $wrapper = 1 === count($converted) && 'core/group' === ($converted[0]['blockName'] ?? null)
                    ? $converted[0]
                    : $this->blocks->createBlock('core/group', array(), $converted, $child);
                $wrapperAttrs = ArrayField::array($wrapper, 'attrs');
                $wrapperAttrs['tagName'] = $area;
                $bindingBlocks = array($this->blocks->createBlock('core/group', $wrapperAttrs, $wrapper['innerBlocks'] ?? array(), $child));
                $markup = $this->runtime->serializeBlocks($bindingBlocks);
            }
            if ( '' === trim($markup) ) {
                continue;
            }
            $artifacts[] = array(
                '_binding_blocks' => $bindingBlocks,
                '_binding_source_selector' => SourceDom::elementSelector($child),
                'source_path' => $source . '#' . $area,
                'slug' => $area,
                'title' => ucfirst($area),
                'area' => $area,
                'body_format' => 'blocks',
                'block_markup' => $markup,
                'source_selector' => strtolower($child->tagName),
                'source_hash' => hash('sha256', SourceDom::outerHtml($child)),
                'placement' => array('kind' => 'entry_shell', 'source_path' => $source, 'template_slugs' => array('front-page')),
            );
            // A successfully projected global shell is owned by the template part,
            // not duplicated in the entry page's post-content markup.
            if ($removeFromContent) $removals[] = $child;
        }

        foreach ($removals as $child) $child->parentNode?->removeChild($child);

        return $artifacts;
    }

    /**
     * Whether a block is the layout shell a device-tagged landmark lowers to.
     * Its outermost wrapper is then the landmark element itself, unlike the
     * shell of a tagged element inside a landmark that has no box of its own.
     *
     * @param array<string, mixed> $block
     */
    private static function isDeviceTaggedBox(DOMElement $landmark, array $block): bool
    {
        if ( ! SourceDom::isDeviceVisibilityCarrier($landmark) || ! str_ends_with((string) ($block['blockName'] ?? ''), '/layout-shell') ) {
            return false;
        }
        $wrapper = $block['attrs']['wrappers'][0] ?? null;
        if ( ! is_array($wrapper) || strtolower($landmark->tagName) !== ($wrapper['tagName'] ?? null) ) {
            return false;
        }
        foreach ( array( CaptureEvidence::DEVICE_ONLY, CaptureEvidence::DEVICE_HIDE ) as $name ) {
            if ( $landmark->getAttribute($name) !== (string) ($wrapper['attributes'][$name] ?? '') ) {
                return false;
            }
        }
        return true;
    }

    private static function holdsNavigation(DOMElement $element): bool
    {
        if ( 0 < $element->getElementsByTagName('nav')->length ) {
            return true;
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( 'navigation' === strtolower(trim(SourceDom::attr($descendant, 'role'))) ) {
                return true;
            }
        }
        return false;
    }
}
