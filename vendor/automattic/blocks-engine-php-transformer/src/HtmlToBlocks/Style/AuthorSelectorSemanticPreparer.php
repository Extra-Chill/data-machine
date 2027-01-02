<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredLabelBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use DOMElement;

/** Prepares source identities needed to project author selectors onto canonical blocks. */
final class AuthorSelectorSemanticPreparer
{
    /** @var list<string> Executable source scripts outside the body DOM, such as head runtimes. */
    private array $runtimeScriptSources = array();

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier $sourceElementClassifier,
        private readonly AuthorSelectorSemanticContext $context,
        private readonly StylesheetAnalysisComposer $stylesheetAnalysisComposer,
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerAnalysisCache $analysisCache
    ) {}

    /**
     * @param array<string, mixed> $options
     * @param \SplObjectStorage<DOMElement, true>|null $unshown Elements that leave the document before conversion.
     */
    public function prepare(
        string $html,
        string $staticCss,
        DOMElement $sourceBody,
        array $options,
        HtmlTransformerSession $session,
        ?\SplObjectStorage $unshown = null
    ): void {
        $stylesheetAssets = $this->stylesheetAnalysisComposer->authorStylesheetAssetsFromOptions($options);
        if ( array() === $stylesheetAssets ) {
            $stylesheetAssets = $this->stylesheetAnalysisComposer->inlineAuthorStylesheetAssets($html);
            $staticCss = trim($staticCss);
            if ( '' !== $staticCss ) {
                $stylesheetAssets[] = array(
                    'path' => 'static-style.css',
                    // static_css predates explicit source assets and reports as
                    // inline-style in the public fallback provenance contract.
                    'source_path' => 'inline-style',
                    'content' => $staticCss,
                    'source_hash' => hash('sha256', $staticCss),
                    'media' => '',
                    'type' => '',
                );
            }
        }
        $combinedAuthorCss = array() === $stylesheetAssets
            ? $this->stylesheetAnalysisComposer->combinedAuthorStylesheet($html, $staticCss)
            : implode("\n\n", array_map(
                \Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::closedAtEnd(...),
                array_column(array_filter($stylesheetAssets, static fn(array $asset): bool => StylesheetActivation::active($asset)), 'content')
            ));
        $authorStyles = new AuthorStyleAnalysis($html, $combinedAuthorCss, $stylesheetAssets, $sourceBody, $unshown);
        $this->runtimeScriptSources = array_values(array_filter(
            array_column($session->runtimeBehaviorState()->runtimeProjectionScriptAssets(), 'content'),
            'is_string'
        ));
        $authorStyles->siteSelectorPruner = ($options['site_selector_pruner'] ?? null) instanceof \Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner ? $options['site_selector_pruner'] : null;
        $session->installAuthorStyleAnalysis($authorStyles);
        $sourceStyles = $session->sourceStyleResolutionState();
        $projections = $session->authorSelectorProjectionState();
        $sourceStyles->setFormLayoutCss($combinedAuthorCss);
        $this->discoverRuntimeAttributeSelectorPaths($options, $sourceStyles, $authorStyles, $projections);

        if ( '' === $combinedAuthorCss ) {
            return;
        }

        $authorAnalysis = $this->stylesheetAnalysisComposer->composedAuthorSelectorAnalysis(
            $this->stylesheetAnalysisComposer->authorStylesheetPayloads($html, $staticCss, $authorStyles),
            $authorStyles->siteSelectorPruner
        );
        $authorStyleRules = $authorAnalysis['rules'];
        if ($authorStyles->hasDeviceOverlay) $authorStyles->installOverlayStyleRules($authorStyleRules);
        $authorSelectors = array_merge(...array_column($authorStyleRules, 'selectors'));
        foreach ( array_keys($authorAnalysis['source_tags']) as $tagName ) {
            $projections->ensureTagMarker($tagName);
        }
        $this->discoverAuthorControlPaths($authorSelectors, $authorStyles, $projections);
        $applicableAuthorStyleRules = array();
        $stateStyleRules = array();
        $hasStateRule = false;
        foreach ( $authorStyleRules as $rule ) {
            $selectors = $rule['selectors'];
            $rule['selectors'] = array_values(array_filter(
                $selectors,
                static fn (array $selector): bool => $authorStyles->selectorCanMatch($selector['parsed'])
            ));
            if ( array() !== $rule['selectors'] ) {
                $applicableAuthorStyleRules[] = $rule;
            }
            if ( count($selectors) > count($rule['selectors']) ) {
                $rule['selectors'] = array_values(array_filter(
                    $selectors,
                    static fn (array $selector): bool => $authorStyles->selectorCanMatch($selector['parsed']) || $authorStyles->selectorAwaitsClass($selector['parsed'])
                ));
                $hasStateRule = $hasStateRule || array() !== $rule['selectors'];
            }
            if ( array() !== $rule['selectors'] ) {
                $stateStyleRules[] = $rule;
            }
        }
        $authorStyles->installStyleRules($applicableAuthorStyleRules, $hasStateRule ? $stateStyleRules : null, $authorStyles->rulesNamingSwappedClasses($authorStyleRules), $authorStyles->rulesColoringOtherStates($authorStyleRules), $authorStyleRules);
        $sourceStyles->retainMatchableRules(static function (array $rule) use ($sourceStyles, $authorStyles): bool {
            $parsed = $sourceStyles->parsedSelector((string) ($rule['selector'] ?? ''));
            return null === $parsed || ! ($parsed['supported'] ?? false) || $authorStyles->selectorCanMatch($parsed)
                || self::isDocumentRootTypeSelector($parsed);
        });
        $this->discoverAuthorInlineSemanticPaths($authorSelectors, $authorStyles, $projections);
        $this->discoverInlineLayoutCarrierPaths($authorSelectors, $authorStyles, $projections);
        $this->discoverAuthorAttributePaths($authorSelectors, $authorStyles, $projections);
        $this->discoverAuthorRootChildPaths($authorSelectors, $authorStyles, $projections);
        $this->discoverAuthorTablePaths($authorSelectors, $authorStyles, $projections);
        $this->discoverConvertedSiblingPaths($authorSelectors, $authorStyles, $projections);
        $matchCache = $authorStyles->releaseSelectorMatchCache();
        $this->analysisCache->authorSelectorClassTokenBuilds += $matchCache->classTokenBuilds;
        $this->analysisCache->authorSelectorClassTokenHits += $matchCache->classTokenHits;
        $this->analysisCache->authorSelectorAttributeReads += $matchCache->attributeReads;
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function matchingSourceElements(AuthorStyleAnalysis $authorStyles, string $selector, array $parsed): array
    {
        if ( $authorStyles->hasSelectorMatches($selector) ) {
            ++$this->analysisCache->authorSelectorMatchResultHits;
            return $authorStyles->selectorMatches($selector);
        }
        ++$this->analysisCache->authorSelectorMatchResultBuilds;
        if ( ! $authorStyles->selectorCanMatch($parsed) ) {
            return $authorStyles->rememberSelectorMatches($selector, array());
        }
        $matches = CssSelectorMatcher::filterMatching($authorStyles->selectorCandidates($parsed), $parsed, true, $authorStyles->selectorMatchCache());
        return $authorStyles->rememberSelectorMatches($selector, $matches);
    }

    /**
     * A lone `html` compound. Body-only analysis documents do not keep the
     * root element, yet its rules still own document facts such as the root
     * font size that `rem` resolves against (TypographyResolver::documentRootFontSize()).
     * They match no element in a body-rooted document.
     *
     * @param array<string, mixed> $parsed
     */
    private static function isDocumentRootTypeSelector(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        return 1 === count($compounds) && 'html' === strtolower((string) ($compounds[0]['type'] ?? ''));
    }

    /** @param array<string, mixed> $parsed */
    public static function isRootChildSelector(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        $combinators = $parsed['combinators'] ?? array();
        $last = count($compounds) - 1;

        return $last >= 1
            && 'body' === strtolower((string) ($compounds[$last - 1]['type'] ?? ''))
            && '>' === ($combinators[$last - 1] ?? '');
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverAuthorControlPaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        foreach ( $authorSelectors as $authorSelector ) {
            $selector = $authorSelector['selector'];
            $parsed = $authorSelector['parsed'];
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $matches = $this->matchingSourceElements($authorStyles, $selector, $parsed);
            if ( array() === $matches ) {
                $rightmost = $parsed['rightmost_compound_span'] ?? null;
                if ( is_array($rightmost) ) {
                    $leafSelector = substr($selector, (int) $rightmost['start']);
                    $leafParsed = CssSelectorMatcher::parse($leafSelector);
                    if ( $leafParsed['supported'] ) {
                        $matches = $this->matchingControls($authorStyles, $leafSelector, $leafParsed);
                    }
                }
            }
            $controls = array_filter(
                $matches,
                static fn (DOMElement $element): bool => in_array(strtolower($element->tagName), array( 'a', 'button' ), true)
            );
            foreach ( $controls as $control ) {
                $path = $control->getNodePath() ?? '';
                if ( '' !== $path ) {
                    $projections->markControlPath($path);
                }
            }
        }
    }

    /**
     * The links and buttons a selector matches. Most stylesheets name far more
     * boxes than controls, so the other elements are not matched at all.
     *
     * @param array<string, mixed> $parsed
     * @return list<DOMElement>
     */
    private function matchingControls(AuthorStyleAnalysis $authorStyles, string $selector, array $parsed): array
    {
        $compounds = $parsed['compounds'] ?? array();
        $subject = array() === $compounds ? array() : $compounds[array_key_last($compounds)];
        // A `:has()` can exhaust the step limit, which drops every match.
        if ( $authorStyles->hasSelectorMatches($selector) || ! empty($subject['has']) ) {
            return $this->matchingSourceElements($authorStyles, $selector, $parsed);
        }
        if ( ! $authorStyles->selectorCanMatch($parsed) ) {
            return array();
        }
        $controls = array();
        foreach ( $authorStyles->selectorCandidates($parsed) as $element ) {
            if ( in_array(strtolower($element->tagName), array( 'a', 'button' ), true) ) $controls[] = $element;
        }

        return CssSelectorMatcher::filterMatching($controls, $parsed, true, $authorStyles->selectorMatchCache());
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverAuthorInlineSemanticPaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        $staysOnParentLine = new \WeakMap();
        foreach ( $authorSelectors as $authorSelector ) {
            $host = CssSelectorMatcher::pseudoElementHost($authorSelector['selector']);
            $selector = $host['selector'] ?? $authorSelector['selector'];
            $parsed = $host['parsed'] ?? $authorSelector['parsed'];
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                // Empty icon spans retain their source element rather than
                // becoming a RichText mark; no new carrier is needed for them.
                if (null !== $host && !$element->hasChildNodes()) continue;
                $inlineTag = strtolower($element->tagName);
                if ( $this->context->lowersCanvasToGroup($element) ) {
                    $projections->ensureSemanticMarker($authorStyles->sourcePath($element));
                    continue;
                }
                // Only inline content gets a semantic path; skip the rest first.
                if ( ! $this->sourceElementClassifier->isInlineContentElement($inlineTag) ) {
                    continue;
                }
                $path = $element->getNodePath() ?? '';
                $directChildSelector = '>' === ($parsed['combinators'][count($parsed['combinators']) - 1] ?? null);
                $directAuthorLayoutItem = $directChildSelector && $this->context->authorLayoutOwnership->isDirectChildOfAuthorOwnedLayout($element);
                // Format tags lose their class hooks in RichText too. Contextual
                // selectors need the same source-addressed projection as spans.
                $compounds = $parsed['compounds'] ?? array();
                $contextualFormat = count($compounds) > 1
                    && array() !== array_intersect(SourceDom::tokens(SourceDom::attr($element, 'class')), $compounds[array_key_last($compounds)]['classes'] ?? array())
                    && in_array($inlineTag, array( 'strong', 'b', 'em', 'i', 'mark', 'small', 'sub', 'sup' ), true);
                // A link or button of phrasing content keeps the element itself.
                $control = SourceDom::ancestorElement($element, 'a') ?? SourceDom::ancestorElement($element, 'button');
                $emptyBlock = $this->context->lowersToEmptyBlock($element)
                    && ! ( $control instanceof DOMElement && $this->sourceElementClassifier->hasOnlyPhrasingChildren($control) );
                if ( ! $this->sourceElementClassifier->isInlineContentElement($inlineTag) || (! in_array($inlineTag, array( 'span', 'font' ), true) && ! $contextualFormat && ! $directAuthorLayoutItem && ! $emptyBlock) ) {
                    continue;
                }
                if ( '' === $path ) {
                    continue;
                }
                $listItem = SourceDom::ancestorElement($element, 'li');
                $structuralListItem = $listItem instanceof DOMElement && $this->context->isStructuralListItem($listItem);
                if ( $listItem instanceof DOMElement && ! $structuralListItem && self::richTextSelectorNeedsHook($parsed) ) {
                    $marker = $projections->ensureRichTextMarker($path);
                    $element->setAttribute('data-blocks-engine-richtext-marker', $marker);
                } elseif ( 'span' === $inlineTag && $this->isPhrasingWithinSummary($element) && self::richTextSelectorNeedsHook($parsed) ) {
                    // A summary's content becomes core's RichText summary or
                    // accordion title, never blocks of its own, whatever
                    // layout the source summary gave its children.
                    $marker = $projections->ensureRichTextMarker($path);
                    $element->setAttribute('data-blocks-engine-richtext-marker', $marker);
                } elseif ( 'span' === $inlineTag
                    && SourceDom::ancestorElement($element, 'label') instanceof DOMElement
                    && self::richTextSelectorNeedsHook($parsed)
                ) {
                    // A label's text is emitted by the input block's RichText
                    // label carrier. Keep selector-addressable inline spans on
                    // that carrier even when their authored block display made
                    // them look like independent layout wrappers in source.
                    $marker = $projections->ensureRichTextMarker($path);
                    $element->setAttribute('data-blocks-engine-richtext-marker', $marker);
                } elseif ( $directAuthorLayoutItem
                    || ($structuralListItem && self::richTextSelectorNeedsHook($parsed)
                        && ! ($staysOnParentLine[$element] ??= $this->inlineStaysOnParentLine($element)))
                    || $emptyBlock
                    || $this->context->requiresIndependentSemanticWrapper($element)
                ) {
                    $projections->ensureSemanticMarker($path);
                } elseif ( self::richTextSelectorNeedsHook($parsed) ) {
                    $marker = $projections->ensureRichTextMarker($path);
                    $element->setAttribute('data-blocks-engine-richtext-marker', $marker);
                }
            }
        }
    }

    private function inlineStaysOnParentLine(DOMElement $element): bool
    {
        ++$this->analysisCache->inlineSemanticLineChecks;
        return $this->sourceElementClassifier->hasOnlyPhrasingChildren($element) && $this->context->staysOnParentLine($element);
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverInlineLayoutCarrierPaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        // The decision reads only the element and state this pass does not
        // write, so an element many selectors match is decided once.
        $decided = array();
        foreach ( $authorSelectors as $authorSelector ) {
            if ( ! $authorSelector['parsed']['supported'] ) {
                continue;
            }
            foreach ( $this->matchingSourceElements($authorStyles, $authorSelector['selector'], $authorSelector['parsed']) as $element ) {
                $path = $element->getNodePath() ?? '';
                if ( isset($decided[$path]) ) {
                    continue;
                }
                $decided[$path] = true;
                $parentPath = $element->parentNode instanceof DOMElement ? ($element->parentNode->getNodePath() ?? '') : '';
                if ( '' !== $path
                    && $this->context->authorLayoutOwnership->requiresStandaloneInlineLayoutLeaf($element)
                    && ! $this->isPhrasingWithinHeading($element)
                    && ! $this->isPhrasingWithinSummary($element)
                    && ! $this->isPhrasingWithinPhrasingQuote($element)
                    && ! $this->isQuoteCitation($element)
                    && ! $projections->isControlPath($parentPath)
                    && ! ('' !== $projections->richTextMarker($path) && SourceDom::ancestorElement($element, 'label') instanceof DOMElement)
                ) {
                    $projections->markInlineLayoutCarrierPath($path);
                }
            }
        }
    }

    /**
     * A blockquote whose children are all phrasing content lowers to one
     * paragraph holding that content as RichText, like a heading. A
     * block-display span in it stays a RichText run, so its rules must reach
     * that run's hook instead of a carrier paragraph that is never emitted.
     */
    private function isPhrasingWithinPhrasingQuote(DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $tag = strtolower($parent->tagName);
            if ( 'blockquote' === $tag ) {
                foreach ( $parent->childNodes as $child ) {
                    if ( $child instanceof DOMElement
                        && ! in_array(strtolower($child->tagName), array( 'cite', 'footer', 'br' ), true)
                        && ! $this->sourceElementClassifier->isInlineContentElement(strtolower($child->tagName)) ) {
                        return false;
                    }
                }
                return true;
            }
            if ( ! $this->sourceElementClassifier->isInlineContentElement($tag) ) {
                return false;
            }
        }

        return false;
    }

    /**
     * Quote lowering consumes a blockquote's first child cite, footer or
     * figcaption as the core/quote citation, which renders as a native <cite>
     * rather than an inline-layout carrier paragraph.
     */
    private function isQuoteCitation(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || 'blockquote' !== strtolower($parent->tagName) ) {
            return false;
        }
        foreach ( $parent->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'cite', 'footer', 'figcaption' ), true) ) {
                return $child->isSameNode($element);
            }
        }
        return false;
    }

    /**
     * Whether an element sits inside a published device document: the
     * nearest device-document root also carries the document-scope evidence
     * that keeps the device gate on the output wrapper.
     */
    private static function insidePublishedDeviceDocument(DOMElement $element): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) ) {
                return self::isPublishedDeviceDocument($node);
            }
        }
        return false;
    }

    /** Whether an element is a device document whose gate stays on the output wrapper. */
    private static function isPublishedDeviceDocument(DOMElement $element): bool
    {
        return $element->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) && $element->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE);
    }

    /**
     * Whether a subject in site chrome needs an ancestor outside that chrome
     * to match a dropped attribute. Another page can hold the same header
     * without that ancestor, and a marker on this page's copy alone would make
     * them two headers.
     *
     * @param array<string, mixed> $parsed
     */
    private static function chromeContextVaries(DOMElement $element, array $parsed): bool
    {
        $outside = array();
        $chrome = false;
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( in_array(strtolower($node->tagName), array( 'header', 'footer', 'nav' ), true) ) {
                $chrome = true;
                $outside = array();
                continue;
            }
            $outside[] = $node;
        }
        if ( ! $chrome ) {
            return false;
        }
        $compounds = $parsed['compounds'] ?? array();
        $combinators = $parsed['combinators'] ?? array();
        $node = $element;
        for ( $index = count($compounds) - 2; $index >= 0; --$index ) {
            $combinator = $combinators[$index] ?? '';
            if ( '+' === $combinator || '~' === $combinator ) {
                continue;
            }
            // The nearest match, so an outer one counts only when needed.
            $predicate = array_replace($parsed, array( 'compounds' => array( $compounds[$index] ), 'combinators' => array() ));
            do {
                $node = $node->parentNode;
            } while ( '>' !== $combinator && $node instanceof DOMElement && ! CssSelectorMatcher::matches($node, $predicate)['matches'] );
            if ( ! $node instanceof DOMElement ) {
                return true;
            }
            $dropped = array_diff(
                CssSelectorCompoundInspector::dataAttributeNames($compounds[$index]),
                array( CaptureEvidence::DEVICE_DOCUMENT, EngineMarker::DEVICE_SCOPE_ATTRIBUTE )
            );
            if ( array() !== $dropped && in_array($node, $outside, true) ) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverAuthorAttributePaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        $markerSelectors = self::selectorsNeedingSubjectMarkers($authorStyles);
        $seen = array();
        foreach ( $authorSelectors as $authorSelector ) {
            if ( isset($seen[$authorSelector['selector']]) ) continue;
            $seen[$authorSelector['selector']] = true;
            $pseudoHost = CssSelectorMatcher::pseudoElementHost($authorSelector['selector']);
            $selector = $pseudoHost['selector'] ?? $authorSelector['selector'];
            $parsed = $pseudoHost['parsed'] ?? $authorSelector['parsed'];
            // Current-route paint is projected onto Core's runtime item. A
            // captured attribute marker would become part of the anchor's
            // identity before navigation lowering can publish its subjects.
            if ($projections->selectsCurrentNavigationState($authorSelector['selector'])) {
                $matches = $this->matchingSourceElements($authorStyles, $selector, $parsed);
                $navigationOnly = array() !== $matches;
                foreach ($matches as $element) {
                    $navigationOnly = $navigationOnly
                        && SourceDom::ancestorElement($element, 'nav') instanceof DOMElement
                        && ('a' === strtolower($element->tagName) || SourceDom::ancestorElement($element, 'li') instanceof DOMElement);
                }
                if ($navigationOnly) continue;
            }
            // Attribute-carrying native hosts and document roots remain live
            // source subjects; a captured-state marker would freeze their CSS.
            // Another attribute the same selector tests can still be dropped.
            if (SourceAttributeSubjects::retainsDataPredicates($parsed, $authorStyles)) {
                $this->discoverDroppedAttributeState($authorSelector['selector'], $authorStyles, $projections, true);
                continue;
            }
            if ($this->retainsRuntimeOwnedDataState($authorSelector['selector'], $parsed, $authorStyles, $projections)) {
                $projections->retainRuntimeOwnedSelector($authorSelector['selector']);
                continue;
            }
            $this->discoverNegatedDataAttributeState($authorSelector['selector'], $authorStyles, $projections);
            $this->discoverDroppedAttributeState($authorSelector['selector'], $authorStyles, $projections);
            if (SourceAttributeSubjects::retainsDataPredicates($parsed, $authorStyles)) continue;
            if ( ! $parsed['supported'] || null !== $parsed['pseudo_state_suffix_span'] ) {
                continue;
            }

            $rightmostSpan = $parsed['rightmost_compound_span'] ?? null;
            $ancestry = is_array($rightmostSpan) ? substr($selector, 0, (int) $rightmostSpan['start']) : '';
            $dataAncestry = '/\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=|\s*\])/i';
            if ( preg_match($dataAncestry, $ancestry) && ! SourceAttributeSubjects::survivesDeviceGate($parsed) ) {
                // A device-document gate is no ancestor state when the
                // published document scope carries it into the output: the
                // live gate keeps selecting exactly these subjects.
                $gateOnly = ! preg_match($dataAncestry, EngineMarker::withoutDeviceDocumentGate($ancestry));
                $ancestryMatches = $this->matchingSourceElements($authorStyles, $selector, $parsed);
                $sharesMarker = 1 < count(array_filter($ancestryMatches, static fn (DOMElement $match): bool => self::hasSafeAnchor($match->getAttribute('id'))));
                foreach ( $ancestryMatches as $element ) {
                    // Id-carrying subjects share one marker, gated or not. A
                    // lone one, or one whose lowering splits its id from its
                    // classes, keeps its id unless other elements repeat it;
                    // the editor needs its anchor class.
                    if ( self::hasSafeAnchor($element->getAttribute('id')) ) {
                        $path = $element->getNodePath() ?? '';
                        $projections->bindByOwnId($path);
                        if ( ($sharesMarker || $authorStyles->idNamesOthers($element, $ancestryMatches)) && '' !== $path && ! self::chromeContextVaries($element, $parsed) ) {
                            $projections->ensureIdSubjectMarker($path, $selector);
                        }
                    }
                    if ( $gateOnly && self::insidePublishedDeviceDocument($element) ) {
                        continue;
                    }
                    $parent = $element->parentNode;
                    if ( preg_match('/>\s*$/', trim($ancestry)) && $parent instanceof DOMElement ) {
                        $parentPath = $parent->getNodePath() ?? '';
                        if ( '' !== $parentPath ) {
                            $marker = $projections->ensureAttributeMarker($parentPath, AuthorSelectorProjectionState::parentAttributeIdentity($selector));
                            $parent->setAttribute('class', SourceDom::mergeClassNames($parent->getAttribute('class'), $marker));
                        }
                    }
                    if ( self::hasSafeAnchor($element->getAttribute('id')) ) {
                        continue;
                    }
                    $path = $element->getNodePath() ?? '';
                    if ( '' !== $path ) {
                        $marker = $projections->ensureAttributeMarker($path, $selector, true);
                        $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $marker));
                    }
                }
            }

            $compounds = $parsed['compounds'] ?? array();
            $rightmost = CssSelectorCompoundInspector::rightmost($compounds);
            if ( ! CssSelectorCompoundInspector::containsDataAttribute($rightmost) ) {
                continue;
            }
            // The rule compiles to the marker only when every match carries it.
            // A marker on some of them would drop their attribute from the
            // output while the rule still asks for it.
            $matches = $this->matchingSourceElements($authorStyles, $selector, $parsed);
            // A captured document keeps its device gate in the output, so a
            // rule on the document itself needs no marker either.
            if ( '' === EngineMarker::withoutDeviceDocumentGate($selector)
                && array() === array_filter($matches, static fn (DOMElement $element): bool => ! self::isPublishedDeviceDocument($element)) ) {
                continue;
            }
            if ( null === $pseudoHost && ! isset($markerSelectors[$authorSelector['selector']])
                && array() === array_filter($matches, fn (DOMElement $element): bool => 'img' === strtolower($element->tagName) || $this->hasBoxGeometry($element)
                    || $this->inputHostDropsDataState($element, $rightmost, $authorStyles, $projections))
            ) {
                continue;
            }
            foreach ( $matches as $element ) {
                $path = $element->getNodePath() ?? '';
                if ( '' !== $path ) {
                    $marker = $projections->ensureAttributeMarker($path, $selector);
                    $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $marker));
                }
            }
        }
    }

    /**
     * Whether a generated input host loses a data attribute the compound tests.
     * One a source script writes stays a live test: the script's target keeps it.
     *
     * @param array<string, mixed> $compound
     */
    private function inputHostDropsDataState(DOMElement $element, array $compound, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): bool
    {
        if ( ! AuthoredInputBlockGenerator::hosts($element) ) {
            return false;
        }
        $dropped = false;
        foreach ( CssSelectorCompoundInspector::dataAttributeNames($compound) as $name ) {
            if ( $this->sourceScriptsWriteAttribute($authorStyles, $projections, strtolower($name)) ) {
                return false;
            }
            $dropped = $dropped || ! AuthoredInputBlockGenerator::carries($element, strtolower($name));
        }
        return $dropped;
    }

    private function hasBoxGeometry(DOMElement $element): bool
    {
        return array() !== array_intersect_key($this->styleResolver->structuralPresentationDeclarations($element), array_flip(array(
            'display', 'position', 'inset', 'top', 'right', 'bottom', 'left',
            'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
            'margin', 'padding', 'flex', 'flex-basis', 'flex-grow', 'flex-shrink', 'grid', 'grid-area',
        )));
    }

    /**
     * Box geometry and custom properties must keep matching their subject:
     * geometry is not flattened onto the block, and a custom property feeds
     * descendants that read it through var().
     */
    private static function selectorsNeedingSubjectMarkers(AuthorStyleAnalysis $authorStyles): array
    {
        $geometry = array_fill_keys(array(
            'display', 'position', 'inset', 'top', 'right', 'bottom', 'left',
            'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
            'margin', 'padding', 'flex', 'flex-basis', 'flex-grow', 'flex-shrink', 'grid', 'grid-area',
        ), true);
        $selectors = array();
        foreach ($authorStyles->styleRules() as $rule) {
            $declarations = $rule['declarations'] ?? array();
            $needsMarker = array() !== array_intersect_key($declarations, $geometry);
            foreach (array_keys($declarations) as $property) {
                $needsMarker = $needsMarker || str_starts_with((string) $property, '--');
            }
            if (!$needsMarker) continue;
            foreach ($rule['selectors'] ?? array() as $candidate) {
                $selectors[$candidate['selector']] = true;
            }
        }
        return $selectors;
    }

    /**
     * A data predicate that a source script writes is runtime state, not
     * captured state. Device documents show this: the head selection script sets
     * `data-blocks-engine-capture-selected-document` on <html> after capture, so
     * `html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]`
     * must stay a live attribute test. A marker frozen from the captured
     * root (which never had the attribute) would match on every device and
     * show the desktop document beside the selected one.
     *
     * The selector is kept as authored when every source subject is a
     * declared document variant root, whose source attributes the output
     * keeps, so the authored selector still finds it. A compile with no
     * subject (a shared header compiled without the device roots) keeps it
     * only for the document selector's own state: a negated `data-blocks-engine-capture-*`
     * attribute on the root (`html` or `:root`), which a source script
     * writes. Any other negation keeps its existing projection.
     *
     * @param array<string, mixed> $parsed
     */
    private function retainsRuntimeOwnedDataState(string $selector, array $parsed, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): bool
    {
        if ( ! ($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null) ) {
            return false;
        }
        $runtimeOwned = false;
        $runtimeSelectedRoot = false;
        foreach ( $parsed['compounds'] ?? array() as $compound ) {
            $negated = array();
            foreach ( $compound['not'] ?? array() as $negation ) {
                foreach ( $negation['compounds'] ?? array() as $nested ) {
                    array_push($negated, ...CssSelectorCompoundInspector::dataAttributeNames($nested));
                }
            }
            $isRoot = ($compound['root'] ?? false) || 'html' === strtolower((string) ($compound['type'] ?? ''));
            foreach ( CssSelectorCompoundInspector::dataAttributeNames($compound) as $name ) {
                $name = strtolower($name);
                if ( $this->sourceScriptsWriteAttribute($authorStyles, $projections, $name) ) {
                    $runtimeOwned = true;
                    $runtimeSelectedRoot = $runtimeSelectedRoot
                        || ($isRoot && str_starts_with($name, CaptureEvidence::ATTRIBUTE_PREFIX) && in_array($name, array_map('strtolower', $negated), true));
                }
            }
        }
        if ( ! $runtimeOwned ) {
            return false;
        }
        $subjects = $this->matchingSourceElements($authorStyles, $selector, $parsed);
        foreach ( $subjects as $subject ) {
            if ( ! $subject->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) || ! SourceDom::isDocumentVariantRoot($subject) ) {
                return false;
            }
        }
        return array() !== $subjects || $runtimeSelectedRoot;
    }

    private function discoverNegatedDataAttributeState(string $selector, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        if ( 1 !== preg_match_all(
            '/:not\(\s*(\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=\s*(?:"[^"]*"|\'[^\']*\'|[^\]\s]+))?\s*\])\s*\)/i',
            $selector,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        ) ) {
            return;
        }

        $negation = $matches[0][0][0];
        $attributeSelectorText = $matches[0][1][0];
        $attributeSelector = CssSelectorMatcher::parse($attributeSelectorText);
        if ( ! $attributeSelector['supported'] ) {
            return;
        }

        // State belongs to the element carrying the negated attribute, not
        // necessarily the rightmost element matched by the full selector. A
        // selector such as `.media-inner:not([data-ratio="original"])
        // .list-image` matches the image, but the generated :not(marker) must
        // inspect the media-inner wrapper. Stop at the negation's closing
        // parenthesis before resolving the owner element.
        $negationOffset = $matches[0][0][1];
        $stateOwnerPrelude = substr($selector, 0, $negationOffset + strlen($negation));
        $stateOwnerSelectorText = preg_replace(
            '/:not\(\s*' . preg_quote($attributeSelectorText, '/') . '\s*\)/i',
            $attributeSelectorText,
            $stateOwnerPrelude,
            1
        ) ?? $stateOwnerPrelude;
        $stateOwnerSelector = CssSelectorMatcher::parse($stateOwnerSelectorText);
        $candidateSelector = $stateOwnerSelector['supported'] ? $stateOwnerSelector : $attributeSelector;
        // Project the positive state even when this source document has no
        // element in that state. The emitted selector is the negation of this
        // marker: with zero marked elements it must still match every source
        // element that did not carry the negated attribute value. Leaving the
        // original attribute selector behind is incorrect once editable block
        // serialization drops that presentation-only data attribute.
        $marker = $authorStyles->allocateStableMarker('attribute-state', $stateOwnerSelectorText);
        $candidates = $authorStyles->selectorCandidates($candidateSelector);
        // Candidate pools index body descendants only, so a state owned by the
        // document root is never evaluated: the projected `:root:not(.marker)`
        // would address a marker no route ever materializes. The root itself
        // carries the state (`data-launched` on `<html>`), so it joins the
        // evaluation and receives the marker exactly when the positive
        // predicate matches it.
        $documentRoot = $authorStyles->sourceBody()->ownerDocument?->documentElement;
        if ( $documentRoot instanceof DOMElement && ! in_array($documentRoot, $candidates, true) ) {
            $candidates[] = $documentRoot;
        }
        foreach ( $candidates as $element ) {
            if ( ! CssSelectorMatcher::matches($element, $candidateSelector, true, $authorStyles->selectorMatchCache())['matches'] ) {
                continue;
            }
            $path = $element->getNodePath() ?? '';
            if ( '' !== $path ) {
                $projections->addAttributeStateMarker($path, $marker);
                $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $marker));
            }
        }
        $projections->installAttributeNegationMarker($selector, $marker);
    }

    /**
     * Attribute conditions on canonical-block ancestors or subjects are
     * dropped when their source elements become blocks that serialize only
     * supported wrapper attributes. Record a stable class on each converted
     * holder and let the stylesheet projector derive a selector arm with the
     * attribute condition replaced by that class. The class-only marker channel
     * does not affect wrapper preservation or layout ownership, and the class
     * has the same specificity as the attribute it replaces.
     *
     * Dynamic pseudo-classes are ignored for the static source match. Skip
     * pseudo-element rules with a condition on an ancestor, `data-*` conditions (handled by their own
     * projection), conditions inside functional pseudo-classes, runtime-toggled
     * states, and attributes written by executable source scripts, unless
     * every subject's host keeps the attribute: then that condition stays live
     * beside the class of a dropped one.
     *
     * @param bool $retainsData Every `data-*` condition still has its source subject.
     */
    private function discoverDroppedAttributeState(string $selector, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections, bool $retainsData = false): void
    {
        $selector = trim($selector);
        if ( ! str_contains($selector, '[') || $projections->hasAttributeStateProjectionDecision($selector) ) {
            return;
        }
        $projections->installAttributeStateProjectionConditions($selector, array());
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] ) {
            return;
        }
        $paintsPseudoElement = 1 === preg_match(self::PSEUDO_ELEMENT, $selector);
        $compoundSpans = $tokens['compound_spans'];
        $rightmostStart = $compoundSpans[ count($compoundSpans) - 1 ]['start'];
        if ( ! preg_match_all(self::ATTRIBUTE_CONDITION, $selector, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) ) {
            return;
        }
        // The projector swaps every copy of a condition for its class. A copy
        // inside :not()/:is() would turn `.a[r=g] .b:not([r=g])` into
        // `.a.M .b:not(.M)`, which over-matches once the inner holder also
        // carries the class, so such selectors keep only the original.
        $nested = array();
        foreach ( $matches as $match ) {
            if ( 0 !== substr_count($selector, '(', 0, $match[0][1]) - substr_count($selector, ')', 0, $match[0][1]) ) {
                $nested[$match[0][0]] = true;
            }
        }
        $static = self::staticSelector($selector);
        $parsedStatic = CssSelectorMatcher::parse($static);
        if ( ! $parsedStatic['supported'] ) {
            return;
        }
        $subjects = $this->matchingSourceElements($authorStyles, $static, $parsedStatic);
        $conditions = array();
        foreach ( $matches as $match ) {
            $condition = $match[0][0];
            $name = strtolower($match['name'][0]);
            $depthBefore = substr_count($selector, '(', 0, $match[0][1]) - substr_count($selector, ')', 0, $match[0][1]);
            if ( in_array($name, array( 'class', 'id', 'style' ), true) && 0 === $depthBefore ) {
                continue; // Serialized blocks keep these; the condition still matches.
            }
            if ( 0 !== $depthBefore ) {
                continue; // Inside :not()/:is(); left to the original selector.
            }
            $isSubjectCondition = $match[0][1] >= $rightmostStart;
            if ( $paintsPseudoElement && ! $isSubjectCondition ) {
                return;
            }
            if ( isset($nested[$condition]) || (! $isSubjectCondition && str_contains(substr($selector, $rightmostStart), $condition)) ) {
                return; // One text names two holders; the class form would swap both.
            }
            if ( str_starts_with($name, 'data-') || in_array($name, self::RUNTIME_STATE_ATTRIBUTES, true)
                || $this->sourceScriptsWriteAttribute($authorStyles, $projections, $name)
            ) {
                if ( ($retainsData && str_starts_with($name, 'data-')) || ($isSubjectCondition && self::everyHostCarries($subjects, $name)) ) {
                    continue;
                }
                return; // A condition the class form cannot carry: emitting it would be dead or frozen.
            }
            $parsedCondition = CssSelectorMatcher::parse($condition);
            if ( ! $parsedCondition['supported'] ) {
                return;
            }
            $compound = self::staticSelector(self::enclosingCompound($selector, $compoundSpans, $match[0][1]));
            $parsedCompound = CssSelectorMatcher::parse($compound);
            if ( ! $parsedCompound['supported'] ) {
                return;
            }
            $conditions[] = array(
                'text'     => $condition,
                'compound' => $parsedCompound,
                'compound_text' => $compound,
                'marker'   => $authorStyles->allocateStableMarker('attribute-state', 'ancestor-attribute:' . self::conditionIdentity($match)),
                'subject'  => $isSubjectCondition,
                'name'     => $name,
            );
        }
        if ( array() === $conditions ) {
            return;
        }
        $readsSiblings = 1 === preg_match('/[+~](?!=)/', $static);
        $installed = array();
        $holderKeys = array();
        foreach ( $conditions as $condition ) {
            $marker = $condition['marker'];
            $holderKey = $marker . "\n" . $condition['compound_text'];
            foreach ( $subjects as $subject ) {
                if ( $condition['subject'] ) {
                    $path = $subject->getNodePath() ?? '';
                    if ( '' !== $path && $projections->visitAttributeStateProjectionPath($holderKey, $path) ) {
                        self::recordAttributeHost($subject, $path, $condition, $holderKey, $projections);
                    }
                    continue;
                }
                foreach ( self::relatedHolders($subject, $readsSiblings, static function (DOMElement $element) use ($projections, $holderKey): bool {
                    $path = $element->getNodePath() ?? '';
                    return '' !== $path && $projections->visitAttributeStateProjectionPath($holderKey, $path);
                }) as $element ) {
                    if ( CssSelectorMatcher::matches($element, $condition['compound'], true, $authorStyles->selectorMatchCache())['matches'] ) {
                        self::recordAttributeHost($element, $element->getNodePath() ?? '', $condition, $holderKey, $projections);
                    }
                }
            }
            if ( ! $projections->hasAttributeStateProjectionHolder($holderKey) ) {
                if ( $condition['subject'] || array() !== $projections->attributeStateProjectionCarriers($holderKey) ) {
                    continue; // The host keeps this attribute; leave its authored predicate live.
                }
                return; // No canonical ancestor holder is emitted in this document.
            }
            $installed[$condition['text']] = $marker;
            $holderKeys[$holderKey] = $marker;
        }
        // The class form swaps every installed condition at once. When one of
        // them is dropped, a host that keeps another's attribute needs its class.
        if ( 1 < count($holderKeys) && array() !== array_filter(array_keys($holderKeys), $projections->dropsAttributeStateProjection(...)) ) {
            foreach ( $holderKeys as $holderKey => $marker ) {
                $projections->pairAttributeStateProjectionMarker($marker);
                foreach ( $projections->attributeStateProjectionCarriers($holderKey) as $path ) {
                    $projections->addAttributeStateProjectionMarker($path, $marker, $holderKey);
                }
            }
        }
        $projections->installAttributeStateProjectionConditions($selector, $installed);
    }

    /**
     * The elements a compound left of the subject can address: its ancestors
     * and, when the selector has a sibling combinator, the earlier siblings of
     * the subject and of each ancestor. Everything beyond an already visited
     * element was walked for the same marker by an earlier subject.
     *
     * @param \Closure(DOMElement): bool $visit False when the element was already visited.
     * @return \Generator<int, DOMElement>
     */
    private static function relatedHolders(DOMElement $subject, bool $readsSiblings, \Closure $visit): \Generator
    {
        for ( $element = $subject; $element instanceof DOMElement; $element = $element->parentNode ) {
            if ( $element !== $subject ) {
                if ( ! $visit($element) ) {
                    return;
                }
                yield $element;
            }
            for ( $sibling = $readsSiblings ? $element->previousElementSibling : null; $sibling instanceof DOMElement; $sibling = $sibling->previousElementSibling ) {
                if ( ! $visit($sibling) ) {
                    break;
                }
                yield $sibling;
            }
        }
    }

    /**
     * Source elements whose canonical blocks serialize supported attributes
     * rather than arbitrary source attributes. This includes native rich-text
     * blocks, not just lowered containers. Retained markup remains reachable
     * through the original attribute arm.
     */
    private const BLOCK_ATTRIBUTE_HOLDER_TAGS = array(
        'div', 'section', 'article', 'aside', 'main', 'header', 'footer', 'nav', 'figure', 'form', 'ul', 'ol', 'li',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'pre', 'blockquote', 'hr', 'img', 'table', 'label',
    );

    /** @param array{marker: string, name: string, ...} $condition */
    private static function recordAttributeHost(DOMElement $element, string $path, array $condition, string $holderKey, AuthorSelectorProjectionState $projections): void
    {
        if ( self::isAttributeProjectionHolder($element, $condition['name']) ) {
            $projections->addAttributeStateProjectionMarker($path, $condition['marker'], $holderKey, $condition['name']);
            if ( ! self::everyHostCarries(array( $element ), $condition['name']) ) {
                $projections->recordAttributeStateProjectionDrop($holderKey);
            }
        } elseif ( AuthoredInputBlockGenerator::hosts($element) ) {
            $projections->addAttributeStateProjectionCarrier($path, $holderKey);
        }
    }

    /** @param list<DOMElement> $elements */
    private static function everyHostCarries(array $elements, string $name): bool
    {
        foreach ( $elements as $element ) {
            $carries = AuthoredInputBlockGenerator::hosts($element)
                ? AuthoredInputBlockGenerator::carries($element, $name)
                : FormControlClassifier::isExternalAssociatedLabel($element) && ! FormControlClassifier::isDanglingCaptionLabel($element)
                    && AuthoredLabelBlockGenerator::carries($name);
            if ( ! $carries ) {
                return false;
            }
        }
        return array() !== $elements;
    }

    private static function isAttributeProjectionHolder(DOMElement $element, string $name): bool
    {
        $tag = strtolower($element->tagName);
        if ( in_array($tag, self::BLOCK_ATTRIBUTE_HOLDER_TAGS, true) ) {
            return true;
        }
        if ( AuthoredInputBlockGenerator::hosts($element) ) {
            return ! AuthoredInputBlockGenerator::carries($element, $name);
        }
        // No host saves an attribute the source policy rejects.
        if ( $element->hasAttribute($name) && null === SourceDom::safeSourceAttribute($element, $name, $element->getAttribute($name)) ) {
            return true;
        }
        // A link around an image can become core/image's inner anchor. Its
        // save schema keeps these link attributes and the projected classes,
        // but not arbitrary attributes. Inline links keep the original arm.
        return 'a' === $tag && ! in_array($name, array('href', 'target', 'rel'), true)
            && 0 < $element->getElementsByTagName('img')->length;
    }

    /**
     * Attributes a runtime or the page toggles (`details[open]`,
     * `[aria-expanded=true]`, per-page `[aria-current=page]` in shared
     * chrome). A class frozen from the captured state would pin the rule on.
     */
    private const RUNTIME_STATE_ATTRIBUTES = array( 'open', 'checked', 'selected', 'hidden', 'inert', 'aria-expanded', 'aria-selected', 'aria-checked', 'aria-pressed', 'aria-hidden', 'aria-current' );

    /** Attribute conditions; nested ones are excluded by the caller's parenthesis-depth check. */
    private const ATTRIBUTE_CONDITION = '/\[\s*(?<name>[a-z_][a-z0-9_:-]*)\s*(?:(?<operator>[~|^$*]?=)\s*(?:"(?<dq>[^"]*)"|\'(?<sq>[^\']*)\'|(?<bare>[^\]\s]+))(?:\s+(?<flag>[is]))?)?\s*\]/i';

    /** Dynamic pseudo-classes do not change which source elements a rule addresses. */
    private const DYNAMIC_PSEUDO = '/(?<!:):(?:hover|active|focus|focus-visible|focus-within|visited|link|any-link|target)\b(?!\()/i';

    /** A pseudo-element matches when its originating element does. */
    private const PSEUDO_ELEMENT = '/::?(?:before|after|first-letter|first-line|marker|placeholder|selection|backdrop|file-selector-button)\b/i';

    /** @param array<int|string, array{0:string,1:int}> $match */
    private static function conditionIdentity(array $match): string
    {
        $present = static fn (string $group): bool => isset($match[$group]) && $match[$group][1] >= 0;
        $value = null;
        foreach ( array( 'dq', 'sq', 'bare' ) as $group ) {
            if ( $present($group) ) {
                $value = $match[$group][0];
                break;
            }
        }
        return json_encode(array(
            strtolower($match['name'][0]),
            $present('operator') ? $match['operator'][0] : '',
            $value,
            $present('flag') ? strtolower($match['flag'][0]) : '',
        )) ?: '';
    }

    private static function staticSelector(string $selector): string
    {
        return trim((string) preg_replace(array( self::PSEUDO_ELEMENT, self::DYNAMIC_PSEUDO ), '', $selector));
    }

    /**
     * The top-level compound of `$selector` containing byte `$offset`.
     *
     * @param list<array{start: int, end: int}> $compoundSpans
     */
    private static function enclosingCompound(string $selector, array $compoundSpans, int $offset): string
    {
        foreach ( $compoundSpans as $span ) {
            if ( $span['start'] <= $offset && $offset < $span['end'] ) {
                return substr($selector, $span['start'], $span['end'] - $span['start']);
            }
        }
        return '';
    }

    /**
     * Whether an executable source script writes `$name` on elements, so a
     * class frozen from the captured value would contradict the runtime.
     * Data blocks (JSON, ld+json, templates) are ignored, and only write
     * forms count: setAttribute/toggleAttribute/removeAttribute, jQuery
     * `.attr(name, value)`, and the ARIA reflection property (`.ariaDisabled =`).
     */
    private function sourceScriptsWriteAttribute(AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections, string $name): bool
    {
        $runtimeScriptSources = $this->runtimeScriptSources;
        return $projections->scriptWritesAttribute($name, static function () use ($authorStyles, $name, $runtimeScriptSources): bool {
            $document = $authorStyles->sourceBody()->ownerDocument;
            if ( null === $document ) {
                return false;
            }
            $quoted = '[\'"`]' . preg_quote($name, '/') . '[\'"`]';
            $patterns = array(
                '/\b(?:setAttribute|toggleAttribute|removeAttribute)\s*\(\s*' . $quoted . '/i',
                '/\.attr\s*\(\s*' . $quoted . '\s*,/i',
            );
            if ( str_starts_with($name, 'aria-') ) {
                $property = 'aria' . str_replace(' ', '', ucwords(str_replace('-', ' ', substr($name, 5))));
                $patterns[] = '/\.' . preg_quote($property, '/') . '\s*=(?!=)/';
            }
            // Head runtimes are not in the body DOM; their bound assets are.
            $sources = $runtimeScriptSources;
            foreach ( $document->getElementsByTagName('script') as $script ) {
                $type = strtolower(trim(explode(';', $script instanceof \DOMElement ? $script->getAttribute('type') : '')[0]));
                if ( '' === $type || in_array($type, self::EXECUTABLE_SCRIPT_TYPES, true) ) {
                    $sources[] = $script->textContent;
                }
            }
            foreach ( $sources as $source ) {
                if ( false === stripos($source, $name) && ! str_starts_with($name, 'aria-') ) {
                    continue;
                }
                foreach ( $patterns as $pattern ) {
                    if ( 1 === preg_match($pattern, $source) ) {
                        return true;
                    }
                }
            }
            return false;
        });
    }

    private const EXECUTABLE_SCRIPT_TYPES = array( 'module', 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript', 'application/ecmascript', 'text/jscript', 'text/livescript' );

    /** @param array<string, mixed> $options */
    private function discoverRuntimeAttributeSelectorPaths(
        array $options,
        SourceStyleResolutionState $sourceStyles,
        AuthorStyleAnalysis $authorStyles,
        AuthorSelectorProjectionState $projections
    ): void {
        $selectors = ArrayField::array($options, 'runtime_projection_selectors');
        foreach ( $selectors as $selector ) {
            if ( ! is_string($selector) || ! preg_match('/\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=|\s*\])/i', $selector) ) {
                continue;
            }
            $parsed = $sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $markers = array();
            foreach ( $this->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                $path = $element->getNodePath() ?? '';
                if ( '' === $path ) {
                    continue;
                }
                $marker = $projections->ensureAttributeMarker($path);
                $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $marker));
                $markers[] = $marker;
            }
            if ( array() !== $markers ) {
                $projections->installRuntimeAttributeSelectorMarkers($selector, $markers);
            }
        }
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverAuthorRootChildPaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        foreach ( $authorSelectors as $authorSelector ) {
            $selector = $authorSelector['selector'];
            $parsed = $authorSelector['parsed'];
            if ( ! $parsed['supported'] || ! self::isRootChildSelector($parsed) ) {
                continue;
            }
            foreach ( $this->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                if ( in_array(strtolower($element->tagName), array( 'link', 'meta', 'script', 'style', 'template', 'title' ), true) ) {
                    continue;
                }
                $path = $element->getNodePath() ?? '';
                if ( '' !== $path ) {
                    $projections->ensureRootChildMarker($path);
                }
            }
        }
    }

    /**
     * Sibling-structural selectors (`:first-of-type`, `:last-of-type`,
     * `:nth-of-type()`, `+`, `~`) match by source sibling positions. When
     * conversion turns a sibling into another element type (an image-only
     * paragraph becomes a figure), the live pseudo-class or combinator would
     * match different elements in the block tree. Give the subject and its
     * siblings of the converted type semantic markers, so every rule reaching
     * them is resolved against the source at compile time instead of live. The
     * same goes for a subject whose rule names an empty sibling that conversion
     * leaves out of the block tree.
     *
     * @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors
     */
    private function discoverConvertedSiblingPaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        $parents = new \SplObjectStorage();
        $droppedBefore = new \SplObjectStorage();
        $seen = array();
        foreach ( $authorSelectors as $authorSelector ) {
            if ( isset($seen[$authorSelector['selector']]) ) continue;
            $seen[$authorSelector['selector']] = true;
            $parsed = $authorSelector['parsed'];
            if ( ! $parsed['supported'] || ! self::isSiblingStructuralSelector($parsed) ) {
                continue;
            }
            foreach ( $this->matchingSourceElements($authorStyles, $authorSelector['selector'], $parsed) as $element ) {
                $parent = $element->parentNode;
                if ( null === $parent ) continue;
                if ( $this->reachedThroughDroppedSibling($element, $parsed, $droppedBefore) ) {
                    $projections->ensureSemanticMarker($authorStyles->sourcePath($element));
                }
                if ( isset($parents[$parent]) ) {
                    if ( $parents[$parent] ) $projections->ensureSemanticMarker($authorStyles->sourcePath($element));
                    continue;
                }
                $siblings = array();
                $convertedTypes = array();
                foreach ( $parent->childNodes as $sibling ) {
                    if ( $sibling instanceof DOMElement ) {
                        $siblings[] = $sibling;
                        if ( $this->context->convertsToOtherElementType($sibling) ) {
                            $convertedTypes[strtolower($sibling->tagName)] = true;
                        }
                    }
                }
                $parents[$parent] = array() !== $convertedTypes;
                if ( array() === $convertedTypes ) {
                    continue;
                }
                foreach ( $siblings as $sibling ) {
                    if ( $sibling === $element || isset($convertedTypes[strtolower($sibling->tagName)]) ) {
                        $projections->ensureSemanticMarker($authorStyles->sourcePath($sibling));
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $parsed */
    public static function isSiblingStructuralSelector(array $parsed): bool
    {
        foreach ( $parsed['compounds'] as $compound ) {
            if ( null !== ($compound['nth_type'] ?? null) || ! empty($compound['last_type']) ) {
                return true;
            }
        }
        return self::hasSiblingCombinator($parsed);
    }

    /** @param array<string, mixed> $parsed */
    private static function hasSiblingCombinator(array $parsed): bool
    {
        foreach ( $parsed['combinators'] as $combinator ) {
            if ( in_array(trim((string) $combinator), array( '+', '~' ), true) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a compound before `+` or `~` matches an empty element that
     * conversion leaves out.
     *
     * @param array<string, mixed> $parsed
     * @param \SplObjectStorage<DOMElement, list<DOMElement>> $known
     */
    private function reachedThroughDroppedSibling(DOMElement $element, array $parsed, \SplObjectStorage $known): bool
    {
        foreach ( $parsed['combinators'] as $index => $combinator ) {
            if ( ! in_array(trim((string) $combinator), array( '+', '~' ), true) ) continue;
            $sibling = array_replace($parsed, array( 'compounds' => array( $parsed['compounds'][$index] ), 'combinators' => array() ));
            foreach ( $this->droppedBefore($element, $known) as $dropped ) {
                if ( CssSelectorMatcher::matches($dropped, $sibling)['matches'] ) return true;
            }
        }
        return false;
    }

    /**
     * Empty elements left out by conversion that come before the element or
     * one of its ancestors as a sibling.
     *
     * @param \SplObjectStorage<DOMElement, list<DOMElement>> $known
     * @return list<DOMElement>
     */
    private function droppedBefore(DOMElement $element, \SplObjectStorage $known): array
    {
        if ( isset($known[$element]) ) return $known[$element];
        $parent = $element->parentNode;
        $dropped = $parent instanceof DOMElement ? $this->droppedBefore($parent, $known) : array();
        for ( $sibling = $element->previousElementSibling; $sibling instanceof DOMElement; $sibling = $sibling->previousElementSibling ) {
            if ( $this->context->dropsEmptySibling($sibling) ) $dropped[] = $sibling;
        }

        return $known[$element] = $dropped;
    }

    /** @param list<array{selector:string,parsed:array<string,mixed>}> $authorSelectors */
    private function discoverAuthorTablePaths(array $authorSelectors, AuthorStyleAnalysis $authorStyles, AuthorSelectorProjectionState $projections): void
    {
        foreach ( $authorSelectors as $authorSelector ) {
            $selector = $authorSelector['selector'];
            $parsed = $authorSelector['parsed'];
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                $tag = strtolower($element->tagName);
                // Only table parts take a table path; skip the ancestor walk
                // for every other matched element.
                if ( ! in_array($tag, array( 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th' ), true) ) {
                    continue;
                }
                $layoutTable = 'table' === $tag ? $element : SourceDom::ancestorElement($element, 'table');
                if (in_array($tag, array('table', 'tr', 'td'), true)
                    && $layoutTable instanceof DOMElement
                    && $this->context->lowersTablePart($element, $layoutTable)
                ) {
                    $projections->ensureSemanticMarker($element->getNodePath() ?? '');
                    continue;
                }
                if ( ! in_array(strtolower($element->tagName), array( 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th' ), true)
                    || ! $this->context->tableSelectorNeedsStructuralProjection($parsed, $element)
                ) {
                    continue;
                }
                $table = SourceDom::ancestorElement($element, 'table');
                if ( ! $table instanceof DOMElement || ! $this->context->isRepresentableTable($table) ) {
                    continue;
                }
                $path = $table->getNodePath() ?? '';
                if ( '' !== $path ) {
                    $projections->ensureTableMarker($path, $table);
                }
            }
        }
    }

    /** @param array<string, mixed> $parsed */
    private static function richTextSelectorNeedsHook(array $parsed): bool
    {
        foreach ( $parsed['compounds'] as $compound ) {
            // Font presentational hints need a carrier hook even for bare type
            // selectors, so author overrides do not erase the hint at all widths.
            if ( 'font' === strtolower((string) ($compound['type'] ?? ''))
                || array() !== $compound['classes'] || array() !== $compound['ids'] || array() !== $compound['attributes'] ) {
                return true;
            }
        }
        return false;
    }

    private static function hasSafeAnchor(string $id): bool
    {
        return 1 === preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', trim($id));
    }
    /**
     * A heading's phrasing content is its RichText value, never a set of
     * sibling paragraph carriers: a block-display span inside a heading stays an
     * inline element of the heading, so its rules must not be scoped behind a
     * carrier paragraph that is never emitted.
     */
    /** Phrasing content of a `<summary>`, which lowers to RichText. */
    private function isPhrasingWithinSummary(DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $tag = strtolower($parent->tagName);
            if ( 'summary' === $tag ) {
                return true;
            }
            if ( ! $this->sourceElementClassifier->isInlineContentElement($tag) ) {
                return false;
            }
        }

        return false;
    }

    private function isPhrasingWithinHeading(DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $tag = strtolower($parent->tagName);
            if ( 1 === preg_match('/^h[1-6]$/', $tag) ) {
                return true;
            }
            if ( ! $this->sourceElementClassifier->isInlineContentElement($tag) ) {
                return false;
            }
        }

        return false;
    }
}
