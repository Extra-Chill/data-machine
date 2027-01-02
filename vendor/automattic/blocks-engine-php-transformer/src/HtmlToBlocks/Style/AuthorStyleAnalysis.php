<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\ClassAttributeSelectorProjection;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/** Per-transform author stylesheet inputs, source indexes, and selector state. */
final class AuthorStyleAnalysis
{
    private readonly string $combinedCss;
    private readonly DOMElement $sourceBody;
    /** @var list<DOMElement> */
    private array $sourceElements = array();
    /** @var array<string, list<DOMElement>> */
    private array $sourceElementsByTag = array();
    /** @var array<string, list<DOMElement>> */
    private array $sourceElementsById = array();
    /** @var array<string, list<DOMElement>> */
    private array $sourceElementsByClass = array();
    /** @var array<string, list<DOMElement>> */
    private array $sourceElementsByAttribute = array();
    /** @var array<string, true> */
    private array $sourceTags = array();
    /** @var array<string, true> */
    private array $sourceIds = array();
    /** @var array<string, true> */
    private array $sourceClasses = array();
    /** @var array<string, true> Source `class` attribute values. */
    private array $sourceClassAttributes = array();
    private ?ClassAttributeSelectorProjection $classAttributeSelectors = null;
    /** @var array<string, list<DOMElement>> */
    private array $selectorMatches = array();
    private ?CssSelectorMatchCache $selectorMatchCache;
    /** @var list<array<string, mixed>> */
    private array $styleRules = array();

    /** @var list<array<string, mixed>> Author rules before pruning against desktop classes. */
    private array $unprunedStyleRules = array();
    /** @var list<array<string, mixed>>|null */
    private ?array $stateStyleRules = null;
    /** @var list<string>|null */
    private ?array $openedPanelClasses = null;
    /** @var array<string, list<array{0: string, 1: array<string, mixed>}>> */
    private array $swappedClassRules = array();
    /** @var list<array<string,mixed>> */
    private array $overlayStyleRules = array();
    public readonly bool $hasDeviceOverlay;
    /** @var list<array{selector: string, parsed: array<string, mixed>, offscreen: bool, declarations: array<string, mixed>}> */
    private array $latentColorRules = array();
    /** @var list<array{selector: string, parsed: array<string, mixed>, names: list<string>}>|null */
    private ?array $dataAttributeSelectorCompounds = null;
    /** @var array<string, mixed>|null Subject index for the data-attribute compounds. */
    private ?array $dataAttributeSelectorCompoundIndex = null;
    private ?string $dataAttributeSelectorCompoundCollection = null;
    /** @var array<string, list<array{rule: array<string, mixed>, families: list<string>}>> */
    private array $propertyFamilyRules = array();
    /** @var array<string, mixed>|null */
    private ?array $styleRuleCandidateIndex = null;
    private ?array $styleRuleMatchIndex = null;
    /** @var array<string, mixed>|null */
    /** @var array<int, array<string, mixed>> */
    private array $subjectRuleCandidateIndexes = array();
    /** @var array<int, string> */
    private array $subjectRuleCandidateCollections = array();
    /** @var array<string, true>|null */
    private ?array $captureOnlySelectors = null;
    /** @var list<string>|null */
    private ?array $captureDevices = null;
    /** @var array<string, list<array{parsed: array<string, mixed>, weight: list<int>}>>|null */
    private ?array $typeSubjectSelectors = null;

    /** @var array<string, true>|null */
    private ?array $namedTypes = null;
    /** Selector text that reads an element's position among, or relation to, its siblings. */
    private const NEIGHBOUR_READER = '/[+~]|:(?:first|last|only)-(?:child|of-type)|:nth-|:empty|:has\(/i';
    private const READS_BEFORE = 1;
    private const READS_AFTER = 2;

    private readonly string $markerSeed;
    private int $markerCounter = 0;
    /** @var array{string, string} */
    private readonly array $markerCollisionTexts;
    /** @var array<string, true>|null */
    private ?array $markerCollisionIndex = null;
    /** @var list<array{path: string, source_path: string, content: string, source_hash: string, media: string}> */
    private readonly array $stylesheetAssets;
    /** @var list<array{path: string, source_path: string, content: string, source_hash: string, media: string, cascade_content?: string}>|null */
    private ?array $prunedStylesheetAssets = null;
    private ?\Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner $prunedStylesheetAssetsPruner = null;
    private readonly string $specificityShim;
    private readonly string $classSpecificityShim;
    private readonly string $idSpecificityShim;
    /** @var array<string, string> */
    private array $sourceClassMarkers = array();
    private readonly string $authorCssIdentity;
    private ?string $journalAtRuleIdentity = null;
    /** Of every stylesheet, where a journal depends on all of them. */
    private ?string $journalStylesheetIdentity = null;
    /** @var array<string, mixed>|false|null Subject index over journal selectors; false when one cannot be narrowed. */
    private array|false|null $journalSelectorIndex = null;
    private ?\DOMXPath $sourceXPath = null;
    /** @var array{classes: array<string, true>, ids: array<string, true>, attributes: array<string, true>, predicates: list<array{attribute: string, operator: string, value: string, insensitive: bool}>, raw: bool}|null */
    private ?array $markerContextPolicy = null;
    /** @var \SplObjectStorage<DOMElement, string>|null */
    private ?\SplObjectStorage $contextHashes = null;
    /** @var \SplObjectStorage<DOMElement, array<int, string>>|null */
    private ?\SplObjectStorage $observableIdentities = null;
    /** @var \SplObjectStorage<DOMElement, string>|null */
    private ?\SplObjectStorage $siblingIdentities = null;
    /** @var \SplObjectStorage<DOMElement, int>|null */
    private ?\SplObjectStorage $siblingPositions = null;
    /** @var \SplObjectStorage<DOMElement, true>|null */
    private ?\SplObjectStorage $positionalParents = null;

    /** @var array<string, bool> {@see movesInState()} */
    private array $movingStates = array();

    /** Elements tested against position- and neighbour-reading selectors by {@see positionalParents()} and {@see isUnreadByOtherElements()}; exposed for a performance test. */
    public static int $neighbourCandidateReads = 0;
    /** @var list<array{0: list<string>, 1: list<string>}>|null */
    private ?array $neighbourReaders = null;
    /** @var \SplObjectStorage<DOMElement, string>|null */
    private ?\SplObjectStorage $subtreeHashes = null;
    /** @var \SplObjectStorage<DOMElement, string>|null */
    private ?\SplObjectStorage $selectorSubtreeHashes = null;

