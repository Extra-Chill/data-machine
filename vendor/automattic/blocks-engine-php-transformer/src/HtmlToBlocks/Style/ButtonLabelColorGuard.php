<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lets a block's colour controls reach button and link labels the source painted separately.
 *
 * core/button saves its text colour on the link. A source that colours the
 * label inside the link keeps that rule on the label, which would hide every
 * colour chosen on the block. The label's resting colour therefore applies
 * only while the link has no colour of its own; with one, the label inherits
 * it. Moving the colour onto the link instead would repaint everything there
 * that reads `currentColor`, such as an icon the source left in another colour.
 *
 * The condition sits in `:where()`, so specificity is unchanged, and the
 * imported link carries no colour when its label owns one
 * ({@see SourceBlockAttributeProjector}), so the import renders as before. The
 * editor sets a resting colour, so interaction rules keep theirs. An unowned
 * button label also follows a containing block's text colour. The link must
 * inherit in that case, too: core gives button links their own theme colour.
 *
 * A control lowered to core groups has no colour setting that publishes, so
 * the text colour of a block around it colours its label. There the rule is
 * restated as `inherit` right after itself: leaving it out would let the
 * theme's link colour paint a control published as an `<a>`.
 *
 * The same cascade issue affects loose text links: a retained RichText span
 * can have a resting rule even though its synthetic paragraph has the native
 * text and link colour controls. Guard only the rule, not an inline colour
 * that the span already owns.
 */
final class ButtonLabelColorGuard
{
    /**
     * A form's native button becomes a core/button once a form provider renders
     * it. An accordion's toggle is a button too, but never a core/button.
     */
    private const LINK = '//*[self::button[not(contains(concat(" ", normalize-space(@class), " "), " wp-block-accordion-heading__toggle "))] or ' . self::BLOCK_LINK . ']';

    private const GUARD = ':where(:not(.wp-block-button__link.has-text-color *))';

    /** On a core/button whose label paints its own colour. */
    public const GROUP_COLOR_CLASS = 'blocks-engine-button-label-color';

    private const GROUP_GUARD = ':where(:not(.wp-block-button__link:is(.has-text-color,.has-text-color *) *))';

    private const MARKER_GROUP_GUARD = ':where(:not(.has-text-color *))';

    private const LOOSE_LINK = '//p[contains(concat(" ", normalize-space(@class), " "), " ' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ' ")]';

    private const LINK_RUN = '/a//span[contains(concat(" ", normalize-space(@class), " "), " blocks-engine-role-richtext ") and normalize-space(.) != ""]';

