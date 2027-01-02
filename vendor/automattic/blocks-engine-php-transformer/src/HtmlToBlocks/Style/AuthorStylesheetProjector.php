<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LayoutTableLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WordPressCommentForm;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeviceImageSources;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/** Projects authored selectors and declarations onto canonical block markup. */
final class AuthorStylesheetProjector
{
    /** Leaves out links of a block with its own link colour, at no specificity. */
    public const BLOCK_LINK_COLOR_SPARE = ':where(:not([class~=has-link-color] *))';

    /** The same for a selector that also paints other elements, which keep its colour there. */
    private const BLOCK_LINK_COLOR_SPARE_LINKS = ':where(:not([class~=has-link-color] a))';

    /** Leaves out text of a block with its own text colour, at no specificity. */
    public const BLOCK_TEXT_COLOR_SPARE = ':where(:not([class~=has-text-color] *))';

    public const INLINE_LAYOUT_CARRIER_CLASS = 'blocks-engine-inline-layout-carrier';

    /**
     * Class no emitted element carries. A type selector whose only source
     * subjects were menu toggles dropped for Core's native overlay control is
     * bound to it, so the rule stays readable in the projected stylesheet but
     * can no longer reach the open/close buttons Core renders in their place.
     */
    public const SUPERSEDED_MENU_TOGGLE_CLASS = 'blocks-engine-superseded-menu-toggle';

    /** Properties that decide whether the source drew a space between inline menu items. */
    private const NAVIGATION_ITEM_SPACE_PROPERTIES = array( 'display', 'float', 'position', 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'word-spacing', 'white-space', 'white-space-collapse' );

    /** Whether the rule being projected restated `box-sizing:content-box`. */
    private bool $contentBoxRestated = false;

    /** Authored cascade position of the rule that restated `box-sizing:content-box`. */
    private ?int $contentBoxOrder = null;

    /** @var list<array{selector: string, conditions: list<string>, value: string, order: int}> */
    private array $contentBoxOverrides = array();

    private readonly ButtonDeclarationRouting $buttonDeclarationRouting;

    private ?string $layoutMarkup = null;

    /** The parsed `$layoutMarkup`. */
    private ?\DOMDocument $layoutDocument = null;

    /** @var array{index: CssElementCandidateIndex, classes: array<int, array<string, int>>, names: list<string>}|null */
    private ?array $layoutSubjects = null;

    /** Projects source selectors onto the block markup they convert to. */
    private readonly AuthorSelectorProjector $selectors;

    private readonly NavigationContainerHostScope $navigationContainerScope;

    /**
     * Element facts remembered for one projection pass. Each layered rule
     * re-asks them about every source element it reaches, yet the answer
     * depends only on the element, so a stylesheet whose rules reach the
     * same elements many times would otherwise recompute them per rule. The
     * analyzed source is fixed while a pass runs; see project().
     *
     * @var \WeakMap<DOMElement, array<string, bool>>|null Family => wholly layered.
     */
    private ?\WeakMap $passLayering = null;

    /** @var \WeakMap<DOMElement, LayoutParticipation>|null */
    private ?\WeakMap $passParticipation = null;

    /** @var array<string, true>|null {@see self::contestedImagePaint()} */
    private ?array $passContestedImagePaint = null;

