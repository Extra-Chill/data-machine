<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\LetterCurrency;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SchemaProductEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\BoxTreeWrapperEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use DOMDocument;
use DOMElement;
use DOMNode;
use WeakMap;
use SplObjectStorage;

/**
 * Generic commerce-structure recognition: schema.org Product/Offer evidence,
 * currency-formatted prices, and the name + price + cart-control triad.
 *
 * Detection reads structural/semantic signals and schema.org vocabulary — never
 * a shop-provider name, fixture name, or specific class string.
 */
final class CommerceStructureRecognizer
{
    /** Commerce words grouped by their recognition role, shared by controls and identity checks. */
    private const COMMERCE_WORDS = array(
        'cart' => array( 'cart', 'carrito', 'cesta', 'carrinho', 'cesto', 'panier', 'warenkorb', 'carrello', 'winkelwagen', 'winkelmand' ),
        'container' => array( 'bag', 'basket' ),
        'add' => array( 'add', 'agregar', 'añadir', 'adicionar', 'adiciona', 'ajouter', 'ajoutez', 'hinzufügen', 'aggiungi', 'aggiungere', 'toevoegen' ),
        'buy' => array( 'buy', 'purchase', 'comprar', 'compra', 'compre', 'acheter', 'achetez', 'kaufen', 'kaufe', 'acquista', 'acquistare', 'kopen', 'koop' ),
        'checkout' => array( 'checkout' ),
        'order' => array( 'order' ),
        // "In den Warenkorb" and "In winkelwagen" name the action without a verb.
        'compact' => array( 'addtocart', 'add-to-cart', 'in den warenkorb', 'in winkelwagen' ),
        'empty' => array( 'empty', 'vacío', 'vacio', 'vacía', 'vacia', 'vazio', 'vazia', 'vide', 'leer', 'vuoto', 'leeg' ),
        'close' => MenuVocabulary::CLOSE_WORDS,
    );

    /** @var SplObjectStorage<DOMElement, array<string, mixed>|null> Retains wrappers for stable native identity during this compilation. */
    private SplObjectStorage $singleProductCards;

    /** @var WeakMap<DOMDocument, bool> Schema evidence is shared by all candidates in a document. */
    private static ?WeakMap $singleProductDocuments = null;

    /** @var WeakMap<DOMDocument, CatalogProductEvidence> The caller's declared catalog, shared by all candidates in a document. */
    private static ?WeakMap $catalogDocuments = null;

    /**
     * Retain full-page schema evidence when conversion parses only the body,
     * and the caller's declared product catalog for the document's cards.
     */
    public static function registerSourceDocument(DOMDocument $document, bool $hasSingleProduct, ?CatalogProductEvidence $catalog = null): void
    {
        self::$singleProductDocuments ??= new WeakMap();
        self::$singleProductDocuments[$document] = $hasSingleProduct;
        self::$catalogDocuments ??= new WeakMap();
        if (null !== $catalog) {
            self::$catalogDocuments[$document] = $catalog;
        } else {
            unset(self::$catalogDocuments[$document]);
        }
    }

    public function __construct(
        private readonly SourceElementClassifier $classifier = new SourceElementClassifier(),
        /** @var \Closure(DOMElement): ?array|null */
        private readonly ?\Closure $svgImageReference = null
    ) {
        $this->singleProductCards = new SplObjectStorage();
        self::$singleProductDocuments ??= new WeakMap();
    }

    /** Only relax breadcrumb hierarchy checks on a recognizable commerce surface. */
    public function hasProductBreadcrumbContext(DOMElement $root): bool
    {
        $document = $root->ownerDocument;
        $purchase = $this->hasPurchaseAffordance($root);
        if ($purchase && $document instanceof DOMDocument && (self::$singleProductDocuments[$document] ?? false)) return true;
        foreach ($root->getElementsByTagName('*') as $element) {
            if (!$this->isProductGridContainer($element)) continue;
            foreach ($this->productCardsForContainer($element) as $card) {
                if ($purchase || !empty($card['has_cart_control'])) return true;
            }
        }
        return false;
    }

    /** `$context` is the text's place in the document, whose cards vouch for a currency written in letters. */
    public function looksLikePriceText(string $text, ?DOMNode $context = null): bool
    {
        $text = LetterCurrency::asSign($text, $context);

        return (bool) preg_match('/(?:\p{Sc}[\s\x{a0}]?\d|\d[\d\s\x{a0}.,]*[\s\x{a0}]?\p{Sc}|\d+(?:[.,]\d{2})?[\s\x{a0}]?(?:usd|eur|gbp|cad|aud)\b)/iu', self::withoutAggregateAmounts(trim($text)));
    }

    /**
     * Remove aggregate figures such as "$370M+ total sales" or "$2.5 billion":
     * a magnitude suffix makes the amount a statistic, not a price a shopper pays.
     */
    private static function withoutAggregateAmounts(string $text): string
    {
        return preg_replace('/\p{Sc}[\s\x{a0}]?\d[\d.,]*(?:[\s\x{a0}]?(?:k|m|mm|b|bn|thousand|million|billion|trillion)\b\+?)/iu', ' ', $text) ?? $text;
    }

    /**
     * Whether an element is a plausible product-grid container: a list (ul/ol) or
     * an element the structure classifier already flags as grid_like. A lone
     * purchase-form card on a single-schema-product page is a detail layout,
     * not a listing (blocks-engine#6351).
     * A row whose columns each wrap one card is the grid, whatever its own
     * class says, and none of those columns is. A box around one linked card
     * needs no grid class (see `framesLinkedCard()`).
     */
    public function isProductGridContainer(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ! in_array($tagName, array( 'ul', 'ol' ), true) ) {
            if ( ! $this->isGridLike($element) ) {
                return array() !== $this->singleCardColumns($element) || $this->framesLinkedCard($element);
            }
            if ( $element->parentNode instanceof DOMElement && $this->isSingleCardColumn($element) ) {
                if ( in_array(strtolower($element->parentNode->tagName), array( 'ul', 'ol' ), true) ) {
                    return false;
                }
                foreach ( $this->singleCardColumns($element->parentNode) as $column ) {
                    if ( $element->isSameNode($column) ) {
                        return false;
                    }
                }
            }
        }

