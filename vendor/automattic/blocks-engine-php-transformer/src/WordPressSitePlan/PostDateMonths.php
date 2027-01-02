<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * The abbreviated month names the source writes in its posts' own dates.
 * WordPress abbreviates a month its own way ("Jan" where a French page writes
 * "janv."), so a dynamic post date would not read as the source's.
 */
final class PostDateMonths
{
    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,string> $markup Source block markup by source path.
     * @return array<int|string,string> Written name by two-digit month, without those written in two ways.
     */
    public static function written(array $pages, array $markup): array
    {
        $names = array();
        foreach ($pages as $page) {
            $published = $page['publication_local_time'] ?? $page['publication_timestamp'] ?? null;
            if ('post' !== ($page['post_type'] ?? null) || !is_string($published)) continue;
            preg_match_all('/>([^<>]*\d[^<>]*)</', $markup[$page['source_path'] ?? ''] ?? '', $texts);
            foreach (array_unique($texts[1]) as $text) {
                if (strlen($text) > 120) continue;
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!str_contains(PublicationDate::ownFormat($text, $page) ?? '', 'M')) continue;
                // Beside its month a date names only a weekday, which comes first, or "de".
                preg_match_all('/[\p{L}\p{M}]{3,}/u', $text, $words);
                if (array() !== $words[0]) $names[substr($published, 5, 2)][$words[0][count($words[0]) - 1]] = true;
            }
        }
        ksort($names);
        $written = array();
        foreach ($names as $month => $forms) {
            $name = (string) array_key_first($forms);
            // WordPress already prints the English names.
            if (1 === count($forms) && $name !== gmdate('M', (int) gmmktime(0, 0, 0, (int) $month, 1, 2001))) $written[$month] = $name;
        }
        return $written;
    }

    /**
     * Theme source printing the written names. Each applies only while it
     * abbreviates the site language's own month name.
     *
     * @param array<int|string,string> $names
     */
    public static function bootstrap(array $names): string
    {
        return str_replace('__MONTHS__', BootstrapData::literal($names), <<<'PHP'
add_action( 'init', static function (): void {
    global $wp_locale;
    if ( is_admin() || ! $wp_locale instanceof WP_Locale ) return;
    foreach ( __MONTHS__ as $month => $written ) {
        $name = $wp_locale->month[ zeroise( $month, 2 ) ] ?? '';
        if ( 0 === stripos( $name, $written ) ) $wp_locale->month_abbrev[ $name ] = $written;
    }
} );
PHP);
    }
}
