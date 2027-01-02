<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssAnalysisLimits;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleListCandidates;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Closure;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function strlen;

/** Emits bounded presentation facts for provider-materialized form controls. */
final class FormPresentationGraphBuilder
{
    private const MAX_CONTROLS = 128;
    private const MAX_RULES_PER_ROLE = 96;
    private const MAX_RULES = 8192;
    private const MAX_SELECTORS = 16384;
    private const MAX_CONDITION_DEPTH = 8;
    /**
     * Variants are per control (each responsive or state condition a control's
     * roles meet), so the bound scales with the control bound: a fixed total
     * truncates exactly the long forms that most need their presentation.
     */
    private const MAX_VARIANTS = self::MAX_CONTROLS * 8;
    private const MAX_VISUAL_PARTS = 32;
    private const MAX_VISUAL_BYTES = 12288;
    private const MAX_VISUAL_DIMENSION = 4096;
    private const MAX_PROVENANCE = 32;
    /** Authored values such as system font stacks exceed a few hundred bytes; bound like selectors and conditions. */
    private const MAX_STYLE_VALUE_BYTES = 1024;
    /** Longer source selectors are recorded as a token-boundary prefix plus `selector_sha256` of the full selector. */
    private const MAX_PROVENANCE_SELECTOR_BYTES = 1024;
    private const MAX_DIAGNOSTICS = 32;
    private const UNSUPPORTED_SELECTOR = 'unsupported_selector:';
    /** An unsupported selector that sets more properties than this has no `unsupported_rules` row, so it never reports a partial list. */
    private const MAX_UNSUPPORTED_RULE_PROPERTIES = 64;
    /**
     * The inherited text properties a label or button caption reads from its
     * text carrier when it declares none itself, including the caption's case
     * and font smoothing.
     */
    private const TYPOGRAPHY_PROPERTIES = array(
        'color', 'font', 'font-family', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'text-transform',
        ...self::SMOOTHING_PROPERTIES,
    );
    /** How the browser smooths glyph edges, which sets how heavy the text looks. */
    private const SMOOTHING_PROPERTIES = array('-webkit-font-smoothing', '-moz-osx-font-smoothing');
    /** The paint properties one control renders itself: its text colour and background fill. */
    private const PAINT_PROPERTIES = array(
        'color', 'background', 'background-color', 'background-image', 'background-position', 'background-repeat', 'background-size',
    );
    /**
     * The longhands each winning shorthand resets on the same element. A box
     * shorthand sets all four sides, so it also resets the logical sides in any
     * writing mode; a logical pair resets only its own two sides, since which
     * physical sides they map to depends on direction.
     */
    private const SHORTHAND_LONGHANDS = array(
        'background' => array( 'background-color', 'background-image', 'background-position', 'background-repeat', 'background-size' ),
        'font' => array( 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight', 'line-height' ),
        'margin' => array( 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline', 'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end' ),
        'margin-block' => array( 'margin-block-start', 'margin-block-end' ),
        'margin-inline' => array( 'margin-inline-start', 'margin-inline-end' ),
        'padding' => array( 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline', 'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end' ),
        'padding-block' => array( 'padding-block-start', 'padding-block-end' ),
        'padding-inline' => array( 'padding-inline-start', 'padding-inline-end' ),
        'border' => array(
            'border-width', 'border-style', 'border-color',
            'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
            'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
            'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        ),
        'border-width' => array( 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width' ),
        'border-style' => array( 'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style' ),
        'border-color' => array( 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color' ),
    );
    /**
     * The box a button's caption carrier paints behind the caption: a sliding-door
     * `<a><span>Caption</span></a>` draws its body on the span and its cap on the link.
     */
    private const CAPTION_LAYER_PROPERTIES = array(
        'background', 'background-color', 'background-image', 'background-position', 'background-repeat', 'background-size',
        'border-radius', 'height',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    );
    /** A block-level caption carrier fills its button, so its padding sizes the button box. */
    private const CAPTION_BOX_PROPERTIES = array(
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block', 'padding-inline', 'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end',
    );
    /** The text and box a text field paints itself, so its size can differ between captured devices. */
    private const FIELD_DEVICE_PROPERTIES = array(
        ...self::TYPOGRAPHY_PROPERTIES, 'height', 'min-height', ...self::CAPTION_BOX_PROPERTIES,
    );
    /** The text properties a visible group caption reports; a legend needs typography, not the wrapper's box. */
    private const GROUP_CAPTION_PROPERTIES = array(
        'color', 'font', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight',
        'letter-spacing', 'line-height', 'text-align', 'text-transform', ...self::SMOOTHING_PROPERTIES,
        // The distance the source keeps between the caption and what follows it.
        'margin', 'margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end',
    );
    /** ARIA roles that make a non-fieldset wrapper a named group of controls, as in FormControlTopologyBuilder. */
    private const GROUP_ROLES = array( 'radiogroup', 'group' );
    /** Bounded caption resolution: a caption search walks at most 8 previous siblings per scope. */
    private const MAX_CAPTION_SIBLINGS = 8;
    /** Caption search may check the group and ancestors up to 3 wrapper levels above it before it gives up. */
    private const MAX_CAPTION_ANCESTORS = 3;
    /** How far a text-carrier search may walk before the search, not the cascade, gives up. */
    private const MAX_CARRIER_CANDIDATES = 256;
    private const MAX_ROW_ANCESTORS = 32;
    /** Row-owned layout and frame paint; never widen the shared element vocabulary here. */
    private const ROW_PROPERTIES = array(
        'display', 'flex-direction', 'flex-wrap', 'column-gap', 'gap', 'grid-template-columns',
        'width', 'box-sizing', 'border', 'border-width', 'border-style', 'border-color',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-radius', 'background-color',
        // The frame's padding insets its members, so a padded stepper keeps its box.
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block', 'padding-inline', 'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end',
    );
    private const ROW_ITEM_PROPERTIES = array(
        'flex-grow', 'flex-shrink', 'flex-basis', 'width', 'min-width', 'max-width',
        // The space around a stacked purchase control, summed over its wrappers.
        'margin-top', 'margin-bottom',
    );
    /** How a row places a caption beside its control. */
    private const LABEL_ROW_PROPERTIES = array('display', 'flex-direction', 'flex-wrap', 'gap', 'column-gap', 'grid-template-columns', 'align-items', 'justify-content');
    /** Elements whose default display opens a block box; a member of this kind breaks the shared line. */
    public const BLOCK_FLOW_TAGS = array(
        'address', 'article', 'aside', 'blockquote', 'details', 'dialog', 'dd', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure',
        'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul',
    );
    /** Declared displays that open a block box in block flow. */
    private const BLOCK_DISPLAYS = array('block', 'flex', 'grid', 'flow-root', 'list-item', 'table');
    private const CONTROL_CONTAINER_PROPERTIES = array(
        'background', 'background-color', 'border', 'border-color', 'border-style', 'border-width',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
    );
    /** A painted container's own padding: it sets its control off from its border, but paints nothing itself. */
    private const CONTROL_CONTAINER_PADDING = array(
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline',
        'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end',
    );
    private const PROPERTIES = array(
        'appearance', 'background', 'background-color', 'background-image', 'background-position', 'background-repeat', 'background-size',
        'border', 'border-color', 'border-style', 'border-width',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
        'box-sizing', 'color', 'display', 'font', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight',
        'height', 'letter-spacing', 'line-height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        // Margin carries the same logical longhands padding already reports, so a
        // source that spaces an element with `margin-inline-start` keeps that box.
        'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end',
        'max-width', 'min-height', 'min-width', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end',
        // Padding carries the same two-value logical shorthand margin already
        // reports, so a source that spaces an element with `padding-inline` or
        // `padding-block` keeps that box instead of losing it to the allowlist.
        'padding-block', 'padding-inline',
        'text-align', 'text-decoration', 'text-indent', 'text-transform', 'vertical-align', 'width',
        'align-self', 'bottom', 'flex', 'flex-basis', 'flex-grow', 'flex-shrink', 'inset', 'justify-self',
        'left', 'margin-block', 'margin-inline', 'order', 'position', 'right', 'top', 'transform', 'z-index',
        'flex-direction', 'flex-wrap', 'flex-flow', 'align-items', 'justify-content', 'gap',
        // Whether a text area shows a resize handle.
        'resize', ...self::SMOOTHING_PROPERTIES,
    );
    /** Shorthands read as their longhands, whether or not the shorthand itself is reported. */
    private const EXPANDED_SHORTHANDS = array('flex' => true, 'flex-flow' => true, 'border-top' => true, 'border-right' => true, 'border-bottom' => true, 'border-left' => true);
    /** Side shorthands read from the source and reported as their longhands. */
    private const BORDER_SIDES = array('border-top', 'border-right', 'border-bottom', 'border-left');
    /** Row distribution facts only; element presentation keeps the shared vocabulary. */
    private const ROW_ONLY_PROPERTIES = array('column-gap', 'grid-template-columns');
    /**
     * Paint-visibility facts of a radio or checkbox's own element. A source can
     * hide the native dot or box (`opacity:0`, `visibility:hidden`, a clip) and
     * let its label paint the choice, so these facts belong to the control role
     * of a choice control only; every other role keeps the shared vocabulary.
     */
    private const CHOICE_CONTROL_PAINT_PROPERTIES = array('opacity', 'visibility', 'clip', 'clip-path');
    /** The vocabulary a control role (and its variants) may report. */
    private const CONTROL_PROPERTIES = array(...self::PROPERTIES, ...self::CHOICE_CONTROL_PAINT_PROPERTIES);
    /**
     * Paint-visibility facts of a field's own label or required marker. A
     * source can keep a label in the layout for its control but hide it
     * (`height:0;visibility:hidden`), and the marker inside it inherits that
     * unless it declares its own. Visibility hides the text from assistive
     * technology too, as in the source, without changing the box. A source
     * mutes a label's text with `opacity`, on the label or its text carrier.
     */
    private const LABEL_PAINT_PROPERTIES = array('opacity', 'visibility');
    /** The vocabulary a label or required-marker role (and its variants) may report. */
    private const LABEL_PROPERTIES = array(...self::PROPERTIES, ...self::LABEL_PAINT_PROPERTIES);
    /**
     * The box a hidden radio or checkbox's visual proxy draws in its place:
     * the text-free next sibling a custom-drawn choice paints instead of the
     * native input. Reported as the control's `control_proxy` role.
     */
    private const CHOICE_PROXY_PROPERTIES = array(
        ...self::CONTROL_CONTAINER_PROPERTIES,
        'background-image', 'background-position', 'background-repeat', 'background-size', 'box-sizing', 'color', 'flex', 'flex-shrink',
        'height', 'width', 'min-height', 'min-width', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end',
    );
    /** Box shadow is reported only in checked label patches, not in resting roles. */
    private const CHECKED_LABEL_SHADOW = array('box-shadow');
    /** The one state condition a graph carries, for wrapping labels and proxies. */
    private const CHECKED_STATE = array( 'kind' => 'state', 'state' => 'checked' );
    /** A control proxy glyph's standalone markup budget. */
    private const MAX_GLYPH_BYTES = 4096;

    private array $diagnostics = array();
    /** @var array<string,true> Stylesheet facts, separate from the current element's limits. */
    private array $stylesheetDiagnostics = array();

    /** Stylesheet diagnostics accumulated by this builder, once per selector. */
    public function stylesheetDiagnostics(): array
    {
        return array_keys($this->stylesheetDiagnostics);
    }
    /** @var array<string,true> Source declarations whose value cannot be represented, keyed by source and property. */
    private array $unrepresentable = array();
    private bool $truncated = false;
    /** Memoized rule sets for {@see typographyStyles()}, analyzed once per transform. */
    private ?array $typographyAnalysis = null;
    private ?array $visibilityAnalysis = null;
    private readonly CssRuleListCandidates $ruleCandidates;
    /** @var array<string, list<array{element: DOMElement, rules: array<int|string, array<string, mixed>>, result: array<string, mixed>, truncated: bool, diagnostics: list<string>}>> {@see matched()} results per element. */
    private array $matchedMemo = array();
    private int $matchedMemoHits = 0;
    /** Selector match memo for one source document; a cache-owning caller shares it across the passes of one compile. */
    private readonly CssSelectorMatchCache $matchCache;
    /** @var array<string, CssSelectorMatchCache> Captured device to a memo that sees the purchase form with that device's classes. */
    private array $deviceMatches = array();
    /** Custom-property resolution over {@see $matchCache}'s source document. */
    private readonly FormCustomPropertyResolver $customProperties;

    /**
     * @param (Closure(DOMElement, string): string)|null $resolveValue
     * @param (Closure(DOMElement): string)|null $sanitizeInlineSvgMarkup
     * @param (Closure(DOMElement): ?DOMElement)|null $requiredMarker
     * @param list<DOMElement> $scopeElements
     * @param CssSelectorMatchCache|null $selectorMatchCache A cache the caller owns and shares across one compile's passes; by default this builder owns one.
     * @param (Closure(int, DOMElement, array<string, string>, float, float): void)|null $carryLabelStrut
     * @param array{control: DOMElement, caption: DOMElement}|null $controlCaption Visible text the caller recognized as the control's label.
     * @param list<DOMElement> $dropdownButtons Buttons whose choices the caller captured, which a provider draws as a native select.
     */
    public function __construct(private readonly ?Closure $resolveValue = null, private readonly ?Closure $sanitizeInlineSvgMarkup = null, private readonly ?Closure $requiredMarker = null, private readonly array $scopeElements = array(), ?CssSelectorMatchCache $selectorMatchCache = null, private readonly array $additionalControls = array(), private readonly ?array $controlElements = null, private readonly ?Closure $carryLabelStrut = null, private readonly ?array $controlCaption = null, private readonly array $dropdownButtons = array())
    {
        $this->matchCache = $selectorMatchCache ?? new CssSelectorMatchCache();
        $this->ruleCandidates = new CssRuleListCandidates($this->matchCache);
        $this->customProperties = new FormCustomPropertyResolver($this->matchCache);
    }

    /** Source form box presentation is distinct from its control layout graph. */
    public function buildContainer(DOMElement $form, array $stylesheets, string $inlineCss = ''): array
    {
        $this->truncated = false;
        $this->unrepresentable = array();
        $analysis = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array_merge(self::PROPERTIES, self::BORDER_SIDES), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, $this->cascadeFilter(array($form)), CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        if ($analysis['truncated']) return array();
        $matched = $this->matched($form, $analysis['rules']);
        $styles = $this->styles($matched['base'], $form, null, array());
        $variants = array();
        foreach ($this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts) {
            if (count($variants) >= self::MAX_RULES_PER_ROLE) return array();
            $condition = json_decode($encoded, true);
            $patch = $this->styles($facts, $form, $condition, array());
            if ($patch) $variants[] = array('condition' => $condition, 'styles' => $patch, 'provenance' => $this->provenance($facts, $condition));
        }
        return $this->truncated || (!$styles && !$variants) ? array() : array('schema' => 'generic/form-container-presentation/v1', 'styles' => $styles, 'provenance' => $this->provenance($matched['base'], null), 'variants' => $variants);
    }

    /** Element-owned box facts and inherited text use the existing cascade. */
    public function buildElement(DOMElement $element, array $stylesheets, string $inlineCss = ''): array
    {
        $this->diagnostics = array();
        $this->truncated = false;
        $this->unrepresentable = array();
        $this->typographyAnalysis ??= $this->typographyAnalysis($stylesheets, $inlineCss);
        $analysis = $this->typographyAnalysis;
        $this->truncated = $analysis['truncated'];
        if ($this->truncated) $this->diagnostics[] = 'css_analysis_limit';
        $matched = $this->matched($element, $analysis['rules']);
        $base = $matched['base'];
        $conditional = $this->effectiveConditional($matched['conditional'], $base);
        // Inherited text properties reach this element from the nearest declaring
        // ancestor. `text-align` is inherited too: it places inline-level content
        // (an inline-block submit) inside a block wrapper a provider flattens.
        $inherited = array_flip(array_merge(self::TYPOGRAPHY_PROPERTIES, array( 'text-align' )));
        // Inheritance is per property: a local font-size does not prevent the
        // family and color from coming from the nearest declaring ancestor.
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            $parent = $this->matched($ancestor, $analysis['rules']);
            foreach (array_intersect_key($parent['base'], $inherited) as $property => $fact) {
                if (!isset($base[$property])) $base[$property] = $fact + array('element' => $ancestor);
            }
            foreach ($this->effectiveConditional($parent['conditional'], $parent['base']) as $encoded => $facts) {
                foreach (array_intersect_key($facts, $inherited) as $property => $fact) {
                    if (isset($matched['base'][$property]) || isset($conditional[$encoded][$property])) continue;
                    if (isset($base[$property]['element']) && !$base[$property]['element']->isSameNode($ancestor)) continue;
                    $conditional[$encoded][$property] = $fact + array('element' => $ancestor);
                }
            }
            // Once a property has a nearest declaring ancestor, further
            // ancestors cannot override it, even with higher specificity.
            foreach (array_keys($parent['base']) as $property) unset($inherited[$property]);
        }
        foreach ($base as $property => $fact) {
            $owner = $fact['element'] ?? $element;
            foreach ($this->customProperties->conditionsChanging($fact['value'], $owner, $analysis['customProperties'], true) as $condition) {
                $encoded = json_encode($condition);
                $conditional[$encoded][$property] ??= $fact;
            }
        }
        $styles = $this->styles($base, $element, null, $analysis['customProperties'], true);
        $provenance = $this->provenance($base, null);
        $variants = array();
        foreach ($conditional as $encoded => $facts) {
            if (count($variants) >= self::MAX_RULES_PER_ROLE) {
                $this->truncated = true;
                $this->diagnostics[] = 'variant_limit';
                break;
            }
            $condition = json_decode($encoded, true);
            $patch = $this->styles($facts, $element, $condition, $analysis['customProperties']);
            foreach ($patch as $key => $value) if (($styles[$key] ?? null) === $value) unset($patch[$key]);
            $facts = array_filter($facts, static fn(array $fact, string $property): bool => isset($patch[self::key($property)]), ARRAY_FILTER_USE_BOTH);
            if ($patch) $variants[] = array('condition' => $condition, 'styles' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, $condition));
        }
        $result = array('schema' => 'generic/form-element-presentation/v1', 'styles' => $styles, 'provenance' => $provenance, 'variants' => $variants, 'truncated' => $this->truncated, 'diagnostics' => array_slice(array_values(array_unique($this->diagnostics)), 0, self::MAX_DIAGNOSTICS));
        self::assertElement($result);
        return $result;
    }

    public static function assertElement(array $presentation): void
    {
        if (array_diff(array_keys($presentation), array('schema', 'styles', 'provenance', 'variants', 'truncated', 'diagnostics')) || !array_is_list($presentation['variants'] ?? null)) throw new InvalidArgumentException('Form element presentation envelope has unknown keys.');
        foreach ($presentation['variants'] as $variant) {
            if (!is_array($variant) || array_diff(array_keys($variant), array('condition', 'styles', 'precedence', 'provenance'))) throw new InvalidArgumentException('Form element presentation variant has unknown keys.');
            foreach (ArrayField::array($variant, 'precedence') as $rank) if (!is_array($rank) || array_diff(array_keys($rank), array('source_order', 'specificity', 'important'))) throw new InvalidArgumentException('Form element presentation precedence has unknown keys.');
        }
        if ('generic/form-element-presentation/v1' !== ($presentation['schema'] ?? null) || !is_array($presentation['styles'] ?? null) || !is_array($presentation['provenance'] ?? null) || !is_array($presentation['variants'] ?? null) || count($presentation['variants']) > self::MAX_RULES_PER_ROLE || !is_bool($presentation['truncated'] ?? null) || !is_array($presentation['diagnostics'] ?? null) || count($presentation['diagnostics']) > self::MAX_DIAGNOSTICS) throw new InvalidArgumentException('Form element presentation envelope is invalid.');
        if (!array_is_list($presentation['diagnostics']) || array_filter($presentation['diagnostics'], static fn (mixed $diagnostic): bool => !is_string($diagnostic) || '' === trim($diagnostic) || str_starts_with($diagnostic, 'unsupported_selector:'))) throw new InvalidArgumentException('Form element diagnostics must describe the element, not the stylesheet.');
        self::assertStyles($presentation['styles']);
        self::assertProvenance($presentation['provenance'], $presentation['styles'], null);
        foreach ($presentation['variants'] as $variant) {
            if (!is_array($variant) || !is_array($variant['condition'] ?? null) || !self::validCondition($variant['condition']) || !is_array($variant['styles'] ?? null) || !is_array($variant['provenance'] ?? null) || !is_array($variant['precedence'] ?? null)) throw new InvalidArgumentException('Form element presentation variant is invalid.');
            self::assertStyles($variant['styles']);
            self::assertProvenance($variant['provenance'], $variant['styles'], $variant['condition']);
            foreach ($variant['precedence'] as $property => $rank) if (!in_array($property, self::PROPERTIES, true) || !isset($variant['styles'][self::key($property)]) || !is_array($rank) || !is_int($rank['source_order'] ?? null) || !is_int($rank['specificity'] ?? null) || !is_bool($rank['important'] ?? null)) throw new InvalidArgumentException('Form element presentation precedence is invalid.');
        }
    }

    /**
     * Resolved typography facts for one element, through the same cascade and
     * custom-property resolution the presentation graph roles use — the one
     * cascade, so copy reported outside the graph (an in-form context item)
     * reads the same values a role would.
     *
     * @param list<array<string, mixed>> $stylesheets @return array<string, string>
     */
    public function typographyStyles(DOMElement $element, array $stylesheets, string $inlineCss = ''): array
    {
        $this->typographyAnalysis ??= $this->typographyAnalysis($stylesheets, $inlineCss);
        if ( $this->typographyAnalysis['truncated'] ) {
            return array();
        }
        $matched = $this->matched($element, $this->typographyAnalysis['rules']);
        return $this->styles(
            array_intersect_key($matched['base'], array_flip(self::TYPOGRAPHY_PROPERTIES)),
            $element,
            null,
            $this->typographyAnalysis['customProperties']
        );
    }

    /**
     * The paint one element renders — the text colour and background fill its
     * own matched rules declare (shorthand or longhand), through the same
     * cascade the presentation graph reports with. A form provider materializes
     * a control into a block that carries its paint as style attributes, so the
     * declaration must state it even where block presentation leaves the
     * class-owned paint to the projected stylesheet (buttons do: their fill is
     * read from the same rules the graph proves). Buttons do not inherit
     * colour, so only the element's own declarations count. Memoized analysis;
     * empty when the bounded cascade was truncated.
     *
     * @param list<array<string, mixed>> $stylesheets @return array<string, string>
     */
    public function paintStyles(DOMElement $element, array $stylesheets, string $inlineCss = ''): array
    {
        $this->typographyAnalysis ??= $this->typographyAnalysis($stylesheets, $inlineCss);
        if ( $this->typographyAnalysis['truncated'] ) {
            return array();
        }
        $matched = $this->matched($element, $this->typographyAnalysis['rules']);
        return $this->styles(
            array_intersect_key($matched['base'], array_flip(self::PAINT_PROPERTIES)),
            $element,
            null,
            $this->typographyAnalysis['customProperties']
        );
    }

    /**
     * Whether the source hides an element unconditionally: `display: none` on it
     * or on an ancestor below `$boundary` (including the `hidden` attribute), or a resolved `visibility` of
     * `hidden`/`collapse` (the nearest declaration wins, since a descendant may
     * re-show itself). Form builders keep status copy such as a success message
     * inside the form this way until a submission succeeds. Returns the
     * deciding declaration, or null when the element is shown, when it is shown
     * under any condition a rule on the chain declares (a responsive variant is
     * not status copy), or when the bounded cascade could not be analyzed.
     *
     * @return array{property: string, value: string, selector: string, source_path: string}|null
     */
    public function hiddenState(DOMElement $element, DOMElement $boundary, array $stylesheets, string $inlineCss = ''): ?array
    {
        if ( null === $this->visibilityAnalysis ) {
            $filter = array() === $this->scopeElements ? null : $this->cascadeFilter($this->scopeElements);
            $this->visibilityAnalysis = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array( 'display', 'visibility' ), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, $filter, CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        }
        if ( $this->visibilityAnalysis['truncated'] ) {
            return null;
        }
        return $this->hiddenBelow($element, $boundary, $this->visibilityAnalysis['rules']);
    }

    /**
     * The declaration that hides an element (or an ancestor below `$boundary`)
     * under every condition the chain's rules declare, judged from `$rules`.
     *
     * @param list<array<string, mixed>> $rules
     * @return array{property: string, value: string, selector: string, source_path: string}|null
     */
    private function hiddenBelow(DOMElement $element, DOMElement $boundary, array $rules): ?array
    {
        $chain = array();
        $conditions = array();
        for ( $node = $element; $node instanceof DOMElement && ! $node->isSameNode($boundary); $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            $facts = $this->visibilityFacts($node, $rules);
            $chain[] = $facts;
            $conditions += array_fill_keys(array_keys($facts['conditional']), true);
        }
        $hidden = self::hiddenDecision($chain, null);
        if ( null === $hidden ) {
            return null;
        }
        // A responsive variant that shows the element makes it layout, not status copy.
        foreach ( array_keys($conditions) as $condition ) {
            if ( null === self::hiddenDecision($chain, (string) $condition) ) {
                return null;
            }
        }
        return $hidden;
    }

    /**
     * @param list<array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>}> $chain
     * @return array{property: string, value: string, selector: string, source_path: string}|null
     */
    private static function hiddenDecision(array $chain, ?string $condition): ?array
    {
        $visibility = null;
        foreach ( $chain as $facts ) {
            $resolved = $facts['base'];
            if ( null !== $condition ) {
                foreach ( $facts['conditional'][$condition] ?? array() as $property => $fact ) {
                    CssCascade::apply($resolved, $property, $fact);
                }
            }
            $display = $resolved['display'] ?? null;
            if ( is_array($display) && 'none' === strtolower(trim((string) $display['value'])) ) {
                return self::hiddenFact('display', 'none', $display);
            }
            if ( null === $visibility && is_array($resolved['visibility'] ?? null) ) {
                $visibility = $resolved['visibility'];
            }
        }
        $value = null === $visibility ? '' : strtolower(trim((string) $visibility['value']));
        return in_array($value, array( 'hidden', 'collapse' ), true) ? self::hiddenFact('visibility', $value, $visibility) : null;
    }

    /**
     * Winning `display`/`visibility` declarations on one element, unconditional
     * and per condition.
     *
     * @return array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>}
     */
    private function visibilityFacts(DOMElement $element, array $rules): array
    {
        $properties = array( 'display', 'visibility' );
        $rules = $this->ruleCandidates->forElement($element, $rules);
        // The user-agent stylesheet's `[hidden] { display: none }`: it loses to
        // every author rule, so a stylesheet that re-shows the element wins.
        if ( $element->hasAttribute('hidden') && 'until-found' !== strtolower(trim($element->getAttribute('hidden'))) ) {
            $rules[] = array( 'inline' => true, 'selector' => '[hidden]', 'declarations' => array( array( 'name' => 'display', 'value' => 'none' ) ), 'condition' => null, 'path' => 'user-agent', 'hash' => 'user-agent-hidden', 'order' => PHP_INT_MIN, 'specificity' => -1 );
        }
        if ( $element->hasAttribute('style') ) {
            $inline = $element->getAttribute('style');
            $rules[] = array( 'inline' => true, 'selector' => '[style]', 'declarations' => CssRuleAnalyzer::declarations($inline, $properties), 'condition' => null, 'path' => 'inline-style', 'hash' => hash('sha256', $inline), 'order' => PHP_INT_MAX, 'specificity' => 10000 );
        }
        $base = array();
        $conditional = array();
        foreach ( $rules as $rule ) {
            $match = ! empty($rule['inline']) ? array( 'supported' => true, 'matches' => true ) : $this->matchCache->matches($element, $rule['selector'], $rule['parsed_selector']);
            if ( ! $match['supported'] || ! $match['matches'] ) {
                continue;
            }
            $encoded = null === ( $rule['condition'] ?? null ) ? null : (string) json_encode($rule['condition']);
            foreach ( $rule['declarations'] as $declarationOrder => $declaration ) {
                if ( ! in_array($declaration['name'], $properties, true) ) {
                    continue;
                }
                $important = 1 === preg_match('/\s*!important\s*$/i', $declaration['value']);
                $value = preg_replace('/\s*!important\s*$/i', '', $declaration['value']) ?? $declaration['value'];
                $fact = array( 'value' => $value, 'path' => $rule['path'], 'selector' => $rule['selector'], 'order' => $rule['order'], 'declaration_order' => $declarationOrder, 'specificity' => $rule['specificity'], 'important' => $important, 'layer' => $rule['layer'] ?? null );
                if ( null === $encoded ) {
                    CssCascade::apply($base, $declaration['name'], $fact);
                } else {
                    $conditional[$encoded] ??= array();
                    CssCascade::apply($conditional[$encoded], $declaration['name'], $fact);
                }
            }
        }
        return array( 'base' => $base, 'conditional' => $conditional );
    }

    /** @return array{property: string, value: string, selector: string, source_path: string} */
    private static function hiddenFact(string $property, string $value, array $fact): array
    {
        return array( 'property' => $property, 'value' => $value, 'selector' => (string) $fact['selector'], 'source_path' => (string) $fact['path'] );
    }

    /**
     * The single deepest descendant whose collapsed text is the scope's own
     * visible text, ignoring the excluded subtrees — the element a source
     * styles instead of the scope itself (a `<p>` inside a `<label>`, a
     * `<span>` inside a `<p>`). Null when no descendant carries the text alone:
     * none, or more than one at the deepest level.
     *
     * @param list<DOMElement> $excluded
     */
    public static function soleTextCarrier(DOMElement $scope, array $excluded = array()): ?DOMElement
    {
        $text = self::collapsedCarrierText($scope, $excluded);
        if ( '' === $text ) {
            return null;
        }
        $carrier = null;
        $carrierDepth = 0;
        $scanned = 0;
        foreach ( $scope->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement ) {
                continue;
            }
            if ( ++$scanned > self::MAX_CARRIER_CANDIDATES ) {
                return null;
            }
            $depth = 0;
            $withinExcluded = false;
            for ( $ancestor = $candidate->parentNode; $ancestor instanceof DOMElement && ! $ancestor->isSameNode($scope); $ancestor = $ancestor->parentNode instanceof DOMElement ? $ancestor->parentNode : null ) {
                if ( self::isExcludedCarrier($ancestor, $excluded) ) {
                    $withinExcluded = true;
                    break;
                }
                ++$depth;
            }
            if ( $withinExcluded || self::isExcludedCarrier($candidate, $excluded)
                || self::collapsedCarrierText($candidate, $excluded) !== $text ) {
                continue;
            }
            if ( null === $carrier || $depth > $carrierDepth ) {
                $carrier = $candidate;
                $carrierDepth = $depth;
                continue;
            }
            if ( $depth === $carrierDepth ) {
                return null;
            }
        }
        return $carrier;
    }

    /** @param list<DOMElement> $excluded */
    private static function isExcludedCarrier(DOMElement $element, array $excluded): bool
    {
        foreach ( $excluded as $excludedElement ) {
            if ( $element->isSameNode($excludedElement) ) {
                return true;
            }
        }
        return false;
    }

    /** @param list<DOMElement> $excluded */
    private static function collapsedCarrierText(DOMElement $element, array $excluded): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( ! self::isExcludedCarrier($child, $excluded) ) {
                    $text .= self::collapsedCarrierText($child, $excluded);
                }
                continue;
            }
            $text .= $child->textContent ?? '';
        }
        return trim((string) preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /** @param list<array<string, mixed>> $stylesheets @return array{truncated: bool, rules: list<array<string, mixed>>, customProperties: list<array<string, mixed>>} */
    private function typographyAnalysis(array $stylesheets, string $inlineCss): array
    {
        $filter = array() === $this->scopeElements ? null : $this->cascadeFilter($this->scopeElements);
        $properties = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array_merge(self::PROPERTIES, self::BORDER_SIDES), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, $filter, CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        $customProperties = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array('--*'), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, $filter, CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        return array(
            'truncated' => $properties['truncated'] || $customProperties['truncated'],
            'rules' => $properties['rules'],
            'customProperties' => $customProperties['rules'],
        );
    }

    /**
     * The retention filter shared by every pass: a selector is kept when it
     * matches a scope element or one of its ancestors — or when the matcher
     * cannot read it, so the rule survives to report its diagnostic exactly as
     * before. Custom-property passes keep only matchable selectors, matching
     * their previous inline filters. The visited chain is resolved once and its
     * wrappers retained, so every pass answers the same (element, selector)
     * questions from {@see $matchCache} instead of re-matching them.
     *
     * @param list<DOMElement> $elements
     */
    private function cascadeFilter(array $elements, bool $retainUnsupported = true, bool $everyDevice = false): Closure
    {
        $cache = $this->matchCache;
        // Controls share most of their ancestors; each element is visited once.
        $visits = array();
        foreach ($elements as $element) {
            for ($ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode instanceof DOMElement ? $ancestor->parentNode : null) {
                $path = $ancestor->getNodePath();
                if ( isset($visits[$path]) ) {
                    break;
                }
                $visits[$path] = $ancestor;
            }
        }
        // Each selector is matched only against the visited elements that
        // carry its rightmost compound's id, class, tag or attribute key.
        $index = $cache->subjectElementIndex(array_values($visits));
        $devices = $everyDevice ? $this->deviceMatches = (new DeviceClassLayout($visits))->matchesByDevice() : array();
        if (array() === $devices) return static fn (array $selector, string $selectorText): bool => $cache->anySubjectMatches($index, $selectorText, $selector, $retainUnsupported);
        $deviceIndexes = array_map(static fn (CssSelectorMatchCache $matches): array => $matches->subjectElementIndex(array_values($visits)), $devices);
        return static function (array $selector, string $selectorText) use ($cache, $index, $retainUnsupported, $devices, $deviceIndexes): bool {
            if ($cache->anySubjectMatches($index, $selectorText, $selector, $retainUnsupported)) return true;
            foreach ($devices as $device => $matches) if ($matches->anySubjectMatches($deviceIndexes[$device], $selectorText, $selector, false)) return true;
            return false;
        };
    }

    /** @param list<array<string, mixed>> $stylesheets @return array<string, mixed> */
    public function build(DOMElement $form, array $stylesheets, string $inlineCss = '', ?StyleResolver $styleResolver = null): array
    {
        $this->stylesheetDiagnostics = array();
        $this->diagnostics = array();
        $this->truncated = false;
        $this->unrepresentable = array();
        $this->deviceMatches = array();
        $isPurchaseForm = 'form' === strtolower($form->tagName) && ('commerce_add_to_cart' === FormRuntimeRequirementAnalyzer::formIntent($form) || FormRuntimeRequirementAnalyzer::holdsQuantityAndAddToCartAction($form));
        // Only a purchase region's provider rebuilds the controls without their wrappers.
        $providerRebuilds = $isPurchaseForm || 'form' !== strtolower($form->tagName);
        $groupCaptions = $this->captionElements($form);
        // Line breaks, and what stands between two choices, decide whether controls share a line.
        $controlsForCustomProperties = array_merge($this->presentationElements($form), $groupCaptions['elements'], iterator_to_array($form->getElementsByTagName('br'), false), $this->elementsBetweenChoices($form));
        if ( null !== $this->controlCaption ) $controlsForCustomProperties[] = $this->controlCaption['caption'];
        $analysis = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array_merge(self::PROPERTIES, self::BORDER_SIDES, self::ROW_ONLY_PROPERTIES, self::CHOICE_CONTROL_PAINT_PROPERTIES, array('row-gap'), $isPurchaseForm ? StackedControlSpacing::BOX_PROPERTIES : array()), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, $this->cascadeFilter($controlsForCustomProperties, everyDevice: $providerRebuilds), CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        $customPropertyAnalysis = (new CssRuleAnalyzer())->analyze(
            $stylesheets,
            $inlineCss,
            array('--*'),
            CssAnalysisLimits::MAX_STYLESHEET_BYTES,
            self::MAX_RULES,
            self::MAX_SELECTORS,
            self::MAX_CONDITION_DEPTH,
            $this->cascadeFilter($controlsForCustomProperties, retainUnsupported: false, everyDevice: $providerRebuilds)
        );
        $this->diagnostics = $analysis['diagnostics'];
        $this->truncated = $analysis['truncated'];
        $controls = array();
        $variants = array();
        $visualParts = array();
        $visualGroups = array();
        $hasRequiredMarker = false;
        $hasCaptionLayer = false;
        $controlContainers = array();
        $labelRows = array();
        $exclusiveAncestors = (new FormControlTopologyBuilder())->exclusiveWrapperAncestors($form, $this->controlElements);
        $formControls = $this->controls($form);
        $shadows = null;

        foreach ( $formControls as $index => $control ) {
            if ( $index >= self::MAX_CONTROLS ) {
                $this->truncated = true;
                $this->diagnostics[] = 'control_limit';
                break;
            }
            $row = array( 'index' => $index );
            $caption = null !== $this->controlCaption && $control->isSameNode($this->controlCaption['control']) ? $this->controlCaption['caption'] : null;
            $roles = array( 'control' => $control, 'label' => $caption ?? FormControlLabel::element($control) ?? FormControlLabel::unlabelledChoiceCaption($control) );
            // A legend is laid out above its fieldset's content, never as an item of its flex or grid row.
            if ( null !== $caption && 'legend' !== strtolower($caption->tagName) && null !== ($labelRow = $this->labelRow($index, $caption, $control, $analysis['rules'], $customPropertyAnalysis['rules'], $variants)) ) {
                $labelRows[] = $labelRow;
            }
            // These were two form items; lowering the pair removes one of the form's gutters.
            $directPair = 'form' === strtolower($form->tagName) && self::isWrappedFieldControl($control)
                && ! self::isChoiceControl($control) && $control->parentNode?->isSameNode($form)
                && $roles['label'] instanceof DOMElement && self::previousElementSibling($control)?->isSameNode($roles['label']);
            $labelGapFact = null;
            $deviceStyles = array();
            if ( null !== $this->requiredMarker && ($marker = ($this->requiredMarker)($control)) instanceof DOMElement ) {
                $roles['required_marker'] = $marker;
                $hasRequiredMarker = true;
            }
            foreach ( $roles as $role => $element ) {
                if ( ! $element instanceof DOMElement ) {
                    continue;
                }
                $matched = $this->matched($element, $analysis['rules'], paint: self::rolePaintProperties($role, $element));
                if ( 'control' === $role && self::isWrappedFieldControl($element) ) {
                    $matched = self::withoutParentSlotMargins($matched);
                    if ( $roles['label'] instanceof DOMElement && self::previousElementSibling($element)?->isSameNode($roles['label']) ) {
                        [$matched, $labelGapFact] = self::withoutLabelSiblingMargins($matched);
                    }
                }
                if ('control' === $role && $element->parentNode instanceof DOMElement
                    && count(array_filter($formControls, static fn (DOMElement $sibling): bool => $sibling->parentNode?->isSameNode($element->parentNode) ?? false)) > 1) {
                    $parent = $this->matched($element->parentNode, $analysis['rules']);
                    if (in_array($parent['base']['display']['value'] ?? '', array('flex', 'inline-flex'), true)) {
                        foreach (array('flex' => '0 1 auto', 'width' => 'auto') as $property => $value) {
                            $matched['base'][$property] ??= array('value' => $value, 'path' => 'user-agent', 'hash' => hash('sha256', 'native-flex-item'), 'selector' => SourceDom::elementSelector($element), 'order' => PHP_INT_MIN, 'declaration_order' => 0, 'specificity' => -1, 'important' => false);
                        }
                    }
                }
                $styles = $this->styles($matched['base'], $element, null, $customPropertyAnalysis['rules'], true);
                $provenance = array_merge($this->provenance($matched['base'], null), $this->provenance(self::inlineVariableFacts($matched['base'], $element), null));
                if ( 'label' === $role && self::isChoiceControl($control) && 'label' === strtolower($element->tagName) && $element->contains($control) ) {
                    $properties = array_merge(self::PROPERTIES, self::rolePaintProperties($role, $element));
                    $facts = $this->checkedFacts($control, $element, null, $matched['base'], $analysis['rules'], $properties, wrappingLabel: true);
                    $shadows ??= $this->checkedLabelShadowRules($stylesheets, $inlineCss, $controlsForCustomProperties);
                    $rest = $styles;
                    if ( $shadows['checked'] ) {
                        $shadowBase = array_intersect_key($this->matched($element, $shadows['base'], paint: self::CHECKED_LABEL_SHADOW)['base'], array('box-shadow' => true));
                        $shadowFacts = $this->checkedFacts($control, $element, null, $shadowBase, $shadows['checked'], self::CHECKED_LABEL_SHADOW, wrappingLabel: true);
                        if ( $shadowFacts ) {
                            $facts += $shadowFacts;
                            $rest += $this->styles($shadowBase, $element, null, $customPropertyAnalysis['rules'], true);
                        }
                    }
                    $patch = array_diff_assoc($this->styles($facts, $element, self::CHECKED_STATE, $customPropertyAnalysis['rules']), $rest);
                    if ( array() !== $patch ) {
                        if ( count($variants) >= self::MAX_VARIANTS ) { $this->truncated = true; $this->diagnostics[] = 'variant_limit'; }
                        else {
                            $facts = array_filter($facts, static fn (string $property): bool => isset($patch[self::key($property)]), ARRAY_FILTER_USE_KEY);
                            $variants[] = array( 'index' => $index, 'role' => 'label', 'condition' => self::CHECKED_STATE, 'style_patch' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, self::CHECKED_STATE) );
                        }
                    }
                }
                $conditional = $this->effectiveConditional($matched['conditional'], $matched['base']);
                foreach ($matched['base'] as $property => $fact) {
                    foreach ($this->customProperties->conditionsChanging($fact['value'], $element, $customPropertyAnalysis['rules'], true) as $condition) $conditional[json_encode($condition)][$property] ??= $fact;
                }
                if ( 'control' === $role && FormControlClassifier::isDataEntryControl($element) && ! self::isChoiceControl($element) ) {
                    $deviceStyles[$role] = $this->deviceStyles($matched['base'], $element, $customPropertyAnalysis['rules'], self::FIELD_DEVICE_PROPERTIES);
                } elseif ( 'label' === $role || ( 'control' === $role && ! self::isChoiceControl($element) ) ) {
                    // A label, or a button painting its own caption.
                    $deviceStyles[$role] = $this->deviceStyles($matched['base'], $element, $customPropertyAnalysis['rules']);
                }
                $carried = array();
                $labelInset = null;
                // A button, or the element painting a hidden native submit, carries its caption.
                $buttonCaption = 'control' === $role && ( 'button' === strtolower($control->tagName) || ! FormControlClassifier::isControlElement($control) );
                if ( $buttonCaption && null !== ($labelInset = $this->labelInset($element, $matched['base'], $conditional, $analysis['rules'], $customPropertyAnalysis['rules'])) ) {
                    [$styles, $provenance] = $this->withCarriedTypography(
                        self::withoutPadding($styles),
                        self::asPaddingProvenance($provenance, false),
                        array( 'styles' => array( 'padding' => $labelInset['padding'] ), 'provenance' => $labelInset['provenance'] )
                    );
                    foreach ( array_keys($labelInset['conditional']) as $encoded ) $conditional[$encoded] ??= array();
                }
                $arrow = $buttonCaption ? $this->dropdownArrow($element, $matched['base'], $conditional, $analysis['rules'], $customPropertyAnalysis['rules']) : null;
                if ( 'label' === $role || $buttonCaption ) {
                    // The label's text is painted by its sole text carrier (a `<p>`
                    // or `<span>` inside it). Typography that carrier declares wins
                    // over the label's own for that text, property by property, so a
                    // provider label that renders the text directly keeps it.
                    $carried = $this->carrierTypography($buttonCaption ? array() : $roles, $element, $analysis['rules'], $customPropertyAnalysis['rules'], $conditional, $buttonCaption && null === $labelInset && ! $this->hasPadding($styles), 'label' === $role ? self::choiceOptionWrappers($control, $element, $exclusiveAncestors[$index] ?? array()) : array(), $matched['base']);
                    if ( array() !== $carried ) {
                        [$styles, $provenance] = $this->withCarriedTypography($styles, $provenance, $carried);
                    }
                    $deviceStyles[$role] = ($carried['device_typography'] ?? array()) + array_diff_key($deviceStyles[$role] ?? array(), $carried['styles'] ?? array());
                    foreach ( $carried['conditional'] ?? array() as $encoded => $patch ) {
                        $conditional[$encoded] ??= array();
                    }
                }
                if ( in_array($role, array( 'label', 'required_marker' ), true) ) {
                    $layoutElement = 'label' === $role ? $element : $element->parentNode;
                    if ( $layoutElement instanceof DOMElement ) {
                        $layout = $this->matched($layoutElement, $analysis['rules'], true);
                        foreach ( $this->effectiveConditional($layout['conditional'], $layout['base']) as $encoded => $facts ) {
                            $conditional[$encoded] ??= array();
                        }
                    }
                }
                if ( 'label' === $role ) {
                    $this->carryLabelColumnGap($styles, $provenance, $element, $analysis['rules'], $customPropertyAnalysis['rules']);
                    if ( $directPair ) {
                        $this->carryFormPairGap($styles, $provenance, $element, $control, $form, $analysis['rules'], $customPropertyAnalysis['rules'], $labelGapFact);
                        $formLayout = $this->matched($form, $analysis['rules'], true, array('row-gap'));
                        foreach ( $formLayout['conditional'] as $encoded => $facts ) {
                            if ( isset($facts['gap']) || isset($facts['row-gap']) || isset($facts['display']) || isset($facts['flex-direction']) ) {
                                $conditional[$encoded] ??= array();
                            }
                        }
                        foreach ( array_intersect_key($formLayout['base'], array_flip(array('gap', 'row-gap', 'display', 'flex-direction'))) as $fact ) {
                            foreach ( $this->customProperties->conditionsChanging($fact['value'], $form, $customPropertyAnalysis['rules'], true) as $condition ) {
                                $conditional[json_encode($condition)] ??= array();
                            }
                        }
                    }
                }
                if ( 'required_marker' === $role ) {
                    $this->carryMarkerGap($styles, $provenance, $element, $analysis['rules'], $customPropertyAnalysis['rules']);
                }
                // UA chrome is a fallback, not an authored declaration or variant.
                if ( 'control' === $role && null !== $styleResolver && ! $this->truncated
                    && array() !== ($chrome = NativeButtonChrome::formControlStyles($element, $styleResolver)) ) {
                    $styles += $chrome;
                    ksort($styles);
                }
                if ( null !== $arrow ) {
                    $styles = array_replace($styles, $arrow['styles']);
                    ksort($styles);
                }
                if ( array() !== $styles || 'required_marker' === $role ) {
                    $row[$role] = array( 'styles' => $styles, 'provenance' => $provenance );
                }
                if ( $buttonCaption && null !== ($layer = $this->captionLayer($element, $analysis['rules'], $customPropertyAnalysis['rules'])) ) {
                    foreach ( $layer['variants'] as $variant ) {
                        if ( count($variants) >= self::MAX_VARIANTS ) {
                            $this->truncated = true;
                            $this->diagnostics[] = 'variant_limit';
                            break;
                        }
                        $variants[] = array( 'index' => $index, 'role' => 'caption' ) + $variant;
                    }
                    unset($layer['variants']);
                    $row['caption'] = $layer;
                    $hasCaptionLayer = true;
                }
                foreach ( $conditional as $encoded => $facts ) {
                    if ( count($variants) >= self::MAX_VARIANTS ) {
                        $this->truncated = true;
                        $this->diagnostics[] = 'variant_limit';
                        break 2;
                    }
                    $condition = json_decode($encoded, true);
                    $carrierPatch = $carried['conditional'][$encoded] ?? array();
                    $facts = array_diff_key($facts, array_flip(array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($carrierPatch['styles'] ?? array()))));
                    $patch = $this->styles($facts, $element, $condition, $customPropertyAnalysis['rules']);
                    $patch = array_merge($patch, $carrierPatch['styles'] ?? array());
                    $variantProvenance = array_merge($this->provenance($facts, $condition), $carrierPatch['provenance'] ?? array());
                    $precedence = array_merge($this->precedence($facts), $carrierPatch['precedence'] ?? array());
                    if ( isset($labelInset['conditional'][$encoded]) ) {
                        $insetPatch = $labelInset['conditional'][$encoded];
                        $patch = array( 'padding' => $insetPatch['padding'] ) + self::withoutPadding($patch);
                        $precedence = $insetPatch['precedence'] + self::withoutPadding($precedence);
                        ksort($precedence);
                        $variantProvenance = array_merge(self::asPaddingProvenance($variantProvenance, false), $insetPatch['provenance']);
                    }
                    if ( isset($arrow['conditional'][$encoded]) ) {
                        $patch = array_replace($patch, $arrow['conditional'][$encoded]['styles']);
                        $precedence = array_replace($precedence, $arrow['conditional'][$encoded]['precedence']);
                        ksort($precedence);
                    }
                    if ( 'label' === $role ) {
                        $this->carryLabelColumnGap($patch, $variantProvenance, $element, $analysis['rules'], $customPropertyAnalysis['rules'], $condition);
                        if ( $directPair && 'media' === ($condition['kind'] ?? null) ) {
                            $rank = $this->carryFormPairGap($patch, $variantProvenance, $element, $control, $form, $analysis['rules'], $customPropertyAnalysis['rules'], $labelGapFact, $condition, $styles['margin_block_end'] ?? null);
                            $precedence = array_replace($precedence, $rank);
                            if ( ! isset($patch['margin_bottom']) ) unset($precedence['margin-bottom']);
                        }
                    }
                    if ( 'required_marker' === $role ) {
                        $this->carryMarkerGap($patch, $variantProvenance, $element, $analysis['rules'], $customPropertyAnalysis['rules'], $condition);
                    }
                    ksort($patch);
                    if ( array() !== $patch ) {
                        if ( count($variantProvenance) > self::MAX_PROVENANCE ) {
                            $variantProvenance = array_slice($variantProvenance, 0, self::MAX_PROVENANCE);
                            $this->truncated = true;
                            $this->diagnostics[] = 'provenance_limit';
                        }
                        $variants[] = array(
                            'index' => $index,
                            'role' => $role,
                            'condition' => $condition,
                            'style_patch' => $patch,
                            'precedence' => $precedence,
                            'provenance' => $variantProvenance,
                        );
                    }
                }
            }
            if ( null !== ($proxy = $this->choiceProxy($control, $index, $row, $analysis['rules'], $customPropertyAnalysis['rules'])) ) {
                $row['control_proxy'] = $proxy['role'];
                if ( null !== $proxy['variant'] ) {
                    if ( count($variants) >= self::MAX_VARIANTS ) { $this->truncated = true; $this->diagnostics[] = 'variant_limit'; }
                    else $variants[] = $proxy['variant'];
                }
            }
            if ( null !== $labelGapFact ) {
                $this->carryLabelSiblingGapOntoLabel($row, $control, $labelGapFact, $customPropertyAnalysis['rules']);
            }
            if ( $roles['label'] instanceof DOMElement ) {
                // A label that wraps its control is the line's box; the element before the control is its caption.
                $caption = $control->parentNode?->isSameNode($roles['label']) ? self::previousElementSibling($control) : $roles['label'];
                if ( null !== $caption ) $this->carryInlineLabelLineBox($row, $caption, $control, $analysis['rules'], $customPropertyAnalysis['rules']);
            }
            $this->carryFieldGroupGapOntoLabel($row, $control, $exclusiveAncestors[$index] ?? array(), $analysis['rules'], $customPropertyAnalysis['rules']);
            if ( $roles['label'] instanceof DOMElement ) {
                $this->carryRowMarginOntoPrecedingLabel($row, $roles['label'], $control, $analysis['rules'], $customPropertyAnalysis['rules']);
            }
            $this->keepSizedItemOnControlLine($row, $control, $analysis['rules'], $customPropertyAnalysis['rules']);
            $container = $this->controlContainer($index, $exclusiveAncestors[$index] ?? array(), $analysis['rules'], $customPropertyAnalysis['rules']);
            if ( null !== $container ) {
                $controlContainers[] = $container['container'];
                foreach ( $container['variants'] as $variant ) {
                    if ( count($variants) >= self::MAX_VARIANTS ) { $this->truncated = true; $this->diagnostics[] = 'variant_limit'; break 2; }
                    $variants[] = $variant;
                }
            }
            $capturedParts = $this->visualParts($control, $index, $analysis['rules'], $customPropertyAnalysis['rules']);
            foreach ( $capturedParts as $part ) {
                if ( count($visualParts) >= self::MAX_VISUAL_PARTS ) {
                    $this->truncated = true;
                    $this->diagnostics[] = 'visual_part_limit';
                    break;
                }
                $visualParts[] = $part['part'];
                foreach ( $part['variants'] as $variant ) {
                    if ( count($variants) >= self::MAX_VARIANTS ) {
                        $this->truncated = true;
                        $this->diagnostics[] = 'variant_limit';
                        break 2;
                    }
                    $variants[] = $variant;
                }
            }
            $visualGroup = $capturedParts === array() ? null : $capturedParts[array_key_last($capturedParts)];
            if ( isset($visualGroup['group']) && array() === array_diff($visualGroup['group']['part_ids'], array_column($visualParts, 'id')) ) {
                $visualGroups[] = $visualGroup['group'];
                foreach ( $visualGroup['group_variants'] as $variant ) {
                    if ( count($variants) >= self::MAX_VARIANTS ) {
                        $this->truncated = true;
                        $this->diagnostics[] = 'variant_limit';
                        break 2;
                    }
                    $variants[] = $variant;
                }
            }
            // Last, so every pass above measured the resolved values.
            foreach ( $deviceStyles as $role => $styles ) {
                if ( isset($row[$role]) ) {
                    $row[$role]['styles'] = array_replace($row[$role]['styles'], array_intersect_key($styles, $row[$role]['styles']));
                }
            }
            if ( count($row) > 1 ) {
                $controls[] = $row;
            }
        }

        $captures = array();
        $seenCaptionIndexes = array();
        foreach ( $groupCaptions['captions'] as $captionCandidates ) {
            if ( count($captures) >= self::MAX_CONTROLS ) {
                $this->truncated = true;
                $this->diagnostics[] = 'group_caption_limit';
                break;
            }
            $captionRow = $this->captionRow($captionCandidates, $groupCaptions['index_by_path'], $analysis['rules'], $customPropertyAnalysis['rules']);
            if ( null !== $captionRow && ! isset($seenCaptionIndexes[$captionRow['index']]) ) {
                $seenCaptionIndexes[$captionRow['index']] = true;
                $captures[] = $captionRow;
            }
        }

        $controlRows = $this->controlRows($form, $analysis['rules'], $customPropertyAnalysis['rules'], $variants, $isPurchaseForm);
        $diagnostics = array_values(array_unique(array_merge($this->diagnostics, $this->stylesheetDiagnostics())));
        // Unsupported selectors can fill the diagnostic budget before the
        // actual bound that made this graph unsafe to publish. Keep that cause
        // visible so a dropped provider presentation graph is actionable.
        $bounds = array_values(array_filter($diagnostics, static fn (string $diagnostic): bool => str_ends_with($diagnostic, '_limit') || str_contains($diagnostic, '_truncated:')));
        $graph = array(
            'schema' => array() === $visualParts && ! $hasRequiredMarker && ! $hasCaptionLayer && array() === $controlContainers && array() === $captures && array() === $labelRows && array() === array_filter($controls, static fn (array $row): bool => isset($row['control_proxy'])) ? 'generic/computed-form-presentation/v1' : 'generic/computed-form-presentation/v2',
            'basis' => 'source_css_cascade',
            'truncated' => $this->truncated,
            'limits' => array( 'controls' => self::MAX_CONTROLS, 'rules_per_role' => self::MAX_RULES_PER_ROLE ),
            'controls' => $controls,
            'variants' => $variants,
            'diagnostics' => array_slice(array_values(array_unique(array_merge($bounds, $diagnostics))), 0, self::MAX_DIAGNOSTICS),
        );
        if ( 'generic/computed-form-presentation/v2' === $graph['schema'] ) {
            $graph['visual_parts'] = $visualParts;
            $graph['visual_groups'] = $visualGroups;
            $graph['control_containers'] = $controlContainers;
            $graph['group_captions'] = $captures;
        }
        if ($controlRows) {
            $graph['schema'] = 'generic/computed-form-presentation/v3';
            $graph += array('visual_parts' => $visualParts, 'visual_groups' => $visualGroups, 'control_containers' => $controlContainers, 'group_captions' => $captures);
            $graph['control_rows'] = $controlRows;
        }
        if ($labelRows) $graph['label_rows'] = $labelRows;
        $unsupportedRules = self::unsupportedRules($graph['diagnostics'], $stylesheets, $inlineCss);
        if ( array() !== $unsupportedRules ) {
            $graph['unsupported_rules'] = $unsupportedRules;
        }
        self::assertValid($graph);
        return $graph;
    }

