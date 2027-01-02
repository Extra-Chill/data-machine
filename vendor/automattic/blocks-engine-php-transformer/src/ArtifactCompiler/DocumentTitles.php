<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;
use DOMXPath;

/**
 * Reads what a source site calls its pages: the document title with the
 * site-name segment shared across pages removed, and the label the site's
 * own navigation gives each page.
 */
final class DocumentTitles
{
    private const DOCUMENT_TITLE_SEPARATOR = '/\s+[|\x{2013}\x{2014}\x{00B7}\x{2022}:-]\s+/u';

    /** Display values that put an inline element on a line of its own. */
    private const BLOCK_LINE_DISPLAY = '/^(?:block|flex|grid|list-item|table)\b/i';

    /** Display values that lay an element out as a box of its own. */
    private const BOX_DISPLAY = '/^(?:inline-)?(?:block|flex|grid|table)\b|^list-item\b/i';

    /**
     * The site-name run a multi-page site repeats in every document title
     * ("About | Example", "Contact | Example" share the trailing "Example";
     * "A | Site | Tagline" pages share the whole trailing "Site | Tagline"
     * run). With it removed, each title names its page the way the site
     * itself does, which is what an owner expects a WordPress page to be
     * called. The run is the longest contiguous leading or trailing sequence
     * of segments a majority of titles share, so a site name that is itself
     * several segments long is stripped whole while page-specific segments
     * stay. Returns no segments when there is no such run, or when all titles
     * are identical (a single-page app that never updates its title). The
     * edge is which end of the title the run was found on. Each distinct
     * title votes once so routes serving a stale title cannot dominate.
     *
     * Too few separated titles to form a majority ("Example" on the front
     * page, "Example - Pricing" on the only inner page) still name the site
     * when the front page's bare title is the edge segment of most of them.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array{segments: list<string>, edge: string}
     */
    public function sharedDocumentTitleSegment(array $files, string $entryPath = ''): array
    {
        $titles = array();
        $entryTitle = '';
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }
            $declarations = HtmlTagScanner::scan((string) ($file['content'] ?? ''), 'title');
            if ( isset($declarations[0]) && strlen($declarations[0]['content']) <= 2048 ) {
                $title = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($declarations[0]['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
                if ( '' !== $title ) {
                    $titles[] = $title;
                    if ( '' !== $entryPath && $entryPath === ($file['path'] ?? null) ) {
                        $entryTitle = $title;
                    }
                }
            }
        }
        if ( count($titles) < 2 || 1 === count(array_unique($titles)) ) {
            return array('segments' => array(), 'edge' => '');
        }
        // A stale title repeated by many routes is one vote, not a site-name
        // run of its own (which could otherwise swallow the actual brand).
        $titles = array_values(array_unique($titles));
        // Only titles that carry a separator can vote: a blog whose posts use
        // bare titles still names its pages "Page | Site", and those bare
        // titles say nothing about the site-name run.
        $separated = count(array_filter($titles, static fn (string $title): bool => 1 === preg_match(self::DOCUMENT_TITLE_SEPARATOR, $title)));
        $majority = max(2, intdiv($separated, 2) + 1);
        $sharedRun = static function (array $titles, bool $leading) use ($majority): array {
            $counts = array();
            foreach ( $titles as $title ) {
                $segments = preg_split(self::DOCUMENT_TITLE_SEPARATOR, $title) ?: array();
                if ( count($segments) < 2 ) {
                    continue;
                }
                for ( $length = 1, $total = min(16, count($segments)); $length <= $total; ++$length ) {
                    $run = implode("\0", $leading ? array_slice($segments, 0, $length) : array_slice($segments, $length * -1));
                    $counts[$length][$run] = ($counts[$length][$run] ?? 0) + 1;
                }
            }
            for ( $length = count($counts); $length >= 1; --$length ) {
                foreach ( $counts[$length] ?? array() as $run => $count ) {
                    if ( $count >= $majority ) {
                        return explode("\0", (string) $run);
                    }
                }
            }

            return array();
        };
        $leading = $sharedRun($titles, true);
        $trailing = $sharedRun($titles, false);
        if ( array() === $leading && array() === $trailing && '' !== $entryTitle && 1 !== preg_match(self::DOCUMENT_TITLE_SEPARATOR, $entryTitle) ) {
            $edges = array('leading' => 0, 'trailing' => 0);
            foreach ( $titles as $title ) {
                $segments = preg_split(self::DOCUMENT_TITLE_SEPARATOR, $title) ?: array();
                if ( count($segments) >= 2 && 0 === strcasecmp($segments[0], $entryTitle) ) {
                    ++$edges['leading'];
                } elseif ( count($segments) >= 2 && 0 === strcasecmp($segments[count($segments) - 1], $entryTitle) ) {
                    ++$edges['trailing'];
                }
            }
            $edge = $edges['leading'] >= $edges['trailing'] ? 'leading' : 'trailing';
            if ( $edges[$edge] * 2 > $separated ) {
                return array('segments' => array($entryTitle), 'edge' => $edge);
            }
        }

        return count($trailing) >= count($leading)
            ? array('segments' => $trailing, 'edge' => 'trailing')
            : array('segments' => $leading, 'edge' => 'leading');
    }

