<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMElement;

/**
 * The text styles of its paragraph a list item states itself.
 *
 * A rule of the item (`.list li{line-height:inherit}`) that beats the class of
 * the paragraph would reach the text once the item holds it. Pages and shared
 * parts are projected apart, and only one of them knows the item, so no
 * exception in the stylesheets can be relied on. The item's own setting beats
 * the rule in every one of them, in the editor and on every captured device.
 */
final class ListItemTextStyles
{
    /** The typography setting of a list item by CSS property. */
    private const SETTINGS = array('font-size' => 'fontSize', 'font-style' => 'fontStyle', 'font-weight' => 'fontWeight', 'letter-spacing' => 'letterSpacing', 'line-height' => 'lineHeight', 'text-transform' => 'textTransform');

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /**
     * @param list<string> $properties What rules of the item set over the paragraph's own.
     * @return array<string, string>|null The values by property; null when one is not a single value on every device, at every width and in every state.
     */
    public function settings(DOMElement $item, DOMElement $paragraph, array $properties): ?array
    {
        $values = array();
        $evidence = $this->session->boxTreeWrapperEvidence();
        $fontSizes = $evidence->usedValues($paragraph, 'font-size') ?? array();
        $devices = json_decode($paragraph->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        $devices = array_map(static fn (mixed $style): array => is_string($style) ? SourceDeclarations::parse($style) : array(), is_array($devices) ? $devices : array());
        foreach ($properties as $property) {
            if (! isset(self::SETTINGS[$property])) return null;
            // An important rule beats the item's own setting too.
            $rules = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($item, array($property, 'font'));
            if (array() !== preg_grep('/!\s*important/i', array_merge(...array_values($rules)))) return null;
            foreach (array($property, 'font') as $family) if ($this->styleResolver->hasStateStyleFamily($paragraph, $family)) return null;
            foreach ($devices as $style) if (isset($style[$property]) || isset($style['font'])) return null;
            $value = $this->styleResolver->classRecipeTypography($paragraph, $property);
            $used = $evidence->usedValues($paragraph, $property) ?? array();
            if ('' === $value || array() === $used) return null;
            foreach ($used as $viewport => $drawn) if (! self::draws($property, $value, (string) $drawn, (string) ($fontSizes[$viewport] ?? ''))) return null;
            $values[$property] = $value;
        }
        return $values;
    }

    /**
     * The block attributes with the values as settings. A device with an
     * inline style of its own replaces the one the settings are saved in, so
     * its record states them too.
     *
     * @param array<string, mixed> $attrs
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    public static function stated(array $attrs, array $values): array
    {
        foreach ($values as $property => $value) {
            $attrs['style']['typography'][self::SETTINGS[$property]] = $value;
            $record = $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::DEVICE_INLINE] ?? null;
            if (is_string($record)) $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][CaptureEvidence::DEVICE_INLINE] = SourceDeclarations::addedOnDevices($record, $property . ':' . $value);
        }
        return $attrs;
    }

    /** Whether the value is what was captured: the same text, or the same length. */
    private static function draws(string $property, string $value, string $used, string $fontSize): bool
    {
        if (CssValueInspector::comparable($value) === CssValueInspector::comparable($used)) return true;
        $font = CssLength::toPx($fontSize);
        $length = 'line-height' === $property && is_numeric($value) ? (null === $font ? null : (float) $value * $font) : CssLength::toPx($value, 16.0, $font);
        $drawn = CssLength::toPx($used);
        return null !== $length && null !== $drawn && abs($length - $drawn) <= 0.5;
    }
}
