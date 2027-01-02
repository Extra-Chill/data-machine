<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionReportProjection;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentityException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ValidationException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanInput;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView;
use InvalidArgumentException;

/** Derives WordPress site-plan production from a canonical transformer envelope. */
final class WordPressSitePlanComposer
{
    /**
     * @param array<string, int|float> $processMetrics
     */
    public function compose(TransformerResult $envelope, array $processMetrics = array(), ?int $startedAt = null, ?callable $runtimeParity = null, ?\Automattic\BlocksEngine\PhpTransformer\Support\StepTimer $timer = null): TransformerResult
    {
        $data = $envelope->toArray();
        $sourceReports = $data['source_reports'];
        $diagnostics = array_values(array_filter($data['diagnostics'], static fn (array $diagnostic): bool => !in_array($diagnostic['code'] ?? null, WordPressSitePlan::TEMPLATE_PART_FINDING_CODES, true)));
        $metrics = $data['metrics'];
        $status = $data['status'];
        $editabilityPolicy = ArrayField::array($sourceReports, 'editability_policy');
        $editabilityReport = ArrayField::array($sourceReports, 'editability_report');
        $compiledSite = ArrayField::array($sourceReports, 'compiled_site');
        $runtimeIslandPackage = ArrayField::array($sourceReports, 'runtime_island_package');
        $fallbackEvidence = ArrayField::array($sourceReports, 'core_html_fallback_evidence');
        $identityFailures = DocumentIdentity::compiledSiteFailures($compiledSite);
        $dependencyMisses = array();
        if (null !== $runtimeParity) {
            $sourceReports['runtime_dependency_parity'] = $runtimeParity();
            // A runtime target missing from the emitted markup costs that one
            // block its runtime behavior. The block keeps its static markup and
            // the rest of the site plan stays usable, so it is reported, not fatal.
            foreach ($sourceReports['runtime_dependency_parity']['findings'] ?? array() as $finding) {
                if ('runtime_dependency_target_missing' !== ($finding['code'] ?? '') || 'telemetry' === ($finding['script_kind'] ?? '')) continue;
                $dependencyMisses[] = array_filter(array(
                    'code' => 'runtime_dependency_target_missing',
                    'severity' => 'warning',
                    'message' => (string) $finding['message'],
                    'source' => ArtifactCompiler::class,
                    'unit' => 'block',
                    'source_path' => $finding['source_path'] ?? null,
                    'selector' => $finding['selector'] ?? null,
                    'script_path' => $finding['script_path'] ?? null,
                    'reason_code' => $finding['reason_code'] ?? null,
                ), static fn(mixed $value): bool => null !== $value && '' !== $value);
            }
        }
        $wordpressSitePlan = null;
        // Editability failures retain a failed-quality plan as review evidence;
        // all other failures have no materializable source identity or site plan.
        if ( array() === $identityFailures && ( 'failed' !== $status || 'failed' === ($editabilityPolicy['status'] ?? null) ) ) {
            try {
                $timer?->start('compose.from_compiler_input');
                $wordpressSitePlan = ( new WordPressSitePlan(false, $timer) )->fromResult($envelope, $dependencyMisses);
                $timer?->start('compose.result_composition');
                $editabilityReport = (new EditabilityReport())->withTemplateSurfaceSelection($editabilityReport, $wordpressSitePlan['templates']);
                $editabilityReport = (new EditabilityReport())->withDesignSystem($editabilityReport, is_array($wordpressSitePlan['theme']['design_system'] ?? null) ? $wordpressSitePlan['theme']['design_system'] : array());
                $editabilityReport = (new EditabilityReport())->withContentOnlySections($editabilityReport, $wordpressSitePlan['pages']);
                $sourceReports['editability_report'] = $editabilityReport;
                foreach ($wordpressSitePlan['diagnostics'] as $diagnostic) {
                    if (in_array($diagnostic['code'] ?? null, WordPressSitePlan::TEMPLATE_PART_FINDING_CODES, true)) $diagnostics[] = $diagnostic;
                }
            } catch (DocumentIdentityException $exception) {
                foreach ( $exception->diagnostics() as $identityDiagnostic ) {
                    $diagnostics[] = array_merge($identityDiagnostic, array('source' => ArtifactCompiler::class));
                }
            } catch (InvalidArgumentException $exception) {
                $diagnostics[] = $exception instanceof ValidationException
                    ? array_merge($exception->diagnostic(), array('severity' => 'error', 'source' => ArtifactCompiler::class))
                    : ArtifactDiagnostics::make('wordpress_site_plan_not_self_contained', 'error', $exception->getMessage());
            }
        }
        array_push($diagnostics, ...$dependencyMisses);
        if ( null !== $wordpressSitePlan ) {
            $fontMaterialization = $wordpressSitePlan['theme']['font_materialization'] ?? array();
            if (is_array($fontMaterialization) && array() !== $fontMaterialization) {
                $sourceReports['font_materialization'] = $fontMaterialization;
            }
        } else {
            $fontMaterialization = WordPressSitePlanInput::fromCompiledSite($compiledSite, $editabilityPolicy, $runtimeIslandPackage, $fallbackEvidence)->fontMaterialization;
            if (array() !== $fontMaterialization) {
                $sourceReports['font_materialization'] = $fontMaterialization;
            }
        }

        $metrics['diagnostic_count'] = count($diagnostics);
        if ( null !== $startedAt ) {
            $metrics['transform_duration_ms'] = (hrtime(true) - $startedAt) / 1e6;
        }
        $reportSourceReports = $sourceReports;
        if ( null !== $wordpressSitePlan ) {
            $reportSourceReports['wordpress_site_plan'] = $wordpressSitePlan;
        }
        $sourceReports['conversion_report'] = ConversionReportProjection::fromResultParts('artifact', $envelope->blocks, $envelope->fallbacks, $reportSourceReports, $envelope->assets, $envelope->provenance, $metrics);
        if ( null !== $wordpressSitePlan ) {
            $sourceReports['wordpress_site_plan'] = $wordpressSitePlan;
        }
        $sourceReports['wordpress_site_plan_diagnostics'] = array_values(array_filter($diagnostics, static fn (array $diagnostic): bool => str_starts_with((string) ($diagnostic['code'] ?? ''), 'wordpress_site_plan_')));
        if ( array() === $sourceReports['wordpress_site_plan_diagnostics'] ) {
            unset($sourceReports['wordpress_site_plan_diagnostics']);
        }
        foreach ( $processMetrics as $key => $value ) {
            $metrics[$key] = $value;
        }

        return new TransformerResult(
            status: ArtifactDiagnostics::status($diagnostics),
            components: $envelope->components,
            blockTypes: $envelope->blockTypes,
            sourceReports: $sourceReports,
            blocks: $envelope->blocks,
            serializedBlocks: $envelope->serializedBlocks,
            documents: $envelope->documents,
            assets: $envelope->assets,
            diagnostics: $diagnostics,
            fallbacks: $envelope->fallbacks,
            provenance: $envelope->provenance,
            coverage: $envelope->coverage,
            context: $envelope->context,
            metrics: $metrics,
            blockCompilationOutput: $envelope->blockCompilationOutput
        );
    }

    /** @return array<string,mixed> */
    public function fromResult(TransformerResult|array $result): array
    {
        return ( new WordPressSitePlan() )->fromResult($result);
    }

    /** @return array<string,mixed> */
    public function view(TransformerResult|array $result): array
    {
        return ( new WordPressSitePlanView() )->fromResult($result);
    }

}
