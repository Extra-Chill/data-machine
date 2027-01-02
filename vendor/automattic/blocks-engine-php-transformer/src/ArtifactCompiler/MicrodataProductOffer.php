<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/**
 * The offer a document states in microdata for a product its JSON-LD names
 * without one. A page may split one product across both syntaxes: JSON-LD for
 * the name and description, `itemprop="offers"` for the price.
 */
final class MicrodataProductOffer
{
    /** @var array<string,array<string,string>|null>|null Offers by product name; null marks a name whose offers disagree. */
    private ?array $offers = null;

    public function __construct(private readonly string $html)
    {
    }

    /**
     * The JSON-LD product, with the microdata offer of the same-named product
     * when it declares none itself. Declared offers are never changed.
     *
     * @param array<string,mixed> $product
     * @return array<string,mixed>
     */
    public function complete(array $product): array
    {
        if (!empty($product['offers']) || in_array('ProductGroup', (array) ($product['@type'] ?? array()), true)) return $product;
        $name = is_string($product['name'] ?? null) ? self::text(html_entity_decode($product['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        if ('' === $name) return $product;
        $this->offers ??= self::read($this->html);
        if (isset($this->offers[$name])) $product['offers'] = $this->offers[$name];
        return $product;
    }

    /** @return array<string,array<string,string>|null> */
    private static function read(string $html): array
    {
        if (false === stripos($html, 'itemprop') || false === stripos($html, 'schema.org/Product')) return array();
        $offers = array();
        foreach (HtmlSerialization::parseDocument($html)->getElementsByTagName('*') as $scope) {
            if (!self::isType($scope, 'Product')) continue;
            $properties = self::properties($scope);
            $name = self::text(self::value($properties['name'][0] ?? null));
            if ('' === $name) continue;
            foreach ($properties['offers'] ?? array() as $element) {
                $offer = self::isType($element, 'Offer') ? self::offer($element) : null;
                $url = self::text(self::value($properties['url'][0] ?? null));
                if (null !== $offer && '' !== $url) $offer += array('url' => $url);
                // Device copies repeat one offer. Different offers name no single price.
                if (null === $offer || (array_key_exists($name, $offers) && $offers[$name] !== $offer)) $offers[$name] = null;
                else $offers[$name] = $offer;
            }
        }
        return $offers;
    }

    /** @return array<string,string>|null */
    private static function offer(DOMElement $element): ?array
    {
        $properties = self::properties($element);
        // A price specification can make the price recurring or per unit.
        if (isset($properties['priceSpecification']) || 1 !== count($properties['price'] ?? array())) return null;
        $price = self::text(self::value($properties['price'][0]));
        // Machine-readable prices use a decimal point; "80.0000" is eighty, not a grouped number.
        if (preg_match('/^(\d+\.\d{2})0+$/D', $price, $match)) $price = $match[1];
        if ('' === $price) return null;
        $offer = array('@type' => 'Offer', 'price' => $price);
        foreach (array('priceCurrency', 'availability', 'url') as $property) {
            $value = self::text(self::value($properties[$property][0] ?? null));
            if ('' !== $value) $offer[$property] = $value;
        }
        return $offer;
    }

    /**
     * The elements stating each property of one item, without those of items nested in it.
     *
     * @return array<string,list<DOMElement>>
     */
    private static function properties(DOMElement $scope): array
    {
        $properties = array();
        foreach ($scope->getElementsByTagName('*') as $element) {
            if (!$element->hasAttribute('itemprop')) continue;
            $owner = $element->parentNode;
            while ($owner instanceof DOMElement && !$owner->hasAttribute('itemscope')) $owner = $owner->parentNode;
            if ($owner !== $scope) continue;
            foreach (preg_split('/\s+/', trim($element->getAttribute('itemprop'))) ?: array() as $property) $properties[$property][] = $element;
        }
        return $properties;
    }

    private static function isType(DOMElement $element, string $type): bool
    {
        return $element->hasAttribute('itemscope')
            && 1 === preg_match('~(?:^|\s)https?://schema\.org/' . $type . '(?:\s|$)~', $element->getAttribute('itemtype'));
    }

    private static function value(?DOMElement $element): string
    {
        if (null === $element) return '';
        foreach (array('content', 'href') as $attribute) {
            if ($element->hasAttribute($attribute)) return $element->getAttribute($attribute);
        }
        return $element->textContent;
    }

    private static function text(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
