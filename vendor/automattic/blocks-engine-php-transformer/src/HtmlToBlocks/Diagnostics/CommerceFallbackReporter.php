<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SchemaProductEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CustomElementRuntimeDependency;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormControlMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormFallbackFindingContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ListingControlsRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceElementVisibility;
use DOMElement;

/**
 * Additive commerce diagnostics for recognized product grids and cart controls.
 *
 * Layout block output is unchanged. This only appends
 * `html_product_grid_fallback` / `html_commerce_controls_fallback` /
 * `html_cart_view_fallback` findings so a
 * shop provider can materialize products or bind cart runtime. Evidence stays
 * generic (schema.org / structural triad) — never a shop-provider name.
 *
 * @phpstan-type RecognizedListing array{region: DOMElement, controls: list<array<string,mixed>>, card_facets: list<array<string,string>>}
 * @phpstan-type ListingCandidate array{element: DOMElement, products: list<array<string,mixed>>, listing: RecognizedListing|null}
 */
final class CommerceFallbackReporter
{
    private const MAX_CANDIDATES = 100;

    /**
     * Non-gating evidence, resolved separately from unsupported fallbacks.
     * A badge remains inline in the opener block; its source selector is the
     * child hook, not a claim that the span has a block of its own.
     *
     * @return list<array<string,mixed>>
     */
    public function cartOpenerDeclarations(DOMElement $root): array
    {
        $findings = array();
        foreach ( $root->getElementsByTagName('*') as $element ) {
            if ( ! $this->recognizer->isCartOpener($element) ) {
                continue;
            }
            $finding = array(
                'code' => 'commerce_cart_link_detected',
                'severity' => 'info',
                'message' => 'A cart opener can be connected by a shop runtime provider.',
                'selector' => SourceDom::elementSelector($element),
                'binding' => $this->blockBindings->binding(array(), 'commerce_cart_link', array(), $element),
            );
            foreach ( $element->getElementsByTagName('*') as $child ) {
                $identity = $child->getAttribute('id') . ' ' . $child->getAttribute('class');
                foreach ( $child->attributes as $attribute ) {
                    if ( str_starts_with($attribute->name, 'data-') ) {
                        $identity .= ' ' . $attribute->name;
                    }
                }
                if ( 1 === preg_match('/(?<![\p{L}\p{N}])count(?![\p{L}\p{N}])/iu', $identity) ) {
                    $selector = '';
                    foreach ( $child->attributes as $attribute ) {
                        if ( 1 === preg_match('/^data-[a-z0-9_-]*count[a-z0-9_-]*$/i', $attribute->name) ) {
                            $selector = '[' . $attribute->name . ']';
                            break;
                        }
                    }
                    if ( '' === $selector ) {
                        foreach ( SourceDom::tokens($child->getAttribute('class')) as $class ) {
                            if ( 1 === preg_match('/^[a-z_-][a-z0-9_-]*count[a-z0-9_-]*$/i', $class) ) {
                                $selector = '.' . $class;
                                break;
                            }
                        }
                    }
                    $finding['count_badge'] = array('source_selector' => SourceDom::elementSelector($child), 'selector' => '' !== $selector ? $selector : strtolower($child->tagName));
                    break;
                }
            }
            $findings[] = $finding;
            if ( count($findings) >= self::MAX_CANDIDATES ) {
                break;
            }
        }
        return $findings;
    }

    /**
     * When every qualifying card in a grid was admitted only through the
     * weaker image-corroborated catalog path (no schema.org evidence and no
     * cart control anywhere in the grid) and has no listing controls, require
     * more repeated cards than the
     * authoritative-signal minimum before trusting the grid as commerce. A
     * small (2-3 card) pricing/plan comparison is a much more common false
     * positive at low repetition than a real product catalog is.
     */
    private const MIN_IMAGE_ONLY_QUALIFIED_CARDS = 4;

    private ?ListingControlsRecognizer $listingControlsRecognizer = null;

    public function __construct(
        private readonly CommerceStructureRecognizer $recognizer,
        private readonly Runtime $runtime,
        private readonly TransformationProvenanceState $provenance,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly FormControlMetadataBuilder $metadataBuilder,
        private readonly HtmlTransformerSession $session,
        private readonly FormFallbackFindingContext $formFallbackContext,
        private readonly BlockBindingBuilder $blockBindings,
        private readonly SourceElementVisibility $sourceVisibility
    ) {
    }

    /**
     * Surface a generic product-grid finding so a downstream consumer can
     * materialize the recognized products (e.g. as commerce products) without the
     * transformer carrying any provider or plugin knowledge.
     *
     * This is purely ADDITIVE: the layout block output (grid -> group/columns) is
     * unchanged; this only appends an `html_product_grid_fallback` diagnostic that
     * a consumer may act on or ignore.
     *
     * Detection composes the existing commerce-recognition primitives
     * (grid_like / repeated card children / price + name tokens) with schema.org
     * microdata (`itemtype` Product / `itemprop` name|price|Offer). A product card
     * is a child of a grid_like or list container that either declares schema.org
     * Product/Offer structure OR carries the full structural triad: a name
     * (heading or name token), a currency-formatted price, and an
     * add-to-cart/buy control. A lone card is only a grid on its own strong
     * evidence (schema.org or a cart control); image-only qualification needs
     * listing controls or repetition (see `MIN_IMAGE_ONLY_QUALIFIED_CARDS`).
     * A controlled empty-state region also emits a finding with zero products.
     * Detection reads only
     * structural/semantic signals and schema.org vocabulary — never fixture
     * names or specific class strings.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @param array<int, array<string, mixed>> $blocks
     */
    public function appendProductGridFallbacks(DOMElement $body, array &$fallbacks, array $blocks, ?bool $hasPurchaseAffordance = null): void
    {
        if ( ! ($hasPurchaseAffordance ?? $this->recognizer->hasPurchaseAffordance($body)) ) {
            return;
        }
        $candidates = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement ) {
                continue;
            }

            if ( SourceDom::hasNonAuthoredAncestor($element) || ListingControlsRecognizer::inSearchContext($element) ) {
                continue;
            }

            $products = $this->recognizer->isProductGridContainer($element) ? $this->productCardsForContainer($element, $blocks) : array();
            if ( array() === $products ) {
                if ( ! in_array(strtolower($element->tagName), array('div', 'section'), true) || ! $this->isEmptyCollectionRegion($element) ) {
                    continue;
                }
                // An empty listing cannot claim a populated descendant grid.
                foreach ( $element->getElementsByTagName('*') as $descendant ) {
                    if ( null !== $this->recognizer->productCardData($descendant) ) {
                        continue 2;
                    }
                }
            }
            $listing = $this->recognizeListingControls($element, $products);

            if ( null === $listing && ! $this->qualifiesWithoutListingControls($element, $products) ) {
                continue;
            }

