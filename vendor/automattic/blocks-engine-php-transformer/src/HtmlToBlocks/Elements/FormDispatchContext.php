<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Closure;
use DOMElement;

/** Explicit collaborator surface consumed by {@see FormDispatcher}. */
final class FormDispatchContext
{
    /**
     * @param Closure(DOMElement): ?array<string, mixed> $loginBlockFromForm
     * @param Closure(DOMElement): ?array<string, mixed> $searchBlockFromForm
     * @param Closure(DOMElement, array<int, array<string, mixed>>&): ?array<string, mixed> $nativeGetFormBlock
     * @param Closure(DOMElement, array<int, array<string, mixed>>&): ?array{block: array<string, mixed>, slot: array<string, mixed>} $compose
     * @param Closure(DOMElement, ?array<string, mixed>, ?array<string, mixed>): array<string, mixed> $buildFallbackFinding
     * @param Closure(DOMElement, ?array<string, mixed>): void $recordForm
     * @param Closure(DOMElement, bool, array<int, array<string, mixed>>&, bool): ?array<string, mixed> $buildReadableFormBlock
     * @param Closure(DOMElement): bool $requiresPreservation
     * @param Closure(DOMElement): bool $isProviderPseudoForm
     */
    public function __construct(
        private readonly Closure $loginBlockFromForm,
        private readonly Closure $searchBlockFromForm,
        private readonly Closure $nativeGetFormBlock,
        private readonly Closure $compose,
        private readonly Closure $buildFallbackFinding,
        private readonly Closure $recordForm,
        private readonly Closure $buildReadableFormBlock,
        private readonly Closure $requiresPreservation,
        private readonly Closure $isProviderPseudoForm
    ) {
    }

    /** @return array<string, mixed>|null */
    public function loginBlockFromForm(DOMElement $element): ?array
    {
        return ($this->loginBlockFromForm)($element);
    }

    /** @return array<string, mixed>|null */
    public function searchBlockFromForm(DOMElement $element): ?array
    {
        return ($this->searchBlockFromForm)($element);
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed>|null */
    public function nativeGetFormBlock(DOMElement $element, array &$fallbacks): ?array
    {
        return ($this->nativeGetFormBlock)($element, $fallbacks);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array{block: array<string, mixed>, slot: array<string, mixed>}|null
     */
    public function compose(DOMElement $element, array &$fallbacks): ?array
    {
        return ($this->compose)($element, $fallbacks);
    }

    /**
     * @param array<string, mixed>|null $readableFormBlock
     * @param array<string, mixed>|null $bindingBlock
     * @return array<string, mixed>
     */
    public function buildFallbackFinding(DOMElement $element, ?array $readableFormBlock, ?array $bindingBlock = null): array
    {
        return ($this->buildFallbackFinding)($element, $readableFormBlock, $bindingBlock);
    }

    /** @param array<string, mixed>|null $readableFormBlock */
    public function recordForm(DOMElement $element, ?array $readableFormBlock): void
    {
        ($this->recordForm)($element, $readableFormBlock);
    }

    /** @return array<string, mixed>|null */
    public function buildReadableFormBlock(DOMElement $element, bool $allowFormEvents = false, array &$fallbacks = array(), bool $isWholeForm = false): ?array
    {
        return ($this->buildReadableFormBlock)($element, $allowFormEvents, $fallbacks, $isWholeForm);
    }

    public function requiresPreservation(DOMElement $element): bool
    {
        return ($this->requiresPreservation)($element);
    }

    public function isProviderPseudoForm(DOMElement $element): bool
    {
        return ($this->isProviderPseudoForm)($element);
    }
}
