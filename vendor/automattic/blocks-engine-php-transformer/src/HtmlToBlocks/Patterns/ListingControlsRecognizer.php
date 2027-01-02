<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SchemaProductEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMDocument;
use DOMElement;
use WeakMap;

/**
 * Recognizes the controls that narrow, order, or count a repeated listing.
 *
 * A listing is a container of repeated item cards. Its controls are found by
 * evidence about those cards rather than by vocabulary alone:
 *
 * - `facet`: an option group (a `select`, sibling buttons that share one
 *   `data-*` attribute name, or same-named radios/checkboxes) whose option values
 *   partition the cards. A card carries an option's value as the text of one
 *   of its leaves, a segment of one of its class tokens, or a `data-*` value.
 *   Explicit checkbox facets also qualify without card partition evidence,
 *   including on one-item and empty collections.
 * - `range`: a slider or numeric bound inputs that constrain the cards' prices.
 * - `sort`: a `select` whose options all read as orderings of the cards. A
 *   popup of such options is a `select` by then (see `sortPopup()`).
 * - `result_count`: a short text whose number is the card count.
 *
 * The region is the common ancestor of the listing and each control's nearest
 * placement. Equivalent placements outside that region still receive bindings.
 * A candidate is claimed only when it does not sit in a sibling branch that
 * holds another listing of the same shape — on a page that repeats one
 * category-group shape, each group's controls are its own.
 * Everything here is provider-neutral evidence: what each control does to
 * the cards and which card carries which value.
 */
final class ListingControlsRecognizer
{
    private const BOUNDARY_TAGS = array( 'body', 'main', 'header', 'footer', 'nav', 'aside', 'html' );
    private const SORT_KEYS = array( 'default', 'popularity', 'rating', 'newest', 'oldest', 'price_asc', 'price_desc', 'name_asc', 'name_desc' );

    /** @var WeakMap<DOMDocument, array<string, bool>>|null Results live only as long as their source document. */
    private static ?WeakMap $numericBoundsByForm = null;

    /**
     * @param list<DOMElement> $cards
     * @param list<float|null> $prices Card prices aligned with `$cards`.
     * @param array<int, true>|null $ownedPlacements Restrict recognition to these already attributed DOM object IDs.
     * @return array{region: DOMElement, controls: list<array<string,mixed>>, card_facets: list<array<string,string>>}|null
     */
    public function recognize(DOMElement $listing, array $cards, array $prices, ?array $ownedPlacements = null): ?array
    {
        if (++$this->attempts > 32 || count($cards) > 256) return null;
        if ( $this->containsChrome($listing) ) {
            return null;
        }
        $scope = $listing;
        for ( $node = $listing->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $scope = $node;
            if ( in_array(strtolower($node->tagName), self::BOUNDARY_TAGS, true) ) {
                break;
            }
        }
        if ( $scope === $listing ) {
            return null;
        }

        $cardTokens = array_map(fn (DOMElement $card): array => $this->cardTokens($card), $cards);
        $controls = array();
        $cardFacets = array_fill(0, count($cards), array());
        $claimed = array();

        foreach ( $this->optionGroups($scope, $listing) as $group ) {
            if ( isset($claimed[spl_object_id($group['element'])]) ) {
                continue;
            }
            $sort = 'select' === $group['shape'] ? $this->sortOptions($group['options'], $group['element']) : null;
            if ( null !== $sort ) {
                $controls[] = array('kind' => 'sort', 'element' => $group['element'], 'label' => $this->controlLabel($group['element']), 'options' => $sort);
                $claimed[spl_object_id($group['element'])] = true;
                continue;
            }
            $facet = $this->facet($group, $cardTokens);
            if ( null === $facet ) {
                continue;
            }
            $controls[] = $facet;
            $claimed[spl_object_id($group['element'])] = true;
        }

        array_push($controls, ...$this->priceRange($scope, $listing, $prices));

        array_push($controls, ...$this->resultCounts($scope, $listing, count($cards)));

        if ( null !== $ownedPlacements ) {
            $controls = array_values(array_filter($controls, static fn (array $control): bool => isset($ownedPlacements[spl_object_id($control['element'])])));
        }

        // Document order is not ownership: responsive copies can precede the
        // controls beside the grid. Compare their common ancestors instead.
        $nearest = array();
        foreach ( $controls as $control ) {
            $key = $this->controlKey($control);
            $ancestor = $this->commonAncestor($listing, $control['element']);
            if ( ! isset($nearest[$key]) || $this->contains($this->commonAncestor($listing, $nearest[$key]['element']), $ancestor) ) {
                $nearest[$key] = $control;
            }
        }

        // Never let an outlying control pull page chrome into the collection.
        // The highest chrome-free ancestor is the limit of safe widening.
        $limit = $listing;
        for ( $node = $listing; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->containsChrome($node) ) {
                break;
            }
            $limit = $node;
            if ( $node === $scope ) {
                break;
            }
        }
        $nearest = array_filter($nearest, fn (array $control): bool => $control['element'] === $limit || $this->contains($limit, $control['element']));
        // Region ownership and placement ownership are separate: once a
        // logical control is accepted, keep all its responsive placements.
        // The publisher declares it once and binds every placement, including
        // outlying modal forms that must not remain standalone form entities.
        $controls = array_values(array_filter($controls, fn (array $control): bool => isset($nearest[$this->controlKey($control)])));
        foreach ( $controls as &$control ) {
            foreach ( $control['card_values'] ?? array() as $cardIndex => $value ) {
                $cardFacets[$cardIndex][$control['key']] = $value;
            }
            unset($control['card_values']);
        }
        unset($control);

