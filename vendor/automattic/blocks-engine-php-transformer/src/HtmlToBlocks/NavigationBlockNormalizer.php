<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Reconciles responsive source-navigation variants before and after conversion.
 */
final class NavigationBlockNormalizer
{
    /** @var callable(string): string */
    private $normalizeLabel;

    /** @param callable(string): string $normalizeLabel */
    public function __construct(callable $normalizeLabel)
    {
        $this->normalizeLabel = $normalizeLabel;
    }

    public function hydrateDuplicateSubmenus(DOMElement $body): void
    {
        $variants = array();
        foreach ( $body->getElementsByTagName('li') as $item ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }

            $id = trim($item->getAttribute('id'));
            $anchor = $this->directItemAnchor($item);
            if ( '' === $id || ! $anchor instanceof DOMElement ) {
                continue;
            }

            $label = ($this->normalizeLabel)($anchor->textContent ?? '');
            if ( '' === $label ) {
                continue;
            }

            $variants[$id . '|' . $label][] = $item;
        }

        foreach ( $variants as $items ) {
            if ( 2 > count($items) ) {
                continue;
            }

            $sourceCarriers = array();
            $sourceLinkCount = 0;
            foreach ( $items as $item ) {
                $carriers = $this->directSubmenuCarriers($item);
                $linkCount = 0;
                foreach ( $carriers as $carrier ) {
                    $linkCount += $carrier->getElementsByTagName('a')->length;
                }
                if ( $linkCount > $sourceLinkCount ) {
                    $sourceCarriers = $carriers;
                    $sourceLinkCount = $linkCount;
                }
            }

            if ( 0 === $sourceLinkCount ) {
                continue;
            }

            foreach ( $items as $item ) {
                if ( array() !== $this->directSubmenuCarriers($item) ) {
                    continue;
                }
                foreach ( $sourceCarriers as $carrier ) {
                    $item->appendChild($carrier->cloneNode(true));
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @param array<int, bool> $sourceBaseHiddenStates
     * @param array<int, bool> $sourceCollapsedWrapperHiddenStates
     * @return array<int, array<string, mixed>>
     */
    public function normalize(array $blocks, array $sourceProvenance, array $sourceBaseHiddenStates, array $sourceCollapsedWrapperHiddenStates = array()): array
    {
        $seen = array();
        $this->sourceCollapsedWrapperHiddenStates = $sourceCollapsedWrapperHiddenStates;
        return $this->normalizeRecursive($blocks, $seen, $sourceProvenance, $sourceBaseHiddenStates, false);
    }

    /** @var array<int, bool> */
    private array $sourceCollapsedWrapperHiddenStates = array();

    /**
     * A wrapper that hides the kept copy at the collapsed viewport stays a
     * group around core/navigation, so that copy cannot serve the collapsed
     * viewport. A duplicate whose wrappers stay visible there is that
     * viewport's only menu, not a redundant copy.
     *
     * @param array<string, mixed> $kept
     * @param array<string, mixed> $duplicate
     */
    private function servesViewportKeptCopyCannot(array $kept, array $duplicate): bool
    {
        return $this->wrapperHiddenAtCollapsedViewport($kept) && ! $this->wrapperHiddenAtCollapsedViewport($duplicate);
    }

    /**
     * A copy that took over a source menu toggle's slot opens the menu through
     * Core's overlay. A kept copy that never collapses has no opener, so it
     * cannot stand in for that control.
     *
     * @param array<string, mixed> $kept
     * @param array<string, mixed> $duplicate
     */
    private function opensWhereKeptCopyCannot(array $kept, array $duplicate): bool
    {
        $classNames = preg_split('/\s+/', (string) ($duplicate['attrs']['className'] ?? '')) ?: array();

        return 'never' === ($kept['attrs']['overlayMenu'] ?? 'mobile')
            && in_array($duplicate['attrs']['overlayMenu'] ?? 'mobile', array( 'mobile', 'always' ), true)
            && in_array(self::NATIVE_RESPONSIVE_NAVIGATION_CLASS, $classNames, true);
    }

    /**
     * The device limits a block states itself. A menu shown only on phones
     * cannot stand in for the desktop's own menu, whatever links they share.
     *
     * @param array<string, mixed> $block
     * @return array<string, true>
     */
    private function deviceLimits(array $block): array
    {
        $limits = array();
        foreach ( preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array() as $className ) {
            if ( str_starts_with($className, EngineMarker::DEVICE_ONLY_CLASS_PREFIX) || str_starts_with($className, EngineMarker::DEVICE_HIDE_CLASS_PREFIX) ) {
                $limits[$className] = true;
            }
        }
        foreach ( (array) ($block['attrs']['metadata']['blockVisibility']['viewport'] ?? array()) as $viewport => $visible ) {
            if ( false === $visible ) {
                $limits['viewport:' . $viewport] = true;
            }
        }

        return $limits;
    }

    /** Marks a core/navigation that replaces a source menu toggle in its slot. */
    private const NATIVE_RESPONSIVE_NAVIGATION_CLASS = 'blocks-engine-native-responsive-navigation';

    /** @param array<string, mixed> $block */
    private function wrapperHiddenAtCollapsedViewport(array $block): bool
    {
        $provenanceId = $block['_source_provenance_id'] ?? null;
        return is_int($provenanceId) && true === ($this->sourceCollapsedWrapperHiddenStates[$provenanceId] ?? false);
    }

    private function directItemAnchor(DOMElement $item): ?DOMElement
    {
        foreach ( $item->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) ) {
                return $child;
            }
        }

        return null;
    }

    /** @return array<int, DOMElement> */
    private function directSubmenuCarriers(DOMElement $item): array
    {
        $carriers = array();
        foreach ( $item->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || 'a' === strtolower($child->tagName) ) {
                continue;
            }
            if ( 0 < $child->getElementsByTagName('a')->length
                && ( 0 < $child->getElementsByTagName('ul')->length || 0 < $child->getElementsByTagName('ol')->length )
            ) {
                $carriers[] = $child;
            }
        }

        return $carriers;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, array<string, mixed>> $seen
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @param array<int, bool> $sourceBaseHiddenStates
     * @param array<string, true> $ancestorLimits
     * @return array<int, array<string, mixed>>
     */
    private function normalizeRecursive(array $blocks, array &$seen, array $sourceProvenance, array $sourceBaseHiddenStates, bool $preserveDisclosureNavigation, array $ancestorLimits = array()): array
    {
        if (!$preserveDisclosureNavigation) $blocks = $this->preferVisibleSiblings($this->mergeDeviceMenuPairs($blocks), $sourceBaseHiddenStates);
        $deduplicated = array();
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }

            $limits = $ancestorLimits + $this->deviceLimits($block);
            if ( ! empty($block['innerBlocks']) && is_array($block['innerBlocks']) ) {
                // Each responsive document is displayed independently. A menu
                // in a hidden sibling document cannot replace this one's menu.
                $variantSeen = array();
                $childSeen =& $seen;
                if ( $this->isDocumentVariant($block) ) {
                    $childSeen =& $variantSeen;
                }
                $block['innerBlocks'] = $this->normalizeRecursive(
                    $block['innerBlocks'],
                    $childSeen,
                    $sourceProvenance,
                    $sourceBaseHiddenStates,
                    $preserveDisclosureNavigation || $this->isNativeDisclosure($block) || $this->isDialogShell($block),
                    $limits
                );
                $block = $this->reconcileInnerContentChildPlaceholders($block);
            }

            if ( 'core/navigation' === ($block['blockName'] ?? '') ) {
                $signature = $this->signature($block);
                if ( ! $preserveDisclosureNavigation && '' !== $signature && isset($seen[$signature])
                    && ( $this->isMobileDuplicate($block, $sourceProvenance) || $this->startsHidden($block, $sourceBaseHiddenStates) )
                    && ! $this->servesViewportKeptCopyCannot($seen[$signature], $block)
                    && ! $this->opensWhereKeptCopyCannot($seen[$signature], $block)
                    && array() === array_diff_key($seen[$signature]['limits'], $limits)
                ) {
                    continue;
                }
                if ( '' !== $signature && ! isset($seen[$signature]) ) {
                    $seen[$signature] = array(
                        '_source_provenance_id' => $block['_source_provenance_id'] ?? null,
                        'attrs' => array( 'overlayMenu' => $block['attrs']['overlayMenu'] ?? 'mobile' ),
                        'limits' => $limits,
                    );
                }
            }

            $deduplicated[] = $block;
        }

