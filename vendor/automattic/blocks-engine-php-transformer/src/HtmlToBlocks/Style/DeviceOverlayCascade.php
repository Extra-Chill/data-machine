<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use SplObjectStorage;

use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Compares the resting source cascade with each device's: its recorded classes
 * and inline styles, and the stylesheets the capture loads on that device only.
 */
final class DeviceOverlayCascade
{
    private const INHERITED = array(
        'color' => true, 'font-family' => true, 'font-size' => true, 'font-weight' => true,
        'font-style' => true, 'font-stretch' => true, 'font-variant' => true, 'line-height' => true,
        'text-align' => true, 'text-indent' => true, 'text-transform' => true, 'letter-spacing' => true,
        'word-spacing' => true, 'white-space' => true, 'direction' => true, 'visibility' => true,
        'list-style' => true, 'list-style-type' => true, 'list-style-position' => true, 'list-style-image' => true,
    );

    /** @var array<string,CssSelectorMatchCache> */
    private array $devices = array();
    /** @var array<string,float> Each replay is compared with the unmodified DOM at the same width. */
    private array $widths = array();
    /** @var array<string,array<string,mixed>> */
    private array $selectors = array();
    /** @var array<string,string> Lowercase tag name each selector's subject must have, when it names one. */
    private array $subjectTags = array();
    /** @var array<string,mixed> */
    private array $index;
    private string $collection;
    /** @var array<string,true> */
    private array $changingVariables = array();
    /** @var SplObjectStorage<DOMElement,array<string,array{values:array<string,string>,custom:array<string,string>}>> */
    private SplObjectStorage $contexts;
    /** @var SplObjectStorage<DOMElement,array<string,true>> */
    private SplObjectStorage $differences;
    /** @var SplObjectStorage<DOMElement,array<string,string>> */
    private SplObjectStorage $styles;
    private DeviceDocumentCopies $copies;
    /** The document as captured, read by every baseline. */
    private CssSelectorMatchCache $captured;
    /** @var array<string,true> Selectors a replayed class or style can change. */
    private array $swapped = array();
    /** @var SplObjectStorage<DOMElement,true> Elements with a record of their own. */
    private SplObjectStorage $replayed;
    /** @var SplObjectStorage<DOMElement,array<string,array<string,string>>> */
    private SplObjectStorage $declarations;
    /** @var SplObjectStorage<DOMElement,list<array<string,mixed>>> */
    private SplObjectStorage $applicable;
    /** @var SplObjectStorage<DOMElement,array<string,array{0:string,1:array<string,mixed>}>> What each resolved context came from. */
    private SplObjectStorage $sources;
    /** @var array<string,string> The device whose stylesheets each baseline reads. */
    private array $reading = array();

