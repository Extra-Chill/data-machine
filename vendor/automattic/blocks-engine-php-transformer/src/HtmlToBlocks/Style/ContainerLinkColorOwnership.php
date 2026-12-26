<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use DOMElement;

/**
 * A container whose links are painted by one descendant rule through the
 * container itself (`.article-body a{color:var(--wine)}`) owns that colour as
 * its block's link colour control, `style.elements.link.color.text`.
 *
 * Core paints that control as `.wp-elements-* a:where(:not(.wp-element-button))`,
 * which reaches every plain link inside the block, so the container owns the
 * colour only when that rule is what paints every plain link in it, at rest
 * and at every screen width: same arm, same value, no inline or `!important`
 * colour, no viewport variant, no nearer container the arm also names. Links
 * that are lowered to controls (buttons) are not painted by the control and
 * keep their own paint. The author declaration then yields to the control
 * ({@see AuthorStylesheetProjector}), so an editor's link colour wins.
 */
final class ContainerLinkColorOwnership
{
    public function __construct(
        private readonly StyleResolver $styles,
        private readonly AuthorSelectorProjectionState $projections
    ) {
    }

    /**
     * Records and returns the link colour `$container` owns, as a block colour
     * value (`#772f3b` or `var:preset|color|wine`); '' when it owns none.
     */
    public function claim(DOMElement $container): string
    {
        $arm = null;
        $value = null;
        $links = array();
        foreach ( $container->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement ) {
                continue;
            }
            $path = $anchor->getNodePath() ?? '';
            if ( '' === $path || $this->projections->isButtonPresentationPath($path) ) {
                continue;
            }
            if ( isset(SourceDeclarations::inline($anchor)['color']) ) {
                return '';
            }
            $rules = $this->styles->conditionalStyle()->declaringRules($anchor, 'color');
            if ( array() === $rules ) {
                return '';
            }
            foreach ( $rules as $rule ) {
                if ( array() !== $rule['queries'] ) {
                    return '';
                }
            }
            $winner = $rules[ count($rules) - 1 ];
            // An arm compiled to an engine class is read as its source selector.
            $winner['selector'] = $this->projections->sourceSelector($winner['selector']);
            if ( $winner['important'] || (null !== $arm && ($winner['selector'] !== $arm || $winner['value'] !== $value)) ) {
                return '';
            }
            if ( null === $arm ) {
                $containerCompound = self::containerCompound($winner['selector']);
                if ( null === $containerCompound || ! CssSelectorMatcher::matches($container, $containerCompound)['matches'] ) {
                    return '';
                }
                $arm = $winner['selector'];
                $value = $winner['value'];
            }
            $links[] = $anchor;
        }
        if ( null === $arm || null === $value ) {
            return '';
        }
        $containerCompound = self::containerCompound($arm);
        foreach ( $links as $anchor ) {
            for ( $ancestor = $anchor->parentNode; $ancestor instanceof DOMElement && ! $ancestor->isSameNode($container); $ancestor = $ancestor->parentNode ) {
                if ( null !== $containerCompound && CssSelectorMatcher::matches($ancestor, $containerCompound)['matches'] ) {
                    return '';
                }
            }
        }

        $color = $this->blockColor($value, $links[0]);
        if ( '' === $color ) {
            return '';
        }
        foreach ( $links as $anchor ) {
            $this->projections->recordContainerOwnedLinkColor($anchor->getNodePath() ?? '', $value);
        }

        return $color;
    }

    /**
     * The parsed container compound of an arm shaped `<container> a`: one
     * descendant combinator, and a subject that is the bare `a` type.
     *
     * @return array<string, mixed>|null
     */
    private static function containerCompound(string $selector): ?array
    {
        $parsed = CssSelectorMatcher::parse($selector);
        $compounds = $parsed['compounds'] ?? array();
        if ( ! ($parsed['supported'] ?? false) || 2 !== count($compounds) || array( ' ' ) !== ($parsed['combinators'] ?? null)
            || null !== ($parsed['pseudo_state_suffix_span'] ?? null) || ! self::isBareLinkCompound($compounds[1]) ) {
            return null;
        }
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        $container = CssSelectorMatcher::parse(trim(substr($selector, 0, (int) $span['start'])));

        return ($container['supported'] ?? false) && 1 === count($container['compounds'] ?? array()) ? $container : null;
    }

    /** @param array<string, mixed> $compound */
    private static function isBareLinkCompound(array $compound): bool
    {
        return 'a' === ($compound['type'] ?? null)
            && array() === ($compound['classes'] ?? array())
            && array() === ($compound['ids'] ?? array())
            && array() === ($compound['attributes'] ?? array())
            && array() === ($compound['not'] ?? array())
            && array() === ($compound['any'] ?? array())
            && null === ($compound['nth_child'] ?? null)
            && ! ($compound['first_child'] ?? false)
            && ! ($compound['last_child'] ?? false)
            && ! ($compound['root'] ?? false);
    }

    /** The declared colour as a block colour value, resolved at the link's scope. */
    private function blockColor(string $value, DOMElement $anchor): string
    {
        $mapped = $this->styles->styleAttributeMapper()->map(
            array( 'color' => $value ),
            fn (string $declared): string => $this->styles->customProperties->resolve($declared, $anchor)
        );
        $preset = (string) ($mapped['attrs']['textColor'] ?? '');
        if ( '' !== $preset ) {
            return 'var:preset|color|' . $preset;
        }

        return (string) ($mapped['style']['color']['text'] ?? '');
    }
}
