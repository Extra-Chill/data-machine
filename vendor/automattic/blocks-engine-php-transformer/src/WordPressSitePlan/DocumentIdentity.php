<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;

/**
 * Which compiled pages and template parts can become site-plan documents.
 *
 * Each document needs a safe, unique source path and a block markup body. A
 * compiled site that carries any document without them fails closed, and the
 * failures are reported as bounded diagnostics naming every offender.
 */
final class DocumentIdentity
{
    public const MAX_DIAGNOSTICS = 50;

    /**
     * Collect every compiled page or template part that cannot become a site-plan document.
     *
     * @param array<string,mixed> $compiledSite
     * @return array<int,array{source_path:string,reason:string,document_kind:string}>
     */
    public static function compiledSiteFailures(array $compiledSite): array
    {
        $pages = ArrayField::array($compiledSite, 'pages');
        $parts = ArrayField::array($compiledSite, 'template_parts');
        $parts = array_values(array_filter($parts, static fn (mixed $part): bool => is_array($part) && 'entry_shell' !== ($part['placement']['kind'] ?? null)));

        return array_merge(
            self::failures($pages, 'page'),
            self::failures($parts, 'template_part')
        );
    }

    /**
     * @param mixed $documents
     * @return array<int,array{source_path:string,reason:string,document_kind:string}>
     */
    public static function failures(mixed $documents, string $documentKind): array
    {
        if ( ! is_array($documents) ) {
            return array();
        }
        $failures = array();
        foreach ( $documents as $document ) {
            if ( ! is_array($document) || ! WordPressSitePlan::safePath($document['source_path'] ?? null) ) {
                $failures[] = array(
                    'source_path' => is_array($document) && is_string($document['source_path'] ?? null) ? $document['source_path'] : '',
                    'reason' => 'unsafe_identity',
                    'document_kind' => $documentKind,
                );
                continue;
            }
            if ('page' === $documentKind && self::allowsEmptyPageMarkup($document)) continue;
            if ( ! is_string($document['block_markup'] ?? null) || '' === trim($document['block_markup']) ) {
                $failures[] = array(
                    'source_path' => $document['source_path'],
                    'reason' => 'empty_block_markup',
                    'document_kind' => $documentKind,
                );
            }
        }

        return $failures;
    }

    /**
     * @param array<int,array{source_path:string,reason:string,document_kind:string}> $failures
     * @return array<int,array<string,mixed>>
     */
    public static function diagnostics(array $failures): array
    {
        $total = count($failures);
        if ( 0 === $total ) {
            return array();
        }
        $retained = array_slice($failures, 0, self::MAX_DIAGNOSTICS);
        $diagnostics = array();
        foreach ( $retained as $failure ) {
            $diagnostics[] = self::diagnostic($failure, $total);
        }
        if ( $total > count($retained) ) {
            $diagnostics[] = array(
                'code' => 'wordpress_site_plan_not_self_contained',
                'severity' => 'error',
                'message' => sprintf('%d compiled site documents lack a safe identity or block markup; %d omitted from this diagnostic list.', $total, $total - count($retained)),
                'reason' => 'truncated',
                'document_count' => $total,
                'omitted_count' => $total - count($retained),
                'reason_code' => 'wordpress_site_plan_not_self_contained',
                'pattern_family' => 'site_plan_document',
                'repair_bucket' => 'restore_compiled_document_identity',
            );
        }

        return $diagnostics;
    }

    /**
     * @param array{source_path:string,reason:string,document_kind:string} $failure
     * @return array<string,mixed>
     */
    private static function diagnostic(array $failure, int $documentCount): array
    {
        $path = mb_strcut($failure['source_path'], 0, 256, 'UTF-8');
        $kind = 'template_part' === $failure['document_kind'] ? 'template part' : 'page';
        $named = '' === $path ? 'Compiled ' . $kind : 'Compiled ' . $kind . ' "' . $path . '"';
        $message = 'unsafe_identity' === $failure['reason']
            ? $named . ' lacks a safe source path.'
            : $named . ' has empty block markup.';

        return array(
            'code' => 'wordpress_site_plan_not_self_contained',
            'severity' => 'error',
            'message' => mb_strcut($message, 0, 256, 'UTF-8'),
            'source_path' => $path,
            'document_kind' => substr($failure['document_kind'], 0, 64),
            'reason' => substr($failure['reason'], 0, 64),
            'document_count' => $documentCount,
            'reason_code' => 'wordpress_site_plan_not_self_contained',
            'pattern_family' => 'site_plan_document',
            'repair_bucket' => 'restore_compiled_document_identity',
        );
    }

