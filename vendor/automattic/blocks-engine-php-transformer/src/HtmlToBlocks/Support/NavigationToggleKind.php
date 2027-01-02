<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

enum NavigationToggleKind: string
{
    case CheckboxLabel = 'checkbox-label';
    case Button = 'button';
    case Disclosure = 'details-summary';
    case Glyph = 'glyph';
    case JumpSelect = 'jump-select';
}
