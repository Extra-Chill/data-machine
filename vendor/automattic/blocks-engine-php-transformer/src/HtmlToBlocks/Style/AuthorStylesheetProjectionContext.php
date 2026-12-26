<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationEvidenceState;

/** Explicit per-transform inputs for authored stylesheet projection. */
final class AuthorStylesheetProjectionContext
{
    private ?bool $emitsCssOwnedFlex = null;

    public function __construct(
        public readonly AuthorStyleAnalysis $authorStyles,
        public readonly SourceStyleResolutionState $sourceStyles,
        public readonly AuthorSelectorProjectionState $selectorProjections,
        public readonly TransformationEvidenceState $evidence,
        public readonly bool $keepAuthorClassSelectors = false,
        public readonly ProjectedSelectorBindings $bindings = new ProjectedSelectorBindings(),
        public readonly string $emittedMarkup = '',
        public readonly ContentBoxRestatements $contentBoxRestatements = new ContentBoxRestatements(),
        // A fragment compiled apart from its pages (a shared shell) owns only
        // the rules reaching its own elements; each page projects the rest.
        public readonly bool $onlyMatchedRules = false,
        // Site plans restore route-owned body attributes; standalone block
        // fragments have no native document metadata consumer.
        public readonly bool $nativeDocumentContext = false
    ) {}

    /** {@see AuthorLayoutOwnership::emitsCssOwnedFlex()} over the emitted markup, scanned once. */
    public function emitsCssOwnedFlex(): bool
    {
        return $this->emitsCssOwnedFlex ??= AuthorLayoutOwnership::emitsCssOwnedFlex($this->emittedMarkup);
    }
}
