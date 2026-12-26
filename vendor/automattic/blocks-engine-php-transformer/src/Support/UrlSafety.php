<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** @internal */
final class UrlSafety
{
    /** WordPress core's wp_allowed_protocols() list. */
    private const WORDPRESS_PROTOCOLS = array(
        'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs',
        'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel',
        'fax', 'xmpp', 'webcal', 'urn',
    );

    public static function sanitize(string $url, bool $formAction = false, bool $wordpressProtocols = false): string
    {
        if ( 1 !== preg_match('//u', $url) ) {
            return '';
        }
        $url = self::stripControls($url);
        // Validate both forms, but keep literal character references in paths
        // and queries. Only markup-sourced block attributes are entity-decoded.
        $allowed = $formAction ? array( 'http', 'https' ) : ($wordpressProtocols ? self::WORDPRESS_PROTOCOLS : array( 'http', 'https', 'mailto', 'tel' ));
        return self::allowsScheme($url, $allowed) && self::allowsScheme(self::canonicalize($url), $allowed) ? $url : '';
    }

    /** @param list<string> $allowed */
    private static function allowsScheme(string $url, array $allowed): bool
    {
        if ( 1 !== preg_match('/^([a-z][a-z0-9+.-]*):/i', str_replace(' ', '', $url), $match) ) {
            return true;
        }
        return 0 === strncasecmp($url, $match[0], strlen($match[0])) && in_array(strtolower($match[1]), $allowed, true);
    }

    private static function stripControls(string $url): string
    {
        return trim(preg_replace('/[\x00-\x1f\x7f]/', '', $url) ?? '', ' ');
    }

    public static function canonicalize(string $url): string
    {
        do {
            $previous = $url;
            // PHP's entity decoder leaves some numeric control references intact.
            $url = preg_replace_callback('/&#(?:([0-9]+)|x([a-f0-9]+));/i', static function (array $match): string {
                $code = isset($match[2]) ? hexdec($match[2]) : (int) $match[1];
                return $code < 32 || 127 == $code ? '' : $match[0];
            }, $url) ?? '';
            $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = self::stripControls($url);
        } while ( $url !== $previous );

        return 1 === preg_match('//u', $url) ? $url : '';
    }
}
