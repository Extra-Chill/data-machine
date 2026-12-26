<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\GeneratedBlockRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ContextTextPaint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlAttributeName;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use LogicException;

/**
 * Sole owner of wrapper coalescing: deciding whether a source `div` wrapper
 * around a single child block disappears in favor of that child
 * ({@see self::coalescedSingleGroupWrapper()}), whether a chain of such
 * wrappers folds into one generated layout-shell block
 * ({@see self::foldWrapperChain()}), and the structural bookkeeping both of
 * those depend on ({@see self::groupWrapperDescriptor()},
 * {@see self::selectorMatchingSurvivesWrapperCoalescing()}).
 *
 * Eligibility is built from named, individually inspectable
 * disqualification reasons ({@see self::coalescingDisposition()}), so the
 * reason a wrapper survived is visible.
 *
 * The proof-backed path ({@see self::proofBackedWrapperCoalescing()}) runs
 * before author-layout lowering and only carries a recorded layout-geometry
 * proof onto the wrapper's sole native child.
 *
 * Collaborators that are not wrapper-specific arrive injected: the sole
 * element child walk, image-only anchor classification and the script-state
 * guard as closures, and child conversion and block creation through the
 * `PatternTreeConverter` and `SourceBlockCreator` interfaces.
 */
final class WrapperCoalescer
{
    /**
     * @param Closure(DOMElement): ?DOMElement $soleElementChild
     * @param Closure(DOMElement): bool $isImageOnlyAnchor
     * @param Closure(DOMElement): bool $preservesScriptStateWrapper
     */
    public function __construct(
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly StyleResolver $styleResolver,
        private readonly SourceBlockCreator $createBlock,
        private readonly HtmlTransformerSession $session,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly Closure $soleElementChild,
        private readonly Closure $isImageOnlyAnchor,
        private readonly Closure $preservesScriptStateWrapper,
        private readonly PatternTreeConverter $tree
    ) {
    }

    private const LANDMARK_GROUP_TAGS = array('header', 'footer');

    // Semantic Groups have the same native transport as div Groups. Their tag
    // does not by itself justify replacing editable structure with a companion.
    private const NATIVE_GROUP_TAGS = array('div', 'main', 'section', 'article', 'aside');

    // Charge shared ancestry against the saved List View depth, not only
    // against the length of each uninterrupted single-child run. Use the
    // document policy: a stricter local cap creates needless non-core shells.
    private const MAX_NATIVE_WRAPPER_DEPTH = EditabilityPolicy::THRESHOLDS['max_nesting_depth'];

    private bool $wrapperBudgetExceeded = false;

    /** @param array<int, array<string, mixed>> $blocks @return array<int, array<string, mixed>> */
    public function compressProjectedGroupChains(array $blocks, int $depth = 1): array
    {
        if (1 === $depth) {
            $metrics = (new EditabilityReport())->fromBlocks($blocks)['metrics'];
            $this->wrapperBudgetExceeded = $metrics['wrapper_to_content_ratio'] > EditabilityPolicy::THRESHOLDS['wrapper_to_content_ratio'];
        }
        // Folding one sibling's chain lowers their parent only when every
        // sibling can come within the budget too, so siblings share the
        // height of the tallest of them at its most compressed.
        $siblingHeight = 1 < count($blocks) ? max(array_map(fn (array $block): int => $this->compressedBlockHeight($block), $blocks)) : null;
        return array_values(array_map(fn (array $block): array => $this->normalizeWrapperChain($block, $depth, $siblingHeight), $blocks));
    }

