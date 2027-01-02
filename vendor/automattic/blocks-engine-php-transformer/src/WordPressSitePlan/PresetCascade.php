<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\ClassAttributeSelectorProjection;
use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\ResponsiveCorrespondence;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/** Indexes source cascade evidence and checks whether binding would change it. @internal */
final class PresetCascade
{
    /**
     * A type selector at the start of a compound: any CSS identifier, so the
     * hack selectors `_:future` and `_::-webkit-full-page-media` name an
     * element `_` (which no block is) rather than matching every element.
     */
    public const TYPE_SELECTOR = '/^((?:-?[a-z_]|--)[\w-]*)/i';

    /** Properties the source records per class list (see DesignUsageCollector). */
    private const CLASS_STYLE_PROPERTIES = array('color', 'background-color', 'font-size', 'font-family', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');

    /** Classes WordPress or the engine add to a block; they do not identify the author's class list. */
    private const GENERATED_CLASS = '/^(?:' . CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX . '|' . ResponsiveCorrespondence::TOKEN_CLASS_PREFIX . '|wp-|has-|is-layout-|is-content-justification-|is-nowrap$|is-vertical$|blocks-engine-|align(?:wide|full|left|right|center)$)/';

    /** Element-token marker: the element's start-tag attributes are listed as `attr:` tokens. */
    private const KNOWN_ATTRIBUTES = 'attrs:known';
    /** The attribute that names a RichText carrier which is no `<mark>` (see RichTextMarkerSelector). */
    private const CARRIER_ATTRIBUTE = 'data-blocks-engine-richtext-marker';
    private const STATE_PSEUDO = '/:(?:hover|focus-visible|focus-within|focus|active)\b|(?<!:not\(|\\\\):disabled\b/i';

    /** @var array<string,list<array{tokens:list<string>,negated:list<string>,attributes:list<array{0:string,1:string|null}>,outranks_preset_class:bool,values:list<string>}>> `!important` rules per property family, with the values they declare. */
    private array $importantRules = array();
    /** @var array<string,list<array{id:int,parsed:string|null,negated:array<string,int>,presence_only:bool,side:string|null}>> Style-text readers by property family. */
    private array $styleTextRules = array();
    /** @var array<string,array<string,list<int>>> Per-family buckets for decidable readers. */
    private array $styleReaderBuckets = array();
    /** @var array<string,array<string,list<int>>> Per-family buckets for undecidable readers. */
    private array $styleFallbackBuckets = array();
    /** @var array<string,array<string,list<int>>> Fallback buckets for otherwise decidable readers, used without a usable start tag. */
    private array $styleReaderFallbackBuckets = array();
    private int $nextStyleReader = 0;
    private const STYLE_MEMO_ENTRIES = 2048;
    private const STYLE_MEMO_KEY_BYTES = 512;
    /** @var array<string,bool|null> Bounded, run-local results, oldest first. */
    private array $styleReaderMemo = array();
    /** @var array<string,array<string,list<array{0:string,1:string}>>> Per button family (`border-radius`, `padding`, `color`), the declarations of rules naming each control marker. */
    private array $controlBoxRules = array();
    /** @var array<string,list<array{tokens:list<string>,negated:list<string>,attributes:list<array{0:string,1:string|null}>,values:list<string>,compound?:array<string,mixed>}>> Subjects of interaction-state rules, per family, with the values they declare. */
    private array $stateTokens = array();
    /** @var array<string,array<string,string>> Authored class list => property => the one observation every element agreed on, or `!`. */
    public readonly array $classStyles;
    /** @var array<string,array<string,string>> Document source path => authored class list => the one text colour its elements agree on there, where documents disagree. */
    private array $documentClassColors = array();
    private ?string $source = null;

    /** @var array<string,array<string,list<string>>> Unconditional single-class colour and font-size declarations. */
    private array $classColors = array();

    /** @var array<string,array{parsed:array<string,mixed>,values:list<string>}> Resting rules that paint a button link's text, by selector. */
    private array $buttonLinkTextRules = array();

    /** @var array<string,list<string>> */
    private array $buttonLinkTextValues = array();

    /** @var array<string,array<string,array<string,string>>> Text colour device stylesheets give a class, by class token, document and device. */
    private array $deviceClassColors = array();
    /** @var array<string,list<array{plain:list<string>,functional:string,value:string}>> Rules that give an element with these classes a font family or a custom property, by property. */
    private array $classValueRules = array();
    /** @var array<string,array<string,array<string,list<int>>>> Rule indexes by kind, family and required subject token. */
    private array $subjectBuckets = array();

    /** Whether an author rule selects `mark` elements, which a span made a mark would join. */
    private bool $markRules = false;

    /** @var list<array{tokens:list<string>,negated:list<string>}> Subjects of rules that paint a background. */
    private array $backgroundSubjects = array();

    /** @param array<string,array<string,mixed>> $usageBySource */
    public function __construct(array $usageBySource)
    {
        $this->classStyles = self::mergeClassStyles($usageBySource);
        if (count($usageBySource) < 2) return;
        foreach ($usageBySource as $source => $usage) {
            foreach (self::mergeClassStyles(array($source => $usage)) as $key => $properties) {
                $color = $properties['color'] ?? '!';
                if ('!' !== $color && '!' === ($this->classStyles[$key]['color'] ?? null)) $this->documentClassColors[(string) $source][$key] = $color;
            }
        }
    }

    /** Select the document whose blocks are being bound, or null for markup no one document owns. */
    public function selectDocument(?string $source): void
    {
        $this->source = $source;
    }

    /**
     * The text colour observation of a paragraph's or heading's class list.
     * Where documents disagree, the document being bound answers for its own
     * blocks when its elements agree.
     */
    public function textColorObservation(string $className): ?string
    {
        $key = self::authoredClassKey($className);
        return $this->documentClassColors[$this->source ?? ''][$key] ?? $this->classStyles[$key]['color'] ?? null;
    }

    /** @return array<string,list<array{0:string,1:string}>> */
    public function controlBoxDeclarations(string $family): array
    {
        return $this->controlBoxRules[$family] ?? array();
    }

    /** @return array<string,array<string,list<string>>> */
    public function classColorDeclarations(): array
    {
        return $this->classColors;
    }

    public function selectsMarks(): bool
    {
        return $this->markRules;
    }

    /**
     * Whether a rule that names this element's tag, class or id paints its
     * background, so an inline transparent background would hide it.
     *
     * @param array<string,true> $tokens
     */
    public function paintsBackground(array $tokens): bool
    {
        foreach ($this->backgroundSubjects as $subject) {
            if (array() === array_diff_key(array_flip($subject['tokens']), $tokens) && array() === array_intersect_key(array_flip($subject['negated']), $tokens)) return true;
        }
        return false;
    }

    /**
     * The text colours delivered resting rules paint on the link of a button
     * block with these tokens. A class rule alone is no evidence: the link
     * does not carry the author class, and a projected rule may name other
     * controls only.
     *
     * @param array<string,true> $tokens
     * @return list<string>
     */
    public function buttonLinkTextColors(array $tokens): array
    {
        $classes = array();
        foreach ($tokens as $token => $_) if (str_starts_with($token, 'class:')) $classes[] = substr($token, 6);
        $key = implode(' ', $classes);
        if (isset($this->buttonLinkTextValues[$key])) return $this->buttonLinkTextValues[$key];
        $document = new \DOMDocument();
        $button = $document->createElement('div');
        $button->setAttribute('class', $key);
        $link = $document->createElement('a');
        $link->setAttribute('class', 'wp-block-button__link');
        $document->appendChild($button)->appendChild($link);
        $values = array();
        foreach ($this->buttonLinkTextRules as $rule) {
            if (CssSelectorMatcher::matches($link, $rule['parsed'])['matches']) array_push($values, ...$rule['values']);
        }
        return $this->buttonLinkTextValues[$key] = $values;
    }

    /** @param list<string> $ancestors */
    public function indexClassColors(string $prelude, string $body, array $ancestors): void
    {
        if (array() === $ancestors) {
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                // Route projections duplicate a plain class for the document
                // root and its descendants, including the control exclusion.
                // Remove only that generated scope, not author contexts/states.
                $routeScope = ':where\(:root:(?:is|not)\(\.be-r-[a-f0-9]+(?:,\.be-r-[a-f0-9]+)*\)\)';
                $selector = preg_replace('/^' . $routeScope . ' +|' . $routeScope . '$/', '', trim($selector)) ?? $selector;
                if (str_contains($selector, '.wp-block-button__link') && 1 !== preg_match('/::|:(?:hover|focus|active|visited|disabled|target)/', $selector)) {
                    foreach (PresetValues::declarationPairs($body) as [$property, $value]) {
                        if ('color' !== $property) continue;
                        $parsed = $this->buttonLinkTextRules[$selector]['parsed'] ?? CssSelectorMatcher::parse($selector);
                        if (!$parsed['supported']) break;
                        $this->buttonLinkTextRules[$selector]['parsed'] = $parsed;
                        $this->buttonLinkTextRules[$selector]['values'][] = $value;
                        $this->buttonLinkTextValues = array();
                    }
                }
                $control = false;
                if (1 !== preg_match('/^\.([a-zA-Z_][a-zA-Z0-9_-]*)(?::not\(:where\(\.blocks-engine-role-control\)\))?$/', $selector, $match)) {
                    // A single author class projected onto a native
                    // control's button element (`.filter-btn` as its
                    // subject class). Only its border colour is read
                    // here: the class renders it with its states.
                    if (1 !== preg_match('/^:where\(\.blocks-engine-role-control\.blocks-engine-subject\.(' . preg_quote(EngineMarker::SUBJECT_CLASS_PREFIX, '/') . '[a-f0-9]+)\)(?::not\(\.be-c-\d+\))*\s*>\s*:where\(\.wp-block-button__link\)(?::not\(be-t-\d+\))*$/', $selector, $match)) continue;
                    $control = true;
                }
                foreach (PresetValues::declarationPairs($body) as [$property, $value]) {
                    if (!$control && in_array($property, array('color', 'background-color', 'background', 'font-size'), true)) $this->classColors[$match[1]][$property][] = $value;
                    elseif ('border-color' === $property) $this->classColors[$match[1]][$property][] = $value;
                    elseif ('border' === $property) $this->classColors[$match[1]]['border-color'][] = self::borderShorthandColor($value);
                }
            }
        }
    }

