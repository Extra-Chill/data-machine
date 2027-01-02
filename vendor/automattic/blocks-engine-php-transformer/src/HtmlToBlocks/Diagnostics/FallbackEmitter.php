<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\ClassificationContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SubtreeClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CustomBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\GeneratedBlockRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\ReusableComponentState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\RuntimeDomState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\RuntimeSelectorState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DomHelpersTrait;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;

/**
 * Constructs the per-element fallback / behavior-loss emission entries: the
 * `capture*Fallback` family
 * (`html_inline_svg_fallback` / `html_unsafe_inline_svg`,
 * `html_canvas_runtime_fallback`, `html_script_fallback`,
 * `html_template_runtime_fallback` / `html_template_metadata`,
 * `script_static_metadata`) plus the runtime-island construction
 * (`preserved_runtime_island`) and the runtime-script requirement metadata
 * that backs those findings.
 *
 * Collaborators:
 *  - Fallback and script accumulators are owned by the caller. Runtime
 *    island evidence is recorded through the per-transform RuntimeDomState.
 *  - Per-document configuration (`fallbackProvenance`, `runtimeScriptMetadata`,
 *    `RuntimeSelectorState`) is injected via {@see configure()} once per
 *    transform.
 *  - Source-context enrichment is supplied by SourceElementDescription.
 *
 * Fallback HTML helpers come from {@see DomHelpersTrait}; stateless DOM
 * helpers are called on {@see SourceDom}.
 */
final class FallbackEmitter
{
    use DomHelpersTrait;

    /**
     * @var array<string, string>
     */
    private array $fallbackProvenance = array();

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $runtimeScriptMetadata = array();

    private RuntimeSelectorState $runtimeSelectors;

    /** @var array<string, string> */
    private array $sourceTagMarkers = array();

    protected function fallbackSourceTagMarker(string $tagName): string
    {
        return $this->sourceTagMarkers[$tagName] ?? '';
    }

    private readonly SubtreeClassifier $classifier;

    private readonly CustomBlockGenerator $blockGenerator;

    /**
     * Minimum classifier confidence for a `custom_block` verdict to actually
     * trigger generation. Conservative: the classifier's own MIN_SCORE/MARGIN
     * gates already reject weak/ambiguous verdicts (capping UNKNOWN at 0.4), and
     * this floor keeps generation to the high-confidence custom_block tail. On
     * anything below it we keep the existing core/html fallback behavior.
     */
    private const GENERATION_CONFIDENCE_THRESHOLD = 0.7;

    /**
     * Per-transform dedup registry: structure-and-content identity => generated
     * local block name. Only references with identical sanitized render HTML
     * reuse a generated block type.
     *
     * @var array<string, string>
     */
    private array $generatedBlockNames = array();

    /** @var array<string, string> */
    private array $generatedBlockIdentities = array();

    public function __construct(
        private readonly Runtime $runtime,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly ?ReusableComponentState $reusableComponents = null,
        private readonly ?AuthorSelectorProjectionState $selectorProjections = null
    ) {
        $this->classifier     = new SubtreeClassifier();
        $this->blockGenerator = new CustomBlockGenerator();
        $this->runtimeSelectors = new RuntimeSelectorState(array(), array(), array());
    }

    /**
     * Reset the per-transform custom-block dedup registry. Called once per
     * transform so generated-block names/dedup never leak across documents.
     */
    private function containsProjectedCollectionControl(DOMElement $element): bool
    {
        if ($element->hasAttribute('data-blocks-engine-collection-choice') || $element->hasAttribute('data-blocks-engine-collection-choices')) return true;
        foreach ($element->getElementsByTagName('*') as $node) {
            if ($node instanceof DOMElement && ($node->hasAttribute('data-blocks-engine-collection-choice') || $node->hasAttribute('data-blocks-engine-collection-choices'))) return true;
        }
        return false;
    }

