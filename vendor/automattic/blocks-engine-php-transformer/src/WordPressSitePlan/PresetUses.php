<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * The colour and font-size presets that blocks or theme-wide styles would
 * read, found before binding.
 *
 * A block uses a preset through its own style (text, background, border and
 * link colour, font size), or through the value its author classes render
 * where binding hands that value to the block. A value that reads a root
 * custom property uses the preset of the value it resolves to. A tint or near
 * shade also uses the palette colour it follows. Paint that only reaches the
 * page through stylesheets is no use, nor is an inline colour in rich text:
 * conversion restates there what stylesheets paint on the element.
 *
 * A form's provider builds its field and choice blocks after this plan, from the
 * form data, and saves each caption's colour on them. No markup here holds those
 * blocks, so their colours are read from that data (formCaptionColors()).
 *
 * Font sizes are counted: each block that reads one is a place the owner
 * would otherwise have to edit by hand. Colours are only marked as used, since
 * the area they cover says more about a palette than the number of blocks.
 * The size of a text block with no visible character is no use either: it only
 * sets the height of an empty line.
 *
 * @internal
 */
final class PresetUses
{
    /** @var array<string,true> */
    private array $colors = array();
    /** @var array<string,int> */
    private array $fontSizes = array();

    /** @param array<string,mixed> $tokens Root custom properties every document that declares them agrees on. */
    private function __construct(private readonly DesignSystem $system, private readonly array $tokens)
    {
    }

    /**
     * @param list<string> $markups
     * @param array<string,array<string,mixed>> $usageBySource
     * @param list<string> $formColors Colours a form provider saves on the blocks it builds.
     * @return array{colors:array<string,true>,font_sizes:array<string,int>} Used preset slugs, as keys; font sizes with their number of uses.
     */
    public static function of(DesignSystem $system, array $markups, array $usageBySource, array $formColors = array()): array
    {
        $tokens = array();
        foreach ($usageBySource as $usage) {
            foreach (ArrayField::array($usage, 'root_design_tokens') as $name => $value) $tokens[$name] = ($tokens[$name] ?? $value) === $value ? $value : false;
        }
        $uses = new self($system, $tokens);
        foreach (array($system->root, $system->elements, array($system->buttonVariation)) as $styles) $uses->addThemeStyles($styles);
        foreach ($formColors as $color) $uses->addColor($color);
        $classStyles = PresetCascade::mergeClassStyles($usageBySource);
        foreach ($markups as $markup) {
            if (!preg_match_all('/<!-- wp:([a-z0-9\/-]+) (\{.*?\}) \/?-->/s', $markup, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
            foreach ($blocks as [[$opening, $offset], [$name], [$json]]) {
                $attributes = json_decode($json, true);
                if (!is_array($attributes)) continue;
                $name = (string) preg_replace('/^core\//', '', $name);
                $blank = in_array($name, array('paragraph', 'heading'), true) && self::isBlank($markup, $offset + strlen($opening));
                $uses->addBlock($name, $attributes, $classStyles, $blank);
            }
        }
        return array('colors' => $uses->colors, 'font_sizes' => $uses->fontSizes);
    }

    /**
     * The colours of the captions of every form's fields and choices, from the
     * presentation each form hands its provider.
     *
     * @param array<int,mixed> $declarations Runtime declarations.
     * @param array<int,mixed> $entityRecords Entities of the collections too large to stay inline.
     * @return list<string>
     */
    public static function formCaptionColors(array $declarations, array $entityRecords): array
    {
        $colors = array();
        foreach ($declarations as $declaration) {
            if (!is_array($declaration) || 'entity_collection' !== ($declaration['kind'] ?? null) || 'forms' !== ($declaration['type'] ?? null)) continue;
            $payload = ArrayField::array($declaration, 'payload');
            $forms = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null) ? RuntimeEntityManifest::resolve($payload, $entityRecords) : ArrayField::array($payload, 'entities');
            foreach ($forms as $form) {
                foreach ($form['presentation_graph']['controls'] ?? array() as $control) {
                    $color = $control['label']['styles']['color'] ?? null;
                    if (is_string($color)) $colors[$color] = true;
                }
            }
        }
        return array_map(strval(...), array_keys($colors));
    }

    /** Whether a text block, from the end of its opening comment, shows no character. */
    private static function isBlank(string $markup, int $start): bool
    {
        $end = strpos($markup, '<!-- /wp:', $start);
        if (false === $end) return false;
        $text = html_entity_decode(strip_tags(substr($markup, $start, $end - $start)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return 1 === preg_match('/^[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]*$/u', $text);
    }

    /** @param array<array-key,mixed> $styles Root or element styles, by field or by element and field. */
    private function addThemeStyles(array $styles): void
    {
        foreach ($styles as $field => $value) {
            if (is_array($value)) $this->addThemeStyles($value);
            elseif ('font_size' === $field) $this->addFontSize($value);
            elseif (1 === preg_match('/(?:^|_)(?:color|background)$/', (string) $field)) $this->addColor($value);
        }
    }

    /**
     * @param array<string,mixed> $attributes
     * @param array<string,array<string,string>> $classStyles
     */
    private function addBlock(string $name, array $attributes, array $classStyles, bool $blank): void
    {
        $style = ArrayField::array($attributes, 'style');
        $rendered = $classStyles[PresetCascade::authoredClassKey(ArrayField::string($attributes, 'className'))] ?? array();
        $supports = PresetBlockBinding::CLASS_SUPPORTS[$name] ?? array();
        $own = static fn(mixed $literal, string $support, string $property): mixed => $literal ?? (in_array($support, $supports, true) ? $rendered[$property] ?? null : null);

        $this->addColor($own($style['color']['text'] ?? null, 'text', 'color'));
        $this->addColor($own($style['color']['background'] ?? null, 'background', 'background-color'));
        $this->addColor($attributes['customOverlayTextColor'] ?? null);
        $this->addColor($attributes['customOverlayBackgroundColor'] ?? null);
        $this->addColor($attributes['customIconColor'] ?? null);
        $this->addColor($attributes['customIconBackgroundColor'] ?? null);
        $this->addColor($style['elements']['link']['color']['text'] ?? null);
        $this->addColor($style['border']['color'] ?? null);
        foreach (array('top', 'right', 'bottom', 'left') as $side) $this->addColor($style['border'][$side]['color'] ?? null);
        if (!$blank) $this->addFontSize($own($style['typography']['fontSize'] ?? null, 'fontSize', 'font-size'));
    }

    private function addColor(mixed $value): void
    {
        $value = $this->resolve($value);
        $slug = $this->system->blockColorSlug($value) ?? $this->system->colorSlug($value) ?? $this->system->blockNearShadeSlug($value);
        if (null === $slug) return;
        $this->colors[$slug] = true;
        $base = DesignSystem::derivationBase((string) $this->system->color($slug));
        if ('' !== $base) $this->colors[$base] = true;
    }

    private function addFontSize(mixed $value): void
    {
        $value = $this->resolve($value);
        $slug = $this->system->fontSizeSlug($value);
        foreach ($this->system->fontSizes as $size) if ($size['size'] === $value) $slug = $size['slug'];
        if (null !== $slug) $this->fontSizes[$slug] = ($this->fontSizes[$slug] ?? 0) + 1;
    }

    private function resolve(mixed $value): string
    {
        return is_string($value) ? PresetValues::withoutImportant(RootStyleOwnership::resolve($value, $this->tokens)) : '';
    }
}
