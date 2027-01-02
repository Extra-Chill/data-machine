<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\RequestToken;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;

/** Semantic identity shared by shell hoisting and template variant folding. */
final class EntityEquivalence
{
    /** @param array<string,mixed> $entity */
    public static function key(array $entity, string $type = ''): ?string
    {
        $bindings = $entity['bindings'] ?? null;
        if (!is_array($bindings) || 1 !== count($bindings) || !empty($entity['superseded_scripts'])) return null;
        $role = (string) ($bindings[array_key_first($bindings)]['role'] ?? '');
        unset($entity['bindings'], $entity['reconciliation_identity'], $entity['fallback_identity'], $entity['replaced_fallback_identities']);
        $entity = self::withoutResponsiveCorrespondence($entity);
        // External metric IDs are transport identities, but their provenance
        // establishes trust: retain kind, repository revision and source path.
        if ('external_metrics' === $type && is_array($entity['source'] ?? null) && isset($entity['metric'], $entity['aggregation'], $entity['fallback'])) {
            unset($entity['id']);
            return $role . "\0" . EngineMarker::withoutDocumentSeeds(RuntimeDeclarations::canonicalJson($entity));
        }
        return $role . "\0" . EngineMarker::withoutDocumentSeeds(RuntimeDeclarations::canonicalJson(self::withoutSourcePaths($entity)));
    }

    /**
     * `$entity` under `$canonical`'s form id, when the two ids differ only in
     * their one number. A framework numbers a page's forms in render order, so
     * the same footer form is `form1` on one route and `form3` on a route with
     * more forms before it. Only for entities bound at the same place of one
     * shell cluster: its identity has already compared these ids, and keeps
     * apart routes whose id a stylesheet or a reference names
     * ({@see RouteShellVariants::canonicalizeRouteNumberedShellIds()}).
     *
     * @param array<string,mixed> $entity
     * @param array<string,mixed> $canonical
     * @return array<string,mixed>
     */
    public static function underFormIdOf(array $entity, array $canonical): array
    {
        $from = $entity['form']['id'] ?? null;
        $to = $canonical['form']['id'] ?? null;
        if (!is_string($from) || !is_string($to) || $from === $to) return $entity;
        $stem = static fn (string $id): ?string => 1 === preg_match('/^([^0-9]*)[0-9]+([^0-9]*)$/', $id, $match) ? $match[1] . '#' . $match[2] : null;
        if (null === $stem($from) || $stem($from) !== $stem($to)) return $entity;
        $entity['form']['id'] = $to;
        foreach ($entity['layout_graph']['nodes'] ?? array() as $index => $node) {
            if ($from === ($node['source']['id'] ?? null)) $entity['layout_graph']['nodes'][$index]['source']['id'] = $to;
        }
        return $entity;
    }

    /**
     * Whether `$entity` binds the same entity as `$canonical` once the canonical
     * copy drops the stable selector markers `$entity` does not carry.
     *
     * An attribute marker named for a selector, like a source tag marker named
     * for a type selector (`:not(input)`), is the same class on every document,
     * and it does nothing unless an emitted rule names it. A route that loads
     * one more stylesheet than the others (a lazily linked sheet, or page CSS
     * only the home route carries) marks the same chrome with that sheet's
     * selectors as well. Its copy covers every other route's copy: keeping it
     * adds classes the other routes' rules never name, and loses none they do.
     * A field that holds only such a marker (a control's `source_tag_marker`)
     * is dropped with it. The reverse (an entity carrying a marker the
     * canonical lacks) is not covered.
     *
     * A route captured without a box tree carries no rule-match class, and its
     * authored classes reach the same rules ({@see UncompiledRouteCopy}). An
     * entity with none is compared without the canonical's; one with its own
     * must carry the same.
     *
     * @param array<string,mixed> $entity
     * @param array<string,mixed> $canonical
     */
    public static function coveredBy(array $entity, array $canonical, string $type = ''): bool
    {
        $key = self::key($entity, $type);
        if (null === $key) return false;
        $carried = array();
        array_walk_recursive($entity, static function (mixed $value) use (&$carried): void {
            if (is_string($value)) foreach (preg_split('/\s+/', $value) ?: array() as $token) $carried[$token] = true;
        });
        $ruleMatch = '/^' . BoxTree::RULE_MATCH_CLASS_PREFIX . '[a-f0-9]{10,}$/D';
        $uncompiled = array() === preg_grep($ruleMatch, array_map('strval', array_keys($carried)));
        $extra = static function (string $token) use ($carried, $ruleMatch, $uncompiled): bool {
            if ($uncompiled && 1 === preg_match($ruleMatch, $token)) return true;
            $kind = EngineMarker::markerKind($token);
            return ('attribute' === $kind || (is_string($kind) && str_starts_with($kind, 'source-'))) && !isset($carried[$token]);
        };
        $reduce = static function (array $value) use (&$reduce, $extra): array {
            $list = array_is_list($value);
            foreach ($value as $name => $child) {
                if (is_array($child)) {
                    $value[$name] = $reduce($child);
                } elseif (is_string($child) && (str_contains($child, 'blocks-engine-attribute-') || str_contains($child, 'blocks-engine-source-') || str_contains($child, BoxTree::RULE_MATCH_CLASS_PREFIX))) {
                    if ($extra($child)) {
                        unset($value[$name]);
                        continue;
                    }
                    $tokens = preg_split('/\s+/', trim($child), -1, PREG_SPLIT_NO_EMPTY) ?: array();
                    $kept = array_values(array_filter($tokens, static fn (string $token): bool => !$extra($token)));
                    if (count($kept) !== count($tokens)) $value[$name] = implode(' ', $kept);
                }
            }
            return $list ? array_values($value) : $value;
        };
        return $key === self::key($reduce($canonical), $type);
    }

