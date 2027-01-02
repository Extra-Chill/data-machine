<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;

/**
 * Settle captured entrance animations that can never reach their end state.
 *
 * A reveal animation is only ever a way of arriving at a resting appearance.
 * A script can hold `animation: motion-fadeIn … backwards paused` until it
 * stamps `data-motion-enter="done"`, or hold `opacity:0` until an
 * IntersectionObserver adds an in-view class. Capture can also
 * hand the animation to a scroll-driven timeline (`animation-timeline: view()`).
 * When import carries the CSS without a replay driver, the animation is left in a state
 * it cannot leave: `animation-fill-mode: backwards` pins the element to the `0%`
 * keyframe, and with a paused play state or a timeline that never becomes active
 * that keyframe is forever. When `0%` is `opacity: 0`, the content is in the DOM,
 * in the block markup, and permanently unpainted (#239).
 *
 * The governing rule is that a captured reveal must never leave content less
 * visible than its own settled end state. So an animation that cannot progress is
 * not carried as a live animation at all: it is replaced by the resolved state it
 * was travelling towards — its `100%`/`to` keyframe — which is what a visitor of
 * the source would have seen.
 *
 * Deliberately narrow. An animation that can still run on the document timeline is
 * untouched, and so is one whose start keyframe is no less visible than its end
 * (a paused marquee or spinner keeps its own declarations, since settling a
 * cyclical animation to its last frame would move content rather than reveal it).
 */
final class RevealAnimationSettler
{
    /**
     * How visible the content is. The reveal reached these values, so restating
     * them can only leave the element as visible as the source left it — worth
     * doing even where the element's own cascade would already suffice, because
     * that cascade is often the very thing the reveal was hiding it with.
     */
    private const VISIBILITY_PROPERTIES = array(
        'display' => true,
        'opacity' => true,
        'visibility' => true,
    );

    /**
     * Where the content sits and how it is painted. Only a fill mode that
     * retains the end frame leaves these applied once the animation finishes;
     * under any other fill the element goes back to its own transform, and
     * restating the keyframe's would move it. Anything the keyframes touch
     * beyond both lists is left to the element's own cascade.
     */
    private const RETAINED_PROPERTIES = array(
        'clip-path' => true,
        'filter' => true,
        'rotate' => true,
        'scale' => true,
        'transform' => true,
        'translate' => true,
        '-webkit-transform' => true,
    );

    /** Shorthand tokens that are never an `animation-name`. */
    private const RESERVED_ANIMATION_KEYWORDS = array(
        'alternate' => true,
        'alternate-reverse' => true,
        'backwards' => true,
        'both' => true,
        'ease' => true,
        'ease-in' => true,
        'ease-in-out' => true,
        'ease-out' => true,
        'forwards' => true,
        'infinite' => true,
        'inherit' => true,
        'initial' => true,
        'linear' => true,
        'normal' => true,
        'paused' => true,
        'reverse' => true,
        'revert' => true,
        'revert-layer' => true,
        'running' => true,
        'step-end' => true,
        'step-start' => true,
        'unset' => true,
    );

    /**
     * Repair rules for every rule in the stylesheet that leaves content parked
     * in a reveal animation's hidden start state. Frontend callers supply the
     * input markup to preserve bindings owned by viewport-entrance replay;
     * callers rendering a static document can omit it.
     *
     * @return list<string>
     */
    public function settleRules(string $css, string $keyframeCss = '', string $html = ''): array
    {
        if ( 1 !== preg_match('/(?:^|[;{\s])animation(?:-[a-z-]+)?\s*:/i', $css) ) {
            return array();
        }
        [ $replayedBindings, $replayedPoses ] = $this->replayedBindings($html);
        $keyframes = array();
        $candidates = array();
        $settled = array();
        $transformer = new CssStylesheetTransformer();
        $visitKeyframes = function (string $name, string $body) use ($transformer, &$keyframes): void {
            $keyframes[$name] = $this->keyframeBoundaryState($transformer, $body, $keyframes[$name] ?? array('start' => array(), 'end' => array()));
        };
        // Repairs may refer to keyframes supplied by the shared author sheet.
        // Read those definitions without making its selectors repair candidates.
        $transformer->visitKeyframeRules($keyframeCss, $visitKeyframes);
        $transformer->visitStyleAndKeyframeRules(
            $css,
            function (string $prelude, string $body) use (&$candidates): void {
                if ( false !== stripos($body, 'animation') ) {
                    $candidates[] = array($prelude, $this->declarations($body));
                }
            },
            $visitKeyframes
        );
        if ( array() === $keyframes ) {
            return array();
        }

        foreach ( $candidates as [ $prelude, $declarations ] ) {
            $endState = $this->suspendedRevealEndState($declarations, $keyframes);
            if ( null === $endState ) {
                continue;
            }
            $exclusions = array();
            foreach ( $this->animationConfiguration($declarations)['names'] as $name ) {
                $exclusions += $replayedBindings[$name] ?? array();
            }
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                $selector = $this->settleableSelector($selector);
                if ( '' === $selector ) {
                    continue;
                }
                // A rule that stops matching at the replay's final pose cannot
                // park a replayed element, whichever animation it names. Another
                // device's sheet can name a different one for the same element.
                $released = $exclusions;
                foreach ( $replayedPoses as $guard => $stateSelectors ) {
                    if ( str_contains($selector, $guard) ) {
                        $released += $stateSelectors;
                    }
                }
                // A shared author rule can target driven and undriven elements.
                // Exclude only the replay states that own this animation binding.
                if ( array() !== $released ) {
                    $selector .= ':not(:where(' . $this->exclusionSelector($released) . '))';
                }
                foreach ( $endState as $property => $value ) {
                    $settled[$selector][$property] = $value;
                }
            }
        }

