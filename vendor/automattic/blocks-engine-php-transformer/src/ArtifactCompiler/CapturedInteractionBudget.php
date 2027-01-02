<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

/** Which captured components to keep when a report exceeds the reader limits. */
final class CapturedInteractionBudget
{
    public const REPORT_LIMIT_CODE = 'captured_interaction_report_limit_exceeded';
    public const SHARED_LIMIT_CODE = 'captured_interaction_shared_limit_exceeded';

    private const MAX_REPORTED_PAGES = 20;

    /**
     * Keep the components a projector can read, then admit whole pages in report
     * order. A page is never split: its projectors read its components together.
     *
     * Pages are read one at a time without copying their inventories, so an
     * oversized report costs little more than decoding it.
     *
     * @param array<int|string,mixed> $pages
     * @param array<int|string,mixed> $shared Shared components by id.
     * @return array{pages:array<int|string,mixed>,diagnostic:array<string,mixed>|null}
     */
    public static function admitPages(array $pages, array $shared): array
    {
        $controls = $reads = $sizes = $omitted = array();
        $count = $bytes = $omittedCount = 0;
        foreach ($pages as $page) {
            $components = is_array($page) && is_array($page['components'] ?? null) ? $page['components'] : array();
            foreach ($components as $component) {
                $ref = CapturedInteractionReport::ref($component);
                if (null === $ref) $controls += self::collectionControl($component);
                elseif (false !== $ref && CapturedInteractionReport::resolves($ref, $shared)) $controls += self::collectionControl($shared[$ref]);
            }
            // Every page's own data is kept, so it counts before any component.
            if ($components) $page['components'] = array();
            $bytes += strlen(serialize($page));
        }
        unset($page, $components);
        foreach ($pages as &$page) {
            if (!is_array($page) || !is_array($page['components'] ?? null)) continue;
            $kept = array();
            $entries = $pageBytes = 0;
            foreach ($page['components'] as $component) {
                $ref = CapturedInteractionReport::ref($component);
                $read = null === $ref ? self::isRead($component, $controls)
                    : false !== $ref && ($reads[$ref] ??= CapturedInteractionReport::resolves($ref, $shared) && self::isRead($shared[$ref], $controls));
                if (!$read || ++$entries > CapturedInteractionReport::MAX_COMPONENTS_PER_PAGE) continue;
                $kept[] = null === $ref ? $component : $shared[$ref];
                $pageBytes += null === $ref ? strlen(serialize($component)) : ($sizes[$ref] ??= strlen(serialize($shared[$ref])));
            }
            $page['components'] = array();
            if (0 === $entries) continue;
            if ($entries > CapturedInteractionReport::MAX_COMPONENTS_PER_PAGE
                || $count + $entries > CapturedInteractionReport::MAX_COMPONENTS
                || $bytes + $pageBytes > CapturedInteractionReport::MAX_EXPANDED_BYTES) {
                $omitted[] = $page['sourceUrl'] ?? null;
                $omittedCount += $entries;
                continue;
            }
            $count += $entries;
            $bytes += $pageBytes;
            $page['components'] = $kept;
        }
        unset($page);
        return array('pages' => $pages, 'diagnostic' => $omitted ? self::diagnostic(
            self::REPORT_LIMIT_CODE,
            'The captured interaction report exceeded its entry or expanded size limits; the interactions of some pages were omitted.',
            $count,
            $omittedCount,
            $omitted
        ) : null);
    }

