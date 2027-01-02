<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * One author rule set read once for every viewport: its resting rules in
 * cascade order, those of its `::before` and `::after` boxes, and its
 * conditions. The rules given never change, so nothing read here goes stale.
 */
final class AuthorViewportRules
{
    /** @var array<string, array<string, mixed>> Parsed selectors of the rules. */
    private array $parsedBySelector = array();
    /** @var array<string, list<string>> The distinct condition lists of the rules. */
    private array $conditionLists = array();
    /** @var array<string, list<array<string, mixed>>> The rules by pseudo-element ('' for the element itself). */
    private array $rulesByPseudo = array();
    /** @var array<string, list<string>> The key in {@see self::$conditionLists} of each of those rules. */
    private array $conditionsByPseudo = array();
    /** @var array<string, array<int, true>> Positions of the rules the capture wrote to keep a disclosure open. */
    private array $captureOnly = array();
    /** @var array<string, array<array-key, list<int>>> Positions in {@see self::$rulesByPseudo} of the rules declaring a property. */
    private array $positionsByProperty = array();
    /** @var array<string, array<string, true>> The keys of the condition lists that hold, by the set they form. */
    private array $holding = array();
    /** @var array<string, string> The key in {@see self::$holding} of each viewport asked about. */
    private array $holdingByViewport = array();
    /** @var array<string, array<string, array{index: array<string, mixed>, collection: string}>> */
    private array $declaring = array();

    /** Rule sets read, for tests. */
    public static int $ruleSetsRead = 0;

