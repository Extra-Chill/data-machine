<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Stylesheets no view loads.
 *
 * Delivery replaces a captured sheet where it can: every document that links
 * it may load a route copy instead, or an identical sheet another device
 * brought. A sheet replaced on every view still has its row, which owns those
 * documents' places in the cascade, but its bytes would only sit in the theme.
 */
final class UndeliveredStylesheets
{
    /**
     * Tokens of the stylesheets neither the theme bootstrap nor anything else
     * the plan ships names. A document's own link does not count: the
     * bootstrap has already decided what that document loads.
     *
     * @param array<string,mixed> $plan
     * @return array<string,true>
     */
    public static function tokens(array $plan): array
    {
        // An unread script could load any theme file by its address.
        if ('proven' !== ($plan['reference_semantics']['dynamic_script_references'] ?? null)) return array();
        $bootstrap = array_column($plan['writes'], null, 'target_path')[$plan['theme']['bootstrap'] ?? '']['payload']['data'] ?? null;
        if (!is_string($bootstrap)) return array();
        preg_match_all("~'([^'\\\\]+\\.css)'~i", $bootstrap, $matches);
        $loaded = array_fill_keys(array_map('rawurldecode', $matches[1]), true);
        $declared = array_column($plan['runtime_declarations'], 'source_path', 'source_path');
        $candidates = array();
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || isset($loaded[$asset['target_path']]) || isset($declared[$asset['source_path']])) continue;
            $candidates[$asset['target_path']] = $asset['token'];
        }
        if (array() === $candidates) return array();
        $imports = array();
        $named = self::named((string) json_encode(array($plan['runtime_declarations'], $plan['runtime_records'] ?? array(), $plan['runtime_entity_records'], $plan['theme']), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        foreach ($plan['pages'] as $page) $named += self::named((string) ($page['canonical_block_markup'] ?? ''));
        foreach ($plan['writes'] as $write) {
            if ('utf8' !== ($write['payload']['encoding'] ?? null)) continue;
            $names = self::named((string) $write['payload']['data']);
            if (isset($candidates[$write['target_path']])) $imports[$candidates[$write['target_path']]] = $names;
            else $named += $names;
        }
        // A sheet that stays keeps the sheets it imports.
        $unloaded = array_fill_keys($candidates, true);
        for ($kept = array_intersect_key($unloaded, $named); array() !== $kept; $kept = array_intersect_key($unloaded, $named)) {
            $unloaded = array_diff_key($unloaded, $kept);
            $named = array_replace(array(), ...array_values(array_intersect_key($imports, $kept)));
        }
        return $unloaded;
    }

    /** @return array<string,true> The asset tokens a text names. */
    private static function named(string $text): array
    {
        $names = array();
        for ($offset = 0; false !== ($start = strpos($text, WordPressSitePlan::TOKEN_PREFIX, $offset));) {
            $offset = $start + strlen(WordPressSitePlan::TOKEN_PREFIX);
            $end = strpos($text, '}}', $offset);
            if (false === $end) break;
            $names[substr($text, $offset, $end - $offset)] = true;
        }
        return $names;
    }
}
