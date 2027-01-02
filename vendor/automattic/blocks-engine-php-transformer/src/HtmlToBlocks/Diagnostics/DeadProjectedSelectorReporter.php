<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionFindingContract;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;

/**
 * Reports author-selector projections whose binding identities appear in no
 * emitted document scope they were produced for.
 *
 * A projected selector that matches nothing is a bug only when the authored
 * selector was bound in the corresponding source document. Confirming each
 * projected prelude still binds is a lookup against identities the projector
 * already emitted and documents the compiler already holds — not a re-render.
 *
 * An authored selector is dead only when every projected form is unbound in
 * the scopes that form was emitted for. A class-bound shared-stylesheet rule
 * that keeps the authored class is live even if a document-local marker
 * sibling does not appear in a different document.
 *
 * Pure: no DOM, no I/O, no global state; the same inputs always yield the same
 * report.
 */
final class DeadProjectedSelectorReporter
{
    public const SCHEMA = 'blocks-engine/php-transformer/dead-projected-selectors/v1';

    public const CODE = 'dead_projected_author_selector';

    private const ENGINE_PREFIX = 'blocks-engine-';
    private const ENGINE_CLASS_PATTERN = '(?:inline-layout-carrier|css-owned-layout|css-owned-grid|css-owned-flow|synthetic-paragraph|synthetic-anchor-undecorated|synthetic-anchor-block-display|synthetic-blockified-item|synthetic-out-of-flow-item|empty-flex-item|empty-flex-column-item)';

    /**
     * @param list<array{authored: string, projected: string, stylesheet?: string, scope?: string}> $bindings
     * @param array<string, string> $haystacksByScope Serialized markup keyed by the
     *        document scope a projection was emitted for.
     * @param array<string, string> $sourceHaystacksByScope Original document markup.
     */
    public function evaluate(array $bindings, array $haystacksByScope, array $sourceHaystacksByScope): DeadProjectedSelectorEvaluation
    {
        $sourceTokens = array();
        $emittedTokens = array();
        $groups = array();
        foreach ( $bindings as $binding ) {
            $authored = trim((string) ($binding['authored'] ?? ''));
            $projected = trim((string) ($binding['projected'] ?? ''));
            if ( '' === $authored || '' === $projected ) {
                continue;
            }
            $stylesheet = (string) ($binding['stylesheet'] ?? '');
            $scope = (string) ($binding['scope'] ?? '');
            $key = $stylesheet . "\0" . $authored . "\0" . $scope;
            $groups[$key] ??= array(
                'authored'    => $authored,
                'stylesheet'  => $stylesheet,
                'scope'       => $scope,
                'projected'   => array(),
            );
            $groups[$key]['projected'][$projected] = true;
        }

        $findings = array();
        foreach ( $groups as $group ) {
            $scope = $group['scope'];
            // Stylesheet text is not evidence of an element binding in the source.
            $source = $sourceTokens[$scope] ??= self::markupTokens(
                preg_replace('/<!--.*?-->|<(style|script)\b[^>]*>.*?<\/\1\s*>/is', '', $sourceHaystacksByScope[$scope] ?? '') ?? ''
            );
            if ( true !== $this->preludeIsBound($group['authored'], $source, false) ) {
                continue;
            }
            $tokens = $emittedTokens[$scope] ??= self::markupTokens($haystacksByScope[$scope] ?? '');
            $projectedSelectors = array_keys($group['projected']);
            $live = false;
            $checkable = false;
            foreach ( $projectedSelectors as $projected ) {
                $bound = $this->preludeIsBound($projected, $tokens);
                if ( null === $bound ) {
                    continue;
                }
                $checkable = true;
                if ( $bound ) {
                    $live = true;
                    break;
                }
            }
            if ( ! $checkable || $live ) {
                continue;
            }

            $key = $group['stylesheet'] . "\0" . $group['authored'];
            if ( isset($findings[$key]) ) {
                $findings[$key]['context']['scopes'][] = $scope;
                $findings[$key]['context']['projected_selectors'] = array_values(array_unique(array_merge(
                    $findings[$key]['context']['projected_selectors'],
                    $projectedSelectors
                )));
                continue;
            }
            $findings[$key] = ConversionFindingContract::withClassification(array(
                'code'            => self::CODE,
                'severity'        => 'warning',
                'source_selector' => $group['authored'],
                'selector'        => $projectedSelectors[0],
                'path'            => $group['stylesheet'],
                'summary'         => 'Author selector projection bound to no element in the emitted document scope(s).',
                'pattern_family'  => 'projected_author_selector',
                'repair_bucket'   => 'restore_projected_selector_binding',
                'context'         => array(
                    'stylesheet'          => $group['stylesheet'],
                    'projected_selectors' => $projectedSelectors,
                    'scopes'              => array($scope),
                ),
            ));
        }

        return new DeadProjectedSelectorEvaluation(array_values($findings));
    }

    /**
     * @param list<array{authored: string, projected: string, stylesheet?: string, scope?: string}> $bindings
     * @param array<string, string> $haystacksByScope
     * @param array<string, string> $sourceHaystacksByScope
     * @return array<string, mixed>
     */
    public function report(array $bindings, array $haystacksByScope, array $sourceHaystacksByScope): array
    {
        return $this->evaluate($bindings, $haystacksByScope, $sourceHaystacksByScope)->report();
    }

