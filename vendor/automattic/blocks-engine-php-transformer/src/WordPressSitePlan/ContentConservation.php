<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * Proof that a site plan kept the text its compiled documents carried.
 *
 * Each text run must reach its own page or a shared surface. Text that
 * reaches neither was dropped, and is reported as content loss on the plan.
 * Source content a converter dropped before serialization is reported per
 * document as `html_content_dropped` and counted here too.
 */
final class ContentConservation
{
    /**
     * Every text run a compiled document carries must survive into the plan:
     * its own page, or a shared surface (template part, template, pattern,
     * menu or runtime record). Text that reaches neither was dropped, so the
     * plan counts it as content loss instead of reporting a clean conversion.
     *
     * @param array<string,mixed> $plan @param array<int,mixed> $documents Compiled pages.
     * @return array<string,mixed>
     */
    public static function check(array $plan, array $documents): array
    {
        // Ordinary comments contribute no text or spacing, just as on the
        // source side. Keep block delimiters searchable for attribute text.
        $text = static fn(string $markup): string => preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace_callback('/<!--(.*?)-->/s', static fn(array $match): string => preg_match('/^\s*\/?wp:[a-z0-9-]+(?:\/[a-z0-9-]+)?(?:\s|$)/', $match[1]) ? ' ' . $match[1] . ' ' : '', $markup) ?? ''), ENT_QUOTES | ENT_HTML5)) ?? '';
        $leaves = static function (mixed $value) use (&$leaves): string {
            if (is_string($value)) return $value;
            return is_array($value) ? implode("\n", array_map($leaves, $value)) : '';
        };
        $shared = $text($leaves(array_intersect_key($plan, array_flip(array('template_parts', 'templates', 'synced_patterns', 'menus', 'runtime_records', 'runtime_entity_records')))));
        // Languages differ in which months they abbreviate.
        $fullMonth = static fn(string $format): string => strtr($format, array('M.' => 'F', 'M' => 'F'));
        $pages = array();
        $byType = array();
        foreach ($plan['pages'] as $page) {
            $pages[$page['source_path']] = $text($leaves($page));
            $byType[(string) ($page['post_type'] ?? '')][] = $pages[$page['source_path']];
        }
        // A shared tag title renders the queried term rather than storing it
        // in the template. Keep that text evidence scoped to its own capture.
        foreach ($plan['taxonomy_entities'] ?? array() as $term) {
            if ('tag' === ($term['archive']['shared_template'] ?? null)) $pages[$term['archive']['source_path']] = $text($term['name']);
        }
        // Native dates in listings render every queried post's date too.
        foreach (array_merge($plan['pages'], $plan['templates'] ?? array()) as $surface) {
            if (!str_contains((string) ($surface['canonical_block_markup'] ?? ''), '<!-- wp:query')) continue;
            if (!preg_match_all('/<!-- wp:post-date (\{.*?\}) \/?-->/s', $surface['canonical_block_markup'], $dates)) continue;
            foreach ($dates[1] as $json) {
                $format = json_decode($json, true)['format'] ?? null;
                if (!is_string($format)) continue;
                foreach ($plan['pages'] as $post) {
                    $published = $post['publication_local_time'] ?? $post['publication_timestamp'] ?? null;
                    if ('post' === ($post['post_type'] ?? null) && is_string($published) && false !== ($date = date_create_immutable($published))) $byType['post'][] = $date->format($format);
                }
            }
        }
        // A query loop renders the titles, excerpts and bound meta of the
        // entries it queries, so their text is carried by the listing page.
        foreach ($plan['pages'] as $page) {
            if (!preg_match_all('/<!-- wp:query (\{.*?\}) \/?-->/s', (string) ($page['canonical_block_markup'] ?? ''), $queries)) continue;
            foreach ($queries[1] as $json) {
                $type = json_decode($json, true)['query']['postType'] ?? null;
                if (is_string($type)) $pages[$page['source_path']] .= "\n" . implode("\n", $byType[$type] ?? array());
            }
        }
        // Queries in shared templates render the same post-scoped data as
        // queries in page bodies (including related-post titles).
        foreach ($plan['templates'] ?? array() as $template) {
            if (!preg_match_all('/<!-- wp:query (\{.*?\}) \/?-->/s', (string) ($template['canonical_block_markup'] ?? ''), $queries)) continue;
            foreach ($queries[1] as $json) {
                $type = json_decode($json, true)['query']['postType'] ?? null;
                if (is_string($type)) $shared .= "\n" . implode("\n", $byType[$type] ?? array());
            }
        }
        // A post-date block in a shared template, or in a part its templates
        // place, renders each post's own publication date in the authored format.
        $ownDates = array();
        foreach (array_merge($plan['templates'] ?? array(), $plan['template_parts'] ?? array()) as $surface) {
            if (!preg_match_all('/<!-- wp:post-date (\{.*?\}) \/?-->/s', (string) ($surface['canonical_block_markup'] ?? ''), $dates)) continue;
            $placed = $surface['placement']['template_slugs'] ?? null;
            foreach ($dates[1] as $json) {
                $format = json_decode($json, true)['format'] ?? null;
                if (!is_string($format)) continue;
                foreach ($plan['pages'] as $page) {
                    if (is_array($placed) && !in_array($page['route_template'] ?? ('post' === ($page['post_type'] ?? null) ? 'single' : 'page'), $placed, true)) continue;
                    $published = $page['publication_local_time'] ?? $page['publication_timestamp'] ?? null;
                    if (!is_string($published) || false === ($date = date_create_immutable($published))) continue;
                    $pages[$page['source_path']] .= "\n" . $date->format($format);
                    $ownDates[$page['source_path']]['page'] = $page;
                    $ownDates[$page['source_path']]['formats'][] = $fullMonth($format);
                }
            }
        }
        // Suppressed listing captures are views of their parent query, not
        // independent pages. Check their text against that rendered owner.
        foreach ($plan['diagnostics'] ?? array() as $diagnostic) {
            if ('wordpress_site_plan_pagination_suppressed' !== ($diagnostic['code'] ?? null)) continue;
            foreach ($plan['pages'] as $page) {
                if (($page['route']['path'] ?? null) === ($diagnostic['parent_route'] ?? null)) $pages[$diagnostic['source_path']] = $pages[$page['source_path']];
            }
        }
        // The dates expanded above are English and stand on lines of their own;
        // WordPress prints them in the site language, as the capture does.
        $rendersDate = static function (string $run, string $rendered): bool {
            foreach (PublicationDate::englishRenditions($run) as $date) if (str_contains($rendered . "\n", "\n" . $date . "\n")) return true;
            return false;
        };
        // A localized day and month without a year name a date only beside the
        // post they belong to.
        $rendersOwnDate = static function (string $run, string $source) use ($ownDates, $fullMonth): bool {
            $format = isset($ownDates[$source]) ? PublicationDate::ownFormat($run, $ownDates[$source]['page']) : null;
            return null !== $format && !str_contains($format, 'Y') && in_array($fullMonth($format), $ownDates[$source]['formats'], true);
        };
        $findings = array();
        foreach ($documents as $document) {
            if (!is_array($document) || !is_string($document['block_markup'] ?? null) || !is_string($document['source_path'] ?? null)) continue;
            $source = preg_replace(array('/<!--.*?-->/s', '#<(script|style|template)\b[^>]*>.*?</\1\s*>#is'), '', $document['block_markup']) ?? '';
            $lost = array();
            foreach (preg_split('/<[^>]*>/', $source) ?: array() as $run) {
                $run = trim(preg_replace('/\s+/u', ' ', html_entity_decode($run, ENT_QUOTES | ENT_HTML5)) ?? '');
                if (!preg_match('/[\p{L}\p{N}].*[\p{L}\p{N}]/u', $run) || isset($lost[$run])) continue;
                $own = $pages[$document['source_path']] ?? '';
                if (!str_contains($own, $run) && !str_contains($shared, $run) && !$rendersDate($run, $own) && !$rendersDate($run, $shared) && !$rendersOwnDate($run, $document['source_path'])) $lost[$run] = true;
            }
            if (array() === $lost) continue;
            $findings[] = array('code' => 'wordpress_site_plan_content_lost', 'severity' => 'error', 'loss_class' => 'content_loss', 'source_path' => $document['source_path'], 'lost_text_count' => count($lost), 'lost_text' => array_slice(array_keys($lost), 0, 5), 'message' => 'Compiled document text is missing from its page and from every shared surface in the plan.');
        }
        // Converters that dropped source content before serialization already
        // reported it per document; that loss counts the same as plan loss.
        $dropped = array_filter($plan['diagnostics'] ?? array(), static fn(mixed $diagnostic): bool => is_array($diagnostic) && 'html_content_dropped' === ($diagnostic['code'] ?? null) && 'content_loss' === ($diagnostic['loss_class'] ?? null));
        $plan['quality']['metrics']['content_loss_count'] = count($findings) + count($dropped);
        return array() === $findings ? $plan : WordPressSitePlan::withFindings($plan, $findings);
    }
}
