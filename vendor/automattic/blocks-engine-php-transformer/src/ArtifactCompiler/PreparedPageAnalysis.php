<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;

/** Immutable shared inputs and lazy analysis for the most recently verified import. */
final class PreparedPageAnalysis
{
    private ?BoxTreeIndex $boxTrees = null;
    private ?UnreachableSelectorPruner $selectorPruner = null;
    private ?bool $purchaseAffordance = null;

    /** @var array<int,array<string,mixed>> */
    private array $purchaseDocuments;

    /** @param array<int,array<string,mixed>> $files */
    public function __construct(public readonly array $files)
    {
        $this->purchaseDocuments = array_filter($files, static fn (array $file): bool => 1 === preg_match('/\.html?$/i', (string) ($file['path'] ?? '')));
    }

    public function boxTrees(): BoxTreeIndex
    {
        return $this->boxTrees ??= new BoxTreeIndex($this->files);
    }

    /** @param list<string> $evidence @param array<int,array<string,mixed>> $pageFiles */
    public function selectorPruner(array $evidence, array $pageFiles): UnreachableSelectorPruner
    {
        $this->selectorPruner ??= new UnreachableSelectorPruner($evidence, true, ArtifactStylesheets::selectorStylesheets($this->files));
        return $this->selectorPruner->forPageStylesheets(ArtifactStylesheets::selectorStylesheets($pageFiles));
    }

    /** @param array<int,array<string,mixed>> $pageFiles @param array<int,array<string,mixed>> $allFiles */
    public function purchaseAffordance(array $pageFiles, array $allFiles, BoxTreeIndex $localTrees): bool
    {
        $sharedTrees = $this->boxTrees();
        $tree = static fn (string $path): array => $sharedTrees->forSource($allFiles, $path, $localTrees);
        $localPaths = array_fill_keys(array_column($pageFiles, 'path'), true);
        foreach ($this->purchaseDocuments as $file) {
            $path = (string) ($file['path'] ?? '');
            // A page-owned sidecar or overlapping path can alter the binding
            // for a shared document. Keep the original combined-file decision.
            if ($localTrees->hasSource($path) || isset($localPaths[$path])) {
                return CommerceStructureRecognizer::sourceHasPurchaseAffordance($allFiles, $tree);
            }
        }
        $this->purchaseAffordance ??= CommerceStructureRecognizer::sourceHasPurchaseAffordance($this->purchaseDocuments, fn (string $path): array => $sharedTrees->forSource($this->purchaseDocuments, $path));
        return $this->purchaseAffordance || CommerceStructureRecognizer::sourceHasPurchaseAffordance($pageFiles, $tree);
    }
}
