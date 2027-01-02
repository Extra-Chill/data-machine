<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/**
 * Shows and focuses a text field that rests clipped in the page: a press gives
 * the elements around its button their observed open classes, until focus or a
 * press goes elsewhere. Front end only: the editor paints the resting state.
 */
final class FieldRevealRuntime
{
    public static function script(): string
    {
        return str_replace(array('__TRIGGER__', '__REVEAL__'), array(CaptureEvidence::FIELD_REVEAL_TRIGGER, CaptureEvidence::FIELD_REVEAL), <<<'JS'
function replayFieldReveals() {
    for (const root of document.querySelectorAll('[__TRIGGER__]')) {
        const button = root.matches('button,a') ? root : root.querySelector('button,a');
        const rows = [];
        for (let node = root.parentElement; node; node = node.parentElement) {
            if (!node.hasAttribute('__REVEAL__')) continue;
            try {
                const { add, remove } = JSON.parse(node.getAttribute('__REVEAL__'));
                if (Array.isArray(add) && Array.isArray(remove)) rows.push({ node, add, remove });
            } catch (_) { /* Unreadable evidence replays nothing. */ }
        }
        const scope = rows[0]?.node;
        const field = scope?.querySelector('input[type="search"],input[type="text"],input:not([type]),textarea');
        if (!button || !field) continue;
        let open = false;
        const set = next => {
            if (open === next) return;
            open = next;
            for (const { node, add, remove } of rows) {
                node.classList.remove(...(open ? remove : add));
                node.classList.add(...(open ? add : remove));
            }
        };
        button.addEventListener('click', event => {
            event.preventDefault();
            set(true);
            field.focus();
        });
        scope.addEventListener('focusout', event => { if (event.relatedTarget && !scope.contains(event.relatedTarget)) set(false); });
        document.addEventListener('pointerdown', event => { if (!scope.contains(event.target)) set(false); });
    }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', replayFieldReveals, { once: true });
else replayFieldReveals();
JS);
    }

    public static function bootstrap(): string
    {
        return "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-field-reveals', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-field-reveals' ); wp_add_inline_script( 'blocks-engine-field-reveals', " . var_export(self::script(), true) . " ); } );";
    }

    /** @return list<string> Classes the replay writes on this element. */
    public static function writtenClasses(\DOMElement $element): array
    {
        $change = json_decode($element->getAttribute(CaptureEvidence::FIELD_REVEAL), true);
        if (! is_array($change)) return array();
        return array_values(array_filter(array_merge((array) ($change['add'] ?? array()), (array) ($change['remove'] ?? array())), 'is_string'));
    }
}