    /**
     * The properties set under each selector the graph reports as unsupported,
     * as authored and across every rule and condition with that selector. The
     * cascade's own rules keep only the properties the graph reports, so this
     * reads the rules again: `all` or a custom property can change a reported
     * property too. A selector whose properties are not fully known has no row.
     *
     * @param list<string> $diagnostics
     * @param list<array<string, mixed>> $stylesheets
     * @return list<array{selector: string, properties: list<string>}>
     */
    private static function unsupportedRules(array $diagnostics, array $stylesheets, string $inlineCss): array
    {
        $names = array();
        foreach ( $diagnostics as $diagnostic ) {
            if ( str_starts_with($diagnostic, self::UNSUPPORTED_SELECTOR) ) $names[substr($diagnostic, strlen(self::UNSUPPORTED_SELECTOR))] = array();
        }
        if ( array() === $names ) return array();
        $analysis = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, array('*'), CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, static fn (array $parsed, string $selector): bool => isset($names[$selector]), CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        if ( $analysis['truncated'] ) return array();
        foreach ( $analysis['rules'] as $rule ) {
            array_push($names[$rule['selector']], ...array_column($rule['declarations'], 'name'));
        }
        $rows = array();
        foreach ( $names as $selector => $properties ) {
            $properties = array_values(array_unique(array_filter($properties, static fn (string $name): bool => '' !== $name)));
            if ( array() === $properties || count($properties) > self::MAX_UNSUPPORTED_RULE_PROPERTIES ) continue;
            sort($properties, SORT_STRING);
            $rows[] = array( 'selector' => (string) $selector, 'properties' => $properties );
        }
        return $rows;
    }

