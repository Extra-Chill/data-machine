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
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\GeneratedBlockRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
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
     * @param (Closure(DOMElement): bool)|null $onlyShowsPerDevice
     * @param (Closure(array<string, mixed>, DOMElement): array<string, mixed>)|null $withDeviceVisibility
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
        private readonly PatternTreeConverter $tree,
        private readonly ?Closure $onlyShowsPerDevice = null,
        private readonly ?Closure $withDeviceVisibility = null
    ) {
    }

    private const LANDMARK_GROUP_TAGS = array('header', 'footer');

    // Semantic Groups have the same native transport as div Groups. Their tag
    // does not by itself justify replacing editable structure with a companion.
    private const NATIVE_GROUP_TAGS = array('div', 'main', 'section', 'article', 'aside');

    private bool $wrapperBudgetExceeded = false;

    /** @var ?\SplObjectStorage<DOMElement, null> */
    private ?\SplObjectStorage $sharedPageFrame = null;

    /**
     * Boxes other pages of the site hold around their content too. This page's
     * own wrapper ratio must not decide how they are saved, so none of them folds.
     *
     * @param \SplObjectStorage<DOMElement, null> $elements
     */
    public function keepSharedPageFrame(\SplObjectStorage $elements): void
    {
        $this->sharedPageFrame = $elements;
    }

    /** @param array<string,mixed> $block */
    private function isSharedPageFrame(array $block): bool
    {
        $id = $block['_source_provenance_id'] ?? null;
        $element = is_int($id) ? $this->session->transformationProvenanceState()->sourceElement($id) : null;
        return null !== $element && true === $this->sharedPageFrame?->offsetExists($element);
    }

    /** @param array<int, array<string, mixed>> $blocks @return array<int, array<string, mixed>> */
    public function compressProjectedGroupChains(array $blocks): array
    {
        $metrics = (new EditabilityReport())->fromBlocks($blocks)['metrics'];
        $ratio = EditabilityPolicy::THRESHOLDS['wrapper_to_content_ratio'];
        // Folding for the ratio is worth its shells only when folding every
        // run it may fold brings the document within that budget. The
        // policy counts a shell with content as content, not as a wrapper.
        $wrappers = $metrics['wrapper_block_count'] - $metrics['empty_visual_group_count'] - $metrics['empty_runtime_group_count'];
        $runs = $metrics['wrapper_to_content_ratio'] > $ratio ? $this->ratioFoldableRuns($blocks) : array();
        $this->wrapperBudgetExceeded = array() !== $runs
            && $wrappers - array_sum($runs) <= $ratio * ($metrics['content_block_count'] + count($runs));
        return $this->compressGroupChains($blocks);
    }

    /** @param array<int, array<string, mixed>> $blocks @return array<int, array<string, mixed>> */
    private function compressGroupChains(array $blocks): array
    {
        return array_values(array_map(fn (array $block): array => $this->normalizeWrapperChain($block), $blocks));
    }

    /**
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function normalizeWrapperChain(array $block): array
    {
        $candidate = $this->collectWrapperChain($block);
        $chain = $candidate['chain'];
        $terminal = $candidate['terminal'];
        // A group chain already has a native representation: nested core/group
        // wrappers keep every tag, id and class, editable with core tools. Its
        // depth is no reason to give that up. Fold it into a generated
        // companion only for the document's wrapper ratio, or around an
        // element core/group cannot save.
        $terminalName = (string) ($terminal['blockName'] ?? '');
        // Native Group ancestors remain editable even when their terminal is a generated
        // block or an extraction slot. The terminal's transport does not require
        // transporting its native parent boxes in a generated shell too.
        // A captured control owns its own runtime boundary. Keep its native
        // landmark ancestry, without changing transport for unrelated icons.
        $leadingTag = $chain[0]['descriptor']['tagName'] ?? null;
        $nativeTags = 'div' === $leadingTag || ('nav' === $leadingTag && $this->isCapturedControlBox($terminal))
            ? array_merge(self::NATIVE_GROUP_TAGS, array('nav'))
            : self::NATIVE_GROUP_TAGS;
        // Boxes that branch into Groups, or hold nothing, are native whatever
        // element they are.
        $terminalBlocks = ArrayField::array($terminal, 'innerBlocks');
        $branchesOrIsEmpty = ('core/group' === $terminalName && array() === $terminalBlocks)
            || ('core/freeform' === $terminalName && (array() === $terminalBlocks
                || array() !== array_filter($terminalBlocks, static fn (array $child): bool => 'core/group' === ($child['blockName'] ?? null))));
        $nativeGroupTree = $branchesOrIsEmpty
            || array() === array_filter($chain, static fn (array $entry): bool => ! in_array($entry['descriptor']['tagName'], $nativeTags, true));
        // The ratio budget belongs to the document, not each component. An
        // empty visual branch can have no content leaves while the complete
        // document is comfortably within budget; folding it buys no policy gain.
        if ($nativeGroupTree && $this->wrapperBudgetExceeded && 'core/freeform' === $terminalName && array() !== $terminalBlocks && 2 <= count($chain)) {
            $nativeMetrics = (new EditabilityReport())->fromBlocks(array($block))['metrics'];
            $nativeGroupTree = $nativeMetrics['wrapper_to_content_ratio'] <= EditabilityPolicy::THRESHOLDS['wrapper_to_content_ratio'];
        }
        $terminalIsShell = $this->sourceElementClassifier->isLayoutShellBlock($terminal);
        if (WrapperDecision::projectedChainFold($nativeGroupTree, count($chain), $terminalIsShell)->isFold()) {
            $folded = $this->foldWrapperChain($chain, $terminal);
            $folded['innerBlocks'] = $this->compressGroupChains($folded['innerBlocks'] ?? array());
            return $folded;
        }

        if (array() !== $chain) {
            $block['_wrapper_normalization_boundary'] = 'single_wrapper';
        } elseif (null !== $candidate['boundary']) {
            $block['_wrapper_normalization_boundary'] = $candidate['boundary'];
        }
        if (is_array($block['innerBlocks'] ?? null)) {
            $block['innerBlocks'] = $this->compressGroupChains($block['innerBlocks']);
        }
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
     * The length of every run the document ratio rule may fold: those around
     * a non-empty conversion fragment.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return list<int>
     */
    private function ratioFoldableRuns(array $blocks): array
    {
        $runs = array();
        foreach ($blocks as $block) {
            ['chain' => $chain, 'terminal' => $terminal] = $this->collectWrapperChain($block);
            $folds = 2 <= count($chain) && 'core/freeform' === ($terminal['blockName'] ?? null) && array() !== ($terminal['innerBlocks'] ?? array());
            if ($folds) $runs[] = count($chain);
            array_push($runs, ...$this->ratioFoldableRuns(ArrayField::array($folds ? $terminal : $block, 'innerBlocks')));
        }
        return $runs;
    }

    /** @param array<string,mixed> $block @return array{chain:array<int,array{block:array<string,mixed>,descriptor:array<string,mixed>}>,terminal:array<string,mixed>,boundary:?string} */
    private function collectWrapperChain(array $block): array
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
        if ($this->isSharedPageFrame($block)) return 'shared_page_frame';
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
        if (!in_array($block['blockName'] ?? null, array('core/group'), true) || in_array($block['attrs']['layout']['type'] ?? null, array('grid', 'flex'), true) || isset($block['_binding_token']) || $this->session->transformationProvenanceState()->isBindingAnchor($block['_source_provenance_id'] ?? null) || $this->hasIndependentWrapperOwnership($block) || $this->isSharedPageFrame($block) || in_array(strtolower((string) ($block['attrs']['tagName'] ?? 'div')), array_merge(array('ul', 'ol', 'li'), self::LANDMARK_GROUP_TAGS), true) || ShellLandmarkPolicy::namesRoleOnlyLandmark(ArrayField::array($block, 'attrs'))) return null;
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
        $attrs = array('wrappers' => array_map(static fn (array $wrapper): array => array('tagName' => $wrapper['tagName'], 'attributes' => $wrapper['attributes']), $wrappers));
        return array_filter(array(
            'blockName' => $blockName,
            'attrs' => $attrs,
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
        // Where no fold can keep both boxes on one block, a section around a
        // centred measure can still hold that measure as its padding (#8427).
        $folded = $this->foldedSingleChildWrapper($element, $childBlock)
            ?? ($this->centredMeasures ??= new CentredMeasureFold($this->styleResolver, $this->session, $this->runtimeIslands, $this->sourceElementClassifier, $this->createBlock, $this))->fold($element, $childBlock);
        return null === $folded ? null : FoldedWrapperLanguage::carry($element, $this->withImageLine($element, $this->withFoldedClassTextStyles($element, $childBlock, $folded)));
    }

    /** @param array<string, mixed> $block The block that takes the wrapper's place. @return array<string, mixed> */
    public function withImageLine(DOMElement $wrapper, array $block): array
    {
        $attrs = (new WrapperImageLine($this->session, $this->styleResolver))->alignedAttributes($wrapper, $block);
        return null === $attrs ? $block : $this->createBlock->createBlock('core/image', $attrs, array(), null) + $block;
    }

    /** @param array<string, mixed> $childBlock @return array<string, mixed>|null */
    private function foldedSingleChildWrapper(DOMElement $element, array $childBlock): ?array
    {
        if (null !== $this->decision()->neighbourRules($element, $childBlock)) return null;
        // A frame around a background ratio box folds into the box's figure
        // before the generic guards, which keep any wrapper whose geometry
        // differs from its child's (#4397).
        $framed = ($this->backgroundFigureFrames ??= new BackgroundFigureFrameFold($this->styleResolver, $this->session, $this->createBlock, $this))->fold($element, $childBlock);
        if (null !== $framed) return $framed;
        // A picture takes over on which devices the frame it fills is shown.
        $deviceMoves = 'core/image' === ($childBlock['blockName'] ?? null) && null !== $this->withDeviceVisibility && null !== $this->onlyShowsPerDevice && ($this->onlyShowsPerDevice)($element);
        $preflight = $this->decision()->preflight($element, $childBlock, $deviceMoves);
        if ( null === $preflight && $deviceMoves ) return self::withoutAuthoredRuntimeStateClasses($element, $this->restatedWrapperFold($element, $childBlock));
        if ( null !== $preflight ) {
            // The observation of classes a script had added, the id a hash
            // link names and an attribute only author CSS reads are not script
            // identity. They still keep the wrapper from the paths that prove
            // nothing about them, but not from the fold that proves box,
            // paint, selectors and scripts.
            $this->restatedIdentity ??= new RestatedWrapperIdentity($this->session, $this->runtimeIslands);
            return $this->decision()->onlyWrapperIndependentAttributesKeep($preflight, $element, $childBlock, $this->restatedIdentity, $deviceMoves)
                ? self::withoutAuthoredRuntimeStateClasses($element, $this->restatedWrapperFold($element, $childBlock))
                : null;
        }
        $textWrapper = $this->coalescedInheritedTextWrapper($element, $childBlock);
        if (null !== $textWrapper) return $textWrapper;
        $absorbed = $this->absorbedNeutralChild($element, $childBlock);
        if (null !== $absorbed) return $absorbed;
        // Unpainted wrappers that only set the text's measure (#4397).
        $measured = ($this->textMeasureFrames ??= new TextMeasureFrameFold($this->styleResolver, $this->session, $this->runtimeIslands, $this->sourceElementClassifier, $this->createBlock, $this))->fold($element, $childBlock);
        if (null !== $measured) return $measured;
        // A painted box around one bare label is the label's paragraph.
        $painted = ($this->paintedTextFrames ??= new PaintedTextFrameFold($this->styleResolver, $this->session, $this->runtimeIslands, $this->sourceElementClassifier, $this->createBlock, $this))->fold($element, $childBlock);
        if (null !== $painted) return $painted;
        $resolution = $this->decision()->resolve($element, $childBlock);
        if ( ! $resolution['disposition']->isCoalesce() ) {
            return $this->absorbedPaddingShell($element, $childBlock)
                ?? $this->restatedWrapperFold($element, $childBlock)
                // The box around a child that states only padding takes the padding.
                ?? ($this->paddingOnlyChildren ??= new PaddingOnlyChildFold($this->styleResolver, $this->session, $this->runtimeIslands, $this->sourceElementClassifier, $this->createBlock, $this))->fold($element, $childBlock);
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

    /**
     * An inline wrapper around one block, folded into it when its evidence
     * and rules prove it adds nothing ({@see BoxTreeWrapperEvidence::isTransparent()}).
     *
     * @param array<string, mixed> $childBlock @return array<string, mixed>|null
     */
    public function foldedInlineWrapper(DOMElement $element, array $childBlock): ?array
    {
        $folded = null === $this->decision()->neighbourRules($element, $childBlock) && null === $this->decision()->preflight($element, $childBlock) ? $this->restatedWrapperFold($element, $childBlock) : null;
        return null === $folded ? null : FoldedWrapperLanguage::carry($element, $this->withFoldedClassTextStyles($element, $childBlock, $folded));
    }

    /**
     * A link wrapper around one block, whose destination that block's content
     * now carries, folded into the block when the wrapper's evidence and
     * rules prove its box adds nothing. What the link's own type rules
     * declare moves with the classes that name its source tag. The guards
     * are the ones every inline wrapper passes.
     *
     * @param array<string, mixed> $childBlock
     * @param list<string> $carriers The classes the projection matches the link's type rules by.
     * @return array<string, mixed>|null
     */
    public function foldedLinkWrapper(DOMElement $anchor, array $childBlock, array $carriers): ?array
    {
        $this->restatedLinkCarriers = $carriers;
        try {
            return $this->foldedInlineWrapper($anchor, $childBlock);
        } finally {
            $this->restatedLinkCarriers = array();
        }
    }

    /**
     * A form around one group, as that group with the form's tag and id, when
     * its evidence and rules prove that its box adds nothing.
     *
     * @param array<string, mixed> $childBlock @return array<string, mixed>|null
     */
    public function foldedForm(DOMElement $form, array $childBlock): ?array
    {
        return 'form' === strtolower($form->tagName) ? $this->foldedInlineWrapper($form, $childBlock) : null;
    }

    /**
     * The folded survivor's record of script-added classes, less the ones the
     * wrapper authored: they are the survivor's own now, and chrome
     * comparison strips every class the record names.
     *
     * @param array<string, mixed>|null $block @return array<string, mixed>|null
     */
    private static function withoutAuthoredRuntimeStateClasses(DOMElement $wrapper, ?array $block): ?array
    {
        $record = $block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::RUNTIME_STATE_CLASSES] ?? null;
        if (! is_string($record)) return $block;
        $classes = array_diff(SourceDom::tokens($record), SourceDom::classNames($wrapper));
        if (array() !== $classes) {
            $block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::RUNTIME_STATE_CLASSES] = implode(' ', $classes);
            return $block;
        }
        unset($block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::RUNTIME_STATE_CLASSES]);
        if (array() === $block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY]) unset($block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY]);
        if (array() === $block['attrs']['metadata']) unset($block['attrs']['metadata']);
        return $block;
    }

    private ?BackgroundFigureFrameFold $backgroundFigureFrames = null;

    private ?TextMeasureFrameFold $textMeasureFrames = null;

    private ?PaintedTextFrameFold $paintedTextFrames = null;

    private ?PaddingOnlyChildFold $paddingOnlyChildren = null;

    private ?CentredMeasureFold $centredMeasures = null;

    private ?RestatedWrapperFold $restatementProof = null;

    /** Drop the fold proofs' indexes once the document is converted. */
    public function release(): void
    {
        $this->restatementProof = null;
    }

    /** @var list<string> While a link its content already carries is folded ({@see self::foldedLinkWrapper()}), the classes naming its source tag. */
    private array $restatedLinkCarriers = array();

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
        $decision = $this->restatedDecision($element, $childBlock);
        if (null !== $decision && 'core/image' === ($childBlock['blockName'] ?? null)) {
            // A picture block that states its full size itself fills the figure that
            // has the frame's. One that fills it one way only keeps the frame.
            $fills = '100%' === ($childBlock['attrs']['width'] ?? null) && '100%' === ($childBlock['attrs']['height'] ?? null);
            foreach (array_intersect(array('width', 'height'), array_merge(array(), ...array_values($decision['exclusions']))) as $size) {
                if (! $fills && '100%' === ($childBlock['attrs'][$size] ?? null)) return null;
                // With the frame's own size, it no longer fills what it is in.
                $childBlock['attrs']['className'] = implode(' ', array_diff(SourceDom::tokens((string) ($childBlock['attrs']['className'] ?? '')), array(SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS)));
                // Nor does its figure, which was given the frame's full height.
                $images = 'height' === $size ? array($decision['source_child'], ...array_filter(SourceDom::descendantElements($decision['source_child']), static fn (DOMElement $element): bool => 'img' === strtolower($element->tagName))) : array();
                foreach ($images as $image) $childBlock['attrs']['className'] = implode(' ', $this->styleResolver->imageBox()->withoutInjectedFigureHeight(SourceDom::tokens((string) $childBlock['attrs']['className']), $image));
            }
        }
        return null === $decision ? null : $this->restated($element, $childBlock, $decision);
    }

    /**
     * List items holding one paragraph each, as that paragraph with its
     * item's classes, or null unless every one can be: the item is then the
     * box its text is written in. `marker` is what the list's bullets or
     * numbers have to state to look the same.
     *
     * @param list<array{0: DOMElement, 1: array<string, mixed>}> $items Each item with the paragraph block it lowered to.
     * @return array{items: list<array<string, mixed>>, marker: array<string, string>}|null
     */
    public function textItems(array $items): ?array
    {
        $decisions = array();
        $marker = null;
        foreach ($items as $index => [$item, $paragraph]) {
            $text = $this->soleElementChildOf($item);
            if (null === $text || 'p' !== strtolower($text->tagName)) return null;
            // A box a rule generates in the paragraph would stand in the item itself.
            foreach ($this->session->sourceStyleResolutionState()->pseudoElementRules() as $rule) {
                if (isset($rule['declarations']['content']) && $this->session->sourceStyleResolutionState()->matches($text, $rule['selector'])) return null;
            }
            // The item has no margins of the browser's own, as a paragraph does.
            foreach (array('margin-top', 'margin-bottom') as $margin) {
                if (array() !== array_diff($this->session->boxTreeWrapperEvidence()->usedValues($text, $margin) ?? array(''), array('0px'))) return null;
            }
            $styles = ($this->listMarkers ??= new ListMarkerEvidence($this->session, $this->styleResolver))->markerStyles($item, $text);
            if (null === $styles || $styles !== ($marker ??= $styles) || null !== $this->decision()->neighbourRules($item, $paragraph)) return null;
            $preflight = $this->decision()->preflight($item, $paragraph);
            $this->restatedIdentity ??= new RestatedWrapperIdentity($this->session, $this->runtimeIslands);
            if (null !== $preflight && ! $this->decision()->onlyWrapperIndependentAttributesKeep($preflight, $item, $paragraph, $this->restatedIdentity)) return null;
            $decision = $this->restatedDecision($item, $paragraph, true);
            if (null === $decision || ! $decision['source_child']?->isSameNode($text)) return null;
            // What a rule of the item would set over the paragraph's own, the
            // item states itself: an exception would have to stand in every
            // copy of the stylesheet, and pages and shared parts are projected
            // apart (#11030).
            if (array() !== $decision['exclusions']) {
                $settings = ($this->listTexts ??= new ListItemTextStyles($this->session, $this->styleResolver))->settings($item, $text, array_values(array_unique(array_merge(...array_values($decision['exclusions'])))));
                if (null === $settings) return null;
                $items[$index][1]['attrs'] = ListItemTextStyles::stated($paragraph['attrs'], $settings);
                $decision['exclusions'] = array();
            }
            $decisions[] = $decision;
        }
        $blocks = array();
        foreach ($items as $index => [$item, $paragraph]) {
            $blocks[] = FoldedWrapperLanguage::carry($item, $this->withFoldedClassTextStyles($item, $paragraph, self::withoutAuthoredRuntimeStateClasses($item, $this->restated($item, $paragraph, $decisions[$index])) ?? $paragraph));
        }
        return array('items' => $blocks, 'marker' => $marker ?? array());
    }

    private ?ListMarkerEvidence $listMarkers = null;

    private ?ListItemTextStyles $listTexts = null;

    /**
     * The proven fold of the wrapper into its child's block, or null.
     *
     * @param array<string, mixed> $childBlock
     * @return array<string, mixed>|null {@see WrapperDecision::restatedWrapperFold()}
     */
    private function restatedDecision(DOMElement $element, array $childBlock, bool $listItem = false): ?array
    {
        $linkCarriers = $this->restatedLinkCarriers;
        $evidence = $this->session->boxTreeWrapperEvidence();
        if (! $evidence->hasEvidence()) return null;
        $this->restatementProof ??= new RestatedWrapperFold($this->session, fn (string $property): bool => $this->isInheritedTextProperty($property), $this->styleResolver);
        $this->restatedIdentity ??= new RestatedWrapperIdentity($this->session, $this->runtimeIslands);
        $decision = $this->decision()->restatedWrapperFold(
            $element,
            $childBlock,
            $evidence,
            $this->restatedIdentity,
            fn (DOMElement $wrapper, DOMElement $child, string $movedId, array $movedAttributes, array $projectedAttributes, array $chain, bool $rulesCompiled, string $movedTag): array => $this->restatementProof->prove($wrapper, $child, $movedId, $movedAttributes, $evidence, $projectedAttributes, $chain, $rulesCompiled, array() !== $linkCarriers, movedTag: $movedTag),
            static function (DOMElement $wrapper): bool {
                $parent = $wrapper->parentNode;
                return $parent instanceof DOMElement && in_array(strtolower($parent->tagName), array('body', 'html'), true);
            },
            array() !== $linkCarriers,
            $listItem
        );
        return $decision['disposition']->isFold() && $decision['source_child'] instanceof DOMElement ? $decision : null;
    }

    /**
     * The child's block with what the wrapper brings to it.
     *
     * @param array<string, mixed> $childBlock
     * @param array<string, mixed> $decision {@see self::restatedDecision()}
     * @return array<string, mixed>
     */
    private function restated(DOMElement $element, array $childBlock, array $decision): array
    {
        $linkCarriers = $this->restatedLinkCarriers;
        $evidence = $this->session->boxTreeWrapperEvidence();
        $sourceChild = $decision['source_child'];
        // Nothing to restate: the wrapper drops and the child stays as built,
        // so a binding that replaces it still finds its own markup.
        if ($decision['restates_nothing']) return $childBlock;

        $projections = $this->session->authorSelectorProjectionState();
        // A projected attribute becomes an engine-owned class on the child;
        // the arms that read it name that class. The values are part of the
        // name: two wrappers told apart by a value keep separate rules.
        $projectedClass = array() === $decision['projected_attributes']
            ? ''
            : $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-fold:' . json_encode($decision['projected_attributes'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        // A rule that moved names both boxes at once, and the marker of the one
        // left: elsewhere a box can have the classes of both without a fold.
        $foldedClass = '';
        if (array() !== array_filter(array_merge(array(), ...array_values($decision['arms'])), RestatedWrapperFold::namesFoldedBox(...))) {
            $foldedClass = $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-arms:' . json_encode($decision['arms'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        foreach ($decision['arms'] as $selector => $arms) {
            foreach ($arms as $arm) {
                $written = '' === $projectedClass ? $arm : RestatedWrapperFold::projectedArm($arm, $projectedClass);
                $projections->addRestatedSelectorArm($selector, '' === $foldedClass ? $written : RestatedWrapperFold::markedArm($written, $foldedClass), $arm, $element->getNodePath() ?? '');
            }
        }
        // A wrapper declaration the child's own value shadowed stays off the
        // child: the rule spares the element carrying this marker.
        $exclusionClass = '';
        if (array() !== $decision['exclusions']) {
            // Named by what it spares, never by where the child sits: a shared
            // part compiled with every page must carry one marker for its
            // template part and every route's sheet to agree on.
            $exclusionClass = $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-exclusion:' . json_encode($decision['exclusions'], JSON_UNESCAPED_SLASHES));
            foreach ($decision['exclusions'] as $selector => $properties) $projections->addRestatedSelectorExclusion($selector, $properties, $exclusionClass);
        }
        // A rule that would now reach inside the child, a level below what it
        // reached, stays out of it.
        $sparedClass = '';
        if (array() !== $decision['spared']) {
            $sparedClass = $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-spared:' . json_encode($decision['spared'], JSON_UNESCAPED_SLASHES));
            $moved = array_map(static fn (string $class): string => '.' . $class, SourceDom::classNames($element));
            if ('' !== $decision['moved_id']) $moved[] = '#' . $decision['moved_id'];
            foreach ($decision['spared'] as $selector) $projections->spareInsideRestated($selector, $sparedClass, $moved);
        }
        // The wrapper never shrank below its child. The child, now the flex
        // item, has a width it would shrink below.
        $rigidClass = '';
        if ($evidence->isRigidFlexItem($element, $decision['folded_chain'][0] ?? $sourceChild)) {
            $rigidClass = $projections->ensureAttributeMarker($element->getNodePath() ?? '', 'restated-wrapper-rigid-flex-item');
            $this->session->sourceTargetProjectionState()->record(SourceDom::elementSelector($sourceChild), '.' . $rigidClass, 'flex-shrink:0');
        }
        // What moves lands on the source child too, so every later reader of
        // the child (attribute transport, direction) sees it there.
        foreach ($decision['moved_attributes'] as $name => $value) $sourceChild->setAttribute($name, $value);
        $childAttrs = ArrayField::array($childBlock, 'attrs');
        // A device's own inline style replaces the one the wrapper's is now part of.
        $record = $sourceChild->getAttribute(CaptureEvidence::DEVICE_INLINE);
        if ('' !== $record && ! $evidence->isPassThroughFrame($element, $sourceChild)) {
            $stated = $record;
            foreach (array_diff_key(RestatedWrapperIdentity::provableInlineDeclarations($element) ?? array(), SourceDeclarations::inline($sourceChild)) as $property => $value) {
                if (('display' === $property && true === $this->restatedIdentity?->inlineDisplayIsInitial($element)) || (str_starts_with($property, 'padding') && CssValueInspector::isZeroLength($value))) continue;
                $stated = SourceDeclarations::addedOnDevices($stated, $property . ':' . $value);
            }
            $sourceChild->setAttribute(CaptureEvidence::DEVICE_INLINE, $stated);
            if ($record === ($childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::DEVICE_INLINE] ?? null)) $childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::DEVICE_INLINE] = $stated;
        }
        // The wrapper's zero padding would erase padding the child has from
        // CSS alone; the child's block already states its own.
        foreach (ArrayField::array(ArrayField::array(ArrayField::array($decision['attrs'], 'style'), 'spacing'), 'padding') as $side => $value) {
            if (is_string($value) && CssValueInspector::isZeroLength($value)) unset($decision['attrs']['style']['spacing']['padding'][$side]);
        }
        if (isset($decision['attrs']['style'])) {
            $childAttrs['style'] = array_replace_recursive($decision['attrs']['style'], $childAttrs['style'] ?? array());
        }
        $childAttrs['className'] = SourceDom::mergeClassNames((string) ($decision['attrs']['className'] ?? ''), (string) ($childAttrs['className'] ?? ''), ...SourceDom::classNames($element), ...array_filter(array($projectedClass, $foldedClass, $exclusionClass, $sparedClass, $rigidClass)), ...$linkCarriers);
        $childAttrs['className'] = $this->withoutOverriddenZeroBoxes($element, (string) $childAttrs['className']);
        if ('core/buttons' === ($childBlock['blockName'] ?? null) && in_array('width', array_merge(...array_values($decision['exclusions'])), true)) {
            foreach (SourceDom::tokens((string) $childAttrs['className']) as $class) $this->session->generatedSupportStylesheetState()->releaseButtonsBlockWidth($class);
        }
        $childAttrs = $this->withFoldedWrapperTextPaint($element, $sourceChild, $childAttrs, (string) ($childBlock['blockName'] ?? ''));
        $childAttrs = $this->withoutWrapperDeferringStyle($element, $childAttrs);
        if (null !== $this->withDeviceVisibility && array() !== array_intersect_key($decision['moved_attributes'], array(CaptureEvidence::DEVICE_ONLY => true, CaptureEvidence::DEVICE_HIDE => true))) $childAttrs = ($this->withDeviceVisibility)($childAttrs, $sourceChild);
        if ('' !== $decision['moved_id']) $childAttrs['anchor'] = $decision['moved_id'];
        if ('' !== $decision['moved_tag'] && 'core/group' === ($childBlock['blockName'] ?? null)) {
            $childAttrs['tagName'] = $decision['moved_tag'];
            // A provider that renders the form itself gives the group another
            // tag: rules naming the form reach the group by this class.
            if ('form' === $decision['moved_tag']) $childAttrs['className'] = SourceDom::mergeClassNames((string) ($childAttrs['className'] ?? ''), $projections->tagMarker('form'));
        }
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
            + array_flip(array(CaptureEvidence::VIEWPORT_ENTRANCE, CaptureEvidence::RESPONSIVE_FRAGMENT)) + BlockMaterializer::viewportEntranceStateAttributes($sourceChild));
        if (array() !== $carried) {
            $runtime = is_array($childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? null) ? $childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] : array();
            $runtime = array_merge($carried, $runtime);
            ksort($runtime);
            $childAttrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = $runtime;
        }
        return ($this->blockFactory ??= new BlockFactory())->rebuild($childBlock, $childAttrs);
    }

    /**
     * A box a global reset zeroes carries that zero as an engine class. Where
     * the wrapper's rules space the same side, at any width or device, the
     * child is now the box they space, and the class would outrank them.
     */
    private function withoutOverriddenZeroBoxes(DOMElement $wrapper, string $className): string
    {
        $generated = $this->session->generatedSupportStylesheetState();
        $classes = SourceDom::tokens($className);
        foreach ($classes as $index => $class) {
            $zero = $generated->globalZeroBox($class);
            if (null === $zero) continue;
            $kept = array_values(array_filter($zero['sides'], fn (string $side): bool => ! $this->spacesSide($wrapper, $zero['box'], $side)));
            if ($kept === $zero['sides']) continue;
            unset($classes[$index]);
            if (array() !== $kept) $classes[] = $generated->globalZeroBoxMarker($zero['block'], $zero['box'], $kept);
        }
        return implode(' ', $classes);
    }

    private function spacesSide(DOMElement $element, string $box, string $side): bool
    {
        $axis = in_array($side, array('top', 'bottom'), true) ? 'block' : 'inline';
        $properties = array($box, $box . '-' . $side, $box . '-' . $axis, $box . '-' . $axis . '-start', $box . '-' . $axis . '-end');
        foreach ($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, $properties) as $property => $values) {
            foreach ($values as $value) {
                $value = CssValueInspector::withoutImportant($value);
                if ($property === $box && CssValueInspector::hasPositionalSides($value)) {
                    $value = CssValueInspector::expandBoxShorthand($value)[array_search($side, array('top', 'right', 'bottom', 'left'), true)];
                }
                if ('' !== trim($value) && ! CssValueInspector::isZeroLength($value)) return true;
            }
        }
        return false;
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

    /**
     * A folded block naming the static text colour and font a class recipe
     * paints it with, when the fold changed the class list the site plan would
     * bind them by. Every fold merges class lists, so this runs once on
     * whatever any of them returns. The merged list (`.rel.copy`) can paint
     * another value elsewhere, or appear nowhere in the source, so no
     * class-list observation describes it; the block then names the value
     * itself. The element nearest the text that declares a property paints it.
     * A value that varies by state or media stays in CSS.
     *
     * @param array<string, mixed> $childBlock The wrapper's child before the fold.
     * @param array<string, mixed> $folded
     * @return array<string, mixed>
     */
    private function withFoldedClassTextStyles(DOMElement $wrapper, array $childBlock, array $folded): array
    {
        if ($folded === $childBlock || ! in_array($folded['blockName'] ?? '', array('core/group', 'core/paragraph', 'core/heading'), true)) return $folded;
        $chain = $this->foldedChainSourceChild($wrapper, $childBlock);
        if (null === $chain) return $folded;
        $elements = array($chain[0], ...array_reverse($chain[1]), $wrapper);
        $attrs = ArrayField::array($folded, 'attrs');
        $named = $attrs;
        if (! isset($attrs['textColor']) && ! isset($attrs['style']['color']['text'])) {
            $color = $this->foldedClassValue($elements, $attrs, array('color'), $this->styleResolver->classRecipeTextColor(...));
            if (null !== $color) $named['style']['color']['text'] = $color;
        }
        // The text in a group inherits its font, so a group names it too.
        if (! isset($attrs['fontFamily']) && ! isset($attrs['style']['typography']['fontFamily'])) {
            $family = $this->foldedClassValue($elements, $attrs, array('font-family', 'font'), $this->styleResolver->classRecipeFontFamily(...));
            if (null !== $family) $named['style']['typography']['fontFamily'] = $family;
        }
        return $named === $attrs ? $folded : ($this->blockFactory ??= new BlockFactory())->rebuild($folded, $named);
    }

    /**
     * @param list<DOMElement> $elements The folded elements, nearest the text first.
     * @param array<string, mixed> $attrs
     * @param non-empty-list<string> $properties The property, then a shorthand that sets it.
     * @param callable(DOMElement): string $recipe
     */
    private function foldedClassValue(array $elements, array $attrs, array $properties, callable $recipe): ?string
    {
        $painted = null;
        foreach ($elements as $element) {
            foreach ($properties as $property) {
                if ($this->styleResolver->hasStateStyleFamily($element, $property) || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, $property)) return null;
            }
            if (array() === array_intersect_key(SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element)), array_flip($properties))
                && (! in_array('font', $properties, true) || null === $this->styleResolver->typography()->restingFontShorthand($element))) continue;
            $painted = $element;
            break;
        }
        if (null === $painted) return null;
        $merged = array_intersect(array_merge(...array_map(SourceDom::classNames(...), $elements)), SourceDom::tokens((string) ($attrs['className'] ?? '')));
        if (array() === array_diff($merged, SourceDom::classNames($painted))) return null;
        $value = $recipe($painted);
        if ('' === $value) return null;
        $mapped = $this->styleResolver->styleAttributeMapper()->map(array($properties[0] => $value), static fn (string $value): string => $value)['style'] ?? array();
        $mapped = 'color' === $properties[0] ? ($mapped['color']['text'] ?? '') : ($mapped['typography']['fontFamily'] ?? '');
        return is_string($mapped) && '' !== $mapped ? $mapped : null;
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
        // The surviving box is the wrapper's. When the wrapper has an identity
        // of its own, the block is the wrapper's too, so its id and the
        // attributes rules read come from there; the child has neither.
        $owner = '' !== SourceDom::attr($element, 'id') || array() !== SourceDom::safeDataAttributes($element) ? $element : $child;
        return $this->createBlock->createBlock($name, $attrs, $childBlock['innerBlocks'] ?? array(), $owner);
    }

    /** Whether author rules pick out elements by a `data-*` attribute this element carries. */
    public function hasRuleSubjectDataAttribute(DOMElement $element): bool
    {
        $subjects = $this->session->authorStyleAnalysis()->styleRuleCandidateIndex()['attributes'];
        foreach ($element->attributes ?? array() as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (str_starts_with($name, 'data-') && isset($subjects[$name])) return true;
        }
        return false;
    }

    /**
     * What the child's box declares that the wrapper does not already
     * receive from the same rules. A reset both boxes match (`div{margin:0}`)
     * already lost to the wrapper's own spacing, and no rule is added by
     * moving the child's classes onto the wrapper, so it owns nothing. Only a
     * zero does: a shared `padding:20px` adds up across the two boxes.
     *
     * @param array<string, string> $childDeclarations
     * @return array<string, string>
     */
    public function declarationsWrapperLacks(DOMElement $wrapper, DOMElement $child, array $childDeclarations): array
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $own = SourceDeclarations::inline($child);
        foreach ($this->session->authorStyleMatchCandidates($child) as $rule) {
            if (! $rule['parsed']['supported'] || ! $cache->matches($child, $rule['selector'], $rule['parsed'], true)['matches']) continue;
            if ($cache->matches($wrapper, $rule['selector'], $rule['parsed'], true)['matches']) continue;
            $own += $rule['declarations'];
        }
        return array_filter(
            $childDeclarations,
            static fn (string $value, string $property): bool => isset($own[$property]) || CssValueInspector::isNonZero(CssValueInspector::comparable($value)),
            ARRAY_FILTER_USE_BOTH
        );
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

    /**
     * @param array<string, mixed> $childBlock
     */
    public function matchingSourceChild(DOMElement $element, array $childBlock): ?DOMElement
    {
        $provenanceId = $childBlock['_source_provenance_id'] ?? null;
        $sourceChild = is_int($provenanceId)
            ? $this->sameSourceGroupChainLeaf($element, $provenanceId)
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
        if (! $target instanceof DOMElement && ! is_int($provenanceId)) return null;
        $folded = array();
        for ($node = ($this->soleElementChild)($element), $depth = 0; $node instanceof DOMElement && $depth < 32; $node = ($this->soleElementChild)($node), ++$depth) {
            if ($node === $target) return array($node, $folded);
            if (! $target instanceof DOMElement && $this->hasSourceMarkup($node, $provenanceId)) {
                return array($node, $folded);
            }
            $folded[] = $node;
        }
        return null;
    }

    /**
     * The author selector that would read other siblings once the child block
     * takes the wrapper's place, with every box already folded into it.
     *
     * @param array<string, mixed> $childBlock
     */
    public function neighbourRuleChangedByFold(DOMElement $element, array $childBlock): ?string
    {
        return $this->session->authorStyleAnalysis()->neighbourRuleChangedByFold($element, function () use ($element, $childBlock): array {
            $found = $this->foldedChainSourceChild($element, $childBlock);
            return array_values(null === $found ? array_filter(array(($this->soleElementChild)($element))) : array(...$found[1], $found[0]));
        });
    }

    /** @param array<string, mixed> $block */
    public function syntheticImageGeometryLeaf(array $block): bool
    {
        $className = (string) ($block['attrs']['className'] ?? '');
        return 'core/image' === ($block['blockName'] ?? null)
            && str_contains($className, SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS)
            && (bool) preg_match('/(?:^|\s)be-inline-geometry-[a-f0-9-]+(?:\s|$)/', $className);
    }

    /**
     * Whether a rule reaches the image through an ancestor (`.frame .icon`)
     * to paint or pad its box. The geometry class of a synthetic image
     * carries its size only, so that rule has to keep matching.
     */
    public function contextRulePaintsImageBox(DOMElement $image): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->session->authorStyleMatchCandidates($image) as $selector ) {
            if ( ! $selector['parsed']['supported'] || array() === ($selector['parsed']['combinators'] ?? array()) ) continue;
            $box = array_filter($selector['declarations'], static fn (string $property): bool => 1 === preg_match('/^(?:background|border|box-shadow|outline|padding)/', $property), ARRAY_FILTER_USE_KEY);
            if ( array() === $box || $this->hasOnlyRenderNeutralBoxAffectingDeclarationMap($box) ) continue;
            if ( $cache->matches($image, $selector['selector'], $selector['parsed'], true)['matches'] ) return true;
        }
        return false;
    }

    /** Elements {@see self::rulesAreCompiled()} reads before it keeps the wrapper unproven. */
    private const COMPILED_RULES_ELEMENT_BUDGET = 4000;

    /** @var array<string, array{tokens: array<string, true>, local: list<array{0: string, 1: array<string, mixed>}>, descendant: list<list<array{0: string, 1: array<string, mixed>}>>, structural: list<array{0: string, 1: array<string, mixed>, 2: bool}>}> By the frame scopes left out. */
    private array $authoredSelectors = array();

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
        // An inlined frame's rules reach no element outside it, wherever a
        // wrapper around the frame goes.
        $otherFrames = $this->session->authorStyleAnalysis()->otherFrameScopes($wrapper);
        $authored = $this->authoredSelectors[implode(' ', $otherFrames)] ??= $this->indexAuthoredSelectors($otherFrames);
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
     * @param list<string> $otherFrames Scopes whose rules are left out.
     * @return array{tokens: array<string, true>, local: list<array{0: string, 1: array<string, mixed>}>, descendant: list<list<array{0: string, 1: array<string, mixed>}>>, structural: list<array{0: string, 1: array<string, mixed>, 2: bool}>}
     */
    private function indexAuthoredSelectors(array $otherFrames): array
    {
        $index = array('tokens' => array(), 'local' => array(), 'descendant' => array(), 'structural' => array());
        $universal = CssSelectorMatcher::parse('*');
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            foreach ($rule['selectors'] as $entry) {
                $text = trim((string) preg_replace('~/\*.*?\*/~s', '', (string) $entry['selector']));
                if ('' === $text || RuleMatchSelectorCompilation::isCompiledSelector($text) || AuthorStyleAnalysis::isScopedTo($text, $otherFrames)) continue;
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
    public static function widenedSelector(string $selector): string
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

    /**
     * Whether a compound left of the selector's subject can stand for an
     * element carrying some of these tokens.
     *
     * @param array<string, mixed> $parsed
     * @param array<string, true> $tokens
     */
    private static function canReadAncestor(array $parsed, array $tokens): bool
    {
        foreach (CssSelectorMatcher::relativeRequirements($parsed) ?? array(array()) as $required) {
            foreach ($required as $alternatives) {
                if (array() === array_intersect_key($tokens, array_fill_keys($alternatives, true))) continue 2;
            }
            return true;
        }
        return false;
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

        // A descendant keeps its attributes, siblings and content. Only a rule
        // that can read a folded box as its ancestor can match it differently.
        $promotedTag = $restatedTag ?? $this->transferableGroupTag(strtolower($element->tagName));
        $foldTokens = null === $promotedTag ? array() : array('<' . $promotedTag => true);
        foreach ( $chain as $node ) $foldTokens = RestatedWrapperFold::carriedTokens($node, $foldTokens);
        $descendantMatchesBefore = array();
        $relatedCandidates = array_filter($beforeCandidates, static fn (array $selector): bool => self::canReadAncestor($selector['parsed'], $foldTokens));
        foreach ( $descendants as $index => $node ) {
            foreach ( $relatedCandidates as $selector ) {
                $descendantMatchesBefore[$index][$selector['key']] = $selector['parsed']['supported']
                    && $this->session->sourceStyleResolutionState()->selectorMatchCache->matches($node, $selector['selector'], $selector['parsed'], true)['matches'];
            }
        }

        $childClass = SourceDom::attr($child, 'class');
        $chainClasses = array_map(fn (DOMElement $node): string => SourceDom::attr($node, 'class'), $chain);
        $mergedClass = SourceDom::mergeClassNames(...$chainClasses);
        $childParent = $child->parentNode;
        $childNextSibling = $child->nextSibling;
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

        $relatedCandidates = $survives ? array_filter($candidates, static fn (array $selector): bool => self::canReadAncestor($selector['parsed'], $foldTokens)) : array();
        foreach ($survives ? $descendants : array() as $index => $node) {
            foreach ( $relatedCandidates as $key => $selector ) {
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
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->session->authorStyleMatchCandidates($element) as $selector ) {
            $ruleOrder = $selector['rule_order'];
            if ( isset($matchedRules[$ruleOrder]) || ! $selector['parsed']['supported'] ) {
                continue;
            }
            if ( $cache->matches($element, $selector['selector'], $selector['parsed'], true)['matches'] ) {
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
                return $this->definesConsumedCustomProperties($element) || $this->resolvesDifferentlyAcrossViewports($element) || $this->takesSubtreeOutOfFlowOrClips($element) ? null : $proof;
            }
        }
        return null;
    }

    /**
     * A proof compares the target's own box with and without the wrapper; it
     * measures neither the target's siblings nor its overflowing descendants.
     * An out-of-flow wrapper (`position:absolute|fixed`, a float) keeps its
     * subtree out of its parent's flow: reduced, the target enters that flow
     * and moves every sibling after it, including the static position of
     * absolutely positioned siblings without offsets. A wrapper whose
     * `overflow` clips stops clipping the target's descendants. The target
     * box stays the same in both cases, so the proof does not cover them.
     */
    private function takesSubtreeOutOfFlowOrClips(DOMElement $element): bool
    {
        $declarations = $this->matchingAuthorDeclarations($element);
        if (in_array(CssValueInspector::declared($declarations, 'position'), array('absolute', 'fixed'), true)) return true;
        if (!in_array(CssValueInspector::declared($declarations, 'float'), array('', 'none'), true)) return true;
        foreach (array('overflow', 'overflow-x', 'overflow-y') as $property) {
            foreach (CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::declared($declarations, $property)) as $value) {
                if ('visible' !== $value) return true;
            }
        }
        return false;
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
        return FoldedWrapperLanguage::carry($element, $this->createBlock->createBlock((string) $children[0]['blockName'], $childAttrs, $children[0]['innerBlocks'] ?? array(), $sourceChild));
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

    /** Whether the element's safe markup is what the block of this provenance was converted from. */
    private function hasSourceMarkup(DOMElement $element, int $provenanceId): bool
    {
        $provenance = $this->session->transformationProvenanceState();
        $digest = (string) ($provenance->source($provenanceId)['source_digest'] ?? '');
        return '' !== $digest
            && SourceDom::hasFallbackDigest($element, $this->session->authorSelectorProjectionState()->tagMarkers(), $digest, $provenance->sourceElement($provenanceId));
    }

    private function sameSourceGroupChainLeaf(DOMElement $element, int $provenanceId): ?DOMElement
    {
        $child = ($this->soleElementChild)($element);
        while ( $child instanceof DOMElement ) {
            if ( $this->hasSourceMarkup($child, $provenanceId) ) break;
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
