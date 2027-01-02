<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

/** Per-transform geometry proof and generated carrier state. */
final class LayoutGeometryState
{
    /** @var array<int, array<string, mixed>> */
    private array $proofProvenance = array();

    /** @var array<string, string> */
    private array $rules = array();

    /** @var array<string, string> */
    private array $carrierSignatures = array();

    /** @var array<string, true> Carrier classes that make a core/image figure boxless. */
    private array $boxlessImageFigureCarriers = array();

    private readonly GeometryCarrierClassAllocator $carrierClassAllocator;

    /** @param array<int, array<string, mixed>> $proofReductions */
    public function __construct(private readonly array $proofReductions = array())
    {
        $this->carrierClassAllocator = new GeometryCarrierClassAllocator();
    }

    /** @return array<int, array<string, mixed>> */
    public function proofReductions(): array
    {
        return $this->proofReductions;
    }

    /** @param array<string, mixed> $proof */
    public function recordProof(array $proof): void
    {
        $this->proofProvenance[] = $proof;
    }

    /** @return array<int, array<string, mixed>> */
    public function proofProvenance(): array
    {
        return $this->proofProvenance;
    }

    public function allocateCarrier(string $signature): string
    {
        $className = $this->carrierClassAllocator->allocate($signature);
        $this->carrierSignatures[$className] = $signature;
        return $className;
    }

    /**
     * The properties a carrier's registered rule declares, at any width.
     *
     * @return array<string, true>
     */
    public function carriedProperties(string $className): array
    {
        preg_match_all('/[{;]\s*(-?[a-z][a-z0-9-]*)\s*:/i', $this->rules[$className] ?? '', $matches);
        return array_fill_keys(array_map('strtolower', $matches[1]), true);
    }

    public function registerRule(string $className, string $rule): void
    {
        $this->rules[$className] = $rule;
    }

    /**
     * Record a carrier whose rule removes a core/image figure's box
     * (`display:contents`). Gutenberg selects that figure, its block root, by
     * focusing it, and a boxless element cannot take focus: a click on the
     * image then selects the enclosing group, with no Replace control.
     */
    public function markBoxlessImageFigureCarrier(string $className): void
    {
        $this->boxlessImageFigureCarriers[$className] = true;
    }

    /** @return list<string> The boxless image figure carriers the markup uses. */
    public function boxlessImageFigureCarriersFor(string $serializedBlocks): array
    {
        if (array() === $this->boxlessImageFigureCarriers) {
            return array();
        }
        $tokens = array_fill_keys(preg_split('/[^a-zA-Z0-9_-]+/', $serializedBlocks, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
        return array_values(array_filter(array_keys($this->boxlessImageFigureCarriers), static fn(string $class): bool => isset($tokens[$class])));
    }

    public function appendRule(string $className, string $rule): void
    {
        $this->rules[$className] = implode("\n", array_filter(array(
            $this->rules[$className] ?? '',
            $rule,
        )));
    }

    /**
     * Remove fixed-height declarations only from the inline geometry carrier
     * emitted from the source element whose child topology changed. Geometry
     * signatures begin with that source path, unlike viewport and SVG carriers.
     */
    public function removeTopologyUnsafeFixedHeightRules(string $sourcePath): void
    {
        foreach ($this->carrierSignatures as $className => $signature) {
            if (! str_starts_with($signature, $sourcePath . "\n")) {
                continue;
            }
            $this->removeFixedHeightRule($className);
        }
    }

    private function removeFixedHeightRule(string $className): void
    {
        if (! isset($this->rules[$className])) {
            return;
        }
        $this->rules[$className] = preg_replace(
            '/([;{])\s*height\s*:\s*[1-9][0-9]*(?:\.\d+)?px\s*!important\s*;?/',
            '$1',
            $this->rules[$className]
        ) ?? $this->rules[$className];
    }

    /**
     * Publish declaration addresses only after all element-scoped mutations.
     * Keep rule order, conditions, pseudos and selector specificity in the
     * signature; equal base declarations alone do not make equal carriers.
     *
     * @return array<string, string>
     */
    public function canonicalizeCarriers(): array
    {
        $replacements = array();
        foreach ($this->rules as $className => $rule) {
            if (! preg_match('/^be-inline-geometry-[a-f0-9]{16}$/', $className)) {
                continue;
            }
            $normalized = str_replace($className, '__geometry__', $rule);
            $replacements[$className] = 'be-inline-geometry-' . substr(hash('sha256', $normalized), 0, 16);
        }
        $rules = array();
        foreach ($this->rules as $className => $rule) {
            $rules[$replacements[$className] ?? $className] = strtr($rule, $replacements);
        }
        $this->rules = $rules;
        $boxless = array();
        foreach ($this->boxlessImageFigureCarriers as $className => $marked) {
            $boxless[$replacements[$className] ?? $className] = $marked;
        }
        $this->boxlessImageFigureCarriers = $boxless;
        return $replacements;
    }

    public function cssForSerializedBlocks(string $serializedBlocks): string
    {
        // Same token boundaries as the per-rule regex, scanned only once. Markup
        // held in a block attribute escapes its quotes, as in a link label.
        $tokens = array_fill_keys(preg_split('/(?:\\\\u[0-9a-f]{4}|[^a-zA-Z0-9_-])+/', $serializedBlocks, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
        $usedRules = array();
        foreach ($this->rules as $className => $rule) {
            if (isset($tokens[$className])) {
                $usedRules[] = $rule;
            }
        }

        return implode("\n", $usedRules);
    }
}
