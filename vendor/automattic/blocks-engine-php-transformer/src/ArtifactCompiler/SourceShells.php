<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedDisclosureIcon;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\RequestToken;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;

/**
 * Source-shell comparison for shared inline shells: the identity a page's
 * landmark markup reduces to once capture evidence and current-item state are
 * neutralized, the landmark's ancestor context and the context every member
 * shares, and the evidence count that picks the richest member.
 */
final class SourceShells
{
    /**
     * The landmark's ancestors, outermost first: `html`, `body`, then each
     * wrapper down to its parent.
     *
     * @return list<array{tag:string,attributes:array<string,string>}>
     */
    public static function ancestorContext(\DOMElement $landmark): array
    {
        $context = array();
        for ($cursor = $landmark->parentNode; $cursor instanceof \DOMElement; $cursor = $cursor->parentNode) {
            $attributes = array();
            $attributes = SourceDom::htmlAttributes($cursor);
            array_unshift($context, array('tag' => strtolower($cursor->tagName), 'attributes' => $attributes));
        }
        return $context;
    }

    /**
     * Ancestor context every member shares: depth-wise while tags agree, with
     * only attribute values (and class tokens) common to all members.
     *
     * @param array<int|string,list<array{tag:string,attributes:array<string,string>}>> $contexts
     * @return list<array{tag:string,attributes:array<string,string>}>
     */
    public static function sharedAncestorContext(array $contexts): array
    {
        $contexts = array_values($contexts);
        $shared = array();
        if (array() === $contexts) return $shared;
        for ($depth = 0; ; ++$depth) {
            $level = array();
            foreach ($contexts as $context) {
                if (!isset($context[$depth]) || (array() !== $level && $context[$depth]['tag'] !== $level[0]['tag'])) break 2;
                $level[] = $context[$depth];
            }
            $attributes = $level[0]['attributes'];
            foreach (array_slice($level, 1) as $ancestor) {
                foreach ($attributes as $name => $value) {
                    if (!array_key_exists($name, $ancestor['attributes'])) { unset($attributes[$name]); continue; }
                    if ('class' === $name) {
                        $tokens = SourceDom::tokens($ancestor['attributes'][$name]);
                        $attributes[$name] = implode(' ', array_values(array_intersect(SourceDom::tokens($value), $tokens)));
                        if ('' === $attributes[$name]) unset($attributes[$name]);
                    } elseif ($ancestor['attributes'][$name] !== $value) {
                        unset($attributes[$name]);
                    }
                }
            }
            $shared[] = array('tag' => $level[0]['tag'], 'attributes' => $attributes);
        }
        return $shared;
    }

