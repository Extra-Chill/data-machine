<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Css\ClassAttributeSelectorProjection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CoreSelectorScoping;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityProjection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EditorShellBoundary;

/**
 * WordPress runtime compatibility CSS projected from authored stylesheets.
 */
final class WordPressCompatCss
{
    /** @var array<string, string> */
    private array $cssCache = array();
    /** @var array{string, string, string}|null */
    private ?array $specificityShims = null;
    /** @var list<string>|null */
    private ?array $siteMarkerDocuments = null;
    /** @var array<string, string> */
    private array $documentSiteMarkers = array();
    private ?ClassAttributeSelectorProjection $classAttributeSelectors = null;
    /** @var list<\DOMDocument>|null Source documents an authored replay must match in. */
    private ?array $sourceDocuments = null;
    /** @var array<string, list<\DOMElement>> Source elements by `*`, tag, `.class` and `#id`. */
    private array $sourceCandidates = array();
    /** @var array<string, true> Identifier tokens any page script names. */
    private array $scriptTokens = array();
    /** @var array<string, bool> */
    private array $sourceLiveness = array();

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, string> $scriptContents
     */
    public function css(string $authoredCss, array $files, array $scriptContents): string
    {
        $this->prepareSpecificityContext($authoredCss, $files);
        $cacheKey = hash('sha256', $authoredCss . "\0" . implode("\0", $this->specificityShims) . "\0" . hash('sha256', implode("\0", $scriptContents)));
        if ( array_key_exists($cacheKey, $this->cssCache) ) {
            return $this->cssCache[$cacheKey];
        }
        $this->prepareSourceLiveness($scriptContents);
        // Replayed selectors land on projected blocks, which carry engine class
        // tokens; authored class substrings must not start matching those.
        return $this->cssCache[$cacheKey] = EngineMarker::compactDeviceScope($this->classAttributeSelectors()->stylesheet($this->navigationCompatCss($authoredCss)
            . $this->rootStartupClassCompatCss($authoredCss, $scriptContents)
            . $this->coreRuntimeCompatCss($authoredCss, $files)));
    }

    /**
     * Native correspondence shares the original rule's declaration body and
     * layer identity. In particular an anonymous import layer cannot be reopened
     * by a later replay stylesheet: each replay would create a different layer.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public function projectNavigationStylesheet(string $css, array $files, bool $importedLayer = false): string
    {
        $this->prepareSpecificityContext($css, $files);
        return (new CssStylesheetTransformer())->transform($css, function (string $prelude, string $body, array $ancestors) use ($importedLayer): string|array {
            if (!$importedLayer && !array_filter($ancestors, static fn(string $ancestor): bool => 1 === preg_match('/^@layer\b/i', trim($ancestor)))) return $prelude;
            $selectors = $this->navigationProjectedSelectors($prelude, $body);
            if (array() === $selectors) return $prelude;
            return array(array('prelude' => $this->classAttributeSelectors()->selector(rtrim($prelude) . ', ' . implode(', ', $selectors)), 'body' => $body));
        });
    }

    /** @param array<int, array<string, mixed>> $files */
    private function prepareSpecificityContext(string $css, array $files): void
    {
        $htmlTexts = array();
        foreach ($files as $file) {
            if ('html' === ($file['kind'] ?? '')) {
                $htmlTexts[] = (string) ($file['content'] ?? '');
            }
        }
        // Every stylesheet of a site is projected against the same documents.
        // Scan them once per document set, then check only the stylesheet.
        if ($htmlTexts !== $this->siteMarkerDocuments) {
            $this->siteMarkerDocuments = $htmlTexts;
            $this->documentSiteMarkers = array();
            $this->classAttributeSelectors = null;
            $this->sourceDocuments = null;
        }
        $this->specificityShims = array(
            $this->siteMarker('specificity', $css, $htmlTexts),
            $this->siteMarker('specificity-class', $css, $htmlTexts),
            $this->siteMarker('specificity-id', $css, $htmlTexts)
        );
    }

    /**
     * Replays are tested against the documents they will style. Scripts can
     * add any class or id they name, so their tokens count as possible.
     *
     * @param array<int, string> $scriptContents
     */
    private function prepareSourceLiveness(array $scriptContents): void
    {
        $tokens = array();
        foreach ($scriptContents as $script) {
            preg_match_all('/[A-Za-z_][\w-]*/', $script, $matches);
            $tokens += array_fill_keys($matches[0], true);
        }
        if (null !== $this->sourceDocuments && $tokens === $this->scriptTokens) return;
        $this->scriptTokens = $tokens;
        $this->sourceLiveness = array();
        $this->sourceDocuments = array();
        $this->sourceCandidates = array('*' => array());
        foreach ($this->siteMarkerDocuments ?? array() as $html) {
            $document = HtmlSerialization::parseDocument($html);
            $this->sourceDocuments[] = $document;
            foreach ($document->getElementsByTagName('*') as $element) {
                $this->sourceCandidates['*'][] = $element;
                $this->sourceCandidates[strtolower($element->tagName)][] = $element;
                // Keys follow CssSelectorMatcher: class tokens split on HTML
                // whitespace, and an id is also held by its editor anchor class.
                $ids = $element->hasAttribute('id') ? array($element->getAttribute('id') => true) : array();
                foreach (array_unique(preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array()) as $class) {
                    if ('' === $class) continue;
                    $this->sourceCandidates['.' . $class][] = $element;
                    if (null !== ($anchorId = EngineMarker::editorAnchorId($class))) $ids[$anchorId] = true;
                }
                foreach (array_keys($ids) as $id) $this->sourceCandidates['#' . $id][] = $element;
            }
        }
    }

