<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Path;

/**
 * Derives WordPress public slugs and ASCII-only identities from path segments.
 *
 * Both share the existing accent and separator folding. Public slugs retain
 * UTF-8 as lowercase percent octets; ASCII identities keep the legacy fold
 * and deterministic fallback token.
 */
final class RouteSlug
{
    /** Marks a segment that folds to an empty ASCII identity. */
    private const DERIVED_TOKEN_PREFIX = 'segment-';
    private const DERIVED_TOKEN_LENGTH = 12;
    private const WORDPRESS_SLUG_LENGTH = 200;

    /** Fold an internal identity under the legacy ASCII grammar. */
    public static function segment(string $segment): string
    {
        return self::fold($segment, false);
    }

    /**
     * The slug of a name whose own slashes split its URL into segments, or null.
     * "Ribbon 5000/Roll" at "/ribbons/ribbon-5000/roll" is "ribbon-5000-roll":
     * the trailing segments must spell the name's slash-separated parts exactly.
     *
     * @param list<string> $segments Raw URL path segments.
     */
    public static function slashedName(array $segments, string $name): ?string
    {
        $parts = explode('/', $name);
        if (count($parts) < 2 || count($segments) < count($parts)) return null;
        $tail = array_map(rawurldecode(...), array_slice($segments, -count($parts)));
        $spelling = static fn (string $value): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(self::removeAccents($value), 'UTF-8'));
        foreach ($parts as $index => $part) {
            if ('' === $spelling($part) || $spelling($part) !== $spelling($tail[$index])) return null;
        }
        return implode('-', array_map(self::segment(...), $tail));
    }

    /** Convert a canonical public route into a relative path for internal identities. */
    public static function identityPath(string $path): string
    {
        return implode('/', array_map(self::identitySegment(...), explode('/', trim($path, '/'))));
    }

    /** ASCII segments are already folded; Unicode segments use the legacy rule. */
    public static function identitySegment(string $slug): string
    {
        return str_contains($slug, '%') ? self::segment(rawurldecode($slug)) : $slug;
    }

    /** Fold a decoded source path segment into a public WordPress slug. */
    public static function publicSegment(string $segment): string
    {
        return self::fold($segment, true);
    }

    /** Check the stored spelling and byte limit of a WordPress public slug. */
    public static function isPublicSlug(string $slug): bool
    {
        return strlen($slug) <= self::WORDPRESS_SLUG_LENGTH && self::isPublicSegment($slug);
    }

    /** Terms retain their narrower ASCII grammar while permitting encoded UTF-8. */
    public static function isPublicTermSlug(string $slug): bool
    {
        return self::isPublicSlug($slug) && !str_contains($slug, '_') && !str_starts_with($slug, '-');
    }

    /** Check route segment spelling without imposing a storage length limit. */
    public static function isPublicSegment(string $segment): bool
    {
        return 1 === preg_match('/\A(?:[a-z0-9_-]|%[89a-f][0-9a-f])+\z/', $segment)
            && (!str_contains($segment, '%') || 1 === preg_match('//u', rawurldecode($segment)));
    }

    private static function fold(string $segment, bool $public): string
    {
        if ('' === $segment) return '';
        $folded = strtolower(self::removeAccents($segment));
        $folded = str_replace(array('.', "\u{00a0}", "\u{2011}", "\u{2013}", "\u{2014}"), '-', $folded);
        if ($public && preg_match('/[\x80-\xff]/', $folded) && preg_match('//u', $folded)) {
            // WordPress's save-context substitutions for non-ASCII punctuation,
            // spacing and formatting marks (sanitize_title_with_dashes()). Paths
            // are not HTML, and any literal '%' left after decoding is punctuation.
            $folded = mb_strtolower($folded, 'UTF-8');
            $folded = (string) preg_replace('/[\x{00ad}¡¿«»‹›‘’“”‚‛„‟•©®°…™´ˊ\x{0300}\x{0301}\x{0304}\x{030c}\x{0341}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{feff}\x{fffc}]/u', '', $folded);
            $folded = (string) preg_replace('/[\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}]/u', '-', $folded);
            $folded = str_replace('×', 'x', $folded);
            $folded = (string) preg_replace('/[^a-z0-9 _\x80-\xff-]/', '', $folded);
            $folded = self::encodeUtf8($folded);
            $folded = self::fitWordPressSlug($folded);
        } else {
            $folded = (string) preg_replace('/[^a-z0-9 _-]/', '', $folded);
        }
        $folded = (string) preg_replace('/\s+/', '-', $folded);
        $folded = trim((string) preg_replace('/-+/', '-', $folded), '-');
        return '' === $folded ? self::DERIVED_TOKEN_PREFIX . substr(hash('sha256', $segment), 0, self::DERIVED_TOKEN_LENGTH) : $folded;
    }

    /** Leave room for a collision suffix without cutting an encoded character. */
    public static function fitWordPressSlug(string $slug, string $suffix = ''): string
    {
        if (strlen($slug . $suffix) <= self::WORDPRESS_SLUG_LENGTH || !str_contains($slug, '%')) return $slug . $suffix;
        $slug = substr($slug, 0, self::WORDPRESS_SLUG_LENGTH - strlen($suffix));
        $slug = (string) preg_replace('/%(?:[0-9a-f])?$/D', '', $slug);
        while (1 !== preg_match('//u', rawurldecode($slug))) $slug = substr($slug, 0, -3);
        return rtrim($slug, '-') . $suffix;
    }

    /** Encode non-ASCII UTF-8 bytes only, as WordPress's utf8_uri_encode() does. */
    public static function encodeUtf8(string $value): string
    {
        return (string) preg_replace_callback('/[\x80-\xff]+/', static fn(array $bytes): string => strtolower(rawurlencode($bytes[0])), $value);
    }

    /**
     * WordPress `remove_accents()`, ported from `wp-includes/formatting.php`
     * minus its locale overrides and its ISO-8859-1 branch: a source path
     * segment reaching here is already the artifact's UTF-8 spelling, and a
     * non-UTF-8 byte is left for the caller to fold into a separator.
     */
    private static function removeAccents(string $text): string
    {
        if (!preg_match('/[\x80-\xff]/', $text) || !preg_match('//u', $text)) return $text;

        /** @var array<string,string>|null $chars */
        static $chars = null;
        if (null === $chars) $chars = array(
            // Decompositions for Latin-1 Supplement.
            'ª' => 'a',
            'º' => 'o',
            'À' => 'A',
            'Á' => 'A',
            'Â' => 'A',
            'Ã' => 'A',
            'Ä' => 'A',
            'Å' => 'A',
            'Æ' => 'AE',
            'Ç' => 'C',
            'È' => 'E',
            'É' => 'E',
            'Ê' => 'E',
            'Ë' => 'E',
            'Ì' => 'I',
            'Í' => 'I',
            'Î' => 'I',
            'Ï' => 'I',
            'Ð' => 'D',
            'Ñ' => 'N',
            'Ò' => 'O',
            'Ó' => 'O',
            'Ô' => 'O',
            'Õ' => 'O',
            'Ö' => 'O',
            'Ù' => 'U',
            'Ú' => 'U',
            'Û' => 'U',
            'Ü' => 'U',
            'Ý' => 'Y',
            'Þ' => 'TH',
            'ß' => 's',
            'à' => 'a',
            'á' => 'a',
            'â' => 'a',
            'ã' => 'a',
            'ä' => 'a',
            'å' => 'a',
            'æ' => 'ae',
            'ç' => 'c',
            'è' => 'e',
            'é' => 'e',
            'ê' => 'e',
            'ë' => 'e',
            'ì' => 'i',
            'í' => 'i',
            'î' => 'i',
            'ï' => 'i',
            'ð' => 'd',
            'ñ' => 'n',
            'ò' => 'o',
            'ó' => 'o',
            'ô' => 'o',
            'õ' => 'o',
            'ö' => 'o',
            'ø' => 'o',
            'ù' => 'u',
            'ú' => 'u',
            'û' => 'u',
            'ü' => 'u',
            'ý' => 'y',
            'þ' => 'th',
            'ÿ' => 'y',
            'Ø' => 'O',
            // Decompositions for Latin Extended-A.
            'Ā' => 'A',
            'ā' => 'a',
            'Ă' => 'A',
            'ă' => 'a',
            'Ą' => 'A',
            'ą' => 'a',
            'Ć' => 'C',
            'ć' => 'c',
            'Ĉ' => 'C',
            'ĉ' => 'c',
            'Ċ' => 'C',
            'ċ' => 'c',
            'Č' => 'C',
            'č' => 'c',
            'Ď' => 'D',
            'ď' => 'd',
            'Đ' => 'D',
            'đ' => 'd',
            'Ē' => 'E',
            'ē' => 'e',
            'Ĕ' => 'E',
            'ĕ' => 'e',
            'Ė' => 'E',
            'ė' => 'e',
            'Ę' => 'E',
            'ę' => 'e',
            'Ě' => 'E',
            'ě' => 'e',
            'Ĝ' => 'G',
            'ĝ' => 'g',
            'Ğ' => 'G',
            'ğ' => 'g',
            'Ġ' => 'G',
            'ġ' => 'g',
            'Ģ' => 'G',
            'ģ' => 'g',
            'Ĥ' => 'H',
            'ĥ' => 'h',
            'Ħ' => 'H',
            'ħ' => 'h',
            'Ĩ' => 'I',
            'ĩ' => 'i',
            'Ī' => 'I',
            'ī' => 'i',
            'Ĭ' => 'I',
            'ĭ' => 'i',
            'Į' => 'I',
            'į' => 'i',
            'İ' => 'I',
            'ı' => 'i',
            'Ĳ' => 'IJ',
            'ĳ' => 'ij',
            'Ĵ' => 'J',
            'ĵ' => 'j',
            'Ķ' => 'K',
            'ķ' => 'k',
            'ĸ' => 'k',
            'Ĺ' => 'L',
            'ĺ' => 'l',
            'Ļ' => 'L',
            'ļ' => 'l',
            'Ľ' => 'L',
            'ľ' => 'l',
            'Ŀ' => 'L',
            'ŀ' => 'l',
            'Ł' => 'L',
            'ł' => 'l',
            'Ń' => 'N',
            'ń' => 'n',
            'Ņ' => 'N',
            'ņ' => 'n',
            'Ň' => 'N',
            'ň' => 'n',
            'ŉ' => 'n',
            'Ŋ' => 'N',
            'ŋ' => 'n',
            'Ō' => 'O',
            'ō' => 'o',
            'Ŏ' => 'O',
            'ŏ' => 'o',
            'Ő' => 'O',
            'ő' => 'o',
            'Œ' => 'OE',
            'œ' => 'oe',
            'Ŕ' => 'R',
            'ŕ' => 'r',
            'Ŗ' => 'R',
            'ŗ' => 'r',
            'Ř' => 'R',
            'ř' => 'r',
            'Ś' => 'S',
            'ś' => 's',
            'Ŝ' => 'S',
            'ŝ' => 's',
            'Ş' => 'S',
            'ş' => 's',
            'Š' => 'S',
            'š' => 's',
            'Ţ' => 'T',
            'ţ' => 't',
            'Ť' => 'T',
            'ť' => 't',
            'Ŧ' => 'T',
            'ŧ' => 't',
            'Ũ' => 'U',
            'ũ' => 'u',
            'Ū' => 'U',
            'ū' => 'u',
            'Ŭ' => 'U',
            'ŭ' => 'u',
            'Ů' => 'U',
            'ů' => 'u',
            'Ű' => 'U',
            'ű' => 'u',
            'Ų' => 'U',
            'ų' => 'u',
            'Ŵ' => 'W',
            'ŵ' => 'w',
            'Ŷ' => 'Y',
            'ŷ' => 'y',
            'Ÿ' => 'Y',
            'Ź' => 'Z',
            'ź' => 'z',
            'Ż' => 'Z',
            'ż' => 'z',
            'Ž' => 'Z',
            'ž' => 'z',
            'ſ' => 's',
            // Decompositions for Latin Extended-B.
            'Ə' => 'E',
            'ǝ' => 'e',
            'Ș' => 'S',
            'ș' => 's',
            'Ț' => 'T',
            'ț' => 't',
            // Euro sign.
            '€' => 'E',
            // GBP (Pound) sign.
            '£' => '',
            // Vowels with diacritic (Vietnamese). Unmarked.
            'Ơ' => 'O',
            'ơ' => 'o',
            'Ư' => 'U',
            'ư' => 'u',
            // Grave accent.
            'Ầ' => 'A',
            'ầ' => 'a',
            'Ằ' => 'A',
            'ằ' => 'a',
            'Ề' => 'E',
            'ề' => 'e',
            'Ồ' => 'O',
            'ồ' => 'o',
            'Ờ' => 'O',
            'ờ' => 'o',
            'Ừ' => 'U',
            'ừ' => 'u',
            'Ỳ' => 'Y',
            'ỳ' => 'y',
            // Hook.
            'Ả' => 'A',
            'ả' => 'a',
            'Ẩ' => 'A',
            'ẩ' => 'a',
            'Ẳ' => 'A',
            'ẳ' => 'a',
            'Ẻ' => 'E',
            'ẻ' => 'e',
            'Ể' => 'E',
            'ể' => 'e',
            'Ỉ' => 'I',
            'ỉ' => 'i',
            'Ỏ' => 'O',
            'ỏ' => 'o',
            'Ổ' => 'O',
            'ổ' => 'o',
            'Ở' => 'O',
            'ở' => 'o',
            'Ủ' => 'U',
            'ủ' => 'u',
            'Ử' => 'U',
            'ử' => 'u',
            'Ỷ' => 'Y',
            'ỷ' => 'y',
            // Tilde.
            'Ẫ' => 'A',
            'ẫ' => 'a',
            'Ẵ' => 'A',
            'ẵ' => 'a',
            'Ẽ' => 'E',
            'ẽ' => 'e',
            'Ễ' => 'E',
            'ễ' => 'e',
            'Ỗ' => 'O',
            'ỗ' => 'o',
            'Ỡ' => 'O',
            'ỡ' => 'o',
            'Ữ' => 'U',
            'ữ' => 'u',
            'Ỹ' => 'Y',
            'ỹ' => 'y',
            // Acute accent.
            'Ấ' => 'A',
            'ấ' => 'a',
            'Ắ' => 'A',
            'ắ' => 'a',
            'Ế' => 'E',
            'ế' => 'e',
            'Ố' => 'O',
            'ố' => 'o',
            'Ớ' => 'O',
            'ớ' => 'o',
            'Ứ' => 'U',
            'ứ' => 'u',
            // Dot below.
            'Ạ' => 'A',
            'ạ' => 'a',
            'Ậ' => 'A',
            'ậ' => 'a',
            'Ặ' => 'A',
            'ặ' => 'a',
            'Ẹ' => 'E',
            'ẹ' => 'e',
            'Ệ' => 'E',
            'ệ' => 'e',
            'Ị' => 'I',
            'ị' => 'i',
            'Ọ' => 'O',
            'ọ' => 'o',
            'Ộ' => 'O',
            'ộ' => 'o',
            'Ợ' => 'O',
            'ợ' => 'o',
            'Ụ' => 'U',
            'ụ' => 'u',
            'Ự' => 'U',
            'ự' => 'u',
            'Ỵ' => 'Y',
            'ỵ' => 'y',
            // Vowels with diacritic (Chinese, Hanyu Pinyin).
            'ɑ' => 'a',
            // Macron.
            'Ǖ' => 'U',
            'ǖ' => 'u',
            // Acute accent.
            'Ǘ' => 'U',
            'ǘ' => 'u',
            // Caron.
            'Ǎ' => 'A',
            'ǎ' => 'a',
            'Ǐ' => 'I',
            'ǐ' => 'i',
            'Ǒ' => 'O',
            'ǒ' => 'o',
            'Ǔ' => 'U',
            'ǔ' => 'u',
            'Ǚ' => 'U',
            'ǚ' => 'u',
            // Grave accent.
            'Ǜ' => 'U',
            'ǜ' => 'u',
        );

        return strtr($text, $chars);
    }
}
