<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationEvidenceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/** Explicit per-transform inputs for authored stylesheet projection. */
final class AuthorStylesheetProjectionContext
{
    private ?bool $emitsCssOwnedFlex = null;

    private ?bool $colorsTrailAtImport = null;

    /** @var list<string>|null */
    private ?array $restingPanelClasses = null;
    /** @var list<string>|null */
    private ?array $swappedDeviceClasses = null;
    /** @var array{controls: list<\DOMElement>, classes: array<array-key, true>, matches: CssSelectorMatchCache}|null */
    private ?array $deviceControls = null;

    /** @var array<string, bool> Text => whether the emitted markup holds it. */
    private array $emitted = array();

    /** @var \WeakMap<\DOMElement, string> */
    private \WeakMap $paths;

    /** @var list<array{0: \DOMElement, 1: list<string>|null}>|null */
    private ?array $namedControls = null;

    public function __construct(
        public readonly AuthorStyleAnalysis $authorStyles,
        public readonly SourceStyleResolutionState $sourceStyles,
        public readonly AuthorSelectorProjectionState $selectorProjections,
        public readonly TransformationEvidenceState $evidence,
        public readonly bool $keepAuthorClassSelectors = false,
        public ProjectedSelectorBindings $bindings = new ProjectedSelectorBindings(),
        public readonly string $emittedMarkup = '',
        public readonly ContentBoxRestatements $contentBoxRestatements = new ContentBoxRestatements(),
        // A fragment compiled apart from its pages (a shared shell) owns only
        // the rules reaching its own elements; each page projects the rest.
        public readonly bool $onlyMatchedRules = false,
        // Site plans restore route-owned body attributes; standalone block
        // fragments have no native document metadata consumer.
        public readonly bool $nativeDocumentContext = false,
        public readonly bool $selectedDocumentVisibility = false
    ) {
        $this->paths = new \WeakMap();
    }

    /**
     * The element's node path, the key of every source-path fact. Projection
     * never changes the source document, and rules ask for the same elements
     * over and over, so libxml walks each element's ancestors once.
     */
    public function pathOf(\DOMElement $element): string
    {
        return $this->paths[$element] ??= $element->getNodePath() ?? '';
    }

    /**
     * The links and native buttons of the source, each with the runs that name
     * it ({@see SelectorNameRuns::naming()}), listed once: every selector the
     * matcher cannot read is checked against them.
     *
     * @return list<array{0: \DOMElement, 1: list<string>|null}>
     */
    public function namedControls(): array
    {
        if ( null === $this->namedControls ) {
            $this->namedControls = array();
            foreach ( $this->authorStyles->sourceBody()->getElementsByTagName('*') as $element ) {
                if ( 'a' === strtolower($element->tagName) || FormControlClassifier::isNativeButton($element) ) {
                    $this->namedControls[] = array( $element, SelectorNameRuns::naming($element) );
                }
            }
        }
        return $this->namedControls;
    }

    /** @return list<string> Classes a captured press of this page takes off an element. */
    public function restingPanelClasses(): array
    {
        return $this->restingPanelClasses ??= $this->emits(CapturedPanelClassProjector::ATTRIBUTE)
            ? CapturedPanelClassProjector::restingClasses($this->authorStyles->sourceBody())
            : array();
    }