    /**
     * A page whose declared source body renders nothing a visitor can see: no
     * text, no media or form controls, no drawable SVG, no inline background
     * painting, and no script that could build content at runtime. Its empty
     * compiled body is the faithful result, not a loss, so it becomes an
     * empty-content page under the shared template. A document without a
     * declared body (an empty file or a bare fragment) still has to prove
     * content. `$besideShells` reads the body without its header and footer.
     *
     * @param array<string,mixed> $document
     */
    public static function hasEmptySourceBody(array $document, bool $besideShells = false): bool
    {
        if (!empty($document['entrypoint']) || !is_string($document['html'] ?? null)) return false;
        $html = preg_replace('~<!--.*?-->~s', '', $document['html']) ?? '';
        foreach (HtmlMarkupParser::htmlMarkupNodes($html) as $node) {
            if ('script' !== ($node['name'] ?? null) || 'tag' !== ($node['kind'] ?? null)) continue;
            $type = strtolower(trim((string) ($node['attributes']['type'] ?? '')));
            if (!in_array($type, array('application/json', 'application/ld+json', 'importmap', 'speculationrules', 'text/template'), true)) return false;
        }
        $html = preg_replace('~<(head|script|style|template)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? '';
        if (1 !== preg_match('~<body\b([^>]*)>(.*?)(?:</body\s*>|$)~is', $html, $match)) return false;
        $body = $besideShells ? preg_replace('~<(header|footer)\b[^>]*>.*?</\1\s*>~is', '', $match[0]) ?? $match[0] : $match[0];
        // An SVG with no drawable element (a hidden symbol store) paints nothing.
        $body = preg_replace_callback('~<svg\b[^>]*>.*?</svg\s*>~is', static fn(array $svg): string => preg_match('~<(?:path|rect|circle|ellipse|line|polyline|polygon|text|image|use|foreignObject)\b~i', $svg[0]) ? $svg[0] : '', $body) ?? $body;
        if ('' !== trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}")) return false;
        if (preg_match('~<(?:img|picture|video|audio|iframe|object|embed|canvas|svg|math|input|select|textarea|button)\b~i', $body)) return false;
        return 1 !== preg_match('~\bstyle\s*=\s*(["\'])[^"\']*\bbackground(?:-image|-color)?\s*:\s*(?!\s*(?:none|transparent|initial|unset)\s*(?:;|\1))~i', $body);
    }

    /** @param array<string,mixed> $document */
    public static function allowsEmptyPageMarkup(array $document): bool
    {
        if (self::isEmptyRedirect($document) || self::hasEmptySourceBody($document)) return true;
        // Native term captures may contain no presentation at all. Defer
        // their content validation until taxonomy ownership is resolved.
        $classes = DocumentRootContext::bodyClasses($document);
        return in_array('archive', $classes, true) && (in_array('tag', $classes, true) || in_array('category', $classes, true));
    }

    /** @param array<string,mixed> $document */
    public static function isEmptyRedirect(array $document): bool
    {
        if (!empty($document['entrypoint']) || !is_string($document['html'] ?? null)) return false;
        $html = $document['html'];
        $redirect = false;
        foreach (HtmlMarkupParser::htmlMarkupNodes($html) as $node) {
            if ('meta' === ($node['name'] ?? null) && 'refresh' === strtolower((string) ($node['attributes']['http-equiv'] ?? ''))) $redirect = true;
        }
        $body = preg_replace('~<(head|script|style)\\b[^>]*>.*?</\\1>~is', '', $html) ?? $html;
        return $redirect && '' === trim(strip_tags($body)) && !preg_match('~<(?:img|video|audio|iframe|svg|canvas|form)\\b~i', $body);
    }
}
