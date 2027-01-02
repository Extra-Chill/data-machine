<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackEmitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Pushes a whole-element link wrapper's href onto the blocks it wraps.
 *
 * WordPress blocks cannot nest inside an `<a>`, so a link that wraps a card or
 * row is carried by the converted children instead: images take the link
 * directly, RichText blocks get an inline anchor, and containers pass it down.
 * Blocks that own their own link (buttons, navigation, raw HTML) are left
 * alone.
 */
final class LinkWrapperPropagator
{
    /**
     * Blocks that manage their own link destination and must never receive a
     * propagated card-link wrapper href (core/button owns its `url`,
     * core/navigation-link owns its `url`, core/html is opaque markup, …).
     *
     * @var array<int, string>
     */
    private const LINK_SELF_MANAGING_BLOCKS = array(
        'core/button',
        'core/buttons',
        'core/file',
        'core/html',
        'core/navigation',
        'core/navigation-link',
        'core/navigation-submenu',
    );

    /**
     * RichText content blocks whose stored `content` can carry an inline `<a>`
     * when a whole-element link wrapper is propagated onto them (#260).
     *
     * @var array<int, string>
     */
    private const LINK_BEARING_TEXT_BLOCKS = array(
        'core/heading',
        'core/paragraph',
        'core/list-item',
    );

    /**
     * Shorthands that also set an inherited text property, so a rule declaring
     * only the shorthand still owns the property.
     */
    private const INHERITED_PROPERTY_SHORTHANDS = array(
        'font-weight' => array( 'font' ),
    );

    public const PROPAGATED_LINK_CARRIER_CLASS = SourceBlockAttributeProjector::PROPAGATED_LINK_CLASS;

    public const STRETCHED_LINK_GROUP_CLASS = 'blocks-engine-stretched-link';
    /** The box of a link whose image an empty painted element is drawn over. */
    public const OVERLAID_LINK_GROUP_CLASS = 'blocks-engine-overlaid-link';
    public const STRETCHED_LINK_CARRIER_CLASS = 'blocks-engine-stretched-link-carrier';