    public function __construct(private readonly SourceCascade $cascade, AuthorStyleAnalysis $author, CssSelectorMatchCache $captured)
    {
        $this->contexts = new SplObjectStorage();
        $this->differences = new SplObjectStorage();
        $this->styles = new SplObjectStorage();
        $this->copies = new DeviceDocumentCopies();
        $this->replayed = new SplObjectStorage();
        $this->declarations = new SplObjectStorage();
        $this->applicable = new SplObjectStorage();
        $this->sources = new SplObjectStorage();
        $classes = new SplObjectStorage();
        $body = $author->sourceBody();
        $elements = $body->getElementsByTagName('*');
        foreach ($elements as $element) $this->record($element, $classes);
        for ($element = $body; $element instanceof DOMElement; $element = $element->parentNode) $this->record($element, $classes);
        if (array() === $this->devices) return;
        // A record lists only the devices that differ from the captured one.
        $this->devices['desktop'] ??= new CssSelectorMatchCache();

        $this->captured = $captured;
        foreach ($this->devices as $device => $cache) {
            $replaces = false;
            foreach ($classes as $element) {
                $record = $classes[$element];
                if (!isset($record[$device])) continue;
                $recorded = array_merge(...array_map(SourceDom::tokens(...), array_values($record)));
                $kept = array_diff(SourceDom::classNames($element), $recorded);
                $replayed = array_merge($kept, SourceDom::tokens($record[$device]));
                $cache->assumeAttribute($element, 'class', implode(' ', $replayed));
                $replaces = $replaces || array() !== array_diff($replayed, SourceDom::classNames($element)) || array() !== array_diff(SourceDom::classNames($element), $replayed);
            }
            foreach ($this->styles as $element) {
                if (!isset($this->styles[$element][$device])) continue;
                $cache->assumeAttribute($element, 'style', $this->styles[$element][$device]);
                $replaces = $replaces || SourceDeclarations::parse($this->styles[$element][$device]) !== SourceDeclarations::inline($element);
            }
            // A device the document was captured on needs no replay of its own.
            if (!$replaces) $this->devices[$device] = $captured;
        }
        $baselines = array();
        foreach ($this->devices as $device => $_) {
            $width = match ($device) {
                'mobile' => StyleResolver::MOBILE_REFERENCE_WIDTH,
                'tablet' => 768.0,
                default => StyleResolver::DESKTOP_REFERENCE_WIDTH,
            };
            // The resting document at this width: with the default device's
            // stylesheets, and with the ones a copy only this device shows reads.
            $this->widths[$device] = $width;
            foreach (array('desktop', $device) as $sheets) {
                $baselines[$baseline = self::baseline($sheets, $width)] = $captured;
                $this->widths[$baseline] = $width;
                $this->reading[$baseline] = $sheets;
            }
        }
        $this->devices = $baselines + $this->devices;
        $rules = array();
        $tokens = array();
        foreach ($classes as $element) $tokens += array_fill_keys(AuthorStyleAnalysis::swappedClasses($element) ?? array(), true);
        foreach ($author->overlayStyleRules() as $rule) {
            $selectors = array();
            $swapped = false;
            foreach ($rule['selectors'] as $selector) {
                $text = $selector['selector'];
                if (!$selector['parsed']['supported'] || StyleResolver::selectorCarriesPseudoState($text)) continue;
                $selectors[] = $text;
                $this->selectors[$text] = $selector['parsed'];
                $type = $selector['parsed']['compounds'][array_key_last($selector['parsed']['compounds'])]['type'] ?? null;
                if (null !== $type) $this->subjectTags[$text] = strtolower($type);
                if (!isset($this->swapped[$text]) && self::readsReplay($text, $tokens)) $this->swapped[$text] = true;
                $swapped = $swapped || isset($this->swapped[$text]);
            }
            if (array() !== $selectors) $rules[] = array(
                'position' => count($rules),
                'selectors' => $selectors,
                'declarations' => $rule['declarations'],
                'conditions' => $rule['conditions'] ?? array(),
                'layer' => $rule['layer'] ?? null,
                'swapped' => $swapped,
                'devices' => $rule['capture_devices'] ?? $rule['rule']['capture_devices'] ?? array(),
            );
        }
        $this->collection = CssSelectorMatchCache::uniqueCandidateCollection('device-overlay');
        $this->index = CssSubjectIndex::buildForSelectorLists($rules, fn(array $rule): array => array_map(fn(string $selector): array => $this->selectors[$selector], $rule['selectors']), attributeValues: true);
    }

    /** @param array<array-key,true> $tokens */
    private static function readsReplay(string $selector, array $tokens): bool
    {
        // An escaped name may spell a class another way, so it counts as one.
        if (str_contains($selector, '\\') || 1 === preg_match('/\[\s*(?:class|style)\b/i', $selector)) return true;
        preg_match_all('/\.([\w\-\x80-\xff]+)/', $selector, $names);
        foreach ($names[1] as $name) if (isset($tokens[$name])) return true;
        return false;
    }

