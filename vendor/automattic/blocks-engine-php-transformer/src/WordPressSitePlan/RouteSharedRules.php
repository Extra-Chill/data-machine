<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * One stylesheet for the rules that a sheet and its route copies state alike.
 *
 * Each route loads a copy of a shared sheet without the rules it cannot match
 * ({@see RouteStylesheetDeliveries}), so every copy restates the rules all of
 * them need. Those rules move into a lead sheet that loads directly ahead of
 * each sheet they were taken from: a route still loads only its own rules, and
 * the theme holds the common ones once. A lead belongs to the bytes of its
 * sheet, not to an occurrence, so whichever copy a request picks brings its own.
 */
final class RouteSharedRules
{
    /** Asset field naming the target path of the sheet that loads directly ahead of this one. */
    public const FIELD = 'stylesheet_lead';
    /** Below this, the shared rules save less than another request costs. */
    private const MIN_SHARED_BYTES = 4096;

    /**
     * Runs on the written bytes, once no pass reads or rewrites them.
     *
     * @param list<array<string,mixed>> $assets
     * @param list<array<string,mixed>> $writes
     * @return array{assets:list<array<string,mixed>>,writes:list<array<string,mixed>>,leads:list<array<string,mixed>>}
     */
    public static function separate(array $assets, array $writes): array
    {
        $byTarget = $positions = $targets = $leads = array();
        foreach ($assets as $index => $asset) {
            $byTarget[(string) $asset['target_path']] = $index;
            $targets[strtolower((string) $asset['target_path'])] = true;
        }
        foreach ($writes as $index => $write) if ('utf8' === ($write['payload']['encoding'] ?? null)) $positions[$write['target_path']] = $index;
        $devices = array();
        foreach ($assets as $asset) foreach ($asset['stylesheet_instances'] ?? array() as $instance) $devices += self::devices($instance);
        foreach ($assets as $asset) {
            // A copy repeats the deliveries of the sheet it was made from.
            if (empty($asset[RouteStylesheetDeliveries::FIELD]) || empty($asset['stylesheet_instances'])) continue;
            // Links of different devices fold by their bytes ({@see DeviceStylesheetTwins}).
            foreach ($asset['stylesheet_instances'] as $instance) {
                $own = self::devices($instance);
                if (array() !== $own && array() !== array_diff_key($devices, $own)) continue 2;
            }
            $family = array();
            foreach (array_unique(array((string) $asset['target_path'], ...array_values($asset[RouteStylesheetDeliveries::FIELD]))) as $target) {
                if (isset($byTarget[$target], $positions[$target])) $family[$target] = self::masked($writes[$positions[$target]]['payload']['data']);
            }
            foreach (self::groups($family) as ['shared' => $shared, 'rest' => $rest]) {
                $shared = self::unmasked($shared);
                $rest = array_map(self::unmasked(...), $rest);
                $path = substr((string) $asset['target_path'], 0, -4) . '.shared-' . substr(hash('sha256', $asset['target_path'] . "\0" . $shared), 0, 12) . '.css';
                if (isset($targets[strtolower($path)])) continue;
                $targets[strtolower($path)] = true;
                $lead = CompiledAssets::withRewrittenTextContent($asset, $shared);
                $lead['path'] = $lead['target_path'] = $path;
                $lead['source_path'] = preg_replace('/\.css$/i', '', (string) $asset['source_path']) . substr($path, strlen((string) $asset['target_path']) - 4);
                $lead['token'] = 'asset-' . substr(hash('sha256', $path), 0, 16);
                $lead['reconciliation_identity'] = WordPressSitePlan::identity('asset', $lead['source_path'], $path);
                $lead['scopes'] = array_values(array_unique(array_merge(...array_map(static fn(string $target): array => $assets[$byTarget[$target]]['scopes'], array_keys($rest))), SORT_REGULAR));
                unset($lead[RouteStylesheetDeliveries::FIELD], $lead[RouteStylesheetDeliveries::UNOWNED_VIEW_CLASSES], $lead['stylesheet_instances'], $lead['stylesheet_inline_order'], $lead['frame_fallback'], $lead['frame_fallback_handle'], $lead['references'], $lead['inline_references']);
                $leads[] = $lead;
                $writes[] = PlanWrites::inline('theme_asset', $path, $shared, $lead['source_path']);
                foreach ($rest as $target => $css) {
                    $row = $byTarget[$target];
                    $assets[$row] = array(self::FIELD => $path) + CompiledAssets::withRewrittenTextContent($assets[$row], $css);
                    $writes[$positions[$target]] = PlanWrites::inline('theme_asset', $target, $css, $assets[$row]['source_path']);
                }
            }
        }
        return array('assets' => array_merge($assets, $leads), 'writes' => $writes, 'leads' => $leads);
    }

    /** @param array<int,array<string,mixed>> $assets @return array<string,array<string,mixed>> Lead assets by the target path they load ahead of. */
    public static function leads(array $assets): array
    {
        $byTarget = array_column($assets, null, 'target_path');
        return array_map(static fn(string $lead): array => $byTarget[$lead], array_column($assets, self::FIELD, 'target_path'));
    }

    /** An asset token's braces would end the rule that holds it. */
    private static function masked(string $css): string
    {
        return (string) preg_replace('/\{\{(wordpress-site-plan:asset:[a-z0-9-]+)\}\}/', '__$1__', $css);
    }

    private static function unmasked(string $css): string
    {
        return (string) preg_replace('/__(wordpress-site-plan:asset:[a-z0-9-]+)__/', '{{$1}}', $css);
    }

    /** @param array<string,mixed> $instance @return array<string,true> */
    private static function devices(array $instance): array
    {
        return array_fill_keys(preg_split('/\s+/', (string) ($instance[CaptureEvidence::DEVICE_STYLE] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }

    /**
     * Sheets sharing one lead. A sheet joins while the group then saves more:
     * each member after the first drops the shared rules once.
     *
     * @param array<string,string> $family Stylesheets by target path.
     * @return list<array{shared:string,rest:array<string,string>}>
     */
    private static function groups(array $family): array
    {
        $transformer = new CssStylesheetTransformer();
        $groups = array();
        while (count($family) > 1) {
            $seed = (string) array_key_first($family);
            $shared = $family[$seed];
            $members = array($seed);
            $saved = 0;
            foreach (array_slice($family, 1, null, true) as $target => $css) {
                $candidate = $transformer->separateSharedRules($shared, $css)['shared'] ?? '';
                if (strlen($candidate) < self::MIN_SHARED_BYTES || strlen($candidate) * count($members) <= $saved) continue;
                $saved = strlen($candidate) * count($members);
                $shared = $candidate;
                $members[] = (string) $target;
            }
            $rest = array();
            foreach (count($members) > 1 ? $members : array() as $target) {
                $rules = $transformer->separateSharedRules($shared, $family[$target]);
                // Every member must hold the lead whole and keep rules of its own.
                if (null !== $rules && '' === trim($rules['first']) && $rules['shared'] === $shared && '' !== trim($rules['second'])) $rest[$target] = $rules['second'];
            }
            if (count($rest) > 1 && strlen($shared) + array_sum(array_map('strlen', $rest)) < array_sum(array_map('strlen', array_intersect_key($family, $rest)))) {
                $groups[] = array('shared' => $shared, 'rest' => $rest);
                $family = array_diff_key($family, $rest);
            }
            unset($family[$seed]);
        }
        return $groups;
    }
}
