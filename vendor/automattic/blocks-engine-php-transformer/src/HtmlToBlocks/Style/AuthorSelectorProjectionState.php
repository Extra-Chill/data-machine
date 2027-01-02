<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Closure;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** Per-transform source identities projected from author CSS selectors. */
final class AuthorSelectorProjectionState
{
    /** Roles a source element plays in the core/navigation block that replaces it. */
    public const NAVIGATION_ANCHOR = 'anchor';
    public const NAVIGATION_ITEM = 'item';
    public const NAVIGATION_LIST_HOST = 'list-host';

    /**
     * Marks a core/navigation that stands in for a source menu and for the
     * equivalent copy the source shows at other widths. The kept copy's
     * width-gated hides belong to the copy it absorbed, not to this block.
     */
    public const MERGED_DEVICE_NAVIGATION_CLASS = 'blocks-engine-merged-device-navigation';

    private ?AuthorStyleAnalysis $authorStyles = null;

    /** @var array<string, string> */
    private array $tagMarkers = array();

    /** @var array<string, string> */
    private array $controlMarkers = array();

    /**
     * Marker carriers that received subject classes, by role kind (`control`,
     * `semantic`, `richtext`) and marker: the source tag and class tokens the subject
     * classes state, or null when the source element could not be resolved.
     *
     * @var array<string, array<string, array{tag: string, classes: array<string, true>}|null>>
     */
    private array $subjectCarriers = array();

    /**
     * Markers some carrier block was emitted for without subject classes
     * (see routesOutsideRoleArms()). A marker in both maps may sit on blocks
     * with and without them, so its own arm stays.
     *
     * @var array<string, array<string, true>>
     */
    private array $withheldSubjectCarriers = array();

    /**
     * RichText markers whose every carrier in the emitted block markup was
     * seen with its role and subject classes (see confirmRichTextCarriers()).
     * RichText carriers are also emitted by paths that never ask for those
     * classes (a format span keeping its data attribute, a block attribute a
     * render callback restates), so only a marker confirmed here counts as
     * covered by a subject arm.
     *
     * @var array<string, true>
     */
    private array $confirmedRichTextCarriers = array();

    /** @var array<string, true> */
    private array $buttonPresentationPaths = array();

    /** @var array<string, true> Source paths whose stylesheet background a core/cover consumed. */
    private array $consumedCoverBackgroundPaths = array();

    /** @var array<string, string> Source link paths whose colour, keyed to the declared value, a container block owns. */
    private array $containerOwnedLinkColors = array();

    /** @var array<string, true> Source paths of card links whose destination moved onto the card's text. */
    private array $stretchedLinkCards = array();

    /** @var array<string, true> Source `<details>` core/accordion renders as an item. */
    private array $accordionItemPaths = array();

    /** @var list<array{control: DOMElement, states: list<array<string, string>>}> */
    private array $stateColorOwners = array();

    /** @var array<string, string> Compiled resting arm => original selector ({@see RuleMatchSelectorCompilation}). */
    private array $compiledSelectorSources = array();

    /** @var array<string, true> */
    private array $buttonLabelPaths = array();

    /** @var array<string, true> */
    private array $controlPaths = array();

    /**
     * Node paths of menu toggles the transformer drops in favour of Core's
     * native overlay control, and of everything inside them. These never reach
     * the output, so a type selector whose only subjects sit here has nothing
     * to address but the chrome Core renders in their place.
     *
     * @var array<string, true>
     */
    private array $supersededControlPaths = array();

    /** @var array<string, string> */
    private array $semanticMarkers = array();

    /** @var array<string, string> */
    private array $attributeMarkers = array();

    /** @var array<string, array<string, string>> Path => selector => marker its id-carrying matches share. */
    private array $idSubjectMarkers = array();
    /** @var array<string, true> Paths an attribute-ancestry rule binds by their own id. */
    private array $idBoundPaths = array();
    /** @var array<string, true> Source ids an emitted block left to the runtime block that prints them. */
    private array $releasedIds = array();

    /** @var array<string, array<string, string>> */
    private array $stableAttributeMarkers = array();

    /**
     * Per path, whether each stable attribute marker was placed only because an
     * ancestor compound of its selector tests an attribute.
     *
     * @var array<string, array<string, bool>>
     */
    private array $ancestorContextAttributeIdentities = array();

    /** @var array<string, list<string>> */
    private array $runtimeAttributeSelectorMarkers = array();

    /** @var array<string, true> Author selectors kept live because a source script owns their data state. */
    private array $runtimeOwnedSelectors = array();

    /** @var array<string, string> */
    private array $attributeNegationMarkers = array();

    /** @var array<string, list<string>> */
    private array $attributeStateMarkers = array();

    /** @var array<string, array<string, string>> Author selector => dropped attribute condition text => state class. */
    private array $attributeStateProjectionConditions = array();

    private int $nonemptyAttributeStateProjections = 0;

    /** @var array<string, list<string>> Source path => class-only dropped-attribute state markers. */
    private array $attributeStateProjectionMarkers = array();

    /** @var array<string, array<string, true>> Holder key => visited source paths. */
    private array $attributeStateProjectionVisits = array();

    /** @var array<string, true> Holder keys with at least one marked holder. */
    private array $attributeStateProjectionHolders = array();

    /** @var array<string, array<string, true>> Hosts that keep the tested attribute, by holder key and path. */
    private array $attributeStateProjectionCarriers = array();

    /** @var array<string, true> Holder keys whose attribute some host drops. */
    private array $droppedAttributeStateProjections = array();

    /** @var array<string, string> Attribute name each state class stands for. */
    private array $attributeStateProjectionNames = array();

    /** @var array<string, true> State classes a selector's class form uses beside another. */
    private array $pairedAttributeStateProjectionMarkers = array();

    /** @var array<string, bool> */
    private array $scriptWrittenAttributes = array();

    /** @var array<string, string> */
    private array $rootChildMarkers = array();

    /** @var array<string, string> */
    private array $mediaTextImageMarkers = array();

    /** @var array<string, string> */
    private array $imageWrapperMarkers = array();

    /** @var array<string, string> Source image path => semantic marker of the ancestor its figure stands in for. */
    private array $unwrappedImageCarriers = array();

    /** @var array<string, string> */
    private array $imageLinkMarkers = array();

    /**
     * Source image path => the core/image figure that now carries its class
     * list and id. core/image saves both on the <figure>, never on the <img>,
     * so an author subject that names the image by class or id has to follow
     * them there.
     *
     * @var array<string, array{classes: list<string>, anchor: string, linked: bool, leafMarker: string}>
     */
    private array $imageFigures = array();

    /** @var array<string, string> */
    private array $tableMarkers = array();

    /** @var array<int, bool> */
    private array $tableRepresentability = array();

    /** @var array<int, array<int, string>> */
    private array $tableDescendantPaths = array();

    /** @var array<string, string> */
    private array $richTextMarkers = array();

    /** @var array<string, true> */
    private array $inlineLayoutCarrierPaths = array();

    /** @var array<string, true> Source boxes retained verbatim by a layout shell. */
    private array $retainedSourcePaths = array();

    /**
     * Source elements core/navigation renders as something other than
     * themselves, by role:
     *
     * - NAVIGATION_ANCHOR: a direct anchor core re-parents into a list item of
     *   its own, so its position among its source siblings belongs to that item.
     * - NAVIGATION_ITEM: a source `<li>` core renders as `<li class="wp-block-navigation-item">`,
     *   without the source-type marker; the flag records whether its rendered
     *   siblings are exactly its source list's items.
     * - NAVIGATION_LIST_HOST: a source `<ul>`/`<ol>` that is itself the element
     *   the navigation block stands in for. Its flag is false when projection
     *   moves the list inside a control-owned native overlay instead.
     *
     * @var array<string, array<string, bool>>
     */
    private array $navigationSourcePaths = array();

    /** @var array<string, true> */
    private array $inlineFlowNavigationLists = array();

    public function markInlineFlowNavigationList(string $path): void
    {
        $this->inlineFlowNavigationLists[$path] = true;
    }

    public function isInlineFlowNavigationList(string $path): bool
    {
        return isset($this->inlineFlowNavigationLists[$path]);
    }

    /** @var array<string, true> Source menus whose navigation absorbed an equivalent device copy. */
    private array $mergedDeviceNavigationPaths = array();

    /** @var array<string, string> Source subject path => its exact native CSS target. */
    private array $navigationSubjects = array();

    private array $navigationListBoxSubjects = array();

    /** @var array<string, string> Source list path => native display of the list when shown. */
    private array $navigationListShownDisplays = array();

