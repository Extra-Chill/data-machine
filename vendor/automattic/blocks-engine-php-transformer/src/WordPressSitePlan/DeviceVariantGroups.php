<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\DeviceVariantLowering;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Closure;
use DOMDocument;
use DOMElement;

/**
 * A device variant holding a page landmark reaches the plan as a layout
 * shell, because shared chrome pairs the variants by that wrapper. Once
 * chrome is paired and placed, a variant shell left in a page or a part is
 * written as the core/group a landmark-free variant already gets. The HTML
 * compiler lowers the wrapper itself, against the stylesheets its document
 * loads, so the group, its device class and its support rules have one owner.
 *
 * The shell stays where a group would lose something: `role`, `aria-*` and
 * other attributes a group does not save, or a `tabindex` or data attribute
 * that a stylesheet selects or a script reads. A focus style that excludes
 * `tabindex="-1"` does not select it. Captured document roots belong
 * to {@see DeviceDocumentGroups}.
 */
final class DeviceVariantGroups
{
    private const RUNTIME_ATTRIBUTES = 'blocksEngineRuntimeAttributes';
    private const VARIANT_ATTRIBUTES = array(CaptureEvidence::DEVICE_ONLY, CaptureEvidence::DEVICE_HIDE);
    private const SUPPORT_PLACEMENTS = array('before-author', 'after-author');

    private readonly DeviceVariantLowering $lowering;
    private readonly CssStylesheetTransformer $stylesheets;
    private readonly string $boundMarkup;
    private readonly bool $selectsDocument;
    /** @var list<string> */
    private readonly array $assetScripts;

    /** @var array<string,array{opening:string,closing:string,css:array<string,string>}|null> */
    private array $lowered = array();
    /** @var array<string,string> */
    private array $sourceStylesheets = array();
    /** @var array<string,list<string>> */
    private array $attributeSelectors = array();
    /** @var array<string,array{placement:string,content:string,scopes:array<string,array<string,mixed>>}> */
    private array $support = array();

