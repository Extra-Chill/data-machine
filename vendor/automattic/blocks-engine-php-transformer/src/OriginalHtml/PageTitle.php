<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/** A page's own name: its title without the name of the site, which most designs write into every title. */
final class PageTitle
{
    private const SEPARATOR = '(?:\s*[,:،、｜]\s*|\s+(?:[|·•~»\/–—-]|::)\s+)';

    /** @var list<string> */
    private array $names;

    /**
     * @param string       $home   Title of the home page.
     * @param list<string> $others Titles of the other pages.
     * @param string       $site   The site's name, where the source states it.
     */
    public function __construct(private readonly string $home, array $others, string $site = '')
    {
        $names = preg_split('/' . self::SEPARATOR . '/u', $home) ?: array();
        $ends = array();
        // A home page may leave the name out. An ending other titles share is then the site's.
        foreach ($others as $title) if (preg_match('/^.+\s[|·•–—-]\s+(.+?)$/u', $title, $match)) $ends[$match[1]] = ($ends[$match[1]] ?? 0) + 1;
        foreach ($ends as $end => $count) if ($count > 1) $names[] = (string) $end;
        $this->names = array_values(array_unique(array_filter(array_merge(array($site), array_map(trim(...), $names)), static fn(string $name): bool => mb_strlen($name) > 1)));
        usort($this->names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    /** The page's name, or '' when its title says nothing but the site's. */
    public function without(string $title): string
    {
        if ($title === $this->home) return '';
        foreach ($this->names as $name) {
            $quoted = preg_quote($name, '/');
            if (0 === strcasecmp($name, $title)) return '';
            if (preg_match('/^(.+?)' . self::SEPARATOR . $quoted . '(?:' . self::SEPARATOR . '.*)?$/iu', $title, $match)) return trim($match[1]);
            if (preg_match('/^' . $quoted . self::SEPARATOR . '(.+)$/iu', $title, $match)) return trim($match[1]);
        }

        return $title;
    }
}
