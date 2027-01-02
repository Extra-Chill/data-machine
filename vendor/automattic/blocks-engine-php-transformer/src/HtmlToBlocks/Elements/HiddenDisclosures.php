<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use SplObjectStorage;

/**
 * Keeps content reachable that a button shows by taking `hidden` off it.
 *
 * The script behind the button is not imported. A question directly followed by
 * its answer becomes a details or accordion block, but only when the two have a
 * wrapper of their own, so they get one here. A card with an unwired dialog
 * trigger can keep its description in a native dialog. Otherwise, content that
 * no block opens is shown instead.
 */
final class HiddenDisclosures
{
    private const HEADINGS = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );

    /** Roles whose hidden state a block or the capture's own runtime keeps. */
    private const OWNED_ROLES = array( 'alertdialog', 'dialog', 'listbox', 'menu', 'navigation', 'tabpanel', 'tooltip' );

    /** @var SplObjectStorage<DOMElement, true> The inferred panels in the source DOM, before wrapping. */
    private SplObjectStorage $inferred;

    public function __construct(
        private readonly SourceStyleResolutionState $styles,
        private readonly AuthorSelectorProjectionState $projections,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
        $this->inferred = new SplObjectStorage();
    }

    /** Give each button and the hidden part right after it a wrapper. Whether any pair got one. */
    public function wrapPairs(DOMElement $body): bool
    {
        $pairs = array();
        foreach ( $body->getElementsByTagName('button') as $button ) {
            $header = self::header($button);
            $inferred = null;
            if ( self::canInferPanel($button) ) {
                $panel = self::inferPanel($header, $button, $body);
                if ( $panel instanceof DOMElement && self::isRevealable($panel) && ! self::hasNamedToggle($panel)
                    && ! in_array(strtolower($panel->tagName), array( 'script', 'template' ), true)
                    && ! in_array(SourceDom::role($panel), array( 'alert', 'status' ), true) ) {
                    if ( $this->lowerDialog($button, $panel) ) {
                        continue;
                    }
                    $this->inferred[$panel] = true;
                    $inferred = $panel;
                }
            }
            $panel = $header->nextElementSibling;
            if ( $panel instanceof DOMElement && ( self::opens($button, $panel)
                || ( $panel === $inferred && ! $button->hasAttribute('aria-haspopup') ) ) && $this->opensByButton($panel)
                && '' !== trim($button->textContent ?? '') && self::needsWrapper($header->parentNode) && $this->stacks($header) ) {
                $pairs[] = array( $header, $panel );
            }
        }
        if ( array() === $pairs ) {
            return false;
        }

        $paths = array();
        foreach ( $body->ownerDocument->getElementsByTagName('*') as $element ) {
            $paths[] = array( $element, $element->getNodePath() ?? '' );
        }
        foreach ( $pairs as [$header, $panel] ) {
            $next = $panel->nextElementSibling;
            $rules = $this->rules($header, $panel, $next);
            $wrapper = $body->ownerDocument->createElement('div');
            $header->before($wrapper);
            $wrapper->append($header, $panel);
            $this->styles->invalidateSelectorMatches();
            // `main > h2` and `h2:first-of-type` read the place the pair had.
            if ( $rules !== $this->rules($header, $panel, $next) ) {
                $wrapper->before($header, $panel);
                $wrapper->remove();
                $this->styles->invalidateSelectorMatches();
            }
        }
        $moves = array();
        foreach ( $paths as [$element, $path] ) {
            $moves[$path] = $element->getNodePath();
        }
        $this->projections->moveSourcePaths($moves);

        return true;
    }

    /** Keep a dialog's directly adjacent content out of the resting layout. */
    private function lowerDialog(DOMElement $button, DOMElement $panel): bool
    {
        if ( 'dialog' !== strtolower(SourceDom::attr($button, 'aria-haspopup'))
            || 'article' !== strtolower($button->parentNode->nodeName)
            || $button->nextElementSibling !== $panel || 'p' !== strtolower($panel->tagName)
            || $panel->hasAttribute('id') || 'until-found' === strtolower(SourceDom::attr($panel, 'hidden'))
            || '' === trim($panel->textContent ?? '') || '' === trim($button->textContent ?? '')
            || $button->hasAttribute('commandfor') || $button->hasAttribute('popovertarget')
            || $this->runtimeIslands->isRuntimeDomTarget($button) || $this->runtimeIslands->isRuntimeDomTarget($panel) ) {
            return false;
        }

        $document = $button->ownerDocument;
        $triggerId = SourceDom::attr($button, 'id');
        $suffix = 0;
        if ( '' === $triggerId ) {
            do {
                $triggerId = 'blocks-engine-disclosure-trigger-' . ++$suffix;
            } while ( null !== $document->getElementById($triggerId) );
        }
        do {
            $dialogId = 'blocks-engine-disclosure-dialog-' . ++$suffix;
        } while ( null !== $document->getElementById($dialogId) );

        $dialog = $document->createElement('dialog');
        $dialog->setAttribute('id', $dialogId);
        $dialog->setAttribute('data-blocks-engine-captured-dialog', 'true');
        $dialog->setAttribute('data-blocks-engine-native-dialog', 'true');
        $dialog->setAttribute('data-blocks-engine-triggers', $triggerId);
        $dialog->setAttribute('data-blocks-engine-add-close', 'true');
        $dialog->setAttribute('aria-label', trim(SourceDom::attr($button, 'aria-label')) ?: trim($button->textContent));
        $button->setAttribute('id', $triggerId);
        $button->setAttribute('aria-controls', $dialogId);
        $button->setAttribute('type', 'button');
        $panel->removeAttribute('hidden');
        $panel->replaceWith($dialog);
        $dialog->append($panel);
        $this->styles->invalidateSelectorMatches();

        return true;
    }

    /** Whether the element is hidden until a button takes `hidden` off it. */
    public function opensByButton(DOMElement $panel): bool
    {
        return $panel->hasAttribute('hidden') && ( isset($this->inferred[$panel])
            || ( $panel->hasAttribute('id') && self::isRevealable($panel) && self::hasNamedToggle($panel) ) );
    }

    private static function isRevealable(DOMElement $panel): bool
    {
        if ( in_array(strtolower($panel->tagName), array( 'dialog', 'nav' ), true) || in_array(SourceDom::role($panel), self::OWNED_ROLES, true)
            || $panel->hasAttribute('popover') || 0 < $panel->getElementsByTagName('nav')->length || self::isCaptured($panel) ) {
            return false;
        }
        for ( $node = $panel->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            // A menu opens with the imported menu, and a form's script shows its steps.
            if ( in_array(strtolower($node->tagName), array( 'dialog', 'form', 'header', 'nav' ), true) || in_array(SourceDom::role($node), array( 'banner', 'navigation' ), true) ) {
                return false;
            }
        }
        return true;
    }

    private static function hasNamedToggle(DOMElement $panel): bool
    {
        if ( ! $panel->hasAttribute('id') ) {
            return false;
        }
        foreach ( $panel->ownerDocument?->getElementsByTagName('button') ?? array() as $button ) {
            if ( self::opens($button, $panel) ) {
                return true;
            }
        }

        return false;
    }

    private static function header(DOMElement $button): DOMElement
    {
        $parent = $button->parentNode;
        return $parent instanceof DOMElement && in_array(strtolower($parent->tagName), self::HEADINGS, true)
            && trim($parent->textContent ?? '') === trim($button->textContent ?? '') ? $parent : $button;
    }

    private static function canInferPanel(DOMElement $button): bool
    {
        return ! $button->hasAttribute('aria-controls') && ! $button->hasAttribute('role')
            && ! $button->hasAttribute('hidden') && ! self::isCaptured($button)
            && ( $button->hasAttribute('aria-haspopup')
                ? 'dialog' === strtolower(SourceDom::attr($button, 'aria-haspopup'))
                : $button->hasAttribute('aria-expanded') );
    }

    private static function inferPanel(DOMElement $header, DOMElement $button, DOMElement $body): ?DOMElement
    {
        $next = $header->nextElementSibling;
        if ( $next instanceof DOMElement && $next->hasAttribute('hidden') ) {
            return $next;
        }
        // Look for the first enclosing box with a hidden part, without
        // reaching out of a card, section or main to pick up unrelated content.
        for ( $box = $header->parentNode; $box instanceof DOMElement && $box !== $body; $box = $box->parentNode ) {
            foreach ( $box->getElementsByTagName('button') as $other ) {
                if ( $other !== $button && self::canInferPanel($other) ) {
                    return null;
                }
            }
            $panel = null;
            foreach ( $box->getElementsByTagName('*') as $candidate ) {
                if ( ! $candidate->hasAttribute('hidden') ) {
                    continue;
                }
                if ( null !== $panel || SourceDom::elementContains($candidate, $button) ) {
                    return null;
                }
                $panel = $candidate;
            }
            if ( null !== $panel || in_array(strtolower($box->tagName), array( 'article', 'section', 'main' ), true) ) {
                return $panel;
            }
        }

        return null;
    }

    private static function opens(DOMElement $button, DOMElement $panel): bool
    {
        return in_array(SourceDom::attr($panel, 'id'), SourceDom::tokens(SourceDom::attr($button, 'aria-controls')), true)
            && $button->hasAttribute('aria-expanded') && ! $button->hasAttribute('aria-haspopup')
            && ! $button->hasAttribute('role') && ! self::isCaptured($button);
    }

    /** The capture recorded what this element does, so its own runtime opens it. */
    private static function isCaptured(DOMElement $element): bool
    {
        foreach ( $element->attributes as $attribute ) {
            if ( str_starts_with($attribute->nodeName, CaptureEvidence::ATTRIBUTE_PREFIX) ) {
                return true;
            }
        }

        return false;
    }

    /** Details takes the only toggle of an article, div or section, whatever stands beside it. */
    private static function needsWrapper(DOMElement $parent): bool
    {
        if ( 'main' === strtolower($parent->tagName) ) {
            return true;
        }
        $toggles = 0;
        foreach ( $parent->getElementsByTagName('button') as $button ) {
            $toggles += $button->hasAttribute('aria-expanded') ? 1 : 0;
        }

        return 1 < $toggles && 2 < $parent->childElementCount;
    }

    /** Whether the parent stacks its children, so that a wrapper around two of them moves nothing. */
    private function stacks(DOMElement $header): bool
    {
        if ( ! in_array(strtolower($header->parentNode->nodeName), array( 'article', 'div', 'main', 'section' ), true) ) {
            return false;
        }
        foreach ( $this->styles->matchingRules($header->parentNode, 'static-conditional') as $rule ) {
            if ( ! in_array(strtolower(trim((string) ($rule['declarations']['display'] ?? 'block'))), array( 'block', 'flow-root' ), true)
                || isset($rule['declarations']['columns']) || isset($rule['declarations']['column-count']) ) {
                return false;
            }
        }

        return ! str_contains(SourceDom::attr($header->parentNode, 'style'), 'display');
    }

    /** @return list<list<string>> The selectors that match each element of the pair, and the element after it. */
    private function rules(DOMElement $header, DOMElement $panel, ?DOMElement $next): array
    {
        $selectors = array();
        foreach ( array( $header, ...$header->getElementsByTagName('*'), $panel, ...$panel->getElementsByTagName('*'), ...array_filter(array( $next )) ) as $element ) {
            $selectors[] = array_map(static fn (array $rule): string => (string) ($rule['selector'] ?? ''), $this->styles->matchingRules($element, 'static-conditional'));
        }

        return $selectors;
    }
}