    /**
     * An authored arm replays onto native navigation only when it can style a
     * source element. A static arm (plain type, class, id and structural
     * parts, none of them named by a script or a route state) that matches no element in any
     * source document styles nothing in the converted site either: a theme
     * stylesheet shared by many sites carries rules for markup this site never
     * renders. Arms the matcher cannot evaluate are replayed as before.
     */
    /** Whether a rule body shows its box: visible, fully opaque or displayed. */
    private static function revealsBox(string $body): bool
    {
        foreach ( CssRuleAnalyzer::declarations($body, array( 'visibility', 'opacity', 'display' )) as [ 'name' => $name, 'value' => $value ] ) {
            $value = CssValueInspector::comparable($value);
            if ( match ( $name ) {
                'visibility' => 'visible' === $value,
                'opacity' => 1 === preg_match('/^1(?:\.0+)?$/D', $value),
                default => 'none' !== $value,
            } ) {
                return true;
            }
        }

        return false;
    }

    private function mayMatchSource(string $selector): bool
    {
        if (null === $this->sourceDocuments || array() === $this->sourceDocuments) return true;
        $selector = trim($this->selectorWithoutComments($selector));
        if (isset($this->sourceLiveness[$selector])) return $this->sourceLiveness[$selector];
        $static = 1 !== preg_match('/[\[\\\\]|:(?!first-child|last-child|nth-child\(|hover|focus|active|visited|focus-visible|focus-within|link)/', preg_replace('/:(?:hover|focus|active|visited|focus-visible|focus-within|link)$/', '', $selector) ?? $selector);
        if ($static) {
            preg_match_all('/[.#]([A-Za-z_][\w-]*)/', $selector, $tokens);
            foreach ($tokens[1] as $token) {
                // Route-state projection strips the served item's state
                // classes from the documents, and the structure replay
                // materializes reveal states; neither is in the documents.
                if (isset($this->scriptTokens[$token]) || SourceClassIdentity::containsCurrentStateToken($token) || 1 === preg_match('/^' . SourceClassIdentity::REVEAL_STATE . '$/i', $token)) $static = false;
            }
        }
        $parsed = $static ? CssSelectorMatcher::parse($selector) : array('supported' => false);
        if (!($parsed['supported'] ?? false)) return $this->sourceLiveness[$selector] = true;
        // Only an evaluable arm reaches the index. Every compound of the parsed
        // selector must match a source element, so a required tag, class or id
        // no document carries makes the arm dead, and the subject is sought
        // only among elements holding the rarest requirement of the last
        // compound. Negated and alternative arguments require nothing.
        $candidateKey = '*';
        $last = count($parsed['compounds']) - 1;
        foreach ($parsed['compounds'] as $index => $compound) {
            $keys = array_merge(
                null === $compound['type'] ? array() : array(strtolower($compound['type'])),
                array_map(static fn(string $class): string => '.' . $class, $compound['classes']),
                array_map(static fn(string $id): string => '#' . $id, $compound['ids'])
            );
            foreach ($keys as $key) {
                if (!isset($this->sourceCandidates[$key])) return $this->sourceLiveness[$selector] = false;
                if ($index === $last && count($this->sourceCandidates[$key]) < count($this->sourceCandidates[$candidateKey])) $candidateKey = $key;
            }
        }
        foreach ($this->sourceCandidates[$candidateKey] as $element) {
            if (CssSelectorMatcher::matches($element, $parsed, true)['matches']) return $this->sourceLiveness[$selector] = true;
        }
        return $this->sourceLiveness[$selector] = false;
    }

    /** Class attribute predicates bound to the class tokens of every source document. */
    private function classAttributeSelectors(): ClassAttributeSelectorProjection
    {
        return $this->classAttributeSelectors ??= ClassAttributeSelectorProjection::fromHtmlDocuments($this->siteMarkerDocuments ?? array());
    }