    /**
     * @param array<string, mixed> $block
     * @param ?int $siblingHeight The compressed height of the block's tallest sibling, itself included.
     * @return array<string, mixed>
     */
    private function normalizeWrapperChain(array $block, int $depth = 1, ?int $siblingHeight = null): array
    {
        $compressedHeight = $siblingHeight ?? $this->compressedBlockHeight($block);
        // Spend shared ancestry once before charging its depth to each branch.
        $ancestorChain = array();
        $cursor = $block;
        while (1 === count(ArrayField::array($cursor, 'innerBlocks')) && null !== ($descriptor = $this->foldableWrapperDescriptor($cursor))) {
            $ancestorChain[] = array('block' => $cursor, 'descriptor' => $descriptor);
            $cursor = $cursor['innerBlocks'][0];
        }
        // Native div/nav ancestry may retain its source boxes within the public
        // nesting budget; do not force it through generated shell transport.
        $nativeNavigationChain = ('div' === ($ancestorChain[0]['descriptor']['tagName'] ?? null)
                || ('nav' === ($ancestorChain[0]['descriptor']['tagName'] ?? null) && $this->isCapturedControlBox($cursor)))
            && array() !== array_filter($ancestorChain, static fn (array $entry): bool => 'nav' === $entry['descriptor']['tagName'])
            && array() === array_filter($ancestorChain, static fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'], array('div', 'nav'), true))
            && $depth - 1 + $this->nativeBlockHeight($block) <= EditabilityPolicy::THRESHOLDS['max_nesting_depth'];
        // Semantic-only ancestry is a local region, not a reason to lower
        // otherwise editable ancestors before its descendants normalize.
        $semanticRegion = 2 <= count($ancestorChain)
            && array() === array_filter($ancestorChain, static fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'] ?? null, array('main', 'section', 'article', 'aside'), true));
        $wrapperHeight = ($semanticRegion ? 0 : $depth - 1) + $this->nativeBlockHeight($block);
        // Mixed container/semantic runs retain their established compression
        // budget. Plain div chains can use the full document depth budget.
        $semanticTags = array('main', 'section', 'article', 'aside');
        $hasSemanticRegion = in_array($cursor['attrs']['tagName'] ?? null, $semanticTags, true)
            || array() !== array_filter($ancestorChain, static fn (array $entry): bool => in_array($entry['descriptor']['tagName'], $semanticTags, true));
        $depthBudget = $hasSemanticRegion && ! $semanticRegion ? 8 : self::MAX_NATIVE_WRAPPER_DEPTH;
        // A shell is only worth its non-core block when folding every chain
        // below could bring this branch within the document budget.
        if (WrapperDecision::ancestorChainCompression($nativeNavigationChain, count($ancestorChain), fn (): bool => ($wrapperHeight > $depthBudget
                || count($ancestorChain) >= self::MAX_NATIVE_WRAPPER_DEPTH)
                && $depth - 1 + $compressedHeight <= self::MAX_NATIVE_WRAPPER_DEPTH)->isFold()) {
            return $this->foldWrapperChain($ancestorChain, $this->normalizeWrapperChain($cursor, $depth + 1));
        }

        $candidate = $this->collectWrapperChain($block, $depth);
        $chain = $candidate['chain'];
        $terminal = $candidate['terminal'];
        // A group chain around a core block already has a native representation:
        // nested core/group wrappers keep every id and class, editable with
        // core tools. Fold it into a generated companion only when native
        // nesting would breach an editability budget, or around
        // non-core terminals that need shell transport.
        $terminalName = (string) ($terminal['blockName'] ?? '');
        // A branch that stays over budget once every chain in it folds gains
        // nothing from a shell: native nesting is within budget for it.
        $withinDepthBudget = $depth + count($chain) - 1 + $this->nativeBlockHeight($terminal) <= EditabilityPolicy::THRESHOLDS['max_nesting_depth']
            || $depth - 1 + $compressedHeight > EditabilityPolicy::THRESHOLDS['max_nesting_depth'];
        $nativeGroupTree = (('core/freeform' === $terminalName
                && (array() === ($terminal['innerBlocks'] ?? array())
                    || array() !== array_filter($terminal['innerBlocks'] ?? array(), static fn (array $child): bool => 'core/group' === ($child['blockName'] ?? null))))
            || (str_starts_with($terminalName, 'core/') && ! in_array($terminalName, array( 'core/freeform', 'core/html' ), true)))
            && ('core/freeform' === $terminalName
                || ('core/group' === $terminalName && array() === ($terminal['innerBlocks'] ?? array()))
                || array() === array_filter($chain, fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'] ?? null, (('div' === ($chain[0]['descriptor']['tagName'] ?? null) || ('nav' === ($chain[0]['descriptor']['tagName'] ?? null) && $this->isCapturedControlBox($terminal))) ? array('div', 'nav') : array('div')), true)))
            && $withinDepthBudget;
        // Native Group ancestors remain editable even when their terminal is a generated
        // block or an extraction slot. The terminal's transport does not require
        // transporting its native parent boxes in a generated shell too.
        // Inline-only fragments retain their existing shell transport. Source
        // boxes and authored blocks, unlike synthetic inline paragraphs, supply
        // independently editable structure for native ancestor Groups.
        $hasSourceBox = array() !== array_filter($terminal['innerBlocks'] ?? array(), static fn (array $child): bool =>
            ! str_contains((string) ($child['attrs']['className'] ?? ''), 'blocks-engine-synthetic-paragraph')
            || str_contains((string) ($child['attrs']['className'] ?? ''), 'blocks-engine-source-box-paragraph'));
        // A captured control owns its own runtime boundary. Keep its native
        // landmark ancestry, without changing transport for unrelated icons.
        $nativeTags = ('div' === ($chain[0]['descriptor']['tagName'] ?? null)
            || ('nav' === ($chain[0]['descriptor']['tagName'] ?? null) && $this->isCapturedControlBox($terminal))) ? array('div', 'nav') : array('div');
        // Extend native transport to semantic-only region chains, not mixed
        // chains whose inner containers already have established lowering.
        if (2 <= count($chain) && array() === array_filter($chain, static fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'] ?? null, array('main', 'section', 'article', 'aside'), true))) {
            $nativeTags = self::NATIVE_GROUP_TAGS;
        }
        $nativeGroupTree = $nativeGroupTree || (('core/freeform' !== $terminalName || $hasSourceBox)
            && array() === array_filter($chain, static fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'] ?? null, $nativeTags, true))
            && $withinDepthBudget);
        // The ratio budget belongs to the document, not each component. An
        // empty visual branch can have no content leaves while the complete
        // document is comfortably within budget; folding it buys no policy gain.
        if ($nativeGroupTree && $this->wrapperBudgetExceeded && 'core/freeform' === $terminalName && array() !== ($terminal['innerBlocks'] ?? array()) && 2 <= count($chain)) {
            $nativeMetrics = (new EditabilityReport())->fromBlocks(array($block))['metrics'];
            $nativeGroupTree = $nativeMetrics['wrapper_to_content_ratio'] <= EditabilityPolicy::THRESHOLDS['wrapper_to_content_ratio'];
        }
        $terminalIsShell = $this->sourceElementClassifier->isLayoutShellBlock($terminal);
        if (WrapperDecision::projectedChainFold($nativeGroupTree, count($chain), $terminalIsShell)->isFold()) {
            // Decide the parent's saved shape before normalizing descendants.
            // The chain becomes one level; using its old depth can needlessly
            // turn otherwise native descendants into generated shells.
            $folded = $this->foldWrapperChain($chain, $terminal);
            $folded['innerBlocks'] = $this->compressProjectedGroupChains($folded['innerBlocks'] ?? array(), $depth + 1);
            return $folded;
        }

        if (array() !== $chain) {
            $block['_wrapper_normalization_boundary'] = 'single_wrapper';
        } elseif (null !== $candidate['boundary']) {
            $block['_wrapper_normalization_boundary'] = $candidate['boundary'];
        }
        // Freeform is a conversion fragment, not a saved block level. Its
        // children serialize in place, just as nativeBlockHeight accounts for.
        if (is_array($block['innerBlocks'] ?? null)) $block['innerBlocks'] = $this->compressProjectedGroupChains($block['innerBlocks'], $depth + ('core/freeform' === ($block['blockName'] ?? null) ? 0 : 1));
        return $block;
    }

    /** @param array<string,mixed> $block */
    private function isCapturedControlBox(array $block): bool
    {
        return 'core/group' === ($block['blockName'] ?? null)
            && !empty($block['attrs']['metadata']['blocksEngineControlBox'][CaptureEvidence::DIALOG_TRIGGER]);
    }

    /** @param array<string,mixed> $block */
    private function containsResponsiveNavigation(array $block): bool
    {
        if ('core/navigation' === ($block['blockName'] ?? null)
            && in_array($block['attrs']['overlayMenu'] ?? null, array('mobile', 'always'), true)) return true;
        $children = ArrayField::array($block, 'innerBlocks');
        return 'core/group' === ($block['blockName'] ?? null)
            && 1 === count($children)
            && $this->containsResponsiveNavigation($children[0]);
    }

    /**
     * Levels a block occupies in the saved tree. A freeform chain terminal is
     * not saved itself: its children take its place.
     *
     * @param array<string,mixed> $block
     */
    private function nativeBlockHeight(array $block): int
    {
        $height = 0;
        foreach (ArrayField::array($block, 'innerBlocks') as $child) {
            if (is_array($child)) $height = max($height, $this->nativeBlockHeight($child));
        }

        return 'core/freeform' === ($block['blockName'] ?? null) ? $height : $height + 1;
    }

    /**
     * The fewest levels a block can occupy in the saved tree: every run of
     * foldable wrappers that {@see self::collectWrapperChain()} could fold
     * into one layout shell counts once. A branch deeper than the budget even
     * at this height stays over budget however its chains are saved.
     *
     * @param array<string,mixed> $block
     */
    private function compressedBlockHeight(array $block): int
    {
        $run = 0;
        $cursor = $block;
        $inner = array();
        while (null !== $this->foldableWrapperDescriptor($cursor)) {
            ++$run;
            $inner = ArrayField::array($cursor, 'innerBlocks');
            if (1 !== count($inner)) break;
            $cursor = $inner[0];
        }
        if (2 > $run) {
            $inner = ArrayField::array($block, 'innerBlocks');
            $own = 'core/freeform' === ($block['blockName'] ?? null) ? 0 : 1;
        } else {
            $own = 1;
        }
        $height = 0;
        foreach ($inner as $child) {
            if (is_array($child)) $height = max($height, $this->compressedBlockHeight($child));
        }

        return $own + $height;
    }

    /** @param array<string,mixed> $block @return array{chain:array<int,array{block:array<string,mixed>,descriptor:array<string,mixed>}>,terminal:array<string,mixed>,boundary:?string} */
    private function collectWrapperChain(array $block, int $depth = 1): array
    {
        $chain = array();
        $cursor = $block;
        while (1 === count(ArrayField::array($cursor, 'innerBlocks')) && null !== ($descriptor = $this->foldableWrapperDescriptor($cursor))) {
            $chain[] = array('block' => $cursor, 'descriptor' => $descriptor);
            $cursor = $cursor['innerBlocks'][0];
        }
        if (null !== ($descriptor = $this->foldableWrapperDescriptor($cursor))) {
            $chain[] = array('block' => $cursor, 'descriptor' => $descriptor);
            $terminal = array(
                'blockName' => 'core/freeform',
                'innerBlocks' => ArrayField::array($cursor, 'innerBlocks'),
            );
            return array('chain' => $chain, 'terminal' => $terminal, 'boundary' => null);
        }
        if (array() === $chain) return array('chain' => array(), 'terminal' => $cursor, 'boundary' => $this->wrapperBoundaryReason($cursor));
        return array('chain' => $chain, 'terminal' => $cursor, 'boundary' => $this->wrapperBoundaryReason($cursor));
    }

    /** @param array<string,mixed> $block */
    private function wrapperBoundaryReason(array $block): string
    {
        if (!in_array($block['blockName'] ?? null, array('core/group', 'core/columns', 'core/column'), true)) return 'non_wrapper_terminal';
        if (isset($block['_binding_token']) || $this->session->transformationProvenanceState()->isBindingAnchor($block['_source_provenance_id'] ?? null)) return 'binding_boundary';
        if ($this->hasIndependentWrapperOwnership($block)) return 'owned_wrapper';
        if (in_array(strtolower((string) ($block['attrs']['tagName'] ?? 'div')), array('ul', 'ol', 'li'), true)) return 'list_semantics';
        if (in_array(strtolower((string) ($block['attrs']['tagName'] ?? 'div')), self::LANDMARK_GROUP_TAGS, true)) return 'landmark_semantics';
        return 'serialization_unsafe';
    }

    /** @param array<string,mixed> $block @return array{tagName: string, attributes: array<string, string>, opening: string, closing: string}|null */
    private function foldableWrapperDescriptor(array $block): ?array
    {
        // A landmark stays its own group block: folded into a layout shell's
        // wrapper list, a header or footer (or a `role="main"` region, which
        // only its block name records) loses its block identity for the editor
        // and for shell extraction. A native grid or flex
        // layout is likewise an editor control the wrapper list cannot carry.
        if (!in_array($block['blockName'] ?? null, array('core/group'), true) || in_array($block['attrs']['layout']['type'] ?? null, array('grid', 'flex'), true) || isset($block['_binding_token']) || $this->session->transformationProvenanceState()->isBindingAnchor($block['_source_provenance_id'] ?? null) || $this->hasIndependentWrapperOwnership($block) || in_array(strtolower((string) ($block['attrs']['tagName'] ?? 'div')), array_merge(array('ul', 'ol', 'li'), self::LANDMARK_GROUP_TAGS), true) || ShellLandmarkPolicy::namesRoleOnlyLandmark(ArrayField::array($block, 'attrs'))) return null;
        // Responsive navigation is projected into the source opener's boxes.
        // Keep that landmark independently editable instead of hiding its
        // control ancestry in generated shell transport. Ordinary link menus
        // retain their existing folding and shared-template style contract.
        if ('nav' === strtolower((string) ($block['attrs']['tagName'] ?? 'div'))
            && array() !== array_filter(ArrayField::array($block, 'innerBlocks'), fn (array $child): bool =>
                'core/group' === ($child['blockName'] ?? null)
                && 'div' === ($child['attrs']['tagName'] ?? 'div')
                && $this->containsResponsiveNavigation($child))) return null;
        return $this->groupWrapperDescriptor($block);
    }

    /** @param array<string,mixed> $block */
    private function hasIndependentWrapperOwnership(array $block): bool
    {
        $attrs = ArrayField::array($block, 'attrs');
        // A dialog Group's identity includes its runtime shell and bindings.
        return $this->isCapturedControlBox($block)
            || !empty($attrs['metadata']['blocksEngineRuntimeAttributes'])
            || isset($attrs['metadata']['blocksEngineDialog'])
            || isset($attrs['metadata']['blocksEngineChoiceGroup'])
            || !empty($block['_editability_runtime_owned'])
            || !empty($block['_editability_visual_owned'])
            || !empty($attrs['backgroundColor'])
            || !empty($attrs['gradient'])
            || !empty($attrs['style'])
            || in_array($block['blockName'] ?? null, array('core/columns', 'core/column'), true);
    }

    /**
     * @param array<int,array{block:array<string,mixed>,descriptor:array<string,mixed>}> $chain
     * @param array<string,mixed> $terminal
     * @return array<string,mixed>
     */
    public function foldWrapperChain(array $chain, array $terminal): array
    {
        $terminalIsShell = $this->sourceElementClassifier->isLayoutShellBlock($terminal);
        $terminalBlocks = $terminalIsShell ? $terminal['innerBlocks'] : (is_array($terminal['innerBlocks'] ?? null) && 'core/freeform' === ($terminal['blockName'] ?? null) ? $terminal['innerBlocks'] : array($terminal));
        $wrappers = array_column($chain, 'descriptor');
        if ($terminalIsShell) $wrappers = array_merge($wrappers, ArrayField::array($terminal, '_layout_shell_wrappers'));
        $opening = implode('', array_column($wrappers, 'opening'));
        $closing = implode('', array_reverse(array_column($wrappers, 'closing')));
        $provenanceIds = array_values(array_filter(array_map(static fn (array $entry): mixed => $entry['block']['_source_provenance_id'] ?? null, $chain), 'is_int'));
        if ($terminalIsShell) $provenanceIds = array_merge($provenanceIds, ArrayField::array($terminal, '_source_provenance_ids'));
        $blockName = $this->generatedBlocks()->blockName('layout-shell');
        $this->generatedBlocks()->register(LayoutShellBlockGenerator::class, (new LayoutShellBlockGenerator())->definition($blockName));
        return array_filter(array(
            'blockName' => $blockName,
            'attrs' => array('wrappers' => array_map(static fn (array $wrapper): array => array('tagName' => $wrapper['tagName'], 'attributes' => $wrapper['attributes']), $wrappers)),
            'innerBlocks' => $terminalBlocks,
            'innerHTML' => $opening . $closing,
            'innerContent' => array_merge(array($opening), array_fill(0, count($terminalBlocks), null), array($closing)),
            '_source_provenance_ids' => $provenanceIds,
            '_layout_shell_wrappers' => $wrappers,
            '_editability_runtime_owned' => (bool) array_filter($chain, static fn (array $entry): bool => !empty($entry['block']['_editability_runtime_owned'])) || ($terminalIsShell && !empty($terminal['_editability_runtime_owned'])),
            '_editability_visual_owned' => (bool) array_filter($chain, static fn (array $entry): bool => !empty($entry['block']['_editability_visual_owned'])) || ($terminalIsShell && !empty($terminal['_editability_visual_owned'])),
        ), static fn (mixed $value): bool => false !== $value && array() !== $value);
    }

    /** @var array<string, array{tagName: string, attributes: array<string, string>, opening: string}|null> */
    private array $parsedWrapperCache = array();

    /** @param array<string, mixed> $block @return array{tagName: string, attributes: array<string, string>, opening: string, closing: string}|null */
    public function groupWrapperDescriptor(array $block): ?array
    {
        // Selector-hook hosts must stay independently editable, not become a
        // generated layout-shell together with their grid/flex item child.
        if ( ! empty($block['_native_custom_wrapper_hook']) ) {
            return null;
        }
        $content = ArrayField::array($block, 'innerContent');
        $opening = is_string($content[0] ?? null) ? $content[0] : '';
        $last = array() === $content ? null : $content[array_key_last($content)];
        $closing = is_string($last) ? $last : '';
        $children = ArrayField::array($block, 'innerBlocks');
        if (count($content) !== count($children) + 2 || array_slice($content, 1, -1) !== array_fill(0, count($children), null)) {
            return null;
        }
        if (! preg_match('/^<([a-z][a-z0-9-]*)\b/i', $opening, $match) || '' === $closing) {
            return null;
        }
        $cacheKey = $opening . "\0" . $closing;
        if (! array_key_exists($cacheKey, $this->parsedWrapperCache)) {
            $tagName = strtolower($match[1]);
            $document = HtmlSerialization::parseFragment('<body>' . $opening . $closing . '</body>');
            $element = $document->getElementsByTagName($tagName)->item(0);
            $parsed = null;
            if ($element instanceof DOMElement) {
                $attributes = array();
                $changed = false;
                foreach ( iterator_to_array($element->attributes ?? array()) as $attribute ) {
                    $value = SourceDom::safeSourceAttribute($element, $attribute->nodeName, (string) $attribute->nodeValue);
                    if ( null === $value || HtmlAttributeName::isIntegerKey($attribute->nodeName) ) {
                        $changed = true;
                    } else {
                        $attributes[strtolower($attribute->nodeName)] = $value;
                        if ( $value !== $attribute->nodeValue ) {
                            $changed = true;
                        }
                    }
                }
                $parsed = array('tagName' => $tagName, 'attributes' => $attributes, 'opening' => $changed
                    ? '<' . $tagName . HtmlSerialization::attributes($attributes, array_keys($attributes)) . '>'
                    : $opening);
            }
            // Bound lifetime memory for long-lived compile sessions.
            if (count($this->parsedWrapperCache) >= 256) array_shift($this->parsedWrapperCache);
            $this->parsedWrapperCache[$cacheKey] = $parsed;
        }
        $parsed = $this->parsedWrapperCache[$cacheKey];
        if (null === $parsed) return null;
        $tagName = $parsed['tagName'];
        $attributes = $parsed['attributes'];
        // Attribute-only carriers may project core editor styles. A shell must
        // already render every geometry token on this exact saved wrapper.
        preg_match_all('/(?:^|\s)(be-inline-geometry-[^\s]+)/', (string) ($block['attrs']['className'] ?? ''), $geometryClasses);
        $savedClasses = SourceDom::tokens((string) ($attributes['class'] ?? ''));
        if (array_diff($geometryClasses[1], $savedClasses)) {
            return null;
        }
        if (!$this->sourceElementClassifier->isLayoutShellSerializableStyle((string) ($attributes['style'] ?? ''))) {
            return null;
        }
        return array('tagName' => $tagName, 'attributes' => $attributes, 'opening' => $parsed['opening'], 'closing' => $closing);
    }

    /**
     * The disposition {@see coalescedSingleGroupWrapper()} would act on,
     * without building the replacement block. Exposed so each named
     * disqualification reason is directly inspectable and testable on its
     * own, instead of only observable indirectly through a null/array
     * return.
     *
     * @param array<string, mixed> $childBlock
     */
    public function coalescingDisposition(DOMElement $element, array $childBlock): WrapperDisposition
    {
        return $this->decision()->resolve($element, $childBlock)['disposition'];
    }

    private ?WrapperDecision $decision = null;

    /** The guard table that owns every single-child keep/drop decision. */
    public function decision(): WrapperDecision
    {
        return $this->decision ??= new WrapperDecision(
            $this,
            $this->sourceElementClassifier,
            $this->runtimeIslands,
            $this->styleResolver,
            $this->preservesScriptStateWrapper,
            $this->session->wrapperRefusalLedger()
        );
    }

    /** @var array<string, true> */
    private array $inheritedTextCarriers = array();

    /**
     * Text-only wrappers have no box to project. Resolve along the source
     * chain, rather than merging carrier classes: inheritance is not a
     * specificity contest between the disappearing ancestors.
     *
     * @param array<string, mixed> $childBlock
     * @return array<string, mixed>|null
     */
    private function coalescedInheritedTextWrapper(DOMElement $element, array $childBlock): ?array
    {
        if (null !== $this->decision()->inheritedTextWrapper($element, $childBlock)) return null;
        $chain = array($element);
        $leaf = ($this->soleElementChild)($element);
        while ($leaf instanceof DOMElement && $this->isInheritedTextWrapper($leaf)) {
            $next = ($this->soleElementChild)($leaf);
            // Keep the last wrapper boundary needed by descendant selectors.
            if (! $next instanceof DOMElement || ! $this->selectorMatchingSurvivesWrapperCoalescing($element, $next, true)) break;
            $chain[] = $leaf;
            $leaf = $next;
        }
        if (null !== $this->decision()->inheritedTextLeaf($element, $childBlock, $leaf) || ! $leaf instanceof DOMElement) return null;
        $chain[] = $leaf;
        $values = array();
        foreach ($chain as $node) {
            foreach ($this->inheritedWrapperDeclarations($node) as $name => $value) {
                if (! $this->isInheritedTextProperty($name)) continue;
                if (in_array(CssValueInspector::comparable($value), array('inherit', 'unset'), true)) continue;
                $values = SourceDeclarations::merge($values, array($name => $value));
            }
        }
        $attrs = ArrayField::array($childBlock, 'attrs');
        // Serialized comment attrs omit a link-leading paragraph's content (see
        // BlockFactory::commentAttrs()); restore it from the saved markup so the
        // coalesced paragraph keeps its link.
        if ('core/paragraph' === ($childBlock['blockName'] ?? '') && ! array_key_exists('content', $attrs) && null !== ($content = BlockFactory::paragraphContent($childBlock))) $attrs['content'] = $content;
        $textAlign = $attrs['style']['typography']['textAlign'] ?? $attrs['align'] ?? null;
        if (isset($textAlign, $values['text-align']) && $textAlign === CssValueInspector::comparable($values['text-align'])) unset($values['text-align']);
        if (! $this->decision()->inheritedTextValues($element, $values)->isCoalesce()) return null;
        $carrier = $this->styleResolver->inheritedTextCarrier($values);
        $wrapperAttrs = $this->styleResolver->presentationAttributes($element);
        foreach (array('fontSize', 'fontFamily', 'textColor', 'align') as $attribute) {
            if (! isset($attrs[$attribute]) && isset($wrapperAttrs[$attribute])) $attrs[$attribute] = $wrapperAttrs[$attribute];
        }
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        $classes = array_values(array_filter($classes, fn (string $name): bool => ! isset($this->inheritedTextCarriers[$name])));
        $attrs['className'] = SourceDom::mergeClassNames(implode(' ', $classes), $carrier, ...array_map(static fn (DOMElement $node): string => SourceDom::attr($node, 'class'), array_slice($chain, 0, -1)));
        if ('' !== $carrier) $this->inheritedTextCarriers[$carrier] = true;
        return $this->createBlock->createBlock((string) $childBlock['blockName'], $attrs, $childBlock['innerBlocks'] ?? array(), $leaf);
    }

    /** @return array<string, string> */
    private function inheritedWrapperDeclarations(DOMElement $element): array
    {
        return SourceDeclarations::merge(
            $this->matchingAuthorDeclarations($element),
            SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element))
        );
    }

    private function isInheritedTextProperty(string $name): bool
    {
        return str_starts_with($name, 'font-') || in_array($name, array('font', 'white-space', 'text-wrap', 'text-wrap-mode', 'text-wrap-style', 'white-space-collapse', 'color', 'line-height', 'letter-spacing', 'word-spacing', 'text-align', 'text-transform', 'text-indent'), true);
    }

    public function isInheritedTextWrapper(DOMElement $element): bool
    {
        if ('div' !== strtolower($element->tagName)
            || SourceDom::hasClass($element, 'wp-block-group')
            || ! ($this->soleElementChild)($element) instanceof DOMElement
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || $this->sourceElementClassifier->hasMotionStructureToken($element)
            || $this->isDirectChildOfStructuralLayout($element)
            || array() !== $this->interactiveAttributes($element)
        ) return false;
        foreach ($element->childNodes as $node) {
            if (XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue)) return false;
        }
        foreach (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::authoredAttributes($element) as $attribute) {
            if (! in_array(strtolower($attribute->nodeName), array('class', 'style', 'data-node-view-wrapper', 'data-node-view-content', 'data-node-view-content-inner'), true)) return false;
        }
        foreach ($this->session->authorStyleRuleCandidates($element) as $rule) {
            if (str_contains($rule['selector'], '>')) return false;
        }
        $declarations = $this->inheritedWrapperDeclarations($element);
        // Editor node-view wrappers remain transparent after source normalization
        // removes an empty style attribute. Do not use reset declarations as the
        // only evidence that such a wrapper can fold.
        if (array() === $declarations
            && ! ($this->soleElementChild)($element)->hasAttribute('data-node-view-wrapper')
            && ! $element->hasAttribute('data-node-view-wrapper')
            && ! $element->hasAttribute('data-node-view-content')
            && ! $element->hasAttribute('data-node-view-content-inner')
            && ! $element->hasAttribute('style')) return false;
        // A zero-width border paints nothing, and with no border or padding
        // box-sizing cannot change the box, so a universal reset is inert here.
        $zeroWidthBorder = (new StyleAttributeMapper())->allBorderWidthsZero($declarations);
        foreach ($declarations as $name => $value) {
            // This invalid spelling has no rendering effect and no carrier.
            if ('whitespace' === $name || $this->isInheritedTextProperty($name)) continue;
            if ('box-sizing' === $name || ($zeroWidthBorder && preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $name))) continue;
            if (in_array($name, array('width', 'height'), true) && '100%' === CssValueInspector::comparable($value)) {
                $parent = $element->parentNode;
                if (! $parent instanceof DOMElement) return false;
                $parentStyle = $this->styleResolver->structuralPresentationDeclarations($parent);
                if (! in_array(CssValueInspector::comparable((string) ($parentStyle['display'] ?? 'block')), array('', 'block'), true)
                    || ! in_array(CssValueInspector::comparable((string) ($parentStyle['position'] ?? 'static')), array('', 'static', 'relative'), true)) return false;
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * A wrapper that preserves script-observed state stays its own group.
     *
     * @param array<string, mixed> $childBlock @return array<string, mixed>|null
     * @see self::coalescingDisposition() for the named disqualification reasons.
     */
    public function coalescedSingleGroupWrapper(DOMElement $element, array $childBlock): ?array
    {
        if ( null !== $this->decision()->preflight($element, $childBlock) ) {
            return null;
        }
        $textWrapper = $this->coalescedInheritedTextWrapper($element, $childBlock);
        if (null !== $textWrapper) return $textWrapper;
        $absorbed = $this->absorbedNeutralChild($element, $childBlock);
        if (null !== $absorbed) return $absorbed;
        $resolution = $this->decision()->resolve($element, $childBlock);
        if ( ! $resolution['disposition']->isCoalesce() ) {
            return $this->absorbedPaddingShell($element, $childBlock)
                ?? $this->restatedWrapperFold($element, $childBlock);
        }
        $proof = $resolution['proof'];
        $attrs = $resolution['attrs'];
        $sourceChild = $resolution['source_child'];

        $childAttrs = ArrayField::array($childBlock, 'attrs');
        $childAttrs['className'] = null === $proof
            ? SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), (string) ($childAttrs['className'] ?? ''), ...SourceDom::classNames($element))
            : SourceDom::mergeClassNames((string) ($childAttrs['className'] ?? ''), $this->layoutGeometryProofCarrier($proof));
        $transferredTag = $this->transferableGroupTag(strtolower($element->tagName));
        if ( null !== $transferredTag && 'core/group' === ($childBlock['blockName'] ?? null) && ! isset($childAttrs['tagName']) ) {
            $childAttrs['tagName'] = $transferredTag;
        }
        $childAttrs = array_filter($childAttrs, static fn (mixed $value): bool => ! is_string($value) || '' !== trim($value));
        if (null !== $proof) $this->session->layoutGeometryState()->recordProof($proof);

        return $this->createBlock->createBlock((string) $childBlock['blockName'], $childAttrs, $childBlock['innerBlocks'] ?? array(), $sourceChild);
    }

    private ?RestatedWrapperFold $restatementProof = null;

    /**
     * A wrapper the coalescing guards kept, folded into its only child by
     * restating its consumed class and id there (#7505). The wrapper's
     * classes join the child's, a referenced id becomes the child's anchor,
     * a consumed attribute moves onto the child, and every author selector
     * that reached the child through the wrapper gains the compound arm that
     * still reaches it ({@see RestatedWrapperFold}). An unreferenced id and
     * inert attributes are dropped with the wrapper.
     *
     * @param array<string, mixed> $childBlock @return array<string, mixed>|null
     */
    private function restatedWrapperFold(DOMElement $element, array $childBlock): ?array
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        if (! $evidence->hasEvidence()) return null;
        $this->restatementProof ??= new RestatedWrapperFold($this->session, fn (string $property): bool => $this->isInheritedTextProperty($property));
        $this->restatedIdentity ??= new RestatedWrapperIdentity($this->session, $this->runtimeIslands);
        $decision = $this->decision()->restatedWrapperFold(
            $element,
            $childBlock,
            $evidence,
            $this->restatedIdentity,
            fn (DOMElement $wrapper, DOMElement $child, string $movedId, array $movedAttributes, array $projectedAttributes, array $chain, bool $rulesCompiled): array => $this->restatementProof->prove($wrapper, $child, $movedId, $movedAttributes, $evidence, $projectedAttributes, $chain, $rulesCompiled),
            static function (DOMElement $wrapper): bool {
                $parent = $wrapper->parentNode;
                return $parent instanceof DOMElement && in_array(strtolower($parent->tagName), array('body', 'html'), true);
            }
        );
        $disposition = $decision['disposition'];
        $sourceChild = $decision['source_child'];
        if (! $disposition->isFold() || ! $sourceChild instanceof DOMElement) return null;
        // Nothing to restate: the wrapper drops and the child stays as built,
        // so a binding that replaces it still finds its own markup.
        if ($decision['restates_nothing']) return $childBlock;

        $projections = $this->session->authorSelectorProjectionState();
        // A projected attribute becomes an engine-owned class on the child;
        // the arms that read it name that class.
        $projectedClass = array() === $decision['projected_attributes']
            ? ''
            : $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-fold');
        foreach ($decision['arms'] as $selector => $arms) {
            foreach ($arms as $arm) $projections->addRestatedSelectorArm($selector, '' === $projectedClass ? $arm : RestatedWrapperFold::projectedArm($arm, $projectedClass));
        }
        // What moves lands on the source child too, so every later reader of
        // the child (attribute transport, direction) sees it there.
        foreach ($decision['moved_attributes'] as $name => $value) $sourceChild->setAttribute($name, $value);
        $childAttrs = ArrayField::array($childBlock, 'attrs');
        if (isset($decision['attrs']['style'])) {
            $childAttrs['style'] = array_replace_recursive($decision['attrs']['style'], $childAttrs['style'] ?? array());
        }
        $childAttrs['className'] = SourceDom::mergeClassNames((string) ($decision['attrs']['className'] ?? ''), (string) ($childAttrs['className'] ?? ''), ...SourceDom::classNames($element), ...array_filter(array($projectedClass)));
        $childAttrs = $this->withFoldedWrapperTextPaint($element, $sourceChild, $childAttrs, (string) ($childBlock['blockName'] ?? ''));
        $childAttrs = $this->withoutWrapperDeferringStyle($element, $childAttrs);
        if ('' !== $decision['moved_id']) $childAttrs['anchor'] = $decision['moved_id'];
        // An id that did not survive the fold (the wrapper's, dropped; or the
        // child's, replaced) takes its editor-anchor class with it.
        $wrapperId = trim(SourceDom::attr($element, 'id'));
        if ('' !== $wrapperId) {
            $lost = '' === $decision['moved_id']
                ? array($wrapperId)
                : array_diff(array(trim(SourceDom::attr($sourceChild, 'id')), trim((string) ($childBlock['attrs']['anchor'] ?? ''))), array($decision['moved_id']));
            $lostClasses = array_map(static fn (string $id): string => EngineMarker::editorAnchorClass(SourceDom::safeAnchor($id)), array_filter($lost));
            $childAttrs['className'] = implode(' ', array_diff(SourceDom::tokens((string) $childAttrs['className']), $lostClasses));
        }
        $childAttrs = array_filter($childAttrs, static fn (mixed $value): bool => ! is_string($value) || '' !== trim($value));

        if ('core/group' === ($childBlock['blockName'] ?? null)) {
            return $this->createBlock->createBlock((string) $childBlock['blockName'], $childAttrs, $childBlock['innerBlocks'] ?? array(), $sourceChild);
        }
        // Any other child is already materialized: restate on its saved root.
        // A moved viewport entrance and its state attributes are restored on
        // every native block root, as they would have been on the wrapper's.
        $carried = array_intersect_key($decision['moved_attributes'], $this->runtimeIslands->runtimeAttributesCarriedBy($sourceChild, (string) $childBlock['blockName'])
            + array_flip(array(CaptureEvidence::VIEWPORT_ENTRANCE)) + BlockMaterializer::viewportEntranceStateAttributes($sourceChild));
        if (array() !== $carried) {
            $runtime = is_array($childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? null) ? $childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] : array();
            $runtime = array_merge($carried, $runtime);
            ksort($runtime);
            $childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = $runtime;
        }
        return ($this->blockFactory ??= new BlockFactory())->rebuild($childBlock, $childAttrs);
    }

    private ?RestatedWrapperIdentity $restatedIdentity = null;

    private ?ContextTextPaint $contextTextPaint = null;

    /**
     * The contextual text paint the wrapper's own group would have carried
     * into colour and typography support ({@see ContextTextPaint}), now on
     * the child that takes its place, so Global Styles still owns it. A
     * property the child already sets, or whose value its own rules declare
     * or vary by state, stays where it is: the wrapper's value reached the
     * child only by inheritance.
     *
     * A text block that takes the wrapper's place is the text leaf the
     * wrapper's colour painted, so a context rule's colour on the wrapper
     * (`.faq .answer`) is the text block's own, as it would be had the rule
     * matched the block: it moves even when the wrapper is no typography
     * recipe group. Without it the colour stays in a rule on the block's
     * class, where no block colour control reaches it.
     *
     * @param array<string, mixed> $childAttrs
     * @return array<string, mixed>
     */
    private function withFoldedWrapperTextPaint(DOMElement $wrapper, DOMElement $child, array $childAttrs, string $childName = ''): array
    {
        $this->contextTextPaint ??= new ContextTextPaint($this->styleResolver);
        $paint = $this->contextTextPaint->apply('core/group', array(), $wrapper);
        if (! isset($paint['style']['color']['text']) && in_array($childName, array('core/paragraph', 'core/heading'), true)) {
            $leafColor = $this->contextTextPaint->apply($childName, array(), $wrapper)['style']['color']['text'] ?? null;
            if (is_string($leafColor)) $paint['style']['color']['text'] = $leafColor;
        }
        $own = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($child));
        $text = $paint['style']['color']['text'] ?? null;
        if (is_string($text) && ! isset($childAttrs['textColor']) && ! isset($childAttrs['style']['color']['text'])
            && ! isset($own['color']) && ! $this->styleResolver->hasStateStyleFamily($child, 'color')) {
            $childAttrs['style']['color']['text'] = $text;
        }
        $family = $paint['style']['typography']['fontFamily'] ?? null;
        if (is_string($family) && ! isset($childAttrs['fontFamily']) && ! isset($childAttrs['style']['typography']['fontFamily'])
            && ! isset($own['font']) && ! isset($own['font-family'])
            && ! $this->styleResolver->hasStateStyleFamily($child, 'font') && ! $this->styleResolver->hasStateStyleFamily($child, 'font-family')) {
            $childAttrs['style']['typography']['fontFamily'] = $family;
        }
        return $childAttrs;
    }

