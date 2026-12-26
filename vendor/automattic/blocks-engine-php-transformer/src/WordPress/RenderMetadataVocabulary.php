<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/** @internal Shared allow-lists for block conversion and generated theme rendering. */
final class RenderMetadataVocabulary
{
    public const GROUP_TAGS = array('div', 'header', 'footer', 'main', 'section', 'article', 'aside', 'nav', 'fieldset', 'form');

    /** Text-entry types whose only editable content is a single line of text. */
    public const NATIVE_TEXT_INPUT_TYPES = array('text', 'email', 'search', 'tel', 'url', 'password', 'number');

    /** Paragraph metadata naming the control id a core paragraph labels: the theme publishes it as `<label for>`. */
    public const LABEL_FOR = 'blocksEngineLabelFor';

    /** Button metadata holding a copy control's payload, feedback and authored name: the theme publishes the copy contract on the button. */
    public const COPY_TO_CLIPBOARD = 'blocksEngineCopyToClipboard';
}