    /** @param list<string> $diagnostics */
    private static function assertUnsupportedRules(mixed $rows, array $diagnostics): void
    {
        $seen = array();
        foreach ( is_array($rows) && array_is_list($rows) && array() !== $rows ? $rows : array( null ) as $row ) {
            $selector = is_array($row) ? ($row['selector'] ?? null) : null;
            $properties = is_array($row) ? ($row['properties'] ?? null) : null;
            if ( ! is_string($selector) || isset($seen[$selector]) || ! in_array(self::UNSUPPORTED_SELECTOR . $selector, $diagnostics, true) || array_diff(array_keys($row), array( 'selector', 'properties' ))
                || ! is_array($properties) || ! array_is_list($properties) || array() === $properties || count($properties) > self::MAX_UNSUPPORTED_RULE_PROPERTIES
                || array_filter($properties, static fn (mixed $property): bool => ! is_string($property) || '' === $property) || count(array_unique($properties)) !== count($properties) ) {
                throw new InvalidArgumentException('Form presentation unsupported rule is invalid.');
            }
            $seen[$selector] = true;
        }
    }

    /** @param array<string, mixed> $graph */
    public static function assertValid(array $graph): void
    {
        $version = $graph['schema'] ?? null;
        $v1 = 'generic/computed-form-presentation/v1' === $version;
        $v3 = 'generic/computed-form-presentation/v3' === $version;
        $v2 = $v3 || 'generic/computed-form-presentation/v2' === $version;
        $expectedKeys = $v2 ? array( 'schema', 'basis', 'truncated', 'limits', 'controls', 'visual_parts', 'visual_groups', 'control_containers', 'group_captions', 'variants', 'diagnostics' ) : array( 'schema', 'basis', 'truncated', 'limits', 'controls', 'variants', 'diagnostics' );
        if ($v3) $expectedKeys[] = 'control_rows';
        if ($v2) $expectedKeys[] = 'label_rows';
        $expectedKeys[] = 'unsupported_rules';
        if ( (! $v1 && ! $v2) || 'source_css_cascade' !== ($graph['basis'] ?? null) || ! is_bool($graph['truncated'] ?? null) || ! is_array($graph['limits'] ?? null) || array_diff(array_keys($graph['limits']), array( 'controls', 'rules_per_role' )) || self::MAX_CONTROLS !== ($graph['limits']['controls'] ?? null) || self::MAX_RULES_PER_ROLE !== ($graph['limits']['rules_per_role'] ?? null) || ! is_array($graph['controls'] ?? null) || ! array_is_list($graph['controls']) || count($graph['controls']) > self::MAX_CONTROLS || ($v2 && (! is_array($graph['visual_parts'] ?? null) || ! array_is_list($graph['visual_parts']) || count($graph['visual_parts']) > self::MAX_VISUAL_PARTS || ! is_array($graph['visual_groups'] ?? null) || ! array_is_list($graph['visual_groups']) || count($graph['visual_groups']) > self::MAX_VISUAL_PARTS || ! is_array($graph['control_containers'] ?? null) || ! array_is_list($graph['control_containers']) || count($graph['control_containers']) > self::MAX_CONTROLS || ! is_array($graph['group_captions'] ?? null) || ! array_is_list($graph['group_captions']) || count($graph['group_captions']) > self::MAX_CONTROLS)) || ! is_array($graph['variants'] ?? null) || ! array_is_list($graph['variants']) || count($graph['variants']) > self::MAX_VARIANTS || ! is_array($graph['diagnostics'] ?? null) || ! array_is_list($graph['diagnostics']) || count(array_unique($graph['diagnostics'], SORT_REGULAR)) !== count($graph['diagnostics']) || count($graph['diagnostics']) > self::MAX_DIAGNOSTICS || array_filter($graph['diagnostics'], static fn (mixed $diagnostic): bool => ! is_string($diagnostic) || '' === trim($diagnostic) || strlen($diagnostic) > 1100) || array_diff(array_keys($graph), $expectedKeys) ) {
            throw new InvalidArgumentException('Form presentation graph envelope is invalid.');
        }
        if ( array_key_exists('unsupported_rules', $graph) ) self::assertUnsupportedRules($graph['unsupported_rules'], $graph['diagnostics']);
        $rowOwners = $v3 ? self::assertControlRows($graph['control_rows'] ?? null) : array();
        $labelRowOwners = array_key_exists('label_rows', $graph) ? self::assertLabelRows($graph['label_rows']) : array();
        $containerIndexes = array();
        foreach ( $v2 ? $graph['control_containers'] : array() as $container ) {
            if ( ! is_array($container) || array_diff(array_keys($container), array( 'index', 'source_selector', 'styles', 'provenance' )) || ! is_int($container['index'] ?? null) || $container['index'] < 0 || $container['index'] >= self::MAX_CONTROLS || isset($containerIndexes[$container['index']]) || ! is_string($container['source_selector'] ?? null) || '' === trim($container['source_selector']) || strlen($container['source_selector']) > 2048 || ! is_array($container['styles'] ?? null) || array_diff(array_keys($container['styles']), array_map(self::key(...), array(...self::CONTROL_CONTAINER_PROPERTIES, ...self::CONTROL_CONTAINER_PADDING))) || ! is_array($container['provenance'] ?? null) ) throw new InvalidArgumentException('Form presentation control container is invalid.');
            self::assertStyles($container['styles']); self::assertProvenance($container['provenance'], $container['styles'], null);
            $containerIndexes[$container['index']] = array() !== $container['styles'];
        }
        $captionIndexes = array();
        $captionLayers = array();
        foreach ( $v2 ? $graph['group_captions'] : array() as $caption ) {
            if ( ! is_array($caption) || array_diff(array_keys($caption), array( 'index', 'styles', 'provenance' )) || ! is_int($caption['index'] ?? null) || $caption['index'] < 0 || $caption['index'] >= self::MAX_CONTROLS || isset($captionIndexes[$caption['index']]) || ! is_array($caption['styles'] ?? null) || array() === $caption['styles'] || array_diff(array_keys($caption['styles']), array_map(self::key(...), self::GROUP_CAPTION_PROPERTIES)) || ! is_array($caption['provenance'] ?? null) ) throw new InvalidArgumentException('Form presentation group caption is invalid.');
            self::assertStyles($caption['styles']); self::assertProvenance($caption['provenance'], $caption['styles'], null);
            $captionIndexes[$caption['index']] = true;
        }
        $seen = array();
        $proxyIndexes = array();
        foreach ( $graph['controls'] as $row ) {
            if ( ! is_array($row) || array_diff(array_keys($row), $v2 ? array( 'index', 'control', 'label', 'required_marker', 'caption', 'control_proxy' ) : array( 'index', 'control', 'label' )) || ! is_int($row['index'] ?? null) || $row['index'] < 0 || $row['index'] >= self::MAX_CONTROLS || isset($seen[$row['index']]) || (! isset($row['control']) && ! isset($row['label']) && ! isset($row['required_marker']) && ! isset($row['caption'])) ) {
                throw new InvalidArgumentException('Form presentation control is invalid.');
            }
            $seen[$row['index']] = true;
            foreach ( $v2 ? array( 'control', 'label', 'required_marker' ) : array( 'control', 'label' ) as $role ) {
                if ( isset($row[$role]) ) self::assertRole($row[$role], null, 'required_marker' === $role, self::roleProperties($role));
            }
            if ( isset($row['control_proxy']) ) {
                if ( ! isset($row['control']) ) throw new InvalidArgumentException('Form presentation control proxy has no hidden control.');
                $proxyRole = $row['control_proxy'];
                if ( is_array($proxyRole) && array_key_exists('glyph', $proxyRole) ) { self::assertGlyph($proxyRole['glyph']); unset($proxyRole['glyph']); }
                self::assertRole($proxyRole, null, false, self::CHOICE_PROXY_PROPERTIES);
                $proxyIndexes[$row['index']] = true;
            }
            if ( isset($row['caption']) ) {
                $captionLayers[$row['index']] = true;
                self::assertRole($row['caption'], null);
                self::assertStyles($row['caption']['styles'], self::CAPTION_LAYER_PROPERTIES);
            }
        }
        $partIds = array();
        foreach ( $v2 ? $graph['visual_parts'] : array() as $part ) {
            self::assertVisualPart($part);
            if ( isset($partIds[$part['id']]) ) throw new InvalidArgumentException('Form presentation visual part identity is duplicated.');
            $partIds[$part['id']] = $part['index'];
        }
        $groupIds = array();
        foreach ( $v2 ? $graph['visual_groups'] : array() as $group ) {
            self::assertVisualGroup($group, $partIds);
            if ( isset($groupIds[$group['id']]) ) throw new InvalidArgumentException('Form presentation visual group identity is duplicated.');
            $groupIds[$group['id']] = true;
        }
        $rowLayouts = array();
        foreach ($v3 ? $graph['control_rows'] : array() as $row) {
            if (in_array($row['flow'] ?? null, array('stacked', 'inline'), true) || in_array($row['styles']['display'] ?? '', array('flex', 'inline-flex', 'grid', 'inline-grid'), true)) $rowLayouts[$row['index']] = true;
        }
        $labelRowLayouts = array();
        foreach ($graph['label_rows'] ?? array() as $row) {
            if (isset($row['flow']) || self::sharesLine($row['styles'])) $labelRowLayouts[$row['index']] = true;
        }
        $containerVariants = array();
        foreach ( $graph['variants'] as $variant ) {
            if (is_array($variant) && 'label_row' === ($variant['role'] ?? null)) {
                self::assertRowVariant($variant, $labelRowOwners);
                if (self::sharesLine(array_merge($labelRowOwners[$variant['index']], $variant['style_patch']))) $labelRowLayouts[$variant['index']] = true;
                continue;
            }
            if (is_array($variant) && in_array($variant['role'] ?? null, array('control_row', 'control_row_item'), true)) {
                self::assertRowVariant($variant, $rowOwners);
                if ('control_row' === $variant['role'] && in_array($variant['style_patch']['display'] ?? '', array('flex', 'inline-flex', 'grid', 'inline-grid'), true)) $rowLayouts[$variant['index']] = true;
                continue;
            }
            $isVisualPart = 'visual_part' === ($variant['role'] ?? null); $isVisualGroup = 'visual_group' === ($variant['role'] ?? null);
            $keys = $isVisualPart ? array( 'index', 'role', 'part_id', 'condition', 'style_patch', 'precedence', 'provenance' ) : ($isVisualGroup ? array( 'role', 'group_id', 'condition', 'style_patch', 'precedence', 'provenance' ) : array( 'index', 'role', 'condition', 'style_patch', 'precedence', 'provenance' ));
            $condition = $variant['condition'] ?? null;
            $validCondition = is_array($condition) && match ($variant['role'] ?? null) {
                'control_proxy' => self::CHECKED_STATE === $condition && is_int($variant['index'] ?? null) && isset($proxyIndexes[$variant['index']]),
                'label' => self::CHECKED_STATE === $condition || self::validCondition($condition),
                default => self::validCondition($condition),
            };
            if ( ! is_array($variant) || array_diff(array_keys($variant), $keys) || (! $isVisualGroup && (! is_int($variant['index'] ?? null) || $variant['index'] < 0 || $variant['index'] >= self::MAX_CONTROLS)) || ! in_array($variant['role'] ?? null, $v2 ? array( 'control', 'label', 'required_marker', 'caption', 'control_container', 'visual_part', 'visual_group', 'control_proxy' ) : array( 'control', 'label' ), true) || ($isVisualPart ? (! is_string($variant['part_id'] ?? null) || ! isset($partIds[$variant['part_id']]) || $variant['index'] !== $partIds[$variant['part_id']]) : ($isVisualGroup ? (! is_string($variant['group_id'] ?? null) || ! isset($groupIds[$variant['group_id']])) : (isset($variant['part_id']) || isset($variant['group_id'])))) || ! $validCondition || ! is_array($variant['style_patch'] ?? null) || array() === $variant['style_patch'] || ! is_array($variant['precedence'] ?? null) || ! is_array($variant['provenance'] ?? null) ) {
                throw new InvalidArgumentException('Form presentation variant is invalid.');
            }
            $variantProperties = 'control_proxy' === $variant['role'] ? self::CHOICE_PROXY_PROPERTIES : self::roleProperties($variant['role']);
            if ( 'label' === $variant['role'] && self::CHECKED_STATE === $variant['condition'] ) $variantProperties = array_merge($variantProperties, self::CHECKED_LABEL_SHADOW);
            self::assertStyles($variant['style_patch'], 'caption' === $variant['role'] ? self::CAPTION_LAYER_PROPERTIES : $variantProperties);
            if ( 'caption' === $variant['role'] && ! isset($captionLayers[$variant['index']]) ) throw new InvalidArgumentException('Form presentation caption variant has no caption layer.');
            if ( 'control_container' === $variant['role'] ) $containerVariants[$variant['index']] = true;
            foreach ( $variant['precedence'] as $property => $precedence ) {
                if ( ! in_array($property, $variantProperties, true) || ! isset($variant['style_patch'][self::key($property)]) || ! is_array($precedence) || ! is_int($precedence['source_order'] ?? null) || ! is_int($precedence['specificity'] ?? null) || ! is_bool($precedence['important'] ?? null) ) throw new InvalidArgumentException('Form presentation precedence is invalid.');
            }
            self::assertProvenance($variant['provenance'], $variant['style_patch'], $variant['condition'], $variantProperties);
        }
        if (array_diff_key($rowOwners, $rowLayouts)) throw new InvalidArgumentException('Form control row has no layout evidence.');
        if (array_diff_key($labelRowOwners, $labelRowLayouts)) throw new InvalidArgumentException('Form label row has no layout evidence.');
        foreach ( $containerIndexes as $index => $hasBaseStyles ) if (! $hasBaseStyles && ! isset($containerVariants[$index])) throw new InvalidArgumentException('Form presentation conditional control container has no variants.');
    }

    /** @param list<string> $properties */
    private static function assertRole(mixed $role, ?array $condition, bool $allowEmpty = false, array $properties = self::PROPERTIES): void
    {
        if ( ! is_array($role) || count($role) !== 2 || array_diff(array_keys($role), array( 'styles', 'provenance' )) || ! is_array($role['styles'] ?? null) || (! $allowEmpty && array() === $role['styles']) || ! is_array($role['provenance'] ?? null) ) throw new InvalidArgumentException('Form presentation role is invalid.');
        self::assertStyles($role['styles'], $properties);
        self::assertProvenance($role['provenance'], $role['styles'], $condition, $properties);
    }

    /** @return list<string> The vocabulary a control row role (and its variants) may report. */
    private static function roleProperties(string $role): array
    {
        return match ($role) {
            'control' => self::CONTROL_PROPERTIES,
            'label', 'required_marker' => self::LABEL_PROPERTIES,
            default => self::PROPERTIES,
        };
    }

    /** @return list<string> The paint-visibility properties a role's own element reports beyond the shared vocabulary. */
    private static function rolePaintProperties(string $role, DOMElement $element): array
    {
        return match ($role) {
            'control' => self::isChoiceControl($element) ? self::CHOICE_CONTROL_PAINT_PROPERTIES : array(),
            // A label that wraps its control mutes the control too: that is the field box's paint, not the text's.
            'label' => self::wrapsControl($element) ? array_values(array_diff(self::LABEL_PAINT_PROPERTIES, array( 'opacity' ))) : self::LABEL_PAINT_PROPERTIES,
            'required_marker' => self::LABEL_PAINT_PROPERTIES,
            default => array(),
        };
    }