    /** Source list box properties that the native root renders after the list becomes display:contents. */
    public const NAVIGATION_LIST_BOX_PROPERTIES = array('width', 'min-width', 'max-width', 'box-sizing', 'border', 'border-width', 'border-style', 'border-color', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius', 'background', 'background-color', 'background-image', 'background-position', 'background-size', 'background-repeat', 'background-origin', 'background-clip', 'background-attachment', 'display', 'flex-direction', 'flex-wrap', 'flex-flow', 'justify-content', 'align-items', 'align-content', 'gap', 'row-gap', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-block-start', 'margin-block-end', 'margin-inline', 'margin-inline-start', 'margin-inline-end', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-block-start', 'padding-block-end', 'padding-inline', 'padding-inline-start', 'padding-inline-end', 'overflow', 'overflow-x', 'overflow-y', 'columns', 'column-count', 'column-width', 'column-gap', 'column-fill', 'column-rule', 'column-rule-color', 'column-rule-style', 'column-rule-width');

    /**
     * Target class for the native root that renders source list `$path`'s box.
     * A dedicated marker kind, so the root receives only the list's box rules
     * and never becomes a semantic carrier of the list or its landmark.
     * `$shownDisplay` is the root's display wherever the source shows the list.
     * `$marker` names the list as every route shows it.
     */
    public function installNavigationListBoxSubject(string $path, string $shownDisplay, string $marker): string
    {
        $this->navigationListBoxSubjects[$path] = ':where(nav.wp-block-navigation.' . $marker . ')';
        $this->navigationListShownDisplays[$path] = $shownDisplay;

        return $marker;
    }

    /** Excludes a root whose items sit in Core's overlay, which lays out its own container. */
    public const WITHOUT_OVERLAY = ':not(.blocks-engine-native-responsive-navigation)';

    /** @var array<string, true> Source lists that stack their items at some widths and lay them in a row at others. */
    private array $stackingNavigationLists = array();

    public function markNavigationListStacks(string $path): void
    {
        $this->stackingNavigationLists[$path] = true;
    }

    public function navigationListStacks(string $path): bool
    {
        return isset($this->stackingNavigationLists[$path]);
    }

    /** @var array<string, true> Source lists whose native root also renders the box of the nav around them. */
    private array $listsMergedWithParent = array();

    public function markNavigationListMergedWithParent(string $path): void
    {
        $this->listsMergedWithParent[$path] = true;
    }

    public function isNavigationListMergedWithParent(string $path): bool
    {
        return isset($this->listsMergedWithParent[$path]);
    }

    /** @var array<string, true> Source items whose native item renders Core's submenu toggle in their row. */
    private array $navigationToggleRowItems = array();

    /** Record a source item whose disclosure glyph Core's toggle replaces beside its content. */
    public function markNavigationToggleRowItem(string $path): void
    {
        $this->navigationToggleRowItems[$path] = true;
    }

    public function isNavigationToggleRowItem(string $path): bool
    {
        return isset($this->navigationToggleRowItems[$path]);
    }

    public function navigationListShownDisplay(string $path): string
    {
        return $this->navigationListShownDisplays[$path] ?? 'flex';
    }

    public function navigationListBoxSubject(string $path): string
    {
        return $this->navigationListBoxSubjects[$path] ?? '';
    }

    /** @var array<string, array{selector:string, pseudo_element:string, author_precedence:bool, universal_reached:bool}> Native inner elements replacing source subjects. */
    private array $innerSubjects = array();

    /**
     * Markers whose carrier is itself an inner subject with author precedence
     * (a linked image's link). Every rule matching its source projects onto it
     * through that arm, above the rule's source specificity.
     *
     * @var array<string, true>
     */
    private array $selfAddressedInnerSubjects = array();

    public function hasSelfAddressedInnerSubjects(): bool
    {
        return array() !== $this->selfAddressedInnerSubjects;
    }

    /**
     * A source element whose presentation a native block renders on one of
     * its inner parts (optionally a pseudo-element of it). Author precedence
     * requests the shared native-subject baseline above Core defaults; every
     * source rule still carries its original specificity above that baseline.
     * A part saved as a plain element under the source subject's ancestors is
     * already reached by a rule whose subject is any element (`*`, `.x > *`);
     * it is universally reached and needs no arm of its own for such rules.
     */
    public function installInnerSubject(string $path, string $selector, string $pseudoElement = '', bool $authorPrecedence = false, bool $universalReached = false): void
    {
        $this->innerSubjects[$path] = array( 'selector' => $selector, 'pseudo_element' => $pseudoElement, 'author_precedence' => $authorPrecedence, 'universal_reached' => $universalReached );
        if ( $authorPrecedence && '' === $pseudoElement && 1 === preg_match('/^:where\(\.([\w-]+)\)$/', $selector, $marker) ) {
            $this->selfAddressedInnerSubjects[$marker[1]] = true;
        }
    }

    /** @var array<string, true> Sources whose own block is emitted beside the inner part they style. */
    private array $loweredInnerSubjects = array();

    /** The source at `$path` styles an inner part of one block and is also lowered to a block of its own. */
    public function keepLoweredInnerSubject(string $path): void
    {
        $this->loweredInnerSubjects[$path] = true;
    }

    public function isLoweredInnerSubject(string $path): bool
    {
        return isset($this->loweredInnerSubjects[$path]);
    }

    private bool $rendersLoginForm = false;

    /** Rules for other source controls must stay off the login form WordPress prints. */
    public function guardRenderedLoginForm(): void
    {
        $this->rendersLoginForm = true;
    }

    public function rendersLoginForm(): bool
    {
        return $this->rendersLoginForm;
    }

    /** @var array<string, true> Inner parts that are text links, which the block's or an ancestor's link colour control reaches. */
    private array $innerTextLinks = array();

    /** Whether the rule being projected declares nothing but a resting colour. */
    private bool $projectsRestingColor = false;

    /** {@see installInnerSubject()} for a text link the block renders afresh. */
    public function installInnerTextLink(string $path, string $selector): void
    {
        $this->installInnerSubject($path, $selector);
        $this->innerTextLinks[$path] = true;
    }

    public function isInnerTextLink(string $path): bool
    {
        return isset($this->innerTextLinks[$path]);
    }

    /** @var array<string, true> Inner parts that hold text, which the block's or an ancestor's text colour control reaches. */
    private array $innerTexts = array();

    /** {@see installInnerSubject()} for a part whose text the block renders afresh. */
    public function installInnerText(string $path, string $selector): void
    {
        $this->installInnerSubject($path, $selector);
        $this->innerTexts[$path] = true;
    }

    /** Whether the part at `$path` takes its resting colour from a colour control of the block around it. */
    public function isInnerColorSubject(string $path): bool
    {
        return isset($this->innerTextLinks[$path]) || isset($this->innerTexts[$path]);
    }

    /** Whether the rule being projected has different arms for the document's inner text and text links than another rule. */
    public function sparesInnerLinkColors(): bool
    {
        return $this->projectsRestingColor && ( array() !== $this->innerTextLinks || array() !== $this->innerTexts );
    }

    /** Whether the arm for the inner part at `$path` gives way to a block's own text colour. */
    public function sparesInnerTextColor(string $path): bool
    {
        return $this->projectsRestingColor && isset($this->innerTexts[$path]);
    }

    /** Whether the arm for the inner part at `$path` gives way to a block's own link colour. */
    public function sparesInnerLinkColor(string $path): bool
    {
        return $this->projectsRestingColor && $this->isInnerTextLink($path);
    }

    /**
     * Projects one rule that declares only a colour: its arms for inner text
     * links leave out blocks that have their own link colour.
     *
     * @param \Closure(): string $project
     */
    public function projectingRestingColor(\Closure $project): string
    {
        $outer = $this->projectsRestingColor;
        $this->projectsRestingColor = true;
        try {
            return $project();
        } finally {
            $this->projectsRestingColor = $outer;
        }
    }

    /** @var array<string, array{element:DOMElement, host:string, part:string}> Native parts that replace direct children of a lowered host. */
    private array $innerHostChildren = array();

    public function installInnerHostChild(DOMElement $element, string $host, string $part): void
    {
        $path = $element->getNodePath() ?? '';
        $this->installInnerSubject($path, $host . ' ' . $part);
        $this->innerHostChildren[$path] = array( 'element' => $element, 'host' => $host, 'part' => $part );
    }

    /** @return array<string, array{element:DOMElement, host:string, part:string}> */
    public function innerHostChildren(): array
    {
        return $this->innerHostChildren;
    }

    /** @return array{selector:string, pseudo_element:string, author_precedence:bool, universal_reached:bool}|null */
    public function innerSubject(string $path): ?array
    {
        return $this->innerSubjects[$path] ?? null;
    }

    public function installNavigationSubject(string $path, string $selector): void
    {
        $this->navigationSubjects[$path] ??= $selector;
    }

    public function navigationSubject(string $path): string
    {
        return $this->navigationSubjects[$path] ?? '';
    }

    /** @var array<string, string> Source item list path => its rendered top-level item container, '' when two navigations claim it. */
    private array $navigationItemContainers = array();

    /**
     * Record the rendered container (`.wp-block-navigation.<instance>
     * .wp-block-navigation__container`) whose child items are the items of a
     * source list. A list whose items reach more than one navigation has no
     * single container.
     */
    public function installNavigationItemContainer(string $listPath, string $selector): void
    {
        $existing = $this->navigationItemContainers[$listPath] ?? null;
        $this->navigationItemContainers[$listPath] = null === $existing || $existing === $selector ? $selector : '';
    }

    public function navigationItemContainer(string $listPath): string
    {
        return $this->navigationItemContainers[$listPath] ?? '';
    }

    /** @var array<string,true> Source classes that mark the served route's navigation item. */
    private array $currentNavigationClasses = array();

    /**
     * Record the route state of a source navigation item: the classes its item
     * and anchor carry that their resting peers do not.
     *
     * @param list<string> $classes
     */
    public function markCurrentNavigationClasses(array $classes): void
    {
        foreach ($classes as $class) $this->currentNavigationClasses[$class] = true;
    }

    /** @var array<string,true> Source classes resting navigation items wear in place of the current item's state. */
    private array $restingNavigationClasses = array();

    /**
     * Record the classes a served item swaps out: every resting peer wears
     * them, the current item does not.
     *
     * @param list<string> $classes
     */
    public function markRestingNavigationClasses(array $classes): void
    {
        foreach ($classes as $class) $this->restingNavigationClasses[$class] = true;
    }

    /**
     * Whether a selector addresses only resting navigation items: it names a
     * class the served item swaps out. A shared menu renders every item with
     * one resting subject, so this paint must skip the runtime current item
     * as the source current item lacked it.
     */
    public function selectsRestingNavigationState(string $selector): bool
    {
        if (array() === $this->restingNavigationClasses || $this->selectsCurrentNavigationState($selector)) return false;
        preg_match_all('/\.((?:\\\\.|[A-Za-z0-9_-])+)/', $selector, $classes);
        foreach ($classes[1] as $class) {
            if (isset($this->restingNavigationClasses[stripslashes($class)])) return true;
        }
        return false;
    }

    /** @var array<string,true> */
    private array $additiveCurrentNavigationClasses = array();

    /** @param list<string> $classes */
    public function markAdditiveCurrentNavigationClasses(array $classes): void
    {
        foreach ($classes as $class) $this->additiveCurrentNavigationClasses[$class] = true;
    }

    public function isAdditiveCurrentNavigationClass(string $class): bool
    {
        return isset($this->additiveCurrentNavigationClasses[$class]);
    }

    public function isCurrentNavigationClass(string $class, ?DOMElement $element = null): bool
    {
        if ('page_item' === $class || 1 === preg_match('/^page-item-\d+$/', $class)) {
            return null !== $element && self::hasWordPressCurrentSignal($element);
        }
        return isset($this->currentNavigationClasses[$class]);
    }

    /** wp_list_pages also emits page identity classes on resting items. */
    public static function hasWordPressCurrentSignal(DOMElement $element): bool
    {
        $aria = strtolower(trim($element->getAttribute('aria-current')));
        return ('' !== $aria && 'false' !== $aria)
            || 1 === preg_match('/(?:^|\s)(?:current-menu-item|current_page_item|current-menu-ancestor|current-menu-parent|current_page_parent|current_page_ancestor)(?:\s|$)/', $element->getAttribute('class'));
    }

    /** @var array<string, array{current:?string, rest:?string}> */
    private array $currentNavigationAttributes = array();

    /**
     * @param array<string,mixed> $current
     * @param array<string,mixed> $rest
     */
    public function markCurrentNavigationAttributes(array $current, array $rest): void
    {
        foreach ($current as $name => $value) {
            if (!str_starts_with($name, 'data-') || str_starts_with($name, 'data-blocks-engine-') || null === $value) continue;
            $this->currentNavigationAttributes[$name] = array('current' => (string) $value, 'rest' => $rest[$name] ?? null);
        }
    }

    /** Remove only proven current data predicates when finding runtime navigation subjects. */
    public function withoutCurrentNavigationAttributes(string $selector): string
    {
        return preg_replace_callback('/\[\s*(data-[a-z0-9_-]+)[^\]]*\]/i', fn(array $match): string => isset($this->currentNavigationAttributes[strtolower($match[1])]) && $this->selectsCurrentNavigationState($match[0]) ? '' : $match[0], $selector) ?? $selector;
    }

    /**
     * A compound without the classes and data predicates that name its current
     * item. A menu shared by every route leaves them off its items, so they
     * cannot stay beside the runtime marker that replaces them. Arguments of
     * functional pseudo-classes are kept as written.
     */
    public function withoutCurrentNavigationState(string $compound): string
    {
        return preg_replace_callback(
            '/(\((?:[^()]|(?1))*\))(*SKIP)(*FAIL)|\.(?:\\\\.|[A-Za-z0-9_-])+/',
            fn(array $match): string => $this->selectsCurrentNavigationState($match[0]) ? '' : $match[0],
            $this->withoutCurrentNavigationAttributes($compound)
        ) ?? $compound;
    }

    /** CSS attribute selector semantics for one recorded attribute value. */
    private static function attributePredicateMatches(string $operator, string $expected, ?string $value, bool $insensitive): bool
    {
        if (null === $value) return false;
        if ('' === $operator) return true;
        if ($insensitive) {
            $expected = strtolower($expected);
            $value = strtolower($value);
        }
        return match ($operator) {
            '=' => $value === $expected,
            '~=' => '' !== $expected && in_array($expected, preg_split('/[ \t\n\f\r]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true),
            '|=' => $value === $expected || str_starts_with($value, $expected . '-'),
            '^=' => '' !== $expected && str_starts_with($value, $expected),
            '$=' => '' !== $expected && str_ends_with($value, $expected),
            '*=' => '' !== $expected && str_contains($value, $expected),
            default => false,
        };
    }

    /**
     * Whether a selector addresses the served route's current-item state. A
     * selector compiled to an engine class is read as its author wrote it:
     * the class sits on whichever item was current in this capture.
     */
    public function selectsCurrentNavigationState(string $selector, ?DOMElement $element = null): bool
    {
        $selector = $this->sourceSelector($selector);
        foreach ($this->currentNavigationAttributes as $name => $state) {
            preg_match_all('/\[\s*' . preg_quote($name, '/') . '\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s"\']+))\s*([iIsS])?\s*)?\]/', $selector, $attributes, PREG_SET_ORDER);
            foreach ($attributes as $attribute) {
                // A predicate names current state only when the current value
                // matches it and the resting value does not: `[data-state~=selected]`
                // against `menu selected link` / `menu false link`.
                $operator = $attribute[1] ?? '';
                $expected = ($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? '');
                $insensitive = 'i' === strtolower($attribute[5] ?? '');
                if (self::attributePredicateMatches($operator, $expected, $state['current'], $insensitive)
                    && !self::attributePredicateMatches($operator, $expected, $state['rest'], $insensitive)) return true;
            }
        }
        if (1 === preg_match('/\[\s*(?:aria-current\b|data-status\s*=\s*["\']?active\b)/i', $selector)) return true;
        // Match a CSS escape, not any character: compound selectors such as
        // .item.is-sel name two classes, not one `item.is-sel` class.
        preg_match_all('/\.((?:\\\\.|[A-Za-z0-9_-])+)/', $selector, $classes);
        foreach ($classes[1] as $class) {
            // Recognize class-only router state before a captured current item
            // has been visited. Otherwise its conditional paint alone creates
            // a source subject marker that none of its resting peers receives.
            // A container named current-menu is not an item-state signal.
            if ($this->isCurrentNavigationClass(stripslashes($class), $element)
                || in_array(strtolower(stripslashes($class)), array('current-menu-item', 'current_page_item', 'current-menu-ancestor', 'current_page_parent', 'current-menu-parent', 'current_page_ancestor'), true)
                || (MenuVocabulary::containsCurrentStateToken(stripslashes($class))
                    && (!MenuVocabulary::containsMenuToken(stripslashes($class)) || str_contains($class, 'item')))) return true;
        }
        return false;
    }

    /**
     * A navigation subject while its item is the served route. Shared menus
     * render every item on every route; a source current-state rule follows
     * WordPress's current-item markers rather than the item the source
     * snapshot happened to select.
     */
    public static function currentNavigationSubject(string $subject): string
    {
        // A shared subject can be a group of structural paths. Rewrite each
        // path before rejoining it; a guard on the last item in the string
        // would leave every earlier alternative unconditional.
        if (str_starts_with($subject, ':is(')) {
            $close = CssSyntaxScanner::matchingClose($subject, 3);
            if (null !== $close) {
                $arms = CssStylesheetTransformer::splitSelectorList(substr($subject, 4, $close - 4));
                if (null !== $arms && array() !== $arms) {
                    $suffix = substr($subject, $close + 1);
                    $current = array_values(array_unique(array_map(static fn(string $arm): string => self::currentNavigationSubject(trim($arm) . $suffix), $arms)));
                    return 1 === count($current) ? $current[0] : ':is(' . implode(',', $current) . ')';
                }
            }
        }
        // The captured item's marker is not a runtime constraint: another
        // item must receive this paint when Core renders another route.
        // Source boxes restored around the anchor are not necessarily direct
        // children of the LI, so target Core's current anchor as a descendant.
        // A URL-less section toggle is current through its item, which the
        // runtime marks current-menu-item; its own submenu's items are not.
        if (str_contains($subject, '.wp-block-navigation-item__content')) {
            $labelOffset = strpos($subject, ' .wp-block-navigation-item__label');
            if (false !== $labelOffset) {
                return self::currentNavigationSubject(substr($subject, 0, $labelOffset)) . substr($subject, $labelOffset);
            }
            return (string) preg_replace('/\.wp-block-navigation-item(?![\w-]).*$/', '.wp-block-navigation-item :is(.wp-block-navigation-item__content[aria-current="page"],:where(.wp-block-navigation-submenu.current-menu-item>.wp-block-navigation-item__content,.wp-block-navigation-submenu.current-menu-item>:not(.wp-block-navigation__submenu-container) .wp-block-navigation-item__content))', $subject, 1);
        }
        if (str_contains($subject, ' .wp-block-navigation-item__label') && !str_contains($subject, ' .wp-block-navigation-item:')) {
            $anchor = str_replace(' .wp-block-navigation-item__label', ' .wp-block-navigation-item .wp-block-navigation-item__content', $subject);
            return self::currentNavigationSubject($anchor) . ' .wp-block-navigation-item__label';
        }
        // Every route's served item reaches here with its own position; the
        // runtime current link already names the item, so no position stays.
        $subject = (string) preg_replace('/(\.wp-block-navigation-item)(?![\w-]):nth-child\((?:n\+)?\d+\)/', '$1', $subject);
        return (string) preg_replace('/\.wp-block-navigation-item(?![\w-])(?!.*\.wp-block-navigation-item(?![\w-]))/', '.wp-block-navigation-item:is(.current-menu-item,:has(>.wp-block-navigation-item__content[aria-current="page"],>:not(.wp-block-navigation__submenu-container) .wp-block-navigation-item__content[aria-current="page"]))', $subject, 1);
    }

    /**
     * A navigation subject while its item is not the served route: the
     * complement of currentNavigationSubject(), at zero added specificity.
     */
    public static function restingNavigationSubject(string $subject): string
    {
        if (str_contains($subject, '.wp-block-navigation-item__content')) {
            return $subject . ':where(:not([aria-current="page"],.wp-block-navigation-submenu.current-menu-item>.wp-block-navigation-item__content,.wp-block-navigation-submenu.current-menu-item>:not(.wp-block-navigation__submenu-container) .wp-block-navigation-item__content))';
        }
        return (string) preg_replace('/\.wp-block-navigation-item(?![\w-])/', '.wp-block-navigation-item:where(:not(.current-menu-item))', $subject, 1);
    }

    /** @var array<string,string> Source anchor paths whose identity belongs to Core's rendered a, not li. */
    private array $socialAnchorMarkers = array();
    /** @var array{styles: AuthorStyleAnalysis, elements: list<DOMElement>}|null */
    private ?array $socialAnchorSources = null;

    /**
     * Extra selector arms a restated wrapper fold needs (#7505): when a
     * geometry-neutral wrapper folds and its classes and id move onto its
     * only child, an authored selector that reached the child through the
     * wrapper (`.col .block`) also needs the compound form (`.col.block`)
     * to keep matching the same elements. Keyed by the authored selector,
     * whitespace-normalized; every rule with that selector gains the arms.
     *
     * @var array<string, array<string, array<string, true>>> By selector and the arm as it was proven, the arms as they are written.
     */
    private array $restatedSelectorArms = array();

    /** @var array<string, array<string, true>> By arm, the source paths of the folded wrappers it stands for. */
    private array $restatedArmWrappers = array();

    /**
     * @param string $proven The arm as the proof of the fold read it.
     * @param string $wrapperPath The source path of the wrapper whose fold needs the arm.
     */
    public function addRestatedSelectorArm(string $selector, string $arm, string $proven, string $wrapperPath): void
    {
        $this->restatedSelectorArms[self::restatedSelectorKey($selector)][trim($proven)][trim($arm)] = true;
        $this->restatedArmWrappers[self::restatedSelectorKey($arm)][$wrapperPath] = true;
    }

    /**
     * The source paths of the folded wrappers the selector is an arm for.
     *
     * @return list<string>
     */
    public function restatedArmWrappers(string $selector): array
    {
        return array() === $this->restatedArmWrappers ? array() : array_map('strval', array_keys($this->restatedArmWrappers[self::restatedSelectorKey(self::splitExclusionGuard($selector)[0])] ?? array()));
    }

    /** @return list<string> The arms as they are written, with the exception the selector has. */
    public function restatedSelectorArms(string $selector): array
    {
        if ( array() === $this->restatedSelectorArms ) {
            return array();
        }
        [$selector, $exception] = self::splitExclusionGuard($selector);
        return array_map(
            static fn (int|string $arm): string => $arm . $exception,
            array_keys(array_merge(array(), ...array_values($this->restatedSelectorArms[self::restatedSelectorKey($selector)] ?? array())))
        );
    }

    /** @return list<string> The arms of the selector as the proofs of their folds read them, for the fold of a box around one. */
    public function provenSelectorArms(string $selector): array
    {
        return array() === $this->restatedSelectorArms ? array() : array_keys($this->restatedSelectorArms[self::restatedSelectorKey($selector)] ?? array());
    }

    /**
     * Declarations a restated wrapper fold keeps off the folded child: the
     * child carries `$marker`, and every rule with the authored `$selector`
     * applies `$properties` to elements without it only. Keyed like
     * {@see self::$restatedSelectorArms}.
     *
     * @var array<string, array<string, array<string, true>>> selector => property => marker
     */
    private array $restatedSelectorExclusions = array();

    /** @param list<string> $properties */
    public function addRestatedSelectorExclusion(string $selector, array $properties, string $marker): void
    {
        foreach ($properties as $property) $this->restatedSelectorExclusions[self::restatedSelectorKey($selector)][strtolower($property)][$marker] = true;
    }

    /** @return array<string, list<string>> property => markers of the elements the selector's rules must spare */
    public function restatedSelectorExclusions(string $selector): array
    {
        if ( array() === $this->restatedSelectorExclusions ) {
            return array();
        }
        return array_map(static fn (array $markers): array => array_keys($markers), $this->restatedSelectorExclusions[self::restatedSelectorKey($selector)] ?? array());
    }

    /** The guard, of no specificity, that keeps a rule off the folded children carrying `$markers`. @param list<string> $markers */
    public static function restatedExclusionGuard(array $markers): string
    {
        return array() === $markers ? '' : ':where(:not(' . implode(',', array_map(static fn (string $marker): string => '.' . $marker, $markers)) . '))';
    }

    /**
     * The selector as authored, and the guard {@see restatedExclusionGuard()}
     * put behind it: what moved with a fold is known by the authored one.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitExclusionGuard(string $selector): array
    {
        $selector = trim($selector);
        return str_ends_with($selector, '))') && 1 === preg_match('/:where\(:not\(\.blocks-engine-attribute-[\w-]+(?:,\.blocks-engine-attribute-[\w-]+)*\)\)$/', $selector, $guard)
            ? array( substr($selector, 0, -strlen($guard[0])), $guard[0] )
            : array( $selector, '' );
    }

    /**
     * The guard {@see restatedExclusionGuard()} put on the selectors of a
     * rule, for an arm built from the matched elements instead of from the
     * selector's text.
     */
    public function restatedExclusionGuardOf(string $prelude): string
    {
        $markers = array();
        foreach ( $this->restatedSelectorExclusions as $properties ) {
            foreach ( $properties as $excluded ) {
                foreach ( array_keys($excluded) as $marker ) {
                    if ( 1 === preg_match('/:where\(:not\([^()]*\.' . preg_quote($marker, '/') . '(?![\w-])/', $prelude) ) $markers[$marker] = true;
                }
            }
        }
        return self::restatedExclusionGuard(array_keys($markers));
    }

    /**
     * What the rules keep off folded children, for the other projections of
     * the same stylesheets ({@see \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\FoldedBoxRuleReach}).
     *
     * A rule kept off a child is kept off it in the form that moved with
     * another fold too.
     *
     * @param callable(string): list<string> $projected How a projection without the folded child writes a selector.
     * @return array<string, array{properties: list<string>|null, tokens: list<string>, selectors: array<string, list<string>>}> By marker; null properties for a rule kept off what is inside.
     */
    public function foldedBoxRules(callable $projected): array
    {
        $rules = array();
        $selectors = array();
        // Another projection may have compiled the rule to the same class, or kept the author's selector.
        $written = fn (string $selector): array => array_values(array_unique(array_merge(
            ...array_map($projected, array_unique(array( $selector, $this->sourceSelector($selector), ...$this->restatedSelectorArms($selector) )))
        )));
        foreach ( $this->restatedSelectorExclusions as $selector => $properties ) {
            foreach ( $properties as $property => $markers ) {
                foreach ( $markers as $marker => $_ ) {
                    $rules[$marker] ??= array( 'properties' => array(), 'tokens' => array(), 'selectors' => array() );
                    if ( ! in_array($property, $rules[$marker]['properties'], true) ) $rules[$marker]['properties'][] = $property;
                    foreach ( $selectors[$selector] ??= $written((string) $selector) as $arm ) $rules[$marker]['selectors'][$arm][] = $property;
                }
            }
        }
        foreach ( $this->restatedSparedInside as $selector => $markers ) {
            foreach ( $markers as $marker => $tokens ) {
                $rules[$marker] ??= array( 'properties' => null, 'tokens' => $tokens, 'selectors' => array() );
                foreach ( $selectors[$selector] ??= $written((string) $selector) as $arm ) $rules[$marker]['selectors'][$arm] = array();
            }
        }
        return $rules;
    }

    /**
     * The markers of folded children that do not stand for their wrapper in
     * an authored selector, with the classes and id they took from it. The
     * selector reaches inside them through its restated arms only.
     *
     * @var array<string, array<string, list<string>>> selector => marker => tokens
     */
    private array $restatedSparedInside = array();

    /** @param list<string> $tokens `.class` and `#id` */
    public function spareInsideRestated(string $selector, string $marker, array $tokens): void
    {
        $this->restatedSparedInside[self::restatedSelectorKey($selector)][$marker] = $tokens;
    }

    /**
     * Whether the selector is kept out of a box one of the wrappers at the paths folded into.
     *
     * @param list<string> $wrapperPaths
     */
    public function sparesInsideRestated(string $selector, array $wrapperPaths): bool
    {
        $markers = array() === $this->restatedSparedInside ? array() : $this->restatedSparedInside[self::restatedSelectorKey($selector)] ?? array();
        foreach ( array() === $markers ? array() : $wrapperPaths as $path ) {
            foreach ( $this->stableAttributeMarkers[$path] ?? array() as $marker ) {
                if ( isset($markers[$marker]) ) return true;
            }
        }
        return false;
    }

    /** The authored selector, kept out of the folded children it must reach nothing inside of. */
    public function withoutSparedInside(string $selector): string
    {
        if ( array() === $this->restatedSparedInside ) {
            return $selector;
        }
        $markers = $this->restatedSparedInside[self::restatedSelectorKey(self::splitExclusionGuard($selector)[0])] ?? array();
        return array() === $markers ? $selector : (self::sparingSelector($selector, $markers) ?? $selector);
    }

    /**
     * `.box > * > a` as `.box:where(:not(.marker)) > * > a`: no marked element
     * is the `.box` of the selector, which weighs what it did. Null when no
     * compound left of the subject names a token, or one is read sideways.
     *
     * @param array<string, list<string>> $markers Tokens (`.class`, `#id`) by marker class.
     */
    public static function sparingSelector(string $selector, array $markers): ?string
    {
        $tokenized = CssSelectorTokenizer::tokenize(trim($selector));
        if ( ! $tokenized['supported'] || array() !== array_diff(array_map('trim', $tokenized['combinators']), array( '', '>' )) ) {
            return null;
        }
        $compounds = $tokenized['compounds'];
        $sparing = false;
        $text = '';
        foreach ( $compounds as $index => $compound ) {
            $spared = array();
            foreach ( $index === count($compounds) - 1 ? array() : $markers as $marker => $tokens ) {
                foreach ( $tokens as $token ) {
                    if ( 1 === preg_match('/' . preg_quote($token, '/') . '(?![\w-])/', $compound) ) {
                        $spared['.' . $marker] = true;
                    }
                }
            }
            if ( array() !== $spared ) {
                $sparing = true;
                $compound .= ':where(:not(' . implode(',', array_keys($spared)) . '))';
            }
            $text .= $compound;
            if ( isset($tokenized['combinators'][$index]) ) {
                $text .= '>' === trim($tokenized['combinators'][$index]) ? ' > ' : ' ';
            }
        }

        return $sparing ? $text : null;
    }

    private static function restatedSelectorKey(string $selector): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($selector));
    }

    public function markConsumedCoverBackground(string $path): void
    {
        if ( '' !== $path ) {
            $this->consumedCoverBackgroundPaths[$path] = true;
        }
    }

    public function consumedCoverBackground(string $path): bool
    {
        return isset($this->consumedCoverBackgroundPaths[$path]);
    }

    /**
     * A control whose block owns its text colour in each state ({@see StateColorOwnership}).
     *
     * @param list<array<string, string>> $states The attributes each state renders.
     */
    public function recordStateColorOwner(DOMElement $control, array $states): void
    {
        $this->stateColorOwners[] = array( 'control' => $control, 'states' => $states );
    }

    /** @return list<array{control: DOMElement, states: list<array<string, string>>}> */
    public function stateColorOwners(): array
    {
        return $this->stateColorOwners;
    }

    /** A container block's link colour control owns the declared colour of the link at `$path`. */
    public function recordContainerOwnedLinkColor(string $path, string $value): void
    {
        if ( '' !== $path ) {
            $this->containerOwnedLinkColors[$path] = $value;
        }
    }

    /** Record whether the `<details>` this block was created for is a core/accordion row; a later block for it decides. */
    public function recordDisclosureBlock(DOMElement $element, string $blockName): void
    {
        $path = $element->getNodePath() ?? '';
        if ( 'core/accordion-item' === $blockName ) {
            $this->accordionItemPaths[$path] = true;
        } else {
            unset($this->accordionItemPaths[$path]);
        }
    }

    public function isAccordionItem(string $path): bool
    {
        return isset($this->accordionItemPaths[$path]);
    }

    public function hasAccordionItems(): bool
    {
        return array() !== $this->accordionItemPaths;
    }

    /** The card link at `$path` became a group; a generated link inside its text carries the destination. */
    public function recordStretchedLinkCard(string $path): void
    {
        if ( '' !== $path ) {
            $this->stretchedLinkCards[$path] = true;
        }
    }

    /** Whether the element at `$path` is a stretched card link, or stands around or inside one. */
    public function holdsStretchedLink(string $path): bool
    {
        foreach ( array_keys($this->stretchedLinkCards) as $card ) {
            if ( '' !== $path && ( str_starts_with($card . '/', rtrim($path, '/') . '/') || str_starts_with($path, $card . '/') ) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $sources Compiled resting arm => original selector, for this transform. */
    public function installCompiledSelectorSources(array $sources): void
    {
        $this->compiledSelectorSources = $sources;
    }

    /**
     * The source selector behind a selector arm {@see RuleMatchSelectorCompilation}
     * wrote as an engine class, so its structure (`.article-body a`) can be
     * read; any other selector as is.
     */
    public function sourceSelector(string $selector): string
    {
        return $this->compiledSelectorSources[$selector] ?? $selector;
    }

    /** The declared colour a container block owns for the link at `$path`; '' when none. */
    public function containerOwnedLinkColor(string $path): string
    {
        return $this->containerOwnedLinkColors[$path] ?? '';
    }

    public function markSocialAnchor(DOMElement $anchor): string
    {
        $path = $anchor->getNodePath() ?? '';
        $this->socialAnchorSources = null;
        return $this->socialAnchorMarkers[$path] = $this->ensureSemanticMarker($path);
    }

    public function socialAnchorMarker(string $path): string
    {
        return $this->socialAnchorMarkers[$path] ?? '';
    }

    public function hasSocialAnchors(): bool
    {
        return array() !== $this->socialAnchorMarkers;
    }

    /**
     * The marked social anchors as elements of $authorStyles' source document.
     *
     * @return list<DOMElement>
     */
    public function socialAnchorSources(AuthorStyleAnalysis $authorStyles): array
    {
        if ( $authorStyles !== ($this->socialAnchorSources['styles'] ?? null) ) {
            $elements = array();
            foreach ( array_keys($this->socialAnchorMarkers) as $path ) {
                $element = $authorStyles->sourceElementAtPath((string) $path);
                if ( null !== $element ) {
                    $elements[] = $element;
                }
            }
            $this->socialAnchorSources = array( 'styles' => $authorStyles, 'elements' => $elements );
        }
        return $this->socialAnchorSources['elements'];
    }

    public function installAuthorStyles(AuthorStyleAnalysis $authorStyles): void
    {
        $this->authorStyles = $authorStyles;
    }

    public function releaseAuthorStyles(): void
    {
        $this->authorStyles = null;
    }

    public function ensureTagMarker(string $tagName): string
    {
        $tagName = strtolower($tagName);
        return $this->tagMarkers[$tagName] ??= ($this->authorStyles
            ?? throw new \LogicException('Author styles have not been installed for selector projection.'))
            ->allocateTagMarker($tagName);
    }

    public function tagMarker(string $tagName): string
    {
        return $this->tagMarkers[strtolower($tagName)] ?? '';
    }

    /** @return array<string, string> */
    public function tagMarkers(): array
    {
        return $this->tagMarkers;
    }

    public function markControlPath(string $path): void
    {
        $this->controlPaths[$path] = true;
    }

    public function isControlPath(string $path): bool
    {
        return isset($this->controlPaths[$path]);
    }

    public function markSupersededControlPath(string $path): void
    {
        if ( '' !== $path ) {
            $this->supersededControlPaths[$path] = true;
        }
    }

    public function isSupersededControlPath(string $path): bool
    {
        return isset($this->supersededControlPaths[$path]);
    }

    public function ensureControlMarker(string $path): string
    {
        return $this->controlMarkers[$path] ??= $this->allocatePathMarker('control', $path);
    }

    public function controlMarker(string $path): string
    {
        return $this->controlMarkers[$path] ?? '';
    }

    /**
     * The source controls whose marker is among a carrier's class tokens.
     *
     * @param list<string> $classes
     * @return list<DOMElement>
     */
    public function controlSourceElements(array $classes): array
    {
        return array_values(array_filter(array_map(
            fn (int|string $path): ?DOMElement => $this->authorStyles?->sourceElementAtPath((string) $path),
            array_keys(array_intersect($this->controlMarkers, $classes))
        )));
    }

    /**
     * Class tokens a captured viewport entrance replays on the control that
     * owns `$marker`: the tokens its before and after class poses disagree on.
     *
     * @return list<string>
     */
    public function controlEntranceClasses(string $marker): array
    {
        $path = array_search($marker, $this->controlMarkers, true);
        $element = false === $path ? null : $this->authorStyles?->sourceElementAtPath((string) $path);
        if ( null === $element || ! $element->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE) ) {
            return array();
        }
        $pose = json_decode($element->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true)['attributes']['class'] ?? null;
        if ( ! is_array($pose) ) {
            return array();
        }
        $before = SourceDom::tokens((string) ($pose['before'] ?? ''));
        $after = SourceDom::tokens((string) ($pose['after'] ?? ''));
        return array_values(array_unique(array_merge(array_diff($before, $after), array_diff($after, $before))));
    }

    /**
     * Classes for the block that carries the control at `$path`: its marker,
     * the control role class, and the subject classes of the source element
     * (see EngineMarker::subjectTagClass()). The carrier is recorded with the
     * tag and class tokens those subject classes were made from, so a projected
     * subject arm can be checked against exactly what the markup carries.
     *
     * @return list<string>
     */
    public function controlCarrierClasses(string $path): array
    {
        return $this->carrierClasses('' === $path ? '' : $this->ensureControlMarker($path), $path);
    }

    /**
     * Classes for a block that carries a semantic marker (a semantic or image
     * wrapper marker) of the source element at `$path`: the marker, the
     * semantic role class and the element's subject classes, recorded as for
     * controlCarrierClasses().
     *
     * @return list<string>
     */
    public function semanticCarrierClasses(string $marker, string $path): array
    {
        return $this->carrierClasses($marker, $path);
    }

    /**
     * Classes for an inline element that carries the RichText marker
     * `$marker`: the richtext role class and the subject classes of its source
     * element, recorded as for controlCarrierClasses(). The marker itself is
     * not among them; the carrier states it in its style or data attribute.
     *
     * @return list<string>
     */
    public function richTextCarrierClasses(string $marker): array
    {
        $path = array_search($marker, $this->richTextMarkers, true);
        return false === $path ? array() : array_values(array_diff($this->carrierClasses($marker, (string) $path), array($marker)));
    }

    /**
     * `$html` with each RichText carrier in it (a `<mark>` stating its marker
     * in its style, a `<span>` in its data attribute) given its
     * richTextCarrierClasses(). Idempotent.
     */
    public function withRichTextCarrierClasses(string $html): string
    {
        if ( ! str_contains($html, 'blocks-engine-richtext-marker') ) {
            return $html;
        }
        return preg_replace_callback('/<(mark|span)\b([^>]*)>/i', function (array $tag): string {
            $form = 'mark' === strtolower($tag[1])
                ? '/\sstyle="[^"]*--blocks-engine-richtext-marker:\s*(blocks-engine-richtext-[a-f0-9]+-\d+)/i'
                : '/\sdata-blocks-engine-richtext-marker="(blocks-engine-richtext-[a-f0-9]+-\d+)"/i';
            $classes = 1 === preg_match($form, $tag[2], $marker) ? $this->richTextCarrierClasses($marker[1]) : array();
            if ( array() === $classes ) {
                return $tag[0];
            }
            if ( 1 !== preg_match('/\sclass="([^"]*)"/i', $tag[2], $class) ) {
                return '<' . $tag[1] . ' class="' . implode(' ', $classes) . '"' . $tag[2] . '>';
            }
            $tokens = array_filter(SourceDom::tokens($class[1]), static fn (string $token): bool => '' !== $token);
            return '<' . $tag[1] . str_replace($class[0], ' class="' . implode(' ', array_unique(array_merge($tokens, $classes))) . '"', $tag[2]) . '>';
        }, $html) ?? $html;
    }

    /**
     * Record which RichText markers reach the subject arm: those whose every
     * occurrence in the serialized blocks is a `<mark>` or `<span>` carrier
     * holding the role and subject classes richTextCarrierClasses() gave it.
     * Any other occurrence (a carrier emitted without them, a marker kept in
     * a block attribute) leaves the marker on its own per-element arm.
     */
    public function confirmRichTextCarriers(string $markup): void
    {
        $this->confirmedRichTextCarriers = array();
        // A carrier restated in a block attribute (a navigation link label)
        // is JSON-escaped in the block comment.
        $markup = str_replace(array( '\\u003c', '\\u003e', '\\u0022' ), array( '<', '>', '"' ), $markup);
        // Every allocated rich-text marker has one shape, so the markup is
        // read once for all of them rather than once per marker (#6752).
        $shape = 'blocks-engine-richtext-[a-f0-9]{12}-\d+';
        $indexed = null;
        foreach ( $this->subjectCarriers['richtext'] ?? array() as $marker => $carrier ) {
            $marker = (string) $marker;
            if ( null === $carrier || isset($this->withheldSubjectCarriers['richtext'][$marker]) ) {
                continue;
            }
            if ( 1 === preg_match('/^' . $shape . '$/D', $marker) ) {
                $indexed ??= self::richTextMarkerOccurrences($markup, $shape);
                $occurrences = $indexed['occurrences'][$marker] ?? 0;
                $tags = array( $indexed['tags'][$marker] ?? array() );
                if ( 0 === $occurrences || count($tags[0]) !== $occurrences ) {
                    continue;
                }
            } else {
                $pattern = preg_quote($marker, '/') . '(?!\d)';
                $occurrences = preg_match_all('/' . $pattern . '/', $markup);
                if ( ! is_int($occurrences) || 0 === $occurrences
                    || ! preg_match_all('/<(?:mark|span)\b[^>]*' . $pattern . '[^>]*>/i', $markup, $tags) || count($tags[0]) !== $occurrences
                ) {
                    continue;
                }
            }
            $expected = array( EngineMarker::roleClass($marker), ...EngineMarker::subjectClasses($carrier['tag'], array_map('strval', array_keys($carrier['classes']))) );
            foreach ( $tags[0] as $tag ) {
                $classes = 1 === preg_match('/\sclass="([^"]*)"/i', $tag, $class) ? SourceDom::tokens($class[1]) : array();
                if ( array() !== array_diff($expected, $classes) ) {
                    continue 2;
                }
            }
            $this->confirmedRichTextCarriers[$marker] = true;
        }
    }

    /**
     * Each rich-text marker's occurrences in the markup, and the `<mark>` or
     * `<span>` start tags that carry it, each tag once. A marker's digits
     * end where the next character is not a digit, as `marker(?!\d)` reads
     * it, so one scan answers what a scan per marker would.
     *
     * @return array{occurrences: array<string, int>, tags: array<string, list<string>>}
     */
    private static function richTextMarkerOccurrences(string $markup, string $shape): array
    {
        $occurrences = array();
        if ( preg_match_all('/' . $shape . '/', $markup, $matches) ) {
            foreach ( $matches[0] as $marker ) {
                $occurrences[$marker] = ($occurrences[$marker] ?? 0) + 1;
            }
        }
        $tags = array();
        if ( array() !== $occurrences && preg_match_all('/<(?:mark|span)\b[^>]*>/i', $markup, $matches) ) {
            foreach ( $matches[0] as $tag ) {
                // Tags are read case-insensitively, as the per-marker tag
                // pattern was.
                if ( false === stripos($tag, 'blocks-engine-richtext-') || ! preg_match_all('/' . $shape . '/i', $tag, $carried) ) {
                    continue;
                }
                foreach ( array_unique(array_map('strtolower', $carried[0])) as $marker ) {
                    $tags[$marker][] = $tag;
                }
            }
        }
        return array( 'occurrences' => $occurrences, 'tags' => $tags );
    }

    /** @return list<string> */
    private function carrierClasses(string $marker, string $path): array
    {
        if ( '' === $marker ) {
            return array();
        }
        $role = EngineMarker::roleClass($marker);
        $kind = (string) EngineMarker::markerKind($marker);
        if ( '' === $role ) {
            return array($marker);
        }
        if ( $this->routesOutsideRoleArms($path, $kind) ) {
            $this->withheldSubjectCarriers[$kind][$marker] = true;
            return array($marker, $role);
        }
        if ( ! array_key_exists($marker, $this->subjectCarriers[$kind] ?? array()) ) {
            $element = '' === $path ? null : $this->authorStyles?->sourceElementAtPath($path);
            $this->subjectCarriers[$kind][$marker] = null === $element ? null : array(
                'tag' => strtolower($element->tagName),
                'classes' => array_fill_keys(array_values(array_filter(preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array(), static fn (string $class): bool => '' !== $class)), true),
            );
        }
        $carrier = $this->subjectCarriers[$kind][$marker];
        if ( null === $carrier ) {
            return array($marker, $role);
        }
        return array($marker, $role, ...EngineMarker::subjectClasses($carrier['tag'], array_map('strval', array_keys($carrier['classes']))));
    }

    /**
     * Whether selector projection gives the element at `$path` an arm of its
     * own instead of the plain control or semantic arm: a RichText or inline
     * layout carrier, a toggle Core's overlay supersedes, a source box a shell
     * retains, or something core/navigation or core/social-links renders. Its
     * carrier gets no subject classes, so a subject arm (which some other
     * page's copy of a stylesheet may hold) never reaches it; its rules keep
     * naming its marker. A RichText carrier of `$kind` `richtext` is the one
     * a RichText marker stands for, so for it only the other routes count.
     */
    private function routesOutsideRoleArms(string $path, string $kind): bool
    {
        if ( ('richtext' !== $kind && '' !== $this->richTextMarker($path)) || $this->isInlineLayoutCarrierPath($path) || $this->isSupersededControlPath($path)
            || $this->isRetainedSourcePath($path) || '' !== $this->navigationSubject($path) || '' !== $this->socialAnchorMarker($path)
        ) {
            return true;
        }
        foreach ( $this->navigationSourcePaths as $paths ) {
            if ( isset($paths[$path]) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The `$kind` carriers whose recorded source tag and classes satisfy a
     * context-free compound (type or `*`, plus classes): `reached`, every
     * marker some block carries with those subject classes, and `covered`,
     * those whose every block carries them. Null when a carrier could not
     * record its source element: then the subject classes do not describe
     * every carrier and a subject arm is unsound.
     *
     * @param array<string, mixed> $compound
     * @return array{reached: list<string>, covered: list<string>}|null
     */
    public function carrierMarkersMatching(string $kind, array $compound): ?array
    {
        $type = is_string($compound['type'] ?? null) ? strtolower($compound['type']) : null;
        $reached = array();
        $covered = array();
        foreach ( $this->subjectCarriers[$kind] ?? array() as $marker => $carrier ) {
            if ( null === $carrier ) {
                return null;
            }
            // A subject arm that also reaches a self-addressed inner subject
            // restates a rule its own arm already applies more strongly.
            if ( isset($this->selfAddressedInnerSubjects[$marker]) ) {
                continue;
            }
            if ( null !== $type && $type !== $carrier['tag'] ) {
                continue;
            }
            foreach ( $compound['classes'] ?? array() as $class ) {
                if ( ! isset($carrier['classes'][(string) $class]) ) {
                    continue 2;
                }
            }
            $reached[] = (string) $marker;
            if ( ! isset($this->withheldSubjectCarriers[$kind][$marker]) && ('richtext' !== $kind || isset($this->confirmedRichTextCarriers[$marker])) ) {
                $covered[] = (string) $marker;
            }
        }
        return array( 'reached' => $reached, 'covered' => $covered );
    }

    /** Subject identity for a collapsed surface; its rules still target the logical control. */
    public function buttonPresentationCarrierClasses(string $path): array
    {
        return $this->carrierClasses($this->allocatePathMarker('control', $path), $path);
    }

    public function installButtonPresentationMarker(string $path, string $marker): void
    {
        $this->controlMarkers[$path] = $marker;
        $this->buttonPresentationPaths[$path] = true;
    }

    public function isButtonPresentationPath(string $path): bool
    {
        return isset($this->buttonPresentationPaths[$path]);
    }

    /** Register the RichText surface that replaces an unwrapped button label. */
    public function installButtonLabelPath(string $path): void
    {
        $this->buttonLabelPaths[$path] = true;
        $this->ensureRichTextMarker($path);
    }

    public function isButtonLabelPath(string $path): bool
    {
        return isset($this->buttonLabelPaths[$path]);
    }

    public function installImageLinkMarker(string $id, string $path): void
    {
        $this->imageLinkMarkers[$id] = $this->ensureSemanticMarker($path);
    }

    /** @return array<string, string> */
    public function imageLinkMarkers(): array
    {
        return $this->imageLinkMarkers;
    }

    /**
     * Remember which figure a source image became, what identity the figure
     * carries, and the classes its saved inner link keeps from the source link.
     */
    public function recordImageFigure(string $path, string $className, string $anchor, bool $linked, string $leafMarker = '', string $linkClassName = ''): void
    {
        if ( '' === $path ) {
            return;
        }
        $this->imageFigures[$path] = array(
            'classes' => array_values(array_filter(SourceDom::tokens($className), static fn (string $class): bool => '' !== $class)),
            'anchor' => $anchor,
            'linked' => $linked,
            'leafMarker' => $leafMarker,
            'linkClasses' => array_values(array_filter(SourceDom::tokens($linkClassName), static fn (string $class): bool => '' !== $class)),
        );
    }

    /** @return array{classes: list<string>, anchor: string, linked: bool, leafMarker: string, linkClasses: list<string>}|null */
    public function imageFigure(string $path): ?array
    {
        return $this->imageFigures[$path] ?? null;
    }

    public function ensureImageWrapperMarker(string $path): string
    {
        return $this->imageWrapperMarkers[$path] ??= $this->allocatePathMarker('semantic', $path);
    }

    public function imageWrapperMarker(string $path): string
    {
        return $this->imageWrapperMarkers[$path] ?? '';
    }

    /**
     * Record that the image at `$path` now renders in the figure an ancestor
     * (a paragraph or heading holding only that image) was unwrapped into,
     * so the figure carries the ancestor's semantic marker, not one of its own.
     */
    public function recordUnwrappedImageCarrier(string $path, string $marker): void
    {
        if ( '' !== $path && '' !== $marker ) {
            $this->unwrappedImageCarriers[$path] = $marker;
        }
    }

    public function unwrappedImageCarrierMarker(string $path): string
    {
        return $this->unwrappedImageCarriers[$path] ?? '';
    }

    /** @var array<string, true> Source paths whose wrappers received host-collision identity. */
    private array $hostClassCarriers = array();

    public function recordHostClassCarrier(string $path): void
    {
        $this->hostClassCarriers[$path] = true;
    }

    public function hasHostClassCarrier(string $path): bool
    {
        return isset($this->hostClassCarriers[$path]);
    }

    public function ensureSemanticMarker(string $path): string
    {
        return $this->semanticMarkers[$path] ??= $this->allocatePathMarker('semantic', $path);
    }

    public function semanticMarker(string $path): string
    {
        return $this->semanticMarkers[$path] ?? '';
    }

    /** The source element a semantic marker was allocated for, if still addressable. */
    public function semanticSourceElement(string $marker): ?DOMElement
    {
        $path = array_search($marker, $this->semanticMarkers, true);
        return false === $path ? null : $this->authorStyles?->sourceElementAtPath((string) $path);
    }

    public function ensureRichTextMarker(string $path): string
    {
        return $this->richTextMarkers[$path] ??= $this->allocatePathMarker('richtext', $path);
    }

    public function richTextMarker(string $path): string
    {
        return $this->richTextMarkers[$path] ?? '';
    }

    public function hasRichTextMarkers(): bool
    {
        return array() !== $this->richTextMarkers;
    }

    /**
     * The source element at this path became a block of its own (a text-only
     * span emitted as its paragraph), so author rules address it through a
     * block-level semantic marker instead of a carrier or RichText hook.
     */
    public function adoptAsSemanticBlock(string $path): string
    {
        unset($this->richTextMarkers[$path], $this->inlineLayoutCarrierPaths[$path]);
        $marker = $this->ensureSemanticMarker($path);
        // An earlier pass may have withheld this carrier while it was still
        // routed as an inline layout carrier or RichText run; as a block of
        // its own it carries subject classes, so subject arms cover it.
        unset($this->withheldSubjectCarriers['semantic'][$marker]);
        return $marker;
    }

    public function markInlineLayoutCarrierPath(string $path): void
    {
        $this->inlineLayoutCarrierPaths[$path] = true;
    }

    public function isInlineLayoutCarrierPath(string $path): bool
    {
        return isset($this->inlineLayoutCarrierPaths[$path]);
    }

    /** @var array<string, \DOMElement> */
    private array $authoredControlCandidates = array();

    public function recordAuthoredControlCandidate(\DOMElement $element): void
    {
        $this->authoredControlCandidates[$element->getNodePath() ?? ''] = $element;
    }

    /** @var array<string, true> */
    private array $retainedAuthoredControls = array();

    public function isRetainedAuthoredControl(string $path): bool
    {
        return isset($this->retainedAuthoredControls[$path]);
    }

    /** Reconcile speculative form representations against the emitted tree. */
    public function reconcileRetainedControls(string $markup): void
    {
        if ('' === $markup) return;
        foreach ($this->authoredControlCandidates as $path => $element) {
            $marker = $this->controlMarkers[$path] ?? '';
            if ('' !== $marker && str_contains($markup, $marker)) {
                unset($this->retainedSourcePaths[$path]);
                continue;
            }
            $this->retainedAuthoredControls[$path] = true;
            foreach ($element->getElementsByTagName('*') as $descendant) {
                $this->markRetainedSourcePath($descendant->getNodePath() ?? '');
            }
        }
    }

    public function markRetainedSourcePath(string $path): void
    {
        $this->retainedSourcePaths[$path] = true;
    }

    /**
     * Run a conversion whose elements the document converts again, dropping
     * the retained paths it marked. The second conversion marks its own, so
     * both start from the same state and emit the same carrier classes.
     *
     * @template T
     * @param callable(): T $conversion
     * @return T
     */
    public function withoutRetainingSourcePaths(callable $conversion): mixed
    {
        $retained = $this->retainedSourcePaths;
        try {
            return $conversion();
        } finally {
            $this->retainedSourcePaths = $retained;
        }
    }

    public function isRetainedSourcePath(string $path): bool
    {
        return isset($this->retainedSourcePaths[$path]);
    }

    public function hasRetainedSourcePaths(): bool
    {
        return array() !== $this->retainedSourcePaths;
    }

    /**
     * Record a source element core/navigation renders in one of the
     * NAVIGATION_* roles. `$rendersSourceSiblings` seeds item provenance;
     * lists start root-owned and can subsequently move into an overlay.
     */
    public function markNavigationSource(DOMElement $element, string $role, bool $rendersSourceSiblings = true): void
    {
        $path = $element->getNodePath() ?? '';
        if ( '' !== $path ) {
            $this->navigationSourcePaths[$role][$path] = $rendersSourceSiblings;
        }
    }

    public function isNavigationSourcePath(string $path, string $role): bool
    {
        return isset($this->navigationSourcePaths[$role][$path]);
    }

    /** Whether a recorded navigation list has a path below this one. */
    public function mayWrapNavigationList(string $path): bool
    {
        foreach ( $this->navigationSourcePaths[self::NAVIGATION_LIST_HOST] ?? array() as $list => $rendersSourceSiblings ) {
            if ( str_starts_with((string) $list, $path . '/') ) {
                return true;
            }
        }
        return false;
    }

    /** Record a source menu whose navigation also serves an absorbed equivalent copy. */
    public function markMergedDeviceNavigationSource(DOMElement $element): void
    {
        $path = $element->getNodePath() ?? '';
        if ( '' !== $path ) {
            $this->mergedDeviceNavigationPaths[$path] = true;
        }
    }

    public function isMergedDeviceNavigationSource(string $path): bool
    {
        return isset($this->mergedDeviceNavigationPaths[$path]);
    }

    /**
     * A source list nested in an item core renders as a navigation item:
     * core renders it as that item's submenu container, never as the
     * navigation's top-level list.
     */
    public function isNavigationSubmenuListSource(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true) ) {
            return false;
        }
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'li' === strtolower($node->tagName) && $this->isNavigationSourcePath($node->getNodePath() ?? '', self::NAVIGATION_ITEM) ) {
                return true;
            }
        }

        return false;
    }

    /** A projected opener owns the root; the source list now owns the inner UL. */
    public function projectNavigationListIntoOverlay(DOMElement $element): void
    {
        $path = $element->getNodePath() ?? '';
        if (isset($this->navigationSourcePaths[self::NAVIGATION_LIST_HOST][$path])) $this->navigationSourcePaths[self::NAVIGATION_LIST_HOST][$path] = false;
    }

    public function navigationListOwnsRoot(string $path): bool
    {
        return true === ($this->navigationSourcePaths[self::NAVIGATION_LIST_HOST][$path] ?? false);
    }

    /**
     * The stable identity for the marker a `>` attribute selector places on
     * the subject's PARENT. It differs from the subject's identity (the bare
     * selector), so the parent and the subject get different marker classes:
     * the projected subject form `:where(.marker)` must not also select the
     * parent, or the child's declarations (`width:100%`) land on the wrapper.
     */
    public static function parentAttributeIdentity(string $selector): string
    {
        // Hash input only (never emitted); the NUL keeps it apart from any real selector text.
        return "parent-of\0" . $selector;
    }

    /**
     * Whether the rendered item's container holds exactly the items of its
     * source list, in source order. Not so when core gathers the items of
     * two source lists into one container: there the last item of the first
     * list has a rendered sibling it had no source sibling for.
     */
    public function navigationListItemRendersSourceSiblings(string $path): bool
    {
        return true === ( $this->navigationSourcePaths[self::NAVIGATION_ITEM][$path] ?? false );
    }

    public function ensureAttributeMarker(string $path, ?string $stableIdentity = null, bool $ancestorContext = false): string
    {
        if ( null !== $stableIdentity ) {
            $this->ancestorContextAttributeIdentities[$path][$stableIdentity] = $ancestorContext
                && ($this->ancestorContextAttributeIdentities[$path][$stableIdentity] ?? true);
            return $this->stableAttributeMarkers[$path][$stableIdentity]
                ??= $this->allocateStableAttributeMarker($stableIdentity);
        }
        return $this->attributeMarkers[$path] ??= $this->allocatePathMarker('attribute', $path);
    }

    private function allocateStableAttributeMarker(string $identity): string
    {
        return ($this->authorStyles
            ?? throw new \LogicException('Author styles have not been installed for selector projection.'))
            ->allocateStableMarker('attribute', $identity);
    }

    /**
     * Whether every semantic marker a path carries comes from a selector
     * whose only data predicate on an ancestor is the device-document gate.
     * That gate is engine evidence the output document still carries, so
     * such a marker records no author state. A RichText marker reaches the
     * subject just as well under the live gate.
     */
    public function marksOnlyThroughDeviceGate(string $path): bool
    {
        if ( '' === $path || '' !== $this->semanticMarker($path) || isset($this->attributeMarkers[$path])
            || array() !== $this->attributeStateMarkers($path) || '' !== $this->rootChildMarker($path)
            || array() === ($this->stableAttributeMarkers[$path] ?? array()) ) {
            return false;
        }
        $deviceGate = '/\[\s*(?:' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '|' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . ')\s*=\s*(?:"[^"\r\n]*"|\'[^\'\r\n]*\')\s*\]/i';
        foreach ( array_keys($this->stableAttributeMarkers[$path]) as $identity ) {
            if ( true !== ($this->ancestorContextAttributeIdentities[$path][$identity] ?? false)
                || ! preg_match($deviceGate, (string) $identity)
                || preg_match('/\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=|\s*\])/i', (string) preg_replace($deviceGate, '', (string) $identity)) ) {
                return false;
            }
        }
        return true;
    }

    public function attributeMarker(string $path, ?string $stableIdentity = null): string
    {
        if ( null !== $stableIdentity ) {
            return $this->stableAttributeMarkers[$path][$stableIdentity] ?? '';
        }
        return $this->attributeMarkers[$path] ?? (array_values($this->stableAttributeMarkers[$path] ?? array())[0] ?? '');
    }

    /** @param list<string> $markers */
    public function installRuntimeAttributeSelectorMarkers(string $selector, array $markers): void
    {
        $this->runtimeAttributeSelectorMarkers[$selector] = array_values(array_unique(array_filter($markers)));
    }

    /** @return array<string, list<string>> */
    public function runtimeAttributeSelectorMarkers(): array
    {
        return $this->runtimeAttributeSelectorMarkers;
    }

    public function isRuntimeAttributePath(string $path): bool
    {
        $pathMarkers = array_values(array_filter(array_merge(
            array($this->attributeMarkers[$path] ?? ''),
            array_values($this->stableAttributeMarkers[$path] ?? array())
        )));
        if ( array() === $pathMarkers ) {
            return false;
        }

        foreach ( $this->runtimeAttributeSelectorMarkers as $runtimeMarkers ) {
            if ( array() !== array_intersect($pathMarkers, $runtimeMarkers) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The marker every id-carrying match of an attribute-ancestry rule shares.
     *
     * It is a class-only marker (sourceProjectionMarkersForPath()): these
     * matches keep their id, so it must not change how they lower. It differs
     * from the marker of the rule's matches without an id, which does take
     * part in lowering, so that IdSubjectMarkers can tell whether each of its
     * carriers is an element the ids reach.
     */
    public function ensureIdSubjectMarker(string $path, string $selector): void
    {
        // Hash input only, like parentAttributeIdentity().
        $this->idSubjectMarkers[$path][$selector] ??= $this->allocateStableAttributeMarker("id-in\0" . $selector);
    }

    public function idSubjectMarker(string $path, string $selector): string
    {
        return $this->idSubjectMarkers[$path][$selector] ?? '';
    }

    /**
     * Records a subject that an attribute-ancestry rule can bind by its own id
     * (`:where(#id)`) instead of by a marker class. The editor canvas renders
     * a block's id as `block-<clientId>`, so such a subject needs its editor
     * anchor class there whatever its tag.
     */
    public function bindByOwnId(string $path): void
    {
        if ( '' !== $path ) {
            $this->idBoundPaths[$path] = true;
        }
    }

    public function isBoundByOwnId(string $path): bool
    {
        return isset($this->idBoundPaths[$path]);
    }

    /** Records an id whose source element keeps only its editor anchor class in the output. */
    public function releaseId(string $id): void
    {
        $this->releasedIds[$id] = true;
    }

    /** @return array<string, true> */
    public function releasedIds(): array
    {
        return $this->releasedIds;
    }

    /** Records an author selector whose data predicates stay live in the output. */
    public function retainRuntimeOwnedSelector(string $selector): void
    {
        $this->runtimeOwnedSelectors[trim($selector)] = true;
    }

    public function retainsRuntimeOwnedSelector(string $selector): bool
    {
        return isset($this->runtimeOwnedSelectors[trim($selector)]);
    }

    public function installAttributeNegationMarker(string $selector, string $marker): void
    {
        $this->attributeNegationMarkers[$selector] = $marker;
    }

    public function attributeNegationMarker(string $selector): string
    {
        return $this->attributeNegationMarkers[$selector] ?? '';
    }

    /** @return array<string,string> */
    public function attributeNegationMarkers(): array
    {
        return $this->attributeNegationMarkers;
    }

    /** @param array<string, string> $conditions Condition text => state class; empty records a decision not to project. */
    public function installAttributeStateProjectionConditions(string $selector, array $conditions): void
    {
        $this->nonemptyAttributeStateProjections += (int) (array() !== $conditions) - (int) ! empty($this->attributeStateProjectionConditions[$selector]);
        $this->attributeStateProjectionConditions[$selector] = $conditions;
    }

    public function hasAttributeStateProjectionDecision(string $selector): bool
    {
        return isset($this->attributeStateProjectionConditions[$selector]);
    }

    /** @return array<string, string> */
    public function attributeStateProjectionConditions(string $selector): array
    {
        return $this->attributeStateProjectionConditions[$selector] ?? array();
    }

    public function hasAttributeStateProjectionConditions(): bool
    {
        return $this->nonemptyAttributeStateProjections > 0;
    }

    /** Records a visit; false when `$path` was already walked for this holder key. */
    public function visitAttributeStateProjectionPath(string $holderKey, string $path): bool
    {
        if ( isset($this->attributeStateProjectionVisits[$holderKey][$path]) ) {
            return false;
        }
        $this->attributeStateProjectionVisits[$holderKey][$path] = true;
        return true;
    }

    public function addAttributeStateProjectionMarker(string $path, string $marker, string $holderKey, string $name = ''): void
    {
        if ( '' !== $name ) {
            $this->attributeStateProjectionNames[$marker] = $name;
        }
        $this->attributeStateProjectionHolders[$holderKey] = true;
        if ( ! in_array($marker, $this->attributeStateProjectionMarkers[$path] ?? array(), true) ) {
            $this->attributeStateProjectionMarkers[$path][] = $marker;
        }
    }

    public function addAttributeStateProjectionCarrier(string $path, string $holderKey): void
    {
        $this->attributeStateProjectionCarriers[$holderKey][$path] = true;
    }

    /** @return list<string> */
    public function attributeStateProjectionCarriers(string $holderKey): array
    {
        return array_keys($this->attributeStateProjectionCarriers[$holderKey] ?? array());
    }

    public function recordAttributeStateProjectionDrop(string $holderKey): void
    {
        $this->droppedAttributeStateProjections[$holderKey] = true;
    }

    public function dropsAttributeStateProjection(string $holderKey): bool
    {
        return isset($this->droppedAttributeStateProjections[$holderKey]);
    }

    public function pairAttributeStateProjectionMarker(string $marker): void
    {
        $this->pairedAttributeStateProjectionMarkers[$marker] = true;
    }

    /**
     * The state classes a host needs when it keeps some of its source's
     * attributes: the authored selector already matches on those alone.
     *
     * @param \Closure(string): bool $carries
     * @return list<string>
     */
    public function attributeStateProjectionMarkersForHost(string $path, \Closure $carries): array
    {
        return array_values(array_filter(
            $this->attributeStateProjectionMarkers($path),
            fn (string $marker): bool => isset($this->pairedAttributeStateProjectionMarkers[$marker])
                || ! $carries($this->attributeStateProjectionNames[$marker] ?? '')
        ));
    }

    public function hasAttributeStateProjectionHolder(string $holderKey): bool
    {
        return isset($this->attributeStateProjectionHolders[$holderKey]);
    }

    /**
     * Class-only markers: emitted on the rendered element's className, never
     * consulted for wrapper preservation or layout ownership.
     *
     * @return list<string>
     */
    public function attributeStateProjectionMarkers(string $path): array
    {
        return $this->attributeStateProjectionMarkers[$path] ?? array();
    }

    /** @param \Closure(): bool $resolve */
    public function scriptWritesAttribute(string $name, \Closure $resolve): bool
    {
        return $this->scriptWrittenAttributes[$name] ??= $resolve();
    }

    public function addAttributeStateMarker(string $path, string $marker): void
    {
        $this->attributeStateMarkers[$path][] = $marker;
    }

    /** @return list<string> */
    public function attributeStateMarkers(string $path): array
    {
        return $this->attributeStateMarkers[$path] ?? array();
    }

    /** @return list<string> Attribute-identity and attribute-state classes owned by selector projection. */
    public function sourceAttributeSelectorMarkers(string $path): array
    {
        return array_values(array_unique(array_filter(array_merge(
            array($this->attributeMarkers[$path] ?? ''),
            array_values($this->stableAttributeMarkers[$path] ?? array()),
            $this->attributeStateMarkers($path)
        ))));
    }

    public function ensureRootChildMarker(string $path): string
    {
        return $this->rootChildMarkers[$path] ??= $this->allocatePathMarker('root-child', $path);
    }

    public function rootChildMarker(string $path): string
    {
        return $this->rootChildMarkers[$path] ?? '';
    }

    public function ensureMediaTextImageMarker(string $path): string
    {
        return '' === $path ? '' : ($this->mediaTextImageMarkers[$path] ??= $this->allocatePathMarker('media-text-image', $path));
    }

    public function mediaTextImageMarker(string $path): string
    {
        return $this->mediaTextImageMarkers[$path] ?? '';
    }

    /** @return list<string> */
    public function semanticMarkersForElement(DOMElement $element): array
    {
        $path = SourceDom::sourceElementIdentity($element);
        return $this->semanticMarkersForPath($path);
    }

    public function hasSemanticMarker(DOMElement $element): bool
    {
        return array() !== $this->semanticMarkersForElement($element);
    }

    /** @return list<string> */
    public function semanticMarkersForPath(string $path): array
    {
        // A semantic carrier also carries the kind's role class and its
        // source's subject classes, so a rule arm that has to stay off carriers
        // excludes them through one constant class, and a context-free arm
        // reaches them without enumerating every carrier's marker.
        return array_values(array_filter(array_merge(
            $this->semanticCarrierClasses($this->semanticMarker($path), $path),
            array($this->attributeMarkers[$path] ?? ''),
            array_values($this->stableAttributeMarkers[$path] ?? array()),
            $this->attributeStateMarkers($path),
            array($this->rootChildMarker($path))
        ), static fn (string $marker): bool => '' !== $marker));
    }

    /**
     * All projection classes written onto a source element in emitted markup.
     * Keep this separate from semanticMarkersForPath(): attribute-state classes
     * must not affect wrapper preservation or layout ownership decisions.
     *
     * @return list<string>
     */
    public function sourceProjectionMarkersForPath(string $path): array
    {
        return array_values(array_unique(array_filter(array_merge(
            $this->semanticMarkersForPath($path),
            $this->attributeStateProjectionMarkers($path),
            array_values($this->idSubjectMarkers[$path] ?? array())
        ))));
    }

    /**
     * The table's engine marker. A table converted from the engine's own saved
     * markup already carries one on its figure, and keeping it is what makes
     * that conversion a fixed point: allocating again would re-seed from a page
     * that gained the figure, and the collision check would see the table's own
     * previous marker as taken and step the counter on every pass.
     */
    public function ensureTableMarker(string $path, ?\DOMElement $table = null): string
    {
        return $this->tableMarkers[$path] ??= self::existingTableMarker($table) ?? $this->allocatePathMarker('table', $path);
    }

    private static function existingTableMarker(?\DOMElement $table): ?string
    {
        $figure = $table?->parentNode;
        foreach (array($table, $figure) as $carrier) {
            if ( ! $carrier instanceof \DOMElement ) {
                continue;
            }
            if ( 1 === preg_match('/(?:^|\s)(blocks-engine-table-[a-f0-9]{12}-\d+)(?:\s|$)/', $carrier->getAttribute('class'), $match) ) {
                return $match[1];
            }
        }
        return null;
    }

    public function tableMarker(string $path): string
    {
        return $this->tableMarkers[$path] ?? '';
    }

    /** @param Closure(): bool $resolve */
    public function tableRepresentable(int $tableId, Closure $resolve): bool
    {
        return $this->tableRepresentability[$tableId] ??= $resolve();
    }

    /** @param Closure(): array<int, string> $buildPaths */
    public function tableDescendantPath(int $tableId, int $elementId, Closure $buildPaths): string
    {
        $paths = $this->tableDescendantPaths[$tableId] ??= $buildPaths();
        return $paths[$elementId] ?? '';
    }

    /**
     * Follow source elements whose node path changed after selector preparation
     * recorded facts about them: removing one element renumbers its siblings.
     *
     * @param array<string, string|null> $moves Recorded path => current path, null for a removed element.
     */
    public function moveSourcePaths(array $moves): void
    {
        foreach ( array(
            &$this->buttonPresentationPaths, &$this->buttonLabelPaths, &$this->controlMarkers, &$this->controlPaths, &$this->supersededControlPaths,
            &$this->semanticMarkers, &$this->attributeMarkers, &$this->idSubjectMarkers, &$this->idBoundPaths,
            &$this->stableAttributeMarkers, &$this->ancestorContextAttributeIdentities,
            &$this->attributeStateMarkers, &$this->attributeStateProjectionMarkers, &$this->rootChildMarkers,
            &$this->tableMarkers, &$this->accordionItemPaths, &$this->richTextMarkers, &$this->inlineLayoutCarrierPaths,
        ) as &$byPath ) {
            $byPath = self::movedPaths($byPath, $moves);
        }
        unset($byPath);
        foreach ( $this->attributeStateProjectionVisits as $holder => $visits ) {
            $this->attributeStateProjectionVisits[$holder] = self::movedPaths($visits, $moves);
        }
        $this->tableDescendantPaths = array();
        $this->authorStyles?->forgetSourcePaths();
    }

    /**
     * @template T
     * @param array<string, T> $byPath
     * @param array<string, string|null> $moves
     * @return array<string, T>
     */
    private static function movedPaths(array $byPath, array $moves): array
    {
        $moved = array();
        foreach ( $byPath as $path => $fact ) {
            $current = array_key_exists($path, $moves) ? $moves[$path] : $path;
            if ( null !== $current ) $moved[$current] = $fact;
        }
        return $moved;
    }

    /**
     * A per-element marker named from the source element's context (see
     * AuthorStyleAnalysis::allocateContextMarker()), so the same element under
     * the same author CSS projects the same class on every page.
     */
    private function allocatePathMarker(string $kind, string $path): string
    {
        return ($this->authorStyles
            ?? throw new \LogicException('Author styles have not been installed for selector projection.'))
            ->allocateContextMarker($kind, $path);
    }

    /**
     * @param array<mixed> $attrs
     * @return array<mixed>
     */
    public function withRichTextCarrierAttrs(array $attrs): array
    {
        foreach ( $attrs as $key => $value ) {
            if ( is_string($value) ) {
                $attrs[$key] = $this->withRichTextCarrierClasses($value);
            } elseif ( is_array($value) ) {
                $attrs[$key] = $this->withRichTextCarrierAttrs($value);
            }
        }
        return $attrs;
    }

    /**
     * Whether a direct child needs a semantic carrier of its own. Attribute
     * markers are classes an inline element keeps inside RichText, so they
     * leave the phrasing run one paragraph.
     */
    public function hasSemanticCarrierChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && '' !== $this->semanticMarker(SourceDom::sourceElementIdentity($child)) ) {
                return true;
            }
        }

        return false;
    }

    public function hasSemanticMarkedChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->hasSemanticMarker($child) ) {
                return true;
            }
        }

        return false;
    }
}
