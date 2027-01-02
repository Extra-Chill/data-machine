<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StateColorOwnership;
use DOMElement;
use DOMText;

/** Small Interactivity primitives around one native, owner-editable tree. */
final class CollectionFilterBlockGenerator
{
    public const ROOT = 'collection-filter';
    public const FIELD = 'collection-filter-field';
    public const CHOICE = 'collection-filter-choice';
    public const CHOICES = 'collection-filter-choices';
    public const EMPTY = 'collection-filter-empty';
    public const STATUS = 'collection-filter-status';

    public function definition(string $namespace, string $local): array
    {
        $name = $namespace . '/' . $local;
        $store = $namespace . '/' . self::ROOT;
        $attributes = array(
            'className' => array('type' => 'string', 'default' => ''),
            'anchor' => array('type' => 'string', 'default' => ''),
            'sourceStyle' => array('type' => 'object'),
        );
        if (self::ROOT === $local) $attributes += array('tagName' => array('type' => 'string', 'default' => 'div'), 'items' => array('type' => 'array', 'default' => array()), 'initialCategory' => array('type' => 'number', 'default' => 0), 'mode' => array('type' => 'string', 'default' => 'category-and-query'), 'order' => array('type' => 'array', 'default' => array()), 'categoryOrders' => array('type' => 'array', 'default' => array()));
        if (self::CHOICES === $local) $attributes += array('tagName' => array('type' => 'string', 'default' => 'div'), 'ariaLabel' => array('type' => 'string', 'default' => ''));
        if (self::FIELD === $local) $attributes += array('inputType' => array('type' => 'string', 'default' => 'search'), 'placeholder' => array('type' => 'string', 'default' => ''), 'ariaLabel' => array('type' => 'string', 'default' => ''), 'value' => array('type' => 'string', 'default' => ''));
        if (self::CHOICE === $local) $attributes += array(
            'ariaControls' => array('type' => 'string'),
            'iconSvg' => array('type' => 'string'),
            'iconFirst' => array('type' => 'boolean'),
            'tagName' => array('type' => 'string', 'default' => 'button'), 'label' => array('type' => 'string', 'default' => ''), 'ariaLabel' => array('type' => 'string', 'default' => ''), 'role' => array('type' => 'string', 'default' => ''), 'tabIndex' => array('type' => 'number'), 'index' => array('type' => 'number', 'default' => 0), 'initial' => array('type' => 'boolean', 'default' => false), 'active' => array('type' => 'object'), 'inactive' => array('type' => 'object'));
        if (self::STATUS === $local) $attributes += array('tagName' => array('type' => 'string', 'default' => 'div'), 'template' => array('type' => 'string', 'default' => ''), 'hidesAtZero' => array('type' => 'boolean', 'default' => true), 'visibility' => array('type' => 'string', 'default' => ''), 'shell' => array('type' => 'object'), 'role' => array('type' => 'string', 'default' => ''), 'ariaLive' => array('type' => 'string', 'default' => ''), 'ariaAtomic' => array('type' => 'string', 'default' => ''));
        $editor = EditorAsset::load('collection-filter/index.js');
        $view = <<<'JS'
import { getContext, getElement, store } from '@wordpress/interactivity';

const namespace = __STORE__;
const choice = () => {
    const context = getContext( namespace );
    return context.choiceIndex === context.category ? context.active : context.inactive;
};

// Read the owner-edited native content, including collapsed answers, while
// excluding only zero-font aria-hidden decorations such as core's toggle glyph.
export function refresh( root, context ) {
    if ( context.mode === 'table-expansion' ) {
        // Native table rows have no saved marker classes. The capture proves a prefix in table order.
        const tables = root.querySelectorAll( 'table' );
        const body = tables.length === 1 && tables[ 0 ].tBodies.length === 1 ? tables[ 0 ].tBodies[ 0 ] : null;
        const button = root.querySelector( 'button[data-wp-bind--aria-expanded="' + namespace + '::state.choicePressed"]' );
        if ( ! button ) return;
        if ( ! body || body.rows.length !== context.items.length ) {
            button.hidden = true;
            return;
        }
        // core/table discards the original tbody ID when it saves the cells.
        const id = button.getAttribute( 'aria-controls' );
        if ( id && ! /\s/.test( id ) && ! body.id && ! document.getElementById( id ) ) body.id = id;
        Array.from( body.rows ).forEach( ( row, index ) => {
            row.hidden = ! context.items[ index ].categories.includes( context.category );
        } );
        return;
    }
    const query = ( context.query || '' ).toLowerCase();
    const finite = context.mode === 'category-or-global-search';
    const globalSearch = ( finite || context.mode === 'captured-union' ) && query !== '';
    const strip = root.querySelector( '[data-wp-bind--hidden$="::state.choicesHidden"]' );
    if ( strip ) strip.hidden = globalSearch;
    const markers = globalSearch ? ( context.order || [] ) : ( finite ? ( ( context.categoryOrders || [] )[ context.category ] || [] ) : [] );
    if ( markers.length ) arrange( root, context, markers );
    let count = 0;
    for ( const item of context.items || [] ) {
        for ( const node of root.querySelectorAll( '.' + item.marker ) ) {
            const show = globalSearch ? text( node ).includes( query ) : item.categories.includes( context.category ) && ( finite || text( node ).includes( query ) );
            node.hidden = ! show;
            if ( show ) count++;
        }
    }
    if ( context.matchCount !== count ) context.matchCount = count;
    const empty = root.querySelector( '[data-wp-bind--hidden$="::state.hasMatches"]' );
    if ( empty ) empty.hidden = count > 0;
    applyStatus( root, count, context.query || '', globalSearch );
}

const writeStatus = ( label, count, raw ) => {
    const template = label.getAttribute( '__STATUS_TEMPLATE__' );
    if ( ! template ) return;
    const text = template.split( '{count}' ).join( String( count ) ).split( '{query}' ).join( raw );
    if ( ! label.children.length ) {
        label.textContent = text;
        return;
    }
    let node = null;
    for ( const child of label.childNodes ) if ( child.nodeType === 3 && child.textContent.trim() ) node = child;
    if ( node ) node.textContent = text;
};

const applyStatus = ( root, count, raw, searching ) => {
    for ( const node of root.querySelectorAll( '[data-wp-bind--hidden$="::state.statusHidden"]' ) ) {
        const hideZero = node.getAttribute( 'data-blocks-engine-status-hide-zero' ) === 'true';
        node.hidden = ! searching || ( count === 0 && hideZero );
        if ( node.hidden ) continue;
        if ( node.hasAttribute( '__STATUS_TEMPLATE__' ) ) writeStatus( node, count, raw );
        node.querySelectorAll( '[__STATUS_TEMPLATE__]' ).forEach( ( label ) => writeStatus( label, count, raw ) );
    }
};

const text = ( node ) => {
    const walker = document.createTreeWalker( node, NodeFilter.SHOW_TEXT );
    const parts = [];
    while ( walker.nextNode() ) {
        const parent = walker.currentNode.parentElement;
        if ( parent?.closest( '[aria-hidden="true"]' ) && parseFloat( getComputedStyle( parent ).fontSize ) === 0 ) continue;
        parts.push( walker.currentNode.textContent );
    }
    return parts.join( ' ' ).replace( /\s+/g, ' ' ).trim().toLowerCase();
};

const arrange = ( root, context, markers ) => {
    const parent = root.querySelector( '.' + markers[ 0 ] )?.parentNode;
    if ( ! parent ) return;
    for ( const marker of markers ) {
        const node = root.querySelector( '.' + marker );
        if ( node && node.parentNode === parent ) parent.appendChild( node );
    }
    for ( const item of context.items || [] ) {
        if ( markers.includes( item.marker ) ) continue;
        const node = root.querySelector( '.' + item.marker );
        if ( node && node.parentNode === parent ) parent.appendChild( node );
    }
};

const css = ( styles ) => Object.entries( styles || {} ).map( ( [ key, value ] ) => {
    let property = key.startsWith( '--' ) ? key
        : key === 'cssFloat' ? 'float' : key.replace( /[A-Z]/g, ( letter ) => '-' + letter.toLowerCase() );
    if ( /^ms[A-Z]/.test( key ) ) property = '-' + property;
    return property + ':' + value;
} ).join( ';' );

store( namespace, {
    actions: {
        query( event ) {
            const context = getContext( namespace );
            context.query = event.target.value;
            if ( context.mode === 'captured-union' && context.query === '' ) context.category = 0;
        },
        choose() {
            const context = getContext( namespace );
            context.category = context.mode === 'table-expansion' && context.category === context.choiceIndex
                ? 0 : context.choiceIndex;
            if ( context.mode === 'captured-union' ) context.query = '';
        },
        chooseKey( event ) {
            if ( event.key !== 'Enter' && event.key !== ' ' ) return;
            const tag = ( event.currentTarget && event.currentTarget.tagName || '' ).toLowerCase();
            if ( tag === 'button' ) return;
            event.preventDefault();
            const context = getContext( namespace );
            context.category = context.choiceIndex;
            if ( context.mode === 'captured-union' ) context.query = '';
        },
    },
    state: {
        get choiceClass() { return choice()?.className || null; },
        get choiceStyle() { return css( choice()?.style ) || null; },
        get choicePressed() {
            const context = getContext( namespace );
            return String( context.choiceIndex === context.category );
        },
        get choiceSelected() { return choice()?.selected ?? null; },
        get choiceDataState() { return choice()?.dataState ?? null; },
        get choiceTabIndex() {
            const value = choice()?.tabIndex;
            return Number.isInteger( value ) ? String( value ) : null;
        },
        get choicesHidden() {
            const context = getContext( namespace );
            return context.mode === 'category-or-global-search' && ( context.query || '' ) !== '';
        },
        get hasMatches() { return getContext( namespace ).matchCount > 0; },
        get statusHidden() {
            const context = getContext( namespace );
            const searching = context.mode === 'category-or-global-search' && ( context.query || '' ) !== '';
            return ! searching || context.matchCount === 0;
        },
    },
    callbacks: {
        init() {
            const root = getElement().ref;
            const field = root.querySelector( '[data-wp-on--input="' + namespace + '::actions.query"]' );
            if ( field ) getContext( namespace ).query = field.value;
        },
        refresh() { refresh( getElement().ref, getContext( namespace ) ); },
    },
} );
JS;
        $sharedPlaceholders = array(
            '__STORE__' => json_encode($store, JSON_THROW_ON_ERROR),
            '__STATUS_TEMPLATE__' => CaptureEvidence::STATUS_TEMPLATE,
            '__STATE_COLOR__' => StateColorOwnership::STATE,
            '__RESTING_COLOR__' => StateColorOwnership::RESTING,
        );
        $editor = EditorScript::bind($editor, $name, $attributes, $sharedPlaceholders + array(
            '__ROLE__' => json_encode($local, JSON_THROW_ON_ERROR),
        ), jsonBlockName: true);
        $json = array('apiVersion' => 3, 'name' => $name, 'title' => match ($local) { self::ROOT => 'Filtered Collection', self::FIELD => 'Collection Search Field', self::CHOICE => 'Collection Category', self::CHOICES => 'Collection Categories', self::STATUS => 'Collection Status', default => 'Collection Empty State' }, 'category' => 'widgets', 'editorScript' => 'file:./index.js', 'attributes' => $attributes, 'supports' => array('html' => false, 'customClassName' => false, 'interactivity' => true));
        $definition = array('name' => $local, 'block_json' => $json, 'assets' => array('index.js' => $editor), 'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element')));
        if (self::ROOT === $local) {
            $definition['block_json']['viewScriptModule'] = 'file:./view.js';
            $definition['block_json']['style'] = 'file:./style.css';
            $definition['assets']['style.css'] = '.blocks-engine-collection-scope [hidden]{display:none!important}';
            $definition['view_js'] = strtr($view, $sharedPlaceholders);
            $definition['script_dependencies']['view.js'] = array('@wordpress/interactivity');
        }
        return $definition;
    }

    public function opening(array $attrs, string $local, string $namespace): string
    {
        $store = $namespace . '/' . self::ROOT;
        $html = array('class' => $attrs['className'] ?? '', 'id' => $attrs['anchor'] ?? '', 'style' => $this->style($attrs['sourceStyle'] ?? array()));
        $tag = 'div';
        if (self::ROOT === $local) {
            $tag = $attrs['tagName'] ?? 'div';
            $html['class'] = trim($html['class'] . ' blocks-engine-collection-scope');
            $html['data-wp-interactive'] = $store;
            $html['data-wp-context'] = json_encode(array('query' => '', 'category' => $attrs['initialCategory'] ?? 0, 'items' => $attrs['items'] ?? array(), 'matchCount' => count($attrs['items'] ?? array()), 'mode' => $attrs['mode'] ?? 'category-and-query', 'order' => $attrs['order'] ?? array(), 'categoryOrders' => $attrs['categoryOrders'] ?? array()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $html['data-wp-init'] = 'callbacks.init';
            $html['data-wp-watch'] = 'callbacks.refresh';
        } elseif (self::FIELD === $local) {
            $tag = 'input';
            $html += array('type' => $attrs['inputType'] ?? 'search', 'placeholder' => $attrs['placeholder'] ?? '', 'aria-label' => $attrs['ariaLabel'] ?? '', 'value' => $attrs['value'] ?? '', 'data-wp-on--input' => $store . '::actions.query');
        } elseif (self::CHOICE === $local) {
            $tag = in_array($attrs['tagName'] ?? 'button', array('button', 'div', 'span'), true) ? ($attrs['tagName'] ?? 'button') : 'button';
            $state = !empty($attrs['initial']) ? $attrs['active'] : $attrs['inactive'];
            $html['class'] = $state['className'] ?? '';
            $html['style'] = $this->style($state['style'] ?? array());
            $html['aria-label'] = $attrs['ariaLabel'] ?? '';
            if (in_array($attrs['role'] ?? '', array('tab', 'button'), true)) $html['role'] = $attrs['role'];
            if (is_int($attrs['tabIndex'] ?? null)) $html['tabindex'] = (string) $attrs['tabIndex'];
            if (!empty($attrs['ariaControls'])) $html['aria-controls'] = $attrs['ariaControls'];
            $aria = !empty($state['expansion']) ? 'aria-expanded' : 'aria-pressed';
            $html += array($aria => !empty($attrs['initial']) ? 'true' : 'false', 'aria-selected' => $state['selected'] ?? '', 'data-state' => $state['dataState'] ?? '', 'data-wp-context' => json_encode(array('choiceIndex' => $attrs['index'], 'active' => $attrs['active'], 'inactive' => $attrs['inactive']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'data-wp-on--click' => $store . '::actions.choose');
            if ('button' !== $tag) $html['data-wp-on--keydown'] = $store . '::actions.chooseKey';
            $html += array('data-wp-bind--class' => $store . '::state.choiceClass', 'data-wp-bind--style' => $store . '::state.choiceStyle', 'data-wp-bind--' . $aria => $store . '::state.choicePressed', 'data-wp-bind--aria-selected' => $store . '::state.choiceSelected', 'data-wp-bind--data-state' => $store . '::state.choiceDataState');
            if (is_int($attrs['active']['tabIndex'] ?? null) || is_int($attrs['inactive']['tabIndex'] ?? null)) $html['data-wp-bind--tabindex'] = $store . '::state.choiceTabIndex';
            if ('button' === $tag) $html['type'] = 'button';
        } elseif (self::CHOICES === $local) {
            $tag = in_array($attrs['tagName'] ?? 'div', array('div', 'nav', 'section'), true) ? $attrs['tagName'] : 'div';
            if (!empty($attrs['ariaLabel'])) $html += array('role' => 'group', 'aria-label' => $attrs['ariaLabel']);
            $html['data-wp-bind--hidden'] = $store . '::state.choicesHidden';
        } else {
            $html['hidden'] = true;
            $html['data-wp-bind--hidden'] = $store . '::state.hasMatches';
        }
        $output = '<' . $tag;
        foreach ($html as $key => $value) {
            if (true === $value) $output .= ' ' . $key;
            elseif ('' !== $value && null !== $value) $output .= ' ' . $key . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            elseif ('value' === $key && self::FIELD === $local) $output .= ' value=""';
        }
        return $output . ('input' === $tag ? '/>' : '>');
    }

    public function sourceStyle(string $style): array
    {
        $result = array();
        foreach (CssRuleAnalyzer::declarationList($style) as ['name' => $property, 'value' => $value]) {
            if (1 !== preg_match('/^(?:--[A-Za-z0-9_-]+|[a-z-]+)$/', $property) || '' === $value || str_contains($value, '!important')) continue;
            $key = str_starts_with($property, '--') ? $property : preg_replace_callback('/-([a-z])/', static fn ($match): string => strtoupper($match[1]), $property);
            if (str_starts_with($property, '-ms-')) $key = lcfirst($key);
            if ('float' === $property) $key = 'cssFloat';
            $result[$key] = $value;
        }
        return $result;
    }

    private function style(array $style): string
    {
        $parts = array();
        foreach ($style as $key => $value) {
            $property = str_starts_with($key, '--') ? $key : preg_replace_callback('/[A-Z]/', static fn ($match): string => '-' . strtolower($match[0]), $key);
            if ('cssFloat' === $key) $property = 'float';
            if (1 === preg_match('/^ms[A-Z]/', $key)) $property = '-' . $property;
            $parts[] = $property . ':' . $value;
        }
        return implode(';', $parts);
    }

    public function statusAttributes(DOMElement $element): ?array
    {
        $shell = $this->statusShell($element);
        if (null === $shell) return null;
        $template = null;
        $binds = 0;
        $walk = static function (array $node) use (&$walk, &$template, &$binds): void {
            if (!empty($node['bind'])) {
                $template = $node['template'];
                $binds++;
            }
            foreach ($node['children'] as $child) $walk($child);
        };
        $walk($shell);
        if (1 !== $binds || !is_string($template) || '' === $template) return null;
        $boundEmpty = 'empty' === $element->getAttribute('data-blocks-engine-status-bound');
        $attrs = array('tagName' => $shell['tag'], 'template' => $template, 'hidesAtZero' => !$boundEmpty, 'shell' => $this->publicShell($shell), 'role' => $shell['role'], 'ariaLive' => $shell['ariaLive'], 'ariaAtomic' => $shell['ariaAtomic']);
        if ($boundEmpty) $attrs['visibility'] = 'empty';
        if ('' !== $shell['className']) $attrs['className'] = $shell['className'];
        if ('' !== $shell['id']) $attrs['anchor'] = $shell['id'];
        if ($shell['style']) $attrs['sourceStyle'] = $shell['style'];
        return $attrs;
    }

    public function statusMarkup(array $attrs, string $namespace): string
    {
        $shell = $attrs['shell'] ?? null;
        if (!is_array($shell) || !is_string($attrs['template'] ?? null)) return '';
        return $this->renderStatus($shell, (string) $attrs['template'], true, true === ($attrs['hidesAtZero'] ?? null), 'empty' === ($attrs['visibility'] ?? ''), $namespace . '/' . self::ROOT);
    }

    private function statusShell(DOMElement $element, int $depth = 0): ?array
    {
        $tag = strtolower($element->tagName);
        if ($depth > 6 || !in_array($tag, array('div', 'span', 'p', 'output'), true)) return null;
        $own = '';
        $children = array();
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $own .= $child->textContent;
                continue;
            }
            if (!$child instanceof DOMElement) return null;
            $nested = $this->statusShell($child, $depth + 1);
            if (null === $nested) return null;
            $children[] = $nested;
        }
        $own = trim(preg_replace('/\s+/u', ' ', $own) ?? '');
        $bind = $element->hasAttribute(CaptureEvidence::STATUS_TEMPLATE);
        $templateAttr = $bind ? $element->getAttribute(CaptureEvidence::STATUS_TEMPLATE) : '';
        $zero = 'empty' === $element->getAttribute('data-blocks-engine-status-bound') ? str_replace('{count}', '0', $templateAttr) : '';
        if ($bind && $own !== $templateAttr && $own !== $zero) return null;
        if ($bind && $children) return null;
        $hidden = $element->getAttribute('aria-hidden');
        return array('tag' => $tag, 'className' => $element->getAttribute('class'), 'id' => $element->getAttribute('id'), 'role' => $element->getAttribute('role'), 'ariaLive' => $element->getAttribute('aria-live'), 'ariaAtomic' => $element->getAttribute('aria-atomic'), 'ariaHidden' => in_array($hidden, array('true', 'false'), true) ? $hidden : '', 'hook' => $element->getAttribute('data-hook'), 'style' => $this->sourceStyle($element->getAttribute('style')), 'bind' => $bind, 'template' => $bind ? $element->getAttribute(CaptureEvidence::STATUS_TEMPLATE) : '', 'text' => $bind ? '' : $own, 'children' => $children);
    }

    private function publicShell(array $shell): array
    {
        $public = $shell;
        unset($public['template']);
        $public['children'] = array_map(fn (array $child): array => $this->publicShell($child), $shell['children']);
        return $public;
    }

    private function renderStatus(array $node, string $template, bool $root, bool $hideZero, bool $boundEmpty, string $store): string
    {
        $tag = in_array($node['tag'] ?? '', array('div', 'span', 'p', 'output'), true) ? $node['tag'] : 'div';
        $attrs = array();
        if ('' !== ($node['className'] ?? '')) $attrs['class'] = $node['className'];
        if ('' !== ($node['id'] ?? '')) $attrs['id'] = $node['id'];
        $style = $this->style(ArrayField::array($node, 'style'));
        if ('' !== $style) $attrs['style'] = $style;
        if ('' !== ($node['role'] ?? '')) $attrs['role'] = $node['role'];
        if ('' !== ($node['ariaLive'] ?? '')) $attrs['aria-live'] = $node['ariaLive'];
        if ('' !== ($node['ariaAtomic'] ?? '')) $attrs['aria-atomic'] = $node['ariaAtomic'];
        if (in_array($node['ariaHidden'] ?? '', array('true', 'false'), true)) $attrs['aria-hidden'] = $node['ariaHidden'];
        if ('' !== ($node['hook'] ?? '')) $attrs['data-hook'] = $node['hook'];
        if ($root && $boundEmpty) $attrs['data-blocks-engine-status-bound'] = 'empty';
        elseif ($root) {
            $attrs['hidden'] = true;
            if ($hideZero) $attrs['data-blocks-engine-status-hide-zero'] = 'true';
            $attrs['data-wp-bind--hidden'] = $store . '::state.statusHidden';
        }
        if (!empty($node['bind'])) $attrs[CaptureEvidence::STATUS_TEMPLATE] = $template;
        $html = '<' . $tag;
        foreach ($attrs as $key => $value) {
            if (true === $value) $html .= ' ' . $key;
            else $html .= ' ' . $key . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $html .= '>';
        if (!empty($node['bind'])) $html .= htmlspecialchars($boundEmpty ? str_replace('{count}', '0', $template) : $template, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        else {
            if ('' !== ($node['text'] ?? '')) $html .= htmlspecialchars((string) $node['text'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            foreach ($node['children'] ?? array() as $child) if (is_array($child)) $html .= $this->renderStatus($child, $template, false, false, false, $store);
        }
        return $html . '</' . $tag . '>';
    }
}
