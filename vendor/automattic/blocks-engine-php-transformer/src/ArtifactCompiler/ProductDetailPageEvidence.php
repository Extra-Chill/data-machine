<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\GallerySequence;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Path\SourceBasePath;

/** Conservative supplements for a sole product with an already joined purchase binding. */
final class ProductDetailPageEvidence
{
    /** Elements that become a block of their own, apart from the price beside them. */
    private const BLOCK_TEXT_TAGS = array('address', 'blockquote', 'dd', 'div', 'dl', 'dt', 'figcaption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'ol', 'p', 'pre', 'section', 'table', 'ul');
    /** Separates blocks in painted text; authored newlines are plain whitespace. */
    private const BLOCK_BREAK = "\x1E";

    private static function imageIdentity(string $url, string $source): string
    {
        // Resolve relative paths without dropping queries (often rendition selectors).
        $query = parse_url($url, PHP_URL_QUERY);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $host . '/' . SchemaProductEvidence::urlRoute($url, $source) . (is_string($query) ? '?' . $query : '');
    }

    /** Connected rendition identities, retaining the first image's preferred URL and DOM order. */
    private static function imageGroups(DOMElement $container, string $source, bool $slidesOnly = false): array
    {
        $groups = array();
        foreach ($container->getElementsByTagName('img') as $order => $image) {
            if ($slidesOnly && ProductGalleryPresentation::isThumbnail($image, $container)) continue;
            $urls = array();
            $src = '';
            foreach (array('data-image', 'data-src', 'src') as $attribute) {
                $url = trim($image->getAttribute($attribute));
                if ('' === $url) continue;
                if ('' === $src) $src = $url;
                $urls[] = self::imageIdentity($url, $source);
            }
            foreach (array('srcset', 'data-srcset') as $attribute) {
                foreach (explode(',', $image->getAttribute($attribute)) as $candidate) {
                    $url = preg_split('/\s+/', trim($candidate))[0] ?? '';
                    if ('' !== $url) $urls[] = self::imageIdentity($url, $source);
                }
            }
            if ('' === $src) continue;
            $group = array('urls' => $urls, 'order' => $order, 'row' => array('src' => $src, 'alt' => $image->getAttribute('alt')));
            foreach ($groups as $index => $existing) {
                if (!array_intersect($group['urls'], $existing['urls'])) continue;
                $group['urls'] = array_unique(array_merge($group['urls'], $existing['urls']));
                if ($existing['order'] < $group['order']) {
                    $group['row'] = $existing['row'];
                    $group['order'] = $existing['order'];
                }
                unset($groups[$index]);
            }
            $groups[] = $group;
        }
        usort($groups, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return $groups;
    }

    /**
     * Images of the site's header, navigation and footer: a logo in two sizes
     * is no product gallery. A header or footer inside the main content or an
     * article is that content's own.
     *
     * @return list<string>
     */
    private static function siteChromeImageUrls(DOMElement $container, string $source): array
    {
        $urls = array();
        foreach ($container->getElementsByTagName('*') as $element) {
            if (!in_array(strtolower($element->tagName), array('header', 'nav', 'footer'), true) && !in_array($element->getAttribute('role'), array('banner', 'navigation', 'contentinfo'), true)) continue;
            for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                if (in_array(strtolower($node->tagName), array('main', 'article'), true) || 'main' === $node->getAttribute('role')) continue 2;
            }
            array_push($urls, ...array_merge(array(), ...array_column(self::imageGroups($element, $source), 'urls')));
        }
        return $urls;
    }

    /**
     * Whether the source paints nothing for an element: `hidden`, not displayed,
     * or clipped to a screen-reader box by its author styles.
     *
     * Price candidates nest (a price box, its wrappers, the purchase column)
     * and are revisited at every enclosing scope, so each element's verdict
     * is resolved once and only against the rules its subject could match.
     *
     * @param list<array<string, mixed>> $stylesheets
     * @return \Closure(DOMElement): bool
     */
    private static function hiddenBoxTest(array $stylesheets): \Closure
    {
        $properties = array('display', 'visibility', 'position', 'overflow', 'width', 'height', 'clip', 'clip-path');
        $resolve = AuthorStyleRules::resolver(AuthorStyleRules::declaring($stylesheets, $properties));
        // Holding the element keeps its wrapper, and so its identity, alive.
        $verdicts = new \SplObjectStorage();
        return static function (DOMElement $element) use ($properties, $resolve, $verdicts): bool {
            if ($verdicts->offsetExists($element)) return $verdicts[$element];
            $hidden = $element->hasAttribute('hidden');
            if (!$hidden) {
                $style = $resolve($element, $properties, StyleResolver::DESKTOP_REFERENCE_WIDTH);
                $hidden = CssValueInspector::hidesBox($style) || CssValueInspector::isVisuallyClippedBox($style);
            }
            $verdicts[$element] = $hidden;
            return $hidden;
        };
    }

    /**
     * The text a visitor reads in an element, without descendants the source
     * hides (a screen-reader-only label beside a price is not its suffix).
     *
     * @param \Closure(DOMElement): bool $hidden
     */
    private static function paintedText(DOMElement $element, \Closure $hidden, string $blockBreak = ''): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                if (XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType) $text .= $child->textContent;
                continue;
            }
            if (in_array(strtolower($child->tagName), array('script', 'style', 'template'), true) || $hidden($child)) continue;
            $break = in_array(strtolower($child->tagName), self::BLOCK_TEXT_TAGS, true) ? $blockBreak : '';
            $text .= $break . self::paintedText($child, $hidden, $blockBreak) . $break;
        }
        return $text;
    }

    /**
     * The one text block that holds the amount. A neighbouring block (`<p>Excl
     * tax</p>`) stays its own block on the page, so it is no price affix.
     * Text with amounts in several blocks is returned whole.
     */
    private static function amountLine(string $text): string
    {
        $lines = array_values(array_filter(explode(self::BLOCK_BREAK, $text), static fn (string $line): bool => 1 === preg_match('/\d/', $line)));
        return 1 === count($lines) ? $lines[0] : $text;
    }

    /** Resolve only the caption of this control's own option group. */
    private static function optionGroupLabel(DOMElement $select): string
    {
        $group = $select->parentNode;
        while ($group instanceof DOMElement && 'fieldset' !== strtolower($group->tagName) && 'group' !== $group->getAttribute('role')) {
            $group = $group->parentNode;
        }
        if (!$group instanceof DOMElement) return '';
        $caption = '';
        if ('fieldset' === strtolower($group->tagName)) {
            foreach ($group->childNodes as $child) {
                if ($child instanceof DOMElement && 'legend' === strtolower($child->tagName)) {
                    $caption = $child->textContent;
                    break;
                }
            }
        }
        if ('' === trim($caption)) {
            $parts = array();
            $visit = static function (DOMElement $element) use (&$visit, &$parts, $select): bool {
                if ($element === $select) return false;
                // Never borrow option text or another control/group's caption.
                if (in_array(strtolower($element->tagName), array('input', 'select', 'textarea', 'button', 'fieldset', 'script', 'style'), true) || 'group' === $element->getAttribute('role')) return true;
                $containsSelect = false;
                $containsControl = false;
                foreach ($element->getElementsByTagName('*') as $descendant) {
                    if ($descendant === $select) $containsSelect = true;
                    if (in_array(strtolower($descendant->tagName), array('input', 'select', 'textarea', 'button'), true)) $containsControl = true;
                }
                if ($containsControl && !$containsSelect) return true;
                foreach ($element->childNodes as $child) {
                    if ($child instanceof DOMElement && !$visit($child)) return false;
                    if ($child instanceof \DOMText) $parts[] = $child->textContent;
                }
                return true;
            };
            foreach ($group->childNodes as $child) {
                if ($child instanceof DOMElement && !$visit($child)) break;
            }
            $caption = implode(' ', $parts);
        }
        return rtrim(trim(preg_replace('/\s+/u', ' ', $caption) ?? ''), ': ');
    }

    /**
     * A form's radio choices labelled only by a price are the variations of
     * a variable product, each at its own price, once however many radio
     * groups repeat them, when their range is the declared AggregateOffer's.
     * A visitor-entered custom amount has no variation and is reported as
     * dropped (#8056).
     */
    private static function fillPricedChoiceVariants(array &$row, array $schema, DOMElement $form, string $source, array &$diagnostics, \Closure $record): void
    {
        $priced = FormRuntimeRequirementAnalyzer::pricedChoices($form);
        $variants = array();
        foreach ($priced['choices'] as $choice) {
            $price = SchemaProductEvidence::productPrice($choice['label']);
            $label = '' !== $choice['legend'] ? $choice['legend'] : 'Amount';
            $key = SchemaProductEvidence::productSlug($label);
            $value = SchemaProductEvidence::productSlug($choice['label']);
            if ('' === $price || '' === $key || '' === $value) return;
            $variants[$price] ??= array('attributes' => array(array('key' => $key, 'label' => $label, 'value' => $value, 'value_label' => $choice['label'])), 'regular_price' => $price, 'stock_status' => $row['stock_status'] ?? 'instock');
        }
        $offer = $schema['offers'] ?? array();
        if (array_is_list($offer)) $offer = $offer[0] ?? array();
        $prices = array_map('floatval', array_keys($variants));
        if (count($variants) < 2 || 'AggregateOffer' !== ($offer['@type'] ?? null)
            || (float) SchemaProductEvidence::productPrice($offer['lowPrice'] ?? null) !== min($prices)
            || (float) SchemaProductEvidence::productPrice($offer['highPrice'] ?? null) !== max($prices)) return;
        $row['variants'] = array_values($variants);
        $record('variants');
        if (array() !== $priced['custom']) {
            $diagnostics[] = array('code' => 'product_page_custom_amount_dropped', 'severity' => 'warning', 'source_path' => $source, 'slug' => $row['slug'], 'message' => 'A visitor-entered custom amount has no variable-product equivalent and was dropped; only the fixed amounts import as variations.', 'selector' => SourceDom::elementSelector($priced['custom'][0]));
        }
    }

    public static function fill(array &$row, array $schema, array $purchase, array $files, array $pageRoutes, string $entryRoot, array &$diagnostics, ?\Closure $sourceStylesheets = null, SourceBasePath $basePath = new SourceBasePath()): void
    {
        $source = $purchase['source'] ?? $row['source_path'];
        $record = static function (string $field) use (&$diagnostics, $source, $row, $purchase): void {
            $diagnostics[] = array('code' => 'product_page_field_derived', 'severity' => 'info', 'source_path' => $source, 'slug' => $row['slug'], 'field' => $field, 'selector' => $purchase['selector'] ?? '', 'message' => 'Product ' . $field . ' filled from joined detail-page evidence.');
        };
        $html = '';
        foreach ($files as $file) if ($source === ($file['path'] ?? null)) $html = $file['content'] ?? '';
        $elements = array();
        if ('' !== $html) {
            $document = HtmlSerialization::parseDocument($html);
            foreach ($document->getElementsByTagName('*') as $element) $elements[SourceDom::elementSelector($element)] = $element;
        }
        if (!array_key_exists('hasVariant', $schema) && !isset($row['variants']) && !in_array('ProductGroup', (array) ($schema['@type'] ?? array()), true)) {
            $combinations = array(array());
            foreach ($purchase['controls'] ?? array() as $control) {
                if ('select' !== ($control['tag'] ?? '')) continue;
                $label = trim((string) ($control['label'] ?? ''));
                $select = $elements[$control['selector'] ?? ''] ?? null;
                if ('' === $label && $select instanceof DOMElement) $label = self::optionGroupLabel($select);
                if ('' === $label) continue;
                $options = array();
                foreach ($control['options'] ?? array() as $option) {
                    $value = trim((string) ($option['value'] ?? ''));
                    if ('' === $value || !empty($option['disabled'])) continue;
                    $key = SchemaProductEvidence::productSlug($label);
                    $valueSlug = SchemaProductEvidence::productSlug($value);
                    if ('' === $key || '' === $valueSlug) continue;
                    $options[$valueSlug] = array('key' => $key, 'label' => $label, 'value' => $valueSlug, 'value_label' => $option['label'] ?? $value);
                }
                if (!$options) continue;
                if (count($combinations) * count($options) > 1000) {
                    $combinations = array_fill(0, 1001, array($options[array_key_first($options)]));
                    break;
                }
                $next = array();
                foreach ($combinations as $combination) foreach ($options as $option) $next[] = array_merge($combination, array($option));
                $combinations = $next;

            }
            if ($combinations[0] ?? array()) {
                $offer = $schema['offers'] ?? array();
                if (array_is_list($offer)) $offer = $offer[0] ?? array();
                $price = SchemaProductEvidence::productPrice($offer['price'] ?? null);
                $low = SchemaProductEvidence::productPrice($offer['lowPrice'] ?? null);
                $high = SchemaProductEvidence::productPrice($offer['highPrice'] ?? null);
                if ('' === $price && '' !== $low && '' !== $high && (float) $low === (float) $high) $price = $low;
                $countMatches = !isset($offer['offerCount']) || (is_numeric($offer['offerCount']) && (float) $offer['offerCount'] === (float) count($combinations));
                if ('' !== $price && $countMatches && count($combinations) <= 1000) {
                    $row['variants'] = array_map(static fn (array $attributes): array => array('attributes' => $attributes, 'regular_price' => $price, 'stock_status' => $row['stock_status'] ?? 'instock'), $combinations);
                    $record('variants');
                } else {
                    $diagnostics[] = array('code' => 'product_page_variants_declined', 'severity' => 'warning', 'source_path' => $source, 'slug' => $row['slug'], 'message' => 'Purchase combinations require a uniform offer price and matching offerCount.', 'combination_count' => count($combinations));
                }
            }
        }
        $owner = $elements[$purchase['selector'] ?? ''] ?? null;
        if (!$owner instanceof DOMElement) return;
        if ('form' === strtolower($owner->tagName) && !array_key_exists('hasVariant', $schema) && !isset($row['variants'])) self::fillPricedChoiceVariants($row, $schema, $owner, $source, $diagnostics, $record);
        $recognizer = new CommerceStructureRecognizer();
        $hidden = $whole = null;
        for ($scope = $owner; $scope instanceof DOMElement && !in_array($scope->tagName, array('body', 'html'), true); $scope = $scope->parentNode) {
            $facts = array();
            foreach ($scope->getElementsByTagName('*') as $field) {
                if (!in_array($field->tagName, array('p', 'div', 'span', 'ins'), true) || !$recognizer->isPriceElement($field)) continue;
                $price = (string) ($row['sale_price'] ?? $row['regular_price'] ?? '');
                $whole ??= CommerceStructureRecognizer::showsWholeAmount($field->textContent, $price);
                $fact = CommerceStructureRecognizer::pricePresentation($field->textContent, $price);
                if (!$fact) continue;
                // Only an affix candidate pays for the cascade: drop what the source hides.
                $hidden ??= self::hiddenBoxTest($sourceStylesheets ? $sourceStylesheets($html, $source) : array());
                $fact = CommerceStructureRecognizer::pricePresentation(self::amountLine(self::paintedText($field, $hidden, self::BLOCK_BREAK)), $price);
                if ($fact) $facts[serialize($fact)] = $fact;
            }
            if (!$facts) continue;
            if (1 === count($facts)) $row['price_presentation'] = reset($facts);
            break;
        }
        $presentation = CommerceStructureRecognizer::withWholeAmount($row['price_presentation'] ?? array(), true === $whole);
        if ($presentation) $row['price_presentation'] = $presentation;
        $known = array_column($row['images'] ?? array(), 'src');
        if (!$known && isset($row['image'])) $known[] = $row['image'];
        if (!isset($row['images']) && isset($row['image'])) {
            $declaredIdentity = self::imageIdentity($row['image'], $source);
            $displayed = false;
            foreach (self::imageGroups($document->documentElement, $source) as $group) {
                if (in_array($declaredIdentity, $group['urls'], true)) $displayed = true;
            }
            // A metadata-only primary needs a multi-photo gallery, not a purchase badge.
            for ($container = $owner; $container instanceof DOMElement && !in_array(strtolower($container->tagName), array('body', 'html'), true); $container = $container->parentNode) {
                $groups = self::imageGroups($container, $source);
                if (!$displayed) {
                    // Purchase-column decorations are not photos in the sibling gallery.
                    $purchaseGroups = self::imageGroups($owner, $source);
                    $branch = $owner;
                    while ($branch->parentNode instanceof DOMElement && $branch->parentNode !== $container) $branch = $branch->parentNode;
                    if ($branch !== $container) $purchaseGroups = self::imageGroups($branch, $source);
                    $purchaseUrls = array_merge(self::siteChromeImageUrls($container, $source), ...array_column($purchaseGroups, 'urls'));
                    $groups = array_values(array_filter($groups, static fn (array $group): bool => !array_intersect($group['urls'], $purchaseUrls)));
                    if (count($groups) < 2) {
                        // Images outside the main content belong to the site, not the product.
                        if ('main' === strtolower($container->tagName) || 'main' === $container->getAttribute('role')) break;
                        continue;
                    }
                    $row['images'] = array_column($groups, 'row');
                    $known = array_column($row['images'], 'src');
                    $record('images');
                    break;
                }
                foreach ($groups as $index => $group) {
                    if (!in_array(self::imageIdentity($row['image'], $source), $group['urls'], true)) continue;
                    $first = $group['row'];
                    unset($groups[$index]);
                    $row['images'] = array_merge(array($first), array_column($groups, 'row'));
                    $record('images');
                    break;
                }
                if (isset($row['images'])) break;
            }
        }
        $known = array_unique(array_map(static fn (string $url): string => self::imageIdentity($url, $source), $known));
        if ($known) {
            $best = null;
            foreach ($elements as $candidate) {
                if (($best && SourceDom::elementContains($best[0], $candidate)) || !ProductGalleryPresentation::isGallery($candidate)) continue;
                $sequence = GallerySequence::source($candidate);
                $groups = $sequence ? array_map(static fn (string $url): array => array('urls' => array(self::imageIdentity($url, $source)), 'row' => array('src' => $url, 'alt' => $sequence[1]->getAttribute('alt'))), array_values(array_unique($sequence[0]))) : self::imageGroups($candidate, $source, true);
                if (count($groups) < 2 || array_diff($known, array_merge(array(), ...array_column($groups, 'urls')))) continue;
                if ($best) {
                    $best = null; // Two independent complete galleries make the placement ambiguous.
                    break;
                }
                $best = array($candidate, $groups);
            }
            if ($best) {
                [$gallery, $groups] = $best;
                $relativeSource = '' !== $entryRoot && str_starts_with($source, $entryRoot . '/') ? substr($source, strlen($entryRoot) + 1) : $source;
                $images = array();
                foreach (array_column($groups, 'row') as $image) {
                    $url = $image['src'];
                    if (!str_starts_with($url, '/') && !ArtifactPath::isAbsoluteReference($url)) {
                        $path = ArtifactPath::resolveRelativePath($url, $relativeSource);
                        if ('' === $path) continue;
                        $image['src'] = '/' . $path . substr($url, strlen(ArtifactPath::stripQueryAndFragment($url)));
                    }
                    $images[] = $image;
                }
                if (count($images) >= 2) $row['gallery'] = ProductGalleryPresentation::capture($gallery, $images, $sourceStylesheets ? $sourceStylesheets($html, $source) : array());
            }
        }
        if (isset($row['category']) || array_key_exists('category', $schema)) return;
        $route = static fn (string $url, string $path): string => SchemaProductEvidence::pageRoute($basePath->localUrl($url), $path, $entryRoot);
        $productRoute = $pageRoutes[$source] ?? $route($row['url'], $source);
        $listingRoutes = array();
        foreach ($files as $file) {
            $path = $file['path'] ?? '';
            if ($path === $source || !isset($pageRoutes[$path])) continue;
            if ('' === ($file['content'] ?? '')) continue;
            $listing = HtmlSerialization::parseDocument($file['content']);
            foreach ($listing->getElementsByTagName('a') as $card) {
                if ($route($card->getAttribute('href'), $path) === $productRoute) $listingRoutes[] = $pageRoutes[$path];
            }
        }
        foreach ($document->getElementsByTagName('a') as $link) {
            if ($route($link->getAttribute('href'), $source) !== $productRoute) continue;
            $trail = $link->parentNode;
            // A list item wraps one breadcrumb, not the whole trail.
            if ($trail instanceof DOMElement && 'li' === strtolower($trail->tagName)) $trail = $trail->parentNode;
            if (!$trail instanceof DOMElement || in_array(strtolower($trail->tagName), array('body', 'main', 'html'), true)) continue;
            $links = iterator_to_array($trail->getElementsByTagName('a'));
            if (end($links) !== $link) continue;
            array_pop($links);
            foreach (array_reverse($links) as $candidate) {
                if (!in_array($route($candidate->getAttribute('href'), $source), $listingRoutes, true)) continue;
                $category = trim($candidate->textContent);
                if ('' !== $category) { $row['category'] = $category; $record('category'); return; }
            }
        }
    }
}
