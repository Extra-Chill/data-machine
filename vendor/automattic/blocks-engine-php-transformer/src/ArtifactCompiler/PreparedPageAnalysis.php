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

    /**
     * @param list<string|array{file:string}> $evidence
     * @param array<int,array<string,mixed>> $pageFiles
     * @param array<string,mixed>|null $facts What the shared plan found out, see {@see selectorFacts()}.
     */
    public function selectorPruner(array $evidence, array $pageFiles, ?array $facts = null): UnreachableSelectorPruner
    {
        $this->selectorPruner ??= new UnreachableSelectorPruner($this->evidenceTexts($evidence), true, null === $facts ? ArtifactStylesheets::selectorStylesheets($this->files) : null, $facts);
        return $this->selectorPruner->forPageStylesheets(ArtifactStylesheets::selectorStylesheets($pageFiles));
    }

    /**
     * What the site's selector evidence says, for every page of the import.
     *
     * @param list<string|array{file:string}> $evidence
     * @return array<string,mixed>
     */
    public function selectorFacts(array $evidence): array
    {
        return (new UnreachableSelectorPruner($this->evidenceTexts($evidence), true, ArtifactStylesheets::selectorStylesheets($this->files)))->facts();
    }

    /**
     * Resolve evidence the shared plan names by shared file path.
     *
     * @param list<string|array{file:string}> $evidence
     * @return list<string>
     */
    private function evidenceTexts(array $evidence): array
    {
        $contents = array_column($this->files, 'content', 'path');
        foreach ($evidence as &$text) {
            if (is_string($text)) continue;
            $path = is_array($text) && is_string($text['file'] ?? null) ? $text['file'] : '';
            if (!is_string($contents[$path] ?? null)) throw new \InvalidArgumentException('Site selector evidence names a file the shared plan does not carry.');
            $text = $contents[$path];
        }
        unset($text);
        return $evidence;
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
