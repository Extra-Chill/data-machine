<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use DOMElement;

/**
 * The browser's own link presentation on a menu link the source leaves alone.
 *
 * Core navigation resets every link to `text-decoration:none` and
 * `color:inherit`. A source link no rule styles shows the user agent's
 * underline and link colour instead, so both are restored on the rendered
 * link, ahead of the author stylesheet and at no more than the weight of
 * Core's resets. The author's conditional and interaction-state values are
 * restated behind the defaults, because a plain `a:hover{color:red}` does not
 * outrank Core's reset by itself.
 */
final class NavigationDefaultLinkPresentation
{
    public const CLASS_PREFIX = 'blocks-engine-link-default-';

    private const DECORATION = array( 'all', 'text-decoration', 'text-decoration-line' );
    private const COLOR = array( 'all', 'color' );
    private const STATE_ORDER = array( 'hover' => 0, 'focus' => 1, 'focus-visible' => 2, 'active' => 3 );

    /** @var list<array<string, mixed>>|null The rules {@see linkStateSelectors()} was read from. */
    private ?array $linkStateSource = null;

    /** @var list<array{0: string, 1: list<string>}> */
    private array $linkStateSelectors = array();

    /** @param \Closure(DOMElement): string $labelColor The colour the boxes around a link's text paint it, or ''. */
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly \Closure $labelColor
    ) {
    }

    /**
     * Marker class for the defaults the link rests at, or '' when it shows
     * neither. A link without an underline keeps Core's presentation.
     *
     * A current link carries what it rests at on the routes where it is not
     * current, read from a sibling link in the same menu, so a shared header
     * is the same on every route.
     */
    public function marker(DOMElement $anchor, DOMElement $item, bool $isCurrent): string
    {
        $resting = $isCurrent ? $this->restingSibling($anchor, $item) : null;
        $isCurrent = $isCurrent && null === $resting;
        $anchor = $resting ?? $anchor;
        $defaults = $this->defaults($anchor, $isCurrent);
        if ( ! $defaults['underline'] && ! $defaults['color'] ) {
            return '';
        }
        $rules = array_merge(
            $defaults['underline'] ? $this->rules($anchor, self::DECORATION, 'text-decoration-line:underline', 'a.wp-block-navigation-item__content') : array(),
            $defaults['color'] ? $this->rules($anchor, self::COLOR, 'color:LinkText', str_repeat('.wp-block-navigation-item__content', 3)) : array()
        );
        $marker = self::CLASS_PREFIX . substr(hash('sha256', implode("\n", $rules)), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerRichTextPresentationalHint(
            $marker,
            str_replace('%s', $marker, implode("\n", $rules))
        );

        return $marker;
    }

    /**
     * The authored decoration that takes the underline off a link while it is
     * the current one, as one declaration, or ''.
     */
    public function currentDecoration(DOMElement $anchor, DOMElement $item): string
    {
        $resting = $this->restingSibling($anchor, $item);
        $line = $this->declared($anchor, self::DECORATION, StyleResolver::DESKTOP_REFERENCE_WIDTH, false);
        if ( '' === $line || 1 === preg_match('/\bunderline\b/', $line) || ! $this->defaults($resting ?? $anchor, null === $resting)['underline'] ) {
            return '';
        }
        $groups = $this->styleResolver->conditionalStyle()->authoredControlPresentation($anchor, self::DECORATION);
        preg_match('/\{(.*)\}$/', $this->rule($anchor, '', $groups[''] ?? array(), '', 'text-decoration-line'), $body);

        return $body[1] ?? '';
    }

    /** Whether the link shows the browser's link colour at some viewport width. */
    public function showsDefaultColor(DOMElement $anchor): bool
    {
        return $this->defaults($anchor)['color'];
    }

    /** @return array{underline: bool, color: bool} */
    private function defaults(DOMElement $anchor, bool $isCurrent = false): array
    {
        $defaults = array( 'underline' => false, 'color' => false );
        if ( ! $this->session->sourceIsPage() || 'a' !== strtolower($anchor->tagName) || ! $anchor->hasAttribute('href') ) {
            return $defaults;
        }
        $underlined = false;
        foreach ( $this->widths($anchor) as $width ) {
            $line = $this->declared($anchor, self::DECORATION, $width, $isCurrent);
            $defaults['underline'] = $defaults['underline'] || '' === $line;
            $underlined = $underlined || '' === $line || 1 === preg_match('/\bunderline\b/', $line);
            $defaults['color'] = $defaults['color'] || '' === $this->declared($anchor, self::COLOR, $width, $isCurrent);
        }
        // The matcher reads no `:link`, which holds for every resting link.
        $linkRules = $this->linkStateProperties($anchor);
        if ( array() !== array_intersect(self::DECORATION, $linkRules) ) {
            return array( 'underline' => false, 'color' => false );
        }
        $defaults['color'] = $defaults['color'] && $underlined && '' === ($this->labelColor)($anchor) && array() === array_intersect(self::COLOR, $linkRules);

        return $defaults;
    }

    /** @return list<string> Properties the author states for the link through `:link` or `:any-link`. */
    private function linkStateProperties(DOMElement $anchor): array
    {
        $properties = array();
        foreach ( $this->linkStateSelectors() as [ $selector, $declared ] ) {
            if ( $this->session->sourceStyleResolutionState()->matches($anchor, $selector) ) {
                array_push($properties, ...$declared);
            }
        }

        return $properties;
    }

    /**
     * The author's `:link` and `:any-link` selectors without that state, each
     * with the properties its rule declares. They depend on the stylesheet
     * alone, so the menu's links share one read of it.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function linkStateSelectors(): array
    {
        $styleRules = $this->session->authorStyleAnalysis()->styleRules();
        if ( $styleRules === $this->linkStateSource ) {
            return $this->linkStateSelectors;
        }
        $selectors = array();
        $restated = array_flip(array_merge(self::DECORATION, self::COLOR));
        foreach ( $styleRules as $rule ) {
            if ( array() === array_intersect_key($rule['declarations'], $restated) ) {
                continue;
            }
            foreach ( $rule['selectors'] as $record ) {
                $selector = (string) preg_replace('/:(?:any-)?link(?![\w-])/i', '', $record['selector'], -1, $count);
                if ( 0 < $count && ! StyleResolver::selectorCarriesPseudoState($selector) ) {
                    $selectors[] = array( '' === trim($selector) ? '*' : $selector, array_keys($rule['declarations']) );
                }
            }
        }
        $this->linkStateSource = $styleRules;

        return $this->linkStateSelectors = $selectors;
    }

    /** The link of a sibling item that differs from the current one by its current state alone. */
    private function restingSibling(DOMElement $anchor, DOMElement $item): ?DOMElement
    {
        $wanted = array( self::restingClasses($item), self::restingClasses($anchor) );
        foreach ( $item->parentNode?->childNodes ?? array() as $sibling ) {
            if ( ! $sibling instanceof DOMElement || $sibling->isSameNode($item) || $sibling->tagName !== $item->tagName ) {
                continue;
            }
            $link = $item->isSameNode($anchor) ? $sibling : $sibling->getElementsByTagName('a')->item(0);
            if ( $link instanceof DOMElement
                && ! $link->hasAttribute('aria-current')
                && $link->getAttribute('style') === $anchor->getAttribute('style')
                && array( SourceDom::tokens($sibling->getAttribute('class')), SourceDom::tokens($link->getAttribute('class')) ) === $wanted
            ) {
                return $link;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function restingClasses(DOMElement $element): array
    {
        return array_values(array_diff(SourceDom::tokens($element->getAttribute('class')), SourceClassIdentity::routeState($element)));
    }

    /** @return list<float> The widths that tell the link's declarations apart. */
    private function widths(DOMElement $anchor): array
    {
        $properties = array_flip(array_merge(self::DECORATION, self::COLOR));
        $deciding = array_values(array_filter(
            $this->session->authorStyleAnalysis()->subjectRuleCandidates($anchor),
            static fn (array $rule): bool => array() !== ($rule['conditions'] ?? array()) && array() !== array_intersect_key($rule['declarations'], $properties)
        ));

        return array() === $deciding ? array( StyleResolver::DESKTOP_REFERENCE_WIDTH ) : $this->styleResolver->authorViewport->sampleWidths($deciding);
    }

    /**
     * The value the author gives the first property that applies, '' when the
     * user agent's value stands.
     *
     * @param list<string> $properties
     */
    private function declared(DOMElement $anchor, array $properties, float $width, bool $isCurrent): string
    {
        $exclude = $isCurrent ? $this->session->authorSelectorProjectionState()->selectsCurrentNavigationState(...) : null;
        $value = '';
        foreach ( $this->styleResolver->authorViewport->atViewport($anchor, $properties, $width, excludeSelector: $exclude, inline: ! $isCurrent) as $declared ) {
            $value = $declared;
        }
        $value = CssValueInspector::comparable($this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $anchor));

        return in_array($value, array( 'revert', 'revert-layer' ), true) ? '' : $value;
    }

    /**
     * The default and the author values that replace it, weakest first.
     *
     * @param list<string> $properties
     * @return list<string> `%s` stands for the marker class.
     */
    private function rules(DOMElement $anchor, array $properties, string $default, string $content): array
    {
        // The item's own link, within any retained source box. Links in its
        // submenu carry their own marker.
        $own = ':where(.%s>*,.%s>:not(.wp-block-navigation__submenu-container) *)';
        $selector = $content . $own;
        // A state takes the place of one class, so its rule weighs the same.
        $stateSelector = substr($content, 0, -strlen('.wp-block-navigation-item__content')) . $own . ':';
        $longhand = (string) strstr($default, ':', true);
        $rules = array( $selector . '{' . $default . '}' );
        if ( 'color' === $longhand ) {
            $rules[] = $stateSelector . 'visited{color:VisitedText}';
        }
        foreach ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($anchor, $properties) as $condition => $declarations ) {
            if ( '' !== $condition ) {
                $rules[] = $this->rule($anchor, $selector, $declarations, $condition, $longhand);
            }
        }
        foreach ( $this->stateRules($anchor) as $rule ) {
            $rules[] = $this->rule(
                $anchor,
                $stateSelector . $rule['state'],
                array_intersect_key($rule['declarations'], array_flip($properties)),
                $rule['condition'],
                $longhand
            );
        }

        return array_values(array_filter($rules));
    }

    /**
     * Author rules for an interaction with the link itself, in cascade order.
     *
     * @return list<array{state: string, condition: string, declarations: array<string, string>}>
     */
    private function stateRules(DOMElement $anchor): array
    {
        $styles = $this->session->sourceStyleResolutionState();
        $rules = array();
        foreach ( $styles->navigationStateRules() as $rule ) {
            if ( ! isset(self::STATE_ORDER[ $rule['state'] ])
                || 1 !== preg_match('/:' . $rule['state'] . '$/i', trim($rule['selector']))
                || ! $styles->matches($anchor, $rule['base_selector'])
            ) {
                continue;
            }
            $rules[] = array(
                'state' => $rule['state'],
                'condition' => implode('{', preg_grep('/^@layer\b/i', array_map('trim', $rule['conditions'] ?? array()), PREG_GREP_INVERT) ?: array()),
                'declarations' => $rule['declarations'],
                'specificity' => $this->styleResolver->cascade->specificity($rule['base_selector']),
            );
        }
        usort($rules, static fn (array $left, array $right): int => $left['specificity'] <=> $right['specificity']);

        return $rules;
    }

    /** @param array<string, string> $declarations */
    private function rule(DOMElement $anchor, string $selector, array $declarations, string $condition, string $longhand): string
    {
        $body = array();
        foreach ( $declarations as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $anchor);
            if ( '' !== $value && 1 !== preg_match('~[{}<>;]|/\*~', $value) ) {
                // Only this property is restated, whatever else `all` resets.
                $body[] = ( 'all' === $property ? $longhand : $property ) . ':' . $value;
            }
        }
        if ( array() === $body ) {
            return '';
        }

        return ( '' === $condition ? '' : $condition . '{' ) . $selector . '{' . implode(';', $body) . '}'
            . ( '' === $condition ? '' : str_repeat('}', substr_count($condition, '{') + 1) );
    }
}