    /**
     * Merge inherited components into each page. Past the limits a component is
     * inherited by every matching page or by none, so shared markup stays identical.
     *
     * @param array<int|string,mixed> $pages
     * @param array<string,array<string,mixed>> $components Component by identity.
     * @param array<int|string,array<string,true>> $own Captured identities by page.
     * @param array<int|string,array<string,true>> $inherited Inherited identities by page.
     * @return array{pages:array<int|string,mixed>,diagnostic:array<string,mixed>|null}
     */
    public static function admitInherited(array $pages, array $components, array $own, array $inherited): array
    {
        $sizes = array_map(static fn(mixed $component): int => strlen(serialize($component)), $components);
        $diagnostic = null;
        if (!self::fits($own, $inherited, $sizes)) {
            $controls = $receivers = array();
            foreach ($components as $component) $controls += self::collectionControl($component);
            $readable = array_filter($components, static fn(mixed $component): bool => self::isRead($component, $controls));
            $count = $bytes = 0;
            foreach ($own as $index => $identities) {
                $own[$index] = array_intersect_key($identities, $readable);
                $inherited[$index] = array_intersect_key($inherited[$index], $readable);
                $count += count($own[$index]);
                foreach ($own[$index] as $identity => $_) $bytes += $sizes[$identity];
                foreach ($inherited[$index] as $identity => $_) $receivers[$identity][] = $index;
            }
            $entries = array_map('count', $own);
            $rejected = $affected = array();
            $omittedCount = 0;
            foreach ($receivers as $identity => $indexes) {
                $placements = count($indexes);
                $fullest = max(array_map(static fn(int|string $index): int => $entries[$index], $indexes));
                if ($fullest >= CapturedInteractionReport::MAX_COMPONENTS_PER_PAGE
                    || $count + $placements > CapturedInteractionReport::MAX_COMPONENTS
                    || $bytes + $placements * $sizes[$identity] > CapturedInteractionReport::MAX_EXPANDED_BYTES) {
                    $rejected[$identity] = true;
                    $omittedCount += $placements;
                    foreach ($indexes as $index) $affected[$index] = $pages[$index]['sourceUrl'] ?? null;
                    continue;
                }
                $count += $placements;
                $bytes += $placements * $sizes[$identity];
                foreach ($indexes as $index) ++$entries[$index];
            }
            if ($rejected) {
                foreach ($inherited as $index => $identities) $inherited[$index] = array_diff_key($identities, $rejected);
                $diagnostic = self::diagnostic(
                    self::SHARED_LIMIT_CODE,
                    'Sharing captured interactions across identical markup exceeded the report limits; some shared interactions were omitted.',
                    $count,
                    $omittedCount,
                    array_values($affected)
                );
            }
        }
        foreach ($own as $index => $identities) {
            $pages[$index]['components'] = array();
            foreach ($identities + $inherited[$index] as $identity => $_) $pages[$index]['components'][] = $components[$identity];
        }
        return array('pages' => $pages, 'diagnostic' => $diagnostic);
    }

    /**
     * @param array<int|string,array<string,true>> $own
     * @param array<int|string,array<string,true>> $inherited
     * @param array<string,int> $sizes
     */
    private static function fits(array $own, array $inherited, array $sizes): bool
    {
        $count = $bytes = 0;
        foreach ($own as $index => $identities) {
            $merged = $identities + $inherited[$index];
            $count += count($merged);
            if (count($merged) > CapturedInteractionReport::MAX_COMPONENTS_PER_PAGE || $count > CapturedInteractionReport::MAX_COMPONENTS) return false;
            foreach ($merged as $identity => $_) $bytes += $sizes[$identity];
            if ($bytes > CapturedInteractionReport::MAX_EXPANDED_BYTES) return false;
        }
        return true;
    }

    /**
     * The one control that reveals a collection. Its projector looks for a
     * disclosure with that control, which may be shared from another page.
     *
     * @return array<string,true>
     */
    private static function collectionControl(mixed $component): array
    {
        if (!is_array($component) || 'collection' !== ($component['kind'] ?? null)) return array();
        $controls = is_array($component['collection'] ?? null) ? $component['collection']['controls'] ?? null : null;
        return is_array($controls) && 1 === count($controls) && is_string($controls[0] ?? null) ? array($controls[0] => true) : array();
    }

    /**
     * Whether a projector reads a component. A disclosure without evidence only
     * explains a collection behind the same control.
     *
     * @param array<string,true> $controls Collection controls anywhere in the report.
     */
    private static function isRead(mixed $component, array $controls): bool
    {
        if (!is_array($component) || 'unsupported' === ($component['kind'] ?? null)) return false;
        if ('disclosure' !== ($component['kind'] ?? null)) return true;
        foreach (is_array($component['states'] ?? null) ? $component['states'] : array() as $state) {
            if (is_array($state) && is_array($state['evidence'] ?? null)) return true;
        }
        foreach (is_array($component['transitions'] ?? null) ? $component['transitions'] : array() as $transition) {
            $selector = is_array($transition) && is_array($transition['trigger'] ?? null) ? $transition['trigger']['selector'] ?? null : null;
            if (is_string($selector) && isset($controls[$selector])) return true;
        }
        return false;
    }

    /**
     * @param list<mixed> $omittedPages
     * @return array<string,mixed>
     */
    private static function diagnostic(string $code, string $message, int $retained, int $omitted, array $omittedPages): array
    {
        return array(
            'code' => $code,
            'severity' => 'warning',
            'message' => $message,
            'source' => CapturedInteractionReport::class,
            'context' => array(
                'retained_components' => $retained,
                'omitted_components' => $omitted,
                'affected_page_count' => count($omittedPages),
                'affected_pages' => array_slice($omittedPages, 0, self::MAX_REPORTED_PAGES),
            ),
        );
    }
}