    /** A button inside the card, which repeats the card's destination above its hitbox. */
    public const STRETCHED_LINK_BUTTON_CLASS = 'blocks-engine-stretched-link-button';

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly BlockFactory $blockFactory
    ) {
    }

    /**
     * The subset of a card-link wrapper's attributes used to propagate the link
     * onto inner blocks: href (sanitized), target, and rel. The wrapper's own
     * class/aria-label stay on the container group, not on each inner block.
     *
     * @return array<string, string>
     */
    public function linkPropagationAttributes(DOMElement $anchor): array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( '' === $href ) {
            return array();
        }

        $declarations = $this->styleResolver->presentationDeclarations($anchor);
        // An author utility such as `text-decoration:none!important` still
        // leaves the wrapper undecorated.
        $textDecoration = CssValueInspector::declared($declarations, 'text-decoration');

        $attributes = array(
            'href'           => $href,
            'target'         => SourceDom::attr($anchor, 'target'),
            'rel'            => SourceDom::attr($anchor, 'rel'),
            'textDecoration' => 'none' === $textDecoration ? 'none' : '',
        );
        foreach ( array_keys(SourceBlockAttributeProjector::PROPAGATED_LINK_INHERITED_PROPERTY_CLASSES) as $property ) {
            $attributes[$property] = $this->wrappedTextOwnsInheritedProperty($anchor, $property) ? 'inherit' : '';
        }

        $attributes = array_filter($attributes, static fn (string $value): bool => '' !== trim($value));
        // A bare `download` is meaningful, so its empty value is kept.
        if ( $anchor->hasAttribute('download') ) {
            $attributes['download'] = SourceDom::attr($anchor, 'download');
        }

        return $attributes;
    }

    /**
     * Whether the source sets an inherited text property (`color`,
     * `font-weight`) on every run of a content-wrapping anchor's text from
     * somewhere a generic link rule cannot reach once the anchor is rebuilt.
     *
     * Pushing the wrapper's href down onto an inner RichText block (see
     * {@see self::propagateInlineLink()}) rebuilds the anchor INSIDE the block
     * that the painting element became, so the synthesized `<a>` — not that
     * element — is now the text's nearest painted ancestor and the browser's
     * link colour replaces the source colour, and a type rule such as
     * `a{font-weight:400}` replaces the weight the text inherited from a
     * class on the wrapper. Making the anchor inherit restores the source's
     * value, whatever it is, because the block that inherits from still
     * carries the source's own styling hooks.
     *
     * The wrapper's own value counts only when it is owned by the wrapper's
     * identity (an inline style, a class, id or attribute selector). That
     * identity stays on the container block the wrapper became, so the rebuilt
     * bare anchor loses it, including an explicit `color:inherit` that opts out
     * of generic link paint; a value reaching the wrapper by type alone still
     * reaches the rebuilt anchor, and nothing is owed. Text sitting directly
     * in the anchor is unstyled from within, so a wrapper that holds any is
     * left exactly as it is.
     */
    private function wrappedTextOwnsInheritedProperty(DOMElement $anchor, string $property): bool
    {
        $wrapperOwnsValue = $this->wrapperIdentityOwns($anchor, $property);
        $textOwners = array();
        foreach ( array_merge(array( $anchor ), SourceDom::descendantElements($anchor)) as $element ) {
            foreach ( $element->childNodes as $node ) {
                if ( XML_TEXT_NODE === $node->nodeType && '' !== trim($node->textContent ?? '') ) {
                    $textOwners[] = $element;
                    break;
                }
            }
        }

        if ( array() === $textOwners ) {
            return false;
        }

        foreach ( $textOwners as $textOwner ) {
            if ( $textOwner->isSameNode($anchor) ) {
                return false;
            }
            if ( ! $wrapperOwnsValue && ! $this->declaresValueBelow($textOwner, $anchor, $property) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the wrapper anchor's value for an inherited text property comes
     * from its own inline style or from a rule selecting it by class, id or
     * attribute.
     */
    private function wrapperIdentityOwns(DOMElement $anchor, string $property): bool
    {
        $inline = SourceDeclarations::inline($anchor);
        if ( '' !== trim((string) ($inline[$property] ?? '')) ) {
            return true;
        }
        $declarations = SourceDeclarations::parse(
            $this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($anchor)
        );
        // An explicit inheritance/reset value is still presentation owned by
        // this identity. It stays on the replacement container, while the new
        // bare anchor would otherwise pick up the site's generic link colour.
        if ( '' === trim((string) ($declarations[$property] ?? '')) ) {
            return false;
        }
        list( $ids, $classes ) = $this->styleResolver->authorNormalDeclarationSpecificity(
            $anchor,
            array_merge(array( $property ), self::INHERITED_PROPERTY_SHORTHANDS[$property] ?? array())
        );

        return $ids > 0 || $classes > 0;
    }

    private function isOwnValue(string $value): bool
    {
        $value = strtolower(trim($value));

        return '' !== $value && ! in_array($value, array( 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'currentcolor' ), true);
    }

    /**
     * Whether the cascade gives `$element` — or an ancestor of it below
     * `$anchor` — a value of its own for `$property`. That is the inheritance
     * chain the rebuilt anchor severs, so it is the chain that decides whether
     * the anchor must inherit.
     *
     * The paint is read through
     * {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ConditionalStyleResolver::controlSurfaceResolvedStyle()}
     * because this is a classification signal, not a projection: a capture
     * routinely serialises a site's desktop paint behind a width query, and the
     * static-only view would call such a leaf unpainted — leaving the rebuilt
     * anchor to render the browser's link colour exactly where the source
     * rendered white. Conditions that never hold at the reference viewport
     * still count for nothing, matching what the document renders with.
     */
    private function declaresValueBelow(DOMElement $element, DOMElement $anchor, string $property): bool
    {
        for ( $node = $element; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
            $declarations = SourceDeclarations::parse(
                $this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($node)
            );
            if ( $this->isOwnValue((string) ($declarations[$property] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk the converted inner blocks of a link wrapper and propagate the
     * anchor's link onto every native link-bearing descendant so the content
     * remains navigable. core/image receives native link attributes;
     * {@see self::LINK_BEARING_TEXT_BLOCKS} get an inline `<a>` around their text
     * content. Layout containers (group/columns/column/…) are recursed into so a
     * card whose heading/image/text lives behind wrapper `<div>`s is still
     * covered. Blocks that manage their own link
     * ({@see self::LINK_SELF_MANAGING_BLOCKS}) are skipped, and so is the inline
     * SVG artwork of a native control: it is the control's icon, and an anchor
     * around it would nest a link inside the published `<button>`.
     *
     * Returns true when the link was carried onto at least one inner block.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $linkAttrs
     */
    public function propagateLinkWrapper(array &$blocks, array $linkAttrs, bool $insideControl = false): bool
    {
        $preserved = false;
        foreach ( $blocks as $index => $block ) {
            if ( ! is_array($block) ) {
                continue;
            }

            $name = (string) ($block['blockName'] ?? '');

            if ( in_array($name, self::LINK_SELF_MANAGING_BLOCKS, true) ) {
                continue;
            }

            // Companion content frozen from inside this link already carries
            // the link it was restored with (see FallbackEmitter::withEnclosingLink()).
            $content = $block['attrs']['content'] ?? null;
            if ( is_string($content) && str_starts_with($content, '<a href="' . htmlspecialchars((string) ($linkAttrs['href'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"') && str_contains($content, 'class="' . FallbackEmitter::LINK_CONTENTS_CLASS . '"') ) {
                $preserved = true;
                continue;
            }

            if ( 'core/image' === $name ) {
                if ( $insideControl && isset($block['attrs']['metadata']['blocksEngineInlineSvg']) ) {
                    continue;
                }
                if ( $this->propagateLinkOntoImage($blocks[$index], $linkAttrs) ) {
                    $preserved = true;
                }
                continue;
            }

            if ( in_array($name, self::LINK_BEARING_TEXT_BLOCKS, true) ) {
                if ( $this->propagateInlineLink($blocks[$index], $linkAttrs) ) {
                    $preserved = true;
                }
                continue;
            }

            if ( isset($blocks[$index]['innerBlocks']) && is_array($blocks[$index]['innerBlocks']) ) {
                $isControl = $insideControl || isset($block['attrs']['metadata']['blocksEngineControlBox']);
                if ( $this->propagateLinkWrapper($blocks[$index]['innerBlocks'], $linkAttrs, $isControl) ) {
                    $preserved = true;
                }
            }
        }

        return $preserved;
    }

    /**
     * Give a card one editable destination, preferring its first heading,
     * then its first authored text block. A synthetic paragraph wraps loose
     * inline content (a badge or eyebrow span) and never names the card, so
     * it does not carry the destination; without an authored carrier the
     * card keeps its source wrapper.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $linkAttrs
     * @param (\Closure(array<string, mixed>): bool)|null $matchesCarrier An explicit source title, with no fallback to metadata.
     */
    public function propagateStretchedLink(array &$blocks, array $linkAttrs, ?\Closure $matchesCarrier = null, bool $nativeLinkColor = false): bool
    {
        $linkAttrs['color'] = 'inherit';
        if ( $nativeLinkColor ) {
            $linkAttrs['nativeLinkColor'] = 'inherit';
        }
        $linkAttrs['stretched'] = 'true';
        if ( null !== $matchesCarrier ) {
            return $this->propagateFirstTextLink($blocks, $linkAttrs, array('core/paragraph'), $matchesCarrier);
        }
        foreach ( array( array('core/heading'), self::LINK_BEARING_TEXT_BLOCKS ) as $names ) {
            if ( $this->propagateFirstTextLink($blocks, $linkAttrs, $names) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Give the card's destination to the buttons that only followed its link.
     * False, with nothing changed, unless every one of the `$expected` source
     * buttons became a native button.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $linkAttrs
     */
    public function propagateButtonLinks(array &$blocks, array $linkAttrs, int $expected): bool
    {
        if ( 0 === $expected ) {
            return true;
        }
        $linked = $blocks;
        if ( $expected !== $this->linkButtons($linked, $linkAttrs) ) {
            return false;
        }
        $blocks = $linked;
        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $linkAttrs
     */
    private function linkButtons(array &$blocks, array $linkAttrs): int
    {
        $count = 0;
        foreach ( $blocks as &$block ) {
            $attrs = ArrayField::array($block, 'attrs');
            if ( 'core/button' === ($block['blockName'] ?? '') && 'button' === ($attrs['tagName'] ?? '') ) {
                unset($attrs['tagName'], $attrs['type']);
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::STRETCHED_LINK_BUTTON_CLASS);
                $block = $this->blockFactory->rebuild($block, array_merge($attrs, array_filter(array(
                    'url'        => (string) ($linkAttrs['href'] ?? ''),
                    'linkTarget' => (string) ($linkAttrs['target'] ?? ''),
                    'rel'        => (string) ($linkAttrs['rel'] ?? ''),
                ), static fn (string $value): bool => '' !== $value)));
                ++$count;
            } elseif ( is_array($block['innerBlocks'] ?? null) && array() !== $block['innerBlocks'] ) {
                $inner = $this->linkButtons($block['innerBlocks'], $linkAttrs);
                $count += $inner;
                if ( 0 < $inner ) {
                    $block = $this->blockFactory->rebuild($block, ArrayField::array($block, 'attrs'));
                }
            }
        }
        return $count;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $linkAttrs
     * @param list<string> $names
     * @param (\Closure(array<string, mixed>): bool)|null $matchesCarrier
     */
    private function propagateFirstTextLink(array &$blocks, array $linkAttrs, array $names, ?\Closure $matchesCarrier = null): bool
    {
        foreach ( $blocks as &$block ) {
            $name = (string) ($block['blockName'] ?? '');
            if ( in_array($name, self::LINK_SELF_MANAGING_BLOCKS, true) ) {
                continue;
            }
            if ( in_array($name, $names, true)
                && ( null === $matchesCarrier || $matchesCarrier($block) )
                && ! str_contains((string) ($block['attrs']['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS)
                && $this->propagateInlineLink($block, $linkAttrs) ) {
                return true;
            }
            if ( isset($block['innerBlocks']) && $this->propagateFirstTextLink($block['innerBlocks'], $linkAttrs, $names, $matchesCarrier) ) {
                return true;
            }
        }
        return false;
    }

    private function propagateLinkOntoImage(array &$block, array $linkAttrs): bool
    {
        $attrs = ArrayField::array($block, 'attrs');
        if ( '' !== (string) ($attrs['href'] ?? '') ) {
            return false;
        }

        $href = (string) ($linkAttrs['href'] ?? '');
        if ( '' === $href ) {
            return false;
        }

        $imageLink = array_filter(array(
            'href'            => $href,
            'linkDestination' => 'custom',
            'linkTarget'      => (string) ($linkAttrs['target'] ?? ''),
            'rel'             => (string) ($linkAttrs['rel'] ?? ''),
            'linkClass'       => (string) ($linkAttrs['linkClass'] ?? ''),
        ), static fn (string $value): bool => '' !== trim($value));
        // The image becomes the link's whole content, so an unnamed image
        // carries the name the caller resolved for the source link.
        if ( '' === trim((string) ($attrs['alt'] ?? '')) && '' !== trim((string) ($linkAttrs['imageAlt'] ?? '')) ) {
            $imageLink['alt'] = (string) $linkAttrs['imageAlt'];
        }

        // The image had no immediate source link. The synthesized anchor must
        // carry navigation without introducing Core's inline-block line box.
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            self::PROPAGATED_LINK_CARRIER_CLASS
        );
        $block = $this->blockFactory->rebuild($block, array_merge($attrs, $imageLink));
        return true;
    }

    /**
     * Propagate a card-link wrapper's href onto a RichText content block
     * (heading/paragraph/list-item) by wrapping its text content in an inline
     * `<a>`. Content that is empty or already carries a link is left untouched.
     *
     * @param array<string, mixed> $block
     * @param array<string, string> $linkAttrs
     */
    private function propagateInlineLink(array &$block, array $linkAttrs): bool
    {
        $attrs = ArrayField::array($block, 'attrs');
        $content = (string) ($attrs['content'] ?? '');
        if ( '' === trim($content) ) {
            return false;
        }

        $href = (string) ($linkAttrs['href'] ?? '');
        if ( '' === $href ) {
            return false;
        }

        if ( preg_match('/<a\b/i', $content) ) {
            return false;
        }

        $wrapped = $this->wrapInlineLink($content, $linkAttrs);
        if ( $wrapped === $content ) {
            return false;
        }

        $replacementAttrs = array_merge($attrs, array( 'content' => $wrapped ));
        if ( 'true' === ($linkAttrs['stretched'] ?? '') ) {
            $replacementAttrs['className'] = SourceDom::mergeClassNames((string) ($replacementAttrs['className'] ?? ''), self::STRETCHED_LINK_CARRIER_CLASS);
        }
        if ( 'core/heading' === ($block['blockName'] ?? '') && isset($linkAttrs['nativeLinkColor'])
            && ! isset($replacementAttrs['style']['elements']['link']['color']['text']) ) {
            // Keep the original heading paint, but let the heading's own
            // WordPress link-colour control manage that inheritance.
            $replacementAttrs['style']['elements']['link']['color']['text'] = $linkAttrs['nativeLinkColor'];
        }
        foreach ( SourceBlockAttributeProjector::PROPAGATED_LINK_INHERITED_PROPERTY_CLASSES as $property => $carrierClass ) {
            if ( 'inherit' === (string) ($linkAttrs[$property] ?? '') ) {
                $replacementAttrs['className'] = SourceDom::mergeClassNames(
                    (string) ($replacementAttrs['className'] ?? ''),
                    $carrierClass
                );
            }
        }
        if ( 'none' === (string) ($linkAttrs['textDecoration'] ?? '') ) {
            $replacementAttrs['className'] = SourceDom::mergeClassNames(
                (string) ($replacementAttrs['className'] ?? ''),
                SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS
            );
            $style = ArrayField::array($replacementAttrs, 'style');
            $typography = ArrayField::array($style, 'typography');
            $typography['textDecoration'] = 'none';
            $style['typography'] = $typography;
            $replacementAttrs['style'] = $style;
        }

        // The injected anchor wraps every child of the source element. When
        // those children include elements (an icon beside a label), it must
        // not become the element's only layout child, or a flex/grid source
        // row collapses into the anchor's inline flow. Plain text is unaffected.
        if ( str_contains($content, '<') ) {
            $replacementAttrs['className'] = SourceDom::mergeClassNames(
                (string) ($replacementAttrs['className'] ?? ''),
                self::PROPAGATED_LINK_CARRIER_CLASS
            );
        }
        $block = $this->blockFactory->rebuild($block, $replacementAttrs);
        return true;
    }

    /**
     * Wrap a RichText content string in an inline `<a>` carrying the propagated
     * href/target/rel.
     *
     * @param array<string, string> $linkAttrs
     */
    private function wrapInlineLink(string $content, array $linkAttrs): string
    {
        $href = (string) ($linkAttrs['href'] ?? '');
        if ( '' === $href || '' === trim($content) ) {
            return $content;
        }

        $attributes = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        if ( '' !== trim((string) ($linkAttrs['target'] ?? '')) ) {
            $attributes .= ' target="' . htmlspecialchars($linkAttrs['target'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        if ( '' !== trim((string) ($linkAttrs['rel'] ?? '')) ) {
            $attributes .= ' rel="' . htmlspecialchars($linkAttrs['rel'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        if ( isset($linkAttrs['download']) ) {
            $attributes .= '' === $linkAttrs['download'] ? ' download' : ' download="' . htmlspecialchars($linkAttrs['download'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return '<a' . $attributes . '>' . $content . '</a>';
    }

}