    /**
     * Links and buttons that another captured device gives classes, or that
     * stand in an element it gives some, and those classes.
     *
     * @return array{controls: list<\DOMElement>, classes: array<array-key, true>, matches: CssSelectorMatchCache}
     */
    public function deviceControls(): array
    {
        if ( null === $this->deviceControls ) {
            $controls = $classes = array();
            // Matches a control as if it had the classes of all its devices.
            $matches = new CssSelectorMatchCache();
            if ( $this->emits(CaptureEvidence::DEVICE_CLASS) ) {
                $around = new \SplObjectStorage();
                foreach ( $this->authorStyles->sourceBody()->getElementsByTagName('*') as $element ) {
                    $added = ! $element->hasAttribute(CaptureEvidence::DEVICE_CLASS) ? array()
                        : array_values(array_diff(AuthorStyleAnalysis::swappedClasses($element) ?? array(), SourceDom::classNames($element)));
                    if ( array() !== $added ) $matches->assumeClasses($element, $added);
                    // What a device adds to the element and everything around it.
                    $parent = $element->parentNode;
                    $around[$element] = array_fill_keys($added, true) + ($parent instanceof \DOMElement && isset($around[$parent]) ? $around[$parent] : array());
                    if ( array() === $around[$element] || '' === $this->selectorProjections->controlMarker($this->authorStyles->sourcePath($element)) ) continue;
                    $controls[] = $element;
                    $classes += $around[$element];
                }
            }
            $this->deviceControls = array( 'controls' => $controls, 'classes' => $classes, 'matches' => $matches );
        }
        return $this->deviceControls;
    }

    /**
     * Classes some captured device does not have on an element
     * ({@see CaptureEvidence::DEVICE_CLASS}); the theme swaps them there.
     *
     * @return list<string>
     */
    public function swappedDeviceClasses(): array
    {
        if ( null === $this->swappedDeviceClasses ) {
            $swapped = array();
            if ( $this->emits(CaptureEvidence::DEVICE_CLASS) ) {
                foreach ( $this->authorStyles->sourceBody()->getElementsByTagName('*') as $element ) {
                    if ( ! $element->hasAttribute(CaptureEvidence::DEVICE_CLASS) ) continue;
                    $swapped += array_fill_keys(array_intersect(AuthorStyleAnalysis::swappedClasses($element) ?? array(), SourceDom::classNames($element)), true);
                }
            }
            $this->swappedDeviceClasses = array_map('strval', array_keys($swapped));
        }
        return $this->swappedDeviceClasses;
    }

    /**
     * Whether the emitted markup holds this text, scanned once: every rule
     * and selector asks for the same few classes, over the whole page.
     */
    public function emits(string $text): bool
    {
        return $this->emitted[$text] ??= str_contains($this->emittedMarkup, $text);
    }

    /**
     * The class a table's block carries, or none when the table was not saved
     * as a Table block: one kept as Custom HTML still answers to its own
     * selectors.
     */
    public function savedTableMarker(\DOMElement $table): string
    {
        $marker = $this->selectorProjections->tableMarker($this->pathOf($table));

        return '' !== $marker && 1 === preg_match('/' . preg_quote($marker, '/') . '(?!\d)/', $this->emittedMarkup) ? $marker : '';
    }

    /** {@see AuthorLayoutOwnership::emitsCssOwnedFlex()} over the emitted markup, scanned once. */
    public function emitsCssOwnedFlex(): bool
    {
        return $this->emitsCssOwnedFlex ??= AuthorLayoutOwnership::emitsCssOwnedFlex($this->emittedMarkup);
    }

    /**
     * Whether the emitted markup already puts a text colour on a breadcrumb
     * trail or a block around it. The author rules for the trail's text
     * override that imported colour and still must.
     */
    public function colorsTrailAtImport(): bool
    {
        if ( null !== $this->colorsTrailAtImport ) {
            return $this->colorsTrailAtImport;
        }
        if ( ! str_contains($this->emittedMarkup, 'wp:breadcrumbs') ) {
            return $this->colorsTrailAtImport = true;
        }
        // The trail is a dynamic block: only its comment is in the markup.
        $trails = ( new \DOMXPath(HtmlSerialization::parseFragment($this->emittedMarkup)) )->query('//comment()[contains(., " wp:breadcrumbs ")]');
        foreach ( false === $trails ? array() : $trails as $trail ) {
            if ( 1 === preg_match('/"(?:textColor|text)":/', $trail->nodeValue ?? '') ) {
                return $this->colorsTrailAtImport = true;
            }
            for ( $node = $trail->parentNode; $node instanceof \DOMElement; $node = $node->parentNode ) {
                if ( SourceDom::hasClass($node, 'has-text-color') ) {
                    return $this->colorsTrailAtImport = true;
                }
            }
        }
        return $this->colorsTrailAtImport = false;
    }
}
