<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;

/**
 * Presses of a captured button change the class tokens of a panel that stays in
 * place, or of the element around both and so open a concealed panel. The button's block carries the change on its root; the state lives on
 * the native control. Front end only: the editor paints the resting state and
 * lists every item as a block of its own.
 */
final class PanelClassToggleRuntime
{
    public static function script(): string
    {
        return str_replace('__TOGGLE__', CapturedPanelClassProjector::ATTRIBUTE, <<<'JS'
// A repeated listing gives every panel the same id: the button's own is the nearest.
function toggledPanel(root, id) {
    if (typeof id !== 'string' || id === '') return null;
    for (let near = root.parentElement; near; near = near.parentElement) {
        const panels = near.querySelectorAll('#' + CSS.escape(id));
        if (panels.length) return panels.length === 1 ? panels[0] : null;
    }
    return null;
}

function replayPanelClassToggles() {
    for (const root of document.querySelectorAll('[__TOGGLE__]')) {
        let toggle;
        try { toggle = JSON.parse(root.getAttribute('__TOGGLE__')); } catch (_) { continue; }
        const button = root.matches('button') ? root : root.querySelector('button');
        const panel = toggle && toggledPanel(root, toggle.panel);
        if (!button || !panel || !Array.isArray(toggle.closed) || !Array.isArray(toggle.open)) continue;
        const display = typeof toggle.display === 'string' ? toggle.display : '';
        let target = panel;
        while (display && target && !target.contains(button)) target = target.parentElement;
        if (!target) continue;
        let open = toggle.open.every(name => target.classList.contains(name)) && !toggle.closed.some(name => target.classList.contains(name));
        // Only the observed label is swapped, so a label edited since stays as written.
        const text = value => value.replace(/\s+/g, ' ').trim();
        const labels = Array.isArray(toggle.labels) ? toggle.labels : [];
        const walker = document.createTreeWalker(button, NodeFilter.SHOW_TEXT);
        let label = null;
        while (labels.length === 2 && !label && walker.nextNode()) if (text(walker.currentNode.nodeValue) === labels[open ? 1 : 0]) label = walker.currentNode;
        button.setAttribute('aria-controls', toggle.panel);
        button.setAttribute('aria-expanded', String(open));
        // A layer that comes over the whole window with the panel takes the
        // presses meant for the page behind it, and closes the panel.
        const layers = display ? [...target.querySelectorAll('.blocks-engine-empty-visual-group')].filter(layer => !panel.contains(layer) && !button.contains(layer)) : [];
        const covers = layer => {
            const box = layer.getBoundingClientRect();
            return getComputedStyle(layer).position === 'fixed' && box.x <= 0 && box.y <= 0 && box.right >= document.documentElement.clientWidth && box.bottom >= document.documentElement.clientHeight;
        };
        for (const layer of layers) layer.addEventListener('click', event => { if (open && event.target === layer) button.click(); });
        button.addEventListener('click', () => {
            open = !open;
            target.classList.remove(...(open ? toggle.closed : toggle.open));
            target.classList.add(...(open ? toggle.open : toggle.closed));
            if (display && open) panel.style.setProperty('display', display, 'important');
            else if (display) panel.style.removeProperty('display');
            for (const layer of layers) {
                if (open && covers(layer)) layer.style.setProperty('pointer-events', 'auto', 'important');
                else layer.style.removeProperty('pointer-events');
            }
            button.setAttribute('aria-expanded', String(open));
            if (label) label.nodeValue = labels[open ? 1 : 0];
        });
    }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', replayPanelClassToggles, { once: true });
else replayPanelClassToggles();
JS);
    }

    public static function bootstrap(): string
    {
        return "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-panel-class-toggles', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-panel-class-toggles' ); wp_add_inline_script( 'blocks-engine-panel-class-toggles', " . var_export(self::script(), true) . " ); } );";
    }
}
