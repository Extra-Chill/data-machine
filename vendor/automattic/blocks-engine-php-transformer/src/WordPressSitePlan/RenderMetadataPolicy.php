<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** @internal Shared policy for generated render filters. */
final class RenderMetadataPolicy
{
    public const PASSIVE_DATA = 'data-(?!wp-)[a-z0-9_.:-]+';
    public const ROUTE_ATTRIBUTES = '/^(?:class|style|aria-current|data-(?!wp-|blocks-engine-)[a-z0-9_.:-]+)$/D';

    public static function source(): string
    {
        return strtr(<<<'PHP'
$blocks_engine_group_tag = static fn ( $tag ): bool => in_array( $tag, __GROUP_TAGS__, true );
$blocks_engine_attribute = static function ( $name, array $fixed = array(), bool $data = false, bool $aria = false, bool $engine = false ): bool {
    if ( ! is_string( $name ) || str_starts_with( strtolower( $name ), 'data-wp-' ) ) return false;
    if ( in_array( $name, $fixed, true ) ) return true;
    if ( $aria && preg_match( '/^aria-[a-z0-9-]+$/D', $name ) ) return true;
    return $data && ( $engine || ! str_starts_with( $name, 'data-blocks-engine-' ) ) && 1 === preg_match( '/^__PASSIVE_DATA__$/D', $name );
};
$blocks_engine_route_attribute = static fn ( $name ): bool => is_string( $name ) && 1 === preg_match( __ROUTE_ATTRIBUTES__, $name );
PHP, array('__GROUP_TAGS__' => var_export(RenderMetadataVocabulary::GROUP_TAGS, true), '__PASSIVE_DATA__' => self::PASSIVE_DATA, '__ROUTE_ATTRIBUTES__' => var_export(self::ROUTE_ATTRIBUTES, true)));
    }
}