    private const LINK_RUN_GUARD = ':where(:not(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ':is(.has-text-color,.has-link-color)>a span.blocks-engine-role-richtext))';

    private const BLOCK_LINK = 'contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")';

    /** On the outer group of a control lowered to core groups. */
    public const LOWERED_CONTROL_CLASS = 'blocks-engine-lowered-control';

    private const INSIDE_COLORED_BLOCK = ':where([class~="has-text-color"] :is(.' . self::LOWERED_CONTROL_CLASS . ',.' . self::LOWERED_CONTROL_CLASS . ' *))';

    private const LOWERED = '//*[contains(concat(" ", normalize-space(@class), " "), " ' . self::LOWERED_CONTROL_CLASS . ' ")]/descendant-or-self::*[normalize-space(.) != ""]';

    /**
     * @param list<DOMElement> $labels Emitted elements with text inside a button link.
     * @param list<DOMElement> $owned  Those whose link already has a text colour.
     * @param list<DOMElement> $lowered Emitted elements with text in a lowered control, itself included.
     * @param list<DOMElement> $loweredOwned Those already inside a block with a text colour.
     * @param list<DOMElement> $groupSpared Labels without the inheritance bridge or already inside a coloured block.
     * @param list<DOMElement> $linkRuns RichText spans within a loose link's paragraph.
     * @param list<DOMElement> $ownedLinkRuns Spans whose paragraph already has a colour control set.
     */
    private function __construct(
        private readonly array $labels,
        private readonly array $owned,
        private readonly array $lowered,
        private readonly array $loweredOwned,
        private readonly array $groupSpared,
        private readonly array $linkRuns,
        private readonly array $ownedLinkRuns
    )
    {
    }

    /** `$css` with the resting colours of the button and link labels in `$document` guarded. */
    public static function stylesheet(string $css, DOMDocument $document): string
    {
        if ( false === stripos($css, 'color') ) {
            return $css;
        }
        $guard = self::forDocument($document);
        if ( null === $guard ) {
            return $css;
        }
        return ( new CssStylesheetTransformer() )->transformStyleRules($css, static fn (string $prelude, string $body): string => $guard->rule($prelude, $body));
    }

    /** The labels are read once per emitted document; every stylesheet of a page shares it. */
    private static function forDocument(DOMDocument $document): ?self
    {
        /** @var \WeakReference<DOMDocument>|null $read */
        static $read = null;
        /** @var self|null $guard */
        static $guard = null;
        if ( null === $read || $read->get() !== $document ) {
            $guard = self::read($document);
            $read = \WeakReference::create($document);
        }

        return $guard;
    }

    private static function read(DOMDocument $document): ?self
    {
        $xpath = new DOMXPath($document);
        $labels = self::elements($xpath, self::LINK . '//*[normalize-space(.) != ""]');
        $lowered = self::elements($xpath, self::LOWERED);
        $linkRuns = self::elements($xpath, self::LOOSE_LINK . self::LINK_RUN);
        if ( array() === $labels && array() === $lowered && array() === $linkRuns ) {
            return null;
        }
        $colored = 'contains(concat(" ", normalize-space(@class), " "), " has-text-color ")';
        $bridge = 'parent::*[contains(concat(" ", normalize-space(@class), " "), " ' . self::GROUP_COLOR_CLASS . ' ")]';
        return new self(
            $labels,
            self::elements($xpath, self::LINK . '[' . $colored . ']//*[normalize-space(.) != ""]'),
            $lowered,
            array() === $lowered ? array() : self::elements($xpath, self::LOWERED . '[ancestor::*[' . $colored . ']]'),
            self::elements($xpath, self::LINK . '[not(' . self::BLOCK_LINK . ' and ' . $bridge . ')]//*[normalize-space(.) != ""]'
                . ' | ' . self::LINK . '//*[normalize-space(.) != "" and ancestor::*[' . $colored . ']]'),
            $linkRuns,
            array() === $linkRuns ? array() : self::elements($xpath, self::LOOSE_LINK . '[' . $colored
                . ' or contains(concat(" ", normalize-space(@class), " "), " has-link-color ")]' . self::LINK_RUN)
        );
    }

    /** @return list<DOMElement> */
    private static function elements(DOMXPath $xpath, string $query): array
    {
        $elements = array();
        foreach ( $xpath->query($query) ?: array() as $element ) {
            if ( $element instanceof DOMElement ) $elements[] = $element;
        }
        return $elements;
    }

    private function rule(string $prelude, string $body): string
    {
        $whole = $prelude . '{' . $body . '}';
        if ( str_contains($body, '{') || false === stripos($body, 'color') ) {
            return $whole;
        }
        $kept = array();
        $colors = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( 'color' === $name ) {
                $colors[] = $name . ':' . $value;
            } else {
                $kept[] = $name . ':' . $value;
            }
        }
        $arms = array() === $colors ? null : CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms ) {
            return $whole;
        }
        $inheriting = array_values(array_filter(array_map($this->inheritingArm(...), $arms)));
        $important = array() !== array_filter($colors, CssValueInspector::isImportant(...)) ? '!important' : '';
        $inherit = array() === $inheriting ? '' : implode(',', $inheriting) . '{color:inherit' . $important . '}';
        $guarded = array_map($this->guardedArm(...), $arms);
        if ( $guarded === $arms ) {
            return $whole . $inherit;
        }
        return ( array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}' )
            . implode(',', $guarded) . '{' . implode(';', $colors) . '}' . $inherit;
    }

    /** The arm yielding to the link or group colour, or unchanged when it paints no label at rest. */
    private function guardedArm(string $arm): string
    {
        $parsed = $this->restingSelector($arm, $this->linkRuns ?: $this->labels);
        if ( null === $parsed ) {
            return $arm;
        }
        // Imported colours under these rules lost to them and still must.
        if ( self::paintsOnly($parsed, $this->linkRuns, $this->ownedLinkRuns) ) {
            $arm = self::qualified($arm, self::LINK_RUN_GUARD);
        }
        if ( ! self::paintsOnly($parsed, $this->labels, $this->owned) ) {
            return $arm;
        }
        $condition = self::GUARD;
        if ( array() === $this->groupSpared || array() === CssSelectorMatcher::filterMatching($this->groupSpared, $parsed) ) {
            // Marker subjects identify the converted label already; repeating its
            // button ancestry on every marker arm just inflates the sheet.
            $marker = CssSelectorListCompactor::RICHTEXT_CARRIER;
            $subject = CssSelectorTokenizer::tokenize($arm)['rightmost_compound'];
            $condition = preg_match('/^:where\(' . $marker . '(?:,' . $marker . ')*\)/', $subject)
                ? self::MARKER_GROUP_GUARD : self::GROUP_GUARD;
        }
        return self::qualified($arm, $condition);
    }

    /** The arm for a lowered control inside a block with a text colour, or null when it paints none at rest. */
    private function inheritingArm(string $arm): ?string
    {
        // So does an imported colour of a block around the control.
        $parsed = $this->restingSelector($arm, $this->lowered);
        return null !== $parsed && self::paintsOnly($parsed, $this->lowered, $this->loweredOwned) ? self::qualified($arm, self::INSIDE_COLORED_BLOCK) : null;
    }

    /**
     * @param list<DOMElement> $subjects
     * @return array<string, mixed>|null
     */
    private function restingSelector(string $arm, array $subjects): ?array
    {
        if ( array() === $subjects ) {
            return null;
        }
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&')
            || 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked|disabled)(?![\w-])/i', $arm) ) {
            return null;
        }
        // This pass sees page-local projected selectors. Don't retain new parses
        // of them in the shared cache across route compiles.
        $parsed = CssSelectorMatcher::parse($arm, false);
        return $parsed['supported'] ? $parsed : null;
    }

    /**
     * @param array<string, mixed> $parsed A resting selector.
     * @param list<DOMElement> $subjects
     * @param list<DOMElement> $owned
     */
    private static function paintsOnly(array $parsed, array $subjects, array $owned): bool
    {
        return array() !== CssSelectorMatcher::filterMatching($subjects, $parsed)
            && ( array() === $owned || array() === CssSelectorMatcher::filterMatching($owned, $parsed) );
    }

    /** `$condition` added to the arm's subject. */
    private static function qualified(string $arm, string $condition): string
    {
        $spans = CssSelectorTokenizer::tokenize($arm)['compound_spans'];
        $end = $spans[count($spans) - 1]['end'];
        return substr($arm, 0, $end) . $condition . substr($arm, $end);
    }
}