    /**
     * The entity without the capture's device pairing: the class that pairs an
     * element with its other-device copy, the subject class restating it and
     * the attribute naming its source. The pairing hashes the nearest id and
     * the element's position under it, so it changes with a numbered form id.
     *
     * @param array<string,mixed> $entity
     * @return array<string,mixed>
     */
    private static function withoutResponsiveCorrespondence(array $entity): array
    {
        $subjects = array();
        array_walk_recursive($entity, static function (mixed $value) use (&$subjects): void {
            if (is_string($value)) $subjects += ShellLandmarkPolicy::responsiveCounterpartSubjectClasses($value);
        });
        if (array() === $subjects) return $entity;
        $strip = static function (array $value) use (&$strip, $subjects): array {
            $list = array_is_list($value);
            foreach ($value as $name => $child) {
                if (is_array($child)) $value[$name] = $strip($child);
                if (!is_string($child) || '' === $child) continue;
                $kept = ShellLandmarkPolicy::withoutResponsiveCorrespondenceMarkup(ShellLandmarkPolicy::withoutSubjectClasses($child, $subjects));
                if ($kept === $child) continue;
                if ('' === trim($kept)) unset($value[$name]);
                else $value[$name] = trim($kept);
            }
            return $list ? array_values($value) : $value;
        };
        return $strip($entity);
    }

    /**
     * Source locations, cascade order and conversion diagnostics are provenance.
     * A structural selector (`div:nth-of-type(2) > form:nth-of-type(1)`) is a
     * document location too: the same chrome sits behind a different count of
     * sibling elements on different pages. A form's source contract losses and
     * unsupported rules report what its page's whole stylesheet set could not
     * express; they describe that capture, not the form.
     * A capture's device-document gate names which captured documents a rule
     * was written for, not what it selects: the entity is already bound to
     * an element in one document. A route whose page-only overrides keep its
     * stylesheet inline writes a shared rule once per document
     * (`:where([…="desktop"]) .a`), where the other routes' shared sheet gates
     * both documents at once; the selected element and declaration agree.
     * A hidden control's per-request token ({@see RequestToken}) is a new value
     * on every page view, so it does not tell two forms apart either.
     * Normalize grid area shorthand to the equivalent row/column longhands.
     */
    private static function withoutSourcePaths(array $value): array
    {
        unset($value['source_path'], $value['provenance'], $value['source_order'], $value['diagnostics'], $value['unsupported_rules'], $value['source_contract_losses']);
        $value = RequestToken::withoutControlValue($value);
        foreach (array('selector', 'source_selector') as $key) {
            if (!is_string($value[$key] ?? null)) continue;
            if (self::isStructuralSelector($value[$key])) unset($value[$key]);
            else $value[$key] = EngineMarker::withoutDeviceDocumentGate($value[$key]);
        }
        if (is_string($value['area'] ?? null) && 4 === count($lines = array_map('trim', explode('/', $value['area'])))) {
            unset($value['area']);
            $value['row'] = $lines[0] . ' / ' . $lines[2];
            $value['column'] = $lines[1] . ' / ' . $lines[3];
        }
        foreach (array('row', 'column') as $line) if (is_string($value[$line] ?? null)) $value[$line] = preg_replace('/\s*\/\s*/', ' / ', trim($value[$line]));
        foreach ($value as $key => $child) if (is_array($child)) $value[$key] = self::withoutSourcePaths($child);
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return $value;
    }

    private static function isStructuralSelector(string $selector): bool
    {
        return 1 === preg_match('/^[a-z][a-z0-9-]*:nth-of-type\([1-9][0-9]*\)(?: > [a-z][a-z0-9-]*:nth-of-type\([1-9][0-9]*\))*$/', $selector);
    }
}