    /**
     * The first site marker that neither the stylesheet nor any document uses.
     * The first one free in the documents is that marker unless the
     * stylesheet happens to use it, when the full search decides.
     *
     * @param list<string> $htmlTexts
     */
    private function siteMarker(string $kind, string $css, array $htmlTexts): string
    {
        $marker = $this->documentSiteMarkers[$kind] ??= AuthorStyleAnalysis::allocateSiteMarker($kind, $htmlTexts);
        return str_contains($css, $marker) ? AuthorStyleAnalysis::allocateSiteMarker($kind, array_merge(array($css), $htmlTexts)) : $marker;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, string> $scriptContents
     * @return array<string, mixed>|null
     */
    public function asset(array $files, string $staticCss, array $scriptContents, array &$diagnostics = array()): ?array
    {
        $css = trim($this->css($staticCss, $files, $scriptContents));
        // ID-only source navigation has no copied author class to scope its
        // runtime replay. Both native navigation routes already stamp these
        // importer classes; a weightless gate preserves the source cascade.
        $css = (new CssStylesheetTransformer())->transform($css, static function (string $prelude): string {
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            if ( null === $selectors ) {
                return $prelude;
            }
            foreach ( $selectors as &$selector ) {
                if ( ! (new CoreSelectorScoping())->selectorIsScoped($selector) ) {
                    $selector = preg_replace('/\.wp-block-navigation(?![\w-])/', '.wp-block-navigation:where(.blocks-engine-list-navigation,.blocks-engine-direct-navigation)', $selector) ?? $selector;
                }
            }
            return implode(',', $selectors);
        });
        if ( '' === $css ) {
            return null;
        }

        $css = (new CoreSelectorScoping())->dropUnscoped($css, 'wordpress-compat', $diagnostics);
        if ( '' === trim($css) ) {
            return null;
        }

        $hash = hash('sha256', $css);
        $path = 'assets/css/wordpress-compat-' . substr($hash, 0, 16) . '.css';
        return array(
            'source'      => 'wordpress-compat',
            'path'        => $path,
            'target_path' => $path,
            'kind'        => 'css',
            'role'        => 'stylesheet',
            'intent'      => 'style',
            'media_type'  => 'text/css',
            'mime_type'   => 'text/css',
            'bytes'       => strlen($css),
            'binary'      => false,
            'content'     => $css,
            'hash'        => $hash,
        );
    }

    private function navigationCompatCss(string $css): string
    {
        $rules = $this->navigationCompatRules($css);
        if ( array() === $rules ) {
            return '';
        }

        return "\n\n/* wp-compat: replay source nav anchor selectors and structure in authored order */\n" . implode("\n", $rules);
    }

    /**
     * A responsive menu states its compact anchor box inside a breakpoint, so
     * the replay has to follow the source into its conditional groups.
     *
     * A selector that names the source list is the structure pass's to map:
     * that pass rewrites `li` and `a` against core's container. Mapping it here
     * as a bare anchor would fuse `.wp-block-navigation` onto the list item
     * instead of the menu.
     *
     * @return array<int, string>
     */
    private function navigationCompatRules(string $css): array
    {
        $rules = array();
        foreach ( $this->topLevelCssRules($css, true) as $rule ) {
            // The rule scanner keeps preceding comments on the selector, so an
            // at-rule introduced by a section banner still has to be recognized
            // as one.
            $selectorList = trim($this->selectorWithoutComments($rule['selector']));
            $body = $rule['body'];
            if ( '' === $body ) {
                continue;
            }

            if ( str_starts_with($selectorList, '@') ) {
                // Layered rules already carry their native selectors in the
                // authored stream. Replaying them would change anonymous layer
                // identity and can invert !important layer precedence.
                if ( ! preg_match('/^@(media|supports|container)\b/i', $selectorList) ) {
                    continue;
                }
                $nested = $this->navigationCompatRules($body);
                if ( array() !== $nested ) {
                    $rules[] = $selectorList . ' {' . implode('', $nested) . '}';
                }
                continue;
            }
            $mappedSelectors = $this->navigationProjectedSelectors($selectorList, $body);
            if ( array() !== $mappedSelectors ) {
                $rules[] = implode(', ', $mappedSelectors) . ' { ' . $body . ' }';
            }
        }

        return $rules;
    }

    /**
     * Replayed navigation selectors. Navigation adds no editor list layer.
     *
     * @return list<string>
     */
    private function navigationProjectedSelectors(string $selectorList, string $body): array
    {
        $none = array();
        if (str_contains(strtolower($body), 'url(') || (str_contains($selectorList, EditorShellBoundary::EDITOR_SCOPE) && str_contains($body, '{'))) return $none;
        $mapped = array();
        foreach ($this->splitSelectorList($selectorList) as $selector) {
            if (!$this->mayMatchSource($selector)) continue;
            $targets = array();
            if (array() !== CssRuleAnalyzer::declarations($body, array('display'))) {
                $container = $this->mapNavigationContainerSelector($selector);
                if (null !== $container) $targets[] = $container;
            }
            $structure = $this->mapNavigationStructureSelector($selector, $body);
            $replays = array_merge($targets, array() === $structure ? $this->mapNavigationAnchorSelector($selector) : $structure);
            foreach ($replays as $index => $target) {
                $target = $this->withSourceOwnedScope($target);
                $weighed = $this->navigationSourceWeight($selector, $index < count($targets) ? $target : $this->withServedRouteCurrentState($target));
                // A replay of an editor-only rule is already editor-scoped.
                if (null !== $weighed && !array_key_exists($weighed['selector'], $mapped)) $mapped[$weighed['selector']] = str_contains($selector, '.editor-styles-wrapper') ? null : $weighed;
            }
        }
        return array_keys($mapped);
    }

    /**
     * The classes before the menu's own compound name its source ancestors.
     * One that WordPress also puts on the body (`home`, `single`) would match
     * every menu of that page, so it names the source element's marker, as
     * the author stylesheet does.
     */
    private function withSourceOwnedScope(string $target): string
    {
        if ( 1 !== preg_match('/^(.*?[\s>+~])?[^\s>+~]*\.wp-block-navigation(?![\w-])/s', $target, $match) || '' === ($match[1] ?? '') ) {
            return $target;
        }
        return (string) preg_replace_callback(
            '/\[[^\]]*\]|\.([A-Za-z_-][\w-]*)/',
            static fn (array $class): string => SourceClassIdentity::isContextClass($class[1] ?? '') ? '.' . SourceClassIdentity::marker($class[1]) : $class[0],
            $match[1]
        ) . substr($target, strlen($match[1]));
    }

    /**
     * The converter compiles a source snapshot's current item in its peers'
     * shape and leaves its state class behind, so a shared menu is the same
     * on every route. WordPress marks the served route's item with
     * `aria-current` instead. A replayed state class on a navigation item or
     * its anchor therefore also matches that hook; the class itself stays for
     * scripts that still toggle it at runtime. Every replayed target is
     * weighed by its source selector's shims, so the cascade is unchanged.
     */
    private function withServedRouteCurrentState(string $selector): string
    {
        return (string) preg_replace_callback(
            '/(\.wp-block-navigation-item(?:__content)?)(?![\w-])((?:\.[A-Za-z_][\w-]*|\[[^\]]*\])*)/',
            static function (array $match): string {
                $served = '.wp-block-navigation-item' === $match[1]
                    ? ':has(.wp-block-navigation-item__content[aria-current="page"])'
                    : '[aria-current]';
                $tail = (string) preg_replace_callback(
                    '/\.([A-Za-z_][\w-]*)/',
                    static fn(array $class): string => MenuVocabulary::containsCurrentStateToken($class[1]) && !str_starts_with($class[1], 'blocks-engine-')
                        ? ':is(.' . $class[1] . ',' . $served . ')'
                        : $class[0],
                    $match[2]
                );
                return $match[1] . $tail;
            },
            $selector
        );
    }

    private function mapNavigationContainerSelector(string $selector): ?string
    {
        if ( str_contains($selector, '.wp-block-navigation') || ! preg_match('/([^\s>+~]+)\s*$/', trim($selector), $match, PREG_OFFSET_CAPTURE) ) {
            return null;
        }

        $compound = (string) ($match[1][0] ?? '');
        if ( ! preg_match('/(?:^|[.#_-])(?:' . MenuVocabulary::unconditionalMenuTokenRegexFragment() . ')(?:$|[.#_:-])/i', $compound)
            || ! preg_match('/(?:^|[.#_-])(?:collapsed|mobile|drawer|overlay|offcanvas|responsive)(?:$|[.#_:-])/i', $compound) ) {
            return null;
        }

        $pseudoOffset = false;
        if ( preg_match('/:{1,2}/', $compound, $pseudoMatch, PREG_OFFSET_CAPTURE) ) {
            $pseudoOffset = (int) $pseudoMatch[0][1];
        }
        $mappedCompound = false === $pseudoOffset
            ? $compound . '.wp-block-navigation'
            : substr($compound, 0, $pseudoOffset) . '.wp-block-navigation' . substr($compound, $pseudoOffset);

        return substr($selector, 0, (int) $match[1][1]) . $mappedCompound;
    }

    /** @param array<int, string> $scriptContents */
    private function rootStartupClassCompatCss(string $css, array $scriptContents): string
    {
        $classes = $this->rootStartupClassNames($scriptContents);
        if ( array() === $classes ) {
            return '';
        }

        $rules = array();
        foreach ( $this->topLevelCssRules($css) as $rule ) {
            $body = $rule['body'];
            if ( '' === $body || str_contains(strtolower($body), 'url(') ) {
                continue;
            }

            $mappedSelectors = array();
            foreach ( $this->splitSelectorList($rule['selector']) as $selector ) {
                foreach ( $classes as $class ) {
                    $mapped = preg_replace('/\b(body|html)\.' . preg_quote($class, '/') . '\b/', '$1', $selector, 1, $count);
                    if ( 1 === $count && is_string($mapped) ) {
                        $mappedSelectors[trim($mapped)] = true;
                    }
                }
            }

            if ( array() !== $mappedSelectors ) {
                $rules[] = implode(', ', array_keys($mappedSelectors)) . ' { ' . $body . ' }';
            }
        }

        if ( array() === $rules ) {
            return '';
        }

        return "\n\n/* wp-compat: materialize stable source startup root classes */\n" . implode("\n", $rules);
    }

    /**
     * @param array<int, string> $scriptContents
     * @return array<int, string>
     */
    private function rootStartupClassNames(array $scriptContents): array
    {
        $added = array();
        $removed = array();
        foreach ( $scriptContents as $script ) {
            if ( preg_match_all('/\$\(\s*(["\'])(?:body|html)\1\s*\)\s*\.\s*addClass\s*\(\s*(["\'])([^"\']+)\2\s*\)/', $script, $matches) ) {
                foreach ( $matches[3] as $classList ) {
                    foreach ( SourceDom::tokens((string) $classList) as $class ) {
                        if ( preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $class) ) {
                            $added[$class] = true;
                        }
                    }
                }
            }
            if ( preg_match_all('/document\s*\.\s*(?:body|documentElement)\s*\.\s*classList\s*\.\s*add\s*\(\s*(["\'])([A-Za-z_][A-Za-z0-9_-]*)\1\s*\)/', $script, $matches) ) {
                foreach ( $matches[2] as $class ) {
                    $added[(string) $class] = true;
                }
            }
            if ( preg_match_all('/(?:removeClass|toggleClass|classList\s*\.\s*(?:remove|toggle))\s*\([^)]*(["\'])([A-Za-z_][A-Za-z0-9_-]*)\1/', $script, $matches) ) {
                foreach ( $matches[2] as $class ) {
                    $removed[(string) $class] = true;
                }
            }
        }

        return array_values(array_diff(array_keys($added), array_keys($removed)));
    }