    /**
     * The number of title segments at one edge that equal the start or the
     * end of the site-name run, compared without case. 0 when none match or
     * nothing of the title's own would remain.
     *
     * @param list<string> $segments
     * @param list<string> $siteNameSegments
     */
    private static function siteNameEdgeRun(array $segments, array $siteNameSegments, bool $trailing): int
    {
        if (count($segments) > 128 || count($siteNameSegments) > 16) return 0;
        $fold = static fn (array $values): array => array_map(static fn (string $value): string => mb_strtolower(trim($value)), $values);
        $segments = $fold($segments);
        $siteName = $fold($siteNameSegments);
        $matched = 0;
        while ( count($segments) - $matched > 1 ) {
            $found = 0;
            $max = min(count($siteName), count($segments) - $matched - 1);
            for ( $length = $max; 0 < $length; --$length ) {
                $start = $trailing ? count($segments) - $matched - $length : $matched;
                $run = array_slice($segments, $start, $length);
                if ( $run === array_slice($siteName, 0, $length) || $run === array_slice($siteName, $length * -1) ) {
                    $found = $length;
                    break;
                }
            }
            if ( 0 === $found ) {
                break;
            }
            $matched += $found;
        }
        return $matched;
    }

    /** @var array<string, string> First `<title>` content by document hash. */
    private array $memberTitles = array();

    /**
     * Every page's title resolution reads its section members' titles, so a
     * site with many pages per section would rescan the same documents once
     * per page. The scan is a pure function of the document.
     */
    private function memberTitle(string $html): string
    {
        $key = hash('xxh128', $html);
        if (!isset($this->memberTitles[$key])) {
            if (count($this->memberTitles) >= 4096) $this->memberTitles = array();
            $this->memberTitles[$key] = HtmlTagScanner::scan($html, 'title')[0]['content'] ?? '';
        }
        return $this->memberTitles[$key];
    }

    /**
     * Section branding needs local evidence: two member routes repeating a
     * segment, or the section index naming itself with that segment in its h1.
     *
     * @return list<string>
     */
    private function sectionTitleBrands(string $section, array $files, array $siteNameSegments, bool $requireMember = false): array
    {
        if ( '/' === $section || '.' === $section ) {
            return array();
        }
        $counts = array();
        $brands = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }
            $route = ArtifactPath::routePath((string) ($file['path'] ?? ''));
            if ( $route !== $section && ArtifactPath::directory($route) !== $section ) {
                continue;
            }
            $html = (string) ($file['content'] ?? '');
            if ( $route === $section ) {
                $visible = self::withoutHiddenSubtrees($html);
                if ( preg_match('/<main\b[^>]*>(.*?)<\/main\s*>/is', $visible, $main) ) {
                    $visible = $main[1];
                }
                preg_match_all('/<h1\b[^>]*>(.*?)<\/h1\s*>/is', $visible, $headings);
                foreach ( $headings[1] as $heading ) {
                    if ( ! $this->headingIsHyperlinkChrome($heading) ) {
                        $brands[] = trim(html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        break;
                    }
                }
                continue;
            }
            $title = $this->memberTitle($html);
            $segments = preg_split(self::DOCUMENT_TITLE_SEPARATOR, trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?: array();
            $trailing = self::siteNameEdgeRun($segments, $siteNameSegments, true);
            $leading = self::siteNameEdgeRun($segments, $siteNameSegments, false);
            if ( 0 === $trailing && 0 === $leading ) {
                continue;
            }
            $own = $trailing > 0 ? array_slice($segments, 0, -$trailing) : array_slice($segments, $leading);
            // The leading segment belongs to the member, not its section.
            foreach ( array_unique(array_map('mb_strtolower', array_slice($own, 1))) as $segment ) {
                $counts[$segment][$route] = true;
            }
        }
        if ( $requireMember ) {
            $brands = array_values(array_filter($brands, static fn (string $brand): bool => isset($counts[mb_strtolower($brand)])));
        }
        foreach ( $counts as $segment => $routes ) {
            if ( count($routes) >= 2 ) {
                $brands[] = $segment;
            }
        }
        return $brands;
    }

