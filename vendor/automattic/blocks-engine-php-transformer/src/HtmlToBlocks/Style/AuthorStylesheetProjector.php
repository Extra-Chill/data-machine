<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LayoutTableLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WordPressCommentForm;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Projects authored selectors and declarations onto canonical block markup. */
final class AuthorStylesheetProjector
{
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

    /** Projects source selectors onto the block markup they convert to. */
    private readonly AuthorSelectorProjector $selectors;

    private readonly NavigationContainerHostScope $navigationContainerScope;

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
        $bridges = array();
        $layoutSubjects = $this->implicitLayoutSubjects($context->emittedMarkup);
        $navigationHosts = array();
        $navigationRoots = $this->navigationContainerScope->navigationRootClassLists($context->emittedMarkup);
        $clips = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips::replacements($context->authorStyles->sourceBody(), $this->styleResolver);
        $projected = ( new CssStylesheetTransformer() )->transformStyleRules(
            $stylesheet,
            function (string $prelude, string $body, array $ancestors = array()) use ($context, $outerConditions, $clips, $navigationRoots, $layoutSubjects, &$bridges, &$navigationHosts): string {
                $css = $this->projectStyleRule($prelude, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips::rewrite($body, $clips), $context, self::ancestorsAreConditional($ancestors), $ancestors, $outerConditions);
                $css = $this->withProviderFieldWrapperHeight($prelude, $css, $context);
                $css = $this->layoutDisplayRules($css, $layoutSubjects);
                $bridge = $this->projectedLayerBridge($prelude, $css, $ancestors, $context);
                if ( '' !== $bridge ) $bridges[$bridge] = true;
                foreach ( $this->navigationContainerHosts($prelude, $context, $navigationRoots) as $host ) {
                    if ( ! in_array($host, $navigationHosts, true) ) $navigationHosts[] = $host;
                }
                return $css;
            }
        );
        $projected .= implode('', array_keys($bridges));
        $projected .= $this->navigationContainerScope->neutralizingRules($projected, $navigationHosts, $this->sourceElementMatcher($context));
        $projected = $this->buttonLinkWidthRules($projected, $context);
        if ( str_contains($context->emittedMarkup, ImageLowering::BACKGROUND_IMAGE_CLASS) ) {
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
                $guard = ':where(:not(' . $class . ',' . $class . ' *))';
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
        $ids = ScopedAnchorSelectorProjection::identities($context->authorStyles);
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
                if ( null === $form || ! FormControlClassifier::isDataEntryControl($element) || array() === FormDispatcher::hostRenderedClasses($form) || self::isInOwnControlFrame($element) ) return $css;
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
     * @param array<string, list<DOMElement>> $subjects
     */
    private function layoutDisplayRules(string $css, array $subjects): string
    {
        if ( array() === $subjects ) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $selector, string $body) use ($subjects): string {
            $display = SourceDeclarations::verbatim($body)['display'] ?? null;
            if ( null === $display ) return $selector . '{' . $body . '}';
            $targets = array();
            foreach ( CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm ) {
                // Pseudo-elements do not own Core's layout box.
                if ( str_contains($arm, '::') || str_contains($arm, ':root') ) continue;
                $parsed = CssSelectorMatcher::parse($arm);
                if ( ! $parsed['supported'] ) continue;
                $classes = array();
                foreach ( $subjects as $class => $elements ) {
                    if ( array() !== CssSelectorMatcher::filterMatching($elements, $parsed, true) ) $classes[] = '.' . $class;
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
     * @return array<string, list<DOMElement>>
     */
    private function implicitLayoutSubjects(string $markup): array
    {
        $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
        $subjects = array();
        $document = \Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization::parseFragment($markup);
        foreach ( $document->getElementsByTagName('*') as $element ) {
            foreach ( SourceDom::tokens($element->getAttribute('class')) as $class ) {
                if ( ! str_starts_with($class, 'wp-block-') ) continue;
                $metadata = $runtime->blockMetadata('core/' . substr($class, 9));
                if ( in_array($metadata['supports']['layout']['default']['type'] ?? '', array('flex', 'grid'), true) ) {
                    $subjects[$class][] = $element;
                }
            }
        }
        return $subjects;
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
                    $ownership = $this->styleResolver->authorPropertyFamilyLayering($element, array($property => $pattern), true);
                    if ( ! ($ownership[$property] ?? false) ) $layered = false;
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
        $body = $this->withoutContainerOwnedLinkColor($prelude, $body, $context, $inConditional || array() !== $outerConditions || array() !== $ancestors);
        if ( '' === trim($body) ) {
            return '';
        }
        $lifted = ColorSchemeVariant::liftPrelude($prelude);
        $this->contentBoxRestated = false;
        $this->contentBoxOrder = null;
        $this->contentBoxOverrides = array();
        $css = $this->emitProjectedStyleRule($lifted['prelude'], $body, $context, $inConditional, array( ...$outerConditions, ...$ancestors ));
        $css = ColorSchemeVariant::wrap($css, $lifted['scheme'], $ancestors);
        if ( ! $this->contentBoxRestated ) {
            return $css;
        }

        return $this->moveContentBoxRestatements($css, $context, array( ...$outerConditions, ...$ancestors ));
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
                if ( ! $context->selectorProjections->consumedCoverBackground($element->getNodePath() ?? '') ) {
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
     * support, at the same specificity as the author rule it came from. When
     * every subject of every arm is such a link, owned at this very value, the
     * rule yields its colour so an editor's link colour wins. Conditional,
     * pseudo-element, unmatched and mixed-subject rules keep it.
     */
    private function withoutContainerOwnedLinkColor(string $prelude, string $body, AuthorStylesheetProjectionContext $context, bool $conditional): string
    {
        if ( $conditional || str_contains($body, '{') ) {
            return $body;
        }
        $declarations = SourceDeclarations::verbatim($body);
        if ( ! isset($declarations['color']) ) {
            return $body;
        }
        $value = CssValueInspector::withoutImportant(trim((string) ($declarations['color'] ?? '')));
        if ( '' === $value || CssValueInspector::isImportant((string) ($declarations['color'] ?? '')) ) {
            return $body;
        }
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            if ( str_contains($selector, '::') || preg_match('/:(?:before|after|first-line|first-letter)\b/i', $selector)
                || preg_match(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, $selector) ) {
                return $body;
            }
            $subjects = $this->selectors->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context);
            if ( array() === $subjects ) {
                return $body;
            }
            foreach ( $subjects as $element ) {
                if ( $value !== $context->selectorProjections->containerOwnedLinkColor($element->getNodePath() ?? '') ) {
                    return $body;
                }
            }
        }
        $kept = array_filter(
            CssValueSplitter::splitTopLevel($body, array( ';' )),
            static fn (string $declaration): bool => '' !== trim($declaration) && ! isset(SourceDeclarations::verbatim($declaration)['color'])
        );

        return implode(';', $kept);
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
     * A selector the matcher cannot evaluate is kept: it may.
     */
    private function matchedSelectorPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $prelude;
        }
        $matched = array_filter($selectors, function (string $selector) use ($context): bool {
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
            return $mediaTextImagePrelude . '{' . $body . '}';
        }
        $imagePrelude = $this->projectAuthorImageSelectorPrelude($prelude, $context);
        $imagePlacement = $this->imageLeafPlacementProjection($prelude, $body, $declarations, $imagePrelude, $context);
        $body = $imagePlacement['body'];
        if ( '' !== $imagePlacement['rules'] ) {
            $declarations = array_diff_key($declarations, $imagePlacement['owned']);
            // Placement has already been emitted on the image leaf, with the
            // synthetic figure excluded. Do not replay fixed margins on the
            // wrapper as well. Horizontal auto margins still center a sized
            // figure (the leaf cannot position its parent in normal flow).
            $margins = array_intersect_key($margins, $declarations) + array_filter($margins, static fn (string $value, string $property): bool =>
                in_array($property, array('margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end'), true)
                && 'auto' === trim(str_replace('!important', '', $value)), ARRAY_FILTER_USE_BOTH);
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
        $imagePlacement['rules'] = $boxlessDisplay['rules'] . $imagePlacement['rules'];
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
            $inlineFigures = str_contains($context->emittedMarkup, SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS);
            if ( $inlineFigures && str_contains($context->emittedMarkup, LayoutTableLowering::LAYOUT_TABLE_CELL_CLASS) ) {
                $inlineSelectors = array_map(
                    static fn (string $selector): string => ':where(.' . LayoutTableLowering::LAYOUT_TABLE_CELL_CLASS . ') ' . str_replace('.wp-block-image', '.wp-block-image:where(.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . ')', $selector),
                    CssValueSplitter::splitTopLevel($imagePrelude, array(','))
                );
                $imageRule .= implode(',', $inlineSelectors) . '{display:' . ($declarations['display'] ?? 'inline')
                    . ';max-width:' . ($declarations['max-width'] ?? 'none') . ';vertical-align:' . ($declarations['vertical-align'] ?? 'baseline') . '}';
            }
            $imageRule .= $this->lineImageFigureRule($imagePrelude, $declarations, $context);
            // Any inline-flow image aligns on its line as the source declared,
            // not at the bottom where core's Image rule would put it.
            $lineFigures = array_filter(
                array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
                static fn (string $class): bool => str_contains($context->emittedMarkup, $class)
            );
            if ( array() !== $lineFigures && isset($declarations['vertical-align']) ) {
                $imageRule .= str_replace('.wp-block-image', '.wp-block-image:where(.' . implode(',.', $lineFigures) . ')', $imagePrelude)
                    . '{vertical-align:' . $declarations['vertical-align'] . '}';
            }
            $imageRule .= $this->flexItemImageBoxRule($prelude, $imagePrelude, $declarations, $context);
        }
        // Keep the normal bridge defaults, then the authored replaced-box
        // declarations at this rule's cascade position. Do not promote them
        // above SvgMaterializer's inline-geometry carrier or replay SVG paint.
        $svgLeafDeclarations = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array_diff_key($this->imageApplicableSvgDeclarations($declarations), $svgFigureBox));
        $svgImageRule = '' === $svgImagePrelude
            ? ''
            : $svgImagePrelude . '{' . $this->imageProjectionBridgeDeclarations($declarations, true, ! $this->everySubjectStaysOnImage($prelude, $context)) . ('' === $svgLeafDeclarations ? '' : ';' . $svgLeafDeclarations) . '}'
                . $this->lineImageFigureRule($svgImagePrelude, $declarations, $context);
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
            if ( isset($svgLeaf['owned'][$property]) || (isset($imagePlacement['owned'][$property]) && 1 !== preg_match('/\bauto\b/i', $value)) ) {
                // The leaf placement projection already spaces the image.
                // Keep non-auto margins off its synthetic wrapper; real source
                // boxes retain them. Auto margins can still center a wrapper
                // whose authored width owns the source image box.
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
                if (('nav' === strtolower($element->tagName) && 0 === $element->getElementsByTagName('ul')->length && 0 === $element->getElementsByTagName('ol')->length)
                    || \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary::isCurrentPageLinkRun($element)) {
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

        return $css . $this->editorShellChildCombinatorVariants($css, $context->emittedMarkup) . $this->editorEmptyRichTextVariants($css);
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
                if ( ( '' === $position && ! $nowrap ) || null === $selectors ) {
                    return '';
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

                return array() === $editorSelectors || '' === $overrides
                    ? ''
                    : implode(',', $editorSelectors) . '{' . rtrim($overrides, ';') . '}';
            }
        );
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

    /**
     * Restate only child steps crossing a known third-party editor layer in
     * the emitted markup. Layout shells need no editor selector projection.
     */
    private function editorShellChildCombinatorVariants(string $css, string $markup): string
    {
        if ( ! str_contains($css, '>') || ! str_contains($markup, '<!-- wp:jetpack/contact-form') ) {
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
                $marker = $context->selectorProjections->tableMarker($table->getNodePath() ?? '');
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
        return array_map(static function (string $selector) use ($shim, $nativeFlex): string {
            $selector = trim($selector);
            // Legacy single-colon pseudo-elements must remain last. Appending the
            // shim after :before/:after invalidates their entire selector list.
            if ( 1 !== preg_match('/(?:::[A-Za-z_-][A-Za-z0-9_-]*|:(?:before|after|first-letter|first-line))(?:\([^)]*\))?$/', $selector) ) {
                // Native cover flex items need one more class tier than
                // Core's inline reset and our UA-margin restoration. Apply
                // it uniformly, so source specificity/order still arbitrate.
                $flexItem = ':where(.wp-block-group.' . AuthorLayoutOwnership::CSS_OWNED_FLOW_CLASS . '.is-layout-flex>*)';
                return $selector . $shim . ($nativeFlex ? ',' . $selector . $shim . $flexItem . $shim : '');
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
        $buttonPresentationPseudoPrelude = $this->buttonPresentationPseudoPrelude($prelude, $context);
        if ( '' !== $buttonPresentationPseudoPrelude ) {
            return $buttonPresentationPseudoPrelude . '{' . $body . '}';
        }
        // A shared utility can size padding-free wrappers for one control but
        // the padded link for another. Partition only those declarations, and
        // send each group through the same projection and inner-fill APIs.
        if ( null === $controls ) {
            $subjects = null;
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
                            $partitioned .= $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional);
                            $rest = array();
                        }
                        foreach ( $resolvedGroups as $resolved => $group ) {
                            $partitioned .= $this->rewriteStyleRule($prelude, $name . ':' . $resolved, $context, $inConditional, $group);
                        }
                        $projected = $this->rewriteSelectorPrelude($prelude, $context, false, false, true);
                        $nonControls = $this->withoutButtonPresentationProjectionSelectors($projected, implode(',', array_map(
                            static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($element->getNodePath() ?? '') . ')',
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
                    $partitioned .= $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional);
                    $rest = array();
                }
                foreach ( $groups as $group ) {
                    $partitioned .= $this->rewriteStyleRule($prelude, $declaration, $context, $inConditional, $group);
                }
                $projected = $this->rewriteSelectorPrelude($prelude, $context, false, false, true);
                $nonControls = $this->withoutButtonPresentationProjectionSelectors($projected, implode(',', array_map(
                    static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($element->getNodePath() ?? '') . ')',
                    $subjects
                )));
                if ( '' !== $nonControls ) {
                    $partitioned .= $nonControls . '{' . $declaration . '}';
                }
            }
            if ( '' !== $partitioned ) {
                return $partitioned . ( array() === $rest ? '' : $this->rewriteStyleRule($prelude, implode(';', $rest), $context, $inConditional) );
            }
        }
        $markers = null === $controls ? null : array_map(static fn (DOMElement $element): string => ':where(.' . $context->selectorProjections->controlMarker($element->getNodePath() ?? '') . ')', $controls);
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
        if (array() !== $motion && str_contains($context->emittedMarkup, 'blocks-engine-authored-carousel__track')) {
            $static = array_diff_key(SourceDeclarations::parse($body), $motion);
            $motionSelectors = array_map(
                static fn (string $selector): string => $selector . ':not(.blocks-engine-authored-carousel__track)',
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
            return $nonButtonLinkRule . $placementRule . $this->withButtonWrapperInnerFill($directWrapperPrelude, $geometry, ( '' === $inner ? '' : $projectedPrelude . '{' . $inner . '}' ) . $nonButtonGeometry, $inConditional, $context) . $nativeButtonCompatRule;
        }

        [ $layout, $control ] = $this->buttonDeclarationRouting->splitButtonPresentationDeclarations($body, $prelude, $context, $controls);
        $nonButtonLayoutPrelude = $this->withoutButtonPresentationProjectionSelectors($projectedPrelude, $wrapperPrelude);
        $nonButtonLayout = '' === $nonButtonLayoutPrelude ? '' : $nonButtonLayoutPrelude . '{' . $layout . '}';
        if ( '' === $layout ) {
            return $nonButtonLinkRule . ( '' === $control ? '' : $projectedPrelude . '{' . $control . '}' ) . $nativeButtonCompatRule;
        }
        if ( '' === $control ) {
            return $nonButtonLinkRule . $this->withButtonWrapperInnerFill($wrapperPrelude, $layout, $nonButtonLayout, $inConditional, $context) . $nativeButtonCompatRule;
        }
        return $nonButtonLinkRule . $this->withButtonWrapperInnerFill($wrapperPrelude, $layout, $projectedPrelude . '{' . $control . '}' . $nonButtonLayout, $inConditional, $context) . $nativeButtonCompatRule;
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
                $path = $element->getNodePath() ?? '';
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
                    && '' !== $context->selectorProjections->controlMarker($element->getNodePath() ?? '') ) {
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
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors || array() === $selectors ) {
            return false;
        }
        foreach ( $selectors as $selector ) {
            if ( 1 !== preg_match('/^\*?(?:::?(?:before|after)|::backdrop)?$/i', trim($selector)) || '' === trim($selector) ) {
                return false;
            }
        }
        return self::declaresOnlyCustomProperties($body);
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
            || 'gap' === $property
            || str_starts_with($property, 'flex-')
            || str_starts_with($property, 'align-')
            || str_starts_with($property, 'justify-')
            || 'width' === $property
            || 'height' === $property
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
                $path = $element->getNodePath() ?? '';
                $marker = $context->selectorProjections->controlMarker($path);
                if ( 'button' !== strtolower($element->tagName) || '' === $marker || $this->isSpecializedNativeButton($element, $body) ) {
                    continue;
                }
                $carriers[$selector][] = array(
                    'marker' => $marker,
                    'element' => $element,
                    'flattened' => LayoutParticipation::resolve($element, $this->styleResolver)->neutralizeButtonWrapper(),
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
            return ':not(.has-text-color):not([style*="color:"])';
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
            || ! str_contains($context->emittedMarkup, AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS)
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
                if ( $context->selectorProjections->isMergedDeviceNavigationSource($element->getNodePath() ?? '') ) {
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
                $marker = $context->selectorProjections->controlMarker($element->getNodePath() ?? '');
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
                $path = $element->getNodePath() ?? '';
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
                $participation = LayoutParticipation::resolve($element, $this->styleResolver);
                $box = $participation->participatingBox();
                if ( LayoutParticipation::BOX_BUTTON_WRAPPER === $box ) {
                    return $this->projectButtonBoxSelector($selector, $parsed, $marker, $context);
                }
                if ( LayoutParticipation::BOX_LINK === $box ) {
                    $link = $this->selectors->projectControlSelector($selector, $parsed, $marker, $context, false);
                    return $participation->neutralizeButtonWrapper() ? $this->flattenedWrapperLinkArm($link) : $link;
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
                $participation = LayoutParticipation::resolve($element, $this->styleResolver);
                if ( LayoutParticipation::BOX_LINK !== $participation->participatingBox() ) {
                    return $this->projectButtonBoxSelector($selector, $parsed, $marker, $context);
                }
                $link = $this->selectors->projectControlSelector($selector, $parsed, $marker, $context);
                return $participation->neutralizeButtonWrapper() ? $this->flattenedWrapperLinkArm($link) : $link;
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
                $path = $element->getNodePath() ?? '';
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

    private function withButtonWrapperInnerFill(string $wrapperPrelude, string $layoutCss, string $rest, bool $clearInnerAutoHeight, AuthorStylesheetProjectionContext $context): string
    {
        $css = $wrapperPrelude . '{' . $layoutCss . '}';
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

    private static function canMatchSyntheticImageFigure(string $selector): bool
    {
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
        if ( '' !== $imagePrelude && array() !== $placement && $this->figureCarriesImageWidth($prelude, $context) ) {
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
        // The rule's other subjects keep their margins: like every authored
        // margin, they need the class tier that outranks Core's flow resets.
        $margins = array_filter($placement, static fn (string $property): bool => 'margin' === $property || str_starts_with($property, 'margin-'), ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($placement, $margins);
        $originalRules = '';
        if ( array() !== $margins ) {
            $originalRules .= implode(',', $guard($this->marginShimmedSelectors(array_map('trim', $original), $context))) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($margins) . '}';
        }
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
                $leaves[] = ':where(' . $leaf . ')' . $this->selectors->selectorSpecificityShims($parsed, $context, true);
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
        $figures = array_values(array_filter(
            array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
            static fn (string $class): bool => str_contains($context->emittedMarkup, $class)
        ));
        if ( ! $reachesImage || array() === $figures || ! isset($declarations['display']) ) {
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
            'rules' => array() === $guarded ? '' : implode(',', $guarded) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($display) . '}',
            'owned' => $display,
        );
    }

    /**
     * Whether every source image this rule reaches sits in a synthetic figure
     * that carries its width: the rule's image arms all moved onto the figure,
     * and an unconditional author rule that moved there too gives it a
     * definite width. The leaf then fills that figure, so auto margins on it
     * center nothing and fixed ones land inside the figure's box. Flex and
     * grid items (a `display:contents` figure) and inline-level images (a
     * line-transparent figure) keep their margins on the leaf.
     */
    private function figureCarriesImageWidth(string $prelude, AuthorStylesheetProjectionContext $context): bool
    {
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
            $sized = false;
            foreach ( $context->sourceStyles->matchingRules($image, 'static') as $rule ) {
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
        return $context->selectorProjections->attributeMarker($element->getNodePath() ?? '', $selector);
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
                && '' === ($context->selectorProjections->imageFigure($element->getNodePath() ?? '')['leafMarker'] ?? '')
                && ('svg' !== $tagName
                    || ($flexBox && $this->styleResolver->imageBox()->imageIsFlexOrGridItem($element))
                    || $this->isProjectableFillSvg($element, $declarations)
                    || (! $flexBox
                        && ! $context->selectorProjections->isSupersededControlPath($element->getNodePath() ?? '')
                        && array() !== $this->imageApplicableSvgDeclarations($declarations)))
            ));
            if ( array() === $imageMatches ) {
                continue;
            }
            if ( AuthorSelectorSemanticPreparer::isRootChildSelector($parsed) ) {
                foreach ( $imageMatches as $element ) {
                    $marker = $context->selectorProjections->rootChildMarker($element->getNodePath() ?? '');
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
                $marker = $context->selectorProjections->imageWrapperMarker($element->getNodePath() ?? '');
                if ( '' === $marker ) {
                    // The image's figure stands in for the paragraph or heading
                    // that held it, so ancestry naming that element ends at the
                    // figure: reach the leaf through the figure's marker.
                    $marker = $context->selectorProjections->unwrappedImageCarrierMarker($element->getNodePath() ?? '');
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
            $marker = $context->selectorProjections->mediaTextImageMarker($node->getNodePath() ?? '');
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
     * projection. When a width rule is shared by a layout item and a flow SVG,
     * keep that width off the flow figure only. Rules that also reach a bare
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
        $hasPositionedSvg = false;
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
                } elseif ( in_array(CssValueInspector::declared($this->styleResolver->structuralPresentationDeclarations($element), 'position'), array( 'absolute', 'fixed' ), true) ) {
                    $hasPositionedSvg = true;
                } else {
                    $hasFlowSvg = true;
                }
            }
        }
        if ( ! $moves || ( $hasLayoutItem && ( ! $hasFlowSvg || $hasPositionedSvg ) ) ) {
            return $unchanged;
        }
        if ( $hasLayoutItem ) {
            // A shared sizing rule can match both a flex/grid SVG item and a
            // normal-flow icon. Keep the latter's figure full width so the
            // image leaf has room to resolve its own horizontal auto margins.
            $owned = array_intersect_key($owned, array_flip(array( 'width', 'min-width', 'max-width' )));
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

        return array(
            'body' => implode(';', $retained),
            'owned' => $owned,
            'rules' => array() === $guarded ? '' : implode(',', $original) . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($guarded) . '}',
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
            || ! str_contains($context->emittedMarkup, SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS) ) {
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
            static fn (string $class): bool => str_contains($context->emittedMarkup, $class)
        );
        if ( array() === $figures ) {
            return '';
        }

        $rule = str_replace('.wp-block-image', '.wp-block-image:where(.' . implode(',.', $figures) . ')', $imagePrelude)
            . '{display:' . ($declarations['display'] ?? 'inline')
            . ( isset($declarations['vertical-align']) ? ';vertical-align:' . $declarations['vertical-align'] : '' ) . '}';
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

        return $rule;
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
            $rule = $boxlessFill . $imagePrelude . '{' . $this->imageProjectionBridgeDeclarations($declarations, false, true, true, true, '' === $boxlessFill) . '}';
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
                $figurePrelude = implode(',', array_unique(array_map(
                    function (string $arm) use ($frameFigures): string {
                        $figure = (string) preg_replace('/\s*>\s*(?:a\s*>\s*)?img\s*$/i', '', $arm);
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
        $rule = $boxlessFill . $imagePrelude . '{' . $this->imageProjectionBridgeDeclarations($declarations, false, false, false, array() !== $moved, '' === $boxlessFill, false) . '}';
        $movedPrelude = array() === $moved ? '' : $this->projectAuthorImageSelectorPrelude(implode(',', $moved), $context);

        return '' === $movedPrelude ? $rule : $rule . $movedPrelude . '{border-radius:inherit;object-fit:inherit;object-position:inherit' . $fillBody . '}';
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
        if ( ! str_contains($context->emittedMarkup, $inlineFigure) || ! self::bridgeFillsFigureBox($declarations) ) {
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
    private function imageProjectionBridgeDeclarations(array $declarations, bool $preserveObjectFit = false, bool $inheritRadius = true, bool $fillPercentageBox = false, bool $projectDimensions = true, bool $fillFigureBox = true, bool $inheritCrop = true): string
    {
        $bridge = array( 'display:block' );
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
            if (isset($declarations[$property])) $bridge[] = $property . ':' . $declarations[$property];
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
            $objectFit = $this->explicitObjectFit($declarations);
            $bridge[] = 'object-fit:' . ($preserveObjectFit && '' !== $objectFit ? $objectFit : 'inherit');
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
                if (array() === $rendered) continue;
                $groups[$this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($rendered)][] = ':root ' . $target . $this->selectors->selectorSpecificityShims($parsed, $context) . $suffix;
            }
        }
        $rules = '';
        foreach ($groups as $body => $selectors) {
            $rules .= implode(',', array_unique($selectors)) . '{' . $body . '}';
        }
        return $rules;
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
                $path = $element->getNodePath() ?? '';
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
     * for a list laid out in columns), keeping the authored importance.
     */
    private function navigationListBoxDisplay(?string $display, string $shownDisplay): string
    {
        if (!is_string($display)) return '';
        $importance = preg_match('/!\s*important\s*$/i', $display) ? ' !important' : '';
        if ('none' === strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $display) ?? ''))) return $display;
        return $shownDisplay . $importance;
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
            $items = array_values(array_filter($matches, static fn (DOMElement $match): bool => $context->selectorProjections->isNavigationSourcePath($match->getNodePath() ?? '', AuthorSelectorProjectionState::NAVIGATION_ITEM)));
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
     * inline display; an item core renders without a subject (a submenu
     * parent) keeps core's flex item box. The space follows every rendered
     * item of the list's container but the last, as on the source line.
     *
     * @param non-empty-list<DOMElement> $items Matched items sharing one source list.
     * @return array{items: list<DOMElement>, display: list<string>, rendered: string}|null
     */
    private function subjectAddressedNavigationItems(array $items, string $rewritten, AuthorStylesheetProjectionContext $context): ?array
    {
        $list = $items[0]->parentNode;
        $container = $list instanceof DOMElement ? $context->selectorProjections->navigationItemContainer($list->getNodePath() ?? '') : '';
        if ( '' === $container ) {
            return null;
        }
        $subjects = array();
        foreach ( $items as $match ) {
            $subject = $context->selectorProjections->navigationSubject($match->getNodePath() ?? '');
            if ( '' !== $subject ) {
                $subjects[$subject] = true;
            }
        }
        $display = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($rewritten) ?? array() as $arm ) {
            $landed = array_filter(array_keys($subjects), static fn (string $subject): bool => str_contains($arm, $subject));
            if ( array() !== $landed ) {
                $display[] = trim($arm);
                $subjects = array_diff_key($subjects, array_flip($landed));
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
            if ( ! $parsed['supported'] || ! $this->selectors->matchesOnlyNavigationRole($this->selectors->matchingSourceElements($selector, $parsed, $context), AuthorSelectorProjectionState::NAVIGATION_ANCHOR, $context) ) {
                continue;
            }
            $anchor = $this->selectors->projectNavigationItemAnchorSelector($selector, $parsed, $context);
            $target = $this->selectors->projectNavigationItemAnchorSelector($selector, $parsed, $context, true);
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
        $own = function (DOMElement $element) use (&$declared): array {
            return $declared[$element->getNodePath() ?? ''] ??= array_map(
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
            $matched[$item->getNodePath() ?? ''] = true;
        }
        $lists = array();
        foreach ( $items as $item ) {
            $list = $item->parentNode;
            if ( ! $list instanceof DOMElement || ! $context->selectorProjections->navigationListItemRendersSourceSiblings($item->getNodePath() ?? '') ) {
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
            $lists[$list->getNodePath() ?? ''] = $list;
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
                    if ( ! isset($matched[$node->getNodePath() ?? '']) ) {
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