    /**
     * Whether any selector in a projected prelude still binds.
     * Null when the prelude has no checkable binding identity.
     *
     * @param array{tokens: array<string, true>, engine: array<string, true>} $tokens
     */
    private function preludeIsBound(string $prelude, array $tokens, bool $requireProjection = true): ?bool
    {
        if ( $requireProjection && array() === $this->hashedEngineMarkers($prelude) ) {
            return null;
        }

        $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $selectors ) {
            $selectors = array($prelude);
        }

        $checkable = false;
        foreach ( $selectors as $selector ) {
            $bound = $this->selectorIsBound($selector, $tokens);
            if ( null === $bound ) {
                continue;
            }
            $checkable = true;
            if ( $bound ) {
                return true;
            }
        }

        return $checkable ? false : null;
    }

    /**
     * Null when the selector has no identity we can look up in markup.
     *
     * @param array{tokens: array<string, true>, engine: array<string, true>} $tokens
     */
    private function selectorIsBound(string $selector, array $tokens): ?bool
    {
        $positive = CssSelectorCompoundInspector::positiveSelector($selector);
        $markers = $this->hashedEngineMarkers($positive);
        if ( array() !== $markers ) {
            foreach ( $markers as $marker ) {
                if ( isset($tokens['engine'][$marker]) ) {
                    return true;
                }
            }

            return false;
        }

        $authored = $this->authoredClassesAndIds($positive);
        if ( array() !== $authored ) {
            foreach ( $authored as $token ) {
                if ( isset($tokens['tokens'][$token]) ) {
                    return true;
                }
            }

            return false;
        }

        $engineClasses = $this->wellKnownEngineClasses($positive);
        if ( array() !== $engineClasses ) {
            foreach ( $engineClasses as $class ) {
                if ( isset($tokens['engine'][$class]) ) {
                    return true;
                }
            }

            return false;
        }

        return null;
    }

    /** @return list<string> */
    private function hashedEngineMarkers(string $selector): array
    {
        return array_values(array_unique(EngineMarker::all($selector)));
    }

    /** @return list<string> */
    private function authoredClassesAndIds(string $selector): array
    {
        $tokens = array();
        if ( preg_match_all('/\.([A-Za-z_][\w-]*)/', $selector, $classes) ) {
            foreach ( $classes[1] as $class ) {
                if ( ! str_starts_with($class, 'blocks-engine-') ) {
                    $tokens[] = $class;
                }
            }
        }
        if ( preg_match_all('/#([A-Za-z_][\w-]*)/', $selector, $ids) ) {
            foreach ( $ids[1] as $id ) {
                if ( ! str_starts_with($id, 'blocks-engine-') ) {
                    $tokens[] = $id;
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /** @return list<string> */
    private function wellKnownEngineClasses(string $selector): array
    {
        if ( ! preg_match_all('/\.(' . self::ENGINE_PREFIX . self::ENGINE_CLASS_PATTERN . ')/', $selector, $matches) ) {
            return array();
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * Preserve the report's textual binding evidence, including block comments
     * and serialized attributes. Authored names use whole tokens; engine names
     * historically use substring matches (including a shorter numeric suffix).
     *
     * @return array{tokens: array<string, true>, engine: array<string, true>}
     */
    private static function markupTokens(string $markup): array
    {
        $engine = array();
        preg_match_all('/' . self::ENGINE_PREFIX . '(' . self::ENGINE_CLASS_PATTERN . ')/', $markup, $classes);
        foreach ($classes[0] ?? array() as $class) $engine[$class] = true;

        // Consume only the literal prefix so even a marker embedded inside
        // a source tag's spelling can be found at its own starting offset.
        $markerBody = substr(EngineMarker::patternBody(), strlen(self::ENGINE_PREFIX));
        preg_match_all('/' . self::ENGINE_PREFIX . '(?=(' . $markerBody . '))/', $markup, $markers);
        foreach ($markers[1] ?? array() as $body) {
            $marker = self::ENGINE_PREFIX . $body;
            $end = strrpos($marker, '-') + 1;
            for ($length = strlen($marker); $length > $end; --$length) {
                $engine[substr($marker, 0, $length)] = true;
            }
            if (!str_starts_with($marker, 'blocks-engine-source-')) continue;
            // The source tag is variable length: a greedy match can include
            // an earlier valid marker ending inside the tag's spelling.
            preg_match_all('/(?=-[a-f0-9]{12}-(\d+))/', $marker, $endings, PREG_OFFSET_CAPTURE);
            foreach ($endings[1] ?? array() as [$digits, $offset]) {
                if ($offset < strlen('blocks-engine-source-a-') + 13 || $offset === $end) continue;
                for ($length = $offset + strlen($digits); $length > $offset; --$length) {
                    $engine[substr($marker, 0, $length)] = true;
                }
            }
        }

        return array(
            'tokens' => array_fill_keys(preg_split('/[^A-Za-z0-9_-]+/', $markup, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true),
            'engine' => $engine,
        );
    }
}
