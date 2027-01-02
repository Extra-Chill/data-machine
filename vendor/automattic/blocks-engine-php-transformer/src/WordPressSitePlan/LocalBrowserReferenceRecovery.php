<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Composer-only last recovery; the public plan and resolver still reject local addresses. */
final class LocalBrowserReferenceRecovery
{
    private const CODE = 'wordpress_site_plan_recovered_local_browser_reference';
    private array $findings = array();
    private int $omitted = 0;
    private array $before = array();
    private array $after = array();
    private array $edits = array();

    public function __construct(private readonly RouteLinks $links, private readonly array $documents, private readonly string $entryUrl)
    {
    }

    public function documents(array $rows, string $field = 'canonical_block_markup'): array
    {
        foreach ($rows as $key => $row) {
            // Menus derived from static navigation can be metadata-only.
            if (!is_string($row[$field] ?? null)) continue;
            $source = $row['source_path'] ?? ('wordpress-site-plan/' . $row['target_path']);
            $origin = $row['provenance']['occurrences'][0]['source_path'] ?? $row['placement']['source_path'] ?? $row['presentation_source_path'] ?? $source;
            $markup = LocalBrowserReferences::recover($row[$field], $source, $this->reporter($source, $origin, $row['provenance'] ?? array()), $edits);
            if ($markup === $row[$field]) continue;
            if ('canonical_block_markup' === $field) {
                $this->before[$source] = $row[$field];
                $this->after[$source] = $markup;
                $this->edits[$source] = $edits;
            }
            $rows[$key][$field] = $markup;
            if (isset($row['content_hash'])) $rows[$key]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        return $rows;
    }

    public function bindings(array $declarations, array $records): ?array
    {
        if (!$this->edits) return null;
        return BindingAnchors::reproject($declarations, $records, $this->before, $this->after,
            fn(string $source, int $offset): array => array($source, $this->shiftedOffset($source, $offset)), false,
            function (string $source, int $offset, string $search): string {
                $start = $this->shiftedOffset($source, $offset);
                $end = $this->shiftedOffset($source, $offset + strlen($search));
                return substr($this->after[$source], $start, $end - $start);
            });
    }

    private function shiftedOffset(string $source, int $offset): int
    {
        $shift = 0;
        foreach ($this->edits[$source] as [$start, $length, $value]) {
            if ($start + $length <= $offset) $shift += strlen($value) - $length;
        }
        return $offset + $shift;
    }

    public function write(array $write, ?array $asset = null, ?string $referenceOrigin = null): array
    {
        if ('utf8' !== $write['payload']['encoding'] || LocalBrowserReferences::isVerbatimWrite($write['kind'], $write['target_path'])) return $write;
        $source = $write['source_path'];
        $origin = $asset['inline_references'][0]['source_path'] ?? $referenceOrigin ?? $source;
        $data = LocalBrowserReferences::recoverWrite($write['target_path'], $write['payload']['data'], $source, $this->reporter($source, $origin));
        if ($data === $write['payload']['data']) return $write;
        $write['payload']['data'] = $data;
        $write['payload_hash'] = WordPressSitePlan::contentHash($data);
        return $write;
    }

    private function reporter(string $source, string $origin, array $provenance = array()): callable
    {
        $base = null;
        return function (string $url, string $attribute, string $element) use ($source, $origin, $provenance, &$base): ?string {
            $base ??= $this->sourceUrl($origin, $provenance);
            $absolute = self::absolute($base, $url);
            if (count($this->findings) >= WordPressSitePlan::MAX_UNRESOLVED_NAVIGATION_DIAGNOSTICS) {
                ++$this->omitted;
                return $absolute;
            }
            $finding = array(
                'code' => self::CODE,
                'severity' => 'warning',
                'message' => null === $absolute ? 'Removed a local browser address with no known source URL.' : 'Replaced a local browser address with its source URL.',
                'source_path' => $source,
                'attribute' => $attribute,
                'element' => $element,
                'value' => $url,
                'loss_class' => 'degraded_unit',
                'reason_code' => 'unresolved_local_browser_reference',
                'resolution' => null === $absolute ? 'removed' : 'source_url',
            );
            if (null !== $absolute) $finding['resolved_url'] = $absolute;
            $this->findings[] = array_map(UnitFindings::clip(...), $finding);
            return $absolute;
        };
    }

    private function sourceUrl(string $origin, array $provenance): string
    {
        $origin = explode('#', $origin, 2)[0];
        $source = RouteLinks::sourceUrl(array($provenance)) ?: RouteLinks::sourceUrl($provenance);
        if ('' !== $source) return $source;
        if (str_starts_with($origin, 'wordpress-site-plan/')) return '';
        $document = $this->documents[$origin] ?? array();
        $provenance = $document['provenance'] ?? array();
        $source = RouteLinks::sourceUrl(array($provenance)) ?: RouteLinks::sourceUrl($provenance);
        if ('' !== $source) return $source;
        if (!empty($document['entrypoint']) && '' !== $this->entryUrl) return $this->entryUrl;
        return $this->links->documentUrl($origin) ?? '';
    }

    private static function absolute(string $base, string $url): ?string
    {
        if ('' === $base || !is_array($parts = parse_url($base))) return null;
        $path = str_replace('\\', '/', $url);
        $end = strcspn($path, '?#');
        $suffix = substr($url, $end);
        $path = substr($path, 0, $end);
        $basePath = $parts['path'] ?? '/';
        if (!str_starts_with($path, '/')) $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        $segments = array();
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ('..' === $segment) array_pop($segments);
            elseif ('.' !== $segment) $segments[] = $segment;
        }
        if (preg_match('~(?:^|/)\.{1,2}$~', $path)) $segments[] = '';
        // A URL from an entity-decoded attribute must not introduce markup
        // when placed in a raw-text style block or generated write.
        $address = strtr(implode('/', $segments) . $suffix, array('<' => '%3C', '>' => '%3E', '"' => '%22'));
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/' . $address;
    }

    public function diagnostics(): array
    {
        $findings = $this->findings;
        if (0 < $this->omitted) $findings[] = array('code' => self::CODE, 'severity' => 'warning', 'message' => 'More recovered local browser addresses were omitted from this diagnostic list.', 'loss_class' => 'degraded_unit', 'omitted_count' => $this->omitted);
        return $findings;
    }
}
