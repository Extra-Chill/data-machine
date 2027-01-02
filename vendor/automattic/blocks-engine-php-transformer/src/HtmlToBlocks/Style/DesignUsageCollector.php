<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\BoxTreeWrapperEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\EditorCanvasBodyBackground;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;
use DOMText;

/**
 * Records which colours, font sizes, font families, spacing values and
 * content widths a source document actually renders, and how much of the
 * document each one covers.
 *
 * It reads the static author cascade the transformer already resolves for
 * each element ({@see StyleResolver::resolvedPresentationDeclarations()}) and
 * applies CSS inheritance and the user-agent defaults that matter for design
 * tokens (heading sizes, link colour, monospace code). It does not resolve a
 * second cascade and it does not change conversion: it runs after the blocks
 * are built and only reads the source DOM.
 *
 * There is no layout engine, so visual area is estimated. A run of text
 * weighs its character count times the square of its font size relative to
 * 16px: twice the size covers about four times the area. A background
 * weighs the text it contains plus one, so an empty coloured box still
 * counts once. Spacing weighs one per declared side. Heading text also
 * records its heading level (`heading_level`, 1 for `h1`), so the design
 * system can weigh a page title above a list of small entry titles. Text
 * rows carry the numeric font weight they render, and link and button rows
 * (and call-to-action backgrounds) the colour a `:hover` rule gives them
 * (`hover_color`, `!` when it is not one opaque colour), and the text or
 * background properties a media-conditional rule can change for them
 * (`conditional`).
 *
 * A `light-dark()` colour reads as its light argument, the scheme a
 * WordPress theme renders by default, and is scheme-conditional like a
 * `prefers-color-scheme` variant: a fixed text or element colour would
 * override the dark argument. The root canvas is the exception, because the
 * author rule that paints it outranks the global-styles body background.
 * schemeColorFindings() names the values whose dark argument no theme.json
 * token carries.
 *
 * The result is per-document aggregate data. Colours are canonical hex,
 * sizes are pixels, family stacks keep their authored spelling, and weights
 * are integers so that adding documents up in any order gives the same
 * totals.
 */
final class DesignUsageCollector
{
    public const SCHEMA = 'blocks-engine/design-usage/v1';

    private const SKIPPED_TAGS = array('script', 'style', 'noscript', 'template', 'head', 'meta', 'link', 'title', 'svg', 'math', 'iframe', 'object', 'select', 'option', 'datalist', 'canvas', 'video', 'audio', 'picture', 'img');

    /** Inherited text properties whose media-conditional variants usage rows record. */
    private const CONDITIONAL_TEXT_FAMILIES = array('color', 'font-family', 'font-size', 'font-weight');

    /** Text properties a control's inner label can state for itself. */
    private const LABEL_TEXT_PROPERTIES = array('font-family', 'font-size', 'font-weight', 'text-transform', 'letter-spacing', 'color');

    private const HEADING_EM = array('h1' => 2.0, 'h2' => 1.5, 'h3' => 1.17, 'h4' => 1.0, 'h5' => 0.83, 'h6' => 0.67);

    private const MONOSPACE_TAGS = array('code', 'pre', 'kbd', 'samp', 'tt');