    /** @param list<array{path: string, source_path: string, content: string, source_hash: string, media: string, cascade_content?: string}> $stylesheetAssets */
    public function __construct(string $html, string $combinedCss, array $stylesheetAssets, DOMElement $sourceBody, ?\SplObjectStorage $unshown = null)
    {
        $this->hasDeviceOverlay = str_contains($html, CaptureEvidence::DEVICE_CLASS) || str_contains($html, CaptureEvidence::DEVICE_INLINE);
        $this->combinedCss = $combinedCss;
        $this->stylesheetAssets = $stylesheetAssets;
        $this->prunedStylesheetAssets = null;
        $this->sourceBody = $sourceBody;
        $this->selectorMatchCache = new CssSelectorMatchCache();
        // Ignore generated-looking markers while hashing each input separately,
        // preserving deterministic identities without duplicating large CSS.
        $markerPattern = '/(?:blocks-engine-(?:source-[a-z][a-z0-9-]*|control|table|media-text-image)-[a-f0-9]+-\d+|' . EngineMarker::specificityPatternBody() . ')/';
        $normalizedHtml = preg_match($markerPattern, $html) ? (preg_replace($markerPattern, '', $html) ?? '') : $html;
        $normalizedCss = preg_match($markerPattern, $combinedCss) ? (preg_replace($markerPattern, '', $combinedCss) ?? '') : $combinedCss;
        $seed = hash_init('sha256');
        hash_update($seed, $normalizedHtml);
        hash_update($seed, "\0");
        hash_update($seed, $normalizedCss);
        $this->markerSeed = substr(hash_final($seed), 0, 12);
        $this->authorCssIdentity = hash('sha256', $normalizedCss);
        $this->markerCollisionTexts = array($html, $combinedCss);
        // Shims only appear inside :not() and are never written onto an element,
        // so they need a name no element uses, not a page-scoped one. A
        // page-seeded name made every page's projection of a shared stylesheet
        // differ in every shimmed rule. The three counter slots they used stay
        // reserved so every other generated marker keeps its established name.
        $this->markerCounter = 3;
        $this->specificityShim = self::allocateSiteMarker('specificity', array($html, $combinedCss));
        $this->classSpecificityShim = self::allocateSiteMarker('specificity-class', array($html, $combinedCss));
        $this->idSpecificityShim = self::allocateSiteMarker('specificity-id', array($html, $combinedCss));

        for ( $ancestor = $sourceBody; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $this->recordSelectorSignals($ancestor);
        }
        foreach ( $sourceBody->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || isset($unshown[$element]) ) {
                continue;
            }
            $this->sourceElements[] = $element;
            foreach ( \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatcher::hostRenderedClasses($element) as $class ) {
                $this->hostRenderedClasses[$class] = true;
            }
            $this->recordSelectorSignals($element);
            $this->sourceElementsByTag[strtolower($element->tagName)][] = $element;
            $id = $element->getAttribute('id');
            if ( '' !== $id ) {
                $this->sourceElementsById[$id][] = $element;
            }
            foreach ( SourceDom::tokens($element->getAttribute('class')) as $class ) {
                if ( '' !== $class ) {
                    $this->sourceElementsByClass[$class][] = $element;
                }
            }
        }
    }

    public function combinedCss(): string { return $this->combinedCss; }

    /**
     * Whether an author rule that tests a state, given as the start of its
     * selector (`[aria-expanded`), could turn, move or fade something.
     */
    public function movesInState(string $selector): bool
    {
        return $this->movingStates[$selector] ??= str_contains($this->combinedCss, $selector)
            // A failed match proves nothing, so it counts as one.
            && 0 !== preg_match('/' . preg_quote($selector, '/') . '(?![\w-])[^{}]*\{[^{}]*(?:transform|rotate|translate|scale|opacity|transition|--[\w-]+\s*:)/i', $this->combinedCss);
    }

    /** The authored sheets as the editor canvas applies them. */
    public function canvasCss(): string
    {
        return array() === $this->stylesheetAssets
            ? $this->combinedCss
            : self::canvasCssOf($this->stylesheetAssets, array_column($this->stylesheetAssets, 'content'));
    }

    /**
     * Joins the sheets the editor canvas loads, each under its own media. The
     * canvas shows the default device, so a sheet captured only for other
     * devices never applies there.
     *
     * @param list<array<string, mixed>> $stylesheetAssets
     * @param list<string> $contents One text per asset, in the same order.
     */
    public static function canvasCssOf(array $stylesheetAssets, array $contents): string
    {
        $sheets = array();
        foreach ( $stylesheetAssets as $index => $asset ) {
            $devices = $asset['capture_devices'] ?? array();
            if ( ! StylesheetActivation::active($asset) || ( array() !== $devices && ! in_array('desktop', $devices, true) ) ) {
                continue;
            }
            $sheets[] = MediaCondition::wrap(CssSyntaxScanner::closedAtEnd($contents[$index]), array( (string) ( $asset['media'] ?? '' ) ));
        }
        return implode("\n\n", $sheets);
    }

    public function sourceBody(): DOMElement { return $this->sourceBody; }

    /** Whole-site subject evidence, never stylesheet inventory. */
    public ?\Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner $siteSelectorPruner = null;
    /**
     * Analysis consumers can prune unreachable arms without changing authored
     * provenance or the raw assets used for materialization.
     *
     * @return list<array{path: string, source_path: string, content: string, source_hash: string, media: string, cascade_content?: string}>
     */
    public function stylesheetAssets(bool $pruned = false): array
    {
        // The pruner is publicly assignable; observe replacements here rather
        // than requiring callers to use a new setter. Assets are readonly.
        if ( $this->prunedStylesheetAssetsPruner !== $this->siteSelectorPruner ) {
            $this->prunedStylesheetAssets = null;
            $this->prunedStylesheetAssetsPruner = $this->siteSelectorPruner;
        }
        if ( ! $pruned || null === $this->siteSelectorPruner ) return $this->stylesheetAssets;
        return $this->prunedStylesheetAssets ??= array_map(function (array $asset): array {
            foreach ( array('content', 'cascade_content') as $key ) {
                if ( isset($asset[$key]) ) $asset[$key] = $this->siteSelectorPruner->prune($asset[$key], true);
            }
            return $asset;
        }, $this->stylesheetAssets);
    }
    /** @return list<DOMElement> */
    public function sourceElementsByClass(string $class): array { return $this->sourceElementsByClass[$class] ?? array(); }
    /** @return list<string> */
    public function sourceElementIds(): array { return array_keys($this->sourceElementsById); }
    /** @return list<DOMElement> */
    public function sourceElementsById(string $id): array { return $this->sourceElementsById[$id] ?? array(); }

    /**
     * Whether an element outside the matches repeats this one's id in the same
     * device document, so the id does not name the matched element alone.
     *
     * @param array<array-key, DOMElement> $matches
     */
    public function idNamesOthers(DOMElement $element, array $matches): bool
    {
        foreach ( $this->sourceElementsById(trim($element->getAttribute('id'))) as $other ) {
            if ( ! in_array($other, $matches, true) && self::deviceDocument($other) === self::deviceDocument($element) ) return true;
        }
        return false;
    }

    private static function deviceDocument(DOMElement $element): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) ) return $node;
        }
        return null;
    }

    /** Whether an author selector names this id. A colour (`color:#add`) is not a selector. */
    public function selectsId(string $id): bool
    {
        $selector = '#' . CssIdent::escape($id);
        return str_contains($this->combinedCss, $selector)
            && 1 === preg_match('/' . preg_quote($selector, '/') . '(?![\w-])[^;{}]*\{/', $this->combinedCss);
    }
    /** Author class attribute predicates bound to this document's source class tokens. */
    public function classAttributeSelectors(): ClassAttributeSelectorProjection
    {
        return $this->classAttributeSelectors ??= new ClassAttributeSelectorProjection(array_map('strval', array_keys($this->sourceClassAttributes)));
    }
    public function specificityShim(): string { return $this->specificityShim; }
    public function classSpecificityShim(): string { return $this->classSpecificityShim; }
    public function idSpecificityShim(): string { return $this->idSpecificityShim; }
    /** @var array<string, true> Classes introduced by a materializable host on this page. */
    private array $hostRenderedClasses = array();

    public function isHostRenderedClass(string $class): bool
    {
        return isset($this->hostRenderedClasses[$class]);
    }

    /** A source-only identity for a class that Core can synthesize independently. */
    public function sourceClassMarker(string $class): string
    {
        if ( ! SourceClassIdentity::needsMarker($class) ) {
            return '';
        }
        return $this->sourceClassMarkers[$class] ??= SourceClassIdentity::marker($class);
    }
    /**
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>>|null $stateRules Rules including those awaiting a script-added class; null when there are none.
     * @param array<string, list<array{0: string, 1: array<string, mixed>}>> $swappedClassRules {@see self::rulesNamingSwappedClasses()}
     * @param list<array{selector: string, parsed: array<string, mixed>, offscreen: bool, declarations: array<string, mixed>}> $latentColorRules {@see self::rulesColoringOtherStates()}
     * @param list<array<string, mixed>>|null $unprunedRules Rules before pruning against the source DOM.
     */
    public function installStyleRules(array $rules, ?array $stateRules = null, array $swappedClassRules = array(), array $latentColorRules = array(), ?array $unprunedRules = null): void
    {
        $this->latentColorRules = $latentColorRules;
        $this->neighbourReadingSelectors = null;
        $this->swappedClassRules = $swappedClassRules;
        $this->styleRules = $rules;
        $this->unprunedStyleRules = $unprunedRules ?? $rules;
        $this->stateStyleRules = $stateRules;
        $this->journalSelectorIndex = null;
        $this->dataAttributeSelectorCompounds = null;
        $this->dataAttributeSelectorCompoundIndex = null;
        $this->dataAttributeSelectorCompoundCollection = null;
        $this->propertyFamilyRules = array();
        $this->styleRuleCandidateIndex = null;
        $this->styleRuleMatchIndex = null;
        $this->subjectRuleCandidateIndexes = array();
        $this->subjectVariantProperties = array();
        $this->subjectVariantIndex = null;
        $this->subjectRuleCandidateCollections = array();
        $this->captureOnlySelectors = null;
        $this->captureDevices = null;
        $this->typeSubjectSelectors = null;
        $this->namedTypes = null;
        $this->positionalParents = null;
        $this->contextHashes = null;
        $this->observableIdentities = null;
        $this->siblingIdentities = null;
        $this->siblingPositions = null;
    }

    /** @var array<string, true>|null Capture classes of the boxes that hold an inlined frame's document. */
    private ?array $frameScopes = null;

    /**
     * The scopes of the inlined frames the element is not in. The capture
     * writes a frame's own styles under a class of the frame's box, and no
     * script moves that class, so they reach no element outside in any state.
     *
     * @return list<string>
     */
    public function otherFrameScopes(DOMElement $element): array
    {
        if ( null === $this->frameScopes ) {
            $this->frameScopes = array();
            foreach ( $this->sourceElementsByClass(CaptureEvidence::INLINED_FRAME_ROOT_CLASS) as $root ) {
                if ( ! $root->parentNode instanceof DOMElement ) continue;
                foreach ( SourceDom::classNames($root->parentNode) as $class ) {
                    if ( str_starts_with($class, CaptureEvidence::ATTRIBUTE_PREFIX) ) $this->frameScopes[$class] = true;
                }
            }
        }
        $scopes = $this->frameScopes;
        for ( $node = $element; array() !== $scopes && $node instanceof DOMElement; $node = $node->parentNode ) {
            foreach ( SourceDom::classNames($node) as $class ) unset($scopes[$class]);
        }
        return array_map('strval', array_keys($scopes));
    }

    /**
     * Whether a selector names only elements inside one of these scopes.
     *
     * @param list<string> $scopes {@see self::otherFrameScopes()}
     */
    public static function isScopedTo(string $selector, array $scopes): bool
    {
        return array() !== $scopes
            && 1 === preg_match('/^\s*(?::where\(\s*\.([\w-]+)\s*\)|\.([\w-]+))(?:\s+|\s*>\s*)(?![>+~\s])/', $selector, $scope)
            && in_array($scope[2] ?? $scope[1], $scopes, true);
    }

    /** @return list<array<string, mixed>> */
    public function styleRules(): array
    {
        return $this->styleRules;
    }

    /** @return list<array<string, mixed>> {@see self::styleRules()} together with the rules nothing in the document matches. */
    public function unprunedStyleRules(): array
    {
        return $this->unprunedStyleRules;
    }

    /**
     * {@see self::styleRules()} together with the rules that apply only once
     * script adds a class no element has in the document, in cascade order.
     *
     * @return list<array<string, mixed>>
     */
    public function stateStyleRules(): array
    {
        return $this->stateStyleRules ?? $this->styleRules;
    }

    /**
     * The author rules naming each class the capture overlay swaps between
     * devices ({@see CaptureEvidence::DEVICE_CLASS}), as selector and
     * declarations. A class only another device has matches nothing in this
     * document, so {@see self::styleRules()} lacks its rules.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public function swappedClassRules(string $class): array
    {
        return $this->swappedClassRules[$class] ?? array();
    }

    /** @param list<array<string,mixed>> $rules */
    public function installOverlayStyleRules(array $rules): void
    {
        $this->overlayStyleRules = $rules;
    }

    /** @return list<array<string,mixed>> */
    public function overlayStyleRules(): array
    {
        return $this->overlayStyleRules;
    }

    /**
     * @param list<array<string, mixed>> $rules Every author rule, before any is dropped as unmatchable.
     * @return array<string, list<array{0: string, 1: array<string, mixed>}>>
     */
    public function rulesNamingSwappedClasses(array $rules): array
    {
        $swapped = array();
        foreach ( $this->sourceElements as $element ) {
            if ( $element->hasAttribute(CaptureEvidence::DEVICE_CLASS) ) $swapped += array_fill_keys(self::swappedClasses($element) ?? array(), true);
        }
        $named = array();
        if ( array() === $swapped ) return $named;
        foreach ( $rules as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                $text = (string) $selector['selector'];
                if ( ! str_contains($text, '.') || ! preg_match_all('/\.(-?(?:[_a-zA-Z\x80-\xff]|\\\\.)(?:[\w\-\x80-\xff]|\\\\.)*)/', $text, $matches) ) continue;
                foreach ( array_unique(array_map('stripslashes', $matches[1])) as $class ) {
                    if ( isset($swapped[$class]) ) $named[$class][] = array($text, $rule['declarations']);
                }
            }
        }
        return $named;
    }

    /**
     * Whether an author rule that does not apply to the element as captured
     * could change its text colour in another state: once a class or attribute
     * is set on it or around it (`.dark p`, `details[open] p`), in a dynamic
     * state (`:target`, `:has(:checked)`), or in print. A colour that reads a
     * custom property also changes with one redefined on an ancestor.
     */
    public function mayTakeOtherTextColor(DOMElement $element, string $color): bool
    {
        $readsProperty = str_contains($color, 'var(');
        $hex = CssColor::hex($color);
        foreach ( $this->latentColorRules as $rule ) {
            $value = $rule['declarations']['color'] ?? null;
            if ( is_string($value) && ( null === $hex || CssColor::hex($value) !== $hex ) && $this->appliesInOtherState($element, $rule) ) {
                return true;
            }
            if ( ! $readsProperty || array() === array_filter(array_keys($rule['declarations']), static fn (int|string $name): bool => str_starts_with((string) $name, '--')) ) {
                continue;
            }
            for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( $this->appliesInOtherState($node, $rule) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array{selector: string, parsed: array<string, mixed>, offscreen: bool} $rule */
    private function appliesInOtherState(DOMElement $element, array $rule): bool
    {
        return CssSelectorMatcher::matches($element, $rule['parsed'])['matches']
            && ( $rule['offscreen'] || ! CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($rule['selector']))['matches'] );
    }

    /**
     * The author rules setting a text colour or a custom property, each with
     * its selector freed of what a state can change: attributes, dynamic
     * pseudo-classes, classes no element has, and all but one class of a
     * compound (`.panel.active`).
     *
     * @param list<array<string, mixed>> $rules Every author rule, before any is dropped as unmatchable.
     * @return list<array{selector: string, parsed: array<string, mixed>, offscreen: bool, declarations: array<string, mixed>}>
     */
    public function rulesColoringOtherStates(array $rules): array
    {
        $latent = array();
        foreach ( $rules as $rule ) {
            $declarations = array_filter($rule['declarations'], static fn (int|string $name): bool => 'color' === $name || str_starts_with((string) $name, '--'), ARRAY_FILTER_USE_KEY);
            if ( array() === $declarations ) continue;
            $offscreen = ! self::rendersOnScreen($rule['conditions'] ?? array());
            foreach ( $rule['selectors'] as $selector ) {
                $text = (string) $selector['selector'];
                $parsed = $this->stateFreeSelector($text);
                if ( null === $parsed ) continue;
                // `.close{color:…}` with no such element names another element,
                // not a state of this one. On an ancestor, `.dark{--ink:…}` is one.
                $colors = $this->namesOnlyAbsentSubject($text, $parsed) ? array_diff_key($declarations, array( 'color' => true )) : $declarations;
                if ( array() !== $colors ) $latent[] = array( 'selector' => $text, 'parsed' => $parsed, 'offscreen' => $offscreen, 'declarations' => $colors );
            }
        }
        return $latent;
    }

    /**
     * Whether the subject is told only by classes or attributes a state-free
     * selector drops.
     *
     * @param array<string, mixed> $stateFree
     */
    private function namesOnlyAbsentSubject(string $selector, array $stateFree): bool
    {
        $subject = $stateFree['compounds'][count($stateFree['compounds']) - 1];
        if ( null !== $subject['type'] || array() !== array_merge($subject['classes'], $subject['ids'], $subject['any']) ) return false;
        $bare = (string) preg_replace(array( '/\[(?:"[^"]*"|\'[^\']*\'|[^\]"\'])*\]/', '/(\((?:[^()]++|(?1))*\))/' ), array( '[]', '' ), $selector);
        return 1 === preg_match('/[.\[][^\s>+~]*$/', trim($bare));
    }

    /** @return array<string, mixed>|null Null for a pseudo-element, which paints its own text. */
    private function stateFreeSelector(string $selector): ?array
    {
        if ( 1 === preg_match('/::|:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector) ) return null;
        $arguments = '(?:(\((?:[^()]++|(?1))*\)))?';
        $free = (string) preg_replace('/\[(?:"[^"]*"|\'[^\']*\'|[^\]"\'])*\]/', '', trim($selector));
        $free = (string) preg_replace_callback(
            '/\.(-?(?:[_a-zA-Z\x80-\xff]|\\\\.)(?:[\w\-\x80-\xff]|\\\\.)*)/',
            fn (array $match): string => isset($this->sourceClasses[stripslashes($match[1])]) ? $match[0] : '',
            $free
        );
        // Position is not a state, but one the matcher cannot read is dropped too.
        $structural = '(?!(?:root|not|is|where|first-child|last-child|nth-child)(?![\w-]))';
        foreach ( array( $structural, '' ) as $kept ) {
            $candidate = (string) preg_replace('/(?<!\\\\):' . $kept . '[a-z-]+' . $arguments . '/i', '', $free);
            // A compound left empty matches any element.
            $candidate = (string) preg_replace('/\s*([>+~])\s*/', '$1', $candidate);
            $candidate = (string) preg_replace('/^(?=[\s>+~]|$)|(?<=[\s>+~])(?=[>+~]|$)/', '*', $candidate);
            $parsed = CssSelectorMatcher::parse($candidate);
            if ( $parsed['supported'] ) break;
        }
        if ( ! $parsed['supported'] ) return null;
        foreach ( $parsed['compounds'] as $index => $compound ) {
            if ( 2 > count($compound['classes']) ) continue;
            $one = static fn (string $class): array => array( 'compounds' => array( array( 'type' => null, 'classes' => array( $class ), 'ids' => array(), 'any' => array() ) + $compound ), 'combinators' => array() );
            $parsed['compounds'][$index]['any'][] = array( 'alternatives' => array_map($one, $compound['classes']), 'specificity' => 0 );
            $parsed['compounds'][$index]['classes'] = array();
        }
        return $parsed;
    }

    /**
     * The classes an element does not have on every device its record names,
     * its captured classes included; null when the record cannot be read.
     *
     * @return list<string>|null
     */
    public static function swappedClasses(DOMElement $element): ?array
    {
        $record = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        if ( ! is_array($record) || array() === $record || $record !== array_filter($record, 'is_string') ) return null;
        $devices = array_values(array_map(SourceDom::tokens(...), $record));
        $recorded = array_unique(array_merge(...$devices));
        $devices[] = array_intersect(SourceDom::classNames($element), $recorded);
        return array_values(array_diff($recorded, array_intersect(...$devices)));
    }

    /**
     * Whether the selector could match if its subject gained one class the
     * document does not use (`.panel.active`), if a captured panel had the
     * classes it was observed to open with (`nav.open ul`), or if a control
     * had toggled the one class no element has (`header.open nav`).
     *
     * @param array<string, mixed> $parsed
     */
    public function selectorAwaitsClass(array $parsed): bool
    {
        if ( array() !== $this->openedPanelClasses() ) {
            $opened = $parsed;
            foreach ( $parsed['compounds'] ?? array() as $index => $compound ) {
                $opened['compounds'][$index]['classes'] = array_values(array_diff($compound['classes'] ?? array(), $this->openedPanelClasses()));
            }
            if ( $opened !== $parsed && $this->selectorCanMatch($opened) ) {
                return true;
            }
        }
        $written = $parsed;
        $removed = array();
        $named = false;
        foreach ( $parsed['compounds'] ?? array() as $index => $compound ) {
            $toggled = array_filter($compound['classes'] ?? array(), $this->isToggledClass(...));
            array_push($removed, ...$toggled);
            $written['compounds'][$index]['classes'] = array_values(array_diff($compound['classes'] ?? array(), $toggled));
            $named = $named || null !== ($compound['type'] ?? null) || array() !== ($compound['ids'] ?? array()) || array() !== $written['compounds'][$index]['classes'];
        }
        if ( $named && 1 === count(array_unique($removed)) && $this->selectorCanMatch($written) ) {
            return true;
        }
        $last = count($parsed['compounds'] ?? array()) - 1;
        $classes = $parsed['compounds'][$last]['classes'] ?? array();
        $absent = array_filter($classes, fn (string $class): bool => ! isset($this->sourceClasses[$class]));
        if ( 1 !== count($absent) || 2 > count($classes) ) {
            return false;
        }
        $parsed['compounds'][$last]['classes'] = array_values(array_diff($classes, $absent));

        return $this->selectorCanMatch($parsed);
    }

    private ?bool $hasDisclosureControl = null;

    /**
     * Whether a class can only come from a script that opens something: no
     * element has it, and a control on the page says it opens and closes one.
     * The scripts themselves need not be here; an import can drop them first.
     */
    public function isToggledClass(string $class): bool
    {
        if ( isset($this->sourceClasses[$class]) ) return false;
        if ( null === $this->hasDisclosureControl ) {
            $this->hasDisclosureControl = false;
            foreach ( $this->sourceElements as $element ) {
                if ( $element->hasAttribute('aria-expanded') ) {
                    $this->hasDisclosureControl = true;
                    break;
                }
            }
        }

        return $this->hasDisclosureControl;
    }

    /** @return list<string> Classes the document's captured panels gain by opening, and its menu items on the pages of their section. */
    private function openedPanelClasses(): array
    {
        if ( null === $this->openedPanelClasses ) {
            $this->openedPanelClasses = array();
            foreach ( $this->sourceElements as $element ) {
                array_push($this->openedPanelClasses, ...SourceDom::tokens($element->getAttribute(RouteStateProjector::CURRENT_SECTION_ATTRIBUTE)));
                array_push($this->openedPanelClasses, ...SourceDom::tokens($element->getAttribute(RouteStateProjector::OPEN_SECTION_ATTRIBUTE)));
                if ( ! $element->hasAttribute('data-blocks-engine-resting-state') ) continue;
                $state = CapturedDialogBlockContract::restingState(json_decode($element->getAttribute('data-blocks-engine-resting-state'), true));
                array_push($this->openedPanelClasses, ...array_diff(SourceDom::tokens((string) ($state['opened']['class'] ?? '')), SourceDom::tokens((string) ($state['closed']['class'] ?? ''))));
            }
        }

        return $this->openedPanelClasses;
    }

    /** @return list<string> Captured devices that some author sheet is limited to. */
    public function captureDevices(): array
    {
        return $this->captureDevices ??= array_values(array_unique(array_merge(...array_map(
            static fn (array $rule): array => $rule['capture_devices'] ?? array(),
            $this->styleRules
        ))));
    }

    /**
     * Rules in source order that declare a property of a family, with the
     * families they declare in first-declaration order. Derived once per
     * installation and family map: a declaration's family never depends on
     * the element asking.
     *
     * @param array<string, string> $propertyFamilies Family name => property pattern.
     * @return list<array{rule: array<string, mixed>, families: list<string>}>
     */
    public function propertyFamilyRules(array $propertyFamilies): array
    {
        $key = serialize($propertyFamilies);
        if ( isset($this->propertyFamilyRules[ $key ]) ) return $this->propertyFamilyRules[ $key ];
        $entries = array();
        foreach ( $this->styleRules as $rule ) {
            $set = array();
            foreach ( array_keys(ArrayField::array($rule, 'declarations')) as $property ) {
                $property = strtolower((string) $property);
                foreach ( $propertyFamilies as $family => $pattern ) {
                    if ( 1 === preg_match($pattern, $property) ) {
                        $set[ $family ] = true;
                    }
                }
            }
            if ( array() !== $set ) $entries[] = array('rule' => $rule, 'families' => array_keys($set));
        }
        return $this->propertyFamilyRules[ $key ] = $entries;
    }

    /**
     * Data predicates in rule, selector and compound order, derived once per installation.
     *
     * @return list<array{selector: string, parsed: array<string, mixed>, names: list<string>}>
     */
    public function dataAttributeSelectorCompounds(): array
    {
        if ( null !== $this->dataAttributeSelectorCompounds ) return $this->dataAttributeSelectorCompounds;
        $entries = array();
        foreach ( $this->styleRules as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                foreach ( $selector['parsed']['compounds'] ?? array() as $compound ) {
                    $names = CssSelectorCompoundInspector::dataAttributeNames($compound);
                    if ( array() === $names ) continue;
                    $entries[] = array(
                        'selector' => $selector['selector'],
                        'parsed' => array_replace($selector['parsed'], array('compounds' => array($compound), 'combinators' => array(), 'pseudo_state_suffix_span' => null)),
                        'names' => $names,
                    );
                }
            }
        }
        return $this->dataAttributeSelectorCompounds = $entries;
    }

    /**
     * Candidate data predicates, in author order. Each entry describes one
     * compound, including compounds originally on the left of a combinator.
     * The caller still checks the match and which attributes it can carry.
     *
     * @return list<array{selector: string, parsed: array<string, mixed>, names: list<string>}>
     */
    public function dataAttributeSelectorCompoundCandidates(DOMElement $element): array
    {
        $this->dataAttributeSelectorCompoundIndex ??= CssSubjectIndex::build(array_map(
            static fn (array $entry): array => $entry + array('parsed_selector' => $entry['parsed']),
            $this->dataAttributeSelectorCompounds()
        ), true);

        $collection = $this->dataAttributeSelectorCompoundCollection ??= CssSelectorMatchCache::uniqueCandidateCollection('data-attribute-selector-compounds');
        return $this->selectorMatchCache()->styleRuleCandidates($element, $collection, $this->dataAttributeSelectorCompoundIndex);
    }

    /**
     * Whole author rules in source order whose subjects could name the element.
     * Unlike the projection index, retain all conditions and unsupported selectors.
     * Use value keys only when the caller matches the selectors as authored.
     * An alternate matcher can see classes absent from the source DOM, so it
     * must read the rules from before selector pruning.
     *
     * @return list<array<string, mixed>>
     */
    public function subjectRuleCandidates(DOMElement $element, bool $attributeValues = false, ?CssSelectorMatchCache $matches = null): array
    {
        $mode = (null !== $matches ? 2 : 0) + (int) $attributeValues;
        $index = $this->subjectRuleCandidateIndexes[$mode] ??= CssSubjectIndex::buildForSelectorLists(
            null !== $matches ? $this->unprunedStyleRules : $this->styleRules,
            static fn (array $rule): array => array_map(
                static fn (array $selector): array => $selector['parsed'] ?? array(),
                $rule['selectors']
            ),
            $attributeValues
        );
        $collection = $this->subjectRuleCandidateCollections[$mode] ??= CssSelectorMatchCache::uniqueCandidateCollection('author-subject-rules');
        return ($matches ?? $this->selectorMatchCache())->styleRuleCandidates($element, $collection, $index);
    }

    /** @var array<string, array<string, mixed>> Properties by element key. */
    private array $subjectVariantProperties = array();

    private ?CssSelectorMatchCache $subjectVariantCache = null;

    private int $subjectVariantRevision = 0;

    /** @var array<string, mixed>|null The rules limited to a device or a condition, by subject. */
    private ?array $subjectVariantIndex = null;

    private string $subjectVariantCollection = '';

    /**
     * The properties, as keys, a rule limited to a device or a condition
     * declares among the element's {@see subjectRuleCandidates()}. Callers
     * ask about one property at a time, and few elements have any.
     *
     * @return array<string, mixed>
     */
    public function subjectVariantProperties(DOMElement $element): array
    {
        $cache = $this->selectorMatchCache();
        if ( $cache !== $this->subjectVariantCache || $cache->revision() !== $this->subjectVariantRevision ) {
            $this->subjectVariantCache = $cache;
            $this->subjectVariantRevision = $cache->revision();
            $this->subjectVariantProperties = array();
        }
        $key = $cache->elementKey($element);
        if ( isset($this->subjectVariantProperties[$key]) ) {
            return $this->subjectVariantProperties[$key];
        }
        if ( null === $this->subjectVariantIndex ) {
            // Most rules hold on every device, so only the others are indexed.
            $this->subjectVariantIndex = CssSubjectIndex::buildForSelectorLists(
                array_values(array_filter($this->styleRules, static fn (array $rule): bool => array() !== ($rule['capture_devices'] ?? array()) || array() !== ($rule['conditions'] ?? array()))),
                static fn (array $rule): array => array_map(
                    static fn (array $selector): array => $selector['parsed'] ?? array(),
                    $rule['selectors']
                ),
                true
            );
            $this->subjectVariantCollection = CssSelectorMatchCache::uniqueCandidateCollection('author-variant-rules');
        }
        $properties = array();
        foreach ( $cache->styleRuleCandidates($element, $this->subjectVariantCollection, $this->subjectVariantIndex) as $rule ) {
            $properties += $rule['declarations'];
        }
        return $this->subjectVariantProperties[$key] = $properties;
    }

    /**
     * Whether saving the element without its content would change what
     * `:empty` answers for it, and an author rule for it asks. Whitespace and
     * elements count as content for `:empty`; comments do not.
     */
    public function emptyingChangesRules(DOMElement $element): bool
    {
        $hasContent = false;
        foreach ( $element->childNodes as $child ) {
            $hasContent = $hasContent || $child instanceof DOMElement || ( $child instanceof \DOMText && '' !== $child->data );
        }
        if ( ! $hasContent ) {
            return false;
        }
        foreach ( $this->subjectRuleCandidates($element) as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                if ( 1 === preg_match('/:empty(?![\w-])/i', (string) ( $selector['selector'] ?? '' )) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether any author selector names this element type, at any place in it. */
    public function namesType(string $tag): bool
    {
        if ( null === $this->namedTypes ) {
            $this->namedTypes = array();
            foreach ( $this->styleRules as $rule ) {
                foreach ( (array) ( $rule['selectors'] ?? array() ) as $candidate ) {
                    $parsed = CssSelectorMatcher::pseudoElementHost((string) ( $candidate['selector'] ?? '' ))['parsed'] ?? $candidate['parsed'] ?? array();
                    foreach ( $parsed['type_spans'] ?? array() as $span ) $this->namedTypes[strtolower((string) $span['name'])] = true;
                }
            }
        }
        return isset($this->namedTypes[$tag]);
    }

    /**
     * Supported, non-pseudo-element selectors whose subject compound names an
     * element type, in rule order, with their (ids, classes, types) weight.
     *
     * @return list<array{parsed: array<string, mixed>, weight: list<int>}>
     */
    public function typeSubjectSelectors(string $tag): array
    {
        if ( null !== $this->typeSubjectSelectors ) return $this->typeSubjectSelectors[$tag] ?? array();
        $selectors = array();
        foreach ( $this->styleRules as $rule ) {
            foreach ( (array) ( $rule['selectors'] ?? array() ) as $candidate ) {
                $parsed = $candidate['parsed'] ?? array();
                if ( ! ( $parsed['supported'] ?? false ) || str_contains((string) ( $candidate['selector'] ?? '' ), '::')
                    || null === ( $type = CssSelectorCompoundInspector::rightmost($parsed['compounds'])['type'] ?? null )
                ) {
                    continue;
                }
                $weight = CssSelectorMatcher::specificityCounts($parsed);
                $selectors[strtolower($type)][] = array( 'parsed' => $parsed, 'weight' => array( $weight['ids'], $weight['classes'], $weight['types'] ) );
            }
        }
        $this->typeSubjectSelectors = $selectors;
        return $selectors[$tag] ?? array();
    }

    /**
     * Selectors only a capture's own replay stylesheet declares. They describe
     * the producer's replay state (an opened panel, a revealed first child),
     * not the author's presentation.
     *
     * @return array<string, true>
     */
    public function captureOnlySelectors(): array
    {
        if ( null !== $this->captureOnlySelectors ) return $this->captureOnlySelectors;
        $capture = array();
        $authored = array();
        foreach ( $this->styleRules as $rule ) {
            foreach ( (array) ( $rule['selectors'] ?? array() ) as $selector ) {
                $selector = is_array($selector) ? ( $selector['selector'] ?? null ) : $selector;
                if ( ! is_string($selector) ) continue;
                if ( empty($rule['capture_only']) ) $authored[trim($selector)] = true;
                else $capture[trim($selector)] = true;
            }
        }
        return $this->captureOnlySelectors = array_diff_key($capture, $authored);
    }

    /** Start logging marker allocations; {@see allocations()} ends the log. */
    public function logAllocations(): void
    {
        $this->allocationLog = array();
    }

    /**
     * Each allocation since {@see logAllocations()} as method, arguments and
     * marker, so a replay can allocate the same markers on another page.
     *
     * @return list<array{0:string,1:list<string>,2:string}>
     */
    public function allocations(): array
    {
        $log = $this->allocationLog ?? array();
        $this->allocationLog = null;
        return $log;
    }

    /** @var list<array{0:string,1:list<string>,2:string}>|null */
    private ?array $allocationLog = null;
    private int $allocationDepth = 0;

    /** @param list<string> $arguments @param \Closure():string $allocate */
    private function logged(string $method, array $arguments, \Closure $allocate): string
    {
        if ( null === $this->allocationLog || 0 < $this->allocationDepth ) {
            return $allocate();
        }
        ++$this->allocationDepth;
        try {
            $marker = $allocate();
        } finally {
            --$this->allocationDepth;
        }
        $this->allocationLog[] = array($method, $arguments, $marker);
        return $marker;
    }

    public function allocateMarker(string $kind): string
    {
        return $this->logged(__FUNCTION__, array($kind), fn (): string => $this->newMarker($kind));
    }

    private function newMarker(string $kind): string
    {
        if ( ! EngineMarker::isDeclaredKind($kind) ) {
            throw new \InvalidArgumentException("Undeclared engine marker kind: {$kind}. Declare it in EngineMarker::DOCUMENT_KINDS.");
        }
        do {
            $marker = 'blocks-engine-' . $kind . '-' . $this->markerSeed . '-' . $this->markerCounter++;
        } while ( $this->markerCollides($marker) );
        return $marker;
    }

    public function allocateStableMarker(string $kind, string $identity): string
    {
        return $this->logged(__FUNCTION__, array($kind, $identity), fn (): string => $this->newStableMarker($kind, $identity));
    }

    private function newStableMarker(string $kind, string $identity): string
    {
        if ( ! EngineMarker::isDeclaredKind($kind) ) {
            throw new \InvalidArgumentException("Undeclared engine marker kind: {$kind}.");
        }
        $seed = substr(hash('sha256', $identity), 0, 12);
        $counter = 0;
        do {
            $marker = 'blocks-engine-' . $kind . '-' . $seed . '-' . $counter++;
        } while ( $this->markerCollides($marker) );
        return $marker;
    }

    /** Whether the document HTML or the combined author CSS already states `$marker`. */
    private function markerCollides(string $marker): bool
    {
        return isset($this->markerCollisionIndex()[$marker]);
    }

    /**
     * One index of the engine-marker text already present in the document HTML
     * and the combined author CSS, so allocating a marker is a hash lookup
     * instead of a scan of both texts per candidate.
     *
     * Every allocated marker is `blocks-engine-` followed by lowercase marker
     * characters (the kind, the hex seed and the decimal counter) and ends in
     * its counter's digits. The texts contain a marker exactly when they
     * contain the prefix and the marker characters after that occurrence run
     * on through the whole marker, so indexing every digit-ending prefix of
     * each such run answers the old str_contains() scan exactly. Sources
     * without the prefix — nearly all of them — build an empty index, and a
     * source reusing engine markers indexes each prefix occurrence, including one
     * nested inside another's run.
     * `$markerCollisionTexts` is written only by the constructor, so the lazy
     * index can never go stale.
     */
    private function markerCollisionIndex(): array
    {
        if ( null !== $this->markerCollisionIndex ) {
            return $this->markerCollisionIndex;
        }
        $index = array();
        foreach ( $this->markerCollisionTexts as $text ) {
            $offset = 0;
            while ( false !== ( $position = strpos($text, 'blocks-engine-', $offset) ) ) {
                $start = $position + strlen('blocks-engine-');
                $run = strspn($text, 'abcdefghijklmnopqrstuvwxyz0123456789-', $start);
                for ( $end = 0; $end < $run; $end++ ) {
                    if ( $text[$start + $end] >= '0' && $text[$start + $end] <= '9' ) {
                        $index[substr($text, $position, strlen('blocks-engine-') + $end + 1)] = true;
                    }
                }
                $offset = $position + 1;
            }
        }
        return $this->markerCollisionIndex = $index;
    }

    /**
     * A per-element marker named from what can tell the element apart rather
     * than from the compiled document.
     *
     * A rule arm naming a marker applies to every element that carries it in
     * any document that loads the rule. With document-seeded markers, a
     * stylesheet shared by N pages therefore projected to N different texts.
     * Here the seed hashes the author CSS identity, the document type, the
     * element's subtree (observable attributes and text presence for semantic,
     * RichText and table targets; full text for other marker contracts), and
     * every ancestor, with its siblings and position wherever a positional
     * selector observes them (positionalParents()). Two
     * documents give one element the same marker only when all of that
     * agrees, so every author selector sees the same element in both and a
     * rule projected for one of them is correct for the other.
     *
     * Around the element, a class or id attribute is reduced to what author
     * CSS can observe of it: the class and id tokens it names, and the outcome
     * of each `[class…=…]` / `[id…=…]` predicate. An ancestor's `data-*`
     * attribute that no selector names keeps its name only. CMS pages stamp per-page
     * tokens on the body and the content wrappers (`page-id-12`, `post-12`);
     * keeping them would give shared chrome a different marker on every page.
     * A native control beside text joins its line, so a control target also
     * hashes the siblings {@see LayoutParticipation::lineSiblingIdentity()}.
     *
     * (`:has()` could observe any part of the document, but the source
     * matcher never evaluates it, so no marker or rule arm depends on it.)
     *
     * Without a resolvable source element the document seed is used.
     */
    public function allocateContextMarker(string $kind, string $path): string
    {
        return $this->logged(__FUNCTION__, array($kind, $path), function () use ($kind, $path): string {
            $element = '' === $path ? null : $this->sourceElementAtPath($path);
            if ( null === $element ) {
                return $this->allocateMarker($kind);
            }
            return $this->allocateStableMarker(
                $kind,
                "context\0" . $kind . "\0\0" . $this->contextIdentity($element) . "\0" . $this->subtreeHash($element, in_array($kind, array('semantic', 'richtext', 'table'), true))
                    . ('table' === $kind ? "\0" . self::captionPresence($element) : '')
                    . ('control' === $kind ? LayoutParticipation::lineSiblingIdentity($element) : '')
            );
        });
    }

    /**
     * What author CSS can observe of an element's place in its document: the
     * author CSS, the document type, and the ancestor chain {@see contextHash()}.
     */
    public function contextIdentity(DOMElement $element): string
    {
        return $this->authorCssIdentity . "\0" . $this->documentTypeIdentity($element) . "\0" . $this->contextHash($element);
    }

    /**
     * CSS inputs observable by a journal, including inherited/custom properties
     * on every ancestor. Match vectors retain positional and sibling context
     * without hashing unrelated siblings or page-wide stylesheet identities.
     * Null means the selector/dependency surface is not safe to share.
     */
    public function journalIdentity(DOMElement $element): ?string
    {
        $tree = \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache::parse($this->combinedCss);
        if ( ! $tree->recoverable ) return null;
        $this->journalAtRuleIdentity ??= hash('sha256', serialize($this->journalAtRules($tree)));
        $index = $this->journalSelectorIndex ??= $this->buildJournalSelectorIndex();
        if ( false === $index ) {
            // The established whole-CSS context remains safe for selectors
            // whose observable context we cannot narrow.
            $this->journalStylesheetIdentity ??= hash('sha256', serialize($this->stylesheetAssets));
            return hash('sha256', $this->contextIdentity($element) . "\0" . $this->journalStylesheetIdentity);
        }
        $nodes = array($element);
        foreach ( $element->getElementsByTagName('*') as $node ) $nodes[] = $node;
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) $nodes[] = $parent;
        // Only selectors whose subject a node carries can match it; node
        // indexes accumulate in node order, as a full scan records them.
        $matches = array();
        foreach ( $nodes as $nodeIndex => $node ) {
            foreach ( CssSubjectIndex::entries($node, $index, $this->selectorMatchCache()) as $entry ) {
                if ( CssSelectorMatcher::matches($node, $entry['rule']['parsed'], true, $this->selectorMatchCache())['matches'] ) {
                    $matches[$entry['rule']['rule']][$entry['rule']['selector']][] = $nodeIndex;
                }
            }
        }
        ksort($matches);
        $rules = array();
        foreach ( $matches as $ruleIndex => $selectorMatches ) {
            ksort($selectorMatches);
            $rule = $this->styleRules[$ruleIndex];
            $selectors = array();
            foreach ( $selectorMatches as $selectorIndex => $nodeIndexes ) $selectors[] = array($rule['selectors'][$selectorIndex]['selector'], $nodeIndexes);
            // Asset URL values are inputs, not a reason to decline. The
            // prepared stylesheet supplies rebased URLs; ChromeJournal's
            // page digest keys inline relative URLs by their resolved targets.
            $rules[] = array($selectors, $rule['declarations'], $rule['conditions'] ?? array(), $rule['capture_only'] ?? false, $rule['capture_devices'] ?? array());
        }
        return hash('sha256', serialize(array($this->documentTypeIdentity($element), $this->journalAtRuleIdentity, $rules)));
    }

    /**
     * Subject index over every journal selector, each entry naming its rule
     * and selector position. False when a selector cannot be narrowed, which
     * holds for every element, so journal identity falls back to whole CSS.
     *
     * @return array<string, mixed>|false
     */
    private function buildJournalSelectorIndex(): array|false
    {
        $index = array('universal' => array(), 'ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array(), 'total' => 0);
        $order = 0;
        foreach ( $this->styleRules as $ruleIndex => $rule ) {
            foreach ( $rule['selectors'] as $selectorIndex => $selector ) {
                $parsed = $selector['parsed'];
                if ( ! ($parsed['supported'] ?? false) ) $parsed = $selector['direct_child_parsed'] ?? array();
                if ( ! ($parsed['supported'] ?? false) ) $parsed = CssSelectorMatcher::parse(self::withoutSimplePseudos($selector['selector']));
                if ( ! ($parsed['supported'] ?? false) ) {
                    // View-transition state cannot match a static document.
                    // Limit this exemption to an unambiguous root subject;
                    // other unsupported selectors retain the safe fallback.
                    if ( 1 === preg_match('/^(?::root|html):active-view-transition$/i', trim($selector['selector'])) ) continue;
                    return false;
                }
                CssSubjectIndex::insert($index, CssSubjectIndex::buckets($parsed), array('order' => $order++, 'rule' => array('rule' => $ruleIndex, 'selector' => $selectorIndex, 'parsed' => $parsed)));
            }
        }
        $index['total'] = $order;
        return $index;
    }

    /**
     * Non-selector dependencies in source order (not a sorted set: layer,
     * import and duplicate definition order can change the cascade). Grouping
     * conditions stay attached to opaque blocks; style rules already carry
     * media/supports/container/layer conditions in styleRules.
     *
     * @return list<mixed>
     */
    private function journalAtRules(\Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree $tree, int $scope = -1): array
    {
        $dependencies = array();
        foreach ( $tree->rules($scope) as $rule ) {
            $prelude = trim(\Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::withoutComments(substr($tree->source, $rule['start'], $rule['boundary'] - $rule['start'])));
            if ( ! str_starts_with($prelude, '@') ) continue;
            if ( '{' === $tree->source[$rule['boundary']]
                && preg_match('/^@(media|supports|container|layer)\b/i', $prelude, $match)
            ) {
                $children = $this->journalAtRules($tree, $rule['boundary']);
                // Even an empty layer establishes cascade order.
                if ( array() !== $children || 'layer' === strtolower($match[1]) ) $dependencies[] = array($prelude, $children);
            } else {
                $dependencies[] = substr($tree->source, $rule['start'], $rule['end'] - $rule['start'] + 1);
            }
        }
        return $dependencies;
    }

    /**
     * The marker standing for a source tag, named from the tag alone. Every
     * element of the tag carries it, and a type selector means the same thing
     * in any stylesheet on any page, so pages under different author CSS
     * project a shared stylesheet's type rules to the same text. Shared-chrome
     * extraction does not treat these markers as chrome hooks
     * (SharedChromeStylesheets::project()), so a type rule
     * from one page's own stylesheet is never lifted into a global asset.
     */
    public function allocateTagMarker(string $tagName): string
    {
        return $this->allocateStableMarker('source-' . $tagName, "tag\0" . $tagName);
    }

    public function sourceElementAtPath(string $path): ?DOMElement
    {
        $document = $this->sourceBody->ownerDocument;
        if ( ! $document instanceof \DOMDocument ) {
            return null;
        }
        $this->sourceXPath ??= new \DOMXPath($document);
        $nodes = @$this->sourceXPath->query($path);
        if ( false === $nodes || 1 !== $nodes->length ) {
            return null;
        }
        $node = $nodes->item(0);
        return $node instanceof DOMElement && $node->getNodePath() === $path ? $node : null;
    }

    /**
     * The selector with each argument-free pseudo-class and pseudo-element
     * (`:hover`, `:disabled`, `::before`, vendor names) made neutral. Dropping
     * a condition only widens what a selector matches, so the result's matches
     * cover every element the original could reach, in any state.
     */
    private static function withoutSimplePseudos(string $selector): string
    {
        $out = '';
        for ( $i = 0, $length = strlen($selector); $i < $length; ++$i ) {
            if ( '\\' === $selector[ $i ] ) {
                $out .= substr($selector, $i++, 2);
            } elseif ( '[' === $selector[ $i ] || '(' === $selector[ $i ] ) {
                $close = \Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::matchingClose($selector, $i) ?? $length - 1;
                $out .= substr($selector, $i, $close - $i + 1);
                $i = $close;
            } elseif ( preg_match('/\G::?[a-z-]++(?!\()/Ai', $selector, $match, 0, $i) ) {
                $out .= ':where(*)';
                $i += strlen($match[0]) - 1;
            } else {
                $out .= $selector[ $i ];
            }
        }
        return $out;
    }

    private function documentTypeIdentity(DOMElement $element): string
    {
        $type = $element->ownerDocument?->doctype;
        return null === $type ? '' : $type->name . "\0" . $type->publicId . "\0" . $type->systemId;
    }

    /**
     * What author CSS can observe of an attribute: the `.name` and `#name`
     * tokens it names, every `[class…=…]` / `[id…=…]` predicate, and the
     * names of the attributes any selector reads.
     *
     * @return array{classes: array<string, true>, ids: array<string, true>, attributes: array<string, true>, predicates: list<array{attribute: string, operator: string, value: string, insensitive: bool}>, raw: bool}
     */
    private function markerContextPolicy(): array
    {
        if ( null !== $this->markerContextPolicy ) {
            return $this->markerContextPolicy;
        }
        $css = $this->combinedCss;
        $policy = array( 'classes' => array(), 'ids' => array(), 'attributes' => array(), 'predicates' => array(), 'raw' => false );
        // Any `.name` / `#name` token, escapes resolved. Over-collecting (a
        // hex colour, a file extension) only keeps a token that is harmless.
        if ( preg_match_all('/([.#])((?:[A-Za-z0-9_\x80-\xff-]|\\\\.)+)/s', $css, $tokens, PREG_SET_ORDER) ) {
            foreach ( $tokens as $token ) {
                if ( 1 === preg_match('/\\\\[0-9a-fA-F]/', $token[2]) ) {
                    // A hex escape can spell any token; keep every token.
                    $policy['raw'] = true;
                    continue;
                }
                $policy['.' === $token[1] ? 'classes' : 'ids'][strtolower(stripslashes($token[2]))] = true;
            }
        }
        if ( preg_match_all('/\[\s*(?:[^\s\]|=]*\|)?((?:[^\s\]=~|^$*\\\\]|\\\\.)+)/s', $css, $names) ) {
            foreach ( $names[1] as $name ) {
                if ( 1 === preg_match('/\\\\[0-9a-fA-F]/', $name) ) {
                    $policy['raw'] = true;
                    continue;
                }
                $policy['attributes'][strtolower(stripslashes($name))] = true;
            }
        }
        if ( preg_match_all('/\[\s*(class|id)\s*([~|^$*]?)=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\]]*))\s*([is]?)\s*\]/i', $css, $attributes, PREG_SET_ORDER) ) {
            foreach ( $attributes as $attribute ) {
                $key = strtolower($attribute[1]) . $attribute[2] . "\0" . $attribute[3] . ($attribute[4] ?? '') . ($attribute[5] ?? '') . "\0" . strtolower($attribute[6] ?? '');
                $policy['predicates'][$key] = array(
                    'attribute' => strtolower($attribute[1]),
                    'operator' => $attribute[2],
                    'value' => stripslashes($attribute[3] . ($attribute[4] ?? '') . ($attribute[5] ?? '')),
                    'insensitive' => 'i' === strtolower($attribute[6] ?? ''),
                );
            }
        }
        $policy['predicates'] = array_values($policy['predicates']);
        return $this->markerContextPolicy = $policy;
    }

    /** Whether `$value` satisfies one CSS attribute-selector predicate. */
    private static function attributePredicate(string $value, string $operator, string $expected, bool $insensitive): bool
    {
        if ( $insensitive ) {
            $value = strtolower($value);
            $expected = strtolower($expected);
        }
        return match ( $operator ) {
            '' => $value === $expected,
            '~' => '' !== $expected && 1 !== preg_match('/\s/', $expected) && in_array($expected, SourceDom::tokens($value), true),
            '|' => $value === $expected || str_starts_with($value, $expected . '-'),
            '^' => '' !== $expected && str_starts_with($value, $expected),
            '$' => '' !== $expected && str_ends_with($value, $expected),
            '*' => '' !== $expected && str_contains($value, $expected),
            default => false,
        };
    }

    /**
     * The element's start tag. With `$observable` its class and id keep only
     * what author CSS can observe of them, plus whether it is empty. In the
     * `$context` of another element its unread `data-*` values go too.
     */
    private function startTagIdentity(DOMElement $element, bool $observable = false, bool $context = false): string
    {
        if ( $observable ) {
            $this->observableIdentities ??= new \SplObjectStorage();
            $known = $this->observableIdentities[$element] ?? array();
            if ( isset($known[(int) $context]) ) return $known[(int) $context];
        }
        $tag = strtolower($element->tagName);
        $attributes = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isEvidenceAttribute($attribute->nodeName)
                || \Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::GLYPH_COLOR === strtolower($attribute->nodeName)
            ) continue;
            $attributes[strtolower($attribute->nodeName)] = (string) $attribute->nodeValue;
        }
        if ( $observable ) {
            // An empty style attribute (left behind by scripts) styles nothing.
            if ( isset($attributes['style']) && '' === trim($attributes['style']) ) {
                unset($attributes['style']);
            }
            // Which item is current varies by route while the resting menu is
            // shared, so route state never renames a context marker.
            unset($attributes['aria-current']);
            if ( isset($attributes['class']) ) {
                $classes = SourceDom::tokens($attributes['class']);
                $attributes['class'] = implode(' ', array_diff($classes, SourceClassIdentity::routeState($element)));
            }
            $attributes["\0empty"] = $element->hasChildNodes() ? '0' : '1';
            $policy = $this->markerContextPolicy();
            if ( ! $policy['raw'] ) {
                $predicates = '';
                foreach ( $policy['predicates'] as $predicate ) {
                    $value = $attributes[$predicate['attribute']] ?? null;
                    $predicates .= null !== $value && self::attributePredicate($value, $predicate['operator'], $predicate['value'], $predicate['insensitive']) ? '1' : '0';
                }
                $attributes["\0predicates"] = $predicates;
                if ( isset($attributes['class']) ) {
                    $named = array_filter(
                        SourceDom::tokens($attributes['class']),
                        fn (string $class): bool => isset($policy['classes'][strtolower($class)])
                    );
                    sort($named);
                    $attributes['class'] = implode(' ', array_unique($named));
                }
                if ( isset($attributes['id']) && ! isset($policy['ids'][strtolower($attributes['id'])]) ) {
                    $attributes['id'] = '';
                }
                // A record's own data (`data-record="42"`) differs on every
                // page. Conversion can read an element's own values, so only
                // the elements around it give theirs up.
                if ( $context ) {
                    foreach ( $attributes as $name => $value ) {
                        if ( str_starts_with($name, 'data-') && ! str_starts_with($name, 'data-blocks-engine-') && ! isset($policy['attributes'][$name]) ) {
                            $attributes[$name] = '';
                        }
                    }
                }
            }
        }
        ksort($attributes);
        $identity = $tag . "\0" . json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ( $observable ) {
            $known[(int) $context] = $identity;
            $this->observableIdentities[$element] = $known;
        }
        return $identity;
    }

    /**
     * The elements whose children's order author CSS observes: the parent of
     * any element matched by a selector up to a compound that reads its
     * position (a structural pseudo-class) or its neighbours (either side of
     * `+` / `~`). A positional rule elsewhere on the page observes nothing
     * around other elements.
     *
     * @return \SplObjectStorage<DOMElement, true>
     */
    private function positionalParents(): \SplObjectStorage
    {
        if ( null !== $this->positionalParents ) {
            return $this->positionalParents;
        }
        $parents = new \SplObjectStorage();
        $cache = new CssSelectorMatchCache();
        $read = array();
        foreach ( $this->styleRules as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                $parsed = ($selector['parsed']['supported'] ?? false) ? $selector['parsed'] : ($selector['direct_child_parsed'] ?? array());
                if ( ! ($parsed['supported'] ?? false) ) {
                    continue;
                }
                $compounds = $parsed['compounds'];
                $combinators = $parsed['combinators'];
                foreach ( $compounds as $index => $compound ) {
                    $sibling = in_array($combinators[$index - 1] ?? '', array('+', '~'), true) || in_array($combinators[$index] ?? '', array('+', '~'), true);
                    if ( ! $sibling && CssSelectorMatcher::dependsOnlyOnSubject(array('supported' => true, 'compounds' => array($compound), 'combinators' => array())) ) {
                        continue;
                    }
                    $prefix = array('supported' => true, 'compounds' => array_slice($compounds, 0, $index + 1), 'combinators' => array_slice($combinators, 0, $index));
                    // Rules sharing the part up to here find the same elements.
                    $key = serialize($prefix);
                    if ( isset($read[$key]) ) {
                        continue;
                    }
                    $read[$key] = true;
                    $walks = array();
                    foreach ( $this->positionedCandidates($prefix) as $candidate ) {
                        ++self::$neighbourCandidateReads;
                        $parent = $candidate->parentNode;
                        if ( $parent instanceof DOMElement && ! isset($parents[$parent]) && CssSelectorMatcher::matches($candidate, $prefix, false, $cache, $walks)['matches'] ) {
                            $parents[$parent] = true;
                        }
                    }
                }
            }
        }
        return $this->positionalParents = $parents;
    }

    /**
     * Elements that can match a selector, in no particular order. A subject
     * with no name of its own (`.list > :nth-child(3)`) is read from the
     * children of its named parent instead of from the whole page.
     *
     * @param array<string, mixed> $parsed
     * @return list<DOMElement>
     */
    private function positionedCandidates(array $parsed): array
    {
        $compounds = $parsed['compounds'];
        $own = $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($compounds));
        $holders = null === $own && '>' === ($parsed['combinators'][count($compounds) - 2] ?? null)
            ? $this->compoundCandidates($compounds[count($compounds) - 2])
            : null;
        if ( null === $holders ) {
            return $own ?? $this->sourceElements;
        }
        // The indexes hold the body's descendants; the body and its ancestors
        // are parents too.
        for ( $holder = $this->sourceBody; $holder instanceof DOMElement; $holder = $holder->parentNode ) {
            $holders[] = $holder;
        }
        $children = array();
        foreach ( $holders as $holder ) {
            foreach ( $holder->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    $children[] = $child;
                }
            }
        }
        return $children;
    }

    /** @var list<array<string, mixed>>|null */
    private ?array $neighbourReadingSelectors = null;

    /** @return list<array<string, mixed>> Parses whose match reads more than the subject and its ancestors. */
    private function neighbourReadingSelectors(): array
    {
        $reading = array();
        foreach ( $this->styleRules as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                $parsed = ($selector['parsed']['supported'] ?? false) ? $selector['parsed'] : ($selector['direct_child_parsed'] ?? array());
                if ( ($parsed['supported'] ?? false) && ! CssSelectorMatcher::dependsOnlyOnAncestors($parsed) && $this->selectorCanMatch($parsed) ) {
                    $reading[serialize($parsed)] = $parsed;
                }
            }
        }
        return array_values($reading);
    }

    /**
     * Whether every other element would match the same author selectors with
     * this one gone: none reads it as a neighbour, counts it or finds it inside.
     */
    public function isUnreadByOtherElements(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( null === $parent ) {
            return true;
        }
        $own = new \SplObjectStorage();
        foreach ( array( $element, ...SourceDom::descendantElements($element) ) as $node ) {
            $own[$node] = true;
        }
        // A selector reading only ancestors and siblings can tell just inside
        // the parent that one of its children is gone.
        $near = new \SplObjectStorage();
        if ( $parent instanceof DOMElement ) {
            foreach ( SourceDom::descendantElements($parent) as $node ) {
                $near[$node] = true;
            }
        }
        $watched = array();
        foreach ( $this->neighbourReadingSelectors ??= $this->neighbourReadingSelectors() as $parsed ) {
            $local = $parent instanceof DOMElement && CssSelectorMatcher::readsOnlyAncestorsAndSiblings($parsed);
            $candidates = $local ? $this->positionedCandidates($parsed) : $this->selectorCandidates($parsed);
            $others = array_filter($candidates, static fn (DOMElement $candidate): bool => ! isset($own[$candidate]) && ( ! $local || isset($near[$candidate]) ));
            if ( array() !== $others ) {
                self::$neighbourCandidateReads += count($others);
                $watched[] = array( $parsed, $others, CssSelectorMatcher::filterMatching($others, $parsed, true) );
            }
        }
        $next = $element->nextSibling;
        $parent->removeChild($element);
        try {
            foreach ( $watched as [$parsed, $others, $matched] ) {
                if ( $matched !== CssSelectorMatcher::filterMatching($others, $parsed, true) ) {
                    return false;
                }
            }
            return true;
        } finally {
            $parent->insertBefore($element, $next);
        }
    }

    /**
     * Whether author CSS may tell that the element is gone from among its
     * siblings: a rule reads the position or the neighbours of something that
     * could be the element or a sibling, in this or another state.
     */
    public function omissionMayBeObserved(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return true;
        }
        $children = 0;
        foreach ( $parent->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                ++$children;
                if ( $this->neighboursMayBeRead($child) ) {
                    return true;
                }
            }
        }

        // Without its only element, the parent itself may become `:empty`.
        return 1 === $children && $this->neighboursMayBeRead($parent);
    }

    /**
     * Whether an author rule may read the element's position or neighbours: a
     * structural pseudo-class, either side of `+` / `~`, or `:has()`. Unlike
     * {@see self::positionalParents()} this counts rules that match nothing
     * yet, since moving or omitting an element can make them match. Names are
     * read from the selector text: one shared class, id or attribute is enough
     * for a compound, and one that names nothing could be any element where
     * its ancestors could be the element's.
     */
    public function neighboursMayBeRead(DOMElement $element): bool
    {
        foreach ( $this->neighbourReaders ??= $this->collectNeighbourReaders() as [$compounds, $combinators] ) {
            if ( self::chainMayReach($element, $compounds, $combinators, count($compounds) - 1) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $compounds
     * @param list<string> $combinators
     */
    private static function chainMayReach(DOMElement $element, array $compounds, array $combinators, int $index): bool
    {
        return self::compoundMayBe($element, $compounds[$index]) && self::ancestorsMayReach($element, $compounds, $combinators, $index);
    }

    /**
     * Whether the compounds before `$index` could be the element's ancestors.
     *
     * @param list<string> $compounds
     * @param list<string> $combinators
     */
    private static function ancestorsMayReach(DOMElement $element, array $compounds, array $combinators, int $index): bool
    {
        // Siblings share their ancestors, so a compound before `+` or `~`
        // leaves those before it to be found where the element is.
        while ( in_array($combinators[$index - 1] ?? null, array( '+', '~' ), true) ) {
            --$index;
        }
        $combinator = $combinators[$index - 1] ?? null;
        if ( ! in_array($combinator, array( ' ', '>' ), true) ) {
            return true;
        }
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( self::chainMayReach($ancestor, $compounds, $combinators, $index - 1) ) {
                return true;
            }
            if ( '>' === $combinator ) {
                return false;
            }
        }

        return false;
    }

    private static function compoundMayBe(DOMElement $element, string $compound): bool
    {
        if ( str_contains($compound, '\\') ) {
            return true;
        }
        if ( 1 === preg_match('/^[a-z][\w-]*/i', $compound, $type) && strtolower($type[0]) !== strtolower($element->tagName) ) {
            return false;
        }
        if ( 0 === preg_match_all('/[.#][\w-]+|\[[\w-]+/', $compound, $named) ) {
            return true;
        }

        return array() !== array_intersect($named[0], self::selectorNames($element));
    }

    /** @return list<string> The element's classes, id and attributes as a compound names them. */
    private static function selectorNames(DOMElement $element): array
    {
        $names = array_map(static fn (string $class): string => '.' . $class, SourceDom::classNames($element));
        $names[] = '#' . trim(SourceDom::attr($element, 'id'));
        foreach ( $element->attributes as $attribute ) {
            $names[] = '[' . $attribute->nodeName;
        }

        return $names;
    }

    /**
     * The author selector that may read other neighbours once `$folded`, the
     * boxes a single-child wrapper folds into, innermost included, stand in
     * the wrapper's place among its siblings; null when none can. They lose
     * the position of an only child, and their names gain the wrapper's
     * neighbours. A side on which the wrapper has no sibling reads the same
     * before and after, and so does a compound that already names the wrapper
     * itself. Names count as in {@see self::neighboursMayBeRead()}, so rules
     * that match nothing yet count too.
     *
     * @param \Closure(): list<DOMElement> $foldedBoxes Resolved only when a rule reads a side the wrapper has siblings on.
     */
    public function neighbourRuleChangedByFold(DOMElement $wrapper, \Closure $foldedBoxes): ?string
    {
        $sides = ( null !== $wrapper->previousElementSibling ? self::READS_BEFORE : 0 )
            | ( null !== $wrapper->nextElementSibling ? self::READS_AFTER : 0 );
        if ( 0 === $sides ) {
            return null;
        }
        $folded = null;
        foreach ( $this->neighbourReaders ??= $this->collectNeighbourReaders() as [$compounds, $combinators, $reads, $positional, $selector] ) {
            if ( 0 === ( $reads & $sides ) ) {
                continue;
            }
            $folded ??= $foldedBoxes();
            $last = count($compounds) - 1;
            $namesWrapper = self::compoundNames($wrapper, $compounds[$last]);
            foreach ( $folded as $element ) {
                if ( ! self::compoundMayBe($element, $compounds[$last]) ) {
                    continue;
                }
                if ( ( $positional && self::chainMayReach($element, $compounds, $combinators, $last) )
                    || ( ! $namesWrapper && self::ancestorsMayReach($wrapper, $compounds, $combinators, $last) ) ) {
                    return $selector;
                }
            }
        }

        return null;
    }

    /** Whether the element carries every name of the compound, where {@see self::compoundMayBe()} asks for one. */
    private static function compoundNames(DOMElement $element, string $compound): bool
    {
        if ( str_contains($compound, '\\') || ! self::compoundMayBe($element, $compound) ) {
            return false;
        }
        preg_match_all('/[.#][\w-]+|\[[\w-]+/', $compound, $named);

        return array() === array_diff($named[0], self::selectorNames($element));
    }

    /**
     * Each compound whose position or neighbours a rule reads, with those
     * before it, all without their arguments; the sides it reads siblings
     * on, whether by position, and the selector it comes from.
     *
     * @return list<array{0: list<string>, 1: list<string>, 2: int, 3: bool, 4: string}>
     */
    private function collectNeighbourReaders(): array
    {
        $readers = array();
        // Of an attribute only the name counts; a value could change.
        $collect = static function ( string $selector, string $source, bool $all = false ) use ( &$collect, &$readers ): void {
            $followsSibling = 1 === preg_match('/^\s*[+~]/', $selector);
            $selector = (string) preg_replace(array( '/\[\s*([\w-]+)[^\]]*\]/', '/\[(?![\w-]+\])[^\]]*\]/' ), array( '[$1]', '' ), $selector);
            if ( 1 !== preg_match(self::NEIGHBOUR_READER, $selector) && ! $all ) {
                return;
            }
            $tokens = CssSelectorTokenizer::tokenize(ltrim($selector, " \t\n\r\f>+~"));
            if ( ! $tokens['supported'] ) {
                $readers['*'] = array( array( '*' ), array(), self::READS_BEFORE | self::READS_AFTER, true, $source );
                return;
            }
            $plain = array_map(static function ( string $compound ): string {
                do {
                    $compound = (string) preg_replace('/\([^()]*\)/', '', $compound, -1, $removed);
                } while ( 0 < $removed );
                return $compound;
            }, $tokens['compounds']);
            // Nothing precedes or contains the root element, so a selector
            // that puts it after a combinator (`*:first-child+html .x`, an old
            // browser hack) matches nothing, whatever folds.
            if ( array() !== preg_grep('/^html(?![\w-])|:root(?![\w-])/i', array_slice($plain, 1)) ) {
                return;
            }
            foreach ( $tokens['compounds'] as $index => $compound ) {
                $beside = array_intersect(array( $tokens['combinators'][$index - 1] ?? '', $tokens['combinators'][$index] ?? '' ), array( '+', '~' ));
                if ( $all || array() !== $beside || 1 === preg_match(self::NEIGHBOUR_READER, $compound) ) {
                    $position = self::positionSides($compound);
                    $reads = $position
                        | ( ( 0 === $index && $followsSibling ) || in_array($tokens['combinators'][$index - 1] ?? '', array( '+', '~' ), true) ? self::READS_BEFORE : 0 )
                        | ( in_array($tokens['combinators'][$index] ?? '', array( '+', '~' ), true) || 1 === preg_match('/:has\((?:[^()]*,)?\s*[+~]/i', $compound) ? self::READS_AFTER : 0 );
                    $reader = array( array_slice($plain, 0, $index + 1), array_slice($tokens['combinators'], 0, $index), $reads, 0 !== $position );
                    $readers[json_encode($reader)] = array( ...$reader, $source );
                }
            }
            // `:has()` reads whatever its argument names, wherever that is.
            preg_match_all('/:has(\((?:[^()]++|(?1))*\))/i', $selector, $relations);
            foreach ( $relations[1] as $argument ) {
                foreach ( CssStylesheetTransformer::splitSelectorList(substr($argument, 1, -1)) ?? array( '*' ) as $relative ) {
                    $collect($relative, $source, true);
                }
            }
        };
        ( new CssStylesheetTransformer() )->visitStyleRules($this->combinedCss, static function ( string $prelude ) use ( $collect, &$readers ): void {
            if ( 1 !== preg_match(self::NEIGHBOUR_READER, $prelude) ) {
                return;
            }
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            if ( null === $selectors ) {
                $readers['*'] = array( array( '*' ), array(), self::READS_BEFORE | self::READS_AFTER, true, $prelude );
            }
            foreach ( $selectors ?? array() as $selector ) {
                $collect($selector, trim($selector));
            }
        });

        return array_values($readers);
    }

    /** The sides a compound's own pseudo-classes read siblings on, those in its arguments included. */
    private static function positionSides(string $compound): int
    {
        // The argument of `:has()` names other elements, collected apart.
        $compound = (string) preg_replace('/:has(\((?:[^()]++|(?1))*\))/i', '', $compound);
        $sides = 1 === preg_match('/:(?:first|only)-(?:child|of-type)|:nth-(?:child|of-type)/i', $compound) ? self::READS_BEFORE : 0;
        $sides |= 1 === preg_match('/:(?:last|only)-(?:child|of-type)|:nth-last-/i', $compound) ? self::READS_AFTER : 0;
        // A sibling combinator inside `:is()` or `:not()` may read either side.
        $arguments = (string) preg_replace('/:nth-[\w-]+\([^()]*\)/i', '', $compound);

        return 1 === preg_match('/[+~]/', $arguments) ? self::READS_BEFORE | self::READS_AFTER : $sides;
    }

    /**
     * The element's ancestor chain as author CSS can observe it. At a level
     * whose children's order a positional selector observes, the siblings and
     * the position among them count too.
     */
    private function contextHash(DOMElement $element): string
    {
        $this->contextHashes ??= new \SplObjectStorage();
        if ( isset($this->contextHashes[$element]) ) {
            return $this->contextHashes[$element];
        }
        $parent = $element->parentNode;
        $prefix = ( $parent instanceof DOMElement ? $this->contextHash($parent) : '' ) . "\0";
        if ( $parent instanceof DOMElement && isset($this->positionalParents()[$parent]) ) {
            $this->siblingIdentities ??= new \SplObjectStorage();
            $this->siblingPositions ??= new \SplObjectStorage();
            if ( ! isset($this->siblingIdentities[$parent]) ) {
                $siblings = array();
                foreach ( $parent->childNodes as $child ) {
                    if ( $child instanceof DOMElement ) {
                        $this->siblingPositions[$child] = count($siblings);
                        $siblings[] = $this->startTagIdentity($child, true, true);
                    }
                }
                $identityList = implode("\0", $siblings);
                // Keep existing marker names for ordinary lists. For large
                // lists, bind every position to one digest of the same bytes
                // instead of hashing the full group for each child.
                $this->siblingIdentities[$parent] = strlen($identityList) * count($siblings) > 8 * 1024 * 1024
                    ? "\0siblings\0" . hash('sha256', $identityList)
                    : $identityList;
            }
            // Hash the same bytes without rebuilding or copying the sibling list.
            $context = hash_init('sha256');
            hash_update($context, $prefix . ($this->siblingPositions[$element] ?? -1) . "\0");
            hash_update($context, $this->siblingIdentities[$parent]);
            $hash = hash_final($context);
        } else {
            $hash = hash('sha256', $prefix . $this->startTagIdentity($element, true, true));
        }
        $this->contextHashes[$element] = $hash;
        return $hash;
    }

    /** A blank caption places nothing, so the table's own rules can differ by it. */
    private static function captionPresence(DOMElement $table): string
    {
        $caption = SourceDom::firstChildElement($table, 'caption');
        return null !== $caption && '' !== trim($caption->textContent) ? 'caption' : '';
    }

    /** Semantic targets need CSS-observable text presence, not prose identity. */
    private function subtreeHash(DOMElement $element, bool $ignoreText = false): string
    {
        $cache = $ignoreText
            ? ($this->selectorSubtreeHashes ??= new \SplObjectStorage())
            : ($this->subtreeHashes ??= new \SplObjectStorage());
        if ( isset($cache[$element]) ) {
            return $cache[$element];
        }
        $parts = array($this->startTagIdentity($element, true));
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $parts[] = $this->subtreeHash($child, $ignoreText);
            } elseif ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
                // CSS can distinguish an empty element, but cannot select by
                // prose. Including text here gives identical repeated labels
                // separate markers and repeats their selectors on every route.
                if ( ! $ignoreText || '' !== (string) $child->nodeValue ) {
                    $parts[] = $ignoreText ? '#text' : '#text:' . (string) $child->nodeValue;
                }
            }
        }
        $hash = hash('sha256', implode("\0", $parts));
        $cache[$element] = $hash;
        return $hash;
    }

    /** @param list<string> $avoidTexts */
    public static function allocateSiteMarker(string $kind, array $avoidTexts): string
    {
        $prefix = EngineMarker::SPECIFICITY_PREFIXES[$kind] ?? 'blocks-engine-' . $kind . '-site-';
        $collisions = array();
        foreach ($avoidTexts as $text) {
            preg_match_all('/' . preg_quote($prefix, '/') . '([0-9]+)/', $text, $matches);
            foreach ($matches[1] as $digits) {
                // prefix1 also occurs in prefix12; leading zeroes only block zero.
                $length = '0' === $digits[0] ? 1 : min(strlen($digits), strlen((string) PHP_INT_MAX));
                for ($size = 1; $size <= $length; ++$size) $collisions[substr($digits, 0, $size)] = true;
            }
        }
        $suffix = 0;
        while (isset($collisions[$suffix])) ++$suffix;
        return $prefix . $suffix;
    }

    public function selectorMatchCache(): CssSelectorMatchCache
    {
        return $this->selectorMatchCache ??= new CssSelectorMatchCache();
    }

    public function releaseSelectorMatchCache(): CssSelectorMatchCache
    {
        $cache = $this->selectorMatchCache();
        $this->selectorMatchCache = null;
        return $cache;
    }

    public function hasSelectorMatches(string $selector): bool { return array_key_exists($selector, $this->selectorMatches); }
    /** @return list<DOMElement> */
    public function selectorMatches(string $selector): array { return $this->selectorMatches[$selector] ?? array(); }
    /** @param list<DOMElement> $matches @return list<DOMElement> */
    public function rememberSelectorMatches(string $selector, array $matches): array
    {
        return $this->selectorMatches[$selector] = $matches;
    }

    /**
     * The node path of a source element, read once per element. Like the
     * remembered selector matches it serves, it treats the analyzed source as
     * fixed; every projected rule otherwise re-walks a match's siblings.
     */
    public function sourcePath(DOMElement $element): string
    {
        $this->sourcePaths ??= new \WeakMap();
        return $this->sourcePaths[$element] ??= $element->getNodePath() ?? '';
    }

    /** Read node paths again after source elements were removed. */
    public function forgetSourcePaths(): void
    {
        $this->sourcePaths = null;
    }

    /** @var \WeakMap<DOMElement, string>|null */
    private ?\WeakMap $sourcePaths = null;

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function selectorCandidates(array $parsed): array
    {
        return $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array())) ?? $this->sourceElements;
    }

    /**
     * Elements that can match a subject compound, read from its smallest
     * keyed index. A subject keyed only inside an `:is()`/`:where()` group
     * matches through one of the group's alternatives, so it unions their
     * candidates. Null when the compound has no key.
     *
     * @param array<string, mixed> $rightmost
     * @return list<DOMElement>|null
     */
    private function compoundCandidates(array $rightmost): ?array
    {
        $candidates = array();
        foreach ( $rightmost['ids'] ?? array() as $id ) {
            // A projected captured dialog stands in for the id's holder through
            // its editor anchor class, so it is a candidate for the id too.
            $candidates[] = array_merge($this->sourceElementsById[$id] ?? array(), $this->sourceElementsByClass[EngineMarker::editorAnchorClass((string) $id)] ?? array());
        }
        foreach ( $rightmost['classes'] ?? array() as $class ) {
            $candidates[] = $this->sourceElementsByClass[$class] ?? array();
        }
        if ( is_string($rightmost['type'] ?? null) && '' !== $rightmost['type'] ) {
            $candidates[] = $this->sourceElementsByTag[strtolower($rightmost['type'])] ?? array();
        }
        foreach ( $rightmost['attributes'] ?? array() as $attribute ) {
            $name = strtolower((string) ($attribute['name'] ?? ''));
            if ( '' !== $name ) {
                $candidates[] = $this->sourceElementsByAttribute($name);
            }
        }
        if ( array() !== $candidates ) {
            usort($candidates, static fn (array $left, array $right): int => count($left) <=> count($right));
            return $candidates[0];
        }
        foreach ( $rightmost['any'] ?? array() as $group ) {
            $union = array();
            foreach ( $group['alternatives'] ?? array() as $alternative ) {
                $compounds = $alternative['compounds'] ?? array();
                $keyed = array() === $compounds ? null : $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($compounds));
                if ( null === $keyed ) {
                    continue 2;
                }
                foreach ( $keyed as $element ) {
                    $union[spl_object_id($element)] = $element;
                }
            }
            if ( array() !== ($group['alternatives'] ?? array()) ) {
                return array_values($union);
            }
        }
        return null;
    }

    /** @return list<DOMElement> */
    private function sourceElementsByAttribute(string $name): array
    {
        if ( isset($this->sourceElementsByAttribute[$name]) ) {
            return $this->sourceElementsByAttribute[$name];
        }

        return $this->sourceElementsByAttribute[$name] = array_values(array_filter(
            $this->sourceElements,
            static fn (DOMElement $element): bool => $element->hasAttribute($name)
        ));
    }

    /** @param array<string, mixed> $parsed */
    public function selectorCanMatch(array $parsed): bool
    {
        foreach ( $parsed['compounds'] ?? array() as $compound ) {
            if ( is_string($compound['type'] ?? null) && '' !== $compound['type'] && ! isset($this->sourceTags[strtolower($compound['type'])]) ) {
                return false;
            }
            foreach ( $compound['ids'] ?? array() as $id ) {
                if ( ! isset($this->sourceIds[$id]) && ! isset($this->sourceElementsByClass[EngineMarker::editorAnchorClass((string) $id)]) ) {
                    return false;
                }
            }
            foreach ( $compound['classes'] ?? array() as $class ) {
                if ( ! isset($this->sourceClasses[$class]) ) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return array{universal: list<array<string, mixed>>, ids: array<string, list<array<string, mixed>>>, classes: array<string, list<array<string, mixed>>>, tags: array<string, list<array<string, mixed>>>, attributes: array<string, list<array<string, mixed>>>, total: int} */
    public function styleRuleCandidateIndex(): array
    {
        return $this->styleRuleCandidateIndex ??= $this->buildStyleRuleCandidateIndex();
    }

    /** @return array<string, mixed> Candidates for matching unchanged author selectors. */
    public function styleRuleMatchIndex(): array
    {
        return $this->styleRuleMatchIndex ??= $this->buildStyleRuleCandidateIndex(static fn (): bool => true);
    }

    /**
     * Value keys are safe only for selectors whose attribute predicates the
     * caller matches unchanged. Other selectors retain name-based buckets.
     *
     * @param (callable(string): bool)|null $canIndexAttributeValues
     * @return array{universal: list<array<string, mixed>>, ids: array<string, list<array<string, mixed>>>, classes: array<string, list<array<string, mixed>>>, tags: array<string, list<array<string, mixed>>>, attributes: array<string, list<array<string, mixed>>>, total: int}
     */
    public function buildStyleRuleCandidateIndex(?callable $canIndexAttributeValues = null): array
    {
        $index = CssSubjectIndex::build(array());
        foreach ($this->styleRuleCandidateEntries() as $entry) {
            $selector = $entry['rule'];
            $buckets = CssSubjectIndex::buckets($selector['parsed'], true, null !== $canIndexAttributeValues && $canIndexAttributeValues($selector['selector']));
            CssSubjectIndex::insert($index, $buckets, $entry);
            ++$index['total'];
        }
        return $index;
    }

    /** @return iterable<array{order: int, sequence: int, rule: array<string, mixed>}> */
    public function styleRuleCandidateEntries(): iterable
    {
        $sequence = 0;
        foreach ( $this->styleRules as $rule ) {
            if ( ! self::rendersOnScreen($rule['conditions'] ?? array()) ) {
                continue;
            }
            foreach ( $rule['selectors'] as $selectorIndex => $selector ) {
                $parsed = $selector['parsed'];
                // Candidates exist to be matched. A selector this matcher cannot
                // evaluate, in either its authored or direct-child form, never
                // matches an element, so it is not a candidate for one.
                if ( ! ($parsed['supported'] ?? false) && ! ($selector['direct_child_parsed']['supported'] ?? false) ) {
                    continue;
                }
                yield array(
                    'order' => $rule['order'],
                    'sequence' => $sequence++,
                    'rule' => array_merge($selector, array('declarations' => $rule['declarations'], 'rule_order' => $rule['order'], 'key' => $rule['order'] . ':' . $selectorIndex, 'source_path' => $rule['source_path'] ?? '', 'source_hash' => $rule['source_hash'] ?? '')),
                );
            }
        }
    }

    /**
     * Whether a rule under these conditions can paint on a screen. A rule
     * inside `@media print` states nothing about any rendered viewport, so
     * it describes no element the screen shows.
     *
     * @param array<int, string> $conditions
     */
    private static function rendersOnScreen(array $conditions): bool
    {
        foreach ( $conditions as $condition ) {
            if ( 1 === preg_match('/^@media\s+(.+)$/is', trim((string) $condition), $media) && ! MediaCondition::targetsScreen($media[1]) ) {
                return false;
            }
        }
        return true;
    }

    private function recordSelectorSignals(DOMElement $element): void
    {
        $this->sourceTags[strtolower($element->tagName)] = true;
        $classAttribute = $element->getAttribute('class');
        if ( '' !== trim($classAttribute) ) {
            $this->sourceClassAttributes[$classAttribute] = true;
        }
        $id = $element->getAttribute('id');
        if ( '' !== $id ) {
            $this->sourceIds[$id] = true;
        }
        foreach ( SourceDom::tokens($element->getAttribute('class')) as $class ) {
            if ( '' !== $class ) {
                $this->sourceClasses[$class] = true;
            }
        }
    }
}