    /** @param list<array<string, mixed>> $styleRules */
    public function __construct(array $styleRules, private readonly SourceCascade $cascade)
    {
        ++self::$ruleSetsRead;
        foreach ( $styleRules as $rule ) {
            $selectors = array( '' => array() );
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                $selector = (string) ( $record['selector'] ?? '' );
                // Interaction states and generated content are not the
                // resting element, as in the source-style collections.
                if ( '' === $selector ) {
                    continue;
                }
                if ( StyleResolver::selectorCarriesPseudoState($selector) ) {
                    // A resting `::before`/`::after` rule styles that generated
                    // box: it is kept apart, matched through its host. All its
                    // competitors carry the same pseudo-element, so the host's
                    // specificity orders them the same.
                    $host = CssSelectorMatcher::pseudoElementHost($selector);
                    if ( null !== $host && self::canMatch($host['parsed']) && ! StyleResolver::selectorCarriesPseudoState($host['selector']) ) {
                        $selectors[ strtolower(ltrim($host['suffix'], ':')) ][] = $host['selector'];
                        $this->parsedBySelector[ $host['selector'] ] ??= $host['parsed'];
                    }
                    continue;
                }
                $parsed = ArrayField::array($record, 'parsed');
                if ( self::canMatch($parsed) ) {
                    $selectors[''][] = $selector;
                    $this->parsedBySelector[ $selector ] ??= $parsed;
                }
            }
            // The author analysis keeps at-rule preludes verbatim, so a
            // comment written before `@media` travels with the condition
            // (`/* tablet */ @media(max-width:1300px)`); the viewport
            // evaluator reads the at-rule itself.
            $conditions = array();
            foreach ( ArrayField::array($rule, 'conditions') as $condition ) {
                $condition = trim((string) preg_replace('#/\*.*?\*/#s', '', (string) $condition));
                if ( '' !== $condition ) {
                    $conditions[] = $condition;
                }
            }
            $key = implode("\0", $conditions);
            $this->conditionLists[ $key ] = $conditions;
            foreach ( $selectors as $pseudoElement => $list ) {
                // No selector left names the element at rest.
                if ( array() === $list ) {
                    continue;
                }
                $position = count($this->rulesByPseudo[ $pseudoElement ] ?? array());
                foreach ( ArrayField::array($rule, 'declarations') as $property => $_ ) {
                    $this->positionsByProperty[ $pseudoElement ][ $property ][] = $position;
                }
                $this->conditionsByPseudo[ $pseudoElement ][] = $key;
                if ( ! empty($rule['capture_only']) ) {
                    $this->captureOnly[ $pseudoElement ][ $position ] = true;
                }
                // Its conditions are read by key, so the kept rule carries none.
                $this->rulesByPseudo[ $pseudoElement ][] = array(
                    'selectors' => $list,
                    'declarations' => ArrayField::array($rule, 'declarations'),
                    'conditions' => array(),
                    'layer' => $rule['layer'] ?? null,
                );
            }
        }
    }

    /**
     * Whether the matcher can read the selector. One it cannot would stand in
     * every element's candidates, and match none.
     *
     * @param array<string, mixed> $parsed
     */
    private static function canMatch(array $parsed): bool
    {
        return ( $parsed['supported'] ?? false ) && null === ( $parsed['pseudo_state_suffix_span'] ?? null );
    }

    /** @return array<string, mixed> The parsed form of a selector of these rules. */
    public function parsedSelector(string $selector): array
    {
        return $this->parsedBySelector[ $selector ] ?? array();
    }

    /**
     * The key in {@see self::$holding} of the author conditions that hold at
     * one viewport.
     *
     * Which rules apply depends only on the stylesheet and those conditions,
     * never on the element being resolved. Callers sample both sides of every
     * breakpoint, and most neighbouring widths hold the same conditions, so
     * what is built from the rules is shared by all of them.
     */
    public function conditionsHolding(float $viewportWidth, ?float $viewportHeight = null): string
    {
        $viewport = self::viewportKey($viewportWidth, $viewportHeight);
        if ( isset($this->holdingByViewport[ $viewport ]) ) {
            return $this->holdingByViewport[ $viewport ];
        }
        $holding = array();
        foreach ( $this->conditionLists as $key => $conditions ) {
            if ( array() === $conditions || $this->cascade->conditionsApplyAtViewport($conditions, $viewportWidth, $viewportHeight) ) {
                $holding[ $key ] = true;
            }
        }
        $set = implode("\1", array_keys($holding));
        $this->holding[ $set ] = $holding;

        return $this->holdingByViewport[ $viewport ] = $set;
    }

    /**
     * The rules under the conditions that hold which declare at least one
     * requested property.
     *
     * A rule declaring none of them cannot contribute a fact, so matching its
     * selectors against every element asked about is wasted work. Callers ask
     * about a handful of fixed property sets, so each filtered list is built
     * once per rule set, conditions and property set, with a subject index so
     * an element is matched only against the rules it could match. Rules the
     * capture wrote to keep a disclosure open can be left out.
     *
     * @param list<string> $properties
     * @return array{index: array<string, mixed>, collection: string}
     */
    public function declaring(string $holdingKey, array $properties, string $pseudoElement, bool $excludeCaptureOnly = false): array
    {
        $set = ( $excludeCaptureOnly ? 'x' : '' ) . "\1" . $pseudoElement . "\1" . implode("\0", $properties);
        if ( isset($this->declaring[ $holdingKey ][ $set ]) ) {
            return $this->declaring[ $holdingKey ][ $set ];
        }
        $positions = array();
        foreach ( $properties as $property ) {
            foreach ( $this->positionsByProperty[ $pseudoElement ][ $property ] ?? array() as $position ) {
                $positions[ $position ] = true;
            }
        }
        ksort($positions);
        $holding = $this->holding[ $holdingKey ];
        $index = CssSubjectIndex::build(array());
        foreach ( $positions as $position => $_ ) {
            if ( ! isset($holding[ $this->conditionsByPseudo[ $pseudoElement ][ $position ] ]) || ( $excludeCaptureOnly && isset($this->captureOnly[ $pseudoElement ][ $position ]) ) ) {
                continue;
            }
            $rule = $this->rulesByPseudo[ $pseudoElement ][ $position ];
            CssSubjectIndex::insert(
                $index,
                CssSubjectIndex::listBuckets(array_map($this->parsedSelector(...), $rule['selectors']), true),
                array( 'order' => $index['total']++, 'rule' => $rule )
            );
        }

        return $this->declaring[ $holdingKey ][ $set ] = array(
            'index' => $index,
            'collection' => CssSelectorMatchCache::uniqueCandidateCollection('author-viewport'),
        );
    }

    /** Width-only evaluations must not share rules with known-height evaluations. */
    private static function viewportKey(float $viewportWidth, ?float $viewportHeight): string
    {
        return null === $viewportHeight ? (string) $viewportWidth : $viewportWidth . 'x' . $viewportHeight;
    }
}