    /**
     * Record the text colour a device stylesheet gives a plain class.
     *
     * @param list<string> $ancestors
     * @param array<string,array<string,true>> $devices Devices the stylesheet renders on, by document.
     */
    public function indexDeviceClassColors(string $prelude, string $body, array $ancestors, array $devices): void
    {
        $color = array() === $ancestors ? PresetValues::declared(PresetValues::declarationPairs($body), 'color') : null;
        if (null === $color) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            // Projection adds zero-specificity scopes and role conditions
            // around the author's class.
            if (1 !== preg_match('/^(?::where\([^()]*\)\s+)?\.([\w-]+)(?::where\([^()]*\)|:not\(:where\([^()]*\)\))*$/', trim($selector), $match)) continue;
            foreach ($devices as $source => $named) {
                foreach ($named as $device => $_) $this->deviceClassColors['class:' . $match[1]][$source][$device] = $color;
            }
        }
    }

    /**
     * Whether the device stylesheets of some document give one of these
     * classes different text colours, or only some of them give it one.
     *
     * @param array<string,true> $tokens
     * @param array<string,array<string,true>> $devices Every captured device by document.
     */
    public function colorVariesByDevice(array $tokens, array $devices): bool
    {
        foreach (array_intersect_key($this->deviceClassColors, $tokens) as $documents) {
            foreach ($documents as $source => $colors) {
                if (1 !== count(array_unique($colors)) || array() !== array_diff_key($devices[$source] ?? array(), $colors)) return true;
            }
        }
        return false;
    }

    /**
     * Record the values a rule gives an element with certain classes. Rules
     * grouped as `:is(.a.b,.c)` are one rule per alternative.
     *
     * @param array<string,string> $values
     */
    private function indexClassValues(string $selector, array $values): void
    {
        $compound = self::subjectCompound($selector);
        $classes = '(?:\.(?:\\\\.|[\w-])+)+';
        $compounds = array($compound);
        if (1 === preg_match('/:(?:is|where)\(\s*(' . $classes . '(?:\s*,\s*' . $classes . ')*)\s*\)/', $compound, $group)) {
            $compounds = array_map(static fn(string $alternative): string => str_replace($group[0], trim($alternative), $compound), explode(',', $group[1]));
        }
        foreach ($compounds as $compound) {
            $functional = '';
            $plain = (string) preg_replace_callback('/:[\w-]+(\((?:[^()]++|(?1))*\))/', static function (array $match) use (&$functional): string {
                $functional .= $match[0];
                return '';
            }, $compound);
            preg_match_all('/\.((?:\\\\.|[\w-])+)/', $plain, $names);
            if (array() === $names[1] && '' === $functional) continue;
            foreach ($values as $property => $value) $this->classValueRules[$property][] = array('plain' => array_map(stripslashes(...), $names[1]), 'functional' => $functional, 'value' => trim($value));
        }
    }

    /**
     * Whether the classes an element takes on every captured device give it
     * one font family: a rule all devices match states it, and no rule that
     * only some of them match states another.
     *
     * @param string $evidence The element's recorded classes by device ({@see CaptureEvidence::DEVICE_CLASS}).
     */
    public function devicesShareFamily(string $evidence): bool
    {
        $record = json_decode($evidence, true);
        if (!is_array($record) || array() === $record || $record !== array_filter($record, is_string(...))) return false;
        $devices = array_values(array_map(static fn(string $classes): array => preg_split('/\s+/', trim($classes)) ?: array(), $record));
        $common = 1 < count($devices) ? array_intersect(...$devices) : $devices[0];

        return $this->devicesShareValue('font-family', $devices, $common, array_diff(array_merge(...$devices), $common), array());
    }

    /**
     * @param non-empty-list<list<string>> $devices Classes by device.
     * @param array<int,string> $common Classes every device has.
     * @param array<int,string> $swapped Classes only some devices have.
     * @param array<string,true> $reading Properties being compared, to end a cycle.
     */
    private function devicesShareValue(string $property, array $devices, array $common, array $swapped, array $reading): bool
    {
        if (isset($reading[$property])) return false;
        $reading[$property] = true;
        $values = array();
        $isShared = $isPartial = false;
        foreach ($this->classValueRules[$property] ?? array() as $rule) {
            foreach ($swapped as $class) {
                // Alternatives and exclusions are not read, only noticed.
                if (1 === preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $rule['functional'])) return false;
            }
            if (array() === $rule['plain'] || array() === array_filter($devices, static fn(array $classes): bool => array() === array_diff($rule['plain'], $classes))) continue;
            $values[$rule['value']] = true;
            if (array() === array_diff($rule['plain'], $common)) $isShared = true;
            else $isPartial = true;
        }
        // A custom property no per-device class sets is the same everywhere.
        if (!$isPartial && 'font-family' !== $property) return true;
        if (!$isShared || 1 !== count($values)) return false;
        // Equal text still differs where a custom property it reads does.
        preg_match_all('/var\(\s*(--[\w-]+)/', (string) array_key_first($values), $variables);
        foreach (array_unique($variables[1]) as $variable) {
            if (!$this->devicesShareValue($variable, $devices, $common, $swapped, $reading)) return false;
        }

        return true;
    }

    public function safe(string $property, array $tokens, array $addedClasses, bool $staysInline = false, bool $addsDeclaration = false, ?string &$reason = null, bool $statesRendered = false, bool $preservesStyleText = false): bool
    {
        $finalClasses = $tokens;
        foreach ($addedClasses as $class) $finalClasses['class:' . $class] = true;
        $elements = null;
        foreach (self::families($property) as $family) {
            $reason = 'state_variant';
            if (!$statesRendered && $this->stateMatches($family, $tokens)) return false;
            $reason = 'style_selector';
            // A class-only handoff leaves style="..." byte-for-byte intact,
            // including the presence/absence tested by reset selectors.
            if (!$preservesStyleText && isset($this->styleTextRules[$family]) && $this->styleTextBlocks($family, $property, $tokens, $finalClasses, $staysInline && !$addsDeclaration, $elements)) return false;
            if ($staysInline) continue;
            $reason = 'important';
            foreach ($this->reachingImportantRules($family, $tokens, $addedClasses) as $_) return false;
        }
        $reason = null;
        return true;
    }

    /**
     * The values of the `!important` rules that keep a preset class off an
     * element with these tokens (see safe()), without the flag.
     *
     * @param array<string,true> $tokens
     * @param list<string> $addedClasses
     * @return list<string>
     */
    public function importantValues(string $property, array $tokens, array $addedClasses): array
    {
        $values = array();
        foreach (self::families($property) as $family) {
            foreach ($this->reachingImportantRules($family, $tokens, $addedClasses) as $rule) array_push($values, ...$rule['values']);
        }
        return $values;
    }

    /**
     * @param array<string,true> $tokens
     * @param list<string> $addedClasses
     * @return \Generator<int,array<string,mixed>>
     */
    private function reachingImportantRules(string $family, array $tokens, array $addedClasses): \Generator
    {
        $finalClasses = $tokens;
        foreach ($addedClasses as $class) $finalClasses['class:' . $class] = true;
        foreach ($this->importantRules[$family] ?? array() as $rule) {
            // Binding adds only single-class preset rules. An `!important`
            // rule that outranks them wins over the bound value exactly as
            // it won over the inline literal, wherever it applies.
            if (array() !== $addedClasses && $rule['outranks_preset_class']) continue;
            $tags = array_values(array_filter($rule['tokens'], static fn(string $token): bool => str_starts_with($token, 'tag:')));
            if (array() !== $tags && array() === array_intersect_key(array_flip($tags), $tokens)) continue;
            if (array() !== $rule['tokens'] && array() === array_intersect_key(array_flip($rule['tokens']), $tokens)) continue;
            // A compound subject (`.a.b`) applies only where every one of
            // its classes stands; sharing one class is not enough.
            $classes = array_filter($rule['tokens'], static fn(string $token): bool => str_starts_with($token, 'class:'));
            if (array() !== array_diff_key(array_flip($classes), $finalClasses)) continue;
            if (array() !== array_intersect_key(array_flip($rule['negated']), $finalClasses)) continue;
            if (!self::classTextMayMatch($rule['class_text'], $finalClasses)) continue;
            if (isset($tokens[self::KNOWN_ATTRIBUTES])) {
                foreach ($rule['attributes'] as [$name, $value]) {
                    if (in_array($name, array('class', 'style'), true)) continue;
                    if (!isset($tokens['attr:' . $name . (null === $value ? '' : '=' . $value)])) continue 2;
                }
            }
            yield $rule;
        }
    }

    /**
     * A rule body's button box and text colour declarations per family, as
     * the longhands the theme button element is compared on (`border-radius`
     * per corner value, `padding-<side>`, `color`), with the rule's own custom properties substituted
     * (`.btn{--edge:15px;padding-inline:var(--edge)}`).
     *
     * @return array<string,list<array{0:string,1:string}>>
     */
    private static function buttonBoxDeclarations(string $body): array
    {
        $declarations = array();
        $locals = array();
        foreach (CssValueSplitter::splitTopLevel($body, array(';')) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (2 !== count($parts)) continue;
            $property = strtolower(trim($parts[0]));
            $value = trim((string) preg_replace('/!\s*important\s*$/i', '', trim($parts[1])));
            if (str_starts_with($property, '--')) $locals[trim($parts[0])] = $value;
            else $declarations[] = array($property, $value);
        }
        $boxes = array();
        foreach ($declarations as [$property, $value]) {
            for ($depth = 0; $depth < 5 && str_contains($value, 'var('); $depth++) {
                $value = (string) preg_replace_callback('/var\(\s*(--[\w-]+)\s*(?:,\s*([^()]*))?\)/', static fn(array $match): string => $locals[$match[1]] ?? $match[0], $value);
            }
            if ('color' === $property) {
                $boxes['color'][] = array('color', $value);
                continue;
            }
            $values = CssValueSplitter::splitTopLevelWhitespace($value) ?: array($value);
            $values = array_values(array_filter(array_map('trim', $values), static fn(string $part): bool => '' !== $part));
            if (1 === preg_match('/^border(?:-(?:top|bottom)-(?:left|right)|-(?:start|end)-(?:start|end))?-radius$/', $property)) {
                foreach ($values as $part) $boxes['border-radius'][] = array('border-radius', $part);
                continue;
            }
            $sides = match ($property) {
                'padding' => array('top', 'right', 'bottom', 'left'),
                'padding-block' => array('top', 'bottom'),
                'padding-inline' => array('left', 'right'),
                'padding-top', 'padding-block-start' => array('top'),
                'padding-bottom', 'padding-block-end' => array('bottom'),
                'padding-left', 'padding-inline-start' => array('left'),
                'padding-right', 'padding-inline-end' => array('right'),
                default => null,
            };
            if (null === $sides) continue;
            $count = count($values);
            foreach ($sides as $index => $side) {
                $at = 'padding' === $property
                    ? array(0, 1 < $count ? 1 : 0, 2 < $count ? 2 : 0, 3 < $count ? 3 : (1 < $count ? 1 : 0))[$index]
                    : (2 === count($sides) && 1 < $count ? $index : 0);
                $boxes['padding'][] = array('padding-' . $side, $values[$at] ?? $value);
            }
        }
        return $boxes;
    }

    /** Whether a rule's at-rule ancestors include a media list no screen matches. */
    public static function offScreen(array $ancestors): bool
    {
        foreach ($ancestors as $ancestor) {
            if (1 === preg_match('/^@media\s+(.+)$/is', $ancestor, $match) && !MediaCondition::targetsScreen($match[1])) return true;
        }
        return false;
    }

    public function indexRule(string $prelude, string $body): void
    {
        $nested = str_contains($body, '{') ? (new CssStylesheetTransformer())->splitStyleRuleBody($body) : array(array('declarations' => $body));
        $important = array();
        $declared = array();
        $variables = array();
        foreach ($nested as $part) {
            if (isset($part['declarations'])) {
                foreach (CssValueSplitter::splitTopLevel((string) $part['declarations'], array(';')) as $declaration) {
                    $parts = explode(':', $declaration, 2);
                    if (2 !== count($parts)) continue;
                    if (str_starts_with(ltrim($parts[0]), '--')) $variables[trim($parts[0])] = PresetValues::withoutImportant($parts[1]);
                    foreach (self::families(strtolower(trim($parts[0]))) as $family) {
                        $declared[$family][] = PresetValues::withoutImportant($parts[1]);
                        if (PresetValues::isImportant($parts[1])) $important[$family][] = PresetValues::withoutImportant($parts[1]);
                    }
                }
            }
        }
        // A nested interaction state (`&:hover{…}`, or Tailwind v4's
        // `@media (hover:hover){&:hover{…}}`) restyles the parent rule's subject.
        foreach (self::families(self::nestedStateProperties($nested)) as $family) $this->indexState($prelude, $family);
        $paintsBackground = array() !== array_filter($declared['background'] ?? array(), CssBackgroundShorthand::paints(...));
        $boxFamilies = array();
        foreach ($nested as $part) {
            if (!isset($part['declarations'])) continue;
            foreach (self::buttonBoxDeclarations((string) $part['declarations']) as $family => $declarations) {
                $boxFamilies[$family] = array_merge($boxFamilies[$family] ?? array(), $declarations);
            }
        }
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            if (preg_match_all('/\[\s*style\s*([*^$~|]?=)\s*["\']?([^"\'\]]*)/i', $selector, $matches, PREG_SET_ORDER)) {
                $this->indexStyleReader($selector, $matches);
            }
            if (isset($declared['font-family'])) $variables['font-family'] = (string) end($declared['font-family']);
            if (array() !== $variables) $this->indexClassValues($selector, $variables);
            if (!str_contains($selector, 'blocks-engine-richtext-marker') && in_array('tag:mark', self::subjectTokens($selector)['tokens'] ?? array(), true)) $this->markRules = true;
            if ($paintsBackground) {
                $subject = self::subjectTokens($selector);
                if (null !== $subject && array() !== $subject['tokens']) $this->backgroundSubjects[] = $subject;
            }
            // A rule projected onto a control outranks the theme's
            // `:root :where(.wp-element-button)` look, so that look cannot
            // stand in for the control's own inline value of these families.
            // An arm weaker than that look (a zero-specificity reset scoped
            // through `:where()`) loses to it and does not count.
            if (array() !== $boxFamilies && 1 !== preg_match(self::STATE_PSEUDO, $selector) && !self::losesToElementButtonLook($selector)) {
                foreach (EngineMarker::all($selector) as $marker) {
                    if ('control' !== EngineMarker::markerKind($marker)) continue;
                    foreach ($boxFamilies as $family => $declarations) $this->controlBoxRules[$family][$marker] = array_merge($this->controlBoxRules[$family][$marker] ?? array(), $declarations);
                }
            }
            if (1 === preg_match(self::STATE_PSEUDO, $selector)) {
                foreach ($declared as $family => $values) $this->indexState($selector, $family, $values);
                continue;
            }
            if (array() === $important) continue;
            $subject = self::subjectTokens($selector);
            if (null === $subject) continue;
            $rule = $subject + array('attributes' => self::subjectAttributes($selector), 'class_text' => self::subjectClassText($selector), 'outranks_preset_class' => self::outranksPresetClass($selector));
            foreach ($important as $family => $values) $this->importantRules[$family][] = $rule + array('values' => $values);
        }
    }

    /**
     * Whether a state-rule subject can match an element with these tokens:
     * the subject is universal or shares a token with the element, and, when
     * the element's own start tag is known, it carries every attribute the
     * subject requires (`[type="checkbox"]`). `class` and `style` are not
     * checked, since binding rewrites them.
     *
     * @param array<string,true> $tokens
     */
    public function stateMatches(string $family, array $tokens): bool
    {
        foreach ($this->subjectCandidates('state', $family, $this->stateTokens[$family] ?? array(), $tokens) as $subject) {
            if (self::stateSubjectApplies($subject, $tokens)) return true;
        }
        return false;
    }

    /**
     * Whether every state rule that can match an element with these tokens
     * declares only values `$same` accepts. Such a rule repeats the resting
     * value (`.cta{color:#fff}.cta:hover{color:#fff}`), so no state changes it.
     *
     * @param array<string,true> $tokens
     * @param \Closure(string): bool $same
     */
    public function statesRepeat(string $property, array $tokens, \Closure $same): bool
    {
        foreach (self::families($property) as $family) {
            foreach ($this->subjectCandidates('state', $family, $this->stateTokens[$family] ?? array(), $tokens) as $subject) {
                if (!self::stateSubjectApplies($subject, $tokens)) continue;
                if (array() === $subject['values']) return false;
                foreach ($subject['values'] as $value) if (!$same($value)) return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $subject
     * @param array<string,true> $tokens
     */
    private static function stateSubjectApplies(array $subject, array $tokens): bool
    {
        if (isset($subject['compound']) && !self::stateSubjectMatches($subject['compound'], $tokens)) return false;
        // A type is always required, also in a selector the matcher cannot
        // read (`a:link:where(.box a)`), whose other tokens are alternatives.
        foreach ($subject['tokens'] as $token) if (str_starts_with($token, 'tag:') && !isset($tokens[$token])) return false;
        // The tokens of a link block hold its wrapper's className as well as
        // the link's own classes: a wrapper class the rule's parent requires
        // and the block lacks means the rule styles another control's link.
        foreach ($subject['link_parent_classes'] ?? array() as $class) if (!isset($tokens['class:' . $class])) return false;
        if (isset($subject['link_parent_any']) && array() === array_intersect_key(array_flip($subject['link_parent_any']), $tokens)) return false;
        if (array() !== array_intersect_key(array_flip($subject['negated']), $tokens)) return false;
        if (array() !== $subject['tokens'] && array() === array_intersect_key(array_flip($subject['tokens']), $tokens)) return false;
        if (isset($tokens[self::KNOWN_ATTRIBUTES])) {
            foreach ($subject['attributes'] as [$name, $value]) {
                if (in_array($name, array('class', 'style'), true)) continue;
                if (!isset($tokens['attr:' . $name . (null === $value ? '' : '=' . $value)])) return false;
            }
        }
        return true;
    }

    /**
     * Rules that can apply to an element with these tokens, in source order.
     * A rule's subject compound requires its classes, ids and type, and one
     * alternative of each `:is()` / `:where()` (see stateSubjectMatches()).
     * Each rule is filed under tokens of which the element must carry at
     * least one, and only the buckets for the element's own tokens are
     * visited. Rules without such a requirement are always candidates.
     *
     * @param list<array<string,mixed>> $rules
     * @param array<string,true> $tokens
     * @return list<array<string,mixed>>
     */
    private function subjectCandidates(string $kind, string $family, array $rules, array $tokens): array
    {
        if (!isset($this->subjectBuckets[$kind][$family])) {
            $buckets = array();
            foreach ($rules as $index => $rule) {
                foreach (self::requiredSubjectTokens($rule['compound'] ?? null) ?? array('') as $token) $buckets[$token][] = $index;
            }
            $this->subjectBuckets[$kind][$family] = $buckets;
        }
        $indexes = self::bucketIndexes($this->subjectBuckets[$kind][$family], $tokens);
        ksort($indexes);
        return array_map(static fn(int $index): array => $rules[$index], array_keys($indexes));
    }

    /**
     * @param array<string,list<int>> $buckets
     * @param array<string,true> $tokens
     * @return array<int,int>
     */
    private static function bucketIndexes(array $buckets, array $tokens): array
    {
        if (array() === $buckets) return array();
        $indexes = array_flip($buckets[''] ?? array());
        foreach ($tokens as $token => $_) {
            if (isset($buckets[$token])) $indexes += array_flip($buckets[$token]);
        }
        return $indexes;
    }

    /**
     * Tokens of which an element must carry at least one for the compound
     * to match it, or null when the compound requires none.
     *
     * @param array<string,mixed>|null $compound
     * @return list<string>|null
     */
    private static function requiredSubjectTokens(?array $compound, bool $styleReader = false): ?array
    {
        if (null === $compound) return null;
        // Projected style readers commonly list shared role classes before
        // their specific subject class. Prefer the latter for those readers.
        if (array() !== ($compound['classes'] ?? array())) return array('class:' . ($styleReader ? end($compound['classes']) : reset($compound['classes'])));
        if (array() !== ($compound['ids'] ?? array())) {
            $id = reset($compound['ids']);
            return $styleReader ? array('id:' . $id, 'class:' . EngineMarker::editorAnchorClass($id)) : array('id:' . $id);
        }
        if (is_string($compound['type'] ?? null)) return array('tag:' . strtolower($compound['type']));
        foreach ($compound['any'] ?? array() as $group) {
            $tokens = array();
            foreach ($group['alternatives'] as $alternative) {
                $subjects = $alternative['compounds'];
                $required = array() === $subjects ? null : self::requiredSubjectTokens($subjects[array_key_last($subjects)], $styleReader);
                if (null === $required) continue 2;
                array_push($tokens, ...$required);
            }
            if (array() !== $tokens) return array_values(array_unique($tokens));
        }
        return null;
    }

    /** @param list<string> $values The values the rule declares; none when they are not known (a nested state). */
    private function indexState(string $prelude, string $family, array $values = array()): void
    {
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $resting = (string) preg_replace(self::STATE_PSEUDO, '', $selector);
            $subject = self::subjectTokens($resting);
            if (null === $subject) continue;
            $parsed = CssSelectorMatcher::parse($resting);
            if ($parsed['supported'] && array() !== $parsed['compounds']) {
                $subject['compound'] = $parsed['compounds'][array_key_last($parsed['compounds'])];
                // A core button link's parent is its block wrapper, which
                // carries the block's className. A rule for one control's
                // link (`.subject-x > .wp-block-button__link:hover`) names
                // that parent; keep its classes so it does not count as a
                // state rule for every other button link.
                $count = count($parsed['compounds']);
                if ($count > 1 && '>' === ($parsed['combinators'][$count - 2] ?? null) && in_array('wp-block-button__link', $subject['compound']['classes'] ?? array(), true)) {
                    $parent = $parsed['compounds'][$count - 2];
                    $subject['link_parent_classes'] = array_values(array_filter(
                        $parent['classes'] ?? array(),
                        static fn(string $class): bool => 1 !== preg_match('/^(?:wp-|has-|is-)/', $class)
                    ));
                    // A rule shared by several controls names their parents
                    // as alternatives (`:is(.control-a,.control-b) > link`):
                    // the link's wrapper must carry one of those classes.
                    $alternatives = array() === $subject['link_parent_classes'] ? self::requiredSubjectTokens($parent) : null;
                    if (null !== $alternatives && array() === array_filter($alternatives, static fn(string $token): bool => 1 !== preg_match('/^class:(?!(?:wp-|has-|is-))/', $token))) {
                        $subject['link_parent_any'] = $alternatives;
                    }
                }
            }
            $this->stateTokens[$family][] = $subject + array('attributes' => self::subjectAttributes($selector), 'values' => $values);
        }
    }

    /**
     * Necessary subject constraints, including the subject of each :is/:where
     * alternative. Ancestor tokens inside those functions cannot establish a
     * match on the element itself. Unknown/relational constraints stay conservative.
     *
     * @param array<string,mixed> $compound
     * @param array<string,true> $tokens
     */
    private static function stateSubjectMatches(array $compound, array $tokens): bool
    {
        if (is_string($compound['type'] ?? null) && !isset($tokens['tag:' . strtolower($compound['type'])])) return false;
        foreach (array('classes' => 'class:', 'ids' => 'id:') as $key => $prefix) {
            foreach ($compound[$key] ?? array() as $value) if (!isset($tokens[$prefix . $value])) return false;
        }
        foreach ($compound['attributes'] ?? array() as $attribute) {
            if (self::CARRIER_ATTRIBUTE === $attribute['name'] && !self::mayCarryRichText((string) $attribute['value'], $tokens)) return false;
        }
        foreach ($compound['any'] ?? array() as $group) {
            $possible = false;
            foreach ($group['alternatives'] as $alternative) {
                $subjects = $alternative['compounds'];
                if (array() === $subjects || self::stateSubjectMatches($subjects[array_key_last($subjects)], $tokens)) $possible = true;
            }
            if (!$possible) return false;
        }
        return true;
    }

    /**
     * Whether an element with these tokens can be the RichText carrier with
     * this marker. A rule for an inline button, label or span in a line of
     * text names its carrier by this attribute on any tag, so without this
     * check it would count as a state rule of every block. Its own start tag
     * shows the attribute; without one, only an inline tag can hold it.
     *
     * @param array<string,true> $tokens
     */
    private static function mayCarryRichText(string $marker, array $tokens): bool
    {
        if (isset($tokens[self::KNOWN_ATTRIBUTES])) return isset($tokens['attr:' . self::CARRIER_ATTRIBUTE . '=' . strtolower($marker)]);
        foreach ($tokens as $token => $_) {
            if (str_starts_with((string) $token, 'tag:')) return in_array(substr($token, 4), RichTextInlineTags::ALLOWED, true);
        }
        return true;
    }

    /**
     * Properties a nested interaction state declares, also inside nested
     * conditional at-rules.
     *
     * @param list<array<string,mixed>> $parts
     */
    private static function nestedStateProperties(array $parts): string
    {
        $properties = array();
        foreach ($parts as $part) {
            if (isset($part['declarations'])) continue;
            $prelude = (string) $part['prelude'];
            if (1 === preg_match(self::STATE_PSEUDO, $prelude)) $properties[] = self::nestedProperties((string) $part['body']);
            elseif ('' !== (string) ($part['at_rule'] ?? '')) $properties[] = self::nestedStateProperties((new CssStylesheetTransformer())->splitStyleRuleBody((string) $part['body']));
        }
        return implode(' ', $properties);
    }

    /** Property names declared anywhere in a nested rule body, through further nesting and conditions. */
    private static function nestedProperties(string $body): string
    {
        $properties = array();
        foreach ((new CssStylesheetTransformer())->splitStyleRuleBody($body) as $part) {
            if (isset($part['declarations'])) {
                foreach (CssValueSplitter::splitTopLevel((string) $part['declarations'], array(';')) as $declaration) {
                    if (str_contains($declaration, ':')) $properties[] = strtolower(trim(explode(':', $declaration, 2)[0]));
                }
            } else {
                $properties[] = self::nestedProperties((string) $part['body']);
            }
        }
        return implode(' ', $properties);
    }

    /**
     * Whether a selector is more specific than a core preset class rule
     * (`.has-contrast-color`, one class), so its `!important` declaration
     * keeps winning over the class's. A selector the matcher cannot read is
     * not known to outrank it.
     */
    private static function outranksPresetClass(string $selector): bool
    {
        $parsed = CssSelectorMatcher::parse(trim($selector));
        if (!$parsed['supported']) return false;
        $weight = CssSelectorMatcher::specificityCounts($parsed);
        return array($weight['ids'], $weight['classes'], $weight['types']) > array(0, 1, 0);
    }

    /**
     * Whether a selector is strictly less specific than the theme's
     * `:root :where(.wp-element-button)` look (one class), so it loses to that
     * look whatever its source order. A selector the matcher cannot read is
     * not known to lose.
     */
    private static function losesToElementButtonLook(string $selector): bool
    {
        $parsed = CssSelectorMatcher::parse(trim($selector));
        if (!$parsed['supported']) return false;
        $weight = CssSelectorMatcher::specificityCounts($parsed);
        return array($weight['ids'], $weight['classes'], $weight['types']) < array(0, 1, 0);
    }

    /** @param list<array{0:string,1:string,2:string}> $readers */
    private function indexStyleReader(string $selector, array $readers): void
    {
        // One selector may read several fragments of a family. It blocks an
        // inline handoff if any of those fragments tests more than presence.
        $families = array();
        $sides = array();
        foreach ($readers as [, $operator, $fragment]) {
            $lower = strtolower($fragment);
            $trimmed = trim($lower, ' :;');
            // Only a substring or prefix test for a declaration name can
            // be assumed to survive an in-place value change. This includes
            // the `font` prefix used by projected typography guards. A suffix
            // or exact match can read the value even without a colon.
            $presenceOnly = in_array($operator, array('*=', '^='), true)
                && 1 === preg_match('/^;? *(?:color|background(?:-color)?|font(?:-size|-family)?|(?:padding|margin)(?:-(?:top|right|bottom|left))?):?$/', $lower);
            $sides[$trimmed] = true;
            foreach (array('color', 'background', 'font-size', 'font-family', 'padding', 'margin') as $family) {
                // `border-color` or `background-color` names another property;
                // a `color` declaration can neither add nor remove that text.
                if (1 === preg_match('/(?<![a-z-])' . preg_quote($family, '/') . '/', $lower) || str_contains($family, $trimmed)) {
                    $families[$family] = ($families[$family] ?? true) && $presenceOnly;
                }
            }
        }
        if (array() === $families) return;
        // `[style*="padding-top"]` cannot see another side being added.
        $side = 1 === count($sides) && 1 === preg_match('/^(?:padding|margin)-(?:top|right|bottom|left)$/', (string) array_key_first($sides)) ? (string) array_key_first($sides) : null;
        $tested = self::styleTestedCompounds($selector);
        $compounds = null === $tested ? array() : $tested['others'];
        if (isset($tested['subject'])) $compounds[] = $tested['subject'];
        // When no compound is known to hold the test, any block may be read.
        foreach (array_unique($compounds) ?: array(null) as $compound) $this->indexStyleTestedCompound($compound, $families, $side);
    }

    /**
     * The compounds whose own element has its style text tested, or null when
     * that is not known. A test in an `:is()`, `:where()` or `:not()` argument
     * is on the element of the compound around it when it stands in the
     * argument's last compound. In an earlier one, or in `:has()`, it is on
     * another element.
     *
     * @return array{subject:?string,others:list<string>}|null
     */
    private static function styleTestedCompounds(string $selector): ?array
    {
        $tokens = CssSelectorTokenizer::tokenize(trim($selector));
        if (!$tokens['supported']) return null;
        $subject = null;
        $others = array();
        $last = count($tokens['compounds']) - 1;
        foreach ($tokens['compounds'] as $index => $compound) {
            if (1 !== preg_match('/\[\s*style\b/i', $compound)) continue;
            $tested = false;
            $state = CssSyntaxScanner::state();
            for ($offset = 0, $length = strlen($compound); $offset < $length;) {
                if (CssSyntaxScanner::isTopLevel($state)) {
                    if (1 === preg_match('/\G\[\s*style\b/i', $compound, $match, 0, $offset)) $tested = true;
                    if (1 === preg_match('/\G:([\w-]+)\(/', $compound, $match, 0, $offset)) {
                        $open = $offset + strlen($match[0]) - 1;
                        $close = CssSyntaxScanner::matchingClose($compound, $open);
                        if (null === $close) return null;
                        $argument = substr($compound, $open + 1, $close - $open - 1);
                        $offset = $close + 1;
                        if (1 !== preg_match('/\[\s*style\b/i', $argument)) continue;
                        $function = strtolower($match[1]);
                        if (!in_array($function, array('is', 'where', 'not', 'has'), true)) return null;
                        foreach (CssStylesheetTransformer::splitSelectorList($argument) ?? array('') as $alternative) {
                            $nested = self::styleTestedCompounds('has' === $function ? (string) preg_replace('/^\s*[>+~]/', '', $alternative) : $alternative);
                            if (null === $nested) return null;
                            array_push($others, ...$nested['others']);
                            if (null === $nested['subject']) continue;
                            if ('has' === $function) $others[] = $nested['subject'];
                            else $tested = true;
                        }
                        continue;
                    }
                }
                $offset = CssSyntaxScanner::consume($compound, $offset, $state);
                if (null === $offset) return null;
            }
            if (!$tested) continue;
            if ($index === $last) $subject = $compound;
            else $others[] = $compound;
        }
        return array('subject' => $subject, 'others' => $others);
    }

    /**
     * @param string|null $compound The compound whose element is read; null when it is not known.
     * @param array<string,bool> $families Whether each family is tested for presence only.
     */
    private function indexStyleTestedCompound(?string $compound, array $families, ?string $side): void
    {
        // An unrecognised compound keeps the conservative fallback. When it
        // has a type token the fallback requires it; otherwise it requires
        // any one of the loose tokens.
        $subject = null === $compound ? null : self::subjectTokens($compound);
        $tokens = $subject['tokens'] ?? array();
        $tags = array_values(array_filter($tokens, static fn(string $token): bool => str_starts_with($token, 'tag:')));
        // `:where(p,h1)` names the only types an untyped subject can have.
        if (null !== $subject && array() === $tags && 1 === preg_match('/:(?:where|is)\(\s*([a-z][a-z0-9-]*(?:\s*,\s*[a-z][a-z0-9-]*)*)\s*\)/i', $compound, $types)) {
            $tags = array_map(static fn(string $type): string => 'tag:' . strtolower(trim($type)), explode(',', $types[1]));
        }
        $fallback = array() === $tags ? array_values(array_unique($tokens)) : $tags;
        $parsed = null === $subject ? null : self::parseStyleReader($compound);
        $required = null === $parsed ? null : self::requiredSubjectTokens($parsed['compounds'][0], true);
        // Keep the match data compact instead of pinning the full parse trees
        // after the selector matcher's shared parse cache evicts them.
        $matchData = null === $parsed ? null : serialize(array('supported' => true, 'compounds' => $parsed['compounds'], 'combinators' => array()));
        $reader = array('id' => $this->nextStyleReader++, 'parsed' => $matchData, 'negated' => array_flip($subject['negated'] ?? array()));
        foreach ($families as $family => $presenceOnly) {
            $index = count($this->styleTextRules[$family] ?? array());
            $this->styleTextRules[$family][] = $reader + array('presence_only' => $presenceOnly, 'side' => $side);
            foreach ($fallback ?: array('') as $token) {
                if (null === $parsed) $this->styleFallbackBuckets[$family][$token][] = $index;
                else $this->styleReaderFallbackBuckets[$family][$token][] = $index;
            }
            if (null !== $parsed) {
                foreach ($required ?? array('') as $token) $this->styleReaderBuckets[$family][$token][] = $index;
            }
        }
    }

    /** @return array<string,mixed>|null */
    private static function parseStyleReader(string $compound): ?array
    {
        if (!preg_match_all('/\[\s*style\b[^\]]*\]/i', $compound, $readers)) return null;
        $compound = str_replace($readers[0], '[data-be-style-reader]', $compound);
        // The element is matched with every test holding and with none. Tests
        // that differ are covered by that only when none is negated.
        if (1 < count(array_unique($readers[0])) && 1 === preg_match('/:not\(/i', $compound)) return null;
        // Start-tag tokens keep attribute values lowercased only.
        if (1 === preg_match('/\[[^\]]*=/', $compound)) return null;
        $parsed = CssSelectorMatcher::parse($compound, cache: false);
        if (null !== $parsed['pseudo_state_suffix_span'] || !CssSelectorMatcher::dependsOnlyOnSubject($parsed)) return null;
        return $parsed;
    }

    /**
     * @param array<string,true> $tokens
     * @param array<string,true> $finalClasses
     * @param array{?\DOMElement,?\DOMElement,array<string,true>,?string,?string}|null $elements Matched elements and memo keys shared across property families.
     */
    private function styleTextBlocks(string $family, string $property, array $tokens, array $finalClasses, bool $allowsPresenceTest, ?array &$elements): bool
    {
        $exact = $this->styleReaderBuckets[$family] ?? array();
        if (array() !== $exact && null === $elements) {
            [$before, $beforeKey] = self::styleReaderElement($tokens);
            [$after, $afterKey] = $finalClasses === $tokens ? array($before, $beforeKey) : self::styleReaderElement($finalClasses);
            $elements = array(
                $before,
                $after,
                self::styleElementTokens($before) + ($before === $after ? array() : self::styleElementTokens($after)),
                $beforeKey,
                $afterKey,
            );
        }
        [$before, $after, $subjectTokens, $beforeKey, $afterKey] = $elements ?? array(null, null, array(), null, null);
        $fallback = self::bucketIndexes($this->styleFallbackBuckets[$family] ?? array(), $tokens);
        $readerFallback = null === $before || null === $after ? self::bucketIndexes($this->styleReaderFallbackBuckets[$family] ?? array(), $tokens) : null;
        $indexes = $fallback + ($readerFallback ?? array());
        // A supported start-tag-only matcher can return null only if the
        // match step budget is exhausted. With no relations, each visit
        // consumes selector syntax, and the parse byte limit is smaller
        // than that budget. Failed synthetic tags still use the fallback.
        if (null !== $before) $indexes += self::bucketIndexes($exact, $subjectTokens);
        // Unlike the cascade itself, this guard is existential: any blocker
        // gives the same reason, so the buckets need not be sorted.
        foreach ($indexes as $index => $_) {
            $rule = $this->styleTextRules[$family][$index];
            if ($rule['presence_only'] && ($allowsPresenceTest || (null !== $rule['side'] && $rule['side'] !== $property && str_starts_with($property, $family . '-')))) continue;
            $reads = null;
            if (null !== $rule['parsed'] && null !== $before) {
                $reads = $this->styleReaderMatches($rule['id'], $rule['parsed'], $before, $beforeKey);
                if (false === $reads && $before !== $after) {
                    $reads = null === $after ? null : $this->styleReaderMatches($rule['id'], $rule['parsed'], $after, $afterKey);
                }
            }
            if (false === $reads) continue;
            if (null === $reads) {
                if (null !== $rule['parsed']) {
                    $readerFallback ??= self::bucketIndexes($this->styleReaderFallbackBuckets[$family] ?? array(), $tokens);
                    if (!isset($readerFallback[$index])) continue;
                }
                if (array() !== array_intersect_key($rule['negated'], $finalClasses)) continue;
            }
            return true;
        }
        return false;
    }

    /**
     * @param array<string,true> $tokens
     * @return array{?\DOMElement,?string}
     */
    private static function styleReaderElement(array $tokens): array
    {
        if (!isset($tokens[self::KNOWN_ATTRIBUTES])) return array(null, null);
        $tag = null;
        $attributes = array('class' => array());
        foreach (array_keys($tokens) as $token) {
            [$kind, $value] = array_pad(explode(':', $token, 2), 2, '');
            if ('tag' === $kind) $tag = $value;
            elseif ('class' === $kind) $attributes['class'][] = $value;
            elseif ('id' === $kind) $attributes['id'] = $value;
            elseif ('attr' === $kind && str_contains($value, '=')) {
                [$name, $attribute] = explode('=', $value, 2);
                if (!in_array($name, array('class', 'id', 'style'), true)) $attributes[$name] = $attribute;
            }
        }
        if (null === $tag) return array(null, null);
        $attributes['class'] = implode(' ', $attributes['class']);
        $bytes = strlen($tag);
        try {
            $element = (new \DOMDocument())->createElement($tag);
            foreach ($attributes as $name => $value) {
                $element->setAttribute($name, $value);
                // Allow room for the serialized lengths and delimiters too.
                $bytes += strlen($name) + strlen($value) + 20;
            }
        } catch (\DOMException) {
            return array(null, null);
        }
        $key = $bytes <= self::STYLE_MEMO_KEY_BYTES - 24 ? serialize(array($tag, $attributes)) : null;
        return array($element, $key);
    }

    /** @return array<string,true> */
    private static function styleElementTokens(?\DOMElement $element): array
    {
        if (null === $element) return array();
        $tokens = array('tag:' . strtolower($element->tagName) => true, 'id:' . $element->getAttribute('id') => true);
        // Match the selector matcher's class splitting, even when a single
        // input token contributes several class names to the synthetic tag.
        foreach (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array() as $class) $tokens['class:' . $class] = true;
        return $tokens;
    }

    private function styleReaderMatches(int $id, string $matchData, \DOMElement $element, ?string $tokenKey): ?bool
    {
        $key = null === $tokenKey ? null : $id . ':' . $tokenKey;
        if (null !== $key && array_key_exists($key, $this->styleReaderMemo)) return $this->styleReaderMemo[$key];
        $parsed = unserialize($matchData, array('allowed_classes' => false));
        $match = CssSelectorMatcher::matches($element, $parsed);
        if ($match['supported'] && !$match['matches']) {
            $hadMarker = $element->hasAttribute('data-be-style-reader');
            $marker = $element->getAttribute('data-be-style-reader');
            $element->setAttribute('data-be-style-reader', '');
            $match = CssSelectorMatcher::matches($element, $parsed);
            if ($hadMarker) $element->setAttribute('data-be-style-reader', $marker);
            else $element->removeAttribute('data-be-style-reader');
        }
        $reads = $match['supported'] ? $match['matches'] : null;
        if (null !== $key) {
            if (count($this->styleReaderMemo) >= self::STYLE_MEMO_ENTRIES) unset($this->styleReaderMemo[array_key_first($this->styleReaderMemo)]);
            $this->styleReaderMemo[$key] = $reads;
        }
        return $reads;
    }

    /** The selector's last compound, after its final combinator. */
    public static function subjectCompound(string $selector): string
    {
        return CssSelectorTokenizer::tokenize(trim($selector))['rightmost_compound'];
    }

    /**
     * Class, id and type tokens in a selector's subject compound, and the
     * classes it excludes with a simple `:not(.class…)`. Tokens are empty when
     * the subject has none (universal or attribute-only); null when the
     * selector targets a pseudo-element rather than the element itself.
     *
     * @return array{tokens:list<string>,negated:list<string>}|null
     */
    public static function subjectTokens(string $selector): ?array
    {
        // A pseudo-element subject styles that pseudo-element, never the
        // element itself (`_::-webkit-full-page-media` included).
        if (1 === preg_match('/(?:::[\w-]+(?:\([^()]*\))?|:(?:before|after|first-line|first-letter))\s*$/i', trim($selector))) return null;
        $compound = self::subjectCompound($selector);
        $negated = array();
        $compound = (string) preg_replace_callback('/:not\(\s*((?:\.(?:\\\\.|[\w-])+)+)\s*\)/', static function (array $match) use (&$negated): string {
            if (preg_match_all('/\.((?:\\\\.|[\w-])+)/', $match[1], $classes) && 1 === count($classes[1])) $negated[] = 'class:' . stripslashes($classes[1][0]);
            return '';
        }, $compound);
        $tokens = array();
        if (1 === preg_match(self::TYPE_SELECTOR, $compound, $match)) $tokens[] = 'tag:' . strtolower($match[1]);
        if (preg_match_all('/\.((?:\\\\.|[\w-])+)/', $compound, $matches)) foreach ($matches[1] as $class) $tokens[] = 'class:' . stripslashes($class);
        if (preg_match_all('/#((?:\\\\.|[\w-])+)/', $compound, $matches)) foreach ($matches[1] as $id) $tokens[] = 'id:' . stripslashes($id);
        return array('tokens' => $tokens, 'negated' => $negated);
    }

    /**
     * Attributes a selector's subject compound requires by presence or exact
     * value, lowercased, outside functional pseudo-classes. Other operators
     * (`^=`, `*=`, …) are not listed, so they never rule an element out.
     *
     * @return list<array{0:string,1:string|null}>
     */
    private static function subjectAttributes(string $selector): array
    {
        $compound = (string) preg_replace('/:[\w-]+(\((?:[^()]++|(?1))*\))/', '', self::subjectCompound($selector));
        $attributes = array();
        if (preg_match_all('/\[\s*([\w-]+)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([\w-]+))\s*(?:[is]\s*)?)?\]/i', $compound, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) $attributes[] = array(strtolower($match[1]), isset($match[2]) ? strtolower(stripslashes($match[2] . ($match[3] ?? '') . ($match[4] ?? ''))) : null);
        }
        return $attributes;
    }

    /**
     * What a selector's subject compound requires of the class attribute's
     * text (`[class^="w-icon-"]`, `[class*=" w-icon-"]`), one entry per
     * predicate: the lowercased words the text has to contain, and the
     * classes that satisfy the predicate instead, in the form
     * ClassAttributeSelectorProjection gives it (`:is([class^="…"],.a)`).
     * Other functional pseudo-classes and escaped values are not read, so
     * they never rule an element out.
     *
     * @return list<array{words:list<string>,classes:list<string>}>
     */
    private static function subjectClassText(string $selector): array
    {
        $attribute = '\[\s*class\s*[*^$~|]?=\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\'|([\w-]+))\s*(?:[is]\s*)?\]';
        $predicates = array();
        $read = static function (string $value, string $classes) use (&$predicates): void {
            preg_match_all('/\.((?:\\\\.|[\w-])+)/', $classes, $names);
            $predicates[] = array(
                'words' => preg_split('/\s+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: array(),
                'classes' => array_map(static fn(string $name): string => 'class:' . stripslashes($name), $names[1]),
            );
        };
        $compound = ClassAttributeSelectorProjection::withoutEngineFree(self::subjectCompound($selector));
        $compound = (string) preg_replace_callback('/:[\w-]+(\((?:[^()]++|(?1))*\))/', static function (array $pseudo) use ($attribute, $read): string {
            if (1 === preg_match('/^:is\(\s*' . $attribute . '((?:\s*,\s*\.(?:\\\\.|[\w-])+)*)\s*\)$/i', $pseudo[0], $match)) $read($match[1] . $match[2] . $match[3], $match[4]);
            return '';
        }, $compound);
        if (preg_match_all('/' . $attribute . '/i', $compound, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) $read($match[1] . ($match[2] ?? '') . ($match[3] ?? ''), '');
        }
        return $predicates;
    }

    /**
     * Whether an element with these classes, in any order, can satisfy every
     * class text predicate. No class name holds a space, so each word has to
     * stand inside one class.
     *
     * @param list<array{words:list<string>,classes:list<string>}> $predicates
     * @param array<string,true> $tokens
     */
    private static function classTextMayMatch(array $predicates, array $tokens): bool
    {
        if (array() === $predicates) return true;
        $classes = strtolower(implode(' ', array_map(static fn(string $token): string => substr($token, 6), array_filter(array_map('strval', array_keys($tokens)), static fn(string $token): bool => str_starts_with($token, 'class:')))));
        foreach ($predicates as $predicate) {
            if (array() !== array_intersect_key(array_flip($predicate['classes']), $tokens)) continue;
            foreach ($predicate['words'] as $word) if (!str_contains($classes, $word)) return false;
        }
        return true;
    }

    /** @return array<string,true> */
    public function tagTokens(string $html, string $classes, bool $startTagKnown = false): array
    {
        $tokens = array();
        if (1 === preg_match('/^<([a-z][a-z0-9-]*)/i', $html, $match)) $tokens['tag:' . strtolower($match[1])] = true;
        foreach (preg_split('/\s+/', trim($classes)) ?: array() as $class) if ('' !== $class) $tokens['class:' . $class] = true;
        $id = PresetMarkup::attribute($html, 'id');
        if (null !== $id && '' !== $id) $tokens['id:' . $id] = true;
        // Attributes come from the element's own start tag only, and only
        // when that tag is the authored one and parses completely.
        $attributes = $startTagKnown && 1 === preg_match('/^<[a-z][a-z0-9-]*((?:\s+[^\s"\'>\/=]+="[^"]*")*)\s*\/?>/i', $html, $match) ? PresetMarkup::tagAttributes($match[1]) : null;
        if (null !== $attributes) {
            $tokens[self::KNOWN_ATTRIBUTES] = true;
            foreach ($attributes as $name => $value) $tokens['attr:' . $name] = $tokens['attr:' . $name . '=' . strtolower($value)] = true;
        }
        return $tokens;
    }

    /** The author's classes on a block, sorted, without the ones WordPress or the engine add. */
    public static function authoredClassKey(string $className): string
    {
        $classes = array_values(array_unique(array_filter(preg_split('/\s+/', trim($className)) ?: array(), static fn(string $class): bool => '' !== $class && 1 !== preg_match(self::GENERATED_CLASS, $class))));
        sort($classes, SORT_STRING);
        return implode(' ', $classes);
    }

    /**
     * Combine every document's class-list observations. A property keeps its
     * observation only when every element with the class list, on every
     * document, made the same one; otherwise it is `!`. Absence counts as an
     * observation, so a value only some of those elements declare is not
     * bound.
     *
     * @param array<string,array<string,mixed>> $usageBySource
     * @return array<string,array<string,string>>
     */
    public static function mergeClassStyles(array $usageBySource): array
    {
        ksort($usageBySource, SORT_STRING);
        $observations = array();
        foreach ($usageBySource as $usage) {
            foreach (ArrayField::array($usage, 'class_styles') as $row) {
                $key = self::authoredClassKey((string) ($row['classes'] ?? ''));
                if ('' === $key) continue;
                $undeclared = array() === ArrayField::array($row, 'properties');
                foreach (self::CLASS_STYLE_PROPERTIES as $property) {
                    // Text colour is bound per document where documents
                    // disagree. A page that declares nothing for the class
                    // list must not split chrome it shares with one that does.
                    if ($undeclared && 'color' === $property) continue;
                    foreach ((array) ($row['properties'][$property] ?? array('')) as $observation) $observations[$key][$property][(string) $observation] = true;
                }
            }
        }
        ksort($observations, SORT_STRING);
        $merged = array();
        foreach ($observations as $key => $properties) {
            $merged[(string) $key] = array();
            foreach ($properties as $property => $values) {
                if (array('' => true) === $values) continue;
                $merged[(string) $key][$property] = 1 === count($values) ? (string) array_key_first($values) : '!';
            }
        }
        return $merged;
    }

    /** @return list<string> */
    public static function families(string $properties): array
    {
        $families = array();
        foreach (preg_split('/\s+/', strtolower(trim($properties))) ?: array() as $property) {
            if ('color' === $property) $families['color'] = true;
            elseif ('background' === $property || 'background-color' === $property) $families['background'] = true;
            elseif ('border' === $property || 'border-color' === $property || preg_match('/^border-(?:top|right|bottom|left)(?:-color)?$/', $property)) $families['border-color'] = true;
            elseif ('font' === $property) $families['font-size'] = $families['font-family'] = true;
            elseif ('font-size' === $property || 'font-family' === $property) $families[$property] = true;
            else foreach (array('padding', 'margin') as $family) if ($property === $family || str_starts_with($property, $family . '-')) $families[$family] = true;
        }
        return array_keys($families);
    }

    /**
     * The colour a `border` shorthand sets (`1px solid #e0ddd7`), or the
     * shorthand itself when no single component parses as a colour, which no
     * literal then matches. A shorthand without a colour sets `currentcolor`.
     */
    private static function borderShorthandColor(string $value): string
    {
        $colors = array();
        foreach (preg_split('/\s+(?![^()]*\))/', trim($value)) ?: array() as $part) {
            if (null !== CssColor::parse($part) || 'currentcolor' === strtolower($part)) $colors[] = $part;
        }
        if (1 === count($colors)) return $colors[0];
        return array() === $colors ? 'currentcolor' : $value;
    }
}