    /**
     * Producer link of the classify -> route -> generate chain (issue #497).
     *
     * At a `core/html` fallback decision (a subtree that mapped to nothing
     * native/Automattic), consult the structural classifier. When it returns
     * `custom_block` with high confidence, generate a static-render block
     * definition, register it on the generated block registry (deduped by
     * structure and sanitized content), and return a self-closing
     * block REFERENCE (block name + per-instance attrs, no innerHTML) for the
     * caller to emit instead of raw `core/html`. Returns null to keep the
     * existing fallback behavior whenever the conservative gate is not met.
     *
     * @param bool                             $preserveRoot    Include the source root when it carries required semantics or styling.
     * @return array{blockName: string, attrs: array<string, mixed>}|null
     */
    public function maybeGenerateCustomBlock(DOMElement $element, GeneratedBlockRegistry $registry, bool $preserveRoot = false, bool $confirmedComponent = false): ?array
    {
        if ($this->containsProjectedCollectionControl($element) || $this->containsProductGrid($element) || $this->containsPurchaseForm($element)) return null;
        $result = $this->classifier->classify($element, $this->classificationContext($element));
        if ( ! $confirmedComponent && ! $result->is(SubtreeClassifier::BUCKET_CUSTOM_BLOCK) ) {
            return null;
        }
        if ( ! $confirmedComponent && $result->confidence() < self::GENERATION_CONFIDENCE_THRESHOLD ) {
            return null;
        }

        // Sanitize the subtree markup that becomes the editable, server-rendered
        // content. Nothing to carry => keep the existing fallback behavior.
        // Styled custom-element hosts are part of the component's render
        // contract: dropping them breaks host-scoped selectors and inline paint.
        // Decide before serialization so content-sensitive identity and naming
        // use the same projected root as an explicit preserveRoot request.
        if (str_contains($element->tagName, '-')) {
            foreach (array('class', 'id', 'style') as $attribute) {
                if ('' !== trim($element->getAttribute($attribute))) {
                    $preserveRoot = true;
                    break;
                }
            }
        }
        $projected = $this->sourceTagProjectedClone($element);
        // One component serves every route, so its navigation is saved at
        // rest and the served route restores its current item.
        if ($projected instanceof DOMElement && null !== $this->reusableComponents) {
            $this->reusableComponents->withRestingNavigationEvidence($element, $projected);
            RouteStateProjector::withRestingNavigation($projected);
        }
        if ($projected instanceof DOMElement) {
            $this->withEditorAnchorClass($preserveRoot ? $projected : $this->firstContentElement($projected));
        }
        $content = SourceDom::safeFallbackHtmlString(
            $projected instanceof DOMElement
                ? ($preserveRoot ? SourceDom::outerHtml($projected) : SourceDom::innerHtml($projected))
                : ($preserveRoot ? SourceDom::outerHtml($element) : SourceDom::innerHtml($element))
        );
        if ( '' === trim($content) ) {
            return null;
        }
        $content = $this->blockGenerator->render($this->withEnclosingLink($element, $content));

        $namespace = $this->sanitizeNameSegment($registry->namespace());
        if ( '' === $namespace ) {
            $namespace = 'custom';
        }

        $signature = $this->structuralSignature($element);
        $identity = self::generatedBlockIdentity($signature, $content);
        if ( isset($this->generatedBlockNames[$identity]) ) {
            $localName = $this->generatedBlockNames[$identity];
        } else {
            $localName = $this->generatedBlockLocalName($result->signals(), $identity);
            $this->generatedBlockNames[$identity] = $localName;
            $blockName = $namespace . '/' . $localName;
            $registry->append(array(
                'name'       => $localName,
                'block_json' => $this->blockGenerator->blockJson($blockName, $this->generatedBlockTitle($result->signals())),
                'render'     => $content,
                'assets'     => $this->blockGenerator->assets($blockName),
                'script_dependencies' => array(
                    'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ),
                ),
                // Diagnostic-only; stripped before the payload reaches SSI.
                'signature'  => $signature,
            ));
        }

        // The stored content keeps the source's own elements, so author rules
        // that reach them keep their selectors. Without this, a rule for a
        // control moves to the native button the control did not become.
        if ( null !== $this->selectorProjections ) {
            if ( $preserveRoot ) $this->selectorProjections->markRetainedSourcePath($element->getNodePath() ?? '');
            foreach ( $element->getElementsByTagName('*') as $descendant ) {
                $this->selectorProjections->markRetainedSourcePath($descendant->getNodePath() ?? '');
            }
        }

        return array(
            'blockName' => $namespace . '/' . $localName,
            'attrs'     => $this->blockGenerator->referenceAttributes($content),
        );
    }

