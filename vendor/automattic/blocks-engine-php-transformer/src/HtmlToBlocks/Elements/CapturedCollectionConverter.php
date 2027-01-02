<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CollectionFilterBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StateColorOwnership;
use DOMElement;
use LogicException;

/** Editable controls over native content, admitted by the evidence projector. */
final class CapturedCollectionConverter implements ElementConverter
{
    public function __construct(private readonly HtmlTransformerSession $session, private readonly PatternTreeConverter $tree, private readonly StateColorOwnership $stateColors) {}

    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ($element->hasAttribute('data-blocks-engine-collection-target')) {
            // A hidden empty-state sibling must not prevent recognition of the
            // canonical native accordion/list. Convert it separately while the
            // source children retain their original ownership and ordering.
            $empty = null;
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement && $child->hasAttribute('data-blocks-engine-collection-empty')) $empty = $child;
            }
            if ($empty) $element->removeChild($empty);
            $identity = $element->getAttribute('data-blocks-engine-collection-target');
            $element->removeAttribute('data-blocks-engine-collection-target');
            try {
                $block = $this->tree->element($element, $fallbacks, true);
            } finally {
                $element->setAttribute('data-blocks-engine-collection-target', $identity);
                if ($empty) $element->appendChild($empty);
            }
            if ($empty && is_array($block)) {
                $emptyBlock = $this->tree->element($empty, $fallbacks, true);
                if ($emptyBlock) {
                    $block['innerBlocks'][] = $emptyBlock;
                    array_splice($block['innerContent'], -1, 0, array(null));
                }
            }
            return ConversionOutcome::handled($block);
        }
        $local = null;
        if ($element->hasAttribute('data-blocks-engine-collection-root')) $local = CollectionFilterBlockGenerator::ROOT;
        elseif ($element->hasAttribute('data-blocks-engine-collection-field')) $local = CollectionFilterBlockGenerator::FIELD;
        elseif ($element->hasAttribute('data-blocks-engine-collection-choice')) $local = CollectionFilterBlockGenerator::CHOICE;
        elseif ($element->hasAttribute('data-blocks-engine-collection-choices')) $local = CollectionFilterBlockGenerator::CHOICES;
        elseif ($element->hasAttribute('data-blocks-engine-collection-empty')) $local = CollectionFilterBlockGenerator::EMPTY;
        elseif ($element->hasAttribute('data-blocks-engine-collection-status')) $local = CollectionFilterBlockGenerator::STATUS;
        if (null === $local) return ConversionOutcome::unhandled();
        $config = null;
        if (CollectionFilterBlockGenerator::ROOT === $local) {
            $config = json_decode($element->getAttribute('data-blocks-engine-collection-root'), true);
            if (!is_array($config) || !is_array($config['items'] ?? null) || !is_int($config['initialCategory'] ?? null)) return ConversionOutcome::unhandled();
        } elseif (CollectionFilterBlockGenerator::CHOICE === $local) {
            $config = json_decode($element->getAttribute('data-blocks-engine-collection-choice'), true);
            $choiceTag = 'button' === $tagName || in_array(strtolower($element->getAttribute('role')), array('button', 'tab'), true);
            if (!$choiceTag || !in_array($tagName, array('button', 'div', 'span'), true) || !is_array($config) || !is_int($config['index'] ?? null) || !is_array($config['active'] ?? null) || !is_array($config['inactive'] ?? null)) return ConversionOutcome::unhandled();
        } elseif (CollectionFilterBlockGenerator::FIELD === $local && 'input' !== $tagName) {
            return ConversionOutcome::unhandled();
        }
        $generator = new CollectionFilterBlockGenerator();
        $registry = $this->session->generatedBlockRegistry() ?? throw new LogicException('Generated block registry has not been prepared.');
        $registry->register(CollectionFilterBlockGenerator::class . '/' . $local, $generator->definition($registry->namespace(), $local));
        $attrs = array('className' => $element->getAttribute('class'), 'anchor' => $element->getAttribute('id'));
        $style = $generator->sourceStyle($element->getAttribute('style'));
        if ($style) $attrs['sourceStyle'] = $style;
        $children = array();
        if (CollectionFilterBlockGenerator::ROOT === $local) {
            $attrs += array('tagName' => $tagName, 'items' => $config['items'], 'initialCategory' => $config['initialCategory']);
            foreach (array('mode' => 'category-and-query', 'order' => array(), 'categoryOrders' => array()) as $key => $default) {
                $attrs[$key] = $config[$key] ?? $default;
            }
            if (!in_array($attrs['mode'], array('category-and-query', 'category-or-global-search', 'captured-union', 'table-expansion'), true) || !is_array($attrs['order']) || !is_array($attrs['categoryOrders'])) return ConversionOutcome::unhandled();
            $children = $this->tree->children($element, $fallbacks, true);
        } elseif (CollectionFilterBlockGenerator::CHOICES === $local) {
            $attrs['ariaLabel'] = $element->getAttribute('aria-label');
            $attrs['tagName'] = in_array($tagName, array('div', 'nav', 'section'), true) ? $tagName : 'div';
            $children = $this->tree->children($element, $fallbacks, true);
        } elseif (CollectionFilterBlockGenerator::FIELD === $local) {
            $attrs += array('inputType' => $element->getAttribute('type') ?: 'text', 'placeholder' => $element->getAttribute('placeholder'), 'ariaLabel' => $element->getAttribute('aria-label'), 'value' => $element->getAttribute('value'));
        } elseif (CollectionFilterBlockGenerator::CHOICE === $local) {
            foreach (array('active', 'inactive') as $state) $config[$state]['style'] = $generator->sourceStyle($config[$state]['style'] ?? '');
            $config = $this->withStateColors($element, $config);
            $attrs += array('tagName' => $tagName, 'label' => htmlspecialchars(trim($element->textContent ?? ''), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'ariaLabel' => $element->getAttribute('aria-label')) + $config;
            unset($attrs['iconSvg'], $attrs['iconFirst'], $attrs['ariaControls']);
            if (!empty($config['active']['expansion'])) $attrs = $this->expansionAttributes($element, $attrs);
            $activeRole = is_string($config['active']['role'] ?? null) ? $config['active']['role'] : '';
            $inactiveRole = is_string($config['inactive']['role'] ?? null) ? $config['inactive']['role'] : '';
            $role = $activeRole === $inactiveRole && in_array($activeRole, array('tab', 'button'), true) ? $activeRole : SourceDom::role($element);
            if (in_array($role, array('tab', 'button'), true)) $attrs['role'] = $role;
            if (preg_match('/^-?[0-9]{1,4}$/', trim($element->getAttribute('tabindex')))) $attrs['tabIndex'] = (int) $element->getAttribute('tabindex');
        } elseif (CollectionFilterBlockGenerator::STATUS === $local) {
            $status = $generator->statusAttributes($element);
            if (null === $status) return ConversionOutcome::unhandled();
            $attrs = array_merge($attrs, $status);
            $html = $generator->statusMarkup($attrs, $registry->namespace());
            if ('' === $html) return ConversionOutcome::unhandled();
            return ConversionOutcome::handled(BlockFactory::leaf($registry->blockName($local), $attrs, $html));
        } else {
            $children = $this->tree->children($element, $fallbacks, true);
        }
        $opening = $generator->opening($attrs, $local, $registry->namespace());
        if (CollectionFilterBlockGenerator::FIELD === $local) {
            $html = $opening;
            $content = array($html);
        } elseif (CollectionFilterBlockGenerator::CHOICE === $local) {
            $icon = $attrs['iconSvg'] ?? '';
            $label = !empty($attrs['iconFirst']) ? $icon . $attrs['label'] : $attrs['label'] . $icon;
            $html = $opening . $label . '</' . $attrs['tagName'] . '>';
            $content = array($html);
        } else {
            $closingTag = CollectionFilterBlockGenerator::ROOT === $local ? $tagName : ($attrs['tagName'] ?? 'div');
            $closing = '</' . $closingTag . '>';
            $html = $opening . $closing;
            $content = array_merge(array($opening), array_fill(0, count($children), null), array($closing));
        }
        return ConversionOutcome::handled(array('blockName' => $registry->blockName($local), 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => $html, 'innerContent' => $content));
    }

    /** Each state's text colour, as the value its block edits. An inline source colour already is one. */
    private function withStateColors(DOMElement $element, array $config): array
    {
        if (isset($config['active']['style']['color']) || isset($config['inactive']['style']['color'])) return $config;
        $states = array();
        foreach (array('active' => 'true', 'inactive' => 'false') as $name => $on) {
            $state = $config[$name];
            $states[$name] = array(
                'class' => $state['className'] ?? '',
                empty($state['expansion']) ? 'aria-pressed' : 'aria-expanded' => $on,
                'aria-selected' => $state['selected'] ?? '',
                'data-state' => $state['dataState'] ?? '',
            );
        }
        foreach ($this->stateColors->claim($element, $states) as $name => $color) $config[$name]['style']['color'] = $color;
        return $config;
    }

    private function expansionAttributes(DOMElement $element, array $attrs): array
    {
        if ($element->hasAttribute('aria-controls')) $attrs['ariaControls'] = $element->getAttribute('aria-controls');
        $copy = clone $element;
        $icons = $copy->getElementsByTagName('svg');
        if (1 === $icons->length && ($icon = $icons->item(0)) instanceof DOMElement) {
            $svg = SvgSanitizer::fromElement($icon);
            if (SourceDom::isSafeInlineSvgMarkup($svg)) {
                // A span around the icon can supply its size through a descendant selector.
                for ($wrapper = $icon->parentNode; $wrapper instanceof DOMElement && 'span' === strtolower($wrapper->tagName); $wrapper = $wrapper->parentNode) {
                    $class = htmlspecialchars($wrapper->getAttribute('class'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $svg = ('' === $class ? '<span>' : '<span class="' . $class . '">') . $svg . '</span>';
                }
                $attrs['iconSvg'] = $svg;
                $attrs['iconFirst'] = true;
                for ($part = $icon; $part && !$part->isSameNode($copy); $part = $part->parentNode) {
                    for ($before = $part->previousSibling; $before; $before = $before->previousSibling) {
                        if ('' !== trim($before->textContent ?? '')) {
                            $attrs['iconFirst'] = false;
                            break 2;
                        }
                    }
                }
                $icon->parentNode->removeChild($icon);
                $attrs['label'] = htmlspecialchars(trim($copy->textContent), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        return $attrs;
    }
}
