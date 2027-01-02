<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationEvidenceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use WeakMap;

/** Projects authored rule bodies whose source geometry changes under block wrappers. */
final class AuthorStyleRuleProjector
{
    /** Bounded ancestor walk for stretch-derived percentage-height resolution. */
    private const MAX_STRETCH_ANCESTOR_DEPTH = 12;

    /** @var list<string>|null Condition domain of the grid rule currently being projected. */
    private ?array $gridConditions = null;
    /** Bounded ancestor walk proving an auto-width box's inline size is definite. */
    private const MAX_INLINE_SIZE_ANCESTOR_DEPTH = 32;

    /** Declared sizes that make a box's border box depend on its box model. */
    private const BOX_SIZE_PROPERTIES = array( 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height' );

    /** Declared padding and border widths that grow a content-box box. */
    private const BOX_CHROME_PROPERTIES = array(
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block', 'padding-block-start', 'padding-block-end', 'padding-inline', 'padding-inline-start', 'padding-inline-end',
        'border', 'border-width', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-block', 'border-block-width', 'border-block-start', 'border-block-end', 'border-block-start-width', 'border-block-end-width',
        'border-inline', 'border-inline-width', 'border-inline-start', 'border-inline-end', 'border-inline-start-width', 'border-inline-end-width',
    );

    /** @var WeakMap<AuthorStyleAnalysis, bool> */
    private WeakMap $universalBorderBoxResets;

    /** @var WeakMap<AuthorStyleAnalysis, array<string, list<array{declarations: array<string, string>, conditions: list<string>, at_rules: list<string>, selector: string, source_selector: string, specificity: list<int>, order: int}>>> */
    private WeakMap $boxModelFacts;
    /** @var WeakMap<AuthorStyleAnalysis, array<string, array<string, array<string, string>>>> */
    private WeakMap $resolvedBoxModels;
    /** @var WeakMap<AuthorStyleAnalysis, array{orders: array, overrides: array}> */
    private WeakMap $boxModelOverrideIndex;
    /** @var WeakMap<AuthorStyleAnalysis, int> */
    private WeakMap $boxModelOverrideWork;

    private const MAX_BOX_MODEL_OVERRIDE_CHECKS = 250000;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly AuthorSelectorSemanticPreparer $semanticPreparer
    ) {
        $this->universalBorderBoxResets = new WeakMap();
        $this->boxModelFacts = new WeakMap();
        $this->resolvedBoxModels = new WeakMap();
        $this->boxModelOverrideIndex = new WeakMap();
        $this->boxModelOverrideWork = new WeakMap();
    }

    public function project(
        string $prelude,
        string $body,
        AuthorStyleAnalysis $authorStyles,
        SourceStyleResolutionState $sourceStyles,
        TransformationEvidenceState $evidence
    ): string {
        return $this->projectWithDeclarations($prelude, $body, $authorStyles, $sourceStyles, $evidence)['body'];
    }

    /**
     * `content_box` reports that the body ends with a `box-sizing:content-box`
     * restatement ({@see projectSourceContentBoxSizing()}). That declaration is
     * support CSS: the stylesheet projector moves it out of the author rule into
     * the after-author support stylesheet. `content_box_overrides` lists the
     * source rules that set `box-sizing` under a condition narrower than (or
     * disjoint from) this rule's and won over the restatement in the authored
     * cascade; an after-author restatement would override them, so they are
     * restated after it. `content_box_order` is the rule's position in the
     * authored cascade (null when unknown), in the same numbering as each
     * override's `order`, so the support stylesheet keeps their authored order.
     *
     * @param list<string> $conditions At-rules the rule sits inside, outermost first.
     * @return array{body: string, declarations: array<string, string>, content_box: bool, content_box_order: ?int, content_box_overrides: list<array{selector: string, conditions: list<string>, value: string, order: int}>}
     */
    public function projectWithDeclarations(
        string $prelude,
        string $body,
        AuthorStyleAnalysis $authorStyles,
        SourceStyleResolutionState $sourceStyles,
        TransformationEvidenceState $evidence,
        array $conditions = array()
    ): array {
        $declarations = SourceDeclarations::verbatim($body);
        $authored = $body;
        $this->acceptProjectedBody($body, $declarations, $this->projectResponsiveCanvasMinimumWidth($prelude, $body, $declarations, $authorStyles, $sourceStyles, $evidence));
        // A desktop canvas minimum replaced by a fluid `max-width:100%` bound
        // must stay border-box: under content-box its padding would overflow
        // the very container the bound keeps it inside.
        $fluidCanvas = $body !== $authored;
        $this->acceptProjectedBody($body, $declarations, $this->projectAutoSizedStructuralPercentageHeight($prelude, $body, $declarations, $authorStyles, $sourceStyles, $evidence, $conditions));
        $contentBox = false;
        $overrides = array();
        $order = null;
        if ( ! $fluidCanvas ) {
            $restated = $this->projectSourceContentBoxSizing($prelude, $body, $declarations, $authorStyles, $sourceStyles, $conditions, $overrides, $order);
            $contentBox = $restated !== $body;
            $this->acceptProjectedBody($body, $declarations, $restated);
        }
        $this->acceptProjectedBody($body, $declarations, $this->projectIntrinsicGridRowTracks($prelude, $body, $declarations, $authorStyles, $sourceStyles, $conditions));
        return array('body' => $body, 'declarations' => $declarations, 'content_box' => $contentBox, 'content_box_order' => $contentBox ? $order : null, 'content_box_overrides' => $contentBox ? $overrides : array());
    }

    /** @param array<string, string> $declarations */
    private function acceptProjectedBody(string &$body, array &$declarations, string $projected): void
    {
        if ( $projected === $body ) {
            return;
        }
        $body = $projected;
        $declarations = SourceDeclarations::verbatim($body);
    }