    private static function wrapsControl(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( FormControlClassifier::isControlElement($descendant) ) return true;
        }
        return false;
    }

    /** A radio or checkbox input, whose own paint can be hidden behind its label. */
    private static function isChoiceControl(DOMElement $element): bool
    {
        return 'input' === strtolower($element->tagName) && in_array(strtolower(trim($element->getAttribute('type'))), array( 'radio', 'checkbox' ), true);
    }

    /**
     * A choice input's first text-free following element sibling: the element
     * a custom-drawn choice may paint in its place. The option's own text can
     * sit between them (`<input><span>Yes</span><span class="mark"></span>`);
     * an element that is or holds another control ends the search.
     */
    private static function choiceProxyCandidate(DOMElement $control): ?DOMElement
    {
        if ( ! self::isChoiceControl($control) ) return null;
        for ( $node = $control->nextSibling; null !== $node; $node = $node->nextSibling ) {
            if ( ! $node instanceof DOMElement ) continue;
            if ( FormControlClassifier::isControlElement($node) ) return null;
            foreach ( $node->getElementsByTagName('*') as $descendant ) {
                if ( FormControlClassifier::isControlElement($descendant) ) return null;
            }
            if ( '' === trim($node->textContent) ) return $node;
        }
        return null;
    }

    /** Own paint that removes a choice input from view, leaving its proxy to draw it. */
    private static function hidesOwnPaint(array $styles): bool
    {
        $opacity = trim((string) ($styles['opacity'] ?? ''));
        $clipPath = strtolower(trim((string) ($styles['clip_path'] ?? 'none')));
        $clip = strtolower(trim((string) ($styles['clip'] ?? 'auto')));
        return (is_numeric($opacity) && 0.0 === (float) $opacity) || 'hidden' === strtolower(trim((string) ($styles['visibility'] ?? '')))
            || ! in_array($clipPath, array( 'none', '' ), true) || ! in_array($clip, array( 'auto', '' ), true);
    }

    /**
     * The box a hidden choice input's visual proxy draws, and the paint its
     * `input:checked + proxy` / `input:checked ~ proxy` rules add. The checked
     * patch keeps only the properties a checked rule wins in the proxy's
     * cascade, so a provider can draw its own native input as the source box.
     *
     * @param array<string, mixed> $row @param list<array<string, mixed>> $rules @param list<array<string, mixed>> $customRules
     * @return array{role: array<string, mixed>, variant: array<string, mixed>|null}|null
     */
    private function choiceProxy(DOMElement $control, int $index, array $row, array $rules, array $customRules): ?array
    {
        $sibling = self::choiceProxyCandidate($control);
        if ( ! $sibling instanceof DOMElement || ! self::hidesOwnPaint($row['control']['styles'] ?? array()) ) return null;
        $proxy = $sibling;
        $base = array_intersect_key($this->matched($proxy, $rules)['base'], array_flip(self::CHOICE_PROXY_PROPERTIES));
        $outer = array();
        // A text-free wrapper that paints nothing around one sized box: the
        // box is the proxy, and the wrapper's outer margins space it from the label.
        if ( null !== ($nested = $this->wrappedChoiceProxy($sibling, $rules, $customRules)) ) [ $proxy, $base, $outer ] = $nested;
        elseif ( ! self::hasProxySize($base) ) return null;
        $keys = array_flip(array_map(self::key(...), self::CHOICE_PROXY_PROPERTIES));
        $styles = array_intersect_key($this->styles($base, $proxy, null, $customRules), $keys);
        $facts = $base;
        if ( array() !== $outer ) {
            $styles = array_intersect_key($this->styles($outer, $sibling, null, $customRules), $keys) + $styles;
            $facts += $outer;
            ksort($styles);
        }
        if ( array() === $styles ) return null;
        $role = array( 'styles' => $styles, 'provenance' => $this->provenance(array_intersect_key($facts, array_flip(array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($styles)))), null) );
        $facts = $proxy === $sibling
            ? $this->checkedFacts($control, $proxy, null, $base, $rules, self::CHOICE_PROXY_PROPERTIES)
            : $this->checkedFacts($control, $sibling, $proxy, $base, $rules, self::CHOICE_PROXY_PROPERTIES);
        $patch = array() === $facts ? array() : array_intersect_key($this->styles($facts, $proxy, self::CHECKED_STATE, $customRules), array_flip(array_map(self::key(...), self::CHOICE_PROXY_PROPERTIES)));
        ksort($patch);
        $facts = array_intersect_key($facts, array_flip(array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($patch))));
        if ( null !== ($glyph = $this->choiceProxyGlyph($control, $proxy, $styles['color'] ?? null, $patch['color'] ?? $styles['color'] ?? null, $rules, $customRules)) ) $role['glyph'] = $glyph;
        return array(
            'role' => $role,
            'variant' => array() === $patch ? null : array( 'index' => $index, 'role' => 'control_proxy', 'condition' => self::CHECKED_STATE, 'style_patch' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, self::CHECKED_STATE) ),
        );
    }

    /** @param array<string, mixed> $facts */
    private static function hasProxySize(array $facts): bool
    {
        return array() !== array_intersect_key($facts, array_flip(array( 'width', 'height', 'min-width', 'min-height' )));
    }

    /**
     * The sized box inside a hidden choice input's text-free sibling, when that
     * sibling only places it: its one element child, while the sibling itself
     * paints nothing and has no padding. The sibling's own size only sets the
     * line box the box sits in (Wix's `height: 1lh` slot), so it is not drawn. Returns the box, the box's proxy facts
     * without its margins, and the sibling's margins, which space the box from
     * the label. A box with margins of its own is not resolved.
     *
     * @param list<array<string, mixed>> $rules @param list<array<string, mixed>> $customRules
     * @return array{0: DOMElement, 1: array<string, array<string, mixed>>, 2: array<string, array<string, mixed>>}|null
     */
    private function wrappedChoiceProxy(DOMElement $wrapper, array $rules, array $customRules): ?array
    {
        $box = self::soleElementChild($wrapper);
        if ( ! $box instanceof DOMElement || 'svg' === strtolower($box->tagName) || FormControlClassifier::isControlElement($box) ) return null;
        $margins = array_filter(self::CHOICE_PROXY_PROPERTIES, static fn (string $property): bool => str_starts_with($property, 'margin'));
        $wrapperFacts = $this->matched($wrapper, $rules)['base'];
        $wrapperStyles = $this->styles($wrapperFacts, $wrapper, null, $customRules);
        foreach ( $wrapperStyles as $key => $value ) {
            $property = str_replace('_', '-', $key);
            $value = strtolower(trim((string) $value));
            if ( str_starts_with($property, 'padding') && ! self::zeroLengths($value) ) return null;
            if ( str_starts_with($property, 'background') && ! in_array($value, array( 'none', 'transparent', '0 0', '0' ), true) && ! CssValueInspector::isTransparentColor($value) ) return null;
            if ( str_starts_with($property, 'border') && ! str_contains($property, 'radius') && ! str_contains($property, 'color') && ! self::zeroLengths(preg_replace('/\b(?:none|hidden|solid|dashed|dotted|double)\b|#[0-9a-f]+|[a-z]+\([^)]*\)/', '', $value) ?? $value) && ! preg_match('/\b(?:none|hidden)\b/', $value) ) return null;
            if ( in_array($property, array( 'box-shadow', 'outline' ), true) && ! in_array($value, array( 'none', '0', '' ), true) ) return null;
        }
        $boxFacts = $this->matched($box, $rules)['base'];
        $base = array_intersect_key($boxFacts, array_flip(self::CHOICE_PROXY_PROPERTIES));
        if ( ! self::hasProxySize($base) ) return null;
        foreach ( array_intersect_key($this->styles(array_intersect_key($base, array_flip($margins)), $box, null, $customRules), array_flip(array_map(self::key(...), $margins))) as $value ) {
            if ( ! self::zeroLengths(strtolower(trim((string) $value))) ) return null;
        }
        $outer = array_intersect_key($wrapperFacts, array_flip($margins));
        // A slot that centres its box in a fixed line box places the box
        // that far from the row's top and bottom edges.
        if ( null !== ($offset = self::centredSlotOffset($wrapperStyles, $this->styles($base, $box, null, $customRules))) && isset($wrapperFacts['height']) ) {
            foreach ( array( 'margin-top', 'margin-bottom' ) as $property ) $outer[$property] = array( 'value' => $offset ) + $wrapperFacts['height'];
        }
        return array( $box, array_diff_key($base, array_flip($margins)), $outer );
    }

    /**
     * The block offset at which a flex or grid slot centres its sole box,
     * when the slot's height (px, or `lh` against a px font size and a
     * unitless or px line height) and the box's outer height resolve to px.
     *
     * @param array<string, string> $slot @param array<string, string> $box
     */
    private static function centredSlotOffset(array $slot, array $box): ?string
    {
        $display = strtolower(trim($slot['display'] ?? ''));
        $centred = 'center' === strtolower(trim($slot['align_items'] ?? '')) || ( str_ends_with($display, 'grid') && 1 === preg_match('/^center\b/i', trim($slot['place_items'] ?? '')) );
        if ( ! in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) || ! $centred ) return null;
        $px = static fn (?string $value): ?float => null === $value ? null : CssLength::toPx($value);
        $height = trim($slot['height'] ?? '');
        if ( 1 === preg_match('/^(\d+(?:\.\d+)?)lh$/D', $height, $match) ) {
            $lineHeight = trim($slot['line_height'] ?? '');
            $line = 1 === preg_match('/^\d+(?:\.\d+)?$/D', $lineHeight) ? ( null === ($fontSize = $px($slot['font_size'] ?? null)) ? null : (float) $lineHeight * $fontSize ) : $px($lineHeight);
            $slotHeight = null === $line ? null : (float) $match[1] * $line;
        } else {
            $slotHeight = $px($height);
        }
        $boxHeight = $px($box['height'] ?? null);
        if ( null === $slotHeight || null === $boxHeight ) return null;
        if ( 'border-box' !== strtolower(trim($box['box_sizing'] ?? 'content-box')) ) {
            foreach ( array( 'top', 'bottom' ) as $side ) {
                $width = $box['border_' . $side . '_width'] ?? $box['border_width'] ?? null;
                if ( null === $width && isset($box['border']) && 1 !== preg_match('/^(?:none|hidden|0)$/i', trim($box['border'])) ) {
                    // The shorthand's width, or `medium` when it names none.
                    $width = 'medium';
                    foreach ( preg_split('/\s+/', trim($box['border'])) ?: array() as $token ) {
                        if ( null !== $px($token) ) { $width = $token; break; }
                    }
                }
                $width ??= '0';
                $widthPx = match ( strtolower(trim($width)) ) { 'thin' => 1.0, 'medium' => 3.0, 'thick' => 5.0, default => $px($width) };
                if ( null === $widthPx ) return null;
                $boxHeight += $widthPx;
            }
        }
        $offset = ($slotHeight - $boxHeight) / 2;
        if ( $offset <= 0 ) return null;
        return rtrim(rtrim(number_format($offset, 4, '.', ''), '0'), '.') . 'px';
    }

    private static function soleElementChild(DOMElement $parent): ?DOMElement
    {
        $sole = null;
        foreach ( $parent->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) continue;
            if ( null !== $sole ) return null;
            $sole = $child;
        }
        return $sole;
    }

    /** Whether every component of a length list is zero (`0`, `0px 0`). */
    private static function zeroLengths(string $value): bool
    {
        $parts = preg_split('/\s+/', trim($value)) ?: array();
        foreach ( $parts as $part ) {
            if ( '' !== $part && 1 !== preg_match('/^[+-]?0*\.?0*(?:px|em|rem|%)?$/D', $part) ) return false;
        }
        return true;
    }

    /**
     * Read shadows separately so existing roles and variants keep their
     * vocabulary, source order and rule budget.
     *
     * @param list<array<string, mixed>> $stylesheets @param list<DOMElement> $elements
     * @return array{base: list<array<string, mixed>>, checked: list<array<string, mixed>>}
     */
    private function checkedLabelShadowRules(array $stylesheets, string $inlineCss, array $elements): array
    {
        $result = array('base' => array(), 'checked' => array());
        $css = array() === $stylesheets ? array($inlineCss) : array_map(static fn (array $sheet): string => (string) ($sheet['cascade_content'] ?? $sheet['content'] ?? ''), $stylesheets);
        if ( ! array_filter($css, static fn (string $text): bool => false !== stripos($text, 'box-shadow') && false !== stripos($text, ':checked')) ) return $result;
        $filter = $this->cascadeFilter($elements, retainUnsupported: false);
        $analysis = (new CssRuleAnalyzer())->analyze($stylesheets, $inlineCss, self::CHECKED_LABEL_SHADOW, CssAnalysisLimits::MAX_STYLESHEET_BYTES, self::MAX_RULES, self::MAX_SELECTORS, self::MAX_CONDITION_DEPTH, static fn (array $parsed, string $selector): bool => self::checkedLabelSelector($selector) !== null || $filter($parsed, $selector), CssAnalysisLimits::MAX_SCANNED_SELECTORS);
        if ( $analysis['truncated'] ) return $result;
        foreach ( $analysis['rules'] as $rule ) {
            if ( null !== $rule['condition'] ) continue;
            if ( self::checkedLabelSelector($rule['selector']) !== null ) $result['checked'][] = $rule;
            elseif ( $rule['parsed_selector']['supported'] ) $result['base'][] = $rule;
        }
        return $result;
    }

    /**
     * The facts the control's checked rules win over `$base`: on its wrapping
     * label (`label:has(input:checked)`), its sibling proxy, or one descendant
     * of the proxy (`input:checked + span svg`).
     *
     * @param array<string, array<string, mixed>> $base @param list<array<string, mixed>> $rules @param list<string> $properties
     * @return array<string, array<string, mixed>>
     */
    private function checkedFacts(DOMElement $control, DOMElement $target, ?DOMElement $descendant, array $base, array $rules, array $properties, bool $wrappingLabel = false): array
    {
        $checked = $base;
        foreach ( $rules as $rule ) {
            if ( null !== ($rule['condition'] ?? null) || ! is_string($rule['selector'] ?? null) ) continue;
            $specificity = $wrappingLabel
                ? self::checkedLabelSpecificity($control, $target, $rule['selector'])
                : self::checkedProxySpecificity($control, $target, $descendant, $rule['selector']);
            if ( null === $specificity ) continue;
            foreach ( $rule['declarations'] as $declarationOrder => $declaration ) {
                $declarations = ! $wrappingLabel ? array( $declaration['name'] => $declaration['value'] )
                    : (in_array($declaration['name'], self::BORDER_SIDES, true) ? $this->borderSideLonghands($declaration['name'], $declaration['value']) : $this->flexFlowLonghands($declaration));
                foreach ( $declarations as $name => $value ) {
                    if ( ! in_array($name, $properties, true) ) continue;
                    $important = 1 === preg_match('/\s*!important\s*$/i', $value);
                    CssCascade::apply($checked, $name, array( 'value' => preg_replace('/\s*!important\s*$/i', '', $value) ?? $value, 'path' => $rule['path'], 'hash' => $rule['hash'], 'selector' => $rule['selector'], 'order' => $rule['order'], 'declaration_order' => $declarationOrder, 'specificity' => $specificity, 'important' => $important, 'layer' => $rule['layer'] ?? null, 'checked' => true ));
                }
            }
        }
        return array_filter($this->shorthandCascade($checked), static fn (array $fact): bool => ! empty($fact['checked']));
    }

    /** @return array{array<string, mixed>, bool, bool}|null */
    private static function checkedLabelSelector(string $selector): ?array
    {
        if ( 1 !== preg_match('/^(?<subject>.+):has\(\s*(?:(?<child>>)\s*)?(?<input>input)?:checked\s*\)$/iD', $selector, $parts, PREG_UNMATCHED_AS_NULL)
            || rtrim($parts['subject']) !== $parts['subject'] || ( null !== $parts['child'] && null === $parts['input'] ) ) return null;
        $subject = CssSelectorMatcher::parse($parts['subject']);
        $compound = $subject['compounds'][array_key_last($subject['compounds'])] ?? null;
        return $subject['supported'] && 'label' === ($compound['type'] ?? null) && null === $subject['pseudo_state_suffix_span']
            ? array($subject, null !== $parts['child'], null !== $parts['input']) : null;
    }

    private static function checkedLabelSpecificity(DOMElement $control, DOMElement $label, string $selector): ?int
    {
        $parsed = self::checkedLabelSelector($selector);
        if ( null === $parsed ) return null;
        [$subject, $directChild, $hasInputType] = $parsed;
        if ( ($directChild && ! $control->parentNode?->isSameNode($label)) || ! CssSelectorMatcher::matches($label, $subject)['matches'] ) return null;
        // :has() weighs as its argument: one pseudo-class, plus an optional input type.
        return CssSelectorMatcher::specificity($subject) + 10 + (int) $hasInputType;
    }

    private static function checkedProxySpecificity(DOMElement $control, DOMElement $proxy, ?DOMElement $descendant, string $selector): ?int
    {
        if ( 1 !== substr_count($selector, ':checked') || 1 !== preg_match('/^(?<left>.+?):checked(?<right>\s*[+~]\s*[^\s+~>,()]+)(?<tail>(?:\s*>\s*|\s+)[^\s+~>,()]+)?$/D', $selector, $parts)
            || ( null === $descendant ) !== ( '' === ($parts['tail'] ?? '') ) ) return null;
        $left = CssSelectorMatcher::parse($parts['left']);
        $rewritten = CssSelectorMatcher::parse($parts['left'] . $parts['right'] . ($parts['tail'] ?? ''));
        if ( ! $left['supported'] || ! $rewritten['supported'] || null !== $left['pseudo_state_suffix_span'] || null !== $rewritten['pseudo_state_suffix_span']
            || ! CssSelectorMatcher::matches($control, $left)['matches'] || ! CssSelectorMatcher::matches($descendant ?? $proxy, $rewritten)['matches'] ) return null;
        // The tail must name an element inside this proxy, not one past it.
        if ( null !== $descendant && ! CssSelectorMatcher::matches($proxy, CssSelectorMatcher::parse($parts['left'] . $parts['right']))['matches'] ) return null;
        return CssSelectorMatcher::specificity($rewritten) + 10;
    }

    /**
     * The one inline SVG a visual proxy draws inside its box (a consent
     * checkmark): its sanitized standalone markup, its size, and whether it
     * shows at rest and while the control is checked. A glyph painted with
     * `currentColor` keeps that keyword and reports the proxy's colour in
     * each state, so a transparent resting colour is a hidden glyph.
     *
     * @param list<array<string, mixed>> $rules @param list<array<string, mixed>> $customRules
     * @return array<string, mixed>|null
     */
    private function choiceProxyGlyph(DOMElement $control, DOMElement $proxy, ?string $restColor, ?string $checkedColor, array $rules, array $customRules): ?array
    {
        $svg = null;
        foreach ( $proxy->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) continue;
            if ( null !== $svg || 'svg' !== strtolower($child->tagName) ) return null;
            $svg = $child;
        }
        if ( ! $svg instanceof DOMElement || null === ($markup = self::glyphMarkup($svg)) ) return null;
        $paint = array( 'display', 'height', 'width', ...self::CHOICE_CONTROL_PAINT_PROPERTIES );
        $base = array_intersect_key($this->matched($svg, $rules, false, self::CHOICE_CONTROL_PAINT_PROPERTIES)['base'], array_flip($paint));
        $rest = $this->styles($base, $svg, null, $customRules);
        $checked = array_merge($rest, ($facts = $this->checkedFacts($control, $proxy, $svg, $base, $rules, $paint)) ? $this->styles($facts, $svg, self::CHECKED_STATE, $customRules) : array());
        if ( null === ($size = $this->glyphSize($svg, $rest)) ) return null;
        $currentColor = 1 === preg_match('/currentcolor/i', $markup);
        $glyph = array( 'markup' => $markup ) + $size;
        foreach ( array( 'rest' => array( $rest, $restColor ), 'checked' => array( $checked, $checkedColor ) ) as $state => [ $own, $color ] ) {
            // A currentColor glyph inherits a colour the proxy does not state; that colour is unknown.
            if ( $currentColor && null === $color ) return null;
            $hidden = self::hidesOwnPaint($own) || 'none' === strtolower(trim((string) ($own['display'] ?? '')))
                || ( $currentColor && CssValueInspector::isTransparentColor((string) $color) );
            $glyph[$state] = array( 'visible' => ! $hidden ) + ( $currentColor ? array( 'color' => (string) $color ) : array() );
        }
        return $glyph['rest']['visible'] || $glyph['checked']['visible'] ? $glyph : null;
    }

    /** A drawable inline SVG as the standalone document an image can hold, or null when it cannot. */
    private static function glyphMarkup(DOMElement $svg): ?string
    {
        if ( ! SourceDom::svgHasDrawableContent($svg) ) return null;
        $markup = trim(SvgSanitizer::fromElement($svg));
        // A glyph is painted as a standalone image, so its root names the SVG namespace.
        if ( 1 !== preg_match('/^<svg[^>]*\sxmlns="/', $markup) ) $markup = preg_replace('/^<svg/', '<svg xmlns="http://www.w3.org/2000/svg"', $markup, 1) ?? '';
        return '' === $markup || strlen($markup) > self::MAX_GLYPH_BYTES || ! self::validGlyphMarkup($markup) ? null : $markup;
    }

    /**
     * A glyph's declared size, else the size its attributes state.
     *
     * @param array<string, string> $styles
     * @return array{width: string, height: string}|null
     */
    private function glyphSize(DOMElement $svg, array $styles): ?array
    {
        $size = array();
        foreach ( array( 'width', 'height' ) as $axis ) {
            // An SVG size attribute is a number of pixels, whole or not.
            $attribute = trim(SourceDom::attr($svg, $axis));
            $value = $styles[$axis] ?? (1 === preg_match('/^\d+(?:\.\d+)?$/D', $attribute) ? round((float) $attribute, 4) . 'px' : null);
            if ( ! is_string($value) || ! self::validGlyphLength($value) ) return null;
            $size[$axis] = $value;
        }
        return $size;
    }

    /**
     * An arrow's declared size, which paint can state as arithmetic, else the
     * size its attributes state.
     *
     * @param array<string, string> $styles
     * @return array{width: string, height: string}|null
     */
    private function arrowSize(DOMElement $svg, array $styles): ?array
    {
        $size = array();
        foreach ( array( 'width', 'height' ) as $axis ) {
            $value = CssValueInspector::comparable($styles[$axis] ?? '');
            if ( ! str_starts_with($value, 'calc(') ) return $this->glyphSize($svg, $styles);
            if ( str_contains($value, 'var(') || ! ButtonLabelInset::isLength($value) ) return null;
            $size[$axis] = $value;
        }
        return $size;
    }

    private function isDropdownButton(DOMElement $control): bool
    {
        foreach ( $this->dropdownButtons as $button ) if ( $button->isSameNode($control) ) return true;
        return false;
    }

    /**
     * The box a button's caption sits in. A dropdown with nothing chosen has
     * no caption, but its empty value box still sizes the button.
     */
    private function captionBox(DOMElement $control): ?DOMElement
    {
        if ( null !== ($carrier = self::soleTextCarrier($control)) || ! $this->isDropdownButton($control) || '' !== self::collapsedCarrierText($control, array()) ) return $carrier;
        $box = null;
        foreach ( $control->getElementsByTagName('*') as $candidate ) {
            if ( null !== $candidate->firstElementChild || 'svg' === strtolower($candidate->tagName) || SourceDom::hasAncestorTag($candidate, array( 'svg' )) ) continue;
            if ( null !== $box ) return null;
            $box = $candidate;
        }
        return $box;
    }

    /** The one inline SVG a dropdown button draws after its value. */
    private function dropdownArrowSvg(DOMElement $control): ?DOMElement
    {
        if ( ! $this->isDropdownButton($control) || 0 < $control->getElementsByTagName('img')->length ) return null;
        $svgs = $control->getElementsByTagName('svg');
        $svg = 1 === $svgs->length ? $svgs->item(0) : null;
        for ( $node = $svg; $node instanceof DOMElement && ! $node->isSameNode($control); $node = $node->parentNode ) {
            if ( null !== $node->nextElementSibling ) return null;
        }
        return $svg;
    }

    /**
     * A dropdown button's own arrow as the paint of the select that replaces
     * it: the image at its source size and inset, with no native arrow, and
     * padding that keeps the chosen text clear of it. Each condition that
     * changes the button's padding or background restates what it would reset.
     *
     * @param array<string, array<string, mixed>> $base
     * @param array<string, array<string, array<string, mixed>>> $conditional
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     * @return array{styles: array<string, string>, conditional: array<string, array{styles: array<string, string>, precedence: array<string, mixed>}>}|null
     */
    private function dropdownArrow(DOMElement $control, array $base, array $conditional, array $rules, array $customRules): ?array
    {
        $svg = $this->dropdownArrowSvg($control);
        if ( null === $svg || null === ($markup = self::glyphMarkup($svg)) || null !== $this->hiddenBelow($svg, $control, $rules) ) return null;
        $own = $this->styles($this->matched($svg, $rules)['base'], $svg, null, $customRules, true);
        $size = $this->arrowSize($svg, $own);
        // An arrow placed out of flow states its inset another way.
        if ( null === $size || ! in_array($own['position'] ?? 'static', array( 'static', 'relative' ), true) ) return null;
        $color = '';
        $chain = array();
        for ( $element = $svg; $element instanceof DOMElement; $element = $element->parentNode ) {
            $isControl = $element->isSameNode($control);
            $facts = $isControl ? $base : $this->matched($element, $rules)['base'];
            $styles = $this->styles($facts, $element, null, $customRules, true);
            // The select has the button's font size, so an em must mean that one.
            if ( ! $isControl && ( isset($styles['font_size']) || isset($styles['font']) ) && 1 === preg_match('/[0-9.](?:em|ex|ch|lh)\b/i', implode(' ', $size)) ) return null;
            if ( '' === $color && ! in_array(CssValueInspector::comparable($styles['color'] ?? ''), array( '', 'inherit', 'unset', 'currentcolor' ), true) ) $color = $styles['color'];
            if ( ! $element->isSameNode($svg) ) array_unshift($chain, array( 'element' => $element, 'facts' => $facts ));
            if ( $isControl ) break;
        }
        if ( 1 === preg_match('/currentcolor/i', $markup) ) {
            // A button does not inherit its colour; the browser's own is black.
            if ( '' === $color ) $color = '#000';
            if ( null === CssColor::parse($color) || CssValueInspector::isTransparentColor($color) ) return null;
            $markup = str_ireplace('currentColor', $color, $markup);
        }
        $image = 'url("data:image/svg+xml,' . rawurlencode($markup) . '")';
        $background = $this->styles(array_intersect_key($base, array( 'background' => true, 'background-image' => true )), $control, null, $customRules, true);
        // The button already paints an image of its own.
        if ( strlen($image) > self::MAX_STYLE_VALUE_BYTES || 1 === preg_match('/(?:url|gradient)\(/i', implode(' ', $background)) ) return null;

        $inset = function (?string $encoded) use ($chain, $conditional, $customRules, $size): ?array {
            $condition = null === $encoded ? null : json_decode($encoded, true);
            if ( null !== $encoded ) $chain[0]['facts'] = $this->shorthandCascade(array_replace($chain[0]['facts'], $conditional[$encoded]));
            $boxes = array();
            foreach ( $chain as $box ) {
                $declarations = array();
                foreach ( $this->styles(array_intersect_key($box['facts'], array_flip(ButtonLabelInset::PROPERTIES)), $box['element'], $condition, $customRules, null === $condition) as $key => $value ) $declarations[str_replace('_', '-', $key)] = $value;
                $boxes[] = array( 'tag' => strtolower($box['element']->tagName), 'declarations' => $declarations );
            }
            $right = ButtonLabelInset::padding($boxes[0], array_slice($boxes, 1))['padding'][1] ?? null;
            return null === $right ? null : array( 'background_position' => 'right ' . $right . ' center', 'padding_right' => ButtonLabelInset::sum($right, $size['width']) );
        };
        $paint = array( 'background_image' => $image, 'background_repeat' => 'no-repeat', 'background_size' => $size['width'] . ' ' . $size['height'] );
        if ( null === ($rest = $inset(null)) ) return null;
        $result = array( 'styles' => array( 'appearance' => 'none' ) + $paint + $rest, 'conditional' => array() );
        foreach ( $conditional as $encoded => $facts ) {
            $changes = static fn (string $family): array => array_filter($facts, static fn (string $property): bool => str_starts_with($property, $family), ARRAY_FILTER_USE_KEY);
            $padding = $changes('padding');
            $fill = $changes('background');
            if ( array() === $padding && ! isset($fill['background']) ) continue;
            if ( null === ($patch = $inset($encoded)) ) return null;
            if ( isset($fill['background']) ) $patch += $paint;
            $winner = null;
            foreach ( $padding + $fill as $fact ) if ( null === $winner || CssCascade::wins($fact, $winner) ) $winner = $fact;
            $properties = array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($patch));
            $result['conditional'][$encoded] = array( 'styles' => $patch, 'precedence' => $this->precedence(array_fill_keys($properties, $winner)) );
        }
        return $result;
    }

    private static function validGlyphMarkup(string $markup): bool
    {
        return str_starts_with($markup, '<svg xmlns="http://www.w3.org/2000/svg"') && SourceDom::isSafeInlineSvgMarkup($markup)
            && null !== ($document = SvgSanitizer::parse($markup)) && SvgSanitizer::accepts($document, standalone: true, localReferencesOnly: true);
    }

    private static function validGlyphLength(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/^(?:[1-9][0-9]{0,3}|0?\.[0-9]{1,4}|[1-9][0-9]{0,3}\.[0-9]{1,4})(?:px|em|rem)$/D', $value);
    }

    /** A control proxy's glyph: standalone markup, a size, and both states' visibility. */
    private static function assertGlyph(mixed $glyph): void
    {
        $state = static fn (mixed $value): bool => is_array($value) && is_bool($value['visible'] ?? null) && ! array_diff(array_keys($value), array( 'visible', 'color' ))
            && ( ! isset($value['color']) || ( is_string($value['color']) && '' !== trim($value['color']) && strlen($value['color']) <= self::MAX_STYLE_VALUE_BYTES ) );
        if ( ! is_array($glyph) || array_diff(array_keys($glyph), array( 'markup', 'width', 'height', 'rest', 'checked' )) || count($glyph) !== 5
            || ! is_string($glyph['markup']) || strlen($glyph['markup']) > self::MAX_GLYPH_BYTES || ! self::validGlyphMarkup($glyph['markup'])
            || ! self::validGlyphLength($glyph['width']) || ! self::validGlyphLength($glyph['height']) || ! $state($glyph['rest']) || ! $state($glyph['checked'])
            || ( 1 === preg_match('/currentcolor/i', $glyph['markup']) ) !== isset($glyph['rest']['color'], $glyph['checked']['color'])
            || ( ! $glyph['rest']['visible'] && ! $glyph['checked']['visible'] ) ) throw new InvalidArgumentException('Form presentation control proxy glyph is invalid.');
    }

    /**
     * The paint a button's sole caption carrier draws behind the caption, when
     * it paints one. The control keeps its own paint; this layer sits inside the
     * control's padding box, as the carrier does in the source. Conditions that
     * repaint the carrier, such as a breakpoint clearing its background, are
     * caption variants of the same layer.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customPropertyRules
     * @return array{styles: array<string, string>, provenance: list<array<string, mixed>>, variants: list<array<string, mixed>>}|null
     */
    private function captionLayer(DOMElement $control, array $rules, array $customPropertyRules): ?array
    {
        $carrier = self::soleTextCarrier($control);
        if ( null === $carrier || $carrier->isSameNode($control) ) {
            return null;
        }
        $matched = $this->matched($carrier, $rules);
        $facts = array_intersect_key($matched['base'], array_flip(self::CAPTION_LAYER_PROPERTIES));
        if ( array() === array_intersect_key($facts, array_flip(array( 'background', 'background-color', 'background-image' ))) ) {
            return null;
        }
        $styles = $this->styles($facts, $carrier, null, $customPropertyRules, true);
        if ( array() === $styles ) {
            return null;
        }
        $variants = array();
        foreach ( $this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $conditionalFacts ) {
            $condition = json_decode($encoded, true);
            $conditionalFacts = array_intersect_key($conditionalFacts, array_flip(self::CAPTION_LAYER_PROPERTIES));
            $patch = $this->styles($conditionalFacts, $carrier, $condition, $customPropertyRules, true);
            if ( array() !== $patch ) {
                $variants[] = array( 'condition' => $condition, 'style_patch' => $patch, 'precedence' => $this->precedence($conditionalFacts), 'provenance' => $this->provenance($conditionalFacts, $condition) );
            }
        }
        return array( 'styles' => $styles, 'provenance' => $this->provenance($facts, null), 'variants' => $variants );
    }

    /**
     * The button padding that includes its caption boxes' margin and padding,
     * at rest and under each condition that changes either. Null when no
     * caption box adds any, or its spacing is not the button's to carry.
     *
     * @param array<string, array<string, mixed>> $base
     * @param array<string, array<string, array<string, mixed>>> $conditional
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customPropertyRules
     * @return array{padding: string, provenance: list<array<string, mixed>>, conditional: array<string, array{padding: string, precedence: array<string, mixed>, provenance: list<array<string, mixed>>}>}|null
     */
    private function labelInset(DOMElement $control, array $base, array $conditional, array $rules, array $customPropertyRules): ?array
    {
        $chain = array( array( 'element' => $control, 'base' => $base, 'conditional' => $conditional ) );
        $boxes = array();
        for ( $element = $this->captionBox($control); $element instanceof DOMElement && ! $element->isSameNode($control); $element = $element->parentNode instanceof DOMElement ? $element->parentNode : null ) {
            $matched = $this->matched($element, $rules);
            array_unshift($boxes, array( 'element' => $element, 'base' => $matched['base'], 'conditional' => $this->effectiveConditional($matched['conditional'], $matched['base']) ));
        }
        if ( array() === $boxes ) return null;
        $chain = array_merge($chain, $boxes);
        $read = array_flip(ButtonLabelInset::PROPERTIES);
        $spacing = array_flip(ButtonLabelInset::SPACING_PROPERTIES);
        $padding = array_filter($spacing, static fn (string $property): bool => str_starts_with($property, 'padding'), ARRAY_FILTER_USE_KEY);
        $conditions = array();
        foreach ( $chain as $index => &$box ) {
            $box['base'] = array_intersect_key($box['base'], $read);
            foreach ( $box['base'] as $property => $fact ) {
                foreach ( $this->customProperties->conditionsChanging($fact['value'], $box['element'], $customPropertyRules, true) as $condition ) $box['conditional'][json_encode($condition)][$property] ??= $fact;
            }
            foreach ( $box['conditional'] as $encoded => $facts ) {
                if ( array() !== array_intersect_key($facts, 0 === $index ? $padding : $spacing) ) $conditions[$encoded] = true;
            }
        }
        unset($box);
        $resolve = function (?string $encoded) use ($chain, $read, $customPropertyRules): ?array {
            $condition = null === $encoded ? null : json_decode($encoded, true);
            $resolved = array();
            foreach ( $chain as $box ) {
                $facts = $box['base'];
                if ( null !== $encoded ) $facts = $this->shorthandCascade(array_replace($facts, array_intersect_key($box['conditional'][$encoded] ?? array(), $read)));
                $declarations = array();
                foreach ( $this->styles($facts, $box['element'], $condition, $customPropertyRules, null === $condition) as $key => $value ) $declarations[str_replace('_', '-', $key)] = $value;
                $resolved[] = array( 'tag' => strtolower($box['element']->tagName), 'declarations' => $declarations );
            }
            return ButtonLabelInset::padding($resolved[0], array_slice($resolved, 1));
        };
        $rest = $resolve(null);
        if ( null === $rest ) return null;
        $adds = $rest['adds'];
        $result = array( 'padding' => ButtonLabelInset::shorthand($rest['padding']), 'provenance' => array(), 'conditional' => array() );
        foreach ( $boxes as $box ) $result['provenance'] = array_merge($result['provenance'], self::asPaddingProvenance($this->provenance(array_intersect_key($box['base'], $spacing), null)));
        foreach ( array_keys($conditions) as $encoded ) {
            $inset = $resolve($encoded);
            if ( null === $inset ) return null;
            $adds = $adds || $inset['adds'];
            $condition = json_decode($encoded, true);
            $winner = null;
            $provenance = array();
            foreach ( $chain as $index => $box ) {
                $facts = array_intersect_key($box['conditional'][$encoded] ?? array(), 0 === $index ? $padding : $spacing);
                foreach ( $facts as $fact ) if ( null === $winner || CssCascade::wins($fact, $winner) ) $winner = $fact;
                // The control's own facts are already in its variant.
                if ( 0 !== $index ) $provenance = array_merge($provenance, self::asPaddingProvenance($this->provenance($facts, $condition)));
            }
            $result['conditional'][$encoded] = array(
                'padding' => ButtonLabelInset::shorthand($inset['padding']),
                'precedence' => null === $winner ? array() : $this->precedence(array( 'padding' => $winner )),
                'provenance' => $provenance,
            );
        }

        return $adds ? $result : null;
    }

    /**
     * Name the combined `padding` as what box spacing declarations contribute
     * to. The control's own margin ($margins false) stays a margin.
     *
     * @param list<array<string, mixed>> $provenance
     * @return list<array<string, mixed>>
     */
    private static function asPaddingProvenance(array $provenance, bool $margins = true): array
    {
        foreach ( $provenance as &$source ) {
            $source['properties'] = array_values(array_unique(array_map(
                static fn (string $property): string => str_starts_with($property, 'padding') || ($margins && str_starts_with($property, 'margin')) ? 'padding' : $property,
                $source['properties']
            )));
        }

        return $provenance;
    }

    /**
     * @template T
     * @param array<string, T> $styles
     * @return array<string, T>
     */
    private static function withoutPadding(array $styles): array
    {
        return array_filter($styles, static fn (string $property): bool => ! str_starts_with($property, 'padding'), ARRAY_FILTER_USE_KEY);
    }

    /** Carrier typography wins per property: overridden provenance is pruned, then its styles and provenance merge in. */
    private function withCarriedTypography(array $styles, array $provenance, array $carried): array
    {
        $overridden = array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys(array_intersect_key($styles, $carried['styles'])));
        foreach ( $provenance as $factIndex => $fact ) {
            $fact['properties'] = array_values(array_diff($fact['properties'], $overridden));
            if ( array() === $fact['properties'] ) {
                unset($provenance[$factIndex]);
            } else {
                $provenance[$factIndex] = $fact;
            }
        }
        $provenance = array_values($provenance);
        $scale = self::relativeFontSize($carried['styles']['font_size'] ?? '');
        if ( null !== $scale && isset($styles['font_size']) ) $carried['styles']['font_size'] = self::scaledFontSize($styles['font_size'], $scale, $carried['styles']['font_size']);
        $styles = array_merge($styles, $carried['styles']);
        ksort($styles);
        $provenance = array_merge($provenance, $carried['provenance']);
        if ( count($provenance) > self::MAX_PROVENANCE ) {
            $provenance = array_slice($provenance, 0, self::MAX_PROVENANCE);
            $this->truncated = true;
            $this->diagnostics[] = 'provenance_limit';
        }
        return array($styles, $provenance);
    }

    /** The factor an `em` or percentage font size applies to the size around it. */
    private static function relativeFontSize(string $value): ?float
    {
        return 1 === preg_match('/^(\d+\.?\d*|\.\d+)(em|%)$/iD', trim($value), $size) ? (float) $size[1] / ( '%' === $size[2] ? 100 : 1 ) : null;
    }

    private static function decimal(float $value): string { return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.'); }

    /** `$outer` scaled by a relative size inside it, or `$relative` when `$outer` is a keyword that cannot be scaled. */
    private static function scaledFontSize(string $outer, float $scale, string $relative): string
    {
        if ( 1.0 === $scale ) return $outer;
        if ( 1 === preg_match('/^(\d+\.?\d*|\.\d+)([a-z]+|%)$/iD', trim($outer), $size) ) return self::decimal((float) $size[1] * $scale) . $size[2];
        return str_contains($outer, '(') ? 'calc(' . $outer . ' * ' . self::decimal($scale) . ')' : $relative;
    }

    /**
     * Values another captured device's own stylesheets change, kept as a
     * live reference with the desktop value as fallback. Colour stays resolved
     * because a provider saves it as a block setting.
     *
     * @param array<string, array<string, mixed>> $facts
     * @param list<array<string, mixed>> $customRules
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function deviceStyles(array $facts, DOMElement $element, array $customRules, array $properties = self::TYPOGRAPHY_PROPERTIES): array
    {
        $result = array();
        foreach ( array_intersect_key($facts, array_flip(array_diff($properties, array( 'color' )))) as $property => $fact ) {
            // A media condition that changes the value is already a variant of it.
            if ( array() !== $this->customProperties->conditionsChanging($fact['value'], $element, $customRules, true) ) continue;
            $value = $this->customProperties->deviceReference($fact['value'], $element, $customRules);
            if ( null !== $value && strlen($value) <= self::MAX_STYLE_VALUE_BYTES ) $result[self::key($property)] = $value;
        }
        return $result;
    }

    /** Declared properties together with the longhands their shorthands reset. */
    private static function withResetLonghands(array $facts): array
    {
        foreach ( array_intersect_key(self::SHORTHAND_LONGHANDS, $facts) as $longhands ) $facts += array_flip($longhands);
        return $facts;
    }

    /**
     * The wrappers that hold one option of a choice group, nearest first. The
     * option's text inherits their typography, and a provider that renders the
     * group as one field replaces them. Empty unless the next element up holds
     * another choice of the same type.
     *
     * @param list<DOMElement> $ancestors Wrappers holding only this control.
     * @return list<DOMElement>
     */
    private static function choiceOptionWrappers(DOMElement $control, DOMElement $label, array $ancestors): array
    {
        $wrappers = array();
        for ( $element = $label->parentNode; $element instanceof DOMElement && in_array($element, $ancestors, true); $element = $element->parentNode ) $wrappers[] = $element;
        if ( array() === $wrappers || ! $element instanceof DOMElement || ! self::isChoiceControl($control) ) return array();
        foreach ( $element->getElementsByTagName('input') as $input ) {
            if ( ! $input->isSameNode($control) && self::isChoiceControl($input) && 0 === strcasecmp(trim($input->getAttribute('type')), trim($control->getAttribute('type'))) ) return $wrappers;
        }
        return array();
    }

    private function carrierTypography(array $roles, DOMElement $label, array $rules, array $customPropertyRules, array $labelConditional = array(), bool $captionBox = false, array $wrappers = array(), array $labelBase = array()): array
    {
        $properties = array_flip(self::TYPOGRAPHY_PROPERTIES);
        // A label's carrier can mute the text it paints; a button keeps its own vocabulary.
        $paint = array() === $roles ? array() : array( 'opacity' );
        $properties += array_flip($paint);
        $excluded = array_values(array_filter(
            array( $roles['control'] ?? null, $roles['required_marker'] ?? null ),
            static fn (mixed $element): bool => $element instanceof DOMElement
        ));
        $carrier = self::soleTextCarrier($label, $excluded);
        $chain = array();
        $conditionalOwn = array();
        $conditions = array_fill_keys(array_keys($labelConditional), true);
        $elements = array();
        for ( $element = $carrier; $element instanceof DOMElement && ! $element->isSameNode($label); $element = $element->parentNode instanceof DOMElement ? $element->parentNode : null ) $elements[] = $element;
        $own = self::withResetLonghands($labelBase);
        foreach ( array_merge($elements, $wrappers) as $position => $element ) {
            $inherits = $position >= count($elements);
            $matched = $this->matched($element, $rules, paint: $inherits ? array() : $paint);
            // The label's own typography wins over what it inherits from an option wrapper.
            $carried = $inherits ? array_diff_key(array_flip(self::TYPOGRAPHY_PROPERTIES), $own) : $properties;
            // The caption carrier's own padding sizes an unpadded button only
            // when the carrier is block-level; inline padding leaves the line box.
            if ( $captionBox && $element->isSameNode($carrier) && self::isBlockLevelDisplay((string) ($matched['base']['display']['value'] ?? '')) ) {
                $carried += array_flip(self::CAPTION_BOX_PROPERTIES);
            }
            $base = array_intersect_key($matched['base'], $carried);
            $conditional = $this->effectiveConditional($matched['conditional'], $matched['base']);
            foreach ($base as $property => $fact) {
                foreach ($this->customProperties->conditionsChanging($fact['value'], $element, $customPropertyRules, true) as $condition) $conditional[json_encode($condition)][$property] ??= $fact;
            }
            foreach ( $conditional as $encoded => &$facts ) {
                $facts = array_intersect_key($facts, $carried);
                if ( array() !== $facts ) $conditions[$encoded] = true;
            }
            unset($facts);
            if ( $inherits ) {
                foreach ( $labelConditional as $encoded => $facts ) {
                    $conditionalOwn[$encoded] ??= self::withResetLonghands($facts);
                }
            }
            $chain[] = array( 'element' => $element, 'base' => $base, 'conditional' => $conditional, 'own' => $inherits ? $conditionalOwn : array() );
        }
        $resolve = function (?array $condition) use ($chain, $customPropertyRules): array {
            $styles = array(); $provenance = array(); $precedence = array(); $device = array();
            $encoded = null === $condition ? '' : json_encode($condition);
            foreach ( $chain as $row ) {
                $stated = self::withResetLonghands(array_flip(array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($styles))));
                // A relative size scales the size around it, so the next element out still counts.
                $scale = self::relativeFontSize($styles['font_size'] ?? '');
                if ( null !== $scale ) unset($stated['font-size']);
                $facts = array_diff_key(
                    array_replace($row['base'], $row['conditional'][$encoded] ?? array()),
                    $row['own'][$encoded] ?? array(),
                    $stated
                );
                $added = $this->styles($facts, $row['element'], $condition, $customPropertyRules, null === $condition);
                $live = null === $condition ? $this->deviceStyles($facts, $row['element'], $customPropertyRules) : array();
                if ( null !== $scale && isset($added['font_size']) ) {
                    $styles['font_size'] = self::scaledFontSize($added['font_size'], $scale, $styles['font_size']);
                    if ( isset($live['font_size']) ) $live['font_size'] = self::scaledFontSize($live['font_size'], $scale, $styles['font_size']);
                }
                $styles += $added;
                $device += $live;
                $provenance = array_merge($provenance, $this->provenance($facts, $condition));
                $precedence += $this->precedence($facts);
            }
            ksort($styles); ksort($precedence);
            return array( 'styles' => $styles, 'provenance' => $provenance, 'precedence' => $precedence ) + ( array() === $device ? array() : array( 'device_typography' => $device ) );
        };
        $result = $resolve(null);
        $result['conditional'] = array();
        if ( count($conditions) > self::MAX_VARIANTS ) {
            $this->truncated = true;
            $this->diagnostics[] = 'variant_limit';
        }
        foreach ( array_slice(array_keys($conditions), 0, self::MAX_VARIANTS) as $encoded ) {
            $patch = $resolve(json_decode($encoded, true));
            if ( array() !== $patch['styles'] ) $result['conditional'][$encoded] = $patch;
        }
        return array() === $result['styles'] && array() === $result['conditional'] ? array() : $result;
    }

    /**
     * A provider field flattens the exclusive label/control wrapper. Carry that
     * wrapper's authored gap onto the label as margin-block-end so the Jetpack
     * field shell keeps the intra-field spacing.
     *
     * @param array<string, mixed> $row
     * @param list<DOMElement> $ancestors
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customPropertyRules
     */
    private static function isBlockLevelDisplay(string $display): bool
    {
        return in_array(CssValueInspector::comparable($display), array( 'block', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'flow-root' ), true);
    }

    /** @param array<string, string> $styles */
    private function hasPadding(array $styles): bool
    {
        foreach ( $styles as $key => $value ) {
            if ( str_starts_with($key, 'padding') && 1 !== preg_match('/^(?:0(?:\.0+)?(?:px|em|rem|%)?\s*)+$/', trim($value)) ) return true;
        }
        return false;
    }

    private function carryFieldGroupGapOntoLabel(array &$row, DOMElement $control, array $ancestors, array $rules, array $customPropertyRules): void
    {
        if ( isset($row['label']['styles']['margin_block_end']) || isset($row['label']['styles']['margin_bottom']) ) {
            return;
        }
        if ( ! FormControlClassifier::isDataEntryControl($control) || ! FormControlLabel::element($control) instanceof DOMElement ) {
            return;
        }
        $parent = $control->parentNode;
        if ( ! $parent instanceof DOMElement || $parent->isSameNode(FormControlLabel::element($control)) ) {
            return;
        }
        $wrapper = null;
        foreach ( $ancestors as $ancestor ) {
            if ( $ancestor->isSameNode($parent) ) {
                $wrapper = $ancestor;
                break;
            }
        }
        if ( ! $wrapper instanceof DOMElement ) {
            return;
        }
        $matched = $this->matched($wrapper, $rules);
        $layoutFacts = array_intersect_key($matched['base'], array_flip(array( 'display', 'flex-direction' )));
        $layoutStyles = $this->styles($layoutFacts, $wrapper, null, $customPropertyRules);
        $display = CssValueInspector::comparable($layoutStyles['display'] ?? '');
        $direction = CssValueInspector::comparable($layoutStyles['flex_direction'] ?? 'row');
        // Only a grid row gap or a column flex gap spaces the label above its
        // control; a row flex gap is inline spacing and block flow has no gap.
        $stacksBlockAxis = in_array($display, array( 'grid', 'inline-grid' ), true)
            || ( in_array($display, array( 'flex', 'inline-flex' ), true) && in_array($direction, array( 'column', 'column-reverse' ), true) );
        if ( ! $stacksBlockAxis ) {
            return;
        }
        $gapFacts = array_intersect_key($matched['base'], array_flip(array( 'gap' )));
        $gapStyles = $this->styles($gapFacts, $wrapper, null, $customPropertyRules);
        $gap = $gapStyles['gap'] ?? null;
        if ( ! is_string($gap) || '' === trim($gap) ) {
            return;
        }
        // The first gap component is the row gap; preserve whitespace in calc().
        $gap = CssValueSplitter::splitTopLevelWhitespace($gap)[0] ?? '';
        $gap = preg_replace('/(?<![0-9])\.(\d+)/', '0.$1', $gap) ?? $gap;
        $facts = array();
        foreach ( $gapFacts as $fact ) {
            $facts['margin-block-end'] = $fact;
        }
        if ( array() === $facts ) {
            return;
        }
        $styles = is_array($row['label']['styles'] ?? null) ? $row['label']['styles'] : array();
        $styles['margin_block_end'] = $gap;
        ksort($styles);
        $provenance = is_array($row['label']['provenance'] ?? null) ? $row['label']['provenance'] : array();
        $row['label'] = array(
            'styles' => $styles,
            'provenance' => array_merge($provenance, $this->provenance($facts, null)),
        );
        if ( count($row['label']['provenance']) > self::MAX_PROVENANCE ) {
            $row['label']['provenance'] = array_slice($row['label']['provenance'], 0, self::MAX_PROVENANCE);
            $this->truncated = true;
            $this->diagnostics[] = 'provenance_limit';
        }
    }

    /** Nearest shared ancestor per control pair, never a site wrapper outside the form. */
    private function controlRows(DOMElement $form, array $rules, array $customRules, array &$variants, bool $isPurchaseForm): array
    {
        $candidates = array();
        $controls = array_slice($this->controls($form), 0, self::MAX_CONTROLS);
        foreach ($controls as $index => $control) {
            if (!str_starts_with($control->getNodePath(), $form->getNodePath() . '/')) continue;
            $item = $control;
            for ($depth = 0, $parent = $item->parentNode; $parent instanceof DOMElement && $depth < self::MAX_ROW_ANCESTORS; ++$depth, $item = $parent, $parent = $parent->parentNode) {
                $path = $parent->getNodePath();
                $candidates[$path]['element'] = $parent;
                $candidates[$path]['members'][$index] = $item;
                if ($parent->isSameNode($form)) break;
            }
            if ($parent instanceof DOMElement && !$parent->isSameNode($form) && $depth >= self::MAX_ROW_ANCESTORS) {
                $this->truncated = true;
                $this->diagnostics[] = 'control_row_ancestor_limit';
            }
        }
        $rows = array();
        $nearest = array();
        foreach ($candidates as $candidate) {
            $members = $candidate['members'];
            if (count($members) < 2) continue;
            // A shared ancestor is nearest only when controls occupy distinct children.
            $paths = array_map(static fn (DOMElement $item): string => $item->getNodePath(), $members);
            if (count(array_unique($paths)) < 2) continue;
            // Candidates arrive innermost first; only the nearest ancestor records a control set's flow.
            $set = implode(',', array_keys($members));
            $isNearest = !isset($nearest[$set]);
            $nearest[$set] = true;
            $element = $candidate['element'];
            foreach (array_merge(array($element), array_values($members)) as $source) {
                if (strlen(SourceDom::elementSelector($source)) > 2048) { $this->truncated = true; $this->diagnostics[] = 'control_row_selector_limit'; continue 2; }
            }
            $matched = $this->matched($element, $rules, true);
            $display = $this->styles(array_intersect_key($matched['base'], array('display' => true)), $element, null, $customRules);
            $layout = in_array($display['display'] ?? '', array('flex', 'inline-flex', 'grid', 'inline-grid'), true);
            foreach ($this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts) {
                $patch = $this->styles(array_intersect_key($facts, array('display' => true)), $element, json_decode($encoded, true), $customRules);
                $layout = $layout || in_array($patch['display'] ?? '', array('flex', 'inline-flex', 'grid', 'inline-grid'), true);
            }
            // A <form>'s own flow is the default field stacking every consumer renders; wrappers make it a fact.
            // A purchase form has no such default: its provider puts quantity and button on one line.
            // A quantity that already has its own row (a stepper) keeps that one row as its evidence.
            $flow = null;
            // A row of step links does not count: it only draws the quantity, and the form still stacks it above the button.
            $inputHasRow = array() !== array_filter($rows, static function (array $row) use ($controls): bool {
                $owned = array_map(static fn (int $index): DOMElement => $controls[$index], array_column($row['members'], 'index'));
                return array() !== array_filter($owned, FormControlClassifier::isDataEntryControl(...)) && array() === array_filter($owned, FormControlClassifier::isQuantityStepLink(...));
            });
            if (!$layout && $isNearest) {
                if ('form' !== strtolower($element->tagName)) $flow = $this->blockFlow($element, $members, $rules, $customRules, $controls);
                elseif ($isPurchaseForm && !$inputHasRow && $this->membersKeepOwnLines($members, $rules, $customRules)) $flow = 'stacked';
            }
            if (!$layout && null === $flow) continue;
            if (count($rows) >= self::MAX_CONTROLS) { $this->truncated = true; $this->diagnostics[] = 'control_row_limit'; break; }
            $rowIndex = count($rows);
            $row = array('index' => $rowIndex) + $this->rowRole($element, self::ROW_PROPERTIES, 'control_row', $rowIndex, null, $rules, $customRules, $variants);
            if (null !== $flow) $row['flow'] = $flow;
            $row['members'] = array();
            foreach ($members as $index => $item) {
                $row['members'][] = array('index' => $index) + $this->rowRole($item, array_diff(self::ROW_ITEM_PROPERTIES, array('margin-top', 'margin-bottom')), 'control_row_item', $rowIndex, $index, $rules, $customRules, $variants);
            }
            // Only a purchase region's provider rebuilds the controls without their wrappers.
            if ('stacked' === $flow && ($isPurchaseForm || 'form' !== strtolower($form->tagName))) $row['members'] = $this->withStackedSpacing($row['members'], $members, $controls, $rowIndex, $rules, $customRules, $variants);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * The row that sets a caption beside its control, or beside the box that
     * holds it, at rest or under some condition. Null when they never share one.
     */
    private function labelRow(int $index, DOMElement $caption, DOMElement $control, array $rules, array $customRules, array &$variants): ?array
    {
        $row = $caption->parentNode;
        for ($item = $control; $item instanceof DOMElement && !($item->parentNode?->isSameNode($row) ?? false);) $item = $item->parentNode;
        if (!$row instanceof DOMElement || !$item instanceof DOMElement) return null;
        foreach (array($caption, $item) as $member) {
            // A visually hidden caption or an out-of-flow box takes no place in the row.
            $own = $this->styles(array_intersect_key($this->matched($member, $rules, true)['base'], array('display' => true, 'position' => true)), $member, null, $customRules);
            if ('none' === ($own['display'] ?? null) || in_array($own['position'] ?? null, array('absolute', 'fixed'), true)) return null;
        }
        $layout = array('display' => true, 'flex-direction' => true, 'grid-template-columns' => true);
        $matched = $this->matched($row, $rules, true);
        $base = $this->styles(array_intersect_key($matched['base'], $layout), $row, null, $customRules);
        $shares = self::sharesLine($base);
        foreach ($this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts) {
            $shares = $shares || self::sharesLine(array_merge($base, $this->styles(array_intersect_key($facts, $layout), $row, json_decode($encoded, true), $customRules)));
        }
        $isInline = 'inline' === $this->blockFlow($row, array($caption, $item), $rules, $customRules);
        if (!$shares && !$isInline) return null;
        if (strlen(SourceDom::elementSelector($row)) > 2048) { $this->truncated = true; $this->diagnostics[] = 'label_row_selector_limit'; return null; }
        return array('index' => $index) + $this->rowRole($row, self::LABEL_ROW_PROPERTIES, 'label_row', $index, null, $rules, $customRules, $variants) + ($isInline ? array('flow' => 'inline') : array());
    }

    /** Whether resolved styles set neighbouring children side by side: a flex row or a grid with several columns. */
    private static function sharesLine(array $styles): bool
    {
        $display = $styles['display'] ?? '';
        if (in_array($display, array('flex', 'inline-flex'), true)) return !str_starts_with($styles['flex_direction'] ?? 'row', 'column');
        if (!in_array($display, array('grid', 'inline-grid'), true)) return false;
        $columns = CssValueSplitter::splitTopLevelWhitespace($styles['grid_template_columns'] ?? '');
        return count($columns) > 1 || 1 === preg_match('/^repeat\(\s*(?!1\s*,)/i', $columns[0] ?? '');
    }

    /**
     * Add the block margins the members' wrappers put around stacked controls.
     *
     * @param list<array<string, mixed>> $rowMembers
     * @param array<int, DOMElement> $members
     * @param array<int, DOMElement> $controls
     * @return list<array<string, mixed>>
     */
    private function withStackedSpacing(array $rowMembers, array $members, array $controls, int $rowIndex, array $rules, array $customRules, array &$variants): array
    {
        $spacing = $this->stackedSpacing($members, $controls, $rules, $customRules);
        $devices = array();
        foreach ($this->deviceMatches as $device => $matches) {
            $onDevice = static fn (array $rule): bool => !isset($rule['capture_devices']) || in_array($device, $rule['capture_devices'], true);
            $devices[$device] = (new self(selectorMatchCache: $matches))->stackedSpacing($members, $controls, array_values(array_filter($rules, $onDevice)), array_values(array_filter($customRules, $onDevice)));
        }
        // Each contributing source rule is evidence for the summed margin.
        $evidence = function (array $sides, ?array $condition): array {
            $provenance = array();
            foreach ($sides as $property => $space) foreach ($space['facts'] as $fact) $provenance = array_merge($provenance, $this->provenance(array($property => $fact), $condition));
            return array_slice(array_values(array_unique($provenance, SORT_REGULAR)), 0, self::MAX_PROVENANCE);
        };
        $styles = static fn (array $sides): array => array_combine(array_map(self::key(...), array_keys($sides)), array_map(static fn (array $space): string => CssLength::format($space['value']), $sides));
        foreach ($rowMembers as $position => $member) {
            $measured = $spacing[$member['index']];
            $member['styles'] += $styles($measured['base']);
            ksort($member['styles']);
            $member['provenance'] = array_slice(array_merge($member['provenance'], $evidence($measured['base'], null)), 0, self::MAX_PROVENANCE);
            // A side the device leaves without a stated space keeps the shared value.
            foreach ($devices as $device => $deviceSpacing) {
                $own = array_diff_assoc($styles($deviceSpacing[$member['index']]['base']), $member['styles']);
                if (array() !== $own) $member['devices'][$device] = $own;
            }
            $rowMembers[$position] = $member;
            foreach ($measured['variants'] as $variant) {
                if (count($variants) >= self::MAX_VARIANTS) { $this->truncated = true; $this->diagnostics[] = 'variant_limit'; break 2; }
                $condition = json_decode($variant['condition'], true);
                $variants[] = array('index' => $rowIndex, 'role' => 'control_row_item', 'condition' => $condition, 'style_patch' => $styles($variant['sides']), 'precedence' => array(), 'provenance' => $evidence($variant['sides'], $condition), 'member_index' => $member['index']);
            }
        }
        return $rowMembers;
    }

    /**
     * The block space around each stacked member, read with this builder's own
     * view of the document.
     *
     * @param array<int, DOMElement> $members
     * @param array<int, DOMElement> $controls
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     * @return array<int, array{base: array<string, array{value: float, facts: list<array<string, mixed>>}>, variants: list<array{condition: string, sides: array<string, array{value: float, facts: list<array<string, mixed>>}>}>}>
     */
    private function stackedSpacing(array $members, array $controls, array $rules, array $customRules): array
    {
        return (new StackedControlSpacing(
            fn (DOMElement $element): array => $this->matched($element, $rules, true, StackedControlSpacing::BOX_PROPERTIES),
            function (string $value, DOMElement $element) use ($rules, $customRules): ?float {
                if (str_contains($value, 'var(')) {
                    // A length that changes with a condition has no single value here.
                    if (array() !== $this->customProperties->conditionsChanging($value, $element, $customRules, true)) return null;
                    $value = $this->customProperties->resolve($value, $element, null, $customRules, true);
                }
                return CssLength::toPx($value, 16.0, 1 === preg_match('/\dem\b/i', $value) ? $this->fontPixels($element, $rules, $customRules) : null);
            },
            fn (array $facts): array => $this->shorthandCascade($facts),
        ))->measure($members, $controls);
    }

    /**
     * Whether every two neighbouring members of a block container sit on
     * separate lines at every width: one of the two is an in-flow block box.
     *
     * @param array<int, DOMElement> $members
     */
    private function membersKeepOwnLines(array $members, array $rules, array $customRules): bool
    {
        $previous = null;
        $previousIsBlock = false;
        foreach ($members as $item) {
            if (null !== $previous && $previous->isSameNode($item)) continue;
            $matched = $this->matched($item, $rules, true, array('float'));
            $box = array('display' => true, 'float' => true, 'position' => true);
            $base = $this->styles(array_intersect_key($matched['base'], $box), $item, null, $customRules);
            $states = array($base);
            foreach ($this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts) {
                $states[] = array_merge($base, $this->styles(array_intersect_key($facts, $box), $item, json_decode($encoded, true), $customRules));
            }
            $isBlock = true;
            foreach ($states as $state) {
                // Floated and out-of-flow boxes leave the line to their neighbour.
                if (!in_array($state['float'] ?? 'none', array('none', 'initial', 'unset'), true) || in_array($state['position'] ?? '', array('absolute', 'fixed'), true)) return false;
                $display = $state['display'] ?? null;
                $isBlock = $isBlock && (null === $display ? in_array(strtolower($item->tagName), self::BLOCK_FLOW_TAGS, true) : in_array($display, self::BLOCK_DISPLAYS, true));
            }
            if (null !== $previous && !$previousIsBlock && !$isBlock) return false;
            $previous = $item;
            $previousIsBlock = $isBlock;
        }
        return true;
    }

    /**
     * A block container lays its children out line by line: one block-level
     * member or a line break between two members ends the shared line, so the
     * controls are stacked. So does a block box anywhere between two choices,
     * such as a description under each. Otherwise, inline-level members share a
     * line in a plain block container.
     *
     * @param array<int, DOMElement> $members
     * @param array<int, DOMElement> $controls The members' controls, by the same index.
     */
    private function blockFlow(DOMElement $element, array $members, array $rules, array $customRules, array $controls = array()): ?string
    {
        $own = $this->styles(array_intersect_key($this->matched($element, $rules, true)['base'], array('display' => true)), $element, null, $customRules)['display'] ?? null;
        if (null !== $own && !in_array($own, array('block', 'flow-root', 'list-item'), true)) return null;
        foreach ($members as $item) {
            $display = $this->styles(array_intersect_key($this->matched($item, $rules, true)['base'], array('display' => true)), $item, null, $customRules)['display'] ?? null;
            if (null === $display ? in_array(strtolower($item->tagName), self::BLOCK_FLOW_TAGS, true) : in_array($display, self::BLOCK_DISPLAYS, true)) return 'stacked';
        }
        $previous = null;
        $previousIndex = null;
        foreach ($members as $index => $item) {
            // Two controls can share one member, with nothing between them here.
            if (null !== $previous && !$previous->isSameNode($item)) {
                for ($node = $previous->nextSibling; null !== $node && !$node->isSameNode($item); $node = $node->nextSibling) {
                    if ($node instanceof DOMElement && $this->breaksLine($node, $element, $rules, $customRules)) return 'stacked';
                }
                $pair = array($controls[$previousIndex] ?? null, $controls[$index] ?? null);
                if ($pair[0] instanceof DOMElement && $pair[1] instanceof DOMElement && self::isChoiceControl($pair[0]) && self::isChoiceControl($pair[1])
                    && $this->blockBetween($pair[0], $pair[1], $element, $rules, $customRules)) return 'stacked';
            }
            $previous = $item;
            $previousIndex = $index;
        }
        // With no block-level member, a plain block container shares an inline line.
        return null !== $own || in_array(strtolower($element->tagName), self::BLOCK_FLOW_TAGS, true) ? 'inline' : null;
    }

    /** Whether an element between two members is, or holds, a line break the source shows. */
    private function breaksLine(DOMElement $between, DOMElement $container, array $rules, array $customRules): bool
    {
        $breaks = 'br' === strtolower($between->tagName) ? array($between) : iterator_to_array($between->getElementsByTagName('br'));
        foreach ($breaks as $break) {
            for ($node = $break; $node instanceof DOMElement && !$node->isSameNode($container); $node = $node->parentNode) {
                $display = $this->styles(array_intersect_key($this->matched($node, $rules, true)['base'], array('display' => true)), $node, null, $customRules)['display'] ?? null;
                if ('none' === $display || (null === $display && $node->hasAttribute('hidden'))) continue 2;
            }
            return true;
        }
        return false;
    }

    /** Whether a block box opens or closes between two choices, in source order, inside a block container. */
    private function blockBetween(DOMElement $from, DOMElement $to, DOMElement $container, array $rules, array $customRules): bool
    {
        foreach (array(array($from, 'nextSibling', $to), array($to, 'previousSibling', $from)) as list($control, $direction, $other)) {
            $ends = false;
            for ($node = $control; $node instanceof DOMElement && !$node->isSameNode($container); $node = $node->parentNode) {
                $box = $this->lineBox($node, $rules, $customRules);
                // An atomic box is one item on its line, whatever it holds.
                if ('atomic' === $box) $ends = false;
                if ('block' === $box) $ends = true;
                for ($sibling = $node->$direction; null !== $sibling && !$ends; $sibling = $sibling->$direction) {
                    // The other choice's member ends the search; its own side is walked from there.
                    if ($sibling->isSameNode($other) || str_starts_with($other->getNodePath(), $sibling->getNodePath() . '/')) break;
                    $ends = $sibling instanceof DOMElement && $this->holdsBlock($sibling, $rules, $customRules);
                }
            }
            if ($ends) return true;
        }
        return false;
    }

    /** Whether an element is a block box, or an inline one that holds a block box or a line break. */
    private function holdsBlock(DOMElement $element, array $rules, array $customRules): bool
    {
        $box = $this->lineBox($element, $rules, $customRules);
        if ('inline' !== $box) return 'block' === $box;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $this->holdsBlock($child, $rules, $customRules)) return true;
        }
        return false;
    }

    /** How an element takes part in its line: `block` ends it, `atomic` and `inline` sit on it, null takes no place. */
    private function lineBox(DOMElement $element, array $rules, array $customRules): ?string
    {
        $tag = strtolower($element->tagName);
        $styles = $this->styles(array_intersect_key($this->matched($element, $rules, true)['base'], array('display' => true, 'position' => true)), $element, null, $customRules);
        $display = $styles['display'] ?? null;
        if ('none' === $display || (null === $display && $element->hasAttribute('hidden'))) return null;
        if (in_array($styles['position'] ?? null, array('absolute', 'fixed'), true)) return 'atomic';
        if ('br' === $tag || (null === $display ? in_array($tag, self::BLOCK_FLOW_TAGS, true) : in_array($display, self::BLOCK_DISPLAYS, true))) return 'block';
        if (str_starts_with($display ?? '', 'inline-') || FormControlClassifier::isControlElement($element) || 'svg' === $tag) return 'atomic';
        return 'inline';
    }

    /**
     * The elements whose display decides whether two neighbouring choices share
     * a line: the ones around each choice and between the two.
     *
     * @return list<DOMElement>
     */
    private function elementsBetweenChoices(DOMElement $form): array
    {
        $elements = array();
        $previous = null;
        foreach (array_slice($this->controls($form), 0, self::MAX_CONTROLS) as $control) {
            $choice = self::isChoiceControl($control) ? $control : null;
            if (null !== $previous && null !== $choice && ($shared = $this->lowestCommonAncestor(array($previous, $choice))) instanceof DOMElement && !$shared->isSameNode($form)) {
                $between = array();
                foreach (array(array($previous, 'nextSibling', $choice), array($choice, 'previousSibling', $previous)) as list($from, $direction, $other)) {
                    for ($node = $from; $node instanceof DOMElement && !$node->isSameNode($shared); $node = $node->parentNode) {
                        $between[] = $node;
                        for ($sibling = $node->$direction; null !== $sibling && count($between) <= self::MAX_CARRIER_CANDIDATES; $sibling = $sibling->$direction) {
                            if (!$sibling instanceof DOMElement) continue;
                            if ($sibling->isSameNode($other) || str_starts_with($other->getNodePath(), $sibling->getNodePath() . '/')) break;
                            array_push($between, $sibling, ...iterator_to_array($sibling->getElementsByTagName('*'), false));
                        }
                    }
                }
                // Choices this far apart are not one row of labels.
                if (count($between) <= self::MAX_CARRIER_CANDIDATES) array_push($elements, ...$between);
            }
            $previous = $choice;
        }
        return $elements;
    }

    private function rowRole(DOMElement $element, array $properties, string $role, int $rowIndex, ?int $memberIndex, array $rules, array $customRules, array &$variants): array
    {
        $matched = $this->matched($element, $rules, true);
        $base = array_intersect_key($matched['base'], array_flip($properties));
        $conditional = $this->effectiveConditional($matched['conditional'], $matched['base']);
        foreach ($base as $property => $fact) {
            foreach ($this->customProperties->conditionsChanging($fact['value'], $element, $customRules, true) as $condition) $conditional[json_encode($condition)][$property] ??= $fact;
        }
        foreach ($conditional as $encoded => $facts) {
            $condition = json_decode($encoded, true);
            $facts = array_intersect_key($facts, array_flip($properties));
            $patch = $this->styles($facts, $element, $condition, $customRules);
            if (!$patch) continue;
            if (count($variants) >= self::MAX_VARIANTS) { $this->truncated = true; $this->diagnostics[] = 'variant_limit'; break; }
            $variant = array('index' => $rowIndex, 'role' => $role, 'condition' => $condition, 'style_patch' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, $condition));
            if (null !== $memberIndex) $variant['member_index'] = $memberIndex;
            $variants[] = $variant;
        }
        return array('source_selector' => SourceDom::elementSelector($element), 'styles' => $this->styles($base, $element, null, $customRules), 'provenance' => $this->provenance($base, null));
    }

    private static function assertRowStyles(array $styles, array $properties): void
    {
        if (array_diff(array_keys($styles), array_map(self::key(...), $properties))) throw new InvalidArgumentException('Form control row property is invalid.');
        self::assertStyles($styles, array_merge(self::PROPERTIES, self::ROW_ONLY_PROPERTIES));
    }

    private static function assertRowFact(mixed $fact, array $keys, array $properties): void
    {
        if (!is_array($fact) || array_diff(array_keys($fact), $keys) || array_diff($keys, array_keys($fact)) || !is_int($fact['index']) || $fact['index'] < 0 || $fact['index'] >= self::MAX_CONTROLS || !is_string($fact['source_selector']) || '' === trim($fact['source_selector']) || strlen($fact['source_selector']) > 2048 || !is_array($fact['styles']) || !is_array($fact['provenance'])) throw new InvalidArgumentException('Form control row fact is invalid.');
        self::assertRowStyles($fact['styles'], $properties);
        self::assertProvenance($fact['provenance'], $fact['styles'], null, array_merge(self::PROPERTIES, self::ROW_ONLY_PROPERTIES));
    }

    private static function assertControlRows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > self::MAX_CONTROLS) throw new InvalidArgumentException('Form control rows are invalid.');
        $owners = array();
        foreach ($rows as $row) {
            $hasFlow = is_array($row) && array_key_exists('flow', $row);
            if ($hasFlow && !in_array($row['flow'], array('stacked', 'inline'), true)) throw new InvalidArgumentException('Form control row flow is invalid.');
            self::assertRowFact($row, array_merge(array('index', 'source_selector', 'styles', 'provenance', 'members'), $hasFlow ? array('flow') : array()), self::ROW_PROPERTIES);
            if (isset($owners[$row['index']]) || !is_array($row['members']) || !array_is_list($row['members']) || count($row['members']) < 2 || count($row['members']) > self::MAX_CONTROLS) throw new InvalidArgumentException('Form control row members are invalid.');
            $owners[$row['index']] = array();
            foreach ($row['members'] as $member) {
                $hasDevices = is_array($member) && array_key_exists('devices', $member);
                self::assertRowFact($member, array_merge(array('index', 'source_selector', 'styles', 'provenance'), $hasDevices ? array('devices') : array()), self::ROW_ITEM_PROPERTIES);
                if ($hasDevices) {
                    if (!is_array($member['devices']) || array() === $member['devices']) throw new InvalidArgumentException('Form control row member devices are invalid.');
                    foreach ($member['devices'] as $device => $deviceStyles) {
                        if (1 !== preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', (string) $device) || !is_array($deviceStyles) || array() === $deviceStyles) throw new InvalidArgumentException('Form control row member device is invalid.');
                        self::assertRowStyles($deviceStyles, array('margin-top', 'margin-bottom'));
                    }
                }
                if (isset($owners[$row['index']][$member['index']])) throw new InvalidArgumentException('Form control row member is duplicated.');
                $owners[$row['index']][$member['index']] = true;
            }
        }
        return $owners;
    }

    /** @return array<int, array<string, string>> Base styles of each label row, by control index. */
    private static function assertLabelRows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > self::MAX_CONTROLS) throw new InvalidArgumentException('Form label rows are invalid.');
        $owners = array();
        foreach ($rows as $row) {
            $hasFlow = is_array($row) && array_key_exists('flow', $row);
            if ($hasFlow && 'inline' !== $row['flow']) throw new InvalidArgumentException('Form label row flow is invalid.');
            self::assertRowFact($row, array_merge(array('index', 'source_selector', 'styles', 'provenance'), $hasFlow ? array('flow') : array()), self::LABEL_ROW_PROPERTIES);
            if (isset($owners[$row['index']])) throw new InvalidArgumentException('Form label row is duplicated.');
            $owners[$row['index']] = $row['styles'];
        }
        return $owners;
    }

    private static function assertRowVariant(array $variant, array $owners): void
    {
        $item = 'control_row_item' === $variant['role'];
        $keys = array('index', 'role', 'condition', 'style_patch', 'precedence', 'provenance');
        if ($item) $keys[] = 'member_index';
        if (array_diff(array_keys($variant), $keys) || array_diff($keys, array_keys($variant)) || !is_int($variant['index']) || !isset($owners[$variant['index']]) || ($item && (!is_int($variant['member_index']) || !isset($owners[$variant['index']][$variant['member_index']]))) || !is_array($variant['condition']) || !self::validCondition($variant['condition']) || !is_array($variant['style_patch']) || !$variant['style_patch'] || !is_array($variant['precedence']) || !is_array($variant['provenance'])) throw new InvalidArgumentException('Form control row variant is invalid.');
        $properties = match ($variant['role']) {
            'control_row_item' => self::ROW_ITEM_PROPERTIES,
            'label_row' => self::LABEL_ROW_PROPERTIES,
            default => self::ROW_PROPERTIES,
        };
        self::assertRowStyles($variant['style_patch'], $properties);
        foreach ($variant['precedence'] as $property => $rank) {
            if (!in_array($property, $properties, true) || !isset($variant['style_patch'][self::key($property)]) || !is_array($rank) || array_diff(array_keys($rank), array('source_order', 'specificity', 'important')) || !is_int($rank['source_order'] ?? null) || !is_int($rank['specificity'] ?? null) || !is_bool($rank['important'] ?? null)) throw new InvalidArgumentException('Form control row precedence is invalid.');
        }
        self::assertProvenance($variant['provenance'], $variant['style_patch'], $variant['condition'], array_merge(self::PROPERTIES, self::ROW_ONLY_PROPERTIES));
    }

    /** @param list<DOMElement> $ancestors @return array{container:array<string,mixed>,variants:list<array<string,mixed>}|null */
    private function controlContainer(int $index, array $ancestors, array $rules, array $customPropertyRules): ?array
    {
        $painted = array();
        $properties = array_flip(array(...self::CONTROL_CONTAINER_PROPERTIES, ...self::CONTROL_CONTAINER_PADDING));
        $padding = array_flip(array_map(self::key(...), self::CONTROL_CONTAINER_PADDING));
        foreach ( $ancestors as $ancestor ) {
            $matched = $this->matched($ancestor, $rules);
            $facts = array_intersect_key($matched['base'], $properties);
            $styles = $this->styles($facts, $ancestor, null, $customPropertyRules);
            $paintsBase = $this->hasContainerPaint($styles);
            $variants = array();
            foreach ( $this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $conditionalFacts ) {
                $condition = json_decode($encoded, true); $conditionalFacts = array_intersect_key($conditionalFacts, $properties);
                $patch = $this->styles($conditionalFacts, $ancestor, $condition, $customPropertyRules);
                if ($this->hasContainerPaint($patch) || ($paintsBase && array() !== array_intersect_key($patch, $padding))) $variants[] = array( 'index' => $index, 'role' => 'control_container', 'condition' => $condition, 'style_patch' => $patch, 'precedence' => $this->precedence($conditionalFacts), 'provenance' => $this->provenance($conditionalFacts, $condition) );
            }
            if ($paintsBase || array() !== $variants) $painted[] = array( 'element' => $ancestor, 'facts' => $paintsBase ? $facts : array(), 'matched' => $matched, 'styles' => $paintsBase ? $styles : array(), 'variants' => $variants );
        }
        if ( count($painted) > 1 ) { $this->diagnostics[] = 'control_container_multiple_painted_wrappers'; return null; }
        if ( array() === $painted ) return null;
        $paint = $painted[0];
        $container = array( 'index' => $index, 'source_selector' => SourceDom::elementSelector($paint['element']), 'styles' => $paint['styles'], 'provenance' => $this->provenance($paint['facts'], null) );
        return array( 'container' => $container, 'variants' => $paint['variants'] );
    }

    /**
     * Every ARIA choice group wrapper in the form that has a visible caption
     * element, with the flat controls each group needs for its caption row.
     *
     * Caption discovery is structural: a fieldset's legend, else an aria-labelledby target inside the
     * form that is static copy, else the nearest preceding sibling of the group
     * or of up to three of its ancestors whose text matches the group's
     * aria-label and which holds no form controls. No caption means no fact.
     *
     * @param DOMElement $form @return array{captions: list<array{group: DOMElement, caption: DOMElement}>, elements: list<DOMElement>, index_by_path: array<string, int>}
     */
    private function captionElements(DOMElement $form): array
    {
        $controlIndexes = array();
        foreach ( $this->controls($form) as $index => $control ) {
            $controlIndexes[$control->getNodePath()] = $index;
        }
        $captions = array();
        $elements = array();
        $claimed = array();
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement ) continue;
            // A fieldset's own legend captions its choices without a role or a reference.
            $legend = FormControlLabel::choiceLegend($element);
            // A fieldset is a group without saying so.
            if ( null === $legend && ! in_array(SourceDom::role($element), self::GROUP_ROLES, true) && ! FormControlLabel::isPlainFieldset($element) ) continue;
            if ( FormControlClassifier::isControlElement($element) || $this->inertAncestor($element, $form) ) continue;
            $caption = $legend ?? $this->captionElement($element, $form);
            if ( null === $caption || isset($claimed[$caption->getNodePath()]) ) continue;
            $claimed[$caption->getNodePath()] = true;
            $captions[] = array( 'group' => $element, 'caption' => $caption );
            // With the element that paints its text, so the rules of every element between them are read.
            $elements[] = self::soleTextCarrier($caption) ?? $caption;
        }
        return array( 'captions' => $captions, 'elements' => $elements, 'index_by_path' => $controlIndexes );
    }

    /**
     * One caption row: the flat index of the group's first native radio or
     * checkbox input member, with the caption's own resolved typography plus
     * the same text-carrier typography the label role reads, so the element a
     * source paints the caption text on wins property by property.
     *
     * Base-only: conditional caption facts are not reported.
     *
     * @param list<array<string, mixed>> $rules @param list<array<string, mixed>> $customPropertyRules
     * @param array<string, int> $controlIndexes
     * @return array{index:int,styles:array<string,string>,provenance:list<array<string,mixed>>}|null
     */
    private function captionRow(array $candidates, array $controlIndexes, array $rules, array $customPropertyRules): ?array
    {
        $properties = array_flip(self::GROUP_CAPTION_PROPERTIES);
        $caption = $candidates['caption'];
        $firstIndex = $this->firstChoiceIndex($candidates['group'], $controlIndexes);
        if ( ! is_int($firstIndex) || $firstIndex < 0 || $firstIndex >= self::MAX_CONTROLS ) return null;
        $matched = $this->matched($caption, $rules);
        $base = array_intersect_key($matched['base'], $properties);
        $styles = $this->styles($base, $caption, null, $customPropertyRules, true);
        $provenance = $this->provenance($base, null);
        $carried = $this->carrierTypography(array(), $caption, $rules, $customPropertyRules);
        if ( array() !== $carried ) {
            [$styles, $provenance] = $this->withCarriedTypography($styles, $provenance, $carried);
        }
        if ( array() === $styles ) return null;

        return array( 'index' => $firstIndex, 'styles' => $styles, 'provenance' => $provenance );
    }

    /**
     * A wrapper with an ARIA group role is a named group of controls in a
     * fieldset-like sense. Its caption travels with the group in the control
     * topology, but nobody reported the visible caption's own typography, so a
     * rendered legend keeps provider defaults. The caption element is the
     * visible element the source paints that text on: the first aria-labelledby
     * target inside the form, else the nearest preceding sibling of the group
     * or of an ancestor up to three wrapper levels whose normalized text is the
     * group's aria-label. Only static copy qualifies: a candidate holding form
     * controls is a field host, not a caption.
     */
    private function captionElement(DOMElement $group, DOMElement $form): ?DOMElement
    {
        $document = $group->ownerDocument;
        foreach ( SourceDom::tokens($group->getAttribute('aria-labelledby')) as $id ) {
            $target = '' !== $id && $document instanceof DOMDocument ? $document->getElementById($id) : null;
            if ( ! $target instanceof DOMElement || $target->isSameNode($group) ) continue;
            if ( FormControlClassifier::isControlElement($target) || array() !== FormControlClassifier::controlElements($target) ) continue;
            if ( ! $this->withinForm($form, $target) || '' === self::normalizedText($target) ) continue;
            return $target;
        }
        $name = preg_replace('/\s+/', ' ', trim($group->getAttribute('aria-label')));
        if ( ! is_string($name) || '' === $name ) return null;
        for ( $scope = $group, $level = 0; $scope instanceof DOMElement && $level <= self::MAX_CAPTION_ANCESTORS && ! $scope->isSameNode($form); ++$level, $scope = $scope->parentNode instanceof DOMElement ? $scope->parentNode : null ) {
            for ( $sibling = $scope->previousElementSibling, $visited = 0; $sibling instanceof DOMElement && $visited < self::MAX_CAPTION_SIBLINGS; ++$visited, $sibling = $sibling->previousElementSibling ) {
                if ( FormControlClassifier::isControlElement($sibling) || array() !== FormControlClassifier::controlElements($sibling) ) continue;
                if ( self::normalizedText($sibling) === $name ) return $sibling;
            }
        }
        return null;
    }

    /** @param array<string, int> $controlIndexes */
    private function firstChoiceIndex(DOMElement $group, array $controlIndexes): ?int
    {
        foreach ( $group->getElementsByTagName('input') as $input ) {
            if ( ! $input instanceof DOMElement || 'input' !== strtolower($input->tagName) ) continue;
            $type = FormControlClassifier::controlType($input);
            if ( ! in_array($type, array( 'radio', 'checkbox' ), true) ) continue;
            $index = $controlIndexes[$input->getNodePath()] ?? null;
            if ( null !== $index ) return $index;
        }
        return null;
    }

    private static function normalizedText(DOMElement $element): string
    {
        $text = preg_replace('/\s+/', ' ', $element->textContent ?? '');

        return is_string($text) ? trim($text) : '';
    }

    /** @return bool Whether $element is a straggler of the form subtree, or genuinely outside it. */
    private function withinForm(DOMElement $form, DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode instanceof DOMElement ? $parent->parentNode : null ) {
            if ( $parent->isSameNode($form) ) return true;
        }

        return false;
    }

    private function inertAncestor(DOMElement $element, DOMElement $form): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement && ! $parent->isSameNode($form); $parent = $parent->parentNode instanceof DOMElement ? $parent->parentNode : null ) {
            if ( in_array(strtolower($parent->tagName), array( 'template', 'script', 'style', 'noscript' ), true) ) return true;
        }

        return false;
    }

    /** A container paint requires a visible fill or border, not radius or neutral resets alone. */
    private function hasContainerPaint(array $styles): bool
    {
        $classifier = new SourceElementClassifier();
        foreach ( array('background', 'background_color') as $property ) if (isset($styles[$property]) && $classifier->isVisibleEmptyVisualPaint($styles[$property])) return true;
        if (isset($styles['border']) && $classifier->isVisibleEmptyVisualBorder($styles['border'])) return true;
        // A zero-width border shorthand is a reset, not paint, even when a
        // separate border-color also matched. Layered author resets often
        // declare both `border: 0 solid` and `border-color` on `*`.
        if (isset($styles['border']) && 1 === preg_match('/(?:^|\s)0(?:\.0+)?(?:px|em|rem|ex|ch|cm|mm|in|pt|pc|vw|vh|vmin|vmax)?(?:\s|$)/i', trim($styles['border']))) return false;
        foreach ( array('border_width', 'border_top_width', 'border_right_width', 'border_bottom_width', 'border_left_width') as $property ) if (isset($styles[$property]) && ! $classifier->isPositiveCssLength($styles[$property])) return false;
        foreach ( array('border_color', 'border_top_color', 'border_right_color', 'border_bottom_color', 'border_left_color') as $property ) if (isset($styles[$property]) && $classifier->isVisibleEmptyVisualPaint($styles[$property])) return true;
        return false;
    }

    /** A visual part describes source identity and facts, never an inferred semantic role. */
    private static function assertVisualPart(mixed $part): void
    {
        if ( ! is_array($part) || array_diff(array_keys($part), array( 'id', 'index', 'kind', 'source_selector', 'markup', 'intrinsic_size', 'source_css', 'label_side' )) || ! is_string($part['id'] ?? null) || ! preg_match('/^control-[0-9]+-svg-[0-9]+$/', $part['id']) || ! is_int($part['index'] ?? null) || $part['index'] < 0 || $part['index'] >= self::MAX_CONTROLS || ! is_string($part['source_selector'] ?? null) || '' === trim($part['source_selector']) || strlen($part['source_selector']) > 2048 || ! in_array($part['label_side'] ?? null, array( 'before', 'after' ), true) || 'inline_svg' !== ($part['kind'] ?? null) || ! is_string($part['markup'] ?? null) || strlen($part['markup']) > self::MAX_VISUAL_BYTES || ! SourceDom::isSafeInlineSvgMarkup($part['markup']) || ! is_array($part['source_css'] ?? null) || ! in_array($part['source_css']['state'] ?? null, array( 'known', 'unknown' ), true) ) throw new InvalidArgumentException('Form presentation visual part is invalid.');
        if ( isset($part['intrinsic_size']) && (! is_array($part['intrinsic_size']) || array_diff(array_keys($part['intrinsic_size']), array( 'width', 'height' )) || ! self::validDimension($part['intrinsic_size']['width'] ?? null) || ! self::validDimension($part['intrinsic_size']['height'] ?? null)) ) throw new InvalidArgumentException('Form presentation visual part dimensions are invalid.');
        $sourceCss = $part['source_css'];
        if ( 'known' === $sourceCss['state'] ) {
            if ( array_diff(array_keys($sourceCss), array( 'state', 'styles', 'provenance' )) || ! is_array($sourceCss['styles'] ?? null) || array() === $sourceCss['styles'] || ! is_array($sourceCss['provenance'] ?? null) ) throw new InvalidArgumentException('Form presentation visual part source CSS is invalid.');
            self::assertStyles($sourceCss['styles']); self::assertProvenance($sourceCss['provenance'], $sourceCss['styles'], null);
        } elseif ( array_diff(array_keys($sourceCss), array( 'state' )) ) throw new InvalidArgumentException('Form presentation visual part unknown CSS state is invalid.');
    }

    /** A visual group retains the authored common container without assigning semantic meaning. */
    private static function assertVisualGroup(mixed $group, array $partIds): void
    {
        if ( ! is_array($group) || array_diff(array_keys($group), array( 'id', 'source_selector', 'part_ids', 'source_css' )) || ! is_string($group['id'] ?? null) || ! preg_match('/^visual-group-[a-f0-9]{16}$/', $group['id']) || ! is_string($group['source_selector'] ?? null) || '' === trim($group['source_selector']) || strlen($group['source_selector']) > 2048 || ! is_array($group['part_ids'] ?? null) || ! array_is_list($group['part_ids']) || count($group['part_ids']) < 2 || count($group['part_ids']) > self::MAX_VISUAL_PARTS || count(array_unique($group['part_ids'])) !== count($group['part_ids']) || array_filter($group['part_ids'], static fn (mixed $id): bool => ! is_string($id) || ! isset($partIds[$id])) || ! is_array($group['source_css'] ?? null) || ! in_array($group['source_css']['state'] ?? null, array( 'known', 'unknown' ), true) ) throw new InvalidArgumentException('Form presentation visual group is invalid.');
        if ( 'known' === $group['source_css']['state'] ) {
            if ( array_diff(array_keys($group['source_css']), array( 'state', 'styles', 'provenance' )) || ! is_array($group['source_css']['styles'] ?? null) || array() === $group['source_css']['styles'] || ! is_array($group['source_css']['provenance'] ?? null) ) throw new InvalidArgumentException('Form presentation visual group source CSS is invalid.');
            self::assertStyles($group['source_css']['styles']); self::assertProvenance($group['source_css']['provenance'], $group['source_css']['styles'], null);
        } elseif ( array_diff(array_keys($group['source_css']), array( 'state' )) ) throw new InvalidArgumentException('Form presentation visual group unknown CSS state is invalid.');
    }

    private static function assertStyles(array $styles, array $properties = self::PROPERTIES): void
    {
        $keys = array_map(self::key(...), $properties);
        foreach ( $styles as $key => $value ) if ( ! is_string($key) || ! in_array($key, $keys, true) || ! is_string($value) || '' === trim($value) || strlen($value) > self::MAX_STYLE_VALUE_BYTES ) throw new InvalidArgumentException('Form presentation style is invalid.');
    }

    private static function assertProvenance(array $provenance, array $styles, ?array $condition, array $properties = self::PROPERTIES): void
    {
        if ( count($provenance) > self::MAX_PROVENANCE ) throw new InvalidArgumentException('Form presentation provenance exceeds its limit.');
        foreach ( $provenance as $fact ) {
            if ( is_array($fact) && array_diff(array_keys($fact), array( 'source_path', 'source_sha256', 'selector', 'selector_sha256', 'condition', 'properties' )) ) throw new InvalidArgumentException('Form presentation provenance has unknown keys.');
            if ( ! is_array($fact) || ! is_string($fact['source_path'] ?? null) || '' === ArtifactPath::safeRelativePath($fact['source_path']) || ArtifactPath::safeRelativePath($fact['source_path']) !== $fact['source_path'] || ! preg_match('/^[a-f0-9]{64}$/', $fact['source_sha256'] ?? '') || ! is_string($fact['selector'] ?? null) || '' === trim($fact['selector']) || strlen($fact['selector']) > self::MAX_PROVENANCE_SELECTOR_BYTES || (array_key_exists('selector_sha256', $fact) && ! preg_match('/^[a-f0-9]{64}$/', is_string($fact['selector_sha256']) ? $fact['selector_sha256'] : '')) || ! is_array($fact['properties'] ?? null) || array() === $fact['properties'] || array_filter($fact['properties'], static fn (mixed $property): bool => ! is_string($property) || ! in_array($property, $properties, true) || ! isset($styles[self::key($property)])) || ($condition !== null && ($fact['condition'] ?? null) !== $condition) || ($condition === null && ($fact['condition'] ?? null) !== null) ) throw new InvalidArgumentException('Form presentation provenance is invalid.');
        }
    }

    /** @return list<DOMElement> */
    private function controls(DOMElement $form): array
    {
        // One shared enumeration keeps presentation-graph indexes aligned with
        // reported controls. A raw tag walk counted aria-hidden honeypots the
        // control manifest omits, so layered author CSS on the submit button
        // landed on an unmapped index and providers declined the form. Each
        // index describes the element that paints its control.
        return null !== $this->controlElements
            ? array_map(FormControlClassifier::presentingElement(...), $this->controlElements)
            : FormControlClassifier::presentedControlElements($form, $this->additionalControls);
    }

    /** @return list<DOMElement> */
    private function presentationElements(DOMElement $form): array
    {
        $elements = $this->controls($form);
        foreach ( $this->controls($form) as $control ) {
            if (($carrier = $this->captionBox($control)) instanceof DOMElement) $elements[] = $carrier;
            if (($arrow = $this->dropdownArrowSvg($control)) instanceof DOMElement) $elements[] = $arrow;
            if (($proxy = self::choiceProxyCandidate($control)) instanceof DOMElement) { $elements[] = $proxy; foreach ($proxy->getElementsByTagName('svg') as $svg) $elements[] = $svg; if (($box = self::soleElementChild($proxy)) instanceof DOMElement) $elements[] = $box; }
            $label = FormControlLabel::element($control) ?? FormControlLabel::unlabelledChoiceCaption($control);
            if ( $label instanceof DOMElement ) $elements[] = $label;
            $excluded = array( $control );
            if ( null !== $this->requiredMarker && ($marker = ($this->requiredMarker)($control)) instanceof DOMElement ) {
                $elements[] = $marker;
                $excluded[] = $marker;
            }
            if ( $label instanceof DOMElement && ($carrier = self::soleTextCarrier($label, $excluded)) instanceof DOMElement ) $elements[] = $carrier;
            if (null !== $this->sanitizeInlineSvgMarkup) {
                $visualCount = 0;
                foreach ($control->getElementsByTagName('svg') as $svg) {
                    if (!$svg instanceof DOMElement || !SourceDom::svgHasDrawableContent($svg)) continue;
                    $elements[] = $svg;
                    if (++$visualCount >= self::MAX_VISUAL_PARTS) break;
                }
            }
        }
        return $elements;
    }

    private function labelSide(DOMElement $control, DOMElement $svg): string
    {
        // Walk descendants in document order, including text in nested wrappers.
        $nodes = (new \DOMXPath($control->ownerDocument))->query('.//node()', $control);
        foreach ( $nodes as $node ) {
            if ( $node->isSameNode($svg) ) return 'before';
            if ( $node instanceof \DOMText && '' !== trim($node->textContent) ) return 'after';
        }
        return 'before';
    }

    /** @return list<array{part: array<string,mixed>, variants: list<array<string,mixed>>, group?: array<string,mixed>, group_variants?: list<array<string,mixed>>}> */
    private function visualParts(DOMElement $control, int $index, array $rules, array $customPropertyRules): array
    {
        if ( null === $this->sanitizeInlineSvgMarkup ) return array();
        $parts = array();
        $ordinal = 0;
        foreach ( $control->getElementsByTagName('svg') as $svg ) {
            if ( ! $svg instanceof DOMElement || ! SourceDom::svgHasDrawableContent($svg) ) continue;
            // An icon the source keeps hidden inside the control (a loading
            // spinner shown only while the form submits) is not drawn there.
            if ( null !== $this->hiddenBelow($svg, $control, $rules) ) continue;
            if ( count($parts) >= self::MAX_VISUAL_PARTS ) { $this->truncated = true; $this->diagnostics[] = 'visual_part_limit'; break; }
            $selector = SourceDom::elementSelector($svg);
            if ( strlen($selector) > 2048 ) { $this->diagnostics[] = 'visual_selector_limit'; continue; }
            // The saved button leaves the page's sprite behind, so the icon has to hold its own shapes.
            $drawn = $svg->cloneNode(true);
            SourceDom::inlineSpriteUses($drawn);
            $markup = trim(($this->sanitizeInlineSvgMarkup)($drawn));
            if ( strlen($markup) > self::MAX_VISUAL_BYTES || ! SourceDom::isSafeInlineSvgMarkup($markup) ) { $this->diagnostics[] = 'unsafe_visual_part'; continue; }
            $matched = $this->matched($svg, $rules);
            $styles = $this->styles($matched['base'], $svg, null, $customPropertyRules);
            $part = array( 'id' => 'control-' . $index . '-svg-' . $ordinal++, 'index' => $index, 'kind' => 'inline_svg', 'label_side' => $this->labelSide($control, $svg), 'source_selector' => $selector, 'markup' => $markup, 'source_css' => array( 'state' => 'unknown' ) );
            $size = $this->intrinsicSize($svg);
            if ( array() !== $size ) $part['intrinsic_size'] = $size;
            if ( array() !== $styles ) $part['source_css'] = array( 'state' => 'known', 'styles' => $styles, 'provenance' => $this->provenance($matched['base'], null) );
            $variants = array();
            foreach ( $this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts ) {
                $condition = json_decode($encoded, true);
                $patch = $this->styles($facts, $svg, $condition, $customPropertyRules);
                if ( array() !== $patch ) $variants[] = array( 'index' => $index, 'role' => 'visual_part', 'part_id' => $part['id'], 'condition' => $condition, 'style_patch' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, $condition) );
            }
            $parts[] = array( 'part' => $part, 'variants' => $variants, 'element' => $svg );
        }
        $svgs = array_column($parts, 'element');
        if ( count($svgs) >= 2 && ($groupElement = $this->lowestCommonAncestor($svgs)) instanceof DOMElement ) {
            $selector = SourceDom::elementSelector($groupElement);
            if ( strlen($selector) <= 2048 ) {
                $matched = $this->matched($groupElement, $rules);
                $styles = $this->styles($matched['base'], $groupElement, null, $customPropertyRules);
                $group = array( 'id' => 'visual-group-' . substr(hash('sha256', $selector), 0, 16), 'source_selector' => $selector, 'part_ids' => array_column(array_column($parts, 'part'), 'id'), 'source_css' => array( 'state' => 'unknown' ) );
                if ( array() !== $styles ) $group['source_css'] = array( 'state' => 'known', 'styles' => $styles, 'provenance' => $this->provenance($matched['base'], null) );
                $groupVariants = array();
                foreach ( $this->effectiveConditional($matched['conditional'], $matched['base']) as $encoded => $facts ) { $condition = json_decode($encoded, true); $patch = $this->styles($facts, $groupElement, $condition, $customPropertyRules); if ( array() !== $patch ) $groupVariants[] = array( 'role' => 'visual_group', 'group_id' => $group['id'], 'condition' => $condition, 'style_patch' => $patch, 'precedence' => $this->precedence($facts), 'provenance' => $this->provenance($facts, $condition) ); }
                $parts[array_key_last($parts)]['group'] = $group;
                $parts[array_key_last($parts)]['group_variants'] = $groupVariants;
            }
        }
        foreach ( $parts as &$part ) unset($part['element']); unset($part);
        return $parts;
    }

    /** @param list<DOMElement> $elements */
    private function lowestCommonAncestor(array $elements): ?DOMElement
    {
        for ( $candidate = $elements[0]->parentNode; $candidate instanceof DOMElement; $candidate = $candidate->parentNode ) {
            foreach ( $elements as $element ) { for ( $current = $element; $current instanceof DOMElement && ! $current->isSameNode($candidate); $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null ) {} if (! $current instanceof DOMElement) continue 2; }
            return $candidate;
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<string> $paint Paint-visibility properties this element may also report.
     */
    private function matched(DOMElement $element, array $rules, bool $expandFlex = false, array $paint = array()): array
    {
        // One build asks for the same element's facts from several roles;
        // matching against one rule list is answered once per builder.
        $memoKey = spl_object_id($element) . ':' . (int) $expandFlex . ':' . implode(',', $paint);
        foreach ( $this->matchedMemo[$memoKey] ?? array() as $entry ) {
            if ( $entry['element'] === $element && $entry['rules'] === $rules ) {
                ++$this->matchedMemoHits;
                // Replay the per-call diagnostics the match recorded.
                if ( $entry['truncated'] ) $this->truncated = true;
                array_push($this->diagnostics, ...$entry['diagnostics']);
                return $entry['result'];
            }
        }
        $diagnosticsBefore = count($this->diagnostics);
        $result = $this->matchedUncached($element, $rules, $expandFlex, $paint);
        $diagnostics = array_slice($this->diagnostics, $diagnosticsBefore);
        // The entry holds its element, so the object id stays unique. Only
        // the rule limit truncates, and it always records its diagnostic.
        $this->matchedMemo[$memoKey][] = array(
            'element' => $element,
            'rules' => $rules,
            'result' => $result,
            'truncated' => in_array('rules_per_role_limit', $diagnostics, true),
            'diagnostics' => $diagnostics,
        );
        return $result;
    }

    /**
     * Whether a provider renders this control inside its own field wrapper:
     * a native input, select or textarea. Buttons become core/button and
     * hidden-native painters keep their own box, so they are not wrapped.
     */
    private static function isWrappedFieldControl(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        if ( 'select' === $tag || 'textarea' === $tag ) {
            return true;
        }
        return 'input' === $tag && ! FormControlClassifier::isNativeButton($element)
            && ! in_array(FormControlClassifier::controlType($element), array( 'image', 'hidden' ), true);
    }

    /**
     * Drop margins a parent assigns to its child slots (`.stack > *`,
     * Tailwind v4's `:where(.space-y-4 > :not(:last-child))`).
     *
     * Such a margin belongs to whatever box occupies the slot, not to the
     * control. The materialized container keeps the parent's classes, and a
     * provider puts its field wrapper in that slot, so the author stylesheet
     * already spaces the wrapper. Carrying the margin on the control too
     * added the same spacing a second time inside every field.
     *
     * @param array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>} $matched
     * @return array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>}
     */
    private static function withoutParentSlotMargins(array $matched): array
    {
        $filter = static function (array $facts): array {
            foreach ( $facts as $property => $fact ) {
                if ( str_starts_with((string) $property, 'margin') && self::isParentSlotSelector((string) ($fact['selector'] ?? '')) ) {
                    unset($facts[$property]);
                }
            }
            return $facts;
        };
        $matched['base'] = $filter($matched['base']);
        foreach ( $matched['conditional'] as $encoded => $facts ) {
            $matched['conditional'][$encoded] = $filter($facts);
        }
        return $matched;
    }

    /**
     * Whether a complex selector reaches its subject through a child
     * combinator and the subject compound names no type, class, id or
     * attribute of its own: it selects a parent's child slot, whatever fills
     * it. A single top-level `:where()`/`:is()` wrapper is looked through.
     */
    private static function isParentSlotSelector(string $selector): bool
    {
        $selector = trim($selector);
        while ( 1 === preg_match('/^:(?:where|is)\((.*)\)$/Dis', $selector, $match) ) {
            $inner = trim($match[1]);
            $tokens = CssSelectorTokenizer::tokenize($inner);
            if ( ! $tokens['supported'] ) {
                // `:is(a, b)` or unbalanced parentheses: not a single wrapper.
                return false;
            }
            $selector = $inner;
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] || array() === $tokens['combinators'] || '>' !== $tokens['combinators'][count($tokens['combinators']) - 1] ) {
            return false;
        }
        $subject = $tokens['rightmost_compound'];
        // Functional pseudo-class arguments (`:not(:last-child)`) do not name
        // the subject; only its top-level simple selectors do.
        do {
            $subject = preg_replace('/\([^()]*\)/', '', (string) $subject, -1, $count);
        } while ( $count > 0 );
        $subject = preg_replace('/^\*/', '', (string) $subject);
        return 1 !== preg_match('/[.#\[]|^[A-Za-z_\\-]|::/', (string) $subject);
    }

    private static function previousElementSibling(DOMElement $element): ?DOMElement
    {
        for ( $node = $element->previousSibling; null !== $node; $node = $node->previousSibling ) {
            if ( $node instanceof DOMElement ) return $node;
            if ( '' !== trim($node->textContent) ) return null;
        }
        return null;
    }

    /**
     * Drop block-axis margins a sibling combinator gives a control that
     * directly follows its own label (Tailwind v3's
     * `.space-y-1.5>:not([hidden])~:not([hidden])` on a label/control field
     * box). That margin spaces the control from its label. The provider
     * renders label and control inside its own field wrapper, where the source
     * rule no longer matches, and the importer neutralises a sibling-stacked
     * margin on the control as an inter-field gap, so it is carried onto the
     * label instead (see {@see carryLabelSiblingGapOntoLabel()}).
     *
     * @param array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>} $matched
     * @return array{0: array{base: array<string, array<string, mixed>>, conditional: array<string, array<string, array<string, mixed>>>}, 1: array<string, mixed>|null}
     */
    private static function withoutLabelSiblingMargins(array $matched): array
    {
        $properties = array( 'margin-top', 'margin-bottom', 'margin-block-start', 'margin-block-end' );
        $gap = null;
        foreach ( $properties as $property ) {
            $fact = $matched['base'][$property] ?? null;
            if ( ! is_array($fact) || ! self::isSiblingCombinatorSelector((string) ($fact['selector'] ?? '')) ) continue;
            unset($matched['base'][$property]);
            if ( in_array($property, array( 'margin-top', 'margin-block-start' ), true) && ( null === $gap || CssCascade::wins($fact, $gap) ) ) $gap = $fact;
        }
        if ( null === $gap ) {
            return array( $matched, null );
        }
        foreach ( $matched['conditional'] as $encoded => $facts ) {
            foreach ( $properties as $property ) {
                if ( isset($facts[$property]) && self::isSiblingCombinatorSelector((string) ($facts[$property]['selector'] ?? '')) ) unset($matched['conditional'][$encoded][$property]);
            }
        }
        return array( $matched, $gap );
    }

    /** Whether a selector reaches its subject through a sibling combinator. */
    private static function isSiblingCombinatorSelector(string $selector): bool
    {
        $selector = trim($selector);
        while ( 1 === preg_match('/^:(?:where|is)\((.*)\)$/Dis', $selector, $match) ) {
            $selector = trim($match[1]);
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        return $tokens['supported'] && array() !== $tokens['combinators'] && in_array($tokens['combinators'][count($tokens['combinators']) - 1], array( '~', '+' ), true);
    }

    /**
     * The sibling-stacking margin that spaced the control from its label
     * becomes the label's margin-block-end, which the provider field keeps
     * between its caption and its control.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fact
     * @param list<array<string, mixed>> $customPropertyRules
     */
    private function carryLabelSiblingGapOntoLabel(array &$row, DOMElement $control, array $fact, array $customPropertyRules): void
    {
        $styles = is_array($row['label']['styles'] ?? null) ? $row['label']['styles'] : array();
        if ( isset($styles['margin_block_end']) || isset($styles['margin_bottom']) ) {
            return;
        }
        $gap = $this->styles(array( 'margin-block-end' => $fact ), $control, null, $customPropertyRules, true)['margin_block_end'] ?? null;
        if ( ! is_string($gap) ) {
            return;
        }
        $styles['margin_block_end'] = $gap;
        ksort($styles);
        $provenance = is_array($row['label']['provenance'] ?? null) ? $row['label']['provenance'] : array();
        $row['label'] = array(
            'styles' => $styles,
            'provenance' => array_slice(array_merge($provenance, $this->provenance(array( 'margin-block-end' => $fact ), null)), 0, self::MAX_PROVENANCE),
        );
    }

    /**
     * An inline label alone on its line, above a block-level or full-width
     * control in a block container, is as tall as that container's line box: its parent's
     * strut, not its own smaller line-height. A provider renders the label as
     * a block, so recreate the parent strut when the output can carry it.
     * Padding is a box-height fallback, not a faithful baseline: changing
     * font size or weight can move the baseline within the line box.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     */
    private function carryInlineLabelLineBox(array &$row, DOMElement $label, DOMElement $control, array $rules, array $customRules): void
    {
        $parent = $label->parentNode;
        if ( ! $parent instanceof DOMElement || ! $control->parentNode?->isSameNode($parent) || ! self::previousElementSibling($control)?->isSameNode($label) ) {
            return;
        }
        // The label must be the parent's only inline content before the control.
        for ( $node = $parent->firstChild; null !== $node && ! $node->isSameNode($label); $node = $node->nextSibling ) {
            if ( $node instanceof DOMElement || '' !== trim($node->textContent) ) return;
        }
        $display = fn (DOMElement $element): string => CssValueInspector::comparable($this->styles(array_intersect_key($this->layoutFacts($element, $rules, null), array( 'display' => true )), $element, null, $customRules, true)['display'] ?? '');
        $labelDisplay = $display($label);
        $parentDisplay = $display($parent);
        $controlDisplay = $display($control);
        // An inline control as wide as its container never fits beside the label.
        $width = CssValueInspector::comparable($this->styles(array_intersect_key($this->layoutFacts($control, $rules, null), array( 'width' => true )), $control, null, $customRules, true)['width'] ?? '');
        $controlOwnsLine = str_starts_with($controlDisplay, 'inline') || '' === $controlDisplay
            ? '100%' === $width
            : self::isBlockLevelDisplay($controlDisplay);
        if ( ! in_array($labelDisplay, array( '', 'inline' ), true)
            || ! in_array($parentDisplay, array( 'block', 'flow-root', 'list-item' ), true) && ! ( '' === $parentDisplay && in_array(strtolower($parent->tagName), self::BLOCK_FLOW_TAGS, true) )
            || ! $controlOwnsLine ) {
            return;
        }
        $parentLine = $this->lineHeightPixels($parent, $rules, $customRules);
        $labelLine = $this->lineHeightPixels($label, $rules, $customRules);
        if ( null === $parentLine || null === $labelLine || $parentLine['px'] <= $labelLine['px'] + 0.5 ) {
            return;
        }
        $styles = is_array($row['label']['styles'] ?? null) ? $row['label']['styles'] : array();
        $blockPadding = array( 'padding', 'padding_top', 'padding_bottom', 'padding_block', 'padding_block_start', 'padding_block_end' );
        foreach ( $blockPadding as $key ) {
            // Inline vertical padding never grew the line box; a provider block
            // label would apply it, so the two boxes cannot be reconciled here.
            if ( isset($styles[$key]) && 1 !== preg_match('/^(?:0(?:\.0+)?(?:px|em|rem|%)?\s*)+$/', trim($styles[$key])) ) return;
        }
        if ( null !== $this->carryLabelStrut && self::isWrappedFieldControl($control) && null === $label->firstElementChild
            && in_array($styles['vertical_align'] ?? 'baseline', array( 'baseline', 'initial' ), true)
            && ! self::hasConditionalLabelPadding($this->matched($label, $rules)['conditional'], $blockPadding) ) {
            $fontFacts = array();
            for ( $ancestor = $parent; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
                $fontFacts += $this->styles(array_intersect_key($this->layoutFacts($ancestor, $rules, null), array( 'font-family' => true, 'font-style' => true, 'font-weight' => true )), $ancestor, null, $customRules, true);
            }
            ($this->carryLabelStrut)($row['index'], $label, $fontFacts, $parentLine['font'], $parentLine['px']);
        }
        // Consumers without the accompanying stylesheet still need the box height.
        $leading = CssLength::format(($parentLine['px'] - $labelLine['px']) / 2);
        $styles['padding_top'] = $leading;
        $styles['padding_bottom'] = $leading;
        ksort($styles);
        $fact = $parentLine['fact'];
        $provenance = is_array($row['label']['provenance'] ?? null) ? $row['label']['provenance'] : array();
        $row['label'] = array(
            'styles' => $styles,
            'provenance' => array_slice(array_merge($provenance, $this->provenance(array( 'padding-top' => $fact, 'padding-bottom' => $fact ), null)), 0, self::MAX_PROVENANCE),
        );
    }

    /**
     * The row a label precedes, when the label's control is that row's first
     * item: `<label/><div class="row"><input/><button/></div>`. A provider
     * renders the label inside the field, which moves it into the row. Only an
     * unconditional, stretching, single-axis row is reconciled.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     */
    private function rowBelowLabel(DOMElement $control, array $rules, array $customRules): ?DOMElement
    {
        $label = FormControlLabel::element($control);
        $row = $control->parentNode;
        if ( ! $label instanceof DOMElement || ! $row instanceof DOMElement || ! FormControlClassifier::isDataEntryControl($control)
            || null !== self::previousElementSibling($control) || ! self::previousElementSibling($row)?->isSameNode($label)
            || count($this->controls($row)) < 2 ) {
            return null;
        }
        $matched = $this->matched($row, $rules, true);
        $properties = array_flip(array( 'display', 'flex-direction', 'align-items', 'margin', 'margin-top', 'margin-block', 'margin-block-start' ));
        foreach ( $matched['conditional'] as $facts ) {
            if ( array_intersect_key($facts, $properties) ) return null;
        }
        $styles = $this->styles(array_intersect_key($this->layoutFacts($row, $rules, null), $properties), $row, null, $customRules, true);
        $display = CssValueInspector::comparable($styles['display'] ?? '');
        $isRow = in_array($display, array( 'grid', 'inline-grid' ), true)
            || in_array($display, array( 'flex', 'inline-flex' ), true) && in_array(CssValueInspector::comparable($styles['flex_direction'] ?? 'row'), array( 'row', 'row-reverse' ), true);
        return $isRow && in_array(CssValueInspector::comparable($styles['align_items'] ?? 'normal'), array( 'normal', 'stretch' ), true) ? $row : null;
    }

    /**
     * Give a label that moves into the row below it the row's top margin, and
     * cancel that margin above the label, so both keep their authored places.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     */
    private function carryRowMarginOntoPrecedingLabel(array &$row, DOMElement $label, DOMElement $control, array $rules, array $customRules): void
    {
        $element = $this->rowBelowLabel($control, $rules, $customRules);
        $styles = is_array($row['label']['styles'] ?? null) ? $row['label']['styles'] : array();
        if ( ! $element instanceof DOMElement || array_filter(array_keys($styles), static fn (string $key): bool => str_starts_with($key, 'margin') && 1 !== preg_match('/^0(?:px)?$/', $styles[$key])) ) {
            return;
        }
        $facts = $this->layoutFacts($element, $rules, null);
        $fact = $facts['margin-top'] ?? $facts['margin-block-start'] ?? null;
        $margin = is_array($fact) ? $this->styles(array( 'margin-block-end' => $fact ), $element, null, $customRules, true)['margin_block_end'] ?? null : null;
        $pixels = is_string($margin) ? CssLength::toPx($margin) : null;
        if ( null !== $pixels && $pixels > 0 ) {
            $styles['margin_block_start'] = CssLength::format(-$pixels);
            $styles['margin_block_end'] = CssLength::format($pixels);
            ksort($styles);
            $provenance = is_array($row['label']['provenance'] ?? null) ? $row['label']['provenance'] : array();
            $row['label'] = array(
                'styles' => $styles,
                'provenance' => array_slice(array_merge($provenance, $this->provenance(array( 'margin-block-start' => $fact, 'margin-block-end' => $fact ), null)), 0, self::MAX_PROVENANCE),
            );
        }
        $this->carryInlineLabelLineBox($row, $label, $element, $rules, $customRules);
    }

    /**
     * Items beside a control whose label moves into the row would stretch over
     * that label. One with an authored height keeps the control's line, and
     * the control keeps the height that item gave the row.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     */
    private function keepSizedItemOnControlLine(array &$row, DOMElement $control, array $rules, array $customRules): void
    {
        $element = $control->parentNode;
        if ( ! $element instanceof DOMElement ) return;
        $items = array_values(array_filter($this->controls($element), static fn (DOMElement $item): bool => $item->parentNode?->isSameNode($element) ?? false));
        $first = $items[0] ?? null;
        if ( ! $first instanceof DOMElement || null === $this->rowBelowLabel($first, $rules, $customRules) ) return;
        $styles = is_array($row['control']['styles'] ?? null) ? $row['control']['styles'] : array();
        $facts = array();
        if ( ! $control->isSameNode($first) ) {
            if ( isset($styles['align_self']) || null === ($height = $this->authoredHeight($control, $rules, $customRules)) ) return;
            $styles['align_self'] = 'end';
            $facts['align-self'] = $height['fact'];
        } elseif ( 'border-box' === ($styles['box_sizing'] ?? null) && ! isset($styles['height']) && ! isset($styles['min_height']) ) {
            foreach ( array_slice($items, 1) as $item ) {
                $height = $this->authoredHeight($item, $rules, $customRules);
                if ( null === $height || isset($styles['min_height']) && $height['px'] <= (float) $styles['min_height'] ) continue;
                $styles['min_height'] = CssLength::format($height['px']);
                $facts['min-height'] = $height['fact'];
            }
        }
        if ( array() === $facts ) return;
        ksort($styles);
        $provenance = is_array($row['control']['provenance'] ?? null) ? $row['control']['provenance'] : array();
        $row['control'] = array(
            'styles' => $styles,
            'provenance' => array_slice(array_merge($provenance, $this->provenance($facts, null)), 0, self::MAX_PROVENANCE),
        );
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $customRules
     * @return array{px: float, fact: array<string, mixed>}|null
     */
    private function authoredHeight(DOMElement $element, array $rules, array $customRules): ?array
    {
        foreach ( $this->matched($element, $rules)['conditional'] as $facts ) {
            if ( isset($facts['height']) ) return null;
        }
        $fact = $this->layoutFacts($element, $rules, null)['height'] ?? null;
        $height = is_array($fact) ? $this->styles(array( 'height' => $fact ), $element, null, $customRules, true)['height'] ?? null : null;
        $pixels = is_string($height) ? CssLength::toPx($height) : null;
        return null === $pixels || $pixels <= 0 ? null : array( 'px' => $pixels, 'fact' => $fact );
    }

    /** The stylesheet must not override padding authored at another viewport. */
    private static function hasConditionalLabelPadding(array $conditional, array $blockPadding): bool
    {
        $properties = array_fill_keys(array_map(static fn (string $key): string => str_replace('_', '-', $key), $blockPadding), true);
        foreach ( $conditional as $facts ) {
            if ( array_intersect_key($facts, $properties) ) return true;
        }
        return false;
    }

    /**
     * The used line height of an element in pixels, resolving inherited
     * unitless factors against each element's own font size. Null when it is
     * `normal` (font-metric dependent) or cannot be resolved.
     *
     * @return array{px: float, font: float, fact: array<string, mixed>}|null
     */
    private function lineHeightPixels(DOMElement $element, array $rules, array $customRules): ?array
    {
        $chain = array();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $chain[] = $node;
        }
        $font = 16.0;
        $root = 16.0;
        $factor = null;
        $px = null;
        $source = null;
        foreach ( array_reverse($chain) as $index => $node ) {
            $facts = $this->layoutFacts($node, $rules, null);
            if ( isset($facts['font']) ) return null;
            $styles = $this->styles(array_intersect_key($facts, array( 'font-size' => true, 'line-height' => true )), $node, null, $customRules, true);
            $value = $styles['font_size'] ?? '';
            $font = str_ends_with($value, '%') ? $font * (float) $value / 100 : (CssLength::FONT_SIZE_KEYWORDS[$value] ?? CssLength::toPx($value, $root, $font) ?? $font);
            if ( 0 === $index ) {
                $root = $font;
            }
            if ( ! isset($styles['line_height']) ) continue;
            $line = CssValueInspector::comparable($styles['line_height']);
            if ( in_array($line, array( 'inherit', 'unset' ), true) ) continue;
            $source = $facts['line-height'];
            if ( 1 === preg_match('/^(?:\d+\.?\d*|\.\d+)$/D', $line) ) {
                [$factor, $px] = array( (float) $line, null );
            } elseif ( 1 === preg_match('/^calc\(\s*(\d+\.?\d*|\.\d+)\s*\/\s*(\d+\.?\d*|\.\d+)\s*\)$/D', $line, $ratio) && (float) $ratio[2] > 0 ) {
                // Tailwind v4 states a type step's line height as this ratio.
                [$factor, $px] = array( (float) $ratio[1] / (float) $ratio[2], null );
            } elseif ( 1 === preg_match('/^(\d+\.?\d*|\.\d+)%$/D', $line, $percent) ) {
                [$factor, $px] = array( null, $font * (float) $percent[1] / 100 );
            } elseif ( null !== ($length = CssLength::toPx($line, $root, $font)) ) {
                [$factor, $px] = array( null, $length );
            } else {
                return null;
            }
        }
        if ( null === $source ) return null;
        $used = null !== $factor ? $factor * $font : $px;
        return null !== $used && $used > 0 ? array( 'px' => $used, 'font' => $font, 'fact' => $source ) : null;
    }

    /** Hits of the per-builder {@see matched()} memo, for regression tests. */
    public function matchedMemoHits(): int
    {
        return $this->matchedMemoHits;
    }

    /**
     * The facts whose value reads a custom property the element's own `style`
     * attribute sets. The rule alone does not carry such a value: without that
     * attribute it paints nothing, so the attribute owns the value too.
     *
     * @param array<string, array<string, mixed>> $facts
     * @return array<string, array<string, mixed>>
     */
    private static function inlineVariableFacts(array $facts, DOMElement $element): array
    {
        $inline = $element->getAttribute('style');
        $names = array_column(CssRuleAnalyzer::declarations($inline, array( '--*' )), 'name');
        $owned = array();
        foreach ( array() === $names ? array() : $facts as $property => $fact ) {
            preg_match_all('/var\(\s*(--[^\s,)]+)/i', $fact['value'], $read);
            if ( '[style]' !== $fact['selector'] && array() !== array_intersect($read[1], $names) ) {
                $owned[$property] = array( 'path' => 'inline-style', 'hash' => hash('sha256', $inline), 'selector' => '[style]' ) + $fact;
            }
        }
        return $owned;
    }

    /** @param list<array<string, mixed>> $rules */
    /** @param list<string> $paint */
    private function matchedUncached(DOMElement $element, array $rules, bool $expandFlex, array $paint = array()): array
    {
        $allowed = $expandFlex ? array_merge(self::PROPERTIES, self::ROW_ONLY_PROPERTIES) : self::PROPERTIES;
        $allowed = array_merge($allowed, $paint);
        $rules = $this->ruleCandidates->forElement($element, $rules);
        if ( $element->hasAttribute('style') ) {
            $inline = $element->getAttribute('style');
            $rules[] = array( 'inline' => true, 'selector' => '[style]', 'declarations' => CssRuleAnalyzer::declarations($inline, array_merge($allowed, self::BORDER_SIDES)), 'condition' => null, 'path' => 'inline-style', 'hash' => hash('sha256', $inline), 'order' => PHP_INT_MAX, 'specificity' => 10000 );
        }
        $base = array(); $conditional = array(); $matched = 0;
        $allowed = array_fill_keys($allowed, true);
        foreach ( $rules as $rule ) {
            $match = ! empty($rule['inline']) ? array( 'supported' => true, 'matches' => true ) : $this->matchCache->matches($element, $rule['selector'], $rule['parsed_selector']);
            if ( ! $match['supported'] ) { $this->stylesheetDiagnostics[self::UNSUPPORTED_SELECTOR . $rule['selector']] = true; continue; }
            if ( ! $match['matches'] ) continue;
            if ( $matched++ >= self::MAX_RULES_PER_ROLE ) { $this->truncated = true; $this->diagnostics[] = 'rules_per_role_limit'; break; }
            foreach ( $rule['declarations'] as $declarationOrder => $declaration ) {
                if ( ! isset($allowed[$declaration['name']]) && ! isset(self::EXPANDED_SHORTHANDS[$declaration['name']]) ) continue;
                $declarations = $expandFlex && 'flex' === $declaration['name'] ? $this->flexLonghands($declaration['value'])
                    : (in_array($declaration['name'], self::BORDER_SIDES, true) ? $this->borderSideLonghands($declaration['name'], $declaration['value']) : $this->flexFlowLonghands($declaration));
                foreach ( $declarations as $name => $value ) {
                    if ( ! isset($allowed[$name]) ) continue;
                    $important = str_contains($value, '!') && 1 === preg_match('/\s*!important\s*$/i', $value);
                    $resolved = $important ? preg_replace('/\s*!important\s*$/i', '', $value) ?? $value : $value;
                    $fact = array( 'value' => $resolved, 'path' => $rule['path'], 'hash' => $rule['hash'], 'selector' => $rule['selector'], 'order' => $rule['order'], 'declaration_order' => $declarationOrder, 'specificity' => $rule['specificity'], 'important' => $important, 'layer' => $rule['layer'] ?? null );
                    $encoded = null === $rule['condition'] ? null : json_encode($rule['condition']);
                    if ( null === $encoded ) $target =& $base; else { $conditional[$encoded] ??= array(); $target =& $conditional[$encoded]; }
                    CssCascade::apply($target, $name, $fact); unset($target);
                }
            }
        }
        $base = $this->shorthandCascade($base);
        foreach ($conditional as &$facts) $facts = $this->shorthandCascade($facts, $base);
        unset($facts);
        return array( 'base' => $base, 'conditional' => $conditional );
    }

    /** A winning shorthand resets weaker longhands on the same source element. */
    private function shorthandCascade(array $facts, array $base = array()): array
    {
        foreach (self::SHORTHAND_LONGHANDS as $shorthand => $longhands) {
            $winner = $facts[$shorthand] ?? $base[$shorthand] ?? null;
            if (!is_array($winner)) continue;
            if (isset($base[$shorthand]) && !CssCascade::wins($winner, $base[$shorthand])) $winner = $base[$shorthand];
            foreach ($longhands as $property) {
                if (!isset($facts[$property]) || !CssCascade::wins($winner, $facts[$property])) continue;
                // A same-rule longhand authored after the shorthand overrides it.
                if (CssCascade::wins($facts[$property], $winner) && ($winner['declaration_order'] ?? 0) < ($facts[$property]['declaration_order'] ?? 0)) continue;
                unset($facts[$property]);
            }
        }
        return $facts;
    }

    /**
     * One source declaration as the longhand facts the shared cascade consumes.
     * The `flex-flow` shorthand is expanded into its `flex-direction` and
     * `flex-wrap` longhands — an omitted token is its initial value, a same-rule
     * longhand authored after it still wins, and an unparseable flow (a custom
     * property, say) names its gap without discarding the rest of the graph.
     *
     * @return array<string, string>
     */
    private function flexFlowLonghands(array $declaration): array
    {
        if ( 'flex-flow' !== $declaration['name'] ) {
            return array( $declaration['name'] => $declaration['value'] );
        }
        $flow = FlexFlowParser::parse(CssValueSplitter::splitTopLevelWhitespace($declaration['value']));
        if ( null === $flow ) {
            $this->diagnostics[] = 'unsupported_flex_flow';
            return array();
        }
        return array( 'flex-direction' => $flow[0], 'flex-wrap' => $flow[1] );
    }

    /**
     * Expand `border-bottom: 1px solid red` before cascading, so an underlined
     * field keeps its line after `border: none`. An omitted part is its initial
     * value. A value that hides its parts, such as a lone `var()`, is reported.
     *
     * @return array<string, string>
     */
    private function borderSideLonghands(string $side, string $value): array
    {
        $important = 1 === preg_match('/\s*!important\s*$/i', $value) ? ' !important' : '';
        $tokens = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($value));
        $parts = array( 'width' => 'medium', 'style' => 'none', 'color' => 'currentcolor' );
        $wide = 1 === count($tokens) && in_array(strtolower($tokens[0]), array( 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true);
        if ( $wide ) {
            $parts = array_fill_keys(array_keys($parts), $tokens[0]);
        } elseif ( array() === $tokens || count($tokens) > 3 || (count($tokens) < 3 && str_contains(strtolower($value), 'var(')) ) {
            $this->diagnostics[] = 'unsupported_border_side';
            return array();
        } else {
            $named = array();
            foreach ( $tokens as $token ) {
                $part = in_array(strtolower($token), array( 'none', 'hidden', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset' ), true)
                    ? 'style'
                    : (CssValueInspector::isBorderWidthToken($token) || 1 === preg_match('/^(?:calc|min|max|clamp)\(/i', $token) ? 'width' : 'color');
                if ( isset($named[$part]) ) {
                    $this->diagnostics[] = 'unsupported_border_side';
                    return array();
                }
                $named[$part] = $token;
            }
            $parts = array_replace($parts, $named);
        }
        $longhands = array();
        foreach ( $parts as $part => $token ) {
            $longhands[$side . '-' . $part] = $token . $important;
        }
        return $longhands;
    }

    /** Expand a flex shorthand before cascading, so later longhands and !important retain their rank. */
    private function flexLonghands(string $value): array
    {
        $important = 1 === preg_match('/\s*!important\s*$/i', $value);
        $value = trim(preg_replace('/\s*!important\s*$/i', '', $value) ?? $value);
        $keywords = array('none' => array('0', '0', 'auto'), 'auto' => array('1', '1', 'auto'), 'initial' => array('0', '1', 'auto'));
        $parts = $keywords[strtolower($value)] ?? null;
        if (in_array(strtolower($value), array('inherit', 'unset', 'revert', 'revert-layer'), true)) $parts = array($value, $value, $value);
        if (null === $parts) {
            $tokens = CssValueSplitter::splitTopLevelWhitespace($value);
            $numbers = array(); $basis = null;
            foreach ($tokens as $token) {
                if (preg_match('/^(?:\d*\.)?\d+$/D', $token) && count($numbers) < 2 && null === $basis) $numbers[] = $token;
                elseif (null === $basis && (in_array(strtolower($token), array('auto', 'content', 'min-content', 'max-content', 'fit-content'), true) || preg_match('/^(?:0|(?:\d*\.)?\d+(?:%|[a-z]+)|(?:calc|min|max|clamp)\(.+\))$/iD', $token))) $basis = $token;
                else { $this->diagnostics[] = 'unsupported_flex'; return array(); }
            }
            if (!$tokens) return array();
            $parts = array($numbers[0] ?? '1', $numbers[1] ?? '1', $basis ?? '0%');
        }
        if ($important) $parts = array_map(static fn (string $part): string => $part . ' !important', $parts);
        return array_combine(array('flex-grow', 'flex-shrink', 'flex-basis'), $parts);
    }

    private function effectiveConditional(array $conditional, array $base): array
    {
        foreach ( $conditional as $condition => &$facts ) foreach ( $facts as $property => $fact ) if ( isset($base[$property]) && ! CssCascade::wins($fact, $base[$property]) ) unset($facts[$property]);
        unset($facts);
        return array_filter($conditional);
    }

    /** @param list<array<string, mixed>> $rules */
    private function styles(array $facts, DOMElement $element, ?array $condition, array $rules, bool $unconditionalBase = false): array
    {
        $result = array();
        foreach ( $facts as $property => $fact ) {
            $owner = $fact['element'] ?? $element;
            $value = $this->customProperties->resolve($fact['value'], $owner, $condition, $rules, $unconditionalBase);
            if ( null !== $this->resolveValue && str_contains($value, 'var(') ) $value = ($this->resolveValue)($element, $value);
            // A value that is empty or over the style budget cannot be carried.
            // Drop that one property and report it; the rest of the form keeps its presentation.
            if ( '' === trim($value) || strlen($value) > self::MAX_STYLE_VALUE_BYTES ) {
                $this->unrepresentable[self::declarationKey($fact, $property)] = true;
                $this->diagnostics[] = 'style_value_unrepresentable:' . $property;
                continue;
            }
            $result[self::key($property)] = $value;
        }
        ksort($result);
        return $result;
    }

    /**
     * A flex label's own `column-gap` spaces its box from its caption. The
     * shared vocabulary keeps `column-gap` row-only, so the label states it
     * through the equivalent `gap: <row-gap> <column-gap>` shorthand.
     */
    private function carryLabelColumnGap(array &$styles, array &$provenance, DOMElement $label, array $rules, array $customRules, ?array $condition = null): void
    {
        $base = $this->layoutFacts($label, $rules, $condition);
        $resolved = $this->styles($base, $label, $condition, $customRules, null === $condition);
        $column = $base['column-gap'] ?? null;
        if ( ! is_array($column) || ! in_array($resolved['display'] ?? '', array( 'flex', 'inline-flex' ), true)
            || ( isset($base['gap']) && CssCascade::wins($base['gap'], $column) ) ) {
            return;
        }
        $row = isset($base['gap']) ? (CssValueSplitter::splitTopLevelWhitespace($resolved['gap'])[0] ?? 'normal') : 'normal';
        $styles['gap'] = $row . ' ' . $resolved['column_gap'];
        $provenance = array_merge($provenance, $this->provenance(array( 'gap' => $column ), $condition));
    }

    /** Carry a horizontal flex gap across the flattened caption/marker boundary. */
    private function carryMarkerGap(array &$styles, array &$provenance, DOMElement $marker, array $rules, array $customRules, ?array $condition = null): void
    {
        $container = $marker->parentNode;
        if ( ! $container instanceof DOMElement ) {
            return;
        }
        $base = $this->layoutFacts($container, $rules, $condition);
        $containerStyles = $this->styles($base, $container, $condition, $customRules, null === $condition);
        if ( in_array($containerStyles['display'] ?? '', array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
            // The source parent blockifies this item; that outer display does
            // not describe the inline marker after the caption is flattened.
            unset($styles['display']);
            foreach ( $provenance as &$source ) {
                $source['properties'] = array_values(array_diff($source['properties'], array( 'display' )));
            }
            unset($source);
            $provenance = array_values(array_filter($provenance, static fn (array $source): bool => array() !== $source['properties']));
            if ( null !== $condition ) {
                // A variant restates the inline display its conditional facts named.
                $styles['display'] = 'inline';
            }
        }
        if ( ! $this->followsCaption($marker) || ! in_array($containerStyles['display'] ?? '', array( 'flex', 'inline-flex' ), true)
            || 'row' !== ($containerStyles['flex_direction'] ?? 'row')
        ) {
            return;
        }
        $property = isset($base['column-gap']) && (! isset($base['gap']) || CssCascade::wins($base['column-gap'], $base['gap'])) ? 'column-gap' : 'gap';
        $gap = $containerStyles[self::key($property)] ?? '';
        $parts = CssValueSplitter::splitTopLevelWhitespace($gap);
        $gap = $parts[1] ?? $parts[0] ?? '';
        if ( '' === $gap || 'normal' === $gap ) {
            return;
        }
        // Font-relative lengths must use the gap container's font, not the
        // smaller indicator's. Scale ex/ch without guessing font metrics.
        if ( 1 === preg_match('/^([0-9.]+)(em|ex|ch)$/D', $gap, $length) ) {
            $containerFont = $this->fontPixels($container, $rules, $customRules, $condition);
            $markerFont = $this->fontPixels($marker, $rules, $customRules, $condition);
            if ( 'em' === $length[2] ) {
                $gap = CssLength::format((float) $length[1] * $containerFont);
            } elseif ( $markerFont > 0 && $containerFont !== $markerFont ) {
                $ratio = rtrim(rtrim(number_format($containerFont / $markerFont, 6, '.', ''), '0'), '.');
                $gap = 'calc(' . $gap . ' * ' . $ratio . ')';
            }
        }
        $markerStyles = $this->styles($this->layoutFacts($marker, $rules, $condition), $marker, $condition, $customRules, null === $condition);
        $margin = $markerStyles['margin_left'] ?? null;
        $styles['margin_left'] = null !== $margin ? 'calc(' . $margin . ' + ' . $gap . ')' : $gap;
        $provenance = array_merge($provenance, $this->provenance(array( 'margin-left' => $base[$property] ), $condition));
    }

    /** Carry the lost form gutter onto the paired caption, not onto the field's outer slot. */
    private function carryFormPairGap(array &$styles, array &$provenance, DOMElement $label, DOMElement $control, DOMElement $form, array $rules, array $customRules, ?array $siblingMargin, ?array $condition = null, ?string $baseSpacing = null): array
    {
        $matched = $this->matched($form, $rules, true, array('row-gap'));
        $layout = array_replace($matched['base'], null === $condition ? array() : ($this->effectiveConditional($matched['conditional'], $matched['base'])[json_encode($condition)] ?? array()));
        $resolved = $this->styles(array_intersect_key($layout, array_flip(array('display', 'flex-direction', 'gap', 'row-gap'))), $form, $condition, $customRules, null === $condition);
        $property = isset($layout['row-gap']) && (! isset($layout['gap']) || CssCascade::wins($layout['row-gap'], $layout['gap'])) ? 'row-gap' : 'gap';
        $display = strtolower($resolved['display'] ?? '');
        $vertical = in_array($display, array('grid', 'inline-grid'), true)
            || (in_array($display, array('flex', 'inline-flex'), true) && 'column' === strtolower($resolved['flex_direction'] ?? ''));
        $gap = $vertical ? (CssValueSplitter::splitTopLevelWhitespace($resolved[self::key($property)] ?? '')[0] ?? '0') : '0';
        if ( in_array(strtolower($gap), array('0px', 'normal', 'initial', 'unset'), true) ) $gap = '0';
        if ( '0' === $gap && null === $baseSpacing ) return array();

        $labelFacts = array_intersect_key($this->layoutFacts($label, $rules, $condition), array_flip(array('margin', 'margin-block', 'margin-bottom', 'margin-block-end')));
        $margin = null;
        foreach ( $labelFacts as $name => $fact ) {
            if ( null !== $margin && ! CssCascade::wins($fact, $margin) ) continue;
            $value = $this->styles(array($name => $fact), $label, $condition, $customRules, null === $condition)[self::key($name)] ?? '';
            $part = match ($name) {
                'margin' => CssValueInspector::expandBoxShorthand($value)[2] ?? '',
                'margin-block' => array_slice(CssValueSplitter::splitTopLevelWhitespace($value), -1)[0] ?? '',
                default => $value,
            };
            if ( '' !== $part ) $margin = array('value' => $part) + $fact;
        }
        $parts = array($gap, $margin['value'] ?? '0');
        if ( null !== $siblingMargin ) {
            $parts[] = $this->styles(array('margin-block-end' => $siblingMargin), $control, $condition, $customRules, null === $condition)['margin_block_end'] ?? '0';
        }
        $parts = array_values(array_filter($parts, static fn (string $part): bool => ! in_array(strtolower($part), array('0', '0px', 'auto', 'initial', 'unset'), true)));
        $spacing = count($parts) > 1 ? 'calc(' . implode(' + ', $parts) . ')' : ($parts[0] ?? '0');
        if ( strlen($spacing) > self::MAX_STYLE_VALUE_BYTES
            || ($spacing === $baseSpacing && array() === array_intersect_key($styles, array('margin' => true, 'margin_block' => true, 'margin_bottom' => true, 'margin_block_end' => true))) ) return array();
        unset($styles['margin_bottom']);
        foreach ( $provenance as &$fact ) {
            $fact['properties'] = array_values(array_unique(array_map(static fn (string $name): string => 'margin-bottom' === $name ? 'margin-block-end' : $name, $fact['properties'])));
        }
        unset($fact);
        $styles['margin_block_end'] = $spacing;
        ksort($styles);
        $source = $layout[$property] ?? $margin;
        if ( null === $source ) return array();
        $carried = array('margin-block-end' => $source);
        $provenance = array_slice(array_merge($provenance, $this->provenance($carried, $condition)), 0, self::MAX_PROVENANCE);
        return $this->precedence($carried);
    }

    /** A bare caption text node is an anonymous flex item, so the gap still separates it from the marker. */
    private function followsCaption(DOMElement $marker): bool
    {
        for ( $node = $marker->previousSibling; null !== $node; $node = $node->previousSibling ) {
            if ( $node instanceof DOMElement || '' !== trim($node->textContent) ) {
                return true;
            }
        }
        return false;
    }

    /** Effective layout facts in the same condition as the carried gap. */
    private function layoutFacts(DOMElement $element, array $rules, ?array $condition): array
    {
        $matched = $this->matched($element, $rules, true);
        $conditional = $this->effectiveConditional($matched['conditional'], $matched['base']);
        return array_merge($matched['base'], null === $condition ? array() : ($conditional[json_encode($condition)] ?? array()));
    }

    /** Resolve inherited font sizes against their own parent, not the marker. */
    private function fontPixels(DOMElement $element, array $rules, array $customRules, ?array $condition = null): float
    {
        $chain = array();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $chain[] = $node;
        }
        $font = 16.0;
        $root = 16.0;
        foreach ( array_reverse($chain) as $index => $node ) {
            $facts = $this->layoutFacts($node, $rules, $condition);
            $styles = $this->styles(array_intersect_key($facts, array( 'font-size' => true )), $node, $condition, $customRules, null === $condition);
            $value = $styles['font_size'] ?? '';
            $font = str_ends_with($value, '%') ? $font * (float) $value / 100 : (CssLength::FONT_SIZE_KEYWORDS[$value] ?? CssLength::toPx($value, $root, $font) ?? $font);
            if ( 0 === $index ) {
                $root = $font;
            }
        }
        return $font;
    }

    private static function declarationKey(array $fact, string $property): string { return $fact['path'] . "\n" . $fact['selector'] . "\n" . $property; }

    /**
     * A provenance fact names its source selector. A selector over the bound is
     * recorded as a prefix cut at a token boundary plus the full selector's
     * sha256, so the fact stays attributable to the exact source rule while the
     * style it evidences is kept.
     *
     * @return array{selector: string, selector_sha256?: string}
     */
    private function provenanceSelector(string $selector): array
    {
        if ( strlen($selector) <= self::MAX_PROVENANCE_SELECTOR_BYTES ) return array( 'selector' => $selector );
        $this->diagnostics[] = 'provenance_selector_limit';
        $cut = mb_strcut($selector, 0, self::MAX_PROVENANCE_SELECTOR_BYTES, 'UTF-8');
        $boundary = max((int) strrpos($cut, ','), (int) strrpos($cut, ' '));
        $prefix = rtrim(substr($cut, 0, $boundary));
        return array( 'selector' => '' !== $prefix ? $prefix : $cut, 'selector_sha256' => hash('sha256', $selector) );
    }
    private static function key(string $property): string { return str_replace('-', '_', $property); }
    /** @return array<string, int> */
    private function intrinsicSize(DOMElement $svg): array { $width = $this->dimension(SourceDom::attr($svg, 'width')); $height = $this->dimension(SourceDom::attr($svg, 'height')); return null !== $width && null !== $height ? array( 'width' => $width, 'height' => $height ) : array(); }
    private function dimension(string $value): ?int { return 1 === preg_match('/^[1-9][0-9]{0,3}$/D', trim($value)) && (int) $value <= self::MAX_VISUAL_DIMENSION ? (int) $value : null; }
    private static function validDimension(mixed $value): bool { return is_int($value) && $value > 0 && $value <= self::MAX_VISUAL_DIMENSION; }
    private function precedence(array $facts): array { $result = array(); foreach ( $facts as $property => $fact ) if ( ! isset($this->unrepresentable[self::declarationKey($fact, $property)]) ) $result[$property] = array( 'source_order' => $fact['order'], 'specificity' => $fact['specificity'], 'important' => $fact['important'] ); ksort($result); return $result; }
    private function provenance(array $facts, ?array $condition): array { $grouped = array(); foreach ( $facts as $property => $fact ) { if ( isset($this->unrepresentable[self::declarationKey($fact, $property)]) ) continue; $key = $fact['path'] . "\n" . $fact['selector']; $grouped[$key] ??= array( 'source_path' => $fact['path'], 'source_sha256' => $fact['hash'] ) + $this->provenanceSelector($fact['selector']) + array( 'condition' => $condition, 'properties' => array() ); $grouped[$key]['properties'][] = $property; } foreach ( $grouped as &$item ) sort($item['properties'], SORT_STRING); unset($item); if ( count($grouped) > self::MAX_PROVENANCE ) { $this->truncated = true; $this->diagnostics[] = 'provenance_limit'; } return array_slice(array_values($grouped), 0, self::MAX_PROVENANCE); }

    private static function validCondition(array $condition, int $depth = 0): bool
    {
        if ( $depth > self::MAX_CONDITION_DEPTH ) return false;
        if ( 'all' === ($condition['kind'] ?? null) ) return is_array($condition['conditions'] ?? null) && array() !== $condition['conditions'] && count($condition['conditions']) <= self::MAX_CONDITION_DEPTH && array_reduce($condition['conditions'], static fn (bool $ok, mixed $item): bool => $ok && is_array($item) && self::validCondition($item, $depth + 1), true);
        return in_array($condition['kind'] ?? null, array( 'media', 'container', 'supports' ), true) && is_string($condition['query'] ?? null) && '' !== trim($condition['query']) && strlen($condition['query']) <= 1024;
    }
}
