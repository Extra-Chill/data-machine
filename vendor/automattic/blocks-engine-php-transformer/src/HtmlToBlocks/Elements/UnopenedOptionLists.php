<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Closure;
use DOMElement;
use DOMXPath;
use SplObjectStorage;

/**
 * Keeps an option of a captured list as its text where the list can never open.
 *
 * The capture records a dropdown's popup hidden beside its trigger. A select or
 * a phone field reads each option's text, value and state from it. The option's
 * icons and text boxes are drawn only when a script shows the popup, so on a
 * page without scripts nothing shows them. A country list holds thousands of
 * them, and every later stage would style, prove and serialize each one.
 */
final class UnopenedOptionLists
{
    /** @param Closure(DOMElement, list<string>): bool $authorDeclares Whether author CSS declares one of the properties at rest. */
    public function __construct(private readonly HtmlTransformerSession $session, private readonly Closure $authorDeclares)
    {
    }

    /**
     * The options that hold more than text in lists nothing can open.
     *
     * @return list<DOMElement>
     */
    public function options(DOMElement $body, string $html): array
    {
        if ( ! str_contains($html, CaptureEvidence::LISTBOX_PANEL) || self::runsScriptThatMayOpenLists($html) ) {
            return array();
        }
        $options = array();
        foreach ( (new DOMXPath($body->ownerDocument))->query('.//*[@hidden and @' . CaptureEvidence::LISTBOX_PANEL . ']', $body) ?: array() as $panel ) {
            if ( ! $panel instanceof DOMElement || ! FormControlClassifier::isTriggerOwnedCapturedPanel($panel) || $this->mayDisplay($panel) ) {
                continue;
            }
            foreach ( $panel->getElementsByTagName('*') as $option ) {
                if ( $option instanceof DOMElement && 'option' === SourceDom::role($option) && null !== $option->firstElementChild ) {
                    $options[] = $option;
                }
            }
        }
        return $options;
    }

    /**
     * Everything below the options: elements the page never shows.
     *
     * @param list<DOMElement> $options
     * @return SplObjectStorage<DOMElement, true>
     */
    public static function boxes(array $options): SplObjectStorage
    {
        $boxes = new SplObjectStorage();
        foreach ( $options as $option ) {
            foreach ( SourceDom::descendantElements($option) as $element ) {
                $boxes[$element] = true;
            }
        }
        return $boxes;
    }

    /** @param list<DOMElement> $options */
    public function keepText(array $options): void
    {
        foreach ( $options as $option ) {
            $text = $option->textContent;
            $option->textContent = $text;
            // Boxes that stood apart in the source now read as one text.
            $this->session->transformationEvidenceState()->recordFormControlEcho($text);
        }
    }

    /** An author `display`, at rest or on hover or focus, beats the browser's rule for `hidden`. */
    private function mayDisplay(DOMElement $panel): bool
    {
        if ( '' !== trim($panel->getAttribute('style')) || ($this->authorDeclares)($panel, array( 'display' )) ) {
            return true;
        }
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($panel, 'state-families') as $rule ) {
            if ( isset($rule['declarations']['display']) ) {
                return true;
            }
        }
        return false;
    }

    /** Any script but the capture's own that pick a device document or replay evidence, which open no list. */
    private static function runsScriptThatMayOpenLists(string $html): bool
    {
        foreach ( HtmlTagScanner::scan($html, 'script') as $script ) {
            $attributes = HtmlTagScanner::attributes($script['tag']);
            $type = strtolower(trim((string) ($attributes['type'] ?? '')));
            if ( ! isset($attributes[CaptureEvidence::DEVICE_SELECTION]) && ! isset($attributes[CaptureEvidence::DEVICE_BODY])
                && ! CaptureReplayScripts::isReplayScript($script['tag']) && ! str_ends_with($type, 'json') ) {
                return true;
            }
        }
        return false;
    }
}