    /**
     * @param array<string, string> $declarations
     * @param list<string>          $conditions At-rules the rule sits inside, outermost first.
     * @param list<array{selector: string, conditions: list<string>, value: string, order: int}> $overrides Filled with
     *     the source rules a later restatement must not override ({@see contentBoxOverrides()}).
     * @param ?int $order Filled with this rule's authored cascade position, when known.
     */
    private function projectSourceContentBoxSizing(string $prelude, string $body, array $declarations, AuthorStyleAnalysis $authorStyles, SourceStyleResolutionState $sourceStyles, array $conditions = array(), array &$overrides = array(), ?int &$order = null): string
    {
        // A box sized on either axis is 2×(padding+border) smaller under the
        // WordPress border-box reset; a `height` band loses its bottom padding
        // just as a `width` column loses its side padding. The size and the
        // chrome often come from different rules (an id rule sizes a component
        // while a shared class pads it), so every rule contributing either half
        // restates the content-box model once the matched element's cascade,
        // within this rule's condition domain, carries the other half.
        $ruleSized = self::declaresDefiniteBoxSize($declarations);
        $ruleChrome = self::declaresBoxChrome($declarations);
        if ( isset($declarations['box-sizing']) || ( ! $ruleSized && ! $ruleChrome ) ) {
            return $body;
        }

        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors || $this->authorStylesUseUniversalBorderBoxReset($authorStyles) ) {
            return $body;
        }
        $affected = false;
        $subjects = array();
        foreach ( $selectors as $selector ) {
            $parsed = $sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                return $body;
            }
            foreach ( $this->semanticPreparer->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                $subjects[] = array( 'element' => $element, 'selector' => $selector, 'specificity' => array_values(CssSelectorMatcher::specificityCounts($parsed)) );
                if ( 'a' === strtolower($element->tagName)
                    || FormControlClassifier::isControlElement($element)
                    || 'button' === SourceDom::role($element)
                ) {
                    return $body;
                }
                // Core's group stylesheet (`.wp-block-group{box-sizing:border-box}`)
                // already sizes a source box that carries the group class, so
                // the source renders it border-box as the output does.
                if ( in_array('wp-block-group', preg_split('/\\s+/', trim($element->getAttribute('class'))) ?: array(), true) ) {
                    return $body;
                }
                $box = $this->cascadedBoxModel($authorStyles, $element, $conditions);
                if ( null === $box ) return $body;
                $resolved = CssValueInspector::declared($box, 'box-sizing');
                if ( ! in_array($resolved, array( '', 'content-box', 'initial', 'unset', 'revert', 'revert-layer' ), true) ) {
                    return $body;
                }
                $affected = $affected || (
                    ( $ruleSized || self::declaresDefiniteBoxSize($box) )
                    && ( $ruleChrome || self::declaresBoxChrome($box) )
                );
            }
        }
        if ( ! $affected ) {
            return $body;
        }
        $competingRules = $this->contentBoxOverrides($authorStyles, $subjects, $conditions, $order);
        if ( null === $competingRules ) return $body;
        $overrides = $competingRules;
        return $body . ( str_ends_with(rtrim($body), ';') ? '' : ';' ) . 'box-sizing:content-box';
    }

    /**
     * Source rules that set `box-sizing` on a restated element under a
     * condition this rule's domain does not hold (a narrower or disjoint
     * `@media`), and that won over this rule in the authored cascade. The
     * cascade decision above reads only conditions the rule's domain holds, so
     * these never stopped the restatement; in the author stylesheet they kept
     * winning where they apply. The restatement now sits in the after-author
     * support stylesheet, after every author rule, so each of them is restated
     * there too, in authored order with the restatements, to keep winning
     * where it did.
     *
     * @param list<array{element: DOMElement, selector: string, specificity: list<int>}> $subjects
     * @param list<string> $conditions
     * @param ?int $ruleOrder Filled with this rule's authored cascade position, when known.
     * @return list<array{selector: string, conditions: list<string>, value: string, order: int}>|null
     */
    private function contentBoxOverrides(AuthorStyleAnalysis $authorStyles, array $subjects, array $conditions, ?int &$ruleOrder = null): ?array
    {
        $held = self::restatableConditions($conditions);
        $index = $this->boxModelOverrideIndex[$authorStyles] ??= $this->indexBoxModelOverrides($authorStyles);
        $domain = serialize($held);
        $found = array();
        foreach ( $subjects as $subject ) {
            $path = $authorStyles->sourcePath($subject['element']);
            $selector = self::comparableSelector($subject['selector']);
            $order = $index['orders'][$path][$domain][$selector] ?? null;
            if ( null !== $order ) {
                $ruleOrder = null === $ruleOrder ? $order : min($ruleOrder, $order);
            }
            $restatement = array( 'important' => false, 'inline' => false, 'specificity' => $subject['specificity'], 'order' => $order ?? -1 );
            $candidates = $index['overrides'][$path] ?? array();
            $work = ($this->boxModelOverrideWork[$authorStyles] ?? 0) + count($candidates);
            $this->boxModelOverrideWork[$authorStyles] = $work;
            // If we cannot check the competing cascade, keep the source rule
            // rather than emit a restatement that could override an author rule.
            if ( $work > self::MAX_BOX_MODEL_OVERRIDE_CHECKS && array() !== $candidates ) return null;
            foreach ( $candidates as $fact ) {
                $value = $fact['declarations']['box-sizing'];
                if ( array() === array_diff($fact['conditions'], $held)
                    || ! CssCascade::wins(array( 'important' => CssValueInspector::isImportant($value), 'inline' => false, 'specificity' => $fact['specificity'], 'order' => $fact['order'] ), $restatement)
                ) {
                    continue;
                }
                $key = $fact['selector'] . "\0" . implode("\0", $fact['at_rules']) . "\0" . $value;
                $found[ $key ] = array( 'order' => $fact['order'], 'selector' => $fact['source_selector'], 'conditions' => $fact['at_rules'], 'value' => $value );
            }
        }
        uasort($found, static fn (array $left, array $right): int => $left['order'] <=> $right['order']);

        return array_values($found);
    }

    private function indexBoxModelOverrides(AuthorStyleAnalysis $authorStyles): array
    {
        $orders = $overrides = array();
        foreach ($this->boxModelFacts($authorStyles) as $path => $facts) {
            foreach ($facts as $fact) {
                $domain = serialize($fact['conditions']);
                $selector = $fact['selector'];
                $order = $fact['order'];
                $orders[$path][$domain][$selector] = min($orders[$path][$domain][$selector] ?? $order, $order);
                $value = $fact['declarations']['box-sizing'] ?? '';
                if ($value !== '' && $fact['conditions'] !== array() && 'content-box' !== CssValueInspector::comparable($value)) {
                    $overrides[$path][] = $fact;
                }
            }
        }
        return array('orders' => $orders, 'overrides' => $overrides);
    }

    private static function comparableSelector(string $selector): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('#/\*.*?\*/#s', '', $selector)));
    }

    /**
     * The element's cascaded box-model declarations wherever a rule under
     * `$conditions` applies: author declarations whose condition stack holds
     * within that domain (a device-gated stylesheet or media block), plus the
     * inline style. Read from the author rules themselves, which keep
     * `box-sizing` and every border/padding longhand the resting style
     * collections do not classify.
     *
     * @param list<string> $conditions
     * @return array<string, string>|null Null when the per-analysis domain limit is reached.
     */
    private function cascadedBoxModel(AuthorStyleAnalysis $authorStyles, DOMElement $element, array $conditions): ?array
    {
        $held = self::restatableConditions($conditions);
        $domain = serialize($held);
        $this->resolvedBoxModels[$authorStyles] ??= array();
        if ( !isset($this->resolvedBoxModels[$authorStyles][$domain]) && count($this->resolvedBoxModels[$authorStyles]) >= 64 ) return null;
        $path = $authorStyles->sourcePath($element);
        if ( isset($this->resolvedBoxModels[$authorStyles][$domain][$path]) ) {
            return $this->resolvedBoxModels[$authorStyles][$domain][$path];
        }
        $facts = array();
        foreach ( $this->boxModelFacts($authorStyles)[$path] ?? array() as $fact ) {
            if ( array() !== array_diff($fact['conditions'], $held) ) {
                continue;
            }
            foreach ( $fact['declarations'] as $property => $value ) {
                CssCascade::apply($facts, (string) $property, array( 'value' => $value, 'important' => CssValueInspector::isImportant($value), 'inline' => false, 'specificity' => $fact['specificity'], 'order' => $fact['order'] ));
            }
        }
        $inline = array_intersect_key(SourceDeclarations::inline($element), self::boxModelProperties());
        foreach ( $inline as $property => $value ) {
            CssCascade::apply($facts, (string) $property, array( 'value' => $value, 'important' => CssValueInspector::isImportant($value), 'inline' => true, 'specificity' => array( 0, 0, 0 ), 'order' => PHP_INT_MAX ));
        }

        $resolved = array();
        foreach ( $facts as $property => $fact ) {
            // A shorthand that wins the cascade resets the longhands it covers.
            foreach ( self::boxModelShorthands($property) as $shorthand ) {
                if ( isset($facts[ $shorthand ]) && CssCascade::wins($facts[ $shorthand ], $fact) ) {
                    continue 2;
                }
            }
            $resolved[ $property ] = (string) $fact['value'];
        }
        return $this->resolvedBoxModels[$authorStyles][$domain][$path] = $resolved;
    }

    /**
     * Box-model declarations of every author rule, indexed by the source
     * element each selector matches, built once per author style analysis.
     *
     * @return array<string, list<array{declarations: array<string, string>, conditions: list<string>, at_rules: list<string>, selector: string, source_selector: string, specificity: list<int>, order: int}>>
     */
    private function boxModelFacts(AuthorStyleAnalysis $authorStyles): array
    {
        if ( isset($this->boxModelFacts[ $authorStyles ]) ) {
            return $this->boxModelFacts[ $authorStyles ];
        }
        $index = array();
        foreach ( $authorStyles->styleRules() as $rule ) {
            $declarations = array_intersect_key(ArrayField::array($rule, 'declarations'), self::boxModelProperties());
            if ( array() === $declarations ) {
                continue;
            }
            $atRules = array_values(array_map(
                static fn (mixed $condition): string => trim((string) preg_replace('#/\*.*?\*/#s', '', (string) $condition)),
                ArrayField::array($rule, 'conditions')
            ));
            $conditions = self::restatableConditions($atRules);
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                $selector = (string) ($record['selector'] ?? '');
                $parsed = ArrayField::array($record, 'parsed');
                if ( '' === $selector || ! ($parsed['supported'] ?? false) || StyleResolver::selectorCarriesPseudoState($selector) ) {
                    continue;
                }
                $fact = array(
                    'declarations' => $declarations,
                    'conditions' => $conditions,
                    'at_rules' => $atRules,
                    'selector' => self::comparableSelector($selector),
                    'source_selector' => trim($selector),
                    'specificity' => array_values(CssSelectorMatcher::specificityCounts($parsed)),
                    'order' => (int) ($rule['order'] ?? 0),
                );
                foreach ( $this->semanticPreparer->matchingSourceElements($authorStyles, $selector, $parsed) as $element ) {
                    $index[$authorStyles->sourcePath($element)][] = $fact;
                }
            }
        }
        return $this->boxModelFacts[ $authorStyles ] = $index;
    }

    /** @return array<string, true> */
    private static function boxModelProperties(): array
    {
        return array_fill_keys(array_merge(array( 'box-sizing' ), self::BOX_SIZE_PROPERTIES, self::BOX_CHROME_PROPERTIES), true);
    }

    /** @return list<string> Shorthands whose declaration resets `$property`. */
    private static function boxModelShorthands(string $property): array
    {
        if ( str_starts_with($property, 'padding-') ) {
            return array( 'padding' );
        }
        if ( 1 === preg_match('/^border-(top|right|bottom|left|block|inline)(?:-(start|end))?-width$/', $property, $match) ) {
            $side = 'border-' . $match[1] . ( isset($match[2]) && '' !== $match[2] ? '-' . $match[2] : '' );
            return array( 'border', 'border-width', $side );
        }
        if ( in_array($property, array( 'border-width', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-block', 'border-inline' ), true) ) {
            return array( 'border' );
        }
        if ( 1 === preg_match('/^border-(block|inline)-(start|end)$/', $property, $match) ) {
            return array( 'border', 'border-' . $match[1] );
        }
        return array();
    }

    /** @param array<string, string> $declarations */
    private static function declaresDefiniteBoxSize(array $declarations): bool
    {
        // A min/max constraint sizes the box whenever it binds, so it grows
        // with padding and border under content-box just as a fixed size does.
        foreach ( self::BOX_SIZE_PROPERTIES as $property ) {
            if ( ! isset($declarations[ $property ]) ) {
                continue;
            }
            // A custom property (`max-width:var(--container)`) usually holds a
            // length. If it holds a keyword instead, box-sizing does not change
            // the box, so restating the source content-box model is still safe.
            if ( str_contains(strtolower($declarations[ $property ]), 'var(') ) {
                return true;
            }
            $definite = str_ends_with($property, 'width')
                ? CssValueInspector::hasDefiniteWidth('width:' . $declarations[ $property ])
                : CssValueInspector::hasDefiniteHeight('height:' . $declarations[ $property ]);
            if ( $definite ) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, string> $declarations */
    private static function declaresBoxChrome(array $declarations): bool
    {
        foreach ( $declarations as $property => $value ) {
            $property = (string) $property;
            $isBorderWidth = 1 === preg_match('/^border(?:-(?:top|right|bottom|left|block(?:-(?:start|end))?|inline(?:-(?:start|end))?))?(?:-width)?$/', $property);
            if ( ( 'padding' === $property || str_starts_with($property, 'padding-') || $isBorderWidth )
                && CssValueInspector::isNonZero($value)
            ) {
                return true;
            }
        }
        return false;
    }

    private function authorStylesUseUniversalBorderBoxReset(AuthorStyleAnalysis $authorStyles): bool
    {
        if ( isset($this->universalBorderBoxResets[$authorStyles]) ) {
            return $this->universalBorderBoxResets[$authorStyles];
        }

        $usesBorderBox = false;
        $rootUsesBorderBox = false;
        $universalInheritsBoxSizing = false;
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $authorStyles->combinedCss(),
            function (string $prelude, string $body, array $ancestors) use (&$usesBorderBox, &$rootUsesBorderBox, &$universalInheritsBoxSizing): void {
                if ( $usesBorderBox ) {
                    return;
                }
                // Layers affect cascade priority, not whether the reset applies.
                // Conditional ancestors cannot establish a document-wide reset.
                foreach ( $ancestors as $ancestor ) {
                    if ( 1 !== preg_match('/^@layer(?:\s|$)/i', trim($ancestor)) ) {
                        return;
                    }
                }
                $boxSizing = CssValueInspector::comparable((string) (SourceDeclarations::parse($body)['box-sizing'] ?? ''));
                if ( ! in_array($boxSizing, array( 'border-box', 'inherit' ), true) ) {
                    return;
                }
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
                while ( array() !== $selectors ) {
                    $selector = trim((string) preg_replace('/\/\*.*?\*\//s', '', array_shift($selectors)));
                    // Unwrap whole selector-list functions, not restricted compounds
                    // such as :where(*).card. The splitter validates balanced arms.
                    if ( 1 === preg_match('/^:(?:where|is)\((.*)\)$/is', $selector, $wrapper) ) {
                        $arms = CssStylesheetTransformer::splitSelectorList($wrapper[1]);
                        if ( null !== $arms ) {
                            array_push($selectors, ...$arms);
                        }
                        continue;
                    }
                    // Pseudo-element arms do not reset the elements themselves;
                    // the list must also contain an unrestricted universal arm.
                    if ( null !== CssSelectorMatcher::pseudoElementHost($selector) ) {
                        continue;
                    }
                    if ( '*' === $selector && 'border-box' === $boxSizing ) {
                        $usesBorderBox = true;
                        return;
                    }
                    if ( '*' === $selector && 'inherit' === $boxSizing ) {
                        $universalInheritsBoxSizing = true;
                    }
                    if ( in_array(strtolower($selector), array( 'html', ':root' ), true) && 'border-box' === $boxSizing ) {
                        $rootUsesBorderBox = true;
                    }
                }
            }
        );
        // The common reset sets the root to border-box and makes every element
        // inherit it. Materialized core Groups preserve that inherited model.
        return $this->universalBorderBoxResets[$authorStyles] = $usesBorderBox
            || ( $rootUsesBorderBox && $universalInheritsBoxSizing );
    }

    /** @param array<string, string> $declarations */
    private function projectResponsiveCanvasMinimumWidth(
        string $prelude,
        string $body,
        array $declarations,
        AuthorStyleAnalysis $authorStyles,
        SourceStyleResolutionState $sourceStyles,
        TransformationEvidenceState $evidence
    ): string {
        $minimumWidth = (string) ($declarations['min-width'] ?? '');
        if ( '' === $minimumWidth ) {
            return $body;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $body;
        }
        $matchedSurface = false;
        foreach ( $selectors as $selector ) {
            $parsed = $sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                return $body;
            }
            // Route-owned document predicates now survive on the native root.
            // A minimum width explicitly gated by that state is authored
            // behavior, not an orphaned desktop shell constraint to repair.
            foreach (array_slice($parsed['compounds'] ?? array(), 0, -1) as $compound) {
                if (in_array(strtolower((string) ($compound['type'] ?? '')), array('html', 'body'), true)
                    && (array() !== ($compound['classes'] ?? array()) || array() !== ($compound['ids'] ?? array())
                        || array() !== ($compound['attributes'] ?? array()) || array() !== ($compound['not'] ?? array())
                        || array() !== ($compound['any'] ?? array()) || array() !== ($compound['has'] ?? array()))) return $body;
            }
            $matches = $this->semanticPreparer->matchingSourceElements($authorStyles, $selector, $parsed);
            if ( array() === $matches ) {
                continue;
            }
            $matchedSurface = true;
            foreach ( $matches as $element ) {
                $scope = SourceDom::documentVariantRoot($element);
                if ($scope instanceof DOMElement && $scope->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE)) return $body;
                if ( ! $this->isWideAbsoluteMinimumWidth($this->styleResolver->customProperties->resolve($minimumWidth, $element), $element) ) {
                    return $body;
                }
            }
            $shellMatches = array_filter($matches, fn (DOMElement $element): bool => $this->isPageShellOrSectionSurface($element, $authorStyles));
            if ( count($shellMatches) !== count($matches) ) {
                if ( array() !== $shellMatches ) {
                    $evidence->recordResponsiveGeometryAmbiguity($selector, $minimumWidth);
                }
                return $body;
            }
        }
        if ( ! $matchedSurface ) {
            return $body;
        }
        $important = CssValueInspector::isImportant($minimumWidth) ? '!important' : '';
        return self::withReplacedDeclaration($body, 'min-width', 'min-width:0' . $important, 'max-width:100%' . $important);
    }

    /** Drops every `$property` declaration from a rule body and appends its replacements. */
    private static function withReplacedDeclaration(string $body, string $property, string ...$replacements): string
    {
        $retained = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            if ( $property !== strtolower(trim((string) strtok($declaration, ':'))) ) {
                $retained[] = $declaration;
            }
        }
        return implode(';', array_merge($retained, $replacements));
    }

    /** @param array<string, string> $declarations */
    private function projectIntrinsicGridRowTracks(string $prelude, string $body, array $declarations, AuthorStyleAnalysis $authorStyles, SourceStyleResolutionState $sourceStyles, array $conditions): string
    {
        $this->gridConditions = $conditions;
        try {
            return $this->projectIntrinsicGridRowTracksInDomain($prelude, $body, $declarations, $authorStyles, $sourceStyles);
        } finally {
            $this->gridConditions = null;
        }
    }

    /** Read the ancestor cascade in the same domain as the projected grid rule. */
    private function gridPresentationDeclarations(DOMElement $element): array
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        if ( null === $this->gridConditions ) {
            return $declarations;
        }
        foreach ( array( 'display', 'grid-template-rows', 'height', 'min-height', 'align-self', 'align-items', 'flex-direction', 'flex-grow' ) as $property ) {
            $value = $this->presentationValueUnderConditions($element, $property, $this->gridConditions);
            if ( '' !== $value ) {
                $declarations[$property] = $value;
            }
        }
        return $declarations;
    }

    private function projectIntrinsicGridRowTracksInDomain(string $prelude, string $body, array $declarations, AuthorStyleAnalysis $authorStyles, SourceStyleResolutionState $sourceStyles): string
    {
        $rows = (string) ($declarations['grid-template-rows'] ?? '');
        if ( ! $this->gridTemplateRowsContainFractionalTrack($rows) || $this->gridTemplateRowsHaveUnequalFlexFactors($rows) ) {
            return $body;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $body;
        }
        $matchedSurface = false;
        foreach ( $selectors as $selector ) {
            $parsed = $sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                return $body;
            }
            $matches = $this->semanticPreparer->matchingSourceElements($authorStyles, $selector, $parsed);
            if ( array() === $matches ) {
                continue;
            }
            $matchedSurface = true;
            foreach ( $matches as $element ) {
                if ( ! $this->isIntrinsicallySizedGridContainer($element, $declarations) ) {
                    return $body;
                }
            }
        }
        if ( ! $matchedSurface ) {
            return $body;
        }
        $rowsWithoutImportant = CssValueInspector::withoutImportant($rows);
        $collapsed = $this->collapseFractionalGridRowTracks($rowsWithoutImportant);
        if ( $collapsed === $rowsWithoutImportant ) {
            return $body;
        }
        $important = CssValueInspector::isImportant($rows) ? '!important' : '';
        return self::withReplacedDeclaration($body, 'grid-template-rows', 'grid-template-rows:' . $collapsed . $important);
    }

    /** @param array<string, string> $ruleDeclarations */
    private function isIntrinsicallySizedGridContainer(DOMElement $element, array $ruleDeclarations): bool
    {
        $declarations = SourceDeclarations::merge(
            $this->gridPresentationDeclarations($element),
            $ruleDeclarations
        );
        $display = strtolower(CssValueInspector::withoutImportant((string) ($declarations['display'] ?? '')));
        if ( 'none' === $display ) {
            return true;
        }
        $position = strtolower(CssValueInspector::withoutImportant((string) ($declarations['position'] ?? '')));
        if ( in_array($position, array( 'absolute', 'fixed' ), true) && $this->hasDefiniteBlockAxisInsets($declarations) ) {
            return false;
        }
        // `$declarations` (unlike the ancestor lookups {@see receivesDefiniteBlockSize}
        // performs) is merged with the specific rule under evaluation, which
        // matters most for a conditional (`@media`) rule: its declarations
        // never reach the unconditional `structuralPresentationDeclarations()`
        // stream on their own.
        $height = $this->styleResolver->customProperties->resolveCascaded((string) ($declarations['height'] ?? ''), $element);
        $minHeight = $this->styleResolver->customProperties->resolveCascaded((string) ($declarations['min-height'] ?? ''), $element);
        if ( $this->isDefiniteBlockSize($height) || $this->isDefiniteBlockSize($minHeight) ) {
            return false;
        }
        if ( $this->isStretchedBesideGridSibling($element, $declarations, $height)
            || $this->fillsItemStretchedBesideSibling($element, $height) ) {
            return false;
        }

        return ! $this->receivesDefiniteBlockSize($element, 0, $height, $minHeight);
    }

    /**
     * Whether a grid parent stretches `$element` to a row that an in-flow
     * sibling can make taller than the element's own content.
     *
     * A stretched grid item's block size is definite once its row is sized
     * (CSS Grid 11.1), so its own `fr` rows share the leftover height: a
     * text column beside a tall image puts its `1fr` row's content at the
     * column's bottom. A content-sized track would stack that content under
     * the rows above it instead. With no in-flow sibling the row is exactly
     * the item's content height and the `fr` row receives nothing either way.
     *
     * @param array<string, string> $declarations Merged declarations for `$element`, including the projected rule.
     */
    private function isStretchedBesideGridSibling(DOMElement $element, array $declarations, string $height): bool
    {
        if ( ! $this->isAutoOrUnsetBlockSize($height) ) {
            return false;
        }
        $alignSelf = strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant((string) ($declarations['align-self'] ?? '')),
            $element
        ));
        if ( ! in_array($alignSelf, array( '', 'auto', 'normal', 'stretch' ), true) ) {
            return false;
        }
        $display = fn (DOMElement $node): string => strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant((string) ($this->gridPresentationDeclarations($node)['display'] ?? '')),
            $node
        ));
        $item = $element;
        $parent = $element->parentNode;
        for ( $depth = 0; $parent instanceof DOMElement && 'contents' === $display($parent); ++$depth ) {
            if ( self::MAX_STRETCH_ANCESTOR_DEPTH <= $depth ) {
                return false;
            }
            $item = $parent;
            $parent = $parent->parentNode;
        }
        if ( ! $parent instanceof DOMElement || ! in_array($display($parent), array( 'grid', 'inline-grid' ), true) ) {
            return false;
        }
        $alignItems = strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant((string) ($this->gridPresentationDeclarations($parent)['align-items'] ?? '')),
            $parent
        ));
        if ( '' === $alignSelf || in_array($alignSelf, array( 'auto', 'normal' ), true) ) {
            if ( ! in_array($alignItems, array( '', 'normal', 'stretch' ), true) ) {
                return false;
            }
        }

        return $this->hasInFlowGridItemSibling($parent, $item, $display);
    }

    /**
     * Whether a percentage height fills a grid or row-flex item that an
     * in-flow sibling can make taller than the element's own content.
     *
     * The stretched item's size is definite, so the percentage resolves and
     * {@see percentageHeightFillsStretchedItem} keeps it. The grid is then as
     * tall as the row, and its `fr` row has to take the spare height: with a
     * content-sized track instead, the `auto` rows beside it absorb all of it.
     */
    private function fillsItemStretchedBesideSibling(DOMElement $element, string $height): bool
    {
        if ( ! $this->isPercentageBlockSize($height) ) {
            return false;
        }
        $read = fn (DOMElement $node, string $property): string => $this->presentationValueUnderConditions($node, $property, $this->gridConditions ?? array());
        $item = $this->stretchedItemFilledByPercentageHeight($element, $read);
        if ( null === $item || ! $item->parentNode instanceof DOMElement ) {
            return false;
        }

        return $this->hasInFlowGridItemSibling($item->parentNode, $item, fn (DOMElement $node): string => strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant($read($node, 'display')),
            $node
        )));
    }

    /** @param callable(DOMElement): string $display */
    private function hasInFlowGridItemSibling(DOMElement $parent, DOMElement $item, callable $display, int $depth = 0): bool
    {
        foreach ( $parent->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || $child === $item || $child->isSameNode($item) ) {
                continue;
            }
            if ( in_array(strtolower($child->tagName), array( 'base', 'link', 'meta', 'noscript', 'script', 'style', 'template', 'title' ), true) ) {
                continue;
            }
            $childDisplay = $display($child);
            if ( 'none' === $childDisplay ) {
                continue;
            }
            if ( 'contents' === $childDisplay ) {
                if ( self::MAX_STRETCH_ANCESTOR_DEPTH > $depth && $this->hasInFlowGridItemSibling($child, $item, $display, $depth + 1) ) {
                    return true;
                }
                continue;
            }
            $position = strtolower(CssValueInspector::withoutImportant((string) ($this->gridPresentationDeclarations($child)['position'] ?? '')));
            if ( in_array($position, array( 'absolute', 'fixed' ), true) ) {
                continue;
            }
            return true;
        }

        return false;
    }

    /** @param array<string, string> $declarations */
    private function hasDefiniteBlockAxisInsets(array $declarations): bool
    {
        foreach ( array( 'inset', 'inset-block' ) as $property ) {
            $value = strtolower(CssValueInspector::withoutImportant((string) ($declarations[$property] ?? '')));
            if ( '' !== $value && ! str_contains($value, 'auto') ) {
                return true;
            }
        }
        foreach ( array( array( 'top', 'bottom' ), array( 'inset-block-start', 'inset-block-end' ) ) as $properties ) {
            $start = strtolower(CssValueInspector::withoutImportant((string) ($declarations[$properties[0]] ?? '')));
            $end = strtolower(CssValueInspector::withoutImportant((string) ($declarations[$properties[1]] ?? '')));
            if ( '' !== $start && 'auto' !== $start && '' !== $end && 'auto' !== $end ) {
                return true;
            }
        }
        return false;
    }

    private function isDefiniteBlockSize(string $value): bool
    {
        $value = strtolower(CssValueInspector::withoutImportant($value));
        if ( '' === $value || in_array($value, array( 'auto', 'none', 'unset', 'inherit', 'initial', '0', '0px', '0%', 'min-content', 'max-content', 'fit-content' ), true) ) {
            return false;
        }
        if ( 1 === preg_match('/^-?[\d.]+%$/', $value) ) {
            return false;
        }
        if ( 1 === preg_match('/^-?[\d.]+(?:px|r?em|vh|dvh|svh|lvh|vw|vmin|vmax|ch|ex|cm|mm|in|pt|pc)$/', $value) ) {
            return 0.0 < (float) $value;
        }
        return 1 === preg_match('/^(?:calc|min|max|clamp|var)\(/', $value)
            && (bool) preg_match('/(?:vh|dvh|svh|lvh|px|r?em)\b/', $value);
    }

    private function isPercentageBlockSize(string $value): bool
    {
        return 1 === preg_match('/^[\d.]+%$/', strtolower(CssValueInspector::withoutImportant($value)));
    }

    /**
     * Whether `$value` is functionally equivalent to the CSS-initial `auto` for
     * this heuristic's purposes: genuinely unset/auto, and therefore eligible
     * to receive a size from default grid/flex stretch alignment. A literal
     * zero is deliberately excluded -- it is a real, non-rescuable value, not
     * an absence of one.
     */
    private function isAutoOrUnsetBlockSize(string $value): bool
    {
        return in_array(strtolower(CssValueInspector::withoutImportant($value)), array( '', 'auto', 'unset', 'inherit', 'initial' ), true);
    }

    /**
     * Whether `$value` is a literal zero length (`0`, `0px`, `0%`, ...).
     * Meaningful only for `min-height` in {@see receivesDefiniteBlockSize}:
     * a zero minimum imposes no floor at all, so -- unlike a zero `height`,
     * which specifies the block axis outright and rules out stretch -- it
     * can never itself prevent an item's height from being resolved by the
     * default grid/flex stretch alignment. Page builders commonly pair it
     * with `height:auto` specifically to opt out of the browser's default
     * `min-height:auto` (a content-based automatic minimum) while still
     * relying on stretch for the actual size.
     */
    private function isZeroBlockSize(string $value): bool
    {
        $value = CssValueInspector::withoutImportant($value);
        return '' !== $value && ! CssValueInspector::isNonZero($value);
    }

    /**
     * Whether `$element` ends up with a definite block size once its ancestor
     * chain is accounted for, even though no single declaration on it states
     * one directly. Two indirect routes reach a definite size the same way a
     * real browser's layout does:
     *
     *  - a percentage height/min-height resolves once its containing block
     *    (the parent) itself has a definite size, transitively;
     *  - an unset/`auto` height on a CSS Grid/Flex item defaults to filling
     *    its parent's track via `align-items: normal` (which computes to
     *    `stretch`), the same way, as long as the item does not opt out with
     *    its own non-stretch `align-self`.
     *
     * A bounded, generic model of these two CSS Grid/Flex behaviors --
     * deliberately not a full layout engine -- is enough to recognize the
     * common "100% all the way up, one definite size far above" wrapper stack
     * (e.g. a repeater/slideshow item) that {@see isIntrinsicallySizedGridContainer}
     * would otherwise treat as unsized at every level, collapsing every
     * `1fr` row track it owns to a content-sized track and losing the whole subtree's
     * box even where the eventual size is genuinely resolvable.
     */
    private function receivesDefiniteBlockSize(DOMElement $element, int $depth = 0, ?string $height = null, ?string $minHeight = null): bool
    {
        if ( null === $height || null === $minHeight ) {
            $declarations = $this->gridPresentationDeclarations($element);
            $height = $this->styleResolver->customProperties->resolveCascaded((string) ($declarations['height'] ?? ''), $element);
            $minHeight = $this->styleResolver->customProperties->resolveCascaded((string) ($declarations['min-height'] ?? ''), $element);
        }
        if ( $this->isDefiniteBlockSize($height) || $this->isDefiniteBlockSize($minHeight) ) {
            return true;
        }
        if ( $this->establishesOwnDefiniteBlockSize($element, $height) ) {
            return true;
        }
        if ( self::MAX_STRETCH_ANCESTOR_DEPTH <= $depth ) {
            return false;
        }
        $parent = $element->parentNode;
        // Boxless wrappers neither establish percentage containing blocks nor
        // interrupt grid/flex item participation. Follow the layout parent,
        // not merely the DOM parent, when proving the available block size.
        while ( null !== $this->gridConditions && $parent instanceof DOMElement ) {
            $parentDeclarations = $this->gridPresentationDeclarations($parent);
            $parentDisplay = strtolower($this->styleResolver->customProperties->resolveCascaded(
                CssValueInspector::withoutImportant((string) ($parentDeclarations['display'] ?? '')),
                $parent
            ));
            if ( 'contents' !== $parentDisplay ) {
                break;
            }
            $parent = $parent->parentNode;
        }
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        $isPercentage = $this->isPercentageBlockSize($height) || $this->isPercentageBlockSize($minHeight);
        if ( $isPercentage ) {
            return $this->receivesDefiniteBlockSize($parent, $depth + 1);
        }
        if ( ! $this->isAutoOrUnsetBlockSize($height) ) {
            // A genuinely intrinsic-sizing keyword or an explicit length on
            // `height` itself governs the block axis outright, ruling out
            // stretch regardless of `min-height`.
            return false;
        }
        if ( ! $this->isAutoOrUnsetBlockSize($minHeight) && ! $this->isZeroBlockSize($minHeight) ) {
            // A genuinely intrinsic-sizing keyword (min-content, max-content,
            // fit-content, ...) or a real non-zero minimum: not a stretch
            // candidate. A literal zero minimum is excluded from this check
            // {@see isZeroBlockSize}.
            return false;
        }

        // Author styles can gate `display` behind a
        // `var(--token, var(--fallback-token))` indirection (an author-facing
        // override hook that resolves to a literal keyword like `grid` once
        // its own custom property is declared on the very same rule). Resolve
        // it against the parent so that indirection does not hide a real grid
        // container from this check.
        $parentDeclarations = $this->gridPresentationDeclarations($parent);
        $parentDisplayRaw = (string) ($parentDeclarations['display'] ?? '');
        $parentDisplay = strtolower($this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($parentDisplayRaw), $parent));
        if ( ! in_array($parentDisplay, array( 'grid', 'inline-grid', 'flex', 'inline-flex' ), true) ) {
            return false;
        }
        $flexDirectionRaw = (string) ($parentDeclarations['flex-direction'] ?? '');
        $flexDirection = strtolower($this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($flexDirectionRaw), $parent));
        if ( in_array($parentDisplay, array( 'flex', 'inline-flex' ), true)
            && in_array($flexDirection, array( 'column', 'column-reverse' ), true) ) {
            // Stretch only governs the cross axis. A column flex parent sizes
            // its children along the block axis via flex-basis/grow instead:
            // a growing item's post-flexing main size is definite exactly when
            // the container's main size is (CSS Flexbox 9.8), so it fills the
            // container's definite height. A non-growing item keeps its
            // content height and is no size source.
            return $this->growsAlongFlexMainAxis($element)
                && $this->receivesDefiniteBlockSize($parent, $depth + 1);
        }
        $alignSelfRaw = (string) ($this->gridPresentationDeclarations($element)['align-self'] ?? '');
        $alignSelf = strtolower($this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($alignSelfRaw), $element));
        if ( '' !== $alignSelf && ! in_array($alignSelf, array( 'stretch', 'auto', 'normal' ), true) ) {
            // The element opted out of the default stretch alignment, so it
            // does not receive a size from its parent's track this way.
            return false;
        }

        return $this->receivesDefiniteBlockSize($parent, $depth + 1);
    }

    /**
     * Whether a percentage height fills a stretched grid or row-flex item.
     *
     * Equal-height cards size the row from content, then stretch each item to
     * that used size. `height:100%` on the item or its descendants resolves
     * against that area even when a section ancestor's own height is auto.
     * Collapsing it to `height:auto` drops the shared baseline. Fractional
     * grid tracks also need a sibling that can make the item taller,
     * {@see isStretchedBesideGridSibling} and {@see fillsItemStretchedBesideSibling}.
     */
    private function percentageHeightFillsStretchedItem(DOMElement $element, ?callable $read = null): bool
    {
        return null !== $this->stretchedItemFilledByPercentageHeight($element, $read ?? $this->structuralReader());
    }

    /**
     * The stretched item whose used block size a percentage height on
     * `$element` resolves against, which can be `$element` itself.
     *
     * @param callable(DOMElement, string): string $read
     */
    private function stretchedItemFilledByPercentageHeight(DOMElement $element, callable $read): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $parent = $node->parentNode;
            if ( ! $parent instanceof DOMElement ) {
                return null;
            }
            if ( $node !== $element && in_array(strtolower($node->tagName), array( 'footer', 'header', 'section' ), true) ) {
                return null;
            }
            $parentDeclarations = array();
            foreach ( array( 'display', 'flex-direction', 'flex-flow', 'align-items' ) as $property ) {
                $parentDeclarations[$property] = $read($parent, $property);
            }
            $parentDisplay = strtolower($this->styleResolver->customProperties->resolveCascaded(
                CssValueInspector::withoutImportant((string) ($parentDeclarations['display'] ?? '')),
                $parent
            ));
            $flexDirection = strtolower($this->styleResolver->customProperties->resolveCascaded(
                CssValueInspector::withoutImportant((string) ($parentDeclarations['flex-direction'] ?? '')),
                $parent
            ));
            if ( '' === $flexDirection ) {
                $flexFlow = strtolower($this->styleResolver->customProperties->resolveCascaded(
                    CssValueInspector::withoutImportant((string) ($parentDeclarations['flex-flow'] ?? '')),
                    $parent
                ));
                $flexFlowAxis = (string) (CssValueSplitter::splitTopLevelWhitespace($flexFlow)[0] ?? '');
                if ( in_array($flexFlowAxis, array( 'row', 'row-reverse', 'column', 'column-reverse' ), true) ) {
                    $flexDirection = $flexFlowAxis;
                }
            }
            if ( $this->stretchesOnBlockAxis($node, $parent, $parentDeclarations, $parentDisplay, $flexDirection, $read) ) {
                return $node;
            }
            // An intermediate box that does not fill its parent breaks the
            // chain. A non-growing column-flex item keeps content height, so a
            // descendant percentage does not resolve against the stretched card.
            if ( $node !== $element && ! $this->fillsParentBlockSize($node, $parent, $parentDisplay, $flexDirection, $read) ) {
                return null;
            }
        }

        return null;
    }

    private function fillsParentBlockSize(DOMElement $element, DOMElement $parent, string $parentDisplay, string $flexDirection, callable $read): bool
    {
        $height = strtolower(CssValueInspector::withoutImportant($read($element, 'height')));
        $minHeight = strtolower(CssValueInspector::withoutImportant($read($element, 'min-height')));
        if ( $this->isPercentageBlockSize($height) || $this->isPercentageBlockSize($minHeight) ) {
            return true;
        }

        return in_array($parentDisplay, array( 'flex', 'inline-flex' ), true)
            && in_array($flexDirection, array( 'column', 'column-reverse' ), true)
            && $this->growsAlongFlexMainAxis($element, $read);
    }

    /**
     * Whether `$element` is stretched on the block axis by a grid or row-flex parent.
     *
     * Column flex is excluded: its block axis is the main axis, sized by
     * flex-grow rather than stretch.
     *
     * @param array<string, string> $parentDeclarations
     */
    private function stretchesOnBlockAxis(DOMElement $element, DOMElement $parent, array $parentDeclarations, string $parentDisplay, string $flexDirection, callable $read): bool
    {
        $stretchesCrossAxis = in_array($parentDisplay, array( 'grid', 'inline-grid' ), true)
            || ( in_array($parentDisplay, array( 'flex', 'inline-flex' ), true)
                && ! in_array($flexDirection, array( 'column', 'column-reverse' ), true) );
        if ( ! $stretchesCrossAxis ) {
            return false;
        }
        $alignSelf = strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant($read($element, 'align-self')),
            $element
        ));
        if ( 'stretch' === $alignSelf ) {
            return true;
        }
        if ( '' !== $alignSelf && ! in_array($alignSelf, array( 'auto', 'normal' ), true) ) {
            return false;
        }
        $alignItems = strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant((string) ($parentDeclarations['align-items'] ?? '')),
            $parent
        ));

        return '' === $alignItems || in_array($alignItems, array( 'normal', 'stretch' ), true);
    }

    /**
     * Whether the element's resolved `flex-grow` (longhand, else the first
     * number of the `flex` shorthand) is positive.
     */
    private function growsAlongFlexMainAxis(DOMElement $element, ?callable $read = null): bool
    {
        $read ??= $this->structuralReader();
        $grow = $this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($read($element, 'flex-grow')), $element);
        if ( '' !== trim($grow) ) {
            return CssValueInspector::growsAsFlexItem($grow);
        }

        return CssValueInspector::growsAsFlexItem($this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($read($element, 'flex')), $element));
    }

    /**
     * Whether `$element` establishes its own definite block size directly,
     * independent of any ancestor. A CSS Grid container with a genuinely
     * auto/unset `height` sizes itself, along the block axis, to the sum of
     * its own row tracks' used sizes -- the reverse relationship from
     * stretch (bottom-up, from the container's own track list, rather than
     * top-down from an ancestor). When at least one of those tracks carries
     * a definite minimum sizing function (a length, or `minmax(<length>,
     * ...)` -- e.g. a responsive `minmax(max(0.5px, calc(...)), auto)` row,
     * common in page-builder output that scales a section to the viewport),
     * the container's own auto height is thereby definite too, the same way
     * a real browser's grid track-sizing algorithm resolves it.
     *
     * An `aspect-ratio` box reaches a definite block size the same bottom-up
     * way: with `height` auto, the ratio derives the block size from the
     * inline size, so the box is exactly as definite as its own width is.
     */
    private function establishesOwnDefiniteBlockSize(DOMElement $element, string $height): bool
    {
        if ( ! $this->isAutoOrUnsetBlockSize($height) ) {
            return false;
        }
        if ( $this->aspectRatioDerivesBlockSize($element, $this->structuralReader()) ) {
            return true;
        }
        $declarations = $this->gridPresentationDeclarations($element);
        $display = strtolower($this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant((string) ($declarations['display'] ?? '')), $element));
        if ( ! in_array($display, array( 'grid', 'inline-grid' ), true) ) {
            return false;
        }
        $rows = $this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant((string) ($declarations['grid-template-rows'] ?? '')), $element);
        return $this->gridTemplateRowsContainDefiniteTrack($rows);
    }

    /**
     * Whether a declared `aspect-ratio` resolves this element's block size.
     * With `height` auto (the caller's precondition) a real ratio derives the
     * block axis from the inline one, so it is definite exactly when the
     * element's inline size is {@see hasDefiniteInlineSize}.
     *
     * `$read` returns one declared value for an element and property, so the
     * same proof runs against unconditional declarations or against one
     * condition domain (where a `@media` rule may supply both the ratio and
     * the parent's `display:flex`).
     *
     * @param callable(DOMElement, string): string $read
     */
    private function aspectRatioDerivesBlockSize(DOMElement $element, callable $read): bool
    {
        $ratio = strtolower($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant($read($element, 'aspect-ratio')),
            $element
        ));
        if ( '' === $ratio || 'auto' === $ratio || str_contains($ratio, 'auto') ) {
            return false;
        }
        if ( 1 !== preg_match('~^[\d.]+(?:\s*/\s*[\d.]+)?$~', trim($ratio)) ) {
            return false;
        }

        return $this->hasDefiniteInlineSize($element, $read);
    }

    /**
     * Whether `$element`'s inline size is definite before its block axis is laid out.
     *
     * A length `width` is, and so is a percentage of the parent's content
     * width, which for the in-flow boxes this analysis walks is itself
     * resolved before the block axis is.
     *
     * An `auto` width is definite in two cases only, each needing a parent
     * whose own inline size is definite (transitively, up to the root):
     *
     *  - a block-level box in block flow fills its containing block;
     *  - a growing item of a row flex container takes its post-flexing main
     *    size, which is definite once the container's is (CSS Flexbox 9.8).
     *
     * Every other auto-width box stays rejected because it shrinks to fit
     * and sizes its inline axis from content: an absolutely positioned or
     * floated box, an inline-level box (`inline-block`, `inline-flex`, ...),
     * a non-growing flex item, and column-flex or grid items, which this
     * analysis does not model.
     *
     * @param callable(DOMElement, string): string $read
     */
    private function hasDefiniteInlineSize(DOMElement $element, callable $read, int $depth = 0): bool
    {
        $width = $this->styleResolver->customProperties->resolveCascaded($read($element, 'width'), $element);
        if ( $this->isDefiniteBlockSize($width) || $this->isPercentageBlockSize($width) ) {
            return true;
        }
        if ( ! in_array(strtolower(CssValueInspector::withoutImportant($width)), array( '', 'auto' ), true) ) {
            return false;
        }
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || in_array(strtolower($element->tagName), array( 'body', 'html' ), true) ) {
            // The root's containing block is the viewport.
            return true;
        }
        if ( self::MAX_INLINE_SIZE_ANCESTOR_DEPTH <= $depth ) {
            return false;
        }
        $value = fn (DOMElement $node, string $property): string => strtolower(trim($this->styleResolver->customProperties->resolveCascaded(
            CssValueInspector::withoutImportant($read($node, $property)),
            $node
        )));
        if ( in_array($value($element, 'position'), array( 'absolute', 'fixed' ), true) || $this->floatsAtAnyViewport($element) ) {
            return false;
        }
        $parentDisplay = $value($parent, 'display');
        if ( in_array($parentDisplay, array( 'flex', 'inline-flex' ), true) ) {
            $direction = $value($parent, 'flex-direction');
            $axes = '' === $direction ? CssValueSplitter::splitTopLevelWhitespace($value($parent, 'flex-flow')) : array( $direction );
            if ( array() !== array_diff($axes, array( 'row', 'row-reverse', 'nowrap', 'wrap', 'wrap-reverse' )) ) {
                return false;
            }

            return $this->growsAlongFlexMainAxis($element, $read)
                && $this->hasDefiniteInlineSize($parent, $read, $depth + 1);
        }
        if ( ! $this->isBlockLevelBox($element, $value($element, 'display'))
            || ! $this->isBlockContainer($parent, $parentDisplay) ) {
            return false;
        }

        return $this->hasDefiniteInlineSize($parent, $read, $depth + 1);
    }

    /**
     * `float` is not part of the resolved presentation stream, so any author
     * declaration that floats the element, at any viewport, counts.
     */
    private function floatsAtAnyViewport(DOMElement $element): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'float' ))['float'] ?? array() as $float ) {
            if ( ! in_array(CssValueInspector::comparable($float), array( '', 'none' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /** A block-level box in flow fills its containing block's inline size. */
    private function isBlockLevelBox(DOMElement $element, string $display): bool
    {
        if ( '' === $display ) {
            return self::hasBlockDisplayByDefault($element);
        }

        return in_array($display, array( 'block', 'flow-root', 'list-item', 'flex', 'grid' ), true);
    }

    /** A box whose children lay out in block flow. */
    private function isBlockContainer(DOMElement $element, string $display): bool
    {
        if ( '' === $display ) {
            return self::hasBlockDisplayByDefault($element);
        }

        return in_array($display, array( 'block', 'flow-root', 'list-item', 'inline-block' ), true);
    }

    private static function hasBlockDisplayByDefault(DOMElement $element): bool
    {
        return 1 === preg_match(
            '/^(?:address|article|aside|blockquote|body|div|dl|dd|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|html|li|main|nav|ol|p|pre|section|ul)$/i',
            $element->tagName
        );
    }

    /** @return callable(DOMElement, string): string */
    private function structuralReader(): callable
    {
        return fn (DOMElement $element, string $property): string => (string) ($this->styleResolver->structuralPresentationDeclarations($element)[$property] ?? '');
    }

    private function gridTemplateRowsContainDefiniteTrack(string $rows): bool
    {
        foreach ( CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($rows)) as $track ) {
            if ( $this->gridRowTrackIsDefinite($track) ) {
                return true;
            }
        }
        return false;
    }

    private function gridRowTrackIsDefinite(string $track): bool
    {
        $track = trim($track);
        if ( 1 === preg_match('/^minmax\(\s*(.+)\)$/is', $track, $matches) ) {
            $parts = CssValueSplitter::splitTopLevel($matches[1], array( ',' ));
            return 2 === count($parts) && $this->isDefiniteBlockSize(trim($parts[0]));
        }
        if ( 1 === preg_match('/^repeat\(\s*(.+)\)$/i', $track, $matches) ) {
            $parts = CssValueSplitter::splitTopLevel($matches[1], array( ',' ));
            $list = $parts[1] ?? '';
            return '' !== $list && $this->gridTemplateRowsContainDefiniteTrack($list);
        }
        return $this->isDefiniteBlockSize($track);
    }

    /**
     * Unequal factors (`1fr 8fr 1fr`) are proportional geometry: an auto-height
     * grid sizes one `fr` from its content, so a track no item fills alone
     * still takes its share. A content-sized track would collapse it to zero.
     */
    private function gridTemplateRowsHaveUnequalFlexFactors(string $rows): bool
    {
        preg_match_all('/(?<![\w.-])([\d.]+)fr\b/i', $rows, $matches);
        $factors = array_unique(array_map(static fn (string $factor): float => (float) $factor, $matches[1]));

        return 1 < count(array_filter($factors, static fn (float $factor): bool => 0.0 < $factor));
    }

    private function gridTemplateRowsContainFractionalTrack(string $rows): bool
    {
        foreach ( CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($rows)) as $track ) {
            if ( $this->gridRowTrackIsFractional($track) ) {
                return true;
            }
        }
        return false;
    }

    private function gridRowTrackIsFractional(string $track): bool
    {
        $track = trim($track);
        if ( $this->isNonZeroFlexibleTrack($track) ) {
            return true;
        }
        if ( 1 !== preg_match('/^repeat\(\s*(.+)\)$/i', $track, $matches) ) {
            return false;
        }
        $parts = CssValueSplitter::splitTopLevel($matches[1], array( ',' ));
        $list = $parts[1] ?? '';
        return '' !== $list && $this->gridTemplateRowsContainFractionalTrack($list);
    }

    /** A `0fr` track absorbs no leftover space; it is a deliberate collapse (e.g. `0fr` → `1fr` disclosure panels). */
    private function isNonZeroFlexibleTrack(string $track): bool
    {
        return 1 === preg_match('/^[\d.]+fr$/i', $track) && 1 !== preg_match('/^0*\.?0*fr$/i', $track);
    }

    private function collapseFractionalGridRowTracks(string $rows): string
    {
        return implode(' ', array_map(
            fn (string $track): string => $this->collapseFractionalGridRowTrack($track),
            CssValueSplitter::splitTopLevelWhitespace($rows)
        ));
    }

    /**
     * On an auto-height grid a `1fr` row (`minmax(auto, 1fr)`) resolves to its
     * content's max-content size while keeping the automatic minimum, so an
     * item spanning it and a fixed-minimum sibling row only adds height once
     * it outgrows both rows. `minmax(auto, max-content)` keeps that sizing
     * without absorbing leftover height from a stretched parent. A
     * `min-content` track would instead receive the spanning item's whole
     * height on its own, because it is the only spanned track with an
     * intrinsic minimum.
     */
    private function collapseFractionalGridRowTrack(string $track): string
    {
        $track = trim($track);
        if ( $this->isNonZeroFlexibleTrack($track) ) {
            return 'minmax(auto,max-content)';
        }
        if ( 1 !== preg_match('/^repeat\(\s*(.+)\)$/i', $track, $matches) ) {
            return $track;
        }
        $parts = CssValueSplitter::splitTopLevel($matches[1], array( ',' ));
        if ( 2 !== count($parts) ) {
            return $track;
        }
        return 'repeat(' . $parts[0] . ', ' . $this->collapseFractionalGridRowTracks($parts[1]) . ')';
    }

    /** `rem` and `em` lengths resolve against the source document's root font size. */
    private function isWideAbsoluteMinimumWidth(string $value, DOMElement $element): bool
    {
        $value = CssValueInspector::withoutImportant($value);
        if ( 1 !== preg_match('/^(\d+(?:\.\d+)?)\s*(px|r?em)$/i', $value, $matches) ) {
            return false;
        }
        $pixels = (float) $matches[1];
        if ( 'px' !== strtolower($matches[2]) ) {
            $rootFontSize = $this->styleResolver->typography()->documentRootFontSize($element);
            if ( null === $rootFontSize ) {
                return false;
            }
            $pixels *= $rootFontSize;
        }
        return $pixels >= 640;
    }

    /**
     * @param array<string, string> $declarations
     * @param list<string>          $conditions
     */
    private function projectAutoSizedStructuralPercentageHeight(
        string $prelude,
        string $body,
        array $declarations,
        AuthorStyleAnalysis $authorStyles,
        SourceStyleResolutionState $sourceStyles,
        TransformationEvidenceState $evidence,
        array $conditions = array()
    ): string {
        $height = (string) ($declarations['height'] ?? '');
        if ( '100%' !== strtolower(CssValueInspector::withoutImportant($height)) ) {
            return $body;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $body;
        }
        $domains = self::conditionDomains($conditions);
        if ( array() === $domains ) return $body;
        $matchedSurface = false;
        foreach ( $selectors as $selector ) {
            $parsed = $sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                return $body;
            }
            $matches = $this->semanticPreparer->matchingSourceElements($authorStyles, $selector, $parsed);
            if ( array() === $matches ) {
                continue;
            }
            $matchedSurface = true;
            $autoSizedMatches = array();
            $conditionalSize = false;
            foreach ( $matches as $element ) {
                $autoSized = true;
                foreach ( $domains as $domain ) {
                    if ( ! $this->isAutoSizedStructuralPercentageHeight($element, $authorStyles, $domain, $conditionalSize) ) {
                        $autoSized = false;
                        break;
                    }
                }
                if ( $autoSized ) {
                    $autoSizedMatches[] = $element;
                }
            }
            if ( count($autoSizedMatches) !== count($matches) ) {
                if ( $conditionalSize || array() !== $autoSizedMatches ) {
                    $evidence->recordResponsiveHeightAmbiguity($selector, $height);
                }
                return $body;
            }
        }
        if ( ! $matchedSurface ) {
            return $body;
        }
        $important = CssValueInspector::isImportant($height) ? '!important' : '';
        return self::withReplacedDeclaration($body, 'height', 'height:auto' . $important);
    }

    /** @param list<string> $conditions */
    private function isAutoSizedStructuralPercentageHeight(DOMElement $element, AuthorStyleAnalysis $authorStyles, array $conditions, bool &$conditionalSize): bool
    {
        if ( in_array(strtolower($element->tagName), array( 'canvas', 'embed', 'iframe', 'img', 'input', 'object', 'picture', 'svg', 'video' ), true) ) {
            return false;
        }
        if ( $this->isPositionedUnderConditions($element, $conditions) ) {
            return false;
        }
        $read = fn (DOMElement $node, string $property): string => $this->presentationValueUnderConditions($node, $property, $conditions);
        if ( $this->receivesDefiniteBlockSize($element) || $this->percentageHeightFillsStretchedItem($element, $read) ) {
            return false;
        }
        if ( $this->fillsStretchedItemUnderAuthorDomain($element, $authorStyles, $conditions) ) {
            $conditionalSize = true;
            return false;
        }
        $ancestor = $element->parentNode;
        while ( $ancestor instanceof DOMElement && $ancestor !== $authorStyles->sourceBody() ) {
            if ( $this->isPositionedUnderConditions($ancestor, $conditions) ) {
                return false;
            }
            $ancestorHeight = strtolower(CssValueInspector::withoutImportant($read($ancestor, 'height')));
            if ( ! in_array($ancestorHeight, array( '', 'auto', '100%' ), true) ) {
                return false;
            }
            if ( $this->hasDefiniteBlockSizeUnderConditions($ancestor, $conditions) ) {
                $conditionalSize = true;
                return false;
            }
            if ( in_array(strtolower($ancestor->tagName), array( 'footer', 'header', 'section' ), true) ) {
                return in_array($ancestorHeight, array( '', 'auto' ), true);
            }
            $ancestor = $ancestor->parentNode;
        }
        return false;
    }

    /**
     * An unconditional fill can still resolve against a stretched grid or
     * row-flex item whose container is laid out only under a condition, such
     * as a two-column `@media` or `@container` grid. The percentage resolves
     * there in the source, so it must not be rewritten globally. Read the
     * stretch chain under each condition stack the author declared on it.
     *
     * @param list<string> $conditions
     */
    private function fillsStretchedItemUnderAuthorDomain(DOMElement $element, AuthorStyleAnalysis $authorStyles, array $conditions): bool
    {
        foreach ( self::restatableConditions($conditions) as $condition ) {
            if ( '@mediaall' !== $condition ) {
                return false;
            }
        }
        $domains = array();
        for ( $node = $element; $node instanceof DOMElement && $node !== $authorStyles->sourceBody(); $node = $node->parentNode ) {
            foreach ( array( 'display', 'flex-direction', 'flex-flow', 'align-items', 'align-self', 'height', 'min-height', 'flex-grow', 'flex' ) as $property ) {
                foreach ( $this->styleResolver->conditionalStyle()->declaredPresentation($node, $property)->conditionStacks() as $stack ) {
                    $domains[serialize($stack)] = array_merge($conditions, $stack);
                }
            }
            if ( $node !== $element && in_array(strtolower($node->tagName), array( 'footer', 'header', 'section' ), true) ) {
                break;
            }
        }
        if ( count($domains) > 64 ) {
            return false;
        }
        foreach ( $domains as $domain ) {
            $read = fn (DOMElement $node, string $property): string => $this->presentationValueUnderConditions($node, $property, $domain);
            if ( $this->percentageHeightFillsStretchedItem($element, $read) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A conditioned fill reads sizes in its own condition domain. An
     * unconditional fill must also survive every author-declared domain:
     * rewriting it globally is unsafe if any of those can resolve its height.
     * Resolve height, ratio and width together so conditional declarations
     * participate in the same cascade, including unconditional/inline values.
     *
     * @param list<string> $conditions
     */
    private function hasDefiniteBlockSizeUnderConditions(DOMElement $element, array $conditions): bool
    {
        $domains = array( $conditions );
        if ( array() === self::restatableConditions($conditions) ) {
            foreach ( array( 'height', 'aspect-ratio', 'width' ) as $property ) {
                foreach ( $this->styleResolver->conditionalStyle()->declaredPresentation($element, $property)->conditionStacks() as $stack ) {
                    $domains[] = $stack;
                }
            }
        }
        foreach ( $domains as $domain ) {
            $read = fn (DOMElement $node, string $property): string => $this->presentationValueUnderConditions($node, $property, $domain);
            $height = $this->styleResolver->customProperties->resolveCascaded($read($element, 'height'), $element);
            if ( $this->isDefiniteBlockSize($height)
                || ($this->isAutoOrUnsetBlockSize($height) && $this->aspectRatioDerivesBlockSize($element, $read)) ) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $conditions */
    private function isPositionedUnderConditions(DOMElement $element, array $conditions): bool
    {
        $position = $this->presentationValueUnderConditions($element, 'position', $conditions);
        return in_array(CssValueInspector::comparable($position), array( 'absolute', 'fixed' ), true);
    }

    /**
     * Resolve only author declarations guaranteed by this rule's condition
     * domain, using the same ordered declaration set as definite-height proof.
     * Position is not inherited: a parent's declaration cannot position a child.
     * Inline declarations retain their ordinary cascade/importance priority.
     *
     * @param list<string> $conditions
     */
    private function presentationValueUnderConditions(DOMElement $element, string $property, array $conditions): string
    {
        $held = self::restatableConditions($conditions);
        $value = $this->styleResolver->conditionalStyle()->declaredPresentation($element, $property)->resolvedValueWhere(
            static function (array $stack) use ($held): bool {
                // An intersection implies the stack if it implies at least
                // one alternative at every level. No product is needed here.
                foreach ( $stack as $condition ) {
                    $implied = false;
                    foreach ( self::conditionAlternatives($condition) as $alternative ) {
                        if ( array() === array_diff(self::restatableConditions(array($alternative)), $held) ) {
                            $implied = true;
                            break;
                        }
                    }
                    if ( ! $implied ) return false;
                }
                return true;
            }
        );
        $inline = SourceDeclarations::inline($element);
        if ( isset($inline[$property]) && CssCascade::wins(
            array( 'important' => CssValueInspector::isImportant($inline[$property]), 'inline' => true, 'specificity' => 0, 'order' => 1 ),
            array( 'important' => CssValueInspector::isImportant($value), 'inline' => false, 'specificity' => 0, 'order' => 0 )
        ) ) {
            return $inline[$property];
        }
        return $value;
    }

    /**
     * Viewport and feature conditions, normalized for comparison. A cascade
     * `@layer` scopes a declaration without conditioning it.
     *
     * @param list<string> $conditions
     * @return list<string>
     */
    private static function restatableConditions(array $conditions): array
    {
        $normalized = array();
        foreach ( $conditions as $condition ) {
            $condition = (string) preg_replace('/(@media\s+|,\s*)all\s+and\s+/i', '$1', $condition);
            $condition = strtolower((string) preg_replace('/\s+/', '', (string) $condition));
            if ( '' !== $condition && ! str_starts_with($condition, '@layer') ) {
                $normalized[] = $condition;
            }
        }

        return $normalized;
    }

    /**
     * Expand media-query lists into independent condition stacks. Nested lists
     * form a product; declarations in one alternative must not leak into another.
     *
     * @param list<string> $conditions
     * @return list<list<string>>
     */
    private static function conditionDomains(array $conditions): array
    {
        $domains = array( array() );
        foreach ( $conditions as $condition ) {
            $alternatives = self::conditionAlternatives($condition);
            if ( count($domains) * count($alternatives) > 64 ) return array();
            $expanded = array();
            foreach ( $domains as $domain ) {
                foreach ( $alternatives as $alternative ) {
                    $expanded[] = array_merge($domain, self::restatableConditions(array( $alternative )));
                }
            }
            $domains = $expanded;
        }
        return $domains;
    }

    /** @return list<string> */
    private static function conditionAlternatives(string $condition): array
    {
        return 1 === preg_match('/^@media\s*(.*)$/is', trim($condition), $match)
            ? array_map(static fn (string $query): string => '@media ' . trim($query), CssValueSplitter::splitTopLevel($match[1], array(',')))
            : array($condition);
    }

    private function isPageShellOrSectionSurface(DOMElement $element, AuthorStyleAnalysis $authorStyles): bool
    {
        if ( $element->parentNode === $authorStyles->sourceBody() ) {
            return true;
        }
        if ( $element->getElementsByTagName('main')->length > 0 ) {
            return true;
        }
        if ( in_array(strtolower($element->tagName), array( 'header', 'main', 'footer', 'section' ), true) ) {
            return true;
        }
        $parent = $element->parentNode;
        return $parent instanceof DOMElement
            && $parent->parentNode === $authorStyles->sourceBody()
            && SourceDom::childElementCount($parent) > 1;
    }

}