    private static function baseline(string $sheets, float $width): string
    {
        return ':' . $sheets . ':' . $width;
    }

    /** @param SplObjectStorage<DOMElement,array<string,string>> $classes */
    private function record(DOMElement $element, SplObjectStorage $classes): void
    {
        foreach (array(CaptureEvidence::DEVICE_CLASS, CaptureEvidence::DEVICE_INLINE) as $attribute) {
            if (!$element->hasAttribute($attribute)) continue;
            $record = json_decode($element->getAttribute($attribute), true);
            if (!is_array($record)) continue;
            $this->replayed[$element] = true;
            $record = array_filter($record, 'is_string');
            if (CaptureEvidence::DEVICE_CLASS === $attribute) $classes[$element] = $record;
            else $this->styles[$element] = $record;
            foreach (array_keys($record) as $device) {
                if (is_string($device) && 1 === preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $device)) {
                    $this->devices[$device] ??= new CssSelectorMatchCache();
                }
            }
        }
    }

    /** @return array<string,true> */
    public function differing(DOMElement $element): array
    {
        if (array() === $this->devices) return array();
        $this->resolve($element);
        return $this->differences[$element];
    }

    /** Whether one device alone shows the element, and no rule there styles a border. */
    public function soleDeviceStylesNoBorder(DOMElement $element): bool
    {
        if (array() === $this->devices) return false;
        $showing = $this->showing($element);
        return 1 === count($showing) && $this->stylesNoBorder($element, $showing[0]);
    }

    /** Whether no rule styles a border of the element on a device. */
    public function stylesNoBorder(DOMElement $element, string $device): bool
    {
        if (!isset($this->devices[$device])) return false;
        foreach ($this->context($element, $device)['values'] as $property => $value) {
            if (1 === preg_match('/^border(?:-(?:top|right|bottom|left|inline|block)(?:-(?:start|end))?)?(?:-style)?$/D', $property)
                && !in_array(strtolower($value), array('none', 'hidden', '0'), true)) return false;
        }
        return true;
    }

    /** @return list<string> The captured devices that show the element. */
    private function showing(DOMElement $element): array
    {
        return $this->copies->showing($element, array_values(array_filter(array_keys($this->devices), static fn(string $device): bool => !str_starts_with($device, ':'))));
    }

    /** @return list<string> Custom properties whose computed values differed during analysis. */
    public function changingVariables(): array
    {
        return array_keys($this->changingVariables);
    }

    private function resolve(DOMElement $element): void
    {
        if (isset($this->differences[$element])) return;
        $differences = array();
        $showing = $this->showing($element);
        foreach ($showing as $device) {
            // An element one device alone shows has one value, whatever the
            // others load, but its shared ancestors rest in another's classes.
            $resting = self::baseline(1 < count($showing) ? 'desktop' : $device, $this->widths[$device]);
            if ($this->restsAsCaptured($device, $resting)) continue;
            $base = $this->context($element, $resting);
            $replayed = $this->context($element, $device);
            if ($base === $replayed) continue;
            foreach (array('values', 'custom') as $kind) {
                $changed = array_fill_keys(array_keys(array_diff_assoc($base[$kind], $replayed[$kind]) + array_diff_assoc($replayed[$kind], $base[$kind])), true);
                unset($changed['@root-size']);
                if (isset($changed['color']) && !$this->copies->paintsText($element, $device)) unset($changed['color']);
                $differences += $changed;
                if ('custom' === $kind) $this->changingVariables += $changed;
            }
        }
        $this->differences[$element] = $differences;
    }

    /** Whether a device's replay leaves the resting document as it is. */
    private function restsAsCaptured(string $device, string $baseline): bool
    {
        return $this->devices[$device] === $this->devices[$baseline] && ($this->reading[$device] ?? $device) === $this->reading[$baseline];
    }

    /**
     * An element's resolved values on a device or in a baseline, each resolved
     * at most once and only when a comparison or a child asks for it.
     *
     * @return array{values:array<string,string>,custom:array<string,string>}
     */
    private function context(DOMElement $element, string $view): array
    {
        $known = $this->contexts[$element] ?? array();
        if (isset($known[$view])) return $known[$view];
        $parent = $element->parentNode;
        $inherited = $parent instanceof DOMElement ? $this->context($parent, $view) : array('values' => array(), 'custom' => array());
        [$key, $own] = $this->own($element, $view);
        // Views that apply the same rules to the same inherited values agree.
        foreach ($this->sources[$element] ?? array() as $other => [$otherKey, $otherInherited]) {
            if ($otherKey === $key && $otherInherited === $inherited) $known[$view] = $known[$other];
        }
        $known[$view] ??= self::computed($own, $inherited, !$parent instanceof DOMElement);
        $this->contexts[$element] = $known;
        $this->sources[$element] = array($view => array($key, $inherited)) + ($this->sources[$element] ?? array());
        return $known[$view];
    }

    /**
     * The rules that match the captured element, and those a replay around it
     * can change. Views then only weigh these, not every candidate again.
     *
     * @return list<array<string,mixed>>
     */
    private function applicable(DOMElement $element): array
    {
        if (isset($this->applicable[$element])) return $this->applicable[$element];
        $rules = array();
        $tag = strtolower($element->tagName);
        foreach ($this->captured->styleRuleCandidates($element, $this->collection, $this->index) as $rule) {
            if (!$rule['swapped']) {
                // A reset lists every tag name there is; only the element's own can match.
                $matched = array();
                foreach ($rule['selectors'] as $selector) {
                    if ($tag === ($this->subjectTags[$selector] ?? $tag) && $this->captured->matches($element, $selector, $this->selectors[$selector])['matches']) $matched[] = $selector;
                }
                if (array() === $matched) continue;
                // Keep the shared rule record unless this element needs a
                // narrower selector list (and thus a different specificity).
                if (count($matched) !== count($rule['selectors'])) $rule['selectors'] = $matched;
            }
            $rules[] = $rule;
        }
        return $this->applicable[$element] = $rules;
    }

    /**
     * The element's own declarations in a view, and a key naming what they
     * depend on: most elements have the same ones in every view.
     *
     * @return array{0:string,1:array<string,string>}
     */
    private function own(DOMElement $element, string $view): array
    {
        $cache = $this->devices[$view];
        $replayed = isset($this->replayed[$element]) && $cache !== $this->captured;
        $candidates = $replayed
            ? $cache->styleRuleCandidates($element, $this->collection, $this->index)
            : $this->applicable($element);
        $reading = $this->reading[$view] ?? $view;
        $width = $this->widths[$view];
        $rules = array();
        $applied = '';
        $conditional = false;
        foreach ($candidates as $rule) {
            if (array() !== $rule['devices'] && !in_array($reading, $rule['devices'], true)) continue;
            // applicable() already matched the rules no replay can change.
            if ($replayed || $rule['swapped']) {
                $matched = array();
                foreach ($rule['selectors'] as $selector) {
                    $matches = $replayed || isset($this->swapped[$selector]) ? $cache : $this->captured;
                    if ($matches->matches($element, $selector, $this->selectors[$selector])['matches']) $matched[] = $selector;
                }
                if (array() === $matched) continue;
                if (count($matched) !== count($rule['selectors'])) {
                    $rule['selectors'] = $matched;
                    $applied .= "\0" . implode("\0", $matched);
                }
            }
            $conditional = $conditional || array() !== $rule['conditions'];
            $applied .= "\0" . $rule['position'];
            $rules[] = $rule;
        }
        $style = $cache->attribute($element, 'style') ?? '';
        $key = $applied . '|' . ($conditional ? $width : '') . '|' . $style;
        $known = $this->declarations[$element] ?? array();
        if (!isset($known[$key])) {
            // Hold media conditions constant: this comparison isolates the
            // overlay, not responsive styles already owned by media queries.
            $known[$key] = $this->cascade->declarationsAtViewport($element, null, $rules, static fn(string $selector): bool => true, $width, inlineOverride: SourceDeclarations::parse($style));
            $this->declarations[$element] = $known;
        }
        return array($key, $known[$key]);
    }

    /**
     * @param array<string,string> $own
     * @param array{values:array<string,string>,custom:array<string,string>} $parent
     * @return array{values:array<string,string>,custom:array<string,string>}
     */
    private static function computed(array $own, array $parent, bool $root): array
    {
        $local = array_filter($own, static fn(string $name): bool => str_starts_with($name, '--'), ARRAY_FILTER_USE_KEY);
        $custom = $parent['custom'];
        $lookup = static function (string $name) use ($local, $parent): ?string {
            $value = isset($local[$name]) ? CssValueInspector::withoutImportant($local[$name]) : 'inherit';
            return match ($value) {
                'initial' => null,
                'inherit', 'unset' => $parent['custom'][$name] ?? null,
                default => $value,
            };
        };
        // Custom properties substitute where defined, before inheritance.
        foreach (array_keys($local) as $name) {
            $value = $lookup($name);
            $resolved = null === $value || !str_contains($value, 'var(') ? $value : CssVariableExpander::expand('var(' . $name . ')', $lookup);
            if (null === $resolved) unset($custom[$name]);
            else $custom[$name] = $resolved;
        }
        $values = array_intersect_key($parent['values'], self::INHERITED);
        foreach (array_diff_key($own, $local) as $name => $value) {
            $value = CssValueInspector::withoutImportant($value);
            $resolved = !str_contains($value, 'var(') ? $value : CssVariableExpander::expand($value, static fn(string $key): ?string => $custom[$key] ?? null);
            $entries = 'font' === $name ? CssFontShorthand::expand($resolved ?? '') + array_fill_keys(array('font-size', 'font-family', 'font-weight', 'font-style', 'line-height'), $resolved ?? 'unset') : array($name => $resolved ?? 'unset');
            foreach ($entries as $property => $entry) {
                if ('inherit' === $entry || ('unset' === $entry && isset(self::INHERITED[$property])) || ('color' === $property && 'currentcolor' === strtolower($entry))) {
                    $entry = $parent['values'][$property] ?? 'initial';
                }
                if (in_array($entry, array('initial', 'unset'), true)) unset($values[$property]);
                else $values[$property] = $entry;
            }
        }
        // Resolve relative text sizes using the parent's *computed* size, not
        // its authored em/% expression (which would scale again at each child).
        $parentSize = CssLength::toPx($parent['values']['font-size'] ?? '16px') ?? 16.0;
        $rootSize = CssLength::toPx($parent['values']['@root-size'] ?? '16px') ?? 16.0;
        $size = strtolower($values['font-size'] ?? 'medium');
        $pixels = CssLength::FONT_SIZE_KEYWORDS[$size] ?? CssLength::toPx($size, $rootSize, $parentSize);
        if (null === $pixels && preg_match('/^([\d.]+)%$/D', $size, $match)) $pixels = (float) $match[1] * $parentSize / 100;
        if (null !== $pixels) $values['font-size'] = CssLength::format($pixels);
        $fontSize = $pixels ?? $parentSize;
        foreach ($values as $property => $value) {
            if ('font-size' === $property || !preg_match('/\d(?:rem|em)\b/i', $value)) continue;
            $length = CssLength::toPx($value, $rootSize, $fontSize);
            if (null !== $length) $values[$property] = CssLength::format($length);
        }
        $values['@root-size'] = $root ? ($values['font-size'] ?? '16px') : ($parent['values']['@root-size'] ?? '16px');
        return array('values' => $values, 'custom' => $custom);
    }
}