        ksort($settled, SORT_STRING);
        $rules = array();
        foreach ( $settled as $selector => $declarations ) {
            ksort($declarations, SORT_STRING);
            $body = '';
            foreach ( $declarations as $property => $value ) {
                $body .= $property . ':' . $value . '!important;';
            }
            $rules[] = ':root ' . $selector . '{' . rtrim($body, ';') . '}';
        }

        return $rules;
    }

    /**
     * Replay state already travels with the markup; no parallel driver registry
     * is needed. Records that bind the same animation share one selector, so
     * the exclusion grows with neither the entrance count nor the record size,
     * and undriven matches of the same authored selector are preserved.
     *
     * @return array{array<string, array<string, array{string, string}>>, array<string, array<string, array{string, string}>>} Binding selectors by animation name, and by the `:not()` guard their final pose fails.
     */
    private function replayedBindings(string $html): array
    {
        $bindings = array();
        $poses = array();
        if ( ! str_contains($html, CaptureEvidence::VIEWPORT_ENTRANCE) ) {
            return array( $bindings, $poses );
        }
        foreach ( HtmlMarkupParser::htmlMarkupNodes($html) as $node ) {
            $value = $node['attributes'][CaptureEvidence::VIEWPORT_ENTRANCE] ?? null;
            if ( ! is_string($value) ) {
                continue;
            }
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $state = json_decode($value, true);
            if ( ! is_array($state) || ! is_array($state['attributes'] ?? null) || ! is_array($state['threshold'] ?? null) || ! is_array($state['cssAnimations'] ?? null) ) {
                continue;
            }
            // The page serves the record as captured, or re-encoded by the
            // render filter when it projects the poses. PHP escapes slashes and
            // non-ASCII names that the capture writes literally.
            $records = array( $value );
            if ( array() !== $state['attributes'] ) {
                $records[] = (string) json_encode($state);
            }
            $guards = array();
            foreach ( $state['attributes'] as $attribute => $values ) {
                $after = is_array($values) ? ( $values['after'] ?? null ) : null;
                if ( is_string($after) && $after !== ( $values['before'] ?? null ) && 1 === preg_match('/^data-[a-z0-9-]+$/', (string) $attribute) && 1 === preg_match('/^[\w-]+$/', $after) ) {
                    $guards[] = ':not([' . $attribute . '="' . $after . '"])';
                }
            }
            foreach ( $state['cssAnimations'] as $binding ) {
                $name = $binding['name'] ?? null;
                if ( ! is_string($name) || '' === $name ) {
                    continue;
                }
                foreach ( $records as $record ) {
                    $selector = $this->bindingSelector($record, $name);
                    if ( null !== $selector ) {
                        $key = implode('', $selector);
                        $bindings[$name][$key] = $selector;
                        foreach ( $guards as $guard ) {
                            $poses[$guard][$key] = $selector;
                        }
                    }
                }
            }
        }

        return array( $bindings, $poses );
    }

    /**
     * Bindings with the same JSON member spellings share their container tests.
     * Keep different spellings separate so the union matches exactly the same
     * records. The enclosing :where() already zeros the guard's specificity.
     *
     * @param array<string, array{string, string}> $bindings
     */
    private function exclusionSelector(array $bindings): string
    {
        $groups = array();
        foreach ( $bindings as [ $container, $name ] ) {
            $groups[$container][] = $name;
        }
        $arms = array();
        foreach ( $groups as $container => $names ) {
            $arms[] = $container . ( count($names) === 1 ? $names[0] : ':is(' . implode(',', $names) . ')' );
        }

        return implode(',', $arms);
    }

    /**
     * Select every replayable record that binds an animation name, by the JSON
     * members the record spells it with. JSON escapes a quote inside a string,
     * so these fragments match members only, never text quoted in a pose. The
     * closing quote keeps a name from matching a longer one. The container
     * members keep out records the replay rejects. In the evidence, only
     * `cssAnimations` entries have a string `name`.
     *
     * @return array{string, string}|null Container tests and name test, respectively.
     */
    private function bindingSelector(string $record, string $name): ?array
    {
        $fragments = array();
        foreach ( array( 'attributes', 'threshold', 'cssAnimations' ) as $member ) {
            if ( 1 !== preg_match('/"' . $member . '"\s*:\s*[\[{]/', $record, $match) ) {
                return null;
            }
            $fragments[] = $match[0];
        }
        preg_match_all('/"name"\s*:\s*("(?:[^"\\\\]|\\\\.)*+")/', $record, $members, PREG_SET_ORDER);
        foreach ( $members as [ $member, $encodedName ] ) {
            if ( $name === json_decode($encodedName) ) {
                $attributeTest = static fn (string $fragment): string => '[' . CaptureEvidence::VIEWPORT_ENTRANCE . "*='"
                    . strtr($fragment, array( '\\' => '\\\\', "'" => "\\'", '<' => '\\3c ', "\n" => '\\a ', "\r" => '\\d ' )) . "']";

                return array(implode('', array_map($attributeTest, $fragments)), $attributeTest($member));
            }
        }

        return null;
    }

    /**
     * The resolved resting declarations for a rule whose animation cannot
     * complete, or null when the rule is safe as authored.
     *
     * @param array<string, string> $declarations
     * @param array<string, array{start: array<string, string>, end: array<string, string>}> $keyframes
     * @return array<string, string>|null
     */
    private function suspendedRevealEndState(array $declarations, array $keyframes): ?array
    {
        $animation = $this->animationConfiguration($declarations);
        if ( array() === $animation['names'] || ! $animation['suspended'] || ! $animation['fills_before'] ) {
            return null;
        }

        foreach ( $animation['names'] as $name ) {
            $frames = $keyframes[$name] ?? null;
            if ( null === $frames || ! $this->hidesAtStart($frames['start'], $frames['end']) ) {
                continue;
            }
            $settled = array( 'animation' => 'none' );
            foreach ( $frames['end'] as $property => $value ) {
                if ( isset(self::VISIBILITY_PROPERTIES[ $property ]) || ( $animation['retains_end'] && isset(self::RETAINED_PROPERTIES[ $property ]) ) ) {
                    $settled[ $property ] = $value;
                }
            }

            return $settled;
        }

        return null;
    }

    /**
     * Resolve the animation names a rule applies, whether the animation can
     * still progress, and whether its before-phase state is what the element
     * actually shows.
     *
     * @param array<string, string> $declarations
     * @return array{names: list<string>, suspended: bool, fills_before: bool, retains_end: bool}
     */
    private function animationConfiguration(array $declarations): array
    {
        $names = array();
        $paused = false;
        $fillMode = '';
        $delay = 0.0;

        $shorthand = trim((string) ($declarations['animation'] ?? ''));
        if ( '' !== $shorthand ) {
            foreach ( CssValueSplitter::splitTopLevel($shorthand, array( ',' )) as $layer ) {
                $layerName = '';
                $times = array();
                foreach ( CssValueSplitter::splitTopLevelWhitespace($layer) as $token ) {
                    $lower = strtolower($token);
                    $seconds = $this->timeSeconds($lower);
                    if ( null !== $seconds ) {
                        $times[] = $seconds;
                        continue;
                    }
                    if ( in_array($lower, array( 'none', 'forwards', 'backwards', 'both' ), true) ) {
                        $fillMode = $lower;
                        continue;
                    }
                    if ( 'paused' === $lower ) {
                        $paused = true;
                        continue;
                    }
                    if ( 'running' === $lower ) {
                        $paused = false;
                        continue;
                    }
                    if ( isset(self::RESERVED_ANIMATION_KEYWORDS[ $lower ]) || is_numeric($lower) || str_contains($token, '(') ) {
                        continue;
                    }
                    if ( '' === $layerName ) {
                        $layerName = $token;
                    }
                }
                if ( isset($times[1]) ) {
                    $delay = $times[1];
                }
                if ( '' !== $layerName ) {
                    $names[] = $layerName;
                }
            }
        }

        $longhandNames = trim((string) ($declarations['animation-name'] ?? ''));
        if ( '' !== $longhandNames ) {
            $names = array();
            foreach ( CssValueSplitter::splitTopLevel($longhandNames, array( ',' )) as $name ) {
                if ( 'none' !== strtolower($name) ) {
                    $names[] = $name;
                }
            }
        }
        if ( isset($declarations['animation-play-state']) ) {
            $paused = in_array('paused', CssValueSplitter::splitTopLevel(strtolower($declarations['animation-play-state']), array( ',' )), true);
        }
        if ( isset($declarations['animation-fill-mode']) ) {
            $fillMode = strtolower(trim((string) (CssValueSplitter::splitTopLevel($declarations['animation-fill-mode'], array( ',' ))[0] ?? '')));
        }
        if ( isset($declarations['animation-delay']) ) {
            $delay = $this->timeSeconds(strtolower(trim((string) (CssValueSplitter::splitTopLevel($declarations['animation-delay'], array( ',' ))[0] ?? '')))) ?? $delay;
        }

        return array(
            'names' => $names,
            'suspended' => $paused,
            // The before phase is what the element shows either because the fill
            // mode paints it there, or because a non-positive delay leaves the
            // stalled animation inside its active phase at time zero.
            'fills_before' => in_array($fillMode, array( 'backwards', 'both' ), true) || $delay <= 0.0,
            'retains_end' => in_array($fillMode, array( 'forwards', 'both' ), true),
        );
    }

    /**
     * @param array<string, string> $start
     * @param array<string, string> $end
     */
    private function hidesAtStart(array $start, array $end): bool
    {
        $startVisibility = strtolower(trim((string) ($start['visibility'] ?? '')));
        if ( in_array($startVisibility, array( 'hidden', 'collapse' ), true) && $startVisibility !== strtolower(trim((string) ($end['visibility'] ?? ''))) ) {
            return true;
        }
        if ( 'none' === CssValueInspector::declared($start, 'display') && 'none' !== CssValueInspector::declared($end, 'display') ) {
            return true;
        }

        $startOpacity = $this->opacity($start['opacity'] ?? null);
        if ( null === $startOpacity ) {
            return false;
        }
        $endOpacity = $this->opacity($end['opacity'] ?? null);

        // An end opacity that is absent or computed (`var(--comp-opacity, 1)`)
        // resolves to something the element itself decides, which by definition
        // is at least as visible as a start that dims it.
        return null === $endOpacity ? $startOpacity < 1.0 : $startOpacity < $endOpacity;
    }

    /**
     * Index every `@keyframes` rule by name, keeping the declarations of its
     * first and last offsets.
     *
     * @param array{start: array<string, string>, end: array<string, string>} $frames
     * @return array{start: array<string, string>, end: array<string, string>}
     */
    private function keyframeBoundaryState(CssStylesheetTransformer $transformer, string $body, array $frames): array
    {
        $transformer->visitStyleRules(
            $body,
            function (string $prelude, string $declarationBlock) use (&$frames): void {
                $declarations = $this->declarations($declarationBlock);
                if ( array() === $declarations ) {
                    return;
                }
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $offset ) {
                    $offset = strtolower(trim($offset));
                    if ( 'from' === $offset || '0%' === $offset ) {
                        $frames['start'] = array_merge($frames['start'], $declarations);
                    } elseif ( 'to' === $offset || '100%' === $offset ) {
                        $frames['end'] = array_merge($frames['end'], $declarations);
                    }
                }
            }
        );
        return $frames;
    }

    /** @return array<string, string> */
    private function declarations(string $body): array
    {
        $declarations = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $property, 'value' => $value ] ) {
            $value = trim((string) preg_replace('/!\s*important\s*$/i', '', $value));
            if ( '' !== $property && '' !== $value && ! CssPropertyName::startsLikeNumber($property) ) {
                $declarations[ $property ] = $value;
            }
        }

        return $declarations;
    }

    /**
     * A selector the repair can safely restate. Pseudo-elements are skipped —
     * they are decoration rather than the imported content that must stay
     * readable — and so is a selector carrying an interior comment, which
     * cannot be dropped without risking a changed combinator.
     */
    private function settleableSelector(string $selector): string
    {
        $selector = trim((string) preg_replace('#^(?:\s*/\*.*?\*/\s*)+|(?:\s*/\*.*?\*/\s*)+$#s', '', trim($selector)));

        return '' === $selector || str_contains($selector, '::') || str_contains($selector, '/*') ? '' : $selector;
    }

    private function opacity(?string $value): ?float
    {
        $value = strtolower(trim((string) $value));
        if ( 1 === preg_match('/^([0-9]*\.?[0-9]+)%$/', $value, $match) ) {
            return (float) $match[1] / 100.0;
        }

        return 1 === preg_match('/^[0-9]*\.?[0-9]+$/', $value) ? (float) $value : null;
    }

    private function timeSeconds(string $token): ?float
    {
        if ( 1 !== preg_match('/^(-?[0-9]*\.?[0-9]+)(m?s)$/', $token, $match) ) {
            return null;
        }

        return 'ms' === $match[2] ? (float) $match[1] / 1000.0 : (float) $match[1];
    }
}
