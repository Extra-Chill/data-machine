<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Preserves one controls-only subtree as a provider binding slot. */
final class FormCompositionPlanner
{
    /**
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly PatternTreeConverter $tree,
        private readonly ElementPresentationResolver $presentation,
        private readonly SourceBlockCreator $createBlock
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array{block: array<string, mixed>, slot: array<string, mixed>}|null
     */
    public function compose(DOMElement $form, array &$fallbacks): ?array
    {
        $slot = $this->controlSlotElement($form) ?? ( $this->isListingForm($form) ? $form : null );
        if ( null === $slot ) {
            return null;
        }

        $path = $slot->getNodePath();
        $provenance = $this->session->transformationProvenanceState();
        $token = $provenance->reserveFormControlSlot($path);
        try {
            $children = $this->tree->children($form, $fallbacks, true);
        } finally {
            $provenance->releaseFormControlSlot($path);
        }
        $block = $this->createBlock->createBlock('core/group', $this->presentation->presentationAttributes($form), $children, $form);
        $slotBlock = $slot->isSameNode($form) ? $block : $this->blockForBindingToken($children, $token);
        if ( array() === $children || null === $slotBlock ) {
            return null;
        }

        return array(
            'block' => $block,
            'slot'  => $slotBlock,
        );
    }

    /**
     * A form around a product listing scatters its controls: filter choices
     * beside the cards, a quantity in each card. No subtree holds just the
     * controls, yet preserving the form as raw HTML would take the products
     * with it. A field of the form's own keeps the form with its provider.
     */
    private function isListingForm(DOMElement $form): bool
    {
        $commerce = new CommerceStructureRecognizer();
        $cards = array();
        foreach ( SourceDom::subtreeElements($form) as $element ) {
            if ( $element->isSameNode($form) || ! $commerce->isProductGridContainer($element) ) {
                continue;
            }
            foreach ( $element->childNodes as $child ) {
                if ( $child instanceof DOMElement && null !== $commerce->productCardData($child) ) {
                    $cards[] = $child;
                }
            }
        }
        if ( array() === $cards ) {
            return false;
        }
        foreach ( FormControlClassifier::controlElements($form) as $control ) {
            if ( ! FormControlClassifier::isDataEntryControl($control)
                || 'select' === strtolower($control->tagName)
                || in_array(FormControlClassifier::controlType($control), array( 'checkbox', 'radio' ), true)
                || array_filter($cards, fn (DOMElement $card): bool => $this->elementContains($card, $control))
            ) {
                continue;
            }
            return false;
        }

        return true;
    }

    /** @param array<int, array<string, mixed>> $blocks @return array<string, mixed>|null */
    private function blockForBindingToken(array $blocks, string $token): ?array
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }
            if ( $token === ($block['_binding_token'] ?? null) ) {
                return $block;
            }
            $nested = $this->blockForBindingToken(ArrayField::array($block, 'innerBlocks'), $token);
            if ( null !== $nested ) {
                return $nested;
            }
        }

        return null;
    }

    private function controlSlotElement(DOMElement $form): ?DOMElement
    {
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && 'true' === strtolower($element->getAttribute('data-blocks-engine-choice-group')) ) {
                return $element;
            }
        }
        $controls = array_values(array_filter(
            FormControlClassifier::controlElements($form),
            static fn (DOMElement $control): bool => 'hidden' !== FormControlClassifier::controlType($control)
        ));
        if ( array() === $controls ) {
            return null;
        }

        // A controls row with a preceding caption needs the whole form tree:
        // substituting just the row would repeat the caption and outer spacing.
        foreach ( $form->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'label' === strtolower($child->tagName) ) {
                return null;
            }
        }
        $formPath = $form->getNodePath();
        $slot = null;
        for ( $candidate = $controls[0]->parentNode; $candidate instanceof DOMElement && $candidate->getNodePath() !== $formPath; $candidate = $candidate->parentNode ) {
            if ( array_filter($controls, fn (DOMElement $control): bool => ! $this->elementContains($candidate, $control)) ) {
                continue;
            }
            foreach ( $candidate->childNodes as $child ) {
                if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                    continue 2;
                }
                if ( ! $child instanceof DOMElement ) {
                    continue;
                }
                if ( ! array_filter($controls, fn (DOMElement $control): bool => $this->elementContains($child, $control)) ) {
                    continue 2;
                }
            }
            $slot = $candidate;
        }

        // An unassociated caption outside the controls subtree is form-owned
        // context. Keep it in the same provider replacement boundary; otherwise
        // both the page and the provider's readable form render that caption.
        if ( null !== $slot ) {
            foreach ( $form->getElementsByTagName('label') as $label ) {
                if ( '' === SourceDom::attr($label, 'for') && ! $this->elementContains($slot, $label) ) {
                    // Replace the whole composed form without switching to the
                    // degraded readable layout: its source spacing still matters.
                    return $form;
                }
            }
        }

        return $slot;
    }

    /** Node paths compare across the source and projected-clone documents. */
    private function elementContains(DOMElement $ancestor, DOMElement $element): bool
    {
        $ancestorPath = $ancestor->getNodePath();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->getNodePath() === $ancestorPath ) {
                return true;
            }
        }

        return false;
    }
}
