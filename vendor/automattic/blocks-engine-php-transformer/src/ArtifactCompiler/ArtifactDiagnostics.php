<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/**
 * Shared helpers for artifact compiler diagnostics: building a diagnostic row,
 * deduplicating rows, and deriving the compile status from them.
 */
final class ArtifactDiagnostics
{
    /**
     * @param array<int, array<string, mixed>> $diagnostics
     */
    public static function status(array $diagnostics): string
    {
        $warningDiagnostics = array();
        foreach ( $diagnostics as $diagnostic ) {
            // These template part errors cost quality, not the materializable theme.
            if ( 'error' === ($diagnostic['severity'] ?? '') && !in_array($diagnostic['code'] ?? null, WordPressSitePlan::TEMPLATE_PART_FINDING_CODES, true) ) {
                return 'failed';
            }

            if ( in_array(($diagnostic['code'] ?? ''), array('preserved_runtime_island', 'runtime_dom_contract_preserved', 'runtime_dom_contract_fallback', 'runtime_canvas'), true) ) {
                continue;
            }

            $warningDiagnostics[] = $diagnostic;
        }
        return array() === $warningDiagnostics ? 'success' : 'success_with_warnings';
    }

    /**
     * @param array<int, array<string, mixed>> $diagnostics
     * @return array<int, array<string, mixed>>
     */
    public static function dedupe(array $diagnostics): array
    {
        $seen = array();
        $deduped = array();
        foreach ( $diagnostics as $diagnostic ) {
            if ( 'dead_projected_author_selector' === ($diagnostic['code'] ?? '') ) {
                $key = ($diagnostic['path'] ?? '') . "\0" . ($diagnostic['source_selector'] ?? '');
                if ( isset($seen[$key]) ) {
                    $index = $seen[$key];
                    foreach ( array('scopes', 'projected_selectors') as $field ) {
                        $deduped[$index]['context'][$field] = array_values(array_unique(array_merge(
                            $deduped[$index]['context'][$field] ?? array(),
                            $diagnostic['context'][$field] ?? array()
                        )));
                    }
                    continue;
                }
                $seen[$key] = count($deduped);
                $deduped[] = $diagnostic;
                continue;
            }
            $key = json_encode($diagnostic, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: serialize($diagnostic);
            if ( isset($seen[$key]) ) {
                continue;
            }
            $seen[$key] = true;
            $deduped[] = $diagnostic;
        }

        return $deduped;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function make(string $code, string $severity, string $message, array $context = array()): array
    {
        return array_filter(
            array(
                'code'     => $code,
                'severity' => $severity,
                'message'  => $message,
                'source'   => ArtifactCompiler::class,
                'context'  => $context,
            ),
            static fn (mixed $value): bool => array() !== $value
        );
    }
}