    /** @param array<int, array<string, mixed>> $files */
    private function coreRuntimeCompatCss(string $css, array $files): string
    {
        $rules = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || ! is_string($file['content'] ?? null) ) {
                continue;
            }
            if ( preg_match('/\baria-current\s*=|\b(?:id|class)\s*=\s*(?:"[^"]*(?:active|current|selected)[^"]*"|\'[^\']*(?:active|current|selected)[^\']*\'|[^\s>]*(?:active|current|selected)[^\s>]*)/i', $file['content']) ) {
                $rules['current-navigation'] = '.blocks-engine-current-navigation-underline>.wp-block-navigation-item__content { text-decoration:underline }';
                break;
            }
        }

        foreach ( $this->topLevelCssRules($css, true) as $rule ) {
            if ( str_starts_with(trim($rule['selector']), '@') ) {
                if ( '' !== $this->coreRuntimeCompatCss($rule['body'], array()) ) {
                    $rules['search-icon'] = '.wp-block-search.wp-block-search__icon-button .wp-block-search__button.has-icon>.search-icon { display:block!important;height:1.25em!important }';
                    break;
                }
                continue;
            }
            if ( str_contains($rule['selector'], '.search-icon')
                && ! str_contains($rule['selector'], '.wp-block-search')
                && 'none' === CssValueInspector::declared(SourceDeclarations::parse($rule['body']), 'display') ) {
                $rules['search-icon'] = '.wp-block-search.wp-block-search__icon-button .wp-block-search__button.has-icon>.search-icon { display:block!important;height:1.25em!important }';
                break;
            }
        }

        return array() === $rules
            ? ''
            : "\n\n/* wp-compat: protect core block runtime semantics from source selector collisions */\n" . implode("\n", $rules);
    }

    /**
     * Top-level qualified rules, with nesting and lexical context honoured.
     *
     * This walked the stylesheet byte by byte with its own comment and quote
     * handling, and like every other local copy it did not read escapes — so an
     * escaped brace in a selector desynchronised the block depth and dropped
     * every rule after it. CssSyntaxScanner owns that lexing.
     *
     * @return array<int, array{selector:string,body:string}>
     */
    private function topLevelCssRules(string $css, bool $includeConditionalRules = false): array
    {
        $rules = array();
        $length = strlen($css);
        $state = CssSyntaxScanner::state();
        $start = 0;
        $cursor = 0;

        while ( $cursor < $length ) {
            $cursor += strcspn($css, "\\\"'/*()[]{;", $cursor);
            if ( $cursor >= $length ) break;
            if ( ! CssSyntaxScanner::isTopLevel($state) || '{' !== $css[ $cursor ] ) {
                $isStatementEnd = CssSyntaxScanner::isTopLevel($state) && ';' === $css[ $cursor ];
                $cursor = CssSyntaxScanner::consume($css, $cursor, $state) ?? ( $cursor + 1 );
                if ( $isStatementEnd ) {
                    $start = $cursor;
                }
                continue;
            }

            $closing = CssSyntaxScanner::matchingBrace($css, $cursor);
            if ( null === $closing ) {
                break;
            }

            $selector = trim(substr($css, $start, $cursor - $start));
            if ( '' !== $selector && ( $includeConditionalRules || ! str_starts_with($selector, '@') ) ) {
                $rules[] = array(
                    'selector' => $selector,
                    'body'     => trim(substr($css, $cursor + 1, $closing - $cursor - 1)),
                );
            }

            $start = $cursor = $closing + 1;
        }

        return $rules;
    }

    /**
     * Split a selector list on top-level commas.
     *
     * Delegates to the shared transformer rather than repeating the scan:
     * escapes, comments, quotes, parentheses and brackets all have to be
     * honoured, and this class had its own ~55-line copy of that logic.
     *
     * @return array<int, string>
     */
    private function splitSelectorList(string $selectorList): array
    {
        $selectors = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($selectorList) ?? array() as $selector ) {
            $selector = trim($selector);
            if ( '' !== $selector ) {
                $selectors[] = $selector;
            }
        }

        return $selectors;
    }

    /**
     * @return array<int, string>
     */
    private function mapNavigationAnchorSelector(string $selector): array
    {
        // A single-link state wrapper is folded into Core's navigation item.
        // Its class is capture state, not a navigation container or identity.
        if (preg_match('/\.([A-Za-z_][\w-]*)\s+([>]\s*)?a(?=$|[\s:.#\[])/', $selector, $state, PREG_OFFSET_CAPTURE)
            && MenuVocabulary::containsCurrentStateToken($state[1][0])) {
            $offset = $state[0][1];
            return array(substr($selector, 0, $offset)
                . '.wp-block-navigation-item .wp-block-navigation-item__content[aria-current="page"]'
                . substr($selector, $offset + strlen($state[0][0])));
        }
        if ( ! preg_match('/(^|[\s>+~])a(?=$|[\s:.#\[])/', $selector, $anchorMatch, PREG_OFFSET_CAPTURE) ) {
            return array();
        }

        $separator = (string) ($anchorMatch[1][0] ?? '');
        $anchorStart = (int) $anchorMatch[0][1] + strlen($separator);
        $prefix = substr($selector, 0, $anchorStart);
        if ( 1 !== preg_match('/[.#\[]/', $prefix) || $this->anchorOwnedByNativeLeaf($prefix) ) {
            return array();
        }

        $mapped = preg_replace('/(\s*[>+~]?\s*)a:first-child\b/', '$1.wp-block-navigation-item:first-child > .wp-block-navigation-item__content', $selector);
        $mapped = preg_replace('/(\s*[>+~]?\s*)a:last-child\b/', '$1.wp-block-navigation-item:last-child > .wp-block-navigation-item__content', (string) $mapped);
        $mapped = preg_replace('/(\s*[>+~]?\s*)a:nth-child\(([^)]*)\)/', '$1.wp-block-navigation-item:nth-child($2) > .wp-block-navigation-item__content', (string) $mapped);
        // Core renders a link's classes on its item, so a negated one has to ask both.
        $mapped = preg_replace('/(^|\s*[>+~]\s*|\s+)a((?::not\(\s*[.#][\w-]+\s*\))+)/', '$1.wp-block-navigation-item$2 > .wp-block-navigation-item__content$2', (string) $mapped);
        $mapped = preg_replace('/(^|\s*[>+~]\s*|\s+)a(?![A-Za-z0-9_-])/', '$1.wp-block-navigation-item__content', (string) $mapped);
        $mapped = $this->withoutNavigationLabelSpan((string) $mapped);

        $itemWrapper = $this->mapNavigationPositionalWrapper($mapped, $prefix);
        if (array() !== $itemWrapper) {
            return $itemWrapper;
        }

        $selectors = array();
        $directWrapper = $this->addNavigationClassToLastPrefixCompound($mapped, $anchorStart);
        if ( null !== $directWrapper ) {
            $selectors[$directWrapper] = true;
        }
        $descendantWrapper = $this->insertNavigationDescendantWrapper($mapped, $prefix);
        if ( null !== $descendantWrapper ) {
            $selectors[$descendantWrapper] = true;
        }

        return array_keys($selectors);
    }

    /**
     * Whether the anchor after `$prefix` can only be a native leaf block's own
     * link, never a core/navigation item. Projection lowers subjects onto
     * paragraph and image carriers (`p.carrier > a > *`, `.wp-block-image >
     * a > img`); replaying those as navigation emits arms no element matches:
     * the HTML parser closes a `<p>` before any `<nav>`, so no navigation
     * lies inside one, and a navigation link's parent is its item, never a
     * core/image wrapper, which holds no inner blocks. Alternatives (a comma
     * outside negations) and negations require nothing, so they decide nothing.
     */
    private function anchorOwnedByNativeLeaf(string $prefix): bool
    {
        $required = (string) preg_replace('/:not\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/i', '', $prefix);
        // Sibling combinators and relational pseudos do not establish
        // ancestry: `p + .menu a` and `.menu:has(p) a` can own navigation.
        if ( str_contains($required, ',') || str_contains($required, '.wp-block-navigation')
            || str_contains($required, '+') || str_contains($required, '~')
            || str_contains($required, ':has(')
        ) {
            return false;
        }
        if ( 1 === preg_match('/(?:^|[\s>+~(])p(?=$|[\s>+~.#:\[)])/i', $required) ) {
            return true;
        }
        if ( 1 !== preg_match('/([^\s>+~]+)\s*>\s*$/', $required, $parent) ) {
            return false;
        }
        return 1 === preg_match('/\.wp-block-image(?![\w-])/', $parent[1]);
    }

    /**
     * Core wraps each navigation label in its own span. A source `a span`
     * rule targets authored spans inside the link, so once `a` maps to the
     * item content, its type `span` must not also match that engine-owned
     * wrapper, nor a span carrier standing in for another source tag.
     * `:not(:where())` keeps the selector's specificity unchanged.
     */
    private function withoutNavigationLabelSpan(string $selector): string
    {
        $anchor = strrpos($selector, '.wp-block-navigation-item__content');
        if ( false === $anchor ) {
            return $selector;
        }
        $head = substr($selector, 0, $anchor);
        $tail = substr($selector, $anchor);
        return $head . (preg_replace('/(^|[\s>+~])span(?![A-Za-z0-9_-])/', '$1span:not(:where(.wp-block-navigation-item__label,' . EngineMarker::foreignSubjectCarrier('span') . '))', $tail) ?? $tail);
    }

    /**
     * @return array<int, string>
     */
    private function mapNavigationStructureSelector(string $selector, string $body): array
    {
        $selector = $this->selectorWithoutComments($selector);
        if ( str_contains($selector, '.wp-block-navigation') ) {
            return array();
        }

        $hasListMatch = preg_match('/(^|\s*[>+~]?\s*)(?:ul|ol)((?:[.#][A-Za-z_][A-Za-z0-9_-]*)+)(?=$|[\s>+~:])/', $selector, $listMatch, PREG_OFFSET_CAPTURE);
        if ( 1 !== $hasListMatch ) {
            $hasListMatch = preg_match('/(^|\s*[>+~]?\s*)((?:[.#][A-Za-z_][A-Za-z0-9_-]*)+)(?=\s*>?\s*(?::where\(\.blocks-engine-source-li-|li(?=$|[\s>+~:.#\[])))/', $selector, $listMatch, PREG_OFFSET_CAPTURE);
        }
        if ( 1 !== $hasListMatch ) {
            return array();
        }

        $listClasses = (string) ($listMatch[2][0] ?? '');
        if ( ! preg_match('/(?:nav|menu)/i', $listClasses) ) {
            return array();
        }

        $matchStart = (int) ($listMatch[0][1] ?? 0);
        $matchLength = strlen((string) ($listMatch[0][0] ?? ''));
        $prefix = rtrim(substr($selector, 0, $matchStart));
        $tail = substr($selector, $matchStart + $matchLength);
        if ( '' === trim($tail) ) {
            if ( ! self::revealsBox($body)
                || ! preg_match('/\.' . SourceClassIdentity::REVEAL_STATE . '\b/i', $listClasses) ) {
                return array();
            }
            $stableListClasses = preg_replace('/\.' . SourceClassIdentity::REVEAL_STATE . '\b/i', '', $listClasses);
            if ( ! is_string($stableListClasses) || $stableListClasses === $listClasses || ! preg_match('/(?:nav|menu)/i', $stableListClasses) ) {
                return array();
            }
            $listClasses = $stableListClasses;
        }
        $tail = preg_replace(
            '/:where\(\.blocks-engine-source-li-[A-Za-z0-9_-]+\):not\(' . EngineMarker::specificityPatternBody('specificity') . '\)/',
            '.wp-block-navigation-item',
            $tail
        ) ?? $tail;
        $tail = preg_replace('/(^|[\s>+~])li(?=$|[\s>+~:.#\[])/', '$1.wp-block-navigation-item', $tail) ?? $tail;
        $tail = preg_replace('/(^|[\s>+~])a(?=$|[\s>+~:.#\[])/', '$1.wp-block-navigation-item__content', $tail) ?? $tail;
        $tail = $this->withoutNavigationLabelSpan($tail);
        $runtimeTail = ' .wp-block-navigation__container' . $tail;
        $scope = $listClasses . '.wp-block-navigation';

        $selectors = array();
        if ( '' === $prefix ) {
            $selectors[$scope . $runtimeTail] = true;
            return array_keys($selectors);
        }

        $selectors[$prefix . ' ' . $scope . $runtimeTail] = true;
        if ( preg_match('/([^\s>+~]+)$/', $prefix, $prefixMatch, PREG_OFFSET_CAPTURE) ) {
            $compound = (string) ($prefixMatch[1][0] ?? '');
            $offset = (int) ($prefixMatch[1][1] ?? 0);
            $pseudoOffset = strpos($compound, ':');
            $fused = false === $pseudoOffset
                ? $compound . $listClasses . '.wp-block-navigation'
                : substr($compound, 0, $pseudoOffset) . $listClasses . '.wp-block-navigation' . substr($compound, $pseudoOffset);
            $selectors[substr($prefix, 0, $offset) . $fused . $runtimeTail] = true;
        }

        return array_keys($selectors);
    }

    /**
     * A replay target weighed by its source selector: the flat selector, and
     * the zero-weight target with the tail (shims, state, pseudo-element)
     * that restores the source weight on its subject.
     *
     * @return array{selector: string, target: string, tail: string}|null
     */
    private function navigationSourceWeight(string $source, string $target): ?array
    {
        $pseudo = CssSelectorMatcher::pseudoElementHost($source);
        $parsed = CssSelectorMatcher::parse(null === $pseudo ? $source : $pseudo['selector']);
        if (! $parsed['supported'] || null === $this->specificityShims) return null;
        $suffix = null === $pseudo ? '' : $pseudo['suffix'];
        if ('' !== $suffix) $target = substr($target, 0, -strlen($suffix));
        $state = '';
        if (null !== $parsed['pseudo_state_suffix_span']) {
            $span = $parsed['pseudo_state_suffix_span'];
            $state = substr($source, $span['start'], $span['end'] - $span['start']);
            if (str_ends_with($target, $state)) $target = substr($target, 0, -strlen($state));
        }
        // One common native scope beats Core's block defaults. All families use
        // the same scope; generated transport never adds to authored ranking.
        $tail = CssSpecificityProjection::shims(
            $parsed,
            $this->specificityShims[0],
            $this->specificityShims[1],
            $this->specificityShims[2]
        ) . $state . $suffix;
        return array('selector' => ':root :where(' . $target . ')' . $tail, 'target' => $target, 'tail' => $tail);
    }

    private function selectorWithoutComments(string $selector): string
    {
        $result = '';
        $length = strlen($selector);
        for ( $index = 0; $index < $length; $index++ ) {
            $char = $selector[$index];
            if ( '\\' === $char && $index + 1 < $length ) {
                $result .= $char . $selector[++$index];
                continue;
            }
            if ( in_array($char, array( '"', "'" ), true) ) {
                $quote = $char;
                $result .= $char;
                while ( ++$index < $length ) {
                    $result .= $selector[$index];
                    if ( '\\' === $selector[$index] && $index + 1 < $length ) {
                        $result .= $selector[++$index];
                        continue;
                    }
                    if ( $quote === $selector[$index] ) {
                        break;
                    }
                }
                continue;
            }
            if ( '/' === $char && '*' === ($selector[$index + 1] ?? '') ) {
                $end = strpos($selector, '*/', $index + 2);
                if ( false === $end ) {
                    break;
                }
                $index = $end + 1;
                continue;
            }
            $result .= $char;
        }

        return trim($result);
    }

    private function addNavigationClassToLastPrefixCompound(string $selector, int $anchorStart): ?string
    {
        $prefix = substr($selector, 0, $anchorStart);
        if ( ! preg_match('/([^\s>+~]+)(\s*[>+~]?\s*)$/', $prefix, $match, PREG_OFFSET_CAPTURE) ) {
            return null;
        }

        $compound = (string) ($match[1][0] ?? '');
        if ( str_contains($compound, '.wp-block-navigation') ) {
            return $selector;
        }
        if ( ! $this->fusesWithNavigation($compound) ) {
            return null;
        }

        $pseudoOffset = false;
        if ( preg_match('/:{1,2}/', $compound, $pseudoMatch, PREG_OFFSET_CAPTURE) ) {
            $pseudoOffset = (int) $pseudoMatch[0][1];
        }

        $mappedCompound = false === $pseudoOffset
            ? $compound . '.wp-block-navigation'
            : substr($compound, 0, $pseudoOffset) . '.wp-block-navigation' . substr($compound, $pseudoOffset);
        $mappedPrefix = substr($prefix, 0, (int) $match[1][1]) . $mappedCompound . (string) ($match[2][0] ?? '');

        return $mappedPrefix . substr($selector, $anchorStart);
    }

    /**
     * Whether core/navigation's `<nav>` root could also match the compound.
     * A compound that names another element (`figure`, even weightless)
     * never does, so fusing the navigation
     * class onto it would only emit an arm no element matches.
     */
    private function fusesWithNavigation(string $compound): bool
    {
        // Negations do not require their arguments, specificity shims included.
        $required = (string) preg_replace('/:not\((?:[^()]|\([^()]*\))*\)/i', '', $compound);
        preg_match_all('/(?:^|:(?:where|is)\(|,)\s*([A-Za-z][A-Za-z0-9-]*)/', $required, $types);
        foreach ( $types[1] as $type ) {
            if ( 'nav' !== strtolower($type) ) {
                return false;
            }
        }
        // One element is one block: another core block's root class is never
        // also core/navigation's root.
        return 1 !== preg_match('/\.wp-block-(?!navigation(?![A-Za-z0-9_]))[A-Za-z]/', $required);
    }

    /**
     * Whether the prefix requires an ancestor core/navigation's `<nav>` can
     * never sit inside: a phrasing element (`p`, a heading) or a leaf block
     * (core/image) that has no inner blocks.
     */
    private function hostsNoNavigation(string $prefix): bool
    {
        $required = (string) preg_replace('/:not\((?:[^()]|\([^()]*\))*\)/i', '', $prefix);
        if ( 1 === preg_match('/\.wp-block-(?:image|post-featured-image|heading|button|paragraph)(?![A-Za-z0-9_-])/', $required) ) {
            return true;
        }
        preg_match_all('/(?:^|[\s>+~(,])\s*(p|h[1-6]|label|button|img)(?=$|[\s>+~.#:\[)])/i', $required, $types);

        return array() !== $types[1];
    }

    /**
     * A positioned wrapper directly under nav becomes an item, not part of
     * the navigation container. Keep its sibling constraint on that item,
     * with any exclusion beside it: core's own overlay box is also the last
     * `div` under the `nav`, so an unmapped rule would style every item.
     * The source `nav` is either the block root itself or a box around it.
     *
     * @return array<int, string>
     */
    private function mapNavigationPositionalWrapper(string $selector, string $prefix): array
    {
        $parent = rtrim((string) preg_replace('/[\s>+~]+$/', '', $prefix));
        $tokens = CssSelectorTokenizer::tokenize($parent);
        $last = count($tokens['compounds']) - 1;
        if (!$tokens['supported'] || $last < 1 || '>' !== $tokens['combinators'][$last - 1]
            || !preg_match('/^nav(?=$|[.#:\[])/i', $tokens['compounds'][$last - 1])
            || !preg_match('/^(?:div|li)(?<position>(?=.*:(?:first-child|last-child|nth-child\())(?::(?:first-child|last-child|nth-child\([^()]*\)|not\([^()]*\)))+)$/i', $tokens['compounds'][$last], $match)) {
            return array();
        }

        $container = rtrim(substr($parent, 0, $tokens['compound_spans'][$last]['start']), " \t\n\r\f>");
        $tail = ltrim((string) preg_replace('/^[\s>]+/', '', substr($selector, strlen($prefix))));
        $item = ' .wp-block-navigation__container > .wp-block-navigation-item' . $match['position'] . ' > ' . $tail;
        $nav = $tokens['compounds'][$last - 1];
        $fused = substr($container, 0, -strlen($nav)) . 'nav.wp-block-navigation' . substr($nav, strlen('nav'));

        return array($fused . $item, $container . ' .wp-block-navigation' . $item);
    }

    private function insertNavigationDescendantWrapper(string $selector, string $prefix): ?string
    {
        $parentPrefix = rtrim((string) preg_replace('/[\s>+~]+$/', '', $prefix));
        if ( '' === $parentPrefix || str_contains($parentPrefix, '.wp-block-navigation') || $this->hostsNoNavigation($parentPrefix) ) {
            return null;
        }

        $tail = ltrim((string) preg_replace('/^[\s>+~]+/', '', substr($selector, strlen($prefix))));
        if ( '' === $tail ) {
            return null;
        }

        return $parentPrefix . ' .wp-block-navigation ' . $tail;
    }
}
