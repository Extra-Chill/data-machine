<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use DOMElement;

/** Source selector identity and the passive attributes an owned DOM host may carry. */
final class SourceAttribute
{
    public const SELECTOR_NAMES = array('class', 'id', 'dir', 'lang', 'hidden');
    public const SELECTOR_PATTERN = '^(?:data|aria)-[a-z0-9_-]+$';
    public const STATIC_NAMES = array('role', 'title', 'tabindex');
    public const DECLARED_EVENTS = array('data-action', 'data-on', 'data-event', 'jsaction');

    public static function isSelectorAttribute(string $name): bool
    {
        return ! \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isEvidenceAttribute($name)
            && (in_array($name, self::SELECTOR_NAMES, true)
            || 1 === preg_match('/' . self::SELECTOR_PATTERN . '/', $name));
    }

    /** Hooks transferred when a semantic wrapper folds onto a Group root.
     * Builder-only data attributes are not part of the rendered runtime contract.
     */
    public static function isFoldRuntimeAttribute(string $name, ?array $interactionAttributes): bool
    {
        return 'tabindex' === $name
            || (null === $interactionAttributes ? str_starts_with($name, 'data-interact-') : isset($interactionAttributes[$name]))
            || (str_starts_with($name, 'data-blocks-engine-')
                && \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::NODE_ATTRIBUTE !== $name);
    }

    /** @return array<string, string>|null Null means the host signal is absent. */
    public static function interactionAttributes(DOMElement $host): ?array
    {
        if (!$host->hasAttribute(CaptureEvidence::INTERACTION_HOST)) return null;
        $attributes = array();
        foreach (preg_split('/[\t\n\f\r ]+/', $host->getAttribute(CaptureEvidence::INTERACTION_HOST), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $name) {
            if (!preg_match('/^data-[a-z0-9_.:-]+$/D', $name) || str_starts_with($name, 'data-wp-')
                || str_starts_with($name, 'data-blocks-engine-') || self::isDeclaredEventAttribute($name)
                || !$host->hasAttribute($name)) continue;
            $attributes[$name] = $host->getAttribute($name);
        }
        return $attributes;
    }

    public static function isDeclaredEventAttribute(string $name): bool
    {
        return in_array(strtolower($name), self::DECLARED_EVENTS, true);
    }

    /** Whether an attribute value declares user interaction, not just a library event. */
    public static function hasDeclaredEvent(string $name, string $value): bool
    {
        if (!self::isDeclaredEventAttribute($name) || '' === trim($value)) {
            return false;
        }
        if ('jsaction' !== strtolower($name)) {
            return true;
        }

        // JSAction grammar: [eventType:]handler; an omitted type means click.
        // Keep custom events (often obfuscated library names) out of interaction evidence.
        $interactionEvents = array(
            'click', 'dblclick', 'auxclick', 'contextmenu',
            'mousedown', 'mouseup', 'mousemove', 'mouseover', 'mouseout', 'mouseenter', 'mouseleave',
            'pointerdown', 'pointerup', 'pointermove', 'pointerover', 'pointerout', 'pointerenter', 'pointerleave',
            'pointercancel', 'gotpointercapture', 'lostpointercapture',
            'keydown', 'keyup', 'keypress',
            'input', 'beforeinput', 'change', 'submit', 'reset', 'invalid',
            'focus', 'blur', 'focusin', 'focusout',
            'touchstart', 'touchend', 'touchmove', 'touchcancel',
            'wheel', 'scroll', 'scrollend',
            'drag', 'dragstart', 'dragend', 'dragenter', 'dragleave', 'dragover', 'drop',
            'copy', 'cut', 'paste', 'select', 'selectstart', 'selectionchange',
            'compositionstart', 'compositionupdate', 'compositionend',
        );
        foreach (explode(';', $value) as $entry) {
            $parts = explode(':', trim($entry), 2);
            $type = count($parts) === 1 ? 'click' : trim($parts[0]);
            $handler = trim($parts[count($parts) - 1]);
            if ('' !== $handler && in_array($type, $interactionEvents, true)) {
                return true;
            }
        }
        return false;
    }

    /** One policy is consumed by PHP projection and generated editor/save code. */
    public static function staticPolicy(): array
    {
        return array(
            'names' => array_merge(self::SELECTOR_NAMES, self::STATIC_NAMES),
            'pattern' => self::SELECTOR_PATTERN,
            'excludedNames' => self::DECLARED_EVENTS,
            'excludedPrefix' => 'data-wp-',
        );
    }

    /** @param array<string, mixed> $attributes @param list<string> $ownedNames @return array<string, string> */
    public static function staticAttributes(array $attributes, array $ownedNames = array()): array
    {
        $safe = array();
        $policy = self::staticPolicy();
        foreach ($attributes as $name => $value) {
            if (!is_string($name) || !is_string($value) || \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isEvidenceAttribute($name) || in_array($name, $ownedNames, true)
                || in_array($name, $policy['excludedNames'], true) || str_starts_with($name, $policy['excludedPrefix'])) {
                continue;
            }
            if (in_array($name, $policy['names'], true) || 1 === preg_match('/' . $policy['pattern'] . '/', $name)) {
                $safe[$name] = $value;
            }
        }
        ksort($safe);
        return $safe;
    }
}
