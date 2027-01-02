<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\AnchorLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LinkWrapperPropagator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WordPressCommentForm;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityProjection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMarkerSelector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\AssetMaterializationState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\AddressableInlineLayoutLeaf;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use DOMElement;
use WeakMap;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * Projects authored source selectors onto the canonical block markup the
 * source elements convert to: semantic tags, native controls, images,
 * navigation items and tables are addressed through the classes and
 * structure their blocks render, with the authored specificity kept.
 */
final class AuthorSelectorProjector
{
    /** Section tags whose element lowers to a paragraph when it holds only text. */
    public const RETAGGED_SECTION_TAGS = array( 'article', 'aside', 'footer', 'header', 'section' );

    /**
     * Core's replacement for a dropped menu toggle, excluded from a type rule
     * the toggle shared with source elements that survive conversion.
     */
    private const NAVIGATION_TOGGLE_CHROME_EXCLUSION = ':not(:where(.wp-block-navigation__responsive-container-open,.wp-block-navigation__responsive-container-open *,.wp-block-navigation__responsive-container-close,.wp-block-navigation__responsive-container-close *))';

    /**
     * State pseudo-classes a static source match cannot evaluate. They do not
     * change which element a compound names, only when it applies.
     */
    public const STATE_PSEUDO_CLASS_PATTERN = '/:(?:hover|focus-visible|focus-within|focus|active|visited|any-link|link|disabled|enabled|target)(?![\w(-])/i';

    private const SEMANTIC_ROLE_CLASS = 'blocks-engine-role-semantic';

    private ?string $loweredAnchorMarkup = null;

    private bool $loweredAnchorCarrier = false;

    private ?string $navigationRootsMarkup = null;

    private ?string $idSubjectMarkup = null;

    private ?IdSubjectMarkers $idSubjectMarkers = null;

    /** @var array<string, true> Ids whose rules the stylesheet also binds to their editor anchor class. */
    private array $scopedAnchorIds = array();

    /** @var list<list<string>> Navigation root class lists of $navigationRootsMarkup. */
    private array $navigationRoots = array();

    /**
     * Arms already projected per projection context, keyed by selector and
     * arm flags. Rule, margin and image-placement passes project the same
     * authored selectors repeatedly against one context (#6789).
     *
     * @var WeakMap<AuthorStylesheetProjectionContext, array<string, array<int, string>>>
     */
    private WeakMap $projectedArms;

    private readonly AccordionOpenStateSelector $accordionOpenState;

    private int $selectorArmProjections = 0;

