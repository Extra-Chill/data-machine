<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Contract;

/**
 * Attribute names that capture evidence may replay, with string or null values.
 *
 * @internal
 */
final class CapturedPresentationAttributes
{
    private const PRESENTATION = 'class|style|hidden|aria-[a-z0-9-]+|data-(?!wp-|blocks-engine-)[a-z0-9_.:-]+';
    public const PATTERN = '^(?:' . self::PRESENTATION . ')$';

    // Choice transitions may also change native selection and keyboard focus state.
    public const CHOICE_PATTERN = '^(?:' . self::PRESENTATION . '|disabled|checked|selected|tabindex)$';

    /** @phpstan-assert-if-true =string|null $value */
    public static function allowsChoice(string $name, mixed $value): bool
    {
        return (null === $value || is_string($value)) && 1 === preg_match('/' . self::CHOICE_PATTERN . '/D', $name);
    }
}