    private const SPACING_PROPERTIES = array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-inline', 'padding-block', 'padding-inline-start', 'padding-inline-end', 'padding-block-start', 'padding-block-end', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-inline', 'margin-block', 'margin-inline-start', 'margin-inline-end', 'margin-block-start', 'margin-block-end', 'gap', 'row-gap', 'column-gap');

    /** Physical sides the logical padding properties set in horizontal left-to-right text. */
    private const PADDING_SIDES = array(
        'padding-inline' => array('left', 'right'), 'padding-block' => array('top', 'bottom'),
        'padding-inline-start' => array('left'), 'padding-inline-end' => array('right'),
        'padding-block-start' => array('top'), 'padding-block-end' => array('bottom'),
        'padding-top' => array('top'), 'padding-right' => array('right'), 'padding-bottom' => array('bottom'), 'padding-left' => array('left'),
    );

    /** Style families read at the desktop reference viewport when media rules set them, and their properties. */
    private const DESKTOP_READ_FAMILIES = array(
        'color' => array('color'),
        'background' => array('background-color', 'background'),
        'font-family' => array('font-family'),
        'font-size' => array('font-size'),
        'font-weight' => array('font-weight'),
        'line-height' => array('line-height'),
    );

    /** Bindable properties of class-styled elements and the style family a variant of each declares. */
    private const CLASS_STYLE_FAMILIES = array(
        'color' => 'color', 'background-color' => 'background', 'font-size' => 'font-size', 'font-family' => 'font-family',
        'padding-top' => 'padding', 'padding-right' => 'padding', 'padding-bottom' => 'padding', 'padding-left' => 'padding',
    );

    /** @var array<string,array<string,mixed>> */
    private array $text = array();
    /** @var array<string,array<string,mixed>> */
    private array $backgrounds = array();
    /** @var array<string,array<string,mixed>> */
    private array $spacing = array();
    /** @var array<string,array<string,mixed>> */
    private array $widths = array();

    /**
     * Body text a page sets in its prose column: paragraphs, and the
     * addresses that convert to paragraphs too. A page authored later types
     * its text into paragraphs, so their column is the one it joins.
     */
    public const BODY_TEXT_TAGS = array('p', 'address');

    private ?float $proseWidth = null;
    /** @var array{0:float,1:float} Inline padding around the prose column, left and right. */
    private array $prosePadding = array(0.0, 0.0);
    /** @var array<string,array{viewport:int,left:float,width:float}> */
    private array $proseColumns = array();
    /** @var list<array{viewport:int,left:float,right:float,cap:string,font_size:string,rtl:bool}> */
    private array $proseMeasure = array();
    /** @var list<array{viewport:int,left:float,width:float}> Every body paragraph's column, per viewport. */
    private array $proseColumnCandidates = array();
    /** Core's own mobile breakpoint, in pixels. */
    private const PHONE_BELOW = 600;
    /** @var array<string,mixed>|null See phoneText(). */
    private ?array $phoneText = null;
    /** @var array<string,array<string,array<string,true>>> Class list => property => observations. */
    private array $classStyles = array();
    /** @var list<array<string,mixed>> One observation per rendered heading, never inherited from a text descendant. */
    private array $headingTypography = array();
    /** @var list<array<string,string>> Resolved, explicitly authored button looks. */
    private array $buttonLooks = array();
    /** @var array<string,int> Family each rendered core/button control inherits from its parent ('' when none is resolved) => controls. */
    private array $buttonContextFamilies = array();
    /** @var \SplObjectStorage<DOMElement,null> Source controls emitted as core/button, deduplicated by DOM identity. */
    private \SplObjectStorage $buttonElements;
    /** @var \SplObjectStorage<DOMElement,null> Submits only a form provider emits as core/button. */
    private \SplObjectStorage $providerSubmits;
    /** @var list<array<string,string>> Looks of the submits a form provider emits. */
    private array $submitLooks = array();
    private float $rootPx = 16.0;
    private int $elements = 0;

    /** The body's typeface when it applies at every width, else ''. */
    private string $rootFontKey = '';

    /** @var array<string,int> Class => rendered elements that state the root font where they would inherit it. */
    private array $rootFontRestatements = array();

    /** @var array<string,list<list<string>>> Class => per rendered element that states the root font inside another font, the classes of the ancestor setting that other font. */
    private array $rootFontReturns = array();

    /** @var array<string,array{set:int,seen:int}> Class => rendered elements, and those that set another font than the root's. */
    private array $otherFontClasses = array();
    /** @var array<string,bool> Primary family other than the root's that a rule states => whether it meets an element stating the root font. */
    private array $otherFontFamilies = array();
    /** @var array<string,true> Classes on an element that author rules give more than one font: without the winning rule another one paints. */
    private array $contestedFontClasses = array();
    /** @var array<string,true> Authored `light-dark()` colour values, by value. */
    private array $schemeColors = array();

    /** Inline elements a run of paragraph text may hold. */
    private const PHRASING_TAGS = array('a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'dfn', 'em', 'i', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr');

    /** Upper bound on the `light-dark()` values one finding lists. */
    private const SCHEME_COLOR_LIMIT = 10;

    /**
     * @param BoxTreeWrapperEvidence|null $capture The route's bound capture evidence. Usage is what renders, and a
     *        subtree the capture observed `display: none` at every viewport rendered nothing, even when the static
     *        cascade cannot tell (a container style query, a script-set state).
     */
    public function __construct(private readonly StyleResolver $resolver, private readonly ?BoxTreeWrapperEvidence $capture = null)
    {
    }

    /**
     * @param list<DOMElement> $buttonElements Controls owned by emitted core/button blocks.
     * @param list<DOMElement> $providerSubmits Submits a form provider emits as core/button.
     * @return array<string,mixed>
     */
    public function collect(DOMElement $body, array $buttonElements = array(), array $providerSubmits = array()): array
    {
        $this->buttonElements = new \SplObjectStorage();
        $this->providerSubmits = new \SplObjectStorage();
        foreach ($buttonElements as $element) $this->buttonElements->offsetSet($element);
        foreach ($providerSubmits as $element) if (!$this->buttonElements->offsetExists($element)) $this->providerSubmits->offsetSet($element);
        $this->text = $this->backgrounds = $this->spacing = $this->widths = $this->classStyles = array();
        $this->elements = 0;
        $this->proseWidth = null;
        $this->prosePadding = array(0.0, 0.0);
        ['columns' => $this->proseColumns, 'candidates' => $this->proseColumnCandidates, 'centered' => $centeredProse, 'measure' => $this->proseMeasure] = DeclarativeProseColumns::collect($body, $this->resolver);
        $this->headingTypography = $this->buttonLooks = $this->submitLooks = $this->buttonContextFamilies = $this->schemeColors = array();
        $resolvedRootPx = $this->resolver->typography()->documentRootFontSize($body);
        $this->rootPx = $resolvedRootPx ?? 16.0;
        $html = $body->parentNode instanceof DOMElement && 'html' === strtolower($body->parentNode->tagName) ? $body->parentNode : null;
        $htmlDeclarations = null !== $html ? $this->declarations($html) : array();
        $bodyDeclarations = $this->declarations($body);

        // The canvas paints the body background when it has one, else the
        // root element's, else the user agent's white. `transparent` is none.
        $bodyBackground = self::painted($this->backgroundColor($bodyDeclarations));
        $htmlBackground = self::painted($this->backgroundColor($htmlDeclarations));
        $rootBackground = $bodyBackground ?? $htmlBackground;
        $canvas = null !== $rootBackground && CssColor::opaque($rootBackground) ? (string) CssColor::hex($rootBackground) : '#ffffff';
        $rootContext = array(
            'color' => '#000000',
            'size' => $this->rootPx,
            'size_known' => true,
            'family' => null,
            'background' => $canvas,
            'role' => 'body',
            'heading_level' => 0,
            'weight' => 400,
            'hover_color' => null,
            'color_authored' => false,
            'line_height' => 'normal',
            'conditional' => array(),
        );
        $htmlContext = null !== $html ? $this->inherit($rootContext, $html, $htmlDeclarations) : $rootContext;
        // The root size is already html's own: a relative one applies once.
        if (null !== $resolvedRootPx) $htmlContext['size'] = $this->rootPx;
        $bodyContext = $this->inherit($htmlContext, $body, $bodyDeclarations);
        $bodyContext['background'] = $canvas;
        $this->rootFontKey = self::unconditionalFamilyKey($bodyContext);
        $this->rootFontRestatements = $this->rootFontReturns = $this->otherFontClasses = array();
        $this->otherFontFamilies = $this->contestedFontClasses = array();
        if ('' !== $this->rootFontKey) $this->observeOtherFonts($body, self::primaryFamily((string) $bodyContext['family']), array());
        ksort($this->otherFontFamilies, SORT_STRING);
        $mass = $this->walkChildren($body, $bodyContext);
        // Text in the cells of a row gives no column, but still shows where the
        // page sets text on a phone.
        $cells = array_filter($this->proseColumnCandidates, static fn(array $column): bool => !empty($column['cell']));
        $this->phoneText = array() === $cells ? null : self::phoneText($this->proseColumnCandidates);
        // Neither a max-width nor a resolvable layout described the column:
        // the boxes the capture observed for body text still prove it.
        if (null === $this->proseWidth && array() === $this->proseColumns && null !== ($captured = $this->capturedProseColumns($body))) {
            ['columns' => $this->proseColumns, 'candidates' => $this->proseColumnCandidates] = $captured;
        }
        // A wider window never narrows a page's own text column: text set
        // narrower there than on a phone is a caption's or a card's.
        if (array() !== $this->proseColumns && end($this->proseColumns)['width'] < reset($this->proseColumns)['width']) $this->proseColumns = array();
        if (array() === $this->proseColumns) $this->proseWidth ??= $centeredProse;
        $this->phoneText ??= self::phoneText($this->proseColumnCandidates);
        // The text of listed entries says where the page sets text on a phone,
        // not which column a page's own text is in.
        $this->proseColumnCandidates = array_filter($this->proseColumnCandidates, static fn(array $column): bool => empty($column['listed']) && empty($column['cell']));
        $this->proseColumnCandidates = array_values(array_unique(array_map(static fn(array $column): array => array('viewport' => $column['viewport'], 'left' => self::number($column['left']), 'width' => self::number($column['width'])), $this->proseColumnCandidates), SORT_REGULAR));
        $this->addBackground($canvas, 'root', max(1, $mass), $rootBackground ?? $canvas);
        $this->spacingFrom($body, $bodyDeclarations, $bodyContext['size']);
        [$wrapperFamily, $wrapperClasses] = $this->pageWrapperFont($body, $bodyContext);
        $wrapperContexts = array();
        if (null === $wrapperFamily) [$wrapperClasses, $wrapperContexts] = $this->rootFontRestatingClasses($body);
        $wrapperClasses = array_values(array_filter($wrapperClasses, fn(int|string $class): bool => !isset($this->contestedFontClasses[$class])));
        $wrapperContexts = array_diff_key($wrapperContexts, $this->contestedFontClasses);

        $root = array(
            'background' => $canvas,
            'background_authored' => null !== $rootBackground,
            'canvas_owner' => null !== $html && (null === $bodyBackground) !== (null === $htmlBackground) && $this->plainCanvas($html) && $this->plainCanvas($body) ? (null === $bodyBackground ? 'html' : 'body') : null,
            'color' => $bodyContext['color'],
            'font_family' => $wrapperFamily ?? $bodyContext['family'],
            'font_size_px' => self::number($bodyContext['size']),
            'line_height' => $bodyContext['line_height'],
            'font_size_authored' => isset($bodyDeclarations['font-size']) || isset($htmlDeclarations['font-size']) || $this->resolver->typography()->hasAuthoredHtmlFontSize($body),
            'conditional' => array_values(array_filter(
                array('color', 'background', 'font-family', 'font-size', 'line-height'),
                fn(string $family): bool => $this->conditionalRootFamily($body, $family) || (null !== $html && $this->conditionalRootFamily($html, $family))
            )),
        );

        $rootColorTokens = $rootDesignTokens = array();
        // Root-declared tokens only: resolving them needs no per-element cascade.
        foreach ($this->resolver->customProperties->root() as $name => $_value) {
            $value = $this->resolver->customProperties->resolve('var(' . $name . ')');
            $rootDesignTokens[$name] = $value;
            // Channel tuples become colours only in their consuming function.
            foreach (array($value, 'hsl(' . $value . ')') as $candidate) {
                if (!CssColor::opaque($candidate)) continue;
                $rootColorTokens[$name] = CssColor::hex($candidate);
                break;
            }
        }

        $headerOverlay = HeaderOverlay::collect($body, $this->resolver, $this->capture);
        $deviceVariables = $this->resolver->authorViewport->overlayChangingVariables();
        sort($deviceVariables, SORT_STRING);
        return array(
            'schema' => self::SCHEMA,
            'root_font_size_px' => null !== $resolvedRootPx ? self::number($resolvedRootPx) : null,
            'root_font_size_authored' => $this->resolver->typography()->hasAuthoredHtmlFontSize($body),
            'root' => $root,
            'root_font_wrapper_classes' => $wrapperClasses,
            'root_color_tokens' => $rootColorTokens,
            'root_design_tokens' => $rootDesignTokens,
            'text' => self::rows($this->text),
            'backgrounds' => self::rows($this->backgrounds),
            'spacing' => self::rows($this->spacing),
            'widths' => self::rows($this->widths),
            'prose_width_px' => $this->proseWidth,
            'prose_padding_px' => null === $this->proseWidth ? null : array_map(self::number(...), $this->prosePadding),
            'class_styles' => $this->classStyleRows(),
            'heading_typography' => $this->headingTypography,
            'button_looks' => $this->buttonLooks,
            'submit_looks' => $this->submitLooks,
            'button_context_families' => $this->buttonContextFamilies,
            'total_mass' => max(1, $mass),
            'element_count' => $this->elements,
        ) + (array() === $deviceVariables ? array() : array('device_variables' => $deviceVariables))
            + (array() === $this->proseColumns ? array() : array('prose_columns' => array_values($this->proseColumns)))
            + (array() === $this->proseMeasure ? array() : array('prose_measure' => $this->proseMeasure))
            + (array() === $wrapperContexts ? array() : array('root_font_wrapper_contexts' => $wrapperContexts))
            + (array() === $this->otherFontFamilies ? array() : array('other_font_families' => $this->otherFontFamilies))
            + (array() === $headerOverlay ? array() : array('header_overlay' => array_map(static fn(array $row): array => array_map(self::number(...), $row), $headerOverlay)))
            + (array() === $this->proseColumnCandidates ? array() : array('prose_column_candidates' => $this->proseColumnCandidates))
            + (null === $this->phoneText ? array() : array('phone_text' => $this->phoneText));
    }

    /**
     * The box all body paragraphs span together at the narrowest viewport
     * they are measured at, a phone's, with the content boxes around it: the
     * body's and each named element's. How far the text stays from the
     * screen's edge often shows only there.
     *
     * @param list<array<string,mixed>> $candidates
     * @return array{viewport:int,left:float|int,width:float|int,page:array{left:float,width:float}|null,wrappers:list<array<string,mixed>>}|null
     */
    private static function phoneText(array $candidates): ?array
    {
        $viewports = array_filter(array_column($candidates, 'viewport'), static fn(int $viewport): bool => $viewport < self::PHONE_BELOW);
        if (array() === $viewports) return null;
        $narrowest = min($viewports);
        $boxes = array_values(array_filter($candidates, static fn(array $box): bool => $narrowest === $box['viewport']));
        usort($boxes, static fn(array $a, array $b): int => $a['left'] <=> $b['left']);
        $right = max(array_map(static fn(array $box): float => (float) $box['left'] + (float) $box['width'], $boxes));
        $box = static fn(array $box): array => array('left' => self::number((float) $box['left']), 'width' => self::number((float) $box['width'])) + $box;
        return array('viewport' => $narrowest) + $box(array('left' => $boxes[0]['left'], 'width' => $right - (float) $boxes[0]['left'])) + array(
            'page' => isset($boxes[0]['page']) ? $box($boxes[0]['page']) : null,
            'wrappers' => array_map($box, $boxes[0]['wrappers'] ?? array()),
        );
    }

    /**
     * The family a page wrapper renders for all of the body's content: a
     * builder canvas (`body > div.canvas > ...`) that sets the font every
     * text run inherits, so body's own family is never seen. Walks the
     * chain of sole rendered children down from body; every element on it
     * that changes the family must set the same one. Also returns the
     * classes of those elements that no other element in the document
     * carries: a class rule there restates the root font for its only
     * targets.
     *
     * @param array<string,mixed> $context
     * @return array{0:?string,1:list<string>}
     */
    private function pageWrapperFont(DOMElement $body, array $context): array
    {
        $family = null;
        $carriers = array();
        for ($element = $this->soleRenderedChild($body); null !== $element; $element = $this->soleRenderedChild($element)) {
            $inherited = $context['family'];
            $context = $this->inherit($context, $element, $this->declarations($element));
            if ($context['family'] === $inherited) continue;
            if (null === $context['family'] || (null !== $family && $family !== $context['family'])) return array(null, array());
            $family = $context['family'];
            $carriers[] = $element;
        }
        if (null === $family || in_array('font-family', $context['conditional'], true)) return array(null, array());
        $counts = array();
        foreach ($body->getElementsByTagName('*') as $element) {
            foreach (array_unique(SourceDom::tokens($element->getAttribute('class'))) as $class) $counts[$class] = ($counts[$class] ?? 0) + 1;
        }
        $classes = array();
        foreach ($carriers as $element) {
            foreach (SourceDom::tokens($element->getAttribute('class')) as $class) if ('' !== $class && 1 === $counts[$class]) $classes[$class] = true;
        }
        $classes = array_keys($classes);
        sort($classes, SORT_STRING);
        return array($family, $classes);
    }

    /**
     * Classes whose every element in the document states the root font, and
     * at least one where it would inherit that font anyway (`<div
     * class="font-sans">` under a body in the same font). Others may state it
     * inside another font (a badge in a display heading): they need the
     * class there, so each comes with the classes that always set that other
     * font. An element the walk did not render was not observed, so its
     * classes do not qualify.
     *
     * @return array{0:list<string>,1:array<string,list<list<string>>>} The
     *     classes, and per class that states the root font inside other
     *     fonts, the setting classes of each such place.
     */
    private function rootFontRestatingClasses(DOMElement $body): array
    {
        $stated = $this->rootFontRestatements + $this->rootFontReturns;
        if (array() === $stated) return array(array(), array());
        $counts = array();
        foreach ($body->getElementsByTagName('*') as $element) {
            foreach (array_unique(SourceDom::tokens($element->getAttribute('class'))) as $class) $counts[$class] = ($counts[$class] ?? 0) + 1;
        }
        $classes = $contexts = array();
        foreach (array_keys($stated) as $class) {
            $returns = $this->rootFontReturns[$class] ?? array();
            if (($this->rootFontRestatements[$class] ?? 0) + count($returns) !== ($counts[$class] ?? 0)) continue;
            $places = array();
            foreach ($returns as $tokens) {
                $setters = array_values(array_filter($tokens, fn(string $token): bool => ($this->otherFontClasses[$token]['set'] ?? 0) === ($this->otherFontClasses[$token]['seen'] ?? -1)));
                if (array() === $setters) continue 2;
                sort($setters, SORT_STRING);
                $places[implode(' ', $setters)] = $setters;
            }
            ksort($places, SORT_STRING);
            if (array() !== $places) $contexts[(string) $class] = array_values($places);
            if (isset($this->rootFontRestatements[$class])) $classes[] = (string) $class;
        }
        sort($classes, SORT_STRING);
        ksort($contexts, SORT_STRING);
        return array($classes, $contexts);
    }

    /**
     * Records the families other than the root font that author rules state,
     * at any viewport, and whether each one meets an element that states the
     * root font: on that element, or on an ancestor it could inherit from.
     * An icon font on empty `<i>` elements never does. Hidden elements count
     * too, as a script may show them. Also records the classes of elements
     * several families are stated for: the losing one would show there if the
     * winning rule yielded to Global Styles.
     *
     * @param array<string,true> $inherited Other families the ancestors state.
     */
    private function observeOtherFonts(DOMElement $element, string $root, array $inherited): void
    {
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement || in_array(strtolower($child->tagName), self::SKIPPED_TAGS, true)) continue;
            $declared = $this->resolver->authorDeclaredPropertyValues($child, array('font', 'font-family'));
            $inline = SourceDeclarations::parse($child->getAttribute('style'));
            $stated = array();
            foreach (array('font', 'font-family') as $property) {
                foreach (array_merge($declared[$property] ?? array(), isset($inline[$property]) ? array($inline[$property]) : array()) as $value) {
                    $value = $this->resolver->customProperties->resolveCascaded((string) $value, $child);
                    if ('font' === $property) $value = CssFontShorthand::expand($value, true)['font-family'] ?? '';
                    $family = self::primaryFamily($value);
                    if ('' !== $family && !in_array($family, array('inherit', 'unset'), true)) $stated[$family] = true;
                }
            }
            if (count($stated) > 1) $this->contestedFontClasses += array_fill_keys(SourceDom::tokens($child->getAttribute('class')), true);
            $others = $inherited + array_diff_key($stated, array($root => true));
            foreach (array_keys($others) as $family) $this->otherFontFamilies[$family] = ($this->otherFontFamilies[$family] ?? false) || isset($stated[$root]);
            $this->observeOtherFonts($child, $root, $others);
        }
    }

    /** The first family of a stack, as DesignSystem::familyKey() spells it. */
    private static function primaryFamily(string $stack): string
    {
        return strtolower((string) preg_replace('/\s+/', ' ', CssFontFamily::names(self::clean($stack))[0] ?? ''));
    }

    /**
     * Records how an element's own font relates to the root font, and which
     * element the context's font comes from (`font_source`).
     *
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $context
     * @param array<string,string> $declarations
     * @return array<string,mixed> The context.
     */
    private function observeRootFont(DOMElement $element, array $parent, array $context, array $declarations): array
    {
        if ('' === $this->rootFontKey) return $context;
        $classes = array_values(array_unique(SourceDom::tokens($element->getAttribute('class'))));
        [$own, $inherited] = array(self::unconditionalFamilyKey($context), self::unconditionalFamilyKey($parent));
        if ($own !== $inherited || $context['family'] !== $parent['family']) $context['font_source'] = $classes;
        $states = !in_array($this->keyword($declarations['font-family'] ?? null), array(null, 'inherit', 'unset'), true);
        foreach ($classes as $class) {
            $this->otherFontClasses[$class] ??= array('set' => 0, 'seen' => 0);
            $this->otherFontClasses[$class]['seen']++;
            if ($own !== $this->rootFontKey && ($states || $own !== $inherited)) $this->otherFontClasses[$class]['set']++;
            if (!$states || $own !== $this->rootFontKey) continue;
            if ($inherited === $this->rootFontKey) $this->rootFontRestatements[$class] = ($this->rootFontRestatements[$class] ?? 0) + 1;
            else $this->rootFontReturns[$class][] = $parent['font_source'] ?? array();
        }
        return $context;
    }

    /**
     * The font stack a context renders at every width, spelled without case,
     * quotes or spaces, or '' when it is unknown or conditional.
     *
     * @param array<string,mixed> $context
     */
    private static function unconditionalFamilyKey(array $context): string
    {
        if (!is_string($context['family']) || in_array('font-family', $context['conditional'], true)) return '';
        return CssFontFamily::stackKey($context['family']);
    }

    /** The only rendered element child of `$element` beside blank text, or null. */
    private function soleRenderedChild(DOMElement $element): ?DOMElement
    {
        $sole = null;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                if ('' !== trim($child->data)) return null;
                continue;
            }
            if (!$child instanceof DOMElement || in_array(strtolower($child->tagName), self::SKIPPED_TAGS, true) || $child->hasAttribute('hidden') || 'none' === strtolower(trim($this->declarations($child)['display'] ?? ''))) continue;
            if (null !== $sole) return null;
            $sole = $child;
        }
        return $sole;
    }

    /**
     * @param array<string,mixed> $context
     * @return int text mass under the element
     */
    private function walkChildren(DOMElement $element, array $context): int
    {
        $mass = 0;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $length = mb_strlen(trim((string) preg_replace('/\s+/u', ' ', $child->data)));
                if (0 === $length) continue;
                $runMass = max(1, (int) round($length * ($context['size'] / 16) ** 2));
                $mass += $runMass;
                $this->addText($context, $runMass);
                continue;
            }
            if ($child instanceof DOMElement) $mass += $this->walkElement($child, $context);
        }
        return $mass;
    }

    /**
     * Whether a control shows its own box: a fill that is not fully
     * transparent, or a visible border on every side.
     *
     * @param array<string,string> $declarations
     */
    private function paintsBox(array $declarations, ?string $background, float $fontPx): bool
    {
        if (null !== $background && (CssColor::parse($background)[3] ?? 0) > 0) return true;
        $border = CssValueSplitter::splitTopLevelWhitespace(self::clean($declarations['border'] ?? ''));
        $style = strtolower(self::clean($declarations['border-style'] ?? '')) ?: strtolower(implode(' ', array_filter($border, static fn(string $token): bool => 1 === preg_match('/^(?:solid|dashed|dotted|double|groove|ridge|inset|outset)$/i', $token))));
        if (1 !== preg_match('/^(?:solid|dashed|dotted|double|groove|ridge|inset|outset)$/', $style)) return false;
        $width = self::clean($declarations['border-width'] ?? '');
        if ('' === $width) foreach ($border as $token) if (null !== CssLength::toPx($token, $this->rootPx, $fontPx)) $width = $token;
        return '' === $width || (CssLength::toPx($width, $this->rootPx, $fontPx) ?? 1.0) > 0.0;
    }

    /** @param array<string,string> $declarations */
    private function paintsSurface(array $declarations, ?string $background, float $fontPx): bool
    {
        return $this->paintsBox($declarations, $background, $fontPx)
            || 1 === preg_match('/gradient\(|url\(/i', ($declarations['background-image'] ?? '') . ' ' . ($declarations['background'] ?? ''));
    }

    /**
     * The border every side of a control paints (`1px solid #111111`), `none`
     * without one, or null where the sides differ or a part has no fixed value.
     *
     * @param array<string,string> $declarations
     * @param array<string,mixed> $context
     */
    private function uniformBorder(array $declarations, array $context): ?string
    {
        $painted = array();
        foreach (CssValueInspector::borderSides(array_map(self::clean(...), $declarations)) as $side) {
            $width = 'none' === $side['style'] || 'hidden' === $side['style'] ? 0.0
                : (array('thin' => 1.0, 'medium' => 3.0, 'thick' => 5.0)[$side['width']] ?? CssLength::toPx($side['width'], $this->rootPx, (float) $context['size']));
            $color = 'currentcolor' === strtolower($side['color']) ? $context['color'] : $side['color'];
            if (null === $width || ($width > 0.0 && null === CssColor::hex((string) $color))) return null;
            $painted[0.0 === $width ? 'none' : CssLength::format($width) . ' ' . $side['style'] . ' ' . (CssColor::opaque((string) $color) ? CssColor::hex((string) $color) : $color)] = true;
        }
        return 1 === count($painted) ? (string) array_key_first($painted) : null;
    }

    /** @param array<string,mixed> $parent */
    private function walkElement(DOMElement $element, array $parent): int
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, self::SKIPPED_TAGS, true) || $element->hasAttribute('hidden')) return 0;
        $declarations = $this->declarations($element);
        if ($this->neverDisplayed($element)) return 0;
        if ('none' === $this->keyword($declarations['display'] ?? '')) {
            if ($this->shownAtReference($element)) $this->walkReferenceHeadings($element, $parent, $declarations);
            return 0;
        }
        return $this->walkVisible($element, $parent, $declarations, $tag);
    }

    /**
     * Body text columns from the capture's boxes: the widest body text box
     * per captured viewport (`columns`) and every body text box
     * (`candidates`), or null when the capture observed none. Body text is
     * what renders as a paragraph: a `p` or `address`, or a `div` holding
     * only a run of text, outside page chrome, forms and controls. A box
     * outside its viewport, or only as wide as its text, is not a column, and
     * the box of a listed entry is only a candidate. So is one in a cell that
     * stands beside another and holds no more than half of the body text
     * ({@see DeclarativeProseColumns::collect()}). A page whose widest viewport
     * shows no column has none. A column also names the content box of each named element around it, outermost
     * first (`wrappers`).
     *
     * @return array{columns:list<array{viewport:int,left:float,width:float,wrappers?:list<array{tag:string,id:string,classes:list<string>,left:float,width:float}>}>,candidates:list<array{viewport:int,left:float,width:float}>}|null
     */
    private function capturedProseColumns(DOMElement $body): ?array
    {
        if (null === $this->capture || ! $this->capture->hasEvidence()) return null;
        $columns = $candidates = $texts = array();
        $held = new \SplObjectStorage();
        $page = $this->capture->renderedContentBoxes($body) ?? array();
        $wrapperBoxes = new \SplObjectStorage();
        $viewports = array_keys($this->capture->viewportWidths() ?? array());
        foreach ($body->getElementsByTagName('*') as $element) {
            if (! $element instanceof DOMElement || ! self::isBodyText($element) || $this->sizedByItsText($element)) continue;
            $ancestors = array();
            for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                $tag = strtolower($ancestor->tagName);
                if (in_array($tag, array('aside', 'form', 'a', 'button', 'label'), true) || in_array(ShellLandmarkPolicy::elementLandmarkKind($ancestor), array('header', 'nav', 'footer'), true)) continue 2;
                array_unshift($ancestors, $ancestor);
            }
            // A folded subtree can carry boxes from its own capture even at
            // widths where the merged document hides that device's copy.
            $shown = array() === $viewports ? null : DeviceDocumentCopies::devicesShowing($element, $viewports);
            $boxes = $this->capture->renderedBoxes($element, $shown) ?? array();
            if (array() === $boxes) continue;
            $wrappers = array();
            foreach ($ancestors as $ancestor) {
                if (!$wrapperBoxes->offsetExists($ancestor)) {
                    $observed = array();
                    foreach ($this->capture->renderedContentBoxes($ancestor) ?? array() as $viewport => $box) {
                        $wrapper = DeclarativeProseColumns::wrapper($ancestor, $box['left'], $box['width']);
                        if (null !== $wrapper) $observed[$viewport] = $wrapper;
                    }
                    $wrapperBoxes[$ancestor] = $observed;
                }
                foreach ($wrapperBoxes[$ancestor] as $viewport => $wrapper) $wrappers[$viewport][] = $wrapper;
            }
            $textLength = mb_strlen(trim($element->textContent), 'UTF-8');
            foreach (array($element, ...$ancestors) as $holder) {
                $lengths = $held->offsetExists($holder) ? $held[$holder] : array();
                foreach ($boxes as $box) {
                    $width = (int) round($box['viewport']);
                    $lengths[$width] = ($lengths[$width] ?? 0) + $textLength;
                }
                $held[$holder] = $lengths;
            }
            $texts[] = array($element, $ancestors, $wrappers, $boxes);
        }
        // Many text runs share the same holders. Their captured geometry is
        // unchanged throughout this pass, so check each holder once per width.
        $beside = array();
        $rects = array();
        $titles = new \SplObjectStorage();
        foreach ($texts as [$element, $ancestors, $wrappers, $boxes]) {
            $listed = DeclarativeProseColumns::isListed($element, $titles);
            foreach ($boxes as $box) {
                $viewport = (int) round($box['viewport']);
                if ($box['left'] < 0 || $box['left'] + $box['width'] > $viewport + 1) continue;
                $column = array('viewport' => $viewport, 'left' => $box['left'], 'width' => $box['width']);
                $cell = false;
                foreach (array($element, ...$ancestors) as $holder) {
                    if (2 * $held[$holder][$viewport] > $held[$body][$viewport]) continue;
                    if ($beside[$viewport][spl_object_id($holder)] ??= $this->standsBeside($holder, $viewport, $rects)) {
                        $cell = true;
                        break;
                    }
                }
                $candidates[] = $column + array('page' => $page[$viewport] ?? null, 'wrappers' => $wrappers[$viewport] ?? array(), 'listed' => $listed, 'cell' => $cell);
                if (!$listed && !$cell && $box['width'] > ($columns[$viewport]['width'] ?? 0)) $columns[$viewport] = $column + (isset($wrappers[$viewport]) ? array('wrappers' => $wrappers[$viewport]) : array());
            }
        }
        if (array() === $candidates) return null;
        ksort($columns);
        if (array_key_last($columns) !== max(array_column($candidates, 'viewport'))) $columns = array();
        return array('columns' => array_values($columns), 'candidates' => $candidates);
    }

    /**
     * Whether the capture laid the element out next to one of its siblings.
     *
     * @param array<int, \SplObjectStorage<DOMElement, ?array{left:float,right:float,top:float,bottom:float}>> $rects
     */
    private function standsBeside(DOMElement $element, int $viewport, array &$rects): bool
    {
        if (!$element->parentNode instanceof DOMElement) return false;
        $atWidth = $rects[$viewport] ??= new \SplObjectStorage();
        $rect = function (DOMElement $node) use ($atWidth, $viewport): ?array {
            if (!$atWidth->offsetExists($node)) $atWidth[$node] = $this->renderedRect($node, $viewport);
            return $atWidth[$node];
        };
        $own = $rect($element);
        if (null === $own) return false;
        foreach (SourceDom::elementElementChildren($element->parentNode) as $sibling) {
            if ($sibling->isSameNode($element) || null === ($other = $rect($sibling))) continue;
            if ($other['top'] < $own['bottom'] - 1 && $own['top'] < $other['bottom'] - 1 && ($other['right'] <= $own['left'] + 1 || $own['right'] <= $other['left'] + 1)) return true;
        }
        return false;
    }

    /** @return array{left:float,right:float,top:float,bottom:float}|null */
    private function renderedRect(DOMElement $element, int $viewport): ?array
    {
        $placement = $this->capture?->renderedPlacement($element)[$viewport] ?? null;
        foreach (null === $placement ? array() : ($this->capture?->renderedBoxes($element) ?? array()) as $box) {
            if ($viewport === (int) round($box['viewport'])) return array('left' => $box['left'], 'right' => $box['left'] + $box['width'], 'top' => $placement['top'], 'bottom' => $placement['bottom']);
        }
        return null;
    }

    /** Whether the element renders as a paragraph of body text. */
    private static function isBodyText(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        if ('' === trim($element->textContent)) return false;
        if (in_array($tag, self::BODY_TEXT_TAGS, true)) return true;
        if ('div' !== $tag) return false;
        // A box whose whole text is a link holds a control, not body text.
        $prose = false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && ! in_array(strtolower($child->tagName), self::PHRASING_TAGS, true)) return false;
            if (! $child instanceof DOMElement || 'a' !== strtolower($child->tagName)) $prose = $prose || '' !== trim($child->textContent);
        }
        return $prose;
    }

    /**
     * Whether the capture laid the element out as a row flex item that states
     * no size of its own and does not grow: its box is as wide as its text,
     * not as a column. So is a line of text in boxes that hold nothing else,
     * the outermost such an item (a tab's label).
     */
    private function sizedByItsText(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if (! $parent instanceof DOMElement) return false;
        if ($this->isOneLine($element)) {
            while (array() === array_intersect($this->capture?->usedValues($parent, 'display') ?? array(), array('flex', 'inline-flex'))
                && $parent->parentNode instanceof DOMElement && 1 === SourceDom::childElementCount($parent) && trim($parent->textContent) === trim($element->textContent)) {
                $element = $parent;
                $parent = $element->parentNode;
            }
        }
        $flex = array_intersect($this->capture?->usedValues($parent, 'display') ?? array(), array('flex', 'inline-flex'));
        $row = array_intersect_key($this->capture?->usedValues($parent, 'flex-direction') ?? array(), $flex);
        if (array() === array_intersect($row, array('row', 'row-reverse'))) return false;
        if (array() !== array_diff($this->capture?->usedValues($element, 'flex-grow') ?? array(), array('0'))) return false;
        $declarations = $this->declarations($element);
        foreach (array('width', 'flex-basis', 'flex') as $property) {
            if (! in_array(CssValueInspector::declared($declarations, $property), array('', 'auto', 'none', 'initial', 'unset', '0 1 auto', '0 0 auto'), true)) return false;
        }
        return true;
    }

    /** Whether the capture laid the element's text out on one line at every viewport. */
    private function isOneLine(DOMElement $element): bool
    {
        $heights = array_column($this->capture?->borderBoxWidths($element) ?? array(), 'height');
        $sizes = array_map(floatval(...), $this->capture?->usedValues($element, 'font-size') ?? array());
        return array() !== $heights && array() !== $sizes && max($heights) < 2 * min($sizes);
    }

    /**
     * The elements that alone wrap a control's whole label, outermost first:
     * `<a><div>Contact</div></a>`. Empty when the control holds its own text
     * or anything beside the label.
     *
     * @return list<DOMElement>
     */
    private function labelChain(DOMElement $control): array
    {
        $chain = array();
        for ($element = $control; ; $element = $child) {
            $child = null;
            foreach ($element->childNodes as $node) {
                if (XML_COMMENT_NODE === $node->nodeType || (XML_TEXT_NODE === $node->nodeType && '' === trim((string) $node->textContent))) continue;
                if (!$node instanceof DOMElement || null !== $child) return $chain;
                $child = $node;
            }
            if (null === $child || '' === trim($child->textContent)) return $chain;
            $chain[] = $child;
        }
    }

    /** Whether the capture observed the element `display: none` at every viewport. */
    private function neverDisplayed(DOMElement $element): bool
    {
        $display = $this->capture?->usedValues($element, 'display');
        return null !== $display && array('none') === array_values(array_unique($display));
    }

    /**
     * A subtree hidden at rest that a media rule shows at the desktop
     * reference viewport (a desktop-only hero beside its phone copy) renders
     * its headings there, at the size usage reads for every heading. Record
     * those heading observations so their rendered sizes get a preset, while
     * the resting document alone keeps weighting the usage scale. Class-list
     * observations are not usage weight: they prove what an author class
     * renders where it is shown, so text in that subtree can still bind its
     * class paint to native block support instead of staying CSS-owned.
     *
     * @param array<string,mixed> $parent
     * @param array<string,string> $declarations
     */
    private function walkReferenceHeadings(DOMElement $element, array $parent, array $declarations): void
    {
        $usage = array($this->text, $this->backgrounds, $this->spacing, $this->widths, $this->elements);
        $this->walkVisible($element, $parent, $declarations, strtolower($element->tagName));
        [$this->text, $this->backgrounds, $this->spacing, $this->widths, $this->elements] = $usage;
    }

    /** Whether a media rule that applies at the desktop reference viewport overrides a resting `display: none`. */
    private function shownAtReference(DOMElement $element): bool
    {
        if (isset(SourceDeclarations::inline($element)['display']) || !$this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, 'layout')) return false;
        $display = $this->resolver->authorViewport->reference($element, array('display'))['display'] ?? null;
        return null !== $display && 'none' !== strtolower(self::clean($display));
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,string> $declarations
     */
    private function walkVisible(DOMElement $element, array $parent, array $declarations, string $tag): int
    {
        ++$this->elements;
        $context = $this->inherit($parent, $element, $declarations);
        $context = $this->observeRootFont($element, $parent, $context, $declarations);
        // Track a prose column independently of the most frequent site container
        // (which may be a wide grid or navigation wrapper).
        $context['prose_excluded'] = !empty($parent['prose_excluded']) || in_array($tag, array('header', 'footer', 'aside', 'form'), true);
        $context['prose_grid'] = !empty($parent['prose_grid']) || in_array(self::clean($declarations['display'] ?? ''), array('grid', 'inline-grid', 'flex', 'inline-flex'), true);
        $maximum = CssLength::toPx(self::clean($declarations['max-width'] ?? ''), $this->rootPx, $context['size']);
        $context['prose_width'] = $parent['prose_width'] ?? null;
        $context['prose_padding'] = $parent['prose_padding'] ?? array(0.0, 0.0);
        if (null !== $maximum && $maximum > 0) {
            // The column is the box's content: a border-box container's inline
            // padding insets its text from the max-width edge.
            $padding = $this->paddingObservations($declarations, (float) $context['size']);
            $inset = array_map(static fn(string $side): float => str_ends_with($side, 'px') ? (float) $side : 0.0, array($padding['padding-left'], $padding['padding-right']));
            $content = 'border-box' === strtolower(self::clean($this->resolver->cascade->declarations($element)['box-sizing'] ?? '')) ? $maximum - $inset[0] - $inset[1] : $maximum;
            if ($content > 0 && (null === $context['prose_width'] || $content < $context['prose_width'])) {
                $context['prose_width'] = $content;
                $context['prose_padding'] = $inset;
            }
        }
        if (in_array($tag, self::BODY_TEXT_TAGS, true) && !$context['prose_excluded'] && !$context['prose_grid'] && '' !== trim($element->textContent) && null !== $context['prose_width'] && $context['prose_width'] > ($this->proseWidth ?? 0)) {
            $this->proseWidth = $context['prose_width'];
            $this->prosePadding = $context['prose_padding'];
        }
        $background = $this->backgroundColor($declarations);
        $opaque = null !== $background && CssColor::opaque($background);
        $nativeButton = FormControlClassifier::isNativeButton($element);
        $control = 'a' === $tag || $nativeButton || 'button' === strtolower($element->getAttribute('role'));
        if ($opaque) {
            $context['background'] = (string) CssColor::hex($background);
            if ($control) $context['role'] = 'button';
        }
        // The family a button would render if it inherited instead of
        // stating one: its parent's. A button element typeface may yield to
        // inheritance only where that is the family it states.
        if ($this->buttonElements->offsetExists($element)) {
            $contextFamily = is_string($parent['family']) ? $parent['family'] : '';
            $this->buttonContextFamilies[$contextFamily] = ($this->buttonContextFamilies[$contextFamily] ?? 0) + 1;
        }
        // A provider submit counts only where it shows a button: one that is
        // plain text or stays hidden is no evidence of the site's buttons.
        $isSubmit = $this->providerSubmits->offsetExists($element) && $this->paintsSurface($declarations, $background, (float) $context['size'])
            && !$this->resolver->hiddenState()->isVisuallyHiddenAtRest($element);
        $isButton = $isSubmit || $this->buttonElements->offsetExists($element);
        // A button look is a styled control: an authored corner. Its size
        // joins the look only when the button states one; an inherited size
        // belongs to the surrounding text, not to the button. A styled
        // native button with no authored corner renders the square default its
        // core/button restates (ButtonPatternContext::nativePresentationStyle()),
        // so it votes that corner; one painting the user-agent chrome does not.
        $corner = $declarations['border-radius'] ?? null;
        if (null === $corner && $nativeButton && $isButton
            && array() === array_intersect_key($declarations, array_flip(array('border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius')))
            && !NativeButtonChrome::userAgentFaceAndRadius($element, $this->resolver)) $corner = '0px';
        // A link that paints a box renders the same square default, which its
        // core/button also restates (GeneratedBlockStyleProjector). A bare text
        // link shows no corner, so it states no button look.
        if (null === $corner && 'a' === $tag && $isButton
            && array() === preg_grep('/^border-(?:top|bottom|start|end)-(?:left|right|start|end)-radius$/', array_keys($declarations))
            && $this->paintsBox($declarations, $background, (float) $context['size'])) $corner = '0px';
        if ($isButton && null !== $corner) {
            $lookDeclarations = array_map(self::clean(...), array('border-radius' => $corner) + $declarations);
            $padding = $this->paddingObservations($lookDeclarations, (float) $context['size']);
            if (array() === array_filter($padding, static fn(string $value): bool => '' === $value || str_starts_with($value, '!'))) $lookDeclarations['padding'] = ($padding['padding-top'] === $padding['padding-bottom'] && $padding['padding-right'] === $padding['padding-left'])
                ? ($padding['padding-top'] === $padding['padding-right'] ? $padding['padding-top'] : $padding['padding-top'] . ' ' . $padding['padding-right']) : implode(' ', array_values($padding));
            // Text properties an inner label states are the ones its button renders.
            $labelOwners = array();
            $stated = $declarations;
            $textContext = $context;
            foreach ($this->labelChain($element) as $label) {
                $labelDeclarations = $this->declarations($label);
                $textContext = $this->inherit($textContext, $label, $labelDeclarations);
                foreach (array_intersect_key($labelDeclarations, array_flip(self::LABEL_TEXT_PROPERTIES)) as $property => $value) {
                    if (in_array(strtolower(self::clean($value)), array('inherit', 'unset'), true)) continue;
                    $stated[$property] = $value;
                    $lookDeclarations[$property] = self::clean($value);
                    $labelOwners[$property] = $label;
                }
            }
            if (!isset($lookDeclarations['font-family']) && is_string($context['family'])) $lookDeclarations['font-family'] = $context['family'];
            if (!isset($lookDeclarations['font-weight']) || in_array(strtolower($lookDeclarations['font-weight']), array('inherit', 'unset'), true)) $lookDeclarations['font-weight'] = (string) $context['weight'];
            $look = array();
            // A control nothing shows until it is focused (a skip link) is
            // no evidence of the colours the site's own buttons have.
            $hidden = $this->resolver->hiddenState()->isVisuallyHiddenAtRest($element);
            // A submit's media rule that repeats its resting value varies nothing.
            $varies = fn(DOMElement $owner, string $family): bool => (in_array($family, $textContext['conditional'], true) || $this->resolver->conditionalStyle()->hasConditionalStyleFamily($owner, $family))
                && !($isSubmit && $this->resolver->conditionalStyle()->conditionalStyleFamilyRepeatsResting($owner, $family));
            foreach (array('font-family' => 'font_family', 'font-size' => 'font_size', 'font-weight' => 'font_weight', 'text-transform' => 'text_transform', 'letter-spacing' => 'letter_spacing', 'border-radius' => 'radius', 'padding' => 'padding', 'background-color' => 'background', 'color' => 'color') as $property => $field) {
                $value = 'background' === $field ? $background : ($lookDeclarations[$property] ?? null);
                $owner = $labelOwners[$property] ?? $element;
                if ('font_size' === $field && !isset($lookDeclarations['font-size'])) continue;
                $family = 'background' === $field ? 'background' : $property;
                $color = in_array($field, array('background', 'color'), true);
                if ($color && $hidden) continue;
                $conditional = $varies($owner, $family) || ($color && self::schemeDependent((string) $value))
                    || $this->resolver->conditionalStyle()->readsConditionalCustomProperty($owner, 'padding' === $property ? array_merge(array('padding'), array_keys(self::PADDING_SIDES)) : array($property, $family));
                if (null !== $value && !$conditional && ($color || !$this->resolver->hasStateStyleFamily($owner, $family))) $look[$field] = 'font_size' === $field ? CssLength::format((float) $textContext['size']) : $value;
                if ($color && !$conditional) foreach (array('hover', 'focus', 'focus-visible', 'focus-within', 'active') as $state) {
                    $stateValue = $this->resolver->statePaintValue($owner, $state, $property);
                    if (null === $stateValue && 'background' === $field) $stateValue = $this->resolver->statePaintValue($owner, $state, 'background');
                    if (null === $stateValue) continue;
                    // A normal state declaration cannot override important resting paint.
                    if (1 === preg_match('/!\s*important\s*$/i', $stated[$property] ?? ('background' === $field ? ($stated['background'] ?? '') : ''))) continue;
                    $stateValue = self::clean($this->resolver->resolveStateCssVariablesInValue($stateValue, $owner, $state));
                    // An unsupported state must not erase the resting colour.
                    if (CssColor::opaque($stateValue)) $look[$state . '_' . $field] = (string) CssColor::hex($stateValue);
                    elseif (self::opaqueRelativeColor($stateValue)) $look[$state . '_' . $field] = $stateValue;
                }
            }
            $border = $varies($element, 'border') ? null : $this->uniformBorder($declarations, $context);
            if (null !== $border) $look['border'] = $border;
            if ($isSubmit) $this->submitLooks[] = $look;
            else $this->buttonLooks[] = $look;
        }
        $mass = $this->walkChildren($element, $context);
        if (isset(self::HEADING_EM[$tag])) {
            $own = $this->declarations($element, true);
            $ownFamily = self::clean($own['font-family'] ?? '');
            $ownFont = $this->resolver->typography()->restingFontShorthand($element);
            if (null !== $ownFont) $ownFamily = CssFontShorthand::expand($this->resolver->customProperties->resolveCascaded($ownFont, $element), true)['font-family'] ?? '';
            $observation = array(
                'level' => (int) $tag[1],
                'size_px' => $this->fontSize($own['font-size'] ?? null, $parent['size']),
                'font_family' => $context['family'],
                'font_family_authored' => '' !== $ownFamily && !in_array(strtolower($ownFamily), array('inherit', 'unset', 'initial', 'revert', 'revert-layer'), true) && !str_contains($ownFamily, 'var('),
            );
            foreach (array('font-size' => 'font_size', 'font-weight' => 'font_weight', 'line-height' => 'line_height') as $property => $field) {
                $value = self::clean($own[$property] ?? '');
                // Inherited, relative, unresolved and varying values cannot be
                // replaced with one fixed element value at every viewport.
                $safe = '' !== $value && !$this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, $property)
                    && !$this->resolver->hasStateStyleFamily($element, $property)
                    && !$this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, array($property));
                $observation[$field] = match ($property) {
                    'font-size' => $safe && preg_match('/^\d*\.?\d+(?:px|rem)$/i', $value) ? $observation['size_px'] : null,
                    'font-weight' => $safe && preg_match('/^(?:[1-9][0-9]{0,2}|1000|normal|bold)$/', $value) ? $this->fontWeight($value, $tag, (int) $parent['weight']) : null,
                    default => $safe && preg_match('/^(?:normal|\d*\.?\d+|\d*\.?\d+(?:px|rem))$/', $value) ? $value : null,
                };
            }
            $observation['classes'] = $this->resolver->presentationClassName($element->getAttribute('class'));
            $observation['presentation'] = $this->headingPresentation($element, $parent);
            if (self::isChrome($element)) $observation['chrome'] = true;
            $this->headingTypography[] = $observation;
        }
        if ('input' === $tag && in_array(strtolower($element->getAttribute('type')), array('submit', 'button'), true) && '' !== trim($element->getAttribute('value'))) {
            $inputMass = max(1, (int) round(mb_strlen(trim($element->getAttribute('value'))) * ($context['size'] / 16) ** 2));
            $mass += $inputMass;
            if ($opaque) $context['role'] = 'button';
            $this->addText($context, $inputMass);
        }
        if ($opaque) $this->addBackground((string) CssColor::hex($background), $control || 'input' === $tag ? 'cta' : 'surface', $mass + 1, $background, $control ? $this->hoverColor($element, array('background-color', 'background')) : null, $control && (self::schemeDependent($background) || $this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, 'background') || $this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, array('background', 'background-color'))));
        // Retain translucent paint as usage without treating it as the opaque
        // backdrop for descendant contrast calculations.
        if (!$opaque && null !== $background && (CssColor::parse($background)[3] ?? 0) > 0) {
            $this->addBackground($background, 'surface', $mass + 1, $background);
        }
        // Uniform border paint is a palette candidate even without a fill.
        foreach (array('border', 'border-color') as $property) {
            foreach (CssValueSplitter::splitTopLevelWhitespace($declarations[$property] ?? '') as $value) {
                $hex = CssColor::hex($value);
                if (null !== $hex) $this->addBackground($hex, 'border', 1, $value, null, false);
            }
        }
        $this->spacingFrom($element, $declarations, $context['size']);
        $this->widthFrom($declarations, $context['size'], $mass);
        $this->recordClassStyles($element, $declarations, $parent['size_known'] ? $parent['size'] : null, $context['size'], in_array('font-size', $parent['conditional'], true));
        return $mass;
    }

    /**
     * What a heading renders for each property a theme's heading element can
     * state, as steps `[from width, value, follows theme]`: the value holds
     * from that viewport width up to the next step. It follows the theme when
     * no declaration on the heading outranks an `h1` rule printed after the
     * source stylesheets. A value that cannot be stated is null. A `font`
     * shorthand read through a custom property gives its longhands, and an
     * inline style the capture recorded for phones holds at phone widths.
     *
     * @param array<string,mixed> $parent
     * @return array<string,list<array{0:int|float,1:string|null,2:bool}>>
     */
    private function headingPresentation(DOMElement $element, array $parent): array
    {
        $tag = strtolower($element->tagName);
        $inline = SourceDeclarations::inline($element);
        $devices = json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        $phone = is_string($devices['mobile'] ?? null) ? SourceDeclarations::verbatim($devices['mobile'], true) : array();
        $presentation = array();
        foreach (array('font-family' => 'font_family', 'font-size' => 'font_size', 'font-weight' => 'font_weight', 'line-height' => 'line_height', 'color' => 'color') as $property => $field) {
            $rules = $this->resolver->conditionalStyle()->declaringRules($element, $property);
            $widths = array(320.0, StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH);
            if (isset($phone[$property])) $widths[] = (float) self::PHONE_BELOW;
            $shorthand = 'color' === $property ? null : $this->resolver->typography()->restingFontShorthand($element, $property, $origin);
            $longhand = null === $shorthand || array() !== array_filter(array_column($rules, 'queries')) || $this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, array('font'))
                ? null : (CssFontShorthand::expand($this->resolver->customProperties->resolve($shorthand, $element))[$property] ?? null);
            foreach ($rules as $rule) foreach ($rule['queries'] as $query) {
                preg_match_all('/([\d.]+)(px|r?em)/i', $query, $lengths, PREG_SET_ORDER);
                foreach ($lengths as $length) {
                    $boundary = (float) $length[1] * ('px' === strtolower($length[2]) ? 1 : 16);
                    array_push($widths, $boundary, $boundary + 0.1);
                }
            }
            $widths = array_unique($widths);
            sort($widths);
            $steps = array();
            foreach ($widths as $width) {
                $declared = null;
                $followsTheme = true;
                foreach ($rules as $rule) {
                    if (!$this->resolver->cascade->conditionsApplyAtViewport($rule['queries'], $width)) continue;
                    $declared = $rule['value'];
                    $followsTheme = !$rule['important'] && (null !== $rule['layer'] || self::yieldsToElementStyle($this->resolver->cascade->specificity($rule['selector'])));
                }
                if (isset($inline[$property])) {
                    $declared = $inline[$property];
                    $followsTheme = false;
                }
                if (null !== $shorthand) {
                    $declared = $longhand;
                    $followsTheme = empty($origin['important']) && (isset($origin['layer']) || self::yieldsToElementStyle($origin['specificity']));
                }
                if (isset($phone[$property]) && $width < self::PHONE_BELOW) {
                    $declared = $phone[$property];
                    $followsTheme = false;
                }
                $value = null !== $shorthand && null === $declared ? null : $this->headingValue($element, $property, $declared, $parent, $tag);
                // A whole width is an integer, as a receipt read back from JSON has it.
                $step = array(floor($width) === $width ? (int) $width : $width, $value, $followsTheme);
                $last = array() === $steps ? null : $steps[array_key_last($steps)];
                if (null === $last || array_slice($last, 1) !== array_slice($step, 1)) $steps[] = $step;
            }
            $presentation[$field] = $steps;
        }
        return $presentation;
    }

    /** Whether a heading sits in the header, navigation or footer of the document, not of a section in it. */
    private static function isChrome(DOMElement $element): bool
    {
        $chrome = false;
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            $tag = strtolower($ancestor->tagName);
            if ('main' === $tag || ShellLandmarkPolicy::isContentRegionTag($tag)) return false;
            $chrome = $chrome || in_array(ShellLandmarkPolicy::elementLandmarkKind($ancestor), array('header', 'nav', 'footer'), true);
        }
        return $chrome;
    }

    /** @param array<int,int> $specificity Ids, classes and types. */
    private static function yieldsToElementStyle(array $specificity): bool
    {
        return 0 === $specificity[0] && 0 === $specificity[1] && $specificity[2] < 2;
    }

    /**
     * One heading value as a block attribute or element style can state it,
     * or null when it depends on something neither can follow. A family or
     * line height the heading inherits is null as well: it follows the root
     * style, which a stated value would stop.
     *
     * @param array<string,mixed> $parent
     */
    private function headingValue(DOMElement $element, string $property, ?string $declared, array $parent, string $tag): ?string
    {
        $value = null === $declared ? null : self::clean($this->resolver->customProperties->resolve($declared, $element));
        if (null !== $value && (str_contains($value, 'var(') || self::schemeDependent($value) || $this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, array($property)))) return null;
        $inherits = null === $value ? !in_array($property, array('font-size', 'font-weight'), true) : in_array(strtolower($value), array('inherit', 'unset', 'currentcolor'), true);
        if ($inherits) {
            if ('font-family' === $property || 'line-height' === $property) return null;
            if (in_array($property, $parent['conditional'], true)) return null;
            $inherited = match ($property) {
                'font-size' => $parent['size_known'] ? CssLength::format((float) $parent['size']) : null,
                'font-weight' => (string) $parent['weight'],
                default => $parent['color'],
            };
            return is_string($inherited) && '' !== $inherited ? $inherited : null;
        }
        if ('font-family' === $property) return in_array(strtolower((string) $value), array('initial', 'revert', 'revert-layer'), true) ? null : $value;
        if ('font-weight' === $property) return (string) $this->fontWeight($value, $tag, (int) $parent['weight']);
        if ('color' === $property) return CssColor::opaque((string) $value) ? CssColor::hex((string) $value) : null;
        if ('line-height' === $property) return 1 === preg_match('/^(?:normal|\d*\.?\d+(?:px|rem|em|%)?)$/', (string) $value) ? $value : null;
        if (null !== $value && 1 === preg_match('/^(?:clamp|min|max)\(/i', $value)) return 1 === preg_match('/[\d.](?:em|%)/', $value) ? null : $value;
        if ((null === $value || 1 === preg_match('/(?:[\d.](?:em|%)|smaller|larger)$/i', $value)) && (!$parent['size_known'] || in_array('font-size', $parent['conditional'], true))) return null;
        $size = null === $value ? self::HEADING_EM[$tag] * $parent['size'] : $this->fontSize($value, $parent['size']);
        return null === $size ? null : CssLength::format((float) $size);
    }

    /**
     * Apply one element's own declarations to the inherited context.
     *
     * @param array<string,mixed> $parent
     * @param array<string,string> $declarations
     * @return array<string,mixed>
     */
    private function inherit(array $parent, DOMElement $element, array $declarations): array
    {
        $tag = strtolower($element->tagName);
        $context = $parent;
        if (isset(self::HEADING_EM[$tag]) || in_array($tag, array('a', 'button', 'input'), true)) {
            $own = $this->declarations($element, true);
            $context['color_authored'] = null !== CssColor::parse($own['color'] ?? '');
        }
        // Pending font substitutions are absent from the classified cascade.
        // Family and leading have independent longhand winners: a later family
        // does not prevent the shorthand from setting (or resetting) leading.
        // A fluid size (`clamp()`) is pending too; it sets the other
        // longhands as a fixed size would.
        foreach (array('line-height', 'font-weight') as $property) {
            $pendingFont = $this->resolver->typography()->restingFontShorthand($element, $property);
            if (null === $pendingFont) continue;
            if ($this->inheritsFont($pendingFont, $element)) {
                $declarations[$property] = 'inherit';
                continue;
            }
            $expanded = CssFontShorthand::expand($this->resolver->customProperties->resolveCascaded($pendingFont, $element), true);
            if (isset($expanded[$property])) $declarations[$property] = $expanded[$property];
        }
        $leading = self::clean($declarations['line-height'] ?? '');
        if ('' !== $leading && !in_array($leading, array('inherit', 'unset'), true)) {
            $context['line_height'] = $leading;
        }
        if (isset(self::HEADING_EM[$tag])) {
            $context['role'] = 'heading';
            $context['heading_level'] = (int) $tag[1];
        }
        elseif ('a' === $tag && $element->hasAttribute('href') && 'button' !== $parent['role']) $context['role'] = 'link';
        elseif ('button' === $tag) $context['role'] = 'button';

        $fontDeclarations = $this->resolver->authorViewport->reference($element, array('font', 'font-size'));
        $sizeValue = $declarations['font-size'] ?? $fontDeclarations['font-size'] ?? null;
        $size = $this->fontSize($sizeValue, $parent['size']);
        // Keep a numeric estimate for usage mass, but never present that
        // estimate as static evidence for preset binding. A shorthand left
        // without a size longhand has not been interpreted by this collector.
        if (null !== $sizeValue) {
            $context['size_known'] = '!value' !== $this->fontSizeObservation(self::clean($sizeValue), $parent['size_known'] ? $parent['size'] : null);
        } elseif (isset($fontDeclarations['font']) && !in_array(strtolower(self::clean($fontDeclarations['font'])), array('inherit', 'unset'), true)) {
            $context['size_known'] = false;
        }
        if (null === $size && isset(self::HEADING_EM[$tag])) $size = round(self::HEADING_EM[$tag] * $parent['size'], 3);
        if (null === $size && 'small' === $tag) $size = round(0.833 * $parent['size'], 3);
        if (null !== $size) $context['size'] = $size;

        $color = $this->keyword($declarations['color'] ?? null);
        if (null === $color || 'inherit' === $color || 'unset' === $color || 'currentcolor' === $color) {
            // Links and buttons do not inherit colour in the user-agent sheet.
            if (null === $color && 'a' === $tag && $element->hasAttribute('href')) $context['color'] = '#0000ee';
            elseif (null === $color && 'button' === $tag) $context['color'] = '#000000';
        } elseif ('initial' === $color) {
            $context['color'] = '#000000';
        } else {
            $hex = CssColor::hex($declarations['color']);
            if (null !== $hex) $context['color'] = $hex;
        }

        $context['weight'] = $this->fontWeight($declarations['font-weight'] ?? null, $tag, (int) $parent['weight']);
        // Text properties a media-conditional rule can change here or on an
        // ancestor it inherits from render differently under that condition.
        foreach (self::CONDITIONAL_TEXT_FAMILIES as $family) {
            $value = strtolower(self::clean($declarations[$family] ?? ''));
            // Own absolute sizes do not depend on an ancestor's responsive
            // size. Relative em/% sizes still do; rem depends on the root.
            $independent = 'font-size' === $family
                ? (null !== CssLength::toPx($value) && !preg_match('/(?:[\d.](?:r?em|%)|\b(?:smaller|larger))/', $value))
                : ('' !== $value && !in_array($value, array('inherit', 'unset', 'currentcolor', 'bolder', 'lighter'), true));
            if ($independent) $context['conditional'] = array_values(array_diff($context['conditional'], array($family)));
            if (!in_array($family, $context['conditional'], true) && ($this->resolver->authorViewport->overlayChanges($element, $family) || self::schemeDependent($value) || $this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, $family) || $this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, array($family)))) $context['conditional'][] = $family;
        }
        // A link or button changes colour on hover only through its own
        // state rules; text that sets its own colour stops following them.
        if (('a' === $tag && $element->hasAttribute('href')) || 'button' === $tag) $context['hover_color'] = $this->hoverColor($element, array('color'));
        elseif (isset($declarations['color'])) $context['hover_color'] = null;

        $family = $this->keyword($declarations['font-family'] ?? null);
        // A `font` shorthand that substitutes a custom property (or names a
        // system font) resets the family without a classified longhand. Read
        // the family it substitutes to; one it cannot state is unknown, never
        // the ancestor's.
        $shorthand = $this->resolver->typography()->restingFontShorthand($element);
        if (null === $shorthand && isset($fontDeclarations['font'])) {
            // Pending shorthands in media rules are absent from the resting
            // classified cascade. The author declarations retain them and
            // order shorthand/longhand winners by cascade precedence.
            $referenceFont = $this->resolver->authorViewport->reference($element, array('font', 'font-family'));
            if ('font' === array_key_last($referenceFont)) {
                $value = $referenceFont['font'];
                if (!in_array(strtolower(self::clean($value)), array('inherit', 'unset'), true)) $shorthand = $value;
            }
        }
        // `font: inherit` states the family around the element, which a form
        // control would not take on its own.
        if (null !== $shorthand && $this->inheritsFont($shorthand, $element)) {
            $context['family'] = $parent['family'];
        } elseif (null !== $shorthand) {
            $font = CssFontShorthand::expand($this->resolver->customProperties->resolveCascaded($shorthand, $element), true);
            $context['family'] = isset($font['font-family']) && !str_contains($font['font-family'], 'var(') ? self::clean($font['font-family']) : null;
        } elseif (null !== $family && !in_array($family, array('inherit', 'unset'), true)) {
            $context['family'] = 'initial' === $family || str_contains($family, 'var(') ? null : self::clean($declarations['font-family']);
        } elseif (null === $family && in_array($tag, self::MONOSPACE_TAGS, true)) {
            $context['family'] = 'monospace';
        } elseif (null === $family && in_array($tag, array('button', 'input', 'textarea'), true)) {
            // Form controls use the user agent's control font unless the
            // author says otherwise. That font is not a design token.
            $context['family'] = null;
        }
        return $context;
    }

    /** Whether a pending `font` shorthand takes every longhand from the parent. */
    private function inheritsFont(string $shorthand, DOMElement $element): bool
    {
        return in_array($this->keyword($this->resolver->customProperties->resolveCascaded($shorthand, $element)), array('inherit', 'unset'), true);
    }

    /**
     * The colour a `:hover` rule gives the element: canonical hex, `!` when
     * the rules disagree or the value is not an opaque colour, or null when
     * no hover rule sets it.
     *
     * @param list<string> $properties
     */
    private function hoverColor(DOMElement $element, array $properties): ?string
    {
        foreach ($properties as $property) {
            $value = $this->resolver->stateDeclaredValue($element, 'hover', $property);
            if (null === $value) continue;
            return '' !== $value && CssColor::opaque($value) ? (string) CssColor::hex($value) : '!';
        }
        return null;
    }

    /** Relative oklch without alpha preserves the opacity of its origin. */
    private static function opaqueRelativeColor(string $value): bool
    {
        if (1 !== preg_match('/^oklch\((.*)\)$/i', $value, $match)) return false;
        $parts = CssValueSplitter::splitTopLevelWhitespace($match[1]);
        return 5 === count($parts) && 'from' === strtolower($parts[0])
            && CssColor::opaque($parts[1]) && !str_contains($match[1], '/');
    }

    /** Numeric font weight: the declared one, else the user agent's bold for headings, `th`, `b` and `strong`, else the parent's. */
    private function fontWeight(?string $value, string $tag, int $parent): int
    {
        $value = null === $value ? null : strtolower(self::clean($value));
        if (null === $value || in_array($value, array('inherit', 'unset'), true)) {
            if (null !== $value) return $parent;
            if (isset(self::HEADING_EM[$tag]) || 'th' === $tag) return 700;
            if (in_array($tag, array('b', 'strong'), true)) $value = 'bolder';
            elseif ('button' === $tag) return 400;
            else return $parent;
        }
        return match (true) {
            'normal' === $value, 'initial' === $value => 400,
            'bold' === $value => 700,
            'bolder' === $value => $parent < 350 ? 400 : ($parent < 550 ? 700 : 900),
            'lighter' === $value => $parent < 550 ? 100 : ($parent < 750 ? 400 : 700),
            1 === preg_match('/^\d{1,4}(?:\.\d+)?$/', $value) => max(1, min(1000, (int) round((float) $value))),
            default => $parent,
        };
    }

    private function fontSize(?string $value, float $parentPx): ?float
    {
        if (null === $value) return null;
        $value = strtolower(self::clean($value));
        if (in_array($value, array('inherit', 'unset'), true)) return $parentPx;
        if ('initial' === $value) return 16.0;
        if (isset(CssLength::FONT_SIZE_KEYWORDS[$value])) return CssLength::FONT_SIZE_KEYWORDS[$value];
        if ('smaller' === $value) return round($parentPx / 1.2, 3);
        if ('larger' === $value) return round($parentPx * 1.2, 3);
        if (1 === preg_match('/^(\d+\.?\d*|\.\d+)%$/', $value, $match)) return round((float) $match[1] / 100 * $parentPx, 3);
        $px = CssLength::toPx($value, $this->rootPx, $parentPx);
        return null !== $px && $px > 0 ? $px : null;
    }

    /** @param array<string,mixed> $context */
    private function addText(array $context, int $mass): void
    {
        $family = is_string($context['family']) ? $context['family'] : null;
        $level = 'heading' === $context['role'] ? (int) $context['heading_level'] : 0;
        $hover = in_array($context['role'], array('link', 'button'), true) ? $context['hover_color'] : null;
        $conditional = $context['conditional'];
        sort($conditional, SORT_STRING);
        $key = implode("\n", array((string) $context['color_authored'], $context['line_height'], $context['role'], $context['color'], (string) $family, CssLength::format($context['size']), $context['background'], (string) $level, (string) $context['weight'], (string) $hover, implode(',', $conditional)));
        $row = $this->text[$key] ?? array(
            'role' => $context['role'],
            'color' => $context['color'],
            'font_family' => $family,
            'font_size_px' => self::number($context['size']),
            'font_weight' => (int) $context['weight'],
            'color_authored' => $context['color_authored'],
            'line_height' => $context['line_height'],
            'background' => $context['background'],
            'count' => 0,
            'weight' => 0,
        ) + (0 < $level ? array('heading_level' => $level) : array()) + (null === $hover ? array() : array('hover_color' => $hover)) + (array() === $conditional ? array() : array('conditional' => $conditional));
        ++$row['count'];
        $row['weight'] += $mass;
        $this->text[$key] = $row;
    }

    private function addBackground(string $hex, string $role, int $weight, string $authored, ?string $hover = null, bool $conditional = false): void
    {
        $key = $role . "\n" . $hex . "\n" . (string) $hover . "\n" . ($conditional ? '1' : '');
        $row = $this->backgrounds[$key] ?? array('role' => $role, 'color' => $hex, 'authored' => self::clean($authored), 'count' => 0, 'weight' => 0) + (null === $hover ? array() : array('hover_color' => $hover)) + ($conditional ? array('conditional' => array('background')) : array());
        ++$row['count'];
        $row['weight'] += $weight;
        $this->backgrounds[$key] = $row;
    }

    /** @param array<string,string> $declarations */
    private function spacingFrom(DOMElement $element, array $declarations, float $fontPx): void
    {
        foreach (self::SPACING_PROPERTIES as $property) {
            if (!isset($declarations[$property])) continue;
            $value = self::clean($declarations[$property]);
            $values = match (true) {
                in_array($property, array('padding', 'margin'), true) => CssValueInspector::expandBoxShorthand($value),
                in_array($property, array('padding-inline', 'padding-block', 'margin-inline', 'margin-block'), true) => self::logicalPair($value),
                'gap' === $property => CssValueSplitter::splitTopLevelWhitespace($value),
                default => array($value),
            };
            foreach ($values as $side) {
                $px = CssLength::toPx($side, $this->rootPx, $fontPx);
                if (null === $px || $px <= 0) continue;
                $key = strtolower(trim($side));
                $row = $this->spacing[$key] ?? array('value' => trim($side), 'px' => self::number($px), 'count' => 0, 'weight' => 0);
                ++$row['count'];
                ++$row['weight'];
                $this->spacing[$key] = $row;
            }
        }
    }

    /**
     * What an element with this exact class list renders for each bindable
     * property, so the site plan can bind class-driven values to presets
     * (see PresetBinding). Only the element's own declarations count, not
     * inherited ones. An observation is the resting value in a comparable
     * form (colour, pixel length, cleaned family stack), followed
     * by `;`-separated values the property takes under media conditions. It
     * is empty when the element does not declare the property, and `!` and
     * the reason when the value cannot be bound: `!important`, `!transparent` (paints nothing), `!state` (a `:hover`/`:focus` style changes it),
     * `!breakpoint` (a media condition changes it in a way an observation
     * cannot record, or it reads a custom property one redefines) or
     * `!context` (the winning selector is not an element-local class recipe),
     * `!value` (not a plain colour, absolute length or family stack). A
     * font size relative to the parent's (`inherit`, `unset`, `em`, `%`,
     * `smaller`, `larger`) carries the parent's `!breakpoint` when a media
     * condition changes the size the parent passes down.
     *
     * @param array<string,string> $declarations
     */
    private function recordClassStyles(DOMElement $element, array $declarations, ?float $parentPx, float $fontPx, bool $parentSizeConditional = false): void
    {
        // Key the observation by the classes the block keeps: an unstyled
        // behavior hook (`js-block-header-descr`) is dropped from the
        // emitted className, so a raw-attribute key would never match it.
        $classes = array_values(array_unique(array_filter(SourceDom::tokens($this->resolver->presentationClassName($element->getAttribute('class'))), static fn(string $class): bool => '' !== $class)));
        if (array() === $classes) return;
        sort($classes, SORT_STRING);
        $key = implode(' ', $classes);
        $resting = array(
            'color' => isset($declarations['color']) ? self::colorObservation($declarations['color']) : '',
            'background-color' => self::backgroundObservation($declarations),
            'font-size' => isset($declarations['font-size']) ? $this->fontSizeObservation($declarations['font-size'], $parentPx) : '',
            'font-family' => isset($declarations['font-family']) ? self::familyObservation($declarations['font-family']) : '',
        ) + $this->paddingObservations($declarations, $fontPx);
        // A side only a universal or type rule pads (`*{padding:0}`) is not
        // the class's: core's `:root :where(p.has-background)` padding
        // outranks such a rule once the block gains a background preset.
        if ('' !== $resting['padding-top'] . $resting['padding-right'] . $resting['padding-bottom'] . $resting['padding-left']) {
            $classPadding = $this->paddingObservations(SourceDeclarations::parse($this->resolver->specificityResolvedPresentationStyle($element, fn(string $selector): bool => array(0, 0) === array_slice($this->resolver->cascade->specificity($selector), 0, 2))), $fontPx);
            foreach ($classPadding as $property => $observation) if ('' === $observation) $resting[$property] = '';
        }
        $origins = $this->resolver->classRecipeOrigins($element);
        // A `font` shorthand kept whole for its fluid size or token sets the
        // family without a longhand; its provenance is the shorthand's.
        $fontShorthand = $this->resolver->typography()->restingFontShorthand($element);
        if (null !== $fontShorthand && isset($origins['font'])) {
            $family = CssFontShorthand::expand($this->resolver->customProperties->resolveCascaded($fontShorthand, $element), true)['font-family'] ?? '';
            $resting['font-family'] = CssValueInspector::isImportant($declarations['font'] ?? '') ? '!important' : self::familyObservation($family);
            $origins['font-family'] = $origins['font'];
        }
        $paddingOrigins = $this->paddingObservations($origins, $fontPx);
        foreach ($resting as $property => $observation) {
            $origin = match ($property) {
                'background-color' => $origins['background-color'] ?? $origins['background'] ?? '!context',
                default => $paddingOrigins[$property] ?? $origins[$property] ?? '!context',
            };
            if ('' !== $observation && '!context' === $origin) $observation = '!context';
            if ('' !== $observation && !str_starts_with($observation, '!')) $observation = $this->withVariants($element, $property, $observation, $parentPx);
            if ('' !== $observation && !str_starts_with($observation, '!') && $this->readsConditionalVariable($element, $property)) $observation = '!breakpoint';
            if ('font-size' === $property && $parentSizeConditional && '' !== $observation && !str_starts_with($observation, '!') && self::parentRelativeFontSize($declarations['font-size'])) $observation = '!breakpoint';
            $this->classStyles[$key][$property][$observation] = true;
        }
    }

    /**
     * A media condition changes the family directly, or its own declaration
     * still reads a reference the resolver keeps live (a custom property a
     * `prefers-color-scheme` rule redefines).
     */
    private function conditionalRootFamily(DOMElement $element, string $family): bool
    {
        if ($this->resolver->authorViewport->overlayChanges($element, $family) || $this->resolver->conditionalStyle()->hasScreenConditionalStyleFamily($element, $family)) return true;
        $properties = match ($family) {
            'background' => array('background', 'background-color'),
            'font-family', 'font-size' => array('font', $family),
            default => array($family),
        };
        $live = $this->resolver->resolvedPresentationDeclarations($element);
        foreach ($properties as $property) if (str_contains((string) ($live[$property] ?? ''), 'var(')) return true;
        // The canvas stays a fixed preset: the author rule painting it keeps
        // its dark argument and outranks the global-styles body background.
        if ('background' !== $family) foreach ($properties as $property) if (self::schemeDependent((string) ($live[$property] ?? ''))) return true;
        return false;
    }

    /**
     * Whether the element's own declaration of the property reads a custom
     * property that a media condition redefines (a dark theme that swaps
     * `:root` tokens), which a fixed preset could not follow.
     */
    private function readsConditionalVariable(DOMElement $element, string $property): bool
    {
        $properties = match (true) {
            'background-color' === $property => array('background', 'background-color'),
            str_starts_with($property, 'padding-') => array('padding', $property, 'padding-inline', 'padding-block', 'padding-inline-start', 'padding-inline-end', 'padding-block-start', 'padding-block-end'),
            'font-size' === $property, 'font-family' === $property => array('font', $property),
            default => array($property),
        };
        return $this->resolver->conditionalStyle()->readsConditionalCustomProperty($element, $properties);
    }

    /** The resting observation followed by the values media-conditional rules give the property, or `!` and the reason. */
    private function withVariants(DOMElement $element, string $property, string $observation, ?float $parentPx): string
    {
        $family = self::CLASS_STYLE_FAMILIES[$property];
        if ($this->resolver->hasStateStyleFamily($element, $family)) return '!state';
        $fontFamily = in_array($family, array('font-size', 'font-family'), true);
        if ($fontFamily && $this->resolver->hasStateStyleFamily($element, 'font')) return '!state';
        if ($fontFamily && $this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, 'font')) return '!breakpoint';
        if (!$this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, $family)) return $observation;
        if (!in_array($property, array('color', 'background-color', 'font-size', 'font-family'), true)) return '!breakpoint';
        $variants = array();
        $properties = 'background-color' === $property ? array('background', 'background-color') : array($property);
        foreach ($this->resolver->conditionalStyle()->conditionalAuthorDeclaredPropertyValues($element, $properties) as $name => $values) {
            foreach ($values as $value) {
                $value = $this->resolver->customProperties->resolve((string) $value, $element);
                $variant = match ($property) {
                    'color' => self::colorObservation($value),
                    'background-color' => self::backgroundObservation(array($name => $value)),
                    'font-family' => self::familyObservation($value),
                    default => $this->fontSizeObservation($value, $parentPx),
                };
                if (str_starts_with($variant, '!') || '' === $variant) return '!breakpoint';
                // A condition that repeats the resting family changes nothing.
                if ('font-family' === $property) {
                    if ($variant === CssValueInspector::comparable($observation)) continue;
                    return '!breakpoint';
                }
                $variants[$variant] = true;
            }
        }
        // A conditional rule of the family that sets none of the property's
        // own spellings (a `background-image`, say) leaves its value alone.
        ksort($variants, SORT_STRING);
        return implode(';', array_merge(array($observation), array_keys($variants)));
    }

    /**
     * One informational finding when usage read `light-dark()` colours as
     * their light argument: palette tokens and fixed styles carry that value,
     * and the dark argument survives only in the projected author CSS.
     *
     * @return list<array<string,mixed>>
     */
    public function schemeColorFindings(): array
    {
        if (array() === $this->schemeColors) return array();
        return array(array(
            'code' => 'design_usage_dark_scheme_color_untokenized',
            'severity' => 'info',
            'loss_class' => 'native_conversion',
            'message' => 'light-dark() colours contribute their light value to theme.json tokens; the dark value is kept only in the projected author stylesheet.',
            'values' => array_keys($this->schemeColors),
        ));
    }

    /** Whether a declared value picks its colour by the used colour scheme. */
    private static function schemeDependent(string $value): bool
    {
        return str_contains(strtolower($value), 'light-dark(');
    }

    private static function colorObservation(string $value): string
    {
        if (1 === preg_match('/!\s*important\s*$/i', $value)) return '!important';
        $color = CssColor::parse($value);
        if (null === $color) return '!value';
        if ($color[3] <= 0.0) return '!transparent';
        if ($color[3] < 1.0) return trim($value);
        return (string) CssColor::hex($value);
    }

    /** @param array<string,string> $declarations */
    private static function backgroundObservation(array $declarations): string
    {
        if (isset($declarations['background-color'])) return self::colorObservation($declarations['background-color']);
        if (!isset($declarations['background'])) return '';
        $tokens = CssValueSplitter::splitTopLevelWhitespace(trim($declarations['background']));
        return 1 === count($tokens) ? self::colorObservation($tokens[0]) : '!value';
    }

    /** Whether a font-size value is computed from the parent's size. */
    private static function parentRelativeFontSize(string $value): bool
    {
        return 1 === preg_match('/^(?:inherit|unset|smaller|larger|(?:\d+\.?\d*|\.\d+)(?:%|em))$/i', trim($value));
    }

    private function fontSizeObservation(string $value, ?float $parentPx): string
    {
        if (1 === preg_match('/!\s*important\s*$/i', $value)) return '!important';
        if (null === $parentPx && self::parentRelativeFontSize($value)) return '!value';
        $px = $this->fontSize($value, $parentPx ?? 16.0);
        return null === $px ? '!value' : CssLength::format($px);
    }

    private static function familyObservation(string $value): string
    {
        $stack = self::clean($value);
        if ($stack !== trim($value) || '' === $stack || str_contains($stack, 'var(') || in_array(strtolower($stack), array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)) return '!value';
        return $stack;
    }

    /**
     * Pixel observations for each physical padding side. The resolved
     * declarations are in cascade order, so a later shorthand or longhand
     * replaces the sides an earlier one set. An `!important` padding is not
     * bindable.
     *
     * @param array<string,string> $declarations
     * @return array<string,string>
     */
    private function paddingObservations(array $declarations, float $fontPx): array
    {
        $sides = array('top' => '', 'right' => '', 'bottom' => '', 'left' => '');
        foreach ($declarations as $property => $value) {
            $property = (string) $property;
            if ('padding' === $property) {
                $physical = array('top', 'right', 'bottom', 'left');
                $values = CssValueInspector::expandBoxShorthand(self::clean($value));
            } elseif (isset(self::PADDING_SIDES[$property])) {
                $physical = self::PADDING_SIDES[$property];
                $values = 2 === count($physical) ? self::logicalPair(self::clean($value)) : array(self::clean($value));
            } else {
                continue;
            }
            $important = 1 === preg_match('/!\s*important\s*$/i', $value);
            foreach ($physical as $index => $side) {
                $px = $important || !isset($values[$index]) ? null : CssLength::toPx((string) $values[$index], $this->rootPx, $fontPx);
                $sides[$side] = match (true) { $important => '!important', '!context' === $value => '!context', null === $px => '!value', default => CssLength::format($px) };
            }
        }
        $observations = array();
        foreach ($sides as $side => $observation) $observations['padding-' . $side] = $observation;
        return $observations;
    }

    /** @return list<string> The start and end values of a logical `*-inline` or `*-block` shorthand. */
    private static function logicalPair(string $value): array
    {
        $parts = CssValueSplitter::splitTopLevelWhitespace(trim($value));
        return match (count($parts)) {
            1 => array($parts[0], $parts[0]),
            2 => $parts,
            default => array(),
        };
    }

    /**
     * A class list this document leaves undeclared keeps a row without
     * properties: another document may declare a value for it, which these
     * elements do not have.
     *
     * @return list<array{classes:string,properties:array<string,list<string>>}>
     */
    private function classStyleRows(): array
    {
        ksort($this->classStyles, SORT_STRING);
        $rows = array();
        foreach ($this->classStyles as $classes => $properties) {
            $properties = array_map(static function (array $observations): array {
                $observations = array_keys($observations);
                sort($observations, SORT_STRING);
                return array_map('strval', $observations);
            }, array_filter($properties, static fn(array $observations): bool => array('' => true) !== $observations));
            ksort($properties, SORT_STRING);
            $rows[] = array('classes' => (string) $classes, 'properties' => $properties);
        }
        return $rows;
    }

    /** @param array<string,string> $declarations */
    private function widthFrom(array $declarations, float $fontPx, int $mass): void
    {
        $value = isset($declarations['max-width']) ? self::clean($declarations['max-width']) : '';
        if ('' === $value) return;
        $px = CssLength::toPx($value, $this->rootPx, $fontPx);
        if (null === $px || $px < 320) return;
        $margins = array_map(static fn(string $side): string => strtolower(trim($side)), isset($declarations['margin']) ? CssValueInspector::expandBoxShorthand(self::clean($declarations['margin'])) : array('', '', '', ''));
        $left = strtolower(self::clean($declarations['margin-left'] ?? $margins[3]));
        $right = strtolower(self::clean($declarations['margin-right'] ?? $margins[1]));
        $inline = strtolower(self::clean($declarations['margin-inline'] ?? ''));
        $centered = ('auto' === $left && 'auto' === $right) || 'auto' === $inline;
        if (!$centered) return;
        $key = strtolower($value);
        $row = $this->widths[$key] ?? array('value' => $value, 'px' => self::number($px), 'count' => 0, 'weight' => 0);
        ++$row['count'];
        $row['weight'] += $mass + 1;
        $this->widths[$key] = $row;
    }

    /** @param array<string,string> $declarations */
    private function backgroundColor(array $declarations): ?string
    {
        if (isset($declarations['background-color'])) {
            $value = self::clean($declarations['background-color']);
            return null !== CssColor::parse($value) ? $value : null;
        }
        if (!isset($declarations['background'])) return null;
        $value = self::clean($declarations['background']);
        if (str_contains(strtolower($value), 'gradient(')) return null;
        foreach (array_reverse(CssValueSplitter::splitTopLevelWhitespace($value)) as $token) {
            if (null !== CssColor::parse($token)) return $token;
        }
        return null;
    }

    /** A colour that paints something: null for a fully transparent one. */
    private static function painted(?string $color): ?string
    {
        return null !== $color && 0.0 === (float) (CssColor::parse($color)[3] ?? 1.0) ? null : $color;
    }

    /**
     * Whether only bare, unconditional rules (EditorCanvasBodyBackground::isCanvasArm())
     * give this root element a background, each a plain colour or none, so
     * dropping them all leaves its background to Global Styles.
     */
    private function plainCanvas(DOMElement $element): bool
    {
        if (str_contains(strtolower($element->getAttribute('style')), 'background') || $this->conditionalRootFamily($element, 'background') || $this->readsConditionalVariable($element, 'background-color')) return false;
        foreach (array('background', 'background-color', 'background-image') as $property) {
            foreach ($this->resolver->conditionalStyle()->declaringRules($element, $property) as $rule) {
                $value = strtolower(trim($this->resolver->customProperties->resolve($rule['value'], $element)));
                if ($rule['important'] || self::schemeDependent($value) || array() !== $rule['queries'] || null !== $rule['layer'] || !EditorCanvasBodyBackground::isCanvasArm($rule['selector'])) return false;
                if (!in_array($value, array('none', 'initial', 'unset'), true) && ('background-image' === $property || null === CssColor::parse($value))) return false;
            }
        }
        return true;
    }

    /**
     * The element's design declarations where it renders at the desktop
     * reference viewport.
     *
     * The unconditional cascade alone misses what only media rules declare. A
     * responsive capture scopes the whole desktop stylesheet to a min-width
     * query and gives phones a scoped copy, so every authored colour and
     * family is conditional there although one applies at every width. A
     * property family the unconditional cascade leaves unset but a media rule
     * sets is read as the desktop-anchored resolvers read it, with custom
     * properties resolved in the element's scope. A family with a base value
     * keeps it: mobile-first breakpoints only refine what is already there.
     *
     * @return array<string,string>
     */
    private function declarations(DOMElement $element, bool $headingReference = false): array
    {
        // Usage measures the default colour scheme. A reference a
        // `prefers-color-scheme` rule keeps live reads its default value here;
        // the `conditional` flags keep it out of fixed styles.
        $declarations = array();
        foreach ($this->resolver->resolvedPresentationDeclarations($element) as $property => $value) {
            $declarations[strtolower((string) $property)] = $this->resolver->customProperties->resolveCascaded((string) $value, $element);
            if (self::schemeDependent($declarations[strtolower((string) $property)]) && count($this->schemeColors) < self::SCHEME_COLOR_LIMIT) $this->schemeColors[self::clean($declarations[strtolower((string) $property)])] = true;
        }
        $conditional = array();
        foreach (self::DESKTOP_READ_FAMILIES as $family => $properties) {
            if ((array() === array_intersect_key($declarations, array_flip($properties)) || ($headingReference && in_array($family, array('font-size', 'font-weight', 'line-height'), true))) && $this->resolver->conditionalStyle()->hasConditionalStyleFamily($element, $family)) array_push($conditional, ...$properties);
        }
        if (array() === $conditional) return $declarations;
        foreach ($this->resolver->authorViewport->reference($element, $conditional) as $property => $value) {
            $declarations[strtolower((string) $property)] = $this->resolver->customProperties->resolve((string) $value, $element);
        }
        return $declarations;
    }

    private function keyword(?string $value): ?string
    {
        return null === $value ? null : strtolower(self::clean($value));
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function rows(array $rows): array
    {
        ksort($rows, SORT_STRING);
        return array_values($rows);
    }

    /**
     * Integral lengths as integers so a report survives a JSON round trip
     * (staged receipts) unchanged.
     */
    private static function number(?float $px): int|float|null
    {
        if (null === $px) return null;
        $px = round($px, 3);
        return floor($px) === $px && abs($px) < PHP_INT_MAX ? (int) $px : $px;
    }
}