    /** Block style paths whose saved inline declaration is the keyed CSS property. */
    private const FOLDED_STYLE_PROPERTIES = array(
        'color.text' => 'color',
        'typography.fontFamily' => 'font-family',
        'typography.fontSize' => 'font-size',
        'typography.fontStyle' => 'font-style',
        'typography.fontWeight' => 'font-weight',
        'typography.letterSpacing' => 'letter-spacing',
        'typography.lineHeight' => 'line-height',
        'typography.textDecoration' => 'text-decoration',
        'typography.textTransform' => 'text-transform',
        'typography.writingMode' => 'writing-mode',
    );

    /**
     * The child's block style without the `inherit` values it saves inline
     * for properties the folded wrapper declares. Under the wrapper they
     * took the wrapper's value; on the folded block they would reach past
     * it to the wrapper's parent, and as inline styles they would beat the
     * wrapper's rule that now matches the block. The fold proof requires
     * that rule to outrank the child's own `inherit` in the stylesheet, so
     * leaving the property to the cascade keeps the value the child used.
     *
     * @param array<string, mixed> $childAttrs
     * @return array<string, mixed>
     */
    private function withoutWrapperDeferringStyle(DOMElement $wrapper, array $childAttrs): array
    {
        if (! is_array($childAttrs['style'] ?? null)) return $childAttrs;
        $declared = null;
        foreach (self::FOLDED_STYLE_PROPERTIES as $path => $property) {
            [$group, $key] = explode('.', $path);
            $value = $childAttrs['style'][$group][$key] ?? null;
            if (! is_string($value) || 'inherit' !== strtolower(trim($value))) continue;
            $declared ??= array_map('strtolower', array_keys(SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($wrapper))));
            $covered = array() !== array_filter($declared, static fn (string $name): bool => $name === $property || 'all' === $name
                || ('font' === $name && str_starts_with($property, 'font-')) || ('font' === $name && 'line-height' === $property)
                || ('text-decoration' === $property && str_starts_with($name, 'text-decoration')));
            if (! $covered) continue;
            unset($childAttrs['style'][$group][$key]);
            if (array() === $childAttrs['style'][$group]) unset($childAttrs['style'][$group]);
        }
        if (array() === $childAttrs['style']) unset($childAttrs['style']);
        return $childAttrs;
    }

    private ?BlockFactory $blockFactory = null;

    /**
     * Keep the parent's box, rather than requiring the parent to be neutral.
     * A normal-flow neutral child contributes no independent geometry. This
     * is the inverse of promoting a neutral parent onto a styled child.
     *
     * @param array<string,mixed> $childBlock
     * @return array<string,mixed>|null
     */
    private function absorbedNeutralChild(DOMElement $element, array $childBlock): ?array
    {
        $absorption = $this->decision()->neutralChildAbsorption($element, $childBlock);
        $child = $absorption['source_child'];
        if (! $absorption['disposition']->isCoalesce() || ! $child instanceof DOMElement) return null;
        $name = (string) $childBlock['blockName'];
        $attrs = array_replace_recursive($this->styleResolver->presentationAttributes($element), ArrayField::array($childBlock, 'attrs'));
        $attrs['className'] = SourceDom::mergeClassNames((string) ($this->styleResolver->presentationAttributes($element)['className'] ?? ''), (string) ($childBlock['attrs']['className'] ?? ''), SourceDom::attr($element, 'class'));
        return $this->createBlock->createBlock($name, $attrs, $childBlock['innerBlocks'] ?? array(), $child);
    }

    /**
     * A paint-free vertical-padding band hands its padding, classes and tag
     * to its sole group child: one native group instead of a band the editor
     * has to click through to reach the container it spaces.
     *
     * @param array<string,mixed> $childBlock
     * @return array<string,mixed>|null
     */
    private function absorbedPaddingShell(DOMElement $element, array $childBlock): ?array
    {
        $absorption = $this->decision()->paddingShellAbsorption($element, $childBlock);
        $child = $absorption['source_child'];
        if (! $absorption['disposition']->isCoalesce() || ! $child instanceof DOMElement) return null;
        $wrapperAttrs = $this->styleResolver->presentationAttributes($element);
        $attrs = array_replace_recursive($wrapperAttrs, ArrayField::array($childBlock, 'attrs'));
        $attrs['className'] = SourceDom::mergeClassNames((string) ($wrapperAttrs['className'] ?? ''), (string) ($childBlock['attrs']['className'] ?? ''), SourceDom::attr($element, 'class'));
        $tag = strtolower($element->tagName);
        if ('div' !== $tag) $attrs['tagName'] = $tag;
        $attrs = array_filter($attrs, static fn (mixed $value): bool => ! is_string($value) || '' !== trim($value));
        return $this->createBlock->createBlock((string) $childBlock['blockName'], $attrs, $childBlock['innerBlocks'] ?? array(), $child);
    }

    /** @param array<string, string> $declarations */
    public function hasVerticalPadding(array $declarations): bool
    {
        foreach (array('padding-top', 'padding-bottom', 'padding-block', 'padding-block-start', 'padding-block-end') as $property) {
            if (isset($declarations[$property]) && !$this->isRenderNeutralGeometryDeclaration('padding-top', $declarations[$property])) return true;
        }
        return false;
    }

    /**
     * The box is its vertical padding and nothing else: no paint, no
     * horizontal spacing, sizing, positioning or formatting context of its
     * own. Text and custom properties are judged by their own guards.
     *
     * @param array<string, string> $declarations
     */
    public function isVerticalPaddingOnlyBox(array $declarations): bool
    {
        $zeroWidthBorder = (new StyleAttributeMapper())->allBorderWidthsZero($declarations);
        foreach ($declarations as $property => $value) {
            $value = CssValueInspector::comparable($value);
            if (str_starts_with($property, '--') || $this->isInheritedTextProperty($property)) continue;
            if (in_array($property, array('padding-top', 'padding-bottom', 'padding-block', 'padding-block-start', 'padding-block-end', 'box-sizing', 'outline-color', 'outline-offset', 'border-color'), true)) continue;
            if ($zeroWidthBorder && preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $property)) continue;
            if ('display' === $property && 'block' === $value) continue;
            if ('position' === $property && 'static' === $value) continue;
            if ('width' === $property && in_array($value, array('auto', '100%'), true)) continue;
            if (in_array($property, array('outline', 'outline-style'), true) && in_array($value, array('0', 'none'), true)) continue;
            if (preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left|inline|inline-start|inline-end|block|block-start|block-end))?$/', $property) && $this->isRenderNeutralGeometryDeclaration('padding', $value)) continue;
            return false;
        }
        return true;
    }

    /**
     * Whether giving this box extra vertical padding changes what renders:
     * it paints or clips its padding box, sizes its height, is a containing
     * block for positioned descendants, sits out of flow, or has a vertical
     * margin the padding used to sit outside of.
     *
     * @param array<string, string> $declarations
     */
    public function boxChangesWithAddedVerticalPadding(array $declarations): bool
    {
        $mapper = new StyleAttributeMapper();
        $hasBorderWidth = false;
        foreach ($declarations as $property => $value) {
            $value = CssValueInspector::comparable($value);
            if (str_starts_with($property, '--')) continue;
            if (preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-width)?$/', $property)) $hasBorderWidth = true;
            if (preg_match('/^(?:height|min-height|max-height|block-size|min-block-size|max-block-size|aspect-ratio)$/', $property)
                && !in_array($value, array('auto', 'none', '0', '0px'), true)) return true;
            if (preg_match('/^(?:background|background-color|background-image|box-shadow|outline|outline-style|backdrop-filter|filter|clip-path|mask|mask-image|transform|translate|scale|rotate|container-type|contain)$/', $property)
                && !in_array($value, array('none', 'transparent', 'normal', 'initial', '0', 'rgba(0,0,0,0)', 'rgba(0, 0, 0, 0)'), true)) return true;
            if (str_starts_with($property, 'overflow') && !in_array($value, array('visible', ''), true)) return true;
            if ('position' === $property && 'static' !== $value) return true;
            if ('float' === $property && 'none' !== $value) return true;
            if ('display' === $property && !in_array($value, array('block', 'flow-root', 'flex', 'grid'), true)) return true;
            if (in_array($property, array('margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end'), true)
                && !in_array($value, array('0', '0px', '0rem', '0em', 'auto'), true)) return true;
            if ('margin' === $property) {
                $sides = CssValueInspector::expandBoxShorthand($value);
                foreach (array($sides[0] ?? '', $sides[2] ?? '') as $side) {
                    if (!in_array(trim($side), array('0', '0px', '0rem', '0em', 'auto'), true)) return true;
                }
            }
        }
        return $hasBorderWidth && !$mapper->allBorderWidthsZero($declarations);
    }

    /**
     * @param array<string, string> $parentDeclarations
     * @param array<string, string> $childDeclarations
     */
    public function customPropertyOwnersOverlap(array $parentDeclarations, array $childDeclarations): bool
    {
        foreach ($parentDeclarations as $property => $value) {
            if (str_starts_with($property, '--') && isset($childDeclarations[$property])
                && CssValueInspector::comparable($childDeclarations[$property]) !== CssValueInspector::comparable($value)) return true;
        }
        return false;
    }

    /**
     * A rule for the element's state (`:hover`, `:focus-within`) or its
     * generated content (`::before`) is not in its resting declarations, so
     * resting neutrality cannot prove the box is safe to move. Rules whose
     * subject is only the universal selector reach every box alike.
     */
    public function hasStateOrPseudoElementRule(DOMElement $element): bool
    {
        foreach ($this->session->authorStyleRuleCandidates($element) as $rule) {
            $subject = $this->selectorSubjectCompound((string) ($rule['selector'] ?? ''));
            if (!preg_match('/::?(?:before|after|first-line|first-letter|marker|hover|focus|focus-within|focus-visible|active|target)\b/i', $subject)) continue;
            $bare = trim((string) preg_replace('/::?[a-z-]+(?:\([^()]*\))?/i', '', $subject));
            if ('' === $bare || '*' === $bare) continue;
            return true;
        }
        return false;
    }

    private function selectorSubjectCompound(string $selector): string
    {
        $depth = 0;
        $start = 0;
        $length = strlen($selector);
        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];
            if ('\\' === $char) { $i++; continue; }
            if ('(' === $char || '[' === $char) $depth++;
            elseif (')' === $char || ']' === $char) $depth--;
            elseif (0 === $depth && in_array($char, array(' ', '>', '+', '~'), true)) $start = $i + 1;
        }
        return trim(substr($selector, $start));
    }

    /**
     * Paragraphs may absorb a painted text surface, not a sizing or
     * centering container. Groups likewise need an actual padded box.
     * Keep this box's flex/grid item identity: unlike parent promotion,
     * absorbing its neutral child does not remove the layout item.
     * Padding longhands are equivalent evidence to the shorthand.
     * A universal padding:0 reset does not establish a padded box.
     * Otherwise unrelated wrappers (including animation hosts) qualify.
     *
     * @param array<string, string> $parentDeclarations
     */
    public function hasPaddedBox(array $parentDeclarations): bool
    {
        $hasPadding = false;
        foreach ($parentDeclarations as $property => $value) {
            if (in_array($property, array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'), true)
                && !$this->isRenderNeutralGeometryDeclaration($property, $value)) $hasPadding = true;
        }
        return $hasPadding;
    }

    /** @param array<string, string> $declarations */
    public function declaresInheritedText(array $declarations): bool
    {
        foreach ($declarations as $property => $value) {
            if ($this->isInheritedTextProperty($property)) return true;
        }
        return false;
    }

    /**
     * A child's text cascade belongs inside the parent's box. Moving it
     * onto that box can change em-based padding and sizing, or borders
     * painted with currentColor, even though the child has no geometry.
     * A paragraph's line-height only changes its own text layout, unless
     * the retained box uses line-height-relative lengths. Other text
     * properties can change em sizing or currentColor paint.
     *
     * @param array<string, string> $parentDeclarations
     * @param array<string, string> $childDeclarations
     */
    public function childTextCascadeMovesOntoBox(string $name, array $parentDeclarations, array $childDeclarations): bool
    {
        $textOnlyLineHeight = 'core/paragraph' === $name;
        foreach ($parentDeclarations as $value) {
            if (preg_match('/[0-9.](?:r?lh)\b/i', $value)) $textOnlyLineHeight = false;
        }
        foreach ($childDeclarations as $property => $value) {
            if (($this->isInheritedTextProperty($property) && !('line-height' === $property && $textOnlyLineHeight))
                || str_starts_with($property, '--')) return true;
        }
        return false;
    }

    /**
     * Box sizing is inert on the unpadded child, but not on the padded
     * parent it would share after absorption. An undeclared parent uses
     * the initial content-box model; do not let a child carrier reset it.
     *
     * @param array<string, string> $parentDeclarations
     * @param array<string, string> $childDeclarations
     */
    public function boxSizingConflicts(array $parentDeclarations, array $childDeclarations): bool
    {
        return isset($childDeclarations['box-sizing'])
            && CssValueInspector::comparable($childDeclarations['box-sizing']) !== CssValueInspector::comparable((string) ($parentDeclarations['box-sizing'] ?? 'content-box'));
    }

    /**
     * @param array<string, string> $parentDeclarations
     * @param array<string, string> $childDeclarations
     */
    public function spacingOwnersOverlap(array $parentDeclarations, array $childDeclarations): bool
    {
        foreach ($parentDeclarations as $property => $value) {
            if (!preg_match('/^(margin|padding)(?:-(top|right|bottom|left))?$/', $property, $spacing)
                || $this->isRenderNeutralGeometryDeclaration($property, $value)) continue;
            foreach (array_keys($childDeclarations) as $childProperty) {
                if ($childProperty === $spacing[1]
                    || $childProperty === $property
                    || ($property === $spacing[1] && str_starts_with($childProperty, $property . '-'))) return true;
            }
        }
        return false;
    }

    /**
     * Zero-width child borders are neutral only on their original box.
     * After absorption their selectors would also reset the parent's paint.
     * Keep border owners separate, including shorthand/longhand overlaps;
     * border-radius has its own reset family (border does not reset it).
     *
     * @param array<string, string> $parentDeclarations
     * @param array<string, string> $childDeclarations
     */
    public function borderOwnersOverlap(array $parentDeclarations, array $childDeclarations): bool
    {
        foreach ($parentDeclarations as $property => $value) {
            if (!str_starts_with($property, 'border')
                || $this->isRenderNeutralGeometryDeclaration($property, $value)) continue;
            $radius = str_contains($property, 'radius');
            foreach (array_keys($childDeclarations) as $childProperty) {
                if (str_starts_with($childProperty, 'border')
                    && $radius === str_contains($childProperty, 'radius')) return true;
            }
        }
        return false;
    }

    /** Paragraphs have UA block margins even without author declarations. */
    public function hasUserAgentParagraphMargins(DOMElement $child): bool
    {
        $declarations = $this->matchingAuthorDeclarations($child);
        foreach (array('margin-top', 'margin-bottom') as $property) {
            if (!in_array(CssValueInspector::comparable((string) ($declarations[$property] ?? $declarations['margin'] ?? '')), array('0', '0px'), true)) return true;
        }
        return false;
    }

    public function soleElementChildOf(DOMElement $element): ?DOMElement
    {
        return ($this->soleElementChild)($element);
    }

    /** @return array<string, mixed> */
    public function describedInteractiveAttributes(DOMElement $element): array
    {
        return $this->sourceElementDescription->interactiveAttributes($element);
    }

    /**
     * A provider replaces a bound block wholesale, so a wrapper absorbed into
     * it would be deleted by that replacement.
     *
     * @param array<string, mixed> $block
     */
    public function isBindingAnchor(array $block): bool
    {
        return $this->session->transformationProvenanceState()->isBindingAnchor($block['_source_provenance_id'] ?? null);
    }

    /** @param array<string, mixed> $childBlock */
    public function matchingSourceChild(DOMElement $element, array $childBlock): ?DOMElement
    {
        $provenanceId = $childBlock['_source_provenance_id'] ?? null;
        $sourceChild = is_int($provenanceId)
            ? $this->sameSourceGroupChainLeaf($element, (string) ($this->session->transformationProvenanceState()->source($provenanceId)['source_digest'] ?? ''))
            : null;
        if ( ! $sourceChild instanceof DOMElement && 'core/image' === ($childBlock['blockName'] ?? null) ) {
            $sourceChild = $this->imageLeafInGroupChain($element);
        }
        return $sourceChild;
    }

    /**
     * The source element a wrapper's only child block was converted from,
     * found down the wrapper's sole-element-child chain, with the elements
     * between them (outermost first). Those elements did not emit a block of
     * their own: the child block is the one their conversion returned, so
     * each was already folded into it (#7505). Null when the block does not
     * come from that chain.
     *
     * @param array<string, mixed> $childBlock
     * @return array{0: DOMElement, 1: list<DOMElement>}|null
     */
    public function foldedChainSourceChild(DOMElement $element, array $childBlock): ?array
    {
        $target = $this->matchingSourceChild($element, $childBlock);
        $provenanceId = $childBlock['_source_provenance_id'] ?? null;
        $digest = is_int($provenanceId) ? (string) ($this->session->transformationProvenanceState()->source($provenanceId)['source_digest'] ?? '') : '';
        if (! $target instanceof DOMElement && '' === $digest) return null;
        $folded = array();
        for ($node = ($this->soleElementChild)($element), $depth = 0; $node instanceof DOMElement && $depth < 32; $node = ($this->soleElementChild)($node), ++$depth) {
            if ($node === $target) return array($node, $folded);
            if (! $target instanceof DOMElement && hash('sha256', SourceDom::safeFallbackHtml($node, $this->session->authorSelectorProjectionState()->tagMarkers())) === $digest) {
                return array($node, $folded);
            }
            $folded[] = $node;
        }
        return null;
    }

    /** @param array<string, mixed> $block */
    public function syntheticImageGeometryLeaf(array $block): bool
    {
        $className = (string) ($block['attrs']['className'] ?? '');
        return 'core/image' === ($block['blockName'] ?? null)
            && str_contains($className, SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS)
            && (bool) preg_match('/(?:^|\s)be-inline-geometry-[a-f0-9-]+(?:\s|$)/', $className);
    }

    /** Elements {@see self::rulesAreCompiled()} reads before it keeps the wrapper unproven. */
    private const COMPILED_RULES_ELEMENT_BUDGET = 4000;

    /** @var array{tokens: array<string, true>, local: list<array{0: string, 1: array<string, mixed>}>, descendant: list<list<array{0: string, 1: array<string, mixed>}>>, structural: list<array{0: string, 1: array<string, mixed>, 2: bool}>}|null */
    private ?array $authoredSelectors = null;

    private const USER_ACTION_STATE = '/(?<![:\\\\]):(?:hover|focus-visible|focus-within|focus|visited|active|target)(?![\w-])/i';

    /**
     * Whether every author rule that can tell the wrapper is there is a
     * compiled one ({@see RuleMatchSelectorCompilation}, ADR 0007), so no
     * selector's matches depend on the wrapper and the selector-survival
     * checks have nothing left to prove (#8225, ADR 0006 stage B). Kept
     * authored text (replay state, relocated-class elements, refused
     * selectors) still counts when it: names the wrapper's class or id;
     * matches the wrapper, unless it is a bare universal selector, which
     * matches the survivor alike; joins compounds by descendant combinators
     * only and one of them matches the wrapper; or otherwise depends on
     * structure (a child or sibling combinator, a combinator inside a
     * functional pseudo-class, or a positional pseudo-class) and matches the
     * wrapper, a descendant, a following sibling or its subtree, or, through
     * `:has()`, an ancestor. A selector of one compound elsewhere reads only
     * its own element, and a descendant chain none of whose compounds the
     * wrapper matches reads the same ancestors once it is gone.
     */
    public function rulesAreCompiled(DOMElement $wrapper): bool
    {
        $authored = $this->authoredSelectors ??= $this->indexAuthoredSelectors();
        foreach (SourceDom::classNames($wrapper) as $class) {
            if (isset($authored['tokens']['.' . $class])) return false;
        }
        $id = trim(SourceDom::attr($wrapper, 'id'));
        if ('' !== $id && isset($authored['tokens']['#' . $id])) return false;
        $reached = array($wrapper);
        for ($node = $wrapper; $node instanceof DOMElement; $node = $node->nextElementSibling) {
            if ($node !== $wrapper) $reached[] = $node;
            foreach ($node->getElementsByTagName('*') as $descendant) {
                if (count($reached) >= self::COMPILED_RULES_ELEMENT_BUDGET) return false;
                $reached[] = $descendant;
            }
        }
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ($authored['local'] as [$selector, $parsed]) {
            if ($cache->matches($wrapper, $selector, $parsed, true)['matches']) return false;
        }
        foreach ($authored['descendant'] as $compounds) {
            foreach ($compounds as [$selector, $parsed]) {
                if ($cache->matches($wrapper, $selector, $parsed, true)['matches']) return false;
            }
        }
        foreach ($authored['structural'] as [$selector, $parsed, $has]) {
            foreach ($reached as $node) {
                if ($cache->matches($node, $selector, $parsed, true)['matches']) return false;
            }
            if (! $has) continue;
            for ($ancestor = $wrapper->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                if ($cache->matches($ancestor, $selector, $parsed, true)['matches']) return false;
            }
        }
        return true;
    }

    /**
     * The author selector arms kept as authored text, read once: the class
     * and id tokens they name, the one-compound arms other than a bare
     * universal selector, the compounds of descendant-only arms, and the
     * other arms that depend on structure. Each is
     * matched without its pseudo-element and pseudo-classes, so it matches
     * at least where it could; one the matcher cannot read matches anywhere.
     *
     * @return array{tokens: array<string, true>, local: list<array{0: string, 1: array<string, mixed>}>, descendant: list<list<array{0: string, 1: array<string, mixed>}>>, structural: list<array{0: string, 1: array<string, mixed>, 2: bool}>}
     */
    private function indexAuthoredSelectors(): array
    {
        $index = array('tokens' => array(), 'local' => array(), 'descendant' => array(), 'structural' => array());
        $universal = CssSelectorMatcher::parse('*');
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            foreach ($rule['selectors'] as $entry) {
                $text = trim((string) preg_replace('~/\*.*?\*/~s', '', (string) $entry['selector']));
                if ('' === $text || RuleMatchSelectorCompilation::isCompiledSelector($text)) continue;
                $bare = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\[[^\]]*\]/s', '[]', $text);
                if (preg_match_all('/([.#])(-?(?:[_a-zA-Z\x80-\xff]|\\\\.)(?:[\w\-\x80-\xff]|\\\\.)*)/', $bare, $tokens, PREG_SET_ORDER)) {
                    foreach ($tokens as $token) $index['tokens'][$token[1] . stripslashes($token[2])] = true;
                }
                // The arm as written, without its pseudo-element, unless a
                // user-action state or the matcher needs it widened.
                $element = trim((string) preg_replace('/::?(?:before|after|first-line|first-letter|marker|placeholder|selection|backdrop|file-selector-button|-[a-z]+-[\w-]+)$/i', '', $text));
                $parsed = '' === $element || 1 === preg_match(self::USER_ACTION_STATE, $bare) ? array() : CssSelectorMatcher::parse($element);
                if (! ($parsed['supported'] ?? false)) {
                    $element = self::widenedSelector($text);
                    if ('' === $element) $element = '*';
                    $parsed = CssSelectorMatcher::parse($element);
                }
                // An arm the matcher cannot read is taken to match everywhere.
                $unreadable = ! ($parsed['supported'] ?? false);
                if ($unreadable) {
                    $element = '*';
                    $parsed = $universal;
                }
                // A combinator, inside a functional pseudo-class too, or a
                // pseudo-class that reads siblings or children.
                $combinators = $parsed['combinators'] ?? array();
                $positional = $unreadable
                    || 1 === preg_match('/(?<![:\\\\]):(?:has|nth-|first-child|last-child|only-child|first-of-type|last-of-type|only-of-type)/i', $bare)
                    || 1 === preg_match('/\([^()]*[\s>+~][^()]*\)/', (string) preg_replace('/\s*([(),])\s*/', '$1', $bare));
                if (! $positional && array() !== $combinators && array(' ') === array_unique($combinators)) {
                    // Descendant combinators only: dropping an ancestor
                    // changes no match unless one of its compounds matches
                    // the wrapper itself.
                    $compounds = array();
                    foreach (preg_split('/\s+/', $element) ?: array() as $compound) $compounds[] = array($compound, CssSelectorMatcher::parse($compound));
                    $index['descendant'][] = $compounds;
                } elseif ($positional || array() !== $combinators) {
                    $index['structural'][] = array($element, $parsed, str_contains($bare, ':has('));
                } elseif ('*' !== $element) {
                    $index['local'][] = array($element, $parsed);
                }
            }
        }
        return $index;
    }

    /**
     * The selector without its pseudo-element and pseudo-classes: each only
     * narrows its compound, so this matches at least where the arm can. A
     * compound left empty becomes `*`.
     */
    private static function widenedSelector(string $selector): string
    {
        // Read pseudo-classes off a mask of the same length in which strings
        // and attribute predicates are blanked, so text inside them stays.
        $mask = (string) preg_replace_callback('/\\\\.|"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\[[^\]]*\]/s', static fn (array $match): string => str_repeat('_', strlen($match[0])), $selector);
        preg_match_all('/(?<!:)::?[\w-]+(\((?:[^()]++|(?1))*\))?/', $mask, $matches, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($matches[0]) as [$text, $offset]) {
            $empty = 0 === $offset || 1 === preg_match('/[\s>+~]/', $selector[$offset - 1]);
            $selector = substr_replace($selector, $empty ? '*' : '', $offset, strlen($text));
        }
        return trim($selector);
    }

    public function selectorMatchingSurvivesWrapperCoalescing(DOMElement $element, DOMElement $child, bool $exact = false, ?string $restatedTag = null): bool
    {
        if ($this->session->authorStyleAnalysis()->styleRuleCandidateIndex()['total'] > 4096) return false;
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        $chain = array();
        for ( $node = $child; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            if (count($chain) >= 128) return false;
            $chain[] = $node;
            if ( $node === $element ) {
                break;
            }
        }
        if ( $element !== end($chain) ) {
            return false;
        }

        // Descendants retain their identity, but lose ancestors too. Checking
        // only the merged wrapper misses rules whose subject is below it.
        $descendants = array();
        foreach ($child->getElementsByTagName('*') as $descendant) {
            if (count($descendants) + count($chain) >= 128) return false;
            $descendants[] = $descendant;
        }
        $checks = 0;
        $beforeCandidatesByKey = array();
        foreach ( array_merge($chain, $descendants) as $node ) {
            foreach ( $this->session->authorStyleRuleCandidates($node) as $selector ) {
                if (++$checks > 4096) return false;
                $beforeCandidatesByKey[$selector['key']] = $selector;
                if (count($beforeCandidatesByKey) > 128) return false;
            }
        }
        $beforeCandidates = array_values($beforeCandidatesByKey);
        $matchesBefore = array();
        foreach ( $beforeCandidates as $selector ) {
            $matchesBefore[$selector['key']] = $selector['parsed']['supported'] && (bool) array_filter(
                $chain,
                fn (DOMElement $node): bool => $this->session->sourceStyleResolutionState()->selectorMatchCache->matches($node, $selector['selector'], $selector['parsed'], true)['matches']
            );
        }

        $descendantMatchesBefore = array();
        foreach ( $descendants as $index => $node ) {
            foreach ( $beforeCandidates as $selector ) {
                $descendantMatchesBefore[$index][$selector['key']] = $selector['parsed']['supported']
                    && $this->session->sourceStyleResolutionState()->selectorMatchCache->matches($node, $selector['selector'], $selector['parsed'], true)['matches'];
            }
        }

        $childClass = SourceDom::attr($child, 'class');
        $chainClasses = array_map(fn (DOMElement $node): string => SourceDom::attr($node, 'class'), $chain);
        $mergedClass = SourceDom::mergeClassNames(...$chainClasses);
        $childParent = $child->parentNode;
        $childNextSibling = $child->nextSibling;
        $promotedTag = $restatedTag ?? $this->transferableGroupTag(strtolower($element->tagName));
        $standIn = null;
        $matchNode = $child;
        if ( null !== $promotedTag && $promotedTag !== strtolower($child->tagName) && $child->ownerDocument instanceof DOMDocument ) {
            $standIn = $child->ownerDocument->createElement($promotedTag);
            foreach ( $child->attributes ?? array() as $attribute ) {
                $standIn->setAttribute($attribute->nodeName, (string) $attribute->nodeValue);
            }
            $standIn->setAttribute('class', $mergedClass);
            while ( null !== $child->firstChild ) {
                $standIn->appendChild($child->firstChild);
            }
            $parent->insertBefore($standIn, $element);
            $parent->removeChild($element);
            $matchNode = $standIn;
        } else {
            $parent->insertBefore($child, $element);
            $parent->removeChild($element);
            $child->setAttribute('class', $mergedClass);
        }

        $survives = true;
        $temporarySelectorCache = new CssSelectorMatchCache();
        $candidates = $beforeCandidatesByKey;
        foreach (array_merge(array($matchNode), $descendants) as $node) {
            foreach ($this->session->authorStyleRuleCandidates($node, $temporarySelectorCache) as $selector) {
                $candidates[$selector['key']] = $selector;
                if (++$checks > 4096 || count($candidates) > 128) {
                    $survives = false;
                    break 2;
                }
            }
        }
        foreach ($survives ? $candidates : array() as $key => $selector) {
            $matchesAfter = $selector['parsed']['supported']
                && $temporarySelectorCache->matches($matchNode, $selector['selector'], $selector['parsed'], true)['matches'];
            if ( ($matchesBefore[$key] ?? false) !== $matchesAfter && ($exact || ! $this->hasOnlyRenderNeutralDeclarations($selector['declarations'])) ) {
                $survives = false;
                break;
            }
        }

        foreach ($survives ? $descendants : array() as $index => $node) {
            foreach ( $candidates as $key => $selector ) {
                $matchesAfter = $selector['parsed']['supported']
                    && $temporarySelectorCache->matches($node, $selector['selector'], $selector['parsed'], true)['matches'];
                if ( ($descendantMatchesBefore[$index][$key] ?? false) !== $matchesAfter ) {
                    $survives = false;
                    break 2;
                }
            }
        }

        if ( $standIn instanceof DOMElement ) {
            $parent->insertBefore($element, $standIn);
            while ( null !== $standIn->firstChild ) {
                $child->appendChild($standIn->firstChild);
            }
            if ( $child->parentNode !== $element ) {
                $element->appendChild($child);
            }
            $parent->removeChild($standIn);
        } else {
            $parent->insertBefore($element, $child);
            $parent->removeChild($child);
            if ( $childParent instanceof DOMNode ) {
                $childParent->insertBefore($child, $childNextSibling);
            }
        }
        if ( '' === $childClass ) {
            $child->removeAttribute('class');
        } else {
            $child->setAttribute('class', $childClass);
        }
        return $survives;
    }

    /**
     * A source `div` establishing flex/grid is structural layout; a direct
     * child of one loses its own eligibility for coalescing (its geometry is
     * governed by the parent's layout, not its own declarations) unless a
     * layout-geometry proof already accounts for that.
     *
     * `HtmlCompilation` calls this directly for unrelated features
     * (standalone-inline-leaf detection, the neutral-group-chain-wrapper
     * check inside {@see sameSourceGroupChainLeaf()}, empty-interactive-shell
     * detection) instead of keeping a second copy.
     */
    public function isDirectChildOfStructuralLayout(DOMElement $element): bool
    {
        return $element->parentNode instanceof DOMElement && $this->isStructuralLayoutElement($element->parentNode);
    }

    public function isStructuralLayoutElement(DOMElement $element): bool
    {
        $declarations = array_merge($this->styleResolver->presentationDeclarations($element), $this->authorSemanticDeclarations($element));
        return in_array(CssValueInspector::declared($declarations, 'display'), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
    }

    /** @return array<string, string> */
    private function authorSemanticDeclarations(DOMElement $element): array
    {
        $declarations = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            $declarations = array_merge($declarations, $rule['declarations']);
        }
        return $declarations;
    }

    public function hasOnlyRenderNeutralInlineGeometry(DOMElement $element): bool
    {
        foreach (SourceDeclarations::inline($element) as $property => $value) {
            if (! $this->isRenderNeutralGeometryDeclaration($property, $value)) return false;
        }
        return true;
    }

    public function hasOnlyFullWidthTransparentInlineGeometry(DOMElement $element): bool
    {
        $declarations = SourceDeclarations::inline($element);
        if ( '100%' !== strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['width'] ?? '')))) ) {
            return false;
        }
        unset($declarations['width']);
        foreach ($declarations as $property => $value) {
            if (! $this->isRenderNeutralGeometryDeclaration($property, $value)) {
                return false;
            }
        }
        return true;
    }

    public function hasOnlyFullWidthTransparentBoxAffectingDeclarations(DOMElement $element): bool
    {
        $declarations = $this->matchingAuthorDeclarations($element);
        if ( '100%' !== strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['width'] ?? '')))) ) {
            return false;
        }
        unset($declarations['width']);
        return $this->hasOnlyRenderNeutralBoxAffectingDeclarationMap($declarations);
    }

    public function isNormalFlowFullWidthShellChild(DOMElement $element): bool
    {
        if ( $this->hasContainingBlockDependentAuthorDeclarations($element) ) {
            return false;
        }
        $declarations = $this->styleResolver->presentationDeclarations($element);
        return ! isset($declarations['width'])
            && ! isset($declarations['min-width'])
            && ! isset($declarations['max-width']);
    }

    public function hasOnlyRenderNeutralBoxAffectingDeclarations(DOMElement $element): bool
    {
        return $this->hasOnlyRenderNeutralBoxAffectingDeclarationMap($this->matchingAuthorDeclarations($element));
    }

    /** @param array<string,string> $declarations */
    private function hasOnlyRenderNeutralBoxAffectingDeclarationMap(array $declarations): bool
    {
        $zeroWidthBorder = (new StyleAttributeMapper())->allBorderWidthsZero($declarations);
        foreach ($declarations as $property => $value) {
            if ($zeroWidthBorder && preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $property)) continue;
            if ($this->isNeutralBackgroundReset($property, $value)) continue;
            if (! preg_match('/^(?:align-content|align-items|align-self|background|border|bottom|column|contain|display|filter|flex|float|gap|grid|height|inset|isolation|left|margin|max-|min-|opacity|outline|overflow|padding|perspective|position|right|row-gap|top|transform|width|z-index)/', $property)) continue;
            if (! $this->isRenderNeutralGeometryDeclaration($property, $value)) return false;
        }
        return true;
    }

    private function isRenderNeutralGeometryDeclaration(string $property, string $value): bool
    {
        if ('whitespace' === $property) return true;
        $value = strtolower(trim(CssValueInspector::withoutImportant($value)));
        if (preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', $property)) return in_array($value, array('0', '0px', '0em', '0rem', '0%'), true);
        if (str_starts_with($property, 'border') || 'outline' === $property) return in_array($value, array('0', '0 none', 'none'), true);
        return 'text-align' === $property && 'left' === $value;
    }

    /**
     * A background shorthand or longhand that restates the initial,
     * unpainted background (`background: 0 0` from a type reset).
     */
    private function isNeutralBackgroundReset(string $property, string $value): bool
    {
        $value = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
        return match ($property) {
            'background' => in_array($value, array('0 0', '0% 0%', 'none', 'transparent', 'none transparent', 'transparent none'), true),
            'background-color' => in_array($value, array('transparent', 'rgba(0,0,0,0)'), true),
            'background-image' => 'none' === $value,
            default => false,
        };
    }

    /** @param array<string,string> $declarations */
    private function hasOnlyRenderNeutralDeclarations(array $declarations): bool
    {
        foreach ($declarations as $property => $value) if (! $this->isRenderNeutralGeometryDeclaration($property, $value)) return false;
        return array() !== $declarations;
    }

    public function hasContainingBlockDependentAuthorDeclarations(DOMElement $element): bool
    {
        $declarations = $this->matchingAuthorDeclarations($element);
        foreach ( array_keys($declarations) as $property ) {
            if ( preg_match('/^(?:align-self|bottom|flex|float|grid-column|grid-row|height|inset|left|margin|max-height|max-width|min-height|min-width|order|position|right|top|transform|width)$/', $property) ) {
                return true;
            }
        }
        $display = CssValueInspector::declared($declarations, 'display');
        return '' !== $display && ! in_array($display, array( 'block', 'flow-root' ), true);
    }

    /**
     * The resting-cascade declarations that actually apply to `$element`:
     * its own inline style plus whichever matched author rules win, merged
     * in specificity/document order. `HtmlCompilation` calls this directly
     * for the unrelated `hasAuthorInlineAlignment()` check instead of
     * keeping a second copy.
     *
     * @return array<string, string>
     */
    public function matchingAuthorDeclarations(DOMElement $element): array
    {
        $declarations = $this->styleResolver->presentationDeclarations($element);
        $matchedRules = array();
        foreach ( $this->session->authorStyleRuleCandidates($element) as $selector ) {
            $ruleOrder = $selector['rule_order'];
            if ( isset($matchedRules[$ruleOrder]) || ! $selector['parsed']['supported'] ) {
                continue;
            }
            if ( $this->session->sourceStyleResolutionState()->selectorMatchCache->matches($element, $selector['selector'], $selector['parsed'], true)['matches'] ) {
                $matchedRules[$ruleOrder] = true;
                $declarations = SourceDeclarations::merge($declarations, $selector['declarations']);
            }
        }
        return $declarations;
    }

    /**
     * A sole nested flex/grid wrapper is redundant when it only restates display
     * and the child group already carries its own geometry carrier.
     *
     * @param array<string, mixed> $childBlock
     */
    public function isRedundantNestedLayoutWrapper(DOMElement $element, array $childBlock): bool
    {
        if ( 'core/group' !== ($childBlock['blockName'] ?? null) ) {
            return false;
        }

        $childClass = (string) ($childBlock['attrs']['className'] ?? '');
        if ( ! str_contains($childClass, 'blocks-engine-css-owned-layout') ) {
            return false;
        }

        $declarations = $this->matchingAuthorDeclarations($element);
        $display = strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['display'] ?? ''))));
        if ( ! in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true)
            || ! $this->childGroupOwnsDisplay($element, $childClass, $display)
        ) {
            return false;
        }

        unset($declarations['display']);
        $child = ($this->soleElementChild)($element);
        if ( $child instanceof DOMElement ) {
            $childDeclarations = $this->matchingAuthorDeclarations($child);
            foreach ( $declarations as $property => $value ) {
                if ( isset($childDeclarations[$property]) && $childDeclarations[$property] === $value ) {
                    unset($declarations[$property]);
                }
            }
        }

        return $this->hasOnlyRenderNeutralBoxAffectingDeclarationMap($declarations);
    }

    /** @param array<string, mixed> $childBlock */
    public function wrapperTagIsRepresentableOnChild(DOMElement $element, array $childBlock): bool
    {
        $tag = strtolower($element->tagName);
        if ( 'div' === $tag ) {
            return true;
        }

        return 'core/group' === ($childBlock['blockName'] ?? null) && null !== $this->transferableGroupTag($tag);
    }

    private function transferableGroupTag(string $tag): ?string
    {
        return in_array($tag, array( 'li', 'ul', 'ol' ), true) ? $tag : null;
    }

    private function childGroupOwnsDisplay(DOMElement $wrapper, string $childClass, string $display): bool
    {
        $flex = in_array($display, array( 'flex', 'inline-flex' ), true);
        $grid = in_array($display, array( 'grid', 'inline-grid' ), true);
        if ( $grid && ( str_contains($childClass, 'blocks-engine-css-owned-grid') || $this->classListHasExactToken($childClass, 'grid') ) ) {
            return true;
        }
        if ( $flex && ( $this->classListHasExactToken($childClass, 'flex') || $this->classListHasExactToken($childClass, 'inline-flex') ) ) {
            return true;
        }
        if ( (bool) preg_match('/(?:^|\s)be-inline-geometry-[a-f0-9-]+(?:\s|$)/', $childClass) ) {
            return true;
        }
        $child = ($this->soleElementChild)($wrapper);
        if ( ! $child instanceof DOMElement ) {
            return false;
        }
        $childDisplay = strtolower(trim(CssValueInspector::withoutImportant(
            (string) ($this->matchingAuthorDeclarations($child)['display'] ?? '')
        )));

        return $childDisplay === $display;
    }

    private function classListHasExactToken(string $className, string $token): bool
    {
        foreach ( SourceDom::tokens($className) as $class ) {
            if ( $token === $class ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $childBlock */
    public function hasBlockingStructureSignals(DOMElement $element, array $childBlock): bool
    {
        $signals = $this->sourceElementDescription->structureSignals($element);
        if ( 'core/image' === ($childBlock['blockName'] ?? null) ) {
            unset($signals['card_like'], $signals['grid_like'], $signals['section_container_like']);
        }

        return array() !== $signals;
    }

    /**
     * The layout-geometry proof this wrapper/child pair already satisfies, if
     * the normalizer recorded one. `ElementConversionPrelude` also reads it
     * before author-layout lowering runs.
     *
     * @return array<string, mixed>|null
     */
    public function layoutGeometryProofFor(DOMElement $element): ?array
    {
        foreach ($this->session->layoutGeometryState()->proofReductions() as $proof) {
            // The normalizer binds the document digest. This lookup uses the
            // canonical structural selector, not a reusable author class.
            if (!is_array($proof) || SourceDom::elementSelector($element) !== ($proof['wrapper_selector'] ?? null)) continue;
            $child = ($this->soleElementChild)($element);
            if ($child instanceof DOMElement && SourceDom::elementSelector($child) === ($proof['target_selector'] ?? null)) {
                return $this->definesConsumedCustomProperties($element) || $this->resolvesDifferentlyAcrossViewports($element) ? null : $proof;
            }
        }
        return null;
    }

    /** @var array<string, bool> */
    private array $consumedCustomPropertyDefinitions = array();

    /**
     * A layout-geometry proof compares boxes with and without the wrapper; it
     * says nothing about inherited state. Reduction drops the wrapper's
     * classes, so custom properties its rules define stop reaching the
     * descendants that read them (an icon `fill:rgb(var(--icon))` falls back
     * to its default paint). Such a wrapper is not covered by the proof.
     */
    private function definesConsumedCustomProperties(DOMElement $element): bool
    {
        $key = (string) $element->getNodePath();
        if (isset($this->consumedCustomPropertyDefinitions[$key])) return $this->consumedCustomPropertyDefinitions[$key];
        $defined = array();
        foreach (array_keys($this->matchingAuthorDeclarations($element)) as $name) {
            if (str_starts_with((string) $name, '--')) $defined[(string) $name] = true;
        }
        $consumed = false;
        if (array() !== $defined) {
            $pending = array($element);
            while (!$consumed && null !== ($node = array_pop($pending))) {
                foreach ($node->childNodes as $child) {
                    if (!$child instanceof DOMElement) continue;
                    $pending[] = $child;
                    foreach ($this->matchingAuthorDeclarations($child) as $value) {
                        if (!str_contains((string) $value, 'var(') || !preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', (string) $value, $matches)) continue;
                        foreach ($matches[1] as $name) {
                            if (isset($defined[$name])) { $consumed = true; break 3; }
                        }
                    }
                }
            }
        }
        return $this->consumedCustomPropertyDefinitions[$key] = $consumed;
    }

    /** @var array<string, bool> */
    private array $viewportDependentWrappers = array();

    /**
     * A proof's corrective carrier has no media condition: it restates the
     * wrapper's box as measured, at every width. A wrapper whose own author
     * declarations change at a `@media` breakpoint (`display:none` below
     * 640px, `block` above) loses that switch when it is reduced, so the
     * proof does not cover it, whichever viewports the producer measured.
     */
    private function resolvesDifferentlyAcrossViewports(DOMElement $element): bool
    {
        $key = (string) $element->getNodePath();
        if (isset($this->viewportDependentWrappers[$key])) return $this->viewportDependentWrappers[$key];
        $properties = array_map('strval', array_keys($this->matchingAuthorDeclarations($element)));
        $breakpoints = $this->styleResolver->authorViewport->widthBreakpoints();
        $dependent = false;
        if (array() !== $properties && array() !== $breakpoints) {
            // One width inside each band the breakpoints cut, where every
            // author condition resolves the same.
            $widths = array(max(1.0, $breakpoints[0] - 1.0));
            foreach ($breakpoints as $index => $breakpoint) {
                $widths[] = isset($breakpoints[$index + 1]) ? ($breakpoint + $breakpoints[$index + 1]) / 2 : $breakpoint + 1.0;
            }
            $first = null;
            foreach ($widths as $width) {
                $declarations = $this->styleResolver->authorViewport->atViewport($element, $properties, $width);
                ksort($declarations);
                if (null !== $first && $declarations !== $first) { $dependent = true; break; }
                $first ??= $declarations;
            }
        }
        return $this->viewportDependentWrappers[$key] = $dependent;
    }

    /**
     * This runs before author-layout lowering, whose custom block deliberately
     * owns CSS flex/grid topology. The contract has already compared source and
     * wrapper-free layouts; this method only carries the wrapper identity and
     * generated geometry carrier onto an existing native child block.
     *
     * @param array<int,array<string,mixed>> $fallbacks
     * @return array<string,mixed>|null
     */
    public function proofBackedWrapperCoalescing(DOMElement $element, array &$fallbacks): ?array
    {
        $proof = $this->layoutGeometryProofFor($element);
        if (null !== $this->decision()->proofBackedWrapper($element, $proof) || null === $proof) return null;
        // A declined coalesce discards this conversion and the caller converts
        // the subtree again; only an accepted one may report its findings (#7271).
        $childFallbacks = array();
        $children = $this->tree->children($element, $childFallbacks, true);
        $resolution = $this->decision()->proofBackedChild($element, $children, $proof);
        $sourceChild = $resolution['source_child'];
        if (! $resolution['disposition']->isCoalesce() || ! $sourceChild instanceof DOMElement) return null;
        $childAttrs = is_array($children[0]['attrs'] ?? null) ? $children[0]['attrs'] : array();
        $childAttrs['className'] = SourceDom::mergeClassNames((string) ($childAttrs['className'] ?? ''), $this->layoutGeometryProofCarrier($proof));
        $childAttrs = array_filter($childAttrs, static fn (mixed $value): bool => !is_string($value) || '' !== trim($value));
        $this->session->layoutGeometryState()->recordProof($proof);
        array_push($fallbacks, ...$childFallbacks);
        return $this->createBlock->createBlock((string) $children[0]['blockName'], $childAttrs, $children[0]['innerBlocks'] ?? array(), $sourceChild);
    }

    /**
     * A proof's corrective CSS was measured on the target's own box. When the
     * parent wrapper reduces into this element with a non-empty corrective,
     * the element keeps its box: coalescing it with its child would put the
     * carrier on the child's box and override that box's own values (for
     * example `display:block` over an authored `display:table`).
     */
    public function isLayoutGeometryCorrectiveTarget(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if (!$parent instanceof DOMElement) return false;
        $proof = $this->layoutGeometryProofFor($parent);
        $declarations = $proof['corrective_css']['declarations'] ?? array();
        return is_array($declarations) && array() !== $declarations;
    }

    /**
     * Registers (idempotently) the corrective-CSS rule a layout-geometry
     * proof carries and returns the class name that applies it.
     *
     * @param array<string,mixed> $proof
     */
    private function layoutGeometryProofCarrier(array $proof): string
    {
        $declarations = $proof['corrective_css']['declarations'] ?? array();
        if (!is_array($declarations)) return '';
        $parts = array();
        foreach ($declarations as $declaration) if (is_array($declaration)) $parts[] = $declaration['property'] . ':' . $declaration['value'];
        if (array() === $parts) return '';
        // The class names its rule, not the route or node that proved it: the
        // same chrome on every route then carries the same class, so shared
        // shell identity does not split on per-route proof provenance.
        $className = 'be-layout-proof-' . substr(hash('sha256', implode(';', $parts)), 0, 32);
        $this->session->layoutGeometryState()->registerRule($className, ':root .' . $className . '{' . implode(';', $parts) . '}');
        return $className;
    }

    private function sameSourceGroupChainLeaf(DOMElement $element, string $sourceDigest): ?DOMElement
    {
        if ( '' === $sourceDigest ) {
            return null;
        }

        $child = ($this->soleElementChild)($element);
        while ( $child instanceof DOMElement && hash('sha256', SourceDom::safeFallbackHtml($child, $this->session->authorSelectorProjectionState()->tagMarkers())) !== $sourceDigest ) {
            // A native image block may take its source provenance from the img
            // while retaining an image-only anchor as block attributes.
            $anchorChild = 'a' === strtolower($child->tagName) ? ($this->soleElementChild)($child) : null;
            if ( $anchorChild instanceof DOMElement
                && 'a' === strtolower($child->tagName)
                && (($this->isImageOnlyAnchor)($child) || in_array(strtolower($anchorChild->tagName), array('img', 'picture'), true))
            ) {
                $child = $anchorChild;
                continue;
            }
            if ( ! $this->isNeutralGroupChainWrapper($child) ) {
                return null;
            }
            $child = ($this->soleElementChild)($child);
        }

        return $child;
    }

    private function imageLeafInGroupChain(DOMElement $element): ?DOMElement
    {
        for ($child = ($this->soleElementChild)($element); $child instanceof DOMElement; $child = ($this->soleElementChild)($child)) {
            $tagName = strtolower($child->tagName);
            if (in_array($tagName, array('img', 'svg'), true)) return $child;
            // Captured media exports commonly place their native image behind a
            // passive custom-element carrier. Its own conversion already proves
            // it has no retained block boundary. Use the carrier as the source
            // leaf so selector survival is checked against its actual identity.
            if (str_contains($tagName, '-')) {
                $mediaChild = ($this->soleElementChild)($child);
                if ($mediaChild instanceof DOMElement && in_array(strtolower($mediaChild->tagName), array('img', 'svg'), true)) return $child;
            }
            if (! in_array($tagName, array('div', 'a'), true) && ! str_contains($tagName, '-')) return null;
        }
        return null;
    }

    private function isNeutralGroupChainWrapper(DOMElement $element): bool
    {
        if ( 'div' !== strtolower($element->tagName)
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || $this->isDirectChildOfStructuralLayout($element)
            || '' !== trim(SourceDom::attr($element, 'id'))
            || '' !== trim(SourceDom::attr($element, 'role'))
            || ! $this->hasOnlyRenderNeutralInlineGeometry($element)
            || array() !== $this->interactiveAttributes($element)
            || array() !== SourceDom::safeDataAttributes($element)
            || array() !== $this->sourceElementDescription->structureSignals($element)
            || $this->sourceElementClassifier->hasMotionStructureToken($element)
            || ! $this->hasOnlyRenderNeutralBoxAffectingDeclarations($element)
        ) {
            return false;
        }

        $attrs = $this->styleResolver->presentationAttributes($element);
        return ! array_diff(array_keys($attrs), array( 'className', 'style' )) && ($this->soleElementChild)($element) instanceof DOMElement;
    }

    /**
     * These two are pure `SourceDom` reads with no HtmlCompilation coupling,
     * so — unlike the predicates above that stay behind closures because
     * HtmlCompilation itself shares them widely — they are safe to duplicate
     * verbatim rather than inject.
     *
     * @return array<string, bool|string>
     */
    public function interactiveAttributes(DOMElement $element): array
    {
        return array_filter(array(
            'tabindex'      => SourceDom::attr($element, 'tabindex'),
            'aria-expanded' => SourceDom::attr($element, 'aria-expanded'),
            'aria-controls' => SourceDom::attr($element, 'aria-controls'),
            'has_events'    => array() !== SourceDom::eventMetadata($element),
        ), static fn (mixed $value): bool => false !== $value && '' !== $value);
    }

    private function generatedBlocks(): GeneratedBlockRegistry
    {
        return $this->session->generatedBlockRegistry()
            ?? throw new LogicException('Generated block registry has not been prepared for this transform.');
    }
}