    /** @param array<int|string,string> $attributes */
    public static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            if (!is_string($name) || 1 !== preg_match('/^[a-z_:][a-z0-9_:.-]*$/', $name)) continue;
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }

    /**
     * The current item's state can be marked by a class on a descendant, for
     * example a current-page class on the link inside the current `li`. Mirror
     * the ancestor sibling-class intersection inside the subtree: keep on each
     * descendant only the classes its counterparts at the same position and tag
     * in the sibling items also carry.
     *
     * @param list<\DOMElement> $counterparts Same-position, same-tag elements in the sibling items.
     */
    private static function neutralizeCurrentSubtreeShellClasses(\DOMElement $node, array $counterparts): void
    {
        $counterpartClasses = array();
        foreach ($counterparts as $counterpart) {
            foreach (SourceDom::tokens($counterpart->getAttribute('class')) as $class) if ('' !== $class) $counterpartClasses[$class] = true;
        }
        $classes = SourceDom::tokens($node->getAttribute('class'));
        if (array() !== $classes && array() !== $counterpartClasses) $node->setAttribute('class', implode(' ', array_values(array_filter($classes, static fn(string $class): bool => isset($counterpartClasses[$class])))));
        $children = array();
        foreach ($node->childNodes as $child) if ($child instanceof \DOMElement) $children[] = $child;
        $peerLists = array();
        foreach ($counterparts as $counterpart) {
            $peers = array();
            foreach ($counterpart->childNodes as $peer) if ($peer instanceof \DOMElement) $peers[] = $peer;
            $peerLists[] = $peers;
        }
        foreach ($children as $index => $child) {
            $childCounterparts = array();
            foreach ($peerLists as $peers) if (isset($peers[$index]) && $peers[$index]->tagName === $child->tagName) $childCounterparts[] = $peers[$index];
            if (array() === $childCounterparts) continue;
            self::neutralizeCurrentSubtreeShellClasses($child, $childCounterparts);
        }
    }

    public static function evidenceCount(string $markup): int
    {
        $dom = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $count = 0;
        foreach ($dom->getElementsByTagName('*') as $node) {
            foreach (array(CaptureEvidence::VIEWPORT_ENTRANCE, CaptureEvidence::GLYPH_COLOR) as $attribute) if ($node->hasAttribute($attribute)) ++$count;
            if (CapturedDisclosureIcon::remove($node)) ++$count;
            foreach (SourceDom::tokens($node->getAttribute('class')) as $class) if (str_starts_with($class, CaptureEvidence::RESPONSIVE_CLASS_PREFIX)) ++$count;
        }
        return $count;
    }

    /**
     * Identities of the landmark with each captured panel put back at rest.
     *
     * The capture may open a panel on one route and not on another: that
     * route's trigger carries the opened state, and its panel holds the opened
     * content with its resting class, style and `hidden` recorded. Without the
     * capture evidence and at its recorded resting presentation, the panel
     * either keeps its content (authored at rest) or is empty (filled by the
     * page script on open), so both readings are returned. An empty list means
     * no captured panel, or one whose resting presentation was not recorded.
     *
     * The panel may also arrive already adopted in place as a captured dialog
     * (the interaction report was projected first): it then rests at its
     * recorded closed presentation and carries dialog bindings, and its
     * triggers carry the capture's trigger evidence and generated ids.
     *
     * The capture also names a panel the source left without an id and wires
     * its trigger to it (`aria-controls`, `aria-haspopup`, `aria-expanded`),
     * and adds a close control where the panel has none.
     * Nothing records which trigger attributes the source had, so each reading comes
     * with and without them.
     *
     * @return array<string,bool> Identity => whether the panel keeps its content.
     */
    public static function restingDialogIdentities(string $markup): array
    {
        if (!str_contains($markup, CaptureEvidence::DIALOG_PANEL) && !str_contains($markup, 'data-blocks-engine-captured-dialog')) return array();
        $dom = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $xpath = new \DOMXPath($dom);
        $toggles = iterator_to_array($xpath->query('//*[@' . CaptureEvidence::DIALOG_TRIGGER . ']') ?: array());
        $panels = self::restAdoptedDialogs($xpath, $toggles);
        if (null === $panels) return array();
        // The projection adds a dialog of its own beside a panel it leaves in place.
        foreach ($xpath->query('//*[@data-blocks-engine-captured-dialog="true"][not(@data-blocks-engine-placement="in-place")]') ?: array() as $dialog) {
            if (!$dialog instanceof \DOMElement) continue;
            foreach ($toggles as $toggle) {
                if (!$toggle instanceof \DOMElement || $toggle->getAttribute('aria-controls') !== $dialog->getAttribute('id')) continue;
                if (0 < ($xpath->query('//*[@' . CaptureEvidence::DIALOG_PANEL . '="' . str_replace('"', '', $toggle->getAttribute(CaptureEvidence::DIALOG_TRIGGER)) . '"]')?->length ?? 0)) { $dialog->parentNode?->removeChild($dialog); break; }
            }
        }
        foreach ($xpath->query('//*[@' . CaptureEvidence::DIALOG_PANEL . ']') ?: array() as $panel) {
            if (!$panel instanceof \DOMElement) continue;
            $resting = json_decode($panel->getAttribute(CaptureEvidence::EXISTING_PANEL), true)['resting'] ?? null;
            if (!is_array($resting)) return array();
            foreach (array('class', 'style') as $name) {
                $value = $resting[$name] ?? null;
                if ('class' === $name && is_string($value)) $value = implode(' ', array_diff(SourceDom::tokens($value), array(CaptureEvidence::DIALOG_CLASS, CaptureEvidence::DROPDOWN_CLASS)));
                if (!is_string($value) || '' === trim($value)) $panel->removeAttribute($name); else $panel->setAttribute($name, $value);
            }
            if (true === ($resting['hidden'] ?? null)) $panel->setAttribute('hidden', ''); else $panel->removeAttribute('hidden');
            foreach (array(CaptureEvidence::DIALOG_PANEL, CaptureEvidence::EXISTING_PANEL, CaptureEvidence::RESTING_PANEL, CaptureEvidence::OBSERVED_PLACEMENT, CaptureEvidence::DIALOG_ANCHOR) as $attribute) $panel->removeAttribute($attribute);
            $panels[] = $panel;
        }
        if (array() === $panels) return array();
        foreach ($xpath->query('//*[@' . CaptureEvidence::DIALOG_TRIGGER . ']') ?: array() as $trigger) {
            if (!$trigger instanceof \DOMElement) continue;
            foreach (array(CaptureEvidence::DIALOG_TRIGGER, CaptureEvidence::DIALOG_TRIGGER_STATE, CaptureEvidence::DIALOG_TRIGGER_LABEL, CaptureEvidence::DIALOG_PANEL_STATE, CaptureEvidence::DIALOG_ANCESTOR_STATE, CaptureEvidence::DIALOG_ANCESTOR_UNVERIFIED, CaptureEvidence::DISCLOSURE_LABEL) as $attribute) $trigger->removeAttribute($attribute);
        }
        // The capture adds a close control for a panel that has none.
        foreach ($xpath->query('//button[@' . CaptureEvidence::DIALOG_CLOSE . ']') ?: array() as $close) {
            if ($close instanceof \DOMElement && in_array(CaptureEvidence::GENERATED_CLOSE_CLASS, SourceDom::tokens($close->getAttribute('class')), true)) $close->parentNode?->removeChild($close);
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        $root = $body instanceof \DOMElement ? $body->firstElementChild : null;
        if (!$root instanceof \DOMElement) return array();
        $hasContent = false;
        foreach ($panels as $panel) {
            if (str_starts_with($panel->getAttribute('id'), CaptureEvidence::DIALOG_CLASS . '-')) $panel->removeAttribute('id');
            $hasContent = $hasContent || $panel->hasChildNodes();
        }
        $source = array();
        foreach ($toggles as $key => $toggle) foreach (array('aria-controls', 'aria-haspopup', 'aria-expanded') as $name) if ($toggle->hasAttribute($name)) $source[$key][$name] = $toggle->getAttribute($name);
        $markups = array();
        foreach (array(array(), array('aria-controls'), array('aria-controls', 'aria-haspopup'), array('aria-controls', 'aria-expanded'), array('aria-controls', 'aria-haspopup', 'aria-expanded')) as $written) {
            foreach ($source as $key => $attributes) foreach ($attributes as $name => $value) {
                // Only a generated id proves the capture wrote `aria-controls`.
                $added = in_array($name, $written, true) && ('aria-controls' !== $name || str_starts_with($value, CaptureEvidence::DIALOG_CLASS . '-') || str_starts_with($value, self::PROJECTED_DIALOG_ID_PREFIX));
                if ($added) $toggles[$key]->removeAttribute($name); else $toggles[$key]->setAttribute($name, $value);
            }
            $markups[(string) $dom->saveHTML($root)] = $hasContent;
            $markups[self::withModalsLast((string) $dom->saveHTML($root))] ??= $hasContent;
            $contents = array();
            foreach ($panels as $index => $panel) while ($panel->firstChild) $contents[$index][] = $panel->removeChild($panel->firstChild);
            $markups[(string) $dom->saveHTML($root)] ??= false;
            foreach ($contents as $index => $children) foreach ($children as $child) $panels[$index]->appendChild($child);
        }
        $identities = array();
        foreach ($markups as $reading => $keepsContent) $identities[self::identity($reading)] ??= $keepsContent;
        return $identities;
    }

    /**
     * The landmark with its modal dialogs out of their hidden capture
     * envelopes and at its end. The capture wraps the panel it opened and
     * moves it beside its trigger, without recording where it was; a route
     * whose menu stayed closed still has the bare panel in that place. A modal
     * renders over the page wherever it sits, so its place is not the design's.
     */
    public static function withModalsLast(string $markup): string
    {
        if (!str_contains($markup, 'aria-modal="true"')) return $markup;
        $dom = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $xpath = new \DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('//div[@role="dialog"][@hidden][not(@id)][not(@class)][*]') ?: array(), false) as $envelope) {
            if ($envelope instanceof \DOMElement) $envelope->replaceWith(...iterator_to_array($envelope->childNodes, false));
        }
        $root = $dom->getElementsByTagName('body')->item(0)?->firstElementChild;
        if (!$root instanceof \DOMElement) return $markup;
        foreach (iterator_to_array($xpath->query('//*[@role="dialog"][@aria-modal="true"][not(ancestor::*[@role="dialog"][@aria-modal="true"])]') ?: array(), false) as $modal) {
            if ($modal instanceof \DOMElement && $modal !== $root) $root->appendChild($modal);
        }
        return (string) $dom->saveHTML($root);
    }

    private const ADOPTED_DIALOG_XPATH = '//*[@data-blocks-engine-captured-dialog="true"][@data-blocks-engine-placement="in-place"]';

    /** Whether the landmark holds a captured panel adopted in place as a dialog. */
    public static function hasAdoptedDialog(string $markup): bool
    {
        $xpath = new \DOMXPath(HtmlSerialization::parseDocument('<body>' . $markup . '</body>'));
        return 0 < ($xpath->query(self::ADOPTED_DIALOG_XPATH)?->length ?? 0);
    }

    private const PROJECTED_DIALOG_ID_PREFIX = 'blocks-engine-dialog-';

    /** Dialog bindings a captured panel adopted in place carries. */
    private const ADOPTED_DIALOG_ATTRIBUTES = array('data-blocks-engine-captured-dialog', 'data-blocks-engine-triggers', 'data-blocks-engine-dialog-fragment', 'data-blocks-engine-dialog-anchor', 'data-blocks-engine-closers', 'data-blocks-engine-presentation', 'data-blocks-engine-placement', 'data-blocks-engine-resting', 'data-blocks-engine-resting-state', 'data-blocks-engine-ancestor-state', 'data-blocks-engine-captured-menu');

    /**
     * Strip the dialog bindings from each captured panel adopted in place,
     * leaving it at its recorded closed presentation. Null when one does not
     * record that presentation.
     *
     * @param array<\DOMNode> $triggers Gains the triggers of those panels.
     * @return list<\DOMElement>|null
     */
    private static function restAdoptedDialogs(\DOMXPath $xpath, array &$triggers): ?array
    {
        $panels = array();
        foreach ($xpath->query(self::ADOPTED_DIALOG_XPATH) ?: array() as $panel) {
            if (!$panel instanceof \DOMElement) continue;
            $closed = json_decode($panel->getAttribute('data-blocks-engine-resting-state'), true)['closed'] ?? null;
            if (!is_array($closed)) return null;
            foreach (array('class', 'style') as $name) {
                $value = $closed[$name] ?? null;
                if (!is_string($value) || '' === trim($value)) $panel->removeAttribute($name); else $panel->setAttribute($name, $value);
            }
            if ('hidden' === $panel->getAttribute('data-blocks-engine-resting')) $panel->setAttribute('hidden', '');
            if (str_starts_with($panel->getAttribute('id'), self::PROJECTED_DIALOG_ID_PREFIX)) $panel->removeAttribute('id');
            foreach (SourceDom::tokens($panel->getAttribute('data-blocks-engine-triggers')) as $triggerId) {
                $trigger = $xpath->query('//*[@id="' . str_replace('"', '', $triggerId) . '"]')?->item(0);
                if (!$trigger instanceof \DOMElement) continue;
                $triggers[] = $trigger;
                // The trigger controls its panel by the capture key again,
                // without the id the projection generated for its bindings.
                if ($trigger->hasAttribute('aria-controls') && $trigger->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)) {
                    $trigger->setAttribute('aria-controls', $trigger->getAttribute(CaptureEvidence::DIALOG_TRIGGER));
                    // A modal that took its source id back is its capture envelope again.
                    if ($panel->hasAttribute('data-blocks-engine-dialog-fragment')) $panel->setAttribute('id', $trigger->getAttribute(CaptureEvidence::DIALOG_TRIGGER));
                }
                if (str_starts_with($triggerId, self::PROJECTED_DIALOG_ID_PREFIX)) $trigger->removeAttribute('id');
            }
            foreach (self::ADOPTED_DIALOG_ATTRIBUTES as $attribute) $panel->removeAttribute($attribute);
            $panels[] = $panel;
        }
        return $panels;
    }

    /**
     * A landmark identity with the menu items that link to its own route, and
     * the items whose submenu holds that link, wearing the classes the same
     * items have in another route's landmark. A theme's class for the current
     * page can have any name; that the item links to the served route, and that
     * nothing else differs, is what makes it route state. So is a section's
     * toggle being open on the routes its submenu holds. The caller compares
     * the result with `$resting`, so any other difference still counts.
     *
     * @param callable(string):bool $namesRoute Whether an href links to the landmark's own route.
     */
    public static function withRouteItemsAtRest(string $identity, string $resting, callable $namesRoute): string
    {
        $links = static fn(\DOMDocument $document): array => iterator_to_array((new \DOMXPath($document))->query('//a[@href][ancestor::li or ancestor::nav or ancestor::*[@role="navigation"]]') ?: array(), false);
        $dom = HtmlSerialization::parseDocument('<body>' . $identity . '</body>');
        $own = $links($dom);
        $peers = $links(HtmlSerialization::parseDocument('<body>' . $resting . '</body>'));
        if (count($own) !== count($peers)) return $identity;
        foreach ($own as $position => $link) {
            if (!$link instanceof \DOMElement || !$namesRoute($link->getAttribute('href'))) continue;
            for ($node = $link, $peer = $peers[$position]; $node instanceof \DOMElement && $peer instanceof \DOMElement; $node = $node->parentNode, $peer = $peer->parentNode) {
                if ($node !== $link && 'li' !== strtolower($node->tagName)) continue;
                if ($peer->hasAttribute('class')) $node->setAttribute('class', $peer->getAttribute('class')); else $node->removeAttribute('class');
                // The section holding the served item can be open on its route.
                if ($node === $link) continue;
                $toggles = array_map(static fn(\DOMElement $item): array => array_values(array_filter(iterator_to_array($item->getElementsByTagName('*'), false), static function (\DOMElement $toggle) use ($item): bool {
                    if (!$toggle->hasAttribute('aria-expanded')) return false;
                    for ($owner = $toggle->parentNode; $owner instanceof \DOMElement && 'li' !== strtolower($owner->tagName);) $owner = $owner->parentNode;
                    return $owner === $item;
                })), array($node, $peer));
                if (count($toggles[0]) !== count($toggles[1])) continue;
                foreach ($toggles[0] as $index => $toggle) $toggle->setAttribute('aria-expanded', $toggles[1][$index]->getAttribute('aria-expanded'));
            }
        }
        $root = $dom->getElementsByTagName('body')->item(0)?->firstElementChild;
        return $root instanceof \DOMElement ? (string) $dom->saveHTML($root) : $identity;
    }

    public static function identity(string $markup, bool $ignoreViewportEntrance = true): string
    {
        $dom = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $xpath = new \DOMXPath($dom);
        foreach ($dom->getElementsByTagName('*') as $node) {
            foreach (iterator_to_array($node->attributes) as $attribute) {
                // Comparison ignores route-local observations; emission keeps
                // node IDs so the canonical route's accepted tree can restyle
                // the isolated shared shell rather than falling back to CSS.
                if ($ignoreViewportEntrance && (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isEvidenceAttribute($attribute->name) || str_starts_with($attribute->name, CaptureEvidence::VIEWPORT_CLASS_PREFIX))) $node->removeAttributeNode($attribute);
            }
        }
        if ($ignoreViewportEntrance) {
            foreach ($dom->getElementsByTagName('*') as $node) {
                foreach (iterator_to_array($node->attributes) as $attribute) {
                    if (!str_starts_with($attribute->name, 'data-')) continue;
                    if (CaptureEvidence::DEVICE_INLINE === $attribute->name) {
                        $deviceStyles = RenderEquivalentMarkup::canonicalDeviceStyles($attribute->value, true, $node->getAttribute('style'));
                        if ('' === $deviceStyles) $node->removeAttribute($attribute->name);
                        else $node->setAttribute($attribute->name, $deviceStyles);
                        continue;
                    }
                    $value = json_decode($attribute->value, true);
                    // The observed state restates a hidden token's value.
                    if (CaptureEvidence::NATIVE_CONTROL_STATE === $attribute->name && is_array($value)) {
                        $value = RequestToken::withoutControlValue(array('type' => $node->getAttribute('type'), 'name' => $node->getAttribute('name'), 'value' => $node->getAttribute('value'), 'native_state' => $value))['native_state'];
                    }
                    if (is_array($value)) $node->setAttribute($attribute->name, (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            }
            foreach ($xpath->query('//*[@' . CaptureEvidence::VIEWPORT_ENTRANCE . ']') ?: array() as $node) {
                if (!$node instanceof \DOMElement) continue;
                $evidence = json_decode($node->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
                foreach (ArrayField::array($evidence, 'attributes') as $name => $state) {
                    // Only recorded after states are incidental. An unrelated or
                    // subsequently changed attribute remains structural.
                    if (is_string($name) && is_array($state) && array_key_exists('after', $state) && is_string($state['after']) && $node->getAttribute($name) === $state['after']) $node->removeAttribute($name);
                }
                $node->removeAttribute(CaptureEvidence::VIEWPORT_ENTRANCE);
            }
        }
        if ($ignoreViewportEntrance) self::neutralizeDialogInstanceIds($xpath);
        if ($ignoreViewportEntrance) {
            foreach ($xpath->query('//*') ?: array() as $node) {
                if (!$node instanceof \DOMElement) continue;
                // The source still owns provenance here: do not infer sampled
                // paint from the SVG produced later by social-link lowering.
                $node->removeAttribute(CaptureEvidence::GLYPH_COLOR);
                CapturedDisclosureIcon::remove($node);
                // Measured padding is a route observation, not authored shell
                // identity. The canonical member still supplies it on emission.
                if ($node->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute())) {
                    $kept = array();
                    foreach (CssRuleAnalyzer::declarationList($node->getAttribute('style')) as ['name' => $name, 'value' => $value]) {
                        if (1 !== preg_match('/^padding(?:-(?:top|right|bottom|left))?$/', strtolower($name))) $kept[] = $name . ':' . $value;
                    }
                    if (array() === $kept) $node->removeAttribute('style');
                    else $node->setAttribute('style', implode(';', $kept));
                }
                // A selector-resolved dialog ancestor can sit at a different
                // depth on each route. Its state is shared; the distance from
                // the trigger is capture context, not landmark identity. Keep
                // depth-only targets structural and preserve emission evidence.
                if ($node->hasAttribute(CaptureEvidence::DIALOG_ANCESTOR_STATE)) {
                    $states = json_decode($node->getAttribute(CaptureEvidence::DIALOG_ANCESTOR_STATE), true);
                    if (is_array($states) && array_is_list($states)) {
                        foreach ($states as &$state) {
                            if (is_array($state) && is_string($state['selector'] ?? null) && '' !== trim($state['selector'])) unset($state['depth']);
                        }
                        unset($state);
                        $encoded = json_encode($states, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (false !== $encoded) $node->setAttribute(CaptureEvidence::DIALOG_ANCESTOR_STATE, $encoded);
                    }
                }
                $classes = array_values(array_filter(SourceDom::tokens($node->getAttribute('class')), static fn(string $class): bool => !str_starts_with($class, CaptureEvidence::RESPONSIVE_CLASS_PREFIX) && !str_starts_with($class, CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX) && !CaptureEvidence::isDeviceIslandClass($class)));
                if (array() === $classes) $node->removeAttribute('class');
                else $node->setAttribute('class', implode(' ', $classes));
            }
        }
        // Hydration boundary comments vary with capture timing, not shell identity.
        foreach ($xpath->query('//comment()') ?: array() as $comment) {
            if (preg_match('/^\/?\$(?:[!?])?$/', trim($comment->nodeValue ?? ''))) $comment->parentNode?->removeChild($comment);
        }
        // Some menus mark the link's wrapper rather than the anchor. Only
        // navigation wrappers containing links establish route-current state;
        // selected tabs, choices and other content remain structural.
        foreach ($xpath->query('//*[@data-selected="true"][ancestor::nav or ancestor::*[@role="navigation"]]') ?: array() as $node) {
            if (!$node instanceof \DOMElement || 0 === $node->getElementsByTagName('a')->length) continue;
            $peers = array();
            // A wrapper's counterparts may live inside sibling list items.
            $item = $node;
            while ($item->parentNode instanceof \DOMElement && 'li' !== strtolower($item->tagName) && 'nav' !== strtolower($item->parentNode->tagName)) $item = $item->parentNode;
            if ('li' !== strtolower($item->tagName)) continue;
            foreach ($item->parentNode?->childNodes ?? array() as $sibling) {
                if (!$sibling instanceof \DOMElement || $sibling === $item || $sibling->tagName !== $item->tagName) continue;
                foreach ($sibling->getElementsByTagName($node->tagName) as $peer) {
                    // Another current link cannot establish resting state.
                    if ('true' === $peer->getAttribute('data-selected')) continue;
                    if ($peer->getAttribute('data-part') === $node->getAttribute('data-part') && 0 !== $peer->getElementsByTagName('a')->length) $peers[] = $peer;
                }
            }
            if (array() === $peers) continue;
            self::neutralizeCurrentSubtreeShellClasses($node, $peers);
            foreach (array('data-selected', 'data-interactive') as $attribute) {
                $values = array_unique(array_map(static fn(\DOMElement $peer): ?string => $peer->hasAttribute($attribute) ? $peer->getAttribute($attribute) : null, $peers));
                if (1 !== count($values)) continue;
                $value = reset($values);
                if (null === $value) $node->removeAttribute($attribute);
                else $node->setAttribute($attribute, $value);
            }
        }
        // Only cross-route proven current classes are incidental here. Resting
        // projection also changes attributes and bindings whose differences
        // must remain structural (for example hidden or unanchored menus).
        // Class swaps still use the item-level comparison below: deleting only
        // one half would make a resting item's authored classes significant.
        // Emission (ignoreViewportEntrance=false) keeps the original evidence.
        foreach ($ignoreViewportEntrance ? ($xpath->query('//*[@' . RouteStateProjector::RESTING_STATE_ATTRIBUTE . ']') ?: array()) : array() as $node) {
            if (!$node instanceof \DOMElement) continue;
            $state = json_decode($node->getAttribute(RouteStateProjector::RESTING_STATE_ATTRIBUTE), true);
            if (!is_array($state)) continue;
            foreach ($state['current'] ?? array() as $name => $value) {
                if (str_starts_with($name, 'data-') && !str_starts_with($name, 'data-blocks-engine-') && null !== $value && null === ($state['rest'][$name] ?? null)) $node->removeAttribute($name);
            }
            if (!is_array($state['current']['class'] ?? null) || array() !== ($state['rest']['class'] ?? array())) continue;
            $classes = array_values(array_diff(SourceDom::tokens($node->getAttribute('class')), $state['current']['class']));
            if (array() === $classes) $node->removeAttribute('class');
            else $node->setAttribute('class', implode(' ', $classes));
        }
        $currentNodes = array();
        foreach ($xpath->query('//*[@aria-current] | //*[contains(concat(" ", normalize-space(@data-state), " "), " selected ")]') ?: array() as $node) if ($node instanceof \DOMElement) $currentNodes[] = $node;
        foreach ($xpath->query('//*[@class]') ?: array() as $node) {
            if (!$node instanceof \DOMElement || in_array($node, $currentNodes, true)) continue;
            if (array() !== array_filter(SourceDom::tokens($node->getAttribute('class')), \Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::containsCurrentStateToken(...))) $currentNodes[] = $node;
        }
        // Explicit current tokens are state, not evidence that an item's
        // other classes must match its structurally different siblings.
        // Only inside navigation (a nav element or a navigation role):
        // selected content elsewhere is structure. Read before any node is
        // neutralized: a current link strips its parent item's current token,
        // which must not turn that item into an unmarked one whose authored
        // classes are then trimmed to its siblings'.
        $markedNodes = array();
        foreach ($currentNodes as $position => $node) {
            $marked = false;
            for ($ancestor = $node; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
                if (array() !== array_filter(SourceDom::tokens($ancestor->getAttribute('class')), \Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::containsCurrentStateToken(...)) || str_contains($ancestor->getAttribute('data-blocks-engine-route-resting'), '"class"')) $marked = true;
                if ('nav' === strtolower($ancestor->tagName) || 'navigation' === strtolower($ancestor->getAttribute('role'))) {
                    $markedNodes[$position] = $marked;
                    break;
                }
            }
        }
        foreach ($currentNodes as $position => $node) {
            $marked = $markedNodes[$position] ?? false;
            // A navigation toggle may be an anchor without href, with no
            // same-tag sibling to establish its resting classes. Known current
            // tokens are route state independently of its computed link colour.
            if ('a' === strtolower($node->tagName) && 0 < ($xpath->query('ancestor::nav | ancestor::*[@role="navigation"]', $node)?->length ?? 0)) {
                $classes = array_values(array_filter(SourceDom::tokens($node->getAttribute('class')), static fn(string $class): bool => !\Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::containsCurrentStateToken($class)));
                if (array() === $classes) $node->removeAttribute('class');
                else $node->setAttribute('class', implode(' ', $classes));
            }
            // Sibling class intersection describes route state only at the
            // menu-item level: the current node and its wrappers up to the
            // first level whose same-tag siblings are navigation peers. Layout
            // wrappers above it keep their classes on every route.
            $atItemLevel = true;
            for ($cursor = $node; $cursor instanceof \DOMElement; $cursor = $cursor->parentNode) {
                if ($cursor->hasAttribute('data-state')) $cursor->setAttribute('data-state', preg_replace('/\bselected\b/', 'false', $cursor->getAttribute('data-state')) ?? $cursor->getAttribute('data-state'));
                $classes = SourceDom::tokens($cursor->getAttribute('class'));
                if ($marked) {
                    $rest = array_values(array_filter($classes, static fn(string $class): bool => !\Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::containsCurrentStateToken($class) && !in_array($class, \Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::DISCLOSURE_CLASSES, true)));
                    if (array() === $rest) $cursor->removeAttribute('class');
                    else $cursor->setAttribute('class', implode(' ', $rest));
                } elseif ($atItemLevel && $cursor->parentNode instanceof \DOMElement) {
                    $siblingClasses = array();
                    $hasNavigationPeer = false;
                    foreach ($cursor->parentNode->childNodes as $sibling) {
                        if (!$sibling instanceof \DOMElement || $sibling === $cursor || $sibling->tagName !== $cursor->tagName) continue;
                        if ('a' === strtolower($sibling->tagName) || 0 !== $sibling->getElementsByTagName('a')->length) $hasNavigationPeer = true;
                        foreach (SourceDom::tokens($sibling->getAttribute('class')) as $class) $siblingClasses[$class] = true;
                    }
                    if (array() !== $classes && array() !== $siblingClasses) $cursor->setAttribute('class', implode(' ', array_values(array_filter($classes, static fn(string $class): bool => isset($siblingClasses[$class])))));
                    if ($hasNavigationPeer) $atItemLevel = false;
                }
                if ('nav' === strtolower($cursor->tagName) || 'navigation' === strtolower($cursor->getAttribute('role'))) break;
            }
            if ($node->hasAttribute('aria-current') && 'false' !== strtolower(trim($node->getAttribute('aria-current')))) {
                if ($node->hasAttribute('data-is-current')) $node->setAttribute('data-is-current', 'false');
                $siblings = array();
                foreach ($node->parentNode?->childNodes ?? array() as $sibling) {
                    if ($sibling instanceof \DOMElement && $sibling !== $node && $sibling->tagName === $node->tagName) $siblings[] = $sibling;
                }
                if (array() !== $siblings) self::neutralizeCurrentSubtreeShellClasses($node, $siblings);
            }
        }
        foreach ($xpath->query('//*[@aria-current]') ?: array() as $node) if ($node instanceof \DOMElement) $node->removeAttribute('aria-current');
        foreach ($xpath->query('//*[@style]') ?: array() as $node) {
            if (!$node instanceof \DOMElement) continue;
            $style = strtolower(preg_replace('/\s+/', '', $node->getAttribute('style')) ?? '');
            $style = rtrim($style, ';');
            if ('' === $style) $node->removeAttribute('style');
            else $node->setAttribute('style', $style);
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        $root = $body instanceof \DOMElement ? $body->firstElementChild : null;
        $identity = $root instanceof \DOMElement ? ($dom->saveHTML($root) ?: $markup) : $markup;
        return ShellLandmarkPolicy::withoutResponsiveCorrespondenceMarkup($identity);
    }

    /**
     * The identity with each form id a server only counted (`form1` on one
     * route, `form3` on a route with more forms above it) read as its stem.
     * The number says how many forms the page holds, not what this form is.
     * An id that the document or a stylesheet names keeps its number.
     *
     * @param list<string> $stylesheets
     */
    public static function withoutCountedFormIds(string $identity, string $document, array $stylesheets): string
    {
        return preg_replace_callback('/(<form\b[^>]*?\sid=")([a-z_-]+)[0-9]+(?=")/i', static function (array $match) use ($document, $stylesheets): string {
            $id = substr($match[0], strlen($match[1]));
            $named = '/(?<![\w-])' . preg_quote($id, '/') . '(?![\w-])/';
            if (1 !== preg_match_all($named, $document)) return $match[0];
            foreach ($stylesheets as $stylesheet) if (1 === preg_match($named, $stylesheet)) return $match[0];
            return $match[1] . $match[2];
        }, $identity) ?? $identity;
    }

    /**
     * A captured dialog panel is a snapshot of the opened state, and the
     * runtime renders it with instance ids it mints on each visit
     * (`comp-a1_r_menu` on one route, `comp-b2_r_menu` on another). An id
     * nothing in the landmark names (no `aria-controls`, `for`, `#fragment`)
     * is that instance name, not structure: it and the class tokens derived
     * from it read as their position in the panel. Referenced ids stay.
     */
    private static function neutralizeDialogInstanceIds(\DOMXPath $xpath): void
    {
        $referenced = array();
        foreach ($xpath->query('//@*') ?: array() as $attribute) {
            $name = strtolower($attribute->nodeName);
            if ('href' === $name && str_starts_with(trim($attribute->nodeValue ?? ''), '#')) $referenced[substr(trim($attribute->nodeValue ?? ''), 1)] = true;
            elseif (in_array($name, array('for', 'list', 'form', 'popovertarget', CaptureEvidence::DIALOG_TRIGGER, CaptureEvidence::DIALOG_PANEL), true) || str_starts_with($name, 'aria-')) {
                foreach (SourceDom::tokens((string) $attribute->nodeValue) as $token) $referenced[$token] = true;
            }
        }
        foreach ($xpath->query('//*[@' . CaptureEvidence::DIALOG_PANEL . ']') ?: array() as $panel) {
            if (!$panel instanceof \DOMElement) continue;
            $names = array();
            foreach ($xpath->query('.//*[@id]', $panel) ?: array() as $node) {
                $id = $node instanceof \DOMElement ? $node->getAttribute('id') : '';
                if ('' === $id || isset($referenced[$id]) || isset($names[$id])) continue;
                $names[$id] = 'dialog-instance-' . count($names);
            }
            if (array() === $names) continue;
            // Longest first, so an id that prefixes another does not claim it.
            uksort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($xpath->query('descendant-or-self::*[@id or @class]', $panel) ?: array() as $node) {
                if (!$node instanceof \DOMElement) continue;
                if (isset($names[$node->getAttribute('id')])) $node->setAttribute('id', $names[$node->getAttribute('id')]);
                if (!$node->hasAttribute('class')) continue;
                $classes = array_map(static function (string $class) use ($names): string {
                    foreach ($names as $id => $name) if ($class === $id || str_starts_with($class, $id . '-')) return $name . substr($class, strlen($id));
                    return $class;
                }, SourceDom::tokens($node->getAttribute('class')));
                $node->setAttribute('class', implode(' ', $classes));
            }
        }
    }
}
