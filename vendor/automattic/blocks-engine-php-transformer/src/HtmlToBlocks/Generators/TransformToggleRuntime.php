<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/**
 * Turns a captured card between its two resting transforms, by pointer or
 * keyboard; never runs in the editor, where both faces are ordinary blocks.
 * The pose is set inline and important, because the compiled styles state the
 * captured one that way.
 */
final class TransformToggleRuntime
{
    public static function script(): string
    {
        return str_replace(array('__TRIGGER__', '__TOGGLE__'), array(CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER, CaptureEvidence::TRANSFORM_TOGGLE), <<<'JS'
function replayTransformToggles() {
    const controls = 'a[href],button,input,select,textarea,label,summary,video,audio,iframe';
    for (const card of document.querySelectorAll('[__TOGGLE__]')) {
        let poses;
        try { poses = JSON.parse(card.getAttribute('__TOGGLE__')).poses; } catch (_) { continue; }
        const trigger = card.closest('[__TRIGGER__]');
        if (!trigger || !Array.isArray(poses) || poses.length !== 2 || !poses.every(pose => typeof pose === 'string')) continue;
        if (trigger.tabIndex < 0) trigger.tabIndex = 0;
        // A button may not contain another control, so such a trigger keeps its own role.
        if (!trigger.matches('button,[role]') && !trigger.querySelector(controls)) trigger.setAttribute('role', 'button');
        let turned = false;
        const toggle = () => {
            turned = !turned;
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) card.style.setProperty('transition', 'none', 'important');
            else if (parseFloat(getComputedStyle(card).transitionDuration) === 0) card.style.setProperty('transition', 'transform .6s ease', 'important');
            card.style.setProperty('transform', poses[turned ? 1 : 0], 'important');
        };
        // Links and controls on a face keep their own activation.
        trigger.addEventListener('click', event => {
            const control = event.target.closest(controls);
            if (!control || !trigger.contains(control) || control === trigger) toggle();
        });
        trigger.addEventListener('keydown', event => {
            if (event.target !== trigger || trigger.matches('button') || (event.key !== 'Enter' && event.key !== ' ')) return;
            event.preventDefault();
            if (!event.repeat) toggle();
        });
    }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', replayTransformToggles, { once: true });
else replayTransformToggles();
JS);
    }
}
