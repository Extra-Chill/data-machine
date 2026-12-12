<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\PassiveIcon;

/**
 * Builds an editable companion block that copies authored text to the clipboard.
 */
final class CopyToClipboardBlockGenerator
{
    public const LOCAL_NAME = 'copy-to-clipboard';

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Copy to Clipboard',
            'category' => 'widgets',
            'description' => 'An editable control that copies authored text to the clipboard.',
            'editorScript' => 'file:./index.js',
            'viewScript' => 'file:./view.js',
            'style' => 'file:./style.css',
            'attributes' => array(
                'id' => array( 'type' => 'string', 'default' => '' ),
                'ariaLabel' => array( 'type' => 'string', 'default' => '' ),
                'className' => array( 'type' => 'string', 'default' => '' ),
                'style' => array( 'type' => 'string', 'default' => '' ),
                'label' => array( 'type' => 'string', 'default' => '' ),
                'copyText' => array( 'type' => 'string', 'default' => '' ),
                'iconHtml' => array( 'type' => 'string', 'default' => '' ),
                'copiedAnnouncement' => array( 'type' => 'string', 'default' => 'Copied' ),
            ),
            'supports' => array( 'html' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load(self::LOCAL_NAME . '/index.js');

        $style = '.blocks-engine-copy-to-clipboard__status{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}';

        return array(
            'index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes']),
            'style.css' => $style,
        );
    }

    /** @param array<string, mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $markup = '<button type="button"';
        $ariaLabel = (string) ($attrs['ariaLabel'] ?? '');
        $label = (string) ($attrs['label'] ?? '');
        if ( '' === $ariaLabel ) {
            $ariaLabel = '' !== $label ? $label : 'Copy';
        }
        foreach ( array( 'id' => (string) ($attrs['id'] ?? ''), 'ariaLabel' => $ariaLabel, 'className' => (string) ($attrs['className'] ?? ''), 'style' => (string) ($attrs['style'] ?? '') ) as $key => $value ) {
            if ( '' !== $value ) {
                $markup .= ' ' . ( 'className' === $key ? 'class' : ( 'ariaLabel' === $key ? 'aria-label' : $key ) ) . '="' . $escape($value) . '"';
            }
        }
        $announcement = (string) ($attrs['copiedAnnouncement'] ?? '');
        if ( '' === $announcement ) {
            $announcement = 'Copied';
        }
        $icon = $this->safeIcon((string) ($attrs['iconHtml'] ?? ''));
        $escapedLabel = $escape($label);

        return $markup
            . ' data-blocks-engine-copy="true"'
            . ' data-blocks-engine-copy-text="' . $escape($attrs['copyText'] ?? '') . '"'
            . ' data-blocks-engine-copy-announcement="' . $escape($announcement) . '">'
            . $icon
            . ( '' !== $icon && '' !== $escapedLabel ? ' ' : '' )
            . $escapedLabel
            . '<span class="blocks-engine-copy-to-clipboard__status" aria-live="polite"></span></button>';
    }

    public function safeIcon(string $html): string
    {
        return PassiveIcon::sanitize($html, allowImage: true);
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        $view = <<<'JS'
( function() {
    function announce( button, message ) {
        var status = button.querySelector( '.blocks-engine-copy-to-clipboard__status' );
        if ( status ) {
            status.textContent = message;
        }
    }
    function copyText( text ) {
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            return navigator.clipboard.writeText( text );
        }
        return new Promise( function( resolve, reject ) {
            var input = document.createElement( 'textarea' );
            input.value = text;
            input.setAttribute( 'readonly', '' );
            input.style.position = 'fixed';
            input.style.left = '-9999px';
            document.body.appendChild( input );
            input.select();
            try {
                document.execCommand( 'copy' ) ? resolve() : reject( new Error( 'copy failed' ) );
            } catch ( error ) {
                reject( error );
            }
            document.body.removeChild( input );
        } );
    }
    function mount( button ) {
        if ( button.dataset.blocksEngineCopyMounted ) {
            return;
        }
        button.dataset.blocksEngineCopyMounted = 'true';
        button.addEventListener( 'click', function( event ) {
            event.preventDefault();
            var text = button.getAttribute( 'data-blocks-engine-copy-text' ) || '';
            var announcement = button.getAttribute( 'data-blocks-engine-copy-announcement' ) || 'Copied';
            copyText( text ).then( function() {
                announce( button, announcement );
                window.setTimeout( function() { announce( button, '' ); }, 2000 );
            } );
        } );
    }
    function mountAll() {
        document.querySelectorAll( '[data-blocks-engine-copy="true"]' ).forEach( mount );
    }
    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', mountAll );
    } else {
        mountAll();
    }
} )();
JS;

        return array(
            'name' => self::LOCAL_NAME,
            'block_json' => $this->blockJson($namespace),
            'script_dependencies' => array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ) ),
            'assets' => $this->assets($namespace),
            'view_js' => $view,
        );
    }
}