    /** @var \WeakMap<DOMElement, bool>|null Form => whether a provider materializes it. */
    private ?\WeakMap $passProviderForms = null;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly AuthorSelectorSemanticPreparer $semanticPreparer,
        private readonly AuthorStyleRuleProjector $ruleBodyProjector,
        private readonly SourceStyleResolutionState $sourceStyles
    ) {
        $this->buttonDeclarationRouting = new ButtonDeclarationRouting($styleResolver, $semanticPreparer);
        $this->selectors = new AuthorSelectorProjector($styleResolver, $semanticPreparer);
        $this->navigationContainerScope = new NavigationContainerHostScope();
    }

    /**
     * @param list<string> $outerConditions Conditions that scope the whole
     *     stylesheet from outside its text, such as a link's media attribute.
     *     They reach only the rule-body projections that compare against the
     *     analyzed source cascade, which already reads the stylesheet under them.
     */
    public function project(string $stylesheet, AuthorStylesheetProjectionContext $context, array $outerConditions = array()): string
    {
        $layering = $this->passLayering;
        $participation = $this->passParticipation;
        $providerForms = $this->passProviderForms;
        $this->passLayering = new \WeakMap();
        $this->passParticipation = new \WeakMap();
        $this->passContestedImagePaint = null;
        $this->passProviderForms = new \WeakMap();
        try {
            return $this->projectPass($stylesheet, $context, $outerConditions);
        } finally {
            $this->passLayering = $layering;
            $this->passParticipation = $participation;
            $this->passContestedImagePaint = null;
            $this->passProviderForms = $providerForms;
        }
    }

    /** @param list<string> $outerConditions */
    private function projectPass(string $stylesheet, AuthorStylesheetProjectionContext $context, array $outerConditions): string
    {
        $bridges = array();
        $layoutSubjects = $this->implicitLayoutSubjects($context->emittedMarkup);
        $emittedDocument = $this->layoutDocument;
        $navigationHosts = array();
        $navigationRoots = $this->navigationContainerScope->navigationRootClassLists($context->emittedMarkup);
        $clips = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips::replacements($context->authorStyles->sourceBody(), $this->styleResolver);
        $deviceClassButtonBox = new DeviceClassButtonBox($this->selectors, $context);
        $deviceClassLayout = new DeviceClassLayout(self::formElements($context->authorStyles->sourceBody()));
        $projectedRules = $this->projectedRules($context);
        $projected = ( new CssStylesheetTransformer() )->transformStyleRules(
            $stylesheet,
            function (string $prelude, string $body, array $ancestors = array()) use ($context, $projectedRules, $outerConditions, $clips, $navigationRoots, $layoutSubjects, $deviceClassButtonBox, $deviceClassLayout, &$bridges, &$navigationHosts): string {
                $body = StateColorOwnership::projectedBody($prelude, $body, $context->selectorProjections);
                $css = $this->projectStyleRuleOnce($prelude, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips::rewrite($body, $clips), $context, $ancestors, $outerConditions, $projectedRules);
                $css = $this->withProviderFieldWrapperHeight($prelude, $css, $context);
                $css = $this->layoutDisplayRules($css, $layoutSubjects);
                $css .= $this->runtimeCommentControlRule($prelude, $body, $context);
                $carouselControls = $this->selectors->capturedCarouselControlPrelude($prelude, $context);
                if ('' !== $carouselControls) $css .= $carouselControls . '{' . $body . '}';
                $css .= $deviceClassButtonBox->rules($prelude, $body);
                $css .= $deviceClassLayout->rules($prelude, $body);
                $bridge = $this->projectedLayerBridge($prelude, $css, $ancestors, $context);
                if ( '' !== $bridge ) $bridges[$bridge] = true;
                foreach ( $this->navigationContainerHosts($prelude, $context, $navigationRoots) as $host ) {
                    if ( ! in_array($host, $navigationHosts, true) ) $navigationHosts[] = $host;
                }
                return $css;
            }
        );
        $projected .= implode('', array_keys($bridges));
        $projected .= $this->navigationContainerScope->neutralizingRules(
            $projected,
            $navigationHosts,
            $this->sourceElementMatcher($context),
            fn (\DOMElement $element): array => $context->sourceStyles->matchingRules($element, 'static-conditional')
        );
        $projected = $this->buttonLinkWidthRules($projected, $context);
        if ( NativeImageLeafPresentation::replaysPicture($context->emittedMarkup) ) {
            $projected = (new CssStylesheetTransformer())->transformStyleRules($projected, static function (string $prelude, string $body): string {
                $arms = str_contains($prelude, '.wp-block-image') ? CssStylesheetTransformer::splitSelectorList($prelude) : null;
                return (null === $arms ? $prelude : implode(',', NativeImageLeafPresentation::withReplayedPictureLeaves($arms))) . '{' . $body . '}';
            });
        }
        if ( DeviceImageSources::replaysInline($context->emittedMarkup) ) {
            $projected = DeviceImageSources::reachingInlineImages($projected);
        }
        if ( $context->emits(ImageLowering::BACKGROUND_IMAGE_CLASS) ) {
            // A materialized background is paint, not another author subject.
            // Exclude both its synthetic wrapper and leaf without changing the
            // author's specificity or resetting legitimate inherited values.
            // Those elements are a figure and an img carrying only engine
            // classes, so only a subject compound typed for them (or untyped)
            // and without a class or id hook can reach them.
            $projected = (new CssStylesheetTransformer())->transformStyleRules($projected, static function (string $prelude, string $body): string {
                $arms = CssStylesheetTransformer::splitSelectorList($prelude);
                // Custom properties paint nothing on the background either.
                if ( null === $arms || self::declaresOnlyCustomProperties($body) ) return $prelude . '{' . $body . '}';
                $class = '.' . ImageLowering::BACKGROUND_IMAGE_CLASS;
                // A figure that is its host's own box stays an author subject;
                // only the image inside it is the materialized paint.
                $guard = ':where(:not(' . $class . ',' . $class . ' *,.' . ImageLowering::BACKGROUND_IMAGE_FIGURE_HOST_CLASS . ' *))';
                foreach ( $arms as &$arm ) {
                    $insert = self::backgroundGuardOffset($arm);
                    if ( null !== $insert ) $arm = substr($arm, 0, $insert) . $guard . substr($arm, $insert);
                }
                unset($arm);
                return implode(',', $arms) . '{' . $body . '}';
            });
        }
        // Engine class tokens must not satisfy an authored class substring.
        $projected = $context->authorStyles->classAttributeSelectors()->stylesheet($projected);
        // Only important declarations count, so drop every other state rule
        // before matching the rest against each block's source elements.
        $importantStateRules = array();
        foreach ($context->sourceStyles->navigationStateRules() as $rule) {
            if (array() !== array_filter($rule['declarations'], static fn (mixed $value): bool => CssValueInspector::isImportant((string) $value))) {
                $rule['parsed_selector'] = $context->sourceStyles->parsedSelector((string) ($rule['base_selector'] ?? ''));
                $importantStateRules[] = $rule;
            }
        }
        $importantStateIndex = CssSubjectIndex::build($importantStateRules, true);
        $projected = BlockOwnedImportantGuard::stylesheet(
            $projected,
            $emittedDocument,
            fn (DOMElement $link, string $property): bool => $this->restatesImportantSource($link, $property, $context, $importantStateIndex),
            $context->onlyMatchedRules,
            $context->selectedDocumentVisibility
        );
        $projected = ButtonLabelColorGuard::stylesheet($projected, $emittedDocument);
        $ids = ScopedAnchorSelectorProjection::identities($context->authorStyles, $context->selectorProjections->releasedIds());
        $projected = EngineMarker::compactDeviceScope($projected);
        if ( array() !== $ids ) {
            $hasNamespace = (bool) preg_match('/@namespace\b/i', $projected);
            return (new CssStylesheetTransformer())->transformStyleRules($projected, static function (string $selector, string $body) use ($ids, $hasNamespace): string {
                $selector = ScopedAnchorSelectorProjection::selector($selector, $ids);
                return ($hasNamespace ? $selector : CssSelectorListCompactor::compact($selector)) . '{' . $body . '}';
            });
        }
        return CssSelectorListCompactor::stylesheet($projected);
    }

    /**
     * Navigation wrapper hosts a source rule names (see NavigationContainerHostScope).
     *
     * @param list<list<string>> $roots Navigation root class lists for this projection.
     * @return list<list<string>>
     */
    private function navigationContainerHosts(string $prelude, AuthorStylesheetProjectionContext $context, array $roots): array
    {
        return $this->navigationContainerScope->hostClassSets($prelude, $roots, $this->sourceElementMatcher($context));
    }

    /** @return callable(string): list<\DOMElement> Source elements matching a class compound. */
    private function sourceElementMatcher(AuthorStylesheetProjectionContext $context): callable
    {
        return function (string $compound) use ($context): array {
            $parsed = $context->sourceStyles->parsedSelector($compound);
            return $parsed['supported'] ? $this->selectors->matchingSourceElements($compound, $parsed, $context) : array();
        };
    }

    /**
     * A provider-materialized form control sits inside the provider's field
     * wrapper, a box the source did not have between the control and its
     * authored parent. A percentage height on the control resolved against
     * that parent in the source; against the auto-height wrapper it resolves
     * to nothing, so `textarea{height:100%}` no longer fills its column.
     *
     * When every element the rule selects is such a control, its parent on
     * the front end is the provider wrapper, so the projected rule passes the
     * parent's height through it with a nested `:has(>&){height:100%}`: the
     * control's percentage then resolves against the same box it did in the
     * source, and an auto-height parent leaves the wrapper auto as before.
     * Nesting states the wrapper by the rule's own selector instead of
     * repeating it, and a control's own `height:100%` shares that rule.
     *
     * A control whose source parent is its own frame (an exclusive box below
     * its caption level) keeps that frame as its parent: the provider renders
     * the frame around its control inside the wrapper. The percentage already
     * resolves against the source box there, and a nested `:has(>&)` would
     * land on the frame itself and override the frame's own height.
     */
    private function withProviderFieldWrapperHeight(string $prelude, string $css, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! str_contains($css, '%') ) return $css;
        $percentHeight = static fn (string $property, string $value): bool => in_array(strtolower($property), array( 'height', 'min-height', 'max-height' ), true) && 1 === preg_match('/\d%/', $value);
        $controls = 0;
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $selector = preg_replace(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, '', $selector) ?? $selector;
            if ( str_contains($selector, '::') ) return $css;
            foreach ( $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context) as $element ) {
                $form = SourceDom::ancestorElement($element, 'form');
                if ( null === $form || ! FormControlClassifier::isDataEntryControl($element) || ! $this->isProviderForm($form) || self::isInOwnControlFrame($element) ) return $css;
                ++$controls;
            }
        }
        if ( 0 === $controls ) return $css;
        $transformer = new CssStylesheetTransformer();

        return $transformer->transformStyleRules($css, static function (string $selector, string $body) use ($transformer, $percentHeight): string {
            $parts = $transformer->splitStyleRuleBody($body);
            // An editor-canvas restatement has no provider wrapper, and a
            // body that already nests rules is left as authored.
            if ( str_contains($selector, EditorShellBoundary::EDITOR_SCOPE) || 1 !== count($parts) || ! isset($parts[0]['declarations']) ) return $selector . '{' . $body . '}';
            $declarations = CssValueSplitter::splitTopLevel($body, array( ';' ));
            $kept = array();
            $percent = false;
            $shared = null;
            foreach ( $declarations as $declaration ) {
                [$property, $value] = array_map('trim', explode(':', $declaration, 2)) + array( '', '' );
                if ( $percentHeight($property, $value) ) $percent = true;
                if ( null === $shared && 'height' === strtolower($property) && '100%' === $value && 1 === count(array_filter($declarations, static fn (string $other): bool => 1 === preg_match('/^\s*height\s*:/i', $other))) ) {
                    $shared = $declaration;
                    continue;
                }
                $kept[] = $declaration;
            }
            if ( ! $percent ) return $selector . '{' . $body . '}';
            $nested = null === $shared ? ':has(>&){height:100%}' : '&,:has(>&){' . $shared . '}';

            return $selector . '{' . implode(';', $kept) . ( array() === $kept ? '' : ';' ) . $nested . '}';
        });
    }

    /** @return iterable<DOMElement> */
    private static function formElements(DOMElement $body): iterable
    {
        foreach ( $body->getElementsByTagName('form') as $form ) {
            yield from $form->getElementsByTagName('*');
        }
    }

    private function isProviderForm(DOMElement $form): bool
    {
        $known = $this->passProviderForms[$form] ?? null;
        if ( null !== $known ) return $known;
        $provider = array() !== FormDispatcher::hostRenderedClasses($form);
        if ( null !== $this->passProviderForms ) $this->passProviderForms[$form] = $provider;
        return $provider;
    }

    /**
     * Whether the control's source parent is a frame of the control's own box:
     * a wrapper holding only the control, below the level that holds its
     * caption. Provider substitution renders that frame around the control.
     */
    private static function isInOwnControlFrame(DOMElement $control): bool
    {
        $parent = $control->parentNode;
        if ( ! $parent instanceof DOMElement || in_array(strtolower($parent->tagName), array( 'form', 'fieldset', 'label' ), true) ) return false;
        $label = FormControlLabel::element($control);
        if ( null === $label || $parent->isSameNode($label) || SourceDom::elementContains($parent, $label) ) return false;
        foreach ( $parent->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $child->isSameNode($control) ) return false;
        }

        return true;
    }

    /**
     * Only width competes with core/buttons' (0,2,0) width:100% default.
     * Weight all projected authored widths equally, including auto and
     * conditional resets, but leave color and other presentation at their
     * source specificity so theme.json's lifted button values can still win.
     */
    private function buttonLinkWidthRules(string $css, AuthorStylesheetProjectionContext $context): string
    {
        $target = '> :where(.wp-block-button__link)';
        $shim = ':not(.' . $context->authorStyles->classSpecificityShim() . ')';
        return (new CssStylesheetTransformer())->transform($css, static function (string $prelude, string $body) use ($target, $shim): string|array {
            if ( ! str_contains($prelude, $target) ) return $prelude;
            $weighted = implode(',', array_map(
                static fn (string $arm): string => str_replace($target, $target . $shim . $shim, $arm),
                CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude)
            ));
            $runs = array();
            foreach ( CssValueSplitter::splitTopLevel($body, array(';')) as $declaration ) {
                if ( '' === trim($declaration) ) continue;
                $selector = 1 === preg_match('/^\s*width\s*:/i', $declaration) ? $weighted : $prelude;
                $last = count($runs) - 1;
                if ( $last >= 0 && $runs[$last]['prelude'] === $selector ) {
                    $runs[$last]['body'] .= ';' . $declaration;
                } else {
                    $runs[] = array('prelude' => $selector, 'body' => $declaration);
                }
            }
            return $runs;
        });
    }

    /**
     * Core adds display through body .is-layout-flex/grid at render time.
     * Weight every authored display equally on those subjects, including
     * conditional resets, without changing display on ordinary source boxes.
     * Existing root-weighted projections already own their Core baseline.
     *
     * @param array{index: CssElementCandidateIndex, classes: array<int, array<string, int>>, names: list<string>}|null $subjects
     */
    private function layoutDisplayRules(string $css, ?array $subjects): string
    {
        if ( null === $subjects ) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $selector, string $body) use ($subjects): string {
            $display = SourceDeclarations::verbatim($body)['display'] ?? null;
            if ( null === $display ) return $selector . '{' . $body . '}';
            $targets = array();
            foreach ( CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm ) {
                // Pseudo-elements do not own Core's layout box.
                if ( str_contains($arm, '::') || str_contains($arm, ':root') ) continue;
                $parsed = CssSelectorMatcher::parse($arm);
                if ( ! $parsed['supported'] ) continue;
                // Test only implicit-layout hosts. RichText carriers have no
                // Core default of their own; the index rules out their tag
                // and attribute hooks when no host carries them. Don't skip
                // by engine prefix: control hooks can target a Core wrapper.
                $candidates = $subjects['index']->candidates($parsed);
                if ( array() === $candidates ) continue;
                $byClass = array();
                foreach ( $candidates as $element ) {
                    foreach ( $subjects['classes'][spl_object_id($element)] as $order ) {
                        $byClass[$order][] = $element;
                    }
                }
                // Preserve class order and the matcher's per-class batch
                // behavior when it exhausts its step budget.
                ksort($byClass);
                $classes = array();
                foreach ( $byClass as $order => $elements ) {
                    if ( array() !== CssSelectorMatcher::filterMatching($elements, $parsed, true, $subjects['index']->cache) ) {
                        $classes[] = '.' . $subjects['names'][$order];
                    }
                }
                if ( array() !== $classes ) $targets[] = ':root:root ' . $arm . ':where(' . implode(',', $classes) . ')';
            }
            return $selector . '{' . $body . '}'
                . (array() === $targets ? '' : implode(',', $targets) . '{display:' . $display . '}');
        });
    }

    /**
     * Core applies implicit layout defaults only at render time. Read those
     * defaults from the same block metadata used by attribute normalization;
     * ordinary CSS-owned boxes must not gain another display projection.
     *
     * All stylesheets projected onto this markup share an index and match cache.
     *
     * @return array{index: CssElementCandidateIndex, classes: array<int, array<string, int>>, names: list<string>}|null
     */
    private function implicitLayoutSubjects(string $markup): ?array
    {
        if ( $markup === $this->layoutMarkup ) return $this->layoutSubjects;
        $classesByElement = array();
        $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
        $subjects = array();
        $classOrder = array();
        $implicit = array();
        $document = \Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization::parseFragment($markup);
        foreach ( $document->getElementsByTagName('*') as $element ) {
            foreach ( SourceDom::tokens($element->getAttribute('class')) as $class ) {
                if ( ! str_starts_with($class, 'wp-block-') ) continue;
                if ( ! isset($implicit[$class]) ) {
                    $metadata = $runtime->blockMetadata('core/' . substr($class, 9));
                    $implicit[$class] = in_array($metadata['supports']['layout']['default']['type'] ?? '', array('flex', 'grid'), true);
                }
                if ( $implicit[$class] ) {
                    $key = spl_object_id($element);
                    $subjects[$key] = $element;
                    $classOrder[$class] ??= count($classOrder);
                    $classesByElement[$key][$class] = $classOrder[$class];
                }
            }
        }
        $this->layoutMarkup = $markup;
        $this->layoutDocument = $document;
        return $this->layoutSubjects = array() === $subjects ? null : array(
            'index' => new CssElementCandidateIndex($subjects),
            'classes' => $classesByElement,
            'names' => array_keys($classOrder),
        );
    }

    /**
     * Roll Core's unlayered defaults back to the original author cascade, not
     * to a copied value. Layer order, important declarations and state/media
     * changes therefore remain owned by the source stylesheet.
     *
     * @param list<string> $ancestors
     */
    private function projectedLayerBridge(string $prelude, string $css, array $ancestors, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! array_filter($ancestors, static fn (string $condition): bool => 1 === preg_match('/^@layer\\b/i', trim($condition))) ) return '';
        $subjects = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            // Match potential state subjects; the emitted selector retains the
            // state itself, so the bridge cannot activate it at rest.
            $selector = preg_replace(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, '', $selector) ?? $selector;
            foreach ( $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context) as $element ) {
                $subjects[spl_object_id($element)] = $element;
            }
        }
        if ( array() === $subjects ) return '';
        $rules = '';
        (new CssStylesheetTransformer())->visitStyleRules($css, function (string $selector, string $body) use (&$rules, $subjects): void {
            // Only positive block targets own this escape. A projected arm in
            // a mixed selector list must not lend ownership to authored inline
            // subjects, nor do RichText carriers have Core block defaults.
            // A pseudo-element is not valid inside `:is()`, so such an arm can
            // never match there: shipping it only adds weight.
            $targets = array_filter(CssStylesheetTransformer::splitSelectorList($selector) ?? array(), static function (string $arm): bool {
                if ( CssStylesheetTransformer::namesPseudoElement($arm) ) return false;
                $positive = CssSelectorCompoundInspector::positiveSelector($arm);
                return 1 === preg_match('/\\.(?:wp-block-|blocks-engine-|is-layout-(?:flex|grid)\\b)/', $positive)
                    && ! preg_match('/\\.blocks-engine-(?:role-richtext\\b|richtext-)/', $positive);
            });
            if ( array() === $targets ) return;
            $selector = implode(',', $targets);
            $properties = array();
            foreach ( SourceDeclarations::verbatim($body) as $property => $value ) {
                if ( str_starts_with($property, '--') || str_contains($value, '!important') ) continue;
                $family = explode('-', $property)[0];
                // Shorthands and their longhands must veto each other. Custom
                // properties stay in their source origin and need no bridge.
                $pattern = '/^' . preg_quote($family, '/') . '(?:-.*)?$/';
                $layered = true;
                foreach ( $subjects as $element ) {
                    if ( ! $this->familyIsLayered($element, $family, $pattern) ) $layered = false;
                }
                if ( $layered ) $properties[] = $property . ':revert-layer';
            }
            if ( array() !== $properties ) {
                $rules .= ':root:root:root :is(' . $selector . '){' . implode(';', $properties) . '}';
            }
        });
        foreach ( array_reverse($ancestors) as $condition ) {
            if ( ! preg_match('/^@layer\\b/i', trim($condition)) && '' !== $rules ) $rules = $condition . '{' . $rules . '}';
        }
        return $rules;
    }

    /**
     * Whether every author rule reaching the element that declares the family
     * is layered. The pattern derives from the family alone, so the family
     * names the answer for the whole pass.
     */
    private function familyIsLayered(DOMElement $element, string $family, string $pattern): bool
    {
        if ( null === $this->passLayering ) {
            return $this->styleResolver->authorPropertyFamilyLayering($element, array($family => $pattern), true)[$family] ?? false;
        }
        $known = $this->passLayering[$element] ?? array();
        if ( ! isset($known[$family]) ) {
            $known[$family] = $this->styleResolver->authorPropertyFamilyLayering($element, array($family => $pattern), true)[$family] ?? false;
            $this->passLayering[$element] = $known;
        }
        return $known[$family];
    }

    /** The source element's layout participation, resolved once per pass. */
    private function layoutParticipation(DOMElement $element): LayoutParticipation
    {
        if ( null === $this->passParticipation ) {
            return LayoutParticipation::resolve($element, $this->styleResolver);
        }
        return $this->passParticipation[$element] ??= LayoutParticipation::resolve($element, $this->styleResolver);
    }

    /**
     * Core's unlayered element-button defaults otherwise hide layered source
     * paint, including hover. Keep the escape in support CSS, outside @layer,
     * and never promote paint to native button attributes/inline styles.
     */
    public function controlCarrierLayerRevertRule(DOMElement $element, string $marker): string
    {
        $families = array(
            'background-color' => '/^background(?:-.*)?$/',
            'color' => '/^color$/',
            'padding' => '/^padding(?:-.*)?$/',
            'border-width' => '/^border(?:-(?:width|top|right|bottom|left|block|inline)(?:-(?:start|end))?(?:-width)?)?$/',
            'font-size' => '/^font(?:-size)?$/',
            'font-family' => '/^font(?:-family)?$/',
            'font-style' => '/^font(?:-style)?$/',
            'font-weight' => '/^font(?:-weight)?$/',
            'letter-spacing' => '/^letter-spacing$/',
            'text-transform' => '/^text-transform$/',
            'line-height' => '/^(?:font|line-height)$/',
            'text-decoration' => '/^text-decoration(?:-.*)?$/',
        );
        $reverted = array_keys(array_filter($this->styleResolver->authorPropertyFamilyLayering($element, $families)));
        if ( array() === $reverted ) {
            return '';
        }

        return ':root .' . $marker . '>.wp-block-button__link{' . implode(';', array_map(static fn (string $property): string => $property . ':revert-layer', $reverted)) . '}';
    }

    /** @param list<string> $ancestors */
    /**
     * Where a materialized background guard belongs in a selector arm: before
     * its subject's pseudo-element, or null when the subject compound already
     * requires a hook the background figure and img never carry.
     */
    private static function backgroundGuardOffset(string $arm): ?int
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] ) return null;
        $span = $tokens['compound_spans'][count($tokens['compound_spans']) - 1];
        if ( 1 === preg_match('/\G(?:[a-z][\w-]*\|)?([a-z][\w-]*)/i', $arm, $type, 0, $span['start'])
            && ! in_array(strtolower($type[1]), array( 'img', 'figure' ), true) ) return null;
        $state = CssSyntaxScanner::state();
        for ( $offset = $span['start']; $offset < $span['end']; ) {
            $topLevel = CssSyntaxScanner::isTopLevel($state);
            if ( $topLevel && ('.' === $arm[$offset] || '#' === $arm[$offset] || preg_match('/\G\[(?!(?:src|srcset|alt|class|style|sizes|width|height|loading|decoding)\b)/i', $arm, $_, 0, $offset)) ) {
                return null;
            }
            // A matches-any list hooks the subject when every argument's own
            // subject is hooked, such as :where(.a.b) or :where(mark[x],span[y]).
            if ( $topLevel && 1 === preg_match('/\G:(?:where|is)\(/i', $arm, $open, 0, $offset) ) {
                $close = CssSyntaxScanner::matchingClose($arm, $offset + strlen($open[0]) - 1);
                $arguments = null === $close ? null : CssStylesheetTransformer::splitSelectorList(substr($arm, $offset + strlen($open[0]), $close - $offset - strlen($open[0])));
                if ( null !== $arguments && array() !== $arguments
                    && array() === array_filter($arguments, static fn (string $argument): bool => '' === trim($argument) || ! CssSelectorTokenizer::tokenize(trim($argument))['supported'] || null !== self::backgroundGuardOffset(trim($argument))) ) {
                    return null;
                }
            }
            if ( $topLevel && ':' === $arm[$offset]
                && (':' === ($arm[$offset + 1] ?? '') || preg_match('/\G:(?:before|after|first-line|first-letter)(?![\w-])/i', $arm, $_, 0, $offset)) ) {
                return $offset;
            }
            $next = CssSyntaxScanner::consume($arm, $offset, $state);
            if ( null === $next ) break;
            $offset = $next;
        }
        return $span['end'];
    }

    private static function ancestorsAreConditional(array $ancestors): bool
    {
        foreach ( $ancestors as $ancestor ) {
            if ( 1 === preg_match('/^@(?:media|supports)\b/i', trim((string) $ancestor) ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Projected rules of one document, by how they were projected and by their
     * text and conditions.
     *
     * @var \WeakMap<AuthorStyleAnalysis, \ArrayObject<string, \ArrayObject<string, array{css: string, bindings: ProjectedSelectorBindings}>>>|null
     */
    private ?\WeakMap $projectedRules = null;

    /** @return \ArrayObject<string, array{css: string, bindings: ProjectedSelectorBindings}> */
    private function projectedRules(AuthorStylesheetProjectionContext $context): \ArrayObject
    {
        $manner = (int) $context->keepAuthorClassSelectors . (int) $context->onlyMatchedRules . (int) $context->nativeDocumentContext . hash('xxh128', $context->emittedMarkup);
        $this->projectedRules ??= new \WeakMap();
        $document = $this->projectedRules[$context->authorStyles] ??= new \ArrayObject();

        return $document[$manner] ??= new \ArrayObject();
    }

    /**
     * A page often loads one rule in several stylesheets, such as one per
     * captured device. Its projection reads the whole analyzed cascade, not
     * the stylesheet it stands in, so it is worked out once. Each stylesheet
     * still gets the rule and its selector bindings.
     *
     * @param list<string> $ancestors
     * @param list<string> $outerConditions
     * @param \ArrayObject<string, array{css: string, bindings: ProjectedSelectorBindings}> $projected
     */
    private function projectStyleRuleOnce(string $prelude, string $body, AuthorStylesheetProjectionContext $context, array $ancestors, array $outerConditions, \ArrayObject $projected): string
    {
        $key = implode("\0", array( $prelude, $body, implode("\1", $ancestors), implode("\1", $outerConditions) ));
        $known = $projected[$key] ?? null;
        if ( null !== $known ) {
            $context->bindings->add($known['bindings']);

            return $known['css'];
        }
        $recorded = $context->evidence->projectionRecordCount();
        $bindings = $context->bindings;
        $context->bindings = new ProjectedSelectorBindings();
        try {
            $css = $this->projectStyleRule($prelude, $body, $context, self::ancestorsAreConditional($ancestors), $ancestors, $outerConditions);
            // A restatement keeps its place among the others, and a finding
            // counts each time.
            if ( ! $this->contentBoxRestated && $recorded === $context->evidence->projectionRecordCount() ) {
                $projected[$key] = array( 'css' => $css, 'bindings' => $context->bindings );
            }
        } finally {
            $bindings->add($context->bindings);
            $context->bindings = $bindings;
        }

        return $css;
    }

    /** @param list<string> $ancestors @param list<string> $outerConditions */
    private function projectStyleRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context, bool $inConditional = false, array $ancestors = array(), array $outerConditions = array()): string
    {
        if ( ! $context->nativeDocumentContext ) {
            // A standalone block fragment cannot restore source body classes.
            // Do not activate a source-false negative gate on its host body.
            // Native site plans must retain these selectors: route metadata
            // (including an authoritative empty body) owns their truth there.
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude);
            $classes = SourceDom::tokens($context->authorStyles->sourceBody()->getAttribute('class'));
            $selectors = array_filter($selectors, static fn (string $selector): bool =>
                !preg_match('/^body:not\(\.([A-Za-z0-9_-]+)\)(?=\s|>|\+|~)/', trim($selector), $predicate)
                || !in_array($predicate[1], $classes, true));
            if ( array() === $selectors ) return '';
            $prelude = implode(',', $selectors);
        }
        if ( $context->onlyMatchedRules ) {
            $prelude = $this->matchedSelectorPrelude($prelude, $context);
            if ( '' === $prelude ) {
                return '';
            }
        }
        $spared = $this->restatedExclusionSplit($prelude, $body, $context);
        if ( null !== $spared ) {
            $css = '';
            foreach ( $spared as [$sparedPrelude, $sparedBody] ) {
                $css .= $this->projectStyleRule($sparedPrelude, $sparedBody, $context, $inConditional, $ancestors, $outerConditions);
            }
            return $css;
        }
        // These subjects are not lowered source elements. Core renders them
        // afresh, without our source-tag, class or attribute markers. Keep the
        // authored rule (including its declaration body and conditional context)
        // rather than binding it to markers absent from the runtime form.
        $runtime = array();
        $lowered = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector ) {
            if ( $this->targetsRuntimeCommentForm($selector, $context) ) {
                $runtime[] = $selector;
            } else {
                $lowered[] = $selector;
            }
        }
        if ( array() !== $runtime ) {
            return implode(',', $runtime) . '{' . $body . '}'
                . (array() === $lowered ? '' : $this->projectStyleRule(implode(',', $lowered), $body, $context, $inConditional, $ancestors, $outerConditions));
        }
        $body = $this->withoutConsumedCoverBackgroundImages($prelude, $body, $context);
        $yielded = $this->containerOwnedLinkColorSplit($prelude, $body, $context, $inConditional || array() !== $outerConditions || array() !== $ancestors);
        $yielded ??= $this->blockLinkColorSplit($prelude, $body, $context);
        if ( null !== $yielded ) {
            $css = '';
            foreach ( $yielded as [$yieldedPrelude, $yieldedBody] ) {
                $css .= $this->projectStyleRule($yieldedPrelude, $yieldedBody, $context, $inConditional, $ancestors, $outerConditions);
            }
            return $css;
        }
        if ( '' === trim($body) ) {
            return '';
        }
        $lifted = ColorSchemeVariant::liftPrelude($prelude);
        $this->contentBoxRestated = false;
        $this->contentBoxOrder = null;
        $this->contentBoxOverrides = array();
        $emit = fn (): string => $this->emitProjectedStyleRule($lifted['prelude'], $body, $context, $inConditional, array( ...$outerConditions, ...$ancestors ));
        $css = self::declaresOnlyRestingColor($body) ? $context->selectorProjections->projectingRestingColor($emit) : $emit();
        $css = ColorSchemeVariant::wrap($css, $lifted['scheme'], $ancestors);
        if ( ! $this->contentBoxRestated ) {
            return $css;
        }

        return $this->moveContentBoxRestatements($css, $context, array( ...$outerConditions, ...$ancestors ));
    }

    /**
     * The arms of an author's selector as a projection writes them that made none of the folds of this one.
     *
     * @return list<string>
     */
    public function unmovedArms(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        return array_values(array_unique(array_map('trim', $this->selectors->unmovedArms($selector, $context))));
    }

    /**
     * A restated wrapper fold keeps declarations its child's own values
     * shadowed off the child ({@see AuthorSelectorProjectionState::restatedSelectorExclusions()}).
     * The rule splits in place: the other declarations keep the authored
     * prelude, and the excluded ones follow with each selector that excludes
     * them spared the marked elements through `:where(:not(...))`, which
     * keeps the selector's specificity. Null when nothing is excluded.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private function restatedExclusionSplit(string $prelude, string $body, AuthorStylesheetProjectionContext $context): ?array
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return null;
        }
        $exclusions = array();
        foreach ( $selectors as $index => $selector ) {
            $exclusions[$index] = $context->selectorProjections->restatedSelectorExclusions($selector);
        }
        if ( array() === array_filter($exclusions) ) {
            return null;
        }
        $kept = array();
        $byPrelude = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            if ( '' === trim($declaration) ) {
                continue;
            }
            $parsed = SourceDeclarations::parse($declaration);
            $longhands = count($parsed) > 1 ? array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($parsed), array_values($parsed)) : array( $declaration );
            foreach ( $longhands as $longhand ) {
                $property = strtolower(trim((string) strstr($longhand, ':', true)));
                $arms = array();
                foreach ( $selectors as $index => $selector ) {
                    $markers = $exclusions[$index][$property] ?? array();
                    $arms[] = array() === $markers ? $selector : rtrim($selector) . AuthorSelectorProjectionState::restatedExclusionGuard($markers);
                }
                if ( $arms === $selectors ) {
                    $kept[] = $longhand;
                    continue;
                }
                $byPrelude[implode(',', $arms)][] = $longhand;
            }
        }
        if ( array() === $byPrelude ) {
            return null;
        }
        $split = array() === $kept ? array() : array( array( $prelude, implode(';', $kept) ) );
        foreach ( $byPrelude as $sparedPrelude => $declarations ) {
            $split[] = array( (string) $sparedPrelude, implode(';', $declarations) );
        }
        return $split;
    }

    /**
     * A core/cover that consumed its source's stylesheet background owns that
     * image as an editable attachment. When every subject of a rule is such a
     * cover, its background image layers become `none`: the value stays valid,
     * its other layers and declarations keep their cascade, and the theme no
     * longer ships images nothing displays. Pseudo-element, unmatched and
     * mixed-subject rules keep their images.
     */
    private function withoutConsumedCoverBackgroundImages(string $prelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! preg_match('/\bbackground(?:-image)?\s*:[^;}]*url\(/i', $body) ) {
            return $body;
        }
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            if ( str_contains($selector, '::') || preg_match('/:(?:before|after|first-line|first-letter)\b/i', $selector) ) {
                return $body;
            }
            $selector = preg_replace(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, '', $selector) ?? $selector;
            $subjects = $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context);
            if ( array() === $subjects ) {
                return $body;
            }
            foreach ( $subjects as $element ) {
                if ( ! $context->selectorProjections->consumedCoverBackground($context->pathOf($element)) ) {
                    return $body;
                }
            }
        }
        foreach ( SourceDeclarations::verbatim($body) as $property => $value ) {
            if ( 'background' !== $property && 'background-image' !== $property ) {
                continue;
            }
            $pruned = preg_replace('/-webkit-image-set\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|image-set\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/i', 'none', $value) ?? $value;
            $pruned = preg_replace('/url\(\s*(?:"[^"]*"|\'[^\']*\'|[^)]*)\s*\)/i', 'none', $pruned) ?? $pruned;
            if ( $pruned !== $value ) {
                $body = str_replace($value, $pruned, $body);
            }
        }

        return $body;
    }

    /**
     * A container block that owns its links' colour as its link colour control
     * ({@see ContainerLinkColorOwnership}) paints them through core's elements
     * support, at the same specificity as the author rule it came from. A
     * selector whose every subject is such a link, owned at this very value,
     * yields the rule's colour so an editor's link colour wins. The rule
     * splits in place: the other declarations keep the authored prelude, and
     * the colour follows for the selectors that do not yield it. Conditional,
     * state, pseudo-element, unmatched and mixed-subject selectors keep it.
     * Null when no selector yields.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private function containerOwnedLinkColorSplit(string $prelude, string $body, AuthorStylesheetProjectionContext $context, bool $conditional): ?array
    {
        if ( $conditional || str_contains($body, '{') ) {
            return null;
        }
        $color = (string) ( SourceDeclarations::verbatim($body)['color'] ?? '' );
        $value = CssValueInspector::withoutImportant(trim($color));
        if ( '' === $value || CssValueInspector::isImportant($color) ) {
            return null;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
        $painting = array_filter($selectors, fn (string $selector): bool => ! $this->paintsOnlyOwnedLinks($selector, $value, $context));
        if ( count($painting) === count($selectors) ) {
            return null;
        }
        list( $kept, $colors ) = self::withoutColor($body);
        $rules = array();
        if ( '' !== $kept ) {
            $rules[] = array( $prelude, $kept );
        }
        if ( array() !== $painting ) {
            $rules[] = array( implode(',', $painting), $colors );
        }

        return $rules;
    }

    /**
     * A resting colour for text links gives way inside a block that has its own
     * link colour (`has-link-color`), so the one an owner sets in the editor
     * shows whatever the author selector's specificity. The spare adds none
     * itself. Only a selector that would outrank core's link control needs it,
     * and none that paints a button, menu or social link, which takes its
     * colour from another control. A selector that also paints other elements
     * (`.title` on a wrapper and its link) gives way on its links alone.
     * Text and text links the block renders afresh, such as breadcrumbs, get
     * their spare on their own arm ({@see AuthorSelectorProjectionState::sparesInnerLinkColor()}),
     * so its colour only has to stand in a rule of its own. Null when nothing splits.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private function blockLinkColorSplit(string $prelude, string $body, AuthorStylesheetProjectionContext $context): ?array
    {
        $color = str_contains($body, '{') ? '' : trim((string) ( SourceDeclarations::verbatim($body)['color'] ?? '' ));
        if ( '' === $color || CssValueInspector::isImportant($color) ) {
            return null;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
        $arms = array_map(function (string $selector) use ($context): string {
            $spare = $this->blockLinkColorSpare($selector, $context);

            return '' === $spare ? $selector : rtrim($selector) . $spare;
        }, $selectors);
        list( $kept, $colors ) = self::withoutColor($body);
        if ( $arms === $selectors && ( '' === $kept || ! $this->paintsInnerColorSubject($selectors, $context) ) ) {
            return null;
        }
        $rules = '' === $kept ? array() : array( array( $prelude, $kept ) );
        $rules[] = array( implode(',', $arms), $colors );

        return $rules;
    }

    /** The spare a resting selector needs: '' when it paints no text link, or ranks below core's link control. */
    private function blockLinkColorSpare(string $selector, AuthorStylesheetProjectionContext $context): string
    {
        // An attribute the block cannot save is matched through a class of its
        // own, by projections that need the selector as authored.
        if ( str_contains($selector, '[') || str_contains($selector, '::')
            || preg_match('/:(?:before|after|first-line|first-letter)\b/i', $selector)
            || preg_match(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, $selector) ) {
            return '';
        }
        $parsed = $context->sourceStyles->parsedSelector($selector);
        if ( ! ( $parsed['supported'] ?? false ) || array_values(CssSelectorMatcher::specificityCounts($parsed)) < ContainerLinkColorOwnership::LINK_CONTROL_SPECIFICITY ) {
            return '';
        }
        $links = 0;
        $subjects = $this->selectors->matchingSourceElements($selector, $parsed, $context);
        foreach ( $subjects as $element ) {
            $path = $context->pathOf($element);
            if ( $context->selectorProjections->isInnerTextLink($path) ) {
                ++$links;
                continue;
            }
            if ( str_contains($path, '/nav') || $context->selectorProjections->isButtonPresentationPath($path) || '' !== $context->selectorProjections->socialAnchorMarker($path) ) {
                return '';
            }
            $links += (int) ( 'a' === strtolower($element->tagName) );
        }
        if ( 0 === $links ) {
            return '';
        }

        return count($subjects) === $links ? self::BLOCK_LINK_COLOR_SPARE : self::BLOCK_LINK_COLOR_SPARE_LINKS;
    }

    /** @param array<int, string> $selectors */
    private function paintsInnerColorSubject(array $selectors, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( $selectors as $selector ) {
            foreach ( $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context) as $element ) {
                if ( $context->selectorProjections->isInnerColorSubject($context->pathOf($element)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresOnlyRestingColor(string $body): bool
    {
        $declarations = str_contains($body, '{') ? array() : SourceDeclarations::verbatim($body);

        return array( 'color' ) === array_keys($declarations) && ! CssValueInspector::isImportant((string) $declarations['color']);
    }

    /** @return array{0: string, 1: string} The body's other declarations, and its colour. */
    private static function withoutColor(string $body): array
    {
        $kept = array();
        $colors = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            if ( '' === trim($declaration) ) {
                continue;
            }
            if ( isset(SourceDeclarations::verbatim($declaration)['color']) ) {
                $colors[] = $declaration;
            } else {
                $kept[] = $declaration;
            }
        }

        return array( implode(';', $kept), implode(';', $colors) );
    }

    /** Whether every element a resting selector matches is a link whose block owns its colour at `$value`. */
    private function paintsOnlyOwnedLinks(string $selector, string $value, AuthorStylesheetProjectionContext $context): bool
    {
        if ( str_contains($selector, '::') || preg_match('/:(?:before|after|first-line|first-letter)\b/i', $selector)
            || preg_match(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, $selector) ) {
            return false;
        }
        $subjects = $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context);
        foreach ( $subjects as $element ) {
            if ( $value !== $context->selectorProjections->containerOwnedLinkColor($context->pathOf($element)) ) {
                return false;
            }
        }

        return array() !== $subjects;
    }

    /** The rule again for the title, labels and submit button Core renders in place of the source comment form's. */
    private function runtimeCommentControlRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        if ( '' === trim($body) || ! $context->emits('<!-- wp:post-comments-form') ) return '';
        $title = array();
        $labels = array();
        $submit = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            // A rule kept as authored for the runtime form already reaches them.
            if ( ! $this->targetsRuntimeCommentForm($selector, $context) ) {
                $arms = $this->selectors->projectRuntimeCommentControls($selector, $context);
                array_push($title, ...$arms['title']);
                array_push($labels, ...$arms['labels']);
                array_push($submit, ...$arms['submit']);
            }
        }
        // Every other projected margin gains one class, a universal reset
        // included. Title and submit arms already carry one; restate label margins with it.
        $margins = array() === $labels ? array() : array_filter(
            SourceDeclarations::verbatim($body),
            static fn (string $name): bool => 'margin' === $name || str_starts_with($name, 'margin-'),
            ARRAY_FILTER_USE_KEY
        );
        $arms = array_unique(array( ...$title, ...$labels, ...$submit ));
        $css = array() === $arms ? '' : implode(',', $arms) . '{' . $body . '}';
        if ( array() !== $margins ) {
            $css .= implode(',', $this->marginShimmedSelectors(array_unique($labels), $context)) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($margins) . '}';
        }

        return $css;
    }

    private function targetsRuntimeCommentForm(string $selector, AuthorStylesheetProjectionContext $context): bool
    {
        // Require the runtime block's identity and a non-Core scope hook. A
        // bare Core selector must not become a site-wide WordPress override.
        if ( ! preg_match('/\.wp-block-post-comments-form(?![\w-])/', $selector)
            || ! (new CoreSelectorScoping())->selectorIsScoped($selector) ) {
            return false;
        }
        $host = CssSelectorMatcher::pseudoElementHost($selector);
        $parsed = $host['parsed'] ?? $context->sourceStyles->parsedSelector($selector);
        if ( ! ($parsed['supported'] ?? false) ) return false;
        $matches = $this->selectors->matchingSourceElements($host['selector'] ?? $selector, $parsed, $context);
        if ( array() === $matches ) return false;
        foreach ( $matches as $element ) {
            for ( $ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
                if ( WordPressCommentForm::matches($ancestor) ) continue 2;
            }
            return false;
        }
        return true;
    }

    /**
     * The selectors of `$prelude` that may reach an element of this document.
     * A pseudo-element reaches what its originating element reaches. A selector
     * the matcher cannot evaluate is kept: it may.
     */
    private function matchedSelectorPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $prelude;
        }
        $matched = array_filter($selectors, function (string $selector) use ($context): bool {
            $host = CssSelectorMatcher::pseudoElementHost($selector);
            if ( null !== $host ) {
                $selector = 1 === preg_match('/[\s>+~]$/', $host['selector']) ? $host['selector'] . '*' : $host['selector'];
            }
            $parsed = $context->sourceStyles->parsedSelector($selector);
            return ! ($parsed['supported'] ?? false) || array() !== $this->selectors->matchingSourceElements($selector, $parsed, $context);
        });
        return count($matched) === count($selectors) ? $prelude : implode(',', $matched);
    }

    /**
     * A `box-sizing:content-box` restatement is support CSS, so it moves out of
     * the projected author rule into the after-author support stylesheet,
     * keeping the projected selector and conditions. Source rules it must not
     * override are restated there too, in authored order ({@see ContentBoxRestatements}).
     *
     * @param list<string> $conditions At-rules `$css` sits inside, outermost first.
     */
    private function moveContentBoxRestatements(string $css, AuthorStylesheetProjectionContext $context, array $conditions): string
    {
        $restatements = $context->contentBoxRestatements;
        $css = $restatements->extract($css, $conditions, $this->contentBoxOrder);
        // Re-projecting a source rule here must not record its selector a second time.
        $overrideContext = new AuthorStylesheetProjectionContext(
            $context->authorStyles,
            $context->sourceStyles,
            $context->selectorProjections,
            $context->evidence,
            $context->keepAuthorClassSelectors,
            new ProjectedSelectorBindings(),
            $context->emittedMarkup
        );
        foreach ( $this->contentBoxOverrides as $override ) {
            $inConditional = self::ancestorsAreConditional($override['conditions']);
            $restatements->addOverride(
                $this->rewriteStyleRule($override['selector'], 'box-sizing:' . $override['value'], $overrideContext, $inConditional),
                $override['conditions'],
                $override['order']
            );
        }

        return $css;
    }

    /** @param list<string> $conditions At-rules the rule sits inside, outermost first. */
    private function emitProjectedStyleRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context, bool $inConditional = false, array $conditions = array()): string
    {
        $parts = str_contains($body, '{') ? (new CssStylesheetTransformer())->splitStyleRuleBody($body) : array();
        $hasNestedRules = array_filter($parts, static fn (array $part): bool => isset($part['prelude']));
        $hasButtonSubjects = (bool) preg_match('/(?:^|[;{])\s*(?:align-self|justify-self|place-self)\s*:/i', $body)
            && array() !== $this->buttonDeclarationRouting->buttonSizeSubjects($prelude, $context);
        // Body projection and button declaration routing read a flat
        // declaration list split at `;`. A nested rule's own `;` would cut its
        // block mid-way (e.g. lifting `transform` out of it onto a wrapper
        // rule) and leave stray `}` that truncate the stylesheet for every
        // later reader. Project each declaration run and nested rule apart.
        if ( $hasNestedRules ) {
            $css = '';
            foreach ( $parts as $part ) {
                if ( isset($part['declarations']) ) {
                    // Splitting only contiguous runs retains declarations after
                    // a nested condition at their original cascade position.
                    $css .= $this->emitProjectedStyleRule($prelude, $part['declarations'], $context, $inConditional, $conditions);
                } elseif ( in_array($part['at_rule'], array('media', 'supports'), true) ) {
                    $css .= $part['prelude'] . '{' . $this->emitProjectedStyleRule($prelude, $part['body'], $context, true, array( ...$conditions, trim((string) $part['prelude']) )) . '}';
                } else {
                    // Relative selectors and scoped/layer rules retain their
                    // original host. Only media/supports conditions can lift.
                    $nested = '' === $part['at_rule']
                        ? $this->emitProjectedStyleRule($part['prelude'], $part['body'], $context, $inConditional, $conditions)
                        : $part['prelude'] . '{' . $part['body'] . '}';
                    $css .= $this->rewriteSelectorPrelude($prelude, $context) . '{' . $nested . '}';
                }
            }
            return $css;
        }
        $authoredBody = $body;
        $projection = $this->ruleBodyProjector->projectWithDeclarations(
            $prelude,
            $body,
            $context->authorStyles,
            $context->sourceStyles,
            $context->evidence,
            $conditions
        );
        $body = $projection['body'];
        $declarations = $projection['declarations'];
        if ( $projection['content_box'] ) {
            $this->contentBoxRestated = true;
            $this->contentBoxOrder ??= $projection['content_box_order'];
            array_push($this->contentBoxOverrides, ...$projection['content_box_overrides']);
        }
        // Margins and self-alignment position the outer box in its parent.
        // Keep them out of surface projection, including attribute-ancestry arms.
        $margins = array_filter($declarations, static fn (string $name): bool => 'margin' === $name || str_starts_with($name, 'margin-') || ($hasButtonSubjects && in_array($name, array('align-self', 'justify-self', 'place-self'), true)), ARRAY_FILTER_USE_KEY);
        $mediaTextImagePrelude = $this->projectMediaTextImagePrelude($prelude, $context);
        if ( '' !== $mediaTextImagePrelude ) {
            // The other subjects of the rule are not the photo: they keep it.
            $others = array_filter(
                CssStylesheetTransformer::splitSelectorList($prelude) ?? array(),
                fn (string $selector): bool => '' === $this->projectMediaTextImagePrelude($selector, $context)
            );
            return $mediaTextImagePrelude . '{' . $body . '}'
                . (array() === $others ? '' : $this->emitProjectedStyleRule(implode(',', $others), $authoredBody, $context, $inConditional, $conditions));
        }
        $imagePrelude = self::isUncontestedReset($prelude, $body, $context) ? '' : $this->projectAuthorImageSelectorPrelude($prelude, $context);
        $imagePlacement = $this->imageLeafPlacementProjection($prelude, $body, $declarations, $imagePrelude, $context);
        $body = $imagePlacement['body'];
        if ( '' !== $imagePlacement['rules'] ) {
            $declarations = array_diff_key($declarations, $imagePlacement['owned']);
            // The rule's other subjects keep their margins below, on the box
            // a rule that reaches no image gives them.
        }
        $svgImagePrelude = $this->projectAuthorImageSelectorPrelude($prelude, $context, 'svg', $declarations);
        // A positioned subject that moved to the synthetic figure makes that
        // figure the out-of-flow box. It keeps the authored width and height,
        // so percentages still resolve against the containing block, and the
        // leaf fills it: restating them on the leaf would resolve a stretched
        // `preserveAspectRatio="none"` height against the figure's automatic
        // height and fall back to the viewBox ratio.
        $svgFigureBox = '' !== $svgImagePrelude
            && in_array(CssValueInspector::declared($declarations, 'position'), array( 'absolute', 'fixed' ), true)
            && ! $this->everySubjectStaysOnImage($prelude, $context)
            ? array_intersect_key($declarations, array( 'width' => true, 'height' => true ))
            : array();
        $svgLeaf = $this->svgImageLeafOwnership($prelude, $body, array_diff_key($declarations, $svgFigureBox), $svgImagePrelude, $context);
        $body = $svgLeaf['body'];
        $boxlessDisplay = $this->boxlessFigureDisplayProjection($prelude, $body, $declarations, '' !== $imagePrelude || '' !== $svgImagePrelude, $context);
        $body = $boxlessDisplay['body'];
        $imagePlacement['rules'] = $boxlessDisplay['rules'] . $this->flexItemFigureDisplayRule($prelude, $declarations, $context) . $imagePlacement['rules'];
        $imageRule = '' === $imagePrelude
            ? ''
            : $this->imageProjectionBridgeRule($prelude, $imagePrelude, $declarations, $context);
        if ('' !== $imagePrelude) {
            // The generic Image bridge introduces block display and responsive
            // shrinkage. An inline source image in an auto table must instead
            // participate in the cell's line box and intrinsic track sizing.
            // Carry authored leaf declarations at their original rule position.
            // Like the other synthetic-figure repairs, these arms only reach
            // markup that carries their classes: skip them when it does not.
            $inlineFigures = $context->emits(SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS);
            if ( $inlineFigures && $context->emits(LayoutTableLowering::LAYOUT_TABLE_CELL_CLASS) ) {
                $inlineSelectors = array_map(
                    static fn (string $selector): string => ':where(.' . LayoutTableLowering::LAYOUT_TABLE_CELL_CLASS . ') ' . str_replace('.wp-block-image', '.wp-block-image:where(.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . ')', $selector),
                    CssValueSplitter::splitTopLevel($imagePrelude, array(','))
                );
                $imageRule .= implode(',', $inlineSelectors) . '{display:' . ($declarations['display'] ?? 'inline')
                    . ';max-width:' . ($declarations['max-width'] ?? 'none') . ';vertical-align:' . ($declarations['vertical-align'] ?? 'baseline') . '}';
            }
            $imageRule .= $this->lineImageFigureRule($imagePrelude, $this->withSourceParentDisplay($prelude, $declarations, $context), $context);
            // Any inline-flow image aligns on its line as the source declared,
            // not at the bottom where core's Image rule would put it.
            $lineFigures = array_filter(
                array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
                static fn (string $class): bool => $context->emits($class)
            );
            if ( array() !== $lineFigures && isset($declarations['vertical-align']) ) {
                $imageRule .= str_replace('.wp-block-image', '.wp-block-image:where(.' . implode(',.', $lineFigures) . ')', $imagePrelude)
                    . '{vertical-align:' . $declarations['vertical-align'] . '}';
            }
            $imageRule .= $this->flexItemImageBoxRule($prelude, $imagePrelude, $declarations, $context);
            $imageRule .= $this->hiddenImageFigureDisplayRule($prelude, $declarations, $context);
            $imageRule .= $this->sharedImagePaintRule($prelude, $declarations, $context);
        }
        // Replay the authored replaced-box declarations at this rule's cascade
        // position. Do not inherit crop here: a shared selector such as `*`
        // can reach photos too, and must not reset a crop it never declared.
        $svgLeafDeclarations = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array_diff_key($this->imageApplicableSvgDeclarations($declarations), $svgFigureBox));
        $svgImageRule = '' === $svgImagePrelude
            ? ''
            : $svgImagePrelude . '{' . implode(';', array_filter(array( $this->imageProjectionBridgeDeclarations($declarations, ! $this->everySubjectStaysOnImage($prelude, $context), inheritCrop: false), $svgLeafDeclarations ))) . '}'
                . $this->lineImageFigureRule($svgImagePrelude, $declarations, $context);
        $svgImageRule .= $this->syntheticSvgParagraphImageRule($prelude, $declarations, $context);
        $svgImageRule .= $this->flexItemImageBoxRule(
            $prelude,
            $this->projectAuthorImageSelectorPrelude($prelude, $context, 'svg', $declarations, true),
            $declarations,
            $context
        );
        $editorDocumentRootRule = $this->editorDocumentRootRule($prelude, $body, $context) . $this->separatorBorderRule($prelude, $declarations, $context);
        $navigationItemSpaceRule = $this->navigationItemSpaceRule($prelude, $declarations, $context)
            . $this->navigationListBoxRule($prelude, $declarations, $context)
            . $this->directNavigationHostRule($prelude, $declarations, $context)
            . $this->tagNavigationHostRule($prelude, $declarations, $context)
            . $this->navigationHostPositionRule($prelude, $declarations['position'] ?? '', $context)
            . $this->navigationItemFlexItemRule($prelude, $declarations, $context)
            . $this->syntheticParagraphItemRule($prelude, $declarations, $context)
            . $this->navigationToggleRowRule($prelude, $declarations, $context);
        if ( array() === $margins ) {
            $css = $this->rewriteStyleRule($prelude, $body, $context, $inConditional) . $svgLeaf['rules'] . $imageRule . $imagePlacement['rules'] . $svgImageRule . $editorDocumentRootRule . $navigationItemSpaceRule;

            return $this->withEditorProjectionRules($css, $prelude, $body, $context);
        }

        $inner = array_diff_key($declarations, $margins, $svgLeaf['owned'], $boxlessDisplay['owned']);
        $rules = '' === $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($inner)
            ? ''
            : $this->rewriteStyleRule($prelude, $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($inner), $context, $inConditional);
        $carrierReset = $this->buttonCarrierMarginReset($this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($margins));
        $carrierPrelude = '' === $carrierReset ? '' : $this->buttonCarrierResetPrelude($prelude, $context);
        if ( '' !== $carrierPrelude ) {
            $rules .= $carrierPrelude . '{' . $carrierReset . '}';
        }
        $rules .= $this->tableVerticalMarginRules($prelude, $margins, $context);
        $marginGroups = array();
        foreach ( $margins as $property => $value ) {
            $marginPrelude = $this->marginSelectorPrelude($prelude, $context);
            // The SVG image leaf owns its margins, auto centering included.
            if ( isset($svgLeaf['owned'][$property]) || (isset($imagePlacement['owned'][$property]) && ! self::isHorizontalAutoMargin($property, $value)) ) {
                // The leaf placement projection already spaces the image.
                // Keep its margins off its synthetic wrapper; real source
                // boxes retain them. Horizontal auto margins can still center
                // a wrapper whose authored width owns the source image box
                // (the leaf cannot position its parent in normal flow).
                $marginPrelude = implode(',', array_map(
                    static fn (string $selector): string => self::canMatchSyntheticImageFigure($selector)
                        ? rtrim($selector) . ':not(:where(.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '))'
                        : rtrim($selector),
                    CssStylesheetTransformer::splitSelectorList($marginPrelude) ?? array()
                ));
            }
            $marginGroups[$marginPrelude][$property] = $value;
        }
        $marginRules = '';
        $marginVariables = self::referencedCustomProperties($margins, $declarations);
        foreach ( $marginGroups as $marginPrelude => $marginDeclarations ) {
            $marginCss = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($marginDeclarations);
            [ $carriers, $others ] = array() === $marginVariables ? array( array(), array() ) : self::partitionButtonCarrierArms($marginPrelude);
            if ( array() === $carriers ) {
                $marginRules .= $marginPrelude . '{' . $marginCss . '}';
                continue;
            }
            // The rest of this rule (its own custom properties included)
            // projects onto the button link, but the margin lands on the
            // outer carrier. Restate the variables that margin reads on that
            // carrier: an undefined variable invalidates the margin at
            // computed-value time and collapses the source spacing. Carrier
            // arms select only button carriers, disjoint from the other arms,
            // so splitting the rule keeps every element's cascade.
            if ( array() !== $others ) {
                $marginRules .= implode(',', $others) . '{' . $marginCss . '}';
            }
            $marginRules .= implode(',', $carriers) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($marginVariables) . ';' . $marginCss . '}';
        }
        $css = $rules
            . $marginRules
            . $svgLeaf['rules']
            . $imageRule
            . $imagePlacement['rules']
            . $svgImageRule
            . $editorDocumentRootRule
            . $navigationItemSpaceRule;

        return $this->withEditorProjectionRules($css, $prelude, $body, $context);
    }

    /**
     * Custom properties declared by the same rule that its margins read,
     * including variables those variables read in turn.
     *
     * @param array<string, string> $margins
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function referencedCustomProperties(array $margins, array $declarations): array
    {
        $referenced = array();
        $pending = array_values($margins);
        while ( array() !== $pending ) {
            $value = (string) array_shift($pending);
            if ( ! preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $value, $matches) ) {
                continue;
            }
            foreach ( $matches[1] as $name ) {
                if ( isset($referenced[ $name ]) || ! isset($declarations[ $name ]) ) {
                    continue;
                }
                $referenced[ $name ] = $declarations[ $name ];
                $pending[] = $declarations[ $name ];
            }
        }
        return $referenced;
    }

    /**
     * Split projected arms into those that select a lowered button's outer
     * carrier and all others.
     *
     * @return array{list<string>, list<string>}
     */
    private static function partitionButtonCarrierArms(string $prelude): array
    {
        $carriers = array();
        $others = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array( $prelude ) as $arm ) {
            // `:not(.wp-block-buttons)` guards exclude carriers; only a
            // positive `:where(.wp-block-buttons)` compound selects one.
            if ( ! str_contains($arm, 'wp-block-button__link')
                && 1 === preg_match('/:where\([^()]*\.wp-block-buttons?\)/', $arm)
            ) {
                $carriers[] = $arm;
            } else {
                $others[] = $arm;
            }
        }
        return array( $carriers, $others );
    }

    /**
     * Project host display here, never in an after-author reference-value replay.
     * The host's cross-axis alignment rides along: the list-navigation baseline
     * outranks a bare class, and Core's toggle is a direct child of the host.
     *
     * A list wrapper that lowers onto the host keeps only a table-cell display:
     * Core's flex layout (`body .is-layout-flex`) would otherwise take the
     * host out of the source table row, so its percentage width resolves
     * against an anonymous cell and the items wrap.
     *
     * Every lifted arm gains the same (0,2,0), so the authored cascade among
     * the host's display rules holds. A class compound takes the `:root
     * .wp-block-navigation` prefix. Any other selector whose subject is a class
     * compound (`.js .nav:not(.open)`, a closed state gated on a root class)
     * cannot take that prefix, because its leftmost compound may be the root
     * itself; its subject takes `.wp-block-navigation` twice instead. Without
     * it, the lifted `.nav{display:flex}` outranks the authored closed rule
     * and the collapsed menu renders open.
     */
    private function directNavigationHostRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $lifted = array_intersect_key($declarations, array('display' => true, 'align-items' => true));
        if (array() === $lifted) return '';
        $tableCell = 'table-cell' === CssValueInspector::declared($declarations, 'display');
        $targets = $cellTargets = array();
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            $selector = trim($selector);
            $compound = 1 === preg_match('/^(?:\.(?:\\\\.|[A-Za-z0-9_-])+)+$/', $selector, $match);
            $subject = $compound ? null : self::classSubjectOffset($selector);
            if (!$compound && null === $subject) continue;
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if (!$parsed['supported']) continue;
            foreach ($this->selectors->matchingSourceElements($selector, $parsed, $context) as $element) {
                // A current-page link run lowers to core/navigation whatever its tag.
                if (MenuVocabulary::isDirectNavigationHost($element)) {
                    $targets[] = $compound
                        ? ':root .wp-block-navigation' . $match[0]
                        : substr($selector, 0, (int) $subject) . '.wp-block-navigation.wp-block-navigation' . substr($selector, (int) $subject);
                    break;
                }
                if ($compound && $tableCell && $this->navigationRootCarriesClasses($match[0], $context->emittedMarkup)) {
                    $cellTargets[] = ':root .wp-block-navigation' . $match[0];
                }
            }
        }
        $cellTargets = array_diff(array_unique($cellTargets), $targets);
        return (array() === $targets ? '' : implode(',', array_unique($targets)) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($lifted) . '}')
            . (array() === $cellTargets ? '' : implode(',', $cellTargets) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array('display' => $declarations['display'])) . '}');
    }

    /**
     * The same projection for a host reached through its tag (`.header nav`,
     * `nav.menu`). Its rule lands on the source-tag marker, which every menu
     * lowered from that tag carries, so there is no class of its own to key
     * the container rules on: they are stated here, on the authored selector
     * and under the rule's own conditions, instead of once per stylesheet.
     */
    private function tagNavigationHostRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $properties = NavigationContainerHostScope::tagHostProperties($declarations);
        $lifted = array_intersect_key($declarations, array('display' => true, 'align-items' => true));
        if ( array() === $lifted && array() === $properties ) return '';
        $rules = '';
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $selector = trim($selector);
            if ( str_contains($selector, '::') ) continue;
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) continue;
            $subject = CssSelectorCompoundInspector::rightmost($parsed['compounds']);
            $marker = $context->selectorProjections->tagMarker((string) ($subject['type'] ?? ''));
            // A source attribute is matched through a state class added to the
            // finished selector, which is not known here.
            if ( '' === $marker || array() !== ($subject['attributes'] ?? array()) ) continue;
            // Core's list repeats the root's classes, not its id, and is a
            // descendant of the root, not a child or sibling of what the
            // selector steps from.
            $reachesContainer = array() === ($subject['ids'] ?? array())
                && in_array(end($parsed['combinators']), array( false, ' ' ), true);
            $hosts = array_values(array_filter(
                $this->selectors->matchingSourceElements($selector, $parsed, $context),
                static fn (DOMElement $element): bool => MenuVocabulary::isDirectNavigationHost($element)
            ));
            if ( array() === $hosts ) continue;
            foreach ( CssStylesheetTransformer::splitSelectorList($this->selectors->rewriteSelectorPreludeOnce($selector, $context)) ?? array() as $arm ) {
                if ( ! str_contains($arm, '.' . $marker) || str_contains($arm, '.wp-block-') ) continue;
                $target = trim($arm) . '.wp-block-navigation.wp-block-navigation';
                if ( array() !== $lifted ) {
                    $rules .= $target . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($lifted) . '}';
                }
                $rules .= $this->navigationContainerScope->tagHostRules(
                    $target,
                    $properties,
                    $hosts,
                    $reachesContainer,
                    fn (\DOMElement $element): array => $context->sourceStyles->matchingRules($element, 'static-conditional')
                );
            }
        }
        return $rules;
    }

    /**
     * Core positions the menu by class. Add that same class to every author
     * position on a tag-marked host, including resets and class rules. The
     * projected selectors keep their relative specificity and source order.
     */
    private function navigationHostPositionRule(string $prelude, string $position, AuthorStylesheetProjectionContext $context): string
    {
        if ( '' === $position || array() === $context->selectorProjections->tagMarkers() ) return '';
        $targets = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || null !== CssSelectorMatcher::pseudoElementHost($selector) ) continue;
            $markers = array();
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $marker = $context->selectorProjections->tagMarker($element->tagName);
                if ( '' !== $marker && $context->emits($marker) && MenuVocabulary::isDirectNavigationHost($element) ) {
                    $markers[$marker] = '.' . $marker;
                }
            }
            if ( array() === $markers ) continue;
            // The inner list can repeat the root's classes, including the tag marker.
            $guard = ':where(:is(' . implode(',', $markers) . '):not(.wp-block-navigation__container))';
            foreach ( CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($selector, $context)) ?? array() as $arm ) {
                $targets[] = rtrim($arm) . $guard . '.wp-block-navigation';
            }
        }
        return array() === $targets ? '' : implode(',', array_unique($targets)) . '{position:' . $position . '}';
    }

    /**
     * Offset of a selector's subject compound when that compound is classes
     * with pseudo-classes or ancestors (`.js .nav:not(.open)`,
     * `.nav:not(.open)`); null for a type or id subject or a pseudo-element.
     */
    private static function classSubjectOffset(string $selector): ?int
    {
        if (str_contains($selector, '::') || 1 !== preg_match('/^((?:.*?[\s>+~])?)(\.(?:\\\\.|[A-Za-z0-9_-])+(?:\.(?:\\\\.|[A-Za-z0-9_-])+|:[A-Za-z-]+(?:\([^()]*\))?)*)$/s', $selector, $match)) {
            return null;
        }
        // The combinator must sit outside any parenthesis or attribute bracket.
        $prefix = $match[1];
        if (substr_count($prefix, '(') !== substr_count($prefix, ')') || substr_count($prefix, '[') !== substr_count($prefix, ']')) {
            return null;
        }
        return strlen($prefix);
    }

    /** Whether an emitted core/navigation root carries every class of a class compound (`.a.b`). */
    private function navigationRootCarriesClasses(string $compound, string $markup): bool
    {
        $classes = array_map(static fn (string $class): string => stripslashes($class), array_values(array_filter(explode('.', $compound), static fn (string $class): bool => '' !== $class)));
        if ( array() === $classes || ! preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $matches) ) {
            return false;
        }
        foreach ( $matches[1] as $json ) {
            $attributes = json_decode($json, true);
            $tokens = SourceDom::tokens(is_array($attributes) ? (string) ($attributes['className'] ?? '') : '');
            if ( array() === array_diff($classes, $tokens) ) {
                return true;
            }
        }
        return false;
    }

    private function withEditorProjectionRules(string $css, string $prelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        $css .= $this->visuallyHiddenSourceSelectorRule($prelude, $css, $body);

        $css .= $this->editorOverrideRules($css, $context);

        return $this->withoutEditorEmptyGroupLayer($css, $context->emittedMarkup) . $this->editorShellChildCombinatorVariants($css, $context->emittedMarkup) . $this->editorEmptyGroupVariants($css, $context->emittedMarkup) . $this->editorEmptyRichTextVariants($css);
    }

    /**
     * An empty core/paragraph is `:empty` saved, but not in the editor: its
     * RichText holds a padding character and a placeholder. Core marks it
     * `data-empty="true"` instead. Emit editor-scoped variants of authored
     * `:empty` rules that match that marker. Negated `:empty` cannot be
     * mirrored by an added rule, so those selectors are left as they are.
     */
    private function editorEmptyRichTextVariants(string $css): string
    {
        if ( ! str_contains($css, ':empty') ) {
            return '';
        }
        return ( new CssStylesheetTransformer() )->transformStyleRules(
            $css,
            static function (string $prelude, string $body): string {
                $variants = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $selector = trim($selector);
                    if ( 1 !== preg_match('/:empty(?![\\w-])/', $selector) || 1 === preg_match('/:not\([^)]*:empty/', $selector) || str_contains($selector, '.editor-styles-wrapper') ) {
                        continue;
                    }
                    // `[data-empty]` and `:empty` weigh the same, and the editor
                    // scope adds nothing, so the variant ties as its source rule does.
                    $variants[] = ':where(:root .editor-styles-wrapper) ' . preg_replace('/:empty(?![\\w-])/', '[data-empty="true"]', $selector);
                }
                return array() === $variants ? '' : implode(',', $variants) . '{' . $body . '}';
            }
        );
    }

    private function visuallyHiddenSourceSelectorRule(string $prelude, string $projectedCss, string $body): string
    {
        if ( ! CssValueInspector::isVisuallyClippedBox(SourceDeclarations::parse($body)) ) {
            return '';
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $projected = array();
        ( new CssStylesheetTransformer() )->visitStyleRules($projectedCss, static function (string $projectedPrelude) use (&$projected): void {
            foreach ( CssStylesheetTransformer::splitSelectorList($projectedPrelude) ?? array() as $selector ) {
                $projected[self::selectorKey($selector)] = true;
            }
        });
        $kept = array();
        foreach ( $selectors as $selector ) {
            $selector = trim($selector);
            if ( '' === $selector || ! str_contains($selector, '.') || isset($projected[self::selectorKey($selector)]) ) {
                continue;
            }
            $kept[] = $selector;
        }

        return array() === $kept ? '' : implode(',', $kept) . '{' . $body . '}';
    }

    private static function selectorKey(string $selector): string
    {
        return preg_replace('/\s+/', ' ', trim($selector)) ?? trim($selector);
    }

    private function editorOverrideRules(string $css, AuthorStylesheetProjectionContext $context): string
    {
        $ids = array_fill_keys($context->authorStyles->sourceElementIds(), true);
        return ( new CssStylesheetTransformer() )->transformStyleRules(
            $css,
            function (string $prelude, string $body) use ($ids): string {
                $declarations = SourceDeclarations::parse($body);
                $position = trim((string) ($declarations['position'] ?? ''));
                $whiteSpace = strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $declarations['white-space'] ?? '') ?? ''));
                $nowrap = in_array($whiteSpace, array('nowrap', 'pre'), true);
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                $pointerEvents = trim((string) ($declarations['pointer-events'] ?? ''));
                if ( null === $selectors ) {
                    return '';
                }
                $pointerCss = '' === $pointerEvents ? '' : $this->editorPointerEventsRules($selectors, $pointerEvents, $ids);
                if ( '' === $position && ! $nowrap ) {
                    return $pointerCss;
                }
                $editorSelectors = array();
                foreach ( $selectors as $selector ) {
                    $selector = trim($selector);
                    if ( '' === $selector || str_starts_with($selector, ':host') || str_contains($selector, '.editor-styles-wrapper') ) {
                        continue;
                    }
                    // Block ids become client ids in the canvas. Give every
                    // position copy an anchor alternative with the same source
                    // specificity, not only copies of static-state repairs.
                    if ( '' !== $position ) {
                        $selector = ScopedAnchorSelectorProjection::selector($selector, $ids);
                        // The engine's editor defaults for image figures carry the
                        // core class. Give it its weight back to rank among them.
                        $selector = str_replace(':where(.wp-block-image)', '.wp-block-image', $selector);
                    }
                    if ( 1 === preg_match('/^body(?=$|[.#:\[])/', $selector) ) {
                        $editorSelectors[] = preg_replace('/^body/', ':root body.editor-styles-wrapper', $selector, 1) ?? $selector;
                        continue;
                    }
                    if ( 1 === preg_match('/^:root(?=$|[.#:\[])/', $selector) ) {
                        $editorSelectors[] = preg_replace('/^:root/', ':root .editor-styles-wrapper', $selector, 1) ?? $selector;
                        continue;
                    }
                    $editorSelectors[] = ':root .editor-styles-wrapper ' . $selector;
                }
                $fixedSizing = '';
                if ( 'fixed' === strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $position) ?? $position)) ) {
                    // Core's editor canvas is position:relative. Re-forcing
                    // source `position:fixed` pins site chrome (sticky
                    // headers, FABs) over the document being edited; leave
                    // it out of the editor canvas entirely. Its viewport-sized
                    // box must also stop stretching now that it is in flow,
                    // and overlay the grid edge rather than auto-place a track.
                    $fixedSizing = $this->editorFixedSizing($declarations);
                    $position = '';
                }
                // Core adds `position:relative` to the actual editor block
                // root, but every copy here shares the
                // `:root .editor-styles-wrapper` prefix plus the source
                // selector's own specificity, which outranks that default and
                // keeps the source rules' relative order. Mirror the value
                // plainly so a more specific source `relative`/`static` rule
                // still wins in the editor as it does on the frontend.
                $overrides = $fixedSizing . ( '' === $position ? '' : 'position:' . $position . ';' );
                // RichText's inline white-space:pre-wrap must keep preserving
                // typed spaces. Override only its wrapping longhand, not the
                // whitespace-collapse half of the shorthand. Scoping keeps
                // the authored frontend declarations untouched.
                if ( $nowrap ) {
                    $overrides .= 'text-wrap-mode:nowrap!important';
                }

                return ( array() === $editorSelectors || '' === $overrides
                    ? ''
                    : implode(',', $editorSelectors) . '{' . rtrim($overrides, ';') . '}' ) . $pointerCss;
            }
        );
    }

    /**
     * Core's canvas gives every block `pointer-events:auto` at (0,2,0)
     * (`.block-editor-block-list__layout .block-editor-block-list__block`),
     * which beats an authored `pointer-events:none` on a single class. A
     * click-through source layer (a full-page decoration stacked over the
     * text) then catches every click meant for the blocks beneath it, which
     * the front end lets through. Each authored pointer-events value is
     * mirrored under the canvas scope, so it outranks core's default and the
     * source rules keep their relative order.
     *
     * Editable content stays editable, as core intends: an editable RichText
     * block (`contenteditable`) keeps core's value, and RichText inside a
     * click-through layer (a caption, a button label) takes pointer events
     * again, as core's rule restores them on the layer's inner blocks.
     * Images keep theirs through the theme's image interaction rule.
     *
     * @param list<string> $selectors
     * @param array<string,true> $ids
     */
    private function editorPointerEventsRules(array $selectors, string $value, array $ids): string
    {
        $editorSelectors = array();
        foreach ( $selectors as $selector ) {
            $selector = trim($selector);
            // Pseudo-elements are not blocks and core gives them no value.
            if ( '' === $selector || str_starts_with($selector, ':host') || str_contains($selector, '.editor-styles-wrapper') || str_contains($selector, '::')
                || 1 === preg_match('/:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector) ) {
                continue;
            }
            $selector = ScopedAnchorSelectorProjection::selector($selector, $ids);
            if ( 1 === preg_match('/^(?:html|:root|body)(?![\w-])/i', $selector) ) {
                continue;
            }
            $editorSelectors[] = ':root .editor-styles-wrapper ' . $selector . ':not([contenteditable])';
        }
        if ( array() === $editorSelectors ) {
            return '';
        }
        $css = implode(',', $editorSelectors) . '{pointer-events:' . $value . '}';
        if ( 'none' === CssValueInspector::comparable(CssValueInspector::withoutImportant($value)) ) {
            $css .= implode(',', array_map(static fn (string $selector): string => $selector . ' [contenteditable="true"]', $editorSelectors)) . '{pointer-events:auto}';
        }

        return $css;
    }

    /** @param array<string, string> $declarations */
    private function editorFixedSizing(array $declarations): string
    {
        $plain = static fn (string $value): string => strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $value) ?? $value));
        $relative = static fn (string $value): bool => 1 === preg_match('/(?:[0-9.]%|[0-9.](?:s|d|l)?vh\b)/i', $value);
        $height = $plain($declarations['height'] ?? 'auto');
        // Expand inset in declaration order so later top/bottom longhands (or
        // a later shorthand) still decide whether the fixed box was stretched.
        $edges = array();
        foreach ( $declarations as $name => $value ) {
            if ( 'inset' === $name ) {
                $parts = CssValueSplitter::splitTopLevelWhitespace($plain($value));
                if ( count($parts) < 1 || count($parts) > 4 ) continue;
                $sides = array('top' => $parts[0], 'bottom' => $parts[2] ?? $parts[0]);
            } elseif ( in_array($name, array('top', 'bottom'), true) ) {
                $sides = array($name => $plain($value));
            } else {
                continue;
            }
            foreach ( $sides as $side => $edge ) {
                if ( isset($edges[$side]) && $edges[$side]['important'] && ! CssValueInspector::isImportant($value) ) continue;
                $edges[$side] = array('value' => $edge, 'important' => CssValueInspector::isImportant($value));
            }
        }
        $stretched = 'auto' === $height && isset($edges['top'], $edges['bottom'])
            && 'auto' !== $edges['top']['value'] && 'auto' !== $edges['bottom']['value'];
        // Grid placement is inert for non-grid parents. Keep fixed layers on
        // an explicit edge so the editor's in-flow copy cannot consume an
        // auto-placed track. Prefer the top edge when both anchors are set.
        $bottomAnchored = 'auto' === ($edges['top']['value'] ?? 'auto')
            && 'auto' !== ($edges['bottom']['value'] ?? 'auto');
        $overrides = $bottomAnchored
            ? 'grid-row:-2/-1;grid-column:1/-1;align-self:end;'
            : 'grid-row:1;grid-column:1/-1;align-self:start;';
        if ( isset($declarations['z-index']) ) {
            $overrides .= 'z-index:' . $declarations['z-index'] . ';';
        }
        if ( $relative($height) || $stretched ) {
            $overrides .= 'height:auto' . (CssValueInspector::isImportant($declarations['height'] ?? '') ? '!important' : '') . ';';
            if ( $relative($declarations['min-height'] ?? '') ) {
                $overrides .= 'min-height:0' . (CssValueInspector::isImportant($declarations['min-height']) ? '!important' : '') . ';';
            }
        }
        return $overrides;
    }

    private ?string $shellMarkup = null;

    private bool $shellMarkupHasEditorLayer = false;

    /**
     * Restate only child steps crossing a known third-party editor layer in
     * the emitted markup. Layout shells need no editor selector projection.
     */
    private function editorShellChildCombinatorVariants(string $css, string $markup): string
    {
        // Asked per rule about one document's whole markup: read it once.
        if ( $markup !== $this->shellMarkup ) {
            $this->shellMarkup = $markup;
            $this->shellMarkupHasEditorLayer = str_contains($markup, '<!-- wp:jetpack/contact-form');
        }
        if ( ! $this->shellMarkupHasEditorLayer || ! str_contains($css, '>') ) {
            return '';
        }
        return ( new CssStylesheetTransformer() )->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($markup): string {
                $rules = '';
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $rules .= EditorShellBoundary::css(EditorShellBoundary::rule($selector, $body, markup: $markup));
                }
                return $rules;
            }
        );
    }

    /**
     * The editor puts an element of its own between a container and an empty
     * Group in it, so a rule that reaches the Group as a child (its place in a
     * grid, its margins) misses it. Restate that last step through the
     * element, at the authored specificity.
     */
    private function editorEmptyGroupVariants(string $css, string $markup): string
    {
        if ( ! str_contains($css, '>') || ! str_contains($markup, HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS) ) {
            return '';
        }
        return ( new CssStylesheetTransformer() )->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($markup): string {
                $selectors = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $variant = EditorShellBoundary::emptyGroupSelector($selector, $markup);
                    if ( null !== $variant ) $selectors[] = $variant;
                }
                return array() === $selectors ? '' : implode(',', $selectors) . '{' . $body . '}';
            }
        );
    }

    /**
     * That element is also one more step to count: a rule for a container's
     * grandchildren (`.row > * > *`) would reach an empty Group that is its
     * child. Keep such a step off it.
     */
    private function withoutEditorEmptyGroupLayer(string $css, string $markup): string
    {
        if ( ! str_contains($css, '>') || ! str_contains($markup, HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS) ) {
            return $css;
        }
        $changed = false;
        $guarded = ( new CssStylesheetTransformer() )->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($markup, &$changed): string {
                $selectors = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $kept = EditorShellBoundary::withoutEmptyGroupLayer($selector, $markup);
                    $changed = $changed || null !== $kept;
                    $selectors[] = $kept ?? trim($selector);
                }
                return ( array() === $selectors ? $prelude : implode(',', $selectors) ) . '{' . $body . '}';
            }
        );
        return $changed ? $guarded : $css;
    }

    /**
     * Core restyles every lowered `<hr>` with a class rule
     * (`.wp-block-separator{border:none;border-top:2px solid}`) that outranks an
     * author `hr` type rule. Re-emit the borders of each author rule reaching a
     * source `hr`, scoped to the separator and raised by one uniform class
     * shim, so they beat Core's default while keeping their own cascade order.
     * Elements other than separators keep the unshimmed rule.
     *
     * @param array<string, string> $declarations
     */
    private function separatorBorderRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $borders = array_filter($declarations, static fn (string $name): bool => 1 === preg_match('/^border(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:width|style|color))?$/', $name), ARRAY_FILTER_USE_KEY);
        $selectors = array() === $borders ? null : CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $reaching = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector(trim($selector));
            if ( ! ($parsed['supported'] ?? false) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements(trim($selector), $parsed, $context) as $element ) {
                if ( 'hr' === strtolower($element->tagName) ) {
                    $reaching[] = trim($selector);
                    break;
                }
            }
        }
        $projected = array() === $reaching ? null : CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude(implode(',', $reaching), $context));
        if ( null === $projected ) {
            return '';
        }
        $scope = ':where(.wp-block-separator):not(.' . $context->authorStyles->classSpecificityShim() . ')';

        return implode(',', array_map(static fn (string $selector): string => trim($selector) . $scope, $projected))
            . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($borders) . '}';
    }

    /** @param array<string, string> $margins */
    private function tableVerticalMarginRules(string $prelude, array $margins, AuthorStylesheetProjectionContext $context): string
    {
        $vertical = array();
        foreach ( $margins as $property => $value ) {
            if ( 'margin' === $property ) {
                $important = CssValueInspector::isImportant($value) ? '!important' : '';
                $sides = CssValueInspector::expandBoxShorthand(CssValueInspector::withoutImportant($value));
                $vertical['margin-top'] = $sides[0] . $important;
                $vertical['margin-bottom'] = $sides[2] . $important;
            } elseif ( in_array($property, array( 'margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end' ), true) ) {
                $vertical[$property] = $value;
            }
        }
        if ( array() === $vertical ) {
            return '';
        }
        $rules = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            // Class-only rules already follow their source class onto the figure.
            if ( ! $parsed['supported'] || 'table' !== (CssSelectorCompoundInspector::rightmost($parsed['compounds'])['type'] ?? null) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $table ) {
                $marker = $context->savedTableMarker($table);
                if ( '' === $marker ) {
                    continue;
                }
                $target = $this->selectors->projectSemanticLeafSelector($selector, $parsed, $marker, $context);
                $rules[] = $target . ':not(.' . $context->authorStyles->classSpecificityShim() . '){' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($vertical) . '}';
                // The inner table remains the horizontal-margin and border owner.
                $rules[] = '.' . $marker . '>table{margin-block:0!important}';
            }
        }
        return implode('', array_unique($rules));
    }

    private function marginSelectorPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $buttonPresentationPseudoPrelude = $this->buttonPresentationPseudoPrelude($prelude, $context);
        if ( '' !== $buttonPresentationPseudoPrelude ) {
            return $buttonPresentationPseudoPrelude;
        }
        // Margins carry no button geometry, so a dormant control arm may name
        // its subject classes (the main arm stays per element in wrapper mode).
        $projected = $this->rewriteSelectorPrelude($prelude, $context, true, true, true);
        $selectors = CssStylesheetTransformer::splitSelectorList($projected);
        if ( null === $selectors ) {
            return $projected;
        }

        return implode(',', $this->marginShimmedSelectors($selectors, $context));
    }

    /**
     * Authored margin arms one class tier above Gutenberg's flow resets.
     *
     * @param list<string> $selectors
     * @return list<string>
     */
    private function marginShimmedSelectors(array $selectors, AuthorStylesheetProjectionContext $context): array
    {
        // Linked author CSS precedes Gutenberg's inline flow resets, so authored margins cannot rely on source order.
        $shim = ':not(.' . $context->authorStyles->classSpecificityShim() . ')';
        $nativeFlex = $context->emitsCssOwnedFlex();
        // A universal reset uncenters a native dialog, so it needs the type
        // tier of the rule that restores the dialog's user agent margins.
        $dialogReset = $context->emits(EngineSupportCss::NATIVE_DIALOG_SHELL) ? ',dialog' . $shim : '';
        return array_map(static function (string $selector) use ($shim, $nativeFlex, $dialogReset): string {
            $selector = trim($selector);
            // Legacy single-colon pseudo-elements must remain last. Appending the
            // shim after :before/:after invalidates their entire selector list.
            if ( 1 !== preg_match('/(?:::[A-Za-z_-][A-Za-z0-9_-]*|:(?:before|after|first-letter|first-line))(?:\([^)]*\))?$/', $selector) ) {
                // Native cover flex items need one more class tier than
                // Core's inline reset and our UA-margin restoration. Apply
                // it uniformly, so source specificity/order still arbitrate.
                $flexItem = ':where(.wp-block-group.' . AuthorLayoutOwnership::CSS_OWNED_FLOW_CLASS . '.is-layout-flex>*)';
                return $selector . $shim . ($nativeFlex ? ',' . $selector . $shim . $flexItem . $shim : '') . ('*' === $selector ? $dialogReset : '');
            }
            return preg_replace('/((?:::[A-Za-z_-][A-Za-z0-9_-]*|:(?:before|after|first-letter|first-line))(?:\([^)]*\))?)$/', $shim . '$1', $selector, 1) ?? $selector;
        }, $selectors);
    }

    /** @param list<DOMElement>|null $controls Limit a partition to these matched controls. */
    private function rewriteStyleRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context, bool $inConditional = false, ?array $controls = null): string
    {
        if ( null === $controls && self::isUniversalCustomPropertyRule($prelude, $body) ) {
            // Every emitted element already matches a bare universal subject,
            // at the source's zero specificity. Per-subject arms add nothing
            // a custom property needs, and outrank the author's own setters.
            return trim($prelude) . '{' . $body . '}';
        }
        if ( null === $controls && self::isUncontestedReset($prelude, $body, $context) ) {
            return $this->uncontestedResetPrelude($prelude, $context) . '{' . $body . '}';
        }
        $buttonPresentationPseudoPrelude = $this->buttonPresentationPseudoPrelude($prelude, $context);
        if ( '' !== $buttonPresentationPseudoPrelude ) {
            return $buttonPresentationPseudoPrelude . '{' . $body . '}';
        }
        // A shared utility can size padding-free wrappers for one control but
        // the padded link for another. Partition only those declarations, and
        // send each group through the same projection and inner-fill APIs.
        if ( array() !== $controls ) {
            $subjects = $controls;
            $rest = array();
            $partitioned = '';
            foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
                $colon = strpos($declaration, ':');
                $groups = array( array(), array() );
                $name = false === $colon ? '' : strtolower(trim(substr($declaration, 0, $colon)));
                // Bare variable sizes need the same length/keyword classification
                // as literals. Math expressions already retain their sizing chain;
                // link-owned declarations keep their source variable scope intact.
                if ( in_array($name, array( 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height' ), true)
                    && 1 === preg_match('/^var\(/', trim(substr($declaration, $colon + 1)))
                ) {
                    $subjects ??= $this->buttonDeclarationRouting->buttonSizeSubjects($prelude, $context);
                    $value = trim(substr($declaration, $colon + 1));
                    $resolvedGroups = array();
                    foreach ( $subjects as $element ) {
                        $resolved = $this->buttonDeclarationRouting->isButtonControlBoxSize($name, $value, array( $element ))
                            ? $value
                            : $this->styleResolver->customProperties->resolve($value, $element);
                        $resolvedGroups[$resolved][] = $element;
                    }
                    // Resolve at the source element, before its custom properties
                    // and geometry are distributed across different block boxes.
                    // Keep non-controls in the original rule's variable scope.
                    if ( array() !== array_diff(array_keys($resolvedGroups), array( $value )) ) {
                        if ( array() !== $rest ) {
                            $partitioned .= $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional, $controls);
                            $rest = array();
                        }
                        foreach ( $resolvedGroups as $resolved => $group ) {
                            $partitioned .= $this->rewriteStyleRule($prelude, $name . ':' . $resolved, $context, $inConditional, $group);
                        }
                        $projected = null === $controls ? $this->rewriteSelectorPrelude($prelude, $context, false, false, true) : '';
                        $nonControls = $this->withoutButtonPresentationProjectionSelectors($projected, implode(',', array_map(
                            static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($context->pathOf($element)) . ')',
                            $subjects
                        )));
                        if ( '' !== $nonControls ) {
                            $partitioned .= $nonControls . '{' . $declaration . '}';
                        }
                        continue;
                    }
                }
                if ( in_array($name, array( 'height', 'min-height', 'max-height' ), true) ) {
                    $subjects ??= $this->buttonDeclarationRouting->buttonSizeSubjects($prelude, $context);
                    $value = trim(substr($declaration, $colon + 1));
                    foreach ( $subjects as $element ) {
                        $groups[(int) $this->buttonDeclarationRouting->isButtonControlBoxSize($name, $value, array( $element ))][] = $element;
                    }
                }
                if ( array() === $groups[0] || array() === $groups[1] ) {
                    $rest[] = $declaration;
                    continue;
                }
                if ( array() !== $rest ) {
                    $partitioned .= $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional, $controls);
                    $rest = array();
                }
                foreach ( $groups as $group ) {
                    $partitioned .= $this->rewriteStyleRule($prelude, $declaration, $context, $inConditional, $group);
                }
                $projected = null === $controls ? $this->rewriteSelectorPrelude($prelude, $context, false, false, true) : '';
                $nonControls = $this->withoutButtonPresentationProjectionSelectors($projected, implode(',', array_map(
                    static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($context->pathOf($element)) . ')',
                    $subjects
                )));
                if ( '' !== $nonControls ) {
                    $partitioned .= $nonControls . '{' . $declaration . '}';
                }
            }
            if ( '' !== $partitioned ) {
                return $partitioned . ( array() === $rest ? '' : $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional, $controls) );
            }
        }
        $markers = null === $controls ? null : array_map(static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($context->pathOf($element)) . ')', $controls);
        $selectControls = static function (string $projected) use ($markers): string {
            if ( null === $markers ) {
                return $projected;
            }
            return implode(',', array_filter(CssStylesheetTransformer::splitSelectorList($projected) ?? array(), static function (string $selector) use ($markers): bool {
                foreach ( $markers as $marker ) {
                    if ( str_contains($selector, $marker) && ! str_contains($selector, ':not(' . $marker . ')') ) {
                        return true;
                    }
                }
                return false;
            }));
        };
        $projectedPrelude = $selectControls($this->rewriteSelectorPrelude($prelude, $context, false, null === $controls && $this->allowsSubjectArms($prelude, $body), true));
        // A replacement carousel owns track motion, including attribute-projected
        // capture rules. Partition mixed rules so static geometry still reaches
        // the track and shared utilities still animate other source elements.
        $motion = array_intersect_key(SourceDeclarations::parse($body), array_fill_keys(array('transform', 'translate', 'rotate', 'scale'), true));
        if (array() !== $motion && $context->emits('blocks-engine-authored-carousel__track')) {
            $static = array_diff_key(SourceDeclarations::parse($body), $motion);
            // Trim first: a prelude written as `.slide {` ends in whitespace, and
            // a guard after it would be a descendant combinator, not the slide.
            $motionSelectors = array_map(
                static fn (string $selector): string => rtrim($selector) . ':not(.blocks-engine-authored-carousel__track)',
                CssStylesheetTransformer::splitSelectorList($projectedPrelude) ?? array()
            );
            return (array() === $static || '' === $projectedPrelude ? '' : $projectedPrelude . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($static) . '}')
                . (array() === $motionSelectors ? '' : implode(',', $motionSelectors) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($motion) . '}');
        }
        if ( $inConditional ) {
            $projectedPrelude = $this->withoutMergedDeviceNavigationHide($prelude, $projectedPrelude, $body, $context);
        }
        // Centered source dropdown boxes are desktop presentation, not Core's
        // open-overlay stack. Keep the authored rule outside that stack rather
        // than relying on a later, higher-specificity alignment override.
        if ( self::anyDeclaredAs($body, array( 'text-align', 'align-items', 'justify-content' ), array( 'center' )) ) {
            $submenuOnly = true;
            $found = false;
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                $parsed = $context->sourceStyles->parsedSelector($selector);
                foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                    $lists = 0;
                    $inNavigation = false;
                    for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
                        if ( in_array(strtolower($node->tagName), array('ul', 'ol'), true) ) ++$lists;
                        if ( 'nav' === strtolower($node->tagName) ) $inNavigation = true;
                    }
                    $found = true;
                    if ( ! $inNavigation || $lists < 2 ) $submenuOnly = false;
                }
            }
            if ( $found && $submenuOnly ) {
                $projectedPrelude = implode(',', array_map(
                    static fn (string $selector): string => $selector . ':not(:where(.wp-block-navigation__responsive-container.is-menu-open *))',
                    CssStylesheetTransformer::splitSelectorList($projectedPrelude) ?? array()
                ));
            }
        }
        $authoredBody = $body;
        $body = $this->buttonLinkCompatDeclarations($prelude, $projectedPrelude, $body, $context);
        $nativeButtonCompatRule = $this->nativeButtonLinkCompatRule($prelude, $authoredBody, $context);
        $nonButtonLinkRule = '';
        if ( $body !== $authoredBody ) {
            $partition = $this->partitionProjectedButtonLinkSelectors($projectedPrelude);
            if ( is_array($partition) ) {
                [ $projectedPrelude, $nonButtonPrelude ] = $partition;
                $nonButtonLinkRule = $nonButtonPrelude . '{' . $authoredBody . '}';
            }
        }
        $wrapperPrelude = $selectControls($this->buttonPresentationWrapperPrelude($prelude, $context));
        if ( '' === $wrapperPrelude ) {
            $directWrapperPrelude = $selectControls($this->directButtonGeometryWrapperPrelude($prelude, $context));
            if ( '' === $directWrapperPrelude ) {
                $mixedButtonProjection = $this->withoutCollapsedButtonProjectedWidths($projectedPrelude, $body);
                return $nonButtonLinkRule . ( null !== $mixedButtonProjection ? $mixedButtonProjection : $projectedPrelude . '{' . $body . '}' ) . $nativeButtonCompatRule;
            }
            $nativeButtonCompatRule .= $this->buttonWrapperFontSizeRule($prelude, $directWrapperPrelude, $authoredBody, $context);
            [ $placement, $geometry, $inner ] = $this->buttonDeclarationRouting->splitDirectButtonGeometryDeclarations($body, $prelude, $context, $controls);
            $placementPrelude = $selectControls($this->directButtonPlacementWrapperPrelude($prelude, $context));
            $placementRule = '' === $placement || '' === $placementPrelude
                ? ''
                : $placementPrelude . '{' . $placement . '}';
            $nonButtonGeometryPrelude = $this->withoutButtonPresentationProjectionSelectors($projectedPrelude, $directWrapperPrelude);
            $nonButtonGeometryDeclarations = array_filter(array( $placement, $geometry, $this->collapsedButtonKeywordWidthDeclarations($body) ));
            $nonButtonGeometry = '' === $nonButtonGeometryPrelude || array() === $nonButtonGeometryDeclarations
                ? ''
                : $nonButtonGeometryPrelude . '{' . implode(';', $nonButtonGeometryDeclarations) . '}';
            if ( '' === $geometry ) {
                return $nonButtonLinkRule . $placementRule . ( '' === $inner ? '' : $projectedPrelude . '{' . $inner . '}' ) . $nonButtonGeometry . $nativeButtonCompatRule;
            }
            return $nonButtonLinkRule . $placementRule . $this->withButtonWrapperInnerFill($prelude, $directWrapperPrelude, $geometry, ( '' === $inner ? '' : $projectedPrelude . '{' . $inner . '}' ) . $nonButtonGeometry, $inConditional, $context) . $nativeButtonCompatRule;
        }

        $nativeButtonCompatRule .= $this->buttonWrapperFontSizeRule($prelude, $wrapperPrelude, $authoredBody, $context);
        [ $layout, $control ] = $this->buttonDeclarationRouting->splitButtonPresentationDeclarations($body, $prelude, $context, $controls);
        $nonButtonLayoutPrelude = $this->withoutButtonPresentationProjectionSelectors($projectedPrelude, $wrapperPrelude);
        $nonButtonLayout = '' === $nonButtonLayoutPrelude ? '' : $nonButtonLayoutPrelude . '{' . $layout . '}';
        if ( '' === $layout ) {
            return $nonButtonLinkRule . ( '' === $control ? '' : $projectedPrelude . '{' . $control . '}' ) . $nativeButtonCompatRule;
        }
        if ( '' === $control ) {
            return $nonButtonLinkRule . $this->withButtonWrapperInnerFill($prelude, $wrapperPrelude, $layout, $nonButtonLayout, $inConditional, $context) . $nativeButtonCompatRule;
        }
        return $nonButtonLinkRule . $this->withButtonWrapperInnerFill($prelude, $wrapperPrelude, $layout, $projectedPrelude . '{' . $control . '}' . $nonButtonLayout, $inConditional, $context) . $nativeButtonCompatRule;
    }

    /**
     * A button's height, width and margins can move to its wrapper, its font
     * size stays on the link. A length in `em` counts from the font size of the
     * box it stands on, so a wrapper with such a length takes the size too. A
     * size that is itself relative would apply twice on the link and stays there.
     */
    private function buttonWrapperFontSizeRule(string $prelude, string $wrapperPrelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        $size = SourceDeclarations::parse($body)['font-size'] ?? '';
        if ( '' === $size || 1 === preg_match('/[\d.](?:em\b|%)|\b(?:larger|smaller|inherit|unset|revert)/i', $size) ) {
            return '';
        }
        $wrappers = array_filter(
            CssStylesheetTransformer::splitSelectorList($wrapperPrelude) ?? array(),
            static fn (string $selector): bool => ! str_contains($selector, '.wp-block-button__link)')
        );
        if ( array() === $wrappers ) {
            return '';
        }
        $lengths = array( 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'top', 'right', 'bottom', 'left', 'inset' );
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            foreach ( $parsed['supported'] ? $this->selectors->matchingSourceElements($selector, $parsed, $context) : array() as $element ) {
                foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, $lengths) as $values ) {
                    if ( 1 === preg_match('/[\d.]em\b/i', implode(' ', $values)) ) {
                        return implode(',', $wrappers) . '{font-size:' . $size . '}';
                    }
                }
            }
        }

        return '';
    }

    /**
     * Whether a rule's control arms may name subject classes instead of
     * per-element markers.
     *
     * The button projection moves some declarations per control: layout and
     * placement onto the wrapper box each control's own layout participation
     * picks, collapsed keyword widths
     * off the link. It finds those arms by their per-element marker, so a rule
     * carrying any such declaration keeps per-element arms. The test reads only
     * the rule itself, never the page, so every page decides alike; a subject
     * arm in a stylesheet copy another page loads then carries the same
     * declarations this page's own projection would.
     */
    private function allowsSubjectArms(string $prelude, string $body): bool
    {
        $universalReset = $this->preludeIsUniversalReset($prelude);
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name ] ) {
            if ( '' === $name ) {
                continue;
            }
            // Layout can move to wrapper boxes; retain exact subject identity.
            $padding = 'padding' === $name || str_starts_with($name, 'padding-');
            if ( $padding ? $universalReset : $this->isButtonLinkLayoutProperty($name) ) {
                return false;
            }
        }
        [ $placement, $geometry ] = $this->buttonDeclarationRouting->splitDirectButtonGeometryDeclarations($body);
        [ $layout ] = $this->buttonDeclarationRouting->splitButtonPresentationDeclarations($body);
        return '' === $placement && '' === $geometry && '' === $layout && '' === $this->collapsedButtonKeywordWidthDeclarations($body);
    }

    /**
     * Project generated content from an unwrapped button label surface onto the
     * native link that replaces it. A pseudo rule is safe only when every
     * matching source element has already been mapped to that link.
     */
    private function buttonPresentationPseudoPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }

        $rewritten = array();
        foreach ( $selectors as $selector ) {
            if ( 1 !== preg_match('/^(.*?)(::(?:before|after))\s*$/i', trim($selector), $matches) ) {
                return '';
            }
            $baseSelector = trim($matches[1]);
            $parsed = $context->sourceStyles->parsedSelector($baseSelector);
            if ( ! $parsed['supported'] ) {
                $rewritten[] = $selector;
                continue;
            }
            $sourceElements = $this->selectors->matchingSourceElements($baseSelector, $parsed, $context);
            if ( array() === $sourceElements ) {
                $rewritten[] = $selector;
                continue;
            }
            $markers = array();
            $hasLabelProjection = false;
            foreach ( $sourceElements as $element ) {
                $path = $context->pathOf($element);
                if ( $context->selectorProjections->isButtonLabelPath($path) ) {
                    $marker = $context->selectorProjections->richTextMarker($path);
                    if ( '' === $marker ) {
                        $markers = array();
                        break;
                    }
                    $rewritten[] = $this->selectors->projectRichTextSemanticSelector($baseSelector, $parsed, $marker, $context) . $matches[2];
                    $hasLabelProjection = true;
                    continue;
                }
                if ( ! $context->selectorProjections->isButtonPresentationPath($path) ) {
                    $markers = array();
                    break;
                }
                $marker = $context->selectorProjections->controlMarker($path);
                if ( '' === $marker ) {
                    $markers = array();
                    break;
                }
                $markers[] = $marker;
            }
            if ( array() === $markers && ! $hasLabelProjection ) {
                $rewritten[] = $this->rewriteSelectorPrelude($selector, $context);
                continue;
            }
            foreach ( array_unique($markers) as $marker ) {
                $rewritten[] = $this->selectors->projectControlSelector($baseSelector, $parsed, $marker, $context) . $matches[2];
            }
        }

        return implode(',', array_values(array_unique($rewritten)));
    }

    /**
     * Drop only synthetic universal padding resets on lowered anchor controls.
     * All remaining declarations keep their source importance and order.
     */
    private function buttonLinkCompatDeclarations(string $prelude, string $projectedPrelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! str_contains($projectedPrelude, '.wp-block-button__link') || ! $this->projectsAnchorButtonControl($prelude, $context) ) {
            return $body;
        }

        $declarations = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            $colon = strpos($declaration, ':');
            if ( false === $colon ) {
                $declarations[] = $declaration;
                continue;
            }
            $name = trim(substr($declaration, 0, $colon));
            $value = trim(substr($declaration, $colon + 1));
            $plainValue = trim((string) preg_replace('/\s*!important\s*$/i', '', $value));
            if ( $this->preludeIsUniversalReset($prelude)
                && ( 'padding' === $name || str_starts_with($name, 'padding-') )
                && 1 === preg_match('/^(?:0(?:px|rem|em)?)$/i', $plainValue)
            ) {
                continue;
            }
            $declarations[] = $declaration;
        }
        return implode(';', $declarations);
    }

    /**
     * Split a projected selector list that mixed native button links with other
     * source tags. Button-link !important must not ride along onto those tags:
     * a shared `div,a,button{padding:0}` reset would otherwise beat later
     * authored padding on the non-button matches.
     *
     * @return array{0: string, 1: string}|null
     */
    private function partitionProjectedButtonLinkSelectors(string $projectedPrelude): ?array
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($projectedPrelude);
        if ( null === $selectors ) {
            return null;
        }

        $buttonSelectors = array();
        $otherSelectors = array();
        foreach ( $selectors as $selector ) {
            if ( str_contains($selector, '.wp-block-button__link') ) {
                $buttonSelectors[] = $selector;
            } else {
                $otherSelectors[] = $selector;
            }
        }
        if ( array() === $buttonSelectors || array() === $otherSelectors ) {
            return null;
        }

        return array( implode(',', $buttonSelectors), implode(',', $otherSelectors) );
    }

    private function projectsAnchorButtonControl(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
        return $this->projectsControlTag($prelude, $context, 'a');
    }

    private function projectsControlTag(string $prelude, AuthorStylesheetProjectionContext $context, string $tagName): bool
    {
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                if ( $tagName === strtolower($element->tagName)
                    && '' !== $context->selectorProjections->controlMarker($context->pathOf($element)) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a rule only declares custom properties on bare universal
     * subjects (`*`, `:before`, `::after`, `::backdrop`, ...), as preflight
     * variable resets do. Such a rule matches every element of the emitted
     * markup exactly as it matched every source element, and paints nothing.
     */
    private static function isUniversalCustomPropertyRule(string $prelude, string $body): bool
    {
        return self::isUniversalRule($prelude) && self::declaresOnlyCustomProperties($body);
    }

    /** Whether every selector of a rule is a bare universal subject, or a pseudo-element of one. */
    private static function isUniversalRule(string $prelude): bool
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors || array() === $selectors ) {
            return false;
        }
        foreach ( $selectors as $selector ) {
            if ( 1 !== preg_match('/^\*?(?:::?(?:before|after)|::backdrop)?$/i', trim($selector)) || '' === trim($selector) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a rule is a universal reset that no WordPress or engine rule
     * overrides, so the authored `*` needs no extra weight.
     *
     * Projected arms give a universal reset the weight to survive the class
     * rules core puts on blocks. That matters for `margin` or `padding`, not
     * where core has nothing different to say:
     *
     * - `box-sizing:border-box`: the only value core's block styles declare.
     *   The engine gives a lowered layout-table cell the source cell's
     *   content box, so a page with one keeps its arms.
     * - `scroll-behavior`: core's block styles never declare it.
     * - `!important` transitions and animations: core's are normal
     *   declarations. Its one important set, inside the playlist player,
     *   repeats the reduced-motion reset.
     */
    private static function isUncontestedReset(string $prelude, string $body, AuthorStylesheetProjectionContext $context): bool
    {
        if ( ! self::isUniversalRule($prelude) ) {
            return false;
        }
        $declarations = CssRuleAnalyzer::declarationList($body);
        foreach ( $declarations as [ 'name' => $name, 'value' => $value ] ) {
            $uncontested = match ( true ) {
                in_array($name, array( 'box-sizing', '-webkit-box-sizing', '-moz-box-sizing' ), true) => 'border-box' === CssValueInspector::comparable($value) && ! $context->emits(LayoutTableLowering::LAYOUT_TABLE_CELL_CLASS),
                'scroll-behavior' === $name || str_starts_with($name, '--') => true,
                default => 1 === preg_match('/^(?:-webkit-)?(?:transition|animation)(?:-|$)/', $name) && CssValueInspector::isImportant($value),
            };
            if ( ! $uncontested ) {
                return false;
            }
        }
        return array() !== $declarations;
    }

    /**
     * The authored universal selectors, which already match every emitted
     * element. A source element that a native block draws as a pseudo-element
     * keeps its arm unless the rule names that pseudo-element too.
     */
    private function uncontestedResetPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $pseudoElement = static fn (string $selector): string => 1 === preg_match('/:{1,2}(before|after|backdrop)$/i', trim($selector), $name) ? strtolower($name[1]) : '';
        $authored = array_map('trim', CssStylesheetTransformer::splitSelectorList($prelude) ?? array());
        $reached = array_map($pseudoElement, $authored);
        $unreached = array_filter(
            CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($prelude, $context, false, true, true)) ?? array(),
            static fn (string $arm): bool => ! in_array($pseudoElement($arm), $reached, true)
        );

        return implode(',', array_unique(array( ...$authored, ...$unreached )));
    }

    /** Whether a non-empty rule body declares custom properties only. */
    private static function declaresOnlyCustomProperties(string $body): bool
    {
        $declarations = CssRuleAnalyzer::declarationList($body);
        foreach ( $declarations as [ 'name' => $name ] ) {
            if ( ! str_starts_with($name, '--') ) {
                return false;
            }
        }
        return array() !== $declarations;
    }

    private function preludeIsUniversalReset(string $prelude): bool
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors || array() === $selectors ) {
            return false;
        }

        foreach ( $selectors as $selector ) {
            $selector = strtolower(trim($selector));
            if ( in_array($selector, array( '*', '::before', '::after', ':before', ':after', '::backdrop' ), true) ) {
                continue;
            }

            // Tailwind v4 preflight is authored as `*:not(:where(…))` once the
            // engine has excluded its own generated markers, so the universal
            // selector arrives carrying a negation list rather than bare `*`.
            if ( 1 === preg_match('/^\*:not\(/', $selector) ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function isButtonLinkLayoutProperty(string $property): bool
    {
        return 'display' === $property
            || in_array($property, array( 'gap', 'row-gap', 'column-gap' ), true)
            || str_starts_with($property, 'flex-')
            || str_starts_with($property, 'align-')
            || str_starts_with($property, 'justify-')
            || 'width' === $property
            || 'height' === $property
            || 'inline-size' === $property
            || 'block-size' === $property
            || str_starts_with($property, 'min-')
            || str_starts_with($property, 'max-')
            || 'padding' === $property
            || str_starts_with($property, 'padding-');
    }

    private function nativeButtonLinkCompatRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        // An arm keeps the whitespace around it (`.toggle:hover {`). Each
        // restated arm below appends its edited-property guard to the arm,
        // so trailing whitespace would turn that guard into a descendant
        // step and aim the declarations at the link's children instead.
        $selectors = array_map('trim', $selectors);
        // Each matched native button, with the longhands of this rule that a
        // stronger source rule wins on it. The restatement below carries two
        // extra class weights, so it must leave those longhands to the winner.
        $carriers = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $path = $context->pathOf($element);
                $marker = $context->selectorProjections->controlMarker($path);
                if ( 'button' !== strtolower($element->tagName) || '' === $marker || $this->isSpecializedNativeButton($element, $body) ) {
                    continue;
                }
                $carriers[$selector][] = array(
                    'marker' => $marker,
                    'element' => $element,
                    'flattened' => $this->layoutParticipation($element)->neutralizeButtonWrapper(),
                    'outranked' => array_filter(
                        $this->styleResolver->outrankedAuthorLonghands($element, $selector, $body),
                        fn (string $longhand): bool => ! $this->isBlockCarriedColourLonghand($longhand),
                        ARRAY_FILTER_USE_KEY
                    ),
                );
            }
        }
        if ( array() === $carriers ) {
            return '';
        }

        $declarations = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( '' === $name || '' === $value || ( ! $this->isButtonLinkLayoutProperty($name) && ! $this->isButtonLinkPresentationProperty($name) ) ) {
                continue;
            }
            $exclusion = $this->nativeButtonEditedPropertyExclusion($name);
            $declarations[$exclusion][ButtonDeclarationRouting::isWrapperOwnedProperty($name) ? 1 : 0][] = array(
                'declaration' => $name . ':' . $value,
                'value' => $value,
                'longhands' => array_map('strtolower', array_keys(SourceDeclarations::parse($name . ':' . CssValueInspector::withoutImportant($value)))),
            );
        }
        if ( array() === $declarations ) {
            return '';
        }
        $arms = array();
        $rules = array();
        foreach ( $declarations as $exclusion => $groups ) {
            foreach ( $groups as $wrapperOwned => $entries ) {
                $bySelector = array();
                foreach ( $carriers as $selector => $matched ) {
                    // Declarations whose winning carriers are the same share one rule.
                    $partitions = array();
                    foreach ( $entries as $entry ) {
                        $markers = array_values(array_filter(
                            $matched,
                            fn (array $carrier): bool => array() === array_intersect_key($carrier['outranked'], array_flip($entry['longhands']))
                                && ! ( $wrapperOwned && $this->resolvesAgainstKeptButtonWrapper($entry['value'], $carrier) )
                        ));
                        if ( array() !== $markers ) {
                            // Flattened native controls receive an important display
                            // repair from EngineSupportCss. Authored display must
                            // outrank that repair, including conditional hiding.
                            // Keep ordinary controls out of this importance lift.
                            $display = array('display') === $entry['longhands'];
                            $displayGroups = $display
                                ? array(
                                    array_filter($markers, static fn (array $carrier): bool => $carrier['flattened']),
                                    array_filter($markers, static fn (array $carrier): bool => ! $carrier['flattened']),
                                )
                                : array($markers);
                            foreach ( $displayGroups as $group ) {
                                if ( array() === $group ) continue;
                                $key = implode(' ', array_column($group, 'marker'));
                                $partitions[$key]['carriers'] = $group;
                                $importantDisplay = $display && reset($group)['flattened'];
                                $partitions[$key]['declarations'][] = $importantDisplay
                                    ? 'display:' . CssValueInspector::withoutImportant($entry['value']) . '!important'
                                    : $entry['declaration'];
                            }
                        }
                    }
                    foreach ( $partitions as $key => $partition ) {
                        $arms[$selector][$key] ??= $this->nativeButtonCompatArms((string) $selector, $partition['carriers'], $context);
                        foreach ( array_column($arms[$selector][$key], $wrapperOwned) as $arm ) {
                            $bySelector[$arm] = array_merge($bySelector[$arm] ?? array(), $partition['declarations']);
                        }
                    }
                }
                foreach ( $bySelector as $arm => $properties ) {
                    $rules[] = $arm . $exclusion . '{' . implode(';', array_values(array_unique($properties))) . '}';
                }
            }
        }
        return implode('', $rules);
    }

    /**
     * A kept (not flattened) save wrapper already carries the source's wrapper
     * geometry and is the link's containing block. Restating a percentage on
     * the link would resolve it a second time against that wrapper and shrink
     * the painted control to a fraction of its source size.
     *
     * @param array{element: DOMElement, flattened: bool} $carrier
     */
    private function resolvesAgainstKeptButtonWrapper(string $value, array $carrier): bool
    {
        return ! $carrier['flattened']
            && str_contains($this->styleResolver->customProperties->resolve($value, $carrier['element']), '%');
    }

    /**
     * core/button serializes the source button's colours itself (preset class
     * or inline style), and the restatement of a colour longhand is guarded by
     * `.has-background` / `.has-text-color` / the inline style, so it already
     * yields to a stronger source colour. It stays as the owner's fallback
     * when that colour is cleared in the editor.
     */
    private function isBlockCarriedColourLonghand(string $longhand): bool
    {
        return 'color' === $longhand || str_starts_with($longhand, 'background');
    }

    /**
     * The restatement arms for the native buttons one source selector matches:
     * each pairs the link arm with its flattened-wrapper geometry form.
     *
     * @param list<array{marker: string, flattened: bool}> $carriers
     * @return list<array{0: string, 1: string}>
     */
    private function nativeButtonCompatArms(string $selector, array $carriers, AuthorStylesheetProjectionContext $context): array
    {
        $parsed = $context->sourceStyles->parsedSelector($selector);
        $markers = array_column($carriers, 'marker');
        $flattened = ! in_array(false, array_column($carriers, 'flattened'), true);
        $arms = array();
        // Every native button carrier the context-free subject matches is
        // reached through the role and subject classes; `.button` stands
        // for the tag test the per-element list applied.
        $subject = $this->selectors->contextFreeSubject('control', $this->withButtonSubject($parsed), $markers, $context);
        if ( null !== $subject ) {
            $arms[] = $this->nativeButtonControlTarget($subject['target'], $selector, $parsed, $context);
            $markers = $subject['rest'];
        }
        foreach ( $markers as $marker ) {
            $arms[] = $this->nativeButtonControlSelector($selector, $parsed, $marker, $context);
        }
        return array_map(fn (string $arm): array => array( $arm, $flattened ? $this->flattenedWrapperLinkArm($arm) : $arm ), $arms);
    }

    /**
     * The link arm for wrapper geometry that reaches the link only because
     * the core/button save wrapper is flattened (LayoutParticipation::
     * neutralizeButtonWrapper()). The arm requires that flattened carrier, so
     * a provider that saves its own core/button around the same control marker
     * keeps a wrapper box and its own wrapper geometry; a percentage size then
     * cannot resolve a second time against that wrapper.
     */
    private function flattenedWrapperLinkArm(string $arm): string
    {
        $at = strpos($arm, '> :where(.wp-block-button__link)');
        return false === $at
            ? $arm
            // Core applies width:100% with two class weights. The flattened
            // link is the authored box, so its geometry must beat that reset.
            : substr($arm, 0, $at) . '.' . SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS . substr($arm, $at);
    }

    /**
     * The flattened link arms of a wrapper rule. A universal subject behind a
     * child combinator (`.row > *`) keeps its ancestry live, so its arm steps
     * from the source parent straight onto the core/button save wrapper. That
     * holds when the parent itself lowered to core/buttons. A control that got
     * its own synthesized core/buttons sits one flattened step deeper, so the
     * rule needs a second arm through that wrapper to reach the link.
     *
     * @param array<string, mixed> $parsed
     */
    private function flattenedWrapperLinkArms(string $selector, array $parsed, string $link, AuthorStylesheetProjectionContext $context): string
    {
        $arm = $this->flattenedWrapperLinkArm($link);
        $universal = $this->selectors->universalControlSubject($selector, $parsed, $context);
        $prefix = null === $universal ? '' : rtrim($universal['prefix']);
        if ( '' === $prefix || ! str_ends_with($prefix, '>') || ! str_starts_with($arm, $universal['prefix']) ) {
            return $arm;
        }

        return $arm . ',' . $prefix . ':where(.' . SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTONS_CLASS . ')>'
            . substr($arm, strlen($universal['prefix']));
    }

    private function nativeButtonControlSelector(string $selector, array $parsed, string $marker, AuthorStylesheetProjectionContext $context): string
    {
        $projected = $this->selectors->projectControlSelector($selector, $parsed, $marker, $context);
        // Generated button style variations can carry later important declarations.
        // Keep the source-owned control selector specific to its exact target:
        // two class weights on the marker's carrier. Every carrier of a control
        // marker also carries the control role class (EngineMarker::ROLE_KINDS),
        // so the role class repeats for that weight, as in
        // nativeButtonControlTarget(). The arm then differs from the other
        // carriers' arms only inside `:where()`, so the site-wide sheet folds
        // them into one marker list instead of one arm per carrier.
        $role = EngineMarker::roleClass($marker);
        $weight = '' !== $role ? '.' . $role . '.' . $role : '.' . $marker . '.' . $marker;
        return str_replace(':where(.' . $marker . ')', ':where(.' . $marker . ')' . $weight, $projected);
    }

    /**
     * The native-button arm for a subject target. The per-element form adds
     * two class weights by repeating its marker outside `:where()`; the role
     * class every control carrier has repeats instead, for the same weight.
     *
     * @param array<string, mixed> $parsed
     */
    private function nativeButtonControlTarget(string $target, string $selector, array $parsed, AuthorStylesheetProjectionContext $context): string
    {
        return $this->selectors->projectControlTarget($target . '.blocks-engine-role-control.blocks-engine-role-control', $selector, $parsed, $context);
    }

    /**
     * The selector restricted to button elements: a context-free compound
     * without a type gains `button`; any other shape stays as it is (and a
     * typed compound other than `button` matches no native button carrier).
     *
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private function withButtonSubject(array $parsed): array
    {
        if ( 1 !== count($parsed['compounds'] ?? array()) || null !== ($parsed['compounds'][0]['type'] ?? null) ) {
            return $parsed;
        }
        $parsed['compounds'][0]['type'] = 'button';
        $parsed['compounds'][0]['universal'] = false;
        return $parsed;
    }

    /**
     * Whether an emitted button link's inline value, or a group's inline padding, for `$property`
     * is what every important author rule gives its source element, at any width
     * and in any interaction state. The block then renders that value whichever
     * of those rules applies, so none of them has to override it.
     *
     * @param array<string, mixed> $importantStateIndex Subject index of state rules with an important declaration.
     */
    private function restatesImportantSource(DOMElement $block, string $property, AuthorStylesheetProjectionContext $context, array $importantStateIndex): bool
    {
        $value = SourceDeclarations::inline($block)[$property] ?? '';
        // A group's colour keeps the preset its important rules read, so only
        // its padding is answered here.
        if ( '' === $value || ( SourceDom::hasClass($block, 'wp-block-group') && ! str_starts_with($property, 'padding-') ) ) {
            return false;
        }
        $sources = $this->importantSourceElements($block, $context);
        // The shorthands that state the property without naming its value.
        $shorthands = array_flip(array_merge(array( 'all' ), match ( $property ) {
            'color' => array(),
            'background-color' => array( 'background' ),
            'font-size' => array( 'font' ),
            default => array( 'padding', 'padding-block', 'padding-inline' ),
        }));
        foreach ( $sources as $source ) {
            $comparable = fn (string $declared): string => CssValueInspector::comparable($this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($declared), $source));
            $rules = $context->sourceStyles->matchingRules($source, 'static-conditional');
            foreach ( CssSubjectIndex::entries($source, $importantStateIndex, $context->sourceStyles->selectorMatchCache) as ['rule' => $rule] ) {
                ++$context->sourceStyles->importantStateRuleChecks;
                if ( $context->sourceStyles->matches($source, (string) ( $rule['base_selector'] ?? '' )) ) $rules[] = $rule;
            }
            foreach ( $rules as $rule ) {
                foreach ( $rule['declarations'] as $name => $declared ) {
                    if ( ! CssValueInspector::isImportant((string) $declared) ) {
                        continue;
                    }
                    $given = SourceDeclarations::parse($name . ':' . $declared);
                    if ( isset($given['padding']) && CssValueInspector::hasPositionalSides($given['padding']) ) {
                        $values = CssValueInspector::expandBoxShorthand(CssValueInspector::withoutImportant($given['padding']));
                        $given = array_combine(array( 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ), $values);
                    }
                    // A shorthand that does not split (`padding:var(--p)`) gives no comparable side.
                    if ( array() !== array_intersect_key($given, $shorthands)
                        || ( isset($given[$property]) && $comparable($given[$property]) !== $comparable($value) ) ) {
                        return false;
                    }
                }
            }
        }
        return array() !== $sources;
    }

    /**
     * The source elements an emitted button link or group can stand for. A
     * group names no single source element, so it answers with every one that
     * carries all the authored classes the group carries; none when it has no
     * such class or gathered them from several elements.
     *
     * @return list<DOMElement>
     */
    private function importantSourceElements(DOMElement $block, AuthorStylesheetProjectionContext $context): array
    {
        $carrier = $block->parentNode;
        if ( $carrier instanceof DOMElement && SourceDom::hasClass($block, 'wp-block-button__link') ) {
            return $context->selectorProjections->controlSourceElements(SourceDom::tokens(SourceDom::attr($carrier, 'class')));
        }
        if ( ! SourceDom::hasClass($block, 'wp-block-group') ) {
            return array();
        }
        $sources = null;
        foreach ( SourceDom::tokens(SourceDom::attr($block, 'class')) as $class ) {
            $carriers = ($this->sourceElementMatcher($context))('.' . CssIdent::escape($class));
            if ( array() === $carriers ) {
                continue;
            }
            $sources = null === $sources ? $carriers : array_values(array_filter($sources, static fn (DOMElement $source): bool => SourceDom::hasClass($source, $class)));
        }
        return $sources ?? array();
    }

    /**
     * The guard that lets a block's own value win over a restated author rule.
     * A colour the block carries as a preset class (`has-text-color`,
     * `has-background`; see PresetBinding) is the block's own value just like
     * an inline one, so the restated rule steps aside for it too.
     */
    private function nativeButtonEditedPropertyExclusion(string $property): string
    {
        if ( str_starts_with($property, 'background') ) {
            return ':not(.has-background):not([style*="background"])';
        }
        if ( str_starts_with($property, 'padding') ) {
            return ':not([style*="padding"])';
        }
        if ( str_starts_with($property, 'border') ) {
            return ':not([style*="border"])';
        }
        if ( str_starts_with($property, 'font') || 'line-height' === $property || 'letter-spacing' === $property || 'text-transform' === $property ) {
            return ':not([style*="font"]):not([style*="line-height"]):not([style*="letter-spacing"]):not([style*="text-transform"])';
        }
        if ( 'color' === $property ) {
            // The declaration must be `color` itself: `border-top-color:` and
            // `background-color:` contain the same text but state no text
            // colour. One list keeps the weight of a single attribute.
            return ':not(.has-text-color):not([style^="color:"],[style*=";color:"],[style*="; color:"])';
        }
        return ':not([style*="text-decoration"])';
    }

    private function isSpecializedNativeButton(DOMElement $element, string $body): bool
    {
        return $this->hasNativeButtonGeometryDeclaration($body, $element);
    }

    /**
     * @param list<string> $properties
     * @param list<string> $values
     */
    /**
     * A desktop menu and the equivalent copy the source shows at other widths
     * become one core/navigation that serves every width. A width-gated
     * `display:none` on the kept copy (`@media(max-width:780px){#menu{display:none}}`)
     * swapped it for the absorbed copy; on the merged block it would hide the
     * only menu there. Keep the rule for every other subject and add no weight.
     */
    private function withoutMergedDeviceNavigationHide(string $prelude, string $projectedPrelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        if ( '' === $projectedPrelude
            || ! $context->emits(AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS)
            || ! self::anyDeclaredAs($body, array( 'display' ), array( 'none' )) ) {
            return $projectedPrelude;
        }
        $hidesMergedNavigation = false;
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! ( $parsed['supported'] ?? false ) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                if ( $context->selectorProjections->isMergedDeviceNavigationSource($context->pathOf($element)) ) {
                    $hidesMergedNavigation = true;
                    break 2;
                }
            }
        }
        if ( ! $hidesMergedNavigation ) {
            return $projectedPrelude;
        }
        $guard = ':where(:not(.' . AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS . '))';

        return implode(',', array_map(static function (string $selector) use ($guard): string {
            $selector = trim($selector);
            $pseudo = strpos($selector, '::');
            return false === $pseudo ? $selector . $guard : substr($selector, 0, $pseudo) . $guard . substr($selector, $pseudo);
        }, CssStylesheetTransformer::splitSelectorList($projectedPrelude) ?? array()));
    }

    private static function anyDeclaredAs(string $body, array $properties, array $values): bool
    {
        foreach ( CssRuleAnalyzer::declarations($body, $properties) as [ 'value' => $value ] ) {
            if ( in_array(CssValueInspector::comparable($value), $values, true) ) {
                return true;
            }
        }

        return false;
    }

    private function hasNativeButtonGeometryDeclaration(string $body, ?DOMElement $element = null): bool
    {
        if ( self::anyDeclaredAs($body, array( 'position' ), array( 'absolute', 'fixed' )) && self::anyDeclaredAs($body, array( 'width', 'height' ), array( '0' )) ) {
            return true;
        }
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $property, 'value' => $value ] ) {
            $controls = null === $element ? array() : array( $element );
            // A layout-item width release competes on the link and rides the
            // compatibility restatement; it does not specialize the button the
            // way wrapper-owned geometry does.
            if ( $this->buttonDeclarationRouting->isButtonLinkCompetingBoxSize($property, $value, $controls) ) {
                continue;
            }
            if ( $this->buttonDeclarationRouting->isButtonControlBoxSize($property, $value, $controls) ) {
                return true;
            }
        }
        return false;
    }

    private function isButtonLinkPresentationProperty(string $property): bool
    {
        return 'background' === $property
            || str_starts_with($property, 'background-')
            || 'color' === $property
            || 'font' === $property
            || str_starts_with($property, 'font-')
            || 'line-height' === $property
            || 'letter-spacing' === $property
            || 'text-transform' === $property
            || 'border' === $property
            || str_starts_with($property, 'border-')
            || 'box-shadow' === $property
            || 'text-decoration' === $property;
    }

    private function withoutCollapsedButtonProjectedWidths(string $prelude, string $body): ?string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return null;
        }
        $buttonSelectors = array();
        $otherSelectors = array();
        foreach ( $selectors as $selector ) {
            if ( str_contains($selector, '> :where(.wp-block-button__link)') ) {
                $buttonSelectors[] = $selector;
            } else {
                $otherSelectors[] = $selector;
            }
        }
        if ( array() === $buttonSelectors ) {
            return null;
        }
        $safe = array();
        $collapsed = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            $colon = strpos($declaration, ':');
            $name = strtolower(trim(false === $colon ? $declaration : substr($declaration, 0, $colon)));
            $value = false === $colon ? '' : trim(substr($declaration, $colon + 1));
            if ( false !== $colon && $this->buttonDeclarationRouting->isCollapsedButtonKeywordWidth($name, $value) ) {
                $collapsed[] = $declaration;
            } else {
                $safe[] = $declaration;
            }
        }
        if ( array() === $collapsed ) {
            return null;
        }
        $css = array() === $safe ? '' : $prelude . '{' . implode(';', $safe) . '}';
        if ( array() !== $otherSelectors ) {
            $css .= implode(',', $otherSelectors) . '{' . implode(';', $collapsed) . '}';
        }
        return $css;
    }

    /**
     * A lowered control's link and carrier both replace its source margin box.
     * Keep element/universal margin resets on the carrier too, even when the
     * link is the inline participant. Do not copy paint or authored spacing.
     */
    private function buttonCarrierResetPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $rewritten = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            if ( ! preg_match('/^\s*(?:\*|[a-zA-Z][a-zA-Z0-9-]*)\s*$/', $selector) ) {
                continue;
            }
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! ($parsed['supported'] ?? false) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $marker = $context->selectorProjections->controlMarker($context->pathOf($element));
                if ( '' !== $marker ) {
                    $rewritten[] = ('*' === trim($selector) ? ':where(.blocks-engine-role-control)' : ':where(.' . $marker . ')') . ':where(.wp-block-buttons):not(.'
                        . $context->authorStyles->classSpecificityShim() . ')'
                        . $this->selectors->selectorSpecificityShims($parsed, $context);
                }
            }
        }
        return implode(',', array_values(array_unique($rewritten)));
    }

    private function buttonCarrierMarginReset(string $body): string
    {
        $resets = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            if ( preg_match('/^\s*margin(?:-(?:top|right|bottom|left|block(?:-start|-end)?|inline(?:-start|-end)?))?\s*:\s*(?:0(?:px|em|rem|%)?\s*){1,4}(?:!\s*important)?\s*$/i', $declaration) ) {
                $resets[] = $declaration;
            }
        }
        return implode(';', $resets);
    }

    private function buttonPresentationWrapperPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $rewritten = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                array_push($rewritten, ...$this->selectors->projectUnsupportedFunctionalControlSelector($selector, $context, true));
                continue;
            }
            if ( null !== $parsed['pseudo_state_suffix_span'] || $this->selectors->hasUniversalStructuralLeaf($parsed) ) {
                continue;
            }
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            if ( array() === $matches ) {
                continue;
            }
            $markers = array();
            foreach ( $matches as $element ) {
                $path = $context->pathOf($element);
                $marker = $context->selectorProjections->isButtonPresentationPath($path)
                    ? $context->selectorProjections->controlMarker($path)
                    : '';
                if ( '' === $marker ) {
                    continue;
                }
                $markers[] = $marker;
            }
            foreach ( array_unique($markers) as $marker ) {
                $universal = $this->selectors->universalControlSubject($selector, $parsed, $context);
                $rewritten[] = null === $universal
                    ? ':where(.' . $marker . ')' . $this->selectors->selectorSpecificityShims($parsed, $context)
                    : $universal['prefix'] . ':where(.blocks-engine-role-control)' . $this->selectors->selectorSpecificityShims($universal['parsed'], $context);
            }
        }
        return implode(',', $rewritten);
    }

    private function directButtonGeometryWrapperPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        return $this->directButtonWrapperPrelude(
            $prelude,
            $context,
            function (string $selector, array $parsed, string $marker, DOMElement $element) use ($context): string {
                // Layout-participating declarations follow the box that still
                // generates a box after synthesized wrappers are neutralized.
                $participation = $this->layoutParticipation($element);
                $box = $participation->participatingBox();
                if ( LayoutParticipation::BOX_BUTTON_WRAPPER === $box ) {
                    return $this->projectButtonBoxSelector($selector, $parsed, $marker, $context);
                }
                if ( LayoutParticipation::BOX_LINK === $box ) {
                    $link = $this->selectors->projectControlSelector($selector, $parsed, $marker, $context, false);
                    return $participation->neutralizeButtonWrapper() ? $this->flattenedWrapperLinkArms($selector, $parsed, $link, $context) : $link;
                }

                return $this->selectors->projectControlSelector($selector, $parsed, $marker, $context, true);
            }
        );
    }

    private function directButtonPlacementWrapperPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        return $this->directButtonWrapperPrelude(
            $prelude,
            $context,
            function (string $selector, array $parsed, string $marker, DOMElement $element) use ($context): string {
                // Placement shifts the same box geometry sizes. It reaches the
                // link only because the save wrapper is flattened, so it needs
                // the flattened carrier like the geometry arm: a provider that
                // saves its own core/button around the same control marker
                // keeps a wrapper box and applies the source shift itself, and
                // a second application on the link would double it.
                $participation = $this->layoutParticipation($element);
                if ( LayoutParticipation::BOX_LINK !== $participation->participatingBox() ) {
                    return $this->projectButtonBoxSelector($selector, $parsed, $marker, $context);
                }
                $link = $this->selectors->projectControlSelector($selector, $parsed, $marker, $context);
                return $participation->neutralizeButtonWrapper() ? $this->flattenedWrapperLinkArms($selector, $parsed, $link, $context) : $link;
            }
        );
    }

    /** @param callable(string, array<string, mixed>, string, DOMElement): string $project */
    private function directButtonWrapperPrelude(string $prelude, AuthorStylesheetProjectionContext $context, callable $project): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $rewritten = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || null !== $parsed['pseudo_state_suffix_span'] || $this->selectors->hasUniversalStructuralLeaf($parsed) ) {
                continue;
            }
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            if ( array() === $matches ) {
                continue;
            }
            foreach ( $matches as $element ) {
                $path = $context->pathOf($element);
                $marker = $context->selectorProjections->controlMarker($path);
                if ( '' === $marker || $context->selectorProjections->isButtonPresentationPath($path) ) {
                    continue;
                }
                $rewritten[] = $project($selector, $parsed, $marker, $element);
            }
        }
        return implode(',', array_values(array_unique($rewritten)));
    }

    /**
     * Geometry moved to a presentation wrapper must remain on other source
     * elements matched by the same shared selector.
     */
    private function withoutButtonPresentationProjectionSelectors(string $projectedPrelude, string $wrapperPrelude): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($projectedPrelude);
        if ( null === $selectors || '' === $wrapperPrelude ) {
            return $projectedPrelude;
        }
        preg_match_all('/:where\(\.([^)]*)\)/', $wrapperPrelude, $matches);
        $markers = array_unique($matches[1] ?? array());
        if ( array() === $markers ) {
            return $projectedPrelude;
        }
        return implode(',', array_filter($selectors, static function (string $selector) use ($markers): bool {
            foreach ( $markers as $marker ) {
                $markerSelector = ':where(.' . $marker . ')';
                if ( str_contains($selector, $markerSelector) && ! str_contains($selector, ':not(' . $markerSelector . ')') ) {
                    return false;
                }
            }
            return true;
        }));
    }

    private function withButtonWrapperInnerFill(string $prelude, string $wrapperPrelude, string $layoutCss, string $rest, bool $clearInnerAutoHeight, AuthorStylesheetProjectionContext $context): string
    {
        // A buttons block that took a sized wrapper's place has that wrapper's
        // size, not its link's `100%`. The carriers inside it still fill it.
        $guard = $context->selectorProjections->restatedExclusionGuardOf($prelude);
        $outerPrelude = '' === $guard ? $wrapperPrelude : implode(',', array_map(
            static fn (string $selector): string => str_ends_with(rtrim($selector), ':where(.wp-block-buttons)') ? rtrim($selector) . $guard : $selector,
            CssStylesheetTransformer::splitSelectorList($wrapperPrelude) ?? array( $wrapperPrelude )
        ));
        $css = $outerPrelude . '{' . $layoutCss . '}';
        // A minimum width only floors a shrink-to-fit button; it is not a width to fill.
        $widths = array( 'width' => '', 'min-width' => '' );
        foreach ( CssValueSplitter::splitTopLevel($layoutCss, array( ';' )) as $declaration ) {
            $name = strtolower(trim((string) strtok($declaration, ':')));
            if ( array_key_exists($name, $widths) ) {
                $widths[ $name ] .= $name . ':' . substr($declaration, strpos($declaration, ':') + 1) . ';';
            }
        }
        $hasDefiniteWidth = CssValueInspector::hasDefiniteWidth($widths['width']);
        $hasMinimumWidth = ! $hasDefiniteWidth && CssValueInspector::hasDefiniteWidth($widths['min-width']);
        $hasDefiniteHeight = CssValueInspector::hasDefiniteHeight($layoutCss);
        $hasAutoHeight = CssValueInspector::hasAutoHeight($layoutCss);
        $hasMinimumHeight = CssValueInspector::hasAuthoredMinimumHeight($layoutCss);
        if ( $hasDefiniteWidth || $hasMinimumWidth || $hasDefiniteHeight || $hasAutoHeight || $hasMinimumHeight ) {
            // One shared author rule can reach several controls: a flattened
            // control's link arm already is the sized box, while a wrapper arm
            // still needs its inner carriers filled. Decide per selector so a
            // link arm in the same list does not drop the wrapper's fill.
            $selectors = array_values(array_filter(
                CssStylesheetTransformer::splitSelectorList($wrapperPrelude) ?? array( $wrapperPrelude ),
                static fn (string $selector): bool => ! str_contains($selector, '.wp-block-button__link)')
            ));
            if ( array() === $selectors ) {
                return $css . $rest;
            }
            $targetsButtonBox = static fn (string $selector): bool => str_contains($selector, '.wp-block-button)') && ! str_contains($selector, '.wp-block-buttons)');
            $linkTarget = $this->selectors->buttonLinkTarget($context);
            $buttonBoxes = array_map(static fn (string $selector): string => rtrim($selector) . ($targetsButtonBox($selector) ? '' : '> :where(.wp-block-button)'), $selectors);
            $button = implode(',', $buttonBoxes);
            $link = implode(',', array_map(static fn (string $selector): string => $selector . $linkTarget, $buttonBoxes));
            $wrapperArms = array_filter($selectors, static fn (string $selector): bool => ! $targetsButtonBox($selector));
            $wrapperButton = implode(',', array_intersect_key($buttonBoxes, $wrapperArms));
            if ( $hasDefiniteWidth ) {
                $css .= $button . '{width:100%}'
                    . $link . '{width:100%;max-width:100%}';
            }
            if ( $hasMinimumWidth ) {
                $css .= ('' === $wrapperButton ? '' : $wrapperButton . '{min-width:inherit}')
                    . $link . '{min-width:inherit}';
            }
            if ( $hasDefiniteHeight ) {
                $css .= $button . '{height:100%}'
                    . $link . '{height:100%}';
            } elseif ( $hasAutoHeight && $clearInnerAutoHeight ) {
                $css .= $button . '{height:auto}'
                    . $link . '{height:auto}';
            }
            if ( $hasMinimumHeight ) {
                // Percentage heights cannot resolve through an auto-height wrapper.
                // Inherit the wrapper's authored computed minimum on both carriers.
                $css .= $button . '{min-height:inherit}'
                    . $link . '{min-height:inherit}';
            }
        }
        return $css . $rest;
    }

    private function collapsedButtonKeywordWidthDeclarations(string $body): string
    {
        $collapsed = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            $colon = strpos($declaration, ':');
            $name = strtolower(trim(false === $colon ? $declaration : substr($declaration, 0, $colon)));
            $value = false === $colon ? '' : trim(substr($declaration, $colon + 1));
            if ( false !== $colon && $this->buttonDeclarationRouting->isCollapsedButtonKeywordWidth($name, $value) ) {
                $collapsed[] = $declaration;
            }
        }
        return implode(';', $collapsed);
    }

    private static function isHorizontalAutoMargin(string $property, string $value): bool
    {
        return in_array($property, array('margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end'), true)
            && 'auto' === strtolower(trim(str_replace('!important', '', $value)));
    }

    private static function canMatchSyntheticImageFigure(string $selector): bool
    {
        // A button's blocks are never that figure.
        if ( 1 === preg_match('/:where\(\.wp-block-button(?:s|__link)?\)[^\s>+~]*$/', rtrim($selector)) ) {
            return false;
        }
        // A pseudo-element subject is generated content, never the wrapper
        // element; a pseudo-class after it is invalid outside user-action
        // states and would void the whole selector list in some engines.
        if ( 1 === preg_match('/(?:::[\w-]+(?:\([^()]*\))?|:(?:before|after|first-line|first-letter))\s*$/i', $selector) ) {
            return false;
        }
        $compounds = CssSelectorMatcher::parse($selector)['compounds'] ?? array();
        $subject = end($compounds);
        if ( ! is_array($subject) ) {
            return true;
        }
        $type = strtolower((string) ($subject['type'] ?? ''));
        return '' === $type || in_array($type, array( 'figure', 'img' ), true);
    }

    /** Whether a rule reaches an image the author transforms, at any viewport. */
    private function reachesTransformedImage(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            foreach ( $parsed['supported'] ? $this->selectors->matchingSourceElements($selector, $parsed, $context) : array() as $element ) {
                if ( 'img' === strtolower($element->tagName)
                    && array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'transform', '-webkit-transform', 'translate', 'rotate', 'scale' )) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A source img's percentage transforms reference its own used image box.
     * The synthetic native figure may have zero height and a different origin;
     * carry placement to the recorded image leaf instead of that new wrapper.
     * Other source subjects (including authored figures) keep their own rules.
     * Margins follow the leaf only while it is the sized box inside a
     * full-width figure: a figure that carries the source width is the box
     * being placed, so it keeps them.
     *
     * @param array<string, string> $declarations
     * @return array{body: string, rules: string, owned: array<string, string>}
     */
    private function imageLeafPlacementProjection(string $prelude, string $body, array $declarations, string $imagePrelude, AuthorStylesheetProjectionContext $context): array
    {
        $placement = array_filter($declarations, NativeImageLeafPresentation::isPlacementProperty(...), ARRAY_FILTER_USE_KEY);
        // A mask or clip moves with the image it cuts, so it goes to the leaf
        // too: left on the figure, it would cut an image that moved without it.
        $cut = array_filter($declarations, static fn (string $property): bool => 1 === preg_match('/^(?:-webkit-)?(?:mask|clip-path)/', $property), ARRAY_FILTER_USE_KEY);
        if ( '' !== $imagePrelude && array() !== $cut && $this->reachesTransformedImage($prelude, $context) ) {
            $placement += $cut;
        }
        if ( '' !== $imagePrelude && array() !== $placement && $this->figureCarriesImageWidth($prelude, $declarations, $context) ) {
            $placement = array_filter($placement, static fn (string $property): bool => 'margin' !== $property && ! str_starts_with($property, 'margin-'), ARRAY_FILTER_USE_KEY);
        }
        if ( '' === $imagePrelude || array() === $placement ) {
            return array( 'body' => $body, 'rules' => '', 'owned' => array() );
        }
        $retained = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array(';')) as $declaration ) {
            $property = strtolower(trim((string) strtok($declaration, ':')));
            if ( ! isset($placement[$property]) ) {
                $retained[] = $declaration;
            }
        }
        // Semantic and RichText arms take one shape whatever the rule
        // declares, so the placement arm names their subjects like the rule's
        // own projection rather than listing every carrier on the page.
        $original = CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($prelude, $context, false, false, true)) ?? array();
        // Only an arm whose subject can be the synthetic figure (a figure,
        // an untyped compound, or an image whose identity moved to it) needs
        // the guard; a typed `body`/`p` subject never matches that wrapper.
        $guard = static fn (array $selectors): array => array_map(static fn (string $selector): string => self::canMatchSyntheticImageFigure($selector)
            ? rtrim($selector) . ':not(:where(.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '))'
            : rtrim($selector), $selectors);
        // The caller emits the other subjects' margins with every other margin:
        // a button's belong on its wrapper, whether or not the page has images.
        $others = array_filter($placement, static fn (string $property): bool => 'margin' !== $property && ! str_starts_with($property, 'margin-'), ARRAY_FILTER_USE_KEY);
        $originalRules = '';
        if ( array() !== $others ) {
            $originalRules .= implode(',', $guard($original)) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($others) . '}';
        }
        $leaves = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            $projected = $this->projectAuthorImageSelectorPrelude($selector, $context);
            foreach ( CssStylesheetTransformer::splitSelectorList($projected) ?? array() as $leaf ) {
                // Native transport contributes no weight. Dynamic state stays
                // inside the target gate, so restore its authored weight too.
                $leaves[] = $this->authoredWeightLeaf($leaf, $parsed, $context);
            }
        }
        $placed = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($placement);
        return array(
            'body' => implode(';', $retained),
            'rules' => $originalRules . implode(',', $leaves) . '{' . $placed . '}',
            'owned' => $placement,
        );
    }

    /**
     * The inline and strut synthetic image figures stand in for no source
     * box: they render as `display:contents`, and their line rule
     * ({@see self::lineImageFigureRule()}) already gives the image leaf the
     * display the author wrote. Left on the figure as well, an authored
     * display that outranks the engine's `display:contents` gives the figure
     * a box of its own, around the image that is the source box. That box
     * then paints what the figure carries on top of the image, which relays
     * it ({@see EngineSupportCss}). Keep the authored display off those two
     * figures; every other subject of the rule keeps it.
     *
     * @param array<string, string> $declarations
     * @return array{body: string, rules: string, owned: array<string, string>}
     */
    private function boxlessFigureDisplayProjection(string $prelude, string $body, array $declarations, bool $reachesImage, AuthorStylesheetProjectionContext $context): array
    {
        // Only look for figure markers when this rule can affect an image's display.
        if ( ! $reachesImage || ! isset($declarations['display']) ) {
            return array( 'body' => $body, 'rules' => '', 'owned' => array() );
        }
        $figures = array_values(array_filter(
            array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
            static fn (string $class): bool => $context->emits($class)
        ));
        if ( array() === $figures ) {
            return array( 'body' => $body, 'rules' => '', 'owned' => array() );
        }
        $retained = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array(';')) as $declaration ) {
            if ( 'display' !== strtolower(trim((string) strtok($declaration, ':'))) ) {
                $retained[] = $declaration;
            }
        }
        $guarded = array_map(static fn (string $selector): string => self::canMatchSyntheticImageFigure($selector)
            ? rtrim($selector) . ':not(:where(.' . implode(',.', $figures) . '))'
            : rtrim($selector), CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($prelude, $context, false, false, true)) ?? array());
        $display = array( 'display' => $declarations['display'] );

        return array(
            'body' => implode(';', $retained),
            'rules' => ( array() === $guarded ? '' : implode(',', $guarded) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($display) . '}' )
                . $this->boxlessFigureVisibilityRule($prelude, $declarations['display'], $figures, $context),
            'owned' => $display,
        );
    }

    /**
     * Hide the box-less figure of an image the author hides at some viewport.
     * The image bridge restates an inline display at the weight of any rule
     * that reaches the image, so an unrelated `#main img{max-width:100%}`
     * outranks the author's `display:none` on the leaf. The figure takes part
     * in no such restatement: `none` hides it, and any other display on the
     * same image keeps it transparent, at the weight the author gave each.
     *
     * @param list<string> $figures
     */
    private function boxlessFigureVisibilityRule(string $prelude, string $display, array $figures, AuthorStylesheetProjectionContext $context): string
    {
        $hides = 'none' === CssValueInspector::comparable($display);
        // An inlined SVG root may carry the figure's classes and is the image box.
        $guard = ':is(.' . implode(',.', $figures) . ').wp-block-image' . ( $hides ? '' : ':where(:not(svg))' );
        $arms = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || ! self::canMatchSyntheticImageFigure($selector) || $this->subjectStaysOnImage($selector, $context) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $displays = 'img' === strtolower($element->tagName)
                    ? $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array()
                    : array();
                if ( ! in_array('none', array_map(CssValueInspector::comparable(...), $displays), true) ) {
                    continue;
                }
                // Two classes outrank the engine's `:root .figure` transparency.
                foreach ( CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($selector, $context, false, false, true)) ?? array() as $arm ) {
                    $arms[] = rtrim($arm) . $guard;
                }
                break;
            }
        }
        if ( array() === $arms ) {
            return '';
        }

        return implode(',', array_unique($arms)) . '{display:' . ( $hides ? 'none' : 'contents' )
            . ( 1 === preg_match('/!\s*important\s*$/i', $display) ? '!important' : '' ) . '}';
    }

    /**
     * A rule naming the image by class moves to its figure; one naming it as
     * `img` stays on the leaf. When they disagree about `display` on one
     * image, `.photo{display:none}` hides the figure while the author's
     * heavier `.slide img{display:block}` shows only the leaf inside it. Let
     * the `img` rule take part on the figure too, at its authored weight, for
     * an image some rule hides. Box-less figures have their own visibility
     * rule ({@see self::boxlessFigureVisibilityRule()}).
     *
     * @param array<string, string> $declarations
     */
    private function hiddenImageFigureDisplayRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! isset($declarations['display']) || ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS) ) {
            return '';
        }
        $boxed = '.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . ':not(.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . ',.' . SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS . ')'
            // A figure drawn from a source SVG is not an `img` subject.
            . $this->selectors->sourceImageTypeGuard($context, true);
        $arms = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            // A state of the image itself is not a state of its figure.
            if ( ! $parsed['supported'] || null !== $parsed['pseudo_state_suffix_span'] || ! $this->subjectStaysOnImage($selector, $context) ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $displays = 'img' === strtolower($element->tagName)
                    ? $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array()
                    : array();
                if ( ! in_array('none', array_map(CssValueInspector::comparable(...), $displays), true) ) {
                    continue;
                }
                foreach ( CssStylesheetTransformer::splitSelectorList($this->projectAuthorImageSelectorPrelude($selector, $context)) ?? array() as $leaf ) {
                    foreach ( array_reverse(NativeImageLeafPresentation::LEAF_PATHS) as $path ) {
                        $end = strrpos($leaf, $path);
                        if ( false !== $end ) {
                            $arms[] = ':where(' . trim(substr($leaf, 0, $end)) . $boxed . ')' . $this->selectors->selectorSpecificityShims($parsed, $context, true);
                            break;
                        }
                    }
                }
                break;
            }
        }

        return array() === $arms ? '' : implode(',', array_unique($arms)) . '{display:' . $declarations['display'] . '}';
    }

    /**
     * A rule naming the image by class or id paints its figure; one naming it
     * as `img` paints the leaf. When both state the same paint for one image,
     * as `.slides img{opacity:0}` and `.slides .shown{opacity:1}` do, neither
     * overrides the other: the leaf keeps its own value inside the figure. Let
     * them meet on the leaf at the weights the author gave them, and take the
     * paint off the figure so it is not applied twice.
     *
     * @param array<string, string> $declarations
     */
    private function sharedImagePaintRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $paint = array_filter($declarations, self::isImagePaint(...), ARRAY_FILTER_USE_KEY);
        if ( array() === $paint ) {
            return '';
        }
        $shared = array_intersect_key($paint, $this->contestedImagePaint($context));
        $synthetic = '.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS;
        $rules = '';
        foreach ( array() === $shared ? array() : ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() ) as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || ! self::canMatchSyntheticImageFigure($selector) || $this->subjectStaysOnImage($selector, $context) ) {
                continue;
            }
            $leaves = CssStylesheetTransformer::splitSelectorList($this->projectAuthorImageSelectorPrelude($selector, $context)) ?? array();
            $figures = array_unique(array_filter(array_map(NativeImageLeafPresentation::figureSelector(...), $leaves)));
            if ( array() === $figures ) {
                continue;
            }
            $analyzer = $this->styleResolver->stylesheetRuleAnalyzer();
            // A class can also sit on a figure of the source, whose image other rules reach.
            $rules .= implode(',', array_map(static fn (string $figure): string => $figure . ':where(' . $synthetic . ')', $figures)) . '{' . $analyzer->cssDeclarationString(array_map(static fn (string $value): string => 'unset' . ( str_contains($value, '!important') ? '!important' : '' ), $shared)) . '}'
                . implode(',', array_map(fn (string $leaf): string => $this->authoredWeightLeaf($leaf, $parsed, $context) . ':where(' . NativeImageLeafPresentation::selectors($synthetic) . ')', $leaves)) . '{' . $analyzer->cssDeclarationString($shared) . '}';
        }

        return $rules;
    }

    /**
     * Paint that some image gets from a rule on its figure and from one on its
     * leaf. A class reaches images with different other rules, so the rules
     * for one property move together on the whole page or not at all. None moves
     * when an inline value or the image's own wrapper states it on the figure,
     * or when a rule animates an image there.
     *
     * @return array<string, true>
     */
    private function contestedImagePaint(AuthorStylesheetProjectionContext $context): array
    {
        if ( null !== $this->passContestedImagePaint ) {
            return $this->passContestedImagePaint;
        }
        $matcher = $context->authorStyles->selectorMatchCache();
        $stated = static function (DOMElement $element) use ($matcher, $context): array {
            $candidates = $matcher->styleRuleCandidates($element, 'author-structural', $context->authorStyles->styleRuleMatchIndex());
            $paints = array();
            foreach ( $matcher->matchingCandidates($element, 'author-structural', $candidates) as $rule ) {
                $paints[] = array( (string) ($rule['selector'] ?? ''), array_filter($rule['declarations'] ?? array(), self::isImagePaint(...), ARRAY_FILTER_USE_KEY) );
            }
            return $paints;
        };
        $contested = array();
        $fixed = array();
        foreach ( $this->selectors->matchingSourceElements('img', $context->sourceStyles->parsedSelector('img'), $context) as $image ) {
            $inline = SourceDeclarations::inline($image);
            $fixed += $inline;
            $paint = array( array(), array() );
            foreach ( $stated($image) as [ $selector, $declarations ] ) {
                if ( array() !== $declarations ) {
                    $paint[ (int) $this->subjectStaysOnImage($selector, $context) ] += $declarations;
                }
            }
            $contested += array_intersect_key($paint[0], $paint[1]);
            // An animation on the figure would run there without the values it starts from.
            if ( array() !== array_filter(array_keys($paint[0] + $inline), static fn (string $property): bool => str_contains($property, 'animation')) ) {
                return $this->passContestedImagePaint = array();
            }
            // A wrapper around just this image can become the figure itself, and its rules with it.
            $wrapper = $image->parentNode;
            if ( $wrapper instanceof DOMElement && ( 'picture' === strtolower($wrapper->tagName) || 1 === SourceDom::childElementCount($wrapper) ) ) {
                $fixed += array_merge(array(), ...array_column($stated($wrapper), 1));
            }
        }

        return $this->passContestedImagePaint = array_fill_keys(array_keys(array_diff_key($contested, $fixed)), true);
    }

    /** Paint that applies to the figure and its leaf separately, so the two never override each other. */
    private static function isImagePaint(string $property): bool
    {
        return 'visibility' === $property || str_contains($property, 'animation') || EngineSupportCss::isBoxlessFigureRelayedPaint($property);
    }

    /**
     * A projected image arm at the weight of the selector it stands in for.
     *
     * @param array<string, mixed> $parsed
     */
    private function authoredWeightLeaf(string $leaf, array $parsed, AuthorStylesheetProjectionContext $context): string
    {
        return ':where(' . trim($leaf) . ')' . $this->selectors->selectorSpecificityShims($parsed, $context, true);
    }

    /**
     * Whether every source image this rule reaches sits in a synthetic figure
     * that carries its width: the rule's image arms all moved onto the figure,
     * and an unconditional author rule that moved there too, or this rule
     * itself under its own condition, gives it a definite width. The leaf then fills that figure, so auto margins on it
     * center nothing and fixed ones land inside the figure's box. Flex and
     * grid items (a `display:contents` figure) and inline-level images (a
     * line-transparent figure) keep their margins on the leaf.
     *
     * @param array<string, string> $declarations The rule's own.
     */
    private function figureCarriesImageWidth(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): bool
    {
        $sizedHere = ! in_array(CssValueInspector::declared($declarations, 'width'), array( '', 'auto' ), true);
        $images = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $matched = array_filter($this->selectors->matchingSourceElements($selector, $parsed, $context), static fn (DOMElement $element): bool => 'img' === strtolower($element->tagName));
            if ( array() !== $matched && $this->subjectStaysOnImage($selector, $context) ) {
                return false;
            }
            array_push($images, ...array_values($matched));
        }
        if ( array() === $images ) {
            return false;
        }
        foreach ( $images as $image ) {
            $own = $this->styleResolver->authorViewport->reference($image, array( 'display', 'float' ));
            $floated = ! in_array(CssValueInspector::comparable($own['float'] ?? ''), array( '', 'none' ), true);
            if ( ( ! $floated && in_array(CssValueInspector::comparable($own['display'] ?? ''), array( '', 'inline', 'inline-block' ), true) )
                || $this->styleResolver->imageBox()->imageIsFlexOrGridItem($image) ) {
                return false;
            }
            $sized = $sizedHere;
            foreach ( $sized ? array() : $context->sourceStyles->matchingRules($image, 'static') as $rule ) {
                $width = CssValueInspector::declared($rule['declarations'] ?? array(), 'width');
                if ( ! in_array($width, array( '', 'auto' ), true) && ! $this->subjectStaysOnImage((string) ($rule['selector'] ?? ''), $context) ) {
                    $sized = true;
                    break;
                }
            }
            if ( ! $sized ) {
                return false;
            }
        }

        return true;
    }

    private function rewriteSelectorPrelude(string $prelude, AuthorStylesheetProjectionContext $context, bool $controlWrapper = false, bool $subjectArms = false, bool $semanticSubjectArms = false): string
    {
        $projected = $this->selectors->rewriteSelectorPreludeOnce($prelude, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
        if ( ! $context->selectorProjections->hasAttributeStateProjectionConditions() ) {
            return $projected;
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $projected;
        }
        $variants = array();
        foreach ( $selectors as $selector ) {
            if ( array() === $context->selectorProjections->attributeStateProjectionConditions(trim($selector)) ) {
                continue;
            }
            $own = 1 === count($selectors) ? $projected : $this->selectors->rewriteSelectorPreludeOnce($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
            array_push($variants, ...$this->attributeStateVariants($selector, $own, $context));
        }
        if ( array() === $variants ) {
            return $projected;
        }
        return ( '' === trim($projected) ? '' : $projected . ',' ) . implode(',', array_values(array_unique($variants)));
    }

    /**
     * Derive the class form from each arm after structural projection, so it
     * retains the same guards and follows any compound moved into a block.
     *
     * @return list<string>
     */
    private function attributeStateVariants(string $selector, string $projected, AuthorStylesheetProjectionContext $context): array
    {
        $conditions = $context->selectorProjections->attributeStateProjectionConditions(trim($selector));
        if ( array() === $conditions ) {
            return array();
        }
        $variants = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($projected) ?? array() as $arm ) {
            $variant = str_replace(array_keys($conditions), array_map(static fn (string $marker): string => '.' . $marker, array_values($conditions)), $arm);
            if ( $variant !== $arm ) {
                $variants[] = trim($variant);
            }
        }
        return $variants;
    }

    /**
     * Re-state document-root presentation onto the editor canvas.
     *
     * Body-subject rules receive the canvas scope: the editor establishes an
     * explicit canvas presentation context, so authored body declarations
     * must target that body directly to keep speaking there. Rules whose
     * subject is the document root itself (`html`, `:root`) reach the canvas
     * through a restatement, because the editor iframe's root does not carry
     * the source identity until the canvas runtime reconciles it. That
     * restatement never speaks over a body-level style: inherited
     * presentation restates inside `:where()` plus one type shim, weighing
     * (0,0,1), so it stays the inherited default that any body rule — the
     * source's own body rule or theme.json body typography — outranks, yet
     * beats editor-only zero-weight plugin body defaults, while root-owned
     * custom properties are tokens no body-level style competes with and
     * carry on the canvas-body carrier the reconciled canvas root
     * satisfies.
     */
    private function editorDocumentRootRule(string $prelude, string $body, AuthorStylesheetProjectionContext $context): string
    {
        // A license comment ahead of the source rule stays with that rule;
        // the restatement must not ship it again inside its selectors.
        $selectors = CssStylesheetTransformer::splitSelectorList(trim(CssSyntaxScanner::withoutComments($prelude)));
        $bodySelectors = $rootSelectors = array();
        $root = $context->authorStyles->sourceBody()->ownerDocument?->documentElement;
        foreach ($selectors ?? array() as $selector) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if (!($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null)) continue;
            if (1 === count($parsed['compounds'] ?? array()) && (
                'body' === strtolower((string) ($parsed['compounds'][0]['type'] ?? ''))
                || CssSelectorMatcher::matches($context->authorStyles->sourceBody(), $parsed)['matches']
            )) {
                // Keep the authored predicate and specificity. All body subject
                // rules receive the same editor-only scope, rather than letting
                // a lifted bare body reset beat a later body.class declaration.
                $sourceSelector = $this->selectors->projectSourceClassSelector($selector, $context);
                $sourceParsed = $context->sourceStyles->parsedSelector($sourceSelector);
                $end = (int) $sourceParsed['rightmost_rewrite_end'];
                $bodySelectors[] = ':root ' . substr($sourceSelector, 0, $end) . '.editor-styles-wrapper' . substr($sourceSelector, $end);
            } elseif ($root instanceof DOMElement && CssSelectorMatcher::matches($root, $parsed)['matches']) {
                $rootSelectors[] = $this->selectors->projectSourceClassSelector($selector, $context);
            }
        }
        $bodySelectors = array_values(array_unique($bodySelectors));
        $rootSelectors = array_values(array_unique($rootSelectors));

        // Gutenberg establishes an explicit canvas presentation context, so
        // document-level body inheritance cannot otherwise win in the editor.
        $inheritedProperties = array(
            'color', 'direction', 'hyphens', 'letter-spacing', 'line-height',
            'tab-size', 'text-align', 'text-indent', 'text-shadow', 'text-transform',
            'visibility', 'white-space', 'word-spacing', 'writing-mode',
        );
        // Restate the declarations as authored: a `font` shorthand stays one,
        // so the restatement binds to presets exactly as the front-end rule
        // it mirrors does, and keeps the same font stack.
        $declarations = array_filter(
            SourceDeclarations::verbatim($body),
            static fn (string $name): bool => str_starts_with($name, '--')
                || 'font' === $name
                || str_starts_with($name, 'font-')
                || in_array($name, $inheritedProperties, true),
            ARRAY_FILTER_USE_KEY
        );
        if (array() === $declarations) {
            return '';
        }

        $css = array() === $bodySelectors ? '' : implode(',', $bodySelectors) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations) . '}';
        if (array() === $rootSelectors) {
            return $css;
        }

        // The root restatement carries disjoint declarations on two arms.
        // Presentation restates inside :where() plus one type shim, weighing
        // (0,0,1): it acts as the inherited default and every body-level rule
        // — theme.json body typography or the source's own body rule —
        // outranks it, exactly as it does on the frontend where the
        // declaration stays on the root. The type weight is the element
        // default the frontend body inherits over: a plugin's editor-only
        // zero-weight body default (Jetpack ships :where(body){font-family:
        // -apple-system…} into the canvas) is not on the frontend and must
        // not replace the source root's inherited font in the editor.
        // Custom properties are route-scoped tokens rather than presentation,
        // so they carry on the canvas-body carrier without any body-level
        // style to outrank.
        $tokens = array_filter(
            $declarations,
            static fn (string $name): bool => str_starts_with($name, '--'),
            ARRAY_FILTER_USE_KEY
        );
        $default = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array_diff_key($declarations, $tokens));
        $carrier = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($tokens);
        $carrierSelectors = implode(',', $rootSelectors);
        $defaultSelectors = implode(',', array_map(
            static fn (string $selector): string => $selector . ' .editor-styles-wrapper',
            $rootSelectors
        ));
        return $css
            . ('' === $default ? '' : ':where(' . $defaultSelectors . '):not(' . $context->authorStyles->specificityShim() . '){' . $default . '}')
            . ('' === $carrier ? '' : ':where(' . $carrierSelectors . ') .editor-styles-wrapper{' . $carrier . '}');
    }

    /** @param array<string, mixed> $parsed */
    private function sourceAttributeMarker(string $selector, array $parsed, DOMElement $element, AuthorStylesheetProjectionContext $context): string
    {
        $rightmost = CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array());
        if ( null !== $parsed['pseudo_state_suffix_span']
            || ! CssSelectorCompoundInspector::containsDataAttribute($rightmost)
            || CssSelectorCompoundInspector::hasLiveAttributePredicate($rightmost)
            || null === CssSelectorCompoundInspector::markerClassConditions($rightmost)
        ) {
            return '';
        }
        return $context->selectorProjections->attributeMarker($context->pathOf($element), $selector);
    }

    /** @param array<string, string> $declarations */
    private function projectAuthorImageSelectorPrelude(string $prelude, AuthorStylesheetProjectionContext $context, string $tagName = 'img', array $declarations = array(), bool $flexBox = false): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $projected = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            $imageMatches = array_values(array_filter($matches, fn (DOMElement $element): bool =>
                $tagName === strtolower($element->tagName)
                && '' === ($context->selectorProjections->imageFigure($context->pathOf($element))['leafMarker'] ?? '')
                && ('svg' !== $tagName
                    || ($flexBox && $this->styleResolver->imageBox()->imageIsFlexOrGridItem($element))
                    || $this->isProjectableFillSvg($element, $declarations)
                    || (! $flexBox
                        && ! $context->selectorProjections->isSupersededControlPath($context->pathOf($element))
                        && array() !== $this->imageApplicableSvgDeclarations($declarations)))
            ));
            if ( array() === $imageMatches ) {
                continue;
            }
            if ( AuthorSelectorSemanticPreparer::isRootChildSelector($parsed) ) {
                foreach ( $imageMatches as $element ) {
                    $marker = $context->selectorProjections->rootChildMarker($context->pathOf($element));
                    if ( '' !== $marker ) {
                        $projected[] = NativeImageLeafPresentation::selectors($this->selectors->projectSemanticLeafSelector($selector, $parsed, $marker, $context) . '.wp-block-image');
                    }
                }
                continue;
            }
            // Only the existing fill/flex paths need a synthetic wrapper box.
            // Ordinary SVG presentation belongs on the replaced image itself.
            if ( 'svg' === $tagName && ($flexBox || $this->isProjectableFillSvg($imageMatches[0], $declarations)) ) {
                $this->pushScopedImageArm($projected, $selector, $this->selectors->projectImageSelector($selector, $parsed, $context, true), $context);
            }
            $mediaTextImages = array_values(array_filter(
                $imageMatches,
                fn (DOMElement $element): bool => $tagName === 'img'
                    && $this->isMediaTextImage($element)
                    && '' !== $this->mediaTextImageMarkerForElement($element, $context)
            ));
            foreach ( $mediaTextImages as $element ) {
                $projected[] = $this->selectors->projectImageSelector(
                    $selector,
                    $parsed,
                    $context,
                    false,
                    true,
                    $this->mediaTextImageMarkerForElement($element, $context)
                );
            }
            $ordinaryImages = array_values(array_filter(
                $imageMatches,
                fn (DOMElement $element): bool => ! in_array($element, $mediaTextImages, true)
            ));
            $hasUnmarkedImage = false;
            foreach ( $ordinaryImages as $element ) {
                $marker = $context->selectorProjections->imageWrapperMarker($context->pathOf($element));
                if ( '' === $marker ) {
                    // The image's figure stands in for the paragraph or heading
                    // that held it, so ancestry naming that element ends at the
                    // figure: reach the leaf through the figure's marker.
                    $marker = $context->selectorProjections->unwrappedImageCarrierMarker($context->pathOf($element));
                }
                if ( '' === $marker ) {
                    // A static data predicate is not carried to the native image;
                    // its attribute marker moves to the figure, so reach the leaf
                    // through that marker, as the figure's own box rule does.
                    $marker = $this->sourceAttributeMarker($selector, $parsed, $element, $context);
                }
                $conditions = CssSelectorCompoundInspector::markerClassConditions(CssSelectorCompoundInspector::rightmost($parsed['compounds']));
                if ( '' === $marker || null === $conditions ) {
                    $hasUnmarkedImage = true;
                    continue;
                }
                // The source link's ID now belongs to the native figure. A
                // descendant selector cannot retain that former ancestry.
                $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
                $projected[] = NativeImageLeafPresentation::selectors(':where(.' . $marker . $conditions . ').wp-block-image', $this->selectors->selectorSpecificityShims($parsed, $context) . $suffix);
            }
            if ( $hasUnmarkedImage ) {
                $arm = $this->selectors->projectImageSelector($selector, $parsed, $context);
                $this->pushScopedImageArm($projected, $selector, $arm, $context);
                foreach ( $this->attributeStateVariants($selector, $arm, $context) as $variant ) {
                    $this->pushScopedImageArm($projected, $selector, $variant, $context);
                }
            }
        }
        return implode(',', array_values(array_unique($projected)));
    }

    /**
     * Emits a projected image-rule arm only when every core block class it
     * names is reached through an importer-emitted class as well. An arm that
     * would stand on the bare core class is dropped and recorded instead of
     * leaking onto blocks a host adds to the served page later. Ordinary
     * image arms carry a zero-specificity factory scope, not a semantic marker.
     *
     * @param list<string> $projected
     */
    private function pushScopedImageArm(array &$projected, string $authoredSelector, string $arm, AuthorStylesheetProjectionContext $context): void
    {
        if ( '' === $arm ) {
            return;
        }
        if ( ! (new CoreSelectorScoping())->selectorIsScoped($arm) ) {
            $context->evidence->recordUnscopedCoreSelectorDrop($authoredSelector, 'no_importer_class_for_core_image_projection');
            return;
        }
        $projected[] = $arm;
    }

    private function projectMediaTextImagePrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }

        $projected = array();
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            $matches = $parsed['supported']
                ? $this->selectors->matchingSourceElements($selector, $parsed, $context)
                : $this->matchingSimpleClassImages($selector, $context);
            if ( array() === $matches || count(array_filter($matches, fn (DOMElement $element): bool => $this->isMediaTextImage($element))) !== count($matches) ) {
                continue;
            }
            foreach ( $matches as $element ) {
                $marker = $this->mediaTextImageMarkerForElement($element, $context);
                if ( '' === $marker ) {
                    continue;
                }
                $projected[] = $parsed['supported']
                    ? $this->selectors->projectImageSelector($selector, $parsed, $context, false, true, $marker)
                    : NativeImageLeafPresentation::selectors(':where(.' . $marker . ') .wp-block-media-text__media');
            }
        }

        return implode(',', array_values(array_unique($projected)));
    }

    /** @return array<int, DOMElement> */
    private function matchingSimpleClassImages(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        if ( 1 !== preg_match('/^\.([A-Za-z0-9_-]+\[[^\]]+\])$/', trim($selector), $match) ) {
            return array();
        }
        $matches = array();
        foreach ( $context->authorStyles->sourceBody()->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement && SourceDom::hasClass($image, $match[1]) ) {
                $matches[] = $image;
            }
        }
        return $matches;
    }

    private function isMediaTextImage(DOMElement $element): bool
    {
        if ( 'img' !== strtolower($element->tagName) ) {
            return false;
        }
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $declarations = SourceDeclarations::parse($this->styleResolver->mediaTextPresentation()->mediaTextPresentationStyle($parent));
            if ( in_array(CssValueInspector::declared($declarations, 'display'), array( 'flex', 'grid' ), true)
                && $this->hasMediaTextBranches($parent, $element) ) {
                return true;
            }
            if ( 'body' === strtolower($parent->tagName) ) {
                break;
            }
        }
        return false;
    }

    private function mediaTextImageMarkerForElement(DOMElement $element, AuthorStylesheetProjectionContext $context): string
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $marker = $context->selectorProjections->mediaTextImageMarker($context->pathOf($node));
            if ( '' !== $marker ) {
                return $marker;
            }
        }

        return '';
    }

    private function hasMediaTextBranches(DOMElement $container, DOMElement $image): bool
    {
        $hasImageBranch = false;
        $hasTextBranch = false;
        $branchCount = 0;
        foreach ( $container->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            ++$branchCount;
            $containsImage = $child === $image || in_array($image, iterator_to_array($child->getElementsByTagName('img')), true);
            $hasImageBranch = $hasImageBranch || $containsImage;
            $hasTextBranch = $hasTextBranch || ( ! $containsImage && '' !== trim($child->textContent ?? '') );
        }
        return $branchCount >= 2 && $hasImageBranch && $hasTextBranch;
    }

    /**
     * An inline SVG alone between blocks becomes an image in a synthetic
     * paragraph, where the figure arms of an `svg` rule never match. Its
     * margins, padding and border still size the line box (an icon's
     * margin-bottom above a heading), and its placement and paint still
     * apply. Display and the media box stay with the inline-geometry carrier.
     *
     * @param array<string, string> $declarations
     */
    private function syntheticSvgParagraphImageRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        if ( ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS) ) {
            return '';
        }
        $leaf = array_filter(
            $this->imageApplicableSvgDeclarations($declarations),
            static fn (string $property): bool => ! in_array($property, array(
                'display', 'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'aspect-ratio',
                'object-fit', 'object-position', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis',
                'align-self', 'justify-self', 'place-self', 'order',
            ), true),
            ARRAY_FILTER_USE_KEY
        );
        if ( array() === $leaf ) {
            return '';
        }
        $arms = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || array() === $this->selectors->matchingSourceElements($selector, $parsed, $context) ) {
                continue;
            }
            $arm = $this->selectors->projectSyntheticSvgParagraphImageSelector($selector, $parsed);
            if ( '' !== $arm ) {
                $arms[] = $arm;
            }
        }

        return array() === $arms ? '' : implode(',', $arms) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($leaf) . '}';
    }

    /**
     * Only the outer replaced box survives SVG materialization. Paint such as
     * fill/stroke still belongs to the asset, not the generated image.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function imageApplicableSvgDeclarations(array $declarations): array
    {
        return array_filter($declarations, static fn (string $property): bool =>
            NativeImageLeafPresentation::isBoxProperty($property)
            || NativeImageLeafPresentation::isPlacementProperty($property)
            || in_array($property, array('display', 'filter', 'opacity', 'object-fit', 'object-position', 'visibility'), true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * A class-like subject of an SVG materialized as a standalone image moves
     * to the synthetic figure, while the SVG image rule replays the same
     * replaced-box declarations on the image leaf. Box, placement, opacity and
     * filter declarations then apply twice (doubled margins and borders,
     * compounded fades). The leaf owns them, as it owns an `<img>`'s
     * placement: keep them off the synthetic figure, and on every other box
     * the rule matches. Fill and flex/grid SVGs have their own wrapper
     * projection. When a size rule is shared by a layout item and a flow SVG,
     * keep that size off the flow figure only. Rules that also reach a bare
     * `<img>` keep their existing figure projection.
     *
     * @param array<string, string> $declarations
     * @return array{body: string, owned: array<string, string>, rules: string}
     */
    private function svgImageLeafOwnership(string $prelude, string $body, array $declarations, string $svgImagePrelude, AuthorStylesheetProjectionContext $context): array
    {
        $unchanged = array( 'body' => $body, 'owned' => array(), 'rules' => '' );
        if ( '' === $svgImagePrelude ) {
            return $unchanged;
        }
        $owned = array_diff_key(
            $this->imageApplicableSvgDeclarations($declarations),
            array_flip(array( 'display', 'object-fit', 'object-position', 'visibility' ))
        );
        if ( array() === $owned ) {
            return $unchanged;
        }
        $moves = false;
        $hasFlowSvg = false;
        $hasLayoutItem = false;
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                return $unchanged;
            }
            // A root-child subject is projected onto the figure's marker.
            $moves = $moves || ! $this->subjectStaysOnImage($selector, $context) || AuthorSelectorSemanticPreparer::isRootChildSelector($parsed);
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $tagName = strtolower($element->tagName);
                if ( 'img' === $tagName || ( 'svg' === $tagName && $this->isProjectableFillSvg($element, $declarations) ) ) {
                    return $unchanged;
                }
                if ( 'svg' !== $tagName ) {
                    continue;
                }
                if ( $this->styleResolver->imageBox()->imageIsFlexOrGridItem($element) ) {
                    $hasLayoutItem = true;
                } else {
                    $hasFlowSvg = true;
                }
            }
        }
        if ( ! $moves || ( $hasLayoutItem && ! $hasFlowSvg ) ) {
            return $unchanged;
        }
        if ( $hasLayoutItem ) {
            // A shared sizing rule can match both a flex/grid SVG item and a
            // normal-flow icon. Keep the size off the latter's figure so the
            // image leaf has room to resolve its own horizontal auto margins.
            $owned = array_intersect_key($owned, array_flip(array( 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height' )));
            if ( array() === $owned ) {
                return $unchanged;
            }
        }
        // Margins keep their own projection; the caller guards it the same way.
        $guarded = array_filter($owned, static fn (string $property): bool => 'margin' !== $property && ! str_starts_with($property, 'margin-'), ARRAY_FILTER_USE_KEY);
        $retained = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array(';')) as $declaration ) {
            $property = strtolower(trim((string) strtok($declaration, ':')));
            if ( ! isset($guarded[$property]) ) {
                $retained[] = $declaration;
            }
        }
        $figureGuard = ':not(:where(.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS
            . ( $hasLayoutItem ? ':not(.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . ')' : '' ) . '))';
        $original = array_map(static fn (string $selector): string => self::canMatchSyntheticImageFigure($selector)
            ? rtrim($selector) . $figureGuard
            : rtrim($selector), CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($prelude, $context, false, false, true)) ?? array());
        if ( array() === $original ) {
            return $unchanged;
        }

        $rules = '';
        if ( array() !== $guarded ) {
            $css = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($guarded);
            // A button the same rule sizes is never the figure. Its height can
            // belong on the button's wrapper, so it takes the usual projection.
            $controls = $this->buttonDeclarationRouting->buttonSizeSubjects($prelude, $context);
            if ( array() !== $controls ) {
                $original = array_filter(array( $this->withoutButtonPresentationProjectionSelectors(implode(',', $original), implode(',', array_map(
                    static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($context->pathOf($element)) . ')',
                    $controls
                ))) ));
                $rules = $this->rewriteStyleRule($prelude, $css, $context, false, $controls);
            }
            $rules = ( array() === $original ? '' : implode(',', $original) . '{' . $css . '}' ) . $rules;
        }

        return array(
            'body' => implode(';', $retained),
            'owned' => $owned,
            'rules' => $rules,
        );
    }

    /** @param array<string, string> $declarations */
    private function isExplicitParentFillSvg(DOMElement $element, array $declarations): bool
    {
        if ( '' === $this->explicitObjectFit($declarations)
            || '100%' !== trim((string) ($declarations['width'] ?? ''))
            || '100%' !== trim((string) ($declarations['height'] ?? ''))
        ) {
            return false;
        }
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $parentStyle = $this->styleResolver->structuralPresentationDeclarations($parent);
        if ( ! in_array(strtolower(trim((string) ($parentStyle['position'] ?? ''))), array( 'absolute', 'fixed' ), true) ) {
            return false;
        }
        return isset($parentStyle['inset']) && '' !== trim((string) $parentStyle['inset']);
    }

    /** @param array<string, string> $declarations */
    private function isProjectableFillSvg(DOMElement $element, array $declarations): bool
    {
        if ( $this->isExplicitParentFillSvg($element, $declarations) ) {
            return true;
        }
        if ( ! $this->svgFillDimension($element, $declarations, 'width') || ! $this->svgFillDimension($element, $declarations, 'height') ) {
            return false;
        }

        $preserveAspectRatio = trim($element->getAttribute('preserveaspectratio'));
        return 'none' === strtolower($preserveAspectRatio)
            || (bool) preg_match('/(?:^|\s)(?:defer\s+)?x(?:min|mid|max)y(?:min|mid|max)\s+slice(?:\s|$)/i', $preserveAspectRatio);
    }

    /** @param array<string, string> $declarations */
    private function svgFillDimension(DOMElement $element, array $declarations, string $dimension): bool
    {
        return '100%' === trim($this->styleResolver->customProperties->resolve((string) ($declarations[$dimension] ?? ''), $element));
    }

    /** @param array<string, string> $declarations */
    private function explicitObjectFit(array $declarations): string
    {
        $objectFit = strtolower(trim((string) ($declarations['object-fit'] ?? '')));
        return in_array($objectFit, array( 'contain', 'cover', 'fill', 'none', 'scale-down' ), true) ? $objectFit : '';
    }

    /**
     * A source flex/grid-item image keeps its core/image figure in the DOM but
     * with `display:contents` (see EngineSupportCss), so an author class on
     * that figure sizes no box. The generic bridge's `width:100%;height:100%`
     * then resolves against the flex container instead of the author's box.
     * Restate the author's own item-box declarations on the image itself, at
     * this rule's position and under its conditions, so a media-conditioned
     * size still takes over exactly where it did in the source (#2973).
     * The figure is equally box-less when the image's link was the item, so
     * that image's own box comes back the same way. Neither figure can own
     * positioning: an absolutely positioned image that fills a padding-bottom
     * frame only resolves its height against that frame while positioned.
     *
     * @param array<string, string> $declarations
     */
    private function flexItemImageBoxRule(string $prelude, string $imagePrelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        if ( '' === $imagePrelude
            || ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS) ) {
            return '';
        }
        $imageItem = $this->selectsFlexItemImage($prelude, $context);
        if ( ! $imageItem && ! $this->selectsFlexItemLinkImage($prelude, $context) ) {
            return '';
        }
        $box = array();
        $minimum = array();
        foreach ( $declarations as $property => $declaration ) {
            if ( ! NativeImageLeafPresentation::isBoxProperty($property) && ! NativeImageLeafPresentation::isPositioningProperty($property) ) {
                continue;
            }
            $value = trim($declaration);
            if ( '' !== $value && 1 !== preg_match('~[{}<>;]|/\*~', $value) ) {
                $box[] = $property . ':' . $value;
                if ( $imageItem && in_array($property, array( 'min-width', 'min-height' ), true) ) {
                    $minimum[] = $property . ':' . $value;
                }
            }
        }
        if ( array() === $box ) {
            return '';
        }
        // A listing card's image becomes core/post-featured-image, whose
        // figure keeps the same classes but not `.wp-block-image`.
        $selectors = array();
        $linkSelectors = array();
        foreach ( CssValueSplitter::splitTopLevel($imagePrelude, array(',')) as $selector ) {
            foreach ( array( '.wp-block-image', '.wp-block-post-featured-image' ) as $figureClass ) {
                $selectors[] = $itemSelector = str_replace('.wp-block-image', $figureClass . ':where(.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . ')', $selector);
                if ( 1 === preg_match('/^(.*>\s*a)\s*>\s*img$/s', trim($itemSelector), $link) ) {
                    $linkSelectors[] = $link[1];
                }
            }
        }
        $rule = implode(',', $selectors) . '{' . implode(';', $box) . '}';
        // The block editor gives the figure a box to select, so a rule that
        // reaches the figure too would space the item twice there. The figure is
        // the item in the canvas; keep the margin on it alone.
        $margins = array_filter($declarations, static fn (string $property): bool => str_starts_with($property, 'margin'), ARRAY_FILTER_USE_KEY);
        if ( array() !== $margins ) {
            $leaves = array_filter($selectors, static fn (string $selector): bool => 1 === preg_match('/>\s*img(?![\w-])[^>]*$/', (string) preg_replace('/\((?:[^()]++|(?R))*\)/', '', $selector)));
            if ( array() !== $leaves && count($leaves) < count($selectors) ) {
                $important = str_contains(strtolower(implode(' ', $margins)), '!important') ? '!important' : '';
                $rule .= implode(',', array_map(static fn (string $selector): string => trim($selector) . ':where(.editor-styles-wrapper *)', $leaves)) . '{margin:0' . $important . '}';
            }
        }
        // A linked image's anchor, not the image, is the flex/grid item once
        // the figure is display:contents. Its automatic minimum size comes from
        // the image's natural size, so a `min-height:0` the author set to let
        // the item shrink into its track would stop working (#5286). Carry the
        // item's minimum size to the box that is now the item.
        if ( array() !== $minimum && array() !== $linkSelectors ) {
            $rule .= implode(',', $linkSelectors) . '{' . implode(';', $minimum) . '}';
        }

        return $rule;
    }

    /**
     * A flex/grid-item image's figure is box-less (see EngineSupportCss) and
     * the leaf carries the item box. An authored display on the same class
     * outranks that default and gives the figure a box, so a margin or width
     * applies once on the figure and again on the leaf. Restate the box-less
     * display right after the author's, at the same weight and conditions. A
     * value that hides the image, or may hide it through a variable, stays.
     *
     * @param array<string, string> $declarations
     */
    private function flexItemFigureDisplayRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $display = CssValueInspector::comparable($declarations['display'] ?? '');
        if ( in_array($display, array( '', 'none', 'contents' ), true) || str_contains($display, 'var(')
            || ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS)
            || ( ! $this->selectsFlexItemImage($prelude, $context) && ! $this->selectsFlexItemLinkImage($prelude, $context) ) ) {
            return '';
        }
        $figures = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPrelude($prelude, $context, false, false, true)) ?? array() as $selector ) {
            if ( self::canMatchSyntheticImageFigure($selector) ) {
                $figures[] = rtrim($selector) . ':where(.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . ')';
            }
        }
        $important = str_contains(strtolower($declarations['display']), '!important') ? '!important' : '';

        return array() === $figures ? '' : implode(',', $figures) . '{display:contents' . $important . '}';
    }

    private function selectsFlexItemLinkImage(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $link = $element->parentNode;
                if ( 'img' === strtolower($element->tagName) && $link instanceof DOMElement && 'a' === strtolower($link->tagName)
                    && $this->styleResolver->imageBox()->imageIsFlexOrGridItem($link) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function selectsFlexItemImage(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                if ( in_array(strtolower($element->tagName), array( 'img', 'svg' ), true) && $this->styleResolver->imageBox()->imageIsFlexOrGridItem($element) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `display:inherit` reads the parent, and on a leaf that parent is now the
     * box-less figure: `contents` on an image paints nothing. Name the display
     * the source parent has, when every image this rule reaches agrees on it.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function withSourceParentDisplay(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): array
    {
        if ( 'inherit' !== CssValueInspector::comparable($declarations['display'] ?? '') ) {
            return $declarations;
        }
        $displays = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            foreach ( $parsed['supported'] ? $this->selectors->matchingSourceElements($selector, $parsed, $context) : array() as $element ) {
                $parent = $element->parentNode;
                if ( 'img' === strtolower($element->tagName) && $parent instanceof DOMElement ) {
                    $authored = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($parent, array( 'display' ))['display'] ?? array();
                    $displays[] = array() === $authored ? array( $this->styleResolver->defaultTagDisplay($parent) ) : $authored;
                }
            }
        }
        $displays = array_values(array_unique(array_map(CssValueInspector::comparable(...), array_merge(...$displays))));
        if ( 1 !== count($displays) || in_array($displays[0], array( 'inherit', 'contents', 'none' ), true) ) {
            return $declarations;
        }
        $important = 1 === preg_match('/!\s*important\s*$/i', $declarations['display']);

        return array( 'display' => $displays[0] . ( $important ? '!important' : '' ) ) + $declarations;
    }

    /**
     * An image that sat on its source parent's line (the paragraph it
     * unwrapped from, or the inline wrapper its figure is transparent in)
     * stays on that line, so its margins and the strut keep sizing the same
     * box. Override the bridge's block display at the bridge's position; the
     * line alignment is the rule's own, or whatever earlier rule set it.
     *
     * @param array<string, string> $declarations
     */
    private function lineImageFigureRule(string $imagePrelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $figures = array_filter(
            array( SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::INLINE_IMAGE_LEAF_CLASS ),
            static fn (string $class): bool => $context->emits($class)
        );
        if ( array() === $figures ) {
            return '';
        }

        // The inline default belongs to the figure's own support rule; restate
        // only what this rule declares, so it cannot undo another rule's.
        $line = array_intersect_key($declarations, array( 'display' => true, 'vertical-align' => true ));
        $rule = array() === $line ? '' : str_replace('.wp-block-image', '.wp-block-image:where(.' . implode(',.', $figures) . ')', $imagePrelude)
            . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($line) . '}';
        // The inline synthetic figure is display:contents, so class-owned
        // dimensions cannot size it. Keep the replaced box on the image,
        // after the generic 100% bridge and at the author's cascade position
        // (including responsive conditions). A transparent figure cannot own
        // positioning either: replay only authored offsets on its leaf, rather
        // than making every inline image inherit the figure's placement.
        // A strut figure is equally box-less but owns no source positioning,
        // so its leaf takes only the replaced box.
        foreach ( array(
            SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS => true,
            SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS => false,
        ) as $figure => $ownsPositioning ) {
            if ( ! in_array($figure, $figures, true) ) {
                continue;
            }
            $box = array_filter($declarations, static fn (string $property): bool =>
                ( NativeImageLeafPresentation::isBoxProperty($property)
                && ! NativeImageLeafPresentation::isPlacementProperty($property) )
                || ( $ownsPositioning && NativeImageLeafPresentation::isPositioningProperty($property) ), ARRAY_FILTER_USE_KEY);
            if ( array() !== $box ) {
                $rule .= str_replace('.wp-block-image', '.wp-block-image:where(.' . $figure . ')', $imagePrelude)
                    . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($box) . '}';
            }
        }

        return $rule . $this->linkedBoxlessImagePaintRule($imagePrelude, $declarations, $context);
    }

    /**
     * A box-less figure relays its paint to its image by inheritance
     * ({@see EngineSupportCss::boxlessImageFigurePaintRelay()}). A link
     * between the two interrupts that, and a link relaying the paint would
     * apply it a second time, so replay the rule's own paint on the linked
     * image wherever the figure has no box.
     *
     * @param array<string, string> $declarations
     */
    private function linkedBoxlessImagePaintRule(string $imagePrelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $paint = array_filter($declarations, EngineSupportCss::isBoxlessFigureRelayedPaint(...), ARRAY_FILTER_USE_KEY);
        if ( array() === $paint || ! $context->emits('blocks-engine-linked-image-figure') ) {
            return '';
        }
        $linked = array_filter(CssValueSplitter::splitTopLevel($imagePrelude, array(',')), static fn (string $arm): bool => 1 === preg_match('/>\s*a\s*>\s*img\b/', $arm));
        $figures = array_map(
            static fn (string $figure): string => EngineSupportCss::boxlessImageFigure($figure, $context->emits('authored-carousel'), $context->emits('wp-block-gallery')),
            array_filter(
                array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
                static fn (string $class): bool => $context->emits($class)
            )
        );
        if ( array() === $linked || array() === $figures ) {
            return '';
        }

        return str_replace('.wp-block-image', '.wp-block-image:where(' . implode(',', $figures) . ')', implode(',', $linked))
            . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($paint) . '}';
    }

    /**
     * The bridge lets the native image follow the figure that now carries the
     * source rule. A selector whose subject is a bare `img` has nothing that
     * moves to the figure, so the source rule still paints the image itself:
     * inheriting the figure's corners there would replace the image's own
     * radius at the same specificity, later in the cascade. A universal
     * subject (`*`) matches the image the same way, as does a bare `svg`
     * subject for the image an inline SVG is materialized into.
     *
     * @param array<string, string> $declarations
     */
    private function imageProjectionBridgeRule(string $prelude, string $imagePrelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
        $moved = array_values(array_filter($selectors, fn (string $selector): bool => ! $this->subjectStaysOnImage($selector, $context)));
        // A percentage on the moved figure already sized the source box.
        // Inheriting that percentage on its child applies it a second time.
        // Bare img/universal subjects still size the leaf directly and must
        // not receive this reset.
        $fill = array();
        foreach ( array('width', 'height') as $property ) {
            if ( 1 === preg_match('/^\d*\.?\d+%$/', CssValueInspector::declared($declarations, $property)) ) {
                $fill[] = $property . ':100%' . (str_contains($declarations[$property], '!important') ? '!important' : '');
            }
        }
        $fillBody = array() === $fill ? '' : ';' . implode(';', $fill);
        if ( count($moved) === count($selectors) ) {
            $boxlessFill = $this->boxlessFigureFillRule($imagePrelude, $declarations, $context);
            $rule = $boxlessFill . $imagePrelude . '{' . $this->imageProjectionBridgeDeclarations($declarations, true, true, true, '' === $boxlessFill) . '}';
            // The bridge restates the ratio on the replaced image, where the
            // source declared it. Left on the auto-height figure as well, it
            // would size that box itself and ignore a definite image height
            // from another rule (`.grid img{height:260px}` beside `.photo
            // {aspect-ratio:1}` squares the figure, not the image).
            // A figure lowered from a ratio frame around an out-of-flow image
            // is the ratio box itself: the image cannot take the ratio over.
            // Only an arm whose subject classes a framed figure carries can
            // reach one; every other arm keeps its plain reset.
            if ( isset($declarations['aspect-ratio']) ) {
                $frameFigures = $this->ratioFrameFigureClassLists($context->emittedMarkup);
                // An `img` arm ends in the guard that leaves materialized SVGs
                // out. The figure states the same through what it holds.
                $guard = $this->selectors->sourceImageTypeGuard($context);
                $figureGuard = $this->selectors->sourceImageTypeGuard($context, true);
                $figurePrelude = implode(',', array_unique(array_map(
                    function (string $arm) use ($frameFigures, $guard, $figureGuard): string {
                        $guarded = '' !== $guard && str_ends_with(rtrim($arm), $guard);
                        $image = $guarded ? substr(rtrim($arm), 0, -strlen($guard)) : $arm;
                        $figure = preg_replace('/\s*>\s*(?:a\s*>\s*)?img\s*$/i', '', $image) . ($guarded ? $figureGuard : '');
                        return $this->armMayMatchRatioFrameFigure($figure, $frameFigures)
                            ? $figure . ':where(:not(.' . SourceBlockAttributeProjector::RATIO_FRAME_IMAGE_FIGURE_CLASS . '))'
                            : $figure;
                    },
                    CssValueSplitter::splitTopLevel($imagePrelude, array(','))
                )));
                $rule .= $figurePrelude . '{aspect-ratio:auto' . (str_contains($declarations['aspect-ratio'], '!important') ? '!important' : '') . '}';
            }
            return $rule;
        }
        $boxlessFill = array() === $moved ? '' : $this->boxlessFigureFillRule($imagePrelude, $declarations, $context);
        $bridge = $this->imageProjectionBridgeDeclarations($declarations, false, false, array() !== $moved, '' === $boxlessFill, false);
        $rule = $boxlessFill . ('' === $bridge ? '' : $imagePrelude . '{' . $bridge . '}');
        // An arm that reaches the leaf through its figure's marker stands in for
        // an authored selector that no longer matches (it names a heading or
        // paragraph the figure replaced), so it states the leaf's size itself.
        // A percentage would resolve against the figure instead of its parent.
        $size = array_filter(
            array_intersect_key($declarations, array_flip(array('width', 'height'))),
            static fn (string $value): bool => ! str_contains($value, '%')
        );
        $marked = array_filter(CssValueSplitter::splitTopLevel($imagePrelude, array(',')), static fn (string $arm): bool => str_starts_with(trim($arm), ':where(.') && ! str_starts_with(trim($arm), ':where(.blocks-engine-image)'));
        if ( array() !== $size && array() !== $marked ) {
            $rule .= implode(',', $marked) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($size) . '}';
        }
        $rule .= $this->adjacentImageLeafRule($selectors, $declarations, $context);
        $movedPrelude = array() === $moved ? '' : $this->projectAuthorImageSelectorPrelude(implode(',', $moved), $context);

        return '' === $movedPrelude ? $rule : $rule . $movedPrelude . '{border-radius:inherit;object-fit:inherit;object-position:inherit' . $fillBody . '}';
    }

    /**
     * `.hero > img` and `h2 + img` name the image by its place beside another
     * element. Its figure now has that place, so the authored selector matches
     * nothing: state the image's own look on the leaf inside the figure.
     *
     * @param list<string> $selectors
     * @param array<string, string> $declarations
     */
    private function adjacentImageLeafRule(array $selectors, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $look = array_filter(
            $declarations,
            static fn (string $property): bool => ! str_starts_with($property, 'margin') && ! NativeImageLeafPresentation::isPlacementProperty($property),
            ARRAY_FILTER_USE_KEY
        );
        if ( array() === $look ) {
            return '';
        }
        $arms = array();
        $weighed = array();
        $namesImage = false;
        foreach ( $selectors as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported']
                || ! in_array(end($parsed['combinators']), array( '>', '+', '~' ), true)
                || ! $this->subjectStaysOnImage($selector, $context) ) {
                continue;
            }
            $paths = array();
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $image ) {
                if ( 'img' === strtolower($image->tagName) && $image->parentNode instanceof DOMElement ) {
                    $paths['a' === strtolower($image->parentNode->tagName) ? 1 : 0] = true;
                }
            }
            if ( array() === $paths ) {
                continue;
            }
            $namesImage = $namesImage || '*' !== ($selector[(int) ($parsed['rightmost_compound_span']['start'] ?? 0)] ?? '');
            $leaves = CssValueSplitter::splitTopLevel($this->selectors->projectImageSelector($selector, $parsed, $context), array(','));
            foreach ( array_intersect_key($leaves, $paths) as $leaf ) {
                $this->pushScopedImageArm($arms, $selector, trim($leaf), $context);
                $this->pushScopedImageArm($weighed, $selector, $this->authoredWeightLeaf($leaf, $parsed, $context), $context);
            }
        }
        if ( array() === $arms ) {
            return '';
        }
        // `.scene > *` still matches the figure, which it takes out of the flow.
        // Placed a second time, the image would leave that figure empty.
        if ( ! $namesImage ) {
            $look = array_filter($look, static fn (string $property): bool => ! NativeImageLeafPresentation::isPositioningProperty($property), ARRAY_FILTER_USE_KEY);
        }
        // Size and crop outrank core's own image rules. Paint has none to
        // outrank, so it keeps the authored weight and other rules can win.
        $analyzer = $this->styleResolver->stylesheetRuleAnalyzer();
        $paint = array_filter($look, self::isImagePaint(...), ARRAY_FILTER_USE_KEY);
        $look = array_diff_key($look, $paint);

        return ( array() === $look ? '' : implode(',', $arms) . '{' . $analyzer->cssDeclarationString($look) . '}' )
            . ( array() === $paint ? '' : implode(',', $weighed) . '{' . $analyzer->cssDeclarationString($paint) . '}' );
    }

    /**
     * The bridge fills the figure that took a sized or out-of-flow source box.
     * The inline synthetic figure is `display:contents`, so it has no box to
     * fill: its image is the source box itself, and its line rule replays the
     * authored dimensions and offsets. A fill there resolves against the
     * containing block instead, stretching an absolutely positioned image
     * with an automatic height to that block's height. Fill only figures that
     * own a box; this rule precedes the bridge, so its `auto` axes still win.
     * (The strut figure is box-less too, but never carries an out-of-flow
     * image, and its leaf replays both axes of any box it does own.)
     *
     * @param array<string, string> $declarations
     */
    private function boxlessFigureFillRule(string $imagePrelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $inlineFigure = SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS;
        if ( ! $context->emits($inlineFigure) || ! self::bridgeFillsFigureBox($declarations) ) {
            return '';
        }

        return str_replace('.wp-block-image', '.wp-block-image:not(:where(.' . $inlineFigure . '))', $imagePrelude) . '{width:100%;height:100%}';
    }

    /** @param array<string, string> $declarations */
    private static function bridgeFillsFigureBox(array $declarations): bool
    {
        $position = strtolower(trim((string) ($declarations['position'] ?? '')));
        $width = strtolower(trim((string) ($declarations['width'] ?? '')));
        $height = strtolower(trim((string) ($declarations['height'] ?? '')));

        return ( ! in_array($width, array( '', 'auto' ), true) && ! in_array($height, array( '', 'auto' ), true) )
            || in_array($position, array( 'absolute', 'fixed' ), true);
    }

    private function everySubjectStaysOnImage(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();

        return array() !== $selectors && array() === array_filter($selectors, fn (string $selector): bool => ! $this->subjectStaysOnImage($selector, $context));
    }

    /**
     * The class lists of figures lowered from a ratio frame, in the emitted
     * markup.
     *
     * @return list<list<string>>
     */
    private function ratioFrameFigureClassLists(string $markup): array
    {
        static $cachedMarkup = null;
        static $lists = array();
        if ( $cachedMarkup === $markup ) {
            return $lists;
        }
        $cachedMarkup = $markup;
        $lists = array();
        if ( ! str_contains($markup, SourceBlockAttributeProjector::RATIO_FRAME_IMAGE_FIGURE_CLASS) ) {
            return $lists;
        }
        preg_match_all('/\sclass="([^"]*\b' . preg_quote(SourceBlockAttributeProjector::RATIO_FRAME_IMAGE_FIGURE_CLASS, '/') . '\b[^"]*)"/', $markup, $matches);
        foreach ( array_unique($matches[1]) as $classes ) {
            $lists[] = preg_split('/\s+/', trim(html_entity_decode($classes, ENT_QUOTES | ENT_HTML5))) ?: array();
        }

        return $lists;
    }

    /**
     * Whether a figure arm's subject compound can match a framed figure:
     * some framed figure carries every class the subject requires. An arm
     * that does not parse is assumed to match.
     *
     * @param list<list<string>> $frameFigures
     */
    private function armMayMatchRatioFrameFigure(string $arm, array $frameFigures): bool
    {
        if ( array() === $frameFigures ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse(trim($arm));
        if ( ! is_array($parsed) || ! is_array($parsed['compounds'] ?? null) ) {
            return true;
        }
        $required = CssSelectorCompoundInspector::rightmost($parsed['compounds'])['classes'] ?? array();
        foreach ( $frameFigures as $classes ) {
            if ( array() === array_diff($required, $classes) ) {
                return true;
            }
        }

        return false;
    }

    private function subjectStaysOnImage(string $selector, AuthorStylesheetProjectionContext $context): bool
    {
        $parsed = $context->sourceStyles->parsedSelector($selector);
        if ( ! $parsed['supported'] ) {
            return false;
        }
        $subject = CssSelectorCompoundInspector::rightmost($parsed['compounds']);

        // Explicit img (or materialized svg) subjects naming only positioned
        // images move to the figure too, so it can own their out-of-flow
        // source box.
        if ( 1 === preg_match('/^(img|svg)\b/i', substr($selector, (int) ($parsed['rightmost_compound_span']['start'] ?? 0)), $type) ) {
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            if ( array() !== $matches && array() === array_filter($matches, fn (DOMElement $element): bool =>
                strtolower($type[1]) !== strtolower($element->tagName)
                || ! in_array(CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($element)['position'] ?? '')), array('absolute', 'fixed'), true)) ) {
                return false;
            }
        }

        // A universal subject matches the image itself, exactly like `img`.
        return CssSelectorCompoundInspector::isBareImageSubject($subject);
    }

    /** @param array<string, string> $declarations */
    private function imageProjectionBridgeDeclarations(array $declarations, bool $inheritRadius = true, bool $fillPercentageBox = false, bool $projectDimensions = true, bool $fillFigureBox = true, bool $inheritCrop = true): string
    {
        // The bridge's block display is a default, stated once at zero weight
        // ({@see EngineSupportCss::beforeAuthorCss()}). Only a rule that sets
        // the image's display restates it: at the weight of an unrelated rule
        // it would outrank the author's own `display:none`.
        $display = CssValueInspector::declared($declarations, 'display');
        $bridge = in_array($display, array( '', 'none' ), true) ? array() : array( 'display:block' );
        $position = strtolower(trim((string) ($declarations['position'] ?? '')));
        $width = strtolower(trim((string) ($declarations['width'] ?? '')));
        $height = strtolower(trim((string) ($declarations['height'] ?? '')));
        $ownsBox = ! in_array($width, array( '', 'auto' ), true) && ! in_array($height, array( '', 'auto' ), true);
        // Stay-on-image subjects already size the leaf with the authored rule.
        // A higher-specificity bridge must not replace those axes with the
        // synthetic figure's dimensions (or its otherwise automatic height).
        // A caller that scopes the fill to boxed figures emits it separately.
        if ( $fillFigureBox && $projectDimensions && self::bridgeFillsFigureBox($declarations) ) {
            $bridge[] = 'width:100%';
            $bridge[] = 'height:100%';
        }
        // Constraints and free axes belong to the replaced image, not its
        // synthetic figure. Keep them at the source rule's cascade position
        // instead of replaying a desktop winner in an important carrier.
        foreach (array('min-width', 'max-width', 'min-height', 'max-height', 'aspect-ratio') as $property) {
            if (!isset($declarations[$property])) continue;
            // A percentage already caps the figure that took the source class;
            // on the image it would count from that figure, a second time. A
            // figure without a box gets the authored value from its own rule.
            $capped = $fillPercentageBox && str_ends_with($property, '-width') && 1 === preg_match('/^\d*\.?\d+%$/', CssValueInspector::declared($declarations, $property));
            $bridge[] = $property . ':' . ($capped ? '100%' . (str_contains($declarations[$property], '!important') ? '!important' : '') : $declarations[$property]);
        }
        // The responsive max-width default belongs to zero-specificity base
        // support, not this authored position: an unrelated later rule must
        // not reset a cap declared by an earlier rule.
        foreach ($projectDimensions ? array('width', 'height') : array() as $property) {
            if ('auto' === CssValueInspector::declared($declarations, $property)) {
                $bridge[] = $property . ':' . $declarations[$property];
            } elseif (! $ownsBox && ! in_array($position, array('absolute', 'fixed'), true) && isset($declarations[$property])) {
                // A responsive rule can change only one axis. The figure owns
                // that declaration; its leaf must follow the new value too.
                // Fill only axes moved to a percentage-sized figure, without
                // applying the ratio twice; direct leaf selectors keep their sizing.
                $percentage = $fillPercentageBox && 1 === preg_match('/^\d*\.?\d+%$/', CssValueInspector::declared($declarations, $property));
                $bridge[] = $property . ':' . ($percentage ? '100%' : 'inherit')
                    . (str_contains($declarations[$property], '!important') ? '!important' : '');
            }
        }
        // A bare image subject paints the image itself, so its verbatim
        // source rule already states its crop. Inheriting the figure's crop
        // here would replace that rule's, or another rule's, at a higher
        // specificity, just as inheriting the figure's corners would.
        if ( $inheritCrop ) {
            $bridge[] = 'object-fit:inherit';
            $bridge[] = 'object-position:inherit';
        }
        if ( $inheritRadius ) {
            $bridge[] = 'border-radius:inherit';
        }
        return implode(';', $bridge);
    }

    /** @param array<string, mixed> $parsed */
    private function projectButtonBoxSelector(string $selector, array $parsed, string $marker, AuthorStylesheetProjectionContext $context): string
    {
        $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
        return ':where(.' . $marker . ')' . $this->selectors->selectorSpecificityShims($parsed, $context) . ':where(.wp-block-button)' . $suffix;
    }

    /**
     * Restate only non-cumulative item placement on the inserted paragraph.
     * Its source-box and synthetic-anchor variants share this carrier marker.
     * The leaf still owns its typography, paint and inner layout.
     *
     * @param array<string, string> $declarations
     */
    private function syntheticParagraphItemRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $placement = array_filter($declarations, static fn (string $property): bool => in_array($property, array('flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'justify-self', 'place-self', 'order', 'grid-area', 'grid-row', 'grid-row-start', 'grid-row-end', 'grid-column', 'grid-column-start', 'grid-column-end'), true), ARRAY_FILTER_USE_KEY);
        if ( array() === $placement ) return '';
        $targets = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || array() === $this->selectors->matchingSourceElements($selector, $parsed, $context) ) continue;
            $target = $this->selectors->projectParagraphCarrierChildSelector($selector, $parsed, $context, true);
            if ( null !== $target ) $targets[] = $this->selectors->rewriteSourceTagTypes($target, CssSelectorMatcher::parse($target), $context);
        }
        return array() === $targets ? '' : implode(',', array_unique($targets)) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($placement) . '}';
    }

    /**
     * The source list's row becomes display:contents. Its display, overflow
     * and multi-column layout therefore belong to the native root that now
     * renders that list's box. Emit at the author rule's position so
     * conditions, importance and cascade remain authored rather than being
     * frozen into resolved base styles.
     *
     * A list of inline-level items packs them with its `text-align`; on the
     * root's flex row the same packing is `justify-content`.
     */
    private function navigationListBoxRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $box = array_intersect_key($declarations, array_flip(AuthorSelectorProjectionState::NAVIGATION_LIST_BOX_PROPERTIES));
        $packing = $this->inlineItemPacking((string) ( $declarations['text-align'] ?? '' ));
        if (array() === $box && '' === $packing) return '';
        // Declarations => projected selectors: one rule may reach lists whose shown box differs.
        $groups = array();
        foreach (CssValueSplitter::splitTopLevel($prelude, array(',')) as $selector) {
            $selector = trim($selector);
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if (!$parsed['supported']) continue;
            foreach ($this->selectors->matchingSourceElements($selector, $parsed, $context) as $element) {
                $path = $context->authorStyles->sourcePath($element);
                // Overlay lists still own an inner UL, not the opener's root.
                $target = $context->selectorProjections->navigationListBoxSubject($path);
                if ('' === $target) continue;
                if ($context->selectorProjections->isMergedDeviceNavigationSource($path)
                    && 'none' === CssValueInspector::comparable($box['display'] ?? '')) {
                    $target .= ':where(:not(.' . AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS . '))';
                }
                $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
                $display = $this->navigationListBoxDisplay($box['display'] ?? null, $context->selectorProjections->navigationListShownDisplay($path));
                $rendered = '' === $display ? $box : array('display' => $display) + $box;
                if ($context->selectorProjections->isInlineFlowNavigationList($path)) {
                    if (isset($declarations['text-align'])) $rendered['text-align'] = $declarations['text-align'];
                } elseif ('' !== $packing && $this->packsInlineItems($element)) {
                    $rendered['justify-content'] = $packing;
                }
                if ($context->selectorProjections->isNavigationListMergedWithParent($path)) $rendered = $this->withoutEmptyListSpacing($element, $rendered);
                if (isset($rendered['width']) && $context->selectorProjections->isNavigationListMergedWithParent($path)) $rendered['width'] = $this->navigationRootWidth($element, $rendered['width']);
                if (array() === $rendered) continue;
                $groups[$this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($rendered)][] = ':root ' . $target . $this->selectors->selectorSpecificityShims($parsed, $context) . $suffix;
                $authored = CssValueInspector::comparable(CssValueInspector::withoutImportant($box['display'] ?? ''));
                if ('flex' === CssValueInspector::withoutImportant($display) && CssValueInspector::isBlockLevelFlow($authored) && $context->selectorProjections->navigationListStacks($path)) {
                    // Core's flex row would put the stacked items side by side.
                    $stacked = array('display' => 'block' . substr($display, strlen('flex')));
                    $groups[$this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($stacked)][] = ':root ' . $target . ':where(' . AuthorSelectorProjectionState::WITHOUT_OVERLAY . ')' . $this->selectors->selectorSpecificityShims($parsed, $context) . $suffix;
                }
            }
        }
        $rules = '';
        foreach ($groups as $body => $selectors) {
            $rules .= implode(',', array_unique($selectors)) . '{' . $body . '}';
        }
        return $rules;
    }

    /**
     * The merged root stands for the source nav and its list. The space around
     * a list that resets its own to zero is the nav's, so on the root the
     * reset would take the nav's place: `nav{margin:0 auto}nav ul{margin:0}`.
     *
     * @param array<string, string> $rendered
     * @return array<string, string>
     */
    private function withoutEmptyListSpacing(DOMElement $list, array $rendered): array
    {
        $nav = $list->parentNode;
        if (!$nav instanceof DOMElement) return $rendered;
        foreach (array('margin', 'padding') as $space) {
            $spaced = function (DOMElement $box) use ($space): bool {
                foreach ($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, null) as $property => $values) {
                    if (!str_starts_with($property . '-', $space . '-')) continue;
                    foreach ($values as $value) if (CssValueInspector::isNonZero(CssValueInspector::comparable(CssValueInspector::withoutImportant($value)))) return true;
                }
                return false;
            };
            if ($spaced($nav) && !$spaced($list)) $rendered = array_filter($rendered, static fn(string $property): bool => !str_starts_with($property . '-', $space . '-'), ARRAY_FILTER_USE_KEY);
        }
        return $rendered;
    }

    /**
     * The merged root stands for the source nav and its list. A list that
     * fills a nav of its own authored width is as wide as that nav; on the
     * root `100%` would measure the nav's parent instead.
     */
    private function navigationRootWidth(DOMElement $list, string $width): string
    {
        $nav = $list->parentNode;
        if ('100%' !== CssValueInspector::comparable(CssValueInspector::withoutImportant($width)) || !$nav instanceof DOMElement) return $width;
        $declared = $this->styleResolver->conditionalStyle()->declaredPresentation($nav, 'width');
        $own = $declared->isConditional() ? '' : CssValueInspector::withoutImportant($declared->resolvedValue());
        if (in_array(CssValueInspector::comparable($own), array('', 'auto', 'inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)) return $width;
        return $own . (CssValueInspector::isImportant($width) ? ' !important' : '');
    }

    /**
     * Core renders a submenu's toggle as a sibling of the item's content, and
     * its own item is the flex row that keeps them on one line. Where Core's
     * toggle stands in for the source chevron, an authored block or
     * inline-block item box would stack that toggle below the label, so the
     * projected item keeps its outer display as Core's row. Emitted right after
     * the item's projected rule: hiding, conditions and importance stay authored.
     */
    private function navigationToggleRowRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $display = (string) ( $declarations['display'] ?? '' );
        $row = array( 'block' => 'flex', 'list-item' => 'flex', 'flow-root' => 'flex', 'inline-block' => 'inline-flex', 'inline' => 'inline-flex' )[CssValueInspector::comparable(CssValueInspector::withoutImportant($display))] ?? '';
        if ( '' === $row ) return '';
        $selectors = array();
        foreach ( CssValueSplitter::splitTopLevel($prelude, array( ',' )) as $selector ) {
            $selector = trim($selector);
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || null !== ( CssSelectorCompoundInspector::rightmost($parsed['compounds'])['type'] ?? null ) ) continue;
            foreach ( $this->selectors->matchingSourceElements($selector, $parsed, $context) as $element ) {
                $path = $context->pathOf($element);
                $target = $context->selectorProjections->navigationSubject($path);
                if ( '' === $target || ! $context->selectorProjections->isNavigationToggleRowItem($path) ) continue;
                $state = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
                $stateSelector = substr($selector, 0, null === $parsed['pseudo_state_suffix_span'] ? null : $parsed['pseudo_state_suffix_span']['start']);
                if ( $context->selectorProjections->selectsCurrentNavigationState($stateSelector) ) $target = AuthorSelectorProjectionState::currentNavigationSubject($target);
                elseif ( $context->selectorProjections->selectsRestingNavigationState($stateSelector) ) $target = AuthorSelectorProjectionState::restingNavigationSubject($target);
                $selectors[] = ':root ' . $target . $this->selectors->selectorSpecificityShims($parsed, $context) . $state;
            }
        }
        return array() === $selectors ? '' : implode(',', array_unique($selectors)) . '{display:' . $row . ( CssValueInspector::isImportant($display) ? ' !important' : '' ) . '}';
    }

    /** The flex packing of a row for the `text-align` that packed its inline items, with its importance. */
    private function inlineItemPacking(string $textAlign): string
    {
        $value = CssValueInspector::comparable(CssValueInspector::withoutImportant($textAlign));
        $packing = array( 'start' => 'flex-start', 'end' => 'flex-end', 'left' => 'left', 'right' => 'right', 'center' => 'center' )[$value] ?? '';
        return '' === $packing ? '' : $packing . ( CssValueInspector::isImportant($textAlign) ? ' !important' : '' );
    }

    /**
     * Whether a source list lays its items out as inline content at the
     * desktop reference viewport: the list is not a flex or grid container
     * and every item is inline-level and in flow.
     */
    private function packsInlineItems(DOMElement $list): bool
    {
        $listDisplay = CssValueInspector::comparable($this->styleResolver->authorViewport->reference($list, array( 'display' ))['display'] ?? '');
        if ( 1 === preg_match('/(?<![\w-])(?:inline-)?(?:flex|grid)(?![\w-])/', $listDisplay) ) {
            return false;
        }
        $items = 0;
        foreach ( $list->childNodes as $item ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }
            $own = $this->styleResolver->authorViewport->reference($item, array( 'display', 'float', 'position' ));
            $float = CssValueInspector::comparable($own['float'] ?? '');
            $position = CssValueInspector::comparable($own['position'] ?? '');
            if ( ! $this->isInlineLevelDisplay((string) ( $own['display'] ?? '' )) || ! in_array($float, array( '', 'none' ), true) || in_array($position, array( 'absolute', 'fixed' ), true) ) {
                return false;
            }
            ++$items;
        }
        return $items > 0;
    }

    /**
     * The root's display for an authored list display. Hiding transfers; any
     * shown value becomes the list's native shown box (a flex row, or a block
     * for a list laid out in columns), keeping the authored importance. An
     * inline-level list keeps that outer display (`inline-flex`). A list that
     * stacks at some widths and is a row at others gets its block display back
     * in {@see navigationListBoxRule()}.
     */
    private function navigationListBoxDisplay(?string $display, string $shownDisplay): string
    {
        if (!is_string($display)) return '';
        $importance = preg_match('/!\s*important\s*$/i', $display) ? ' !important' : '';
        $authored = strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $display) ?? ''));
        if ('none' === $authored) return $display;
        // An inline-level list is a shrink-to-fit box placed by its
        // container's text-align (a centred menu).
        return (in_array($authored, array('inline', 'inline-block'), true) ? 'inline-' . $shownDisplay : $shownDisplay) . $importance;
    }

    /**
     * Give back the space between inline menu items that core's flex row drops.
     *
     * Inline-level list items share one line box with the whitespace between
     * `</li>` and `<li>`, which renders as one space of the list's font. core
     * renders the items as flex items with nothing between them, so every item
     * moved one space towards the start of the row, cumulatively (about 4px per
     * item in a 12px menu). The space comes back as a no-break space after
     * every rendered item but the last: it has the advance of a space but does
     * not collapse at the end of the item, and because it trails the item it
     * never starts a wrapped line, as in the source. The carrier item is an
     * inline flex row so this advance stays beside even a block-level link,
     * rather than creating a second line below it.
     *
     * The rule follows the authored rule that makes the items inline: the same
     * projected item selector (or, for items that are not list items, the
     * native subject arms it landed on — {@see subjectAddressedNavigationItems()}),
     * emitted inside the same at-rules, with the same importance. It is added
     * only where the source really had the space —
     * {@see sourceItemsAreSpaceSeparated()}.
     *
     * @param array<string, string> $declarations
     */
    private function navigationItemSpaceRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $display = (string) ( $declarations['display'] ?? '' );
        if ( ! $this->isInlineLevelDisplay($display) ) {
            return '';
        }
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return '';
        }
        $carriers = array();
        $spaces = array();
        foreach ( $selectors as $selector ) {
            $selector = trim($selector);
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] || null !== ( $parsed['pseudo_state_suffix_span'] ?? null ) ) {
                continue;
            }
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            // A rule can also reach a copy of the menu that stays plain
            // groups (a mobile panel); its own projection keeps those.
            $items = array_values(array_filter($matches, static fn (DOMElement $match): bool => $context->selectorProjections->isNavigationSourcePath($context->pathOf($match), AuthorSelectorProjectionState::NAVIGATION_ITEM)));
            if ( array() === $items ) {
                continue;
            }
            $rewritten = trim($this->selectors->rewriteSelectorPreludeOnce($selector, $context));
            $item = $items === $matches ? $this->selectors->projectNavigationListItemSelector($selector, $parsed, $context) : null;
            // Only where the authored rule itself landed on the rendered item.
            if ( null !== $item ) {
                $placements = $rewritten === $item ? array( array( 'items' => $items, 'display' => array( $item ), 'rendered' => $item ) ) : array();
            } else {
                $lists = array();
                foreach ( $items as $match ) {
                    $lists[$match->parentNode?->getNodePath() ?? ''][] = $match;
                }
                $placements = array_values(array_filter(array_map(
                    fn (array $listItems): ?array => $this->subjectAddressedNavigationItems($listItems, $rewritten, $context),
                    $lists
                )));
            }
            foreach ( $placements as $placed ) {
                $legacyItems = array_filter($placed['items'], static fn (DOMElement $node): bool => ! $context->selectorProjections->isInlineFlowNavigationList($node->parentNode?->getNodePath() ?? ''));
                if ( array() !== $legacyItems && $this->sourceItemsAreSpaceSeparated($legacyItems, $context) && ! $this->authorsItemAfterContent($legacyItems, $context) ) {
                    $guard = $legacyItems === $placed['items'] ? '' : ':where(:not(.blocks-engine-navigation-inline-flow *))';
                    foreach ( $placed['display'] as $carrier ) {
                        $carriers[] = $carrier . $guard . ':not(:last-child)';
                    }
                    $spaces[] = $placed['rendered'] . $guard . ':not(:last-child)::after';
                }
            }
        }
        if ( array() === $carriers ) {
            return '';
        }

        return implode(',', $carriers) . '{display:inline-flex' . ( CssValueInspector::isImportant($display) ? '!important' : '' ) . '}'
            . implode(',', $spaces) . '{content:"\\a0"' . ( CssValueInspector::isImportant($display) ? '!important' : '' ) . '}';
    }

    /**
     * Items of one source list whose rule is not keyed by the list item type
     * (`nav > div`) reach their rendered items through each item's recorded
     * native subject, an arm of the rewritten prelude. Those arms carry the
     * inline display. An item core renders without a subject (a submenu
     * parent) takes that display from the prelude's other arms, so its
     * carrier is those arms on core's submenu class. The space follows every rendered
     * item of the list's container but the last, as on the source line.
     *
     * @param non-empty-list<DOMElement> $items Matched items sharing one source list.
     * @return array{items: list<DOMElement>, display: list<string>, rendered: string}|null
     */
    private function subjectAddressedNavigationItems(array $items, string $rewritten, AuthorStylesheetProjectionContext $context): ?array
    {
        $list = $items[0]->parentNode;
        $container = $list instanceof DOMElement ? $context->selectorProjections->navigationItemContainer($context->pathOf($list)) : '';
        if ( '' === $container ) {
            return null;
        }
        $subjects = array();
        $submenus = false;
        foreach ( $items as $match ) {
            $subject = $context->selectorProjections->navigationSubject($context->pathOf($match));
            if ( '' !== $subject ) {
                $subjects[$subject] = true;
            } else {
                $submenus = true;
            }
        }
        $display = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($rewritten) ?? array() as $arm ) {
            $landed = array_filter(array_keys($subjects), static fn (string $subject): bool => str_contains($arm, $subject));
            if ( array() !== $landed ) {
                $display[] = trim($arm);
                $subjects = array_diff_key($subjects, array_flip($landed));
            } elseif ( $submenus && ! str_contains($arm, '.wp-block-navigation') ) {
                $display[] = trim($arm) . '.wp-block-navigation-submenu';
            }
        }
        // Every subject has to be an arm the authored rule landed on.
        if ( array() === $display || array() !== $subjects ) {
            return null;
        }

        return array( 'items' => $items, 'display' => $display, 'rendered' => $container . '>.wp-block-navigation-item' );
    }

    /**
     * A direct source link is its menu's flex item; core/navigation renders it
     * inside `li.wp-block-navigation-item`, which is the flex item instead.
     * Declarations that place or generate that box (`display`, `order`, the
     * `flex` family, self-alignment) are restated on the item, so a link
     * hidden at a breakpoint takes its item, and the item's gap, with it.
     * Only box generation follows the source display: `none` and `contents`
     * pass through, any other value restores Core's item display, and the
     * authored value stays on the content anchor for its own inner layout.
     * The restated properties are not cumulative, so the anchor copy is
     * kept; margins are, and stay on the anchor, where they size the item.
     *
     * @param array<string, string> $declarations
     */
    private function navigationItemFlexItemRule(string $prelude, array $declarations, AuthorStylesheetProjectionContext $context): string
    {
        $item = array();
        foreach ( $declarations as $name => $value ) {
            if ( 'display' === $name ) {
                $box = CssValueInspector::comparable($value);
                $item[$name] = ( in_array($box, array( 'none', 'contents' ), true) ? $box : 'flex' ) . ( CssValueInspector::isImportant($value) ? '!important' : '' );
            } elseif ( in_array($name, array( 'order', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'justify-self', 'place-self' ), true) ) {
                $item[$name] = $value;
            }
        }
        if ( array() === $item ) {
            return '';
        }
        $targets = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $selector = trim($selector);
            $parsed = $context->sourceStyles->parsedSelector($selector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $matches = $this->selectors->matchingSourceElements($selector, $parsed, $context);
            $anchor = $this->selectors->projectNavigationItemAnchorSelector($selector, $parsed, $context);
            $target = $this->selectors->projectNavigationItemAnchorSelector($selector, $parsed, $context, true);
            // A bare class (`.hide-sm`) stands on the rendered item itself, and
            // may stand on other elements too, but Core's item display outranks it.
            if ( null === $anchor && null !== $target
                && array() !== array_filter($matches, fn (DOMElement $match): bool => $this->selectors->matchesOnlyNavigationRole(array( $match ), AuthorSelectorProjectionState::NAVIGATION_ANCHOR, $context)) ) {
                $targets[] = $target;
                continue;
            }
            if ( ! $this->selectors->matchesOnlyNavigationRole($matches, AuthorSelectorProjectionState::NAVIGATION_ANCHOR, $context) ) {
                continue;
            }
            // Only where the authored rule itself landed on the rendered item.
            if ( null !== $anchor && null !== $target && trim($this->selectors->rewriteSelectorPreludeOnce($selector, $context)) === $anchor ) {
                $targets[] = $target;
            }
        }

        return array() === $targets ? '' : implode(',', array_unique($targets)) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($item) . '}';
    }

    /** One spelling for the initial value, so a reset restating it compares equal to no statement. */
    private static function effectiveFontValue(string $property, string $value): string
    {
        return match ( true ) {
            'font-weight' === $property => array( '' => '400', 'normal' => '400', 'bold' => '700' )[$value] ?? $value,
            in_array($property, array( 'font-style', 'letter-spacing', 'word-spacing' ), true) && ( '' === $value || CssValueInspector::isZeroLength($value) ) => 'normal',
            default => $value,
        };
    }

    /**
     * Whether an authored rule already generates `::after` content on one of
     * the items (`#menu li:after{content:"|"}`). That rule stays live on the
     * rendered item, and the space must not replace its content. The space is
     * measured at the desktop reference viewport, so only rules that apply
     * there count: a mobile menu's `li:after` does not own the desktop row.
     *
     * @param list<DOMElement> $items
     */
    private function authorsItemAfterContent(array $items, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( $context->authorStyles->styleRules() as $rule ) {
            $conditions = array_values(array_filter(array_map(
                static fn ($condition): string => trim((string) preg_replace('#/\*.*?\*/#s', '', (string) $condition)),
                ArrayField::array($rule, 'conditions')
            )));
            if ( array() !== $conditions && ! $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                continue;
            }
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                $selector = trim((string) ( $record['selector'] ?? '' ));
                if ( 1 !== preg_match('/^(.+?)::?after$/i', $selector, $subject) ) {
                    continue;
                }
                foreach ( $items as $item ) {
                    if ( $this->sourceStyles->matches($item, $subject[1]) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function isInlineLevelDisplay(string $display): bool
    {
        $keywords = preg_split('/\s+/', CssValueInspector::comparable($display)) ?: array();

        return ( 1 === count($keywords) && 1 === preg_match('/^inline(?:-[a-z-]+)?$/', $keywords[0]) )
            || ( 1 < count($keywords) && in_array('inline', $keywords, true) );
    }

    /**
     * Whether the source rendered one collapsible space between each matched
     * item and the next, and nothing else. True when, at the desktop
     * reference viewport:
     *
     * - each item is a recorded navigation item whose rendered siblings are its
     *   source siblings, and every element child of its list is matched, so
     *   the rendered `:not(:last-child)` is exactly "has a next source item";
     * - the items are separated only by whitespace (and comments), with some
     *   whitespace between every pair — `</li><li>` has no space to give back;
     * - each item is inline-level: not floated or taken out of flow, both of
     *   which blockify it;
     * - the list lays out inline content (not flex or grid, which blockify the
     *   items and drop the whitespace) and collapses whitespace;
     * - the item's font matches the list's: the source space takes the list's
     *   font, the generated one takes the item's. This also rules out the
     *   usual gap removal, `font-size:0` on the list with a size on the item.
     *
     * @param list<DOMElement> $items
     */
    private function sourceItemsAreSpaceSeparated(array $items, AuthorStylesheetProjectionContext $context): bool
    {
        $declared = array();
        $own = function (DOMElement $element) use (&$declared, $context): array {
            return $declared[$context->pathOf($element)] ??= array_map(
                static fn (string $value): string => CssValueInspector::comparable($value),
                $this->styleResolver->authorViewport->reference($element, self::NAVIGATION_ITEM_SPACE_PROPERTIES)
            );
        };
        // The first stated value up the ancestors. A value that restates the
        // parent's (`inherit`, or a reset's `font-size:100%`) is no statement.
        $inherited = static function (DOMElement $element, string $property) use ($own): string {
            for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
                $value = $own($node)[$property] ?? '';
                if ( '' !== $value
                    && ! in_array($value, array( 'inherit', 'unset' ), true)
                    && ! ( 'font-size' === $property && 1 === preg_match('/^(?:100(?:\.0+)?%|1(?:\.0+)?em)$/', $value) )
                ) {
                    return $value;
                }
            }
            return '';
        };

        $matched = array();
        foreach ( $items as $item ) {
            $matched[$context->pathOf($item)] = true;
        }
        $lists = array();
        foreach ( $items as $item ) {
            $list = $item->parentNode;
            if ( ! $list instanceof DOMElement || ! $context->selectorProjections->navigationListItemRendersSourceSiblings($context->pathOf($item)) ) {
                return false;
            }
            $itemDeclarations = $own($item);
            if ( ! $this->isInlineLevelDisplay($itemDeclarations['display'] ?? '')
                || ! in_array($itemDeclarations['float'] ?? '', array( '', 'none' ), true)
                || in_array($itemDeclarations['position'] ?? '', array( 'absolute', 'fixed' ), true)
            ) {
                return false;
            }
            foreach ( array( 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'word-spacing' ) as $property ) {
                if ( self::effectiveFontValue($property, $inherited($item, $property)) !== self::effectiveFontValue($property, $inherited($list, $property)) ) {
                    return false;
                }
            }
            $lists[$context->pathOf($list)] = $list;
        }

        $spaced = false;
        foreach ( $lists as $list ) {
            if ( 1 === preg_match('/flex|grid|box|contents|none/', $own($list)['display'] ?? '')
                || ! in_array($inherited($list, 'white-space'), array( '', 'normal', 'nowrap' ), true)
                || ! in_array($inherited($list, 'white-space-collapse'), array( '', 'collapse' ), true)
            ) {
                return false;
            }
            $previous = false;
            $whitespace = '';
            foreach ( $list->childNodes as $node ) {
                if ( $node instanceof DOMElement ) {
                    if ( ! isset($matched[$context->pathOf($node)]) ) {
                        return false;
                    }
                    if ( $previous ) {
                        if ( '' === $whitespace ) {
                            return false;
                        }
                        $spaced = true;
                    }
                    $previous = true;
                    $whitespace = '';
                } elseif ( XML_TEXT_NODE === $node->nodeType ) {
                    // Collapsible whitespace only; a no-break space or visible
                    // text between items is content of its own.
                    if ( 1 !== preg_match('/^[ \t\n\r\f]*$/', (string) $node->nodeValue) ) {
                        return false;
                    }
                    $whitespace .= (string) $node->nodeValue;
                } elseif ( XML_COMMENT_NODE !== $node->nodeType ) {
                    return false;
                }
            }
        }

        return $spaced;
    }
}
