<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMNode;

// Compiled to opcodes only when named: matching calls these millions of times a page.
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * The restatement proof behind {@see WrapperDecision::restatedWrapperFold()}
 * (#7505, part of #7471 stage 2).
 *
 * A geometry- and paint-neutral wrapper (box-tree evidence, see
 * {@see BoxTreeWrapperEvidence}) survives only because emitted CSS consumes
 * its class or id. Folding it moves those classes, and the id when the child
 * has none, onto its only child. This class proves, on the source DOM, that
 * every author rule still reaches exactly the elements it reached before:
 *
 *  - A rule whose subject was the wrapper (`.col`) must now match the child,
 *    and each declaration it brings must be restatable there: an inherited
 *    text property the child already wins over is dropped by the cascade;
 *    one that would beat the child's own declaration is excluded from the
 *    child when the child's own value shadowed it everywhere (see
 *    {@see self::shadowedInheritedDeclaration()}), and refuses otherwise. A box
 *    declaration may only land where the child declares nothing that
 *    competes, and only for properties whose transfer reproduces the
 *    wrapper's box on a child whose box already equals it.
 *  - A rule that reached the child or a descendant through the wrapper
 *    (`.col .block`, `.col > .x`) gains a compound arm (`.col.block`) that
 *    restores the match. The arm is verified to match nothing new, here or
 *    anywhere in the source document, and is emitted in the same rule by the
 *    selector projection ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjector::rewriteSelectorPreludeOnce()}).
 *  - Any other change in which rules match the child, its descendants or
 *    (when a sibling combinator names a moved token) the wrapper's following
 *    siblings refuses the fold.
 *
 * When every author rule that could tell the wrapper is there is compiled
 * ({@see WrapperCoalescer::rulesAreCompiled()}, ADR 0007), each names its
 * elements by engine class, so the first two checks hold by construction:
 * only the declaration check runs (#8225).
 *
 * The proof temporarily applies the fold to the source DOM, reads matches
 * through a private selector cache, and restores the DOM before returning.
 * A failure names its condition so refusals can be counted per condition.
 */
final class RestatedWrapperFold
{
    public const UNVERIFIABLE_SELECTOR = 'unverifiable_selector';
    public const SELECTOR_CHECK_BUDGET = 'selector_check_budget';
    public const WRAPPER_RULE_NOT_RESTATED = 'wrapper_rule_not_restated';
    public const SELECTOR_MATCH_CHANGED = 'selector_match_changed';
    public const INHERITED_TEXT_OVERRIDE = 'inherited_text_override';
    public const WRAPPER_DECLARATION_CONTESTED = 'wrapper_declaration_contested';
    public const WRAPPER_DECLARATION_UNRESTATABLE = 'wrapper_declaration_unrestatable';
    public const CHILD_RELATIVE_TO_WRAPPER = 'child_relative_to_wrapper';
    public const DEVICE_CLASS_READS_WRAPPER = 'device_class_reads_wrapper';
    public const DEVICE_STYLE_READS_WRAPPER = 'device_style_reads_wrapper';
    public const UNOBSERVED_VIEWPORT = 'unobserved_viewport';

    /**
     * The proof gives the child a projected wrapper attribute under this
     * prefix, so the rules reading the attribute can be evaluated as if the
     * child carried the engine-owned class that replaces it, without
     * touching an attribute of the same name the child has of its own.
     */
    public const PROJECTED_ATTRIBUTE_PREFIX = 'data-blocks-engine-restated-';

    /** The key, and the name in a refusal, of the wrapper's inline style read as a rule. */
    private const INLINE_RULE = 'style attribute';

    /** Elements read before and after the fold; a larger region is not proven. */
    private const MAX_CHECKED_ELEMENTS = 4000;

    /** Inherited, but not text: they reach the child through the wrapper today. */
    private const OTHER_INHERITED_PROPERTIES = array(
        'cursor', 'visibility', 'pointer-events', 'direction', 'text-shadow', 'word-break', 'overflow-wrap', 'word-wrap',
        'hyphens', 'text-rendering', '-webkit-font-smoothing', '-moz-osx-font-smoothing', 'text-align-last', 'text-justify',
        'list-style', 'list-style-type', 'list-style-position', 'list-style-image', 'quotes', 'tab-size', 'caret-color',
        'accent-color', 'text-decoration-skip-ink', 'text-underline-offset', 'text-underline-position', 'font-feature-settings',
        'font-variant', 'font-kerning', 'font-optical-sizing', 'font-variation-settings', 'writing-mode', 'text-orientation',
        'text-size-adjust', 'print-color-adjust', 'tap-highlight-color', 'text-fill-color', 'text-stroke', 'text-stroke-width',
        'text-stroke-color', 'line-break', 'touch-callout',
    );

    /** Sizing the child resolves to the wrapper's box when it sizes its border box or has no padding or border. */
    /** The `font` longhands a box tree captures. */
    private const FONT_LONGHANDS = array('font-family', 'font-size', 'font-weight', 'font-style', 'line-height');

    private const SIZE_PROPERTIES = array(
        'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'aspect-ratio',
        'inline-size', 'block-size', 'min-inline-size', 'max-inline-size', 'min-block-size', 'max-block-size',
    );

    /** Properties whose percentages read the element's own box, not its containing block: a grid's tracks divide its content box. */
    private const OWN_BOX_PERCENTAGES = '/^(?:-webkit-)?(?:transform|transform-origin|translate|perspective-origin|clip-path|border(?:-(?:top|bottom)-(?:left|right))?-radius|grid-template-(?:columns|rows)|(?:mask|background)-(?:size|position(?:-[xy])?)|object-position)$/';

    private const ZERO_INSET = '/^(?:0(?:[a-z]+|%)?\s*){1,4}$/';

    /** Elements an automatic size does not make fill what they are given, whatever their display. */
    private const SELF_SIZED_TAGS = array(
        'audio', 'button', 'canvas', 'embed', 'fieldset', 'iframe', 'img', 'input', 'meter', 'object', 'progress', 'select', 'svg', 'table', 'textarea', 'video',
    );

    /** Offsets in lengths and percentages: nothing in them reads the element they are declared on but its font. */
    private const PLAIN_OFFSET = '/^(?:(?:auto|[-+]?[\d.]+(?:[a-z]+|%)?|calc\([-+*\/\d.a-z%\s()]+\))\s*){1,4}$/';

    private const INSET_PROPERTIES = array(
        'top', 'right', 'bottom', 'left', 'inset', 'inset-block', 'inset-inline',
        'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end',
    );

    /** The wrapper's own placement in its parent's layout, which the child takes over. */
    private const ITEM_PROPERTIES = array(
        'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'justify-self', 'place-self', 'order',
        'grid-area', 'grid-column', 'grid-column-start', 'grid-column-end', 'grid-row', 'grid-row-start', 'grid-row-end',
    );

    /** Container properties, inert on a block wrapper and on a block child. */
    private const CONTAINER_PROPERTIES = array(
        'justify-content', 'align-items', 'align-content', 'justify-items', 'place-items', 'place-content',
        'gap', 'row-gap', 'column-gap', 'grid-gap', 'grid-row-gap', 'grid-column-gap', 'flex-direction', 'flex-wrap', 'flex-flow',
        'grid-template', 'grid-template-columns', 'grid-template-rows', 'grid-template-areas', 'grid-auto-flow',
        'grid-auto-columns', 'grid-auto-rows', 'vertical-align',
    );

    /** Values that state the initial, neutral box: restating them on the child changes nothing it renders. */
    private const NEUTRAL_VALUES = array(
        'position' => array('static'),
        'float' => array('none'),
        'clear' => array('none'),
        'z-index' => array('auto'),
        'overflow' => array('visible'),
        'overflow-x' => array('visible'),
        'overflow-y' => array('visible'),
        'opacity' => array('1'),
        'transform' => array('none'),
        'filter' => array('none'),
        'mix-blend-mode' => array('normal'),
        'isolation' => array('auto'),
        'backdrop-filter' => array('none'),
        'box-shadow' => array('none'),
        'clip-path' => array('none'),
        'mask-image' => array('none'),
        // `0 0` is the position of an image there is none of: what a minifier writes for `none`.
        'background' => array('none', 'transparent', '0 0'),
        'background-color' => array('transparent', 'rgba(0,0,0,0)'),
        'background-image' => array('none'),
        'background-clip' => array('border-box'),
        'outline' => array('none', '0'),
        'transition' => array('none'),
        'animation' => array('none'),
        'animation-name' => array('none'),
        'top' => array('auto'),
        'right' => array('auto'),
        'bottom' => array('auto'),
        'left' => array('auto'),
        'inset' => array('auto'),
    );

    /** Dynamic states are evaluated in both truth assignments, never guessed from capture. */
    private bool $stateSatisfied = true;

    private static function statePattern(): string
    {
        return '/(?<!:):(hover|focus-visible|focus-within|focus|visited|active-view-transition|active|-moz-placeholder|-ms-input-placeholder)(?![\w-])/i';
    }

    /**
     * Whether the proof under way read a selector naming a dynamic state.
     * Only such a selector reads differently under the other truth
     * assignment; a proof that read none gets the same answer under both.
     */
    private bool $stateRead = false;

    /** Matches in the source document as a collapsed chain left it, for the proof under way. */
    private ?CssSelectorMatchCache $unfoldedMatches = null;

    /** Stands for the child in the folded document when it takes the wrapper's tag, for the proof under way. */
    private ?DOMElement $retagged = null;

    /** @var list<string> The source paths of the wrappers already folded into the child, for the proof under way. */
    private array $chainPaths = array();

    /** Matches in the folded document, for the proof under way. */
    private ?CssSelectorMatchCache $foldedMatches = null;

    /** @var array<string, mixed>|null */
    private ?array $authorRuleIndex = null;

    private ?string $authorRuleCollection = null;

    /** @var array<string, array{order: int, sequence: int, rule: array<string, mixed>}>|null */
    private ?array $authorEntriesByKey = null;

    /** @var array<string, mixed> Subject index for the current proof's variants only. */
    private array $variantAuthorIndex = array();

    /** @var array<string, string|null> Attribute substitutions shared by folds. */
    private array $projectedSelectors = array();

    /** @var array<int, array<string, array{string, bool}>> Per state assignment, {@see self::elementSelector()} and whether it read a state. */
    private array $elementSelectors = array();

    /** @var array<string, array<int|string, mixed>> Per author selector, the dynamic states it names and its {@see self::matchable()} form under each truth assignment read so far. */
    private array $matchables = array();

    /** @var array<string, mixed> Indexes for the most recent nonempty set of variants. */
    private array $variantIndexes = array();

    /** @var array<int, array<string, mixed>> The latest attribute projection per state assignment. */
    private array $attributeVariants = array();

    private function elementSelector(string $selector): string
    {
        $truth = (int) $this->stateSatisfied;
        if (! isset($this->elementSelectors[$truth][$selector])) {
            $text = (string) preg_replace(self::statePattern(), $this->stateSatisfied ? ':not(:not(*))' : ':not(*)', self::withoutPseudoElement($selector)[0], -1, $states);
            $this->elementSelectors[$truth][$selector] = array($text, $states > 0);
        }
        [$text, $readsState] = $this->elementSelectors[$truth][$selector];
        if ($readsState) $this->stateRead = true;
        return $text;
    }

    /** @var array<string, array{0: string, 1: array<string, mixed>}> The projected-attribute form of each rule reading one, for the proof under way. */
    private array $variants = array();

    /**
     * Tokens the wrapper or the child carries before or after the fold under
     * proof, as {@see CssSelectorMatcher::requiredTokens()} names them.
     *
     * @var array<string, true>
     */
    private array $foldTokens = array();

    /**
     * The rules whose declarations the first truth assignment proved without
     * a dynamic state, which the second reads the same.
     *
     * @var array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}|null
     */
    private ?array $provenDeclarations = null;

    private const REACH_NONE = 0;
    private const REACH_ANY_DESCENDANT = PHP_INT_MAX;

    /** @var array<string, int> Per selector key, {@see self::foldReach()} for the proof under way. */
    private array $foldReaches = array();

    /** @var array<string, list<list<list<string>>>|false> Per matched selector text, {@see CssSelectorMatcher::relativeRequirements()}. */
    private array $relatives = array();

    /** @var array<string, list<array<string, mixed>>>|null Author selectors by the class (`.x`), id (`#x`) or `data-*` attribute (`[name`) they name. */
    private ?array $tokenSelectors = null;
    /** @var array<int, true>|null */
    private ?array $containerQueriedRuleOrders = null;

    /** @var array<int, array<string, mixed>>|null Author style rules by cascade order. */
    private ?array $rulesByOrder = null;

    /** @var array<string, array<string, true>> Wrapper declarations excluded from the child, by wrapper selector, for the proof under way. */
    private array $exclusions = array();

    /** @var array<string, array<string, mixed>> Arms read for one fold are read again for the next. */
    private array $parses = array();

    /** @var array<string, true> Keys of the rules that refused an earlier fold of this page. */
    private array $refusingRules = array();

    /** Consecutive folds the refusing rules, read first, did not refuse. */
    private int $refusingRuleAcceptances = 0;

    private const MAX_REFUSING_RULE_ACCEPTANCES = 8;

    /** @var array<string, true>|null The rules a proof is limited to, or null for every rule. */
    private ?array $only = null;

    /**
     * @param Closure(string): bool $isInheritedTextProperty The inherited-text property set of the inherited-text restatement path.
     * @param ?StyleResolver $styleResolver Resolves conditions and `var()` per viewport; without it no proof needs them.
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly Closure $isInheritedTextProperty,
        private readonly ?StyleResolver $styleResolver = null
    ) {
    }

    /**
     * Projected attributes (`data-*` attributes only author CSS reads) are
     * evaluated as if the child carried them under
     * {@see self::PROJECTED_ATTRIBUTE_PREFIX}: each rule reading one is
     * matched in its original form or in the form reading the projected
     * name. Arms that read a projected name are emitted with the
     * engine-owned class in its place ({@see self::projectedArm()}).
     *
     * A child converted from a deeper element (`$chain['elements']` lie
     * between the wrapper and it, and already folded into its block) is
     * first put in place of that chain, with the chain classes its block
     * carries, so the proof starts from what the block renders.
     *
     * @param string $movedId The wrapper id the child takes (replacing an unreferenced id of its own), or ''.
     * @param array<string, string> $movedAttributes Consumed wrapper attributes the child takes.
     * @param array<string, string> $projectedAttributes Wrapper attributes only author CSS reads, projected to a class.
     * @param array{elements: list<DOMElement>, classes: list<string>, anchor: string} $chain
     * @param bool $rulesCompiled Every rule that could tell the wrapper is there is compiled: skip the selector-survival checks.
     * @param string $movedTag The sectioning tag the child's group takes over from the wrapper, or ''.
     * @param bool $linkRestated The wrapper is a link its content now carries: the child takes the class naming its source tag, which its type rules are projected to.
     * @return array{failure: ?string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}
     *     `exclusions` lists, by wrapper selector, the properties that selector's rule must not apply to the folded child.
     *     `spared` lists the selectors that reach nothing inside the folded child except through their arms.
     */
    public function prove(DOMElement $wrapper, DOMElement $child, string $movedId, array $movedAttributes, BoxTreeWrapperEvidence $evidence, array $projectedAttributes = array(), array $chain = array('elements' => array(), 'classes' => array(), 'anchor' => ''), bool $rulesCompiled = false, bool $linkRestated = false, string $movedTag = ''): array
    {
        // Read before a chain is collapsed: the box that takes the wrapper's
        // place in the line is the wrapper's own child, whichever element
        // below it the block was converted from.
        $rigidFailure = $this->rigidFlexItemFailure($wrapper, $chain['elements'][0] ?? $child, $evidence);
        if (null !== $rigidFailure) return $rigidFailure;
        $tokens = array();
        foreach (array($wrapper, ...$chain['elements'], $child) as $element) {
            $viewport = $this->unlikeStandIn($element, $element === $wrapper, $evidence);
            if (null !== $viewport) return self::failure(self::UNOBSERVED_VIEWPORT, $viewport);
            if (array() === $evidence->standInViewports($element)) continue;
            // Nor does a class only the other device's page root has bring a rule to one of them.
            array_push($tokens, ...array_map(static fn (string $class): string => '.' . $class, SourceDom::classNames($element)));
            if ($element->hasAttribute('id')) $tokens[] = '#' . $element->getAttribute('id');
            $awaited = array() === $tokens ? null : $this->awaitedRule($element, $tokens);
            if (null !== $awaited) return self::failure(self::UNOBSERVED_VIEWPORT, 'state:' . $awaited);
        }
        $this->chainPaths = array_map(static fn (DOMElement $element): string => $element->getNodePath() ?? '', $chain['elements']);
        $restoreChain = $this->collapsedChain($wrapper, $child, $chain);
        // Both truth assignments read the same two documents, the source as
        // the chain left it and the folded one, so each keeps its matches
        // across them: a selector naming no dynamic state reads the same in
        // both, and one naming a state reads as a distinct selector.
        $this->unfoldedMatches = null;
        $this->foldedMatches = null;
        $this->provenDeclarations = null;
        try {
            if ($this->deviceClassesReadWrapper($wrapper, $child)) return self::failure(self::DEVICE_CLASS_READS_WRAPPER, '');
            $contested = $this->deviceStyleReadsWrapper($wrapper, $child);
            if (null !== $contested) return self::failure(self::DEVICE_STYLE_READS_WRAPPER, $contested);
            $this->stateSatisfied = true;
            $this->stateRead = false;
            $this->sharesId = isset($projectedAttributes['id']);
            $satisfied = $this->proveFold($wrapper, $child, $movedId, $movedAttributes, $evidence, $projectedAttributes, null !== $restoreChain, $rulesCompiled, $linkRestated, null, $movedTag);
            if (null !== $satisfied['failure']) return $satisfied;
            // A proof that read no selector naming a dynamic state reads the
            // same under the other assignment, so it is not run again.
            if (! $this->stateRead) return $satisfied;
            $this->stateSatisfied = false;
            $unsatisfied = $this->proveFold($wrapper, $child, $movedId, $movedAttributes, $evidence, $projectedAttributes, null !== $restoreChain, $rulesCompiled, $linkRestated, null, $movedTag);
            if (null !== $unsatisfied['failure']) return $unsatisfied;
            foreach ($unsatisfied['arms'] as $selector => $arms) $satisfied['arms'][$selector] = array_values(array_unique(array_merge($satisfied['arms'][$selector] ?? array(), $arms)));
            $satisfied['spared'] = array_values(array_unique(array_merge($satisfied['spared'], $unsatisfied['spared'])));
            foreach ($unsatisfied['exclusions'] as $selector => $properties) $satisfied['exclusions'][$selector] = array_values(array_unique(array_merge($satisfied['exclusions'][$selector] ?? array(), $properties)));
            return $satisfied;
        } finally {
            $this->unfoldedMatches = null;
            $this->foldedMatches = null;
            $this->provenDeclarations = null;
            $this->retagged = null;
            if (null !== $restoreChain) $restoreChain();
        }
    }

    /**
     * The viewport a box of the fold was not observed at and may not be laid
     * out at as at the one that stands in for it, or null when there is none.
     *
     * The same rules have to reach the wrapper, its parent and what is below
     * it at both: every rule is loaded by both devices or by neither, applies
     * under no condition, and reads neither the viewport's size nor a custom
     * property that differs between them. A box below the wrapper also has to
     * fill what it is given, so that it shares the wrapper's box at any width.
     */
    private function unlikeStandIn(DOMElement $element, bool $isWrapper, BoxTreeWrapperEvidence $evidence): ?string
    {
        $this->stateSatisfied = true;
        $elements = array($element);
        if ($isWrapper && $element->parentNode instanceof DOMElement) $elements[] = $element->parentNode;
        foreach ($evidence->standInViewports($element) as $viewport => $other) {
            foreach ($elements as $box) {
                $rules = $this->matched($box, $this->session->sourceStyleResolutionState()->selectorMatchCache, array());
                $gapless = $this->hasNoGaps($rules, $box, $evidence);
                foreach ($rules as $entry) {
                    // A gap does the same on both where there is nothing to keep apart: none.
                    if ($gapless && array() === array_diff_key($entry['declarations'], self::GAP_PROPERTIES)) continue;
                    $rule = $this->rulesByOrder()[(int) $entry['rule_order']] ?? null;
                    if (null === $rule || array() !== ($rule['conditions'] ?? array()) || self::loadedByOne($rule, $viewport, $other)) return $viewport;
                    // A custom property counts where a value reads it.
                    if ($this->readsViewport(array_filter($entry['declarations'], static fn (string $name): bool => ! str_starts_with($name, '--'), ARRAY_FILTER_USE_KEY), $viewport, $other)) return $viewport;
                }
                if ($this->readsViewport(SourceDeclarations::parse(SourceDom::attr($box, 'style')), $viewport, $other)) return $viewport;
                if ($isWrapper) continue;
                // A full height is its content's in a parent of no height of its own.
                if ($box->parentNode instanceof DOMElement && ! $this->statesHeight($box->parentNode)) {
                    foreach ($rules as $key => $entry) {
                        if ('100%' === self::plainValue((string) ($entry['declarations']['height'] ?? ''))) unset($rules[$key]['declarations']['height']);
                    }
                }
                if (! $this->fillsItsParent($rules, $box, true)) return $viewport;
            }
        }
        return null;
    }

    private const GAP_PROPERTIES = array('gap' => true, 'row-gap' => true, 'column-gap' => true, 'grid-gap' => true, 'grid-row-gap' => true, 'grid-column-gap' => true);

    /**
     * Whether the element is a plain block wherever it was observed and no rule
     * lays it out in columns, so that a gap says nothing about it.
     *
     * @param array<string, array<string, mixed>> $rules
     */
    private function hasNoGaps(array $rules, DOMElement $element, BoxTreeWrapperEvidence $evidence): bool
    {
        if (! self::observedEverywhere($evidence, $element, 'display', array('block'))) return false;
        foreach (self::boxDeclarations($rules, $element) as [$property, $value]) {
            if (1 === preg_match('/^(?:-[a-z]+-)?(?:columns|column-(?:count|width)|all)$/i', $property)) return false;
        }
        return true;
    }

    /** Whether a rule or the inline style gives the element a height, or a limit for it. */
    private function statesHeight(DOMElement $element): bool
    {
        foreach (self::boxDeclarations($this->matched($element, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()), $element) as [$property, $value]) {
            if (1 === preg_match('/^(?:min-|max-)?(?:height|block-size)$|^aspect-ratio$/', $property) && ! self::isInitialSize($value, $property)) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $rule */
    private static function loadedByOne(array $rule, string $device, string $other): bool
    {
        $devices = $rule['capture_devices'] ?? array();
        return array() !== $devices && in_array($device, $devices, true) !== in_array($other, $devices, true);
    }

    /** @param array<string, mixed> $declarations */
    private function readsViewport(array $declarations, string $device, string $other): bool
    {
        foreach ($declarations as $value) {
            if (1 === preg_match(self::VIEWPORT_LENGTH, (string) $value)) return true;
            if (str_contains((string) $value, 'var(') && $this->readsUnlikeProperty((string) $value, $device, $other)) return true;
        }
        return false;
    }

    /** A length the size of the viewport, or of a query container, decides. */
    private const VIEWPORT_LENGTH = '/\d(?:[sld]?v(?:w|h|i|b|min|max)|cq(?:w|h|i|b|min|max))\b/i';

    /** Whether the value reads a custom property that may differ between the two viewports. */
    private function readsUnlikeProperty(string $value, string $device, string $other): bool
    {
        if (null === $this->unlikeProperties) {
            $this->unlikeProperties = array();
            $readers = array();
            foreach ($this->rulesByOrder() as $rule) {
                $unlike = array() !== ($rule['conditions'] ?? array()) || self::loadedByOne($rule, $device, $other);
                foreach ($rule['declarations'] ?? array() as $name => $declared) {
                    if (! str_starts_with((string) $name, '--')) continue;
                    if ($unlike || 1 === preg_match(self::VIEWPORT_LENGTH, (string) $declared)) $this->unlikeProperties[(string) $name] = true;
                    elseif (preg_match_all('/var\(\s*(--[\w-]+)/', (string) $declared, $names)) foreach ($names[1] as $read) $readers[$read][(string) $name] = true;
                }
            }
            // What reads an unlike property is unlike itself.
            $open = array_keys($this->unlikeProperties);
            while (null !== ($name = array_pop($open))) {
                foreach (array_diff_key($readers[$name] ?? array(), $this->unlikeProperties) as $reader => $_) {
                    $this->unlikeProperties[$reader] = true;
                    $open[] = $reader;
                }
            }
        }
        preg_match_all('/var\(\s*(--[\w-]+)/', $value, $names);
        return array() !== array_intersect_key(array_flip($names[1]), $this->unlikeProperties);
    }

    /** @var array<string, true>|null Custom properties a rule sets under a condition, for one device only or by the viewport, and those reading one. */
    private ?array $unlikeProperties = null;

    /**
     * Whether the capture overlay's class swap could make the fold show
     * ({@see CaptureEvidence::DEVICE_CLASS}): it removes from the child every
     * class the record names and adds the current device's. The proof reads
     * the classes of the source document only, so what the swap changes must
     * not depend on the wrapper: no swapped class is one the child takes from
     * it, and every author rule naming one matches the child, wherever it sits,
     * and nothing in it stands for the wrapper. A rule for the child itself
     * sets only text properties the wrapper does not declare; one for what is
     * inside the child (`.child.phone .text`) reaches it either way.
     */
    private function deviceClassesReadWrapper(DOMElement $wrapper, DOMElement $child): bool
    {
        if (! $child->hasAttribute(CaptureEvidence::DEVICE_CLASS)) return false;
        $swapped = AuthorStyleAnalysis::swappedClasses($child);
        if (null === $swapped) return true;
        $wrapperClasses = SourceDom::classNames($wrapper);
        $recorded = SourceDom::tokens(implode(' ', json_decode($child->getAttribute(CaptureEvidence::DEVICE_CLASS), true)));
        if (array() !== array_intersect($recorded, $wrapperClasses)) return true;
        if (array() === $swapped) return false;

        $this->stateSatisfied = true;
        $declared = self::boxDeclarations($this->matched($wrapper, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()), $wrapper);
        $fontRelative = array() !== array_filter($declared, fn (array $declaration): bool => ! $this->isUnresolvedToken($declaration[0]) && 1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b/i', (string) $declaration[1]));
        $wrapperTokens = array_map(static fn (string $class): string => '.' . $class, $wrapperClasses);
        if ($wrapper->hasAttribute('id')) $wrapperTokens[] = '#' . $wrapper->getAttribute('id');
        foreach ($swapped as $class) {
            foreach ($this->session->authorStyleAnalysis()->swappedClassRules($class) as [$selector, $declarations]) {
                $parsed = $this->parsed($selector);
                $start = $parsed['rightmost_compound_span']['start'] ?? null;
                if (null === $start || ! CssSelectorMatcher::dependsOnlyOnAncestors($parsed)) return true;
                // No compound stands for the wrapper, and the steps down to
                // the child are none the fold could shorten.
                if (array() !== array_intersect(self::namedTokens($selector), $wrapperTokens)) return true;
                $holders = array_keys(array_filter($parsed['compounds'], static fn (array $compound): bool => in_array($class, array_map('strval', $compound['classes'] ?? array()), true)));
                if (1 !== count($holders) || array() !== array_diff(array_slice($parsed['combinators'], 0, $holders[0]), array(' '))) return true;
                $inside = $holders[0] < count($parsed['compounds']) - 1;
                // The child may take an attribute the rule reads on it.
                if (array() !== ($parsed['compounds'][$holders[0]]['attributes'] ?? array()) || (! $inside && str_contains(substr($selector, $start), '['))) return true;
                foreach (array_slice($parsed['compounds'], 0, -1) as $compound) {
                    if (CssSelectorMatcher::matches($wrapper, array_merge($parsed, array('compounds' => array($compound), 'combinators' => array())))['matches']) return true;
                }
                if ($inside) continue;
                foreach (array_map('strtolower', array_map('strval', array_keys($declarations))) as $property) {
                    if (str_starts_with($property, '--') || (! $this->isInherited($property) && ! str_starts_with($property, 'text-decoration'))) return true;
                    if ($fontRelative && in_array($property, array('font', 'font-size', 'line-height', 'font-family'), true)) return true;
                    foreach ($declared as [$name]) {
                        if (self::covers($name, $property) || self::covers($property, $name)) return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * The property that could make the fold show where the capture overlay
     * swaps the child's inline style ({@see CaptureEvidence::DEVICE_INLINE}),
     * or null. The proof reads the source document's style only, so what any
     * device's style states, or no longer states, must be nothing the
     * wrapper's rules declare for the child to take, unless every device's
     * style states it over them. A font size among it must resolve no length
     * they bring.
     */
    private function deviceStyleReadsWrapper(DOMElement $wrapper, DOMElement $child): ?string
    {
        if (! $child->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return null;
        $styles = json_decode($child->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        if (! is_array($styles)) return CaptureEvidence::DEVICE_INLINE;
        $swapped = array();
        $styles = array(SourceDom::attr($child, 'style'), ...array_values($styles));
        foreach ($styles as $style) {
            if (! is_string($style)) return CaptureEvidence::DEVICE_INLINE;
            foreach (array_unique(array_map('strtolower', array_map('strval', array_keys(SourceDeclarations::parse($style))))) as $property) $swapped[$property] = ($swapped[$property] ?? 0) + 1;
        }
        // The wrapper's inline style would be the child's, which another device
        // replaces whole: every device's own has to state what it states, or
        // none says anything about it and the fold states it on all of them.
        $fontSwapped = isset($swapped['font']) || isset($swapped['font-size']);
        foreach (RestatedWrapperIdentity::provableInlineDeclarations($wrapper) ?? array() as $property => $value) {
            if (count($styles) === ($swapped[strtolower((string) $property)] ?? 0)) continue;
            if ($fontSwapped && 1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b/i', $value)) return self::INLINE_RULE;
            foreach (array_keys($swapped) as $own) if (self::covers((string) $property, (string) $own) || self::covers((string) $own, (string) $property)) return self::INLINE_RULE;
        }
        if (array() === $swapped) return null;

        $this->stateSatisfied = true;
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $reached = array_diff_key($this->matched($wrapper, $cache, array()), $this->matched($child, $cache, array()));
        $important = array();
        foreach ($reached as $entry) {
            foreach ($entry['declarations'] as $property => $value) if (1 === preg_match('/!\s*important\s*$/i', (string) $value)) $important[strtolower((string) $property)] = true;
        }
        foreach (self::boxDeclarations($reached, $wrapper) as [$name, $value]) {
            // Every device's own inline style beats a plain rule.
            if (count($styles) === ($swapped[$name] ?? 0) && ! isset($important[$name])) continue;
            if ($fontSwapped && ! $this->isUnresolvedToken($name) && 1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b/i', (string) $value) && ! $this->statesInheritedFontSize($wrapper, $child, (string) $value)) return $name;
            foreach (array_keys($swapped) as $property) {
                if (self::covers($name, $property) || self::covers($property, $name)) return $name;
            }
        }
        return null;
    }

    /**
     * Whether the child's own font size is, on every device, the one the
     * wrapper inherits: both are the same inline pixels, and nothing between
     * states another. An `em` of the wrapper is then the child's.
     */
    private function statesInheritedFontSize(DOMElement $wrapper, DOMElement $child, string $value): bool
    {
        if (1 === preg_match('/\d(?:ex|ch|cap|ic|lh)\b/i', $value)) return false;
        $sizes = static function (DOMElement $element): ?array {
            $styles = $element->hasAttribute(CaptureEvidence::DEVICE_INLINE) ? json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true) : array();
            if (! is_array($styles)) return null;
            $own = SourceDom::attr($element, 'style');
            return array_map(static function (string $device) use ($styles, $own): string {
                $style = SourceDeclarations::parse(is_string($styles[$device] ?? null) ? $styles[$device] : $own);
                return isset($style['font']) ? 'font' : self::plainValue((string) ($style['font-size'] ?? ''));
            }, array('desktop' => 'desktop', 'tablet' => 'tablet', 'mobile' => 'mobile'));
        };
        $own = $sizes($child);
        if (null === $own || array() !== preg_grep('/^[\d.]+px$/', $own, PREG_GREP_INVERT)) return false;
        foreach (array('font', 'font-size') as $property) {
            foreach ($this->matched($child, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()) as $entry) if (CssValueInspector::isImportant((string) ($entry['declarations'][$property] ?? ''))) return false;
        }
        for ($element = $wrapper; $element instanceof DOMElement; $element = $element->parentNode) {
            $stated = array_diff(array_column(array_merge($this->declared($element, 'font'), $this->declared($element, 'font-size')), 0), array('inherit', 'unset'));
            $inherited = $sizes($element);
            if (null === $inherited) return false;
            if (array('') === array_values(array_unique($inherited))) {
                if (array() !== $stated) return false;
                continue;
            }
            foreach ($this->matched($element, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()) as $entry) {
                foreach (array('font', 'font-size') as $property) if (CssValueInspector::isImportant((string) ($entry['declarations'][$property] ?? ''))) return false;
            }
            return $own === $inherited;
        }
        return false;
    }

    /**
     * Whether the property is a custom one no `@property` rule registers: its
     * value is inherited as written, so a relative length in it is resolved
     * where a `var()` reads it, whichever element states it.
     */
    private function isUnresolvedToken(string $property): bool
    {
        if (! str_starts_with($property, '--')) return false;
        if (null === $this->registeredProperties) {
            preg_match_all('/@property\s+(--[\w-]+)/i', $this->session->authorStyleAnalysis()->combinedCss(), $registered);
            $this->registeredProperties = array_fill_keys(array_map('strtolower', $registered[1]), true);
        }
        return ! isset($this->registeredProperties[strtolower($property)]);
    }

    /** @var array<string, true>|null Custom properties the author CSS registers. */
    private ?array $registeredProperties = null;

    /** @return list<string> The classes and ids a selector names, as `.class` and `#id`. */
    private static function namedTokens(string $selector): array
    {
        if (! preg_match_all('/([.#])(-?(?:[_a-zA-Z\x80-\xff]|\\\\.)(?:[\w\-\x80-\xff]|\\\\.)*)/', $selector, $matches, PREG_SET_ORDER)) return array();
        return array_map(static fn (array $match): string => $match[1] . stripslashes($match[2]), $matches);
    }

    /**
     * The projected name the proof gives a wrapper attribute.
     */
    public static function projectedAttributeName(string $name): string
    {
        $name = strtolower($name);
        return self::PROJECTED_ATTRIBUTE_PREFIX . (str_starts_with($name, 'data-') ? substr($name, 5) : $name);
    }

    /**
     * The arm as emitted: each predicate on a projected attribute name
     * (`[data-blocks-engine-restated-testid="x"]`) becomes the engine-owned
     * class the child carries in its place. A class and an attribute
     * predicate weigh the same, so the arm keeps the authored specificity.
     */
    public static function projectedArm(string $arm, string $class): string
    {
        return (string) preg_replace(
            '/\[\s*' . preg_quote(self::PROJECTED_ATTRIBUTE_PREFIX, '/') . '[\w-]*\s*(?:[~|^$*]?=\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\]\s]+)\s*(?:[iIsS]\s*)?)?\]/',
            '.' . $class,
            $arm
        );
    }

    /**
     * The arm as emitted for a wrapper whose id gives way to the child's own:
     * each predicate standing for the wrapper's id becomes the child's id.
     */
    public static function armNaming(string $arm, string $id): string
    {
        return str_replace('[' . self::projectedAttributeName('id') . ']', '#' . $id . (str_contains($arm, self::FOLDED) ? '' : self::FOLDED), $arm);
    }

    /**
     * Puts `$child` in place of the already folded chain between it and the
     * wrapper, carrying the chain classes and anchor its block carries.
     * Returns the restore, or null when there is no chain.
     *
     * @param array{elements: list<DOMElement>, classes: list<string>, anchor: string} $chain
     */
    private function collapsedChain(DOMElement $wrapper, DOMElement $child, array $chain): ?Closure
    {
        $outermost = $chain['elements'][0] ?? null;
        if (! $outermost instanceof DOMElement || $outermost->parentNode !== $wrapper || ! $outermost->contains($child)) return null;
        $childParent = $child->parentNode;
        $childNext = $child->nextSibling;
        $childClass = $child->hasAttribute('class') ? $child->getAttribute('class') : null;
        $childId = $child->hasAttribute('id') ? $child->getAttribute('id') : null;
        $wrapper->replaceChild($child, $outermost);
        $classes = SourceDom::mergeClassNames(implode(' ', $chain['classes']), (string) $childClass);
        $child->setAttribute('class', trim($classes . ' ' . self::foldedClass()));
        if ('' !== $chain['anchor'] && $chain['anchor'] !== trim((string) $childId)) $child->setAttribute('id', $chain['anchor']);
        return static function () use ($wrapper, $child, $outermost, $childParent, $childNext, $childClass, $childId): void {
            $wrapper->replaceChild($outermost, $child);
            if ($childParent instanceof DOMNode) $childParent->insertBefore($child, $childNext instanceof DOMNode && $childNext->parentNode === $childParent ? $childNext : null);
            if (null === $childClass) $child->removeAttribute('class'); else $child->setAttribute('class', $childClass);
            if (null === $childId) $child->removeAttribute('id'); else $child->setAttribute('id', $childId);
        };
    }

    /**
     * @param array<string, string> $movedAttributes
     * @param array<string, string> $projectedAttributes
     * @return array{failure: ?string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}
     */
    private function proveFold(DOMElement $wrapper, DOMElement $child, string $movedId, array $movedAttributes, BoxTreeWrapperEvidence $evidence, array $projectedAttributes, bool $collapsed, bool $rulesCompiled = false, bool $linkRestated = false, ?array $only = null, string $movedTag = ''): array
    {
        $this->variants = array();
        $this->exclusions = array();
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMNode || $child->parentNode !== $wrapper) return self::failure(self::SELECTOR_MATCH_CHANGED, 'detached');
        $tokens = array();
        foreach (SourceDom::classNames($wrapper) as $class) $tokens['.' . $class] = true;
        if ('' !== $movedId) $tokens['#' . $movedId] = true;
        // Compiled rules name their elements by class: what reached the
        // wrapper reaches the child once it takes the class, and nothing
        // else reads the structure. Only the declarations it brings remain.
        if ($rulesCompiled) {
            $tokenEntries = array();
            foreach (array_keys($tokens) as $token) {
                foreach ($this->tokenSelectors()[$token] ?? array() as $entry) $tokenEntries[$entry['key']] = $entry;
            }
            $before = $collapsed ? $this->unfoldedMatches ??= new CssSelectorMatchCache() : $this->session->sourceStyleResolutionState()->selectorMatchCache;
            $tokenIndex = $this->subjectIndex($tokenEntries);
            return $this->unprovenDeclarationFailure($this->matched($wrapper, $before, $tokenIndex), $this->matched($child, $before, $tokenIndex), $wrapper, $child, $evidence)
                ?? array('failure' => null, 'detail' => '', 'arms' => array(), 'exclusions' => $this->exclusionList(), 'spared' => array());
        }

        // Every rule that names a moved token, matchable or not.
        $tokenEntries = array();
        $siblingCombinator = false;
        foreach (array_keys($tokens) as $token) {
            foreach ($this->tokenSelectors()[$token] ?? array() as $entry) {
                if (null === $this->matchable($entry)) return self::failure(self::UNVERIFIABLE_SELECTOR, (string) $entry['selector']);
                $tokenEntries[$entry['key']] = $entry;
                if (array_intersect($entry['parsed']['combinators'] ?? array(), array('+', '~'))) $siblingCombinator = true;
            }
        }
        // Each rule reading a projected attribute is also read in the form
        // naming its projected name, which only the child carries.
        $variants = array();
        $armTokens = $tokens;
        if (array() !== $projectedAttributes) {
            $projection = $this->attributeVariants(array_map(static fn (string $name, string $value): string => 'id' === $name ? '#' . $value : $name, array_keys($projectedAttributes), $projectedAttributes));
            if (isset($projection['failure'])) return $projection;
            $variants = $projection['variants'];
            $armTokens += $projection['tokens'];
            // Replacing an entry keeps its original position, as in the class pass.
            $tokenEntries += $projection['entries'];
            $siblingCombinator = $siblingCombinator || $projection['sibling'];
        }
        $projectedKeys = $variants;
        // Under a collapsed chain a rule may reach the child only through an
        // arm an inner fold restated (`.a .b:first-child` once `.b > :first-child`
        // folded); that arm is the form this fold must keep reaching it.
        if ($collapsed) {
            $projections = $this->session->authorSelectorProjectionState();
            $current = $this->unfoldedMatches ??= new CssSelectorMatchCache();
            foreach ($tokenEntries as $key => $entry) {
                if (isset($variants[$key])) continue;
                foreach ($projections->provenSelectorArms((string) $entry['selector']) as $arm) {
                    $parsed = $this->parsed($this->elementSelector($arm));
                    if (! ($parsed['supported'] ?? false) || ! $current->matches($child, $this->elementSelector($arm), $parsed, true)['matches']) continue;
                    $variants[$key] = array($arm, $parsed);
                    break;
                }
            }
        }
        // Rules that refused one fold of a page refuse most of the others. Each
        // is proven on its own, so these few are read first: what refuses
        // the fold among them refuses it among all.
        // While they keep accepting, reading them first only repeats work. Two
        // boxes with an id each are mostly the page's outermost, told apart by
        // what they declare: that is asked before all they hold is read.
        $stateful = null === $only && ! $this->stateSatisfied;
        if (null === $only && ! $stateful && ! isset($projectedAttributes['id']) && array() !== $this->refusingRules && $this->refusingRuleAcceptances < self::MAX_REFUSING_RULE_ACCEPTANCES) {
            $stateRead = $this->stateRead;
            $refused = $this->proveFold($wrapper, $child, $movedId, $movedAttributes, $evidence, $projectedAttributes, $collapsed, $rulesCompiled, $linkRestated, $this->refusingRules, $movedTag);
            $this->stateRead = $stateRead;
            if (self::SELECTOR_MATCH_CHANGED === $refused['failure']) {
                $this->refusingRuleAcceptances = 0;
                return $refused;
            }
            ++$this->refusingRuleAcceptances;
        }
        if (null !== $only) {
            $tokenEntries = array_intersect_key($tokenEntries, $only);
            $variants = array_intersect_key($variants, $only);
            $projectedKeys = array_intersect_key($projectedKeys, $only);
        }
        $this->only = $only;
        $this->variants = $variants;
        if (array() !== $variants && ($this->variantIndexes['variants'] ?? null) !== $variants) {
            $this->variantIndexes = array('variants' => $variants, 'author' => $this->buildVariantAuthorIndex($variants));
        }
        $this->variantAuthorIndex = array() === $variants ? array() : $this->variantIndexes['author'];
        $foldTokens = $this->foldTokens;
        $this->foldTokens = self::carriedTokens($wrapper, $armTokens) + self::carriedTokens($child);
        // What the child takes: these values, and names it may not have carried.
        $taken = $movedAttributes + ('' === $movedId ? array() : array('id' => $movedId));
        foreach ($projectedAttributes as $name => $value) $taken[self::projectedAttributeName($name)] = $value;
        foreach ($taken as $name => $value) $this->foldTokens += self::attributeTokens((string) $name, (string) $value);
        // Both truth assignments, and the rules read first, prove one fold: a
        // rule naming no dynamic state reaches as deep in each.
        if ($foldTokens !== $this->foldTokens || array() !== $variants || $this->foldReachesProjected) $this->foldReaches = array();
        foreach ($this->statefulReaches as $key => $_) unset($this->foldReaches[$key]);
        $this->statefulReaches = array();
        $this->foldReachesProjected = array() !== $variants;
        $descendants = SourceDom::descendantElements($child);
        $outside = array();
        if ($siblingCombinator) {
            for ($sibling = $wrapper->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling) {
                if (! $sibling instanceof DOMElement) continue;
                $outside[] = $sibling;
                array_push($outside, ...SourceDom::descendantElements($sibling));
            }
        }
        if (count($descendants) + count($outside) > self::MAX_CHECKED_ELEMENTS) return self::failure(self::SELECTOR_CHECK_BUDGET, (string) (count($descendants) + count($outside)));

        // A collapsed chain changed the source document: read it afresh.
        $before = $collapsed ? $this->unfoldedMatches ??= new CssSelectorMatchCache() : $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $tokenIndex = $this->tokenSubjectIndex($tokenEntries);
        $wrapperRules = $this->matched($wrapper, $before, $tokenIndex);
        $childBefore = $this->matched($child, $before, $tokenIndex);
        // What the wrapper declares is judged on these two elements alone, so
        // it is asked before every rule is read for everything inside them.
        if (null === $only) {
            $failure = $this->unprovenDeclarationFailure($wrapperRules, $childBefore, $wrapper, $child, $evidence);
            if (null !== $failure) {
                $this->variants = array();
                return $failure;
            }
        }
        // A rule waiting for a class no element has yet would reach the child
        // once a device or a script sets it: two boxes the author tells apart
        // by id may differ then.
        if (null === $only && isset($projectedAttributes['id'])) {
            $awaited = $this->awaitedRule($wrapper, array_keys($tokens + array('#' . $projectedAttributes['id'] => true)));
            if (null !== $awaited) return self::failure(self::SELECTOR_MATCH_CHANGED, 'state:' . $awaited);
        }
        // Each rule is proven on its own, and one naming no dynamic state was
        // proven under the other assignment: the others are left.
        if ($stateful) {
            $this->only = $this->statefulRules();
            $tokenEntries = array_intersect_key($tokenEntries, $this->only);
            $this->variants = $variants = array_intersect_key($variants, $this->only);
            $projectedKeys = array_intersect_key($projectedKeys, $this->only);
            $tokenIndex = $this->subjectIndex($tokenEntries);
            $wrapperRules = array_intersect_key($wrapperRules, $this->only);
            $childBefore = array_intersect_key($childBefore, $this->only);
        }
        // Only a rule the fold can reach may match a descendant or a sibling
        // differently after it. A descendant keeps its own attributes, so it
        // has the same candidates in both documents.
        $descendantEntries = $this->reachableEntries($child, $descendants, $tokenEntries, $before);
        $descendantsBefore = array();
        foreach ($descendantEntries as $index => $entries) $descendantsBefore[$index] = $this->matching($descendants[$index], $before, $entries);
        // A sibling's ancestors are the same before and after.
        $outsideEntries = array() === $outside ? array() : array_filter($tokenEntries, fn (array $entry): bool => isset($variants[$entry['key']]) || ! CssSelectorMatcher::dependsOnlyOnAncestors($this->matchable($entry)[1] ?? array()));
        $outsideIndex = array() === $outsideEntries ? array() : $this->subjectIndex($outsideEntries);
        $outsideCandidates = array_map(static fn (DOMElement $node): array => self::indexed($node, $outsideIndex, $before), $outside);
        $outsideBefore = array();
        foreach ($outside as $index => $node) $outsideBefore[$index] = $this->matching($node, $before, $outsideCandidates[$index]);

        // Apply the fold to the source DOM, read, then restore it exactly.
        $childClass = $child->hasAttribute('class') ? $child->getAttribute('class') : null;
        $childId = $child->hasAttribute('id') ? $child->getAttribute('id') : null;
        $childAttributes = array();
        foreach (array_keys($movedAttributes) as $name) $childAttributes[$name] = $child->hasAttribute($name) ? $child->getAttribute($name) : null;
        foreach (array_keys($projectedAttributes) as $name) $childAttributes[self::projectedAttributeName($name)] = null;
        $childNext = $child->nextSibling;
        $parent->insertBefore($child, $wrapper);
        $parent->removeChild($wrapper);
        $child->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($wrapper, 'class'), (string) $childClass, self::foldedClass()));
        if ('' !== $movedId) $child->setAttribute('id', $movedId);
        foreach ($movedAttributes as $name => $value) $child->setAttribute($name, $value);
        foreach ($projectedAttributes as $name => $value) $child->setAttribute(self::projectedAttributeName($name), $value);
        $survivor = '' === $movedTag ? $child : $this->retagged($child, $movedTag);
        try {
            $after = $this->foldedMatches ??= new CssSelectorMatchCache();
            // The wrapper's attribute leaves with it. A rule reading it follows
            // onto the child only for an element that would lose the rule
            // otherwise; for the rest it could only reach something new. Only a
            // rule naming nothing but such attributes is judged that way: a
            // class or state it named could still come to match later.
            if (array() !== $projectedKeys) {
                $takers = array();
                foreach (array_intersect_key($childBefore + $wrapperRules, $projectedKeys) as $key => $_) $takers[$key][] = $survivor;
                foreach ($descendantsBefore as $index => $matched) {
                    foreach (array_intersect_key($matched, $projectedKeys) as $key => $_) $takers[$key][] = $descendants[$index];
                }
                foreach ($outside as $index => $node) {
                    foreach (array_intersect_key($outsideBefore[$index], $projectedKeys) as $key => $_) $takers[$key][] = $node;
                }
                $quoted = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), array_keys($projectedAttributes)));
                if (($this->variantIndexes['attributePattern'] ?? null) !== $quoted) {
                    $this->variantIndexes['attributePattern'] = $quoted;
                    $this->variantIndexes['attributeOnly'] = array();
                }
                foreach (array_keys($projectedKeys) as $key) {
                    $attributeOnly = $this->variantIndexes['attributeOnly'][$key] ??= self::readsOnlyAttributes((string) $tokenEntries[$key]['selector'], $quoted);
                    if (! $attributeOnly) continue;
                    [$text, $parsed] = $this->matchable($tokenEntries[$key]);
                    foreach ($takers[$key] ?? array() as $node) {
                        if (! $after->matches($node, $text, $parsed, true)['matches']) continue 2;
                    }
                    unset($variants[$key], $this->variants[$key]);
                }
            }
            $childAfter = $this->matched($survivor, $after, $tokenIndex);
            $descendantsAfter = array();
            foreach ($descendantEntries as $index => $entries) $descendantsAfter[$index] = $this->matching($descendants[$index], $after, $entries);
            $outsideAfter = array();
            foreach ($outside as $index => $node) $outsideAfter[$index] = $this->matching($node, $after, $outsideCandidates[$index]);

            foreach ($wrapperRules as $key => $entry) {
                if (isset($childAfter[$key]) || ($linkRestated && self::namesOnlyLinkType((string) $entry['selector']))) continue;
                // The child already takes this rule through another selector
                // of the same list, before and after the fold, at the same
                // precedence: the rule still reaches it.
                $arm = $this->sameRuleArm($entry, $childBefore);
                if (null !== $arm && isset($childAfter[$arm])) continue;
                return self::failure(self::WRAPPER_RULE_NOT_RESTATED, (string) $entry['selector']);
            }
            foreach ($childAfter as $key => $entry) {
                if (! isset($childBefore[$key]) && ! isset($wrapperRules[$key]) && ($survivor !== $child || ! $this->restatesUsedValues($entry, $child, $evidence))) return $this->refusedBy($entry, 'gained:' . $entry['selector']);
            }
            // Lost matches get a compound arm, or refuse the fold.
            $arms = array();
            $lost = array();
            foreach ($childBefore as $key => $entry) {
                // The class naming a block's source tag stays on the child, and
                // the projection matches the rules of that tag by it.
                if (! isset($childAfter[$key]) && ! ($survivor !== $child && $this->matchesAsSourceTag((string) $entry['selector'], strtolower($child->tagName), $survivor, $after))) $lost[] = array($survivor, $entry);
            }
            $spared = array();
            foreach ($descendantsAfter as $index => $matched) {
                $node = $descendants[$index];
                foreach ($matched as $key => $entry) {
                    if (isset($descendantsBefore[$index][$key]) || isset($spared[(string) $entry['selector']]) || $this->restatesUsedValues($entry, $node, $evidence)) continue;
                    if (isset($variants[$key]) || ! $this->canSpareInside($entry, $survivor, $tokens, $descendants, $descendantsBefore, $descendantsAfter)) return $this->refusedBy($entry, 'gained:' . $entry['selector']);
                    $spared[(string) $entry['selector']] = true;
                }
                foreach ($descendantsBefore[$index] as $key => $entry) {
                    if (isset($descendantsAfter[$index][$key])) continue;
                    // An inner fold's box is spared in the output, not in the
                    // document read here: an arm could reach what is spared.
                    if ($collapsed && $this->session->authorSelectorProjectionState()->sparesInsideRestated((string) $entry['selector'], $this->chainPaths)) return $this->refusedBy($entry, 'spared:' . $entry['selector']);
                    $lost[] = array($node, $entry);
                }
            }
            foreach ($outside as $index => $node) {
                if (array_keys($outsideBefore[$index]) != array_keys($outsideAfter[$index])) return self::failure(self::SELECTOR_MATCH_CHANGED, 'sibling:' . implode(',', array_map(static fn (array $entry): string => (string) $entry['selector'], array_merge(array_diff_key($outsideBefore[$index], $outsideAfter[$index]), array_diff_key($outsideAfter[$index], $outsideBefore[$index])))));
            }
            $entriesByKey = array();
            foreach ($lost as [$node, $entry]) {
                $arm = null;
                if (isset($variants[$entry['key']])) $arm = $this->restoringArm($variants[$entry['key']][0], $armTokens, $node, $survivor, $after);
                $arm ??= $this->restoringArm((string) $entry['selector'], $tokens, $node, $survivor, $after);
                if (null === $arm) return $this->refusedBy($entry, 'lost:' . $entry['selector']);
                $arms[$entry['key']][$arm] = true;
                $entriesByKey[$entry['key']] = $entry;
            }
            // A rule that reaches an element through the projected attribute
            // reaches it, in the output, through the class that replaces it.
            $reached = array();
            if (array() !== $variants) {
                $variantIndex = $this->variantIndexes['subjects'] ??= self::variantSubjectIndex($this->variantIndexes['variants']);
                foreach (array_merge(array($survivor), $descendants, $outside) as $node) {
                    foreach (self::indexed($node, $variantIndex, $after) as $key) {
                        if (isset($variants[$key]) && ! isset($reached[$key]) && $after->matches($node, $this->elementSelector($variants[$key][0]), $variants[$key][1], true)['matches']) $reached[$key] = true;
                    }
                }
            }
            foreach (array_intersect_key($variants, $reached) as $key => [$text]) {
                $arms[$key][$text] = true;
                $entriesByKey[$key] = $tokenEntries[$key];
            }
            // An arm may only restore: it reaches nothing the selector did not reach before.
            foreach ($arms as $key => $selectorArms) {
                $entry = $entriesByKey[$key];
                foreach (array_keys($selectorArms) as $arm) {
                    $parsed = $this->parsed($this->elementSelector($arm));
                    $text = $this->elementSelector($arm);
                    $checked = array(array($survivor, isset($childBefore[$key]) || isset($wrapperRules[$key])));
                    foreach ($descendants as $index => $node) $checked[] = array($node, isset($descendantsBefore[$index][$key]));
                    foreach ($outside as $index => $node) $checked[] = array($node, isset($outsideBefore[$index][$key]));
                    $unread = array();
                    if (isset($tokenEntries[$key]) && ! isset($outsideEntries[$key])) foreach ($outside as $node) $unread[spl_object_id($node)] = true;
                    foreach ($descendants as $node) {
                        if ($this->foldReach($entry) < self::depthBelow($node, $survivor)) $unread[spl_object_id($node)] = true;
                    }
                    foreach ($checked as [$node, $matchedBefore]) {
                        if ($matchedBefore || ! $after->matches($node, $text, $parsed, true)['matches']) continue;
                        // A rule the fold cannot reach was not read there:
                        // it matches now exactly where it matched before.
                        if (isset($unread[spl_object_id($node)]) && array() !== $this->matching($node, $after, array($entry))) continue;
                        if ($this->restatesUsedValues($entry, $node, $evidence)) continue;
                        return $this->refusedBy($entry, 'arm:' . $arm);
                    }
                }
            }
        } finally {
            $this->only = null;
            $this->variants = array();
            if ($survivor !== $child) {
                $parent->insertBefore($child, $survivor);
                while (null !== $survivor->firstChild) $child->appendChild($survivor->firstChild);
                $parent->removeChild($survivor);
            }
            $parent->insertBefore($wrapper, $child);
            $wrapper->insertBefore($child, $childNext instanceof DOMNode && $childNext->parentNode === $wrapper ? $childNext : null);
            if (null === $childClass) $child->removeAttribute('class'); else $child->setAttribute('class', $childClass);
            if ('' !== $movedId) {
                if (null === $childId) $child->removeAttribute('id'); else $child->setAttribute('id', $childId);
            }
            foreach ($childAttributes as $name => $value) {
                if (null === $value) $child->removeAttribute($name); else $child->setAttribute($name, $value);
            }
        }
        if (null !== $only) return array('failure' => null, 'detail' => '', 'arms' => array(), 'exclusions' => array(), 'spared' => array());
        $armsBySelector = array();
        foreach ($arms as $key => $selectorArms) {
            $selector = trim((string) $entriesByKey[$key]['selector']);
            $armsBySelector[$selector] = array_values(array_unique(array_merge($armsBySelector[$selector] ?? array(), array_keys($selectorArms))));
        }
        return array('failure' => null, 'detail' => '', 'arms' => $armsBySelector, 'exclusions' => $this->exclusionList(), 'spared' => array_keys($spared));
    }

    /**
     * A rule naming one of the tokens that would reach the element if
     * something around it had a class no element of the document has
     * ({@see AuthorStyleAnalysis::unprunedStyleRules()}), or null.
     *
     * @param list<string> $tokens
     */
    private function awaitedRule(DOMElement $element, array $tokens): ?string
    {
        if (null === $this->awaitedSelectors) {
            $this->awaitedSelectors = array();
            $analysis = $this->session->authorStyleAnalysis();
            $applying = array();
            foreach ($analysis->styleRules() as $rule) $applying += array_fill_keys(array_column($rule['selectors'], 'selector'), true);
            foreach ($analysis->unprunedStyleRules() as $rule) {
                foreach (array_column($rule['selectors'], 'selector') as $selector) if (! isset($applying[$selector])) $this->awaitedSelectors[(string) $selector] = true;
            }
        }
        $named = '/(?:' . implode('|', array_map(static fn (string $token): string => preg_quote($token, '/'), $tokens)) . ')(?![\w\-\x80-\xff\\\\])/';
        foreach (array_keys($this->awaitedSelectors) as $selector) {
            if (1 !== preg_match($named, (string) $selector) || (str_contains((string) $selector, ':host') && self::reachesShadowHostOnly((string) $selector))) continue;
            $parsed = $this->parsed($this->elementSelector((string) $selector));
            $compounds = $parsed['compounds'] ?? array();
            if (array() === $compounds || CssSelectorMatcher::matches($element, array_merge($parsed, array('compounds' => array($compounds[count($compounds) - 1]), 'combinators' => array())))['matches']) return (string) $selector;
        }
        return null;
    }

    /** Whether the wrapper of the fold under proof leaves its rules to the child's id. */
    private bool $sharesId = false;

    /** @var array<string, true>|null The selectors that wait for a class. */
    private ?array $awaitedSelectors = null;

    /** Puts an element of another tag, with the child's attributes and content, in the child's place. */
    private function retagged(DOMElement $child, string $tag): DOMElement
    {
        $document = $child->ownerDocument;
        $parent = $child->parentNode;
        if (null === $document || null === $parent) return $child;
        $element = $this->retagged ??= $document->createElement($tag);
        foreach (iterator_to_array($element->attributes ?? array(), false) as $attribute) $element->removeAttribute($attribute->nodeName);
        foreach ($child->attributes ?? array() as $attribute) $element->setAttribute($attribute->nodeName, (string) $attribute->nodeValue);
        $parent->insertBefore($element, $child);
        while (null !== $child->firstChild) $element->appendChild($child->firstChild);
        $parent->removeChild($child);
        return $element;
    }

    /** Whether the selector's subject is the source tag and nothing else, and the rest of it still reaches the element. */
    private function matchesAsSourceTag(string $selector, string $sourceTag, DOMElement $element, CssSelectorMatchCache $matches): bool
    {
        if ('' !== self::withoutPseudoElement($selector)[1]) return false;
        $text = (string) preg_replace('/(?<=^|[\s>+~])' . preg_quote($sourceTag, '/') . '$/iD', $element->tagName, trim($this->elementSelector($selector)), 1, $replaced);
        if (1 !== $replaced) return false;
        $parsed = $this->parsed($text);
        return ($parsed['supported'] ?? false) && $matches->matches($element, $text, $parsed, true)['matches'];
    }

    /**
     * The shared parse cache is bounded, and a page's rules overflow it.
     *
     * @return array<string, mixed>
     */
    private function parsed(string $selector): array
    {
        return $this->parses[$selector] ??= CssSelectorMatcher::parse($selector);
    }

    /**
     * A fold refused because `$entry` would match differently after it. The
     * rule is read first when the next fold of the page is proven.
     *
     * @param array<string, mixed> $entry
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}
     */
    private function refusedBy(array $entry, string $detail): array
    {
        $this->refusingRules[(string) $entry['key']] = true;
        $this->refusingRuleAcceptances = 0;
        return self::failure(self::SELECTOR_MATCH_CHANGED, $detail);
    }

    /**
     * {@see self::declarationFailure()}, unless the other truth assignment
     * already proved these very rules without reading a dynamic state. Its
     * exclusions are kept with that proof.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function unprovenDeclarationFailure(array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): ?array
    {
        if (array($wrapperRules, $childRules) === $this->provenDeclarations) return null;
        $stateRead = $this->stateRead;
        $this->stateRead = false;
        $this->declaredValues = array();
        $failure = $this->declarationFailure($wrapperRules, $childRules, $wrapper, $child, $evidence);
        $this->declaredValues = array();
        if (null === $failure && ! $this->stateRead) $this->provenDeclarations = array($wrapperRules, $childRules);
        $this->stateRead = $stateRead || $this->stateRead;
        return $failure;
    }

    /**
     * Whether a rule that would come to reach something inside the folded
     * child can be kept out of it: the child is a line of text, and it does
     * not when the child no longer stands for the wrapper. Whatever the rule
     * reached there, it reaches through an arm after the fold.
     *
     * @param array<string, mixed> $entry
     * @param array<string, true> $tokens What the child takes over from the wrapper.
     * @param list<DOMElement> $descendants
     * @param array<int, array<string, array<string, mixed>>> $before What matches each element inside, by selector key.
     * @param array<int, array<string, array<string, mixed>>> $after
     */
    private function canSpareInside(array $entry, DOMElement $child, array $tokens, array $descendants, array $before, array $after): bool
    {
        if (1 !== preg_match('/^(?:h[1-6]|p)$/i', $child->tagName) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) return false;
        $key = (string) $entry['key'];
        foreach ($before as $index => $matched) {
            if (isset($matched[$key], $after[$index][$key])) return false;
        }
        $spared = AuthorSelectorProjectionState::sparingSelector((string) $entry['selector'], array(self::SPARED_PROBE => array_map('strval', array_keys($tokens))));
        if (null === $spared) return false;
        $spared = $this->elementSelector($spared);
        $parsed = $this->parsed($spared);
        if (! $parsed['supported']) return false;
        $class = $child->getAttribute('class');
        $child->setAttribute('class', $class . ' ' . self::SPARED_PROBE);
        try {
            foreach ($descendants as $index => $node) {
                if (isset($after[$index][$key]) && CssSelectorMatcher::matches($node, $parsed)['matches']) return false;
            }
        } finally {
            $child->setAttribute('class', $class);
        }
        return true;
    }

    /** Stands for the marker of the folded child while the fold is proven. */
    private const SPARED_PROBE = 'blocks-engine-spared-probe';

    /**
     * Names the folded child in an arm, at no weight. Whatever else has the
     * classes of both boxes, here or on a page that shares the stylesheet, is
     * none. The marker of the fold takes its place ({@see self::markedArm()}).
     */
    private const FOLDED = ':where(.blocks-engine-folded-box)';

    /** The arm as it is written, naming the folded child by its marker. */
    public static function markedArm(string $arm, string $marker): string
    {
        return str_replace(self::FOLDED, ':where(.' . $marker . ')', $arm);
    }

    private static function foldedClass(): string
    {
        return substr(self::FOLDED, strlen(':where(.'), -1);
    }

    public static function namesFoldedBox(string $arm): bool
    {
        return str_contains($arm, self::FOLDED);
    }

    /** @return array<string, list<string>> */
    private function exclusionList(): array
    {
        return array_map(static fn (array $properties): array => array_keys($properties), $this->exclusions);
    }

    /**
     * Each declaration a wrapper rule brings to the child must be one the
     * fold restates: see the class comment.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function declarationFailure(array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): ?array
    {
        // A child rule the wrapper also takes through another selector of
        // the same list is the same declarations at the same precedence:
        // it neither competes with the wrapper's rules nor brings anything new.
        $sharedRules = array();
        foreach ($wrapperRules as $key => $entry) {
            $arm = isset($childRules[$key]) ? null : $this->sameRuleArm($entry, $childRules);
            if (null !== $arm) $sharedRules[$key] = $sharedRules[$arm] = true;
        }
        $competitors = array();
        foreach ($childRules as $key => $entry) {
            if (isset($wrapperRules[$key]) || isset($sharedRules[$key]) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            $always = self::isPlainSelector((string) $entry['selector']) && $this->isUnconditional((int) $entry['rule_order']) && ! isset($this->rulesByOrder()[(int) $entry['rule_order']]['layer']);
            foreach ($entry['declarations'] as $property => $value) {
                if (CssPropertyName::isIgnoredHack((string) $property)) continue;
                $competitors[] = array('property' => (string) $property, 'value' => (string) $value, 'precedence' => $this->precedence($entry), 'inline' => false, 'always' => $always, 'order' => (int) $entry['rule_order']);
            }
        }
        foreach (SourceDeclarations::parse(SourceDom::attr($child, 'style')) as $property => $value) {
            $competitors[] = array('property' => (string) $property, 'value' => (string) $value, 'precedence' => array(0, 0), 'inline' => true, 'always' => true, 'order' => -1);
        }
        // The child's percentages resolve against its containing block, the
        // wrapper before the fold and the wrapper's parent after it.
        $fontSized = false;
        // Sizing the child conflicts only with padding that moves onto it. A
        // wrapper with no padding or border at any viewport moves none: its
        // child already has the wrapper's box, and its sizes resolve as before.
        $inset = ! $evidence->bordersAndPaddingAreZero($wrapper) && $evidence->insetTransfersTo($wrapper, $child);
        // A frame that only fills its parent hands the child its parent's box
        // and nothing of its own: its sizes are dropped with it, and any other
        // rule reaching it alone would land on a child of another size.
        $frame = $evidence->isPassThroughFrame($wrapper, $child);
        $insetContainer = $inset && ! self::observedEverywhere($evidence, $child, 'display', array('block'));
        if ($inset) {
            $failure = $this->insetFailure($wrapperRules, $childRules, $wrapper, $child, $evidence)
                ?? ($insetContainer ? $this->insetContainerFailure($wrapperRules, $childRules, $wrapper, $evidence) : null);
            if (null !== $failure) return $failure;
        }
        // The room a minimum height leaves below the child becomes the child's:
        // like padding, it must stay unpainted and unsized at every width.
        if (! $inset && $evidence->minimumHeightMakesTaller($wrapper, $child)) {
            $failure = $this->insetFailure($wrapperRules, $childRules, $wrapper, $child, $evidence)
                ?? ($this->stacksContentFromTop($child, $evidence) ? null : self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'min-height:content'));
            if (null !== $failure) return $failure;
        }
        // A wrapper that adds no box hands the child its own containing block,
        // but not its box: a rule that would size, place or inset the child,
        // at any width, or lay it out as a flex or grid item, says otherwise.
        $transparent = ! $frame && $evidence->isTransparent($wrapper, $child);
        if ($transparent) {
            $failure = $this->transparentFailure($wrapperRules, $childRules, $sharedRules, $wrapper, $child, $evidence);
            if (null !== $failure) return $failure;
            // It fills its parent's width, not its height.
            if (! self::observedEverywhere($evidence, $wrapper, 'position', array('static')) && ! $evidence->containingBlockTransfers($wrapper, $child)) {
                foreach ($competitors as $other) {
                    if (str_contains($other['value'], '%') && 1 === preg_match('/^(?:min-|max-)?height$/i', $other['property'])) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $other['property']);
                }
            }
        }
        // A grid item that is its child's margin box hands the child its grid
        // area. A height it set would exclude the bottom margin of a child
        // that has one at some width, and a width it set the child's side margins.
        $marginBox = $evidence->isGridItemOfMarginBox($wrapper, $child);
        if ($marginBox || ($wrapper->parentNode instanceof DOMElement && self::observedEverywhere($evidence, $wrapper->parentNode, 'display', array('grid')))) {
            foreach (self::boxDeclarations($wrapperRules, $wrapper) as [$property, $value]) {
                if (1 !== preg_match('/^(?:min-|max-)?height$/', $property) || self::isInitialSize($value, $property)) continue;
                foreach (self::boxDeclarations($childRules, $child) as [$name, $margin]) {
                    if (! self::isZeroVerticalMargin($name, $margin)) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property . ':margin_box');
                }
                break;
            }
        }
        if ($marginBox) {
            foreach ($competitors as $other) {
                if (1 === preg_match('/^margin(?!-(?:top|bottom)$)/i', $other['property']) && 1 !== preg_match('/^(?:0(?:px)?\s*){1,4}$/', self::plainValue($other['value']))) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $other['property'] . ':margin_box');
            }
        }
        $containingBlock = $frame || $transparent ? true : null;
        $fills = array();
        foreach ($competitors as $other) {
            $property = strtolower($other['property']);
            if ($inset && in_array($property, self::SIZE_PROPERTIES, true) && ! ($insetContainer && self::isInitialSize($other['value']))
                // The child takes the wrapper's place in its parent, where a zero minimum lets a flex or grid item shrink.
                && ! (self::isInitialSize($other['value'], $property) && ! self::isInitialSize($other['value']) && $this->parentLaysOutBlocks($wrapper, $evidence))) {
                return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $property . ':inset_sizing');
            }
            if (in_array($property, array('font', 'font-size'), true)) $fontSized = true;
            if (! $this->isInherited($property) && 1 !== preg_match(self::OWN_BOX_PERCENTAGES, $property) && str_contains($other['value'], '%') && ! ($containingBlock ??= $evidence->containingBlockTransfers($wrapper, $child))
                && ! (in_array($property, array('width', 'min-width', 'max-width'), true) && $evidence->containingBlockTransfers($wrapper, $child, true))
                && ! (in_array($property, array('width', 'height'), true) && ! $inset && ($fills[$property] ??= $this->fullSizeYields($property, $wrapperRules, $childRules, $sharedRules, $competitors, $wrapper, $child, $evidence)))) {
                return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $property);
            }
        }
        // The wrapper's inline style reaches the child with its classes, on an
        // engine-owned rule stronger than any author rule: it is proven as one.
        $inline = $frame ? null : RestatedWrapperIdentity::provableInlineDeclarations($wrapper);
        if (null !== $inline) {
            $wrapperRules[self::INLINE_RULE] = array(
                'key' => self::INLINE_RULE, 'selector' => self::INLINE_RULE, 'rule_order' => PHP_INT_MAX,
                'declarations' => array_map(static fn (string $value): string => $value . ' !important', $inline),
            );
        }
        // A colour only the capture saw would be lost with the wrapper, and one
        // on a child some rule makes smaller would no longer fill its box. The
        // capture did not see one a layer behind the content gave the wrapper.
        if (! self::observedEverywhere($evidence, $wrapper, 'background-color', array('transparent', 'rgba(0,0,0,0)')) || isset($inline['background-color'])) {
            $colours = array_intersect(array_column(self::boxDeclarations($wrapperRules, $wrapper), 0), array('background', 'background-color'));
            if (array() === $colours) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, 'background-color:undeclared');
            // A minimum height makes it no smaller than a wrapper as tall as its content.
            $sized = array_filter(array_merge($this->declared($wrapper, 'height'), $this->declared($wrapper, 'max-height')), static fn (array $declared): bool => ! self::isInitialSize($declared[0]));
            $sizing = array() !== $sized ? $childRules : array_map(static fn (array $entry): array => array('declarations' => array_diff_key($entry['declarations'], array('min-height' => true))) + $entry, $childRules);
            if (! $this->fillsItsParent($sizing, $child, isset($inline['background-color']))) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, 'background-color:child_size');
        }
        $dissolves = null;
        $itemTakesPlace = null;
        $staticYields = null;
        foreach ($wrapperRules as $key => $entry) {
            $pseudo = self::withoutPseudoElement((string) $entry['selector'])[1];
            if ('' !== $pseudo && ! isset($childRules[$key])) {
                foreach ($childRules as $other) {
                    $otherPseudo = self::withoutPseudoElement((string) $other['selector'])[1];
                    if ('' !== $otherPseudo && ltrim($pseudo, ':') === ltrim($otherPseudo, ':')) return self::failure(self::WRAPPER_RULE_NOT_RESTATED, 'generated_box_collision:' . $entry['selector']);
                }
            }
            // A rule that already reached the child brings nothing new.
            if (isset($childRules[$key]) || isset($sharedRules[$key])) continue;
            if ($frame) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, 'frame:' . $entry['selector']);
            // Generated-box declarations style the pseudo-element, not its host.
            // The geometry proof and host match proof move that box with its token.
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            $precedence = $this->precedence($entry);
            foreach ($entry['declarations'] as $property => $value) {
                $property = strtolower((string) $property);
                if (CssPropertyName::isIgnoredHack($property)) continue;
                $value = (string) $value;
                $overlapping = array_values(array_filter($competitors, fn (array $other): bool => $this->overlaps[$property][$other['property']] ??= self::covers($other['property'], $property) || self::covers($property, $other['property'])));
                // Rules no device loads together never compete.
                if (array() !== $overlapping) $overlapping = array_values(array_filter($overlapping, fn (array $other): bool => array() !== array_intersect($this->devicesOf((int) $entry['rule_order']), $this->devicesOf($other['order']))));
                // The one box left has the size the child states itself where
                // this rule applies, and over it. Asked where two ids meet: the
                // outermost wrapper of a page repeats its child's height too,
                // and proving it reads every element of the page.
                if ($this->sharesId && ! $inset && in_array($property, self::SIZE_PROPERTIES, true) && array() !== $overlapping && self::INLINE_RULE !== $entry['key'] && $this->isRepeatedOver($property, $entry, $childRules)) continue;
                if ($this->isInherited($property)) {
                    if (isset($this->exclusions[(string) $entry['selector']][$property])) continue;
                    $inheritedFailure = (function () use ($property, $value, $overlapping, $precedence, $fontSized, $competitors, $wrapper, $child, $evidence): ?array {
                        // Inherited, a relative length was resolved against the
                        // wrapper's font; declared on a child with its own font
                        // size it would resolve against the child's.
                        // Captured font sizes that agree resolve it alike.
                        if ($fontSized && ! in_array($property, array('font', 'font-size'), true) && ! $this->isUnresolvedToken($property) && 1 === preg_match('/\d(?:em|ex|ch|lh|%)\b|\d%/i', $value)
                            && ! self::usedValuesAgree('font-size', $wrapper, $child, $evidence)) {
                            return self::failure(self::INHERITED_TEXT_OVERRIDE, $property . ':relative');
                        }
                        // Where every declaration the child makes of the property
                        // is this very value, the cascade picks the same value
                        // whichever of them wins.
                        $restated = array() !== $overlapping && array() === array_filter($overlapping, static fn (array $other): bool => strtolower($other['property']) !== $property
                            || self::plainValue($other['value']) !== self::plainValue($value));
                        foreach ($overlapping as $other) {
                            // A child value that defers to its parent took the
                            // wrapper's value; after the fold it would reach the
                            // wrapper's parent instead, so the wrapper's own
                            // declaration must win on the folded child.
                            if (self::defersToParent($other['value']) && self::outranks($other, $precedence, $value)) {
                                return self::failure(self::INHERITED_TEXT_OVERRIDE, $property . ':inherit');
                            }
                            // The child's own declaration must win wherever it
                            // applies, as it did over the inherited value.
                            if ((! self::covers($other['property'], $property) || (! $restated && ! self::outranks($other, $precedence, $value)))
                                && ! self::inheritedOutcomeAgrees($property, strtolower($other['property']), $value, $wrapper, $child, $competitors, $evidence)) {
                                return self::failure(self::INHERITED_TEXT_OVERRIDE, $property);
                            }
                            // A relative font size the child keeps would now resolve against the wrapper's parent.
                            if (in_array($property, array('font', 'font-size'), true) && 1 === preg_match('/(?:\d(?:em|ex|ch|%))|smaller|larger/i', $other['value'])) {
                                return self::failure(self::INHERITED_TEXT_OVERRIDE, $property . ':relative');
                            }
                        }
                        return null;
                    })();
                    if (null === $inheritedFailure) continue;
                    // The child's own value shadowed the wrapper's: excluded
                    // from the child, the wrapper's declaration changes nothing.
                    if ($this->shadowedInheritedDeclaration($property, $wrapperRules, $childRules, $sharedRules, $wrapper, $child, $evidence)) continue;
                    return $inheritedFailure;
                }
                // A flex column of one block lays that block out as a block
                // would: excluded from the child, its display leaves the
                // child's own content in the block layout it had.
                if ('display' === $property && $this->isFlexDisplay($value) && self::INLINE_RULE !== $entry['key']) {
                    if (! ($itemTakesPlace ??= $this->itemTakesPlace($wrapperRules, $childRules, $sharedRules, $wrapper, $child, $evidence)) && ! ($dissolves ??= $this->columnDissolves($wrapperRules, $childRules, $wrapper, $child, $evidence))) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property . ':' . self::plainValue($value));
                    $this->exclusions[(string) $entry['selector']][$property] = true;
                    continue;
                }
                // A box of one item lays it out as the wrapper's parent would:
                // what makes it a grid or a row is excluded from the child.
                if ((('display' === $property && $this->isGridDisplay($value)) || in_array(CssPropertyName::unprefixed($property), self::CONTAINER_PROPERTIES, true))
                    && self::INLINE_RULE !== $entry['key'] && ($itemTakesPlace ??= $this->itemTakesPlace($wrapperRules, $childRules, $sharedRules, $wrapper, $child, $evidence))) {
                    $this->exclusions[(string) $entry['selector']][$property] = true;
                    continue;
                }
                // A relative length was resolved against the wrapper's font;
                // on a child with its own font size it would resolve against that.
                if (1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b/i', $value) && ($fontSized || ! self::usedValuesAgree('font-size', $wrapper, $child, $evidence)) && ! $this->statesInheritedFontSize($wrapper, $child, $value)) {
                    return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property . ':relative');
                }
                // Box sizing the child computes alike whichever declaration
                // wins leaves every inherit chain below it as it was.
                if ('box-sizing' === $property && array() !== $overlapping && self::boxSizingOutcomeAgrees($value, $overlapping, $wrapper, $child, $evidence)) continue;
                // A clip the child repeats, or a box below it on the same box,
                // trims the same whichever box declares it.
                $clip = in_array($property, array('overflow', 'overflow-x', 'overflow-y'), true) ? self::plainValue($value) : '';
                if (in_array($clip, array('hidden', 'clip'), true) && (array() === $overlapping || self::declaresSameValue($property, $value, $overlapping))
                    && (array() !== array_filter($overlapping, static fn (array $other): bool => $other['always']) || ! $this->session->authorStyleAnalysis()->neighboursMayBeRead($child))
                    && $evidence->clipRepeatsBelow($wrapper, $child, $clip)) continue;
                // The child's own `static` would undo the position it takes over.
                if ('position' === $property && 'relative' === self::plainValue($value) && array() !== $overlapping
                    && ($staticYields ??= $this->staticYieldsToRelative($childRules, $competitors, $wrapper, $child, $evidence))) continue;
                // An initial value the child's own always beats never reached it.
                if (array() !== $overlapping && self::initialValueYields($property, $value, $precedence, $overlapping)) continue;
                // Spacing another rule of the wrapper always beats applied
                // nowhere, and that rule lands on the child with it: what the
                // child declares competes with the winner, not with this.
                if (1 === preg_match('/^(?:margin|padding)-(?:top|right|bottom|left)$/', $property) && $this->isOverruled($property, $value, $entry, $wrapperRules)) continue;
                // The child's `100%` was this size: the child takes it in its place.
                if (in_array($property, array('width', 'height'), true) && ! $inset && array() !== $overlapping && ! self::declaresSameValue($property, $value, $overlapping)
                    && ($fills[$property] ??= $this->fullSizeYields($property, $wrapperRules, $childRules, $sharedRules, $competitors, $wrapper, $child, $evidence))) $overlapping = array();
                // A wrapper of no size of its own left the child the one it states.
                if (in_array($property, array('width', 'height'), true) && self::INLINE_RULE !== $entry['key'] && ! $inset && array() !== $overlapping && self::isInitialSize($value)
                    && ! self::declaresSameValue($property, $value, $overlapping) && $this->leavesSizeToChild($property, $entry, $wrapperRules, $childRules, $overlapping)) {
                    $this->exclusions[(string) $entry['selector']][$property] = true;
                    continue;
                }
                // A zero offset is proven against every offset of the child below.
                if (in_array($property, self::INSET_PROPERTIES, true) && 1 === preg_match(self::ZERO_INSET, self::plainValue($value))) $overlapping = array();
                // A size that beats the child's: the child only filled the wrapper, or its own content.
                if (array() !== $overlapping && ! $inset && in_array($property, self::SIZE_PROPERTIES, true)
                    && $this->sizeReplaces($property, $value, $precedence, $overlapping, $wrapperRules, $childRules, $wrapper, $child, $evidence)) $overlapping = array();
                if (array() !== $overlapping && ! (self::declaresSameValue($property, $value, $overlapping) && (('position' === $property && $evidence->bordersAndPaddingAreZero($wrapper)) || in_array($property, self::SIZE_PROPERTIES, true) || self::usedValuesAgree($property, $wrapper, $child, $evidence)))
                    && ! self::zeroSpacingChangesNothing($property, $value, $precedence, $overlapping, $child)
                    && ! ($marginBox && self::yieldsZeroSides($property, $value, $precedence, $overlapping))
                    && ! ($inset && self::paddingBeatsZero($property, $value, $precedence, $overlapping))
                    && ! self::overridesZeroMargin($property, $value, $precedence, $overlapping, $child, $evidence)) return self::failure(self::WRAPPER_DECLARATION_CONTESTED, $property);
                $comparable = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
                if (self::isBorderProperty($property) && 1 !== preg_match('/^(?:(?:0(?:px)?|none)\s*)+$/', $comparable)) {
                    if (! self::borderRestatesOnChild($value, $wrapper, $child, $competitors, $evidence)) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property);
                    continue;
                }
                if (str_contains($comparable, 'var(')) $comparable = self::substitutedUsedValue($property, $comparable, $wrapper, $competitors, $evidence) ?? $comparable;
                if ('container-type' === $property) {
                    if (! $this->containerTypeRestatesOnChild($comparable, $wrapper, $child, $wrapperRules, $childRules, $competitors, $evidence)) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property);
                    continue;
                }
                if (array() === $overlapping && $this->isOverruled($property, $value, $entry, $wrapperRules)) continue;
                if (! $this->restatesOnChild($property, $comparable, $wrapper, $child, $evidence, $competitors)) {
                    return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property);
                }
            }
        }
        return null;
    }

    /**
     * Why padding cannot move onto the child, or null when it can at every
     * width, captured or not. The child's content box must stay where it was:
     *
     * - no rule of the child, under any condition, gives it a box of its own
     *   (size, padding, margin, border, position, paint) or hides it, which
     *   would leave the wrapper's padding behind. A rule the wrapper takes
     *   too counts: both boxes had its padding, and the fold keeps one;
     *   A relative position is no such box when nothing below the child can be
     *   placed against it, under any rule;
     * - a wrapper that sizes itself keeps its box sizing on the child.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function insetFailure(array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): ?array
    {
        $wrapperDeclarations = self::boxDeclarations($wrapperRules, $wrapper);
        $wrapperSized = array() !== array_filter($wrapperDeclarations, static fn (array $declaration): bool => in_array($declaration[0], self::SIZE_PROPERTIES, true) && ! self::isInitialSize($declaration[1], $declaration[0]));
        $wrapperSizing = array_column(array_filter($wrapperDeclarations, static fn (array $declaration): bool => 'box-sizing' === $declaration[0]), 1);
        $childDeclarations = self::boxDeclarations($childRules, $child);
        $borderless = false;
        foreach ($childDeclarations as [$property, $value, $order]) {
            if (in_array($property, array('border', 'border-width'), true) && 1 === preg_match('/^0(?![.\d])/', $value) && $this->isUnconditional($order)) $borderless = true;
        }
        // `border: none` resets the width to `medium`, which a style then draws.
        if (in_array(array('border', 'none'), array_map(static fn (array $declaration): array => array($declaration[0], $declaration[1]), $childDeclarations), true)) $borderless = false;
        foreach ($childDeclarations as [$property, $value]) {
            if ('position' === $property && 'relative' === $value) {
                if ($this->mayPlaceAbsoluteBoxes($child, $evidence)) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $property . ':inset');
                continue;
            }
            if ('box-sizing' === $property) {
                if ($wrapperSized && array($value) !== array_values(array_unique($wrapperSizing))) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $property . ':inset');
                continue;
            }
            if ($this->isInherited($property) || in_array($property, self::CONTAINER_PROPERTIES, true) || in_array($property, self::ITEM_PROPERTIES, true)
                // Drawn along the text, wherever the edges of its box are.
                || str_starts_with(CssPropertyName::unprefixed($property), 'text-decoration')
                || ('display' === $property && in_array($value, array('block', 'flow-root', 'grid', 'flex'), true))
                || (in_array($property, self::SIZE_PROPERTIES, true) && self::isInitialSize($value, $property))
                || (1 === preg_match('/^(?:margin|padding)(?:-|$)/', $property) && 1 === preg_match('/^(?:0(?:[a-z]+|%)?\s*){1,4}$/', $value))
                || (1 === preg_match('/^border(?:-|$)/', $property) && (1 === preg_match('/^(?:0(?![.\d])|none\b)|^(?:0(?:[a-z]+)?\s*){1,4}$/', $value) || ('border-style' === $property && $borderless) || 1 === preg_match('/-(?:color|radius)$/', $property)))
                || in_array($value, self::NEUTRAL_VALUES[$property] ?? array(), true)) continue;
            return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, $property . ':inset');
        }
        return null;
    }

    /**
     * Whether the content of a box stays where it is when the box grows
     * downward, under any rule: the box stacks it as a block does. A box alone
     * in it may have folded into it before, with its rules, and counts as it does.
     */
    private function stacksContentFromTop(DOMElement $box, BoxTreeWrapperEvidence $evidence): bool
    {
        for ($element = $box; null !== $element; $element = self::soleFilledElement($element)) {
            $declared = $this->styleResolver?->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array('display', 'align-content', 'place-content'));
            if (null === $declared) return false;
            foreach (array_merge($declared['display'] ?? array(), $evidence->usedValues($element, 'display') ?? array()) as $display) {
                if (! in_array(self::plainValue($display), array('block', 'flow-root', 'list-item', 'inline', 'inline-block'), true)) return false;
            }
            foreach (array_merge($declared['align-content'] ?? array(), $declared['place-content'] ?? array()) as $place) {
                if ('normal' !== self::plainValue($place)) return false;
            }
        }
        return true;
    }

    /** The one element in `$parent` that holds anything, with no text beside it. */
    private static function soleFilledElement(DOMElement $parent): ?DOMElement
    {
        $sole = null;
        foreach ($parent->childNodes as $node) {
            if (XML_COMMENT_NODE === $node->nodeType || '' === trim($node->textContent) && ! ($node instanceof DOMElement && $node->hasChildNodes())) continue;
            if (! $node instanceof DOMElement || null !== $sole) return null;
            $sole = $node;
        }
        return $sole;
    }

    /**
     * Whether, at some width, a rule may place a box below `$element`, or one
     * it generates, against `$element`'s padding box. An element below a
     * positioned one is placed against that instead.
     */
    private function mayPlaceAbsoluteBoxes(DOMElement $element, BoxTreeWrapperEvidence $evidence): bool
    {
        $viewports = array_keys($evidence->usedValues($element, 'position') ?? array());
        if (array() === $viewports) return true;
        return $this->mayPlaceAbsoluteBoxAt($element, $element, $viewports, $evidence);
    }

    /**
     * Whether a relative position moves onto the child with its offset: the
     * containing block goes with it, or no rule places a box against it at
     * any width.
     */
    private function offsetMovesTo(DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        return $evidence->positionTransfersTo($wrapper, $child) || ($evidence->offsetTransfersTo($wrapper, $child) && ! $this->mayPlaceAbsoluteBoxes($child, $evidence));
    }

    /** @var array<string, array<string, bool>> Whether two properties set a common one, by name. */
    private array $overlaps = array();

    /** @var array<int, bool> Whether a rule declares a position, by its order. */
    private array $positioningRules = array();

    /**
     * {@see self::mayPlaceAbsoluteBoxes()} from `$node` down.
     *
     * @param list<string|int> $viewports Where no positioned element encloses `$node` below `$element`.
     */
    private function mayPlaceAbsoluteBoxAt(DOMElement $node, DOMElement $element, array $viewports, BoxTreeWrapperEvidence $evidence): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $candidates = array_filter($this->authorRuleCandidates($node, $cache), fn (array $entry): bool => $this->positioningRules[(int) $entry['rule_order']] ??= isset(array_change_key_case($entry['declarations'])['position']));
        foreach ($this->matching($node, $cache, $candidates) as $entry) {
            if ($node === $element && '' === self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            foreach ($entry['declarations'] as $property => $value) {
                if ('position' !== strtolower((string) $property)) continue;
                // `var(--pinned,static)` where nothing sets `--pinned` is static.
                $value = $this->styleResolver?->customProperties->undeclaredFallback((string) $value, $node) ?? (string) $value;
                if (! in_array(self::plainValue($value), array('static', 'relative', 'sticky'), true)) return true;
            }
        }
        if ($node !== $element && 1 === preg_match('/(?<![\w-])position\s*:\s*+(?!static|relative|sticky)/i', SourceDom::attr($node, 'style'))) return true;
        $children = array_filter(iterator_to_array($node->childNodes, false), static fn (DOMNode $child): bool => $child instanceof DOMElement);
        if (array() === $children) return false;
        if ($node !== $element && $node->parentNode instanceof DOMElement) {
            $viewports = array_filter($viewports, static fn (string|int $viewport): bool => ! $evidence->enclosedByPositioned(reset($children), $node->parentNode, (string) $viewport));
            if (array() === $viewports) return false;
        }
        foreach ($children as $child) {
            // Where an unseen layer lands shows nowhere.
            if ($evidence->isUnseenBesideContent($child)) continue;
            if ($this->mayPlaceAbsoluteBoxAt($child, $element, $viewports, $evidence)) return true;
        }
        return false;
    }

    /** Whether, at some width, a rule may give a box below `$element`, or one it generates, a negative stacking order. */
    private function mayOrderBelow(DOMElement $element): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $negative = static fn (array $declarations): bool => array() !== array_filter($declarations, static fn (mixed $value, string|int $name): bool => 'z-index' === strtolower((string) $name)
            && 1 !== preg_match('/^(?:auto|\d+)$/', self::plainValue((string) $value)), ARRAY_FILTER_USE_BOTH);
        foreach (array($element, ...SourceDom::descendantElements($element)) as $node) {
            $candidates = array_filter($this->authorRuleCandidates($node, $cache), static fn (array $entry): bool => $negative($entry['declarations'])
                && ($node !== $element || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]));
            if (array() !== $this->matching($node, $cache, $candidates) || ($node !== $element && $negative(SourceDeclarations::parse(SourceDom::attr($node, 'style'))))) return true;
        }
        return false;
    }

    /**
     * Why padding cannot move onto a grid or flex child in particular, whose
     * tracks and items read its height and which floats push aside:
     *
     * - the child's height stays its content's. A block wrapper of a fixed or
     *   stretched height leaves its child alone, but the same height on the
     *   child stretches its tracks and realigns its items. So the wrapper
     *   declares no height, and its parent is a block under every rule;
     * - the wrapper generates no box, which would become an item, and is not
     *   positioned: a grid places the absolute boxes it contains by its areas;
     * - no float can reach the wrapper. A float overlaps a block's padding
     *   but pushes a formatting context's whole border box aside.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function insetContainerFailure(array $wrapperRules, array $childRules, DOMElement $wrapper, BoxTreeWrapperEvidence $evidence): ?array
    {
        foreach ($wrapperRules as $key => $entry) {
            if ('' === self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            if (! isset($childRules[$key]) || ! in_array(self::plainValue((string) ($entry['declarations']['content'] ?? 'none')), array('none', 'normal'), true)) {
                return self::failure(self::WRAPPER_RULE_NOT_RESTATED, 'generated_box_in_container:' . $entry['selector']);
            }
        }
        foreach (self::boxDeclarations($wrapperRules, $wrapper) as [$property, $value]) {
            if ((1 === preg_match('/^(?:(?:min-|max-)?(?:height|block-size)|aspect-ratio)$/', $property) && ! self::isInitialSize($value))
                || ('position' === $property && 'static' !== $value)) {
                return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, $property . ':inset_container');
            }
        }
        if (! $this->parentLaysOutBlocks($wrapper, $evidence)) {
            return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'parent_layout:inset_container');
        }
        return $this->floatMayReach($wrapper) ? self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'float:inset_container') : null;
    }

    /**
     * Whether no rule, under any condition, keeps the element from filling
     * its block or stretching column parent: it has no size, margin, float or
     * placement of its own. With `$fullWidth`, neither does a flex or grid
     * box, nor `width: 100%` where no rule gives the box padding or a border.
     *
     * @param array<string, array<string, mixed>> $rules
     */
    private function fillsItsParent(array $rules, DOMElement $element, bool $fullWidth = false): bool
    {
        $stated = false;
        $inset = false;
        foreach (self::boxDeclarations($rules, $element) as [$property, $value]) {
            $fills = match (true) {
                $fullWidth && 'display' === $property => in_array($value, array('block', 'flow-root', 'flex', 'grid'), true),
                $fullWidth && 'width' === $property => 'auto' === $value || ('100%' === $value && ($stated = true)),
                $fullWidth && 1 === preg_match('/^(?:padding|border(?!-(?:radius|image|collapse|spacing|color|style)))/', $property) => 1 === preg_match('/^(?:(?:0(?:px)?|none)\s*)+$/', $value) || ($inset = true),
                'display' === $property => 'block' === $value,
                'position' === $property => in_array($value, array('static', 'relative'), true),
                'float' === $property => 'none' === $value,
                in_array($property, array('align-self', 'justify-self', 'place-self'), true) => in_array($value, array('auto', 'normal', 'stretch'), true),
                in_array($property, self::SIZE_PROPERTIES, true) => self::isInitialSize($value, $property),
                str_starts_with($property, 'margin') => 1 === preg_match('/^(?:0(?:[a-z]+|%)?\s*){1,4}$/', $value),
                default => true,
            };
            if (! $fills) return false;
        }
        return ! $stated || ! $inset;
    }

    private function isFlexDisplay(string $value): bool
    {
        return in_array(self::plainValue($value), array('flex', '-webkit-flex', '-ms-flexbox', '-webkit-box'), true);
    }

    /**
     * Whether a flex column holding one block ({@see BoxTreeWrapperEvidence::isColumnOfOneBlock()})
     * lays that block out as a block container would under every rule, not
     * only at the captured widths:
     *
     * - the wrapper is a flex column, a block or hidden, stretches its item,
     *   sizes no height the item would have to share, and generates no box,
     *   which would be a second item;
     * - the child fills it, and no condition takes away the padding its
     *   content's margins stay inside;
     * - the wrapper's parent lays out blocks, where the child's item
     *   properties mean nothing, and no float crosses the wrapper's edge
     *   either way, which the flex item kept apart.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     */
    private function columnDissolves(array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (! $evidence->isColumnOfOneBlock($wrapper, $child) || ! $this->parentLaysOutBlocks($wrapper, $evidence)) return false;
        $displays = array();
        foreach ($wrapperRules as $key => $entry) {
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) {
                if (! isset($childRules[$key]) || ! in_array(self::plainValue((string) ($entry['declarations']['content'] ?? 'none')), array('none', 'normal'), true)) return false;
                continue;
            }
            // An exclusion names a selector, not a rule: one that lays the
            // wrapper out here must not hide it elsewhere.
            if (isset($entry['declarations']['display'])) $displays[(string) $entry['selector']][$this->isFlexDisplay((string) $entry['declarations']['display'])] = true;
        }
        if (array() !== array_filter($displays, static fn (array $kinds): bool => count($kinds) > 1)) return false;
        foreach (self::boxDeclarations($wrapperRules, $wrapper) as [$property, $value]) {
            $allowed = match (CssPropertyName::unprefixed($property)) {
                'display' => $this->isFlexDisplay($value) || in_array($value, array('block', 'none'), true),
                'flex-direction' => 'column' === $value,
                'align-items' => in_array($value, array('normal', 'stretch'), true),
                'flex-flow', 'box-orient' => false,
                'height', 'max-height', 'min-height', 'block-size', 'max-block-size', 'min-block-size', 'aspect-ratio' => self::isInitialSize($value, $property),
                default => true,
            };
            if (! $allowed) return false;
        }
        if (! $this->fillsItsParent($childRules, $child)) return false;
        foreach (self::boxDeclarations($childRules, $child) as [$property, $value, $order]) {
            if (str_starts_with($property, 'padding') && str_starts_with($value, '0') && ! $this->isUnconditional($order)) return false;
        }
        return ! $this->floatMayReach($wrapper) && ! $this->mayLeakFloat($child);
    }

    private function isGridDisplay(string $value): bool
    {
        return in_array(self::plainValue($value), array('grid', '-ms-grid'), true);
    }

    /**
     * Whether a box of one item ({@see BoxTreeWrapperEvidence::isFilledByOneItem()})
     * lays the item out as the wrapper's parent would lay it out in the
     * wrapper's place, under every rule and not only at the captured widths:
     *
     * - the wrapper is a block, hidden, a grid of at most one column and one
     *   row without gaps, or a row whose item is as wide as the row itself. It
     *   starts or stretches what it holds, and generates no box, which would
     *   be a second item;
     * - the item fills the column: it has a width on every device or is
     *   stretched. Its height only matters where the wrapper sets its own;
     * - it has no margin above or below, and no order only an item has;
     * - what kept the margins and floats inside it apart from the page still
     *   does: the parent lays out items too, or they do not reach its edge.
     *
     * In a parent that lays out items, the item takes the wrapper's placement:
     * its own named a cell of the grid that goes, and is excluded from it.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param array<string, bool> $sharedRules
     */
    private function itemTakesPlace(array $wrapperRules, array $childRules, array $sharedRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (! $evidence->isFilledByOneItem($wrapper, $child) || in_array(strtolower($child->tagName), self::SELF_SIZED_TAGS, true)) return false;
        $displays = array();
        foreach ($wrapperRules as $key =>$entry) {
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) {
                if (! isset($childRules[$key]) || ! in_array(self::plainValue((string) ($entry['declarations']['content'] ?? 'none')), array('none', 'normal'), true)) return false;
                continue;
            }
            // An exclusion names a selector, not a rule: one that lays the
            // wrapper out here must not hide it elsewhere.
            if (isset($entry['declarations']['display'])) $displays[(string) $entry['selector']][$this->isGridDisplay((string) $entry['declarations']['display']) || $this->isFlexDisplay((string) $entry['declarations']['display'])] = true;
        }
        if (array() !== array_filter($displays, static fn (array $kinds): bool => count($kinds) > 1)) return false;
        $sizesHeight = false;
        $row = false;
        foreach (self::boxDeclarations($wrapperRules, $wrapper) as [$property, $value]) {
            $property = CssPropertyName::unprefixed($property);
            $allowed = match ($property) {
                'display' => $this->isGridDisplay($value) || $this->isFlexDisplay($value) || in_array($value, array('block', 'none'), true),
                'flex-direction' => 'row' === $value,
                'flex-flow', 'box-orient' => false,
                'grid-template-columns' => 1 === preg_match('/^(?:1fr|100%|auto|none|minmax\(0(?:px)?,1fr\))$/', $value),
                'grid-template-rows', 'grid-auto-rows' => 1 === preg_match('/^(?:1fr|auto|none|min-content|max-content|minmax\(0(?:px)?,1fr\))$/', $value),
                'justify-items', 'align-items', 'place-items', 'justify-content', 'align-content', 'place-content' => 1 === preg_match('/^(?:(?:normal|stretch|start|flex-start)\s*){1,2}$/', $value),
                'gap', 'row-gap', 'column-gap', 'grid-gap', 'grid-row-gap', 'grid-column-gap' => 1 === preg_match('/^(?:(?:normal|0(?:px)?)\s*){1,2}$/', $value),
                'grid', 'grid-template', 'grid-template-areas', 'grid-auto-columns', 'grid-auto-flow', 'all' => false,
                default => true,
            };
            if (! $allowed) return false;
            $row = $row || ('display' === $property && $this->isFlexDisplay($value));
            $sizesHeight = $sizesHeight || (1 === preg_match('/^(?:min-|max-)?(?:height|block-size)$|^aspect-ratio$/', $property) && ! self::isInitialSize($value, $property));
        }
        $starts = false;
        foreach (self::boxDeclarations($childRules, $child) as [$property, $value]) {
            $allowed = match ($property) {
                'display' => in_array($value, array('block', 'flow-root', 'flex', '-webkit-flex', '-ms-flexbox', '-webkit-box', 'grid', '-ms-grid', 'none'), true),
                'position' => in_array($value, array('static', 'relative'), true),
                'float' => 'none' === $value,
                'z-index' => 'auto' === $value || self::observedEverywhere($evidence, $child, 'position', array('relative')),
                'all' => false,
                'justify-self', 'align-self', 'place-self' => 1 === preg_match('/^(?:(?:auto|normal|stretch|start|flex-start)\s*){1,2}$/', $value),
                default => true,
            };
            if (! $allowed || ! self::isZeroVerticalMargin($property, $value)) return false;
            // In a row, a width of its own is what the item is as wide as.
            if ($row && (str_starts_with($property, 'flex') && ! in_array($property, array('flex-direction', 'flex-wrap', 'flex-flow'), true) || ('width' === $property && '100%' !== $value) || in_array($property, array('min-width', 'max-width'), true) && ! self::isInitialSize($value, $property))) return false;
            // `place-self` names the block axis first.
            $starts = $starts || (in_array($property, array('justify-self', 'place-self'), true) && 1 === preg_match('/start$/', $value));
        }
        if (($starts || $row) && ! $this->hasSizeOnEveryDevice('width', $childRules, $child)) return false;
        if ($sizesHeight && ! $this->maySpareRoomBelow($childRules, $child, $evidence)) return false;
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement) return false;
        if ($this->parentLaysOutBlocks($wrapper, $evidence)) {
            if (! $this->keepsMarginsInside($child, $evidence) || $this->floatMayReach($wrapper) || $this->mayLeakFloat($child)) return false;
        } elseif (! $this->alwaysContainsFloats($parent) || ! self::observedEverywhere($evidence, $parent, 'display', array('grid', 'flex'))) {
            return false;
        } else {
            $placements = array();
            foreach ($childRules as $key =>$entry) {
                $placed = array_intersect(array_map('strtolower', array_map('strval', array_keys($entry['declarations']))), self::ITEM_PROPERTIES);
                if (array() === $placed) continue;
                if (isset($wrapperRules[$key]) || isset($sharedRules[$key]) || ! self::isPlainSelector((string) $entry['selector'])) return false;
                foreach ($placed as $property) $placements[(string) $entry['selector']][$property] = true;
            }
            foreach (array_keys(SourceDeclarations::parse(SourceDom::attr($child, 'style'))) as $property) {
                if (in_array(strtolower((string) $property), self::ITEM_PROPERTIES, true)) return false;
            }
            foreach ($placements as $selector => $properties) $this->exclusions[$selector] = ($this->exclusions[$selector] ?? array()) + $properties;
        }
        return true;
    }

    /** Whether a declaration leaves the element without a margin above and below: any other property does. */
    private static function isZeroVerticalMargin(string $property, string $value): bool
    {
        if (1 !== preg_match('/^margin(?:-(?:top|bottom|block(?:-(?:start|end))?))?$/', $property)) return true;
        if ('margin' === $property) {
            $sides = self::longhands($property, $value);
            return self::isZeroVerticalMargin('margin-top', $sides['margin-top'] ?? $value) && self::isZeroVerticalMargin('margin-bottom', $sides['margin-bottom'] ?? $value);
        }
        return 1 === preg_match('/^(?:0(?:[a-z]+|%)?\s*){1,2}$/', $value);
    }

    /**
     * Whether something directly inside the element may take its `box-sizing`,
     * which only a declaration that says so does.
     */
    private function boxSizingMayBeInherited(DOMElement $element): bool
    {
        if (null === $this->inheritsBoxSizing) {
            $this->inheritsBoxSizing = false;
            foreach ($this->rulesByOrder() as $rule) {
                $value = (string) ($rule['declarations']['box-sizing'] ?? $rule['declarations']['all'] ?? '');
                if (1 === preg_match('/inherit|revert|var\(/i', $value)) $this->inheritsBoxSizing = true;
            }
        }
        if ($this->inheritsBoxSizing) return true;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && 1 === preg_match('/(?:box-sizing|\ball)\s*:\s*(?:inherit|revert|var\()/i', SourceDom::attr($child, 'style') . SourceDom::attr($child, CaptureEvidence::DEVICE_INLINE))) return true;
        }
        return false;
    }

    /** Whether an author rule lets a box take its parent's `box-sizing`. */
    private ?bool $inheritsBoxSizing = null;

    /** Whether no rule, under any condition, gives the element a padding or a border that a `box-sizing` would count. */
    private function staysWithoutInset(DOMElement $element): bool
    {
        $rules = $this->matched($element, $this->session->sourceStyleResolutionState()->selectorMatchCache, array());
        foreach (self::boxDeclarations($rules, $element) as [$property, $value]) {
            if (1 === preg_match('/^(?:padding|border(?!-(?:radius|collapse|spacing|color|image)))/', $property) && ! str_ends_with($property, '-color') && 1 !== preg_match('/^(?:(?:0(?:[a-z]+|%)?|none)\s*){1,4}$/', $value)) return false;
        }
        return true;
    }

    /**
     * Whether some rule gives the element the size on every device, whatever
     * the window's size, and none takes it back.
     *
     * @param 'width'|'height' $size
     * @param array<string, array<string, mixed>> $rules
     */
    private function hasSizeOnEveryDevice(string $size, array $rules, DOMElement $element): bool
    {
        $devices = array();
        foreach (self::boxDeclarations($rules, $element) as [$property, $value, $order]) {
            if ($size !== $property) continue;
            if (1 !== preg_match('/^(?:[\d.]+(?:px|%|em|rem)|calc\(.+\))$/', $value)) return false;
            if (! $this->isUnconditional($order)) continue;
            $devices += array_fill_keys($this->devicesOf($order), true);
        }
        return array() === array_diff(array('desktop', 'tablet', 'mobile'), array_keys($devices));
    }

    /**
     * Whether the element may become taller than its content without that
     * showing: it lays its content out from the top, as a block or as a grid
     * ({@see self::lastRowTakesRoom()}), paints nothing of its own, clips
     * nothing, and holds nothing sized or placed by its height.
     *
     * @param array<string, array<string, mixed>> $rules
     */
    private function maySpareRoomBelow(array $rules, DOMElement $element, BoxTreeWrapperEvidence $evidence): bool
    {
        $grid = self::observedEverywhere($evidence, $element, 'display', array('grid'));
        if ($grid && ! $this->lastRowTakesRoom($rules, $element, $evidence)) return false;
        foreach (array('display' => array($grid ? 'grid' : 'block'), 'background-color' => array('transparent', 'rgba(0,0,0,0)'), 'background-image' => array('none'), 'box-shadow' => array('none'), 'overflow-y' => array('visible')) as $property => $values) {
            if (! self::observedEverywhere($evidence, $element, $property, $values)) return false;
        }
        foreach (self::boxDeclarations($rules, $element) as [$property, $value]) {
            $paintsNothing = match (true) {
                'display' === $property => ($grid && $this->isGridDisplay($value)) || in_array($value, array($grid ? 'grid' : 'block', 'none'), true),
                1 === preg_match('/^background(?:-color|-image)?$/', $property) => 1 === preg_match('/^(?:none|transparent|0(?:px)? 0(?:px)?)$/', $value),
                1 === preg_match('/^(?:border(?!-(?:radius|collapse|spacing|color))|outline(?!-offset|-color)|box-shadow|mask|clip-path)/', $property) => 1 === preg_match('/^(?:0(?:px)?|none)$/', $value),
                1 === preg_match('/^overflow(?:-[xy])?$/', $property) => 'visible' === $value,
                'align-content' === $property => 'normal' === $value,
                default => true,
            };
            if (! $paintsNothing) return false;
        }
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement || $evidence->isUnseenBesideContent($child)) continue;
            foreach (array('height', 'min-height', 'max-height', 'block-size') as $size) {
                foreach ($this->declared($child, $size) as [$value]) if (str_contains($value, '%') || str_contains($value, 'stretch') || str_contains($value, 'var(')) return false;
            }
        }
        return ! $this->mayPlaceAbsoluteBoxes($element, $evidence);
    }

    /**
     * Whether the child has the size it states once a rule that leaves the
     * wrapper its automatic one is kept off it: every size another rule gives
     * the wrapper, which that rule may have undone, is one the child states
     * itself, for the same devices.
     *
     * @param 'width'|'height' $size
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool, always: bool}> $overlapping
     */
    private function leavesSizeToChild(string $size, array $entry, array $wrapperRules, array $childRules, array $overlapping): bool
    {
        foreach ($overlapping as $other) if ($size !== strtolower($other['property'])) return false;
        if (! self::isPlainSelector((string) $entry['selector'])) return false;
        foreach ($wrapperRules as $rule) {
            if (! isset($rule['declarations'][$size]) || self::isInitialSize((string) $rule['declarations'][$size])) continue;
            if (self::INLINE_RULE === $rule['key'] || ! $this->declaresOnSameDevices($size, $rule, $childRules)) return false;
        }
        return true;
    }

    /**
     * Whether a rule of the child states the entry's value of the size
     * wherever the entry applies, and beats it there: the entry then decides
     * nothing on the child, whatever else the child declares.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $childRules
     */
    private function isRepeatedOver(string $property, array $entry, array $childRules): bool
    {
        $value = (string) $entry['declarations'][$property];
        if (! self::isPlainSelector((string) $entry['selector']) || isset($this->rulesByOrder()[(int) $entry['rule_order']]['layer'])) return false;
        foreach ($childRules as $rule) {
            if (! isset($rule['declarations'][$property]) || ! self::isPlainSelector((string) $rule['selector']) || isset($this->rulesByOrder()[(int) $rule['rule_order']]['layer'])) continue;
            if (CssValueInspector::isImportant((string) $rule['declarations'][$property]) === CssValueInspector::isImportant($value)
                && $this->precedence($rule) > $this->precedence($entry) && $this->declaresOnSameDevices($property, $entry, array($rule))) return true;
        }
        return false;
    }

    /**
     * Whether another rule states the entry's value of the property for the same devices, both under no condition.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $rules
     */
    private function declaresOnSameDevices(string $property, array $entry, array $rules): bool
    {
        $own = $this->rulesByOrder()[(int) $entry['rule_order']] ?? array();
        foreach ($rules as $other) {
            $rule = $this->rulesByOrder()[(int) $other['rule_order']] ?? array();
            if (isset($other['declarations'][$property]) && self::plainValue((string) $other['declarations'][$property]) === self::plainValue((string) $entry['declarations'][$property])
                && array() === ($rule['conditions'] ?? array()) && array() === ($own['conditions'] ?? array())
                && ($rule['capture_devices'] ?? array()) === ($own['capture_devices'] ?? array())) return true;
        }
        return false;
    }

    /**
     * Whether a grid that becomes taller leaves everything in it in place: on
     * every device only its last row can take the room, no row is added below
     * it, and every item keeps to the start of its cell.
     *
     * @param array<string, array<string, mixed>> $rules
     */
    private function lastRowTakesRoom(array $rules, DOMElement $grid, BoxTreeWrapperEvidence $evidence): bool
    {
        $fixed = '(?:min-content|max-content|[\d.]+px)';
        $rows = array();
        foreach (self::boxDeclarations($rules, $grid) as [$property, $value, $order]) {
            if (in_array($property, array('grid', 'grid-template', 'grid-template-areas', 'grid-auto-rows', 'grid-auto-flow', 'align-content', 'place-content', 'all'), true)) return false;
            if ('grid-template-rows' !== $property) continue;
            if (! $this->isUnconditional($order) || 1 !== preg_match('/^(?:(?:' . $fixed . '|repeat\(\d+,\s*' . $fixed . '\))\s+)*(?:1fr|' . $fixed . ')$/', $value)) return false;
            $count = 1 + preg_match_all('/\s(?![^(]*\))/', $value);
            preg_match_all('/repeat\((\d+),/', $value, $repeats);
            foreach ($repeats[1] as $repeat) $count += (int) $repeat - 1;
            foreach ($this->devicesOf($order) as $device) $rows[$device] = min($rows[$device] ?? PHP_INT_MAX, $count);
        }
        if (count($rows) < 3) return false;
        foreach ($grid->childNodes as $item) {
            if ($item instanceof \DOMText && '' !== trim($item->data)) return false;
            if (! $item instanceof DOMElement) continue;
            if (! self::observedEverywhere($evidence, $item, 'align-self', array('start'))) return false;
            foreach (self::boxDeclarations($this->matched($item, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()), $item) as [$property, $value, $order]) {
                if (in_array($property, array('place-self', 'grid-row', 'grid-row-start', 'grid-row-end', 'all'), true) || ('align-self' === $property && 'start' !== $value)
                    || (1 === preg_match('/^(?:min-|max-)?height$/', $property) && str_contains($value, '%'))) return false;
                if ('grid-area' !== $property) continue;
                if (1 !== preg_match('/^\d+\s*\/\s*\d+\s*\/\s*(\d+)\s*\/\s*\d+$/', $value, $area)) return false;
                foreach ($this->devicesOf($order) as $device) if ((int) $area[1] > $rows[$device] + 1) return false;
            }
        }
        return true;
    }

    /** @return list<string> The devices whose documents load the rule of this order; every one for an inline style. */
    private function devicesOf(int $order): array
    {
        $devices = -1 === $order ? array() : ($this->rulesByOrder()[$order]['capture_devices'] ?? array());
        return array() === $devices ? array('desktop', 'tablet', 'mobile') : array_values(array_intersect(array('desktop', 'tablet', 'mobile'), $devices));
    }

    /**
     * Whether no margin inside the element can come out at its top or bottom
     * edge once it is a plain block: the first and the last box in flow in it,
     * and those they start and end with, have none, down to a box that holds
     * the margins inside it.
     */
    private function keepsMarginsInside(DOMElement $element, BoxTreeWrapperEvidence $evidence, int $depth = 0): bool
    {
        if ($this->alwaysContainsFloats($element) && self::observedEverywhere($evidence, $element, 'display', array('flex', 'grid', 'flow-root'))) return true;
        if ($depth > 8 || ! self::observedEverywhere($evidence, $element, 'display', array('block', 'flex', 'grid', 'flow-root'))) return false;
        $flow = array();
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMText && '' !== trim($child->data)) return false;
            if (! $child instanceof DOMElement) continue;
            if ($evidence->isUnseenBesideContent($child)) continue;
            if (self::observedEverywhere($evidence, $child, 'position', array('absolute', 'fixed')) && array() === array_diff(array_column($this->declared($child, 'position'), 0), array('absolute', 'fixed'))) continue;
            $flow[] = $child;
        }
        if (array() === $flow) return false;
        foreach (array($flow[0], $flow[count($flow) - 1]) as $edge) {
            if (! $evidence->hasHeight($edge) || ! self::observedEverywhere($evidence, $edge, 'margin-top', array('0px')) || ! self::observedEverywhere($evidence, $edge, 'margin-bottom', array('0px'))) return false;
            foreach (self::boxDeclarations($this->matched($edge, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()), $edge) as [$property, $value]) {
                if (! self::isZeroVerticalMargin($property, $value)) return false;
            }
            if (! $this->keepsMarginsInside($edge, $evidence, $depth + 1)) return false;
        }
        return true;
    }

    /**
     * Whether a wrapper declaration states the property's initial value and
     * every value the child declares beats it: the wrapper was laid out as
     * without the declaration, and so is the child that takes it.
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool, always: bool}> $overlapping
     */
    private static function initialValueYields(string $property, string $value, array $precedence, array $overlapping): bool
    {
        $plain = self::plainValue($value);
        if (! ('position' === $property && 'static' === $plain) && ! (in_array($property, self::SIZE_PROPERTIES, true) && self::isInitialSize($value)) && ! ('width' === $property && '100%' === $plain)) return false;
        foreach ($overlapping as $other) {
            if (strtolower($other['property']) !== $property || ! self::outranks($other, $precedence, $value)) return false;
        }
        return true;
    }

    /**
     * Whether a size of the wrapper, on the child, takes the place of what the
     * child declares: each of those values only made the child as wide as the
     * wrapper or as tall as its own content, and is excluded from it where it
     * would beat the wrapper's. Room the wrapper had below the child is then
     * the child's.
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool, always: bool}> $overlapping
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     */
    private function sizeReplaces(string $property, string $value, array $precedence, array $overlapping, array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (! in_array($property, array('width', 'height', 'min-width', 'min-height'), true) || in_array(strtolower($child->tagName), self::SELF_SIZED_TAGS, true)
            || ! $evidence->sharesBorderBox($wrapper, $child) || ! $evidence->bordersAndPaddingAreZero($wrapper) || ! $evidence->bordersAndPaddingAreZero($child, true)) return false;
        $yields = false;
        foreach ($overlapping as $other) {
            if (strtolower($other['property']) !== $property || $other['inline']) return false;
            if (! self::isInitialSize($other['value'], $property) && ! ('width' === $property && '100%' === self::plainValue($other['value']))) return false;
            $yields = $yields || self::outranks($other, $precedence, $value);
        }
        // Where the child's own would win, it is excluded from it.
        $yielding = array();
        foreach ($yields ? $childRules : array() as $key =>$entry) {
            if (! isset($entry['declarations'][$property]) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            if (isset($wrapperRules[$key]) || ! self::isPlainSelector((string) $entry['selector'])) return false;
            $yielding[] = (string) $entry['selector'];
        }
        if (in_array($property, array('width', 'min-width'), true)) {
            if (! $this->fillsItsParent(array_map(static fn (array $entry): array => array('declarations' => array_diff_key($entry['declarations'], array('min-height' => true, 'max-height' => true, 'height' => true))) + $entry, $childRules), $child, true)) return false;
        } else {
            // What the child declares itself about its height, the wrapper declares too.
            foreach ($childRules as $entry) {
                foreach (array('height', 'min-height', 'max-height') as $size) {
                    if (isset($entry['declarations'][$size]) && ! self::isInitialSize((string) $entry['declarations'][$size], $size) && ! $this->declaresOnSameDevices($size, $entry, $wrapperRules)) return false;
                }
            }
            foreach (self::boxDeclarations($childRules, $child) as [$name, $declared]) {
                if (! self::isZeroVerticalMargin($name, $declared) || in_array($name, array('all', 'block-size', 'min-block-size', 'max-block-size', 'aspect-ratio'), true)
                    || ('float' === $name && 'none' !== $declared) || ('position' === $name && ! in_array($declared, array('static', 'relative'), true))) return false;
            }
            if (! $this->maySpareRoomBelow($childRules, $child, $evidence)) return false;
        }
        foreach ($yielding as $selector) $this->exclusions[$selector][$property] = true;
        return true;
    }

    /** Whether the wrapper's parent is a block container at every width, so the wrapper is no flex or grid item. */
    private function parentLaysOutBlocks(DOMElement $wrapper, BoxTreeWrapperEvidence $evidence): bool
    {
        $parent = $wrapper->parentNode;
        return $parent instanceof DOMElement && self::observedEverywhere($evidence, $parent, 'display', array('block', 'flow-root'))
            && array() === array_diff(array_column($this->declared($parent, 'display'), 0), array('block', 'flow-root', 'none'));
    }

    /**
     * The element's own declarations under every condition, inline style
     * included, as name, plain value and rule order (-1 inline).
     *
     * @param array<string, array<string, mixed>> $rules
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function boxDeclarations(array $rules, DOMElement $element): array
    {
        $declarations = array();
        foreach (SourceDeclarations::parse(SourceDom::attr($element, 'style')) as $property => $value) $declarations[] = array(strtolower((string) $property), self::plainValue((string) $value), -1);
        foreach ($rules as $entry) {
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            foreach ($entry['declarations'] as $property => $value) {
                if (! CssPropertyName::isIgnoredHack((string) $property)) $declarations[] = array(strtolower((string) $property), self::plainValue((string) $value), (int) ($entry['rule_order'] ?? -1));
            }
        }
        return $declarations;
    }

    /**
     * Every value a rule, under any condition, or the inline style gives the
     * element's property, and whether it applies unconditionally.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private function declared(DOMElement $element, string $property): array
    {
        $id = spl_object_id($element);
        if (! isset($this->declaredValues[$id])) {
            $this->declaredValues[$id] = array();
            foreach (self::boxDeclarations($this->matched($element, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()), $element) as [$name, $value, $order]) {
                $this->declaredValues[$id][$name][] = array($value, $this->isUnconditional($order));
            }
        }
        return $this->declaredValues[$id][$property] ?? array();
    }

    /** @var array<int, array<string, list<array{0: string, 1: bool}>>> {@see self::declared()} by element and property, for the declaration proof under way. */
    private array $declaredValues = array();

    /** Whether a declaration {@see self::boxDeclarations()} read applies at every width: inline, or outside any condition. */
    private function isUnconditional(int $order): bool
    {
        $rule = -1 === $order ? array() : ($this->rulesByOrder()[$order] ?? null);
        return null !== $rule && array() === ($rule['conditions'] ?? array());
    }

    /** Whether, at some width, a float before the element can share its block formatting context. */
    private function floatMayReach(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node !== $element && $this->alwaysContainsFloats($node)) return false;
            for ($sibling = $node->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling) {
                if ($sibling instanceof DOMElement && $this->mayLeakFloat($sibling)) return true;
            }
        }
        return false;
    }

    private function mayLeakFloat(DOMElement $element): bool
    {
        // `align` floats a replaced element or a table; on a cell or a paragraph it aligns text.
        $floatsByAlign = $element->hasAttribute('align') && in_array(strtolower($element->tagName), array('applet', 'embed', 'iframe', 'img', 'input', 'object', 'table'), true);
        if ($floatsByAlign || array() !== array_diff(array_column($this->declared($element, 'float'), 0), array('none'))) return true;
        if ($this->alwaysContainsFloats($element)) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $this->mayLeakFloat($child)) return true;
        }
        return false;
    }

    /** Whether the element is a flex, grid or flow-root box, whose floats stay inside, under every condition that renders it. */
    private function alwaysContainsFloats(DOMElement $element): bool
    {
        $displays = $this->declared($element, 'display');
        return in_array(true, array_column($displays, 1), true)
            && array() === array_diff(array_column($displays, 0), array('flex', 'grid', 'flow-root', 'inline-flex', 'inline-grid', 'inline-block', 'none'));
    }

    /**
     * Whether a size declaration states the initial value, which sizes nothing.
     * Nor does a minimum of zero, where `$property` is given: only a flex or
     * grid item, whose initial minimum is its content, tells the two apart.
     */
    private static function isInitialSize(string $value, string $property = ''): bool
    {
        return in_array(self::plainValue($value), array('auto', 'none'), true)
            || (str_starts_with($property, 'min-') && 1 === preg_match('/^0(?:px)?$/', self::plainValue($value)));
    }

    /**
     * A vendor-prefixed name (`-moz-tab-size`) is inherited when the property
     * it aliases is: a browser that knows the name treats it as that
     * property, and one that does not drops it.
     */
    private function isInherited(string $property): bool
    {
        if (str_starts_with($property, '--')) return true;
        foreach (array_unique(array($property, CssPropertyName::unprefixed($property))) as $name) {
            if (($this->isInheritedTextProperty)($name) || in_array($name, self::OTHER_INHERITED_PROPERTIES, true)) return true;
        }
        return false;
    }

    /**
     * Whether an inherited wrapper declaration that would beat the child's
     * own value on the folded child can instead be excluded from the child:
     * the wrapper's rules keep applying everywhere else, but not this
     * property on this child ({@see self::prove()} `exclusions`). Before the
     * fold the child's own value shadowed the inherited one, so it is what
     * the child used; after the fold, with the wrapper's declaration
     * excluded, it is all the child takes. That holds when:
     *
     * - at every captured viewport the child's own cascade (the rules that
     *   match it and its inline style, under the conditions that hold at
     *   that width) declares the property, in a value that does not read the
     *   parent (`inherit`, `unset`, a font size relative to the parent's) and
     *   that resolves to the child's captured used value. A rule inside an
     *   `@container` block declaring it refuses: its query cannot be read
     *   per viewport;
     *   Nor is any width read where the child always states the property
     *   itself ({@see self::alwaysStatesItself()});
     * - every wrapper rule declaring the property declares nothing else that
     *   sets it (a shorthand beside a longhand), so it can be split out;
     * - nothing else inherited the wrapper's value: its descendants inherit
     *   from the child, whose value is unchanged, and each generated box of
     *   the wrapper, which moves onto the child, declares the property itself
     *   or is empty (no content, no area) at every viewport, with no
     *   font-relative length a font change could grow.
     *
     * Records the exclusion for every wrapper rule declaring the property.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param array<string, true> $sharedRules
     */
    private function shadowedInheritedDeclaration(string $property, array $wrapperRules, array $childRules, array $sharedRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (null === $this->styleResolver || str_starts_with($property, '--') || 'font' === $property) return false;
        $widths = $evidence->viewportWidths();
        $used = $evidence->usedValues($child, $property);
        $fontSizes = $evidence->usedValues($child, 'font-size');
        if (null === $widths || null === $used || array() === $used || null === $fontSizes) return false;
        foreach ($this->alwaysStatesItself($property, $child, $childRules, $widths, $used, $fontSizes) ? array() : $widths as $viewport => $width) {
            $own = $this->cascadedValue($property, $child, $childRules, $width, true);
            if (null === $own || '' === $own) return false;
            $own = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->styleResolver->customProperties->resolveAtViewport($own, $child, $width)));
            if ('' === $own || str_contains($own, 'var(') || in_array($own, array('inherit', 'unset', 'revert', 'revert-layer'), true)) return false;
            if ('font-size' === $property && 1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b|%|smaller|larger/i', $own)) return false;
            if ('font-weight' === $property && in_array($own, array('bolder', 'lighter'), true)) return false;
            if (str_contains($own, 'currentcolor')) return false;
            if (! self::resolvesToUsedValue($property, $own, (string) ($used[$viewport] ?? ''), (string) ($fontSizes[$viewport] ?? ''))) return false;
        }
        $selectors = array();
        $generatedBoxes = false;
        foreach ($wrapperRules as $key => $entry) {
            if (isset($childRules[$key]) || isset($sharedRules[$key])) continue;
            $declared = array_map('strtolower', array_map('strval', array_keys($entry['declarations'])));
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) {
                if (! in_array($property, $declared, true)) $generatedBoxes = true;
                if ('font-size' === $property && 1 === preg_match('/\d(?:em|ex|ch|cap|ic|lh)\b/i', implode(';', array_map('strval', $entry['declarations'])))) return false;
                continue;
            }
            if (! in_array($property, $declared, true)) continue;
            // The engine's carrier for the inline style has no author selector to split.
            if (self::INLINE_RULE === (string) $entry['selector']) return false;
            foreach ($declared as $other) {
                if ($other !== $property && (self::covers($other, $property) || self::covers($property, $other))) return false;
            }
            $selectors[] = (string) $entry['selector'];
        }
        if ($generatedBoxes && ! $evidence->generatedBoxesAreEmpty($wrapper)) return false;
        foreach ($selectors as $selector) $this->exclusions[$selector][$property] = true;
        return array() !== $selectors;
    }

    /**
     * Whether, on every device and at every width, a rule of the child states
     * the font property in a value of its own: it never took the parent's.
     * A line height also has to be the one that was captured.
     *
     * @param array<string, array<string, mixed>> $childRules
     * @param array<string, float> $widths
     * @param array<string, string> $used
     * @param array<string, string> $fontSizes
     */
    private function alwaysStatesItself(string $property, DOMElement $child, array $childRules, array $widths, array $used, array $fontSizes): bool
    {
        if (! in_array($property, array('font-family', 'font-weight', 'font-style', 'line-height'), true)) return false;
        $devices = array('desktop', 'tablet', 'mobile');
        foreach (self::boxDeclarations($childRules, $child) as [$name, $value]) {
            if (('all' === $name || $name === $property || 'font' === $name) && 1 === preg_match('/^(?:inherit|unset|revert|revert-layer|bolder|lighter)$/', $value)) return false;
        }
        foreach ($childRules as $entry) {
            $order = (int) $entry['rule_order'];
            $value = (string) ($entry['declarations']['font'] ?? $entry['declarations'][$property] ?? '');
            if ('' === $value || ! self::isPlainSelector((string) $entry['selector']) || ! $this->isUnconditional($order) || isset($this->rulesByOrder()[$order]['layer'])) continue;
            // A `var()` nothing sets would leave the parent's value.
            foreach ($widths as $viewport => $width) {
                $resolved = trim($this->styleResolver?->customProperties->resolveAtViewport($value, $child, $width) ?? '');
                if ('' === $resolved || str_contains($resolved, 'var(')) continue 2;
                if ('line-height' !== $property) continue;
                if (isset($entry['declarations']['font'])) $resolved = 1 === preg_match('/\/\s*([\w.%]+)/', $resolved, $height) ? $height[1] : 'normal';
                if (! self::resolvesToUsedValue($property, self::plainValue($resolved), (string) ($used[$viewport] ?? ''), (string) ($fontSizes[$viewport] ?? ''))) return false;
            }
            $devices = array_diff($devices, $this->devicesOf($order));
        }
        return array() === $devices;
    }

    /**
     * Whether a resolved declared value computes to the captured used value:
     * the same keyword or text, or the same length in pixels. A unitless
     * line height scales the element's own font size.
     */
    private static function resolvesToUsedValue(string $property, string $declared, string $used, string $fontSize): bool
    {
        $used = CssValueInspector::comparable($used);
        if ($declared === $used) return true;
        $usedPx = CssLength::toPx($used);
        if (null === $usedPx) return false;
        $fontPx = CssLength::toPx($fontSize);
        $px = CssLength::toPx($declared, 16.0, $fontPx);
        if (null === $px && 'line-height' === $property && null !== $fontPx && 1 === preg_match('/^(?:\d+\.?\d*|\.\d+)$/', $declared)) $px = (float) $declared * $fontPx;
        return null !== $px && abs($px - $usedPx) <= 0.5;
    }

    /**
     * The value that wins `$property` on `$element` at a viewport width
     * among `$rules` and its inline style, without rules inside an
     * `@container` block. Null when nothing declares it; '' when it cannot
     * be read: a rule inside an `@container` block declares it and
     * `$refuseQueried` holds, a rule sits in a cascade layer, or the element
     * carries a device style the capture replays per viewport.
     * Box shorthands (`margin`, `padding`) set their sides.
     *
     * @param array<string, array<string, mixed>> $rules
     */
    private function cascadedValue(string $property, DOMElement $element, array $rules, float $width, bool $refuseQueried): ?string
    {
        if (null === $this->styleResolver) return '';
        $winner = null;
        $queried = $this->containerQueriedRuleOrders();
        foreach ($rules as $entry) {
            if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            $order = (int) ($entry['rule_order'] ?? -1);
            $rule = $this->rulesByOrder()[$order] ?? null;
            if (null === $rule) return '';
            $declarations = array();
            foreach ($entry['declarations'] as $name => $declared) $declarations += self::longhands(strtolower((string) $name), (string) $declared);
            if (! isset($declarations[$property])) continue;
            if (isset($queried[$order])) {
                if ($refuseQueried) return '';
                continue;
            }
            $conditions = array_values(array_map('strval', $rule['conditions'] ?? array()));
            // Layer order is not read here.
            if (array() !== preg_grep('/^\s*@layer\b/i', $conditions)) return '';
            if (array() !== $conditions && ! $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, $width)) continue;
            $candidate = SourceCascade::entry($property, $declarations[$property], false, array_values(CssSelectorMatcher::specificityCounts($entry['parsed'] ?? array())), $order, isset($rule['layer']) ? (int) $rule['layer'] : null);
            if (null === $winner || DeclarationCascade::wins($candidate, $winner)) $winner = $candidate;
        }
        // A device style the capture replays per viewport is not read here.
        if ($element->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return '';
        $inline = array();
        foreach (SourceDeclarations::parse(SourceDom::attr($element, 'style')) as $name => $declared) $inline += self::longhands(strtolower((string) $name), (string) $declared);
        if (isset($inline[$property])) {
            $candidate = SourceCascade::entry($property, $inline[$property], true, array(0, 0, 0), PHP_INT_MAX, null);
            if (null === $winner || DeclarationCascade::wins($candidate, $winner)) $winner = $candidate;
        }
        return null === $winner ? null : (string) $winner['value'];
    }

    /**
     * Why a wrapper that adds no box at the captured viewports
     * ({@see BoxTreeWrapperEvidence::isTransparent()}) may add one at another
     * width, or its rules move the child, or null. Only a wrapper the child
     * does not share its box with, or an inline one, on which these
     * declarations do nothing, is read: a shared box is proven elsewhere.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param array<string, bool> $sharedRules
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function transparentFailure(array $wrapperRules, array $childRules, array $sharedRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): ?array
    {
        if (self::observedEverywhere($evidence, $wrapper, 'display', array('block')) && $evidence->renderedBoxes($wrapper) === $evidence->renderedBoxes($child)) return null;
        $declarations = array();
        foreach ($wrapperRules as $key => $entry) {
            if (isset($childRules[$key]) || isset($sharedRules[$key]) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            foreach ($entry['declarations'] as $property => $value) $declarations[] = array(strtolower((string) $property), (string) $value);
        }
        foreach (RestatedWrapperIdentity::provableInlineDeclarations($wrapper) ?? array() as $property => $value) $declarations[] = array(strtolower((string) $property), (string) $value);
        foreach ($declarations as [$property, $value]) {
            $value = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
            if ((in_array($property, self::SIZE_PROPERTIES, true) && ! in_array($value, array('auto', 'none'), true))
                || in_array($property, self::ITEM_PROPERTIES, true) || ('float' === $property && 'none' !== $value)
                || (1 === preg_match('/^(?:margin|padding|border(?!-(?:radius|collapse|spacing|color)))(?:-|$)/', $property) && 1 !== preg_match('/^(?:(?:0(?:px)?|none)\s*)+$/', $value))) {
                return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, 'transparent:' . $property);
            }
        }
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'transparent:parent');
        $displays = array(SourceDeclarations::parse(SourceDom::attr($parent, 'style')));
        foreach ($this->matched($parent, $this->session->sourceStyleResolutionState()->selectorMatchCache, array()) as $entry) {
            if ('' === self::withoutPseudoElement((string) $entry['selector'])[1]) $displays[] = $entry['declarations'];
        }
        foreach ($displays as $declared) {
            if (1 === preg_match('/flex|grid|table|contents|ruby|var\(/i', (string) ($declared['display'] ?? ''))) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'transparent:parent-display');
        }
        return null;
    }

    /**
     * Why a flex item around a box of a fixed size
     * ({@see BoxTreeWrapperEvidence::isRigidFlexItem()}) may be another size
     * than that box, or place it elsewhere than the line would, at some width
     * or in some state, or null:
     *
     * - the parent is a flex container unconditionally, aligns no baseline
     *   and does not reverse its lines;
     * - the wrapper only sets its margins, `align-self` and `order`; nothing
     *   sizes it, lets it grow or clips it, so its automatic minimum size is
     *   the child's margin box;
     * - the child has an absolute width and height unconditionally, and no
     *   rule gives it a relative size, a relative, auto or negative margin,
     *   or a flex item property, which only now would start to apply;
     * - an image in the child has no margin that could move the child.
     *
     * @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null
     */
    private function rigidFlexItemFailure(DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): ?array
    {
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement || ! $evidence->isRigidFlexItem($wrapper, $child)) return null;
        foreach (array(true, false) as $state) {
            $this->stateSatisfied = $state;
            $failure = $this->rigidFlexItemRulesFailure($parent, $wrapper, $child);
            if (null !== $failure) return $failure;
        }
        return null;
    }

    /** @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>}|null */
    private function rigidFlexItemRulesFailure(DOMElement $parent, DOMElement $wrapper, DOMElement $child): ?array
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $flex = false;
        foreach (self::boxDeclarations($this->matched($parent, $cache, array()), $parent) as [$property, $value, $order]) {
            if ('display' === $property) {
                if (! in_array($value, array('flex', 'inline-flex', 'none'), true)) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:parent-display');
                if ('none' !== $value && (-1 === $order || $this->isUnconditional($order))) $flex = true;
            }
            if ('all' === $property || 'writing-mode' === $property || str_contains($value, 'wrap-reverse')
                || (in_array($property, array('align-items', 'place-items', 'flex-flow', 'flex-wrap'), true) && 1 === preg_match('/baseline|var\(/', $value))) {
                return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:parent-' . $property);
            }
        }
        if (! $flex) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:parent-display');
        foreach (self::boxDeclarations($this->matched($wrapper, $cache, array()), $wrapper) as [$property, $value]) {
            $refused = in_array($property, self::SIZE_PROPERTIES, true) ? ! self::isInitialSize($value) : match (true) {
                'align-self' === $property => 1 === preg_match('/baseline|var\(/', $value),
                'order' === $property => false,
                in_array($property, self::ITEM_PROPERTIES, true), in_array($property, array('all', 'writing-mode', 'contain', 'content-visibility'), true) => true,
                'display' === $property => 'block' !== $value,
                'position' === $property => 'static' !== $value,
                'float' === $property => 'none' !== $value,
                str_starts_with($property, 'overflow') && ! str_starts_with($property, 'overflow-wrap') => 'visible' !== $value,
                default => 1 === preg_match('/^(?:padding|border(?!-(?:radius|collapse|spacing|color)))(?:-|$)/', $property) && 1 !== preg_match('/^(?:(?:0(?:px)?|none)\s*)+$/', $value),
            };
            if ($refused) return self::failure(self::WRAPPER_DECLARATION_UNRESTATABLE, 'flex_item:' . $property);
        }
        $sized = array();
        foreach (self::boxDeclarations($this->matched($child, $cache, array()), $child) as [$property, $value, $order]) {
            $absolute = 1 === preg_match('/^(?:\d*\.)?\d+(?:px|rem|em|pt)$/', $value);
            if (in_array($property, array('width', 'height'), true)) {
                if (! $absolute) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:' . $property);
                if (-1 === $order || $this->isUnconditional($order)) $sized[$property] = true;
                continue;
            }
            $refused = in_array($property, self::SIZE_PROPERTIES, true) ? ! self::isInitialSize($value) : match (true) {
                in_array($property, self::ITEM_PROPERTIES, true), in_array($property, array('all', 'writing-mode', 'contain', 'content-visibility'), true) => true,
                'display' === $property => ! in_array($value, array('block', 'flow-root', 'flex', 'grid'), true),
                'position' === $property => ! in_array($value, array('static', 'relative'), true),
                'float' === $property => 'none' !== $value,
                default => 1 === preg_match('/^(?:margin|padding)(?:-|$)/', $property) && 1 !== preg_match('/^(?:(?:\d*\.)?\d+(?:px|rem|em|pt)?\s*)+$/', $value),
            };
            if ($refused) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:' . $property);
        }
        if (2 !== count($sized)) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:child-size');
        foreach (SourceDom::descendantElements($child) as $image) {
            if ($image->parentNode !== $child) continue;
            foreach (self::boxDeclarations($this->matched($image, $cache, array()), $image) as [$property, $value]) {
                if ('all' === $property || (str_starts_with($property, 'margin') && 1 !== preg_match('/^(?:0(?:px)?\s*)+$/', $value))) return self::failure(self::CHILD_RELATIVE_TO_WRAPPER, 'flex_item:content-' . $property);
            }
        }
        return null;
    }

    /** @return array<string, string> A box shorthand's sides; any other declaration as itself. */
    private static function longhands(string $property, string $value): array
    {
        if (! in_array($property, array('margin', 'padding'), true)) return array($property => $value);
        $important = CssValueInspector::isImportant($value) ? '!important' : '';
        $parts = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($value));
        if (array() === $parts || count($parts) > 4) return array($property => $value);
        [$top, $right, $bottom, $left] = match (count($parts)) {
            1 => array($parts[0], $parts[0], $parts[0], $parts[0]),
            2 => array($parts[0], $parts[1], $parts[0], $parts[1]),
            3 => array($parts[0], $parts[1], $parts[2], $parts[1]),
            default => $parts,
        };
        return array($property . '-top' => $top . $important, $property . '-right' => $right . $important, $property . '-bottom' => $bottom . $important, $property . '-left' => $left . $important);
    }

    /** @return array<int, array<string, mixed>> */
    private function rulesByOrder(): array
    {
        if (null !== $this->rulesByOrder) return $this->rulesByOrder;
        $rules = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) $rules[(int) $rule['order']] = $rule;
        return $this->rulesByOrder = $rules;
    }

    /**
     * Whether another rule of the wrapper sets `$property` at every width and
     * in every state, and wins. Both land on the child, which declares
     * nothing of its own there, so the losing value still never applies.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $wrapperRules
     */
    private function isOverruled(string $property, string $value, array $entry, array $wrapperRules): bool
    {
        $shorthand = 1 === preg_match('/^(margin|padding)-/', $property, $match) ? $match[1] : $property;
        foreach ($wrapperRules as $other) {
            $declares = false;
            foreach ($other['declarations'] as $name => $_) {
                $name = strtolower((string) $name);
                if ($name === $property || $name === $shorthand) {
                    $declares = true;
                    break;
                }
            }
            if (! $declares) continue;
            if ($other === $entry || self::INLINE_RULE === $other['key']
                || ! self::isPlainSelector((string) $other['selector']) || ! $this->isUnconditional((int) $other['rule_order'])
                || isset($this->rulesByOrder()[(int) $other['rule_order']]['layer']) || isset($this->rulesByOrder()[(int) $entry['rule_order']]['layer'])) continue;
            foreach ($other['declarations'] as $name => $declared) {
                $name = strtolower((string) $name);
                if ($name !== $property && ! isset(self::longhands($name, (string) $declared)[$property])) continue;
                if (self::outranks(array('value' => (string) $declared, 'precedence' => $this->precedence($other), 'inline' => false), $this->precedence($entry), $value)) return true;
            }
        }
        return false;
    }

    /**
     * Whether the child, declared `static`, takes the wrapper's relative
     * position once its own declaration is excluded from it. Nothing but
     * `static` positions it, under any condition, or a `relative` on the very
     * box of the wrapper, so it was static or in the same place wherever the
     * wrapper was relative; no rule gives it an offset that moves it or a level
     * that would start to apply; and it holds what the wrapper held: either no box
     * is placed against the wrapper, whose offset the child then takes too, or
     * the child has the same padding box and is no grid, whose areas could place such a box instead. No rule
     * places one either, at a width or in a state the capture did not see.
     *
     * Records the exclusion for every child rule declaring the position.
     *
     * @param array<string, array<string, mixed>> $childRules
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function staticYieldsToRelative(array $childRules, array $competitors, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (! self::observedEverywhere($evidence, $wrapper, 'position', array('relative')) || ! self::observedEverywhere($evidence, $child, 'position', array('static'))) return false;
        $positions = $evidence->bordersAndPaddingAreZero($wrapper) ? array('static', 'relative') : array('static');
        foreach ($competitors as $other) {
            $property = strtolower($other['property']);
            if ('all' === $property) return false;
            if ('position' === $property && ($other['inline'] || ! in_array(self::plainValue($other['value']), $positions, true))) return false;
            if (1 === preg_match('/^(?:top|right|bottom|left|z-index|inset(?:-.+)?)$/', $property) && 'auto' !== self::plainValue($other['value'])
                && ('z-index' === $property || 1 !== preg_match(self::ZERO_INSET, self::plainValue($other['value'])))) return false;
        }
        if (! $evidence->positionContainsNothing($wrapper, $child) && ! $evidence->offsetTransfersTo($wrapper, $child)
            && ! ($evidence->positionTransfersTo($wrapper, $child) && self::observedEverywhere($evidence, $child, 'display', array('block', 'flow-root', 'flex')))) return false;
        if ($this->mayPlaceAbsoluteBoxes($child, $evidence)) return false;
        $selectors = array();
        foreach ($childRules as $entry) {
            if (! isset($entry['declarations']['position']) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            if (! self::isPlainSelector((string) $entry['selector'])) return false;
            $selectors[] = (string) $entry['selector'];
        }
        foreach ($selectors as $selector) $this->exclusions[$selector]['position'] = true;
        return array() !== $selectors;
    }

    /**
     * Whether the child's `width: 100%` or `height: 100%` can be excluded
     * from it, because the child is as large without it: the wrapper's own
     * size, or the one its parent's layout gave the wrapper, lands on the
     * child in its place.
     *
     * The child is a block-level box on the wrapper's own box, with no other
     * size on the axis and no margin along it, under any condition, so it
     * filled the wrapper at every width. A ratio would size it from the
     * other axis instead, and an element the browser sizes itself, like a
     * button or an image, does not fill what it is given.
     *
     * Records the exclusion for every child rule declaring the size.
     *
     * @param 'width'|'height' $size
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param array<string, bool> $sharedRules
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function fullSizeYields(string $size, array $wrapperRules, array $childRules, array $sharedRules, array $competitors, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        // A picture sizes itself where nothing else does: the wrapper has to, on every device.
        if ((in_array(strtolower($child->tagName), self::SELF_SIZED_TAGS, true) && ('img' !== strtolower($child->tagName) || ! $this->hasSizeOnEveryDevice($size, $wrapperRules, $wrapper))) || ! $evidence->sharesBorderBox($wrapper, $child)
            || ! $evidence->bordersAndPaddingAreZero($wrapper) || ! $evidence->sizeTransfersTo($child)) return false;
        $sizes = array_filter($this->declared($wrapper, $size), static fn (array $declared): bool => ! self::isInitialSize($declared[0]));
        if (array() === $sizes) return false;
        $allowed = array('display' => array('block', 'flow-root', 'flex', 'grid'), 'position' => array('static', 'relative'), 'float' => array('none'));
        foreach ($allowed as $property => $values) {
            if (! self::observedEverywhere($evidence, $child, $property, $values)) return false;
        }
        $allowed['display'][] = 'none';
        $margins = 'width' === $size ? '(?:left|right|inline(?:-start|-end)?)' : '(?:top|bottom|block(?:-start|-end)?)';
        foreach ($competitors as $other) {
            $property = strtolower($other['property']);
            $value = self::plainValue($other['value']);
            if (in_array($property, array('all', 'inline-size', 'block-size', 'aspect-ratio'), true)
                || ($size === $property && ($other['inline'] || '100%' !== $value))
                || (isset($allowed[$property]) && ! in_array($value, $allowed[$property], true))
                || (1 === preg_match('/^margin(?:-' . $margins . ')?$/', $property) && 1 !== preg_match('/^(?:0(?:px)?\s*){1,4}$/', $value))) return false;
        }
        $selectors = array();
        foreach ($childRules as $key => $entry) {
            if (! isset($entry['declarations'][$size]) || isset($wrapperRules[$key]) || isset($sharedRules[$key]) || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) continue;
            if (! self::isPlainSelector((string) $entry['selector'])) return false;
            $selectors[] = (string) $entry['selector'];
        }
        foreach ($selectors as $selector) $this->exclusions[$selector][$size] = true;
        return array() !== $selectors;
    }

    /**
     * Whether a box declaration the child does not contest lands on the child without changing what it renders.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function restatesOnChild(string $property, string $value, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence, array $competitors): bool
    {
        // The evidence already proved the wrapper's float layout-neutral: it
        // fills its parent's content box, as the child fills it.
        // A child that is already relative already holds every containing block below it.
        if ('position' === $property && 'relative' === $value) return $evidence->positionContainsNothing($wrapper, $child) || self::observedEverywhere($evidence, $child, 'position', array('relative')) || $this->offsetMovesTo($wrapper, $child, $evidence);
        // A zero offset moves nothing in the flow, unless it beats an offset
        // some rule of the child, one it shares with the wrapper included, sets.
        if (in_array($property, self::INSET_PROPERTIES, true) && 1 === preg_match(self::ZERO_INSET, $value)) {
            if (! self::observedEverywhere($evidence, $child, 'position', array('static', 'relative'))
                || array() !== array_diff(array_column($this->declared($child, 'position'), 0), array('static', 'relative'))) return false;
            foreach (self::INSET_PROPERTIES as $inset) {
                foreach ($this->declared($child, $inset) as [$declared]) {
                    if ('auto' !== $declared && 1 !== preg_match(self::ZERO_INSET, $declared)) return false;
                }
            }
            return true;
        }
        // Any other offset moves with the relative position it shifts, onto a
        // child no rule positions or offsets itself, at any width.
        if (in_array($property, self::INSET_PROPERTIES, true) && 'auto' !== $value && 1 === preg_match(self::PLAIN_OFFSET, $value)) {
            if (! $this->offsetMovesTo($wrapper, $child, $evidence)
                || array() !== array_diff(array_column($this->declared($child, 'position'), 0), array('static', 'relative'))) return false;
            foreach (self::INSET_PROPERTIES as $inset) {
                if (array() !== array_diff(array_column($this->declared($child, $inset), 0), array('auto'))) return false;
            }
            return true;
        }
        // A stacking order moves with the relative position it orders, onto a
        // child no rule positions or orders itself, at any width. Nothing below
        // may have a negative order: it is painted under the child's background
        // while the wrapper orders it, and over it once the child does.
        if ('z-index' === $property && 1 === preg_match('/^-?\d+$/', $value)) {
            return $evidence->positionTransfersTo($wrapper, $child) && ! $this->mayOrderBelow($child)
                && array() === array_diff(array_column($this->declared($child, 'position'), 0), array('static', 'relative'))
                && array() === array_diff(array_column($this->declared($child, 'z-index'), 0), array('auto'));
        }
        // A view transition captures the box it names, which the child shares.
        if ('view-transition-name' === $property) return $evidence->clipTransfersTo($wrapper, $child);
        // A plain colour behind a child that paints nothing itself fills the same box.
        if (in_array($property, array('background', 'background-color'), true) && 1 !== preg_match('/url\(|gradient\(|image/i', $value) && $evidence->backgroundColorTransfersTo($wrapper, $child)) return true;
        // The origin of a transform nothing makes: neither the evidence nor
        // any rule of the child, in any state, transforms or animates it.
        if ('transform-origin' === CssPropertyName::unprefixed($property)) {
            return self::observedEverywhere($evidence, $child, 'transform', array('none')) && self::observedEverywhere($evidence, $child, 'animation-name', array('none'))
                && array() === preg_grep('/^(?:-[a-z]+-)?(?:all|transform|rotate|scale|translate|offset|animation|transition)(?:-|$)/i', array_column($competitors, 'property'));
        }
        // Where a background image would sit, on a child that paints none and
        // that no rule of its own, in any state, gives one.
        if (1 === preg_match('/^background-(?:position(?:-[xy])?|repeat(?:-[xy])?|size|attachment|origin)$/', $property)) {
            return self::observedEverywhere($evidence, $child, 'background-image', array('none'))
                && array() === preg_grep('/^(?:-[a-z]+-)?background(?:-image)?$/i', array_column($competitors, 'property'));
        }
        // No line is the initial value, which only an element the browser
        // itself underlines or strikes does not already have.
        if (in_array($property, array('text-decoration', 'text-decoration-line'), true) && 'none' === $value) {
            return ! in_array(strtolower($child->tagName), array('a', 'abbr', 'acronym', 'del', 'ins', 's', 'strike', 'u'), true);
        }
        // How the content is selected and which touch gestures it takes: the
        // child holds all of that content on the wrapper's own box, so the
        // same text and the same touches are concerned.
        if (in_array(CssPropertyName::unprefixed($property), array('user-select', 'touch-action'), true)) {
            return $evidence->renderedBoxes($wrapper) === $evidence->renderedBoxes($child)
                && array() === array_filter($competitors, static fn (array $other): bool => in_array(CssPropertyName::unprefixed(strtolower($other['property'])), array('all', CssPropertyName::unprefixed($property)), true));
        }
        if ('transition' === $property) return $this->transitionRestatesOnChild($value, $child, $evidence, $competitors);
        // A child that clears had no float to clear inside the wrapper; floated
        // itself, it would clear the ones beside it.
        if ('float' === $property) return null !== $evidence->usedValues($wrapper, 'float')
            && ('none' === $value || array() === array_diff(array_column($this->declared($child, 'clear'), 0), array('none')));
        // Floats are cleared from the same edge by the child that starts there.
        if ('clear' === $property && $evidence->bordersAndPaddingAreZero($wrapper) && self::observedEverywhere($evidence, $child, 'margin-top', array('0px'))
            && self::observedEverywhere($evidence, $child, 'float', array('none')) && self::observedEverywhere($evidence, $child, 'display', array('block', 'flow-root', 'flex', 'grid'))) return true;
        if ('opacity' === $property) return self::observedEverywhere($evidence, $child, 'opacity', array('1', '1.0'));
        // A clip on a box the child shares clips what the wrapper clipped;
        // the radii that round it round it alike (#8270).
        if (in_array($property, array('overflow', 'overflow-x', 'overflow-y'), true) && 1 === preg_match('/^clip(?:\s+clip)?$/', $value)) return $evidence->clipTransfersTo($wrapper, $child);
        if (1 === preg_match('/^border(?:-(?:top|bottom)-(?:left|right))?-radius$/', $property)) {
            return $evidence->clipTransfersTo($wrapper, $child)
                && ((self::observedEverywhere($evidence, $wrapper, 'overflow-x', array('clip')) && self::observedEverywhere($evidence, $wrapper, 'overflow-y', array('clip')))
                    || (self::observedEverywhere($evidence, $child, 'background-color', array('transparent', 'rgba(0,0,0,0)')) && self::observedEverywhere($evidence, $child, 'background-image', array('none'))));
        }
        // An animation and the view timeline it may track act on their own
        // element's box, which the geometry proof showed the child shares,
        // and paint the subtree the wrapper's paint-free box only enclosed.
        // A child running no animation of its own has none to be replaced.
        if (1 === preg_match('/^(?:animation(?:-[a-z]+)*|view-timeline(?:-[a-z]+)?)$/', $property)) return self::observedEverywhere($evidence, $child, 'animation-name', array('none'));
        if (in_array($property, self::SIZE_PROPERTIES, true)) return $evidence->sizeTransfersTo($child);
        if ('contain' === $property && 'style' === $value) return $this->styleContainmentTransfers($wrapper, $child, $competitors, $evidence);
        // Without padding or border the content and border boxes coincide:
        // either sizing resolves to the same box. A box below the child that
        // inherits the new value must be unaffected too.
        if ('box-sizing' === $property) return self::observedEverywhere($evidence, $child, 'box-sizing', array($value))
            || ($evidence->bordersAndPaddingAreZero($child) && ($evidence->boxSizingChangeIsInert($child, $value) || (! $this->boxSizingMayBeInherited($child) && $this->staysWithoutInset($child))));
        if (1 === preg_match('/^margin(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?$/', $property)) return true;
        if (in_array($property, self::ITEM_PROPERTIES, true)) return true;
        // Hiding the wrapper hides the child, which no rule of its own shows.
        if ('display' === $property && 'none' === $value) return true;
        if ('display' === $property) return 'block' === $value && self::observedEverywhere($evidence, $child, 'display', array('block'));
        if (in_array($property, self::CONTAINER_PROPERTIES, true)) return self::observedEverywhere($evidence, $child, 'display', array('block', 'flow-root'));
        if (1 === preg_match('/^padding(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?$/', $property)) return 1 === preg_match('/^(?:0(?:px)?\s*){1,4}$/', $value) || $evidence->insetTransfersTo($wrapper, $child);
        if (1 === preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-(?:width|style))?$/', $property) && 1 === preg_match('/^(?:(?:0(?:px)?|none)\s*)+$/', $value)) return true;
        if (in_array($value, self::NEUTRAL_VALUES[$property] ?? array(), true)) return true;
        // A keyword the child already uses at every viewport restates nothing.
        return 1 === preg_match('/^[a-z]+(?:-[a-z]+)*$/', $value) && ! in_array($value, array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)
            && self::observedEverywhere($evidence, $child, $property, array($value));
    }

    /**
     * Whether a transition lands on the child without animating anything new.
     * It names its properties (`all` would reach every one of the child's),
     * none of them inherited or custom, which boxes below the wrapper would
     * have followed; and no rule of the child, in any state, sets one of
     * them, so on the child only the wrapper's own rules could change it.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function transitionRestatesOnChild(string $value, DOMElement $child, BoxTreeWrapperEvidence $evidence, array $competitors): bool
    {
        if ('none' === $value) return true;
        // The child takes the wrapper's place among the wrapper's siblings.
        if ($this->session->authorStyleAnalysis()->neighboursMayBeRead($child)) return false;
        if (! self::observedEverywhere($evidence, $child, 'animation-name', array('none'))) return false;
        foreach (CssValueSplitter::splitTopLevel($value, array(',')) as $layer) {
            $names = array_values(array_filter(CssValueSplitter::splitTopLevelWhitespace(trim($layer)), static fn (string $part): bool => 1 === preg_match('/^-?[a-z][a-z-]*$/i', $part)
                && 1 !== preg_match('/^(?:linear|ease|ease-in|ease-out|ease-in-out|step-start|step-end|normal|allow-discrete)$/i', $part)));
            if (1 !== count($names)) return false;
            $name = strtolower($names[0]);
            if (in_array($name, array('all', 'none', 'inherit', 'initial', 'unset', 'revert', 'revert-layer'), true) || $this->isInherited($name)) return false;
            foreach ($competitors as $other) {
                $property = strtolower($other['property']);
                if ('all' === $property || self::covers($property, $name) || self::covers($name, $property)) return false;
            }
        }
        return true;
    }

    /**
     * Whether a wrapper's uncontested `container-type` lands on the child
     * without changing what any box renders. `normal`, the initial value,
     * makes no size container, and the child, declaring none, computes it
     * already. `inline-size` makes the child the query container in the
     * wrapper's place, which holds when:
     *
     * - the evidence shows the containment acting on the child as it acted
     *   on the wrapper, with the same content box
     *   ({@see BoxTreeWrapperEvidence::inlineSizeContainmentTransfers()}):
     *   every size query and container unit below the child reads the same
     *   width;
     * - the child's inline size does not come from its content (`min-content`,
     *   `max-content`, `fit-content`), which containment ignores, and the
     *   child keeps the wrapper's writing mode, so its inline axis is the
     *   wrapper's;
     * - the child declares no `container-name`, which would make it the
     *   target of a named size query that passed it by;
     * - nothing on the child reads a container: no declaration it takes uses
     *   a container unit, and each rule matching it inside an `@container`
     *   block decides nothing ({@see self::queriedRuleIsInvariant()}). Those
     *   read the wrapper; a container never queries itself, so after the
     *   fold they would read the wrapper's ancestors.
     *
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function containerTypeRestatesOnChild(string $value, DOMElement $wrapper, DOMElement $child, array $wrapperRules, array $childRules, array $competitors, BoxTreeWrapperEvidence $evidence): bool
    {
        if ('normal' === $value) return true;
        if ('inline-size' !== $value || ! $evidence->inlineSizeContainmentTransfers($wrapper, $child)) return false;
        $queried = $this->containerQueriedRuleOrders();
        $declarations = array();
        foreach ($childRules as $entry) {
            if (isset($queried[(int) ($entry['rule_order'] ?? -1)]) && ! $this->queriedRuleIsInvariant($entry, $wrapperRules, $childRules, $wrapper, $child, $evidence)) return false;
            foreach ($entry['declarations'] as $property => $declared) $declarations[] = array((string) $property, (string) $declared);
        }
        foreach ($competitors as $other) $declarations[] = array($other['property'], $other['value']);
        foreach ($declarations as [$property, $declared]) {
            $property = strtolower($property);
            if (in_array($property, array('writing-mode', 'container-name', 'all'), true) || 1 === preg_match('/\d(?:cq[whib]|cqmin|cqmax)\b/i', $declared)
                || (1 === preg_match('/^(?:(?:min|max)-)?(?:width|inline-size)$/', $property) && 1 === preg_match('/\b(?:min|max|fit)-content\b/i', $declared))) return false;
        }
        return true;
    }

    /**
     * Whether a rule matching the child inside an `@container` block yields
     * the same child whether its query holds or not, so it does not matter
     * which container the query reads once the child is the container
     * itself. Every condition is an unnamed size query (no `style()` or
     * `scroll-state()`, which read other containers), the rule styles the
     * element and not a generated box, and at every captured viewport each
     * declaration either equals what the child's cascade without any
     * `@container` rule declares (the wrapper's rules, which then match the
     * child, included), or sets `clear` on a child whose parent lays it out
     * as a flex or grid item, where `clear` does not apply. A logical box
     * property refuses: the cascade is read by physical side.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $wrapperRules
     * @param array<string, array<string, mixed>> $childRules
     */
    private function queriedRuleIsInvariant(array $entry, array $wrapperRules, array $childRules, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (null === $this->styleResolver || '' !== self::withoutPseudoElement((string) $entry['selector'])[1]) return false;
        $rule = $this->rulesByOrder()[(int) ($entry['rule_order'] ?? -1)] ?? null;
        if (null === $rule) return false;
        foreach ($rule['conditions'] ?? array() as $condition) {
            $condition = trim((string) $condition);
            if (1 === preg_match('/^@container\b/i', $condition) && (1 !== preg_match('/^@container\s*(?:not\s*)?\(/i', $condition) || 1 === preg_match('/\b(?:style|scroll-state)\s*\(/i', $condition))) return false;
        }
        $widths = $evidence->viewportWidths();
        if (null === $widths) return false;
        $parent = $wrapper->parentNode;
        $parentDisplay = $parent instanceof DOMElement ? $evidence->usedValues($parent, 'display') : null;
        $rules = $childRules + array_filter($wrapperRules, static fn (array $other): bool => '' === self::withoutPseudoElement((string) $other['selector'])[1]);
        foreach ($entry['declarations'] as $name => $declared) {
            foreach (self::longhands(strtolower((string) $name), (string) $declared) as $property => $value) {
                if (1 === preg_match('/-(?:inline|block)(?:-|$)/', $property)) return false;
                foreach ($widths as $viewport => $width) {
                    $resolve = fn (string $text): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($this->styleResolver->customProperties->resolveAtViewport($text, $child, $width)));
                    $base = $this->cascadedValue($property, $child, $rules, $width, false);
                    if (null !== $base && '' !== $base && $resolve($base) === $resolve($value) && '' !== $resolve($value)) continue;
                    if ('clear' === $property && in_array($parentDisplay[$viewport] ?? '', array('flex', 'inline-flex', 'grid', 'inline-grid'), true)) continue;
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The orders of author rules inside an `@container` block.
     *
     * @return array<int, true>
     */
    private function containerQueriedRuleOrders(): array
    {
        if (null !== $this->containerQueriedRuleOrders) return $this->containerQueriedRuleOrders;
        $orders = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            foreach ($rule['conditions'] ?? array() as $condition) {
                if (1 === preg_match('/^@container\b/i', trim((string) $condition))) $orders[(int) $rule['order']] = true;
            }
        }
        return $this->containerQueriedRuleOrders = $orders;
    }

    /**
     * Whether `contain: style` on the child scopes what it scoped on the
     * wrapper: the counters and quotes changed inside it. Containment never
     * covers the element's own counter changes, so an increment or set the
     * child makes would escape. A counter the child resets is new, and
     * reaches only the child, its following siblings and their descendants:
     * it stays put when the wrapper has no following sibling, element or
     * generated. A list item increments, and a list resets, the `list-item`
     * counter without declaring it.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private function styleContainmentTransfers(DOMElement $wrapper, DOMElement $child, array $competitors, BoxTreeWrapperEvidence $evidence): bool
    {
        $counters = array_filter(array_column($competitors, 'property'), static fn (string $property): bool => str_starts_with(strtolower($property), 'counter-'));
        $display = $evidence->usedValues($child, 'display');
        $tag = strtolower($child->tagName);
        if ('li' === $tag || null === $display || array() !== preg_grep('/list-item/', $display)) return false;
        if (array() === $counters && ! in_array($tag, array('ol', 'ul', 'menu', 'dir'), true)) return true;
        foreach ($counters as $property) {
            if ('counter-reset' !== strtolower($property)) return false;
        }
        for ($sibling = $wrapper->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling) {
            if ($sibling instanceof DOMElement) return false;
        }
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement) return false;
        foreach ($this->matched($parent, new CssSelectorMatchCache(), array()) as $entry) {
            if ('after' === strtolower(ltrim(self::withoutPseudoElement((string) $entry['selector'])[1], ':'))) return false;
        }
        return true;
    }

    /** Whether the property sets part of a border other than its radii. */
    private static function isBorderProperty(string $property): bool
    {
        return 1 === preg_match('/^border(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:width|style|color))?$/', $property);
    }

    /**
     * Whether a wrapper border declaration lands on the child without
     * giving it a border: neither has one at any captured viewport, and the
     * child declares no border of its own, so the child resolves the same
     * border declarations, reading the same custom properties, that left
     * the wrapper without one.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private static function borderRestatesOnChild(string $value, DOMElement $wrapper, DOMElement $child, array $competitors, BoxTreeWrapperEvidence $evidence): bool
    {
        preg_match_all('/var\(\s*(--[\w-]+)/i', $value, $references);
        $referenced = array_map('strtolower', $references[1]);
        foreach ($competitors as $other) {
            $name = strtolower($other['property']);
            if (self::isBorderProperty($name) || in_array($name, $referenced, true)) return false;
        }
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            foreach (array($wrapper, $child) as $element) {
                foreach ($evidence->usedValues($element, 'border-' . $side) ?? array('' => '') as $used) {
                    if (1 !== preg_match('/^(?:0(?:px)?\s|.*\b(?:none|hidden)\b)/', $used)) return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether every declaration the child makes of what `$property` sets is
     * `$property` itself at the same value: whichever wins, the child takes
     * this value. A size sizes the box the geometry proof showed wrapper and
     * child share, and a position is proven on the child whether contested or
     * not ({@see self::restatesOnChild()}) while the wrapper insets nothing,
     * since its padding would widen the box the child places things in; any other property must also have
     * agreeing captured used values. Then the declaration restates as if
     * uncontested.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function declaresSameValue(string $property, string $value, array $overlapping): bool
    {
        foreach ($overlapping as $other) {
            if (strtolower($other['property']) !== $property || self::plainValue($other['value']) !== self::plainValue($value)
                // The child's own style attribute is carried as a rule that wins like the wrapper's.
                || (! $other['inline'] && CssValueInspector::isImportant($other['value']) !== CssValueInspector::isImportant($value))) return false;
        }
        return true;
    }

    /**
     * Whether a rule a descendant gains under the fold only declares what
     * that descendant already uses: inherited properties set to keywords
     * equal to its captured used value at every viewport. Winning or losing
     * the cascade, it leaves the descendant, and what it passes down, as is.
     * Line-relative alignment (`vertical-align: top` or `bottom`) also
     * qualifies where the evidence shows baseline alignment already spans
     * the line box.
     *
     * @param array<string, mixed> $entry
     */
    private function restatesUsedValues(array $entry, DOMElement $node, BoxTreeWrapperEvidence $evidence): bool
    {
        if ('' !== self::withoutPseudoElement((string) $entry['selector'])[1] || array() === $entry['declarations']) return false;
        foreach ($entry['declarations'] as $property => $value) {
            $property = strtolower((string) $property);
            $value = CssValueInspector::comparable(CssValueInspector::withoutImportant((string) $value));
            if ('vertical-align' === $property && in_array($value, array('top', 'bottom'), true) && $evidence->lineAlignmentIsInert($node)) continue;
            if (str_starts_with($property, '--') || ! $this->isInherited($property) || 1 !== preg_match('/^[a-z]+(?:-[a-z]+)*$/', $value)
                || in_array($value, array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)
                || ! self::observedEverywhere($evidence, $node, $property, array($value))) return false;
        }
        return true;
    }

    /**
     * The wrapper's captured used value for a declaration reading custom
     * properties, when that declaration resolves to the same value on the
     * child after the fold: the child then takes every rule the wrapper
     * took and inherits from the wrapper's parent, so the references
     * resolve alike unless the child declares one of them itself. Null when
     * the child declares a referenced property, or the wrapper's used value
     * is missing or differs between viewports.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private static function substitutedUsedValue(string $property, string $value, DOMElement $wrapper, array $competitors, BoxTreeWrapperEvidence $evidence): ?string
    {
        if (! preg_match_all('/var\(\s*(--[\w-]+)/i', $value, $references)) return null;
        $referenced = array_map('strtolower', $references[1]);
        foreach ($competitors as $other) {
            if (in_array(strtolower($other['property']), $referenced, true)) return null;
        }
        $used = $evidence->usedValues($wrapper, $property);
        if (null === $used || array() === $used || 1 !== count(array_unique($used))) return null;
        return (string) reset($used);
    }

    /**
     * Whether the wrapper declares a zero margin or padding that changes
     * nothing on the child: every declaration the child makes of it is zero
     * too, or is padding that wins, and where the child makes none its tag
     * has none by default. Padding of the child that always applies and wins
     * is enough: whatever loses to the zero already lost to it.
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function zeroSpacingChangesNothing(string $property, string $value, array $precedence, array $overlapping, DOMElement $child): bool
    {
        $zero = static fn (string $value): bool => 1 === preg_match('/^(?:[+-]?0(?:px)?(?:\s+|$))+$/', self::plainValue($value));
        if (1 !== preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', $property) || ! $zero($value)
            || ! in_array(strtolower($child->tagName), array('div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav'), true)) return false;
        foreach ($overlapping as $other) {
            if (($other['always'] ?? false) && str_starts_with($property, 'padding') && self::covers($other['property'], $property) && self::outranks($other, $precedence, $value)) return true;
        }
        foreach ($overlapping as $other) {
            if (! $zero($other['value']) && ! (str_starts_with($property, 'padding') && self::outranks($other, $precedence, $value))) return false;
        }
        return true;
    }

    /**
     * Whether the wrapper's padding, which the child takes, wins over every
     * padding the child declares, each of them zero: a reset (`h1{padding:0}`).
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function paddingBeatsZero(string $property, string $value, array $precedence, array $overlapping): bool
    {
        if (1 !== preg_match('/^padding(?:-(?:top|right|bottom|left))?$/', $property)) return false;
        foreach ($overlapping as $other) {
            if (1 !== preg_match('/^(?:0(?:px)?(?:\s+|$))+$/', self::plainValue($other['value'])) || self::outranks($other, $precedence, $value)) return false;
        }
        return true;
    }

    /**
     * Whether a wrapper `margin` is zero on every side the child sets, each
     * by a declaration that wins: those sides keep the child's margin, to
     * which the wrapper added nothing, and the others take the wrapper's.
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function yieldsZeroSides(string $property, string $value, array $precedence, array $overlapping): bool
    {
        $values = preg_split('/\s+/', self::plainValue($value)) ?: array();
        if ('margin' !== $property || count($values) > 4) return false;
        $sides = array('top' => $values[0], 'right' => $values[1] ?? $values[0], 'bottom' => $values[2] ?? $values[0], 'left' => $values[3] ?? $values[1] ?? $values[0]);
        foreach ($overlapping as $other) {
            if (1 !== preg_match('/^margin-(top|right|bottom|left)$/', strtolower($other['property']), $side)
                || 1 !== preg_match('/^0(?:px)?$/', $sides[$side[1]]) || ! self::outranks($other, $precedence, $value)) return false;
        }
        return true;
    }

    /**
     * Whether a wrapper margin wins over every margin the child declares
     * itself, and the child uses no margin on the sides it sets: the child
     * sat on the wrapper's content edge, and after the fold it takes the
     * wrapper's margin in its place.
     *
     * @param array{0: int, 1: int} $precedence
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function overridesZeroMargin(string $property, string $value, array $precedence, array $overlapping, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        if (1 !== preg_match('/^margin(?:-(top|right|bottom|left))?$/', $property, $side)) return false;
        foreach ($overlapping as $other) {
            if (1 !== preg_match('/^margin(?:-(?:top|right|bottom|left))?$/', strtolower($other['property'])) || self::outranks($other, $precedence, $value)) return false;
        }
        foreach (isset($side[1]) ? array($side[1]) : array('top', 'right', 'bottom', 'left') as $name) {
            if (! self::observedEverywhere($evidence, $child, 'margin-' . $name, array('0px'))) return false;
        }
        return true;
    }

    /**
     * Whether the child ends with the value it uses for the property a
     * wrapper declaration and a child declaration both set, whichever wins
     * after the fold. The child's own declaration yields what it yielded;
     * the wrapper's yields what it yields on the wrapper, which reads the
     * same custom properties and font size there as on the child. So the
     * captured used values must agree between wrapper and child at every
     * viewport, and the child must not declare what the value reads.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $competitors
     */
    private static function inheritedOutcomeAgrees(string $property, string $other, string $value, DOMElement $wrapper, DOMElement $child, array $competitors, BoxTreeWrapperEvidence $evidence): bool
    {
        $longhand = self::covers($property, $other) ? $other : $property;
        if (preg_match_all('/var\(\s*(--[\w-]+)/i', $value, $references)) {
            foreach ($competitors as $competitor) {
                if (in_array(strtolower($competitor['property']), array_map('strtolower', $references[1]), true)) return false;
            }
        }
        // A font-relative length resolves against the font size, which must agree too.
        $relative = 1 === preg_match('/\d(?:em|ex|ch|lh|cap|ic|%)\b|\d%/i', $value);
        // The `font` shorthand has no used value of its own: its captured
        // longhands must agree instead.
        $longhands = 'font' === $longhand ? self::FONT_LONGHANDS : array($longhand);
        foreach ($longhands as $captured) {
            if (! self::usedValuesAgree($captured, $wrapper, $child, $evidence)) return false;
        }
        if ($relative && ! self::usedValuesAgree('font-size', $wrapper, $child, $evidence)) return false;
        // A line height can inherit as a factor of each descendant's own
        // font size: only descendants sized as the child see the same value.
        if (in_array('line-height', $longhands, true)) {
            foreach (SourceDom::descendantElements($child) as $descendant) {
                if (! self::usedValuesAgree('font-size', $child, $descendant, $evidence)) return false;
            }
        }
        return true;
    }

    /**
     * Whether the folded child computes the `box-sizing` it used before,
     * whichever of the wrapper's declaration and the child's own wins on it.
     * A keyword yields itself; `inherit` now reads the wrapper's parent;
     * `initial` and `unset` yield `content-box`. Each candidate must match the
     * child's captured value at every viewport. The selector proof already
     * kept every descendant's matched rules, so a descendant whose
     * `box-sizing` resolves through `inherit` from the child resolves alike.
     * Anything else, such as `var()` or `revert`, refuses.
     *
     * @param list<array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool}> $overlapping
     */
    private static function boxSizingOutcomeAgrees(string $value, array $overlapping, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        $used = $evidence->usedValues($child, 'box-sizing');
        if (null === $used || array() === $used) return false;
        $parent = $wrapper->parentNode;
        $inherited = $parent instanceof DOMElement ? $evidence->usedValues($parent, 'box-sizing') : null;
        foreach (array_merge(array($value), array_column($overlapping, 'value')) as $candidate) {
            $candidate = self::plainValue($candidate);
            if (in_array($candidate, array('initial', 'unset'), true)) $candidate = 'content-box';
            foreach ($used as $viewport => $computed) {
                $outcome = 'inherit' === $candidate ? ($inherited[$viewport] ?? null) : $candidate;
                if (! in_array($outcome, array('content-box', 'border-box'), true) || $outcome !== $computed) return false;
            }
        }
        return true;
    }

    /** Whether wrapper and child both have the same captured used value of `$property` at every viewport. */
    private static function usedValuesAgree(string $property, DOMElement $wrapper, DOMElement $child, BoxTreeWrapperEvidence $evidence): bool
    {
        $used = $evidence->usedValues($child, $property);
        return null !== $used && array() !== $used && $used === $evidence->usedValues($wrapper, $property);
    }

    /** Whether an inherited property's value takes the parent's: `inherit`, or a keyword that does so for inherited properties. */
    private static function defersToParent(string $value): bool
    {
        return in_array(self::plainValue($value), array('inherit', 'unset'), true);
    }

    private static function plainValue(string $value): string
    {
        return CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
    }

    /** @param list<string> $values */
    private static function observedEverywhere(BoxTreeWrapperEvidence $evidence, DOMElement $element, string $property, array $values): bool
    {
        $observed = $evidence->usedValues($element, $property);
        if (null === $observed || array() === $observed) return false;
        foreach ($observed as $value) {
            if (! in_array($value, $values, true)) return false;
        }
        return true;
    }

    /**
     * Whether declaring `$a` sets `$b`: the same property, or a shorthand
     * that includes it. A vendor-prefixed name sets what its standard
     * property sets.
     */
    private static function covers(string $a, string $b): bool
    {
        $a = CssPropertyName::unprefixed($a);
        $b = CssPropertyName::unprefixed($b);
        // `flex` sets an item's growth, not the container properties sharing its prefix.
        if ('flex' === $a && in_array($b, array('flex-direction', 'flex-wrap', 'flex-flow'), true)) return false;
        // `border` leaves the corner radii alone.
        if ('border' === $a && 1 === preg_match('/^border-(?:[a-z]+-){0,2}radius$/', $b)) return false;
        if ($a === $b || str_starts_with($b, $a . '-')) return true;
        return match ($a) {
            'font' => 'line-height' === $b,
            'inset' => in_array($b, array('top', 'right', 'bottom', 'left'), true),
            'gap' => in_array($b, array('row-gap', 'column-gap'), true),
            'flex-flow' => in_array($b, array('flex-direction', 'flex-wrap'), true),
            'white-space' => in_array($b, array('white-space-collapse', 'text-wrap', 'text-wrap-mode'), true),
            'text-wrap' => in_array($b, array('text-wrap-mode', 'text-wrap-style'), true),
            'all' => true,
            default => false,
        };
    }

    /**
     * @param array{property: string, value: string, precedence: array{0: int, 1: int}, inline: bool} $other
     * @param array{0: int, 1: int} $precedence
     */
    private static function outranks(array $other, array $precedence, string $value): bool
    {
        $otherImportant = CssValueInspector::isImportant($other['value']);
        $important = CssValueInspector::isImportant($value);
        if ($otherImportant !== $important) return $otherImportant;
        if ($other['inline']) return true;
        return $other['precedence'] > $precedence;
    }

    /**
     * The key of the entry in `$rules` that is another selector of `$entry`'s
     * own rule (`div, p { … }` matching a `div` wrapper and its `p` child)
     * at the same specificity, with neither selector naming a pseudo-element
     * or a dynamic state: the same declarations, cascading at the same
     * precedence. Null when there is none.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $rules
     */
    private function sameRuleArm(array $entry, array $rules): ?string
    {
        $order = (int) $entry['rule_order'];
        $precedence = null;
        foreach ($rules as $key => $other) {
            // One rule's selectors share its order: the rest need no reading.
            if ((int) $other['rule_order'] !== $order || $other['key'] === $entry['key']) continue;
            if (null === $precedence) {
                if (! self::isPlainSelector((string) $entry['selector'])) return null;
                $precedence = $this->precedence($entry);
            }
            if ($this->precedence($other) !== $precedence) continue;
            if (($other['source_hash'] ?? '') !== ($entry['source_hash'] ?? '') || ! self::isPlainSelector((string) $other['selector'])) continue;
            return (string) $key;
        }
        return null;
    }

    /**
     * Whether the selector's subject is `a` and nothing else, in any state.
     * The projection matches it through the class naming a block's source
     * tag, which the fold moves onto the child; the child takes the wrapper's
     * place, so the compounds before the subject still match.
     */
    private static function namesOnlyLinkType(string $selector): bool
    {
        [$host, $pseudo] = self::withoutPseudoElement($selector);
        return '' === $pseudo && 1 === preg_match('/(?:^|[\s>+~])(?:a|:(?:where|is)\(\s*a\s*\))$/iD', trim((string) preg_replace(self::statePattern(), '', $host)));
    }

    private static function isPlainSelector(string $selector): bool
    {
        return '' === self::withoutPseudoElement($selector)[1] && 1 !== preg_match(self::statePattern(), $selector);
    }

    /** @param array<string, mixed> $entry @return array{0: int, 1: int} */
    private function precedence(array $entry): array
    {
        return $this->precedences[(string) $entry['key']] ??= array(CssSelectorMatcher::specificity($entry['parsed'] ?? array()), (int) $entry['rule_order']);
    }

    /** @var array<string, array{0: mixed, 1: int}> {@see self::precedence()} by selector key. */
    private array $precedences = array();

    /**
     * The selector with the compound naming a moved token merged into the
     * compound after it (`.col .block` to `.col.block`, `.col > .x` to
     * `.col.x`), if that form matches `$node` after the fold.
     *
     * @param array<string, true> $tokens
     */
    private function restoringArm(string $selector, array $tokens, DOMElement $node, DOMElement $child, CssSelectorMatchCache $after): ?string
    {
        // A trailing pseudo-element (`.tok *::selection`) stays on the arm
        // (`.tok::selection`); its originating element is what must match.
        [$selector, $pseudoElement] = self::withoutPseudoElement($selector);
        $tokenized = CssSelectorTokenizer::tokenize(trim($selector));
        if (! $tokenized['supported']) return null;
        $compounds = $tokenized['compounds'];
        $combinators = $tokenized['combinators'];
        for ($index = 0; $index < count($combinators); ++$index) {
            if (! in_array(trim($combinators[$index]), array('', '>'), true) || ! self::namesToken($compounds[$index], $tokens)) continue;
            $right = $compounds[$index + 1];
            // A universal compound (`.rich > *`, `.rich > * > :first-child`)
            // merges to the wrapper's own compound, which every unfolded peer
            // wrapper still matches. The merged compound now names the folded
            // child, which carries the moved token: its type, under `:where()`
            // to keep the specificity, names it instead.
            if (in_array(trim($right), array('*', ''), true)) $right = ':where(' . strtolower($child->localName) . ')';
            $merged = self::mergedCompound($compounds[$index], $right);
            if (null === $merged) continue;
            if (! str_contains($merged, self::FOLDED)) $merged .= self::FOLDED;
            $parts = array_merge(array_slice($compounds, 0, $index), array($merged), array_slice($compounds, $index + 2));
            $joins = array_merge(array_slice($combinators, 0, $index), array_slice($combinators, $index + 1));
            $arm = $parts[0];
            foreach ($joins as $offset => $join) {
                $join = trim($join);
                $arm .= ('' === $join ? ' ' : ' ' . $join . ' ') . $parts[$offset + 1];
            }
            $parsed = $this->parsed($this->elementSelector($arm));
            if ($parsed['supported'] && $after->matches($node, $this->elementSelector($arm), $parsed, true)['matches']) return $arm . $pseudoElement;
        }
        return null;
    }

    /** @param array<string, true> $tokens */
    private static function namesToken(string $compound, array $tokens): bool
    {
        foreach (array_keys($tokens) as $token) {
            if (1 === preg_match('/' . preg_quote($token, '/') . '(?![\w-])/', $compound)) return true;
        }
        return false;
    }

    private static function mergedCompound(string $left, string $right): ?string
    {
        if (str_contains($left, '::') || str_contains($left, '|') || str_contains($right, '|')) return null;
        $type = static fn (string $compound): array => 1 === preg_match('/^(\*|[a-zA-Z][\w-]*)(.*)$/s', $compound, $match) ? array(strtolower($match[1]), $match[2]) : array('', $compound);
        [$leftType, $leftRest] = $type($left);
        [$rightType, $rightRest] = $type($right);
        if ('*' === $leftType) $leftType = '';
        if ('*' === $rightType) $rightType = '';
        if ('' !== $leftType && '' !== $rightType && $leftType !== $rightType) return null;
        $merged = ('' !== $leftType ? $leftType : $rightType) . $leftRest . $rightRest;
        return '' === $merged ? null : $merged;
    }

    /**
     * The selector and its trailing pseudo-element (`::selection`,
     * `:before`), split; the pseudo-element is '' when there is none.
     *
     * @return array{0: string, 1: string}
     */
    private static function withoutPseudoElement(string $selector): array
    {
        $selector = trim($selector);
        if (! str_contains($selector, ':')) return array($selector, '');
        if (1 !== preg_match('/^(.*?)((?:::?(?:before|after|first-line|first-letter|marker|placeholder|-moz-placeholder|-ms-input-placeholder|selection|backdrop|file-selector-button)|::[a-z-]+(?:\([^)]*\))?))$/is', $selector, $match)) return array($selector, '');
        return '' === trim($match[1]) ? array($selector, '') : array($match[1], $match[2]);
    }

    /**
     * Author rules matching `$node`: its indexed candidates plus every rule
     * of `$tokenIndex` that can match it, keyed by selector key.
     *
     * @param array<string, mixed> $tokenIndex {@see self::subjectIndex()} of the rules naming a moved token, or empty.
     * @return array<string, array<string, mixed>>
     */
    private function matched(DOMElement $node, CssSelectorMatchCache $cache, array $tokenIndex): array
    {
        return $this->matching($node, $cache, array_merge($this->authorRuleCandidates($node, $cache), self::indexed($node, $tokenIndex, $cache)));
    }

    /** @return list<array<string, mixed>> */
    private function authorRuleCandidates(DOMElement $node, CssSelectorMatchCache $cache): array
    {
        $index = $this->authorRuleIndex ??= $this->session->authorStyleAnalysis()->buildStyleRuleCandidateIndex(
            // State substitution works on selector text, so it could also
            // rewrite a state-like string in an attribute value.
            static fn (string $selector): bool => 0 === preg_match(self::statePattern(), $selector)
        );
        $collection = $this->authorRuleCollection ??= CssSelectorMatchCache::uniqueCandidateCollection('wrapper-author-rules');
        if (array() === $this->variants) return $cache->styleRuleCandidates($node, $collection, $index);

        // A projected form can match when its original attribute value does
        // not. Restore the original, wider candidates for those rules only,
        // in cascade order, ahead of the separate moved-token candidates.
        $entries = CssSubjectIndex::entries($node, $index, $cache);
        foreach (CssSubjectIndex::entries($node, $this->variantAuthorIndex, $cache) as $position => $entry) {
            if (isset($entries[$position])) continue;
            // A variant that was not an authored candidate still belongs in
            // the moved-token pass, not ahead of the other authored rules.
            if (CssSubjectIndex::carriesAnyBucket($node, $entry['authored_buckets'], $cache)) $entries[$position] = $entry;
        }
        ksort($entries, SORT_NUMERIC);
        return array_column($entries, 'rule');
    }

    /**
     * @param array<string, array{0: string, 1: array<string, mixed>}> $variants
     * @return array<string, mixed>
     */
    private static function variantSubjectIndex(array $variants): array
    {
        $index = CssSubjectIndex::build(array());
        $order = 0;
        foreach ($variants as $key => [, $parsed]) {
            CssSubjectIndex::insert($index, CssSubjectIndex::buckets($parsed, true, true), array('order' => $order++, 'rule' => $key));
        }
        return $index;
    }

    /** @return array<string, array{order: int, sequence: int, rule: array<string, mixed>}> By selector key, in cascade order. */
    private function authorEntries(): array
    {
        if (null === $this->authorEntriesByKey) {
            $this->authorEntriesByKey = array();
            foreach ($this->session->authorStyleAnalysis()->styleRuleCandidateEntries() as $entry) {
                $this->authorEntriesByKey[$entry['rule']['key']] = $entry;
            }
        }
        return $this->authorEntriesByKey;
    }

    /** @param array<string, array{0: string, 1: array<string, mixed>}> $variants */
    private function buildVariantAuthorIndex(array $variants): array
    {
        if (array() === $variants) return array();
        $author = $this->authorEntries();
        $index = CssSubjectIndex::build(array());
        foreach ($variants as $key => [$text, $parsed]) {
            $entry = $author[$key] ?? null;
            if (null === $entry) continue;
            $entry['authored_buckets'] = $this->authoredBuckets[$key] ??= CssSubjectIndex::buckets($entry['rule']['parsed'], true);
            CssSubjectIndex::insert($index, $this->subjectBuckets($text, $parsed), $entry);
        }
        return $index;
    }

    /**
     * What an index files under anything the element carries, in order.
     *
     * @param array<string, mixed> $index {@see CssSubjectIndex}, or empty.
     * @return list<mixed>
     */
    private static function indexed(DOMElement $node, array $index, CssSelectorMatchCache $cache): array
    {
        return array() === $index ? array() : array_column(CssSubjectIndex::entries($node, $index, $cache), 'rule');
    }

    /**
     * The rules {@see self::matched()} would read for each descendant of the
     * child, by its place in `$descendants`, without those the fold cannot
     * reach. Few rules reach below a fold, so they are looked up by what the
     * fold moves, and only their subjects are read: the author rules in
     * cascade order, then the rules naming a moved token.
     *
     * @param list<DOMElement> $descendants
     * @param array<string, array<string, mixed>> $tokenEntries
     * @return array<int, list<array<string, mixed>>> Without the descendants no rule is read for.
     */
    private function reachableEntries(DOMElement $child, array $descendants, array $tokenEntries, CssSelectorMatchCache $cache): array
    {
        $author = $this->authorEntries();
        $keys = $this->mayReach($this->authorReach ??= $this->reachByToken(array_map(static fn (array $entry): array => $entry['rule'], $author), array()));
        $moved = array() === $this->variants ? $tokenEntries : array_intersect_key($tokenEntries, $this->mayReach($this->variantReach($tokenEntries)));
        $index = CssSubjectIndex::build(array());
        foreach ($keys + $moved as $key => $_) {
            $entry = $author[$key] ?? null;
            if (null === $entry || (null !== $this->only && ! isset($this->only[$key]))) continue;
            if (self::REACH_NONE === $this->foldReach($entry['rule'])) continue;
            ++$index['total'];
            // State substitution works on selector text, so it could also
            // rewrite a state-like string in an attribute value; a projected
            // form can match when the original attribute value does not.
            CssSubjectIndex::insert($index, CssSubjectIndex::buckets($entry['rule']['parsed'], true, ! isset($this->statefulRules()[$key]) && ! isset($this->variants[$key])), $entry);
        }
        $sequence = 0;
        foreach ($moved as $key => $entry) {
            if (self::REACH_NONE === $this->foldReach($entry)) continue;
            ++$index['total'];
            CssSubjectIndex::insert($index, $this->movedBuckets($entry), array('order' => self::AFTER_AUTHOR_RULES, 'sequence' => $sequence++, 'rule' => $entry));
        }
        if (0 === $index['total']) return array();
        $reachable = array();
        foreach ($descendants as $position => $node) {
            $depth = null;
            foreach (self::indexed($node, $index, $cache) as $entry) {
                $depth ??= self::depthBelow($node, $child);
                if ($this->foldReaches[$entry['key']] >= $depth) $reachable[$position][] = $entry;
            }
        }
        return $reachable;
    }

    /** Past the order of every author rule. */
    private const AFTER_AUTHOR_RULES = 0x7fffffff;

    private static function depthBelow(DOMElement $node, DOMElement $ancestor): int
    {
        for ($depth = 0; null !== $node && $node !== $ancestor; $node = $node->parentNode) ++$depth;
        return $depth;
    }

    /** @var array<string, array<string, true>>|null {@see self::reachByToken()} of the author rules. */
    private ?array $authorReach = null;

    /**
     * Rule keys by one token some compound left of the subject requires, or
     * by '' where one requires none: {@see self::selectorReach()} is
     * REACH_NONE for every rule filed under no token of the fold.
     *
     * @param array<string, array<string, mixed>> $entries
     * @param array<string, array{0: string, 1: array<string, mixed>}> $variants
     * @return array<string, array<string, true>>
     */
    private function reachByToken(array $entries, array $variants): array
    {
        $keys = array();
        $stateRead = $this->stateRead;
        foreach ($entries as $key => $entry) {
            $forms = array(isset($this->statefulRules()[$key]) ? ($this->matchable($entry)[1] ?? null) : $entry['parsed']);
            if (isset($variants[$key])) $forms[] = $variants[$key][1];
            foreach (array_filter($forms) as $parsed) {
                foreach (CssSelectorMatcher::relativeRequirements($parsed) ?? array(array()) as $required) {
                    foreach ($required[0] ?? array('') as $token) $keys[$token][$key] = true;
                }
            }
        }
        $this->stateRead = $stateRead;
        return $keys;
    }

    /**
     * @param array<string, array<string, true>> $keysByToken {@see self::reachByToken()}
     * @return array<string, true>
     */
    private function mayReach(array $keysByToken): array
    {
        $keys = $keysByToken[''] ?? array();
        foreach ($this->foldTokens as $token => $_) $keys += $keysByToken[$token] ?? array();
        return $keys;
    }

    /** @var array<string, true>|null {@see self::statefulRules()} */
    private ?array $statefulRules = null;

    /** @return array<string, true> The keys of the author rules that name a dynamic state. */
    private function statefulRules(): array
    {
        if (null !== $this->statefulRules) return $this->statefulRules;
        $this->statefulRules = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            foreach ($rule['selectors'] as $index => $selector) {
                if (1 === preg_match(self::statePattern(), (string) $selector['selector'])) $this->statefulRules[$rule['order'] . ':' . $index] = true;
            }
        }
        return $this->statefulRules;
    }

    /** @var array<string, list<array{0: string, 1: string}>> Buckets of authored entries by key. */
    private array $authoredBuckets = array();

    /** @var array<int, array<string, list<array{0: string, 1: string}>>> Buckets by state assignment and selector text. */
    private array $subjectBuckets = array();

    /**
     * What a selector's subject must carry. Every fold of a page indexes the
     * same rules, so each selector is read once per state assignment.
     *
     * @param array<string, mixed> $parsed The parse of `$selector` under the current assignment.
     * @return list<array{0: string, 1: string}>
     */
    private function subjectBuckets(string $selector, array $parsed): array
    {
        return $this->subjectBuckets[(int) $this->stateSatisfied][$selector] ??= CssSubjectIndex::buckets($parsed, true, true);
    }

    /**
     * The entries by what their subject must carry, in their own form or
     * their projected one. A consumed attribute can be named by hundreds of
     * rules, and few of them can match any one descendant.
     *
     * @param array<string, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private function subjectIndex(array $entries): array
    {
        if (array() === $entries) return array();
        $index = CssSubjectIndex::build(array());
        foreach (array_values($entries) as $order => $entry) {
            CssSubjectIndex::insert($index, $this->movedBuckets($entry), array('order' => $order, 'rule' => $entry));
        }
        return $index;
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<array{0: string, 1: string}> None when the entry cannot be matched.
     */
    private function movedBuckets(array $entry): array
    {
        $matchable = $this->matchable($entry);
        if (null === $matchable) return array();
        $buckets = $this->subjectBuckets((string) $entry['selector'], $matchable[1]);
        $variant = $this->variants[(string) $entry['key']] ?? null;
        if (null !== $variant) array_push($buckets, ...$this->subjectBuckets($variant[0], $variant[1]));
        return $buckets;
    }

    /**
     * Peer folds often project the same attribute names and therefore use
     * the same index, even when the moved values differ. Matching still
     * uses each fold's own DOM and match caches.
     *
     * @param array<string, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private function tokenSubjectIndex(array $entries): array
    {
        if (array() === $this->variants) return $this->subjectIndex($entries);
        $truth = (int) $this->stateSatisfied;
        $keys = array_keys($entries);
        if (($this->variantIndexes['tokenKeys'][$truth] ?? null) === $keys) {
            $this->stateRead = $this->stateRead || $this->variantIndexes['tokenReadsState'][$truth];
            return $this->variantIndexes['tokens'][$truth];
        }
        $stateRead = $this->stateRead;
        $this->stateRead = false;
        $index = $this->subjectIndex($entries);
        $this->variantIndexes['tokenKeys'][$truth] = $keys;
        $this->variantIndexes['tokenReadsState'][$truth] = $this->stateRead;
        $this->stateRead = $stateRead || $this->stateRead;
        return $this->variantIndexes['tokens'][$truth] = $index;
    }

    /**
     * {@see self::reachByToken()} of the entries naming a moved token under
     * the current variants, kept for the peer folds that read the same ones.
     *
     * @param array<string, array<string, mixed>> $entries
     * @return array<string, array<string, true>>
     */
    private function variantReach(array $entries): array
    {
        $keys = array_keys($entries);
        $truth = (int) $this->stateSatisfied;
        if (($this->variantIndexes['reachKeys'][$truth] ?? null) !== $keys) {
            $this->variantIndexes['reachKeys'][$truth] = $keys;
            $this->variantIndexes['reach'][$truth] = $this->reachByToken($entries, $this->variants);
        }
        return $this->variantIndexes['reach'][$truth];
    }

    /** @var array<string, true> The rules of {@see self::$foldReaches} that name a dynamic state. */
    private array $statefulReaches = array();

    /** Whether {@see self::$foldReaches} reads projected forms. */
    private bool $foldReachesProjected = false;

    /**
     * Whether the fold can change which descendants of the child the rule
     * matches. Their own attributes, siblings and content stay, and so does
     * every ancestor but the wrapper, which leaves, and the child, which
     * takes its tokens. A rule none of whose compounds left of the subject
     * can stand for either, before or after, matches as it did.
     *
     * @param array<string, mixed> $entry
     */
    private function foldReach(array $entry): int
    {
        $key = (string) $entry['key'];
        if (isset($this->foldReaches[$key])) return $this->foldReaches[$key];
        $matchable = $this->matchable($entry);
        if ($this->matchables[(string) $entry['selector']]['reads_state'] ?? false) $this->statefulReaches[$key] = true;
        if (null === $matchable) return $this->foldReaches[$key] = self::REACH_NONE;
        $reach = $this->selectorReach($matchable[0], $matchable[1]);
        // The form read in the rule's place reaches where it reaches.
        $variant = $this->variants[$key] ?? null;
        if (null !== $variant) $reach = max($reach, $this->selectorReach($this->elementSelector($variant[0]), $variant[1]));
        return $this->foldReaches[$key] = $reach;
    }

    /**
     * How deep below the child a selector can match differently after the fold.
     *
     * @param array<string, mixed> $parsed
     */
    private function selectorReach(string $selector, array $parsed): int
    {
        $relatives = $this->relatives[$selector] ??= CssSelectorMatcher::relativeRequirements($parsed) ?? false;
        if (false === $relatives) return self::REACH_ANY_DESCENDANT;

        // Each child step before a descendant combinator (walking from
        // the subject) can only reach its exact depth.
        // A sibling step can read other branches; leave those proofs wide.
        $combinators = $parsed['combinators'];
        $depth = in_array('+', $combinators, true) || in_array('~', $combinators, true)
            ? self::REACH_ANY_DESCENDANT : self::REACH_NONE;
        $reach = self::REACH_NONE;
        for ($index = count($relatives) - 1; $index >= 0; --$index) {
            $depth = ' ' === $combinators[$index] ? self::REACH_ANY_DESCENDANT : ($depth === self::REACH_ANY_DESCENDANT ? $depth : $depth + 1);
            foreach ($relatives[$index] as $alternatives) {
                foreach ($alternatives as $token) {
                    if (isset($this->foldTokens[$token])) continue 2;
                }
                continue 2;
            }
            $reach = $depth;
        }
        return $reach;
    }

    /**
     * What an element offers a compound, as {@see CssSelectorMatcher::requiredTokens()} names it.
     *
     * @param array<string, true> $also
     * @return array<string, true>
     */
    public static function carriedTokens(DOMElement $element, array $also = array()): array
    {
        $tokens = $also + array('<' . strtolower($element->tagName) => true);
        foreach (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $tokens['.' . $class] = true;
        if ($element->hasAttribute('id')) $tokens['#' . $element->getAttribute('id')] = true;
        foreach ($element->attributes as $attribute) $tokens += self::attributeTokens($attribute->nodeName, $attribute->nodeValue ?? '');
        return $tokens;
    }

    /** @return array<string, true> */
    private static function attributeTokens(string $name, string $value): array
    {
        return array('[' . strtolower($name) => true, CssSelectorMatcher::attributeValueToken($name, $value) => true);
    }

    /**
     * The entries matching `$node`, in their own form or their projected
     * one, keyed by selector key.
     *
     * @param array<array-key, array<string, mixed>> $entries
     * @return array<string, array<string, mixed>>
     */
    private function matching(DOMElement $node, CssSelectorMatchCache $cache, array $entries): array
    {
        $matched = array();
        foreach ($entries as $entry) {
            $key = (string) $entry['key'];
            if (null !== $this->only && ! isset($this->only[$key])) continue;
            $matchable = isset($matched[$key]) ? null : $this->matchable($entry);
            if (null === $matchable) continue;
            if ($cache->matches($node, $matchable[0], $matchable[1], true)['matches']) {
                $matched[$key] = $entry;
                continue;
            }
            $variant = $this->variants[$key] ?? null;
            if (null !== $variant && $cache->matches($node, $this->elementSelector($variant[0]), $variant[1], true)['matches']) $matched[$key] = $entry;
        }
        return $matched;
    }

    /**
     * The selector text and parse this matcher evaluates for an entry: the
     * authored form, or the form without a trailing pseudo-element.
     *
     * @param array<string, mixed> $entry
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function matchable(array $entry): ?array
    {
        $selector = (string) $entry['selector'];
        // Two independent dynamic predicates need more than the two uniform
        // truth assignments. Keep them until a per-element state proof exists.
        $forms = $this->matchables[$selector] ??= array('matchable' => preg_match_all(self::statePattern(), $selector) <= 1, 'reads_state' => false);
        if (! $forms['matchable']) return null;
        $truth = (int) $this->stateSatisfied;
        if (! array_key_exists($truth, $forms)) {
            $stateRead = $this->stateRead;
            $this->stateRead = false;
            $text = $this->elementSelector($selector);
            $parsed = CssSelectorMatcher::parse($text);
            $forms[$truth] = ($parsed['supported'] ?? false) ? array($text, $parsed) : null;
            $forms['reads_state'] = $this->stateRead;
            $this->stateRead = $stateRead;
            $this->matchables[$selector] = $forms;
        }
        if ($forms['reads_state']) $this->stateRead = true;
        return $forms[$truth];
    }

    /**
     * Whether the selector needs a shadow host (`:host`, `:host(.x) .y`): in
     * a page's own stylesheet that is no element, so the rule reaches nothing
     * with or without the wrapper. One inside a function (`:not(:host)`) says
     * something else.
     */
    private static function reachesShadowHostOnly(string $selector): bool
    {
        do {
            $selector = (string) preg_replace('/\([^()]*\)|\[[^\[\]]*\]/', '', $selector, -1, $replaced);
        } while ($replaced > 0);
        return 1 === preg_match('/:host(?:-context)?(?![\w-])/i', $selector);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function tokenSelectors(): array
    {
        if (null !== $this->tokenSelectors) return $this->tokenSelectors;
        $index = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            foreach ($rule['selectors'] as $selectorIndex => $selector) {
                $text = (string) $selector['selector'];
                if (str_contains($text, ':host') && self::reachesShadowHostOnly($text)) continue;
                $tokens = array();
                if (preg_match_all('/([.#])(-?(?:[_a-zA-Z\x80-\xff]|\\\\.)(?:[\w\-\x80-\xff]|\\\\.)*)/', $text, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) $tokens[] = $match[1] . stripslashes($match[2]);
                }
                // Attribute predicates index under `[name`.
                if (preg_match_all('/\[\s*(data-[\w-]+)\s*[\]~|^$*=]/i', $text, $matches)) {
                    foreach ($matches[1] as $name) $tokens[] = '[' . strtolower($name);
                }
                if (array() === $tokens) continue;
                $entry = array_merge($selector, array('declarations' => $rule['declarations'], 'rule_order' => $rule['order'], 'key' => $rule['order'] . ':' . $selectorIndex, 'source_path' => $rule['source_path'] ?? '', 'source_hash' => $rule['source_hash'] ?? ''));
                foreach ($tokens as $token) {
                    $index[$token][$entry['key']] = $entry;
                }
            }
        }
        return $this->tokenSelectors = array_map('array_values', $index);
    }

    /** Build the projected selector forms once for peers moving the same attribute names; `#id` stands for one id. */
    private function attributeVariants(array $names): array
    {
        $truth = (int) $this->stateSatisfied;
        $cached = $this->attributeVariants[$truth] ?? null;
        if (($cached['names'] ?? null) === $names) {
            $this->stateRead = $this->stateRead || $cached['reads_state'];
            return $cached;
        }
        $previousStateRead = $this->stateRead;
        $this->stateRead = false;
        $variants = $tokens = $entries = array();
        $sibling = false;
        try {
            foreach ($names as $name) {
                $isId = str_starts_with($name, '#');
                $projected = self::projectedAttributeName($isId ? 'id' : $name);
                $tokens['[' . $projected] = true;
                foreach ($this->tokenSelectors()[$isId ? $name : '[' . strtolower($name)] ?? array() as $entry) {
                    $selector = (string) $entry['selector'];
                    if (null === $this->matchable($entry)) return self::failure(self::UNVERIFIABLE_SELECTOR, $selector);
                    $key = $entry['key'];
                    $text = $this->projectedSelector($variants[$key] ?? $selector, $name, $projected);
                    if (null === $text) return self::failure(self::UNVERIFIABLE_SELECTOR, $selector);
                    if ($text !== $selector) $variants[$key] = $text;
                    $entries[$key] = $entry;
                    if (array_intersect($entry['parsed']['combinators'] ?? array(), array('+', '~'))) $sibling = true;
                }
            }
            foreach ($variants as $key => $text) {
                $parsed = $this->parsed($this->elementSelector($text));
                if (! ($parsed['supported'] ?? false)) return self::failure(self::UNVERIFIABLE_SELECTOR, (string) $entries[$key]['selector']);
                $variants[$key] = array($text, $parsed);
            }
            return $this->attributeVariants[$truth] = compact('names', 'variants', 'tokens', 'entries', 'sibling') + array('reads_state' => $this->stateRead);
        } finally {
            $this->stateRead = $previousStateRead || $this->stateRead;
        }
    }

    private function projectedSelector(string $selector, string $name, string $projected): ?string
    {
        $key = $name . "\0" . $selector;
        if (array_key_exists($key, $this->projectedSelectors)) return $this->projectedSelectors[$key];
        $text = self::withProjectedAttribute($selector, $name, $projected);
        if (count($this->projectedSelectors) < 8192) $this->projectedSelectors[$key] = $text;
        return $text;
    }

    /**
     * The selector with every predicate on attribute `$name` reading
     * `$projected` instead. One inside `:not()` stays as written: the output
     * tests it against the attributes the child has of its own, and so does
     * the proof, which sees any match that gains or loses. Null when one sits
     * in any other functional pseudo-class, or in a `:not()` that relates
     * elements, whose meaning the substitution does not keep. A name of the
     * form `#id` stands for the id selector, which reads the presence of
     * `$projected` instead.
     */
    private static function withProjectedAttribute(string $selector, string $name, string $projected): ?string
    {
        $isId = str_starts_with($name, '#');
        $pattern = $isId ? '/' . preg_quote($name, '/') . '(?![\w\-\x80-\xff\\\\])/' : '/(\[\s*)' . preg_quote($name, '/') . '(?=\s*[\]~|^$*=])/i';
        // Odd parts are `:not()` of plain compounds: no combinator, no nested function.
        $parts = preg_split('/(:not\((?:[^()\[\]\s>+~]|\[[^\[\]()]*\])*\))/i', $selector, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) return null;
        $depth = 0;
        foreach ($parts as $index => $part) {
            if (! preg_match_all($pattern, $part, $matches, PREG_OFFSET_CAPTURE)) $matches = array(array());
            foreach ($matches[0] as [, $offset]) {
                $prefix = substr($part, 0, (int) $offset);
                if ($depth + substr_count($prefix, '(') - substr_count($prefix, ')') > (int) (1 === $index % 2)) return null;
            }
            if (0 === $index % 2) $parts[$index] = (string) preg_replace($pattern, $isId ? '[' . $projected . ']' : '${1}' . $projected, $part);
            $depth += substr_count($part, '(') - substr_count($part, ')');
        }
        return implode('', $parts);
    }

    /**
     * Whether the selector names elements by type and the given attributes
     * alone, besides the captured device document it is scoped to, which
     * nothing on the page changes.
     *
     * @param string $quoted Attribute names, quoted for a regex alternation.
     */
    private static function readsOnlyAttributes(string $selector, string $quoted): bool
    {
        $selector = (string) preg_replace('/^\s*:where\(\[' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '="[a-z]+"\]\)\s/', '', $selector);
        $rest = preg_replace('/\[\s*(?:' . $quoted . ')\s*(?:[~|^$*]?=[^\[\]]*)?\]/i', '', $selector);
        return 1 !== preg_match('/[.#:\[]/', (string) preg_replace('/:not\(\s*\)/i', '', (string) $rest));
    }

    /** @return array{failure: string, detail: string, arms: array<string, list<string>>, exclusions: array<string, list<string>>, spared: list<string>} */
    private static function failure(string $failure, string $detail): array
    {
        return array('failure' => $failure, 'detail' => $detail, 'arms' => array(), 'exclusions' => array(), 'spared' => array());
    }
}
