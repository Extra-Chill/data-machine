<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

/** The capture-time projections shared by inline and staged compilation. */
final class CaptureProjection
{
    /**
     * @param array<int,array<string,mixed>> $files
     * @param array<string,array{name:string,operator:string|null,value:string|null,flag:string|null}>|null $hrefConditions Decided by the shared plan; null decides them from these files.
     * @return array{files:array<int,array<string,mixed>>,captured_dialogs:array<string,mixed>,href_conditions:array<string,array{name:string,operator:string|null,value:string|null,flag:string|null}>}
     */
    public function project(array $files, string $sourceUrl = '', ?array $hrefConditions = null, ?PayloadReader $sidecarReader = null): array
    {
        $files = (new ListingSortPopupProjector())->project($files);
        $runtimeOwned = (new RuntimeOwnedRegionProjector())->project($files);
        $dialogs = (new CapturedDialogProjector())->project($runtimeOwned['files']);
        $collections = (new CapturedCollectionProjector())->project($dialogs['files']);
        $selectableSets = (new CapturedSelectableSetProjector())->project($collections['files'], $collections['consumed_selectable_bindings'] ?? array());
        $choiceGroups = (new CapturedChoiceGroupProjector())->project($selectableSets['files']);
        $panelClasses = (new CapturedPanelClassProjector())->project($choiceGroups['files']);
        $panelClasses['files'] = (new CapturedDisclosureIconProjector())->project($panelClasses['files']);
        // Each projector shares controls across the HTML it was given, so any of them can omit some.
        $sharing = array_map(
            static fn(array $input): array => CapturedInteractionReport::read($input['files'])['_reader_diagnostics'] ?? array(),
            array($runtimeOwned, $dialogs, $collections, $selectableSets)
        );
        $scrollStates = (new ScrollStateProjector())->project($panelClasses['files']);
        $hrefConditions ??= RewrittenHrefSelectors::conditions($scrollStates['files'], $sourceUrl);
        $files = RewrittenHrefSelectors::project($scrollStates['files'], $hrefConditions);
        $files = CapturedFrameSources::project($files, $sourceUrl);
        $files = HoverStateClassProjector::project($files);
        $files = (new RouteStateProjector())->project($files)['files'];
        $players = (new CapturedPlayerControlsProjector())->project($files, $sidecarReader);
        $files = $players['files'];
        // Keep evidence bounded: projected files belong only in the artifact.
        // Selectable-set and choice-group counts must not inflate dialog counts.
        $report = array(
            'diagnostics' => CapturedInteractionReport::mergeDiagnostics($runtimeOwned['diagnostics'], $dialogs['diagnostics'], $collections['diagnostics'], $selectableSets['diagnostics'], $choiceGroups['diagnostics'], $scrollStates['diagnostics'], $players['diagnostics'], ...$sharing),
            'projected_count' => $dialogs['projected_count'] + $scrollStates['projected_count'],
            'native_runtime_replacements' => array_merge(
                $dialogs['native_runtime_replacements'] ?? array(),
                $selectableSets['native_runtime_replacements'] ?? array(),
                $collections['superseded_runtime_scripts'] ?? array()
            ),
        );
        if (0 < $selectableSets['projected_count']) $report['projected_selectable_set_count'] = $selectableSets['projected_count'];
        if (0 < $choiceGroups['projected_count']) $report['projected_choice_group_count'] = $choiceGroups['projected_count'];
        if (0 < $panelClasses['projected_count']) $report['projected_panel_class_toggle_count'] = $panelClasses['projected_count'];
        return array('files' => $files, 'captured_dialogs' => $report, 'href_conditions' => $hrefConditions);
    }
}