            $candidates[] = array('element' => $element, 'products' => $products, 'listing' => $listing);
        }

        // Controls in an off-canvas panel are not independent empty loops.
        // Only consider zero-item candidates when no populated grid qualified.
        $hasPopulatedGrid = array() !== array_filter($candidates, static fn (array $candidate): bool => array() !== $candidate['products']);
        if ( $hasPopulatedGrid ) {
            $candidates = array_values(array_filter($candidates, static fn (array $candidate): bool => array() !== $candidate['products']));
        }
        $candidates = $this->withoutCardMediaGrids($candidates);
        $candidates = $this->assignListingsToShownViews($candidates);
        $independentCandidates = array();
        foreach ( $candidates as $candidate ) {
            $element = $candidate['element'];
            $products = $candidate['products'];
            $unclaimed = array_fill_keys(array_column($products, 'source_selector'), true);
            foreach ( $candidates as $nested ) {
                if ( $element === $nested['element'] || ! SourceDom::elementContains($element, $nested['element']) ) {
                    continue;
                }
                if ( array() === $products ) {
                    // Keep only the innermost empty listing region.
                    continue 2;
                }
                foreach ( $nested['products'] as $product ) {
                    foreach ( $unclaimed as $selector => $_ ) {
                        // An outer card can be a wrapper around the nested card.
                        if ( $product['source_selector'] === $selector || str_starts_with($product['source_selector'], $selector . ' > ') ) {
                            unset($unclaimed[$selector]);
                        }
                    }
                }
            }
            // Only discard a candidate when nested grids claim all its cards.
            // Siblings and grids with independent cards retain their findings.
            if ( array() !== $products && array() === $unclaimed ) {
                continue;
            }
            $independentCandidates[] = $candidate;
        }

        $emptyRegions = array();
        $emitted = 0;
        foreach ( $this->assignControlPlacements($body, $independentCandidates) as $candidate ) {
            if ( $emitted >= self::MAX_CANDIDATES ) {
                return;
            }
            $element = $candidate['element'];
            $products = $candidate['products'];
            $listing = $this->bindListingControls($candidate['listing'], $products);
            $captions = $products[0]['_card_captions'] ?? array();
            foreach ( $products as &$product ) {
                unset($product['_catalog_image_only'], $product['_card_captions']);
            }
            unset($product);
            if ( array() === $products ) {
                // Several empty-state wrappers can share the same controls.
                // They describe one listing, not independent product loops.
                if ( isset($emptyRegions[$listing['selector']]) ) {
                    continue;
                }
                $emptyRegions[$listing['selector']] = true;
            }

            $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
                'type'              => 'html',
                'reason'            => 'commerce_product_grid_detected',
                'diagnostic_code'   => 'html_product_grid_fallback',
                'kind'              => 'html_product_grid_fallback',
                'message'           => 'A product grid was detected; per-card commerce structure was extracted so a shop provider can materialize the products.',
                'source_format'     => 'html',
                'tag'               => strtolower($element->tagName),
                'selector'          => SourceDom::elementSelector($element),
                'container_selector' => SourceDom::elementSelector($element),
                'context'           => $this->sourceElementDescription->sourceContext($element, includeStructureSignals: false, retainLinkTabindex: true),
                'products'          => $products,
                'product_count'     => count($products),
                // Texts every card shows, for the site's one-product grids.
                'card_captions'     => $captions,
                // The whole grid as one provider-replaceable region. Its
                // runtime selectors are the hooks a source script uses to
                // redraw the cards, so a provider that renders its own product
                // loop here retires that redraw. The item template that loop
                // repeats is built from the cards' final block markup in
                // `itemTemplate()` once the page is serialized.
                'binding'           => $this->blockBindings->binding(array(), 'commerce_product_grid', $this->runtimeIslands->runtimeDomSelectorsForElement($element), $element),
                'listing'           => $listing,
            ), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value), $this->provenance->fallback());
            ++$emitted;
        }
    }

    /**
     * One set of listing controls drives one grid. A source that renders the
     * same products as several views (a grid and a list behind a view switch)
     * shows one of them; the controls belong to the shown view, and a view the
     * source never displays keeps its cards without claiming the listing.
     *
     * @param list<ListingCandidate> $candidates
     * @return list<ListingCandidate>
     */
    private function assignListingsToShownViews(array $candidates): array
    {
        $byListing = array();
        foreach ( $candidates as $index => $candidate ) {
            if ( null !== $candidate['listing'] ) {
                $byListing[spl_object_id($candidate['listing']['region'])][] = $index;
            }
        }
        foreach ( $byListing as $indexes ) {
            if ( count($indexes) < 2 ) {
                continue;
            }
            $hidden = array_filter($indexes, fn (int $index): bool => $this->neverDisplayed($candidates[ $index ]['element']));
            if ( array() === $hidden || count($hidden) === count($indexes) ) {
                continue;
            }
            foreach ( $hidden as $index ) {
                $candidates[ $index ]['listing'] = null;
            }
        }
        return $candidates;
    }

    /**
     * A physical control can qualify against multiple grids. Prefer the grid
     * in the closest shared section, then the first following grid (or the
     * last preceding one). Resolve placements before creating any bindings
     * or assigning facet attributes; distinct responsive copies stay distinct.
     *
     * @param list<ListingCandidate> $candidates
     * @return list<ListingCandidate>
     */
    private function assignControlPlacements(DOMElement $body, array $candidates): array
    {
        $claims = array();
        foreach ( $candidates as $index => $candidate ) {
            foreach ( $candidate['listing']['controls'] ?? array() as $control ) {
                $claims[spl_object_id($control['element'])][$index] = $control['element'];
            }
        }
        $positions = array();
        $excluded = array();
        foreach ( $claims as $id => $placements ) {
            if ( count($placements) < 2 ) {
                continue;
            }
            if ( array() === $positions ) {
                foreach ( $body->getElementsByTagName('*') as $position => $element ) {
                    $positions[$element->getNodePath()] = $position;
                }
            }
            $ranks = array();
            foreach ( $placements as $index => $control ) {
                $grid = $candidates[$index]['element'];
                $distance = 0;
                for ( $ancestor = $control; $ancestor instanceof DOMElement && $ancestor !== $grid && ! SourceDom::elementContains($ancestor, $grid); $ancestor = $ancestor->parentNode ) {
                    ++$distance;
                }
                $position = $positions[$grid->getNodePath()];
                $follows = $position > ($positions[$control->getNodePath()] ?? -1);
                $ranks[$index] = array($distance, ! $follows, $follows ? $position : -$position);
            }
            asort($ranks);
            $owner = array_key_first($ranks);
            foreach ( array_keys($placements) as $index ) {
                if ( $index !== $owner ) {
                    $excluded[$index][$id] = true;
                }
            }
        }
        foreach ( $excluded as $index => $placements ) {
            $candidate = $candidates[$index];
            // Recompute the region and facet values from the retained set
            // without introducing new claims on previously rejected controls.
            $owned = array();
            foreach ( $candidate['listing']['controls'] ?? array() as $control ) {
                $id = spl_object_id($control['element']);
                if ( ! isset($placements[$id]) ) {
                    $owned[$id] = true;
                }
            }
            $listing = array() === $owned ? null : $this->recognizeListingControls($candidate['element'], $candidate['products'], $owned);
            if ( null === $listing && ! $this->qualifiesWithoutListingControls($candidate['element'], $candidate['products']) ) {
                unset($candidates[$index]);
                continue;
            }
            $candidates[$index]['listing'] = $listing;
        }
        return array_values($candidates);
    }

    /**
     * Drop a product card read as a grid of its own media. The caller's catalog
     * vouches for any box holding a product's photo, name and link, so a card
     * laid out as a grid seems to contain a product. When the card itself is one
     * of several in a listing and shows the price or cart control that box
     * lacks, the card is the product and the box is a part of it.
     *
     * @param list<array{element:DOMElement,products:list<array<string,mixed>>,listing:?array<string,mixed>}> $candidates
     * @return list<array{element:DOMElement,products:list<array<string,mixed>>,listing:?array<string,mixed>}>
     */
    private function withoutCardMediaGrids(array $candidates): array
    {
        $showsCommerce = static fn (array $product): bool => isset($product['price']) || true === ($product['has_cart_control'] ?? false);
        $cards = array();
        foreach ( $candidates as $candidate ) {
            if ( count($candidate['products']) < 2 ) {
                continue;
            }
            foreach ( $candidate['products'] as $product ) {
                if ( $showsCommerce($product) ) {
                    $cards[$product['source_selector']] = $product['url'] ?? null;
                }
            }
        }
        return array_values(array_filter($candidates, static function (array $candidate) use ($cards, $showsCommerce): bool {
            $product = 1 === count($candidate['products']) ? $candidate['products'][0] : null;
            if ( null === $product || true !== ($product['catalog_product'] ?? false) || $showsCommerce($product) ) {
                return true;
            }
            $url = $cards[SourceDom::elementSelector($candidate['element'])] ?? null;
            return null === $url || $url !== ($product['url'] ?? null);
        }));
    }

    /**
     * A standalone collection needs strong card evidence (schema.org, a
     * cart control or a product of the caller's declared catalog) or enough
     * image-corroborated cards to distinguish it from a small pricing
     * comparison. A split cover/purchase layout is not a loop.
     *
     * @param list<array<string,mixed>> $products
     */
    private function qualifiesWithoutListingControls(DOMElement $element, array $products): bool
    {
        if ( 1 === count($products) && $this->isSplitDetailLayout($element) ) {
            return false;
        }
        if ( count($products) >= self::MIN_IMAGE_ONLY_QUALIFIED_CARDS ) {
            return true;
        }
        foreach ( $products as $product ) {
            if ( true !== ($product['_catalog_image_only'] ?? false) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Captured used values decide when the source was observed; otherwise
     * the element's own resting declarations do.
     */
    private function neverDisplayed(DOMElement $element): bool
    {
        $display = $this->session->boxTreeWrapperEvidence()->usedValues($element, 'display');
        if ( null !== $display ) {
            return array( 'none' ) === array_values(array_unique($display));
        }
        return $this->sourceVisibility->startsHidden($element);
    }

    /**
     * A two-track layout of one product card and its media, possibly with
     * short decoration, such as a cover beside a purchase panel.
     */
    private function isSplitDetailLayout(DOMElement $element): bool
    {
        if ( 2 !== SourceDom::childElementCount($element) ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement
                && null === $this->recognizer->productCardData($child)
                && $this->isDecorativeMediaTrack($child)
                && ('img' === strtolower($child->tagName) || 0 < $child->getElementsByTagName('img')->length)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Allow a bounded badge, not prose or an independently titled/priced card.
     * Inspect structure and semantics rather than badge wording or CSS hooks.
     */
    private function isDecorativeMediaTrack(DOMElement $element): bool
    {
        $text = SourceDom::renderedTextContent($element);
        if ( mb_strlen($text) > 48 || count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: array()) > 6
            || $this->recognizer->looksLikePriceText($text, $element)
            || null !== $this->recognizer->cartControlElement($element)
        ) {
            return false;
        }
        foreach ( array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'))) as $node ) {
            if ( in_array(strtolower($node->tagName), array('select', 'input', 'textarea'), true)
                || preg_match('/^h[1-6]$/i', $node->tagName)
                || 'heading' === strtolower(SourceDom::attr($node, 'role'))
                || preg_match('/(?:^|\s)(?:name|price)(?:\s|$)/i', SourceDom::attr($node, 'itemprop'))
                || $this->recognizer->looksLikePriceText(SourceDom::renderedTextContent($node), $node)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Empty loops need collection evidence of their own, not just nearby form
     * controls. Keep form wrappers and generic preference/contact panels out.
     * The text is structural empty-state evidence, not a platform class name.
     */
    private function isEmptyCollectionRegion(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'form' === strtolower($node->tagName) ) {
                return false;
            }
        }
        if ( $element->getElementsByTagName('form')->length > 0 ) {
            return false;
        }
        $text = preg_replace('/\s+/u', ' ', trim($element->textContent));
        $identity = $element->getAttribute('id') . ' ' . $element->getAttribute('class');
        return (bool) preg_match('/\b(no|zero)\s+(products?|items?|results?)\b|\b(products?|items?|results?)\s+(not found|unavailable)\b/i', (string) $text)
            || ((bool) preg_match('/\bempty\b/i', $identity) && (bool) preg_match('/product|collection|catalog/i', $identity));
    }

    /**
     * @param list<array<string,mixed>> $products
     * @param array<int, true>|null $ownedPlacements
     * @return RecognizedListing|null
     */
    private function recognizeListingControls(DOMElement $grid, array $products, ?array $ownedPlacements = null): ?array
    {
        $cards = array();
        foreach ( $grid->childNodes as $child ) {
            if ( $child instanceof DOMElement && null !== $this->recognizer->productCardData($child) ) {
                $cards[] = $child;
            }
        }
        if ( count($cards) !== count($products) ) {
            return null;
        }
        $prices = array_map(static function (array $product): ?float {
            $digits = SchemaProductEvidence::productPrice($product['price'] ?? '');
            return is_string($digits) && is_numeric($digits) ? (float) $digits : null;
        }, $products);
        $recognized = ($this->listingControlsRecognizer ??= new ListingControlsRecognizer())->recognize($grid, $cards, $prices, $ownedPlacements);
        if ( null !== $recognized && array() === $products ) {
            if ( $recognized['region'] === $grid ) {
                return null;
            }
            // The controls' common region is the collection boundary even
            // without landmarks. Search suggestions elsewhere are not items.
            foreach ( $recognized['region']->getElementsByTagName('*') as $descendant ) {
                if ( ! ListingControlsRecognizer::inSearchContext($descendant) && null !== $this->recognizer->productCardData($descendant) ) {
                    return null;
                }
            }
        }
        return $recognized;
    }

    /**
     * Bind only the attributed controls. Facet values land on the products
     * they describe, as categories or attributes.
     *
     * @param RecognizedListing|null $recognized
     * @param list<array<string,mixed>> $products
     * @return array<string,mixed>
     */
    private function bindListingControls(?array $recognized, array &$products): array
    {
        if ( null === $recognized ) {
            return array();
        }
        $controls = array();
        foreach ( $recognized['controls'] as $control ) {
            $element = $control['element'];
            unset($control['element']);
            $control['selector'] = SourceDom::elementSelector($element);
            $control['binding'] = $this->blockBindings->binding(array(), 'commerce_listing_control', $this->runtimeIslands->runtimeDomSelectorsForElement($element), $element);
            $controls[] = $control;
            if ( 'facet' !== $control['kind'] ) {
                continue;
            }
            $labels = array_column($control['options'], 'label', 'value');
            foreach ( $recognized['card_facets'] as $index => $values ) {
                if ( ! isset($values[$control['key']]) ) {
                    continue;
                }
                $value = $values[$control['key']];
                $valueLabel = (string) ($labels[$value] ?? $value);
                if ( 'category' === $control['role'] ) {
                    // The filter's option names the category as shoppers pick it.
                    $products[$index]['category'] = $valueLabel;
                    continue;
                }
                $products[$index]['attributes'][] = array('key' => $control['key'], 'label' => $control['label'], 'value' => $value, 'value_label' => $valueLabel);
            }
        }

        return array(
            'schema'   => 'generic/listing-controls/v1',
            'selector' => SourceDom::elementSelector($recognized['region']),
            'binding'  => $this->blockBindings->binding(array(), 'commerce_listing', array(), $recognized['region']),
            'controls' => $controls,
        );
    }

    /**
     * Describe one product card as a provider-neutral item template.
     *
     * `$cardMarkups[i]` is the final serialized block markup of the card that
     * shows `$products[i]`. Media regions with different image cardinalities
     * are read whole before choosing the card with the most leaf blocks;
     * every other card must fit inside it (a card may leave a container empty,
     * which makes the slots below it optional). A slot is a leaf block whose
     * markup differs between cards, or that shows a recognized product field:
     * `name`, `price`, `description`, `image`, or the `add_to_cart` control.
     * Any other varying leaf is a generic `field`. Leaves that are identical in
     * every card stay template literals. A single card builds a template too:
     * only its product-field leaves become slots, and every other leaf stays a
     * literal because there is no second card a leaf could vary against.
     *
     * Returns `array()` when the cards do not share one shape, else
     * `{ item_template: {schema, block_markup, slots}, items: list<slot values> }`
     * with `items` aligned to `$products`.
     *
     * @param list<string> $cardMarkups
     * @param list<array<string,mixed>> $products
     * @return array<string,mixed>
     */
    public function itemTemplate(array $cardMarkups, array $products): array
    {
        if ( count($cardMarkups) < 1 || count($cardMarkups) > 64 || count($cardMarkups) !== count($products) ) {
            return array();
        }
        $cards = array();
        foreach ( $cardMarkups as $index => $markup ) {
            // Bound all grouping and alignment work before building a leaf tree.
            if (substr_count($markup, '<!-- wp:') > 128) return array();
            // A card's own add-to-cart control is one slot even when it is a
            // wrapper block (buttons > button).
            $control = 'commerce_controls' === ($products[$index]['binding']['role'] ?? null) && is_string($products[$index]['binding']['search_block_markup'] ?? null) ? $products[$index]['binding']['search_block_markup'] : '';
            $leaves = $this->leafBlocks($markup, $control);
            if (array() === $leaves || count($leaves) > 128) {
                return array();
            }
            $cards[] = $leaves;
        }
        // Galleries are atomic, while the same region with a single image may
        // contain several leaves (media + Quick View). Read both whole before
        // counting leaves so that image cardinality cannot select the template.
        $mediaPaths = $this->mediaGroupPaths($cards);
        foreach ( $cards as $index => $leaves ) {
            $cards[$index] = $this->mergedLeaves($leaves, $mediaPaths);
        }
        $templateIndex = 0;
        foreach ( $cards as $index => $leaves ) {
            if ( count($leaves) > count($cards[$templateIndex]) ) {
                $templateIndex = $index;
            }
        }
        // A card missing one of the template's rows has its later rows one
        // place earlier; read each card in the template's positions.
        foreach ( $cards as $index => $leaves ) {
            if ( $index !== $templateIndex ) {
                $cards[$index] = $this->alignedLeaves($leaves, $cards[$templateIndex]);
            }
        }
        // A wrapper only some cards have, or that each card classes its own way
        // (a badge, a per-card tint), belongs to the product it is drawn for.
        $wrapperPaths = $this->ownWrapperPaths($cards, $products);
        if ( array() !== $wrapperPaths ) {
            foreach ( $cards as $index => $leaves ) {
                $cards[$index] = $this->mergedLeaves($leaves, $wrapperPaths);
            }
        }
        // A price one card draws as one block and another as several (a
        // "from " qualifier beside the amount) is one slot: every card reads
        // that block whole.
        $atomicPaths = $this->priceGroupPaths($cards, $products);
        if ( array() !== $atomicPaths ) {
            foreach ( $cards as $index => $leaves ) {
                $cards[$index] = $this->mergedLeaves($leaves, $atomicPaths);
            }
        }
        $templatePaths = array_map('strval', array_keys($cards[$templateIndex]));
        foreach ( $cards as $leaves ) {
            foreach ( array_keys($leaves) as $path ) {
                $path = (string) $path;
                if ( in_array($path, $templatePaths, true) ) {
                    continue;
                }
                // A leaf the template lacks is only acceptable as an empty
                // container whose children the template does have.
                $isEmptyContainer = ! $this->isMediaLeaf($leaves[$path]) && '' === trim(strip_tags($leaves[$path]['inner'])) && array() !== array_filter($templatePaths, static fn (string $templatePath): bool => str_starts_with($templatePath, $path . '.'));
                if ( ! $isEmptyContainer ) {
                    return array();
                }
            }
        }

        $slots = array();
        $items = array_fill(0, count($cards), array());
        // A role that fits more than one leaf names none of them.
        $roleCounts = array();
        foreach ( $templatePaths as $path ) {
            $values = array();
            foreach ( $cards as $index => $leaves ) {
                if ( isset($leaves[$path]) ) {
                    $values[$index] = $leaves[$path];
                }
            }
            $role = $this->slotRole($values, $products);
            if ( null !== $role ) {
                $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
            }
        }
        foreach ( $templatePaths as $path ) {
            $path = (string) $path;
            $values = array();
            foreach ( $cards as $index => $leaves ) {
                if ( isset($leaves[$path]) ) {
                    $values[$index] = $leaves[$path];
                }
            }
            $role = $this->slotRole($values, $products);
            // Only an exact name is unambiguous when repeated: a card that
            // draws its title twice (over the media and in its caption) shows
            // the product's name in each copy.
            $roleTaken = null !== $role && 'name' !== $role && isset($roleCounts[$role]) && 1 < $roleCounts[$role];
            $role = $roleTaken ? null : $role;
            $varies = count(array_unique(array_column($values, 'markup'))) > 1 || count($values) < count($cards);
            // An opaque, single-block card can contain several product fields
            // at once. With only one card there is no variation to expose it;
            // retain the whole card as a generic field instead of losing the loop.
            $atomicCard = 1 === count($cards) && 1 === count($templatePaths);
            if ( null === $role && ! $varies && ! $atomicCard ) {
                continue;
            }
            $id = 'slot-' . ( count($slots) + 1 );
            $classVaries = count(array_unique(array_column($values, 'class_name'))) > 1;
            $slots[] = array_filter(array(
                'id'                  => $id,
                'path'                => array_map('intval', explode('.', $path)),
                'block_name'          => $cards[$templateIndex][$path]['block_name'],
                'role'                => $role ?? 'field',
                'optional'            => count($values) < count($cards),
                'varies_class_name'   => $classVaries,
            ), static fn (mixed $value): bool => false !== $value);
            // A product field slot is filled from the provider's own product
            // data, so only generic fields and images carry their markup.
            $keepsMarkup = in_array($role ?? 'field', array( 'field', 'image' ), true);
            foreach ( $values as $index => $value ) {
                $items[$index][$id] = array_filter(array(
                    'text'       => $value['text'],
                    'markup'     => $keepsMarkup ? $value['markup'] : '',
                    'class_name' => $classVaries ? $value['class_name'] : '',
                ), static fn (string $field): bool => '' !== $field);
            }
        }
        if ( array() === $slots ) {
            return array();
        }

        return array(
            'item_template' => array(
                'schema'       => 'generic/collection-item-template/v1',
                'block_markup' => $cardMarkups[$templateIndex],
                'slots'        => $slots,
            ),
            'items'         => $items,
        );
    }

    /**
     * Textless image blocks are content, including dynamic galleries whose
     * images live in block attributes rather than inner HTML. Generated media
     * blocks carry the consumer's block namespace, so match their local name.
     *
     * @param array<string,mixed> $leaf
     */
    private function isMediaLeaf(array $leaf): bool
    {
        return 1 === preg_match('~^(?:core/(?:image|gallery)|[a-z0-9-]+/(?:responsive-media|gallery(?:-[a-f0-9]+)?))$~', $leaf['block_name'])
            || 1 === preg_match('/<img\\b/i', $leaf['inner']);
    }

    /**
     * An atomic media leaf may be a whole media region in another card.
     * Merge only paths that hold media in every card, and only when at least
     * one card expands that path into descendants. Unrelated optional rows
     * and single-card templates retain their existing leaf boundaries.
     *
     * @param list<array<string,array<string,mixed>>> $cards
     * @return array<string,true>
     */
    private function mediaGroupPaths(array $cards): array
    {
        $paths = array();
        foreach ( $cards as $leaves ) {
            foreach ( $leaves as $path => $leaf ) {
                if ( ! $this->isMediaLeaf($leaf) ) {
                    continue;
                }
                $path = (string) $path;
                $mediaPath = $path;
                // An atomic gallery can also absorb a sibling overlay control.
                // Include its wrapper when that wrapper contains only this
                // media leaf, but never absorb the card's name/price rows.
                $parent = str_contains($path, '.') ? substr($path, 0, (int) strrpos($path, '.')) : '';
                if ( '' !== $parent && 1 === count(array_filter(array_keys($leaves), static fn (int|string $key): bool => str_starts_with((string) $key, $parent . '.'))) ) {
                    $path = $parent;
                }
                $expanded = false;
                foreach ( $cards as $other ) {
                    $hasMedia = false;
                    foreach ( $other as $otherPath => $otherLeaf ) {
                        $descendant = str_starts_with((string) $otherPath, $path . '.');
                        if ( ((string) $otherPath === $path || $descendant) && $this->isMediaLeaf($otherLeaf) ) {
                            $hasMedia = true;
                            $expanded = $expanded || str_starts_with((string) $otherPath, $mediaPath . '.');
                        }
                    }
                    if ( ! $hasMedia ) {
                        continue 2;
                    }
                }
                if ( $expanded ) {
                    $paths[$path] = true;
                }
            }
        }
        // Keep the shallowest region if media candidates are nested.
        foreach ( array_keys($paths) as $path ) {
            foreach ( array_keys($paths) as $other ) {
                if ( str_starts_with((string) $path, $other . '.') ) {
                    unset($paths[$path]);
                    break;
                }
            }
        }

        return $paths;
    }

    /**
     * The shallowest wrappers that are not the same in every card: absent from
     * some, or carrying other source classes. Left as template literals they
     * would draw one card's wrapper around every product, so each is read
     * whole. A wrapper that holds a product field keeps its leaves, because
     * the field must stay live. So does one a card draws as a single block.
     *
     * @param list<array<string,array<string,mixed>>> $cards
     * @param list<array<string,mixed>> $products
     * @return array<string,true>
     */
    private function ownWrapperPaths(array $cards, array $products): array
    {
        $signatures = array();
        $leafPaths = array();
        $fields = array();
        foreach ( $cards as $index => $leaves ) {
            foreach ( $leaves as $path => $leaf ) {
                $path = (string) $path;
                $leafPaths[$path] = true;
                $isField = null !== $this->slotRole(array( $index => $leaf ), $products);
                $steps = explode('.', $path);
                for ( $depth = 1; $depth < count($steps); ++$depth ) {
                    $wrapper = implode('.', array_slice($steps, 0, $depth));
                    $signatures[$wrapper][$index] = $leaf['ancestors'][$depth]['signature'];
                    if ( $isField ) {
                        $fields[$wrapper] = true;
                    }
                }
            }
        }
        $paths = array();
        foreach ( $signatures as $path => $byCard ) {
            $path = (string) $path;
            if ( isset($fields[$path]) || isset($leafPaths[$path]) || ( count($byCard) === count($cards) && 1 === count(array_unique($byCard)) ) ) {
                continue;
            }
            foreach ( array_keys($paths) as $outer ) {
                if ( str_starts_with($path, $outer . '.') ) {
                    continue 2;
                }
            }
            $paths[$path] = true;
        }

        return $paths;
    }

    /**
     * The shallowest price paths that are one block in some cards and a group
     * of blocks in others ("from " beside the amount, say).
     *
     * A path qualifies only when, in every card, the text under it is short
     * and holds that card's own price, so cards of different shapes stay apart.
     *
     * @param list<array<string,array<string,string>>> $cards
     * @param list<array<string,mixed>> $products
     * @return array<string,true>
     */
    private function priceGroupPaths(array $cards, array $products): array
    {
        $candidates = array();
        foreach ( $cards as $leaves ) {
            foreach ( array_keys($leaves) as $path ) {
                $path = (string) $path;
                foreach ( $cards as $other ) {
                    foreach ( array_keys($other) as $otherPath ) {
                        if ( str_starts_with((string) $otherPath, $path . '.') ) {
                            $candidates[$path] = true;
                            break 2;
                        }
                    }
                }
            }
        }
        $paths = array();
        foreach ( array_keys($candidates) as $path ) {
            $path = (string) $path;
            $holdsPrice = true;
            foreach ( $cards as $index => $leaves ) {
                $text = '';
                foreach ( $leaves as $leafPath => $leaf ) {
                    if ( (string) $leafPath === $path || str_starts_with((string) $leafPath, $path . '.') ) {
                        $text .= $leaf['text'];
                    }
                }
                // Short, like the price slot: the amount and its qualifier.
                if ( ! self::showsPrice($text, $products[$index]['price'] ?? null) ) {
                    $holdsPrice = false;
                    break;
                }
            }
            if ( $holdsPrice ) {
                $paths[$path] = true;
            }
        }
        foreach ( array_keys($paths) as $path ) {
            foreach ( array_keys($paths) as $other ) {
                if ( str_starts_with((string) $path, $other . '.') ) {
                    unset($paths[$path]);
                    break;
                }
            }
        }

        return $paths;
    }

    /**
     * One leaf block's record.
     *
     * @param list<array{block_name:string, markup:string, class_name:string, signature:string}> $ancestors
     * @return array{block_name:string, markup:string, inner:string, text:string, class_name:string, ancestors:list<array{block_name:string, markup:string, class_name:string, signature:string}>}
     */
    private function leaf(string $markup, string $innerHtml, string $blockName, string $className, array $ancestors): array
    {
        // A block read whole keeps its descendants' text.
        $inner = '' === $markup ? $innerHtml : (string) preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $markup);

        return array(
            'block_name' => $blockName,
            'markup'     => $markup,
            'inner'      => $inner,
            'text'       => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''),
            'class_name' => $className,
            'ancestors'  => $ancestors,
        );
    }

    /**
     * One card's leaves with each given path read as one leaf: the block at
     * that path, whole, in place of the leaves under it.
     *
     * @param array<string, array<string,mixed>> $leaves
     * @param array<string,true> $paths
     * @return array<string, array<string,mixed>>
     */
    private function mergedLeaves(array $leaves, array $paths): array
    {
        $merged = array();
        foreach ( $leaves as $path => $leaf ) {
            $path = (string) $path;
            foreach ( array_keys($paths) as $atomicPath ) {
                $atomicPath = (string) $atomicPath;
                if ( ! str_starts_with($path, $atomicPath . '.') ) {
                    continue;
                }
                if ( ! isset($merged[$atomicPath]) ) {
                    // The leaf's ancestors list the card first, so the block at
                    // a path of n steps is its (n + 1)-th ancestor.
                    $block = $leaf['ancestors'][count(explode('.', $atomicPath))];
                    $merged[$atomicPath] = $this->leaf($block['markup'], '', $block['block_name'], $block['class_name'], array_slice($leaf['ancestors'], 0, count(explode('.', $atomicPath)) + 1));
                }
                continue 2;
            }
            $merged[$path] = $leaf;
        }

        return $merged;
    }

    /**
     * One card's leaves re-keyed to the template card's paths.
     *
     * Where the card has fewer children than the template at some block, its
     * children are matched to the template's in order by block name and
     * source classes, so a row only the template has leaves a gap instead of
     * shifting every later row onto the wrong slot. Children that cannot all
     * be matched that way keep their positions.
     *
     * @param array<string, array<string,mixed>> $leaves
     * @param array<string, array<string,mixed>> $template
     * @return array<string, array<string,mixed>>
     */
    private function alignedLeaves(array $leaves, array $template): array
    {
        // Each block's children by index, with their signatures.
        $children = static function (array $cardLeaves): array {
            $tree = array();
            foreach ( $cardLeaves as $path => $leaf ) {
                $prefix = '';
                foreach ( explode('.', (string) $path) as $depth => $step ) {
                    $tree[$prefix][(int) $step] = $leaf['ancestors'][$depth + 1]['signature'] ?? '';
                    $prefix = '' === $prefix ? $step : $prefix . '.' . $step;
                }
            }
            foreach ( $tree as $prefix => $kids ) {
                ksort($kids);
                $tree[$prefix] = $kids;
            }

            return $tree;
        };
        $join = static fn (string $prefix, int $index): string => '' === $prefix ? (string) $index : $prefix . '.' . $index;
        $cardTree = $children($leaves);
        $templateTree = $children($template);
        $map = array( '' => '' );
        $queue = array( '' );
        while ( array() !== $queue ) {
            $prefix = (string) array_shift($queue);
            $own = $cardTree[$prefix] ?? array();
            $theirs = $templateTree[$map[$prefix]] ?? array();
            $pairs = count($own) < count($theirs) ? $this->matchedSiblings($own, $theirs) : null;
            foreach ( array_keys($own) as $ownIndex ) {
                $path = $join($prefix, $ownIndex);
                $map[$path] = $join($map[$prefix], $pairs[$ownIndex] ?? $ownIndex);
                if ( isset($cardTree[$path]) ) {
                    $queue[] = $path;
                }
            }
        }
        $aligned = array();
        foreach ( $leaves as $path => $leaf ) {
            $aligned[$map[(string) $path]] = $leaf;
        }

        return $aligned;
    }

    /**
     * Each of a shorter child list's indexes paired, in order, with the
     * template child of the same signature; null unless every child pairs.
     *
     * Cards often add a class of their own to a shared element (a tint, a
     * state). When the signatures do not all pair, children of one block name
     * that share a source class may, but only if that leaves one way to pair
     * every child.
     *
     * @param array<int,string> $own
     * @param array<int,string> $theirs
     * @return array<int,int>|null
     */
    private function matchedSiblings(array $own, array $theirs): ?array
    {
        $exact = static fn (string $left, string $right): bool => $left === $right;
        $pairs = self::orderedPairs($own, $theirs, $exact);
        if ( null !== $pairs ) {
            return $pairs;
        }
        $related = static function (string $left, string $right): bool {
            $left = explode(' ', trim($left));
            $right = explode(' ', trim($right));

            return $left === $right || ( $left[0] === $right[0] && array() !== array_intersect(array_slice($left, 1), array_slice($right, 1)) );
        };
        $pairs = self::orderedPairs($own, $theirs, $related);
        if ( null === $pairs ) {
            return null;
        }
        // The earliest and the latest pairing agree only when there is one.
        $latest = self::orderedPairs(array_reverse($own, true), array_reverse($theirs, true), $related);
        ksort($latest);

        return $pairs === $latest ? $pairs : null;
    }

    /**
     * Every child paired with the first template child, in order, it matches;
     * null unless all pair. Only a complete subsequence is accepted, so the
     * earliest matching position is always safe and leaves the most room for
     * later pairs.
     *
     * @param array<int,string> $own
     * @param array<int,string> $theirs
     * @param \Closure(string,string):bool $matches
     * @return array<int,int>|null
     */
    private static function orderedPairs(array $own, array $theirs, \Closure $matches): ?array
    {
        $indexes = array_keys($own);
        $pairs = array();
        $next = 0;
        foreach ($theirs as $index => $signature) {
            if (!isset($indexes[$next])) break;
            $key = $indexes[$next];
            if ($matches($own[$key], $signature)) {
                $pairs[$key] = $index;
                ++$next;
            }
        }
        return $next === count($indexes) ? $pairs : null;
    }

    /**
     * Leaf blocks of one card keyed by their dotted inner-block path.
     *
     * Each leaf also lists the blocks on its path, card first, so a caller
     * can match rows across cards or read an ancestor block whole.
     *
     * @return array<string, array{block_name:string, markup:string, inner:string, text:string, class_name:string, ancestors:list<array{block_name:string, markup:string, class_name:string, signature:string}>}>
     */
    private function leafBlocks(string $markup, string $atomicMarkup = ''): array
    {
        $parsed = array_values(array_filter($this->runtime->parseBlocks($markup), static fn (mixed $block): bool => is_array($block) && is_string($block['blockName'] ?? null)));
        if ( 1 !== count($parsed) ) {
            return array();
        }
        // Parsed blocks and comment-delimited ranges are both in document
        // order, so the n-th block visited is the n-th range.
        $ranges = array();
        $stack = array();
        if ( preg_match_all('/<!--\s*(\/?)wp:.*?-->/s', $markup, $matches, PREG_OFFSET_CAPTURE) ) {
            foreach ( $matches[0] as $match ) {
                if ( str_starts_with($match[0], '<!-- /wp:') ) {
                    $open = array_pop($stack);
                    if ( null !== $open ) {
                        $ranges[$open] = substr($markup, $ranges[$open], $match[1] + strlen($match[0]) - $ranges[$open]);
                    }
                } elseif ( str_ends_with(rtrim($match[0]), '/-->') ) {
                    $ranges[] = $match[0];
                } else {
                    $stack[] = count($ranges);
                    $ranges[] = $match[1];
                }
            }
        }
        $leaves = array();
        $order = 0;
        $walk = function (array $block, string $path, array $ancestors) use (&$walk, &$leaves, &$order, $ranges, $atomicMarkup): void {
            $blockMarkup = $ranges[$order] ?? '';
            ++$order;
            $className = is_string($block['attrs']['className'] ?? null) ? $block['attrs']['className'] : '';
            $ancestors[] = array(
                'block_name' => (string) $block['blockName'],
                'markup'     => is_string($blockMarkup) ? $blockMarkup : '',
                'class_name' => $className,
                // Its name and the source classes it carries, without generated ones.
                'signature'  => (string) $block['blockName'] . ' ' . implode(' ', array_values(array_filter(preg_split('/\s+/', $className) ?: array(), static fn (string $class): bool => '' !== $class && 1 !== preg_match('/^(?:be|blocks-engine|wp|has|is)-/', $class)))),
            );
            $children = array_values(array_filter($block['innerBlocks'] ?? array(), static fn (mixed $child): bool => is_array($child) && is_string($child['blockName'] ?? null)));
            if ( '' !== $atomicMarkup && $blockMarkup === $atomicMarkup ) {
                // Skip the descendants' ranges so later blocks stay aligned.
                $order += substr_count($blockMarkup, '<!-- wp:') - 1;
                $children = array();
            }
            if ( array() === $children ) {
                $leaves[$path] = $this->leaf(is_string($blockMarkup) ? $blockMarkup : '', ArrayField::string($block, 'innerHTML'), (string) $block['blockName'], $className, $ancestors);
                return;
            }
            foreach ( $children as $index => $child ) {
                $walk($child, '' === $path ? (string) $index : $path . '.' . $index, $ancestors);
            }
        };
        $walk($parsed[0], '', array());

        return array() === array_filter(array_column($leaves, 'markup'), static fn (string $leafMarkup): bool => '' === $leafMarkup) ? $leaves : array();
    }

    /**
     * The product field one template leaf shows in every card that has it.
     *
     * @param array<int, array{markup:string, inner:string, text:string}> $values
     * @param list<array<string,mixed>> $products
     */
    /**
     * Whether a short leaf text shows the product's price.
     *
     * Leaf text has its whitespace collapsed, while a captured price keeps the
     * source's no-break space ("€\u{a0}15,00"), so compare without whitespace.
     * A leaf that is only a currency-marked amount also shows the price when
     * the amounts agree in another locale format ("15,00 €" for "€15.00").
     */
    private static function showsPrice(string $text, mixed $price): bool
    {
        $compact = static fn (string $value): string => (string) preg_replace('/\s+/u', '', $value);
        $shown = $compact($text);
        $price = is_string($price) ? $compact($price) : '';
        if ( '' === $price || '' === $shown ) {
            return false;
        }
        if ( str_contains($shown, $price) ) {
            return mb_strlen($shown) <= 3 * mb_strlen($price) + 8;
        }
        // A generic sign in the price stands for the document's currency letters.
        $mark = str_contains($price, '¤') ? '\p{L}{1,4}[.\/]?' : '\p{Sc}|[A-Z]{3}';
        if ( ! preg_match('/^(?:' . $mark . ')?\d[\d.,]*(?:' . $mark . ')?$/u', $shown) || ! preg_match('/' . $mark . '/u', $shown) ) {
            return false;
        }
        $amount = SchemaProductEvidence::productPrice($shown);

        return '' !== $amount && $amount === SchemaProductEvidence::productPrice($price);
    }

    private function slotRole(array $values, array $products): ?string
    {
        $tests = array(
            'add_to_cart' => static fn (array $value, array $product): bool => is_string($product['binding']['search_block_markup'] ?? null) && 'commerce_controls' === ($product['binding']['role'] ?? null) && $value['markup'] === $product['binding']['search_block_markup'],
            'name'        => static fn (array $value, array $product): bool => is_string($product['name'] ?? null) && '' !== $product['name'] && $value['text'] === $product['name'],
            // A sale card shows both prices in one leaf, so the price leaf is
            // the short leaf that contains the regular price.
            'price'       => static fn (array $value, array $product): bool => self::showsPrice($value['text'], $product['price'] ?? null),
            'description' => static fn (array $value, array $product): bool => is_string($product['description'] ?? null) && '' !== $product['description'] && $value['text'] === trim($product['description']),
            'image'       => static fn (array $value, array $product): bool => is_string($product['image']['src'] ?? null) && '' !== basename((string) parse_url($product['image']['src'], PHP_URL_PATH)) && str_contains($value['inner'], basename((string) parse_url($product['image']['src'], PHP_URL_PATH))),
        );
        foreach ( $tests as $role => $test ) {
            $matches = true;
            foreach ( $values as $index => $value ) {
                if ( ! $test($value, $products[$index] ?? array()) ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches && array() !== $values ) {
                return $role;
            }
        }

        return null;
    }

    /**
     * Surface commerce-specific runtime controls separately from the surrounding
     * product-grid structure. The transformer can emit editable layout/product
     * metadata, but quantity and add-to-cart controls require a commerce runtime.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function appendCommerceControlsFallbacks(DOMElement $body, array &$fallbacks, bool $hasSingleProduct = false, bool $singleProductSoldOut = false, bool $deferCardProducts = false): void
    {
        $summaries = $this->recognizer->cartSummaries($body, fn (DOMElement $node): bool => array() !== $this->runtimeIslands->runtimeDomSelectorsForElement($node));
        $this->appendPurchaseFormFallbacks($body, $fallbacks, $hasSingleProduct);
        $this->appendFormlessPurchaseFallbacks($body, $fallbacks, $summaries, $hasSingleProduct, $hasSingleProduct && $singleProductSoldOut, $deferCardProducts && ! $hasSingleProduct ? $this->soleHeading($body) : null);
        $this->appendGridControlFallbacks($body, $fallbacks);
        $this->appendCartViewFallbacks($body, $fallbacks, $summaries);
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    private function appendGridControlFallbacks(DOMElement $body, array &$fallbacks): void
    {
        $emitted = 0;
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement ) {
                continue;
            }

            if ( $emitted >= self::MAX_CANDIDATES ) {
                return;
            }

            if ( SourceDom::hasNonAuthoredAncestor($element) || ! $this->recognizer->isProductGridContainer($element) ) {
                continue;
            }

            $controlGroups = $this->recognizer->commerceControlGroupsForContainer($element);
            if ( array() === $controlGroups ) {
                continue;
            }

            $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
                'type'              => 'html',
                'reason'            => 'commerce_controls_require_runtime',
                'diagnostic_code'   => 'html_commerce_controls_fallback',
                'kind'              => 'html_commerce_controls_fallback',
                'message'           => 'Commerce quantity and add-to-cart controls were detected; product data can be seeded by a shop provider, but these controls need cart runtime binding rather than a static core block approximation.',
                'source_format'     => 'html',
                'tag'               => strtolower($element->tagName),
                'selector'          => SourceDom::elementSelector($element),
                'container_selector' => SourceDom::elementSelector($element),
                'context'           => $this->sourceElementDescription->sourceContext($element, includeStructureSignals: false, retainLinkTabindex: true),
                'controls'          => $controlGroups,
                'control_count'     => count($controlGroups),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value), $this->provenance->fallback());
            ++$emitted;
        }
    }

    /**
     * Purchase forms need an anchor even when quantity/options live outside the
     * form or runtime preservation bypasses the ordinary form finding.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    private function appendPurchaseFormFallbacks(DOMElement $body, array &$fallbacks, bool $hasSingleProduct): void
    {
        if ( ! $hasSingleProduct ) return;
        $reported = array();
        foreach ( $fallbacks as $fallback ) {
            if ( 'commerce_add_to_cart' === ($fallback['form_intent'] ?? '') && ! empty($fallback['binding']) ) {
                $reported[$fallback['selector'] ?? ''] = true;
            }
        }
        foreach ( $body->getElementsByTagName('form') as $form ) {
            $selector = SourceDom::elementSelector($form);
            // On the page its Product declaration owns, a form holding the
            // product's quantity and add-to-cart action is its purchase form
            // even when that action is a script button with no form `action`,
            // and so is a form whose sole action buys one of its priced choices.
            if ( isset($reported[$selector]) || SourceDom::hasNonAuthoredAncestor($form)
                || ('commerce_add_to_cart' !== FormRuntimeRequirementAnalyzer::formIntent($form)
                    && ! FormRuntimeRequirementAnalyzer::holdsQuantityAndAddToCartAction($form)
                    && ! FormRuntimeRequirementAnalyzer::holdsPricedChoicesAndSoleAction($form)) ) continue;
            $binding = $this->blockBindings->binding(array(), 'commerce_add_to_cart_form', $this->runtimeIslands->runtimeDomSelectorsForElement($form), $form);
            // The provider replaces only the form's controls slot; the title
            // and price the form also holds stay native blocks (#8055).
            $slot = $this->purchaseControlSlot($form);
            if ( null !== $slot ) {
                $binding['_binding_control_slot_paths'] = array_map(static fn (DOMElement $element): string => $element->getNodePath(), $slot);
            }
            $fallbacks[] = FallbackDiagnostic::build(array(
                'type' => 'html',
                'reason' => 'commerce_controls_require_runtime',
                'diagnostic_code' => 'html_commerce_controls_fallback',
                'kind' => 'html_commerce_controls_fallback',
                'message' => 'An add-to-cart form requires commerce runtime binding.',
                'source_format' => 'html',
                'tag' => 'form',
                'selector' => $selector,
                'form_intent' => 'commerce_add_to_cart',
                'binding' => $binding,
                'controls' => $this->metadataBuilder->controls($form),
            ), $this->provenance->fallback());
        }
    }

    /**
     * The contiguous, document-ordered run of controls-only elements that
     * holds every control of a purchase form, when the form also holds other
     * content (a product title, a price). As in a composed form's controls
     * slot, an element is controls-only when each of its element children
     * holds a control and it has no text of its own. An empty box between
     * controls (a styled spacer) joins the run. Null when the form holds only
     * controls or interleaves content between them.
     *
     * @return list<DOMElement>|null
     */
    private function purchaseControlSlot(DOMElement $form): ?array
    {
        $controls = array_values(array_filter(
            FormControlClassifier::controlElements($form),
            static fn (DOMElement $control): bool => 'hidden' !== FormControlClassifier::controlType($control)
        ));
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( 'spinbutton' === SourceDom::role($element) ) $controls[] = $element;
        }
        if ( array() === $controls ) return null;
        $holds = static function (DOMElement $element) use ($controls): bool {
            foreach ( $controls as $control ) {
                for ( $node = $control; $node instanceof DOMElement; $node = $node->parentNode ) {
                    if ( $node->isSameNode($element) ) return true;
                }
            }
            return false;
        };
        $isText = static fn (\DOMNode $node): bool => XML_TEXT_NODE === $node->nodeType && '' !== trim($node->textContent);
        // Each unit is a controls-only element, or null for other content.
        $units = array();
        $walk = static function (DOMElement $parent) use (&$walk, &$units, $controls, $holds, $isText): void {
            foreach ( $parent->childNodes as $child ) {
                if ( ! $child instanceof DOMElement ) {
                    if ( $isText($child) ) $units[] = null;
                    continue;
                }
                if ( ! $holds($child) ) {
                    // Hidden inputs and empty boxes are not content; an empty
                    // box joins the run when it lies between controls.
                    $units[] = '' !== trim($child->textContent) || 'img' === strtolower($child->tagName) || $child->getElementsByTagName('img')->length > 0 ? null : array($child);
                    continue;
                }
                $pure = in_array($child, $controls, true);
                if ( ! $pure ) {
                    $pure = true;
                    foreach ( $child->childNodes as $grandchild ) {
                        if ( $grandchild instanceof DOMElement ? ! $holds($grandchild) : $isText($grandchild) ) {
                            $pure = false;
                            break;
                        }
                    }
                }
                if ( $pure ) {
                    $units[] = $child;
                } else {
                    $walk($child);
                }
            }
        };
        $walk($form);
        $slot = array_filter($units, static fn ($unit): bool => $unit instanceof DOMElement);
        if ( array() === $slot || count($slot) === count(array_filter($units, static fn ($unit): bool => ! is_array($unit))) ) return null;
        $first = array_key_first($slot);
        $run = array_slice($units, $first, (int) array_key_last($slot) - $first + 1);

        return in_array(null, $run, true) ? null : array_map(static fn ($unit): DOMElement => is_array($unit) ? $unit[0] : $unit, $run);
    }

    /** A form owns its purchase controls; a control-less form (an empty option group) does not. */
    private function containsFormWithControls(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('form') as $form ) {
            foreach ( array('input', 'select', 'textarea', 'button') as $tag ) {
                foreach ( $form->getElementsByTagName($tag) as $control ) {
                    if ( 'hidden' !== strtolower($control->getAttribute('type')) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** The capture's responsive counterpart class on a cart control, when declared. */
    private function responsiveCounterpartToken(?DOMElement $control): ?string
    {
        if ( null === $control ) {
            return null;
        }
        foreach ( preg_split('/\s+/', $control->getAttribute('class')) ?: array() as $class ) {
            if ( 1 === preg_match('/^' . preg_quote(CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX, '/') . '[a-f0-9]{12}$/', $class) ) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The element that shows a purchase region's quantity as text between its
     * two stepper buttons (`<button>−</button><span>1</span><button>+</button>`),
     * as script-driven stores draw it: the region has no input of its own, and
     * exactly one such row.
     */
    private static function quantityReadout(DOMElement $region, DOMElement $cartControl): ?DOMElement
    {
        foreach ( $region->getElementsByTagName('input') as $input ) {
            if ( ! in_array(FormControlClassifier::controlType($input), array('radio', 'checkbox', 'hidden'), true) ) return null;
        }
        $readout = null;
        foreach ( $region->getElementsByTagName('*') as $element ) {
            $before = $element->previousElementSibling;
            $after = $element->nextElementSibling;
            if ( 0 !== $element->childElementCount || 1 !== preg_match('/^\s*\d{1,4}\s*$/D', $element->textContent) || FormControlClassifier::isControlElement($element)
                || ! $before instanceof DOMElement || ! $after instanceof DOMElement || 3 !== SourceDom::childElementCount($element->parentNode)
                || 'button' !== strtolower($before->tagName) || 'button' !== strtolower($after->tagName)
                || $before->isSameNode($cartControl) || $after->isSameNode($cartControl) ) {
                continue;
            }
            if ( null !== $readout ) return null;
            $readout = $element;
        }
        return $readout;
    }

    /** The short text directly before a readout's stepper: its visible caption. */
    private static function readoutCaption(DOMElement $readout): ?DOMElement
    {
        $caption = $readout->parentNode instanceof DOMElement ? $readout->parentNode->previousElementSibling : null;
        if ( null === $caption || 0 !== $caption->childElementCount || FormControlClassifier::isControlElement($caption) || preg_match('/^h[1-6]$/i', $caption->tagName) ) return null;
        $text = self::collapsedText($caption);
        return '' !== $text && strlen($text) <= 40 ? $caption : null;
    }

    /** Whether an element is a number input, a `quantity`/`qty` input or a spinbutton. */
    private static function isQuantityField(DOMElement $element): bool
    {
        return 'spinbutton' === SourceDom::role($element)
            || ('input' === strtolower($element->tagName) && ('number' === strtolower($element->getAttribute('type'))
                || in_array(strtolower($element->getAttribute('name')), array( 'quantity', 'qty' ), true)));
    }

    /**
     * Whether the one box around a purchase is a block-flow box with vertical
     * margins. The provider's form replaces what it is anchored on, so
     * anchored on the box it would remove the box's own space.
     */
    private function purchaseBoxKeepsItsSpace(DOMElement $box): bool
    {
        $styles = $this->formFallbackContext->styleResolver;
        if ( null === $styles || ! $styles->hasNonZeroStructuralDeclaration($box, array( 'margin', 'margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end' )) ) return false;
        // Inside a flex or grid box the form would become one of its items.
        $display = $styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, array( 'display' ))['display'] ?? array();
        return array() === preg_grep('/flex|grid/i', $display);
    }

    /** Selector of a region's first quantity control (number input, `quantity`/`qty` field or spinbutton). */
    private function firstQuantityControlSelector(DOMElement $region): string
    {
        foreach ( $region->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) ) continue;
            if ( self::isQuantityField($element) ) {
                return SourceDom::elementSelector($element);
            }
        }

        return SourceDom::elementSelector($region);
    }

    /**
     * A formless purchase region needs a cart control, with optional option inputs.
     * Ownership is deliberately left to the compiler's single-schema-product
     * join and product-grid card guards, not inferred from the control alone.
     *
     * Without a declared product, `$pageHeading` (the page's only h1) may still
     * name one that a card on another page links here. This page cannot see that
     * card, so the finding carries the heading as an internal marker and the
     * artifact compiler keeps it only when a card proves it.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @param list<DOMElement> $summaries
     */
    private function appendFormlessPurchaseFallbacks(DOMElement $body, array &$fallbacks, array $summaries, bool $hasSingleProduct, bool $singleProductSoldOut = false, ?DOMElement $pageHeading = null): void
    {
        $headingText = null === $pageHeading ? '' : self::collapsedText($pageHeading);
        $needsCard = array();
        $regions = array();
        $optionRegions = array();
        $counterpartRegions = array();
        $counterpartQuantityRegions = array();
        $quantityRegions = array();
        $soldOutRegions = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) || ListingControlsRecognizer::inSearchContext($element) ) {
                continue;
            }
            if ( in_array(strtolower($element->tagName), array('main', 'header', 'footer', 'nav', 'form'), true) || $this->insideChromeOrForm($element) ) {
                continue;
            }
            if ( $this->containsFormWithControls($element) ) {
                continue;
            }
            $control = $this->recognizer->cartControlElement($element);
            if ( null === $control && $singleProductSoldOut && FormRuntimeRequirementAnalyzer::holdsQuantityAndSoldOutState($element) ) {
                // The declared out-of-stock product's quantity and stated
                // sold-out state stand in for its add-to-cart action. Keep the
                // smallest region per quantity control (document order visits
                // outer wrappers first), so each device copy has its own.
                $soldOutRegions[$this->firstQuantityControlSelector($element)] = $element;
            }
            if ( null === $control || $control->hasAttribute('form') || SourceDom::hasNonAuthoredAncestor($control) || $this->insideChromeOrForm($control) ) {
                continue;
            }
            foreach ( $summaries as $summary ) {
                if ( SourceDom::elementContains($summary, $control) && $this->recognizer->isCartSummaryControl($element, $control) ) {
                    continue 2;
                }
            }
            $hasOptions = false;
            foreach ( $element->getElementsByTagName('*') as $input ) {
                $tag = strtolower($input->tagName);
                if ( ('select' === $tag || ('input' === $tag && in_array(strtolower($input->getAttribute('type')), array('radio', 'checkbox'), true)))
                    && '' !== trim($input->getAttribute('name')) && ! $input->hasAttribute('form') && ! SourceDom::hasNonAuthoredAncestor($input)
                    // Search filters (listing type, sold/active) are not product options.
                    && ! ListingControlsRecognizer::inSearchContext($input) ) {
                    $hasOptions = true;
                    break;
                }
            }
            if ( ! $hasOptions ) {
                // Grid controls already have their own diagnostic and card ownership.
                for ( $node = $control; $node instanceof DOMElement; $node = $node->parentNode ) {
                    // A detail page lays out its own columns and button row as
                    // grids too: beside a page heading, a grid is a listing
                    // only when it holds product cards apart from that heading.
                    if ( $this->recognizer->isProductGridContainer($node)
                        && (null === $pageHeading || (! SourceDom::elementContains($node, $pageHeading) && array() !== $this->recognizer->productCardsForContainer($node))) ) {
                        continue 2;
                    }
                }
                // A price and checkout control alone can describe a paywall or
                // upsell. Outside a grid, require the compiler's product evidence,
                // or a capture-declared counterpart of a proven purchase control.
                $product = $this->recognizer->productCardData($element);
                $admitsProduct = $hasSingleProduct || (null !== $pageHeading && SourceDom::elementContains($element, $pageHeading));
                if ( null === $product || ! $admitsProduct ) {
                    // As for a script-driven purchase form, the declared
                    // product's quantity and add-to-cart action are that
                    // evidence when no region also holds its name and price.
                    if ( $admitsProduct && FormRuntimeRequirementAnalyzer::holdsQuantityAndAddToCartAction($element) ) {
                        $quantityRegions[SourceDom::elementSelector($control)] = $element;
                        if ( ! $hasSingleProduct ) $needsCard[SourceDom::elementSelector($control)] = true;
                    }
                    $token = $this->responsiveCounterpartToken($control);
                    if ( null !== $token ) {
                        $counterpartRegions[$token][SourceDom::elementSelector($control)] = $element;
                        foreach ( $element->getElementsByTagName('input') as $input ) {
                            if ( 'number' === strtolower($input->getAttribute('type')) && ! SourceDom::hasNonAuthoredAncestor($input) ) {
                                $counterpartQuantityRegions[$token][SourceDom::elementSelector($control)] = $element;
                                break;
                            }
                        }
                    }
                    continue;
                }
            }
            // Document order visits outer wrappers first. Prefer the smallest
            // region with options; otherwise retain the smallest control wrapper.
            $selector = SourceDom::elementSelector($control);
            $regions[$selector] = $element;
            if ( $hasOptions ) {
                $optionRegions[$selector] = $element;
            } elseif ( ! $hasSingleProduct ) {
                $needsCard[$selector] = true;
            }
        }
        $regions += $quantityRegions;
        // A sold-out panel is admitted only when no cart control on the page
        // already anchors the purchase placement.
        if ( array() === $regions ) {
            $regions = $soldOutRegions;
        }
        // Another device document's copy of a proven purchase control is the
        // same purchase placement, so it needs its own runtime binding. Prefer
        // the smallest copy region that also holds its quantity input.
        // Named options are evidence of their own.
        $needsCard = array_diff_key($needsCard, $optionRegions);
        foreach ( $regions as $regionSelector => $element ) {
            $token = $this->responsiveCounterpartToken($this->recognizer->cartControlElement($element));
            $copies = null === $token ? array() : array_replace($counterpartRegions[$token] ?? array(), $counterpartQuantityRegions[$token] ?? array());
            foreach ( $copies as $counterpartSelector => $counterpart ) {
                if ( isset($regions[$counterpartSelector]) ) continue;
                $regions[$counterpartSelector] = $counterpart;
                if ( isset($needsCard[$regionSelector]) ) $needsCard[$counterpartSelector] = true;
            }
        }
        $regions = array_replace($regions, $optionRegions);
        // Findings that still need a card never displace proven ones.
        $regions = array_diff_key($regions, $needsCard) + $regions;
        foreach ( array_slice($regions, 0, self::MAX_CANDIDATES, true) as $regionSelector => $element ) {
            $binding = $this->blockBindings->binding(array(), 'commerce_add_to_cart_form', $this->runtimeIslands->runtimeDomSelectorsForElement($element), $element);
            // A details column may be the smallest common ancestor without
            // being a purchase-only wrapper. Anchor its contiguous control run,
            // not the heading, price or prose alongside it.
            $run = array();
            $hasNonControl = false;
            $containsCart = false;
            $control = $this->recognizer->cartControlElement($element);
            $attributeOnly = $control instanceof DOMElement && CommerceStructureRecognizer::isAddToCartButton($control)
                && $this->recognizer->cartControlElement($element, false, false) !== $control;
            foreach ( $element->childNodes as $child ) {
                if ( ! $child instanceof DOMElement ) {
                    if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) {
                        $hasNonControl = true;
                        if ( $containsCart ) break;
                        $run = array();
                    }
                    continue;
                }
                $hasControl = $child === $control || null !== $this->recognizer->cartControlElement($child, false, $attributeOnly)
                    || in_array(strtolower($child->tagName), array('select', 'input'), true)
                    || $child->getElementsByTagName('select')->length > 0 || $child->getElementsByTagName('input')->length > 0;
                if ( ! $hasControl ) {
                    $hasNonControl = true;
                    if ( $containsCart ) {
                        break;
                    }
                    $run = array();
                    continue;
                }
                $run[] = $child;
                $containsCart = $containsCart || $child === $control || null !== $this->recognizer->cartControlElement($child, false, $attributeOnly);
            }
            // The run's one box can still be a row that sets the purchase beside
            // links ("Design one like this"). Replacing it would remove them.
            if ( $containsCart && 1 === count($run) ) {
                $this->setPurchaseBesideLinks($binding, $run[0], $control);
            }
            // Anchoring several controls groups their blocks. A finding the
            // compiler may still drop must leave the page as it was, unless the
            // page also holds a quantity control.
            if ( isset($needsCard[$regionSelector]) && count($run) > 1 && ! FormRuntimeRequirementAnalyzer::holdsQuantityAndAddToCartAction($element) ) {
                continue;
            }
            if ( $hasNonControl && $containsCart && array() !== $run ) {
                // A transparent wrapper may disappear when its only child becomes a button block.
                if ( 1 === count($run) && $control instanceof DOMElement && $control->parentNode === $run[0]
                    && 1 === SourceDom::childElementCount($run[0]) && trim($run[0]->textContent) === trim($control->textContent)
                    && CommerceStructureRecognizer::isAddToCartButton($control) ) {
                    $run = array($control);
                }
                $binding['_binding_control_run_selectors'] = array_map(
                    static fn (DOMElement $child): string => SourceDom::elementSelector($child),
                    $run
                );
                if ( 1 === count($run) && $run[0] !== $control && $this->purchaseBoxKeepsItsSpace($run[0]) ) {
                    $binding['_binding_keeps_box'] = true;
                }
            }
            // Share the form builders and their source-order enumeration. The
            // recognized cart control may be a non-native role=button element.
            $readout = null === $control ? null : self::quantityReadout($element, $control);
            $additionalControls = array_values(array_filter(array($control, $readout)));
            $emitted = array();
            $controls = $this->metadataBuilder->controls($element, $additionalControls, null, $emitted);
            // Without a form owner no control submits, so its type attribute
            // cannot say which one adds to the cart. Name the recognized cart
            // action, so a consumer tells it apart from quantity steppers and
            // secondary actions in the same region.
            $purchaseAction = null === $control ? false : array_search($control, $emitted, true);
            if ( is_int($purchaseAction) && isset($controls[$purchaseAction]) ) {
                $controls[$purchaseAction]['purchase_action'] = true;
            }
            // The readout holds the quantity a number input would.
            $caption = null;
            $quantity = null === $readout ? false : array_search($readout, $emitted, true);
            if ( is_int($quantity) && isset($controls[$quantity]) ) {
                $controls[$quantity] = array('type' => 'number', 'value' => trim($readout->textContent)) + $controls[$quantity];
                $caption = self::readoutCaption($readout);
                if ( null !== $caption ) {
                    $controls[$quantity]['label'] = self::collapsedText($caption);
                    unset($controls[$quantity]['label_visible']);
                }
            }
            // A quantity field named only by an ARIA attribute can still show its
            // fieldset's legend as the caption.
            $captioned = $readout;
            foreach ( null === $readout ? $emitted : array() as $index => $field ) {
                if ( ! self::isQuantityField($field) || false !== ($controls[$index]['label_visible'] ?? null) ) continue;
                $legend = FormControlLabel::soleFieldLegend($field);
                if ( null === $legend || ($this->formFallbackContext->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($legend) ?? false)
                    || 1 !== preg_match('/^(.{0,40}?[^\s*])\s*(\*{0,4})$/Du', self::collapsedText($legend), $words) ) continue;
                $controls[$index]['label'] = $words[1];
                unset($controls[$index]['label_visible']);
                if ( '' !== $words[2] ) {
                    $controls[$index]['required_text'] = $words[2];
                    unset($controls[$index]['required_indicator']);
                }
                $captioned = $field;
                $caption = $legend;
                break;
            }
            $presentationGraph = (new FormPresentationGraphBuilder(
                fn (DOMElement $control, string $value): string => $this->formFallbackContext->resolvePresentationValue($control, $value),
                fn (DOMElement $element): string => $this->formFallbackContext->sanitizeInlineSvgMarkup($element),
                fn (DOMElement $control): ?DOMElement => $this->metadataBuilder->requiredMarker($control),
                selectorMatchCache: $this->session->sourceStyleResolutionState()->selectorMatchCache,
                additionalControls: $additionalControls,
                controlCaption: null === $caption ? null : array( 'control' => $captioned, 'caption' => $caption )
            ))->build(
                $element,
                $this->session->authorStyleAnalysis()->stylesheetAssets(true),
                $this->session->sourceStyleResolutionState()->formLayoutCss(),
                $this->formFallbackContext->styleResolver
            );
            $finding = FallbackDiagnostic::build(array(
                'type' => 'html',
                'reason' => 'commerce_controls_require_runtime',
                'diagnostic_code' => 'html_commerce_controls_fallback',
                'kind' => 'html_commerce_controls_fallback',
                'message' => 'A formless cart control, with or without purchase options, requires commerce runtime binding.',
                'source_format' => 'html',
                'tag' => strtolower($element->tagName),
                'selector' => SourceDom::elementSelector($element),
                'context' => $this->sourceElementDescription->sourceContext($element, includeStructureSignals: false, retainLinkTabindex: true),
                'binding' => $binding,
                'controls' => $controls,
                'control_count' => count($controls),
                'presentation_graph' => $presentationGraph,
            ) + (isset($needsCard[$regionSelector]) ? array('_requires_card_product' => $headingText) : array()), $this->provenance->fallback());
            if ( $control instanceof DOMElement && CommerceStructureRecognizer::isAddToCartButton($control) ) {
                $key = CommerceStructureRecognizer::purchaseActionKey($control);
                foreach ( $emitted as $other ) {
                    if ( $other === $control || ! CommerceStructureRecognizer::isLabelledCartButton($other) ) continue;
                    $otherKey = CommerceStructureRecognizer::purchaseActionKey($other);
                    if ( '' !== $key && '' !== $otherKey && $otherKey !== $key ) continue 2;
                }
                if ( null === $key ) continue;
                if ( '' !== $key ) $finding['purchase_action_key'] = $key;
                if ( $attributeOnly ) {
                    if ( '' === $key ) continue;
                    $heading = $pageHeading ?? $this->soleHeading($body);
                    if ( null === $heading || ! SourceDom::elementContains($element, $heading) ) continue;
                    // A sticky copy can share a wrapper with the entire detail page.
                    foreach ( $run as $box ) {
                        if ( SourceDom::elementContains($box, $heading) ) continue 2;
                    }
                    $finding['purchase_action_heading'] = self::collapsedText($heading);
                }
            }
            $fallbacks[] = $finding;
        }
    }

    /**
     * Name the boxes around the purchase control that leave a row's links
     * outside, outermost first, for the finalizer to anchor on the first one
     * that has its own block. A box with another control (a quantity stepper,
     * "Buy now") or plain text (a label) is part of the purchase, so narrowing
     * stops there.
     *
     * @param array<string,mixed> $binding
     */
    private function setPurchaseBesideLinks(array &$binding, DOMElement $row, ?DOMElement $control): void
    {
        $boxes = array();
        for ( $box = $row; $box !== $control; $box = $inner ) {
            $inner = null;
            $links = 0;
            foreach ( $box->childNodes as $child ) {
                if ( ! $child instanceof DOMElement ) {
                    if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) break 2;
                } elseif ( null === $inner && ( $child === $control || null !== $this->recognizer->cartControlElement($child) ) ) {
                    $inner = $child;
                } elseif ( $this->holdsOnlyLinks($child) ) {
                    ++$links;
                } else {
                    break 2;
                }
            }
            if ( null === $inner ) break;
            // Every box inside the innermost link is free of links.
            if ( $links > 0 ) $boxes = array();
            if ( $links > 0 || array() !== $boxes ) $boxes[] = SourceDom::elementSelector($inner);
        }
        if ( array() !== $boxes ) $binding['_binding_purchase_box_selectors'] = $boxes;
    }

    /** Whether all of an element's text is in links and it holds no control. */
    private function holdsOnlyLinks(DOMElement $element): bool
    {
        $isLink = static fn (DOMElement $node): bool => 'a' === strtolower($node->tagName) && '' !== trim($node->getAttribute('href')) && 'button' !== strtolower($node->getAttribute('role'));
        $linked = '';
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            if ( $isLink($node) ) {
                $linked .= self::collapsedText($node);
            } elseif ( in_array(strtolower($node->tagName), array( 'button', 'input', 'select', 'textarea' ), true) || 'button' === strtolower($node->getAttribute('role')) ) {
                return false;
            }
        }
        return '' !== $linked && str_replace(' ', '', $linked) === str_replace(' ', '', self::collapsedText($element));
    }

    private static function collapsedText(DOMElement $element): string
    {
        return trim(preg_replace('/\s+/u', ' ', $element->textContent ?? '') ?? '');
    }

    /** The page's only authored h1 with text. */
    private function soleHeading(DOMElement $body): ?DOMElement
    {
        $sole = null;
        foreach ( $body->getElementsByTagName('h1') as $heading ) {
            if ( SourceDom::hasNonAuthoredAncestor($heading) || '' === self::collapsedText($heading) ) continue;
            if ( null !== $sole ) return null;
            $sole = $heading;
        }
        return $sole;
    }

    /**
     * Whether `$node` sits inside page chrome or a form, which never owns a
     * purchase region. A wrapper that encloses a header's cart link resolves
     * to that chrome control, so the resolved control needs the same check as
     * the candidate wrapper itself.
     */
    private function insideChromeOrForm(DOMElement $node): bool
    {
        for ( $ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $tag = strtolower($ancestor->tagName);
            if ( in_array($tag, array('form', 'nav'), true) ) {
                return true;
            }
            if ( in_array($tag, array('header', 'footer'), true) ) {
                // Section-owned headers/footers are content, not page chrome.
                for ( $scope = $ancestor->parentNode; $scope instanceof DOMElement; $scope = $scope->parentNode ) {
                    if ( ShellLandmarkPolicy::isContentRegionTag($scope->tagName) || in_array(strtolower($scope->tagName), array('main', 'nav'), true) ) {
                        continue 2;
                    }
                }
                return true;
            }
        }

        return false;
    }

    /**
     * Surface each cart view — a script-owned region holding the order summary
     * (amount rows, a total and a checkout control) and the line items the
     * script renders into it — so a shop provider can put its own cart where
     * the source's client-side cart was. The layout blocks are unchanged.
     *
     * The binding anchors on the cart view's script scope: the outermost
     * runtime DOM target around the summary, below and excluding containers of
     * page landmarks. That is
     * the element the source script looks up before rendering, so a provider
     * that replaces it also retires the source's cart rendering instead of
     * leaving it to draw a second, empty cart beside the provider's. A summary
     * outside any runtime scope anchors on itself.
     *
     * A cart page captured while the cart was empty has no summary. Its empty
     * message anchors the cart instead, so the page can show items at all.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @param list<DOMElement> $summaries
     */
    private function appendCartViewFallbacks(DOMElement $body, array &$fallbacks, array $summaries): void
    {
        $scopes = array();
        // A drawer's summary is site chrome; only a cart in the page itself
        // means the page's own cart is already found.
        $emptyRegions = array_filter($summaries, fn (DOMElement $summary): bool => 'site_chrome' !== $this->cartViewPlacement($summary)) ? array() : $this->recognizer->emptyCartPageRegions($body);
        $summaries = array_merge($emptyRegions, $summaries);
        foreach ( $summaries as $summary ) {
            if ( SourceDom::hasNonAuthoredAncestor($summary) ) {
                continue;
            }
            if ( count($scopes) >= self::MAX_CANDIDATES ) {
                break;
            }
            $scope = $this->cartViewScope($summary);
            if ( $this->containsPageLandmark($scope) ) {
                $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                    'code' => 'runtime_binding_declined',
                    'severity' => 'warning',
                    'message' => 'Declined a cart binding whose only scope contains page landmarks.',
                    'source' => self::class,
                    'context' => array('reason' => 'page_wide_cart_scope', 'role' => 'commerce_cart', 'selector' => SourceDom::elementSelector($scope)),
                ));
                continue;
            }
            $id = spl_object_id($scope);
            if ( isset($scopes[$id]) ) {
                continue;
            }
            $scopes[$id] = true;
            // The cart provider replaces the whole scope, including its forms.
            $formSelectors = array();
            foreach ( SourceDom::subtreeElements($scope) as $node ) {
                if ( 'form' === strtolower($node->tagName) ) {
                    $formSelectors[SourceDom::elementSelector($node)] = true;
                }
            }
            $fallbacks = array_values(array_filter($fallbacks, static fn (array $finding): bool =>
                'html_form_fallback' !== ($finding['diagnostic_code'] ?? '')
                || ! isset($formSelectors[$finding['selector'] ?? ''])
            ));
            $runtimeSelectors = $this->runtimeIslands->runtimeDomSelectorsForElement($scope);
            $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
                'type'              => 'html',
                'reason'            => 'cart_view_requires_commerce_runtime',
                'diagnostic_code'   => 'html_cart_view_fallback',
                'kind'              => 'html_cart_view_fallback',
                'message'           => in_array($summary, $emptyRegions, true)
                    ? 'A cart page captured with an empty cart was detected; its line items and totals come from a client-side cart, so a shop provider must supply the cart in place of the empty message.'
                    : 'A cart view (order summary with totals and a checkout control) was detected; its line items and totals come from a client-side cart, so a shop provider must supply the cart in its place.',
                'source_format'     => 'html',
                'tag'               => strtolower($scope->tagName),
                'selector'          => SourceDom::elementSelector($scope),
                'summary_selector'  => SourceDom::elementSelector($summary),
                'placement'         => $this->cartViewPlacement($scope),
                'runtime_selectors' => $runtimeSelectors,
                'context'           => $this->sourceElementDescription->sourceContext($scope, includeStructureSignals: false, retainLinkTabindex: true),
                'binding'           => $this->blockBindings->binding(array(), 'commerce_cart', $runtimeSelectors, $scope),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value), $this->provenance->fallback());
        }
    }

    /**
     * Surface each checkout view — a script-owned region holding the customer
     * contact fields, an address group, a payment mount and an order summary
     * or total — so a shop provider can put its own checkout where the
     * source's client-side checkout was. The layout blocks are unchanged.
     *
     * The binding anchors on the script-owned region the source script looks
     * up, so a provider that replaces it also retires the source's checkout
     * rendering together with the source fallbacks it covered: the region's
     * own unsupported-element findings (a script-defined element the engine
     * cannot prove or convert) and any cart view finding over the same region
     * are superseded here — a checkout is never also declared as a cart.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function appendCheckoutViewFallbacks(DOMElement $body, array &$fallbacks): void
    {
        $regions = array();
        // A captured checkout carries no source scripts, so an autonomous custom
        // element is script ownership evidence on its own.
        $isRuntimeScope = fn (DOMElement $node): bool => CustomElementRuntimeDependency::isCustomElementTag(strtolower($node->tagName))
            || array() !== $this->runtimeIslands->runtimeDomSelectorsForElement($node);
        foreach ( $this->recognizer->checkoutRegions($body, $isRuntimeScope) as $region ) {
            if ( SourceDom::hasNonAuthoredAncestor($region) ) {
                continue;
            }
            $regions[] = array('element' => $region, 'selector' => SourceDom::elementSelector($region), 'runtime_selectors' => $this->runtimeIslands->runtimeDomSelectorsForElement($region));
        }
        $regions = array_slice($regions, 0, self::MAX_CANDIDATES);
        if ( array() === $regions ) {
            return;
        }
        $this->supersedeCoveredFallbacks($fallbacks, array_column($regions, 'selector'));
        foreach ( $regions as $region ) {
            $fallbacks[] = FallbackDiagnostic::build(array_filter(array(
                'type'              => 'html',
                'reason'            => 'checkout_view_requires_commerce_runtime',
                'diagnostic_code'   => 'html_checkout_view_fallback',
                'kind'              => 'html_checkout_view_fallback',
                'message'           => 'A checkout view (customer, address and payment fields beside an order summary) was detected; its fields, payment and totals come from a client-side checkout, so a shop provider must supply the checkout in its place.',
                'source_format'     => 'html',
                'tag'               => strtolower($region['element']->tagName),
                'selector'          => $region['selector'],
                'runtime_selectors' => $region['runtime_selectors'],
                'context'           => $this->sourceElementDescription->sourceContext($region['element'], includeStructureSignals: false, retainLinkTabindex: true),
                'binding'           => $this->blockBindings->binding(array(), 'commerce_checkout', $region['runtime_selectors'], $region['element']),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value), $this->provenance->fallback());
        }
    }

    /**
     * The checkout binding replaces the whole region, so the source fallbacks
     * it covers are superseded: the region's unsupported-element findings and
     * a cart view finding over the same region are retired with the checkout
     * binding standing in their place.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @param list<string> $regionSelectors
     */
    private function supersedeCoveredFallbacks(array &$fallbacks, array $regionSelectors): void
    {
        $covered = static function (string $findingSelector) use ($regionSelectors): bool {
            foreach ( $regionSelectors as $selector ) {
                if ( $findingSelector === $selector || str_starts_with($findingSelector, $selector . ' > ') ) {
                    return true;
                }
            }

            return false;
        };
        $fallbacks = array_values(array_filter($fallbacks, static function (mixed $fallback) use ($covered): bool {
            if ( ! is_array($fallback) || ! in_array((string) ($fallback['diagnostic_code'] ?? ''), array( 'html_unsupported_element', CustomElementRuntimeDependency::UNPROVEN_CODE, 'html_cart_view_fallback' ), true) ) {
                return true;
            }
            $findingSelector = ArrayField::string($fallback, 'selector');

            return '' === $findingSelector || ! $covered($findingSelector);
        }));
    }

    /**
     * Cart drawers are reusable site chrome: a cart in a dialog anywhere, or a
     * hidden cart outside the page's main content. A dialog overlays the page
     * rather than being part of it, so it is a drawer even when no ancestor
     * hides it in the captured markup (a theme hiding it through a class).
     */
    private function cartViewPlacement(DOMElement $scope): string
    {
        for ( $node = $scope; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'dialog' === strtolower($node->tagName)
                || in_array(strtolower(SourceDom::attr($node, 'role')), array( 'dialog', 'alertdialog' ), true)
                || 'true' === strtolower(SourceDom::attr($node, 'aria-modal')) ) {
                return 'site_chrome';
            }
        }
        $hidden = SourceDom::hasAriaHiddenAncestor($scope);
        for ( $node = $scope; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'main' === strtolower($node->tagName) || 'main' === strtolower(SourceDom::attr($node, 'role')) ) {
                return '';
            }
            $hidden = $hidden || $node->hasAttribute('hidden')
                || CssValueInspector::hidesBox(SourceDeclarations::inline($node));
        }

        return $hidden ? 'site_chrome' : '';
    }

    /** The outermost runtime target or enclosing cart form below page landmarks, else the summary. */
    private function cartViewScope(DOMElement $summary): DOMElement
    {
        $scope = $summary;
        for ( $node = $summary; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( in_array(strtolower($node->tagName), array( 'html', 'body', 'main', 'header', 'footer', 'nav' ), true)
                || $node->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE)
                || '' !== ShellLandmarkPolicy::elementLandmarkKind($node)
                || $this->containsPageLandmark($node) ) {
                break;
            }
            // The summary's checkout control belongs to its enclosing form;
            // replacing only an inner totals wrapper would leave that form behind.
            if ( 'form' === strtolower($node->tagName) || array() !== $this->runtimeIslands->runtimeDomSelectorsForElement($node) ) {
                $scope = $node;
            }
        }

        return $scope;
    }

    /** App wrappers containing page landmarks are not replaceable cart regions. */
    private function containsPageLandmark(DOMElement $element): bool
    {
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( in_array(strtolower($descendant->tagName), array('main', 'header', 'footer', 'nav'), true)
                || '' !== ShellLandmarkPolicy::elementLandmarkKind($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    private function productCardsForContainer(DOMElement $container, array $blocks = array()): array
    {
        $products = array();
        // A card with its own cart control anchors on that control (existing,
        // proven path). A card with no cart control at all — the buy action
        // lives on a per-item detail page, not the browse grid — has nothing
        // per-card to anchor on, so every such card in this grid instead
        // shares one anchor: the grid container's own emitted block, resolved
        // later against the page's actual block tree during fallback-binding
        // finalization, exactly like the div-pseudo-form anchor
        // (blocks-engine#718/#1975). Computed lazily and once per container
        // since most grids never need it. `null` means "not computed yet";
        // `array()` means "computed and could not be resolved" (declined).
        $collectionBinding = null;
        $cards = array();
        foreach ( $container->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $cards[] = array($child, $this->recognizer->productCardData($child));
            }
        }
        // Priced cards that qualify the grid on their own also vouch for
        // unpriced siblings of the same card kind (see
        // `CommerceStructureRecognizer::unpricedSiblingCardData()`). They never
        // count toward qualifying the grid itself.
        $priced = array_values(array_filter($cards, static fn (array $card): bool => null !== $card[1]));
        $strong = array_filter($priced, fn (array $card): bool => $this->recognizer->isSchemaProductCard($card[0]) || null !== $this->recognizer->cartControlElement($card[0]));
        if ( count($priced) >= 2 && ( array() !== $strong || count($priced) >= self::MIN_IMAGE_ONLY_QUALIFIED_CARDS ) ) {
            $pricedElements = array_column($priced, 0);
            foreach ( $cards as $index => $card ) {
                if ( null === $card[1] ) {
                    $cards[$index][1] = $this->recognizer->unpricedSiblingCardData($card[0], $pricedElements);
                }
            }
        }
        ['cards' => $cards, 'captions' => $captions] = $this->recognizer->withoutSharedCaptions($cards);
        foreach ( $cards as [$child, $product] ) {
            if ( null !== $product ) {
                // Stripped by the caller like the marker below.
                $product['_card_captions'] = $captions;
                // Internal marker consumed and stripped by the caller
                // (`appendProductGridFallbacks()`) before this reaches a
                // published finding; never part of the diagnostic contract.
                // A product of the caller's declared catalog is strong evidence.
                $action = $this->recognizer->cartControlElement($child);
                $product['_catalog_image_only'] = true !== ($product['catalog_product'] ?? false) && ! $this->recognizer->isSchemaProductCard($child) && null === $action;
                if ( $action instanceof DOMElement && CommerceStructureRecognizer::isAddToCartButton($action) ) {
                    $key = CommerceStructureRecognizer::purchaseActionKey($action);
                    if ( null !== $key && '' !== $key ) $product['purchase_action_key'] = $key;
                }
                $card = $this->blockForSourceSelector($blocks, SourceDom::elementSelector($child));
                if ( is_int($card['_source_provenance_id'] ?? null) ) {
                    // Internal marker consumed by fallback-binding
                    // finalization to build the grid's item template.
                    $product['_card_provenance_id'] = $card['_source_provenance_id'];
                }
                $binding = $this->commerceBindingForCard($child, $blocks);
                if ( array() === $binding ) {
                    $collectionBinding ??= $this->blockBindings->binding(array(), 'commerce_collection', array(), $container);
                    $binding = $collectionBinding;
                }
                if ( array() !== $binding ) {
                    $product['binding'] = $binding;
                }
                $products[] = $product;
            }
        }

        return $products;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private function commerceBindingForCard(DOMElement $card, array $blocks): array
    {
        if ( array() === $blocks ) {
            return array();
        }
        $control = $this->recognizer->cartControlElement($card);
        if ( null === $control ) {
            return array();
        }
        $block = $this->blockForSourceSelector($blocks, SourceDom::elementSelector($control));
        if ( null === $block ) {
            return array();
        }
        return $this->blockBindings->binding($block, 'commerce_controls', $this->runtimeIslands->runtimeDomSelectorsForElement($control));
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @return array<string, mixed>|null
     */
    private function blockForSourceSelector(array $blocks, string $selector): ?array
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }
            // A coalesced wrapper chain (a render-neutral div around one block
            // child, folded into one layout-shell block) carries the plural ids
            // of every source element it wraps, so an element folded into such
            // a block still anchors on it — the same lookup the compilation's
            // binding-provenance index does at finalization. The matched id is
            // written back as the block's singular provenance id (on the
            // returned copy, never the tree) so the callers'
            // `_source_provenance_id` reads keep working for both shapes.
            $provenanceIds = is_array($block['_source_provenance_ids'] ?? null)
                ? $block['_source_provenance_ids']
                : array($block['_source_provenance_id'] ?? null);
            foreach ( array_filter($provenanceIds, 'is_int') as $provenanceId ) {
                if ( $selector === ($this->provenance->source($provenanceId)['selector'] ?? null) ) {
                    $block['_source_provenance_id'] = $provenanceId;
                    return $block;
                }
            }
            $nested = $this->blockForSourceSelector(ArrayField::array($block, 'innerBlocks'), $selector);
            if ( null !== $nested ) {
                return $nested;
            }
        }
        return null;
    }

}