        // An empty collection's only evidence would be a zero count, and any
        // "0 likes" or "0 comments" on the page reads the same; it needs a
        // control that selects among products.
        if ( array() === $controls || ( array() === $cards && array('result_count') === array_unique(array_column($controls, 'kind')) ) ) {
            return null;
        }

        $region = $listing;
        foreach ( $nearest as $control ) {
            $region = $this->commonAncestor($region, $control['element']);
        }

        return array('region' => $region, 'controls' => $controls, 'card_facets' => $cardFacets);
    }

    /**
     * @return list<array{shape: string, element: DOMElement, options: list<array{value: string, label: string}>}>
     */
    private function optionGroups(DOMElement $scope, DOMElement $listing): array
    {
        $groups = array();
        $radios = array();
        foreach ( $scope->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || $this->contains($listing, $element) || self::inSearchContext($element) || $this->inSubmissionForm($element) || $this->inSiblingListingBranch($listing, $element) ) {
                continue;
            }
            $tag = strtolower($element->tagName);
            if ( 'select' === $tag && ! $element->hasAttribute('multiple') ) {
                $options = array();
                foreach ( $element->getElementsByTagName('option') as $option ) {
                    $label = $this->text($option);
                    $options[] = array('value' => $option->hasAttribute('value') ? SourceDom::attr($option, 'value') : $label, 'label' => $label);
                }
                if ( count($options) >= 2 && ! $this->inSiblingListingBranch($listing, $element) ) {
                    $groups[] = array('shape' => 'select', 'element' => $element, 'options' => $options);
                }
                continue;
            }
            if ( 'input' === $tag && in_array(strtolower(SourceDom::attr($element, 'type')), array('radio', 'checkbox'), true) && '' !== SourceDom::attr($element, 'name') ) {
                // Choices inside product cards select items, not facets of
                // this listing, even in a differently shaped alternate view.
                if ( $this->inProductCollectionCard($element) ) {
                    continue;
                }
                $label = SourceDom::associatedLabel($element);
                // Same-named inputs in separate responsive forms/fieldsets
                // are candidates, not one document-wide option group.
                $owner = $scope;
                for ( $node = $element->parentNode; $node instanceof DOMElement && $node !== $scope; $node = $node->parentNode ) {
                    if ( in_array(strtolower($node->tagName), array('fieldset', 'form', 'details'), true) ) {
                        $owner = $node;
                        break;
                    }
                }
                $groupKey = SourceDom::attr($element, 'name') . ':' . ($owner?->getNodePath() ?? '');
                $radios[$groupKey][] = array('element' => $element, 'option' => array('value' => SourceDom::attr($element, 'value'), 'label' => null !== $label ? $this->text($label) : SourceDom::attr($element, 'value')));
                continue;
            }
            $buttons = $this->dataKeyedButtons($element);
            if ( null !== $buttons && ! $this->inSiblingListingBranch($listing, $element) ) {
                $groups[] = array('shape' => 'buttons', 'element' => $element, 'options' => $buttons);
            }
        }
        foreach ( $radios as $members ) {
            if ( count($members) < 2 && 'checkbox' !== strtolower(SourceDom::attr($members[0]['element'], 'type')) ) {
                continue;
            }
            $container = $members[0]['element'];
            foreach ( $members as $member ) {
                $container = $this->commonAncestor($container, $member['element']);
            }
            if ( $this->inSiblingListingBranch($listing, $container) ) {
                continue;
            }
            $shape = 'checkbox' === strtolower(SourceDom::attr($members[0]['element'], 'type')) ? 'checkboxes' : 'radios';
            $groups[] = array('shape' => $shape, 'element' => $container, 'name' => SourceDom::attr($members[0]['element'], 'name'), 'options' => array_column($members, 'option'));
        }

        return $groups;
    }

    private function inProductCollectionCard(DOMElement $element): bool
    {
        $commerce = new CommerceStructureRecognizer();
        for ( $card = $element->parentNode; $card instanceof DOMElement && $card->parentNode instanceof DOMElement; $card = $card->parentNode ) {
            if ( ! $commerce->isProductGridContainer($card->parentNode) ) {
                continue;
            }
            if ( null !== $commerce->productCardData($card) ) {
                return true;
            }
            // An unpriced item among product cards (a configure-to-order
            // product) is still one of the collection's cards.
            $cards = 0;
            foreach ( $card->parentNode->childNodes as $sibling ) {
                if ( $sibling instanceof DOMElement && $sibling !== $card && null !== $commerce->productCardData($sibling) && ++$cards >= 2 ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Child buttons of `$element` that all carry one `data-*` attribute with
     * distinct values: a button group whose values a script reads.
     *
     * @return list<array{value: string, label: string}>|null
     */
    private function dataKeyedButtons(DOMElement $element): ?array
    {
        $buttons = array();
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'button' !== strtolower($child->tagName) && 'button' !== strtolower(SourceDom::attr($child, 'role')) ) {
                return null;
            }
            $buttons[] = $child;
        }
        if ( count($buttons) < 2 ) {
            return null;
        }
        $shared = null;
        foreach ( $buttons as $button ) {
            $names = array();
            foreach ( $button->attributes ?? array() as $attribute ) {
                if ( str_starts_with($attribute->nodeName, 'data-') && '' !== trim($attribute->nodeValue ?? '') ) {
                    $names[] = $attribute->nodeName;
                }
            }
            $shared = null === $shared ? $names : array_values(array_intersect($shared, $names));
        }
        foreach ( $shared ?? array() as $name ) {
            $options = array_map(fn (DOMElement $button): array => array('value' => SourceDom::attr($button, $name), 'label' => $this->text($button)), $buttons);
            if ( count(array_unique(array_column($options, 'value'))) === count($options) ) {
                return $options;
            }
        }

        return null;
    }

    /**
     * @param array{shape: string, element: DOMElement, options: list<array{value: string, label: string}>} $group
     * @param list<list<string>> $cardTokens
     * @return array<string,mixed>|null
     */
    private function facet(array $group, array $cardTokens): ?array
    {
        $options = array();
        $cardValues = array();
        $matchedOptions = 0;
        foreach ( $group['options'] as $option ) {
            $needle = $this->normalize($option['value']);
            $matches = array();
            foreach ( $cardTokens as $cardIndex => $tokens ) {
                if ( '' !== $needle && in_array($needle, $tokens, true) ) {
                    if ( isset($cardValues[$cardIndex]) ) {
                        return null;
                    }
                    $matches[] = $cardIndex;
                }
            }
            if ( array() === $matches ) {
                if ( $this->isResetOption($option) ) {
                    $options[] = $option + array('reset' => true);
                    continue;
                }
            } else {
                ++$matchedOptions;
                foreach ( $matches as $cardIndex ) {
                    $cardValues[$cardIndex] = $option['value'];
                }
            }
            $options[] = $option;
        }
        // A group whose only options reset the listing selects nothing, such
        // as a lone valueless disclosure checkbox.
        if ( array() === array_filter($options, static fn (array $option): bool => ! isset($option['reset'])) ) {
            return null;
        }
        // Explicit checkbox filters remain meaningful on a one-item or empty
        // collection, where partitioning two cards is impossible.
        $explicitFacet = 'checkboxes' === $group['shape'];
        if ( ! $explicitFacet && ($matchedOptions < 2 || count($cardValues) * 2 < count($cardTokens)) ) {
            return null;
        }
        $label = $this->controlLabel($group['element']);
        if ( '' === $label ) {
            $name = $group['name'] ?? SourceDom::attr($group['element'], 'name');
            $label = (string) preg_replace('/^.*[.\[\]]([^.[\]]+)\]?$/', '$1', $name);
        }
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', $this->normalize($label)), '_');
        // A facet needs a name both to show shoppers and to key its attribute.
        if ( '' === $key ) {
            return null;
        }
        ksort($cardValues);

        return array(
            'kind'        => 'facet',
            'element'     => $group['element'],
            'shape'       => $group['shape'],
            'key'         => $key,
            'label'       => $label,
            'role'        => preg_match('/\b(categor|collection|department|type|kind)/i', $label) ? 'category' : 'attribute',
            'options'     => $options,
            'card_values' => $cardValues,
        );
    }

    /**
     * Whether a candidate control sits in a sibling branch that holds another
     * listing of the same shape, making it that listing's control. The scope
     * widens past the listing's own ancestors, so on a page that repeats one
     * category-group shape (heading, count, grid), every group's controls are
     * in range; without this check a grid whose own count label does not match
     * its card count would take the first matching label anywhere in scope —
     * one inside a sibling group's branch — and two listings would bind the
     * same block, which the site plan rejects as ambiguous. Take the common
     * ancestor of the listing and the candidate, then the child of that
     * ancestor on the candidate's side: when that branch holds an element with
     * the same tag name and class attribute as the listing — a peer listing —
     * the candidate is not this listing's.
     */
    private int $attempts = 0;

    /** @var \SplObjectStorage<DOMElement,\SplObjectStorage<DOMElement,bool>>|null */
    private ?\SplObjectStorage $peerBranches = null;

    /** @var \SplObjectStorage<DOMElement,bool>|null */
    private ?\SplObjectStorage $submissionForms = null;

    private function inSiblingListingBranch(DOMElement $listing, DOMElement $candidate): bool
    {
        $ancestor = $this->commonAncestor($listing, $candidate);
        if ( $ancestor === $listing || $ancestor === $candidate ) {
            return false;
        }
        $branch = $candidate;
        while ( $branch->parentNode instanceof DOMElement && $branch->parentNode !== $ancestor ) {
            $branch = $branch->parentNode;
        }
        if ( ! $branch instanceof DOMElement ) {
            return false;
        }
        $cache = $this->peerBranches ??= new \SplObjectStorage();
        if (!isset($cache[$listing])) $cache[$listing] = new \SplObjectStorage();
        $branches = $cache[$listing];
        if (isset($branches[$branch])) return $branches[$branch];
        return $branches[$branch] = $this->branchContainsPeer($branch, $listing);
    }

    private function branchContainsPeer(DOMElement $branch, DOMElement $listing): bool
    {
        $tag = strtolower($listing->tagName);
        $class = $listing->getAttribute('class');
        if ($branch !== $listing && strtolower($branch->tagName) === $tag && $branch->getAttribute('class') === $class) return true;
        foreach ($branch->getElementsByTagName($tag) as $element) {
            if ($element !== $listing && $element->getAttribute('class') === $class) {
                return true;
            }
        }

        return false;
    }

    /** @param array{value: string, label: string} $option */
    private function isResetOption(array $option): bool
    {
        return in_array($this->normalize($option['value']), array( '', 'all', 'any', '*' ), true)
            || (bool) preg_match('/^(all|any|every)\b/i', $option['label']);
    }

    /**
     * @param list<array{value: string, label: string}> $options
     * @return list<array{value: string, label: string, order?: string}>|null
     */
    private function sortOptions(array $options, DOMElement $select): ?array
    {
        $sorted = array();
        foreach ( $options as $option ) {
            // Machine values are independent of the storefront's language.
            $order = $this->sortOrder($option['value']) ?? $this->sortOrder($option['label']);
            if ( null === $order && ! preg_match('/sort|order/i', SourceDom::attr($select, 'name')) ) {
                return null;
            }
            $sorted[] = null === $order ? $option : $option + array('order' => $order);
        }
        $orders = array_column($sorted, 'order');
        if ( ! preg_match('/sort|order/i', SourceDom::attr($select, 'name')) && count(array_unique($orders)) < 2 ) {
            return null;
        }

        return $sorted;
    }

    /**
     * The orderings a button's popup offers: a menu, a listbox or one radio
     * group, and nothing else to choose, fill in or follow. At least two
     * different orderings and more known than unknown ones keep other menus
     * out; a provider decides about the unknown ones.
     *
     * @return array{panel: DOMElement, options: list<array{value: string, label: string}>, selected: int}|null
     */
    public function sortPopup(DOMElement $trigger): ?array
    {
        $id = self::controlledId($trigger);
        $panel = '' !== $id ? $this->elementById($trigger, $id) : null;
        if ( null === $panel || $panel === $trigger || $this->contains($panel, $trigger) || $this->contains($trigger, $panel) ) {
            return null;
        }
        $choices = $this->popupChoices($panel);
        $orders = array_filter(array_map(fn (array $option): ?string => $this->sortOrder($option['value']) ?? $this->sortOrder($option['label']), $choices['options']));

        return count(array_unique($orders)) >= 2 && count($orders) * 2 > count($choices['options']) ? array('panel' => $panel) + $choices : null;
    }

    /** Whether a control beside a listing is that listing's own, not another listing's or a search's. */
    public function controlBelongsToListing(DOMElement $listing, DOMElement $control): bool
    {
        $scope = $listing;
        for ( $node = $listing; $node instanceof DOMElement && ! $this->containsChrome($node); $node = $node->parentNode ) {
            $scope = $node;
            if ( in_array(strtolower($node->tagName), self::BOUNDARY_TAGS, true) ) {
                break;
            }
        }

        return $this->contains($scope, $control) && ! $this->contains($listing, $control) && ! self::inSearchContext($control) && ! $this->inSiblingListingBranch($listing, $control);
    }

    /** The id of the one popup a button opens, or ''. */
    public static function controlledId(DOMElement $element): string
    {
        if ( 'button' !== strtolower($element->tagName) && ! in_array(strtolower(SourceDom::attr($element, 'role')), array('button', 'combobox'), true) ) {
            return '';
        }
        foreach ( array('commandfor', 'popovertarget', 'aria-controls') as $name ) {
            $id = trim(SourceDom::attr($element, $name));
            if ( '' !== $id ) {
                return $id;
            }
        }

        return '';
    }

    private function elementById(DOMElement $context, string $id): ?DOMElement
    {
        foreach ( $context->ownerDocument?->getElementsByTagName('*') ?? array() as $element ) {
            if ( $id === $element->getAttribute('id') ) {
                return $element;
            }
        }

        return null;
    }

    /**
     * The single choice a popup offers. Its values are the options' own, else
     * what tells their ids apart, else their labels.
     *
     * @return array{options: list<array{value: string, label: string}>, selected: int}
     */
    private function popupChoices(DOMElement $panel): array
    {
        $none = array('options' => array(), 'selected' => 0);
        $items = array();
        $inputs = array();
        foreach ( $panel->getElementsByTagName('*') as $element ) {
            $tag = strtolower($element->tagName);
            if ( in_array($tag, array('select', 'textarea'), true) || ('a' === $tag && ! in_array(trim(SourceDom::attr($element, 'href')), array('', '#'), true)) ) {
                return $none;
            }
            if ( 'input' === $tag ) {
                $inputs[] = $element;
            } elseif ( in_array(strtolower(SourceDom::attr($element, 'role')), array('option', 'menuitem', 'menuitemradio'), true) ) {
                $items[] = $element;
            }
        }
        if ( array() !== $inputs ) {
            $names = array_unique(array_map(static fn (DOMElement $input): string => 'radio' === strtolower(SourceDom::attr($input, 'type')) ? SourceDom::attr($input, 'name') : '', $inputs));
            if ( array() !== $items || 1 !== count($names) || '' === $names[array_key_first($names)] ) {
                return $none;
            }
            $items = $inputs;
        }
        if ( count($items) < 2 ) {
            return $none;
        }
        $ids = array_map(static fn (DOMElement $item): string => SourceDom::attr($item, 'id'), $items);
        $shared = strlen($ids[0]);
        foreach ( $ids as $id ) {
            $shared = min($shared, strspn($ids[0] ^ $id, "\0"));
        }
        // Whole words only: `sort-price_asc` and `sort-price_desc` differ after `sort-`.
        $shared = strlen((string) preg_replace('/[^-:.]*$/', '', substr($ids[0], 0, $shared)));
        $options = array();
        $selected = 0;
        foreach ( $items as $index => $item ) {
            $caption = array() !== $inputs ? SourceDom::associatedLabel($item, true) : $item;
            $label = null !== $caption ? $this->text($caption) : '';
            $label = '' !== $label ? $label : trim(SourceDom::attr($item, 'aria-label'));
            if ( '' === $label ) {
                return $none;
            }
            $value = SourceDom::attr($item, 'value');
            $value = '' !== $value ? $value : SourceDom::attr($item, 'data-value');
            $value = '' !== $value ? $value : substr($ids[$index], $shared);
            $options[] = array('value' => '' !== $value ? $value : $label, 'label' => $label);
            if ( $item->hasAttribute('checked') || 'true' === SourceDom::attr($item, 'aria-checked') || 'true' === SourceDom::attr($item, 'aria-selected') ) {
                $selected = $index;
            }
        }

        return array('options' => $options, 'selected' => $selected);
    }

    private function sortOrder(string $text): ?string
    {
        $text = str_replace('_', ' ', $this->normalize($text));
        $order = match (true) {
            str_contains($text, 'price') && (bool) preg_match('/high\W*(to|-|→)\W*low|desc|highest|most expensive/', $text) => 'price_desc',
            str_contains($text, 'price') && (bool) preg_match('/low\W*(to|-|→)\W*high|asc|lowest|cheapest/', $text) => 'price_asc',
            (bool) preg_match('/\bz\W*(to|-|→)\W*a\b/', $text) => 'name_desc',
            (bool) preg_match('/\b(title|name)\b.*desc/', $text) => 'name_desc',
            (bool) preg_match('/\b(title|name)\b.*asc|\bname\b|\ba\W*(to|-|→)\W*z\b|alphabet/', $text) => 'name_asc',
            (bool) preg_match('/\b(date|created)\b.*asc|\boldest\b/', $text) => 'oldest',
            (bool) preg_match('/\b(new|newest|latest|recent|date|created)\b/', $text) => 'newest',
            (bool) preg_match('/\b(popular|popularity|best.?sell\w*|trending)\b/', $text) => 'popularity',
            (bool) preg_match('/\b(rating|rated|reviews?)\b/', $text) => 'rating',
            (bool) preg_match('/\b(featured|default|relevance|recommended|manual)\b/', $text) => 'default',
            default => null,
        };

        return in_array($order, self::SORT_KEYS, true) ? $order : null;
    }

    /**
     * @param list<float|null> $prices
     * @return list<array<string,mixed>>
     */
    private function priceRange(DOMElement $scope, DOMElement $listing, array $prices): array
    {
        $known = array_values(array_filter($prices, 'is_float'));
        if ( array() === $known ) {
            return array();
        }
        $ranges = array();
        foreach ( $scope->getElementsByTagName('input') as $input ) {
            if ( 'number' === strtolower(SourceDom::attr($input, 'type')) || null !== self::textNumericBound($input) ) {
                if ( $this->contains($listing, $input) || $this->inSiblingListingBranch($listing, $input) || self::inSearchContext($input) || $this->inSubmissionForm($input) || $input->hasAttribute('disabled') ) {
                    continue;
                }
                $form = $input->parentNode;
                while ( $form instanceof DOMElement && 'form' !== strtolower($form->tagName) ) {
                    $form = $form->parentNode;
                }
                if ( ! $form instanceof DOMElement || ! self::isGetFilterForm($form) ) {
                    continue;
                }
                $label = $this->controlLabel($input);
                $tokens = strtolower((string) preg_replace('/[^a-z]+/i', ' ', SourceDom::attr($input, 'name') . ' ' . $label));
                // Explicit field/bound semantics take priority. Otherwise a
                // numeric endpoint must bracket the observed card prices.
                $bound = self::textNumericBound($input)['bound'] ?? (preg_match('/\b(min|max|from|to|minimum|maximum)\b/', $tokens, $match) ? (in_array($match[1], array('min', 'from', 'minimum'), true) ? 'min' : 'max') : null);
                $price = (bool) preg_match('/\bprice\b/', $tokens);
                $endpoint = SourceDom::attr($input, 'placeholder');
                if ( ! is_numeric($endpoint) ) {
                    $endpoint = SourceDom::attr($input, 'max');
                }
                if ( ! is_numeric($endpoint) ) {
                    $endpoint = SourceDom::attr($input, 'min');
                }
                $numericBound = is_numeric($endpoint) ? ((float) $endpoint <= min($known) && (float) $endpoint < max($known) ? 'min' : ((float) $endpoint >= max($known) && (float) $endpoint > min($known) ? 'max' : null)) : null;
                if ( null === $bound ) {
                    $bound = $numericBound;
                }
                if ( null === $bound || (! $price && $bound !== $numericBound) ) {
                    continue;
                }
                // Do not reinterpret explicitly named non-price fields.
                if ( ! $price && preg_match('/\b(quantity|qty|age|weight|length|width|height|amount)\b/', $tokens) ) {
                    continue;
                }
                $ranges[] = array('kind' => 'range', 'element' => $input, 'key' => 'price:' . $bound, 'field' => 'price', 'label' => $label, 'bound' => $bound);
                continue;
            }
            if ( ! $input instanceof DOMElement || 'range' !== strtolower(SourceDom::attr($input, 'type')) || $this->contains($listing, $input) || $this->inSiblingListingBranch($listing, $input) ) {
                continue;
            }
            $min = SourceDom::attr($input, 'min');
            $max = SourceDom::attr($input, 'max');
            if ( ! is_numeric($min) || ! is_numeric($max) || (float) $min > min($known) || (float) $max < max($known) ) {
                continue;
            }
            $label = $this->controlLabel($input);

            $ranges[] = array(
                'kind'    => 'range',
                'element' => $input,
                'field'   => 'price',
                'label'   => $label,
                'bound'   => preg_match('/\b(min|from|over|at least)\b/i', $label) ? 'min' : 'max',
                'min'     => (float) $min,
                'max'     => (float) $max,
            );
        }

        return $ranges;
    }

    /** GET bounds submit to this page, not to an unrelated workflow. */
    private static function isGetFilterForm(DOMElement $form): bool
    {
        $method = strtolower(trim(SourceDom::attr($form, 'method')));
        $action = trim(SourceDom::attr($form, 'action'));
        return in_array($method, array('', 'get'), true)
            && (in_array($action, array('', '#'), true) || $action === $form->ownerDocument?->documentURI);
    }

    /**
     * Reuse numeric-bound evidence for intent: every free-entry control must
     * belong to an explicit text pair or be adopted by a captured listing.
     */
    public function hasNumericBoundsForForm(DOMElement $form): bool
    {
        $document = $form->ownerDocument;
        if ( null === $document ) {
            return false;
        }
        self::$numericBoundsByForm ??= new WeakMap();
        $path = (string) $form->getNodePath();
        $results = self::$numericBoundsByForm[$document] ?? array();
        if ( array_key_exists($path, $results) ) {
            return $results[$path];
        }
        $results[$path] = $this->recognizeNumericBoundsForForm($form);
        self::$numericBoundsByForm[$document] = $results;
        return $results[$path];
    }

    /**
     * Text fields need both a numeric keyboard hint and numeric endpoint
     * evidence, plus a named bound. Neither a theme wrapper nor a label alone
     * proves that an ordinary text field collects a number.
     *
     * @return array{field: string, bound: string}|null
     */
    private static function textNumericBound(DOMElement $input): ?array
    {
        if ( 'input' !== strtolower($input->tagName)
            || ! in_array(strtolower(SourceDom::attr($input, 'type')), array('', 'text'), true)
            || ! in_array(strtolower(SourceDom::attr($input, 'inputmode')), array('decimal', 'numeric'), true) ) {
            return null;
        }
        $name = strtolower(trim(SourceDom::attr($input, 'name')));
        if ( ! preg_match('/^(.+?)[._\[\-](gte|lte|min|max)\]?$/', $name, $match) ) {
            return null;
        }
        $placeholder = SourceDom::attr($input, 'placeholder');
        $min = SourceDom::attr($input, 'data-min');
        $max = SourceDom::attr($input, 'data-max');
        if ( ! is_numeric($placeholder) && ! (is_numeric($min) && is_numeric($max) && (float) $min <= (float) $max) ) {
            return null;
        }
        return array('field' => $match[1], 'bound' => in_array($match[2], array('gte', 'min'), true) ? 'min' : 'max');
    }

    /** Explicit text bounds do not need a listing runtime to remain native. */
    public function hasTextNumericBoundsForForm(DOMElement $form): bool
    {
        if ( ! self::isGetFilterForm($form) ) {
            return false;
        }
        $pairs = array();
        foreach ( FormRuntimeRequirementAnalyzer::intentControls($form) as $control ) {
            $type = strtolower(SourceDom::attr($control, 'type'));
            if ( in_array(strtolower($control->tagName), array('button', 'select'), true)
                || in_array($type, array('submit', 'reset', 'button', 'image', 'checkbox', 'radio'), true) ) {
                continue;
            }
            $bound = self::textNumericBound($control);
            if ( null === $bound ) {
                return false;
            }
            $pairs[$bound['field']][$bound['bound']] = true;
        }
        return array() !== $pairs
            && array() === array_filter($pairs, static fn (array $bounds): bool => ! isset($bounds['min'], $bounds['max']));
    }

    private function recognizeNumericBoundsForForm(DOMElement $form): bool
    {
        // Reject ordinary forms before inspecting any surrounding grid.
        if ( ! self::isGetFilterForm($form) ) {
            return false;
        }
        $entries = array();
        foreach ( FormRuntimeRequirementAnalyzer::intentControls($form) as $control ) {
            $tag = strtolower($control->tagName);
            $type = strtolower(SourceDom::attr($control, 'type'));
            if ( 'button' === $tag || 'select' === $tag || in_array($type, array('submit', 'reset', 'button', 'image', 'checkbox', 'radio'), true) ) {
                continue;
            }
            $textBound = self::textNumericBound($control);
            if ( 'input' !== $tag || ('number' !== $type && null === $textBound) ) {
                return false;
            }
            $entries[] = $control;
        }
        if ( count($entries) < 2 ) {
            return false;
        }
        // Explicit matching text endpoints establish a bounded filter even
        // without a captured listing. Every entry must belong to a full pair;
        // mixed/unproven numeric fields still require the listing evidence.
        if ( $this->hasTextNumericBoundsForForm($form) ) {
            return true;
        }
        $scope = $form;
        for ( $node = $form->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $scope = $node;
            if ( in_array(strtolower($node->tagName), self::BOUNDARY_TAGS, true) && 'aside' !== strtolower($node->tagName) ) {
                break;
            }
        }
        $commerce = new CommerceStructureRecognizer();
        foreach ( $scope->getElementsByTagName('*') as $grid ) {
            if ( ! $commerce->isProductGridContainer($grid) ) {
                continue;
            }
            $cards = array();
            $prices = array();
            foreach ( $grid->childNodes as $card ) {
                if ( ! $card instanceof DOMElement || null === ($product = $commerce->productCardData($card)) ) {
                    continue;
                }
                $cards[] = $card;
                $digits = SchemaProductEvidence::productPrice($product['price'] ?? '');
                $prices[] = is_numeric($digits) ? (float) $digits : null;
            }
            if ( array() === $cards ) {
                continue;
            }
            // Intent needs only the same price-bound evidence used by the
            // listing path, not facets, sort options, or result counts.
            $bounds = array();
            foreach ( $this->priceRange($scope, $grid, $prices) as $control ) {
                if ( 'range' === $control['kind'] && in_array($control['element'], $entries, true) ) {
                    $bounds[spl_object_id($control['element'])] = $control['bound'];
                }
            }
            if ( count($bounds) === count($entries) && in_array('min', $bounds, true) && in_array('max', $bounds, true) ) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function resultCounts(DOMElement $scope, DOMElement $listing, int $cardCount): array
    {
        $counts = array();
        foreach ( $scope->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || SourceDom::childElementCount($element) > 0 || $this->contains($listing, $element) || in_array(strtolower($element->tagName), array( 'option', 'button', 'label', 'script', 'style' ), true) || $this->inSiblingListingBranch($listing, $element) ) {
                continue;
            }
            if ( preg_match('/^(\d+)\s+\p{L}+(?:\s+\p{L}+)?$/u', $this->text($element), $match) && (int) $match[1] === $cardCount ) {
                $counts[] = array('kind' => 'result_count', 'element' => $element, 'label' => $this->text($element));
            }
        }

        return $counts;
    }

    /** @param array<string,mixed> $control */
    private function controlKey(array $control): string
    {
        return $control['kind'] . ':' . ($control['key'] ?? (isset($control['field']) ? $control['field'] . ':' . $control['bound'] : ''));
    }

    private function containsChrome(DOMElement $region): bool
    {
        foreach ( array_merge(array($region), iterator_to_array($region->getElementsByTagName('*'), false)) as $element ) {
            $kind = ShellLandmarkPolicy::elementLandmarkKind($element);
            if ( in_array($kind, array('header', 'footer', 'nav'), true) && ! ('nav' === $kind && $this->isPager($element)) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A listing's own pager: every link is a page number or a previous/next
     * step, and at least one is a number. It pages the cards, so it belongs
     * to the listing rather than to the page chrome.
     */
    private function isPager(DOMElement $nav): bool
    {
        $numbered = false;
        foreach ( $nav->getElementsByTagName('a') as $link ) {
            $label = $this->normalize($this->text($link));
            if ( preg_match('/^[0-9]+$/', $label) ) {
                $numbered = true;
                continue;
            }
            $step = $label . ' ' . $this->normalize(SourceDom::attr($link, 'aria-label') . ' ' . SourceDom::attr($link, 'rel'));
            if ( ! preg_match('/\b(?:next|prev|previous|first|last)\b|[«‹←»›→]/u', $step) ) {
                return false;
            }
        }
        return $numbered;
    }

    /** @return list<string> */
    private function cardTokens(DOMElement $card): array
    {
        $tokens = array();
        foreach ( array_merge(array($card), iterator_to_array($card->getElementsByTagName('*'), false)) as $element ) {
            if ( ! $element instanceof DOMElement ) {
                continue;
            }
            if ( SourceDom::childElementCount($element) === 0 ) {
                $tokens[] = $this->normalize($this->text($element));
            }
            foreach ( SourceDom::classNames($element) as $class ) {
                $segments = preg_split('/[-_]+/', strtolower($class)) ?: array();
                if ( count($segments) >= 2 ) {
                    array_push($tokens, ...$segments);
                }
            }
            foreach ( $element->attributes ?? array() as $attribute ) {
                if ( str_starts_with($attribute->nodeName, 'data-') ) {
                    $tokens[] = $this->normalize($attribute->nodeValue ?? '');
                }
            }
        }

        return array_values(array_unique(array_filter($tokens, static fn (string $token): bool => '' !== $token)));
    }

    /** @var \SplObjectStorage<\DOMDocument,array<string|int,DOMElement>>|null */
    private ?\SplObjectStorage $labelIds = null;

    private function controlLabel(DOMElement $control): string
    {
        // Only a group's own disclosure/fieldset supplies its caption. Never
        // use a broad ancestor's text as a label.
        for ( $node = $control; $node instanceof DOMElement; $node = $node->parentNode ) {
            $tag = strtolower($node->tagName);
            if ( in_array($tag, array('form', 'body', 'main', 'section'), true) ) {
                break;
            }
            if ( in_array($tag, array('fieldset', 'details'), true) ) {
                foreach ( $node->childNodes as $child ) {
                    if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array('legend', 'summary'), true) ) {
                        return $this->text($child);
                    }
                }
                break;
            }
        }
        $label = SourceDom::associatedLabel($control, true);
        if ( null !== $label ) {
            // A wrapping label's caption excludes the control (and its options).
            $caption = $label->cloneNode(true);
            if ( $caption instanceof DOMElement ) {
                foreach ( iterator_to_array($caption->getElementsByTagName(strtolower($control->tagName))) as $nested ) {
                    $nested->parentNode?->removeChild($nested);
                }
                return $this->text($caption);
            }
        }
        $document = $control->ownerDocument;
        foreach ( SourceDom::tokens(SourceDom::attr($control, 'aria-labelledby')) as $id ) {
            if ( '' === $id ) {
                continue;
            }
            $labelElement = '' !== $id && null !== $document ? $document->getElementById($id) : null;
            if (null === $labelElement && null !== $document) {
                $cache = $this->labelIds ??= new \SplObjectStorage();
                if (!isset($cache[$document])) {
                    $ids = array();
                    foreach ($document->getElementsByTagName('*') as $candidate) {
                        $candidateId = $candidate->getAttribute('id');
                        if ('' !== $candidateId) $ids[$candidateId] ??= $candidate;
                    }
                    $cache[$document] = $ids;
                }
                $labelElement = $cache[$document][$id] ?? null;
            }
            if ( $labelElement instanceof DOMElement ) {
                return $this->text($labelElement);
            }
        }

        return trim(SourceDom::attr($control, 'aria-label'));
    }

    /**
     * A form that asks for the visitor's details (email, phone, password, a file,
     * or free text) submits answers; its choices never filter a listing.
     */
    private function inSubmissionForm(DOMElement $element): bool
    {
        for ( $form = $element->parentNode; $form instanceof DOMElement && 'form' !== strtolower($form->tagName); $form = $form->parentNode );
        if ( ! $form instanceof DOMElement ) {
            return false;
        }
        $cache = $this->submissionForms ??= new \SplObjectStorage();
        if (isset($cache[$form])) return $cache[$form];
        return $cache[$form] = $this->isSubmissionForm($form);
    }

    private function isSubmissionForm(DOMElement $form): bool
    {
        if ( $form->getElementsByTagName('textarea')->length > 0 ) {
            return true;
        }
        foreach ( $form->getElementsByTagName('input') as $input ) {
            if ( in_array(strtolower(SourceDom::attr($input, 'type')), array('email', 'tel', 'password', 'file'), true) ) {
                return true;
            }
        }
        return false;
    }

    /** Search suggestions are not the page's browsable collection. */
    public static function inSearchContext(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'search' === strtolower(SourceDom::attr($node, 'role')) || 'search' === strtolower($node->tagName)
                || preg_match('/(?:^|[\s_-])search(?:[\s_-]|$)/i', SourceDom::attr($node, 'id') . ' ' . SourceDom::attr($node, 'class')) ) {
                return true;
            }
        }
        return false;
    }

    private function commonAncestor(DOMElement $a, DOMElement $b): DOMElement
    {
        $ancestors = new \SplObjectStorage();
        for ($node = $a; $node instanceof DOMElement; $node = $node->parentNode) $ancestors[$node] = true;
        for ($node = $b; $node instanceof DOMElement; $node = $node->parentNode) {
            if (isset($ancestors[$node])) return $node;
        }
        return $a;
    }

    private function contains(DOMElement $ancestor, DOMElement $element): bool
    {
        for ( $node = $element->parentNode; null !== $node; $node = $node->parentNode ) {
            if ( $node === $ancestor ) {
                return true;
            }
        }

        return false;
    }

    private function text(DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($element->textContent ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function normalize(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }
}