        return $deduplicated;
    }

    /**
     * Sibling phone and non-phone copies of one menu are core's collapsing
     * navigation. Keeping one menu keeps its links editable in one place. It
     * stays hidden only where both copies were hidden.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    private function mergeDeviceMenuPairs(array $blocks): array
    {
        $hiddenOn = static fn (array $block): array => array_keys(array_filter((array) ($block['attrs']['metadata']['blockVisibility']['viewport'] ?? array()), static fn (mixed $visible): bool => false === $visible));
        // Class-gated menus follow document identity, even for core viewport names.
        // Only viewport metadata can prove a width-collapsing pair.
        $selectedDocumentProfile = '/(?:^|\s)(?:' . preg_quote(EngineMarker::DEVICE_ONLY_CLASS_PREFIX, '/') . '|' . preg_quote(EngineMarker::DEVICE_HIDE_CLASS_PREFIX, '/') . ')/';
        $isNavigation = static fn (mixed $block): bool => is_array($block) && 'core/navigation' === ($block['blockName'] ?? '') && 1 !== preg_match($selectedDocumentProfile, (string) ($block['attrs']['className'] ?? ''));
        $phoneCopies = array();
        foreach ($blocks as $index => $block) {
            if ($isNavigation($block) && array() !== $hiddenOn($block) && !in_array('mobile', $hiddenOn($block), true)) {
                $phoneCopies[$this->signature($block)] ??= $index;
            }
        }
        foreach ($blocks as $index => $block) {
            if (!$isNavigation($block) || !in_array('mobile', $hiddenOn($block), true)) continue;
            $signature = $this->signature($block);
            if ('' === $signature || !isset($phoneCopies[$signature])) continue;
            $hiddenOnBoth = array_intersect($hiddenOn($block), $hiddenOn($blocks[$phoneCopies[$signature]]));
            unset($blocks[$phoneCopies[$signature]], $phoneCopies[$signature]);
            unset($blocks[$index]['attrs']['metadata']['blockVisibility']);
            if (array() !== $hiddenOnBoth) $blocks[$index]['attrs']['metadata']['blockVisibility']['viewport'] = array_fill_keys(array_values($hiddenOnBoth), false);
            if (array() === ($blocks[$index]['attrs']['metadata'] ?? array())) unset($blocks[$index]['attrs']['metadata']);
            $blocks[$index]['attrs']['overlayMenu'] = 'mobile';
        }
        return array_values($blocks);
    }

    /**
     * A dialog its trigger still opens owns its menu, as a native disclosure
     * does: without that copy the trigger would open an empty panel.
     */
    private function isDialogShell(array $block): bool
    {
        return is_array($block['attrs']['metadata']['blocksEngineDialog'] ?? null);
    }

    /** Native disclosures own their panels regardless of capture provenance. */
    private function isNativeDisclosure(array $block): bool
    {
        return 'core/details' === ($block['blockName'] ?? '');
    }

    private function isDocumentVariant(array $block): bool
    {
        $attributes = array(array('class' => $block['attrs']['className'] ?? ''));
        // Site compilation retains document roots as layout-shell wrappers,
        // rather than placing their source classes on the block itself.
        foreach ($block['attrs']['wrappers'] ?? array() as $wrapper) {
            if (is_array($wrapper['attributes'] ?? null)) $attributes[] = $wrapper['attributes'];
        }
        foreach ($attributes as $source) {
            if (preg_match(
                '/(?:^|\s)(?:' . preg_quote(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, '/') . '|' . preg_quote(CaptureEvidence::MOBILE_DOCUMENT_CLASS, '/') . '|site-document-variant-[a-z][a-z0-9_-]{0,31})(?:\s|$)/',
                (string) ($source['class'] ?? '')
            )) return true;
            $device = $source[EngineMarker::DEVICE_SCOPE_ATTRIBUTE] ?? $source[CaptureEvidence::DEVICE_DOCUMENT] ?? null;
            if (array_key_exists(CaptureEvidence::DOCUMENT_SCOPE, $source) && is_string($device)
                && preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $device)) return true;
        }
        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, bool> $sourceBaseHiddenStates
     * @return array<int, array<string, mixed>>
     */
    private function preferVisibleSiblings(array $blocks, array $sourceBaseHiddenStates): array
    {
        $preferred = array();
        $discarded = array();
        foreach ( $blocks as $index => $block ) {
            if ( ! is_array($block) || 'core/navigation' !== ($block['blockName'] ?? '') ) {
                continue;
            }

            $signature = $this->signature($block);
            if ( '' === $signature ) {
                continue;
            }

            if ( ! isset($preferred[$signature]) ) {
                $preferred[$signature] = $index;
                continue;
            }

            $previousIndex = $preferred[$signature];
            $previousHidden = $this->startsHidden($blocks[$previousIndex], $sourceBaseHiddenStates);
            $currentHidden = $this->startsHidden($block, $sourceBaseHiddenStates);
            if ( $previousHidden === $currentHidden ) {
                continue;
            }

            if ( $previousHidden ) {
                $discarded[$previousIndex] = true;
                $preferred[$signature] = $index;
            } else {
                $discarded[$index] = true;
            }
        }

        return array_values(array_filter($blocks, static fn (mixed $block, int $index): bool => ! isset($discarded[$index]), ARRAY_FILTER_USE_BOTH));
    }

    /** @param array<string, mixed> $block @param array<int, bool> $sourceBaseHiddenStates */
    private function startsHidden(array $block, array $sourceBaseHiddenStates): bool
    {
        $provenanceId = $block['_source_provenance_id'] ?? null;
        return is_int($provenanceId) && true === ($sourceBaseHiddenStates[$provenanceId] ?? false);
    }

    /** @param array<string, mixed> $block @param array<int, array<string, mixed>> $sourceProvenance */
    private function isMobileDuplicate(array $block, array $sourceProvenance): bool
    {
        $provenanceId = $block['_source_provenance_id'] ?? null;
        $source = is_int($provenanceId) ? ( $sourceProvenance[$provenanceId] ?? array() ) : array();
        $attributes = ArrayField::array($source, 'source_attributes');
        $context = ArrayField::array($source, 'context');
        $classNames = ArrayField::array($context, 'class_names');
        $ancestorClassNames = ArrayField::array($context, 'ancestor_class_names');

        // Identity is judged one class/id token at a time. A keyword proves a
        // mobile copy only when it shares its class with a navigation term:
        // breakpoint utilities key unrelated declarations to the same
        // vocabulary, and a visible footer nav under a container class like
        // `px-container-padding-mobile` is the page's own menu, not a drawer
        // copy of one already emitted.
        foreach ( $this->identityTokens($attributes, $classNames, $ancestorClassNames) as $token ) {
            if ( $this->namesResponsiveNavigationCopy($token) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<int, mixed> $classNames
     * @param array<int, mixed> $ancestorClassNames
     * @return list<string>
     */
    private function identityTokens(array $attributes, array $classNames, array $ancestorClassNames): array
    {
        $tokens = array();
        foreach ( array( (string) ($attributes['class'] ?? ''), (string) ($attributes['id'] ?? '') ) as $raw ) {
            foreach ( preg_split('/\s+/', strtolower(trim($raw))) ?: array() as $token ) {
                if ( '' !== $token ) {
                    $tokens[] = $token;
                }
            }
        }
        foreach ( array_merge($classNames, $ancestorClassNames) as $token ) {
            $token = strtolower(trim((string) $token));
            if ( '' !== $token ) {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Whether one class/id value names the branch a responsive (mobile,
     * collapsed, overlay…) copy of a navigation menu. The responsive word
     * must be corroborated by a navigation/menu term in the same class: the
     * words overlap with generic utilities (`overlay`, `collapsed`, and
     * breakpoint suffixes like the `mobile` in `px-container-padding-mobile`),
     * while `mobile-nav`, `overlay-menu`, or `nav-drawer` speak of a menu.
     */
    private function namesResponsiveNavigationCopy(string $token): bool
    {
        if ( ! preg_match('/(?:^|[^a-z0-9])(?:mobile|drawer|offcanvas|overlay|collapsed|hamburger|menu-panel|nav-panel)(?:[^a-z0-9]|$)/', $token) ) {
            return false;
        }

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:nav|navigation|menu|hamburger|drawer|offcanvas|panel)(?:[^a-z0-9]|$)/', $token);
    }

    /** @param array<string, mixed> $block @return array<string, mixed> */
    private function reconcileInnerContentChildPlaceholders(array $block): array
    {
        $innerBlocks = is_array($block['innerBlocks'] ?? null) ? array_values($block['innerBlocks']) : array();
        $innerContent = is_array($block['innerContent'] ?? null) ? array_values($block['innerContent']) : null;
        if ( null === $innerContent ) {
            return $block;
        }

        $placeholderCount = 0;
        $firstPlaceholderIndex = null;
        $lastPlaceholderIndex = null;
        foreach ( $innerContent as $index => $part ) {
            if ( null !== $part ) {
                continue;
            }

            ++$placeholderCount;
            $firstPlaceholderIndex ??= $index;
            $lastPlaceholderIndex = $index;
        }

        if ( count($innerBlocks) === $placeholderCount || null === $firstPlaceholderIndex || null === $lastPlaceholderIndex ) {
            return $block;
        }

        $opening = array_slice($innerContent, 0, $firstPlaceholderIndex);
        $closing = array_slice($innerContent, $lastPlaceholderIndex + 1);
        $block['innerBlocks'] = $innerBlocks;
        $block['innerContent'] = array_merge($opening, array_fill(0, count($innerBlocks), null), $closing);
        $block['innerHTML'] = implode('', array_map(static fn ($part): string => null === $part ? '' : (string) $part, array_merge($opening, $closing)));

        return $block;
    }

    /** @param array<string, mixed> $block */
    private function signature(array $block): string
    {
        $links = array();
        $this->collectLinks($block, $links);
        return implode('|', $links);
    }

    /** @param array<string, mixed> $block @param array<int, string> $links */
    private function collectLinks(array $block, array &$links): void
    {
        if ( in_array($block['blockName'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true) ) {
            $attrs = ArrayField::array($block, 'attrs');
            $links[] = ($this->normalizeLabel)((string) ($attrs['label'] ?? '')) . '>' . trim((string) ($attrs['url'] ?? ''));
        }

        foreach ( ArrayField::array($block, 'innerBlocks') as $innerBlock ) {
            if ( is_array($innerBlock) ) {
                $this->collectLinks($innerBlock, $links);
            }
        }
    }
}
