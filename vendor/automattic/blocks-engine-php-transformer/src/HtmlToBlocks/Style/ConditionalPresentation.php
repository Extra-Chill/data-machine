<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/** Conditional source presentation consumed by element converters. */
interface ConditionalPresentation
{
    /** Everything the source stylesheet declares for one property, conditions included. */
    public function declaredPresentation(DOMElement $element, string $property): DeclaredPresentation;

    /**
     * Cascade winners among the authored declarations, per condition stack.
     *
     * @param list<string> $properties
     * @return array<string, array<string, string>> Empty key is the base rule.
     */
    public function authoredControlPresentation(DOMElement $element, array $properties): array;

    /**
     * The property's conditional values a rule restating the element has to state.
     *
     * @param list<string> $carried Properties the restating rule carries.
     * @param callable|null $excludeSelector
     * @return array<string, string> Condition stack => value.
     */
    public function restatableConditionalValues(DOMElement $element, string $property, array $carried, ?callable $excludeSelector = null): array;

    /** Recognition only: whether the resolved author value matches at every viewport. */
    public function hasPropertyValueAtEveryViewport(DOMElement $element, string $property, string $value): bool;

    /** Whether the element's own resolved author cascade is `display:none` at every viewport. */
    public function isDisplayNoneAtEveryViewport(DOMElement $element): bool;

    /** The same, also reading a `display` the source states through a custom property. */
    public function computesDisplayNoneAtEveryViewport(DOMElement $element): bool;

    /**
     * Every value the author states for these properties (null: all) on the resting element, at any viewport.
     *
     * @param array<int, string>|null $properties
     * @return array<string, list<string>>
     */
    public function authorDeclaredValuesAtAnyViewport(DOMElement $element, ?array $properties): array;
}