    /**
     * The generated block's editor renders its first content element as the block
     * wrapper, whose id is Gutenberg's `block-<clientId>`. Author `#id` rules
     * reach it there through the anchor class, as on every other block.
     */
    private function withEditorAnchorClass(?DOMElement $root): void
    {
        $id = null === $root ? '' : SourceDom::safeAnchor(SourceDom::attr($root, 'id'));
        if ( '' !== $id ) {
            $root->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($root, 'class'), EngineMarker::editorAnchorClass($id)));
        }
    }

    /** The element that leads an element's content, or null when text does. */
    private function firstContentElement(DOMElement $element): ?DOMElement
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return $child;
            }
            if ( $child instanceof DOMText && '' !== trim($child->data) ) {
                return null;
            }
        }
        return null;
    }

    /** Class on a link restored around frozen component content; styled layout-transparent. */
    public const LINK_CONTENTS_CLASS = 'blocks-engine-link-contents';

    /**
     * A block-level `<a href>` around content becomes a layout group whose link
     * is pushed onto its native text blocks. A component frozen into companion
     * content has no native text block to carry it, so the anchor is restored
     * around that content. The link is layout-transparent and inherits the
     * source text paint, so only navigation is added.
     */
    private function withEnclosingLink(DOMElement $element, string $content): string
    {
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'a' !== strtolower($ancestor->tagName) ) {
                continue;
            }
            $href = LinkUrlSanitizer::sanitize(trim($ancestor->getAttribute('href')));
            if ( '' === $href ) {
                return $content;
            }
            $attributes = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            foreach ( array( 'target', 'rel' ) as $name ) {
                $value = trim($ancestor->getAttribute($name));
                if ( '' !== $value && 1 === preg_match('/^[A-Za-z0-9_ -]{1,64}$/D', $value) ) {
                    $attributes .= ' ' . $name . '="' . $value . '"';
                }
            }
            $label = trim($ancestor->getAttribute('aria-label'));
            if ( '' !== $label ) {
                $attributes .= ' aria-label="' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
            return '<a' . $attributes . ' class="' . self::LINK_CONTENTS_CLASS . '">' . $content . '</a>';
        }
        return $content;
    }

    public function isRepeatableContentComponent(DOMElement $element): bool
    {
        if (0 < $element->getElementsByTagName('script')->length) {
            return false;
        }

        $result = $this->classifier->classify($element, $this->classificationContext($element));
        $signals = $result->signals();
        $safeComponent = $result->is(SubtreeClassifier::BUCKET_CUSTOM_BLOCK)
            && $result->confidence() >= self::GENERATION_CONFIDENCE_THRESHOLD
            && empty($signals['inline_event_handlers']);
        if ($safeComponent && (2 <= (int) ($signals['repeatable_children'] ?? 0) || (str_contains(strtolower($element->tagName), '-') && (!empty($signals['media_gallery']) || !empty($signals['cohesive_content_unit']))))) {
            return true;
        }
        if (!str_contains(strtolower($element->tagName), '-') || !empty($signals['inline_event_handlers'])) {
            return false;
        }
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $childResult = $this->classifier->classify($child, $this->classificationContext($child));
            $childSignals = $childResult->signals();
            if ($childResult->is(SubtreeClassifier::BUCKET_CUSTOM_BLOCK)
                && $childResult->confidence() >= self::GENERATION_CONFIDENCE_THRESHOLD
                && 2 <= (int) ($childSignals['repeatable_children'] ?? 0)
                && empty($childSignals['inline_event_handlers'])
            ) {
                return true;
            }
        }
        return false;
    }

    /** Keep purchase forms available for native lowering and commerce bindings (#6379). */
    private function containsPurchaseForm(DOMElement $element): bool
    {
        if ('form' === strtolower($element->tagName) && 'commerce_add_to_cart' === FormRuntimeRequirementAnalyzer::formIntent($element)) {
            return true;
        }
        foreach ($element->getElementsByTagName('form') as $form) {
            if ('commerce_add_to_cart' === FormRuntimeRequirementAnalyzer::formIntent($form)) {
                return true;
            }
        }
        return false;
    }

    /** Keep recognized collection containers available for their own block bindings. */
    public function containsProductGrid(DOMElement $element): bool
    {
        $recognizer = new CommerceStructureRecognizer();
        if ($recognizer->isProductGridContainer($element) && array() !== $recognizer->productCardsForContainer($element)) {
            return true;
        }
        foreach ($element->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement
                && $recognizer->isProductGridContainer($descendant)
                && array() !== $recognizer->productCardsForContainer($descendant)
            ) {
                return true;
            }
        }
        return false;
    }

    public function isSafeCustomElementHost(DOMElement $element): bool
    {
        if (!str_contains(strtolower($element->tagName), '-')) {
            return false;
        }
        $elements = array($element);
        foreach ($element->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement) {
                $elements[] = $descendant;
            }
        }
        if (4 > count($elements)) {
            return false;
        }
        foreach ($elements as $candidate) {
            if (in_array(strtolower($candidate->tagName), array('script', 'form', 'input', 'select', 'textarea', 'canvas'), true)
                || $candidate->hasAttribute('contenteditable')
            ) {
                return false;
            }
            foreach ($candidate->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->nodeName);
                if (str_starts_with($name, 'on') || str_starts_with($name, 'data-wp-')) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Canonical structural signature of a subtree: the tag-only DOM skeleton,
     * ignoring text and attributes. Depth-bounded for safety on pathological
     * trees; sanitized content is added separately to the generated identity.
     */
    private function structuralSignature(DOMElement $element, int $depth = 0): string
    {
        $tag = strtolower($element->tagName);
        if ( $depth >= 6 ) {
            return $tag;
        }

        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $children[] = $this->structuralSignature($child, $depth + 1);
            }
        }

        return array() === $children ? $tag : $tag . '(' . implode(',', $children) . ')';
    }

    /**
     * The identity a generated block name is derived from. Document markers are
     * reduced to their kind: the same component compiled on two pages carries
     * different marker seeds, and would otherwise become two block types, which
     * also keeps chrome containing it from matching across pages. Each instance
     * still carries its own content, markers included, in its attributes.
     */
    public static function generatedBlockIdentity(string $signature, string $content): string
    {
        return $signature . "\0" . EngineMarker::withoutDocumentSeeds(RenderEquivalentMarkup::canonical($content));
    }

    /**
     * Generic, structurally-derived local block name. The stem reflects the
     * dominant structural shape (never fixture/site strings); the full digest of
     * structure plus sanitized content prevents distinct renders from aliasing.
     *
     * @param array<string, mixed> $signals Classifier structural signals.
     */
    private function generatedBlockLocalName(array $signals, string $identity): string
    {
        $stem = $this->generatedBlockStem($signals);
        $name = $stem . '-' . hash('sha256', $identity);
        $attempt = 0;
        while ( isset($this->generatedBlockIdentities[$name]) && $this->generatedBlockIdentities[$name] !== $identity ) {
            ++$attempt;
            $name = $stem . '-' . hash('sha256', $identity . ':' . $attempt);
        }
        $this->generatedBlockIdentities[$name] = $identity;

        return $name;
    }

    /**
     * @param array<string, mixed> $signals Classifier structural signals.
     */
    private function generatedBlockTitle(array $signals): string
    {
        $titles = array(
            'gallery'    => 'Custom Gallery',
            'collection' => 'Custom Collection',
            'panel'      => 'Custom Panel',
            'card'       => 'Custom Card',
            'block'      => 'Custom Content Block',
        );

        return $titles[$this->generatedBlockStem($signals)] ?? 'Custom Content Block';
    }

    /**
     * @param array<string, mixed> $signals Classifier structural signals.
     */
    private function generatedBlockStem(array $signals): string
    {
        if ( ! empty($signals['media_gallery']) ) {
            return 'gallery';
        }
        if ( (int) ($signals['repeatable_children'] ?? 0) >= 2 ) {
            return 'collection';
        }
        if ( ! empty($signals['interactive_role']) ) {
            return 'panel';
        }
        if ( ! empty($signals['cohesive_content_unit']) ) {
            return 'card';
        }

        return 'block';
    }

    /**
     * Lowercase, hyphen-delimited block-name segment (namespace or local stem),
     * matching WordPress block-name constraints. Portable; WP is not loaded.
     */
    private function sanitizeNameSegment(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';

        return trim($value, '-');
    }

    /**
     * Inject the per-transform configuration so the moved emission bodies keep
     * behaving identically to the inline implementation.
     *
     * @param array<string, string>             $fallbackProvenance
     * @param array<int, array<string, mixed>>  $runtimeScriptMetadata
     * @param array<string, string>             $sourceTagMarkers
     */
    public function configure(array $fallbackProvenance, array $runtimeScriptMetadata, RuntimeSelectorState $runtimeSelectors, array $sourceTagMarkers = array()): void
    {
        $this->fallbackProvenance     = $fallbackProvenance;
        $this->runtimeScriptMetadata  = $runtimeScriptMetadata;
        $this->runtimeSelectors       = $runtimeSelectors;
        $this->sourceTagMarkers       = $sourceTagMarkers;
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function captureInlineSvgFallback(DOMElement $element, array &$fallbacks): void
    {
        $rawHtml = SourceDom::outerHtml($element);
        $safe = SourceDom::isSafeSvgContent($rawHtml);
        $boundedHtml = SourceDom::boundedFallbackHtml($this->safeFallbackHtml($element));

        $fallbacks[] = FallbackDiagnostic::build(array(
            'type'            => 'inline_svg',
            'reason'          => $safe ? 'inline_svg_fallback' : 'unsafe_inline_svg',
            'diagnostic_code' => $safe ? 'html_inline_svg_fallback' : 'html_unsafe_inline_svg',
            'message'         => $safe ? 'Inline SVG was preserved as sanitized bounded fallback metadata.' : 'Inline SVG contains scriptable content and was preserved only as sanitized bounded fallback metadata.',
            'source_format'   => 'html',
            'tag'             => 'svg',
            'selector'        => SourceDom::elementSelector($element),
            'attributes'      => $this->safeSvgAttributes($element),
            'context'         => $this->sourceElementDescription->sourceContext($element),
            'classification'  => $this->classifyFallbackSubtree($element),
            'events'          => SourceDom::eventMetadata($element),
            'text_length'     => strlen(trim($element->textContent ?? '')),
            'child_count'     => SourceDom::childElementCount($element),
            'html'            => $boundedHtml['html'],
            'html_bytes'      => $boundedHtml['bytes'],
            'html_truncated'  => $boundedHtml['truncated'],
        ), $this->fallbackProvenance);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function captureCanvasFallback(DOMElement $element, array &$fallbacks, RuntimeDomState $runtimeDom): void
    {
        if ( ! $this->isRuntimeCanvasTarget($element) ) {
            return;
        }

        $boundedHtml = SourceDom::boundedFallbackHtml($this->safeFallbackHtml($element));
        $id = trim(SourceDom::attr($element, 'id'));
        $this->recordRuntimeIsland($element, 'canvas', 'canvas_requires_runtime', 'canvas_element_and_client_script_execution', array(
            'script_dependency_hint' => '' !== $id
                ? 'Scripts may target #' . $id . ' and call canvas APIs such as getContext(); replacing it with a wrapper block changes runtime behavior.'
                : 'Scripts may target this canvas by selector and call canvas APIs such as getContext(); replacing it with a wrapper block changes runtime behavior.',
            'required_scripts' => $this->requiredScriptsForElement($element),
        ), $runtimeDom);

        $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
            'type'            => 'html',
            'reason'          => 'canvas_requires_runtime',
            'diagnostic_code' => 'html_canvas_runtime_fallback',
            'message'         => 'Canvas HTML requires a native canvas element and client script runtime; core blocks cannot preserve it without raw HTML.',
            'source_format'   => 'html',
            'tag'             => 'canvas',
            'selector'        => SourceDom::elementSelector($element),
            'attributes'      => $this->safeCanvasAttributes($element),
            'context'         => $this->sourceElementDescription->sourceContext($element),
            'classification'  => $this->classifyFallbackSubtree($element),
            'events'                 => SourceDom::eventMetadata($element),
            'script_dependency_hint' => '' !== $id
                ? 'Scripts may target #' . $id . ' and call canvas APIs such as getContext(); replacing it with a wrapper block changes runtime behavior.'
                : 'Scripts may target this canvas by selector and call canvas APIs such as getContext(); replacing it with a wrapper block changes runtime behavior.',
            'text_length'            => strlen(trim($element->textContent ?? '')),
            'child_count'            => SourceDom::childElementCount($element),
            'html'                   => $boundedHtml['html'],
            'html_bytes'             => $boundedHtml['bytes'],
            'html_truncated'         => $boundedHtml['truncated'],
        ), static fn (mixed $value): bool => '' !== $value && array() !== $value), $this->fallbackProvenance);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function captureScriptFallback(DOMElement $element, array &$fallbacks, RuntimeDomState $runtimeDom): void
    {
        $boundedHtml = SourceDom::boundedFallbackHtml($this->safeFallbackHtml($element));
        $boundedBody = SourceDom::boundedFallbackText(trim($element->textContent ?? ''));
        $scriptRole = $this->scriptRole($element);
        $scriptSourceKind = '' !== trim(SourceDom::attr($element, 'src')) ? 'external' : 'inline';
        $scriptIslandMetadata = array(
            'attributes'         => $this->safeScriptAttributes($element),
            'script_role'        => $scriptRole,
            'script_source_kind' => $scriptSourceKind,
        );
        if ( 'inline' === $scriptSourceKind ) {
            // safeFallbackHtml() strips <script> bodies from source_snippet for
            // safety, so an inline script island would otherwise carry no JS.
            // Preserve the verbatim inline body (bounded) so a downstream
            // consumer can carry the script forward (issue #224: verbatim JS on
            // verbatim island markup).
            $scriptIslandMetadata['script_body']    = $boundedBody['text'];
            $scriptIslandMetadata['body_bytes']     = $boundedBody['bytes'];
            $scriptIslandMetadata['body_truncated'] = $boundedBody['truncated'];
        }
        $this->recordRuntimeIsland($element, 'script', 'script_requires_runtime', 'client_script_execution', $scriptIslandMetadata, $runtimeDom);
        $fallbacks[] = FallbackDiagnostic::build(array(
            'type'            => 'html',
            'reason'          => 'script_requires_runtime',
            'diagnostic_code' => 'html_script_fallback',
            'message'         => 'Script HTML requires runtime behavior and was preserved as scoped safe fallback metadata.',
            'source_format'   => 'html',
            'tag'             => 'script',
            'selector'        => SourceDom::elementSelector($element),
            'attributes'      => $this->safeScriptAttributes($element),
            'context'         => $this->sourceElementDescription->sourceContext($element),
            'classification'  => $this->classifyFallbackSubtree($element),
            'events'          => SourceDom::eventMetadata($element),
            'script_role'        => $scriptRole,
            'script_source_kind' => '' !== trim(SourceDom::attr($element, 'src')) ? 'external' : 'inline',
            'text_length'     => strlen(trim($element->textContent ?? '')),
            'child_count'     => SourceDom::childElementCount($element),
            'html'            => $boundedHtml['html'],
            'html_bytes'      => $boundedHtml['bytes'],
            'html_truncated'  => $boundedHtml['truncated'],
            'body'            => $boundedBody['text'],
            'body_bytes'      => $boundedBody['bytes'],
            'body_truncated'  => $boundedBody['truncated'],
        ), $this->fallbackProvenance);
    }

    /** @return array<string, mixed>|null */
    public function staticScriptMetadata(DOMElement $element): ?array
    {
        if ( '' !== trim(SourceDom::attr($element, 'src')) ) {
            return null;
        }

        $scriptRole = $this->scriptRole($element);
        if ( 'data' !== $scriptRole ) {
            $scriptRole = $this->staticScriptMetadataRole($element);
        }
        if ( null === $scriptRole ) {
            return null;
        }

        $boundedBody = SourceDom::boundedFallbackText(trim($element->textContent ?? ''));
        return array(
            'type'               => 'script_metadata',
            'reason'             => 'script_static_metadata',
            'source_format'      => 'html',
            'tag'                => 'script',
            'selector'           => SourceDom::elementSelector($element),
            'attributes'         => $this->safeScriptAttributes($element),
            'context'            => $this->sourceElementDescription->sourceContext($element),
            'script_role'        => $scriptRole,
            'script_source_kind' => 'inline',
            'body'               => $boundedBody['text'],
            'body_bytes'         => $boundedBody['bytes'],
            'body_truncated'     => $boundedBody['truncated'],
        );
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function captureTemplateFallback(DOMElement $element, array &$fallbacks, RuntimeDomState $runtimeDom): void
    {
        $runtimeTemplate = $this->templateRequiresRuntimePreservation($element);
        $boundedHtml = SourceDom::boundedFallbackHtml($this->safeFallbackHtml($element));
        $boundedBody = SourceDom::boundedFallbackHtml(SourceDom::innerHtml($element));
        $attributes = $this->safeTemplateAttributes($element);

        if ( $runtimeTemplate ) {
            $this->recordRuntimeIsland($element, 'template', 'template_requires_runtime', 'client_template_instantiation', array(
                'attributes'      => $attributes,
                'template_role'   => $this->templateRole($element),
                'template_body'   => $boundedBody['html'],
                'body_bytes'      => $boundedBody['bytes'],
                'body_truncated'  => $boundedBody['truncated'],
                'required_scripts' => $this->requiredScriptsForElement($element),
            ), $runtimeDom);
        }

        $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
            'type'            => 'html',
            'reason'          => $runtimeTemplate ? 'template_requires_runtime' : 'template_static_metadata',
            'diagnostic_code' => $runtimeTemplate ? 'html_template_runtime_fallback' : 'html_template_metadata',
            'message'         => $runtimeTemplate
                ? 'HTML template content is inert until client runtime instantiates it and was preserved as bounded runtime metadata.'
                : 'HTML template content is inert and was preserved as bounded metadata without visual output.',
            'source_format'   => 'html',
            'tag'             => 'template',
            'selector'        => SourceDom::elementSelector($element),
            'attributes'      => $attributes,
            'context'         => $this->sourceElementDescription->sourceContext($element),
            'classification'  => $this->classifyFallbackSubtree($element),
            'template_role'   => $this->templateRole($element),
            'text_length'     => strlen(trim($element->textContent ?? '')),
            'child_count'     => SourceDom::childElementCount($element),
            'html'            => $boundedHtml['html'],
            'html_bytes'      => $boundedHtml['bytes'],
            'html_truncated'  => $boundedHtml['truncated'],
            'body'            => $boundedBody['html'],
            'body_bytes'      => $boundedBody['bytes'],
            'body_truncated'  => $boundedBody['truncated'],
        ), static fn (mixed $value): bool => '' !== $value && array() !== $value), $this->fallbackProvenance);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordRuntimeIsland(DOMElement $element, string $kind, string $reason, string $runtimeRequirement, array $metadata, RuntimeDomState $runtimeDom): void
    {
        $boundedHtml = SourceDom::boundedFallbackHtml($this->safeFallbackHtml($element));
        $island = ReportBounds::record(FallbackFindingNormalizer::normalize(array_filter(array_merge(array(
            'kind'                => $kind,
            'selector'            => SourceDom::runtimeIslandSelector($element),
            'tag'                 => strtolower($element->tagName),
            'diagnostic_code'     => 'preserved_runtime_island',
            'preservation_reason' => $reason,
            'runtime_requirement' => $runtimeRequirement,
            'disposition'         => 'preserve',
            'preservation_status' => 'accepted_runtime_preservation',
            'js_handling'         => 'client_script_execution' === $runtimeRequirement ? 'preserve_verbatim' : '',
            'source_snippet'      => $boundedHtml['html'],
            'source_bytes'        => $boundedHtml['bytes'],
            'source_truncated'    => $boundedHtml['truncated'],
            'attributes'          => SourceDom::htmlAttributes($element),
            'context'             => $this->sourceElementDescription->sourceContext($element),
            'required_assets'     => array(),
            'required_scripts'    => array(),
        ), $metadata), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value)));

        // Identical forms may share a styling selector and markup; their source
        // positions must stay distinct when runtime records are deduplicated.
        if ( 'choice_submission' === ($island['form_intent'] ?? null) ) {
            $island['selector'] = $island['context']['selector'];
        }

        $runtimeDom->recordIsland(
            $island,
            $element->ownerDocument instanceof DOMDocument ? spl_object_id($element->ownerDocument) : 0,
            $element->getNodePath() ?? ''
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function requiredScriptsForElement(DOMElement $element): array
    {
        $scripts = $this->runtimeScriptMetadata;

        $owner = $element->ownerDocument;
        if ( ! $owner instanceof DOMDocument ) {
            return $scripts;
        }

        foreach ( $owner->getElementsByTagName('script') as $script ) {
            if ( ! $script instanceof DOMElement || 'runtime' !== $this->scriptRole($script) ) {
                continue;
            }

            $scripts[] = array_filter(array(
                'selector'           => SourceDom::elementSelector($script),
                'attributes'         => $this->safeScriptAttributes($script),
                'script_role'        => 'runtime',
                'script_source_kind' => '' !== trim(SourceDom::attr($script, 'src')) ? 'external' : 'inline',
            ), static fn (mixed $value): bool => '' !== $value && array() !== $value);
        }

        return SourceDom::dedupeArrayRows($scripts);
    }

    public function isRuntimeCanvasTarget(DOMElement $element): bool
    {
        return $this->runtimeSelectors()->targetsCanvas($element);
    }

    private function runtimeSelectors(): RuntimeSelectorState
    {
        return $this->runtimeSelectors;
    }

    /**
     * Project the structural subtree-classifier verdict for a subtree that fell
     * back to raw `core/html`. This is MEASUREMENT-ONLY diagnostic metadata
     * (issue #497): it surfaces which raw-HTML fallbacks the classifier believes
     * should have become native blocks, across the whole corpus. It does NOT
     * change routing or block output — the verdict is attached to the existing
     * fallback diagnostic and nothing else consumes it yet.
     *
     * Guarded to the core/html fallback path: it only runs when a fallback
     * diagnostic is actually being emitted, never per converted element.
     *
     * @return array{bucket: string, confidence: float, signals: array<string, mixed>}
     */
    public function classifyFallbackSubtree(DOMElement $element): array
    {
        $result = $this->classifier->classify($element, $this->classificationContext($element));

        return array(
            'bucket'     => $result->bucket(),
            'confidence' => $result->confidence(),
            'signals'    => $this->topClassificationSignals($result->signals()),
        );
    }

    private function classificationContext(DOMElement $element): ClassificationContext
    {
        return new ClassificationContext(
            $this->subtreeInlineCss($element),
            $this->subtreeJsText($element)
        );
    }

    /**
     * Inline CSS declared on the subtree (`style` attributes), which is the CSS
     * association cheaply available at the fallback emission point.
     */
    private function subtreeInlineCss(DOMElement $element): string
    {
        $parts = array();
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            $style = trim(SourceDom::attr($node, 'style'));
            if ( '' !== $style ) {
                $parts[] = $style;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * JavaScript associated with the subtree: inline `<script>` bodies plus
     * inline `on*` event-handler attribute source within the subtree.
     */
    private function subtreeJsText(DOMElement $element): string
    {
        $parts = array();
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            if ( 'script' === strtolower($node->tagName) && '' === trim(SourceDom::attr($node, 'src')) ) {
                $body = trim($node->textContent ?? '');
                if ( '' !== $body ) {
                    $parts[] = $body;
                }
            }
            foreach ( $node->attributes ?? array() as $attribute ) {
                $name = strtolower($attribute->nodeName);
                if ( str_starts_with($name, 'on') && strlen($name) > 2 ) {
                    $value = trim($attribute->nodeValue ?? '');
                    if ( '' !== $value ) {
                        $parts[] = $value;
                    }
                }
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Condense the raw classifier signals to the diagnostic-relevant top signals:
     * the active boolean flags, the positive structural counts, and the per-bucket
     * scores that drove the verdict.
     *
     * @param array<string, mixed> $signals
     * @return array<string, mixed>
     */
    private function topClassificationSignals(array $signals): array
    {
        $flags  = array();
        $counts = array();
        foreach ( $signals as $name => $value ) {
            if ( 'scores' === $name ) {
                continue;
            }
            if ( true === $value ) {
                $flags[] = $name;
            } elseif ( is_int($value) && $value > 0 ) {
                $counts[$name] = $value;
            }
        }

        return array_filter(array(
            'flags'  => $flags,
            'counts' => $counts,
            'scores' => ArrayField::array($signals, 'scores'),
        ), static fn (mixed $value): bool => array() !== $value);
    }

    private function templateRequiresRuntimePreservation(DOMElement $element): bool
    {
        // Template content renders only when a script clones it. With no
        // runtime script on the page, the template is inert metadata.
        if ( array() === $this->requiredScriptsForElement($element) ) {
            return false;
        }

        foreach ( array_keys(SourceDom::htmlAttributes($element)) as $name ) {
            $normalizedName = strtolower($name);
            if ( 'id' === $normalizedName || preg_match('/^(?:x-|v-|ng-|:|@)/', $normalizedName) ) {
                return true;
            }
            if ( str_starts_with($normalizedName, 'data-') && $this->templateHasReadableContent($element) ) {
                return true;
            }
        }

        $body = SourceDom::innerHtml($element);
        return preg_match('/<\s*(?:script|canvas|iframe)\b/i', $body) === 1
            || preg_match('/\{\{|\$\{|<\s*slot\b/i', $body) === 1;
    }

    private function templateRole(DOMElement $element): string
    {
        if ( '' !== trim(SourceDom::attr($element, 'id')) ) {
            return 'addressable_template';
        }

        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            if ( str_starts_with(strtolower($name), 'data-') && '' !== trim($value) && $this->templateHasReadableContent($element) ) {
                return 'data_template';
            }
        }

        return $this->templateRequiresRuntimePreservation($element) ? 'runtime_template' : 'static_template_metadata';
    }

    /**
     * Whether a template body carries readable text outside form controls and
     * aria-hidden/SVG chrome. Control-only bodies are inert widget scaffolding.
     */
    private function templateHasReadableContent(DOMNode $node): bool
    {
        foreach ( $node->childNodes as $child ) {
            if ( $child instanceof DOMText && '' !== trim($child->textContent) ) {
                return true;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( in_array(strtolower($child->tagName), array( 'select', 'option', 'optgroup', 'input', 'textarea', 'button', 'datalist', 'svg', 'script', 'style' ), true)
                || SourceDom::isAriaHidden($child) ) {
                continue;
            }
            if ( $this->templateHasReadableContent($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function safeTemplateAttributes(DOMElement $element): array
    {
        $safe = array();
        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            if ( preg_match('/^on[a-z]+$/i', $name) || preg_match('/javascript\s*:/i', $value) ) {
                continue;
            }
            $safe[$name] = strlen($value) > 300 ? mb_strcut($value, 0, 300, 'UTF-8') . '...' : $value;
        }

        return $safe;
    }

    private function scriptRole(DOMElement $element): string
    {
        $type = strtolower(trim(SourceDom::attr($element, 'type')));
        if ( '' === $type || in_array($type, array( 'text/javascript', 'application/javascript', 'module' ), true) ) {
            return 'runtime';
        }

        if ( str_starts_with($type, 'application/ld+json') || in_array($type, array( 'application/json', 'importmap', 'speculationrules' ), true) ) {
            return 'data';
        }

        if ( str_starts_with($type, 'text/') && ! in_array($type, array( 'text/javascript', 'text/ecmascript' ), true) ) {
            return 'data';
        }

        return 'runtime';
    }

    private function staticScriptMetadataRole(DOMElement $element): ?string
    {
        $body = trim($element->textContent ?? '');
        if ( '' === $body || $this->scriptBodyHasExecutableRuntimeSignals($body) ) {
            return null;
        }

        $type = strtolower(trim(SourceDom::attr($element, 'type')));
        if ( 'module' === $type && $this->scriptBodyContainsOnlyStaticImports($body) ) {
            return 'static_import';
        }

        if ( $this->scriptBodyContainsOnlyStaticConfig($body) ) {
            return 'static_config';
        }

        return null;
    }

    private function scriptBodyHasExecutableRuntimeSignals(string $body): bool
    {
        return 1 === preg_match('/\b(?:document|location|navigator|history|customElements)\b|\b(?:addEventListener|removeEventListener|querySelector|getElementById|appendChild|insertBefore|replaceChild|removeChild|classList|innerHTML|outerHTML|fetch|XMLHttpRequest|setTimeout|setInterval|requestAnimationFrame|import\s*\()\b|\b(?:function|class|new)\b|=>/', $body);
    }

    private function scriptBodyContainsOnlyStaticImports(string $body): bool
    {
        $withoutImports = preg_replace('/^\s*import\s+(?:(?:[\s\S]*?\s+from\s+)?[\'\"][^\'\"]+[\'\"]|[\'\"][^\'\"]+[\'\"])\s*;?\s*/m', '', $body);

        return is_string($withoutImports) && '' === trim($withoutImports);
    }

    private function scriptBodyContainsOnlyStaticConfig(string $body): bool
    {
        $statementPattern = '(?:const|let|var)\s+[A-Za-z_$][A-Za-z0-9_$]*\s*=\s*(?:\{[\s\S]*?\}|\[[\s\S]*?\]|[\'\"][\s\S]*?[\'\"]|[0-9.]+|true|false|null)\s*;?';
        $globalConfigPattern = '(?:window|globalThis)\.[A-Za-z_$][A-Za-z0-9_$.]*(?:CONFIG|Config|config|SETTINGS|Settings|settings|DATA|Data|data|PROPS|Props|props)[A-Za-z0-9_$.]*\s*=\s*(?:\{[\s\S]*?\}|\[[\s\S]*?\]|[\'\"][\s\S]*?[\'\"]|[0-9.]+|true|false|null)\s*;?';

        return 1 === preg_match('/^\s*(?:' . $statementPattern . '|' . $globalConfigPattern . ')+\s*$/', $body);
    }

    /**
     * @return array<string, string>
     */
    private function safeScriptAttributes(DOMElement $element): array
    {
        $safe = array();
        $allowed = array_flip(array( 'async', 'class', 'defer', 'id', 'src', 'type' ));
        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            if ( isset($allowed[$name]) && ! preg_match('/javascript\s*:/i', $value) ) {
                $safe[$name] = strlen($value) > 300 ? mb_strcut($value, 0, 300, 'UTF-8') . '...' : $value;
            }
        }

        return $safe;
    }

    /**
     * @return array<string, string>
     */
    private function safeCanvasAttributes(DOMElement $element): array
    {
        $safe = array();
        $allowed = array_flip(array( 'aria-label', 'class', 'height', 'id', 'role', 'style', 'title', 'width' ));
        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            if ( isset($allowed[$name]) ) {
                $safe[$name] = strlen($value) > 300 ? mb_strcut($value, 0, 300, 'UTF-8') . '...' : $value;
            }
        }

        return $safe;
    }

    /**
     * @return array<string, string>
     */
    private function safeSvgAttributes(DOMElement $element): array
    {
        $attributes = array();
        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            if ( preg_match('/^on[a-z]+$/i', $name) || preg_match('/javascript\s*:/i', $value) ) {
                continue;
            }
            $attributes[$name] = strlen($value) > 200 ? mb_strcut($value, 0, 200, 'UTF-8') . '...' : $value;
        }

        return $attributes;
    }

}
