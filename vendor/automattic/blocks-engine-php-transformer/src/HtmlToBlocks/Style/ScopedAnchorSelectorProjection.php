<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** Keep authored identity selectors live across source document ID disambiguation. */
final class ScopedAnchorSelectorProjection
{
    /** On a projected captured dialog: attributes its opened state changed, null when removed. */
    public const OPENED_ATTRIBUTES = 'data-blocks-engine-opened-attributes';

    /**
     * @param array<string,true> $released Ids the output left to a runtime block ({@see AuthorSelectorProjectionState::releaseId()}).
     * @return array<string,true>
     */
    public static function identities(AuthorStyleAnalysis $source, array $released = array()): array
    {
        /** @var \WeakMap<AuthorStyleAnalysis, array{released: array<string,true>, ids: array<string,true>}>|null $read */
        static $read = null;
        // Every stylesheet of a page asks about the same source document.
        $read ??= new \WeakMap();
        if (!isset($read[$source]) || $read[$source]['released'] !== $released) {
            $read[$source] = array('released' => $released, 'ids' => self::readIdentities($source, $released));
        }
        return $read[$source]['ids'];
    }

    /**
     * @param array<string,true> $released
     * @return array<string,true>
     */
    private static function readIdentities(AuthorStyleAnalysis $source, array $released): array
    {
        $ids = $released;
        foreach ($source->sourceElementIds() as $id) {
            $id = (string) $id;
            if ('' === SourceDom::safeAnchor($id)) continue;
            // A projected captured dialog copies an element whose id stays on
            // that hidden copy; the dialog carries the id as its anchor class.
            if (array() !== $source->sourceElementsByClass(EngineMarker::editorAnchorClass($id))) { $ids[$id] = true; continue; }
            $elements = $source->sourceElementsById($id);
            // A capture may already have renamed a variant's copy to the
            // variant suffix (`#x--data-blocks-engine-capture-mobile`) and
            // aliased its rules as `:is(#x,#x--…)`. Both names stay one scoped
            // identity; counting each as unique would replay every such rule.
            foreach ($elements as $element) {
                $suffix = SourceDom::documentVariantIdSuffix($element);
                $base = '' !== $suffix && str_ends_with($id, $suffix) ? substr($id, 0, -strlen($suffix)) : '';
                if ('' !== $base && array() !== $source->sourceElementsById($base)) { $ids[$id] = $ids[$base] = true; continue 2; }
            }
            if (count($elements) < 2) continue;
            foreach ($elements as $element) {
                $root = SourceDom::documentVariantRoot($element);
                if ($root && $root->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && '' !== SourceDom::documentVariantIdSuffix($element)) { $ids[$id] = true; break; }
            }
        }
        return $ids;
    }

    /**
     * Condition that keeps an id binding off the dialog standing in for the
     * match. The binding replaces the selector's own conditions, so a rule
     * about the closed panel (`[data-closed]`, `:not(.open)`) would otherwise
     * apply to its open copy through the shared anchor class. Empty when the
     * open copy still meets those conditions.
     *
     * @param array<string, mixed> $parsed
     */
    public static function openedStandInGuard(DOMElement $match, array $parsed, AuthorStyleAnalysis $source): string
    {
        $standIns = array_filter(
            $source->sourceElementsByClass(EngineMarker::editorAnchorClass(trim($match->getAttribute('id')))),
            static fn (DOMElement $element): bool => 'true' === $element->getAttribute('data-blocks-engine-captured-dialog') && ! $element->isSameNode($match)
        );
        if (array() === $standIns) return '';
        // Only the subject's own state: its place and tag differ by design.
        $subject = array_replace(CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array()), array('type' => null, 'nth_child' => null, 'first_child' => false, 'last_child' => false, 'root' => false));
        $state = array_replace($parsed, array('compounds' => array($subject), 'combinators' => array()));
        $closed = $match->cloneNode(false);
        if (! $closed instanceof DOMElement || ! CssSelectorMatcher::matches($closed, $state)['matches']) return '';
        foreach ($standIns as $standIn) {
            $opened = $match->cloneNode(false);
            if (! $opened instanceof DOMElement) return '';
            $opened->setAttribute('class', $standIn->getAttribute('class'));
            foreach (json_decode($standIn->getAttribute(self::OPENED_ATTRIBUTES), true) ?: array() as $name => $value) {
                null === $value ? $opened->removeAttribute($name) : $opened->setAttribute($name, (string) $value);
            }
            if (CssSelectorMatcher::matches($opened, $state)['matches']) return '';
        }
        return ':not([data-blocks-engine-triggers])';
    }

    /** Alternatives retain authored specificity and the original, unrenamed hook. */
    public static function selector(string $selector, array $ids): string
    {
        // An id anywhere in a compound (`div#id`), but not an escaped `#` or one inside an attribute value.
        $selector = preg_replace_callback('/\[(?:[^\]"\']++|"[^"]*+"|\'[^\']*+\')*+\](*SKIP)(*FAIL)|(?<!\\\\)#([A-Za-z][A-Za-z0-9_-]*+)/', static function (array $match) use ($ids): string {
            return isset($ids[$match[1]]) ? ':is(#' . $match[1] . ',.' . EngineMarker::editorAnchorClass($match[1]) . ')' : $match[0];
        }, $selector) ?? $selector;
        return preg_replace_callback('/\[\s*id\s*=\s*(?:"([A-Za-z][A-Za-z0-9_-]*)"|\'([A-Za-z][A-Za-z0-9_-]*)\'|([A-Za-z][A-Za-z0-9_-]*))\s*\]/i', static function (array $match) use ($ids): string {
            $id = ($match[1] ?? '') ?: (($match[2] ?? '') ?: ($match[3] ?? ''));
            return isset($ids[$id]) ? ':is(' . $match[0] . ',.' . EngineMarker::editorAnchorClass($id) . ')' : $match[0];
        }, $selector) ?? $selector;
    }
}