    /**
     * @param list<string> $siteNameSegments The shared site-name run cut from
     *                                       the title edge it sits on.
     * @param string       $siteNameEdge     `leading` or `trailing` when the
     *                                       run was detected; empty otherwise.
     * @param string       $navigationLabel  Navigation label targeting the
     *                                       front page, when the compiled site
     *                                       has one.
     * @param string       $entryDocumentTitle The front page's original head title.
     * @param array<string, int> $titleCounts Route counts for each document title.
     * @param array<int, array<string, mixed>> $files Site files for inbound labels.
     * @param list<array<string, mixed>> $stylesheets The document's authored stylesheet assets, read for
     *                                                heading lines they display as blocks.
     */
    public function titleFromHtml(string $html, string $path, string $entryPath = '', string $entryTitle = '', array $siteNameSegments = array(), string $siteNameEdge = '', string $navigationLabel = '', string $entryDocumentTitle = '', array $titleCounts = array(), array $files = array(), ?string $declaredTitle = null, array $stylesheets = array()): string
    {
        if (null !== $declaredTitle) return $declaredTitle;

        $normalize = static function (string $titleHtml): string {
            $titleHtml = preg_replace('/<\s*(?:br|\/?\s*(?:div|h[1-6]|p|li|ul|ol|section|article|header|footer|blockquote))\b[^>]*>/i', ' ', $titleHtml) ?? $titleHtml;
            // Inline elements shown as blocks (a `display:block` style or a
            // `block`/`flex`/`grid` utility class) start a new line, but the
            // markup has no whitespace between them. Pad both tag edges.
            $blockDisplay = '/<(span|a|em|strong|b|i|small|mark|label)\b(?=[^>]*(?:style\s*=\s*["\'][^"\']*display\s*:\s*(?:block|flex|grid|list-item|table)|class\s*=\s*["\'](?:[^"\']*\s)?(?:block|flex|grid|d-block)(?:\s[^"\']*)?["\']))[^>]*>/i';
            $stack = array();
            $parts = preg_split('/(<\/?[a-z][^>]*>)/i', $titleHtml, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($titleHtml);
            $titleHtml = '';
            foreach ( $parts as $part ) {
                if ( preg_match('/^<\/\s*([a-z0-9]+)/i', $part, $closing) ) {
                    $isBlock = array() !== $stack && end($stack)['tag'] === strtolower($closing[1]) ? array_pop($stack)['block'] : false;
                    $titleHtml .= $isBlock ? $part . ' ' : $part;
                } elseif ( preg_match('/^<([a-z0-9]+)\b/i', $part, $opening) && ! preg_match('/\/\s*>$/', $part) && ! in_array(strtolower($opening[1]), array('br', 'img', 'hr', 'input', 'wbr'), true) ) {
                    $isBlock = (bool) preg_match($blockDisplay, $part);
                    $stack[] = array('tag' => strtolower($opening[1]), 'block' => $isBlock);
                    $titleHtml .= $isBlock ? ' ' . $part : $part;
                } else {
                    $titleHtml .= $part;
                }
            }
            $titleHtml = str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($titleHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // Zero-width spaces and other format characters render nothing.
            $titleHtml = preg_replace('/\p{Cf}+/u', '', $titleHtml) ?? $titleHtml;
            // A stacked line holding only a full stop or comma ends the line
            // before it; on one line it attaches to the previous word.
            $titleHtml = preg_replace('/\s+([.,\x{2026}]+)(?=\s|$)/u', '$1', $titleHtml) ?? $titleHtml;

            return trim(preg_replace('/\s+/', ' ', $titleHtml) ?? '');
        };

        $titleDeclaration = HtmlTagScanner::scan($html, 'title')[0] ?? null;
        $titleKey = null !== $titleDeclaration ? trim(html_entity_decode(strip_tags($titleDeclaration['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        // Content shown only on demand (a closed dialog, a hidden panel) never
        // names the page a visitor lands on.
        $visibleHtml = self::withStylesheetHeadingLineBreaks(self::withoutTitleHeadingChrome(self::withoutHiddenSubtrees($html)), $stylesheets);
        if ( $path !== $entryPath && ($titleCounts[$titleKey] ?? 0) > 1 ) {
            // A title served verbatim by multiple routes cannot identify one.
            // The entry page owns its title; the routes that copy it do not.
            // Read headings in content order, not heading-level priority, and
            // never let a shell heading displace the route's inbound label.
            // Without a <main> landmark, read the body minus page chrome.
            // A site link to this route with the same label corroborates the title.
            $documentTitle = null !== $titleDeclaration ? $normalize($titleDeclaration['content']) : '';
            $ownTitle = $this->titleWithoutSiteName($documentTitle, $path, $files, $siteNameSegments);
            $inboundLabels = '' !== $documentTitle ? array_map('mb_strtolower', $this->inboundPageLabels($files, $path)) : array();
            foreach ( array($documentTitle, $ownTitle) as $title ) {
                if ( '' !== $title && in_array(mb_strtolower($title), $inboundLabels, true) ) {
                    return $title;
                }
            }
            // A route titled like the front page carries only the site name.
            // The site's own menu says what it calls that route.
            $copiesEntryTitle = '' !== $documentTitle && $documentTitle === $normalize($entryDocumentTitle);
            if ( $copiesEntryTitle ) {
                $label = $this->navigationPageLabels($files, $entryPath)[ArtifactPath::routePath(rawurldecode($path))] ?? '';
                if ( '' !== $label ) {
                    return $label;
                }
            }
            $html = $visibleHtml;
            if ( preg_match('/<main\b[^>]*>(.*?)<\/main\s*>/is', $html, $mainMatch) ) {
                $main = $mainMatch[1];
            } else {
                $main = preg_match('/<body\b[^>]*>(.*)<\/body\s*>/is', $html, $bodyMatch) ? $bodyMatch[1] : $html;
                $main = preg_replace('/<(header|nav|footer|aside)\b[^>]*>.*?<\/\1\s*>/is', '', $main) ?? $main;
            }
            if ( preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $main, $headings) ) {
                // The page's own share title names its heading when content
                // order alone would pick a byline or another lead-in heading.
                $shareTitle = self::openGraphTitle($html);
                if ( '' !== $shareTitle ) {
                    foreach ( $headings[2] as $heading ) {
                        if ( $normalize($this->withoutOtherLanguageText($heading, $html)) === $shareTitle ) {
                            return $shareTitle;
                        }
                    }
                }
                foreach ( $headings[2] as $heading ) {
                    if ( ! $this->headingIsHyperlinkChrome($heading) ) {
                        $label = $normalize($this->withoutOtherLanguageText($heading, $html));
                        if ( '' !== $label ) {
                            return $label;
                        }
                    }
                }
            }
            // With no heading of its own, the route keeps the page part of its
            // title, unless that is the front page's name.
            if ( '' !== $ownTitle && ! $copiesEntryTitle ) {
                return $ownTitle;
            }
            $label = $this->inboundPageLabel($files, $path);
            return '' !== $label ? $label : ArtifactPath::title($path);
        }
        if ( array() !== $siteNameSegments && null !== $titleDeclaration ) {
            $documentTitle = $normalize($titleDeclaration['content']);
            $segments = preg_split(self::DOCUMENT_TITLE_SEPARATOR, $documentTitle) ?: array();
            $entryPrefixedBySiteName = '' !== $entryPath && $path === $entryPath && 'trailing' === $siteNameEdge
                && 0 < self::siteNameEdgeRun($segments, $siteNameSegments, false) && 0 === self::siteNameEdgeRun($segments, $siteNameSegments, true);
            if ( $entryPrefixedBySiteName && '' !== $navigationLabel ) {
                return $navigationLabel;
            }
            $ownTitle = $entryPrefixedBySiteName ? '' : $this->titleWithoutSiteName($documentTitle, $path, $files, $siteNameSegments);
            if ( '' !== $ownTitle ) {
                return $ownTitle;
            }
            // A title may name the site without the shared separator ("About
            // Example" beside "Contact | Example"). The remaining words name
            // the page when the site's own links call the route the same.
            if ( 1 === count($segments) ) {
                foreach ( $siteNameSegments as $siteName ) {
                    $quoted = preg_quote(trim($siteName), '/');
                    $own = trim(preg_replace('/^' . $quoted . '\s+|\s+' . $quoted . '$/iu', '', $segments[0], 1) ?? '');
                    if ( '' !== $own && $own !== $segments[0] && mb_strtolower($own) === mb_strtolower($this->inboundPageLabel($files, $path)) ) {
                        return $own;
                    }
                }
            }
        }

        // A bare title ("About") that the site's own links use as a label is
        // the page's name, ahead of a marketing heading.
        if ( null !== $titleDeclaration ) {
            $documentTitle = $normalize($titleDeclaration['content']);
            if ( '' !== $documentTitle && 1 !== preg_match(self::DOCUMENT_TITLE_SEPARATOR, $documentTitle) && isset($this->siteLinkLabels($files)[mb_strtolower($documentTitle)]) ) {
                return $documentTitle;
            }
        }

        $contentHeading = '';
        if ( preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/is', $visibleHtml, $matches) ) {
            foreach ( $matches[1] as $headingHtml ) {
                if ( $this->headingIsHyperlinkChrome($headingHtml) ) {
                    continue;
                }
                $title = $normalize($this->withoutOtherLanguageText($headingHtml, $html));
                if ( '' !== $title ) {
                    $contentHeading = $title;
                    break;
                }
            }
        }
        if ( '' !== $contentHeading ) {
            // Block-display inline children (a styled span on its own line) carry
            // no whitespace in the markup, so flattening the heading to text glues
            // the lines together. When the document title spells the same words
            // with the spacing the author rendered, it is the faithful form.
            if ( null !== $titleDeclaration ) {
                $documentTitle = $normalize($titleDeclaration['content']);
                $compact = static fn (string $text): string => strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
                if ( $documentTitle !== $contentHeading && '' !== $documentTitle && $compact($documentTitle) === $compact($contentHeading) ) {
                    return $documentTitle;
                }
            }
            // With only one page, the document title cannot be separated into
            // site and page names by comparison with other routes. A different
            // hero heading is not evidence of a page name; use the conventional
            // WordPress front-page label instead.
            if ( $path === $entryPath && null !== $titleDeclaration
                && '' !== $normalize($titleDeclaration['content'])
                && $normalize($titleDeclaration['content']) !== $contentHeading
                && 1 === count(array_filter($files, fn (array $file): bool => 'html' === ($file['kind'] ?? '') && ! HtmlFragmentIncludes::isTemplatePartFile($file))) ) {
                return 'Home';
            }
            if ( $path !== $entryPath && $contentHeading === $entryTitle
                && null !== $titleDeclaration ) {
                $documentTitle = $normalize($titleDeclaration['content']);
                if ( '' !== $documentTitle && $documentTitle !== $normalize($entryDocumentTitle) && $documentTitle !== $entryTitle ) {
                    return $documentTitle;
                }
            }
            return $contentHeading;
        }

        if ( null !== $titleDeclaration ) {
            $title = $normalize($titleDeclaration['content']);
            if ( '' !== $title && ( $path === $entryPath || '' === $entryPath || $title !== $entryTitle ) ) {
                return $title;
            }
        }

        return ArtifactPath::title($path);
    }

    /**
     * The page's part of its document title, with the site name and a
     * corroborated section brand cut. Empty when the title has no site name
     * at either edge.
     *
     * @param array<int, array<string, mixed>> $files
     * @param list<string> $siteNameSegments
     */
    private function titleWithoutSiteName(string $documentTitle, string $path, array $files, array $siteNameSegments): string
    {
        if ( array() === $siteNameSegments ) {
            return '';
        }
        $segments = preg_split(self::DOCUMENT_TITLE_SEPARATOR, $documentTitle) ?: array();
        // A title may spell the site name in another case or carry only
        // part of the shared run ("Page | site name" beside the majority
        // "Page | Site Name | Tagline"), so match the longest edge run that
        // is the start or end of the site-name run, ignoring case.
        $trailingLength = self::siteNameEdgeRun($segments, $siteNameSegments, true);
        $offset = 0 < $trailingLength ? 0 : self::siteNameEdgeRun($segments, $siteNameSegments, false);
        if ( 0 === $trailingLength + $offset ) {
            return '';
        }
        $own = array_slice($segments, $offset, count($segments) - $offset - $trailingLength);
        $route = ArtifactPath::routePath($path);
        $sectionLength = 0;
        foreach ( $this->sectionTitleBrands(ArtifactPath::directory($route), $files, $siteNameSegments) as $brand ) {
            $sectionLength = max($sectionLength, self::siteNameEdgeRun($own, array($brand), true));
        }
        if ( $sectionLength > 0 ) {
            $own = array_slice($own, 0, -$sectionLength);
        }
        // An index owns its leading name, not the description following
        // it, when member titles corroborate that name as branding.
        $indexBrands = $this->sectionTitleBrands($route, $files, $siteNameSegments, true);
        if ( count($own) > 1 && in_array(mb_strtolower($own[0]), array_map('mb_strtolower', $indexBrands), true) ) {
            $own = array($own[0]);
        }
        // Keep the source separators between any surviving segments.
        preg_match_all(self::DOCUMENT_TITLE_SEPARATOR, $documentTitle, $separators);
        $label = $own[0];
        foreach ( array_slice($own, 1) as $index => $segment ) {
            $label .= $separators[0][$offset + $index] . $segment;
        }
        return $label;
    }

    /**
     * Heading lines an author stylesheet stacks by displaying inline elements
     * as blocks (`.hero>span{display:block}`) carry no whitespace in the
     * markup. Put a space at each edge of those elements so the flattened
     * heading keeps the word break the visitor sees. The display is the
     * element's cascaded value at the desktop reference viewport, so a later
     * or more specific inline rule keeps an intentional split joined.
     *
     * A button, or a link the author boxed into a control of its own (an
     * `inline-flex` call to action beside the heading text), is not part of
     * the heading's name, so it is removed while the heading keeps other
     * text. A link that runs inline with the text stays.
     *
     * @param list<array<string, mixed>> $stylesheets
     */
    private static function withStylesheetHeadingLineBreaks(string $html, array $stylesheets): string
    {
        if ( ! preg_match('/<h[1-6]\b/i', $html) ) {
            return $html;
        }
        $rules = array() !== $stylesheets ? AuthorStyleRules::declaring($stylesheets, array('display')) : array();
        $boxes = array_filter($rules, static fn (array $rule): bool => 1 === preg_match(self::BOX_DISPLAY, trim($rule['declarations']['display'])));
        if ( array() === $boxes && ! preg_match('/<button\b|<a\b[^>]*\sstyle\s*=\s*["\'][^"\']*display\s*:\s*(?:inline-)?(?:block|flex|grid)/i', $html) ) {
            return $html;
        }
        $resolve = AuthorStyleRules::resolver($rules);
        $display = static fn (DOMElement $element): string => trim($resolve($element, array('display'), StyleResolver::DESKTOP_REFERENCE_WIDTH)['display'] ?? '');
        $dom = HtmlSerialization::parseDocument($html);
        $xpath = new DOMXPath($dom);
        $headings = '//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]';
        $changed = false;
        $controls = array();
        foreach ( $xpath->query($headings . '//*[self::a or self::button]') ?: array() as $control ) {
            if ( $control instanceof DOMElement && ( 'button' === $control->nodeName || 1 === preg_match(self::BOX_DISPLAY, $display($control)) ) ) {
                $controls[] = $control;
            }
        }
        foreach ( $controls as $control ) {
            $heading = $xpath->query('ancestor::*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][1]', $control)?->item(0);
            if ( null !== $heading && null !== $control->parentNode && '' !== trim(str_replace($control->textContent, '', $heading->textContent)) ) {
                $control->parentNode->removeChild($control);
                $changed = true;
            }
        }
        $inline = 'self::span or self::a or self::em or self::strong or self::b or self::i or self::small or self::mark or self::label';
        foreach ( $xpath->query($headings . '//*[' . $inline . ']') ?: array() as $element ) {
            if ( ! $element instanceof DOMElement || null === $element->parentNode ) {
                continue;
            }
            if ( 1 === preg_match(self::BLOCK_LINE_DISPLAY, $display($element)) ) {
                $element->parentNode->insertBefore($dom->createTextNode(' '), $element);
                $element->parentNode->insertBefore($dom->createTextNode(' '), $element->nextSibling);
                $changed = true;
            }
        }
        $root = $dom->documentElement;
        return $changed && $root instanceof DOMElement ? ($dom->saveHTML($root) ?: $html) : $html;
    }

    /** Remove heading candidates in comments/complementary/sidebar/page-footer regions, forms, or after the entry body. */
    private static function withoutTitleHeadingChrome(string $html): string
    {
        $dom = HtmlSerialization::parseDocument($html);
        $xpath = new \DOMXPath($dom);
        // The role on page content beside the native footer is not a footer.
        $contentRoles = array_filter(iterator_to_array($xpath->query('//*[@role="contentinfo"]') ?: array(), false), static fn(mixed $node): bool => $node instanceof \DOMElement && '' === ShellLandmarkPolicy::elementLandmarkKind($node));
        foreach ($contentRoles as $node) $node->removeAttribute('role');
        $entryBody = 'contains(concat(" ", normalize-space(@class), " "), " entry-content ") or contains(concat(" ", normalize-space(@class), " "), " wp-block-post-content ")';
        $chrome = 'self::aside or @id="comments" or contains(@class, "comments") or @role="complementary" or @role="contentinfo" or self::form'
            . ' or ((contains(concat(" ", normalize-space(@class), " "), " sidebar ") or @id="sidebar") and not(self::body or descendant::main))'
            . ' or ((self::footer or contains(concat(" ", normalize-space(@class), " "), " footer ")) and not(ancestor::main or ancestor::article or ancestor::section))';
        // Most pages have no entry-body marker. Testing the preceding axis
        // for every heading otherwise walks the same document prefix hundreds
        // of times even though no preceding element can satisfy it.
        $hasEntryBody = 0 < $xpath->query('//*[' . $entryBody . ']')->length;
        $headings = $xpath->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][ancestor-or-self::*[' . $chrome . ']' . ($hasEntryBody ? ' or preceding::*[' . $entryBody . ']' : '') . ']');
        $nodes = array();
        foreach ($headings ?: array() as $node) $nodes[] = $node;
        if (array() === $nodes) return $html;
        foreach ($nodes as $node) $node->parentNode?->removeChild($node);
        $root = $dom->documentElement;
        return $root instanceof \DOMElement ? ($dom->saveHTML($root) ?: $html) : $html;
    }

    /**
     * The document without subtrees a visitor cannot see at rest: elements
     * with the `hidden` attribute or `aria-hidden="true"`, closed `<dialog>`s,
     * and `<template>` contents.
     */
    private static function withoutHiddenSubtrees(string $html): string
    {
        if ( ! preg_match('/<(?:[a-z][a-z0-9-]*\b[^>]*\s(?:hidden(?=[\s=\/>])|aria-hidden\s*=\s*["\']?true)|template\b|dialog\b)/i', $html) ) {
            return $html;
        }
        $dom = HtmlSerialization::parseDocument($html);
        $xpath = new \DOMXPath($dom);
        $hidden = $xpath->query('//*[@hidden] | //*[translate(@aria-hidden, "TRUE", "true") = "true"] | //template | //dialog[not(@open)]');
        $nodes = array();
        foreach ( $hidden ?: array() as $node ) {
            $nodes[] = $node;
        }
        foreach ( $nodes as $node ) {
            $node->parentNode?->removeChild($node);
        }
        $root = $dom->documentElement;
        return $root instanceof \DOMElement ? ($dom->saveHTML($root) ?: $html) : $html;
    }

    /** The document's Open Graph title, normalized like a heading label. */
    private static function openGraphTitle(string $html): string
    {
        foreach ( HtmlTagScanner::scan($html, 'meta') as $meta ) {
            $attributes = HtmlTagScanner::attributes($meta['tag']);
            if ( 'og:title' !== strtolower($attributes['property'] ?? $attributes['name'] ?? '') ) {
                continue;
            }
            $value = html_entity_decode($attributes['content'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $value)) ?? '');
        }
        return '';
    }

    /**
     * Multilingual headings often carry one `lang`-tagged child per language
     * and show only the active one. Keep the document language's text.
     */
    private function withoutOtherLanguageText(string $headingHtml, string $documentHtml): string
    {
        if ( ! preg_match('/<html\b[^>]*\blang\s*=\s*["\']?([a-z]+)/i', $documentHtml, $documentLang) ) {
            return $headingHtml;
        }
        $language = strtolower($documentLang[1]);
        $filtered = preg_replace_callback(
            '/<([a-z][a-z0-9]*)\b[^>]*\blang\s*=\s*["\']?([a-z]+)[^>]*>.*?<\/\1\s*>/is',
            static fn (array $match): string => strtolower($match[2]) === $language ? $match[0] : '',
            $headingHtml
        );

        return is_string($filtered) && '' !== trim(strip_tags($filtered)) ? $filtered : $headingHtml;
    }

    /** @param array<int, array<string, mixed>> $files */
    private function inboundPageLabel(array $files, string $path): string
    {
        return $this->inboundPageLabels($files, $path, true)[0] ?? '';
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return list<string>
     */
    private function inboundPageLabels(array $files, string $path, bool $first = false): array
    {
        $labels = array();
        $routeKey = static fn (string $value): string => rtrim(preg_replace('#(?:^|/)index\.html?$#i', '/', $value) ?? $value, '/');
        foreach ( $files as $file ) {
            $sourcePath = (string) ($file['path'] ?? '');
            if ( 'html' !== ($file['kind'] ?? '') || $sourcePath === $path ) {
                continue;
            }
            preg_match_all('/(<a\b[^>]*>)(.*?)<\/a\s*>/is', (string) ($file['content'] ?? ''), $anchors, PREG_SET_ORDER);
            foreach ( $anchors as $anchor ) {
                $href = html_entity_decode(HtmlTagScanner::attribute($anchor[1], 'href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ( '' === $href || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $href) || null !== parse_url($href, PHP_URL_FRAGMENT) ) {
                    continue;
                }
                $target = ArtifactPath::linkedFilePath($href, $sourcePath, $files);
                if ( $routeKey($target) !== $routeKey($path) ) {
                    continue;
                }
                $label = self::anchorLabel($anchor[2]);
                if ( '' !== $label ) {
                    $labels[] = $label;
                    if ( $first ) {
                        return $labels;
                    }
                }
            }
        }
        return $labels;
    }

    /** @var array<string, array<string, string>> Menu labels by route, by site hash. */
    private array $navigationPageLabels = array();

    /**
     * The first label the site's navigation gives each route it links to, read
     * once per site. A fragment link names a section, not the page.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, string>
     */
    private function navigationPageLabels(array $files, string $entryPath): array
    {
        $site = self::siteKey($files);
        if ( isset($this->navigationPageLabels[$site]) ) {
            return $this->navigationPageLabels[$site];
        }
        $labels = array();
        $read = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') ) {
                continue;
            }
            $sourcePath = (string) ($file['path'] ?? '');
            foreach ( $this->navigationAnchors((string) ($file['content'] ?? '')) as $anchor ) {
                $href = html_entity_decode($anchor['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $link = ArtifactPath::directory($sourcePath) . "\0" . $href;
                if ( isset($read[$link]) || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $href) || null !== parse_url($href, PHP_URL_FRAGMENT) ) {
                    continue;
                }
                $read[$link] = true;
                // A root-relative link starts at the front page's directory.
                $target = ArtifactPath::resolveRelativePath(ltrim($href, '/'), str_starts_with($href, '/') ? $entryPath : $sourcePath);
                $labels[ArtifactPath::routePath($target)] ??= $anchor['label'];
            }
        }
        if ( count($this->navigationPageLabels) >= 16 ) {
            $this->navigationPageLabels = array();
        }
        return $this->navigationPageLabels[$site] = $labels;
    }

    /** @param array<int, array<string, mixed>> $files */
    private static function siteKey(array $files): string
    {
        return hash('xxh128', implode("\0", array_map(static fn (array $file): string => (string) ($file['path'] ?? '') . ':' . strlen((string) ($file['content'] ?? '')), $files)));
    }

    /** @var array<string, array<string, true>> Internal link labels by site hash. */
    private array $siteLinkLabels = array();

    /**
     * Lower-cased labels of the site's own links (navigation, footer menus),
     * read once per site.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private function siteLinkLabels(array $files): array
    {
        $key = self::siteKey($files);
        if ( isset($this->siteLinkLabels[$key]) ) {
            return $this->siteLinkLabels[$key];
        }
        $labels = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') ) {
                continue;
            }
            preg_match_all('/(<a\b[^>]*>)(.*?)<\/a\s*>/is', (string) ($file['content'] ?? ''), $anchors, PREG_SET_ORDER);
            foreach ( $anchors as $anchor ) {
                $href = html_entity_decode(HtmlTagScanner::attribute($anchor[1], 'href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ( '' === $href || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $href) ) {
                    continue;
                }
                $label = self::anchorLabel($anchor[2]);
                if ( '' !== $label ) {
                    $labels[mb_strtolower($label)] = true;
                }
            }
        }
        if ( count($this->siteLinkLabels) >= 16 ) {
            $this->siteLinkLabels = array();
        }
        return $this->siteLinkLabels[$key] = $labels;
    }

    private static function anchorLabel(string $anchorHtml): string
    {
        $text = html_entity_decode(strip_tags($anchorHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{Cf}+/u', '', $text) ?? $text) ?? '');
    }

    private function headingIsHyperlinkChrome(string $headingHtml): bool
    {
        $remaining = trim($headingHtml);
        while ( preg_match('/^<(?:span|mark)\b[^>]*>([\s\S]*)<\/(?:span|mark)>$/is', $remaining, $match) ) {
            $remaining = trim($match[1]);
        }

        return (bool) preg_match('/^<a\b[^>]*>[\s\S]*<\/a>$/is', $remaining);
    }

    /**
     * The first navigation label that targets the front page.
     *
     * These are the same anchors navigation_links are built from: a
     * core/navigation-link comment, else an anchor inside nav. Fragment links
     * name a section of the front page, never the page itself. A label that is
     * only the shared site name is not the page name.
     *
     * @param array<int, array<string, mixed>> $files
     * @param list<string> $siteNameSegments
     */
    public function entryNavigationLabel(array $files, array $siteNameSegments): string
    {
        $siteName = implode(' ', $siteNameSegments);
        $plain = '';
        foreach ( $files as $file ) {
            if ( ! is_array($file) || 'html' !== ($file['kind'] ?? '') ) {
                continue;
            }
            foreach ( $this->navigationAnchors((string) ($file['content'] ?? '')) as $anchor ) {
                if ( '/' !== ArtifactPath::routePath($anchor['href']) ) {
                    continue;
                }
                $label = $anchor['label'];
                if ( '' === $label || ( '' !== $siteName && $label === $siteName ) ) {
                    continue;
                }
                $fragment = parse_url($anchor['href'], PHP_URL_FRAGMENT);
                if ( ( ! is_string($fragment) || '' === $fragment ) && '' === $plain ) {
                    $plain = $label;
                }
                if ( '' !== $plain ) {
                    return $plain;
                }
            }
        }

        return $plain;
    }

    /**
     * @return array<int, array{href: string, label: string}>
     */
    private function navigationAnchors(string $html): array
    {
        if ( '' === trim($html) ) {
            return array();
        }
        $anchors = array();
        if ( preg_match_all('/<!--\s*wp:(?:navigation-link|navigation-submenu)\s+(\{.*?\})\s*\/?-->/s', $html, $matches) ) {
            foreach ( $matches[1] as $json ) {
                $attrs = json_decode((string) $json, true);
                if ( ! is_array($attrs) ) {
                    continue;
                }
                $href = is_string($attrs['url'] ?? null) ? trim($attrs['url']) : '';
                $host = parse_url($href, PHP_URL_HOST);
                $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(ArrayField::string($attrs, 'label')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
                if ( '' !== $href && '' !== $label && ( ! is_string($host) || '' === $host ) ) {
                    $anchors[] = array('href' => $href, 'label' => $label);
                }
            }
        }
        if ( array() !== $anchors ) {
            return $anchors;
        }
        if ( ! preg_match_all('/<nav\b[^>]*>(.*?)<\/nav>/is', $html, $navMatches) ) {
            return array();
        }
        foreach ( $navMatches[1] as $navHtml ) {
            if ( ! preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/is', (string) $navHtml, $anchorMatches, PREG_SET_ORDER) ) {
                continue;
            }
            foreach ( $anchorMatches as $anchorMatch ) {
                $href = HtmlTagScanner::attribute('<a' . $anchorMatch[1] . '>', 'href');
                $host = parse_url($href, PHP_URL_HOST);
                if ( is_string($host) && '' !== $host ) {
                    continue;
                }
                $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $anchorMatch[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
                if ( '' === $href || '' === $label ) {
                    continue;
                }
                $anchors[] = array('href' => $href, 'label' => $label);
            }
        }

        return $anchors;
    }
}
