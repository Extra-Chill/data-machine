<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Fills a generated block's editor script template. */
final class EditorScript
{
    private const SHARED_HELPERS = array(
        '/* __ESCAPE_ATTRIBUTE__ */' => 'shared/escape-attribute.js',
        '/* __SAFE_URL__ */' => 'shared/safe-url.js',
        '/* __PASSIVE_ICON__ */' => 'shared/passive-icon.js',
        '/* __STYLE_OBJECT__ */' => 'shared/style-object.js',
    );

    /**
     * Inlines shared helpers into the template before binding block data.
     * Replaces the single-quoted `'__BLOCK_NAME__'` literal, then binds any
     * attribute schema and extra placeholders in order.
     *
     * @param array<string, mixed>  $attributes
     * @param array<string, string> $placeholders
     * @param bool $jsonBlockName Preserve legacy JSON quoting and slash escaping in collection-filter assets.
     */
    public static function bind(
        string $script,
        string $blockName,
        array $attributes = array(),
        array $placeholders = array(),
        int $attributeJsonFlags = JSON_UNESCAPED_SLASHES,
        bool $jsonBlockName = false
    ): string {
        $helpers = array();
        foreach ( self::SHARED_HELPERS as $marker => $path ) {
            if ( str_contains($script, $marker) ) {
                $helpers[$marker] = EditorAsset::load($path);
            }
        }
        $script = strtr($script, $helpers);

        $replacements = array("'__BLOCK_NAME__'" => $jsonBlockName ? json_encode($blockName, JSON_THROW_ON_ERROR) : "'" . $blockName . "'");
        if ( str_contains($script, '__BLOCK_ATTRIBUTES__') ) {
            $replacements['__BLOCK_ATTRIBUTES__'] = json_encode($attributes, JSON_THROW_ON_ERROR | $attributeJsonFlags);
        }
        if ( str_contains($script, '__PASSIVE_ICON_POLICY__') ) {
            $replacements['__PASSIVE_ICON_POLICY__'] = PassiveIcon::editorPolicy();
        }
        $replacements += $placeholders;

        return str_replace(
            array_keys($replacements),
            array_values($replacements),
            $script
        );
    }
}