        return ! $this->isSingleProductDetailContainer($element);
    }

    /**
     * The columns of one kind an element repeats, each around one product
     * card. A single column is no repetition. A product loop replaces all the
     * grid holds, so any other content beside the columns (a category heading,
     * a note, a banner, a column of several products) leaves each of them a
     * grid of its own.
     *
     * @return list<DOMElement>
     */
    private function singleCardColumns(DOMElement $row): array
    {
        if ( in_array(strtolower($row->tagName), array( 'html', 'body' ), true) ) {
            return array();
        }
        $columns = array();
        $kind = null;
        foreach ( $row->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) {
                    return array();
                }
                continue;
            }
            $childKind = $this->gridClassKind($child);
            if ( null !== $childKind && ( null === $kind || $kind === $childKind ) && $this->isSingleCardColumn($child) ) {
                $kind = $childKind;
                $columns[] = $child;
            } elseif ( $this->rendersContent($child) ) {
                return array();
            }
        }

        return count($columns) > 1 ? $columns : array();
    }

    /**
     * Whether an element only frames one link that is a whole product card: it
     * shows the product's name, price and add-to-cart button, and it opens the
     * product. Such a card stands alone on a page without any grid around it.
     * One of a grid's cards belongs to that grid.
     */
    private function framesLinkedCard(DOMElement $element): bool
    {
        $link = null;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->rendersContent($child) ) {
                if ( null !== $link || 'a' !== strtolower($child->tagName) ) {
                    return false;
                }
                $link = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) {
                return false;
            }
        }
        $product = null === $link ? null : $this->productCardData($link);
        if ( null === $product || ! isset($product['price'], $product['url']) || true !== $product['has_cart_control'] ) {
            return false;
        }
        for ( $card = $element; $card->parentNode instanceof DOMElement; $card = $card->parentNode ) {
            if ( null === $this->productCardData($card) ) {
                break;
            }
            if ( $this->isProductGridContainer($card->parentNode) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether an element shows text, media or a control, unlike an empty script target. */
    private function rendersContent(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'script', 'style', 'template', 'noscript' ), true) ) {
            return false;
        }
        if ( in_array($tagName, array( 'img', 'svg', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed', 'input', 'select', 'textarea', 'button', 'hr' ), true) ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ? $this->rendersContent($child) : XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an element only wraps one product card, and nothing but its class
     * suggests a grid. A list or a declared grid display is a grid of its own.
     */
    private function isSingleCardColumn(DOMElement $element): bool
    {
        if ( in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true) || $this->declaresGrid($element) || null === $this->gridClassKind($element) ) {
            return false;
        }
        $card = null;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $card ) {
                    return false;
                }
                $card = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent) ) {
                return false;
            }
        }

        return null !== $card && null !== $this->productCardData($card) && null !== $this->productCardData($element);
    }

    /** A lone card containing the schema product's purchase action is a detail layout. */
    private function isSingleProductDetailContainer(DOMElement $container): bool
    {
        $cards = array();
        foreach ( $container->childNodes as $child ) {
            if ( $child instanceof DOMElement && null !== $this->productCardData($child) ) {
                $cards[] = $child;
                if ( count($cards) > 1 ) return false;
            }
        }
        if ( 1 !== count($cards) ) return false;

        $action = $this->cartControlElement($cards[0]);
        $hasPurchase = $action instanceof DOMElement && self::isAddToCartButton($action)
            && $cards[0]->getElementsByTagName('h1')->length > 0;
        foreach ( $cards[0]->getElementsByTagName('form') as $form ) {
            if ( 'commerce_add_to_cart' === FormRuntimeRequirementAnalyzer::formIntent($form) ) {
                $hasPurchase = true;
                break;
            }
        }
        $document = $container->ownerDocument;
        if ( ! $hasPurchase || ! $document instanceof DOMDocument ) return false;
        return self::$singleProductDocuments[$document] ??= SchemaProductEvidence::hasSingleProduct(HtmlSerialization::documentHtml($document) ?? '');
    }

    public static function isAddToCartButton(DOMElement $element): bool
    {
        return 'button' === strtolower($element->tagName)
            && ($element->hasAttribute('data-add-cart') || $element->hasAttribute('data-add-to-cart'));
    }

    public static function purchaseActionKey(DOMElement $button): ?string
    {
        $keys = array_unique(array_filter(array(
            trim($button->getAttribute('data-add-cart')),
            trim($button->getAttribute('data-add-to-cart')),
        ), 'strlen'));
        if ( count($keys) > 1 ) return null;
        return array() === $keys ? '' : hash('sha256', reset($keys));
    }

    public static function isLabelledCartButton(DOMElement $button): bool
    {
        return self::isAddToCartButton($button) && 1 === preg_match('/\p{L}/u', $button->textContent);
    }

    public function isPriceElement(DOMElement $element): bool
    {
        return $this->classifier->hasCommerceToken($element, array( 'price', 'amount', 'cost' )) || $this->looksLikePriceText($element->textContent ?? '', $element);
    }

    /**
     * Extract the qualifying product cards directly under a grid container. A card
     * is a direct child element that declares schema.org Product/Offer structure or
     * carries the full structural commerce triad (name + price + cart control).
     *
     * @return array<int, array<string, mixed>>
     */
    public function productCardsForContainer(DOMElement $container): array
    {
        $products = array();
        foreach ( $container->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $product = $this->productCardData($child);
            if ( null !== $product ) {
                $products[] = $product;
            }
        }

        return $products;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function commerceControlGroupsForContainer(DOMElement $container): array
    {
        $groups = array();
        foreach ( $container->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $product = $this->productCardData($child);
            if ( null === $product || empty($product['has_cart_control']) ) {
                continue;
            }

            $hasQuantity = $this->hasQuantityControl($child);
            $groups[] = array_filter(array(
                'product_name'         => $product['name'] ?? '',
                'source_selector'      => SourceDom::elementSelector($child),
                'has_quantity_control' => $hasQuantity,
                'has_cart_control'     => true,
                'runtime_requirement'  => 'commerce_cart_runtime',
            ), static fn (mixed $value): bool => null !== $value && '' !== $value);
        }

        return $groups;
    }

    /**
     * Build the per-card product payload when a card qualifies, else null.
     *
     * A card qualifies when it declares schema.org Product/Offer structure
     * (microdata `itemtype` Product or both `itemprop` name and price), OR carries
     * the structural triad: a name, a currency-formatted price, and an
     * add-to-cart/buy control, OR carries the structural quad: a name, a
     * one-time (non-recurring) currency-formatted price, and a per-card
     * photographic image — the pattern a browse/marketplace grid uses when the
     * purchase action lives on a detail page rather than the grid card itself,
     * so no cart-control token is present in the card's own markup. The image
     * is required for this third path so a bare pricing-tier/plan card (see
     * `isRecurringPriceCard()`) is never treated as a product merely for
     * pairing a name with a price. This image path requires currency-formatted
     * text; a price class with a bare numeric amount is not enough evidence.
     * A card whose image and name link name a product of the caller's
     * declared catalog qualifies with or without a price (see
     * `CatalogProductEvidence`).
     *
     * @return array<string, mixed>|null
     */
    public function productCardData(DOMElement $card): ?array
    {
        if (!$this->withinProductCardBudget($card) || $this->containsMultipleProducts($card)) {
            return null;
        }

        return $this->singleProductCardData($card);
    }

    private function withinProductCardBudget(DOMElement $card): bool
    {
        $count = 0;
        foreach ($card->getElementsByTagName('*') as $descendant) {
            if (++$count > 128) return false;
        }
        return true;
    }

    /** Reject containers before their first heading can become a product name. */
    private function containsMultipleProducts(DOMElement $card): bool
    {
        $urls = array();
        foreach ( $card->getElementsByTagName('a') as $link ) {
            $path = parse_url(trim(SourceDom::attr($link, 'href')), PHP_URL_PATH);
            if ( is_string($path) && preg_match('~/(?:products?|product-page)/[^/]+~i', $path) ) {
                $urls[rtrim($path, '/')] = true;
            }
        }
        if ( count($urls) > 1 ) {
            return true;
        }

        // Walk down to independent qualifying cards, not their nested wrappers.
        // A row whose name is plain text qualifies as no card, yet its own photo,
        // price and purchase control still sell something apart from its siblings.
        $count = 0;
        $photos = array();
        $visit = function (DOMElement $node) use (&$visit, &$count, &$photos): void {
            $before = $count;
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    $visit($child);
                    if ( $count > 1 ) {
                        return;
                    }
                }
            }
            if ( $count !== $before ) {
                return;
            }
            if ( null !== $this->singleProductCardData($node) ) {
                ++$count;
            } elseif ( 0 < $node->getElementsByTagName('img')->length && $this->hasCartControl($node) && array() !== $this->productPriceTexts($node) ) {
                $photo = SourceDom::attr($node->getElementsByTagName('img')->item(0), 'src');
                $count += isset($photos[$photo]) ? 0 : 1;
                $photos[$photo] = true;
            }
        };
        foreach ( $card->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $visit($child);
                if ( $count > 1 ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function singleProductCardData(DOMElement $card): ?array
    {
        if ( isset($this->singleProductCards[$card]) ) {
            return $this->singleProductCards[$card];
        }
        return $this->singleProductCards[$card] = $this->recognizeSingleProductCard($card);
    }

    private function recognizeSingleProductCard(DOMElement $card): ?array
    {
        $name = $this->productNameText($card);
        if ('' === $name) return null;
        $prices = $this->productPriceTexts($card);
        // A declared catalog product needs no price: its image and its name
        // linking to the product are the evidence.
        $isDeclaredProduct = $this->namesCatalogProduct($card, $name);
        if ((array() === $prices && ! $isDeclaredProduct) || $this->isCartSummary($card)) return null;
        $hasCart = $this->hasCartControl($card);
        $isSchemaProduct = $this->isSchemaProductCard($card);
        $image = $this->productImage($card);

        // A price class also admits bare numeric amounts (e.g. menu prices).
        // Only currency-formatted text corroborates the weaker image path;
        // declared amounts remain valid with schema.org or purchase controls.
        $isCatalogImageCard = null !== $image
            && isset($prices['price'])
            && $this->looksLikePriceText($prices['price'], $card)
            && ! $this->isRecurringPriceCard($card);
        if ( ! $isSchemaProduct && ! $hasCart && ! $isCatalogImageCard && ! $isDeclaredProduct ) {
            return null;
        }
        // "Buy" on a card priced per period starts a licence or signup flow.
        // Only that label is this weak: a cart or checkout control, schema.org
        // and a declared catalog each still name a shop product.
        if ( ! $isSchemaProduct && ! $isDeclaredProduct && $hasCart && $this->hasPeriodPrice($card) && ! $this->namesCart($card) ) {
            return null;
        }

        return array_filter(array(
            'name'             => $name,
            'slug'             => $this->productLinkSlug($card, $name),
            'url'              => $this->productLinkUrl($card, $name),
            'price'            => $prices['price'] ?? null,
            'price_presentation' => $prices['price_presentation'] ?? null,
            'currency'         => str_contains($prices['price'] ?? '', '¤') ? LetterCurrency::code($card) : null,
            'sale_price'       => $prices['sale_price'] ?? null,
            'description'      => $this->productDescriptionText($card, $name),
            'image'            => $image,
            'category'         => $this->productCategoryText($card),
            'has_cart_control' => $hasCart,
            // The card names a product of the caller's catalog, which owns
            // its commerce fields; a card showing no price still binds.
            'catalog_product'  => $isDeclaredProduct ? true : null,
            'source_selector'  => SourceDom::elementSelector($card),
        ), static fn (mixed $value, string $key): bool => in_array($key, array( 'sale_price', 'description', 'image' ), true) || ( null !== $value && '' !== $value ), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether the card is a product of the caller's declared catalog: it shows
     * a product photo (an `img`, not an inline SVG glyph such as a link arrow)
     * and its name links to a declared product.
     */
    private function namesCatalogProduct(DOMElement $card, string $name): bool
    {
        $document = $card->ownerDocument;
        $catalog = $document instanceof DOMDocument ? (self::$catalogDocuments[$document] ?? null) : null;
        if (null === $catalog) return false;
        $url = $this->productLinkUrl($card, $name);
        return null !== $url && $catalog->namesProduct($url) && null !== $this->productPhoto($card);
    }

    /**
     * A card that publishes no price ("Price on request", "Enquire") is still
     * a product when it is the same kind of card as a qualifying sibling in
     * the same grid (same tag and classes) and, where that sibling shows its
     * price, shows a priceless label instead. It must name a product with an
     * image and its own detail link. The sibling's price is the commerce
     * evidence; a card showing an amount that did not qualify (a plan, a bare
     * menu price) is never admitted here.
     *
     * @param list<DOMElement> $pricedSiblings Qualifying priced cards of the same grid.
     * @return array<string, mixed>|null Product data with a `price_label` instead of a price.
     */
    public function unpricedSiblingCardData(DOMElement $card, array $pricedSiblings): ?array
    {
        if ( !$this->withinProductCardBudget($card) || $this->isCartSummary($card) || $this->containsMultipleProducts($card) || 1 === preg_match('/\d/', implode(' ', $this->productPriceTexts($card))) ) {
            return null;
        }
        $label = null;
        foreach ( $pricedSiblings as $sibling ) {
            if ( $this->cardSignature($sibling) !== $this->cardSignature($card) ) {
                continue;
            }
            $price = $this->priceElementPath($sibling);
            $slot = null === $price ? null : $this->elementAtPath($card, $price);
            $text = null === $slot ? '' : $this->collapsedText($slot);
            if ( '' !== $text && 0 === preg_match('/\d/', $text) && mb_strlen($text) <= 64 ) {
                $label = $text;
                break;
            }
        }
        $name = $this->productNameText($card);
        $url = null === $label || '' === $name || $label === $name ? null : $this->productLinkUrl($card, $name);
        $image = $this->productImage($card);
        if ( null === $url || null === $image ) {
            return null;
        }

        return array_filter(array(
            'name'             => $name,
            'slug'             => $this->productLinkSlug($card, $name),
            'url'              => $url,
            'price_label'      => $label,
            'description'      => $this->productDescriptionText($card, $name),
            'image'            => $image,
            'category'         => $this->productCategoryText($card),
            'has_cart_control' => $this->hasCartControl($card),
            'source_selector'  => SourceDom::elementSelector($card),
        ), static fn (mixed $value, string $key): bool => in_array($key, array( 'description', 'image' ), true) || ( null !== $value && '' !== $value ), ARRAY_FILTER_USE_BOTH);
    }

    /** A card's element kind: its tag and its sorted class tokens. */
    public function cardSignature(DOMElement $card): string
    {
        $classes = preg_split('/\s+/', trim(SourceDom::attr($card, 'class'))) ?: array();
        sort($classes, SORT_STRING);

        return strtolower($card->tagName) . '.' . implode('.', array_filter($classes, 'strlen'));
    }

    /**
     * Child-element index path from the card to its innermost price element.
     *
     * @return list<int>|null
     */
    private function priceElementPath(DOMElement $card): ?array
    {
        // The first price-bearing element with no price-bearing child.
        $found = null;
        foreach ( $card->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && $this->looksLikePriceText($this->collapsedText($element), $element) && ! $this->hasPriceChild($element) ) {
                $found = $element;
                break;
            }
        }
        if ( null === $found ) {
            return null;
        }
        $path = array();
        for ( $node = $found; $node instanceof DOMElement && $node !== $card; $node = $node->parentNode ) {
            $index = 0;
            for ( $sibling = $node->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling ) {
                if ( $sibling instanceof DOMElement ) {
                    ++$index;
                }
            }
            array_unshift($path, $index);
        }

        return $path;
    }

    private function hasPriceChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->looksLikePriceText($this->collapsedText($child), $child) ) {
                return true;
            }
        }

        return false;
    }

    /** @param list<int> $path */
    private function elementAtPath(DOMElement $card, array $path): ?DOMElement
    {
        $node = $card;
        foreach ( $path as $index ) {
            $next = null;
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement && 0 === $index-- ) {
                    $next = $child;
                    break;
                }
            }
            if ( null === $next ) {
                return null;
            }
            $node = $next;
        }

        return $node;
    }

    /**
     * Whether the card declares schema.org Product/Offer structure via microdata.
     *
     * Public so a container-level aggregator (`CommerceFallbackReporter`) can
     * distinguish an authoritative qualification (schema.org or an explicit
     * cart control) from the weaker image-corroborated qualification in
     * `productCardData()` and require more repetition before trusting the
     * weaker signal alone.
     */
    public function isSchemaProductCard(DOMElement $card): bool
    {
        $itemtype = strtolower(SourceDom::attr($card, 'itemtype'));
        if ( str_contains($itemtype, 'schema.org/product') ) {
            return true;
        }

        $hasName = null !== $this->firstDescendantWithItemprop($card, array( 'name' ));
        $hasPrice = null !== $this->firstDescendantWithItemprop($card, array( 'price' ));
        if ( $hasName && $hasPrice ) {
            return true;
        }

        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && str_contains(strtolower(SourceDom::attr($descendant, 'itemtype')), 'schema.org/offer') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the card reads as recurring/subscription (e.g. "$9/mo", "$29 per
     * month", "Billed monthly") rather than a one-time purchase. Scans the
     * card's whole text rather than only its price element so a billing-cadence
     * label placed next to (rather than inside) the price element still counts.
     * A recurring price disqualifies the image-corroborated catalog path so a
     * subscription/plan card that happens to carry a decorative image is still
     * never treated as a product; an occasional unrelated product description
     * that mentions e.g. "restocked monthly" only forfeits this weakest
     * qualifying path; schema.org or an explicit cart control still qualify it.
     */
    private function isRecurringPriceCard(DOMElement $card): bool
    {
        $text = $this->spacedLeafText($card);

        return '' !== $text && (bool) preg_match('/\b(?:per|\/)\s*(?:mo|month|months|yr|year|years|wk|week|weeks|day|days)\b|\b(?:monthly|yearly|annually|billed|subscription|recurring)\b/i', $text);
    }

    /**
     * Whether the card's first price is stated per period ("$29/mo", "$149"
     * beside "/ per 30 days"). Reads only the price and what directly follows
     * it, unlike `isRecurringPriceCard()`: this overrules a buy control, so a
     * description that mentions a cadence must not count.
     */
    private function hasPeriodPrice(DOMElement $card): bool
    {
        $path = $this->priceElementPath($card);
        $price = null === $path ? null : $this->elementAtPath($card, $path);
        if ( null === $price ) {
            return false;
        }
        $text = $this->collapsedText($price);
        for ( $next = $price->nextSibling; null !== $next; $next = $next->nextSibling ) {
            $following = $next instanceof DOMElement || $next instanceof \DOMText ? trim($next->textContent) : '';
            if ( '' !== $following ) {
                $text .= ' ' . $following;
                break;
            }
        }

        $unit = '(?:mo|months?|yr|years?|wk|weeks?|days?)';

        return (bool) preg_match('/\d[\d.,]*\s*\p{Sc}?\s*(?:(?:\/\s*(?:per\s+)?|per\s+|every\s+)(?:\d+\s*)?' . $unit . '|\/?\s*(?:weekly|monthly|yearly|annually))\b/iu', $text);
    }

    /** Whether the card's purchase control names a cart or checkout, not only a buy action. */
    private function namesCart(DOMElement $card): bool
    {
        $control = $this->cartControlElement($card);
        if ( null === $control ) {
            return false;
        }
        $groups = array( 'cart', 'container', 'checkout', 'compact' );
        $label = implode(' ', array( $this->collapsedText($control), SourceDom::attr($control, 'value'), SourceDom::attr($control, 'aria-label'), implode(' ', SourceDom::safeDataAttributes($control)) ));

        return self::hasCommerceWord($label, $groups) || $this->hasCommerceIdentity($control, $groups);
    }

    /**
     * The card's text with each leaf element's text joined by a space, unlike
     * raw `textContent` concatenation which abuts adjacent inline elements
     * with no separator (e.g. "$29/mo" immediately followed by "Get started"
     * becomes "...moGet..." and silently breaks a `\b` word-boundary match).
     */
    private function spacedLeafText(DOMElement $card): string
    {
        $parts = array();
        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || SourceDom::childElementCount($descendant) > 0 ) {
                continue;
            }
            $text = $this->collapsedText($descendant);
            if ( '' !== $text ) {
                $parts[] = $text;
            }
        }

        return implode(' ', $parts);
    }

    /** Purchase evidence for a store, including navigation to its cart or checkout. */
    public function hasPurchaseAffordance(DOMElement $root): bool
    {
        if ( null !== $this->cartControlElement($root, true) || array() !== $this->checkoutRegions($root) ) {
            return true;
        }
        foreach ( $root->getElementsByTagName('form') as $form ) {
            if ( 'commerce_add_to_cart' === \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer::formIntent($form) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any source document supplies purchase evidence (schema alone does not).
     *
     * An element its capture proves is never displayed (`display:none` at every
     * captured viewport) offers nothing to buy: a site builder can place a
     * hidden cart widget on every page of a site that has no store.
     *
     * @param \Closure(string): array<string, mixed>|null $boxTree A source path's capture box tree, or an empty array.
     */
    public static function sourceHasPurchaseAffordance(array $files, ?\Closure $boxTree = null): bool
    {
        $recognizer = new self();
        foreach ( $files as $file ) {
            if ( ! is_array($file) || ! is_string($file['content'] ?? null) || ! preg_match('/\.html?$/i', (string) ($file['path'] ?? '')) ) {
                continue;
            }
            $document = HtmlSerialization::parseDocument($file['content']);
            if ( null !== $boxTree ) {
                self::removeElementsNeverDisplayed($document, $boxTree((string) $file['path']));
            }
            if ( $document->documentElement instanceof DOMElement && $recognizer->hasPurchaseAffordance($document->documentElement) ) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $tree */
    private static function removeElementsNeverDisplayed(DOMDocument $document, array $tree): void
    {
        $evidence = new BoxTreeWrapperEvidence($tree);
        if ( ! $evidence->hasEvidence() ) {
            return;
        }
        $evidence->bindSourceDocument($document);
        foreach ( iterator_to_array($document->getElementsByTagName('*')) as $element ) {
            $display = $element instanceof DOMElement ? $evidence->usedValues($element, 'display') : null;
            if ( null !== $display && array('none') === array_values(array_unique($display)) && null !== $element->parentNode ) {
                $element->parentNode->removeChild($element);
            }
        }
    }

    public function cartControlElement(DOMElement $card, bool $includeNavigation = false, bool $includeKeys = true): ?DOMElement
    {
        $markedButton = null;
        $ambiguous = false;
        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($descendant->tagName);
            $role = strtolower(SourceDom::attr($descendant, 'role'));
            $isControl = in_array($tagName, array( 'button', 'a', 'input' ), true) || 'button' === $role;
            // Only action inputs are controls; other inputs carry data.
            if ( ! $isControl || ('input' === $tagName && ! in_array(strtolower(SourceDom::attr($descendant, 'type')), array( 'submit', 'button', 'image' ), true)) ) {
                continue;
            }
            if ( ! $includeNavigation && $this->isInCardNavigation($descendant, $card) ) {
                continue;
            }
            // A link into a category or tag archive names a taxonomy term, such
            // as a post filed under "Buy"; it never performs a purchase.
            if ( 'a' === $tagName && self::isTermArchiveLink($descendant) ) {
                continue;
            }

            // Whole-card prose and identity attributes are not action labels.
            if ( $includeNavigation && 'a' === $tagName && $this->navigatesAway(SourceDom::attr($descendant, 'href')) ) {
                if ( $this->isPurchaseNavigation($descendant) ) {
                    return $descendant;
                }
                continue;
            }

            // A quantity stepper can carry the same key as the purchase button.
            if ( $includeKeys && self::isLabelledCartButton($descendant) ) {
                $key = self::purchaseActionKey($descendant);
                // Store-wide evidence needs any action. Only a single purchase region needs a unique one.
                if ( $includeNavigation && null !== $key && '' !== $key ) return $descendant;
                if ( null === $key || '' === $key || (null !== $markedButton
                    && ($key !== self::purchaseActionKey($markedButton) || $this->collapsedText($descendant) !== $this->collapsedText($markedButton))) ) {
                    $ambiguous = true;
                }
                $markedButton ??= $descendant;
            }
            $haystack = $this->controlVocabulary($descendant, $includeNavigation);

            // A link that navigates to a cart or checkout page ("view cart") is
            // navigation unless it also names a purchase action.
            $navigates = 'a' === $tagName && 'button' !== $role && $this->navigatesAway(SourceDom::attr($descendant, 'href'));
            $hasCart = self::hasCommerceWord($haystack, array( 'cart' ));
            $hasCheckout = self::hasCommerceWord($haystack, array( 'checkout' ));
            $hasAdd = self::hasCommerceWord($haystack, array( 'add' ));
            $hasBuy = self::hasCommerceWord($haystack, array( 'buy' ));
            if ( $includeNavigation && $this->isInCardNavigation($descendant, $card) && ! $hasCart && ! $hasCheckout ) {
                continue;
            }
            // Cart/checkout/order labels alone are navigation on links that leave
            // the page. An explicit add or buy action retains the English rule.
            if ( ( $includeNavigation || ! $navigates || $hasAdd || $hasBuy )
                && ( $hasCart || $hasCheckout || self::hasCommerceWord($haystack, array( 'order' )) ) ) {
                return $descendant;
            }
            if ( $hasBuy || self::hasCommerceWord($haystack, array( 'compact' )) ) {
                return $descendant;
            }

            // An add verb alone is ambiguous: require a cart/bag/basket noun.
            if ( $hasAdd && self::hasCommerceWord($haystack, array( 'cart', 'container' )) ) {
                return $descendant;
            }
        }

        return $ambiguous ? null : $markedButton;
    }

    public function isCartSummaryControl(DOMElement $region, DOMElement $control): bool
    {
        // A shared summary may span a sibling product with its own total.
        // The checkout control must belong to this region too.
        if ( ! $this->isCartSummary($region, 1) ) {
            return false;
        }

        // A buy box can show an order total too. Inside a named cart,
        // actions such as adding an order note belong to the cart.
        return $this->hasCommerceIdentity($region, array('cart'))
            || ! self::hasCommerceWord($this->controlVocabulary($control, false), array('add', 'buy', 'compact'));
    }

    private function controlVocabulary(DOMElement $control, bool $includeNavigation): string
    {
        return strtolower(implode(' ', array(
            SourceDom::attr($control, 'class'),
            SourceDom::attr($control, 'id'),
            SourceDom::attr($control, 'name'),
            SourceDom::attr($control, 'aria-label'),
            SourceDom::attr($control, 'value'),
            $includeNavigation ? SourceDom::attr($control, 'href') : '',
            implode(' ', SourceDom::safeDataAttributes($control)),
            $this->collapsedText($control),
        )));
    }

    private static function isTermArchiveLink(DOMElement $link): bool
    {
        if ( array() !== array_intersect(array( 'tag', 'category' ), preg_split('/\s+/', strtolower(SourceDom::attr($link, 'rel'))) ?: array()) ) {
            return true;
        }
        $segments = array_values(array_filter(explode('/', strtolower(rawurldecode((string) parse_url(SourceDom::attr($link, 'href'), PHP_URL_PATH)))), 'strlen'));
        // A captured mirror addresses the same archive as its directory index file.
        if ( array() !== $segments && preg_match('/^index\.html?$/', end($segments)) ) {
            array_pop($segments);
        }

        return count($segments) >= 2 && in_array($segments[count($segments) - 2], array( 'category', 'categories', 'tag', 'tags' ), true);
    }

    /** A document link needs an action label or an explicit cart/checkout target. */
    private function isPurchaseNavigation(DOMElement $link): bool
    {
        $path = (string) parse_url(SourceDom::attr($link, 'href'), PHP_URL_PATH);
        if ( self::hasCommerceWord(rawurldecode($path), array( 'cart', 'checkout', 'compact' )) ) {
            return true;
        }

        $labels = array(SourceDom::attr($link, 'aria-label'), SourceDom::attr($link, 'value'));
        // Inline wrappers may decorate a label; headings and paragraphs describe
        // a linked document rather than the action of following the link.
        $hasProse = false;
        foreach ( $link->getElementsByTagName('*') as $child ) {
            if ( in_array(strtolower($child->tagName), array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p' ), true) ) {
                $hasProse = true;
                break;
            }
        }
        if ( ! $hasProse ) {
            $labels[] = $this->collapsedText($link);
        }
        foreach ( $labels as $label ) {
            $label = trim($label);
            if ( '' === $label || mb_strlen($label) > 80 ) {
                continue;
            }
            if ( self::hasCommerceWord($label, array( 'buy', 'checkout' ))
                || self::namesAddToCart($label)
                || 1 === preg_match('/^(?:order\b|place\s+(?:your\s+|an?\s+)?order\b)/i', $label) ) {
                return true;
            }
        }
        return false;
    }

    /** A cart navigation control, not a purchase action or a product-card control. */
    public function isCartOpener(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array('button', 'a'), true) || SourceDom::hasNonAuthoredAncestor($element) ) {
            return false;
        }
        $identity = implode(' ', array(
            SourceDom::authorIdentityAttribute($element, 'class'),
            SourceDom::authorIdentityAttribute($element, 'id'),
            $element->getAttribute('name'),
            $element->getAttribute('aria-label'),
            $element->getAttribute('title'),
            $this->collapsedText($element),
            // A price and the button after it read as one word when nothing
            // separates their elements, which hides the button's "add".
            $this->separatedText($element),
        ));
        foreach ( SourceDom::tokens($element->getAttribute('aria-labelledby')) as $id ) {
            $label = $element->ownerDocument?->getElementById($id);
            if ( $label instanceof DOMElement ) $identity .= ' ' . $this->collapsedText($label);
        }
        foreach ( $element->attributes as $attribute ) {
            if ( str_starts_with($attribute->name, 'data-') ) {
                $identity .= ' ' . $attribute->name . ' ' . $attribute->value;
            }
        }
        if ( ! self::hasCommerceWord($identity, array('cart')) || self::hasCommerceWord($identity, array('add', 'buy', 'compact', 'close')) ) {
            return false;
        }
        // Only actual card candidates count: a page wrapper can also contain
        // a name, price and purchase action belonging to a descendant grid.
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'dialog' === strtolower($node->tagName) && ( $this->hasCommerceIdentity($node, array('cart')) || self::hasCommerceWord($node->getAttribute('aria-label'), array('cart')) || $this->isCartSummary($node) ) ) {
                return false;
            }
            if ( $node->parentNode instanceof DOMElement && $this->isProductGridContainer($node->parentNode) && null !== $this->productCardData($node) ) {
                return false;
            }
        }
        return true;
    }

    /** @param array<int, string> $groups */
    private static function hasCommerceWord(string $text, array $groups): bool
    {
        $words = array_merge(...array_map(static fn (string $group): array => self::COMMERCE_WORDS[$group], $groups));
        return 1 === preg_match('/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)) . ')(?![\p{L}\p{N}])/iu', $text);
    }

    /** Whether a control's label names adding to the cart, not viewing the cart or buying at once. */
    public static function namesAddToCart(string $label): bool
    {
        return self::hasCommerceWord($label, array( 'compact' ))
            || ( self::hasCommerceWord($label, array( 'add' )) && self::hasCommerceWord($label, array( 'cart', 'container' )) );
    }

    /** Identity attributes only: do not mistake product prose for a control. */
    private function hasCommerceIdentity(DOMElement $element, array $groups): bool
    {
        foreach ( array( 'class', 'id', 'itemprop' ) as $attribute ) {
            if ( self::hasCommerceWord(SourceDom::authorIdentityAttribute($element, $attribute), $groups) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A control inside a navigation landmark within the card is site navigation
     * (a real-estate "Buy" menu item, say), not a purchase action on the card.
     */
    private function isInCardNavigation(DOMElement $control, DOMElement $card): bool
    {
        for ( $node = $control->parentNode; $node instanceof DOMElement && $node !== $card; $node = $node->parentNode ) {
            if ( 'nav' === strtolower($node->tagName) || 'navigation' === strtolower(SourceDom::attr($node, 'role')) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether an href leaves the current document (not empty, a fragment or script). */
    private function navigatesAway(string $href): bool
    {
        $href = strtolower(trim($href));
        return '' !== $href && ! str_starts_with($href, '#') && ! str_starts_with($href, 'javascript:');
    }

    private function isGridLike(DOMElement $element): bool
    {
        if ( in_array(strtolower($element->tagName), array( 'html', 'body' ), true) ) {
            return false;
        }
        if ( null === $this->gridClassKind($element) && ! $this->declaresGrid($element) ) {
            return false;
        }

        // A document wrapper around a real grid is not itself another grid.
        if ( $element->parentNode instanceof DOMElement && 'body' === strtolower($element->parentNode->tagName) ) {
            foreach ( $element->getElementsByTagName('*') as $descendant ) {
                if ($this->isProductGridContainer($descendant) && (!$this->withinProductCardBudget($descendant) || $this->containsMultipleProducts($descendant))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The tag and the class tokens that suggest a grid, or null without any.
     * A marker the engine put on a source element (a captured collection's
     * items carry `blocks-engine-collection-item-…`) is not an author class.
     */
    private function gridClassKind(DOMElement $element): ?string
    {
        $tokens = preg_grep(
            '/(?:^|[_-])(?:cards|features|services|providers|testimonials|resources|posts|projects|stats|badges|grid|grid-[0-9]+|tiles|columns|collection|gallery)(?:$|[_-])/',
            array_filter(
                array_map('strtolower', SourceDom::classNames($element)),
                static fn (string $class): bool => ! str_starts_with($class, 'blocks-engine-')
            )
        );
        return array() === $tokens || false === $tokens ? null : strtolower($element->tagName) . ' ' . implode(' ', $tokens);
    }

    private function declaresGrid(DOMElement $element): bool
    {
        $declarations = SourceDeclarations::inline($element);
        return 'grid' === CssValueInspector::declared($declarations, 'display') || isset($declarations['grid-template-columns']);
    }

    /**
     * The card's title link supplies its authored URL identity when available.
     * A link to a directory index names its directory ("/products/blue-shirt/index.html"
     * → "blue-shirt"), a page file names itself without its extension
     * ("/products/blue-shirt.html" → "blue-shirt"), and a bare directory names
     * itself ("/products/blue-shirt/" → "blue-shirt"). A path that reduces to
     * nothing ("/index.html" at the root) is skipped like an empty path so the
     * next candidate link can still supply the slug. A name's own slash can split
     * its URL ("Ribbon 5000/Roll" at "/ribbon-5000/roll"); then both segments
     * are the slug, because "roll" alone names no product.
     */
    private function productLinkSlug(DOMElement $card, string $name): ?string
    {
        $url = $this->productLinkUrl($card, $name);
        if (null === $url) return null;
        $path = parse_url($url, PHP_URL_PATH);
        $directory = rtrim((string) preg_replace('/(?:^|\/)index\.(?:html?|php)$/i', '', rtrim((string) $path, '/')), '/');
        $directory = (string) preg_replace('/\.(?:html?|php)$/i', '', $directory);
        return RouteSlug::slashedName(explode('/', trim($directory, '/')), $name) ?? rawurldecode(basename($directory));
    }

    private function productLinkUrl(DOMElement $card, string $name): ?string
    {
        $links = $this->cardLinks($card);
        foreach ( $links as $link ) {
            if ( 1 !== count($links) && $this->collapsedText($link) !== $name && SourceDom::attr($link, 'title') !== $name && ! $this->linkContainsProductName($link, $name) ) {
                continue;
            }
            $href = trim(SourceDom::attr($link, 'href'));
            if ( '' === $href || preg_match('/^(?:#|javascript:|mailto:|tel:)/i', $href) ) {
                continue;
            }
            $path = parse_url($href, PHP_URL_PATH);
            if ( ! is_string($path) || '' === trim($path, '/') ) {
                continue;
            }
            $directory = rtrim((string) preg_replace('/(?:^|\/)index\.(?:html?|php)$/i', '', rtrim($path, '/')), '/');
            $base = basename($directory);
            if ( '' === $base ) {
                continue;
            }
            $base = (string) preg_replace('/\.(?:html?|php)$/i', '', $base);
            if ( '' === $base ) {
                continue;
            }

            return $href;
        }

        return null;
    }

    /** @return list<DOMElement> The card itself when it is the link, else the links it holds. */
    private function cardLinks(DOMElement $card): array
    {
        return 'a' === strtolower($card->tagName) ? array( $card ) : array_values(iterator_to_array($card->getElementsByTagName('a')));
    }

    /**
     * Prefer schema.org name, then a heading, then the most specific name/title
     * carrier. Candidates containing prices, badges or controls are not titles.
     */
    private function productNameText(DOMElement $card): string
    {
        $schemaName = $this->firstDescendantWithItemprop($card, array( 'name' ));
        if ( null !== $schemaName && $this->isProductNameElement($schemaName) ) {
            $text = $this->collapsedText($schemaName);
            if ( '' !== $text ) {
                return $text;
            }
        }

        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && preg_match('/^h[1-6]$/', strtolower($descendant->tagName)) && $this->isProductNameElement($descendant) ) {
                $text = $this->collapsedText($descendant);
                if ( '' !== $text ) {
                    return $text;
                }
            }
        }

        $candidates = array();
        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $this->classifier->hasCommerceToken($descendant, array( 'name', 'title' )) && $this->isProductNameElement($descendant) ) {
                $candidates[] = $descendant;
            }
        }
        foreach ($candidates as $index => $candidate) {
            // Candidate order is preorder; any descendant candidate must
            // immediately follow this candidate or be preceded by one that does.
            if (isset($candidates[$index + 1]) && SourceDom::elementContains($candidate, $candidates[$index + 1])) continue;
            return $this->leadingProductLinkText($candidate, $card) ?? $this->collapsedText($candidate);
        }

        // A detail link may wrap a paragraph title alongside a price, or be
        // the whole card. Accept only an unambiguous, standalone text carrier
        // inside a real link: the only one, or the one the photo's alternative
        // text repeats. Arbitrary card prose is not evidence of a product name.
        $linkedNames = array();
        foreach ( $this->cardLinks($card) as $link ) {
            $href = trim(SourceDom::attr($link, 'href'));
            if ( '' === $href || preg_match('/^(?:#|javascript:|mailto:|tel:)/i', $href) ) {
                continue;
            }
            foreach ( $link->getElementsByTagName('p') as $paragraph ) {
                if ( $this->isProductNameElement($paragraph) ) {
                    $linkedNames[$this->collapsedText($paragraph)] = true;
                }
            }
        }
        if ( 1 < count($linkedNames) ) {
            $photo = $card->getElementsByTagName('img')->item(0);
            $alt = null === $photo ? '' : trim(preg_replace('/\s+/', ' ', SourceDom::attr($photo, 'alt')) ?? '');
            return isset($linkedNames[$alt]) ? $alt : '';
        }
        return 1 === count($linkedNames) ? (string) array_key_first($linkedNames) : '';
    }

    /**
     * The name a title wrapper's product link states, when the wrapper also
     * holds separate text such as a SKU line. The link must open the wrapper
     * and be the card's product link: the image links to the same URL, or the
     * card links nowhere else. Loose text beside the link, or a second link to
     * the product, may continue the title, so the wrapper's text stands.
     */
    private function leadingProductLinkText(DOMElement $wrapper, DOMElement $card): ?string
    {
        $link = null;
        foreach ( $wrapper->getElementsByTagName('a') as $anchor ) {
            if ( '' !== $this->collapsedText($anchor) ) {
                $link = $anchor;
                break;
            }
        }
        $url = null === $link ? null : $this->detailLinkUrl($link);
        if ( null === $link || null === $url ) return null;

        $urls = array();
        $imageLinksToProduct = false;
        foreach ( $card->getElementsByTagName('a') as $anchor ) {
            $anchorUrl = $this->detailLinkUrl($anchor);
            if ( null === $anchorUrl ) continue;
            $urls[$anchorUrl] = true;
            // A second text link to the product may hold the rest of its title.
            if ( $anchorUrl === $url && $anchor !== $link && '' !== $this->collapsedText($anchor) && SourceDom::elementContains($wrapper, $anchor) ) return null;
            if ( $anchorUrl === $url && $anchor->getElementsByTagName('img')->length > 0 ) $imageLinksToProduct = true;
        }
        if ( ! $imageLinksToProduct && 1 !== count($urls) ) return null;

        $opened = false;
        $separate = false;
        foreach ( SourceDom::subtreeElements($wrapper) as $element ) {
            if ( SourceDom::elementContains($link, $element) ) {
                $opened = true;
                continue;
            }
            foreach ( $element->childNodes as $child ) {
                if ( ! $child instanceof \DOMText || '' === trim($child->data, " \t\r\n\f\u{00a0}") ) continue;
                if ( ! $opened || SourceDom::elementContains($element, $link) ) return null;
                $separate = true;
            }
        }

        return $separate ? $this->collapsedText($link) : null;
    }

    /** A link's URL without query or fragment, unless it is a cart control or names no page. */
    private function detailLinkUrl(DOMElement $link): ?string
    {
        $href = trim(SourceDom::attr($link, 'href'));
        if ( '' === $href || preg_match('/^(?:#|javascript:|mailto:|tel:)/i', $href) || $this->hasCommerceIdentity($link, array( 'cart', 'buy' )) ) return null;
        $url = rtrim((string) preg_replace('/[?#].*$/s', '', $href), '/');

        return '' === $url ? null : $url;
    }

    private function linkContainsProductName(DOMElement $link, string $name): bool
    {
        foreach ( $link->getElementsByTagName('*') as $descendant ) {
            if ( $this->collapsedText($descendant) === $name && $this->isProductNameElement($descendant) ) {
                return true;
            }
        }
        return false;
    }

    private function isProductNameElement(DOMElement $element): bool
    {
        if ( '' === $this->collapsedText($element) ) {
            return false;
        }
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            if ( $this->isPriceElement($node)
                || $this->classifier->hasCommerceToken($node, array( 'badge', 'badges', 'quickview', 'quick', 'controls' ))
                || $this->hasCommerceIdentity($node, array( 'cart', 'buy' ))
                || in_array(strtolower($node->tagName), array( 'button', 'input', 'select', 'textarea' ), true)
                || 'button' === strtolower(SourceDom::attr($node, 'role')) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Currency-formatted price text for the card, returning the regular price and
     * an optional sale price. schema.org `itemprop="price"` is preferred; otherwise
     * elements whose text is currency-formatted or carry a price token are used.
     * A sale/special/reduced token marks the sale price. The ambiguous
     * discount/now tokens also name qualified alternative prices (e.g. a
     * payment-method discount), so they mark a sale only beside a visible,
     * nonzero prior price.
     *
     * @return array{price: string, sale_price?: string}
     */
    private function hasPriceDescendant(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && '' !== $this->collapsedText($descendant) && $this->isPriceElement($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /** Token-based sales require an actual, visible prior amount in the card. */
    private function hasPriorPrice(DOMElement $card): bool
    {
        foreach ( SourceDom::subtreeElements($card) as $candidate ) {
            if ( ! $this->isPriceElement($candidate) || $this->hasPriceDescendant($candidate) ) {
                continue;
            }
            $amount = $this->currencyFormattedText($this->collapsedText($candidate), $candidate);
            if ( ! preg_match('/[1-9]/', $amount) ) {
                continue;
            }
            $prior = false;
            $hidden = false;
            for ( $node = $candidate; $node instanceof DOMElement; $node = $node->parentNode ) {
                $style = SourceDom::attr($node, 'style');
                if ( $node->hasAttribute('hidden') || preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $style) ) {
                    $hidden = true;
                }
                if ( in_array(strtolower($node->tagName), array( 'del', 's' ), true)
                    || $this->classifier->hasCommerceToken($node, array( 'compare', 'was', 'old', 'original' ))
                    || preg_match('/text-decoration(?:-line)?\s*:[^;]*\bline-through\b/i', $style)
                ) {
                    $prior = true;
                }
                if ( $node === $card ) {
                    break;
                }
            }
            if ( $prior && ! $hidden ) {
                return true;
            }
        }
        return false;
    }

    private function productPriceTexts(DOMElement $card): array
    {
        $regular = '';
        $sale = '';
        $fallback = '';
        $hasPriorPrice = $this->hasPriorPrice($card);
        $presentation = array();
        $whole = null;

        $schemaPrice = $this->firstDescendantWithItemprop($card, array( 'price' ));
        if ( null !== $schemaPrice ) {
            $content = trim(SourceDom::attr($schemaPrice, 'content'));
            $regular = $this->currencyFormattedText('' !== $content ? $content : ($schemaPrice->textContent ?? ''), $schemaPrice);
        }

        $declared = array();
        foreach ( SourceDom::subtreeElements($card) as $node ) {
            if ( $this->classifier->hasCommerceToken($node, array( 'price', 'amount', 'cost' )) || 'price' === strtolower(SourceDom::attr($node, 'itemprop')) ) {
                $declared[] = $node;
            }
        }

        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }
            $scope = null;
            for ( $node = $descendant; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( in_array($node, $declared, true) ) {
                    $scope = $node;
                }
                if ( $node === $card ) {
                    break;
                }
            }
            if ( array() !== $declared && null === $scope ) {
                continue;
            }

            $text = $this->collapsedText($descendant);
            if ( '' === $text || ! $this->isPriceElement($descendant) ) {
                continue;
            }
            // Only consider leaf-ish price elements so a wrapper's concatenated
            // text does not shadow the individual regular/sale amounts. A price
            // whose only children are qualifiers rather than amounts (e.g.
            // `<small>from </small>$60.00` on a variable product) is still the
            // leaf that carries the amount.
            if ( SourceDom::childElementCount($descendant) > 0 && $this->hasPriceDescendant($descendant) ) {
                continue;
            }

            $formatted = $this->currencyFormattedText($text, $descendant);
            if ( '' === $formatted ) {
                continue;
            }

            $isSale = false;
            for ( $node = $descendant; $node instanceof DOMElement && $node !== $card; $node = $node->parentNode ) {
                $priceScope = $scope ?? $node->parentNode;
                $hasStruckPrice = false;
                if ( $priceScope instanceof DOMElement ) {
                    foreach ( array( 'del', 's' ) as $tag ) {
                        foreach ( $priceScope->getElementsByTagName($tag) as $struck ) {
                            if ( $this->looksLikePriceText($struck->textContent ?? '', $struck) || $this->hasPriceDescendant($struck) ) {
                                $hasStruckPrice = true;
                            }
                        }
                    }
                }
                if ( ('ins' === strtolower($node->tagName) && $hasStruckPrice) || ('ins' !== strtolower($node->tagName) && ($this->classifier->hasCommerceToken($node, array( 'sale', 'special', 'reduced' )) || ($hasPriorPrice && $this->classifier->hasCommerceToken($node, array( 'discount', 'now' ))))) ) {
                    $isSale = true;
                    break;
                }
            }
            if (!$isSale && '' === $sale && ('' === $regular || SchemaProductEvidence::productPrice($regular) === SchemaProductEvidence::productPrice($formatted))) {
                $presentation = $presentation ?: self::pricePresentation(LetterCurrency::asSign($text, $descendant), $formatted);
                $whole ??= self::showsWholeAmount($text, $formatted);
            }
            if ( $isSale ) {
                $sale = '' === $sale ? $formatted : $sale;
                continue;
            }

            if ( '' === $regular ) {
                $regular = $formatted;
            } elseif ( '' === $fallback ) {
                $fallback = $formatted;
            }
        }

        if ( '' === $regular ) {
            $regular = '' !== $fallback ? $fallback : $sale;
            $sale = '' !== $fallback ? $sale : '';
        }

        if ( '' === $regular ) {
            return array();
        }

        $result = array( 'price' => $regular );
        if ( '' !== $sale && $sale !== $regular ) {
            $result['sale_price'] = $sale;
        } elseif (array() !== ($presentation = self::withWholeAmount($presentation, true === $whole))) {
            $result['price_presentation'] = $presentation;
        }

        return $result;
    }

    /** Whether a text shows `$price` without decimals (`$150`), or null when it does not show that price. */
    public static function showsWholeAmount(string $text, string $price): ?bool
    {
        if ('' === $price || !preg_match('/^[^\d]*?(\d+(?:[.,\s\x{a0}\x{202f}]\d+)*)[^\d]*$/uD', trim($text), $parts)
            || (float) SchemaProductEvidence::productPrice($parts[1]) !== (float) SchemaProductEvidence::productPrice($price)) return null;
        return 1 !== preg_match('/[.,]\d{1,2}$/D', $parts[1]);
    }

    /**
     * A price presentation, plus the source's habit of dropping the decimals
     * of a whole amount: `decimals` is 0 when it shows `$150`, not `$150.00`.
     *
     * @param array<string,mixed> $presentation
     * @return array<string,mixed>
     */
    public static function withWholeAmount(array $presentation, bool $whole): array
    {
        return $whole ? $presentation + array('prefix' => '', 'suffix' => '', 'decimals' => 0) : $presentation;
    }

    /** Text surrounding one live amount, excluding the currency supplied by the provider. */
    public static function pricePresentation(string $text, string $price): array
    {
        if ('' === $price) return array();
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (!preg_match('/^([^\d]*?)(\d+(?:[., ]\d+)*)([^\d]*)$/uD', $text, $parts)
            || (float) SchemaProductEvidence::productPrice($parts[2]) !== (float) SchemaProductEvidence::productPrice($price)) return array();
        $prefix = preg_replace('/\p{Sc}\s*$/u', '', $parts[1]) ?? '';
        $suffix = preg_replace('/^\s*(?:\p{Sc}|(?:USD|EUR|GBP|CAD|AUD)\b)/u', '', $parts[3]) ?? '';
        return '' === trim($prefix . $suffix) ? array() : array('prefix' => $prefix, 'suffix' => $suffix);
    }

    /**
     * Reduce raw text to its currency-formatted price token (e.g. "$24"), keeping
     * the trimmed source when no currency token is present but the element is a
     * declared price (schema.org / price token).
     */
    private function currencyFormattedText(string $text, DOMElement $element): string
    {
        $text = trim(preg_replace('/\s+/', ' ', self::withoutAggregateAmounts(LetterCurrency::asSign($text, $element))) ?? '');
        if ( '' === $text ) {
            return '';
        }

        // Spaces group thousands ("$48 999,00") where the text is only the
        // amount, it ends in decimals, or the spaces cannot break.
        if ( preg_match('/\p{Sc}[\s\x{a0}]?\d{1,3}(?:(?:[\x{a0}\x{202f}]\d{3})+(?!\d)(?:[.,]\d{1,2}(?!\d))?|(?:\s\d{3})+(?:[.,]\d{1,2}(?!\d)|$))/uD', $text, $matches) ) {
            return trim($matches[0]);
        }
        if ( preg_match('/\p{Sc}[\s\x{a0}]?\d[\d.,]*|\d[\d\s\x{a0}.,]*[\s\x{a0}]?\p{Sc}|\d[\d.,]*[\s\x{a0}]?(?:usd|eur|gbp|cad|aud)\b/iu', $text, $matches) ) {
            return trim($matches[0]);
        }

        // A schema.org price content attribute is bare numeric (e.g. "24.00");
        // keep it as-is when the element is a declared price.
        if ( $this->classifier->hasCommerceToken($element, array( 'price', 'amount', 'cost' )) && preg_match('/^\d+(?:[.,]\d+)*$/', $text) ) {
            return $text;
        }

        return '';
    }

    /** A card's purchase form is superseded by its provider-owned cart control. */
    public function cartControlForCardForm(DOMElement $form): ?DOMElement
    {
        // Only purchase options belong to the card provider; never swallow a
        // contact/customization form merely because it shares a product card.
        if ( $form->getElementsByTagName('textarea')->length > 0 ) {
            return null;
        }
        foreach ( $form->getElementsByTagName('input') as $input ) {
            $type = strtolower(SourceDom::attr($input, 'type'));
            if ( ! in_array($type, array( 'hidden', 'submit', 'button', 'image', 'number', 'radio', 'checkbox' ), true) ) {
                return null;
            }
        }
        for ( $card = $form->parentNode; $card instanceof DOMElement; $card = $card->parentNode ) {
            $container = $card->parentNode;
            if ( ! $container instanceof DOMElement || ! $this->isProductGridContainer($container) || null === $this->productCardData($card) ) {
                continue;
            }
            $control = $this->cartControlElement($card);
            return null !== $control && SourceDom::elementContains($form, $control) ? $control : null;
        }
        return null;
    }

    private function hasCartControl(DOMElement $card): bool
    {
        return null !== $this->cartControlElement($card);
    }

    /**
     * The order summaries of cart views inside `$root`, in document order.
     *
     * A cart view's order summary is the innermost element that holds a
     * checkout control together with at least two amount rows (subtotal,
     * shipping, total) and a total label. At a form, runtime target or landmark
     * boundary, a single subtotal also qualifies an empty cart; prices outside
     * that boundary must never contribute to its totals. Detection uses structure
     * and generic commerce vocabulary on the control and row text, class, id and
     * `data-*` attribute names — never a shop-provider name or fixture class.
     *
     * @param null|callable(DOMElement): bool $isRuntimeScope Source runtime-target evidence.
     * @return array<int, DOMElement>
     */
    public function cartSummaries(DOMElement $root, ?callable $isRuntimeScope = null): array
    {
        $summaries = array();
        foreach ( $root->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || ! $this->isCheckoutControl($element) ) {
                continue;
            }
            for ( $node = $element->parentNode; $node instanceof DOMElement && $node !== $root->parentNode; $node = $node->parentNode ) {
                $tag = strtolower($node->tagName);
                if ( in_array($tag, array( 'html', 'body' ), true) || $node->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) ) {
                    break;
                }
                $boundary = 'form' === $tag
                    || '' !== ShellLandmarkPolicy::elementLandmarkKind($node)
                    || in_array($tag, array( 'aside', 'dialog' ), true)
                    || in_array(strtolower(SourceDom::attr($node, 'role')), array( 'region', 'complementary', 'dialog' ), true)
                    || (null !== $isRuntimeScope && $isRuntimeScope($node));
                if ( $this->hasCartTotals($node, $boundary ? 1 : 2) ) {
                    $summaries[spl_object_id($node)] = $node;
                    break;
                }
                if ( $boundary ) {
                    break;
                }
            }
        }

        return array_values($summaries);
    }

    /**
     * The empty region of a cart page captured with nothing in the cart, one per
     * captured device document.
     *
     * Such a page has no line items, totals or checkout control to recognize.
     * Three signals together name it: the document's only `h1` is a cart title,
     * a short text leaf says the cart is empty, and that leaf sits in an element
     * whose class or id names a cart. A cart link marked as the current page
     * names the page as well as its title and that element do, so it stands in
     * for both. Drawers, dialogs, page chrome and hidden copies are not the
     * page's cart. The region is the largest one inside the cart element that
     * leaves the page title in place.
     *
     * @return array<int, DOMElement>
     */
    public function emptyCartPageRegions(DOMElement $root): array
    {
        $titles = array();
        foreach ( $root->getElementsByTagName('h1') as $heading ) {
            if ( $heading instanceof DOMElement && $this->isPageContent($heading, $root) ) {
                $titles[spl_object_id($this->capturedDocument($heading, $root))][] = $heading;
            }
        }
        $current = array();
        foreach ( $root->getElementsByTagName('a') as $link ) {
            if ( $link instanceof DOMElement && 'page' === strtolower(SourceDom::attr($link, 'aria-current'))
                && $this->isShortCartText($link, 4) && $this->isCartOpener($link) ) {
                $current[spl_object_id($this->capturedDocument($link, $root))] = true;
            }
        }
        $titles = array_filter($titles, fn (array $headings, int $id): bool => 1 === count($headings)
            && ( isset($current[$id]) || $this->isShortCartText($headings[0], 4) ) && ! self::hasCommerceWord($this->collapsedText($headings[0]), array( 'empty' )), ARRAY_FILTER_USE_BOTH);
        $regions = array();
        foreach ( array() === $titles ? array() : $root->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || ! $this->saysCartIsEmpty($element)
                || in_array(strtolower($element->tagName), array( 'a', 'button', 'option', 'script', 'style', 'template' ), true)
                || ! $this->isPageContent($element, $root) ) {
                continue;
            }
            $document = $this->capturedDocument($element, $root);
            $id = spl_object_id($document);
            if ( ! isset($titles[$id]) || isset($regions[$id]) ) {
                continue;
            }
            $region = $element;
            for ( $node = $element; $node instanceof DOMElement && $node !== $document; $node = $node->parentNode ) {
                if ( 'main' === strtolower($node->tagName) || '' !== ShellLandmarkPolicy::elementLandmarkKind($node) ) {
                    break;
                }
                if ( ! SourceDom::elementContains($node, $titles[$id][0]) ) {
                    $region = $node;
                }
                if ( isset($current[$id]) || $this->hasCommerceIdentity($node, array( 'cart', 'container' )) ) {
                    $regions[$id] = $region;
                }
            }
        }

        return array_values($regions);
    }

    /** Whether the element's own words, beside any links it holds, say the cart is empty. */
    private function saysCartIsEmpty(DOMElement $element): bool
    {
        $own = '';
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( 'a' !== strtolower($child->tagName) ) return false;
            } elseif ( XML_TEXT_NODE === $child->nodeType ) {
                $own .= ' ' . $child->textContent;
            }
        }

        return count(preg_split('/\s+/u', $own, -1, PREG_SPLIT_NO_EMPTY) ?: array()) <= 10
            && self::hasCommerceWord($own, array( 'cart', 'container' )) && self::hasCommerceWord($own, array( 'empty' ));
    }

    /** The captured document root holding the element, or the given root. */
    private function capturedDocument(DOMElement $element, DOMElement $root): DOMElement
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement && $node !== $root; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) ) {
                return $node;
            }
        }

        return $root;
    }

    private function isShortCartText(DOMElement $element, int $maximumWords): bool
    {
        $text = $this->collapsedText($element);

        return count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: array()) <= $maximumWords
            && self::hasCommerceWord($text, array( 'cart', 'container' ));
    }

    /** Visible content of the page itself: no page chrome, dialog, aside or hidden copy. */
    private function isPageContent(DOMElement $element, DOMElement $root): bool
    {
        for ( $node = $element; $node instanceof DOMElement && $node !== $root; $node = $node->parentNode ) {
            $role = strtolower(SourceDom::attr($node, 'role'));
            if ( in_array(strtolower($node->tagName), array( 'header', 'footer', 'nav', 'aside', 'dialog', 'template' ), true)
                || in_array($role, array( 'banner', 'contentinfo', 'navigation', 'complementary', 'dialog', 'alertdialog' ), true)
                || 'true' === strtolower(SourceDom::attr($node, 'aria-modal')) || 'true' === strtolower(SourceDom::attr($node, 'aria-hidden'))
                || $node->hasAttribute('hidden') || CssValueInspector::hidesBox(SourceDeclarations::inline($node)) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$element` is, or contains, a cart view's order summary. A grid
     * child that reads as an order summary is never a product card: its heading
     * names the summary and its amounts are cart totals, not a product price.
     */
    public function isCartSummary(DOMElement $element, int $minimumAmounts = 2): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $this->isCheckoutControl($descendant) ) {
                return $this->hasCartTotals($element, $minimumAmounts);
            }
        }

        return false;
    }

    private function isCheckoutControl(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ! in_array($tagName, array( 'button', 'a', 'input' ), true) && 'button' !== strtolower(SourceDom::attr($element, 'role')) ) {
            return false;
        }

        // A control's submitted name is action evidence, not total-row vocabulary.
        $name = in_array($tagName, array( 'button', 'input' ), true)
            ? (string) preg_replace('/[^a-z0-9]+/i', ' ', SourceDom::attr($element, 'name'))
            : '';

        return self::hasCommerceWord($this->vocabulary($element) . ' ' . $name, array( 'checkout' ));
    }

    /**
     * Amount leaves and a total label: subtotal/shipping/total rows. The total
     * label must head an amount row, so its row (the label's parent) holds an
     * amount; the word "total" elsewhere on a page labels nothing.
     */
    private function hasCartTotals(DOMElement $element, int $minimumAmounts = 2): bool
    {
        $amounts = 0;
        $hasTotal = false;
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || SourceDom::childElementCount($descendant) > 0 ) {
                continue;
            }
            if ( $this->looksLikePriceText($this->collapsedText($descendant), $descendant) ) {
                ++$amounts;
            }
            if ( ! $hasTotal ) {
                $vocabulary = $this->vocabulary($descendant);
                $hasTotal = ($this->classifier->hasTokenBoundary($vocabulary, 'total') || $this->classifier->hasTokenBoundary($vocabulary, 'subtotal'))
                    && $descendant->parentNode instanceof DOMElement && $this->holdsAmount($descendant->parentNode);
            }
        }

        return $hasTotal && $amounts >= $minimumAmounts;
    }

    private function holdsAmount(DOMElement $row): bool
    {
        foreach ( $row->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && 0 === SourceDom::childElementCount($descendant) && $this->looksLikePriceText($this->collapsedText($descendant), $descendant) ) {
                return true;
            }
        }

        return false;
    }

    /** Text, class, id, aria-label and `data-*` attribute names, tokenized on non-alphanumerics. */
    private function vocabulary(DOMElement $element): string
    {
        $dataNames = array_map(static fn (string $name): string => substr($name, 5), array_keys(SourceDom::safeDataAttributes($element)));

        return strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', implode(' ', array(
            SourceDom::attr($element, 'class'),
            SourceDom::attr($element, 'id'),
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'value'),
            implode(' ', $dataNames),
            $this->collapsedText($element),
        ))));
    }

    /**
     * The script-owned checkout regions under `$root`, outermost first.
     *
     * A checkout view is recognized from the role of the region, never a
     * vendor tag name: a region a source script owns (see `$isRuntimeScope`)
     * holding customer contact fields, an address group, a payment mount and
     * an order summary or total. Page landmarks never own the region — a
     * provider replaces the checkout inside them, not the chrome — and an
     * outer region that qualifies claims its nested runtime targets, so one
     * checkout is never split into several regions.
     *
     * @param null|callable(DOMElement): bool $isRuntimeScope Source runtime-target evidence.
     * @return array<int, DOMElement>
     */
    public function checkoutRegions(DOMElement $root, ?callable $isRuntimeScope = null): array
    {
        $regions = array();
        if ( null === $isRuntimeScope ) {
            return $regions;
        }
        foreach ( $root->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || ! $isRuntimeScope($element) ) {
                continue;
            }
            $tag = strtolower($element->tagName);
            if ( in_array($tag, array( 'html', 'body', 'main', 'header', 'footer', 'nav' ), true)
                || '' !== ShellLandmarkPolicy::elementLandmarkKind($element) ) {
                continue;
            }
            foreach ( $regions as $region ) {
                if ( SourceDom::elementContains($region, $element) ) {
                    continue 2;
                }
            }
            if ( $this->isCheckoutRegion($element) ) {
                $regions[] = $element;
            }
        }

        return $regions;
    }

    /**
     * Whether `$region` is a checkout view by role: a customer email and name,
     * an address group, a payment mount, and an order summary or total row. A
     * field's role is read from the attributes a script-defined element
     * carries (`label`, `placeholder`, `name`, `type` — a captured checkout
     * has no `<input>` at all) as well as from native controls, so a checkout
     * built from custom elements is recognized like a native one. The summary
     * rows qualify while their amounts are still empty — a client-side
     * checkout fills them in only after it runs.
     */
    public function isCheckoutRegion(DOMElement $region): bool
    {
        $email = false;
        $name = false;
        $address = false;
        $payment = false;
        $totalRow = false;
        foreach ( $region->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }
            $vocabulary = $this->checkoutFieldVocabulary($descendant);
            $email = $email || $this->classifier->hasTokenBoundary($vocabulary, 'email');
            $name = $name || $this->classifier->hasTokenBoundary($vocabulary, 'name');
            $address = $address || $this->classifier->hasTokenBoundary($vocabulary, 'address')
                || $this->classifier->hasTokenBoundary($vocabulary, 'street')
                || $this->classifier->hasTokenBoundary($vocabulary, 'postal')
                || $this->classifier->hasTokenBoundary($vocabulary, 'zipcode');
            $payment = $payment || $this->classifier->hasTokenBoundary($vocabulary, 'payment');
            $totalRow = $totalRow || $this->classifier->hasTokenBoundary($vocabulary, 'subtotal')
                || $this->classifier->hasTokenBoundary($vocabulary, 'total');
        }

        return $email && $name && $address && $payment && $totalRow;
    }

    /** Tag, class, id, field attributes (label, placeholder, name, type), aria-label, `data-*` attribute names and text, tokenized on non-alphanumerics. */
    private function checkoutFieldVocabulary(DOMElement $element): string
    {
        $dataNames = array_map(static fn (string $name): string => substr($name, 5), array_keys(SourceDom::safeDataAttributes($element)));

        return strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', implode(' ', array(
            $element->tagName,
            SourceDom::attr($element, 'class'),
            SourceDom::attr($element, 'id'),
            SourceDom::attr($element, 'label'),
            SourceDom::attr($element, 'placeholder'),
            SourceDom::attr($element, 'name'),
            SourceDom::attr($element, 'type'),
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'value'),
            implode(' ', $dataNames),
            $this->collapsedText($element),
        ))));
    }

    /**
     * Whether the card contains quantity UI: number input, spinbutton, +/- controls,
     * or explicit quantity labels/classes/ARIA. This is diagnostic only.
     */
    private function hasQuantityControl(DOMElement $card): bool
    {
        foreach ( $card->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($descendant->tagName);
            $role = strtolower(SourceDom::attr($descendant, 'role'));
            if ( 'input' === $tagName && 'number' === strtolower(SourceDom::attr($descendant, 'type')) ) {
                return true;
            }
            if ( 'spinbutton' === $role ) {
                return true;
            }

            $haystack = strtolower(implode(' ', array(
                SourceDom::attr($descendant, 'class'),
                SourceDom::attr($descendant, 'id'),
                SourceDom::attr($descendant, 'name'),
                SourceDom::attr($descendant, 'aria-label'),
                implode(' ', SourceDom::safeDataAttributes($descendant)),
                $this->collapsedText($descendant),
            )));

            if ( preg_match('/\b(?:qty|quantity|decrease|increase)\b/', $haystack) ) {
                return true;
            }
            if ( in_array($tagName, array( 'button', 'a' ), true) && preg_match('/^[+\x{2212}-]$/u', trim($this->collapsedText($descendant))) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * An optional short product description: the first paragraph in the card whose
     * text is neither the name nor a price. Returns null when none is present.
     */
    private function productDescriptionText(DOMElement $card, string $name): ?string
    {
        $text = $this->descriptionParagraphs($card, $name)[0] ?? null;

        return null !== $text && mb_strlen($text) > 280 ? mb_substr($text, 0, 277) . '...' : $text;
    }

    /**
     * The card's paragraphs that may describe the product, in document order.
     *
     * @return list<string>
     */
    private function descriptionParagraphs(DOMElement $card, string $name): array
    {
        $paragraphs = array();
        foreach ( $card->getElementsByTagName('p') as $paragraph ) {
            if ( ! $paragraph instanceof DOMElement ) {
                continue;
            }

            $text = $this->collapsedText($paragraph);
            if ( '' === $text || $text === $name || $this->looksLikePriceText($text, $paragraph) ) {
                continue;
            }

            // A paragraph may be inside a stock/availability badge. Judge its
            // source, not words that could also occur in genuine product copy.
            for ( $source = $paragraph; $source instanceof DOMElement && $source !== $card; $source = $source->parentNode ) {
                if ( $this->classifier->hasCommerceToken($source, array( 'badge', 'badges', 'stock', 'availability', 'soldout' )) || 'availability' === strtolower(SourceDom::attr($source, 'itemprop')) ) {
                    continue 2;
                }
            }

            $paragraphs[] = $text;
        }

        return $paragraphs;
    }

    /**
     * Take the texts every card of a grid shows ("Excl. tax") out of its
     * products' descriptions: they are the card's own captions. No later text
     * takes their place, as a stock count would. A lone product, or copies of
     * one, cannot tell a caption from a description.
     *
     * @param list<array{0: DOMElement, 1: array<string, mixed>|null}> $cards
     * @return array{cards: list<array{0: DOMElement, 1: array<string, mixed>|null}>, captions: list<string>}
     */
    public function withoutSharedCaptions(array $cards): array
    {
        $paragraphs = array();
        $names = array();
        foreach ( $cards as $index => [$card, $product] ) {
            if ( null !== $product ) {
                $paragraphs[$index] = $this->descriptionParagraphs($card, $product['name']);
                $names[$product['name']] = true;
            }
        }
        $captions = 1 < count($names) ? array_values(array_unique(array_intersect(...array_values($paragraphs)))) : array();
        foreach ( $paragraphs as $index => $texts ) {
            if ( in_array($texts[0] ?? null, $captions, true) ) $cards[$index][1]['description'] = null;
        }

        return array('cards' => $cards, 'captions' => $captions);
    }

    /**
     * The card's first `img` as a generic { src, alt } pair, or null. Inline
     * SVG glyphs (arrows, badges) are not photos.
     *
     * @return array<string, string>|null
     */
    private function productPhoto(DOMElement $card): ?array
    {
        foreach ( $card->getElementsByTagName('img') as $image ) {
            if ( ! $image instanceof DOMElement ) {
                continue;
            }

            $src = trim(SourceDom::attr($image, 'src'));
            if ( '' === $src && '' !== trim(SourceDom::attr($image, 'data-src')) ) {
                $src = trim(SourceDom::attr($image, 'data-src'));
            }
            if ( '' === $src || preg_match('/^\s*javascript\s*:/i', $src) ) {
                continue;
            }

            return array_filter(array(
                'src' => $src,
                'alt' => trim(SourceDom::attr($image, 'alt')),
            ), static fn (mixed $value): bool => '' !== $value);
        }

        return $this->lazyPhoto($card);
    }

    /**
     * The photo of a card whose lazy loader left no `src`: the background a
     * media wrapper paints, or else the largest candidate the loader declares.
     *
     * @return array<string, string>|null
     */
    private function lazyPhoto(DOMElement $card): ?array
    {
        $painted = $declared = null;
        foreach ( $card->getElementsByTagName('*') as $node ) {
            if ( ! $node instanceof DOMElement || '' !== $this->collapsedText($node) ) {
                continue;
            }
            $painted ??= $this->photoUrl((new BackgroundImageExtractor())->urlFromStyle(SourceDom::attr($node, 'style')));
            $attributes = in_array(strtolower($node->tagName), array( 'img', 'source' ), true) ? array( 'srcset', 'data-srcset' ) : array( 'data-bgset' );
            foreach ( $attributes as $attribute ) {
                $candidates = SrcsetParser::parse(SourceDom::attr($node, $attribute));
                usort($candidates, static fn (array $a, array $b): int => (float) $b['descriptor'] <=> (float) $a['descriptor']);
                $declared ??= $this->photoUrl($candidates[0]['url'] ?? '');
            }
        }
        $src = $painted ?? $declared;
        if ( null === $src ) {
            return null;
        }
        $image = $card->getElementsByTagName('img')->item(0);
        return array_filter(array( 'src' => $src, 'alt' => null === $image ? '' : trim(SourceDom::attr($image, 'alt')) ));
    }

    /** A URL that names an image file, not an inline placeholder. */
    private function photoUrl(string $url): ?string
    {
        return '' === $url || 1 === preg_match('/^\s*(?:javascript|data)\s*:/i', $url) ? null : $url;
    }

    /**
     * The card's primary image as a generic { src, alt } pair, or null.
     *
     * @return array<string, string>|null
     */
    private function productImage(DOMElement $card): ?array
    {
        $image = $this->productPhoto($card);
        if (null !== $image) return $image;

        if (null !== $this->svgImageReference) {
            $candidates = iterator_to_array($card->getElementsByTagName('svg'));
            // A media wrapper is stronger evidence than artwork elsewhere in
            // the card. Preserve document order within each group.
            $media = array();
            $other = array();
            foreach ($candidates as $svg) {
                $inMedia = false;
                for ($node = $svg->parentNode; $node instanceof DOMElement && $node !== $card; $node = $node->parentNode) {
                    if ('figure' === strtolower($node->tagName) || $this->classifier->hasCommerceToken($node, array('media', 'image', 'visual'))) {
                        $inMedia = true;
                        break;
                    }
                }
                if ($inMedia) $media[] = $svg;
                else $other[] = $svg;
            }
            foreach (array_merge($media, $other) as $svg) {
                if (!$svg instanceof DOMElement || !$this->isProductMediaSvg($svg, $card)) {
                    continue;
                }
                $image = ($this->svgImageReference)($svg);
                if (null !== $image) {
                    return $image;
                }
            }
        }

        return null;
    }

    /** Exclude control glyphs and decorative/hidden branches before materializing. */
    private function isProductMediaSvg(DOMElement $svg, DOMElement $card): bool
    {
        for ($node = $svg; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('hidden')
                || SourceDom::isAriaHidden($node)
                || in_array(strtolower($node->tagName), array('button', 'input', 'select', 'textarea'), true)
                || in_array(strtolower(SourceDom::attr($node, 'role')), array('button', 'checkbox', 'switch'), true)
                || $this->classifier->hasCommerceToken($node, array('wishlist', 'quickview'))
                || $this->hasCommerceIdentity($node, array( 'cart' ))
                || preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', SourceDom::attr($node, 'style'))
            ) {
                return false;
            }
            if ($node === $card) break;
        }
        if (in_array(strtolower(SourceDom::attr($svg, 'role')), array('none', 'presentation'), true)) {
            return false;
        }
        // Explicit icon-sized viewports are not product artwork. A viewBox is
        // intrinsic coordinate space, not a rendered size, so do not use it here.
        foreach (array('width', 'height') as $axis) {
            $size = trim(SourceDom::attr($svg, $axis));
            if (preg_match('/^([\d.]+)(?:px)?$/i', $size, $match) && (float) $match[1] <= 32) {
                return false;
            }
        }
        return true;
    }

    /**
     * Find the nearest descendant (or the element itself) declaring one of the
     * given schema.org `itemprop` values.
     *
     * @param array<int, string> $itemprops
     */
    private function firstDescendantWithItemprop(DOMElement $element, array $itemprops): ?DOMElement
    {
        if ( in_array(strtolower(SourceDom::attr($element, 'itemprop')), $itemprops, true) ) {
            return $element;
        }

        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && in_array(strtolower(SourceDom::attr($descendant, 'itemprop')), $itemprops, true) ) {
                return $descendant;
            }
        }

        return null;
    }

    /**
     * The card's category label: the schema.org `category` property, or a
     * short leaf whose class or id names a category.
     */
    private function productCategoryText(DOMElement $card): ?string
    {
        $schema = $this->firstDescendantWithItemprop($card, array( 'category' ));
        $candidates = null !== $schema ? array( $schema ) : array();
        foreach ( $card->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && SourceDom::childElementCount($element) === 0 && $this->classifier->hasCommerceToken($element, array( 'category', 'cat', 'collection' )) ) {
                $candidates[] = $element;
            }
        }
        foreach ( $candidates as $element ) {
            $text = '' !== SourceDom::attr($element, 'content') ? trim(SourceDom::attr($element, 'content')) : $this->collapsedText($element);
            if ( '' !== $text && mb_strlen($text) <= 60 ) {
                return $text;
            }
        }

        return null;
    }

    /** The element's text with a space between the texts of separate elements. */
    private function separatedText(DOMElement $element): string
    {
        $texts = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) $texts[] = $this->separatedText($child);
            elseif ( $child instanceof \DOMText ) $texts[] = trim($child->data);
        }
        return trim(implode(' ', array_filter($texts, static fn (string $text): bool => '' !== $text)));
    }

    private function collapsedText(DOMElement $element): string
    {
        return trim(preg_replace('/\s+/', ' ', $element->textContent ?? '') ?? '');
    }

}