    private int $selectorArmProjectionHits = 0;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly AuthorSelectorSemanticPreparer $semanticPreparer
    ) {
        $this->projectedArms = new WeakMap();
        $this->accordionOpenState = new AccordionOpenStateSelector($semanticPreparer);
    }

    /**
     * How many authored selectors were projected to arms, and how many
     * repeated projections reused them.
     *
     * @return array{projections: int, hits: int}
     */
    public function selectorArmProjectionCounts(): array
    {
        return array( 'projections' => $this->selectorArmProjections, 'hits' => $this->selectorArmProjectionHits );
    }

    /**
     * Whether a source `<a>` was lowered to a non-anchor carrier (a link card
     * with block children becomes a group). Only then do author `a` type
     * selectors need the subject-tag bridge; other pages keep native `a`.
     */
    private function hasLoweredAnchorCarrier(string $markup): bool
    {
        if ( $markup !== $this->loweredAnchorMarkup ) {
            $this->loweredAnchorMarkup = $markup;
            $this->loweredAnchorCarrier = false;
            if ( str_contains($markup, EngineMarker::subjectTagClass('a'))
                && preg_match_all('/<(?!a[\s>])[a-z][a-z0-9]*\b[^>]*\sclass="([^"]*\b' . EngineMarker::subjectTagClass('a') . '\b[^"]*)"/i', $markup, $carriers)
            ) {
                foreach ( $carriers[1] as $classes ) {
                    // Button wrappers restate the tag but are control carriers.
                    if ( ! str_contains(' ' . $classes . ' ', ' blocks-engine-role-control ') ) {
                        $this->loweredAnchorCarrier = true;
                        break;
                    }
                }
            }
        }
        return $this->loweredAnchorCarrier;
    }

    /**
     * The figure selector for an `img.x` / `img#x` subject whose image became a
     * core/image block, or null when the subject can still reach an <img>.
     * An `svg.x` / `svg#x` subject materialized as a standalone core/image
     * follows the same rule: nothing named `svg` remains in the output.
     *
     * A subject naming the image by class or id follows that identity. A
     * type-only positioned image also needs its figure to own the source box:
     * leaving that figure static would introduce an in-flow flex/grid item.
     * That holds only for a selector naming positioned images alone: its
     * figure arm reaches every figure the type matches, so a global `img`
     * rule would also restyle the figures of static images.
     * The same arm reaches a figure built from the image's container, whose
     * image renders as a separate leaf. That figure is the container's box,
     * not the image's: the type-only arm leaves it out and the rule stays on
     * its leaf. It is named by its leaf marker and by the container's authored
     * classes, which a shared template part lowered from another page keeps
     * where the page's own marker is gone.
     * A positioned `svg` materialized as a standalone core/image is the same
     * case: left static, its figure falls into flow and the image renders at
     * the viewBox's intrinsic ratio instead of the author's stretched box.
     * Attributes stay on the <img>. Classes and id must be on the figure, so a
     * class the figure did not keep leaves the authored selector alone.
     *
     * @param array<string, mixed> $parsed
     */
    private function isPositionedImage(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'img', 'svg' ), true)
            && in_array(CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($element)['position'] ?? '')), array( 'absolute', 'fixed' ), true);
    }

    /** @param list<string> $leafFigureClasses */
    private function projectImageFigureSubjectSelector(string $selector, array $parsed, DOMElement $element, AuthorStylesheetProjectionContext $context, bool $namesOnlyPositionedImages, array $leafFigureClasses): ?string
    {
        $tagName = strtolower($element->tagName);
        if ( 'img' !== $tagName && 'svg' !== $tagName ) {
            return null;
        }
        $leafMarker = $context->selectorProjections->imageFigure($context->pathOf($element))['leafMarker'] ?? '';
        if ( '' !== $leafMarker ) {
            // The source figure survives as the outer box; all declarations
            // (including important margins) still belong to its image leaf.
            $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
            return NativeImageLeafPresentation::selectors(':where(.' . $leafMarker . ').wp-block-image', $this->selectorSpecificityShims($parsed, $context) . $suffix);
        }
        $compounds = $parsed['compounds'];
        $subject = CssSelectorCompoundInspector::rightmost($compounds);
        // Only an explicit type subject can use the existing type-span rewrite;
        // an img nested in :where() must remain a leaf selector.
        $positionedTypeSubject = $namesOnlyPositionedImages
            && 1 === preg_match('/^' . preg_quote($tagName, '/') . '\b/i', substr($selector, (int) ($parsed['rightmost_compound_span']['start'] ?? 0)));
        $linkSpan = $this->imageParentLinkSpan($selector, $parsed, $element, $context);
        // A typeless subject (`.brand .logo`) already reaches the figure that
        // kept the image's classes, unless it reached the image through the
        // link the figure now wraps.
        $typelessThroughLink = null !== $linkSpan && null === ($subject['type'] ?? null) && ! ($subject['universal'] ?? false);
        if ( ( $tagName !== strtolower((string) ($subject['type'] ?? '')) && ! $typelessThroughLink )
            || ( array() === ($subject['classes'] ?? array()) && array() === ($subject['ids'] ?? array())
                && ! $positionedTypeSubject )
            || array() !== ($subject['attributes'] ?? array())
        ) {
            return null;
        }
        $path = $context->pathOf($element);
        $figure = $context->selectorProjections->imageFigure($path);
        // An image whose link carried an id already follows its own semantic
        // marker onto the figure; that route also drops the link ancestry.
        if ( null === $figure || '' !== $context->selectorProjections->imageWrapperMarker($path)
            || ( $typelessThroughLink && ! $figure['linked'] )
        ) {
            return null;
        }
        foreach ( $subject['classes'] as $class ) {
            if ( ! in_array($class, $figure['classes'], true) ) {
                return null;
            }
        }
        foreach ( $subject['ids'] as $id ) {
            if ( $id !== $figure['anchor'] ) {
                return null;
            }
        }
        $projected = $this->projectImageSelector($selector, $parsed, $context, true);

        // The link that wrapped the image now sits inside the figure. The
        // compound right above the subject that named that link becomes a
        // `:has(> link)` condition on the figure, so the rule keeps its
        // source weight and stays bound to images inside that link.
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        if ( $figure['linked'] && null !== $linkSpan && is_array($rightmost) ) {
            // Spans index the untrimmed selector text, so keep its
            // surrounding whitespace where it was.
            $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : rtrim(substr($selector, $parsed['pseudo_state_suffix_span']['start']));
            $end = strlen(rtrim($projected));
            $trailing = substr($projected, $end);
            // Everything before the subject may have grown in the projection.
            $ancestors = $this->loweredAncestorSpans($parsed, $context);
            $head = $this->replaceSelectorSpans(substr($selector, 0, $linkSpan['start']), array_filter($ancestors, static fn (int $start): bool => $start < $linkSpan['start'], ARRAY_FILTER_USE_KEY));
            $start = strlen($this->replaceSelectorSpans(substr($selector, 0, (int) $rightmost['start']), $ancestors));
            $core = substr($projected, $start, $end - $start);
            if ( '' !== $suffix && str_ends_with($core, $suffix) ) {
                $core = substr($core, 0, -strlen($suffix));
            } else {
                $suffix = '';
            }
            $link = substr($selector, $linkSpan['start'], $linkSpan['end'] - $linkSpan['start']);
            $projected = $head . $core . ':has(> ' . $link . ')' . $suffix . $trailing;
        }

        if ( $positionedTypeSubject && array() === $subject['classes'] && array() === $subject['ids'] && array() !== $leafFigureClasses ) {
            if ( 1 === preg_match('/::|:(?:before|after|first-line|first-letter)\b/i', $projected) ) {
                return null;
            }
            $projected .= ':not(:where(' . implode(',', array_map(static fn (string $class): string => '.' . CssIdent::escape($class), $leafFigureClasses)) . '))';
        }

        if ( ! (new CoreSelectorScoping())->selectorIsScoped($projected) ) {
            $context->evidence->recordUnscopedCoreSelectorDrop($selector, 'no_importer_class_for_core_image_projection');
            return null;
        }

        return $projected;
    }

    /**
     * The span of the compound that names a source image's parent link,
     * when that compound sits right above the image subject (`.brand .logo`,
     * `a > img`). core/image moves the link inside the image's figure, so
     * ancestry through that compound no longer reaches the saved image.
     * A typeless compound must name the link by class.
     *
     * @param array<string, mixed> $parsed
     * @return array{start: int, end: int}|null
     */
    private function imageParentLinkSpan(string $selector, array $parsed, DOMElement $image, AuthorStylesheetProjectionContext $context): ?array
    {
        $index = count($parsed['compounds']) - 2;
        $link = $parsed['compounds'][$index] ?? null;
        $parent = $image->parentNode;
        if ( ! is_array($link) || ! $parent instanceof DOMElement || 'a' !== strtolower($parent->tagName)
            || ! in_array($parsed['combinators'][$index] ?? '', array( ' ', '>' ), true)
            || ! in_array(strtolower((string) ($link['type'] ?? 'a')), array( 'a', '' ), true)
            || ( null === ($link['type'] ?? null) && array() === $link['classes'] )
        ) {
            return null;
        }
        // Classes name the link only where its saved inner link kept them: a
        // link lowered to a group carries them on that group instead.
        if ( array() !== $link['classes'] ) {
            $figure = $context->selectorProjections->imageFigure($context->pathOf($image));
            if ( null === $figure || ! $figure['linked'] || array() !== array_diff($link['classes'], $figure['linkClasses']) ) {
                return null;
            }
        }
        // Spans line up with the parsed compounds only when measured on the
        // text parse() read; a wholly `:where()`-wrapped selector shifts them.
        $argument = CssSelectorMatcher::whollyZeroedArgument($selector) ?? array( 'selector' => $selector, 'offset' => 0 );
        $span = CssSelectorTokenizer::tokenize($argument['selector'])['compound_spans'][$index] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        // The compound (with its own ancestry) must name this link, not an
        // outer element the descendant combinator also reaches.
        $prefix = array(
            'supported' => true,
            'compounds' => array_slice($parsed['compounds'], 0, $index + 1),
            'combinators' => array_slice($parsed['combinators'], 0, $index),
        );
        if ( ! CssSelectorMatcher::matches($parent, $prefix)['matches'] ) {
            return null;
        }
        return array( 'start' => $argument['offset'] + (int) $span['start'], 'end' => $argument['offset'] + (int) $span['end'] );
    }

    /** Keep ancestor states intact when only the image link's identity moved. */
    private function projectImageLinkIdentitySelector(string $selector, AuthorStylesheetProjectionContext $context): string
    {
        $markers = $context->selectorProjections->imageLinkMarkers();
        if ( array() === $markers ) {
            return $selector;
        }
        $state = CssSyntaxScanner::state();
        $replacements = array();
        for ( $offset = 0; $offset < strlen($selector); ) {
            if ( '#' === $selector[$offset] && '' === $state['quote'] && ! $state['comment'] && 0 === $state['brackets']
                && preg_match('/\G#([A-Za-z][A-Za-z0-9_-]*)/', $selector, $match, 0, $offset)
                && isset($markers[$match[1]])
            ) {
                $end = $offset + strlen($match[0]);
                // A non-ASCII or escaped suffix belongs to the same CSS ID.
                // Do not rewrite a safe-ID prefix of that different token.
                if ( isset($selector[$end]) && ('\\' === $selector[$end] || ord($selector[$end]) >= 128) ) {
                    $offset = $end;
                    continue;
                }
                $replacements[$offset] = array(
                    'end' => $end,
                    'value' => ':where(.' . $markers[$match[1]] . '):not(#' . $context->authorStyles->idSpecificityShim() . ')',
                );
                $offset = $end;
                continue;
            }
            $next = CssSyntaxScanner::consume($selector, $offset, $state);
            if ( null === $next ) {
                return $selector;
            }
            $offset = $next;
        }
        return $this->replaceSelectorSpans($selector, $replacements);
    }

    /**
     * Core's captured navigation rules already address the runtime DOM. Keep
     * them together at source weight, including dormant responsive overlay
     * rules: projecting only the matching item rules would invert that cascade.
     */
    private function isNativeCoreNavigationSelector(string $selector, AuthorStylesheetProjectionContext $context): bool
    {
        if (!str_contains($selector, '.wp-block-navigation')) return false;
        $syntax = preg_replace('/\.(?:wp-block-navigation[\w-]*|is-menu-open|disable-default-overlay)(?![\w-])/', '', $selector);
        $syntax = preg_replace('/:(?:where|not)\b/', '', (string) $syntax);
        if ('' !== trim((string) $syntax, " \t\r\n()>+~*")) return false;
        foreach ($context->authorStyles->sourceBody()->getElementsByTagName('nav') as $nav) {
            if (!SourceDom::hasClass($nav, 'wp-block-navigation')) continue;
            foreach ($nav->getElementsByTagName('li') as $item) {
                if ('' !== $context->selectorProjections->navigationSubject($context->pathOf($item))) return true;
            }
        }
        return false;
    }

    /**
     * @param bool $subjectArms Whether a context-free control arm may address
     *        its carriers through subject classes (see contextFreeSubject()).
     *        Only rules whose declarations the button projection never splits
     *        per element pass true.
     * @param bool $semanticSubjectArms The same for semantic arms.
     */
    public function rewriteSelectorPreludeOnce(string $prelude, AuthorStylesheetProjectionContext $context, bool $controlWrapper = false, bool $subjectArms = false, bool $semanticSubjectArms = false): string
    {
        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            return $prelude;
        }
        $rewritten = array();
        foreach ( $selectors as $selector ) {
            array_push($rewritten, ...$this->rememberedSelectorArms($context->selectorProjections->withoutSparedInside($selector), $context, $controlWrapper, $subjectArms, $semanticSubjectArms));
            // A restated wrapper fold moved the wrapper's classes and id onto
            // its child; the compound arm keeps the selector's matches. It
            // projects like any authored selector, in the same rule.
            foreach ( $context->selectorProjections->restatedSelectorArms($selector) as $arm ) {
                array_push($rewritten, ...$this->rememberedSelectorArms($arm, $context, $controlWrapper, $subjectArms, $semanticSubjectArms));
            }
        }
        $projected = implode(',', array_values(array_unique($rewritten)));
        if ( $projected !== $prelude && EngineMarker::matchesAny($projected) ) {
            $context->bindings->record($prelude, $projected);
        }

        return $projected;
    }

    /** @return array<int, string> The selector's own arms, without those of folded wrappers and whatever it spares. */
    public function unmovedArms(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        return array_merge(...array_map(static fn (string $arm): array => CssStylesheetTransformer::splitSelectorList($arm) ?? array($arm), $this->rememberedSelectorArms($selector, $context, false, true, true)));
    }

    /**
     * {@see projectSelectorArms()}, once per context, selector and flags,
     * with a colour-only rule apart where its arms differ. The
     * projection reads only the context's settled source analysis, so a
     * repeat yields the same arms. One that recorded a conversion diagnostic
     * is not reused: its repeat records the diagnostic again.
     *
     * @return array<int, string>
     */
    private function rememberedSelectorArms(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): array
    {
        $key = ($controlWrapper ? '1' : '0') . ($subjectArms ? '1' : '0') . ($semanticSubjectArms ? '1' : '0') . ($context->selectorProjections->sparesInnerLinkColors() ? '1' : '0') . $selector;
        $remembered = $this->projectedArms[$context] ??= new \ArrayObject();
        if ( isset($remembered[$key]) ) {
            ++$this->selectorArmProjectionHits;
            return $remembered[$key];
        }
        ++$this->selectorArmProjections;
        $diagnostics = count($context->evidence->conversionDiagnostics());
        $arms = $this->withoutImageFigurePseudoElements($selector, $this->projectSelectorArms($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms), $context);
        $arms = $this->withoutGeneratedCardLinks($selector, $arms, $context);
        $arms = $this->withoutNegatedImageLeaves($selector, $arms, $context);
        $arms = $this->throughCoverContainers($arms, $context);
        $arms = $this->withoutOwnImageLeaves($selector, $arms, $context);
        $arms = $this->withLinkParagraphPositions($selector, $arms, $context);
        $arms = $this->accordionOpenState->withRowDescendants($selector, $arms, $context, fn (string $target): bool => $this->matchesEmittedMarkup($target, $context));
        $arms = $this->withLiveRestingClasses($selector, $arms, $context);
        $arms = $this->withoutRenderedLoginForm($arms, $context);
        if ( count($context->evidence->conversionDiagnostics()) === $diagnostics ) {
            $remembered[$key] = $arms;
        }

        return $arms;
    }

    /** @param array<string, mixed> $parsed */
    private static function namesDeviceControlClass(array $parsed, AuthorStylesheetProjectionContext $context): bool
    {
        $classes = $context->deviceControls()['classes'];
        if ( array() === $classes ) return false;
        foreach ( $parsed['compounds'] ?? array() as $compound ) {
            foreach ( $compound['classes'] ?? array() as $class ) if ( isset($classes[$class]) ) return true;
        }
        return false;
    }

    /**
     * The given classes a selector names on an ancestor of its subject. A
     * sibling is not around the subject.
     *
     * @param array<string, mixed> $parsed
     * @param list<string> $classes
     * @return list<string>
     */
    private static function ancestorClasses(array $parsed, array $classes): array
    {
        $found = array();
        foreach ( $parsed['compounds'] ?? array() as $index => $compound ) {
            if ( in_array($parsed['combinators'][$index] ?? '', array( ' ', '>' ), true) ) array_push($found, ...array_intersect($classes, array_map('strval', $compound['classes'] ?? array())));
        }
        return array_values(array_unique($found));
    }

    /** An arm that applies only where its subject also matches $condition, at no weight. */
    private static function withCondition(string $arm, string $condition): string
    {
        return preg_replace_callback('/\\s*((?:::[\\w-]+(?:\\([^()]*\\))?|:(?:before|after|first-line|first-letter))*)$/iD', static fn (array $match): string => ':where(' . $condition . ')' . $match[1], $arm, 1) ?? $arm;
    }

    /**
     * A captured press takes some classes off an element, and the theme
     * replays that. A marker arm stands for the elements a selector matched
     * before the press, so it keeps such a class as a live condition of no
     * specificity: a rule for the resting state ends with that state. So does
     * a rule reading a class of an ancestor that another device does not have.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withLiveRestingClasses(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        $resting = $context->restingPanelClasses();
        $swapped = $context->swappedDeviceClasses();
        $deviceClasses = array_map('strval', array_keys($context->deviceControls()['classes']));
        if ( array() === $resting && array() === $swapped && array() === $deviceClasses ) return $arms;
        $host = CssSelectorMatcher::pseudoElementHost($selector);
        $parsed = $host['parsed'] ?? $context->sourceStyles->parsedSelector($selector);
        $live = array();
        foreach ( $parsed['compounds'] ?? array() as $index => $compound ) {
            $named = array_map('strval', $compound['classes'] ?? array());
            array_push($live, ...array_intersect($resting, $named));
            // The subject and its siblings are not around the marked element.
            if ( in_array($parsed['combinators'][$index] ?? '', array( ' ', '>' ), true) ) array_push($live, ...array_intersect(array_merge($swapped, $deviceClasses), $named));
        }
        foreach ( array_unique($live) as $class ) {
            $name = CssIdent::compoundClassSelector(array($class));
            foreach ( $arms as $index => $arm ) {
                if ( 1 === preg_match('/' . preg_quote($name, '/') . '(?![\\w-])/', $arm) ) continue;
                $arms[$index] = self::withCondition($arm, $name . ',' . $name . ' *');
            }
        }
        return $arms;
    }

    /**
     * Lead a child selector through the boxes core/cover puts between a source
     * panel and its children.
     *
     * The panel's children sit in the cover's inner container, and in a layout
     * group inside it when the panel was a flex or grid box. Neither box
     * weighs anything in the selector. The container, the background image and
     * the overlay are children no source rule named: a rule that would
     * reach them (`.hero > *`, `.hero > :first-child`) steps aside.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function throughCoverContainers(array $arms, AuthorStylesheetProjectionContext $context): array
    {
        if ( ! $context->emits('wp-block-cover__inner-container') ) {
            return $arms;
        }
        $container = '>:where(.wp-block-cover__inner-container)>';
        $layout = ':where(.' . CoverPattern::LAYOUT_CLASS . ')';
        $guards = array( ':where(.wp-block-cover__image-background,.wp-block-cover__background,.wp-block-cover__inner-container)', $layout );
        $matches = fn (string $target): bool => $this->matchesEmittedMarkup(self::restingSelector($target), $context);
        $projected = array();
        foreach ( $arms as $arm ) {
            foreach ( str_contains($arm, '>') ? CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) : array( $arm ) as $selector ) {
                // Each path resumes after the edge it was led through, so a
                // cover inside a cover is followed too.
                $paths = array( array( $selector, 0, false ) );
                while ( array() !== $paths ) {
                    list( $target, $from, $led ) = array_shift($paths);
                    $tokens = CssSelectorTokenizer::tokenize($target);
                    for ( $index = $from; $index < count($tokens['combinators']); ++$index ) {
                        $host = substr($target, 0, (int) $tokens['compound_spans'][$index]['end']);
                        $child = $tokens['compounds'][$index + 1];
                        if ( '>' !== $tokens['combinators'][$index] || str_contains($child, 'wp-block-cover__') || ! $matches($host . ':where(.wp-block-cover)') ) {
                            continue;
                        }
                        $rest = substr($target, (int) $tokens['compound_spans'][$index + 1]['end']);
                        foreach ( array( $container => 1, $container . $layout . '>' => 2 ) as $boxes => $steps ) {
                            $item = self::unlessMatching($child, $guards, fn (string $guarded): bool => $matches($host . $boxes . $guarded));
                            if ( $matches($host . $boxes . $item) ) {
                                $paths[] = array( $host . $boxes . $item . $rest, $index + $steps + 1, true );
                            }
                        }
                        $target = $host . '>' . self::unlessMatching($child, $guards, fn (string $guarded): bool => $matches($host . '>' . $guarded)) . $rest;
                        $tokens = CssSelectorTokenizer::tokenize($target);
                    }
                    if ( ! $led || $matches($target) ) {
                        $projected[] = $target;
                    }
                }
            }
        }

        return array_values(array_unique($projected));
    }

    /**
     * $compound without the elements each guard names, for the guards it reaches.
     *
     * @param array<int, string>     $guards
     * @param callable(string): bool $matches
     */
    private static function unlessMatching(string $compound, array $guards, callable $matches): string
    {
        $end = CssStylesheetTransformer::pseudoElementOffset($compound) ?? strlen($compound);
        $guarded = substr($compound, 0, $end);
        foreach ( $guards as $guard ) {
            if ( $matches($guarded . $guard) ) {
                $guarded .= ':not(' . $guard . ')';
            }
        }

        return $guarded . substr($compound, $end);
    }

    /** The elements $selector can name, whatever their state and whichever of their pseudo-elements it paints. */
    private static function restingSelector(string $selector): string
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $resting = '';
        foreach ( $tokens['compounds'] as $index => $compound ) {
            $compound = substr($compound, 0, CssStylesheetTransformer::pseudoElementOffset($compound));
            $state = CssSyntaxScanner::state();
            $parts = array( '' );
            for ( $offset = 0; $offset < strlen($compound); $offset = $next ) {
                if ( CssSyntaxScanner::isTopLevel($state) && str_contains(':.#[', $compound[$offset]) ) {
                    $parts[] = '';
                }
                $next = CssSyntaxScanner::consume($compound, $offset, $state) ?? strlen($compound);
                $parts[count($parts) - 1] .= substr($compound, $offset, $next - $offset);
            }
            $parts = array_filter($parts, static fn (string $part): bool => ! str_starts_with($part, ':') || 1 !== preg_match(self::STATE_PSEUDO_CLASS_PATTERN, $part));
            $compound = implode('', $parts);
            $resting .= ( $index > 0 ? $tokens['combinators'][$index - 1] : '' ) . ( '' === $compound ? '*' : $compound );
        }

        return $tokens['supported'] ? $resting : $selector;
    }

    /**
     * WordPress prints its login form with bare `p`, `label` and `input` tags
     * and the classes `input` and `button`. The rules of the source form reach
     * those parts through their own arms, so a rule left naming such a tag or
     * class was written for other elements and stays off them. Routes share
     * their stylesheets, so the rules of every page of the site do.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withoutRenderedLoginForm(array $arms, AuthorStylesheetProjectionContext $context): array
    {
        if ( ! $context->selectorProjections->rendersLoginForm() && true !== $context->authorStyles->siteSelectorPruner?->hasPasswordField ) {
            return $arms;
        }
        $guarded = array();
        foreach ( $arms as $arm ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) as $target ) {
                $spans = CssSelectorTokenizer::tokenize($target)['compound_spans'];
                $start = array() === $spans ? 0 : (int) $spans[count($spans) - 1]['start'];
                $guarded[] = substr($target, 0, $start) . preg_replace('/^(?:(?:p|label|input)(?![\w-])|(?=[.\[])(?:[.][\w-]+)*?[.](?:input|button|button-primary)(?![\w-])|(?=\[))/i', '$0:not(:where(.wp-block-loginout *))', substr($target, $start), 1);
            }
        }
        return $guarded;
    }

    /**
     * Keep a link selector's arms off the link a card's text now holds.
     *
     * The source link stood around the card. Its destination moved onto a
     * generated `<a>` inside the card's title ({@see LinkWrapperPropagator::propagateStretchedLink()}),
     * where an author rule for links inside the card (`.panel a`) reaches it,
     * although it painted nothing there in the source. A rule that matched
     * the source link itself (`main section a`) still paints the group that
     * link became. One constant zero-specificity guard covers every card.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withoutGeneratedCardLinks(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        if ( ! $this->reachesGeneratedCardLink($selector, $context) ) {
            return $arms;
        }
        // An image under a covering link carries that source link itself.
        $guard = ':not(:where(.' . LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS . ':not(.wp-block-image)>a))';
        $link = '/^(?::is\(a,:where\(\.' . preg_quote(EngineMarker::subjectTagClass('a'), '/') . ':not\(\.blocks-engine-role-control\)\)\)|a(?![\w.-]))/i';
        $guarded = array();
        foreach ( $arms as $arm ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) as $target ) {
                $spans = CssSelectorTokenizer::tokenize($target)['compound_spans'];
                $start = array() === $spans ? 0 : (int) $spans[count($spans) - 1]['start'];
                $guarded[] = substr($target, 0, $start) . preg_replace($link, '$0' . $guard, substr($target, $start), 1);
            }
        }
        return $guarded;
    }

    /**
     * Whether a source selector for links would match a link inside the text
     * of a stretched card, and outweigh the paint that link inherits.
     *
     * The generated link inherits at the weight of core's link colour control,
     * so only a selector of at least that weight has to step aside. A bare
     * `a`, with or without a state, is the site's link default and stays as
     * authored. So do focus rules: the generated link is what takes focus.
     */
    private function reachesGeneratedCardLink(string $selector, AuthorStylesheetProjectionContext $context): bool
    {
        if ( ! $context->emits(LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS) ) {
            return false;
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $last = count($tokens['compounds']) - 1;
        if ( $last < 1 || ! in_array($tokens['combinators'][$last - 1] ?? null, array( ' ', '>' ), true) ) {
            return false;
        }
        $subject = CssSelectorMatcher::parse($tokens['compounds'][$last]);
        $compound = $subject['compounds'][0] ?? array();
        if ( ! ( $subject['supported'] ?? false ) || 'a' !== strtolower((string) ( $compound['type'] ?? '' ))
            || array() !== ( $compound['classes'] ?? array() ) || array() !== ( $compound['ids'] ?? array() )
            || array() !== array_diff(array_column($compound['attributes'] ?? array(), 'name'), array( 'href' ))
        ) {
            return false;
        }
        $container = rtrim(substr($selector, 0, (int) $tokens['compound_spans'][$last]['start']), " \t\n\r\f>");
        $resting = preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $container) ?? $container;
        $parsed = $context->sourceStyles->parsedSelector($resting);
        if ( ! ( $parsed['supported'] ?? false ) ) {
            return false;
        }
        $weight = CssSelectorMatcher::specificityCounts($parsed);
        if ( 0 === $weight['ids'] && 0 === $weight['classes'] && $resting === $container
            && 0 === CssSelectorMatcher::specificityCounts($subject)['classes'] ) {
            return false;
        }
        foreach ( $this->matchingSourceElements($resting, $parsed, $context) as $element ) {
            if ( $context->selectorProjections->holdsStretchedLink($context->authorStyles->sourcePath($element)) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A replaced element renders no `::before`/`::after`, but the figure
     * core/image wraps around it does, and that figure wears the image's
     * classes and id. When a pseudo-element rule has a source image among its
     * subjects, keep its arms off image figures, except one that is the box
     * of a source wrapper (`<figure>`, `<picture>`) the rule can name. One
     * constant zero-specificity guard covers them all, so the rule's other
     * subjects keep it and the selector does not grow with the page.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withoutImageFigurePseudoElements(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        $pseudoElement = '/:{1,2}(?:before|after)\s*$/i';
        if ( ! $context->emits('wp-block-image') || 1 !== preg_match($pseudoElement, $selector) ) {
            return $arms;
        }
        $origin = (string) preg_replace(array( $pseudoElement, self::STATE_PSEUDO_CLASS_PATTERN ), '', $selector);
        if ( 1 === preg_match('/(?:^|[\s>+~])$/', $origin) ) {
            $origin .= '*';
        }
        $parsed = $context->sourceStyles->parsedSelector($origin);
        if ( ! $parsed['supported'] ) {
            return $arms;
        }
        // A universal reset (`*::before{box-sizing:…}`) draws nothing by
        // itself: it matters only to an image some rule gives content.
        $universal = self::hasBareUniversalSubject($parsed);
        $matches = $this->matchingSourceElements($origin, $parsed, $context);
        $reachesImageFigure = false;
        foreach ( $matches as $element ) {
            if ( in_array(strtolower($element->tagName), array( 'img', 'svg' ), true)
                && '' === ($context->selectorProjections->imageFigure($context->pathOf($element))['leafMarker'] ?? '')
                && ( ! $universal || $this->styleResolver->mayGeneratePseudoElementBox($element) ) ) {
                $reachesImageFigure = true;
                break;
            }
        }
        if ( ! $reachesImageFigure ) {
            return $arms;
        }
        $excluded = '.wp-block-image';
        foreach ( $matches as $element ) {
            if ( $element->getElementsByTagName('img')->length > 0 ) {
                $excluded = '.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS
                    . ':not(.' . SourceBlockAttributeProjector::GENERATED_CONTENT_IMAGE_HOST_CLASS . ')';
                break;
            }
        }
        $guard = ':not(:where(' . $excluded . '))';
        $guarded = array();
        foreach ( $arms as $arm ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) as $target ) {
                $compounds = CssSelectorMatcher::parse((string) preg_replace($pseudoElement, '', $target))['compounds'] ?? array();
                $type = strtolower((string) (CssSelectorCompoundInspector::rightmost($compounds)['type'] ?? ''));
                $guarded[] = in_array($type, array( '', 'figure' ), true)
                    ? (string) preg_replace($pseudoElement, $guard . '$0', $target)
                    : $target;
            }
        }
        return $guarded;
    }

    /**
     * Keep `img:not(.loaded)` off the images that carried `loaded`.
     *
     * core/image saves an image's classes and id on its figure, so the `<img>`
     * inside no longer has them and every image would match the negation: a
     * gallery that hides photos until they load would hide all of them for good.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withoutNegatedImageLeaves(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        $negation = '/:not\(\s*([.#][\w-]+(?:\s*,\s*[.#][\w-]+)*)\s*\)/';
        if ( ! str_contains($selector, ':not(') || ! $context->emits('wp-block-image') ) {
            return $arms;
        }
        $guarded = array();
        foreach ( $arms as $arm ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) as $target ) {
                $spans = CssSelectorTokenizer::tokenize($target)['compound_spans'];
                $span = $spans[count($spans) - 1] ?? array( 'start' => 0, 'end' => strlen($target) );
                $subject = substr($target, (int) $span['start'], (int) $span['end'] - (int) $span['start']);
                $leaves = array();
                if ( 1 === preg_match('/^img(?![\w-])/i', $subject) && ! str_contains($subject, '::') && preg_match_all($negation, $subject, $negated) > 0 ) {
                    foreach ( array_unique(preg_split('/\s*,\s*/', implode(',', $negated[1])) ?: array()) as $name ) {
                        if ( $this->imageFigureTookName($name, $context) ) {
                            $leaves[] = NativeImageLeafPresentation::selectors($name . '.wp-block-image');
                        }
                    }
                }
                $guarded[] = array() === $leaves ? $target
                    : substr_replace($target, ':not(:where(' . implode(',', $leaves) . '))', (int) $span['end'], 0);
            }
        }
        return $guarded;
    }

    /**
     * Keep `.x img` off an image that carried `x` itself.
     *
     * An image is never its own descendant, but core/image saves its classes
     * and id on the figure around it. Every opacity, filter, mask or border of
     * the rule would then apply to the figure and again to the image inside.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withoutOwnImageLeaves(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        if ( 1 !== preg_match('/[\s>+~]img(?![\w-])/i', $selector) || ! $context->emits('wp-block-image') ) {
            return $arms;
        }
        $guarded = array();
        foreach ( $arms as $arm ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm ) as $target ) {
                $tokens = CssSelectorTokenizer::tokenize($target);
                $last = count($tokens['compounds']) - 1;
                $names = array();
                if ( $last > 0 && 1 === preg_match('/^img(?![\w-])/i', $tokens['compounds'][$last]) && ! str_contains($target, '.wp-block-image') ) {
                    preg_match_all('/[.#][\w-]+/', implode(' ', array_slice($tokens['compounds'], 0, $last)), $ancestors);
                    $names = array_filter(array_unique($ancestors[0]), fn (string $name): bool => $this->imageFigureTookName($name, $context) && ! $this->matchesImageNamed($selector, $name, $context));
                }
                $leaves = array_map(static fn (string $name): string => NativeImageLeafPresentation::selectors($name . '.wp-block-image'), $names);
                $guarded[] = array() === $leaves ? $target
                    : substr_replace($target, ':not(:where(' . implode(',', $leaves) . '))', (int) $tokens['compound_spans'][$last]['end'], 0);
            }
        }
        return $guarded;
    }

    /**
     * Read a link's position (`.list a:nth-child(2) time`) where the link had it.
     *
     * A loose link lowered into its own paragraph is that paragraph's only
     * child, so every such link would be first and last. The paragraph stands
     * where the link stood: it takes the position over, and the authored arm
     * stays off links in such a paragraph. Neither adds specificity.
     *
     * @param array<int, string> $arms
     * @return array<int, string>
     */
    private function withLinkParagraphPositions(string $selector, array $arms, AuthorStylesheetProjectionContext $context): array
    {
        $class = SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS;
        if ( 1 !== preg_match('/:(?:first|last|only|nth(?:-last)?)-(?:child|of-type)/i', $selector) || ! $context->emits($class) ) {
            return $arms;
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $combinators = array_map(static fn (mixed $combinator): string => trim((string) $combinator), $tokens['combinators'] ?? array());
        $last = count($tokens['compounds']) - 1;
        foreach ( $tokens['compounds'] as $index => $compound ) {
            $before = $combinators[$index - 1] ?? '';
            // A direct child's own arm, and sibling combinators, move the position themselves.
            if ( ( '>' === $before && $index === $last ) || in_array($before, array( '+', '~' ), true) || in_array($combinators[$index] ?? '', array( '+', '~' ), true) ) {
                continue;
            }
            $split = self::splitChildIndexedPseudoClasses($compound, true);
            if ( null === $split || '' === $split[1] || 1 !== preg_match('/^(?:a(?![\w-])|[.#\[])/i', $split[0]) ) {
                continue;
            }
            [ $subject, $position ] = $split;
            $carrier = ':where(.' . $class . ')';
            $span = $tokens['compound_spans'][$index];
            $inCarrier = static fn (string $at): string => substr($selector, 0, $span['start']) . $at . '>' . $subject . substr($selector, $span['end']);
            // A state (`:hover`) is not part of the emitted markup.
            $resting = $inCarrier($carrier);
            if ( ! $this->matchesEmittedMarkup(preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $resting) ?? $resting, $context) ) {
                continue;
            }
            foreach ( $arms as $at => $arm ) {
                $targets = CssStylesheetTransformer::splitSelectorList($arm) ?? array( $arm );
                foreach ( $targets as &$target ) {
                    $live = CssSelectorTokenizer::tokenize($target);
                    foreach ( array_reverse($live['compounds'], true) as $number => $part ) {
                        $found = str_contains($target, $carrier) ? false : strpos($part, $position);
                        if ( false !== $found ) {
                            $target = substr_replace($target, ':not(:where(.' . $class . '>*))', $live['compound_spans'][$number]['start'] + $found + strlen($position), 0);
                        }
                    }
                }
                unset($target);
                $arms[$at] = implode(',', $targets);
            }
            $moved = $inCarrier($carrier . self::positionAmongLinkParagraphs($position, $class));
            $arms[] = $this->rewriteSourceTagTypes($moved, CssSelectorMatcher::parse($moved), $context);
        }
        return $arms;
    }

    /** A link's `*-of-type` position, counted over links and the paragraphs that hold one. */
    private static function positionAmongLinkParagraphs(string $position, string $class): string
    {
        $links = ' of :where(a,.' . $class . ':has(>a)))';
        return strtr(preg_replace('/:nth-(last-)?of-type\(([^()]*)\)/i', ':nth-$1child($2' . $links, $position) ?? $position, array(
            ':first-of-type' => ':nth-child(1' . $links,
            ':last-of-type' => ':nth-last-child(1' . $links,
            ':only-of-type' => ':nth-child(1' . $links . ':nth-last-child(1' . $links,
        ));
    }

    /** Whether the source rule reaches an image that also carries the class (`.x`) or id (`#x`). */
    private function matchesImageNamed(string $selector, string $name, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( $this->matchingSourceElements($selector, $context->sourceStyles->parsedSelector($selector), $context) as $element ) {
            if ( 'img' === strtolower($element->tagName) && ( '#' === $name[0]
                ? substr($name, 1) === $element->getAttribute('id')
                : in_array(substr($name, 1), preg_split('/\s+/', $element->getAttribute('class')) ?: array(), true) ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether some source image's class (`.x`) or id (`#x`) now sits on its core/image figure. */
    private function imageFigureTookName(string $name, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( $this->matchingSourceElements('img' . $name, $context->sourceStyles->parsedSelector('img' . $name), $context) as $image ) {
            $figure = $context->selectorProjections->imageFigure($context->pathOf($image));
            if ( null !== $figure && ( '#' === $name[0] ? substr($name, 1) === $figure['anchor'] : in_array(substr($name, 1), $figure['classes'], true) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every arm one authored selector projects to, in emission order.
     *
     * @return array<int, string>
     */
    private function projectSelectorArms(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): array
    {
        $openState = $this->projectAccordionOpenState($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
        if ( null !== $openState ) return $openState;
        $labelState = $this->projectNavigationLabelAncestorState($selector, $context);
        if (null !== $labelState) return $labelState;
        $linkState = $this->projectNavigationLinkState($selector, $context);
        if (null !== $linkState) return $linkState;
        if ( $context->selectorProjections->retainsRuntimeOwnedSelector($selector)
            || $this->isNativeCoreNavigationSelector($selector, $context) ) {
            return array(trim($selector));
        }
        // Arms for retained control descendants reached through the
        // control's own source identity. The selector's other
        // projections still follow.
        $arms = $this->projectRetainedControlRootSelector($selector, $context);
        $socialAnchor = SocialAnchorSelectorProjector::project($selector, $context);
        if (null !== $socialAnchor) {
            $arms[] = $socialAnchor;
            return $arms;
        }
        $structuralParsed = $context->sourceStyles->parsedSelector($selector);
        $documentVariantBody = $this->projectDocumentVariantBodySelector($selector, $structuralParsed, $context);
        if ( null !== $documentVariantBody ) {
            $arms[] = $documentVariantBody;
            return $arms;
        }
        if ( $structuralParsed['supported'] ) {
            $hostChildArms = $this->projectInnerHostChildren($selector, $structuralParsed, $context);
            array_push($arms, ...array_values($hostChildArms));
            if ( $this->hasUniversalStructuralLeaf($structuralParsed)
                && ! $this->hasDroppedDataAncestry($selector, $structuralParsed, $context) ) {
                array_push($arms, ...$this->projectLayoutTransparentImageLinks($selector, $structuralParsed, $context));
                $arms[] = $this->rewriteSourceTagTypes($selector, $structuralParsed, $context, $this->innerHostChildGuard($hostChildArms, $context));
                return $arms;
            }
        } else {
            $hostChildArms = array();
        }
        $entrancePose = $this->projectEntrancePoseSelector($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
        if ( null !== $entrancePose ) {
            array_push($arms, ...$entrancePose['arms']);
            if ($entrancePose['complete']) return $arms;
        }
        $runtimeProjection = $this->projectRuntimeAttributeSelector($selector, $context);
        if ( null !== $runtimeProjection ) {
            array_push($arms, ...$runtimeProjection);
            return $arms;
        }
        $pseudoElement = $this->projectPseudoElementSelector($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
        if ( null !== $pseudoElement ) {
            array_push($arms, ...$pseudoElement);
            return $arms;
        }
        $negatedAttributeCarrier = $this->projectNegatedAttributeCarrierSelector($selector, $context, $controlWrapper);
        if ( null !== $negatedAttributeCarrier ) {
            array_push($arms, ...$negatedAttributeCarrier);
            return $arms;
        }
        $selector = $this->projectSourceAttributeNegationStateSelector($selector, $context);
        $parsed = $context->sourceStyles->parsedSelector($selector);
        if ( ! $parsed['supported'] ) {
            $projectedControls = $this->projectUnsupportedFunctionalControlSelector($selector, $context, $controlWrapper);
            $dropdownItem = array() === $projectedControls ? $this->projectOwnerStateDropdownItemSelector($selector, $context) : null;
            if ( array() === $projectedControls ) array_push($arms, ...$this->projectOwnerStateMenuLinkSelectors($selector, $context));
            if ( null !== $dropdownItem ) {
                $arms[] = $dropdownItem;
            } elseif ( array() === $projectedControls ) {
                $arms[] = $this->rewriteSourceTagTypes($this->projectImageLinkIdentitySelector($selector, $context), $parsed, $context);
            } else {
                array_push($arms, ...$projectedControls);
            }
            return $arms;
        }
        $matches = $this->matchingSourceElements($selector, $parsed, $context);
        $restingSelector = trim($context->selectorProjections->withoutCurrentNavigationAttributes($selector));
        if ($restingSelector !== trim($selector)) {
            // An attribute-only ancestor still owns an element at rest.
            $restingSelector = preg_replace('/^\s+/', '* ', $context->selectorProjections->withoutCurrentNavigationAttributes($selector)) ?? $restingSelector;
            if ('' === trim($restingSelector)) $restingSelector = '*';
            $restingParsed = $context->sourceStyles->parsedSelector($restingSelector);
            if ($restingParsed['supported']) foreach ($this->matchingSourceElements($restingSelector, $restingParsed, $context) as $candidate) {
                if ('' !== $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($candidate)) && !in_array($candidate, $matches, true)) $matches[] = $candidate;
            }
        }
        foreach ($matches as $element) {
            if ($context->selectorProjections->isRetainedAuthoredControl($context->pathOf($element))
                && !($parsed['compounds'][count($parsed['compounds']) - 1]['universal'] ?? false)) {
                $arms[] = $this->rewriteSourceTagTypes($selector, $parsed, $context);
                break;
            }
        }
        if ( array() === $matches ) {
            array_push($arms, ...$this->projectDeviceState($selector, $context, $controlWrapper, $subjectArms, $semanticSubjectArms));
            $hostChildGuard = $this->innerHostChildGuard($hostChildArms, $context);
            $dormantControls = $this->projectDormantAncestorControlSelector($selector, $parsed, $context, $controlWrapper, $subjectArms, $hostChildGuard);
            if ( array() !== $dormantControls ) {
                array_push($arms, ...$dormantControls);
                return $arms;
            }
            $arms[] = $this->rewriteSourceTagTypes($selector, $parsed, $context, $hostChildGuard . self::imageLinkPositionExclusion($parsed, $context) . self::sourceResolvedSiblingExclusion($parsed));
            return $arms;
        }

        array_push($arms, ...$this->projectRichTextCarrierDescendantSelector($selector, $parsed, $context, $controlWrapper, $subjectArms, $semanticSubjectArms, $matches));

        // Some lowering paths retain the source leaf inside a paragraph
        // without marking it as a potential standalone inline carrier.
        // The emitted tree is authoritative: add a zero-specificity hop
        // only when that topology actually exists, keeping the source arm
        // for matches that were not wrapped.
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $combinators = $parsed['combinators'] ?? array();
        if ( is_array($rightmost) && '>' === end($combinators) ) {
            $start = (int) $rightmost['start'];
            // A card link pushed down into a block wraps all of that block's
            // source children in one layout-transparent `<a>`, so the child
            // edge now passes through it. Follow that one anchor only.
            $host = rtrim(substr($selector, 0, $start));
            if ( str_ends_with($host, '>') ) {
                $linkChild = rtrim(substr($host, 0, -1)) . ':where(.' . SourceBlockAttributeProjector::PROPAGATED_LINK_CLASS . ')>:where(a)>' . substr($selector, $start);
                if ( $this->matchesEmittedMarkup($linkChild, $context) ) {
                    $arms[] = $linkChild;
                }
            }
        }
        $carrierChild = $this->projectParagraphCarrierChildSelector($selector, $parsed, $context);
        if ( null !== $carrierChild ) {
            $arms[] = $carrierChild;
        }

        $anchorAncestor = $this->projectParagraphAnchorAncestorSelector($selector, $parsed, $context);
        if (null !== $anchorAncestor) $arms[] = $anchorAncestor;

        array_push($arms, ...$this->projectParagraphCarrierSiblingSelectors($selector, $parsed, $context));

        [$navigationArms, $matches] = $this->projectNavigationSubjects($selector, $parsed, $matches, $context);
        array_push($arms, ...$navigationArms);
        if ( array() === $matches ) {
            return $arms;
        }

        [$innerArms, $matches] = $this->projectInnerSubjects($selector, $parsed, $matches, $context, $hostChildArms);
        array_push($arms, ...$innerArms);
        if ( array() === $matches ) {
            return $arms;
        }

        [$attributeAncestryArms, $matches] = $this->projectSourceAttributeAncestrySelector($selector, $parsed, $matches, $context, $controlWrapper);
        array_push($arms, ...$attributeAncestryArms);
        if ( array() === $matches ) {
            return $arms;
        }
        $attributeProjection = $this->projectSourceAttributeSelector($selector, $parsed, $matches, $context, $controlWrapper);
        if ( null !== $attributeProjection ) {
            array_push($arms, ...$attributeProjection);
            return $arms;
        }
        if ( AuthorSelectorSemanticPreparer::isRootChildSelector($parsed) ) {
            array_push($arms, ...$this->projectRootChildSelector($selector, $parsed, $matches, $context));
            return $arms;
        }

        [$tableArms, $matches] = $this->projectTableDescendants($selector, $parsed, $matches, $context);
        array_push($arms, ...$tableArms);
        if ( array() === $matches ) {
            return $arms;
        }

        [$figureArms, $matches, $movedToFigure] = $this->projectImageFigureSubjects($selector, $parsed, $matches, $context);
        array_push($arms, ...$figureArms);
        if ( array() === $matches ) {
            return $arms;
        }
        // The figure arm already gave those images' box to their core/image
        // figure. The authored arm kept for the other matches (an image left
        // in a responsive-media block) must not also reach the figure's own
        // <img>: a positioned leaf would collapse its figure to no height.
        // An arm that kept the declarations on its own leaf moved no box, and
        // the other images still need the authored arm.
        $figureLeafExclusion = ! $movedToFigure
            ? ''
            : ':not(:where(' . implode(',', array_map(static fn (string $path): string => '.wp-block-image' . $path, NativeImageLeafPresentation::LEAF_PATHS)) . '))';

        $navigationRole = $this->projectNavigationRoleSelector($selector, $parsed, $matches, $context);
        if ( null !== $navigationRole ) {
            $arms[] = $navigationRole;
            return $arms;
        }

        array_push($arms, ...$this->projectMarkerCarriers($selector, $parsed, $matches, $context, $controlWrapper, $subjectArms, $semanticSubjectArms, $figureLeafExclusion . $this->innerHostChildGuard($hostChildArms, $context)));
        return $arms;
    }

    /**
     * Arms for a child or descendant rule whose ancestor is a RichText
     * carrier addressed by class or id (`.fx > *`, `.fx .label`).
     *
     * A RichText carrier replaces its source element with a `<mark>` that
     * no longer has the source classes or id, so the authored ancestor
     * compound stops matching while the carrier's inline descendants stay
     * inside it. The ancestor is projected like a pseudo-element host:
     * through the same pipeline as a rule on its own, keeping only its
     * RichText arms, which carry its specificity. The combinator and subject
     * follow unchanged, with source tags rewritten as on any other arm. A
     * type-only ancestor needs nothing here: the lowered span bridge already
     * reaches the carrier.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return list<string>
     */
    private function projectRichTextCarrierDescendantSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms, array $matches): array
    {
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $combinators = $parsed['combinators'] ?? array();
        $combinator = end($combinators);
        $compounds = $parsed['compounds'] ?? array();
        $hostCompound = $compounds[count($compounds) - 2] ?? null;
        if ( ! is_array($rightmost) || ! in_array($combinator, array( '>', ' ' ), true) || ! is_array($hostCompound)
            || ( array() === ($hostCompound['classes'] ?? array()) && array() === ($hostCompound['ids'] ?? array()) ) ) {
            return array();
        }
        // Only a match held by a RichText carrier needs an arm; find one
        // before matching the ancestor selector itself.
        $holdsCarrierDescendant = false;
        foreach ( $matches as $match ) {
            for ( $ancestor = $match->parentNode; $ancestor instanceof DOMElement && ! $holdsCarrierDescendant; $ancestor = '>' === $combinator ? null : $ancestor->parentNode ) {
                $holdsCarrierDescendant = '' !== $context->selectorProjections->richTextMarker($context->authorStyles->sourcePath($ancestor));
            }
            if ( $holdsCarrierDescendant ) {
                break;
            }
        }
        if ( ! $holdsCarrierDescendant ) {
            return array();
        }
        $start = (int) $rightmost['start'];
        $host = rtrim(substr($selector, 0, $start));
        $host = '>' === $combinator ? rtrim(substr($host, 0, -1)) : $host;
        $subject = substr($selector, $start);
        $subjectParsed = $context->sourceStyles->parsedSelector($subject);
        if ( '' === $host || ! $context->sourceStyles->parsedSelector($host)['supported'] || ! $subjectParsed['supported'] ) {
            return array();
        }
        $projectedSubject = $this->rewriteSourceTagTypes($subject, $subjectParsed, $context);
        $arms = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($this->rewriteSelectorPreludeOnce($host, $context, $controlWrapper, $subjectArms, $semanticSubjectArms)) ?? array() as $target ) {
            // The host's authored arm names the role only to stay off carriers.
            $carrier = (string) preg_replace('/:not\(:where\([^()]*\)\)/', '', $target);
            if ( str_contains($carrier, 'blocks-engine-role-richtext') || str_contains($carrier, 'blocks-engine-richtext-marker') ) {
                $arms[] = $target . ('>' === $combinator ? '>' : ' ') . $projectedSubject;
            }
        }
        return $arms;
    }

    /**
     * A lone class subject that only capture-created document variant roots
     * match addresses the body those roots stand in for.
     *
     * @param array<string, mixed> $structuralParsed
     */
    private function projectDocumentVariantBodySelector(string $selector, array $structuralParsed, AuthorStylesheetProjectionContext $context): ?string
    {
        $subject = $structuralParsed['compounds'][0] ?? array();
        if (($structuralParsed['supported'] ?? false) && 1 === count($structuralParsed['compounds'] ?? array())
            && null === ($subject['type'] ?? null) && !($subject['universal'] ?? false)
            && array() !== ($subject['classes'] ?? array())
            && array() === array_merge($subject['ids'] ?? array(), $subject['attributes'] ?? array(), $subject['not'] ?? array(), $subject['any'] ?? array(), $subject['has'] ?? array())
            && null === ($subject['nth_child'] ?? null) && !($subject['first_child'] ?? false) && !($subject['last_child'] ?? false) && !($subject['root'] ?? false)
            && null === ($structuralParsed['pseudo_state_suffix_span'] ?? null)
            && CssSelectorMatcher::matches($context->authorStyles->sourceBody(), $structuralParsed)['matches']) {
            $subjects = $this->matchingSourceElements($selector, $structuralParsed, $context);
            if (array() !== $subjects && array() === array_filter($subjects, static fn(DOMElement $element): bool => !SourceDom::isDocumentVariantRoot($element))) {
                // Capture-created variant roots stand in for a body; they
                // must not turn canvas paint into an opaque content layer.
                // Keep the real body's state and the authored specificity.
                return ':where(body)' . trim($selector);
            }
        }
        return null;
    }

    /**
     * Captured entrance attributes are written by the engine replay,
     * not by the removed source script. Project the resting subject but
     * keep its live pose predicate rather than freezing the after pose
     * into an attribute-state marker.
     * Stylesheet selector arms can include whitespace before the brace.
     *
     * A selector can also match subjects that never replay: a device copy
     * whose document saw no entrance shares its rule with the copy that did.
     * The live arms then name only the replay owners, and the caller still
     * projects the captured pose of the others.
     *
     * @return array{arms: array<int, string>, complete: bool}|null
     */
    private function projectEntrancePoseSelector(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): ?array
    {
        if (preg_match('/(:not\(\s*\[\s*(data-[a-z0-9_-]+)(?:\s*[~|^$*]?=\s*(?:"[^"]*"|\'[^\']*\'|[^\]\\s]+))?\s*\]\s*\))$/i', rtrim($selector), $pose)) {
            $base = substr(rtrim($selector), 0, -strlen($pose[1]));
            $baseParsed = CssSelectorMatcher::parse($base);
            $subjects = $this->matchingSourceElements($base, $baseParsed, $context);
            // A custom source host may already have been normalized. Its
            // descendant's retained ID still identifies the replay owner.
            if (array() === $subjects && isset($baseParsed['rightmost_compound_span']['start'])) {
                $leaf = substr($base, (int) $baseParsed['rightmost_compound_span']['start']);
                $leafParsed = CssSelectorMatcher::parse($leaf);
                if (str_contains($leaf, '#')) {
                    $base = $leaf;
                    $subjects = $this->matchingSourceElements($base, $leafParsed, $context);
                }
            }
            $driven = array_filter($subjects, static function (DOMElement $element) use ($pose): bool {
                $state = json_decode($element->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
                return is_array($state) && array_key_exists($pose[2], $state['attributes'] ?? array());
            });
            if (array() !== $driven) {
                $complete = count($driven) === count($subjects);
                $owner = $complete ? '' : ':where([' . CaptureEvidence::VIEWPORT_ENTRANCE . '])';
                $projected = $this->rewriteSelectorPreludeOnce($base, $context, $controlWrapper, $subjectArms, $semanticSubjectArms);
                $arms = array();
                foreach (CssStylesheetTransformer::splitSelectorList($projected) ?? array() as $target) {
                    $arms[] = $target . $owner . $pose[1];
                }
                return array('arms' => $arms, 'complete' => $complete);
            }
        }
        return null;
    }

    /**
     * Project a pseudo-element rule's originating element, then restore the
     * suffix on every arm. Null when the selector has no pseudo-element, or
     * when its host projects to nothing (recorded as a diagnostic).
     *
     * @return array<int, string>|null
     */
    private function projectPseudoElementSelector(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): ?array
    {
        $host = CssSelectorMatcher::pseudoElementHost($selector);
        if (null === $host) {
            return $this->projectTrailingPseudoElementSelector($selector, $context);
        }
        if (null !== $host) {
            // Project the originating element through the same subject
            // pipeline as a non-pseudo rule, then restore the suffix on
            // every arm (including RichText marker arms).
            $projectedHost = $this->rewriteSelectorPreludeOnce(
                preg_match('/[\s>+~]$/', $host['selector']) ? $host['selector'] . '*' : $host['selector'],
                $context, $controlWrapper, $subjectArms, $semanticSubjectArms
            );
            $targets = CssStylesheetTransformer::splitSelectorList($projectedHost) ?? array();
            $arms = array();
            foreach ($targets as $target) {
                $arms[] = $target . $host['suffix'];
            }
            if (array() !== $targets) return $arms;
        }
        // A host that projects to nothing would ship a dead rule. State
        // hosts (:hover, :checked) have no host here; the state path owns them.
        if (null !== $host) {
            $context->evidence->recordConversionDiagnostic(array(
                'code' => 'html_unprojectable_pseudo_element_selector',
                'severity' => 'error',
                'conversion_classification' => 'unacceptable',
                'selector' => $selector,
                'message' => 'Could not project the originating element of an author pseudo-element rule.',
            ));
        }
        return null;
    }

    /**
     * Any other trailing pseudo-element (`::placeholder`,
     * `::-webkit-input-placeholder`, `::selection`, `::marker`, ...) puts the
     * selector outside the static matcher's subset, so the unsupported-selector
     * fallback finds no type spans and the rule keeps naming source tags the
     * block tree lowered (`form#contact ::placeholder` once the form became a
     * group), and matches nothing. Read the type spans of its originating
     * element instead: they sit at the same offsets, so the authored selector
     * keeps its shape, suffix and weight, with only the lowered tags replaced
     * by their source identity markers.
     *
     * @return array<int, string>|null
     */
    private function projectTrailingPseudoElementSelector(string $selector, AuthorStylesheetProjectionContext $context): ?array
    {
        $selector = trim($selector);
        if (1 !== preg_match('/::-?[A-Za-z_][\w-]*$/', $selector, $suffix)) {
            return null;
        }
        $host = substr($selector, 0, -strlen($suffix[0]));
        // A bare or combinator-ended host originates on any element.
        $parsed = CssSelectorMatcher::parse('' === trim($host) || preg_match('/[\s>+~]$/', $host) ? $host . '*' : $host);
        if (!$parsed['supported']) {
            return null;
        }
        $projected = array() === $parsed['type_spans'] ? $selector : $this->rewriteSourceTagTypes($selector, $parsed, $context);
        $arms = array_values(array_unique(array($projected, ...$this->projectInnerPseudoElements($host, $suffix[0], $context))));
        return array($selector) === $arms ? null : $arms;
    }

    /**
     * A source control lowered to an inner part of a native block
     * (core/search's input) keeps none of its classes, so the rules on its own
     * pseudo-elements (`::placeholder`, `::-webkit-search-cancel-button`)
     * follow it to that part, like the control's own rules.
     *
     * @return array<int, string>
     */
    private function projectInnerPseudoElements(string $host, string $pseudoElement, AuthorStylesheetProjectionContext $context): array
    {
        if (1 !== preg_match('/(?:placeholder|-search-(?:cancel-button|decoration|results-button|results-decoration))$/i', $pseudoElement)) {
            return array();
        }
        $host = '' === trim($host) || preg_match('/[\s>+~]$/', $host) ? $host . '*' : $host;
        $parsed = $context->sourceStyles->parsedSelector($host);
        if (!$parsed['supported']) {
            return array();
        }
        // Only an input has these pseudo-elements.
        $controls = array_values(array_filter(
            $this->matchingSourceElements($host, $parsed, $context),
            static fn (DOMElement $element): bool => 'input' === strtolower($element->tagName)
        ));
        [$arms] = $this->projectInnerSubjects($host, $parsed, $controls, $context, array());
        return array_map(static fn (string $arm): string => $arm . $pseudoElement, array_values(array_unique($arms)));
    }

    /**
     * Attribute carriers are keyed by the authored selector. Resolve the
     * complete captured predicate before rewriting a negation to its
     * live state class, which would change that identity.
     *
     * @return array<int, string>|null
     */
    private function projectNegatedAttributeCarrierSelector(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper): ?array
    {
        $parsed = $context->sourceStyles->parsedSelector($selector);
        if ($parsed['supported'] && str_contains($selector, ':not(')) {
            $sourceMatches = $this->matchingSourceElements($selector, $parsed, $context);
            if (array() !== $sourceMatches) {
                [$ancestryArms, $remaining] = $this->projectSourceAttributeAncestrySelector($selector, $parsed, $sourceMatches, $context, $controlWrapper);
                $attributeProjection = array() === $remaining
                    ? $ancestryArms
                    : $this->projectSourceAttributeSelector($selector, $parsed, $sourceMatches, $context, $controlWrapper);
                if (null !== $attributeProjection) {
                    return $attributeProjection;
                }
            }
        }
        return null;
    }

    /**
     * Arms for a rule on the open state of source rows core/accordion renders
     * ({@see AccordionOpenStateSelector}). The rows' captured state is not
     * their live one, so subjects reached through a marker are projected for
     * every row, each arm behind the live state.
     *
     * @return list<string>|null
     */
    private function projectAccordionOpenState(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): ?array
    {
        $plan = $this->accordionOpenState->plan($selector, $context);
        if ( null === $plan ) {
            return null;
        }
        $parsed = $context->sourceStyles->parsedSelector($selector);
        $arms = array_map(fn (array $replacements): string => $this->rewriteSourceTagTypes($selector, $parsed, $context, '', $replacements), $plan['arms']);
        if ( '' === $plan['neutral'] ) {
            return $arms;
        }
        $plain = $this->rewriteSourceTagTypes($plan['neutral'], $context->sourceStyles->parsedSelector($plan['neutral']), $context);
        foreach ( $this->rememberedSelectorArms($plan['neutral'], $context, $controlWrapper, $subjectArms, $semanticSubjectArms) as $arm ) {
            // The plan's own arms already follow the row.
            if ( $arm !== $plain && 1 !== preg_match('/\.wp-block-accordion-(?:item|panel)/', $arm) ) $arms[] = $arm . $plan['gate'];
        }

        return $arms;
    }

    /** @return list<string>|null */
    private function projectNavigationLabelAncestorState(string $selector, AuthorStylesheetProjectionContext $context): ?array
    {
        $selector = trim($selector);
        // An interaction on the source item is outside the static matcher's
        // subset. Resolve its resting subjects, but keep the state live on
        // Core's item rather than freezing it into the lifted label's paint.
        if (1 !== preg_match('/^(.*):(hover|focus-within|active)\s+([^>+~]+)$/', $selector, $state)) return null;
        $resting = $state[1] . ' ' . $state[3];
        preg_match('/(::?(?:after|before))$/i', $resting, $pseudo);
        $suffix = $pseudo[1] ?? '';
        if ('' !== $suffix) $resting = substr($resting, 0, -strlen($suffix));
        $parsed = $context->sourceStyles->parsedSelector($resting);
        $ancestorParsed = $context->sourceStyles->parsedSelector($state[1]);
        if (!$parsed['supported'] || !$ancestorParsed['supported']) return null;
        $ancestors = $this->matchingSourceElements($state[1], $ancestorParsed, $context);
        $matches = $this->matchingSourceElements($resting, $parsed, $context);
        $arms = array();
        foreach ($matches as $element) {
            $target = $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($element));
            if (!str_ends_with($target, ' .wp-block-navigation-item__label')) return null;
            $item = $element->parentNode;
            while ($item instanceof DOMElement && 'li' !== strtolower($item->tagName)) $item = $item->parentNode;
            if (!$item instanceof DOMElement || !in_array($item, $ancestors, true)) return null;
            $arms[] = ':root ' . substr($target, 0, -strlen(' .wp-block-navigation-item__label'))
                . ' .wp-block-navigation-item:' . $state[2] . '>.wp-block-navigation-item__content>.wp-block-navigation-item__label'
                . $this->selectorSpecificityShims($parsed, $context) . $suffix;
        }
        return array() === $arms ? null : array_values(array_unique($arms));
    }

    /**
     * A hovered or focused link that paints a label kept inside it
     * (`.entry:hover .label`), or an item that paints its own link
     * (`li:hover>div>.entry`, `li:hover>div>.entry .label`). The resting rules
     * of both subjects bind to core's link, so the state does too, at the
     * weight those rules have; left as written it would lose to them.
     *
     * @return list<string>|null
     */
    private function projectNavigationLinkState(string $selector, AuthorStylesheetProjectionContext $context): ?array
    {
        if (1 !== preg_match('/^(.*[^\\s>+~]):(hover|focus|focus-visible|focus-within|active)((?:>[a-z]+)*>|\\s+)([^\\s>+~:]+)(\\s+[^>+~:]+)?$/', trim($selector), $state)) return null;
        $onItem = str_contains($state[3], '>');
        if ($onItem ? 1 !== preg_match('/(?:^|[\\s>])li(?![\\w-])[^\\s>+~]*$/', $state[1]) : isset($state[5])) return null;
        $resting = $state[1] . $state[3] . $state[4] . ($state[5] ?? '');
        $parsed = $context->sourceStyles->parsedSelector($resting);
        $holder = $context->sourceStyles->parsedSelector($state[1]);
        if (!$parsed['supported'] || !$holder['supported']) return null;
        $holders = $this->matchingSourceElements($state[1], $holder, $context);
        $arms = array();
        foreach ($this->matchingSourceElements($resting, $parsed, $context) as $element) {
            $target = $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($element));
            // Core's link, and what the label keeps inside it.
            if (1 !== preg_match('/^(.*?\\.wp-block-navigation-item(?![\\w-])[^\\s>]*)([\\s>]+(?::where\\()?\\.wp-block-navigation-item__content.*?)( \\.wp-block-navigation-item__label \\..+)?$/', $target, $part)) return null;
            if (!$onItem && !isset($part[3])) return null;
            for ($box = $element->parentNode; $box instanceof DOMElement && ($onItem ? 'li' : 'a') !== strtolower($box->tagName); $box = $box->parentNode);
            if (!$box instanceof DOMElement || !in_array($box, $holders, true)) return null;
            $arms[] = ':root ' . $part[1] . ($onItem ? ':' . $state[2] : '') . $part[2] . ($onItem ? '' : ':' . $state[2]) . ($part[3] ?? '') . $this->selectorSpecificityShims($parsed, $context);
        }

        return array() === $arms ? null : array_values(array_unique($arms));
    }

    /**
     * Matches core renders as navigation items bind to their recorded marker
     * target, once per rule; the rest stay for the stages that follow.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return array{0: array<int, string>, 1: array<int, DOMElement>}
     */
    private function projectNavigationSubjects(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context): array
    {
        $otherSubjects = array();
        $navigationSubjects = array();
        $positioned = array();
        // The subject and structural predicates belong to the selector, not
        // to one match, so they are read once per rule.
        $subject = CssSelectorCompoundInspector::rightmost($parsed['compounds']);
        $structural = array_filter($parsed['compounds'], static fn(array $compound): bool => ($compound['first_child'] ?? false) || ($compound['last_child'] ?? false) || null !== ($compound['nth_child'] ?? null) || null !== ($compound['nth_of_type'] ?? null));
        foreach ($matches as $element) {
            $target = $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($element));
            if ('a' === strtolower($element->tagName) && array() !== $structural) {
                // Core still renders this anchor in its source item. Keep
                // existing structural predicates live rather than binding
                // a captured first/last item to a permanent marker.
                $otherSubjects[] = $element;
                if ( NavigationLinkItemRules::isMenuLink($element, $context) ) $positioned[] = $element;
                continue;
            }
            if (in_array(strtolower($element->tagName), array('li', 'ul', 'ol'), true) && null !== ($subject['type'] ?? null)) {
                // Typed item subjects retain the existing structural
                // projection, including sibling predicates and whitespace
                // participation. The new anchor subject is independent.
                $otherSubjects[] = $element;
                continue;
            }
            if (in_array(strtolower($element->tagName), array('li', 'ul', 'ol'), true) && null === ($subject['type'] ?? null)
                && $this->typedItemRuleOutranks($element, $parsed, $context)) {
                // A typed rule on this item stays on the structural tier
                // above. When it beat this subject in the source, join it
                // there: the carrier baseline would lift this subject above
                // it and invert the authored cascade.
                $otherSubjects[] = $element;
                continue;
            }
            if ('' === $target) {
                $otherSubjects[] = $element;
                continue;
            }
            $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
            // One shared carrier baseline defeats Core defaults while the
            // original specificity and order arbitrate author declarations.
            $stateSelector = substr($selector, 0, null === $parsed['pseudo_state_suffix_span'] ? null : $parsed['pseudo_state_suffix_span']['start']);
            $current = $context->selectorProjections->selectsCurrentNavigationState($stateSelector);
            if ($current) $target = AuthorSelectorProjectionState::currentNavigationSubject($target);
            elseif ($context->selectorProjections->selectsRestingNavigationState($stateSelector)) $target = AuthorSelectorProjectionState::restingNavigationSubject($target);
            // Many source items share one recorded marker target. Emit
            // that subject once per source rule, not once per matching item.
            $itemCondition = '';
            if ('li' === strtolower($element->tagName) && (
                ($subject['first_child'] ?? false) || ($subject['last_child'] ?? false)
                || null !== ($subject['nth_child'] ?? null) || null !== ($subject['nth_of_type'] ?? null)
                || array() !== ($subject['not'] ?? array()) || array() !== ($subject['any'] ?? array())
                || 0 !== ($subject['resting_state_negations'] ?? 0)
            )) {
                // A container target is shared by siblings, not an identity
                // for this match. Keep the live item predicate, including
                // negations, without counting its specificity twice: the
                // shims below already carry the complete source weight.
                $span = $parsed['rightmost_compound_span'];
                $end = $parsed['pseudo_state_suffix_span']['start'] ?? $span['end'];
                $condition = substr($selector, $span['start'], $end - $span['start']);
                if ($current) $condition = $context->selectorProjections->withoutCurrentNavigationState($condition);
                $itemCondition = '' === $condition ? '' : ':where(' . $condition . ')';
            }
            $navigationProjection = ':root ' . $target . $itemCondition . $this->selectorSpecificityShims($parsed, $context) . $suffix;
            $navigationSubjects[$navigationProjection] = true;
        }
        if ( array() !== $positioned && ! $context->selectorProjections->selectsCurrentNavigationState($selector) && ! $context->selectorProjections->selectsRestingNavigationState($selector) ) {
            foreach ( NavigationLinkItemRules::arms($selector, $positioned, $context, $this->selectorSpecificityShims($parsed, $context)) as $arm ) $navigationSubjects[$arm] = true;
        }
        return array(array_keys($navigationSubjects), $otherSubjects);
    }

    /**
     * Arms for a rule gated by a body class only one device's document wears
     * (`:where([…-device-document="desktop"]).phone .menu a`).
     *
     * The capture's device runtime puts that class on the document's scope
     * element after load, so the whole selector matches nothing here and its
     * authored spelling stays live. A menu link's other rules move to Core's
     * link through {@see projectNavigationSubjects()}, whose carrier baseline
     * outranks any authored spelling. This rule has to follow them there, or
     * the device state it describes never shows. The state stays a live
     * predicate with its own weight.
     *
     * Any other block that took over its source wrapper leaves a rule such as
     * `.phone #title h1` without a subject in the same way. It follows the
     * arms its resting form gets.
     *
     * @return list<string>
     */
    private function projectDeviceState(string $selector, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms): array
    {
        $attribute = '(?:' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '|' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . ')';
        if (1 !== preg_match('/^\s*(:where\(\[' . $attribute . '="[a-z]+"\]\))((?:\.-?[_a-zA-Z][\w-]*)+)\s+(?![>+~])(.+)$/sD', $selector, $gate)) return array();
        $state = $context->sourceStyles->parsedSelector($gate[1] . $gate[2]);
        $resting = $gate[1] . ' ' . $gate[3];
        $parsed = $context->sourceStyles->parsedSelector($resting);
        if (! $state['supported'] || ! $parsed['supported']
            || array() !== $this->matchingSourceElements($gate[1] . $gate[2], $state, $context)) return array();
        $matches = $this->matchingSourceElements($resting, $parsed, $context);
        if (array() === $matches) return array();
        [$navigation, $others] = $this->projectNavigationSubjects($resting, $parsed, $matches, $context);
        $arms = array_map(static fn (string $arm): string => ':root ' . $gate[1] . $gate[2] . substr($arm, strlen(':root')), $navigation);
        if (array() === $others) return $arms;
        $kept = $this->rewriteSourceTagTypes($resting, $parsed, $context);
        foreach ($this->projectSelectorArms($resting, $context, $controlWrapper, $subjectArms, $semanticSubjectArms) as $arm) {
            // An arm that still spells the source needs no copy: the rule itself is kept.
            if ($arm !== $kept && $arm !== trim($resting) && str_starts_with($arm, $gate[1] . ' ')) $arms[] = $gate[1] . $gate[2] . substr($arm, strlen($gate[1]));
        }

        return array_values(array_unique($arms));
    }

    /**
     * Match a host-child edge in the source, but leave the host selector live.
     * In particular, a state class on an ancestor may be absent at capture
     * time. Matching the local edge still identifies the native subject.
     *
     * @param array<string, mixed> $parsed
     * @return array<string, string> Arms keyed by source path.
     */
    private function projectInnerHostChildren(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        $children = $context->selectorProjections->innerHostChildren();
        $last = count($parsed['compounds']) - 1;
        if ( array() === $children || '>' !== ($parsed['combinators'][$last - 1] ?? null) ) {
            return array();
        }
        $shims = $this->selectorSpecificityShims($parsed, $context);
        // parse() reads a wholly `:where()`-wrapped selector as its argument.
        // Measure the edge on that same text; the prefix stays inside
        // `:where()` below and $shims already score the source zero.
        $argument = CssSelectorMatcher::whollyZeroedArgument($selector);
        if ( null !== $argument ) {
            $selector = $argument['selector'];
            $parsed = $context->sourceStyles->parsedSelector($selector);
        }
        $spans = CssSelectorTokenizer::tokenize($selector)['compound_spans'];
        $host = $spans[$last - 1];
        $local = $context->sourceStyles->parsedSelector(substr($selector, $host['start']));
        $prefix = substr($selector, 0, $host['end']);
        $prefix = $this->rewriteSourceTagTypes($prefix, $context->sourceStyles->parsedSelector($prefix), $context);
        $suffix = isset($parsed['pseudo_state_suffix_span']) ? substr($selector, $parsed['pseudo_state_suffix_span']['start']) : '';
        $arms = array();
        foreach ( $children as $path => $child ) {
            if ( CssSelectorMatcher::matches($child['element'], $local, true)['matches'] ) {
                $arms[$path] = ':where(' . $prefix . ')' . $child['host'] . ' ' . $child['part'] . $shims . $suffix;
            }
        }
        return $arms;
    }

    /**
     * Keep the original arm for other hosts, but not for synthesized direct
     * children (such as core/search's label) under a projected host.
     *
     * @param array<string, string> $arms
     */
    private function innerHostChildGuard(array $arms, AuthorStylesheetProjectionContext $context): string
    {
        $hosts = array();
        foreach ( array_intersect_key($context->selectorProjections->innerHostChildren(), $arms) as $child ) {
            $hosts[$child['host'] . ' > *'] = true;
        }
        return array() === $hosts ? '' : ':not(:where(' . implode(',', array_keys($hosts)) . '))';
    }

    /**
     * Native blocks that cannot store source classes on an inner part
     * (core/search input/button) register that part as the subject;
     * project onto it with the same specificity/state bridge as
     * button lowering.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @param array<string, string> $hostChildArms
     * @return array{0: array<int, string>, 1: array<int, DOMElement>}
     */
    private function projectInnerSubjects(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context, array $hostChildArms): array
    {
        $innerArms = array();
        $remainingSubjects = array();
        foreach ( $matches as $element ) {
            $path = $context->authorStyles->sourcePath($element);
            if ( isset($hostChildArms[$path]) ) {
                continue;
            }
            $inner = $context->selectorProjections->innerSubject($path);
            if ( null === $inner ) {
                $remainingSubjects[] = $element;
                continue;
            }
            if ( $inner['universal_reached'] && self::hasBareUniversalSubject($parsed) ) {
                continue;
            }
            $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
            if ($inner['author_precedence']) {
                $innerArms[] = $this->rewriteSourceTagTypes($selector, $parsed, $context, self::imageLinkPositionExclusion($parsed, $context));
            }
            $baseline = $inner['author_precedence'] ? self::nativeSubjectBaseline($context) : '';
            // The part's own selector outranks core's link control even when
            // the source rule does not (`a{color}`), and drops a spare the
            // source selector carries.
            $spare = match ( true ) {
                '' !== $suffix || '' !== $inner['pseudo_element'] => '',
                $context->selectorProjections->sparesInnerLinkColor($context->pathOf($element)) => AuthorStylesheetProjector::BLOCK_LINK_COLOR_SPARE,
                $context->selectorProjections->sparesInnerTextColor($context->pathOf($element)) && ! $context->colorsTrailAtImport() => AuthorStylesheetProjector::BLOCK_TEXT_COLOR_SPARE,
                default => '',
            };
            $innerArms[] = $inner['selector'] . $baseline . $this->selectorSpecificityShims($parsed, $context) . $spare . $suffix . $inner['pseudo_element'];
            if ( $context->selectorProjections->isLoweredInnerSubject($path) ) {
                $remainingSubjects[] = $element;
            }
        }
        return array($innerArms, $remainingSubjects);
    }

    /**
     * A constant baseline beats native defaults without flattening source
     * specificity, states, conditional groups or layer order.
     */
    private static function nativeSubjectBaseline(AuthorStylesheetProjectionContext $context): string
    {
        return str_repeat(':not(.' . $context->authorStyles->classSpecificityShim() . ')', 4);
    }

    /**
     * core/image wraps a linked image's link in a figure, where it is the only
     * child. A live rule reading the link's position (`a:first-child`) would
     * match every such link, so it stays off them; their own arms follow the
     * position the source gave them. `:not(:where())` adds no specificity.
     *
     * @param array<string, mixed> $parsed
     */
    private static function imageLinkPositionExclusion(array $parsed, AuthorStylesheetProjectionContext $context): string
    {
        $subject = CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array());

        return CssSelectorCompoundInspector::readsPosition($subject) && $context->selectorProjections->hasSelfAddressedInnerSubjects()
            ? ':not(:where(.wp-block-image>a))'
            : '';
    }

    /**
     * A child-position rule without a named subject (`.x > :first-child`)
     * matches the figure standing in the linked image's place. In a flex or
     * grid container that figure has no box and the link is the item, so the
     * rule has to reach the link as well.
     *
     * @param array<string, mixed> $parsed
     * @return array<int, string>
     */
    private function projectLayoutTransparentImageLinks(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        if ( null !== $parsed['pseudo_state_suffix_span'] || ! $context->selectorProjections->hasSelfAddressedInnerSubjects() ) {
            return array();
        }
        $arms = array();
        foreach ( $this->matchingSourceElements($selector, $parsed, $context) as $element ) {
            $inner = $context->selectorProjections->innerSubject($context->authorStyles->sourcePath($element));
            if ( null !== $inner && $inner['author_precedence'] ) {
                $arms[] = ':where(.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . ')>' . $inner['selector']
                    . self::nativeSubjectBaseline($context) . $this->selectorSpecificityShims($parsed, $context);
            }
        }

        return array_values(array_unique($arms));
    }

    /**
     * The rule's subject is any element: a bare `*` with no simple selector
     * of its own (`*`, `.x > *`, `*::before`).
     *
     * @param array<string, mixed> $parsed
     */
    private static function hasBareUniversalSubject(array $parsed): bool
    {
        $subject = $parsed['compounds'][count($parsed['compounds'] ?? array()) - 1] ?? null;

        return is_array($subject) && ($subject['universal'] ?? false) && null === $subject['type']
            && array() === $subject['classes'] && array() === $subject['ids'] && array() === $subject['attributes']
            && array() === $subject['not'] && array() === $subject['any'] && null === $subject['nth_child']
            && ! $subject['first_child'] && ! $subject['last_child'] && ! $subject['root'];
    }

    /**
     * A body-child rule addresses the root-child markers its matches carry and
     * the template-part landmark of a matched header or footer.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return array<int, string>
     */
    private function projectRootChildSelector(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context): array
    {
        $shellTags = array_values(array_unique(array_filter(array_map(
            static function (DOMElement $element) use ($context): string {
                if ( $element->parentNode !== $context->authorStyles->sourceBody() ) {
                    return '';
                }
                $tag = strtolower($element->tagName);
                $area = ShellLandmarkPolicy::elementLandmarkKind($element);
                return in_array($area, array( 'header', 'footer' ), true) ? $tag : '';
            },
            $matches
        ))));
        $markers = array_values(array_unique(array_filter(array_map(
            static fn (DOMElement $element): string => $context->selectorProjections->rootChildMarker($context->pathOf($element)),
            $matches
        ))));
        if ( array() === $markers && array() === $shellTags ) {
            return array($selector);
        }
        $rootArms = array();
        foreach ( $markers as $marker ) {
            $rootArms[] = $this->projectSemanticLeafSelector($selector, $parsed, $marker, $context);
        }
        foreach ( $shellTags as $tag ) {
            // A shell part's landmark group is the box and keeps the
            // authored selector's projection. The editor still nests
            // it in Core's template-part transport wrapper.
            $rootArms[] = ':root .editor-styles-wrapper :where(.wp-block-template-part) > ' . $tag . $this->selectorSpecificityShims($parsed, $context);
        }
        return $rootArms;
    }

    /**
     * Matches inside a converted table address their serialized table path,
     * with structural cells compacted per table; the rest stay.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return array{0: array<int, string>, 1: array<int, DOMElement>}
     */
    private function projectTableDescendants(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context): array
    {
        $tableDescendants = array();
        $nonTableMatches = array();
        $tableCellGroups = array();
        foreach ( $matches as $element ) {
            $projected = $this->projectTableDescendantSelector($selector, $parsed, $element, $context);
            if ( null === $projected ) {
                $nonTableMatches[] = $element;
                continue;
            }
            $cellTarget = $this->structuralTableCellTarget($projected, $element, $context);
            if ( null === $cellTarget ) {
                $tableDescendants[] = $projected;
                continue;
            }
            $groupKey = spl_object_id($cellTarget['table']) . "\0" . $cellTarget['tail'];
            $tableCellGroups[$groupKey] ??= array( 'table' => $cellTarget['table'], 'marker' => $cellTarget['marker'], 'tail' => $cellTarget['tail'], 'cells' => array() );
            $tableCellGroups[$groupKey]['cells'][spl_object_id($element)] = $element;
        }
        foreach ( $tableCellGroups as $group ) {
            foreach ( $this->compactTableCellPaths($group['table'], $group['cells']) as $path ) {
                $tableDescendants[] = '.' . $group['marker'] . '>table>' . $path . $group['tail'];
            }
        }
        return array(array_values(array_unique($tableDescendants)), $nonTableMatches);
    }

    /**
     * core/image saves the source image's classes and id on its
     * <figure>, never on the <img>. A subject that names the image
     * through them has nothing left to match, so it follows them to
     * the figure: the box the image bridge already fills.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return array{0: array<int, string>, 1: array<int, DOMElement>}
     */
    private function projectImageFigureSubjects(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context): array
    {
        $figureSubjects = array();
        $movedToFigure = false;
        $otherMatches = array();
        $namesOnlyPositionedImages = array() === array_filter($matches, fn (DOMElement $element): bool => ! $this->isPositionedImage($element));
        $leafFigureClasses = array();
        foreach ( $matches as $element ) {
            $figure = $context->selectorProjections->imageFigure($context->pathOf($element));
            if ( '' === ($figure['leafMarker'] ?? '') ) {
                continue;
            }
            $leafFigureClasses[] = $figure['leafMarker'];
            $authored = array();
            for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement && 'body' !== strtolower($ancestor->tagName); $ancestor = $ancestor->parentNode ) {
                $authored = array_merge($authored, SourceDom::tokens(SourceDom::attr($ancestor, 'class')));
            }
            array_push($leafFigureClasses, ...array_intersect($figure['classes'], $authored));
        }
        $leafFigureClasses = array_values(array_unique($leafFigureClasses));
        foreach ( $matches as $element ) {
            $figureSubject = $this->projectImageFigureSubjectSelector($selector, $parsed, $element, $context, $namesOnlyPositionedImages, $leafFigureClasses);
            if ( null === $figureSubject ) {
                $otherMatches[] = $element;
            } else {
                $figureSubjects[] = $figureSubject;
                $movedToFigure = $movedToFigure
                    || '' === ($context->selectorProjections->imageFigure($context->pathOf($element))['leafMarker'] ?? '');
            }
        }
        return array(array_values(array_unique($figureSubjects)), $otherMatches, $movedToFigure);
    }

    /**
     * When every match plays one navigation role core renders itself (direct
     * anchor, list item, or list host), the subject moves onto core's markup.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     */
    private function projectNavigationRoleSelector(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context): ?string
    {
        // Every match is a direct anchor core re-parents into a list item of
        // its own, so the subject's sibling position belongs to that item.
        // Any other match, or a subject this projection cannot place, keeps
        // the authored selector exactly.
        if ( $this->matchesOnlyNavigationRole($matches, AuthorSelectorProjectionState::NAVIGATION_ANCHOR, $context) ) {
            $itemSelector = $this->projectNavigationItemAnchorSelector($selector, $parsed, $context);
            if ( null !== $itemSelector ) {
                return $itemSelector;
            }
        }
        // Every match is a source list item core renders as a navigation
        // item of its own. The source-type marker never reaches that
        // rendered item, so the subject moves onto core's item class.
        if ( $this->matchesOnlyNavigationRole($matches, AuthorSelectorProjectionState::NAVIGATION_ITEM, $context) ) {
            $itemSelector = $this->projectNavigationListItemSelector($selector, $parsed, $context);
            if ( null !== $itemSelector ) {
                $context->bindings->recordNativeSelector($selector);
                return $itemSelector;
            }
        }
        // Every match is a source list that is itself the element a
        // core/navigation block stands in for. Its classes and id sit on
        // the rendered `<nav>` (and on the inner list copy); the list type
        // has to address that block rather than the copy.
        if ( $this->matchesOnlyNavigationRole($matches, AuthorSelectorProjectionState::NAVIGATION_LIST_HOST, $context) ) {
            $hostSelector = $this->projectNavigationListHostSelector($selector, $parsed, $context, $matches);
            if ( null !== $hostSelector ) {
                return $hostSelector;
            }
        }
        // Every match is a submenu list (`.sf-menu ul{position:absolute;
        // top:-99999em}`). Core repeats the menu's classes on its top-level
        // `ul.wp-block-navigation__container`, a descendant of the `<nav>`
        // carrying them, so the authored rule would also move the whole
        // menu. Keep it on the submenus the source matched.
        if ( $this->matchesOnlyNavigationSubmenuLists($matches, $parsed, $context) ) {
            return $this->rewriteSourceTagTypes($selector, $parsed, $context, ':where(:not(.wp-block-navigation__container))');
        }
        // Every match is a wrapper around the menu list (a collapse panel
        // a toggle targets) whose classes the same core/navigation carries.
        // The wrapper is the `<nav>` root; core copies the classes onto the
        // list's container too, so `.navbar-collapse{display:block!important}`
        // would beat the list's own `display:inline-block`. Keep it on the root.
        if ( $this->matchesOnlyMergedNavigationListWrappers($matches, $context) ) {
            return $this->rewriteSourceTagTypes($selector, $parsed, $context, ':where(:not(.wp-block-navigation__container))');
        }
        return null;
    }

    /**
     * Whether every match is a non-list element around a source list that a
     * core/navigation stands in for, and that navigation's root carries all of
     * the element's classes (the wrapper was folded into the navigation).
     *
     * @param list<DOMElement> $matches
     */
    private function matchesOnlyMergedNavigationListWrappers(array $matches, AuthorStylesheetProjectionContext $context): bool
    {
        if ( array() === $matches || ! $context->emits('wp:navigation ') ) {
            return false;
        }
        foreach ( $matches as $element ) {
            $classes = SourceDom::tokens(SourceDom::attr($element, 'class'));
            if ( array() === $classes || in_array(strtolower($element->tagName), array( 'ul', 'ol', 'menu', 'li', 'a' ), true) ) {
                return false;
            }
            $wrapsList = false;
            // Most matched boxes hold no menu: read their content only when one does.
            foreach ( $context->selectorProjections->mayWrapNavigationList($context->pathOf($element)) ? $element->getElementsByTagName('*') : array() as $descendant ) {
                if ( $context->selectorProjections->isNavigationSourcePath($context->pathOf($descendant), AuthorSelectorProjectionState::NAVIGATION_LIST_HOST) ) {
                    $wrapsList = true;
                    break;
                }
            }
            if ( ! $wrapsList ) {
                return false;
            }
            if ( $this->navigationRootsMarkup !== $context->emittedMarkup ) {
                $this->navigationRootsMarkup = $context->emittedMarkup;
                $this->navigationRoots = ( new NavigationContainerHostScope() )->navigationRootClassLists($context->emittedMarkup);
            }
            $merged = false;
            foreach ( $this->navigationRoots as $tokens ) {
                $merged = $merged || array() === array_diff($classes, $tokens);
            }
            if ( ! $merged ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<DOMElement> $matches
     * @param array<string, mixed> $parsed
     */
    private function matchesOnlyNavigationSubmenuLists(array $matches, array $parsed, AuthorStylesheetProjectionContext $context): bool
    {
        $subject = CssSelectorCompoundInspector::rightmost($parsed['compounds']);
        if ( array() === $matches || 2 > count($parsed['compounds'])
            || ! in_array(strtolower((string) ($subject['type'] ?? '')), array( 'ul', 'ol' ), true)
            || ! $context->emits('wp:navigation ') ) {
            return false;
        }
        foreach ( $matches as $element ) {
            if ( ! $context->selectorProjections->isNavigationSubmenuListSource($element) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Classify the remaining matches by the engine marker each carries
     * (control, semantic, RichText, inline layout carrier) and emit one arm
     * per marker kind, keeping the authored arm, minus those carriers, for
     * matches no marker covers.
     *
     * @param array<string, mixed> $parsed
     * @param array<int, DOMElement> $matches
     * @return array<int, string>
     */
    private function projectMarkerCarriers(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context, bool $controlWrapper, bool $subjectArms, bool $semanticSubjectArms, string $authoredArmExclusion = ''): array
    {
        $arms = array();
        $controls = array();
        $linkOwnedControls = array();
        $semanticLeaves = array();
        $richTextLeaves = array();
        $inlineLayoutCarriers = false;
        $addressableInlineCarriers = false;
        $hasNonProjected = false;
        $rewrittenSelector = null;
        // A type selector that matched a menu toggle dropped for Core's
        // native overlay control (or something inside it) has lost that
        // subject; left bare it would reach the open/close buttons Core
        // renders in the toggle's place. Only a type subject can reach
        // them: Core's chrome carries no authored class, id or attribute.
        $typeSubject = null !== (CssSelectorCompoundInspector::rightmost($parsed['compounds'])['type'] ?? null);
        $supersededToggles = false;
        foreach ( $matches as $element ) {
            $path = $context->authorStyles->sourcePath($element);
            if ( $context->selectorProjections->isRetainedSourcePath($path) || $this->isPreservedCodeSyntaxElement($element) ) {
                $hasNonProjected = true;
            } elseif ( $typeSubject && $context->selectorProjections->isSupersededControlPath($path) ) {
                $supersededToggles = true;
            } elseif ( $context->selectorProjections->isInlineLayoutCarrierPath($path) ) {
                // The carrier is only a candidate: paragraph lowering can keep
                // the leaf as a RichText run instead (a flex `<p>` whose card
                // link was pushed down around its children, a block span
                // nested in another carrier's text). That run answers to its
                // marker, not to the carrier's topology or source tag, and the
                // authored arm excludes it once any match has a marker.
                $marker = $context->selectorProjections->richTextMarker($path);
                if ( '' !== $marker && 1 === preg_match('/' . preg_quote($marker, '/') . '(?!\d)/', $context->emittedMarkup) ) {
                    $richTextLeaves[] = $marker;
                }
                // Structured card lowering unwraps the fragment and hoists
                // its styling hook onto the paragraph it emits, so the class
                // lands on that paragraph instead of inside a carrier.
                // Conversely, a retained ancestor carrier keeps this element
                // in its source wrapper rather than emitting another carrier.
                if ( $this->isHoistedCardFragment($element) || $this->isInsideRetainedInlineLayoutCarrier($element, $context) ) {
                    $hasNonProjected = true;
                    continue;
                }
                $inlineLayoutCarriers = true;
                // Source analysis may add its own markers before stylesheet
                // projection. Only the emitted paragraph can own this ID;
                // unpromoted leaves make the additional selector inert.
                $addressableInlineCarriers = $addressableInlineCarriers || ('span' === strtolower($element->tagName) && '' !== SourceDom::attr($element, 'id'));
            } elseif ( '' !== ($marker = $context->selectorProjections->richTextMarker($path)) ) {
                $richTextLeaves[] = $marker;
            } elseif ( '' !== ($marker = $context->selectorProjections->controlMarker($path)) ) {
                $controls[] = $marker;
                // A post's own term link leaves its button behind when the
                // label row becomes core/post-terms, which prints a bare
                // `<a>`: only the authored arm reaches that link.
                $hasNonProjected = $hasNonProjected || self::isTermLink($element);
                if ( $controlWrapper && LayoutParticipation::BOX_LINK === LayoutParticipation::resolve($element, $this->styleResolver)->participatingBox() ) {
                    $linkOwnedControls[$marker] = true;
                }
            } elseif ( '' !== ($marker = $context->selectorProjections->imageWrapperMarker($path)) ) {
                $semanticLeaves[] = $marker;
            } elseif ( '' !== ($marker = $context->selectorProjections->semanticMarker($path)) ) {
                $semanticLeaves[] = $marker;
                // A leaf kept verbatim inside another block's content (an
                // icon span in a button label) has its authored classes but
                // no marker, so only the authored arm reaches it.
                // Check classless leaves with the same type rewrite the
                // authored arm will use: a span may now be a RichText mark.
                $hasNonProjected = $hasNonProjected || ( '' === trim(SourceDom::attr($element, 'class'))
                    ? ! str_contains($context->emittedMarkup, $marker)
                        && $this->matchesEmittedMarkup($rewrittenSelector ??= $this->rewriteSourceTagTypes($selector, $parsed, $context), $context)
                    : self::isEmittedWithoutMarker($element, $marker, $context->emittedMarkup) );
            } else {
                $hasNonProjected = true;
            }
        }
        $controls = array_values(array_unique($controls));
        $semanticLeaves = array_values(array_unique($semanticLeaves));
        $richTextLeaves = array_values(array_unique($richTextLeaves));
        // In a mixed set the authored selector stays for the other matches,
        // but every rendered menu anchor is the only child of its item, so
        // the kept selector has to stop reaching them. Exclude them through
        // the class core hard-codes on them; `:not(:where(…))` adds no
        // specificity.
        if ( array() === $controls && array() === $semanticLeaves && array() === $richTextLeaves && ! $inlineLayoutCarriers ) {
            $insertion = '';
            if ( $supersededToggles ) {
                // Nothing else matched: the rule's subject is gone, so bind
                // it to a marker nothing carries. Otherwise keep it for the
                // surviving subjects but away from Core's toggle chrome.
                $insertion = $hasNonProjected
                    ? self::NAVIGATION_TOGGLE_CHROME_EXCLUSION
                    : ':where(.' . AuthorStylesheetProjector::SUPERSEDED_MENU_TOGGLE_CLASS . ')';
            }
            return array($this->rewriteSourceTagTypes($selector, $parsed, $context, $insertion . $authoredArmExclusion . self::imageLinkPositionExclusion($parsed, $context) . self::sourceResolvedSiblingExclusion($parsed)));
        }
        $projectedMarkers = array_merge($controls, $semanticLeaves, $richTextLeaves);
        // Shared stylesheets are projected once per document into that
        // document's marker namespace. Class-bound rules still address
        // emitted markup that kept the authored class (button inner HTML,
        // extracted chrome), so dropping the class leaves those elements
        // unmatched in every other consuming document.
        if ( $context->keepAuthorClassSelectors && array() !== $projectedMarkers && $this->isClassBoundSelector($parsed) ) {
            $hasNonProjected = true;
        }
        // A RichText-marked element can be emitted as a block wrapper in
        // another responsive representation, where only its authored class
        // remains available to the projected rule.
        if ( array() !== $richTextLeaves && $this->hasClassBoundSubject($parsed) ) {
            $hasNonProjected = true;
        }
        // A span that holds blocks lowers to a group, which names its source
        // tag but states no RichText marker: only the authored arm reaches it.
        if ( ! $hasNonProjected && array() !== $richTextLeaves
            && 'span' === strtolower((string) (CssSelectorCompoundInspector::rightmost($parsed['compounds'])['type'] ?? ''))
            && $context->emits(EngineMarker::subjectTagClass('span')) ) {
            $hasNonProjected = array() !== array_filter($richTextLeaves, static fn (string $marker): bool => ! str_contains($context->emittedMarkup, $marker));
        }
        // Source analysis marks potential inline carriers before pattern
        // lowering. A native block can keep that source hook and topology
        // instead; retain the authored arm wherever emitted markup still
        // answers it, alongside the possible carrier forms.
        $groupCarrier = false;
        if ( $inlineLayoutCarriers ) {
            $subject = substr($selector, (int) $parsed['rightmost_compound_span']['start']);
            $groupCarrier = $this->matchesEmittedMarkup($subject . ':where(.wp-block-group)', $context);
            // An ancestor lowered to another tag (`figcaption span`) answers the
            // arm as it is emitted, with that ancestor's marker.
            $emitted = $this->rewriteSourceTagTypes($selector, $parsed, $context);
            if ( $groupCarrier || $this->matchesEmittedMarkup($selector, $context) || ( $emitted !== $selector && $this->matchesEmittedMarkup($emitted, $context) ) ) {
                $hasNonProjected = true;
            }
        }
        if ( $hasNonProjected ) {
            // Control, semantic and RichText carriers also carry their
            // kind's role class, so the authored arm stays off all of them
            // through one constant class per kind instead of a list of
            // per-element markers that differs on every page.
            $exclusion = array_map(static fn (string $roleClass): string => '.' . $roleClass, EngineMarker::roleClasses($projectedMarkers));
            $arms[] = $this->rewriteSourceTagTypes(
                $selector,
                $parsed,
                $context,
                ( array() === $exclusion ? '' : ':not(:where(' . implode(',', $exclusion) . '))' ) . $authoredArmExclusion . self::imageLinkPositionExclusion($parsed, $context) . ( $supersededToggles ? self::NAVIGATION_TOGGLE_CHROME_EXCLUSION : '' )
                    . ( in_array('.' . self::SEMANTIC_ROLE_CLASS, $exclusion, true) ? '' : self::sourceResolvedSiblingExclusion($parsed) )
            );
        }
        // A context-free subject (`a`, `.btn`, `*`) reaches every control
        // carrier whose source it matches, wherever it sits. When this page
        // routes all of those carriers to the control arm, one arm naming
        // their subject classes replaces their per-element arms, and the
        // projection no longer depends on the page's other content. In
        // wrapper mode each control's arm shape depends on its own layout
        // participation, so those stay per element.
        $controlSubject = $subjectArms && ! $controlWrapper && null === $this->universalControlSubject($selector, $parsed, $context) && array() !== $controls
            ? $this->contextFreeSubject('control', $parsed, $controls, $context)
            : null;
        if ( null !== $controlSubject ) {
            $arms[] = $this->projectControlTarget($controlSubject['target'], $selector, $parsed, $context, false);
        }
        foreach ( null === $controlSubject ? $controls : $controlSubject['rest'] as $marker ) {
            $arms[] = $this->projectControlSelector($selector, $parsed, $marker, $context, $controlWrapper && ! isset($linkOwnedControls[$marker]));
        }
        // Semantic arms take one shape whatever the rule declares, so they
        // only need the subject to be context-free.
        $semanticSubject = $semanticSubjectArms && array() !== $semanticLeaves
            ? $this->contextFreeSubject('semantic', $parsed, $semanticLeaves, $context)
            : null;
        if ( null !== $semanticSubject ) {
            $arms[] = $this->projectSemanticTarget($semanticSubject['target'], $selector, $parsed, $context);
        }
        foreach ( null === $semanticSubject ? $semanticLeaves : $semanticSubject['rest'] as $marker ) {
            $arms[] = $this->projectSemanticLeafSelector($selector, $parsed, $marker, $context);
        }
        // RichText arms take one shape too; a carrier the subject arm does
        // not cover keeps its per-element attribute arm.
        $richTextSubject = $semanticSubjectArms && array() !== $richTextLeaves
            ? $this->contextFreeSubject('richtext', $parsed, $richTextLeaves, $context)
            : null;
        if ( null !== $richTextSubject ) {
            $arms[] = $this->projectSemanticTarget($richTextSubject['target'], $selector, $parsed, $context);
        }
        foreach ( null === $richTextSubject ? $richTextLeaves : $richTextSubject['rest'] as $marker ) {
            $arms[] = $this->projectRichTextSemanticSelector($selector, $parsed, $marker, $context);
        }
        if ( $inlineLayoutCarriers ) {
            $arms[] = $this->projectInlineLayoutCarrierSelector($selector, $parsed, $addressableInlineCarriers);
            // Potential inline leaves can instead lower to a native group
            // when their attached source cascade establishes a block box.
            // Keep that hook addressable even when document context (such
            // as a body class) is absent from the emitted fragment here.
            if ( $groupCarrier ) {
                $arms[] = $this->rewriteSourceTagTypes($selector, $parsed, $context, ':where(.wp-block-group)');
            }
        }
        return $arms;
    }

    /** Whether the element is a `rel="tag"` link, which core/post-terms can print in its place. */
    private static function isTermLink(DOMElement $element): bool
    {
        return 'a' === strtolower($element->tagName)
            && in_array('tag', SourceDom::tokens(strtolower(SourceDom::attr($element, 'rel'))), true);
    }

    /**
     * A sibling-structural selector (`:last-of-type`, `+`, …) left live
     * matches by rendered sibling positions, which conversion changes where it
     * turns a sibling into another element type. Every document resolves the
     * elements of such sibling groups against its source and gives them
     * per-element semantic arms, so a live arm, from any document's copy of a
     * shared stylesheet, must stay off semantic carriers. `:not(:where())`
     * adds no specificity.
     *
     * @param array<string, mixed> $parsed
     */
    private static function sourceResolvedSiblingExclusion(array $parsed): string
    {
        return ($parsed['supported'] ?? false) && AuthorSelectorSemanticPreparer::isSiblingStructuralSelector($parsed)
            ? ':not(:where(.' . self::SEMANTIC_ROLE_CLASS . '))'
            : '';
    }

    /**
     * Whether a semantic leaf came out under its authored classes alone: no
     * emitted element has its marker, and one outside every semantic carrier
     * has all of its classes.
     */
    private static function isEmittedWithoutMarker(DOMElement $element, string $marker, string $markup): bool
    {
        static $cachedMarkup = null;
        static $markers = array();
        static $unmarked = array();
        if ( $cachedMarkup !== $markup ) {
            $cachedMarkup = $markup;
            $markers = $unmarked = array();
            preg_match_all('/<[a-z][^<>]*?\sclass="([^"]*)"/i', $markup, $found);
            foreach ( array_unique($found[1]) as $value ) {
                $classes = array_fill_keys(preg_split('/\s+/', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
                $markers += $classes;
                if ( isset($classes[self::SEMANTIC_ROLE_CLASS]) ) continue;
                foreach ( array_keys($classes) as $class ) $unmarked[$class][] = $classes;
            }
        }
        $classes = preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if ( array() === $classes || isset($markers[$marker]) ) return false;
        foreach ( $unmarked[$classes[0]] ?? array() as $emitted ) {
            if ( array() === array_diff_key(array_flip($classes), $emitted) ) return true;
        }
        return false;
    }

    /**
     * Whether a selector reaches the emitted markup. The emitted blocks are
     * the source body's content, so the source `<html>` and `<body>`
     * attributes stand in for their document context: a rule scoped by a body
     * class still reaches the markup it styles.
     */
    private function matchesEmittedMarkup(string $selector, AuthorStylesheetProjectionContext $context): bool
    {
        // Reuse one DOM, match memo and subject index across rules,
        // retaining only the current output. A selector is matched only
        // against the emitted elements carrying its rightmost compound's key.
        static $cachedMarkup = null;
        static $cachedRoot = null;
        static $cache = null;
        static $index = null;
        static $answers = array();
        $markup = $context->emittedMarkup;
        $root = $context->authorStyles->sourceBody();
        if ( $cachedMarkup !== $markup || $cachedRoot !== $root || null === $cache || null === $index ) {
            $cachedMarkup = $markup;
            $cachedRoot = $root;
            $document = HtmlSerialization::parseDocument($markup);
            foreach ( array( $root, $root->parentNode ) as $source ) {
                $tag = $source instanceof DOMElement ? strtolower($source->tagName) : '';
                $emitted = in_array($tag, array( 'html', 'body' ), true) ? $document->getElementsByTagName($tag)->item(0) : null;
                foreach ( $emitted instanceof DOMElement ? $source->attributes : array() as $attribute ) {
                    $emitted->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
                }
            }
            $elements = array();
            foreach ( $document->getElementsByTagName('*') as $element ) {
                $elements[] = $element;
            }
            $cache = new CssSelectorMatchCache();
            $index = $cache->subjectElementIndex($elements, attributeValues: true);
            $answers = array();
        }
        return $answers[$selector] ??= $cache->anySubjectMatches($index, $selector, CssSelectorMatcher::parse($selector, false), false);
    }

    /**
     * A carrier serializes its retained source wrapper with outerHtml, so its
     * descendants are not independently lowered even if source analysis marked
     * them as potential carrier leaves. Keep their authored selector topology.
     */
    private function isInsideRetainedInlineLayoutCarrier(DOMElement $element, AuthorStylesheetProjectionContext $context): bool
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if ($context->selectorProjections->isInlineLayoutCarrierPath($context->pathOf($ancestor))
                && ! $this->isHoistedCardFragment($ancestor)
                && ! AddressableInlineLayoutLeaf::isPlainTextSpan($ancestor)
                && null === AddressableInlineLayoutLeaf::identity($ancestor, $this->styleResolver)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A styling-hook fragment of a structured card `<li>`.
     *
     * Card lowering unwraps such a fragment and hoists its class and style onto
     * the paragraph it emits, so the hook ends up on that paragraph rather than
     * nested inside an inline-layout carrier. Scoping its rule behind a carrier
     * would leave the rule matching nothing.
     */
    private function isHoistedCardFragment(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'span', 'a' ), true)
            || '' === trim($element->getAttribute('class')) ) {
            return false;
        }

        $item = $element->parentNode;
        if ( ! $item instanceof DOMElement || 'li' !== strtolower($item->tagName) ) {
            return false;
        }

        $list = $item->parentNode;
        if ( ! $list instanceof DOMElement || ! in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true) ) {
            return false;
        }

        // Two or more classed inline fragments is the shape card lowering
        // recognizes; a single hooked fragment stays ordinary inline flow.
        $hooked = 0;
        foreach ( $item->childNodes as $sibling ) {
            if ( $sibling instanceof DOMElement
                && in_array(strtolower($sibling->tagName), array( 'span', 'a', 'b', 'strong', 'em', 'i' ), true)
                && '' !== trim($sibling->getAttribute('class')) ) {
                ++$hooked;
            }
        }

        return $hooked >= 2;
    }

    private function isPreservedCodeSyntaxElement(DOMElement $element): bool
    {
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'code' !== strtolower($ancestor->tagName) ) {
                continue;
            }

            return $ancestor->parentNode instanceof DOMElement
                && 'pre' === strtolower($ancestor->parentNode->tagName);
        }

        return false;
    }

    /**
     * A selector no source element matches as a whole, whose rightmost
     * compound matches controls: keep the authored ancestry and project the
     * subject onto every control carrier it matches. Every such carrier gets
     * the same arm shape, so with a context-free subject the carriers are
     * addressed through their subject classes in one arm.
     *
     * That holds even when `$subjectArms` is off. Per-control declaration
     * routing (wrapper geometry, placement, collapsed widths) follows the
     * elements the whole selector matches, and a dormant selector matches
     * none here, so every carrier receives the same declarations. Naming each
     * carrier's marker instead would grow the arm with every page that loads
     * the stylesheet. The shared arm is identical on every such page, and the
     * route-variant scoping fences it off routes where it could match. A
     * carrier whose entrance replays a subject class keeps its marker arm, so
     * that class stays a live predicate.
     *
     * @param array<string, mixed> $parsed
     * @return list<string>
     */
    private function projectDormantAncestorControlSelector(
        string $selector,
        array $parsed,
        AuthorStylesheetProjectionContext $context,
        bool $wrapper,
        bool $subjectArms = false,
        string $authoredArmExclusion = ''
    ): array {
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($rightmost) || 0 === (int) $rightmost['start'] ) {
            return array();
        }

        $leafSelector = substr($selector, (int) $rightmost['start']);
        $leafParsed = $context->sourceStyles->parsedSelector($leafSelector);
        if ( ! $leafParsed['supported'] ) {
            return array();
        }
        $markers = array();
        $hasNonProjected = false;
        // A folded wrapper's classes, id or marker stand on the box that took its
        // place, which no source element shows. They are there all the same: the
        // rule reaches what that wrapper holds, never a control elsewhere.
        $folded = $context->selectorProjections->restatedArmWrappers($selector);
        foreach ( $this->matchingSourceElements($leafSelector, $leafParsed, $context) as $element ) {
            $path = $context->authorStyles->sourcePath($element);
            $marker = $context->selectorProjections->controlMarker($path);
            if ( '' !== $marker && array() !== $folded
                && array() === array_filter($folded, static fn (string $wrapper): bool => str_starts_with($path, $wrapper . '/')) ) {
                continue;
            }
            if ( '' !== $marker ) {
                $markers[] = $marker;
            } else {
                $hasNonProjected = true;
            }
        }
        // Without a control nothing is projected, whatever the ancestor.
        if ( array() === $markers ) {
            return array();
        }
        // Only an ancestor no source element matches is dormant (a state or
        // route class added later). One the document already has, but that
        // does not stand in the required relation to any control, keeps the
        // rule off every control: otherwise whether a route happens to have
        // some other match decides whether the same control takes the rule,
        // and the same header gets a different address on that route.
        $ancestorSelector = rtrim(substr($selector, 0, (int) $rightmost['start']), " \t\n\r\f>+~");
        if ( '' !== $ancestorSelector ) {
            $ancestorParsed = $context->sourceStyles->parsedSelector($ancestorSelector);
            if ( $ancestorParsed['supported'] && array() !== $this->matchingSourceElements($ancestorSelector, $ancestorParsed, $context) ) {
                return array();
            }
        }

        $markers = array_values(array_unique($markers));
        $prefix = substr($selector, 0, (int) $rightmost['start']);
        $subject = $subjectArms || !$this->replaysEntranceClass($leafParsed, $markers, $context)
            ? $this->contextFreeSubject('control', $leafParsed, $markers, $context)
            : null;
        $projected = array();
        // A dormant ancestor (including a route-owned body id) does not make
        // the leaf control-only. Keep its other subjects addressable too.
        if ( $hasNonProjected ) {
            $projected[] = $this->rewriteSourceTagTypes($selector, $parsed, $context, ':not(:where(.blocks-engine-role-control))' . $authoredArmExclusion);
        }
        if ( null !== $subject ) {
            $projected[] = $prefix . $this->projectControlTarget($subject['target'], $leafSelector, $leafParsed, $context, $wrapper);
            $markers = $subject['rest'];
        }
        foreach ( $markers as $marker ) {
            $projected[] = $prefix . $this->projectControlSelector($leafSelector, $leafParsed, $marker, $context, $wrapper);
        }
        return array_values(array_unique($projected));
    }

    /**
     * Whether a control's entrance replays a class the leaf compound names.
     * Its marker arm keeps that token live (see projectControlSelector()).
     *
     * @param array<string, mixed> $leafParsed
     * @param list<string> $markers
     */
    private function replaysEntranceClass(array $leafParsed, array $markers, AuthorStylesheetProjectionContext $context): bool
    {
        $rightmost = CssSelectorCompoundInspector::rightmost($leafParsed['compounds'] ?? array());
        $classes = array_map('strval', $rightmost['classes'] ?? array());
        if ( array() === $classes ) {
            return false;
        }
        foreach ( $markers as $marker ) {
            if ( array() !== array_intersect($classes, $context->selectorProjections->controlEntranceClasses($marker)) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A control block (core/button) that keeps its source descendants inside
     * the emitted link renders them with their source identity, but the link
     * itself is core's `wp-block-button__link`: the anchor's own classes and id
     * are gone. A rule that reaches a retained descendant through the anchor
     * (`#comp .root .icon`, `.root:hover .icon`) keeps its authored subject and
     * ancestry, and the compound naming the anchor moves onto the emitted link
     * through the control marker, with that compound's specificity and its
     * state pseudo-classes. The authored selector is still projected as usual.
     *
     * @return list<string>
     */
    private function projectRetainedControlRootSelector(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        $materializedSvg = $context->emits('assets/materialized-svg/inline-svg-') && 1 === preg_match('/\bsvg\b/i', $selector);
        if ( ! $materializedSvg && ! $context->selectorProjections->hasRetainedSourcePaths() ) {
            return array();
        }
        $selector = trim($selector);
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $last = count($tokens['compounds'] ?? array()) - 1;
        if ( ! ($tokens['supported'] ?? false) || $last < 1 ) {
            return array();
        }

        // Each compound's resting form: state pseudo-classes are not
        // structure, so they are matched away and restored on the projection.
        $resting = array();
        foreach ( $tokens['compounds'] as $index => $compound ) {
            $resting[$index] = trim((string) preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $compound));
            if ( '' === $resting[$index] ) {
                $resting[$index] = '*';
            }
        }
        $join = static function (int $end) use ($resting, $tokens): string {
            $joined = $resting[0];
            for ( $index = 1; $index <= $end; ++$index ) {
                $combinator = trim((string) ($tokens['combinators'][$index - 1] ?? ' '));
                $joined .= ('' === $combinator ? ' ' : ' ' . $combinator . ' ') . $resting[$index];
            }
            return $joined;
        };
        $match = function (string $candidate) use ($context): array {
            $parsed = $context->sourceStyles->parsedSelector($candidate);
            return is_array($parsed) && ($parsed['supported'] ?? false) ? $this->matchingSourceElements($candidate, $parsed, $context) : array();
        };

        $subjects = array_values(array_filter(
            $match($join($last)),
            // A label's SVG is saved as a bare image under its own classes,
            // whether or not the label retains the rest of its source.
            static fn (DOMElement $element): bool => ($materializedSvg && 'svg' === strtolower($element->tagName))
                || $context->selectorProjections->isRetainedSourcePath($context->pathOf($element))
        ));
        if ( array() === $subjects ) {
            return array();
        }

        for ( $index = 0; $index < $last; ++$index ) {
            $markers = array();
            foreach ( $match($join($index)) as $root ) {
                $marker = $context->selectorProjections->controlMarker($context->pathOf($root));
                if ( '' === $marker || $context->selectorProjections->isRetainedSourcePath($context->pathOf($root)) ) {
                    continue;
                }
                foreach ( $subjects as $subject ) {
                    for ( $node = $subject->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                        if ( $node === $root ) {
                            $markers[$marker] = true;
                            continue 3;
                        }
                    }
                }
            }
            if ( array() === $markers ) {
                continue;
            }

            $span = $tokens['compound_spans'][$index];
            $prefix = substr($selector, 0, (int) $span['end']);
            $parsedPrefix = $context->sourceStyles->parsedSelector($prefix);
            if ( ! ($parsedPrefix['supported'] ?? false) ) {
                continue;
            }
            // Rebind the whole source prefix exactly as a rule targeting the
            // control itself. Its source ancestry need not survive Core's
            // inserted wrappers; descendants keep their authored topology.
            $projected = array();
            foreach ( array_keys($markers) as $marker ) {
                $replacements = array(0 => array(
                    'end' => (int) $span['end'],
                    'value' => $this->projectControlSelector($prefix, $parsedPrefix, $marker, $context),
                ));
                // A materialized SVG inside a button link is a bare image,
                // not the figure leaf used by block images. Retarget source
                // types in the descendant suffix without changing ancestry or
                // specificity, and without admitting ordinary author images.
                if ( $context->emits('assets/materialized-svg/inline-svg-') ) {
                    $parsed = $context->sourceStyles->parsedSelector($selector);
                    foreach ( array_merge($parsed['type_spans'], CssSelectorMatcher::functionalTypeSpans($selector)) as $typeSpan ) {
                        if ( 'svg' === strtolower((string) $typeSpan['name']) && (int) $typeSpan['start'] >= (int) $span['end'] ) {
                            $replacements[$typeSpan['start']] = array(
                                'end' => $typeSpan['end'],
                                'value' => ':is(svg,:where(.wp-block-button__link > img[src*="' . AssetMaterializationState::INLINE_SVG_FILE_PREFIX . '"]))',
                            );
                        }
                    }
                }
                $projected[] = $this->projectSourceClassSelector($selector, $context, $replacements);
            }
            return array_values(array_unique($projected));
        }

        return array();
    }

    /** @return list<string> */
    public function projectUnsupportedFunctionalControlSelector(
        string $selector,
        AuthorStylesheetProjectionContext $context,
        bool $wrapper
    ): array {
        if ( 1 !== preg_match('/:(?:is|where)\s*\(/i', $selector) ) {
            return array();
        }

        $rewritten = array();
        $spelled = array_flip(SelectorNameRuns::spelled($selector));
        foreach ( $context->namedControls() as [ $element, $runs ] ) {
            // Ask for the control's path only when the selector can name it.
            if ( null !== $runs && array() === array_intersect_key($spelled, array_flip($runs)) ) {
                continue;
            }
            $marker = $context->selectorProjections->controlMarker($context->pathOf($element));
            if ( '' === $marker ) {
                continue;
            }

            $pattern = '';
            $specificityShim = '';
            $id = trim($element->getAttribute('id'));
            if ( '' !== $id && 1 === preg_match('/#' . preg_quote($id, '/') . '(?![\w-])/', $selector) ) {
                $pattern = '/#' . preg_quote($id, '/') . '(?![\w-])/';
                $specificityShim = ':not(#' . $context->authorStyles->idSpecificityShim() . ')';
            } else {
                foreach ( SourceDom::tokens($element->getAttribute('class')) as $className ) {
                    if ( '' !== $className && 1 === preg_match('/' . CssIdent::classSelectorRegex($className) . '(?![\w-])/', $selector) ) {
                        $pattern = '/' . CssIdent::classSelectorRegex($className) . '(?![\w-])/';
                        $specificityShim = ':not(.' . $context->authorStyles->classSpecificityShim() . ')';
                        break;
                    }
                }
            }
            if ( '' === $pattern ) {
                continue;
            }

            $target = ':where(.' . $marker . ($wrapper ? '.wp-block-buttons)' : ')' . $this->buttonLinkTarget($context)) . $specificityShim;
            $projected = preg_replace($pattern, $target, $selector, 1);
            if ( is_string($projected) && '' !== $projected ) {
                $rewritten[] = $projected;
            }
        }
        return array_values(array_unique($rewritten));
    }

    /** @return list<string>|null */
    private function projectRuntimeAttributeSelector(string $selector, AuthorStylesheetProjectionContext $context): ?array
    {
        $selector = trim($selector);
        $selectorMarkers = $context->selectorProjections->runtimeAttributeSelectorMarkers();
        if ( array() === $selectorMarkers ) {
            return null;
        }
        // Only the full selector and prefixes followed by a class or pseudo
        // can project. Check the longest eligible prefix first.
        for ( $end = strlen($selector); $end >= 0; --$end ) {
            if ( isset($selector[$end]) && '.' !== $selector[$end] && ':' !== $selector[$end] ) {
                continue;
            }
            $runtimeSelector = substr($selector, 0, $end);
            if ( ! isset($selectorMarkers[$runtimeSelector]) ) {
                continue;
            }
            $markers = $selectorMarkers[$runtimeSelector];
            $suffix = substr($selector, $end);
            $parsed = $context->sourceStyles->parsedSelector($runtimeSelector);
            if ( ! $parsed['supported'] ) {
                continue;
            }
            $shims = $this->selectorSpecificityShims($parsed, $context);
            return array_map(static fn (string $marker): string => ':where(.' . $marker . ')' . $shims . $suffix, $markers);
        }
        return null;
    }

    /**
     * Arms for a rule scoped by an ancestor's data attribute, which lowering
     * drops, and the matches still left to the ordinary projection: all of
     * them when this rule does not apply.
     *
     * @param array<string, mixed> $parsed
     * @param list<DOMElement> $matches
     * @return array{list<string>, list<DOMElement>}
     */
    private function projectSourceAttributeAncestrySelector(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context, bool $controlWrapper = false): array
    {
        if (SourceAttributeSubjects::retainsDataPredicates($parsed, $context->authorStyles)) return array(array(), $matches);
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $ancestry = is_array($rightmost) ? substr($selector, 0, (int) $rightmost['start']) : '';
        if ( null !== $parsed['pseudo_state_suffix_span'] || ! preg_match('/\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=|\s*\])/i', $ancestry) ) {
            return array(array(), $matches);
        }
        // Document attributes survive on their actual ancestors. Flattening a
        // route-owned predicate onto shared content would freeze one page's
        // state into every use of that header/footer.
        foreach (array_slice($parsed['compounds'] ?? array(), 0, -1) as $compound) {
            if (!\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector::containsDataAttribute($compound)) continue;
            $predicate = array_replace($parsed, array('compounds' => array($compound), 'combinators' => array()));
            for ($root = $context->authorStyles->sourceBody(); $root instanceof DOMElement; $root = $root->parentNode) {
                if (CssSelectorMatcher::matches($root, $predicate)['matches']) return array(array(), $matches);
            }
        }
        // A device gate survives lowering. When it still selects every source
        // match, those matches take the same projection as an ungated rule.
        // Core's menu items keep their arm below: it names their menu, not
        // each item, and restates the baseline that beats Core's defaults.
        $live = array();
        if (SourceAttributeSubjects::survivesDeviceGate($parsed)) {
            $isMenuItem = static fn (DOMElement $element): bool => '' !== $context->selectorProjections->navigationSubject($context->pathOf($element));
            $live = array_values(array_filter($matches, static fn (DOMElement $element): bool => !$isMenuItem($element)));
            $matches = array_filter($matches, $isMenuItem);
        }
        $projected = array();
        $scope = '';
        // The parser folds :where() attributes into the first compound, even
        // when the gate is attached to root classes or preceded by a comment.
        // Retain only the device predicate; root classes retain their weight
        // through the shims below, not through a flattened ancestor compound.
        foreach ($parsed['compounds'][0]['attributes'] ?? array() as $attribute) {
            if (in_array($attribute['name'], array(CaptureEvidence::DEVICE_DOCUMENT, EngineMarker::DEVICE_SCOPE_ATTRIBUTE), true)
                && '=' === $attribute['operator']) {
                $scope = ':where([' . $attribute['name'] . '="' . str_replace(array('\\', '"', "\n", "\r", "\f"), array('\\\\', '\\"', '\\a ', '\\d ', '\\c '), $attribute['value']) . '"]) ';
                break;
            }
        }
        // A functional device list is an OR, not its first attribute. Keep
        // the entire zero-specificity gate, including every captured device.
        $deviceAttribute = '(?:' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '|' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . ')';
        $devicePredicate = '\\[\\s*' . $deviceAttribute . '\\s*=\\s*(?:"[^"\\r\\n]*"|\'[^\'\\r\\n]*\')\\s*\\]';
        if (preg_match('/:where\\(\\s*' . $devicePredicate . '(?:\\s*,\\s*' . $devicePredicate . ')*\\s*\\)/i', $ancestry, $deviceList)) {
            $scope = $deviceList[0] . ' ';
        }
        // Preserve the historical output for selectors without a device gate.
        if ('' === $scope && preg_match('/^\s*((?::where\([^(),]+\)\s+)+)/i', $selector, $scopeMatch)) {
            $scope = trim((string) $scopeMatch[1]) . ' ';
        }
        // The attribute marker is per selector: when a match lowered to
        // core/button carries it onto the generated wrappers, the arm for the
        // selector's other subjects must not paint those wrappers too.
        $wrapperGuard = '';
        foreach ( $matches as $element ) {
            if ( '' !== $context->selectorProjections->controlMarker($context->pathOf($element)) ) {
                $wrapperGuard = ':not(.wp-block-buttons):not(.wp-block-button)';
                break;
            }
        }
        $sharedTargets = $this->sharedIdSubjectTargets($selector, $ancestry, $matches, '' !== $scope, $context, $controlWrapper);
        foreach ( $matches as $key => $element ) {
            $navigationTarget = $context->selectorProjections->navigationSubject($context->pathOf($element));
            if ( '' !== $navigationTarget ) {
                // This projection binds the subject to its element identity, so
                // the live predicates a typed item rule keeps elsewhere are gone
                // here anyway. Bind it through the native subject instead, with
                // the shared carrier baseline every other rule on that item gets;
                // otherwise Core defaults and lower ranked author rules win.
                if ($context->selectorProjections->selectsCurrentNavigationState($selector)) $navigationTarget = AuthorSelectorProjectionState::currentNavigationSubject($navigationTarget);
                elseif ($context->selectorProjections->selectsRestingNavigationState($selector)) $navigationTarget = AuthorSelectorProjectionState::restingNavigationSubject($navigationTarget);
                $projected[] = ':root ' . $scope . $navigationTarget . $this->selectorSpecificityShims($parsed, $context);
                continue;
            }
            $id = trim($element->getAttribute('id'));
            $parentMarker = $this->ancestryParentMarker($element, $selector, $ancestry, $context);
            if ( '' !== $parentMarker && preg_match('/^[a-z_][a-z0-9_-]*$/i', $id) ) {
                $projected[] = $scope . ':where(.' . $parentMarker . ')>:where(' . ($sharedTargets[$key] ?? '#' . $id . ScopedAnchorSelectorProjection::openedStandInGuard($element, $parsed, $context->authorStyles)) . ')' . $this->selectorSpecificityShims($parsed, $context);
                continue;
            }
            $hasId = 1 === preg_match('/^[a-z_][a-z0-9_-]*$/i', $id);
            $controlMarker = $hasId ? $context->selectorProjections->controlMarker($context->pathOf($element)) : '';
            if ( '' !== $controlMarker ) {
                // core/button keeps the source id as its anchor on the inner
                // .wp-block-button only. The control marker is carried by both
                // generated wrappers, so every arm below can reach its box.
                $target = '.' . $controlMarker;
            } elseif ( $hasId ) {
                $target = '#' . $id . ScopedAnchorSelectorProjection::openedStandInGuard($element, $parsed, $context->authorStyles);
            } else {
                $marker = $context->selectorProjections->attributeMarker($context->pathOf($element), $selector);
                if ( '' === $marker ) {
                    return array(array(), array_merge($live, array_values($matches)));
                }
                $target = '.' . $marker;
            }
            $target = $sharedTargets[$key] ?? $target;
            $shims = $this->selectorSpecificityShims($parsed, $context);
            if ( 'img' === strtolower($element->tagName)
                && null !== $context->selectorProjections->imageFigure($context->pathOf($element)) ) {
                // Image identity hooks move onto the synthetic figure. The
                // matched subject is still its image, not that carrier box.
                $projected[] = NativeImageLeafPresentation::selectors($scope . ':where(' . $target . ')', $shims);
                continue;
            }
            if ( '' !== $context->selectorProjections->controlMarker($context->pathOf($element)) ) {
                if ( $controlWrapper && LayoutParticipation::BOX_LINK !== LayoutParticipation::resolve($element, $this->styleResolver)->participatingBox() ) {
                    // Outer box spacing belongs to the layout item, not its link.
                    $projected[] = $scope . ':where(' . $target . ')' . $shims . ':where(.wp-block-buttons)';
                    continue;
                }
                // A source control converted to core/button carries its marker on
                // the generated core/buttons wrapper, and on core/button when that
                // block is built from the control itself. The authored surface is
                // the inner link either way, so the wrappers never take the rule.
                // A control that keeps the marker on itself (a materialized form
                // submit) still matches the first arm.
                $base = $scope . ':where(' . $target . ')' . $shims;
                $projected[] = $scope . ':where(' . $target . ':not(.wp-block-buttons,.wp-block-button))' . $shims;
                $projected[] = $base . $this->buttonLinkTarget($context);
                $projected[] = $base . '> :where(.wp-block-button)' . $this->buttonLinkTarget($context);
                continue;
            }
            // A listless navigation root keeps the Core baseline its live arm
            // and its other author rules restate (directNavigationHostRule),
            // or a class rule this selector beat in the source would win.
            $host = ! $hasId && \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary::isDirectNavigationHost($element)
                ? '.wp-block-navigation.wp-block-navigation'
                : '';
            $projected[] = $scope . ':where(' . $target . ($hasId ? '' : $wrapperGuard) . ')' . $host . $shims;
        }
        return array(array_values(array_unique($projected)), $live);
    }

    /** The marker on the parent of a direct-child subject whose parent matched a dropped attribute. */
    private function ancestryParentMarker(DOMElement $element, string $selector, string $ancestry, AuthorStylesheetProjectionContext $context): string
    {
        $parent = $element->parentNode;
        return $parent instanceof DOMElement && preg_match('/>\s*$/', trim($ancestry))
            ? $context->selectorProjections->attributeMarker($context->pathOf($parent), AuthorSelectorProjectionState::parentAttributeIdentity($selector))
            : '';
    }

    /**
     * The shared-marker target of each id-carrying match that has one, by
     * match key. The rest keep the id or control marker of their own.
     *
     * @param array<array-key, DOMElement> $matches
     * @return array<array-key, string>
     */
    private function sharedIdSubjectTargets(string $selector, string $ancestry, array $matches, bool $gated, AuthorStylesheetProjectionContext $context, bool $controlWrapper): array
    {
        $projections = $context->selectorProjections;
        if ( array() === array_filter($matches, static fn (DOMElement $match): bool => '' !== $projections->idSubjectMarker($context->pathOf($match), $selector)) ) {
            return array();
        }
        if ( null === $this->idSubjectMarkers || $this->idSubjectMarkup !== $context->emittedMarkup ) {
            $this->idSubjectMarkup = $context->emittedMarkup;
            $this->idSubjectMarkers = new IdSubjectMarkers($context->emittedMarkup);
            $this->scopedAnchorIds = ScopedAnchorSelectorProjection::identities($context->authorStyles, $projections->releasedIds());
        }
        $shared = '';
        $hooks = array();
        foreach ( $matches as $key => $element ) {
            $path = $context->pathOf($element);
            $id = trim($element->getAttribute('id'));
            $marker = $projections->idSubjectMarker($path, $selector);
            if ( '' === $marker || '' !== $projections->navigationSubject($path) || 1 !== preg_match('/^[a-z_][a-z0-9_-]*$/i', $id) ) {
                continue;
            }
            $shared = $marker;
            $control = $projections->controlMarker($path);
            if ( '' !== $this->ancestryParentMarker($element, $selector, $ancestry, $context) ) {
                $hook = array( 'shape' => 'child', 'id' => $id );
            } elseif ( 'img' === strtolower($element->tagName) && null !== $projections->imageFigure($path) ) {
                $hook = array( 'shape' => 'image' ) + ('' === $control ? array( 'id' => $id ) : array( 'class' => $control ));
            } elseif ( '' !== $control ) {
                $wrapper = $controlWrapper && LayoutParticipation::BOX_LINK !== LayoutParticipation::resolve($element, $this->styleResolver)->participatingBox();
                $hook = array( 'shape' => $wrapper ? 'control-wrapper' : 'control', 'class' => $control );
            } else {
                $hook = array( 'shape' => 'box', 'id' => $id );
            }
            if ( isset($hook['id']) ) {
                $hook['scoped'] = isset($this->scopedAnchorIds[$id]);
            }
            if ( $gated && isset($hook['id']) ) {
                // The live gate keeps the id off its copies in other variants.
                $hook['namesakes'] = count(array_filter(
                    $context->authorStyles->sourceElementsById($id),
                    static fn (DOMElement $other): bool => ! in_array($other, $matches, true)
                ));
            }
            if ( isset($hook['id']) ) {
                $hook['repeated'] = $context->authorStyles->idNamesOthers($element, $matches);
            }
            $hooks[$key] = $hook;
        }
        return count($hooks) < 2 && array() === array_filter(array_column($hooks, 'repeated')) ? array() : $this->idSubjectMarkers->conditions($shared, $hooks);
    }

    /** @param array<string, mixed> $parsed @param list<DOMElement> $matches @return list<string>|null */
    private function projectSourceAttributeSelector(string $selector, array $parsed, array $matches, AuthorStylesheetProjectionContext $context, bool $controlWrapper = false): ?array
    {
        if ( null !== $parsed['pseudo_state_suffix_span'] ) {
            return null;
        }
        $compounds = $parsed['compounds'] ?? array();
        $rightmost = CssSelectorCompoundInspector::rightmost($compounds);
        if ( ! \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector::containsDataAttribute($rightmost)
            || \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector::hasLiveAttributePredicate($rightmost)
        ) {
            return null;
        }
        $projected = array();
        $controlOwned = array();
        foreach ( $matches as $element ) {
            $path = $context->pathOf($element);
            $controlOwned[] = '' !== $context->selectorProjections->controlMarker($path);
        }
        // The attribute marker is per selector, so a source control converted
        // to core/button also carries it on the generated core/buttons and
        // core/button wrappers. Its surface is owned by the control arm below;
        // the attribute arm for the selector's other subjects must not paint
        // those wrappers a second time.
        // Only the attribute predicates become static identity. Class tokens
        // survive lowering and can change at runtime, so keep their conditions
        // inside :where() while the shims retain the authored specificity.
        $attributeTarget = CssSelectorCompoundInspector::markerClassConditions($rightmost);
        if (null === $attributeTarget) return null;
        $attributeTarget .= in_array(true, $controlOwned, true) ? ':not(.wp-block-buttons):not(.wp-block-button)' : '';
        foreach ( $matches as $index => $element ) {
            $path = $context->pathOf($element);
            if ( $controlOwned[$index] ) {
                $controlMarker = $context->selectorProjections->controlMarker($path);
                // Static data predicates identify the source control, not the
                // extra wrapper core/button saves around its painted surface.
                $wrapper = $controlWrapper && LayoutParticipation::BOX_LINK !== LayoutParticipation::resolve($element, $this->styleResolver)->participatingBox();
                $projected[] = $this->projectControlSelector($selector, $parsed, $controlMarker, $context, $wrapper);
                continue;
            }
            $marker = $context->selectorProjections->attributeMarker($path, $selector);
            if ( '' === $marker ) {
                return null;
            }
            if ( 'img' === strtolower($element->tagName)
                && in_array($marker, $context->selectorProjections->imageFigure($path)['classes'] ?? array(), true) ) {
                // core/image saves the marker on its figure; the matched
                // subject is still the image, not that carrier box.
                $projected[] = NativeImageLeafPresentation::selectors(':where(.' . $marker . $attributeTarget . ')', $this->selectorSpecificityShims($parsed, $context));
                continue;
            }
            // Native navigation subjects carry a shared four-class baseline on
            // every other projection path; keep it here, or a class rule this
            // selector beat in the source would outrank it.
            $baseline = '' === $context->selectorProjections->navigationSubject($path)
                ? ''
                : str_repeat(':not(.' . $context->authorStyles->classSpecificityShim() . ')', 4);
            $projected[] = ':where(.' . $marker . $attributeTarget . ')' . $baseline . $this->selectorSpecificityShims($parsed, $context)
                . (($rightmost['empty'] ?? false) ? ':empty' : '');
        }
        return array_values(array_unique($projected));
    }

    private function projectSourceAttributeNegationStateSelector(string $selector, AuthorStylesheetProjectionContext $context): string
    {
        $marker = $context->selectorProjections->attributeNegationMarker(trim($selector));
        if ( '' === $marker ) {
            return $selector;
        }
        return preg_replace(
            '/:not\(\s*\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=\s*(?:"[^"]*"|\'[^\']*\'|[^\]\s]+))?\s*\]\s*\)/i',
            ':not(.' . $marker . ')',
            $selector
        ) ?? $selector;
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<int, array{end: int, value: string}> $replacements Further
     *        span replacements, keyed by start offset, that must not overlap a
     *        rewritten type span.
     */
    public function rewriteSourceTagTypes(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, string $rightmostInsertion = '', array $replacements = array()): string
    {
        $typeSpans = $parsed['type_spans'];
        $bridgeAnchors = $this->hasLoweredAnchorCarrier($context->emittedMarkup);
        $bridgeSpans = $context->emits(EngineMarker::subjectTagClass('span'));
        $bridgeButtons = $context->emits(NativeButtonChrome::KEPT_BUTTON_CLASS);
        $madeDetails = $context->emits(DisclosureControlPresentation::MADE_DETAILS_CLASS);
        if (($bridgeAnchors || $bridgeSpans || $bridgeButtons) && ! $parsed['supported']) {
            // Ancestor states are outside the matcher's static subset, but
            // tokenization still identifies each compound's leading type.
            $tokens = CssSelectorTokenizer::tokenize($selector);
            foreach ($tokens['compounds'] as $index => $compound) {
                $resting = preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $compound) ?? $compound;
                $compoundParsed = CssSelectorMatcher::parse($resting);
                foreach ($compoundParsed['type_spans'] as $span) {
                    if (0 !== $span['start'] || ! in_array(strtolower($span['name']), array('a', 'span', 'button'), true)) continue;
                    $start = $tokens['compound_spans'][$index]['start'];
                    $typeSpans[] = array('start' => $start, 'end' => $start + $span['end'], 'name' => $span['name']);
                }
            }
        }
        $replacements += $this->siblingImageReplacements($parsed, $context);
        $bridgeLabels = null;
        foreach ( array_merge($typeSpans, CssSelectorMatcher::functionalTypeSpans($selector)) as $typeSpan ) {
            // A caller that already replaced the compound holding this type has
            // decided where that type goes; the marker must not take it back.
            foreach ( $replacements as $replacementStart => $replacement ) {
                if ( (int) $typeSpan['start'] >= (int) $replacementStart && (int) $typeSpan['start'] < (int) $replacement['end'] ) {
                    continue 2;
                }
            }
            $marker = $context->selectorProjections->tagMarker((string) $typeSpan['name']);
            if ( '' !== $marker ) {
                // In a negation, exclude both native tags and retagged source
                // subjects. :is() keeps the original type weight; the marker
                // arm contributes none, including inside a :not() list.
                $native = substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']);
                // Authored labels that keep their host need no generated class;
                // lowered labels still match through their source marker.
                $nativeLabel = 'label' === strtolower($native) && ($bridgeLabels ??= 1 === preg_match(
                    '/<label\b(?=[^>]*\sfor=")(?=[^>]*\sdata-[\w-]+=)(?![^>]*' . preg_quote($marker, '/') . ')[^>]*>/i',
                    $context->emittedMarkup
                ));
                $value = ($typeSpan['negated'] ?? false) || $nativeLabel
                    ? ':is(' . $native . ',:where(.' . $marker . '))'
                    : ':where(.' . $marker . ')' . $this->typeSpecificityShim($context);
                $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => $value );
            } elseif ( $madeDetails && in_array(strtolower((string) $typeSpan['name']), array( 'details', 'summary' ), true) && ! ($typeSpan['negated'] ?? false) ) {
                // A menu's drop-down can become core/details beside the page's
                // own FAQ. The FAQ's tag rules must not reach it.
                $native = substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']);
                $made = '.' . DisclosureControlPresentation::MADE_DETAILS_CLASS . ('summary' === strtolower($native) ? '>*' : '');
                $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => $native . ':not(:where(' . $made . '))' );
            } elseif ( $bridgeAnchors && 'a' === strtolower((string) $typeSpan['name']) ) {
                // Block-child links lower to groups but retain their source
                // subject tag. Keep native anchors in the same arm: inline
                // links and lowered cards can share a rule. :is() preserves
                // the type weight, including in functional pseudos/negations.
                // Button wrappers keep their own control projection.
                $replacements[$typeSpan['start']] = array(
                    'end' => $typeSpan['end'],
                    'value' => ':is(a,:where(.' . EngineMarker::subjectTagClass('a') . ':not(.blocks-engine-role-control)))',
                );
            } elseif ( $context->emits(NativeButtonChrome::LOWERED_DISABLED_CLASS . '-' . strtolower((string) $typeSpan['name'])) ) {
                $native = substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']);
                $standIn = NativeButtonChrome::LOWERED_DISABLED_CLASS . '-' . strtolower($native);
                $editorButton = $bridgeButtons && 'button' === strtolower($native) ? ',.editor-styles-wrapper .' . NativeButtonChrome::KEPT_BUTTON_CLASS : '';
                $replacements[$typeSpan['start']] = array('end' => $typeSpan['end'], 'value' => ':is(' . $native . ',:where(.' . $standIn . $editorButton . '))');
            } elseif ( $bridgeButtons && 'button' === strtolower((string) $typeSpan['name']) ) {
                // Keep the author's rule in place and at its original weight.
                // The extra arm reaches the Group only in the editor canvas.
                $replacements[$typeSpan['start']] = array(
                    'end' => $typeSpan['end'],
                    'value' => ':is(button,:where(.editor-styles-wrapper .' . NativeButtonChrome::KEPT_BUTTON_CLASS . '))',
                );
            } elseif ( 'img' === strtolower((string) $typeSpan['name'])
                && $context->emits('assets/materialized-svg/inline-svg-')
            ) {
                // SVG materialization must not create new author img subjects,
                // even for !important rules or types inside :where/:is/:not.
                // The zero-specificity guard uses the owned asset identity so
                // canonical Core save markup needs no extra image attributes.
                // Only source tokens are guarded; generated SVG image bridges
                // must still reach their intended materialized image leaf.
                $replacements[$typeSpan['start']] = array(
                    'end' => $typeSpan['end'],
                    'value' => substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']) . $this->sourceImageTypeGuard($context),
                );
            } elseif ( 1 === preg_match('/^h[1-6]$/i', (string) $typeSpan['name']) ) {
                $heading = substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']);
                $value = $heading;
                // Core saves a heading element for a lowered control that was
                // not one (a summary turned accordion heading). The author's
                // rules for that tag never matched the control and must not
                // start now; real source headings keep them, at the same weight.
                if ( $context->emits(SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS) ) {
                    $value .= ':not(:where(.' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . '))';
                }
                // A heading holding block content lowers to a group, which the
                // tag no longer matches. :is() keeps the type weight.
                if ( $context->emits(EngineMarker::subjectTagClass($heading)) ) {
                    $value = ':is(' . $value . ',:where(.' . EngineMarker::subjectTagClass($heading) . '))';
                }
                if ( $value !== $heading ) {
                    $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => $value );
                }
            } elseif ( in_array(strtolower((string) $typeSpan['name']), self::RETAGGED_SECTION_TAGS, true)
                && $context->emits(EngineMarker::subjectTagClass((string) $typeSpan['name'])) ) {
                $section = substr($selector, $typeSpan['start'], $typeSpan['end'] - $typeSpan['start']);
                $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => ':is(' . $section . ',:where(.' . EngineMarker::subjectTagClass($section) . '))' );
            } elseif ( 'span' === strtolower((string) $typeSpan['name']) ) {
                // Core's label span has no source identity. Even a dormant
                // author rule (or an arm retained for unprojected subjects)
                // must not acquire that engine-owned wrapper as a new match.
                // Keep real source spans addressable, without adding weight.
                // A span carrier for another source tag (a lowered `<p>`)
                // matches only that tag's rules, never those for real spans.
                $span = 'span:not(:where(.wp-block-navigation-item__label,' . EngineMarker::foreignSubjectCarrier('span') . '))';
                // RichText can replace source spans with marks. The native
                // arm keeps its chrome/foreign-carrier guards; the marker arm
                // reaches only source spans and adds no class specificity.
                if ($bridgeSpans) {
                    $span = ':is(' . $span . ',:where(.' . EngineMarker::subjectTagClass('span') . '))';
                }
                $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => $span );
            } elseif ( 'code' === strtolower((string) $typeSpan['name']) ) {
                $replacements[$typeSpan['start']] = array( 'end' => $typeSpan['end'], 'value' => 'code:not(.' . $context->authorStyles->classSpecificityShim() . ')' );
            }
        }
        if ( '' !== $rightmostInsertion ) {
            $replacements[(int) $parsed['rightmost_rewrite_end']] = array( 'end' => (int) $parsed['rightmost_rewrite_end'], 'value' => $rightmostInsertion );
        }
        return $this->projectSourceClassSelector($selector, $context, $replacements);
    }

    /**
     * Preserve class ownership even when a selector is dormant or outside the
     * matcher's subset. Replace simple class tokens, including those inside
     * functional pseudos, without changing specificity or touching strings.
     * @param array<int, array{end: int, value: string}> $replacements
     */
    public function projectSourceClassSelector(string $selector, AuthorStylesheetProjectionContext $context, array $replacements = array()): string
    {
        $state = CssSyntaxScanner::state();
        // Native projection spans own their replacement markup. Only untouched
        // source tokens are eligible; Core classes introduced by a bridge are
        // destination identities, not author selector provenance.
        $ownedSpans = $replacements;
        $length = strlen($selector);
        for ( $offset = 0; $offset < $length; ) {
            // Pass the text that neither names a class nor opens or closes anything.
            if ( ! $state['url'] ) {
                $offset = CssSyntaxScanner::inertEnd($selector, $offset, $state, '.');
                if ( $offset >= $length ) break;
            }
            if ( '.' === $selector[$offset] && '' === $state['quote'] && ! $state['comment'] && 0 === $state['brackets']
                && 1 === preg_match('/\G\.((?:[A-Za-z0-9_-]|[^\x00-\x7f]|\\\\(?:[0-9a-fA-F]{1,6}\s?|[^\r\n\f]))+)/', $selector, $match, 0, $offset)
            ) {
                $parsed = CssSelectorMatcher::parse($match[0]);
                $class = (string) ($parsed['compounds'][0]['classes'][0] ?? '');
                $marker = $context->authorStyles->sourceClassMarker($class);
                if ( $context->authorStyles->isHostRenderedClass($class) && $this->hasReliableHostClassIdentity($class, $context) ) {
                    $marker = EngineMarker::subjectClassClass($class);
                }
                $end = $offset + strlen($match[0]);
                foreach ( $ownedSpans as $start => $replacement ) {
                    if ( $offset < $replacement['end'] && $end > $start ) {
                        $marker = '';
                        break;
                    }
                }
                if ( '' !== $marker ) {
                    $replacements[$offset] = array('end' => $end, 'value' => '.' . $marker);
                }
                $offset = $end;
                continue;
            }
            $offset = CssSyntaxScanner::consume($selector, $offset, $state) ?? ($offset + 1);
        }
        return $this->replaceSelectorSpans($selector, $replacements);
    }

    /**
     * Rewriting is safe only when every source occurrence has a confirmed
     * wrapper projection and the emitted markup contains enough carriers.
     * A requested marker alone is not proof: lowering can discard a wrapper.
     */
    private function hasReliableHostClassIdentity(string $class, AuthorStylesheetProjectionContext $context): bool
    {
        $elements = $context->authorStyles->sourceElementsByClass($class);
        // With no source occurrences the selector must match nothing, even
        // when the host manufactures this class at runtime.
        if ( array() === $elements ) {
            return true;
        }
        $identity = EngineMarker::subjectClassClass($class);
        foreach ( $elements as $element ) {
            if ( ! $context->selectorProjections->hasHostClassCarrier($context->pathOf($element)) ) {
                return false;
            }
        }
        preg_match_all('/<[^>]+\\sclass="[^"]*\\b' . preg_quote($identity, '/') . '\\b[^"]*"/', $context->emittedMarkup, $carriers);
        return count($carriers[0]) >= count($elements);
    }

    /** @param array<string, mixed> $parsed */
    public function projectControlSelector(string $selector, array $parsed, string $marker, AuthorStylesheetProjectionContext $context, bool $wrapper = false): string
    {
        $universal = $this->universalControlSubject($selector, $parsed, $context);
        if (null !== $universal) {
            return $universal['prefix'] . $this->projectControlTarget(':where(.blocks-engine-role-control)', $universal['selector'], $universal['parsed'], $context, $wrapper);
        }
        // A token the control's entrance replays stays a live predicate; the
        // marker alone would freeze its captured after pose.
        $rightmost = CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array());
        $live = array_intersect(array_map('strval', $rightmost['classes'] ?? array()), $context->selectorProjections->controlEntranceClasses($marker));
        return $this->projectControlTarget(':where(.' . $marker . CssIdent::compoundClassSelector(array_values($live)) . ')', $selector, $parsed, $context, $wrapper);
    }

    /**
     * Only an unrestricted subject can address every control carrier. Pseudo
     * elements are projected through their host before reaching this method;
     * identity, state and structural predicates must keep their marker arms.
     * Keep ancestry live rather than freezing its captured matches into a list.
     *
     * @param array<string, mixed> $parsed
     * @return array{prefix: string, selector: string, parsed: array<string, mixed>}|null
     */
    public function universalControlSubject(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): ?array
    {
        $span = $parsed['rightmost_compound_span'] ?? null;
        if (!is_array($span)) return null;
        $subject = substr($selector, (int) $span['start']);
        // :is(*) and :where(*) impose no restriction on the originating element.
        if (1 !== preg_match('/^\s*\*(?::(?:is|where)\(\s*\*\s*\))*\s*$/i', $subject)) return null;
        $prefix = substr($selector, 0, (int) $span['start']);
        return array(
            'prefix' => $this->rewriteSourceTagTypes($prefix, $context->sourceStyles->parsedSelector($prefix), $context),
            'selector' => $subject,
            'parsed' => $context->sourceStyles->parsedSelector($subject),
        );
    }

    /**
     * The control arm for a zero-specificity carrier target: one marker, or
     * the role and subject classes contextFreeSubject() names.
     *
     * @param array<string, mixed> $parsed
     */
    public function projectControlTarget(string $target, string $selector, array $parsed, AuthorStylesheetProjectionContext $context, bool $wrapper = false): string
    {
        $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
        // Both core wrappers take a class the theme swaps per device, so the rule
        // of such a class can read it there. At rest only the inner one has it.
        $swapped = array_merge($context->swappedDeviceClasses(), array_map('strval', array_keys($context->deviceControls()['classes'])));
        $rightmost = CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array());
        foreach ( array_unique(array_intersect($swapped, array_map('strval', $rightmost['classes'] ?? array()))) as $class ) {
            $name = CssIdent::compoundClassSelector(array($class));
            $target .= ':where(' . $name . ',:has(>' . $name . '))';
        }
        // The target drops what stands around the control. A class of it that
        // some device lacks stays a condition, at no weight.
        foreach ( self::ancestorClasses($parsed, $swapped) as $class ) {
            $target .= ':where(' . CssIdent::compoundClassSelector(array($class)) . ' *)';
        }
        return $target . $this->selectorSpecificityShims($parsed, $context) . ($wrapper ? ':where(.wp-block-buttons)' : $this->buttonLinkTarget($context)) . $suffix;
    }

    /**
     * The child step onto core's button link for an authored rule. Core's
     * buttons stylesheet uses `.wp-block-buttons .wp-block-button__link`
     * (0,2,0), in addition to the global-styles button rule (0,1,0).
     * Keep the source specificity for presentation: generic link resets must
     * still lose to button values lifted into theme.json. The stylesheet
     * projector adds class weight only to width declarations competing with
     * core's buttons default, retaining the authored conditional cascade.
     */
    public function buttonLinkTarget(AuthorStylesheetProjectionContext $context): string
    {
        return '> :where(.wp-block-button__link)' . $this->typeSpecificityShim($context);
    }

    /**
     * A subject arm target, `:where(.blocks-engine-role-<kind>.<subject
     * classes>)`, for a selector that is one context-free compound, and the
     * routed markers it does not cover (which keep their own arms); null when
     * the target would reach a carrier the per-element arms do not.
     *
     * Control, semantic and RichText carriers carry their source element's
     * subject classes (tag and class tokens, EngineMarker::subjectTagClass()), which a
     * type, universal or class compound can test without any context. The
     * target therefore reaches every `$kind` carrier with subject classes whose
     * source the compound matches, on any page. It stands in for the
     * per-element arms of `$routedMarkers`. A routed marker without such a
     * carrier (a presentation child that shares its control's marker, a
     * carrier that carries no subject classes) keeps its own arm.
     *
     * A carrier the compound reaches but this rule does not route (a table or
     * navigation subject, a control in a form the source retains, say) must
     * stay unmatched. Control and semantic carriers name their marker as a
     * class, so the target excludes those markers, `:not(.<marker>,…)`, inside
     * its zero-specificity `:where()`; while they are fewer than the markers
     * the target covers, that is shorter than an arm per covered marker.
     * RichText carriers may name their marker only in an attribute, so any
     * such carrier keeps every per-element arm. This page's cascade is
     * unchanged either way.
     *
     * @param array<string, mixed> $parsed
     * @param list<string> $routedMarkers
     * @return array{target: string, rest: list<string>}|null
     */
    public function contextFreeSubject(string $kind, array $parsed, array $routedMarkers, AuthorStylesheetProjectionContext $context): ?array
    {
        // The saved markup names no subject class for a class only another device gives.
        if ( ! ($parsed['supported'] ?? false) || 1 !== count($parsed['compounds'] ?? array()) || self::namesDeviceControlClass($parsed, $context) ) {
            return null;
        }
        $compound = $parsed['compounds'][0];
        if ( ! self::isContextFreeCompound($compound) ) {
            return null;
        }
        $carriers = $context->selectorProjections->carrierMarkersMatching($kind, $compound);
        if ( null === $carriers ) {
            return null;
        }
        $routed = array_values(array_unique($routedMarkers));
        $unrouted = array_values(array_diff($carriers['reached'], $routed));
        if ( array() !== $unrouted && ('richtext' === $kind || count($unrouted) >= count(array_intersect($carriers['covered'], $routed))) ) {
            return null;
        }
        $classes = array( 'blocks-engine-role-' . $kind, EngineMarker::SUBJECT_BASE_CLASS );
        if ( is_string($compound['type'] ?? null) ) {
            $classes[] = EngineMarker::subjectTagClass($compound['type']);
        }
        foreach ( array_values(array_unique(array_map('strval', $compound['classes'] ?? array()))) as $class ) {
            $classes[] = EngineMarker::subjectClassClass($class);
        }
        $exclusion = array() === $unrouted ? '' : ':not(.' . implode(',.', $unrouted) . ')';
        return array( 'target' => ':where(.' . implode('.', $classes) . $exclusion . ')', 'rest' => array_values(array_diff($routed, $carriers['covered'])) );
    }

    /**
     * A compound whose match is decided by the element's own tag and class
     * tokens: a type or `*`, plus classes, and nothing else (no id, attribute,
     * negation, `:is()`/`:where()` argument, `:has()` relationship or
     * structural pseudo-class).
     *
     * @param array<string, mixed> $compound
     */
    private static function isContextFreeCompound(array $compound): bool
    {
        $known = array( 'type', 'universal', 'classes', 'ids', 'attributes', 'not', 'any', 'has', 'nth_child', 'first_child', 'last_child', 'root', 'resting_state_negations', 'zero_specificity', 'nth_type' );
        foreach ( $compound as $key => $value ) {
            if ( ! in_array($key, $known, true) ) {
                return false;
            }
        }
        if ( array() !== ($compound['ids'] ?? array()) || array() !== ($compound['attributes'] ?? array())
            || array() !== ($compound['not'] ?? array()) || array() !== ($compound['any'] ?? array())
            || array() !== ($compound['has'] ?? array())
            || null !== ($compound['nth_child'] ?? null) || null !== ($compound['nth_type'] ?? null)
            || ($compound['first_child'] ?? false) || ($compound['last_child'] ?? false) || ($compound['root'] ?? false)
            || 0 !== (int) ($compound['resting_state_negations'] ?? 0)
        ) {
            return false;
        }
        return is_string($compound['type'] ?? null) || ($compound['universal'] ?? false) || array() !== ($compound['classes'] ?? array());
    }

    /** @param array<string, mixed> $parsed */
    public function projectSemanticLeafSelector(string $selector, array $parsed, string $marker, AuthorStylesheetProjectionContext $context): string
    {
        return $this->projectSemanticTarget(':where(.' . $marker . ')', $selector, $parsed, $context);
    }

    /** @param array<string, mixed> $parsed */
    private function projectSemanticTarget(string $target, string $selector, array $parsed, AuthorStylesheetProjectionContext $context): string
    {
        $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
        return $target . $this->selectorSpecificityShims($parsed, $context) . $suffix;
    }

    /**
     * Extra arms for a selector whose subject is a label, the submit button or
     * the title of a source comment form. Core renders them afresh, with its own classes
     * and none of our markers. A universal subject already reaches them.
     *
     * @return array{title: list<string>, labels: list<string>, submit: list<string>}
     */
    public function projectRuntimeCommentControls(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        $host = CssSelectorMatcher::pseudoElementHost($selector);
        $source = $host['selector'] ?? $selector;
        $parsed = $host['parsed'] ?? $context->sourceStyles->parsedSelector($source);
        if ( ! ($parsed['supported'] ?? false) || self::hasBareUniversalSubject($parsed) ) {
            return array( 'title' => array(), 'labels' => array(), 'submit' => array() );
        }
        $elements = $this->matchingSourceElements($source, $parsed, $context);
        $controls = WordPressCommentForm::renderedControls($elements);
        $suffix = $host['suffix'] ?? '';
        $arms = array( 'title' => array(), 'labels' => array(), 'submit' => array() );
        if ( array() !== array_filter($elements, WordPressCommentForm::isReplyTitle(...)) ) {
            // The doubled class outranks Core's two-class margin reset. The id
            // is an attribute test because a source that renames Core's title
            // names neither the id nor the class, and pruning reads the source.
            $arms['title'][] = $this->projectSemanticTarget('.wp-block-post-comments-form.wp-block-post-comments-form :where([id="reply-title"])', $source, $parsed, $context) . $suffix;
        }
        foreach ( $controls['labels'] as $label ) {
            $arms['labels'][] = $this->projectSemanticTarget(':where(.wp-block-post-comments-form .comment-form ' . $label . ')', $source, $parsed, $context) . $suffix;
        }
        if ( null !== $controls['submit'] ) {
            // Core paints its button defaults at one class of specificity, some
            // of them after the author stylesheet. The block class stays
            // outside :where() to add one class to every submit rule: enough to
            // win, and the rules keep their source order of precedence.
            $arms['submit'][] = $this->projectSemanticTarget('.wp-block-post-comments-form :where(.comment-form ' . $controls['submit'] . ')', $source, $parsed, $context) . $suffix;
        }

        return $arms;
    }

    /** @param array<string, mixed> $parsed */
    public function projectRichTextSemanticSelector(string $selector, array $parsed, string $marker, AuthorStylesheetProjectionContext $context): string
    {
        $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
        return ':where(' . RichTextMarkerSelector::carrierSelectorList($marker) . ')' . $this->selectorSpecificityShims($parsed, $context) . $suffix;
    }

    /** @param array<string, mixed> $parsed */
    public function projectParagraphCarrierChildSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, bool $itemSlot = false): ?string
    {
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $combinators = $parsed['combinators'] ?? array();
        if ( ! is_array($rightmost) || '>' !== end($combinators) ) {
            return null;
        }
        $start = (int) $rightmost['start'];
        // The carrier re-parents the subject: inside it the subject is an only
        // child, while the carrier takes the subject's place among the source
        // siblings. Child-indexed pseudo-classes therefore move to the carrier.
        $sibling = self::splitChildIndexedPseudoClasses(substr($selector, $start));
        if ( null === $sibling ) {
            return null;
        }
        [ $subject, $position ] = $sibling;
        $arms = array();
        $classes = $itemSlot ? array(SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS) : array(AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS, SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS, AnchorLowering::IMAGE_LABEL_LINK_CARRIER_CLASS);
        foreach ( $classes as $class ) {
            $carrier = ':where(.' . $class . ')' . $position;
            $prefix = substr($selector, 0, $start);
            $projected = $prefix . $carrier . '>' . $subject;
            if ( ! $this->matchesEmittedMarkup($projected, $context) ) continue;
            // The same subject predicate guards the item slot: unrelated
            // synthetic paragraphs must not receive this item's placement.
            $arms[] = $itemSlot ? $prefix . $carrier . ':has(>' . $subject . ')' : $projected;
        }
        return array() === $arms ? null : implode(',', $arms);
    }

    /**
     * Split a compound into its remainder and its top-level child-indexed
     * pseudo-classes (`:first-child`, `:last-child`, `:only-child`,
     * `:nth-child()`, `:nth-last-child()`). Null when the compound depends on
     * its own type or on a sibling filter (`*-of-type`, `:nth-child(… of S)`),
     * which a carrier of another tag and class cannot stand in for; `$ofType`
     * splits off the `*-of-type` ones too.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function splitChildIndexedPseudoClasses(string $compound, bool $ofType = false): ?array
    {
        $rest = '';
        $position = '';
        $state = CssSyntaxScanner::state();
        for ( $offset = 0, $length = strlen($compound); $offset < $length; ) {
            if ( ':' === $compound[$offset] && 0 === $state['parens'] && 0 === $state['brackets'] && '' === $state['quote']
                && 1 === preg_match('/\G:(?!:)([a-z-]+)(\()?/i', $compound, $match, 0, $offset) ) {
                $name = strtolower($match[1]);
                $isOfType = str_ends_with($name, '-of-type');
                if ( $isOfType && ! $ofType ) {
                    return null;
                }
                if ( $isOfType || in_array($name, array( 'first-child', 'last-child', 'only-child', 'nth-child', 'nth-last-child' ), true) ) {
                    $end = $offset + strlen($match[0]);
                    if ( isset($match[2]) ) {
                        $close = CssSyntaxScanner::matchingClose($compound, $end - 1);
                        if ( null === $close || 1 === preg_match('/\sof\s/i', substr($compound, $end, $close - $end)) ) {
                            return null;
                        }
                        $end = $close + 1;
                    }
                    $position .= substr($compound, $offset, $end - $offset);
                    $offset = $end;
                    continue;
                }
            }
            $next = CssSyntaxScanner::consume($compound, $offset, $state);
            if ( null === $next ) {
                return null;
            }
            $rest .= substr($compound, $offset, $next - $offset);
            $offset = $next;
        }
        return array( '' === $rest ? '*' : $rest, $position );
    }

    /** Project child edges to retained anchors even when the rule addresses a descendant. */
    private function projectParagraphAnchorAncestorSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): ?string
    {
        $arms = array();
        foreach ($parsed['type_spans'] ?? array() as $span) {
            $index = (int) $span['compound'];
            if ($index === count($parsed['compounds']) - 1
                || 'a' !== strtolower($span['name']) || '>' !== ($parsed['combinators'][$index - 1] ?? null)
                || CssSelectorCompoundInspector::readsPosition($parsed['compounds'][$index])) continue;
            $start = (int) $span['start'];
            foreach ( array(SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS, AnchorLowering::IMAGE_LABEL_LINK_CARRIER_CLASS) as $class ) {
                $target = substr($selector, 0, $start) . ':where(.' . $class . ')>' . substr($selector, $start);
                $target = $this->rewriteSourceTagTypes($target, CssSelectorMatcher::parse($target), $context);
                if ($this->matchesEmittedMarkup($target, $context)) $arms[] = $target;
            }
        }
        return array() === $arms ? null : implode(',', $arms);
    }

    /**
     * Follow a sibling combinator (`.more + p`, `p ~ .more`) across a synthetic
     * paragraph. A loose inline element lowered into its own paragraph is that
     * paragraph's child, so the paragraph takes its place among the source
     * siblings. Each arm reads the carrier in place of the element it holds, at
     * the authored specificity: `:where(carrier):has(>.more) + p`.
     *
     * For `+` the element must also be the outermost one on that side of its
     * carrier; otherwise its source neighbour is inside the carrier with it.
     *
     * @param array<string, mixed> $parsed
     * @return list<string>
     */
    private function projectParagraphCarrierSiblingSelectors(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        $combinators = array_map(static fn (mixed $combinator): string => trim((string) $combinator), $parsed['combinators'] ?? array());
        if ( array() === array_intersect($combinators, array( '+', '~' ))
            || ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS) ) {
            return array();
        }
        $spans = CssSelectorTokenizer::tokenize($selector)['compound_spans'];
        if ( count($spans) !== count($parsed['compounds']) ) {
            return array();
        }

        $variants = array( array() );
        foreach ( $spans as $index => $span ) {
            $before = $combinators[$index - 1] ?? '';
            $after = $combinators[$index] ?? '';
            $precedesSibling = in_array($after, array( '+', '~' ), true);
            $compound = $parsed['compounds'][$index];
            // A compound naming no type, class, id or attribute matches the
            // carrier itself, so the authored arm already follows it.
            if ( ( ! $precedesSibling && ! in_array($before, array( '+', '~' ), true) )
                || ( null === ($compound['type'] ?? null) && array() === $compound['classes'] && array() === $compound['ids'] && array() === $compound['attributes'] ) ) {
                continue;
            }
            $split = self::splitChildIndexedPseudoClasses(substr($selector, $span['start'], $span['end'] - $span['start']));
            if ( null === $split ) {
                continue;
            }
            [ $subject, $position ] = $split;
            $subject .= ( '+' === $before ? ':where(:first-child)' : '' ) . ( '+' === $after ? ':where(:last-child)' : '' );
            $carrier = ':where(.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ')' . $position
                . ( $precedesSibling ? ':has(>' . $subject . ')' : '>' . $subject );
            foreach ( $variants as $variant ) {
                $variants[] = $variant + array( $span['start'] => array( 'end' => $span['end'], 'value' => $carrier ) );
            }
            if ( count($variants) > 8 ) {
                break;
            }
        }

        $arms = array();
        foreach ( array_slice($variants, 1) as $replacements ) {
            $projected = $this->replaceSelectorSpans($selector, $replacements);
            $projectedParsed = CssSelectorMatcher::parse($projected);
            if ( ! $projectedParsed['supported'] ) {
                continue;
            }
            $projected = $this->rewriteSourceTagTypes($projected, $projectedParsed, $context, self::sourceResolvedSiblingExclusion($parsed));
            if ( $this->matchesEmittedMarkup($projected, $context) ) {
                $arms[] = $projected;
            }
        }
        return $arms;
    }

    /** @param array<string, mixed> $parsed */
    private function projectInlineLayoutCarrierSelector(string $selector, array $parsed, bool $addressable): string
    {
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($rightmost) ) {
            return $selector;
        }
        $prefix = substr($selector, 0, (int) $rightmost['start']);
        $right = substr($selector, (int) $rightmost['start']);
        // The carrier adds no specificity: a reset such as `*{padding:0}` must
        // still lose to the class rules it loses to in the source.
        $carrier = 'p.' . AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS;
        // A content-wrapping <a> is pushed down onto the carrier as a child
        // wrapping the source leaf. Child combinators that targeted that leaf
        // must also reach it through the propagated anchor, or authored
        // typography on nested lockup spans is dropped.
        // One selector names both parents. After a prefix they stay apart: its
        // combinator applies to the carrier, never to the anchor inside it.
        $selectors = '' === trim($prefix)
            ? array($prefix . ':where(' . $carrier . ',' . $carrier . '>a) > ' . $right)
            : array($prefix . ':where(' . $carrier . ') > a > ' . $right, $prefix . ':where(' . $carrier . ') > ' . $right);
        // A simple addressable inline leaf may now use the carrier paragraph as
        // its native ID/class owner, keeping that selector alive after a text edit.
        // On ordinary carriers this extra selector matches nothing.
        $subject = trim($right);
        if ($addressable && preg_match('/^[#.][A-Za-z][A-Za-z0-9_-]*(?:[.#][A-Za-z][A-Za-z0-9_-]*)*$/', $subject)) {
            $selectors[] = $prefix . $carrier . $subject;
        }
        return implode(',', $selectors);
    }

    /** @param array<string, mixed> $parsed */
    private function projectTableDescendantSelector(string $selector, array $parsed, DOMElement $element, AuthorStylesheetProjectionContext $context): ?string
    {
        $tag = strtolower($element->tagName);
        // Only a table part can project here; skip the ancestor walk for the rest.
        if ( ! in_array($tag, array( 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th' ), true) ) {
            return null;
        }
        $table = 'table' === $tag ? $element : SourceDom::ancestorElement($element, 'table');
        if (in_array($tag, array('table', 'tr', 'td'), true)
            && $table instanceof DOMElement
            && (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\TableClassificationPolicy())->lowersTablePart($element)
        ) {
            $marker = $context->selectorProjections->semanticMarker($context->pathOf($element));
            if ('' !== $marker) {
                // A common carrier baseline lets authored rules beat Core's
                // block defaults without changing their relative specificity.
                return ':root .' . $marker . $this->projectSemanticLeafSelector($selector, $parsed, $marker, $context);
            }
        }
        // core/table saves the caption as the figure's own <figcaption>, without
        // its source tag, class or id, so no authored caption rule still matches.
        if ( 'caption' !== $tag
            && ( 'table' === $tag || ! TableSelectorProjectionPolicy::needsStructuralProjection($parsed, $element) )
        ) {
            return null;
        }
        $marker = $table instanceof DOMElement ? $context->savedTableMarker($table) : '';
        if ( 'caption' === $tag ) {
            return '' === $marker ? null : '.' . $marker . '>figcaption' . $this->selectorSpecificityShims($parsed, $context)
                . ( null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']) );
        }
        $path = $table instanceof DOMElement ? $this->serializedTableDescendantPath($table, $element, $context) : '';
        if ( '' === $marker || '' === $path ) {
            return null;
        }
        $suffix = null === $parsed['pseudo_state_suffix_span'] ? '' : substr($selector, $parsed['pseudo_state_suffix_span']['start']);
        return '.' . $marker . '>table>' . $path . $this->selectorSpecificityShims($parsed, $context) . $suffix;
    }

    private function serializedTableDescendantPath(DOMElement $table, DOMElement $element, AuthorStylesheetProjectionContext $context): string
    {
        $tableId = spl_object_id($table);
        return $context->selectorProjections->tableDescendantPath($tableId, spl_object_id($element), function () use ($table): array {
            $paths = array();
            foreach ( array( 'thead', 'tbody', 'tfoot' ) as $section ) {
                $rowIndex = 0;
                foreach ( $table->getElementsByTagName($section) as $sectionElement ) {
                    if ( $sectionElement instanceof DOMElement && $this->belongsToTable($sectionElement, $table) ) {
                        $paths[spl_object_id($sectionElement)] = $section;
                    }
                }
                foreach ( $table->getElementsByTagName('tr') as $row ) {
                    if ( ! $row instanceof DOMElement || ! $this->belongsToTable($row, $table) || $section !== $this->serializedTableSection($row) ) {
                        continue;
                    }
                    ++$rowIndex;
                    $rowPath = $section . '>tr:nth-child(' . $rowIndex . ')';
                    $paths[spl_object_id($row)] = $rowPath;
                    $cellIndex = 0;
                    foreach ( $row->childNodes as $cell ) {
                        if ( ! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) ) {
                            continue;
                        }
                        ++$cellIndex;
                        $paths[spl_object_id($cell)] = $rowPath . '>' . strtolower($cell->tagName) . ':nth-child(' . $cellIndex . ')';
                    }
                }
            }
            return $paths;
        });
    }

    /**
     * A structurally projected cell selector, split into its table and the
     * declaration tail (specificity shims and pseudo suffix) after the cell.
     *
     * @return array{table: DOMElement, marker: string, tail: string}|null
     */
    private function structuralTableCellTarget(string $projected, DOMElement $element, AuthorStylesheetProjectionContext $context): ?array
    {
        if ( ! in_array(strtolower($element->tagName), array( 'td', 'th' ), true) ) {
            return null;
        }
        $table = SourceDom::ancestorElement($element, 'table');
        if ( ! $table instanceof DOMElement ) {
            return null;
        }
        $marker = $context->savedTableMarker($table);
        $path = $this->serializedTableDescendantPath($table, $element, $context);
        $prefix = '.' . $marker . '>table>' . $path;
        if ( '' === $marker || '' === $path || ! str_starts_with($projected, $prefix) ) {
            return null;
        }
        return array( 'table' => $table, 'marker' => $marker, 'tail' => substr($projected, strlen($prefix)) );
    }

    /**
     * Cell paths covering exactly the matched cells, folding a whole table,
     * section, column or row into one path. Every folded path keeps the
     * per-cell path's specificity (three types, two pseudo-classes): `:is()`
     * counts as its most specific argument and `:nth-child(n)` matches every
     * position, so the cascade between authored rules is unchanged.
     *
     * @param array<int, DOMElement> $matched Matched cells keyed by object id.
     * @return list<string>
     */
    private function compactTableCellPaths(DOMElement $table, array $matched): array
    {
        $cell = ':is(td,th)';
        $sections = array();
        foreach ( array( 'thead', 'tbody', 'tfoot' ) as $section ) {
            $rows = array();
            foreach ( $table->getElementsByTagName('tr') as $row ) {
                if ( ! $row instanceof DOMElement || ! $this->belongsToTable($row, $table) || $section !== $this->serializedTableSection($row) ) {
                    continue;
                }
                $cells = array();
                foreach ( $row->childNodes as $child ) {
                    if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'td', 'th' ), true) ) {
                        $cells[] = $child;
                    }
                }
                $rows[] = $cells;
            }
            if ( array() !== $rows ) {
                $sections[$section] = $rows;
            }
        }
        $isMatched = static fn (DOMElement $element): bool => isset($matched[spl_object_id($element)]);
        $fullSection = static function (array $rows) use ($isMatched): bool {
            foreach ( $rows as $cells ) {
                if ( array() === $cells || count($cells) !== count(array_filter($cells, $isMatched)) ) {
                    return false;
                }
            }
            return true;
        };

        $full = array_filter($sections, $fullSection);
        if ( array() !== $sections && count($full) === count($sections) ) {
            $sectionSelector = 1 === count($sections) ? (string) array_key_first($sections) : ':is(' . implode(',', array_keys($sections)) . ')';
            return array( $sectionSelector . '>tr:nth-child(n)>' . $cell . ':nth-child(n)' );
        }

        $paths = array();
        foreach ( $sections as $section => $rows ) {
            if ( isset($full[$section]) ) {
                $paths[] = $section . '>tr:nth-child(n)>' . $cell . ':nth-child(n)';
                continue;
            }
            $covered = array();
            $columns = max(array_map('count', $rows));
            for ( $column = 0; $column < $columns; ++$column ) {
                $wholeColumn = true;
                foreach ( $rows as $cells ) {
                    if ( ! isset($cells[$column]) || ! $isMatched($cells[$column]) ) {
                        $wholeColumn = false;
                        break;
                    }
                }
                if ( $wholeColumn && count($rows) > 1 ) {
                    $paths[] = $section . '>tr:nth-child(n)>' . $cell . ':nth-child(' . ($column + 1) . ')';
                    foreach ( $rows as $cells ) {
                        $covered[spl_object_id($cells[$column])] = true;
                    }
                }
            }
            foreach ( $rows as $rowIndex => $cells ) {
                $remaining = array_filter($cells, static fn (DOMElement $element): bool => $isMatched($element) && ! isset($covered[spl_object_id($element)]));
                if ( array() === $remaining ) {
                    continue;
                }
                $rowPath = $section . '>tr:nth-child(' . ($rowIndex + 1) . ')';
                if ( count($cells) > 1 && count($cells) === count(array_filter($cells, $isMatched)) ) {
                    $paths[] = $rowPath . '>' . $cell . ':nth-child(n)';
                    continue;
                }
                foreach ( $remaining as $column => $element ) {
                    $paths[] = $rowPath . '>' . strtolower($element->tagName) . ':nth-child(' . ($column + 1) . ')';
                }
            }
        }
        return $paths;
    }

    private function serializedTableSection(DOMElement $element): string
    {
        return SourceDom::ancestorElement($element, 'thead') instanceof DOMElement
            ? 'thead'
            : (SourceDom::ancestorElement($element, 'tfoot') instanceof DOMElement ? 'tfoot' : 'tbody');
    }

    private function belongsToTable(DOMElement $element, DOMElement $table): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'table' === strtolower($parent->tagName) ) {
                return $parent === $table;
            }
        }
        return false;
    }

    /**
     * An `img` before `+` or `~` also names the figure the image became: the
     * next sibling follows that figure, not the image inside it. A figure of
     * the source keeps its own type, so only generated ones are named.
     *
     * @param array<string, mixed> $parsed
     * @return array<int, array{end: int, value: string}>
     */
    private function siblingImageReplacements(array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        $replacements = array();
        foreach ( $parsed['type_spans'] as $span ) {
            if ( 'img' !== strtolower((string) $span['name'])
                || ! in_array($parsed['combinators'][$span['compound'] ?? -1] ?? '', array( '+', '~' ), true)
                || ! $context->emits(SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS)
            ) {
                continue;
            }
            $guard = $context->emits('assets/materialized-svg/inline-svg-') ? $this->sourceImageTypeGuard($context) : '';
            $replacements[(int) $span['start']] = array(
                'end' => (int) $span['end'],
                'value' => ':is(img' . $guard . ',:where(.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '))',
            );
        }
        return $replacements;
    }

    /**
     * An ancestor saved under another tag, such as a figure of several things
     * that became a group, still has its source tag's marker.
     *
     * @param array<string, mixed> $parsed
     * @return array<int, array{end: int, value: string}>
     */
    private function loweredAncestorSpans(array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        $spans = array();
        foreach ( $parsed['type_spans'] as $span ) {
            $marker = $context->selectorProjections->tagMarker((string) $span['name']);
            if ( '' !== $marker && $span['compound'] < count($parsed['compounds']) - 1 && $context->emits($marker) ) {
                $spans[(int) $span['start']] = array( 'end' => (int) $span['end'], 'value' => ':is(' . $span['name'] . ',:where(.' . $marker . '))' );
            }
        }
        return $spans;
    }

    /** @param array<string, mixed> $parsed */
    public function projectImageSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, bool $wrapperOnly = false, bool $mediaText = false, string $mediaTextMarker = ''): string
    {
        if ( $mediaText && ! $wrapperOnly ) {
            if ( '' === $mediaTextMarker ) {
                return '';
            }
            // The source image's classes are intentionally not copied to the
            // native media-text wrapper: width constraints there resize the
            // whole text/image row. The marker is installed on the exact
            // generated media-text wrapper for this source image, so project
            // the declaration directly to its generated image.
            return NativeImageLeafPresentation::selectors(
                ':where(.' . $mediaTextMarker . ') .wp-block-media-text__media',
                $this->selectorSpecificityShims($parsed, $context)
            );
        }
        $projected = array();
        $rightmostType = strtolower((string) ($parsed['compounds'][count($parsed['compounds']) - 1]['type'] ?? ''));
        // Replacing the source type with a figure must not discard its source
        // provenance guard. A generated SVG image is not a source img subject,
        // and a source img is not an svg subject.
        $imageGuard = match ( $rightmostType ) {
            'img' => $this->sourceImageTypeGuard($context, $wrapperOnly),
            'svg' => $this->materializedSvgGuard($context, $wrapperOnly),
            default => '',
        };
        $linkSpan = null;
        if ( ! $wrapperOnly ) {
            foreach ( $this->matchingSourceElements($selector, $parsed, $context) as $image ) {
                $linkSpan = $this->imageParentLinkSpan($selector, $parsed, $image, $context);
                if ( null !== $linkSpan ) {
                    break;
                }
            }
        }
        // On the figure the core class only names the block. Its weight would let
        // `.slides img{opacity:0}` beat the author's stronger `.slides .shown`.
        $imageBlock = $wrapperOnly ? ':where(.wp-block-image)' : '.wp-block-image';
        $ancestors = $this->loweredAncestorSpans($parsed, $context);
        foreach ( $wrapperOnly ? array( '' ) : NativeImageLeafPresentation::LEAF_PATHS as $leafPath ) {
            $replacements = array(
                (int) $parsed['rightmost_rewrite_end'] => array(
                    'end' => (int) $parsed['rightmost_rewrite_end'],
                    'value' => $imageBlock . $leafPath . $imageGuard,
                ),
            );
            $rightmostType = $parsed['compounds'][count($parsed['compounds']) - 1]['type'] ?? null;
            if ( is_string($rightmostType) && in_array(strtolower($rightmostType), array( 'img', 'svg' ), true) ) {
                $typeSpan = end($parsed['type_spans']);
                if ( is_array($typeSpan) ) {
                    $replacements[(int) $typeSpan['start']] = array(
                        'end' => (int) $typeSpan['end'],
                        'value' => ':where(figure)' . $this->typeSpecificityShim($context),
                    );
                }
            }
            $replacements += $this->siblingImageReplacements($parsed, $context);
            // core/image absorbs the source anchor as its inner link. Move
            // that compound inside the figure, retaining the generated link's
            // baseline type weight as well as the authored compound's rank.
            if ( null !== $linkSpan && ' > a > img' === $leafPath ) {
                $link = substr($selector, $linkSpan['start'], $linkSpan['end'] - $linkSpan['start']);
                $replacements[$linkSpan['start']] = array(
                    'end' => (int) $parsed['rightmost_compound_span']['start'],
                    'value' => '',
                );
                $replacements[(int) $parsed['rightmost_rewrite_end']]['value'] = '.wp-block-image > ' . $link . $this->typeSpecificityShim($context) . ' > img' . $imageGuard;
            }
            $replacements += $this->accordionOpenState->plan($selector, $context)['arms'][0] ?? array();
            $arm = $this->replaceSelectorSpans($selector, $replacements + $ancestors);
            // An ancestor's tag still matches without its marker, so the
            // marker is no scope.
            if ( ! (new CoreSelectorScoping())->selectorIsScoped($this->replaceSelectorSpans($selector, $replacements)) ) {
                // The factory class is only a scope key, never a semantic
                // subject. Replacing * with :where() keeps its zero weight
                // and leaves the declaration on the same native image leaf.
                $arm = str_replace(str_contains($arm, '*.wp-block-image') ? '*.wp-block-image' : '.wp-block-image', ':where(.blocks-engine-image).wp-block-image', $arm);
            }
            $projected[] = $arm;
        }
        return implode(',', $projected);
    }

    /**
     * An `svg` subject whose SVG became an image in a synthetic paragraph.
     * The paragraph takes the SVG's place in the tree and the image keeps its
     * classes, so the type is the only part of the selector that changes.
     * `:where()` keeps the source specificity.
     *
     * @param array<string, mixed> $parsed
     */
    public function projectSyntheticSvgParagraphImageSelector(string $selector, array $parsed): string
    {
        $typeSpan = end($parsed['type_spans']);
        if ( ! is_array($typeSpan) || 'svg' !== strtolower($typeSpan['name']) || count($parsed['compounds']) - 1 !== $typeSpan['compound'] ) {
            return '';
        }
        $paragraph = ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS . ')';

        return implode(',', array_map(
            fn (string $leaf): string => $this->replaceSelectorSpans($selector, array(
                (int) $typeSpan['start'] => array( 'end' => (int) $typeSpan['end'], 'value' => $paragraph . $leaf ),
            )),
            array( '>img', '>:where(a)>img' )
        ));
    }

    /** Exclude materialized SVGs from source img subjects without adding specificity. */
    public function sourceImageTypeGuard(AuthorStylesheetProjectionContext $context, bool $figure = false): string
    {
        $guard = $this->materializedSvgGuard($context, $figure);

        return '' === $guard ? '' : ':not(' . $guard . ')';
    }

    /** Limit an image arm to materialized SVGs without adding specificity. */
    private function materializedSvgGuard(AuthorStylesheetProjectionContext $context, bool $figure): string
    {
        if ( ! $context->emits('assets/materialized-svg/inline-svg-') ) {
            return '';
        }
        $asset = '[src*="' . AssetMaterializationState::INLINE_SVG_FILE_PREFIX . '"]';
        if ( ! $figure ) {
            return ':where(' . $asset . ')';
        }
        $leaves = array_map(static fn (string $path): string => ':has(' . $path . $asset . ')', NativeImageLeafPresentation::LEAF_PATHS);

        return ':where(' . implode(',', $leaves) . ')';
    }

    private function typeSpecificityShim(AuthorStylesheetProjectionContext $context): string
    {
        // Deliberately a type selector: :not(.be-t-0) would add class, not
        // type, specificity and change the cascade of projected source rules.
        return '' === $context->authorStyles->specificityShim() ? '' : ':not(' . $context->authorStyles->specificityShim() . ')';
    }

    /** @param array<string, mixed> $parsed */
    public function selectorSpecificityShims(array $parsed, AuthorStylesheetProjectionContext $context, bool $includeState = false): string
    {
        return CssSpecificityProjection::shims(
            $parsed,
            $context->authorStyles->specificityShim(),
            $context->authorStyles->classSpecificityShim(),
            $context->authorStyles->idSpecificityShim(),
            $includeState
        );
    }

    /**
     * core/navigation renders a direct source anchor inside a list item of its
     * own, so every rendered anchor is the only child of its item. A structural
     * pseudo-class authored on that anchor (`nav a:last-child`) then describes
     * the item's position among its siblings, not the anchor's, and would reach
     * every link. Move it onto a zero-specificity item wrapper, and address the
     * anchor through the class core hard-codes on it (with the type specificity
     * shim, as for every other projected type), so the projected rule selects
     * the same links with the authored specificity. The `>` it introduces is a
     * relationship inside one block, which the editor shell variants skip for a
     * `:where(.wp-block-…)` child. A class (`nav a.btn`, `nav a:not(.btn)`) moves
     * for the same reason: no rendered anchor carries it, so the rule would
     * miss its link, or reach the very link it leaves out.
     *
     * @param array<string, mixed> $parsed
     */
    public function projectNavigationItemAnchorSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, bool $itemSubject = false): ?string
    {
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        $start = (int) $span['start'];
        $end = (int) $span['end'];
        // A dynamic state stays on the content anchor, and only as the
        // compound's trailing suffix; anything after it is left as authored.
        $bodyEnd = $end;
        $trailingState = '';
        $suffix = $parsed['pseudo_state_suffix_span'] ?? null;
        if ( is_array($suffix) ) {
            if ( (int) $suffix['end'] !== $end ) {
                return null;
            }
            $bodyEnd = (int) $suffix['start'];
            $trailingState = substr($selector, $bodyEnd, $end - $bodyEnd);
        }
        $typeLength = 0;
        foreach ( $parsed['type_spans'] as $typeSpan ) {
            if ( (int) $typeSpan['start'] >= $start ) {
                if ( 'a' !== strtolower((string) $typeSpan['name']) ) {
                    return null;
                }
                $typeLength = (int) $typeSpan['end'] - (int) $typeSpan['start'];
            }
        }
        $split = $this->splitNavigationItemCompound(substr($selector, $start, $bodyEnd - $start));
        if ( null === $split ) {
            return null;
        }
        $anchorOnly = $typeLength > 0 ? substr($split['rest'], $typeLength) : ltrim($split['rest'], '*');
        if ( '' === $anchorOnly && '' === $split['structural'] && ( '' === $split['item'] || ( 0 === $typeLength && ! $itemSubject && ! str_contains($split['item'], ':not(') ) ) ) {
            return null;
        }
        // Core renders a link's classes on its item, but a link that is a
        // subject of its own keeps them, so a negation has to ask both.
        $negations = '';
        if ( '' === $split['structural'] ) {
            preg_match_all('/:not\(((?:[^()\\\\]|\\\\.)*)\)/s', $split['item'], $negated);
            if ( count($negated[0]) !== substr_count($split['item'], ':not(') ) {
                return null;
            }
            foreach ( $negated[1] as $argument ) {
                $negations .= ':where(:not(' . ( $itemSubject ? ':has(>' . trim($argument) . ')' : trim($argument) ) . '))';
            }
        }
        $rest = $split['rest'];
        // Core renders a `<ul>` (and, for an overlay menu, more wrappers)
        // between the navigation and its items. A one-to-one menu has no
        // nested lists, so a child combinator before the anchor relaxes to a
        // descendant without reaching any other item.
        $replaceStart = $start;
        $lead = '';
        if ( preg_match('/\s*>\s*$/', substr($selector, 0, $start), $childCombinator) ) {
            $replaceStart = $start - strlen($childCombinator[0]);
            $lead = ' ';
        }
        if ( $itemSubject ) {
            // The link's box declarations belong to the item. Ask its direct
            // content anchor for retained attributes. :has() carries the
            // authored attribute weight, and :where() zeroes Core's class.
            // Dynamic states still stay on the link.
            if ( '' !== $trailingState ) {
                return null;
            }
            $anchorCondition = '' === $anchorOnly ? '' : ':has(>:where(.wp-block-navigation-item__content)' . $anchorOnly . ')';
            return $this->rewriteSourceTagTypes($selector, $parsed, $context, '', array(
                $replaceStart => array(
                    'end' => $end,
                    'value' => $lead . '.wp-block-navigation-item' . str_repeat(':not(.' . $context->authorStyles->classSpecificityShim() . ')', 3)
                        . $split['item'] . $negations . $split['structural'] . ( $typeLength > 0 ? $this->typeSpecificityShim($context) : '' ) . $anchorCondition,
                ),
            ));
        }
        // The type leads its compound; the rendered anchor's own class takes
        // that place.
        $subject = ':where(.wp-block-navigation-item__content)';
        if ( $typeLength > 0 ) {
            $subject .= $this->typeSpecificityShim($context) . substr($rest, $typeLength);
        } elseif ( str_starts_with($rest, '*') ) {
            $subject .= substr($rest, 1);
        } else {
            $subject .= $rest;
        }
        $subject .= $negations . $trailingState;
        return $this->rewriteSourceTagTypes($selector, $parsed, $context, '', array(
            $replaceStart => array( 'end' => $end, 'value' => $lead . ':where(.wp-block-navigation-item)' . $split['item'] . $split['structural'] . '>' . $subject ),
        ));
    }

    /**
     * Separate a compound selector's simple selectors into what moves onto the
     * rendered navigation item and what stays on its content anchor, or null
     * when the compound holds a simple selector this projection cannot place.
     *
     * core/navigation-link renders the anchor's classes (`className`) and id
     * (`anchor`) on the `<li>`; the `<a>` keeps its class, `href`, and runtime
     * state. So: classes, ids, `[class…]`/`[id…]` attribute selectors, the
     * structural pseudo-classes the matcher models (`:first-child`,
     * `:last-child`, `:nth-child(n)`, `:nth-of-type(n)`), and a `:not()` made of
     * one of those kinds alone move to the item. The type and `[href…]` stay on
     * the anchor (the caller keeps a trailing dynamic state there too). Any
     * other attribute (not rendered on the anchor), pseudo-class,
     * pseudo-element, or namespace declines, and the authored selector is kept.
     * Identifiers are consumed through the CSS scanner, so an escape such as
     * `\26 ` keeps its whitespace terminator.
     *
     * @return array{structural: string, item: string, rest: string}|null
     */
    private function splitNavigationItemCompound(string $compound): ?array
    {
        $structural = '';
        $item = '';
        $rest = '';
        $length = strlen($compound);
        for ( $offset = 0; $offset < $length; ) {
            $character = $compound[$offset];
            if ( '.' === $character || '#' === $character ) {
                $end = $this->cssIdentifierEnd($compound, $offset + 1);
                if ( null === $end ) {
                    return null;
                }
                $item .= substr($compound, $offset, $end - $offset);
                $offset = $end;
                continue;
            }
            if ( '[' === $character ) {
                $close = CssSyntaxScanner::matchingClose($compound, $offset);
                if ( null === $close ) {
                    return null;
                }
                $end = $close + 1;
                $attribute = substr($compound, $offset, $end - $offset);
                $owner = $this->navigationAttributeOwner($attribute);
                if ( null === $owner ) {
                    return null;
                }
                if ( 'item' === $owner ) {
                    $item .= $attribute;
                } else {
                    $rest .= $attribute;
                }
                $offset = $end;
                continue;
            }
            if ( ':' === $character ) {
                if ( ':' === ($compound[$offset + 1] ?? '') ) {
                    return null;
                }
                $nameEnd = $this->cssIdentifierEnd($compound, $offset + 1);
                if ( null === $nameEnd ) {
                    return null;
                }
                $name = strtolower(substr($compound, $offset + 1, $nameEnd - $offset - 1));
                $argument = null;
                $end = $nameEnd;
                if ( '(' === ($compound[$nameEnd] ?? '') ) {
                    $close = CssSyntaxScanner::matchingClose($compound, $nameEnd);
                    if ( null === $close ) {
                        return null;
                    }
                    $end = $close + 1;
                    $argument = trim(substr($compound, $nameEnd + 1, $end - $nameEnd - 2));
                }
                $owner = $this->navigationPseudoClassOwner($name, $argument);
                if ( null === $owner ) {
                    return null;
                }
                $token = substr($compound, $offset, $end - $offset);
                if ( 'structural' === $owner ) {
                    $structural .= $token;
                } elseif ( 'item' === $owner ) {
                    $item .= $token;
                } else {
                    $rest .= $token;
                }
                $offset = $end;
                continue;
            }
            if ( '*' === $character && 0 === $offset ) {
                $rest .= '*';
                ++$offset;
                continue;
            }
            if ( 0 === $offset ) {
                $end = $this->cssIdentifierEnd($compound, 0);
                if ( null !== $end ) {
                    $rest .= substr($compound, 0, $end);
                    $offset = $end;
                    continue;
                }
            }
            return null;
        }

        return array( 'structural' => $structural, 'item' => $item, 'rest' => $rest );
    }

    /**
     * Offset after the CSS identifier starting at $offset, consuming escapes
     * through the scanner (a hex escape takes its whitespace terminator), or
     * null when no identifier starts there.
     */
    private function cssIdentifierEnd(string $value, int $offset): ?int
    {
        $length = strlen($value);
        $end = $offset;
        while ( $end < $length ) {
            $character = $value[$end];
            if ( '\\' === $character ) {
                $escapeEnd = CssSyntaxScanner::escapeEnd($value, $end);
                if ( null === $escapeEnd ) {
                    return null;
                }
                $end = $escapeEnd;
                continue;
            }
            if ( ctype_alnum($character) || '-' === $character || '_' === $character || ord($character) >= 0x80 ) {
                ++$end;
                continue;
            }
            break;
        }

        return $end > $offset ? $end : null;
    }

    /**
     * Which rendered element an attribute selector on a source navigation
     * anchor can still address: `class` and `id` land on the `<li>`, `href` is
     * rendered on the `<a>`; nothing else is retained.
     *
     * @return 'item'|'anchor'|null
     */
    private function navigationAttributeOwner(string $attribute): ?string
    {
        if ( ! preg_match('/^\[\s*((?:\\\\.|[A-Za-z0-9_-])+)\s*(?:[~|^$*]?=|\])/', $attribute, $match) ) {
            return null;
        }
        $name = strtolower(stripslashes($match[1]));
        if ( 'class' === $name || 'id' === $name ) {
            return 'item';
        }

        return 'href' === $name ? 'anchor' : null;
    }

    /**
     * @return 'structural'|'item'|null
     */
    private function navigationPseudoClassOwner(string $name, ?string $argument): ?string
    {
        if ( null === $argument ) {
            return 'first-child' === $name || 'last-child' === $name ? 'structural' : null;
        }
        if ( 'nth-child' === $name || 'nth-of-type' === $name ) {
            return null !== CssSelectorMatcher::parseNthExpression($argument) ? 'structural' : null;
        }
        if ( 'not' !== $name || '' === $argument ) {
            return null;
        }
        // A negation moves with its single kind of content; a mixed argument
        // could not be split without changing what it negates.
        $negated = $this->splitNavigationItemCompound($argument);
        if ( null === $negated || '' !== $negated['rest'] ) {
            return null;
        }
        if ( '' !== $negated['structural'] && '' === $negated['item'] ) {
            return 'structural';
        }

        return '' !== $negated['item'] && '' === $negated['structural'] ? 'item' : null;
    }

    /**
     * Whether every match plays the given AuthorSelectorProjectionState::NAVIGATION_*
     * role in the navigation block that replaced it.
     *
     * @param list<DOMElement> $matches
     */
    public function matchesOnlyNavigationRole(array $matches, string $role, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( $matches as $element ) {
            if ( ! $context->selectorProjections->isNavigationSourcePath($context->pathOf($element), $role) ) {
                return false;
            }
        }

        return array() !== $matches;
    }

    /**
     * A source list that is the element core/navigation stands in for renders
     * as `<nav class="wp-block-navigation [classes]" id="[id]">` with the same
     * classes and id copied onto the inner `<ul class="wp-block-navigation__container">`,
     * the row that holds the items. A rule keyed by class or id reaches both,
     * and the navigation container reset keeps the copy from being placed a
     * second time (position, offsets, transforms, margin, padding, border).
     * A rule qualified by the list type (`#header ul#nav{float:right;
     * width:360px;position:relative;top:20px;gap:20px}`) reached only the
     * inner copy: a flex item whose float is ignored and whose offsets are
     * reset, so the menu lost its place. Replace the type with core's block
     * class, which both elements carry, so the rule behaves exactly like its
     * class or id form: placement lands on the block once, and row layout
     * (gap, wrapping, alignment) still reaches the item row. The shim keeps
     * the type's specificity; classes, ids and pseudo-classes in the compound
     * stay where they are, so the usual class projection still applies.
     * Existing semantic identities restrict the rendered match set to these
     * source lists. A list moved into an overlay targets the inner UL only,
     * since the native root now occupies its opener's source-control slot.
     *
     * @param array<string, mixed> $parsed
     * @param list<DOMElement> $matches
     */
    private function projectNavigationListHostSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, array $matches): ?string
    {
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        $start = (int) $span['start'];
        foreach ( $parsed['type_spans'] as $typeSpan ) {
            if ( (int) $typeSpan['start'] < $start ) {
                continue;
            }
            if ( ! in_array(strtolower((string) $typeSpan['name']), array( 'ul', 'ol' ), true) ) {
                return null;
            }
            // The source match set proves list ownership, not ownership of
            // every rendered navigation. Bind to those source identities so
            // a separate DIV opener cannot inherit a global UL box rule.
            $identities = array();
            foreach ($matches as $element) {
                $marker = $context->selectorProjections->semanticMarker($context->pathOf($element));
                if ('' === $marker) return null;
                $root = $context->selectorProjections->navigationListOwnsRoot($context->pathOf($element)) ? '' : 'ul';
                $identities[$marker] = $root . '.wp-block-navigation.' . $marker;
            }
            if (array() === $identities) return null;
            return $this->rewriteSourceTagTypes($selector, $parsed, $context, '', array(
                (int) $typeSpan['start'] => array(
                    'end' => (int) $typeSpan['end'],
                    'value' => ':where(' . implode(',', $identities) . ')' . $this->typeSpecificityShim($context),
                ),
            ));
        }
        // Without a type the authored compound already reaches the block.
        return null;
    }

    /**
     * core/navigation-link and core/navigation-submenu render a source `<li>` as
     * `<li class="wp-block-navigation-item">`, carrying the source item's
     * classes and id but not the source-type marker other list items receive.
     * A rule authored on the item (`#menu li{display:inline;padding-right:15px}`)
     * therefore matched nothing in WordPress, and the menu lost the spacing the
     * item's own box provided. Move the subject onto the rendered item class;
     * classes, ids and structural pseudo-classes come along, the `li`
     * type keeps its specificity through the type shim, and a trailing dynamic
     * state stays on the item, which is the same element it described.
     *
     * @param array<string, mixed> $parsed
     */
    public function projectNavigationListItemSelector(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): ?string
    {
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        $start = (int) $span['start'];
        $end = (int) $span['end'];
        $bodyEnd = $end;
        $trailingState = '';
        $suffix = $parsed['pseudo_state_suffix_span'] ?? null;
        if ( is_array($suffix) ) {
            if ( (int) $suffix['end'] !== $end ) {
                return null;
            }
            $bodyEnd = (int) $suffix['start'];
            $trailingState = substr($selector, $bodyEnd, $end - $bodyEnd);
        }
        $typeLength = 0;
        foreach ( $parsed['type_spans'] as $typeSpan ) {
            if ( (int) $typeSpan['start'] >= $start ) {
                if ( 'li' !== strtolower((string) $typeSpan['name']) ) {
                    return null;
                }
                $typeLength = (int) $typeSpan['end'] - (int) $typeSpan['start'];
            }
        }
        $split = $this->splitNavigationItemCompound(substr($selector, $start, $bodyEnd - $start));
        if ( null === $split ) {
            return null;
        }
        $rest = $split['rest'];
        if ( $typeLength > 0 ) {
            $rest = substr($rest, $typeLength);
        } elseif ( str_starts_with($rest, '*') ) {
            $rest = substr($rest, 1);
        }
        // Anything the rendered item does not carry (an `[href]`-like attribute)
        // leaves the authored selector alone.
        if ( '' !== $rest ) {
            return null;
        }
        $baseline = '';
        $matches = $this->matchingSourceElements($selector, $parsed, $context);
        if (array() !== $matches && array() === array_filter($matches, static fn(DOMElement $element): bool => '' === $context->selectorProjections->navigationSubject($context->pathOf($element)))) {
            // The same native-subject baseline as the independent anchor/item
            // projections, while retaining live sibling predicates and source
            // ancestry. Core defaults must not outrank typed item declarations.
            // The native item contributes one class of the shared four-class
            // baseline; retain the other three without changing author order.
            $baseline = str_repeat(':not(.' . $context->authorStyles->classSpecificityShim() . ')', 3);
        }
        // The native item class is the rule's single native scope: Core styles
        // `.wp-block-navigation .wp-block-navigation-item` (display:flex), so an
        // authored item rule keeps its own weight plus one class, the same scope
        // WordPressCompatCss gives every other projected native navigation part.
        $subject = '.wp-block-navigation-item' . $split['item'] . $split['structural']
            . ( $typeLength > 0 ? $this->typeSpecificityShim($context) : '' )
            . $baseline
            . $trailingState;
        return $this->rewriteSourceTagTypes($selector, $parsed, $context, '', array(
            $start => array( 'end' => $end, 'value' => $subject ),
        ) + $this->navigationSubmenuBoxReplacements($selector, $context, $matches)
            + $this->navigationListHostParentReplacements($selector, $parsed, $context, $matches));
    }

    /**
     * Core renders one list, without the source's classes, for a dropdown's
     * panel, the boxes in it and its list. A rule that names one of them on its
     * way to an entry (`.sub li{border-bottom:1px solid}`) addresses Core's
     * list instead, with the weight of the names it replaces. Core's class is
     * on every dropdown, so the name has to be as well.
     *
     * @param list<DOMElement> $matches
     * @return array<int, array{end: int, value: string}>
     */
    private function navigationSubmenuBoxReplacements(string $selector, AuthorStylesheetProjectionContext $context, array $matches): array
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] || array() === $matches ) return array();
        $levels = null;
        foreach ( $matches as $item ) {
            $found = $this->submenuBoxLevels($item, $tokens, $context);
            // One rule reaching a dropdown's entries and the bar's own through
            // the same name has no single place to address.
            if ( array() === $found || ( null !== $levels && $levels !== $found ) ) return array();
            $levels = $found;
        }

        $runs = array();
        foreach ( $levels as $index => $level ) $runs[$level][] = $index;
        $replacements = array();
        foreach ( $runs as $indexes ) {
            $first = min($indexes);
            $last = max($indexes);
            $names = array_slice($tokens['compounds'], $first, $last - $first + 1);
            if ( 1 === count($names) && in_array(strtolower($names[0]), array( 'ul', 'ol', '*' ), true) ) continue;
            foreach ( $names as $name ) if ( ! $this->namesEveryDropdown($matches[0], $name, $context) ) return array();
            $shims = '';
            foreach ( $names as $name ) $shims .= $this->selectorSpecificityShims(CssSelectorMatcher::parse($name), $context);
            $replacements[$tokens['compound_spans'][$first]['start']] = array(
                'end' => $tokens['compound_spans'][$last]['end'],
                'value' => ':where(.wp-block-navigation__submenu-container)' . $shims,
            );
        }

        return $replacements;
    }

    /**
     * A dropdown entry styled by a state of what holds it
     * (`.dropdown:hover .sub li{opacity:1}`) follows the rule for the entry at
     * rest onto Core's list; without it the entry stays as it rests.
     */
    private function projectOwnerStateDropdownItemSelector(string $selector, AuthorStylesheetProjectionContext $context): ?string
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $last = count($tokens['compounds']) - 1;
        if ( ! $tokens['supported'] || $last < 2 || 1 !== preg_match('/^li(?![\w-])/i', $tokens['compounds'][$last]) ) return null;
        $resting = preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $selector) ?? $selector;
        $parsed = $context->sourceStyles->parsedSelector($resting);
        if ( ! $parsed['supported'] || $resting === $selector ) return null;
        $matches = $this->matchingSourceElements($resting, $parsed, $context);
        if ( ! $this->matchesOnlyNavigationRole($matches, AuthorSelectorProjectionState::NAVIGATION_ITEM, $context) ) return null;
        $boxes = $this->navigationSubmenuBoxReplacements($selector, $context, $matches);
        if ( array() === $boxes ) return null;
        $start = $tokens['compound_spans'][$last]['start'];
        $shim = $context->authorStyles->classSpecificityShim();
        $replacements = $boxes + array( $start => array( 'end' => $start + 2, 'value' => '.wp-block-navigation-item' . $this->typeSpecificityShim($context) . ( '' === $shim ? '' : str_repeat(':not(.' . $shim . ')', 3) ) ) );
        krsort($replacements);
        foreach ( $replacements as $offset => $replacement ) $selector = substr_replace($selector, $replacement['value'], $offset, $replacement['end'] - $offset);

        return $selector;
    }

    /** @return list<string> */
    private function projectOwnerStateMenuLinkSelectors(string $selector, AuthorStylesheetProjectionContext $context): array
    {
        $resting = preg_replace(self::STATE_PSEUDO_CLASS_PATTERN, '', $selector) ?? $selector;
        if ( $resting === $selector ) return array();
        $parsed = $context->sourceStyles->parsedSelector($resting);
        if ( ! $parsed['supported'] || $context->selectorProjections->selectsCurrentNavigationState($resting) || $context->selectorProjections->selectsRestingNavigationState($resting) ) return array();
        $links = array_values(array_filter($this->matchingSourceElements($resting, $parsed, $context), static fn (DOMElement $element): bool => NavigationLinkItemRules::isMenuLink($element, $context)));
        $states = preg_match_all(self::STATE_PSEUDO_CLASS_PATTERN, substr($selector, 0, (int) (CssSelectorTokenizer::tokenize($selector)['compound_spans'][count($parsed['compounds']) - 1]['start'] ?? 0)));

        return NavigationLinkItemRules::arms($selector, $links, $context, $this->selectorSpecificityShims($parsed, $context) . str_repeat(':not(.' . $context->authorStyles->classSpecificityShim() . ')', (int) $states));
    }

    private function namesEveryDropdown(DOMElement $item, string $compound, AuthorStylesheetProjectionContext $context): bool
    {
        foreach ( array( 'ul', 'ol' ) as $tag ) {
            foreach ( $item->ownerDocument?->getElementsByTagName($tag) ?? array() as $list ) {
                $named = false;
                for ( $box = $list; $box instanceof DOMElement && ! $context->selectorProjections->isNavigationSourcePath($context->pathOf($box), AuthorSelectorProjectionState::NAVIGATION_ITEM); $box = $box->parentNode ) {
                    $named = $named || $context->sourceStyles->matches($box, $compound);
                }
                if ( $box instanceof DOMElement && ! $named ) return false;
            }
        }

        return true;
    }

    /**
     * The selector's ancestor compounds that name a box of a dropdown around
     * the item, each with how many dropdowns up from the item it is.
     *
     * @param array{compounds: list<string>, combinators: list<string>} $tokens
     * @return array<int, int>
     */
    private function submenuBoxLevels(DOMElement $item, array $tokens, AuthorStylesheetProjectionContext $context): array
    {
        $isItem = static fn (DOMElement $element): bool => $context->selectorProjections->isNavigationSourcePath($context->pathOf($element), AuthorSelectorProjectionState::NAVIGATION_ITEM);
        $levels = array();
        $level = 0;
        $element = $item;
        for ( $index = count($tokens['compounds']) - 2; $index >= 0; --$index ) {
            $combinator = $tokens['combinators'][$index];
            $sibling = in_array($combinator, array( '+', '~' ), true);
            do {
                if ( ! $sibling && $isItem($element) ) ++$level;
                $element = $sibling ? $element->previousElementSibling : $element->parentNode;
                if ( ! $element instanceof DOMElement ) return $levels;
                $matched = $context->sourceStyles->matches($element, $tokens['compounds'][$index]);
            } while ( ! $matched && in_array($combinator, array( ' ', '~' ), true) );
            if ( ! $matched ) return $levels;
            if ( $sibling || $isItem($element) ) continue;
            for ( $owner = $element->parentNode; $owner instanceof DOMElement && ! $isItem($owner); ) $owner = $owner->parentNode;
            // Outside every item the menu itself carries the source's classes.
            if ( ! $owner instanceof DOMElement ) return $levels;
            $levels[$index] = $level;
        }

        return $levels;
    }

    /**
     * A source list that is itself the navigation (`div#menu > ul > li`, with
     * the UL lowered to core/navigation) renders as two boxes: the native
     * `<nav>` root that carries the list's identity, and core's inner
     * `ul.wp-block-navigation__container` that holds the items. An item rule
     * whose parent compound is that list (`#menu > ul > li`) therefore has to
     * step through both: the list compound addresses the root through the
     * list's semantic identity, and a descendant hop through Core's responsive
     * wrappers reaches the container.
     * Otherwise `#menu > ul` looks for a UL child of `#menu` that no longer
     * exists, and the item loses its authored box (padding, height, display).
     * When the carrier owns the root instead, the source list maps directly
     * to the inner container, with a descendant hop through Core's wrappers.
     * Mixed root ownership is left alone.
     *
     * @param array<string, mixed> $parsed
     * @param list<DOMElement> $matches
     * @return array<int, array{end: int, value: string}>
     */
    private function navigationListHostParentReplacements(string $selector, array $parsed, AuthorStylesheetProjectionContext $context, array $matches): array
    {
        $compounds = $parsed['compounds'] ?? array();
        $combinators = $parsed['combinators'] ?? array();
        $parentIndex = count($compounds) - 2;
        if ( $parentIndex < 0 || '>' !== ($combinators[$parentIndex] ?? null) || array() === $matches ) {
            return array();
        }
        $type = strtolower((string) ($compounds[$parentIndex]['type'] ?? ''));
        if ( '' !== $type && ! in_array($type, array( 'ul', 'ol' ), true) ) {
            return array();
        }
        $identities = array();
        $ownsRoot = null;
        foreach ( $matches as $item ) {
            $list = $item->parentNode;
            if ( ! $list instanceof DOMElement ) {
                return array();
            }
            $path = $context->pathOf($list);
            $listOwnsRoot = $context->selectorProjections->navigationListOwnsRoot($path);
            if ( null !== $ownsRoot && $ownsRoot !== $listOwnsRoot ) {
                return array();
            }
            $ownsRoot = $listOwnsRoot;
            if ( ! $ownsRoot ) {
                if ( $parentIndex < 1 || '>' !== ($combinators[$parentIndex - 1] ?? null)
                    || ! $context->selectorProjections->isNavigationSourcePath($context->pathOf($item), AuthorSelectorProjectionState::NAVIGATION_ITEM) ) {
                    return array();
                }
                // Submenu lists live inside an item, not in the root container.
                for ( $ancestor = $list->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
                    if ( $context->selectorProjections->isNavigationSourcePath($context->pathOf($ancestor), AuthorSelectorProjectionState::NAVIGATION_ITEM) ) {
                        return array();
                    }
                }
                continue;
            }
            if ( '' === $type ) {
                continue;
            }
            $marker = $context->selectorProjections->semanticMarker($path);
            if ( '' === $marker ) {
                return array();
            }
            $identities[$marker] = '.wp-block-navigation.' . $marker;
        }
        if ( false === $ownsRoot ) {
            // The carrier, rather than this list, owns the navigation root.
            // Core inserts responsive wrappers before the item container: relax
            // the hop into the list, but keep its direct-child hop to the item.
            foreach ( $parsed['type_spans'] as $typeSpan ) {
                if ( $parentIndex !== ($typeSpan['compound'] ?? null) ) {
                    continue;
                }
                $listStart = (int) $typeSpan['start'];
                $replacements = array(
                    $listStart => array(
                        'end' => (int) $typeSpan['end'],
                        'value' => ':where(.wp-block-navigation__container)' . $this->typeSpecificityShim($context),
                    ),
                );
                if ( $parentIndex > 0 && '>' === ($combinators[$parentIndex - 1] ?? null) ) {
                    $hop = $listStart;
                    while ( $hop > 0 && ctype_space($selector[$hop - 1]) ) --$hop;
                    if ( $hop < 1 || '>' !== $selector[$hop - 1] ) return array();
                    $replacements[$hop - 1] = array( 'end' => $hop, 'value' => ' ' );
                }
                return $replacements;
            }
            return array();
        }
        // The parent compound ends where the `>` before the item begins.
        $parentEnd = (int) $parsed['rightmost_compound_span']['start'];
        while ( $parentEnd > 0 && ctype_space($selector[$parentEnd - 1]) ) --$parentEnd;
        if ( $parentEnd < 1 || '>' !== $selector[$parentEnd - 1] ) {
            return array();
        }
        --$parentEnd;
        while ( $parentEnd > 0 && ctype_space($selector[$parentEnd - 1]) ) --$parentEnd;
        $replacements = array(
            $parentEnd => array( 'end' => $parentEnd, 'value' => ' :where(.wp-block-navigation__container)' ),
        );
        if ( '' !== $type ) {
            foreach ( $parsed['type_spans'] as $typeSpan ) {
                if ( $parentIndex === ($typeSpan['compound'] ?? null) ) {
                    $replacements[(int) $typeSpan['start']] = array(
                        'end' => (int) $typeSpan['end'],
                        'value' => ':where(' . implode(',', $identities) . ')' . $this->typeSpecificityShim($context),
                    );
                }
            }
            if ( count($replacements) < 2 ) {
                return array();
            }
        }
        return $replacements;
    }

    /**
     * A data predicate on an ancestor compound does not survive lowering: the
     * block wrapper drops the attribute. Such a selector must bind through the
     * attribute markers its source matches carry instead of staying live.
     *
     * @param array<string, mixed> $parsed
     */
    private function hasDroppedDataAncestry(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): bool
    {
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $ancestry = is_array($rightmost) ? substr($selector, 0, (int) $rightmost['start']) : '';
        return 1 === preg_match('/\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=|\s*\])/i', $ancestry)
            && ! SourceAttributeSubjects::retainsDataPredicates($parsed, $context->authorStyles);
    }

    /** @param array<string, mixed> $parsed */
    public function hasUniversalStructuralLeaf(array $parsed): bool
    {
        $rightmost = CssSelectorCompoundInspector::rightmost($parsed['compounds']);
        return null === ($rightmost['type'] ?? null)
            && array() === ($rightmost['classes'] ?? array())
            && array() === ($rightmost['ids'] ?? array())
            && array() === ($rightmost['attributes'] ?? array())
            && array() === ($rightmost['not'] ?? array())
            && array() === ($rightmost['has'] ?? array())
            && ( null !== ($rightmost['nth_child'] ?? null) || ($rightmost['first_child'] ?? false) || ($rightmost['last_child'] ?? false) );
    }

    /**
     * The selector's subject (its last compound) is addressed by class alone.
     * Ancestor compounds such as a responsive variant scope do not change what
     * the rule sizes, so the subject's class still identifies the element.
     *
     * @param array<string, mixed> $parsed
     */
    private function hasClassBoundSubject(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        if ( array() === $compounds ) {
            return false;
        }

        return $this->isClassBoundSelector(array( 'compounds' => array( $compounds[array_key_last($compounds)] ) ));
    }

    /** @param array<string, mixed> $parsed */
    private function isClassBoundSelector(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        if ( 1 !== count($compounds) ) {
            return false;
        }
        $compound = $compounds[0];

        return array() !== ($compound['classes'] ?? array())
            && null === ($compound['type'] ?? null)
            && array() === ($compound['ids'] ?? array())
            && array() === ($compound['attributes'] ?? array());
    }

    /** @param array<int, array{end: int, value: string}> $replacements */
    private function replaceSelectorSpans(string $selector, array $replacements): string
    {
        ksort($replacements, SORT_NUMERIC);
        $output = '';
        $offset = 0;
        foreach ( $replacements as $start => $replacement ) {
            $output .= substr($selector, $offset, $start - $offset) . $replacement['value'];
            $offset = $replacement['end'];
        }
        return $output . substr($selector, $offset);
    }

    /**
     * Whether a typed selector whose subject is this source item has at least
     * the given selector's source specificity. Typed item subjects keep the
     * structural projection, so an untyped rival must share that tier for the
     * source specificity and order to keep arbitrating between them.
     *
     * @param array<string, mixed> $parsed
     */
    private function typedItemRuleOutranks(DOMElement $element, array $parsed, AuthorStylesheetProjectionContext $context): bool
    {
        $own = array_values(CssSelectorMatcher::specificityCounts($parsed));
        foreach ($context->authorStyles->typeSubjectSelectors(strtolower($element->tagName)) as $typed) {
            if ($typed['weight'] >= $own && CssSelectorMatcher::matches($element, $typed['parsed'])['matches']) {
                return true;
            }
        }
        return false;
    }

    /** Native gallery controls still match their source selectors, not block surrogates. */
    public function capturedCarouselControlPrelude(string $prelude, AuthorStylesheetProjectionContext $context): string
    {
        if (!$context->emits('data-carousel-source-control=')) return '';
        $arms = array();
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            $selector = trim($selector);
            $resting = self::restingSelector($selector);
            $offset = CssStylesheetTransformer::pseudoElementOffset($selector) ?? strlen($selector);
            $arm = substr($selector, 0, $offset) . ':where([data-carousel-source-control],[data-carousel-source-control] *)' . substr($selector, $offset);
            if ($this->matchesEmittedMarkup($resting . ':where([data-carousel-source-control],[data-carousel-source-control] *)', $context)) {
                $arms[] = $arm;
            }
        }
        return implode(',', $arms);
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function matchingSourceElements(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        $matches = $this->restingSourceElements($selector, $parsed, $context);
        if ( ! self::namesDeviceControlClass($parsed, $context) ) {
            return $matches;
        }
        // A control another device gives this class takes the rule there.
        [ 'controls' => $controls, 'matches' => $device ] = $context->deviceControls();
        foreach ( $controls as $control ) {
            if ( ! in_array($control, $matches, true) && ($device->matches($control, $selector, $parsed, true)['matches'] ?? false) ) {
                $matches[] = $control;
            }
        }
        return $matches;
    }

    /**
     * The elements a selector matches with the classes the document has at rest.
     *
     * @param array<string, mixed> $parsed
     * @return array<int, DOMElement>
     */
    public function restingSourceElements(string $selector, array $parsed, AuthorStylesheetProjectionContext $context): array
    {
        return $this->semanticPreparer->matchingSourceElements($context->authorStyles, $selector, $parsed);
    }
}