    /**
     * @param array<int,array<string,mixed>> $assets
     * @param mixed $runtimeBindings Declarations and records whose block markup must keep matching the documents.
     * @param list<string> $islandScripts
     * @param Closure(string,string):string $bindPresets
     */
    private function __construct(private readonly array $assets, mixed $runtimeBindings, private readonly array $islandScripts, private readonly Closure $bindPresets)
    {
        $this->lowering = new DeviceVariantLowering();
        $this->stylesheets = new CssStylesheetTransformer();
        $bound = '';
        if (is_array($runtimeBindings)) array_walk_recursive($runtimeBindings, static function (mixed $value) use (&$bound): void {
            if (is_string($value) && str_contains($value, '/layout-shell ')) $bound .= $value . "\n";
        });
        $this->boundMarkup = $bound;
        $this->assetScripts = array_values(array_column(array_filter($assets, static fn(array $asset): bool => 'js' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null)), 'content'));
        // The live document gate, not a viewport, shows the variants.
        $this->selectsDocument = array() !== array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'engine-support' !== ($asset['source'] ?? null) && str_contains((string) ($asset['content'] ?? ''), CaptureEvidence::SELECTED_DOCUMENT));
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,mixed> $runtimeIslandPackage Scripts a runtime island carries instead of an asset.
     * @param Closure(string,string):string $bindPresets Binds one block's markup to the presets of a source document.
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,assets:array<int,array<string,mixed>>}
     */
    public static function project(array $pages, array $parts, array $assets, mixed $runtimeBindings, array $runtimeIslandPackage, Closure $bindPresets): array
    {
        $holdsVariant = static fn(array $document): bool => self::mayHoldVariant((string) ($document['canonical_block_markup'] ?? ''));
        if (array() === array_filter($pages, $holdsVariant) && array() === array_filter($parts, $holdsVariant)) return array('pages' => $pages, 'parts' => $parts, 'assets' => $assets);
        $islandScripts = array();
        foreach ($runtimeIslandPackage['islands'] ?? array() as $island) foreach ($island['scripts'] ?? array() as $script) {
            if ('drop' !== ($island['disposition'] ?? null) && 'telemetry' !== ($script['role'] ?? null) && is_string($script['content'] ?? null)) $islandScripts[] = $script['content'];
        }
        $run = new self($assets, $runtimeBindings, $islandScripts, $bindPresets);
        foreach ($pages as $index => $page) $pages[$index] = $run->document($page, array((string) $page['source_path']), PageStylesheets::documentScope($page));
        foreach ($parts as $index => $part) {
            $sources = array_values(array_filter(array_map('strval', array_keys(is_array($part['provenance']['sources'] ?? null) ? $part['provenance']['sources'] : array())), static fn(string $source): bool => in_array($source, array_column($pages, 'source_path'), true)));
            // Any template may render a part, so its rules load everywhere.
            $parts[$index] = $run->document($part, array() === $sources ? array_column($pages, 'source_path') : $sources, array('kind' => 'global'));
        }
        return array('pages' => $pages, 'parts' => $parts, 'assets' => array_merge($assets, $run->supportAssets($assets)));
    }

    private static function mayHoldVariant(string $markup): bool
    {
        return str_contains($markup, '/layout-shell ') && (str_contains($markup, CaptureEvidence::DEVICE_ONLY) || str_contains($markup, CaptureEvidence::DEVICE_HIDE));
    }

    /**
     * @param array<string,mixed> $document
     * @param list<string> $sources Source documents whose stylesheets dress the markup.
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    private function document(array $document, array $sources, array $scope): array
    {
        $markup = $document['canonical_block_markup'] ?? null;
        if (!is_string($markup) || !self::mayHoldVariant($markup)) return $document;
        $edits = array();
        $stack = array();
        foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
            if ($token['self_closing']) continue;
            if (!$token['closing']) {
                $stack[] = $token + array('shell' => self::shell($markup, $token));
                continue;
            }
            $open = array_pop($stack);
            if (!is_array($open) || null === $open['shell']) continue;
            $shell = $open['shell'];
            $contentStart = $open['offset'] + $shell['length'];
            $closing = implode('', array_map(static fn(array $wrapper): string => '</' . $wrapper['tagName'] . '>', array_reverse($shell['wrappers'])));
            $contentEnd = $token['offset'] - strlen($closing);
            if ($contentEnd < $contentStart || substr($markup, $contentEnd, strlen($closing)) !== $closing || str_contains($this->boundMarkup, $open['token'])) continue;
            $group = $this->group($shell, '' === trim(substr($markup, $contentStart, $contentEnd - $contentStart)), $sources);
            if (null === $group) continue;
            $edits[] = array($open['offset'], $shell['length'], $group['opening']);
            $edits[] = array($contentEnd, strlen($closing) + strlen($token['token']), $group['closing']);
            foreach ($group['css'] as $placement => $content) {
                $key = $placement . "\0" . $content;
                $this->support[$key] ??= array('placement' => $placement, 'content' => $content, 'scopes' => array());
                $this->support[$key]['scopes'][(string) json_encode($scope)] = $scope;
            }
        }
        if (array() === $edits) return $document;
        usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
        $document['canonical_block_markup'] = $markup;
        if (isset($document['content_hash'])) $document['content_hash'] = WordPressSitePlan::contentHash($markup);
        return $document;
    }

    /**
     * A layout shell with a device variant among its wrappers, or null.
     *
     * @param array{token:string,offset:int,name:string,attributes:string} $token
     * @return array{wrappers:list<array{tagName:string,attributes:array<string,mixed>}>,metadata:array<string,mixed>,length:int}|null
     */
    private static function shell(string $markup, array $token): ?array
    {
        if (!str_ends_with($token['name'], '/layout-shell') || !self::mayHoldVariant($token['token'])) return null;
        $attrs = json_decode($token['attributes'], true);
        if (!is_array($attrs) || array() !== array_diff(array_keys($attrs), array('wrappers', 'metadata', 'className')) || !is_array($attrs['wrappers'] ?? null)) return null;
        // The outer wrapper restates the shell's own classes; one it lacks would be lost.
        if (array() !== array_diff(self::classes($attrs['className'] ?? ''), self::classes($attrs['wrappers'][0]['attributes']['class'] ?? ''))) return null;
        $variant = false;
        $wrappers = array();
        $openings = '';
        foreach ($attrs['wrappers'] as $wrapper) {
            $tagName = $wrapper['tagName'] ?? null;
            $attributes = $wrapper['attributes'] ?? array();
            if (!is_string($tagName) || 1 !== preg_match('/^[a-z][a-z0-9]*$/D', $tagName) || !is_array($attributes)) return null;
            if (array() !== array_intersect_key($attributes, array_flip(DeviceDocumentGroups::GATE_ATTRIBUTES))) return null;
            $variant = $variant || array() !== array_intersect_key($attributes, array_flip(self::VARIANT_ATTRIBUTES));
            $wrappers[] = array('tagName' => $tagName, 'attributes' => $attributes);
            $openings .= '<' . $tagName . '\b(?:[^>"]|"[^"]*")*>';
        }
        // The shell's wrapper openings follow its comment verbatim.
        if (!$variant || 1 !== preg_match('/\G' . $openings . '/', $markup, $opening, 0, $token['offset'] + strlen($token['token']))) return null;
        return array('wrappers' => $wrappers, 'metadata' => is_array($attrs['metadata'] ?? null) ? $attrs['metadata'] : array(), 'length' => strlen($token['token']) + strlen($opening[0]));
    }

    /** @return list<string> */
    private static function classes(mixed $value): array
    {
        return is_string($value) ? (preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array();
    }

    /**
     * The groups standing for a shell's wrappers, or null when any of them
     * carries something a group would lose.
     *
     * @param array{wrappers:list<array{tagName:string,attributes:array<string,mixed>}>,metadata:array<string,mixed>,length:int} $shell
     * @param list<string> $sources
     * @return array{opening:string,closing:string,css:array<string,string>}|null
     */
    private function group(array $shell, bool $empty, array $sources): ?array
    {
        $key = hash('sha256', (string) json_encode(array($shell['wrappers'], $shell['metadata'], $empty, $sources), JSON_INVALID_UTF8_SUBSTITUTE));
        if (array_key_exists($key, $this->lowered)) return $this->lowered[$key];
        $this->lowered[$key] = null;
        $carried = is_array($shell['metadata'][self::RUNTIME_ATTRIBUTES] ?? null) ? $shell['metadata'][self::RUNTIME_ATTRIBUTES] : array();
        $css = $this->stylesheetOf($sources);
        foreach ($shell['wrappers'] as $wrapper) if ($this->needsShell($wrapper, $carried, $css)) return null;
        $group = array('opening' => '', 'closing' => '', 'css' => array());
        $last = array_key_last($shell['wrappers']);
        foreach ($shell['wrappers'] as $index => $wrapper) {
            $lowered = $this->lower($wrapper, $empty && $index === $last, 0 === $index ? $shell['metadata'] : array(), $css, $sources[0] ?? '');
            if (null === $lowered) return null;
            $group['opening'] .= $lowered['opening'];
            $group['closing'] = $lowered['closing'] . $group['closing'];
            foreach ($lowered['css'] as $placement => $content) $group['css'][$placement] = isset($group['css'][$placement]) ? $group['css'][$placement] . "\n" . $content : $content;
        }
        return $this->lowered[$key] = $group;
    }

    /**
     * The compiler's own lowering of one wrapper around placeholder content.
     *
     * @param array{tagName:string,attributes:array<string,mixed>} $wrapper
     * @param array<string,mixed> $metadata
     * @return array{opening:string,closing:string,css:array<string,string>}|null
     */
    private function lower(array $wrapper, bool $empty, array $metadata, string $css, string $source): ?array
    {
        $attributes = array_intersect_key($wrapper['attributes'], array_flip(array_merge(array('class', 'id', 'style'), self::VARIANT_ATTRIBUTES)));
        ['markup' => $markup, 'assets' => $assets] = $this->lowering->lower($wrapper['tagName'], $attributes, $empty, $css, $this->selectsDocument, $source);
        $index = new BlockMarkupIndex($markup);
        $tokens = $index->tokens();
        // An empty wrapper that paints nothing, or whose background became an
        // image block, has no lowering as a bare group: take the filled one.
        if ($empty && 2 !== count($tokens)) return $this->lower($wrapper, false, $metadata, $css, $source);
        if (1 !== count($index->topLevel()) || 'group' !== ($tokens[0]['name'] ?? null) || $tokens[0]['self_closing']) return null;
        $attrs = json_decode('' === $tokens[0]['attributes'] ? '{}' : $tokens[0]['attributes'], true);
        if (!is_array($attrs) || $wrapper['tagName'] !== ($attrs['tagName'] ?? 'div') || !self::carriesVariant($wrapper['attributes'], $attrs)) return null;
        if (array() !== $metadata) $attrs['metadata'] = array_replace_recursive(is_array($attrs['metadata'] ?? null) ? $attrs['metadata'] : array(), $metadata);
        $end = $tokens[array_key_last($tokens)];
        $closing = '</' . $wrapper['tagName'] . '>';
        $openingEnd = $tokens[1]['closing'] ? $tokens[1]['offset'] - strlen($closing) : $tokens[1]['offset'];
        $element = substr($markup, strlen($tokens[0]['token']), $openingEnd - strlen($tokens[0]['token']));
        $className = (string) ($attrs['className'] ?? '');
        // Converting the wrapper drops the marker classes its author rules were
        // rewritten to select by.
        $dropped = array_diff(self::classes($wrapper['attributes']['class'] ?? ''), self::classes($className));
        // The content reads custom properties its wrapper states inline. The
        // wrapper is lowered without that content, so nothing there reads them,
        // and a block has no attribute for them.
        $properties = self::customProperties((string) ($wrapper['attributes']['style'] ?? ''));
        if (null === $properties) return null;
        if ('' !== $properties) $dropped[] = self::CUSTOM_PROPERTIES_CLASS_PREFIX . substr(hash('sha256', $properties), 0, 12);
        if (array() !== $dropped) {
            $attrs['className'] = trim($className . ' ' . implode(' ', $dropped));
            $added = htmlspecialchars(implode(' ', $dropped), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $element = (string) preg_replace_callback('/ class="[^"]*(?=")/', static fn(array $match): string => $match[0] . ' ' . $added, $element, 1);
        }
        $opening = '<!-- wp:group ' . BlockAttributes::encode($attrs) . ' -->' . $element;
        $bound = ($this->bindPresets)($opening . $closing . $end['token'], $source);
        if (!str_ends_with($bound, $closing . $end['token'])) return null;
        return array(
            'opening' => substr($bound, 0, -strlen($closing . $end['token'])),
            'closing' => $closing . $end['token'],
            'css' => self::withCustomProperties($this->supportRules($assets, $className), $properties),
        );
    }

    private const CUSTOM_PROPERTIES_CLASS_PREFIX = 'blocks-engine-device-variant-properties-';

    /** The custom properties of an inline style as declarations, or null when one cannot stand in a stylesheet. */
    private static function customProperties(string $style): ?string
    {
        $declarations = '';
        foreach (CssRuleAnalyzer::declarationList($style) as ['name' => $name, 'value' => $value]) {
            if (!str_starts_with($name, '--')) continue;
            if (1 !== preg_match('/^--[\w-]+$/D', $name) || 1 === preg_match('/[{}<;]/', $value)) return null;
            $declarations .= $name . ':' . trim($value) . ';';
        }
        return $declarations;
    }

    /**
     * @param array<string,string> $css
     * @return array<string,string>
     */
    private static function withCustomProperties(array $css, string $properties): array
    {
        if ('' === $properties) return $css;
        $class = '.' . self::CUSTOM_PROPERTIES_CLASS_PREFIX . substr(hash('sha256', $properties), 0, 12);
        // The style attribute outranked every author rule but an important one, rules with ids too.
        $outranks = str_repeat(':not(#be-i-0)', 4);
        $css['after-author'] = (isset($css['after-author']) ? $css['after-author'] . "\n" : '') . $class . $outranks . '{' . rtrim($properties, ';') . '}';
        return $css;
    }

    /**
     * @param array<string,mixed> $attributes
     * @param array<string,mixed> $attrs
     */
    private static function carriesVariant(array $attributes, array $attrs): bool
    {
        if (array() === array_intersect_key($attributes, array_flip(self::VARIANT_ATTRIBUTES))) return true;
        return isset($attrs['metadata']['blockVisibility']['viewport'])
            || 1 === preg_match('/(?:^|\s)(?:' . preg_quote(EngineMarker::DEVICE_ONLY_CLASS_PREFIX, '/') . '|' . preg_quote(EngineMarker::DEVICE_HIDE_CLASS_PREFIX, '/') . ')/', (string) ($attrs['className'] ?? ''));
    }

    /**
     * The generated rules that name one of the group's classes. The rest
     * dress the document or the placeholder, which the plan already owns.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,string>
     */
    private function supportRules(array $assets, string $className): array
    {
        $classes = preg_split('/\s+/', trim($className), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if (array() === $classes) return array();
        $pattern = '/\.(?:' . implode('|', array_map(static fn(string $class): string => preg_quote($class, '/'), $classes)) . ')(?![\w-])/';
        $rules = array();
        foreach ($assets as $asset) {
            $placement = $asset['stylesheet_placement'] ?? null;
            if ('engine-support' !== ($asset['source'] ?? null) || !in_array($placement, self::SUPPORT_PLACEMENTS, true) || !is_string($asset['content'] ?? null)) continue;
            $content = trim($this->stylesheets->transform($asset['content'], static fn(string $prelude): string|array => 1 === preg_match($pattern, $prelude) ? $prelude : array()));
            if ('' !== $content) $rules[$placement] = isset($rules[$placement]) ? $rules[$placement] . "\n" . $content : $content;
        }
        return $rules;
    }

    /**
     * @param array{tagName:string,attributes:array<string,mixed>} $wrapper
     * @param array<string,mixed> $carried Attributes the block metadata renders back.
     */
    private function needsShell(array $wrapper, array $carried, string $css): bool
    {
        foreach (array_diff_key($wrapper['attributes'], array_flip(array_merge(array('class', 'id', 'style'), self::VARIANT_ATTRIBUTES))) as $name => $value) {
            $name = strtolower((string) $name);
            if (str_starts_with($name, 'data-blocks-engine-')) {
                if (!array_key_exists($name, $carried)) return true;
                continue;
            }
            if (!str_starts_with($name, 'data-') && ('tabindex' !== $name || '-1' !== trim((string) $value))) return true;
            if ($this->stylesheetReads($css, $wrapper, $name) || $this->scriptReads($wrapper, $name)) return true;
        }
        return false;
    }

    /** @param array{tagName:string,attributes:array<string,mixed>} $wrapper */
    private function stylesheetReads(string $css, array $wrapper, string $attribute): bool
    {
        $key = $attribute . "\0" . hash('xxh128', $css);
        if (!isset($this->attributeSelectors[$key])) {
            $selectors = array();
            if (false !== stripos($css, $attribute)) $this->stylesheets->visitStyleRules($css, static function (string $prelude) use ($attribute, &$selectors): void {
                if (false === stripos($prelude, $attribute)) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) if (1 === preg_match('/\[\s*' . preg_quote($attribute, '/') . '(?![\w-])/i', $selector)) $selectors[trim($selector)] = true;
            });
            $this->attributeSelectors[$key] = array_map('strval', array_keys($selectors));
        }
        $with = self::element($wrapper);
        $without = self::element($wrapper);
        $without->removeAttribute($attribute);
        foreach ($this->attributeSelectors[$key] as $selector) {
            if ('tabindex' === $attribute && self::focusExcludes($selector, $with)) continue;
            // Generated content is drawn by the element before it.
            $parsed = CssSelectorMatcher::pseudoElementHost($selector)['parsed'] ?? CssSelectorMatcher::parse($selector);
            // Position and nested relations need the live tree: assume a match.
            if (!$parsed['supported'] || 1 === preg_match('/:[\w-]*(?:child|of-type)\b|\((?:[^()]*[\s>+~])[^()]*\[/i', $selector)) return true;
            foreach ($parsed['compounds'] as $compound) {
                $subject = array('supported' => true, 'compounds' => array($compound), 'combinators' => array());
                if (CssSelectorMatcher::matches($with, $subject) !== CssSelectorMatcher::matches($without, $subject)) return true;
            }
        }
        return false;
    }

    /**
     * Whether a selector reads `tabindex` only to keep a focus style off the
     * wrapper: `:focus:not([tabindex="-1"])`. The `:not()` excludes the shell,
     * and the group cannot take focus, so the rule reaches neither.
     */
    private static function focusExcludes(string $selector, DOMElement $wrapper): bool
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if (!$tokens['supported']) return false;
        $reads = static fn(string $css): bool => 1 === preg_match('/\[\s*tabindex(?![\w-])/i', $css);
        $excluded = false;
        foreach ($tokens['compounds'] as $compound) {
            if (!$reads($compound)) continue;
            $excludes = false;
            // Escapes and strings are skipped, functional pseudo-classes read whole.
            $rest = (string) preg_replace_callback(
                '/(?<inert>\\\\.|"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|(?<name>:[\w-]+)?(?<argument>\((?:[^()"\'\\\\]|(?&inert)|(?&argument))*+\))/s',
                static function (array $part) use ($wrapper, $reads, &$excludes): string {
                    if ('' !== $part['inert'] || !$reads($part['argument'])) return '';
                    if (':not' !== strtolower($part['name']) || 1 !== preg_match('/^\(\s*(\[[^\[\]]*\])\s*\)$/', $part['argument'], $condition)) return $part[0];
                    $match = CssSelectorMatcher::matches($wrapper, CssSelectorMatcher::parse($condition[1]));
                    if (!$match['supported'] || !$match['matches']) return $part[0];
                    $excludes = true;
                    return '';
                },
                $compound
            );
            if (!$excludes || $reads($rest) || 1 !== preg_match('/(?<!:):focus(?:-visible)?(?![\w-])/i', $rest)) return false;
            $excluded = true;
        }
        return $excluded;
    }

    /** @param array{tagName:string,attributes:array<string,mixed>} $wrapper */
    private static function element(array $wrapper): DOMElement
    {
        $document = new DOMDocument();
        $element = $document->createElement($wrapper['tagName']);
        foreach ($wrapper['attributes'] as $name => $value) $element->setAttribute((string) $name, (string) $value);
        $document->appendChild($element);
        return $element;
    }

    /**
     * A data attribute is read where a script names it. `tabindex` matters
     * where a script that moves focus also names the element.
     *
     * @param array{tagName:string,attributes:array<string,mixed>} $wrapper
     */
    private function scriptReads(array $wrapper, string $attribute): bool
    {
        $names = array($attribute);
        if (str_starts_with($attribute, 'data-')) $names[] = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', substr($attribute, 5)))));
        $named = '/(?<![\w-])(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $names)) . ')(?![\w-])/i';
        $identities = array_filter(array_merge(array((string) ($wrapper['attributes']['id'] ?? '')), preg_split('/\s+/', (string) ($wrapper['attributes']['class'] ?? '')) ?: array()), static fn(string $identity): bool => '' !== $identity);
        $addressed = '/(?<![\w-])(?:' . implode('|', array_map(static fn(string $identity): string => preg_quote($identity, '/'), $identities)) . ')(?![\w-])/';
        foreach (array_merge($this->islandScripts, $this->assetScripts) as $script) {
            if ('tabindex' === $attribute) {
                if (array() !== $identities && 1 === preg_match('/tabindex|\bfocus\s*\(/i', $script) && 1 === preg_match($addressed, $script)) return true;
            } elseif (1 === preg_match($named, $script)) return true;
        }
        return false;
    }

    /**
     * The author stylesheets the documents load, in order. The capture's own
     * visibility rules are not among them: the device class replaces those.
     *
     * @param list<string> $sources
     */
    private function stylesheetOf(array $sources): string
    {
        $key = implode("\0", $sources);
        if (isset($this->sourceStylesheets[$key])) return $this->sourceStylesheets[$key];
        $stylesheets = array();
        foreach ($this->assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || in_array($asset['source'] ?? null, array('engine-support', 'editor-static-state', 'wordpress-compat'), true)) continue;
            $scopes = $asset['scopes'] ?? array(array('kind' => 'global'));
            if (array() === array_filter($scopes, static fn(array $scope): bool => 'global' === ($scope['kind'] ?? null) || in_array($scope['source_path'] ?? null, $sources, true))) continue;
            $content = $asset['content'];
            if (str_contains($content, CaptureEvidence::SELECTED_DOCUMENT)) {
                $content = $this->stylesheets->transform($content, static fn(string $prelude): string|array => str_contains($prelude, CaptureEvidence::SELECTED_DOCUMENT) && (str_contains($prelude, CaptureEvidence::DEVICE_ONLY) || str_contains($prelude, CaptureEvidence::DEVICE_HIDE)) ? array() : $prelude);
            }
            $media = trim((string) ($asset['media'] ?? ''));
            $stylesheets[] = '' === $media || 'all' === $media ? $content : '@media ' . $media . '{' . $content . '}';
        }
        return $this->sourceStylesheets[$key] = implode("\n", $stylesheets);
    }

    /**
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,mixed>>
     */
    private function supportAssets(array $assets): array
    {
        $compiled = array();
        $scopes = array();
        $targets = array_fill_keys(array_column($assets, 'target_path'), true);
        foreach ($this->support as $support) {
            $hash = hash('sha256', $support['content']);
            $path = 'assets/css/engine-support-device-variant-' . $support['placement'] . '-' . substr($hash, 0, 16) . '.css';
            if (isset($targets['assets/' . $path])) continue;
            $compiled[] = array('source' => 'engine-support', 'path' => $path, 'target_path' => $path, 'kind' => 'css', 'role' => 'stylesheet', 'stylesheet_placement' => $support['placement'], 'stylesheet_target' => 'both', 'mime_type' => 'text/css', 'bytes' => strlen($support['content']), 'binary' => false, 'content' => $support['content'], 'hash' => $hash);
            $global = array_filter($support['scopes'], static fn(array $scope): bool => 'global' === $scope['kind']);
            $scopes[$path] = array_values(array() === $global ? $support['scopes'] : $global);
        }
        $rows = CompiledAssets::rows($compiled, static function (array $finding): void {});
        foreach ($rows as $index => $row) $rows[$index]['scopes'] = $scopes[$row['source_path']];
        return $rows;
    }
}
