<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * Publication dates as a source states them: machine-readable timestamps
 * and the dates a reader sees on the page, both as canonical UTC instants.
 */
final class PublicationDate
{
    /** Whether a value is a canonical `Y-m-d\TH:i:s\Z` UTC instant that names a real date. */
    public static function isUtc(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value)) return false;
        try { return (new \DateTimeImmutable($value))->format('Y-m-d\\TH:i:s\\Z') === $value; } catch (\Exception) { return false; }
    }

    /**
     * A machine-readable date (`Y-m-d`, or ISO 8601 with a `Z` or numeric offset) as a UTC instant.
     * `$localTime` receives the validated input when it carries a non-zero offset.
     */
    public static function normalize(string $value, ?string &$localTime = null): ?string
    {
        $localTime = null;
        $format = null; $input = $value;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) $format = '!Y-m-d';
        // ISO 8601 allows the basic offset form (-0500); normalize it to -05:00.
        elseif (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:(Z)|([+-]\d{2}):?(\d{2}))$/', $value, $match)) { $input = $match[1] . ('Z' === $match[2] ? '+00:00' : $match[3] . ':' . $match[4]); $format = '!Y-m-d\\TH:i:sP'; }
        if (null === $format) return null;
        $timestamp = self::utcFromFormat($format, $input);
        // The same validated, seconds-precision input used for UTC conversion
        // retains its explicit offset; date-only and zero-offset values do not.
        if (null !== $timestamp && '!Y-m-d' !== $format && !in_array(substr($input, -6), array('+00:00', '-00:00'), true)) $localTime = $input;
        return $timestamp;
    }

    /** A date as a reader sees it on the page (numeric, dotted day-first, or a month name in en, fr, es, de, it, pt, nl or ar) as a UTC instant. */
    public static function fromVisibleText(string $value): ?string
    {
        return self::visible($value)[0] ?? null;
    }

    /**
     * Whether visible text is the post's own publication date: the same
     * instant, or the day the source published it in the source's offset.
     *
     * @param array<string,mixed> $post
     */
    public static function isPublication(string $value, array $post): bool
    {
        $timestamp = $post['publication_timestamp'] ?? null;
        [$parsed, $format] = self::visible($value) ?? array(null, null);
        if (!is_string($timestamp)) return false;
        if (null === $parsed) return null !== self::yearlessFormat($value, $post);
        $published = is_string($post['publication_local_time'] ?? null) ? $post['publication_local_time'] : $timestamp;
        // Every reprintable format is day-only; a machine timestamp has none.
        return $parsed === $timestamp || (null !== $format && substr($parsed, 0, 10) === substr($published, 0, 10));
    }

    /**
     * The PHP date format that reprints a visible date as written, so a
     * post-date block shows every post's date in its source form.
     */
    public static function visibleFormat(string $value): ?string
    {
        return self::visible($value)[1] ?? null;
    }

    /**
     * The format that reprints visible text as the post's own publication day,
     * or null when the text names another day or no date. A month word outside
     * the vocabulary counts only when its day and year are the post's.
     *
     * @param array<string,mixed> $post
     */
    public static function ownFormat(string $value, array $post): ?string
    {
        $published = $post['publication_local_time'] ?? $post['publication_timestamp'] ?? null;
        if (!is_string($published)) return null;
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        [$parsed, $format] = self::visible($value) ?? array(null, null);
        if (null !== $parsed) return substr($parsed, 0, 10) === substr($published, 0, 10) ? $format : null;
        if (null !== ($yearless = self::yearlessFormat($value, $post))) return $yearless;
        $dayFirst = 1 === preg_match('/^(?<day>\d{1,2}) (?<month>[\p{L}\p{M}]+) (?<year>\d{4})$/u', $value, $match);
        if (!$dayFirst && !preg_match('/^(?<month>[\p{L}\p{M}]+) (?<day>\d{1,2}), (?<year>\d{4})$/u', $value, $match)) return null;
        if ($match['year'] !== substr($published, 0, 4) || (int) $match['day'] !== (int) substr($published, 8, 2)) return null;
        $month = mb_strlen($match['month'], 'UTF-8') <= 3 ? 'M' : 'F';
        $day = '0' === $match['day'][0] ? 'd' : 'j';
        return $dayFirst ? $day . ' ' . $month . ' Y' : $month . ' ' . $day . ', Y';
    }

    /**
     * The format that reprints a day and month written without a year, as
     * builders print a recent post's date. Alone it names no instant, so it
     * reads as a date only when it is the post's own publication day.
     *
     * @param array<string,mixed> $post
     */
    private static function yearlessFormat(string $value, array $post): ?string
    {
        $published = $post['publication_local_time'] ?? $post['publication_timestamp'] ?? null;
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (!is_string($published) || 1 === preg_match('/\d{3}/', $value)) return null;
        foreach (array(' ' => ' Y', ', ' => ', Y') as $separator => $suffix) {
            [$parsed, $format] = self::visible($value . $separator . substr($published, 0, 4)) ?? array(null, null);
            if (null !== $parsed && null !== $format && str_ends_with($format, $suffix)
                && substr($parsed, 0, 10) === substr($published, 0, 10)) return substr($format, 0, -strlen($suffix));
        }
        return null;
    }

    /**
     * The English texts PHP prints for the day a localized visible date names,
     * with its month in full and abbreviated: languages differ in which months
     * they abbreviate. Empty for text already in English or naming no date.
     *
     * @return list<string>
     */
    public static function englishRenditions(string $value): array
    {
        [$parsed, $format] = self::visible($value) ?? array(null, null);
        // The weekday follows from the date, so its localized name needs no vocabulary.
        if (null === $parsed && preg_match('/^[\p{L}\p{M}-]+(,? )(.+)$/u', $value, $match)) {
            [$parsed, $format] = self::visible($match[2]) ?? array(null, null);
            if (null !== $format) $format = 'l' . $match[1] . $format;
        } elseif (null !== $parsed && null !== $format && 'l' === $format[0] && 0 !== stripos($value, (new \DateTimeImmutable($parsed))->format('l'))) {
            return array();
        }
        if (null === $parsed || null === $format) return array();
        $date = new \DateTimeImmutable($parsed);
        $full = strtr($format, array('M.' => 'F', 'M' => 'F'));
        $renditions = array_map(static fn(string $month): string => $date->format(str_replace('F', $month, $full)), array('F', 'M', 'M.'));
        return in_array($value, $renditions, true) ? array() : $renditions;
    }

    /** Whether a visible date names May by the word that is both its full and its abbreviated name. */
    public static function monthFormIsAmbiguous(string $value): bool
    {
        return 1 === preg_match('/\b(?:may|mai|mei)\b(?!\.)/iu', $value);
    }

    /**
     * Recognizing a visible date and naming the form it is written in are one
     * decision: every form read here also reprints as read.
     *
     * @return array{0:string,1:?string}|null The UTC instant, and the format that reprints it.
     */
    private static function visible(string $value): ?array
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
        if ('' === $value) return null;
        // Builder bylines commonly prefix a full date with its weekday.
        $date = preg_replace('/^(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday),\s+/i', '', $value) ?? $value;
        $weekday = $date === $value ? '' : 'l, ';
        $value = $date;
        $iso = self::normalize($value);
        if (null !== $iso) return array($iso, preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $weekday . 'Y-m-d' : null);
        if (preg_match('/^(\d{1,2})([\/\-])(\d{1,2})([\/\-])(\d{4})$/', $value, $match)) {
            $first = (int) $match[1];
            $second = (int) $match[3];
            if ($first > 31 || $second > 31 || $first < 1 || $second < 1) return null;
            $dayFirst = $first > 12 && $second <= 12;
            $parsed = self::utcFromFormat($dayFirst ? '!j/n/Y' : '!n/j/Y', $first . '/' . $second . '/' . $match[5]);
            return null === $parsed ? null : array($parsed, $weekday . self::numericFormat($match[1], $match[3], $dayFirst, $match[2], $match[4]));
        }
        // A dotted numeric date is day-first wherever it is written (de, ru, pl, cs, fi, tr).
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $match)) {
            $parsed = self::utcFromFormat('!j.n.Y', (int) $match[1] . '.' . (int) $match[2] . '.' . $match[3]);
            return null === $parsed ? null : array($parsed, $weekday . self::numericFormat($match[1], $match[2], true, '.', '.'));
        }
        // A closed vocabulary, not locale/strtotime guessing. All aliases in a
        // row denote the same month across fr, es, de, it, pt, nl and
        // ar (the Gregorian names WordPress prints).
        $months = array(
            'Jan' => 'jan january janvier janv enero ene januar gennaio gen janeiro januari يناير',
            'Feb' => 'feb febr february fevrier fevr febrero februar febbraio fevereiro fev februari فبراير',
            'Mar' => 'mar march mars marzo marz maerz mrz marco maart mrt مارس',
            'Apr' => 'apr april avril avr abril abr aprile أبريل',
            'May' => 'may mai mayo maggio mag maio mei مايو',
            'Jun' => 'jun june juin junio juni giugno giu junho يونيو',
            'Jul' => 'jul july juillet juil juill julio juli luglio lug julho يوليو',
            'Aug' => 'aug august aout agosto ago augustus أغسطس',
            'Sep' => 'sep sept september septembre septiembre setiembre settembre set setembro سبتمبر',
            'Oct' => 'oct october octobre octubre oktober okt ottobre ott outubro out أكتوبر',
            'Nov' => 'nov november novembre noviembre novembro نوفمبر',
            'Dec' => 'dec december decembre diciembre dic dezember dez dicembre dezembro ديسمبر',
        );
        $folded = strtr(mb_strtolower($value, 'UTF-8'), array('é' => 'e', 'û' => 'u', 'ä' => 'a', 'ç' => 'c'));
        // Also accept decomposed accents, without relying on intl or a locale.
        $folded = preg_replace('/(?<=[a-z])\p{M}+/u', '', $folded) ?? $folded;
        $match = array();
        $format = null;
        $dayFirst = 1 === preg_match('/^(\d{1,2})(\. ?| )(de )?([a-z]{3,12}|\p{Arabic}{4,6})(\.?) (de )?(\d{4})$/u', $folded, $match);
        if ($dayFirst || preg_match('/^([a-z]{3,12}|\p{Arabic}{4,6})(\.?) (\d{1,2}), (\d{4})$/u', $folded, $match)) {
            $token = $match[$dayFirst ? 4 : 1];
            foreach ($months as $month => $aliases) {
                if (in_array($token, explode(' ', $aliases), true)) {
                    $value = $dayFirst ? $match[1] . ' ' . $month . ' ' . $match[7] : $month . ' ' . $match[3] . ', ' . $match[4];
                    // An abbreviated source month reprints abbreviated; WordPress
                    // names the month in the site language either way, without
                    // the dot a source may close the abbreviation with.
                    $dotted = '' !== $match[$dayFirst ? 5 : 2];
                    $name = $dotted ? 'M.' : (strlen($token) <= 3 ? 'M' : 'F');
                    $day = '0' === $match[$dayFirst ? 1 : 3][0] ? 'd' : 'j';
                    $format = $dayFirst
                        ? $day . $match[2] . ('' !== $match[3] ? '\\d\\e ' : '') . $name . ' ' . ('' !== $match[6] ? '\\d\\e ' : '') . 'Y'
                        : $name . ' ' . $day . ', Y';
                    break;
                }
            }
        }
        foreach (array('!F j, Y', '!M j, Y', '!j F Y', '!j M Y') as $candidate) {
            $parsed = self::utcFromFormat($candidate, $value);
            if (null !== $parsed) return array($parsed, null === $format ? null : $weekday . $format);
        }
        return null;
    }

    /** Numeric day and month tokens keep the source's zero padding and separators. */
    private static function numericFormat(string $first, string $second, bool $dayFirst, string $separator, string $yearSeparator): string
    {
        [$day, $month] = '0' === $first[0] || '0' === $second[0] ? array('d', 'm') : array('j', 'n');
        return ($dayFirst ? $day . $separator . $month : $month . $separator . $day) . $yearSeparator . 'Y';
    }

    private static function utcFromFormat(string $format, string $input): ?string
    {
        $date = \DateTimeImmutable::createFromFormat($format, $input);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || (is_array($errors) && (0 !== $errors['warning_count'] || 0 !== $errors['error_count']))) return null;
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
    }

    /** @param array<string,mixed> $attributes */
    public static function isVisibleElement(string $name, array $attributes): bool
    {
        if ('time' === $name) {
            return 'datePublished' === ($attributes['itemprop'] ?? null);
        }
        // Blogger heads each post's date as <h2 class="date-header">.
        if (!in_array($name, array('p', 'span', 'div', 'li', 'td', 'mark', 'h2', 'h3', 'h4', 'h5', 'h6'), true)) {
            return false;
        }
        $tokens = strtolower(trim(html_entity_decode((string) ($attributes['class'] ?? '') . ' ' . (string) ($attributes['id'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return 1 === preg_match('/\b(?:date|published|pubdate)\b/', $tokens);
    }
}
