<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Contract;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/** Shared producer contract. Evidence is observational, never a conversion directive. */
final class BoxTree
{
    /** Static-site-importer still reads this schema in its sidecar fixtures. */
    public const SCHEMA = 'blocks-engine/box-tree/v2';

    /**
     * Compact sidecars: each viewport's
     * `used_styles`, and each `pseudo.*.used_styles`, is an integer index into
     * the top-level `styles` array.
     */
    public const SCHEMA_V3 = 'blocks-engine/box-tree/v3';

    /**
     * The normalized-file field that carries the SHA-256 of a document's
     * original artifact bytes, taken at intake before any normalizer or
     * projector rewrites the document. A sidecar's `source_hash` is verified
     * against this digest only; it is set only when the artifact carries
     * sidecars.
     */
    public const INTAKE_HASH_FIELD = 'box_tree_source_hash';

    /**
     * The sidecar field a producer writes beside `source_hash`: the
     * {@see self::scriptlessHash()} of the document it observed. A host's
     * client-script policy may strip scripts from a document before intake;
     * the evidence stays bound when this digest matches the intake bytes'.
     */
    public const SCRIPTLESS_HASH_KEY = 'scriptless_source_hash';

    /** The normalized-file field that carries {@see self::scriptlessHash()} of a document's intake bytes. */
    public const INTAKE_SCRIPTLESS_HASH_FIELD = 'box_tree_scriptless_source_hash';

    /**
     * Set by the normalizer on a sidecar that belongs to one document of the
     * artifact: the path of that document. Only that document reads it.
     */
    public const SIDECAR_SOURCE_FIELD = 'box_tree_document';

    /** The optional `rule_matches` table a sidecar may carry ({@see self::ruleMatches()}). */
    public const RULE_MATCHES_SCHEMA = 'blocks-engine/rule-matches/v1';

    /**
     * Prefix of the engine class an author selector compiles to from a
     * route's {@see self::ruleMatches()} table. A route without the table
     * keeps the authored selector, and its elements carry no such class.
     */
    public const RULE_MATCH_CLASS_PREFIX = 'be-m-';

    /** Every schema {@see self::read()} accepts. */
    public const SCHEMAS = array(self::SCHEMA, self::SCHEMA_V3);

    /** Static-site-importer still reads this property list in its sidecar fixtures. */
    public const PROPERTIES = array(
        'display', 'position', 'box-sizing', 'overflow-x', 'overflow-y',
        'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'row-gap', 'column-gap',
        'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content',
        'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'order',
        'grid-template-columns', 'grid-template-rows', 'grid-auto-columns', 'grid-auto-rows', 'grid-auto-flow',
        'grid-column-start', 'grid-column-end', 'grid-row-start', 'grid-row-end', 'justify-items', 'justify-self',
        'background-color', 'background-image', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-radius',
        'outline', 'box-shadow', 'mask-image', 'mask-mode', 'filter', 'opacity', 'mix-blend-mode', 'transform', 'z-index',
        'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height',
        'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height',
        'letter-spacing', 'word-spacing', 'text-align', 'text-transform', 'text-indent',
        'text-decoration-line', 'text-decoration-color', 'text-decoration-style', 'text-shadow',
        'white-space', 'word-break', 'overflow-wrap', 'text-overflow', 'vertical-align',
        'list-style-type', 'list-style-position',
        'top', 'right', 'bottom', 'left', 'float', 'clear', 'visibility', 'aspect-ratio',
        'object-fit', 'object-position', 'transform-origin', 'clip-path', 'isolation',
        'backdrop-filter', 'pointer-events', 'cursor',
        'background-position-x', 'background-position-y', 'background-size', 'background-repeat',
        'background-clip', 'background-origin', 'background-attachment', 'background-blend-mode',
    );

    /** Static-site-importer still reads this sidecar size limit. */
    public const MAX_BYTES = 33554432;

    /** Static-site-importer still reads this capture-only identity contract. */
    public const NODE_ATTRIBUTE = 'data-blocks-engine-node-id';

    /** Static-site-importer still reads this contract to exclude capture-only identity. */
    public static function isEvidenceAttribute(string $name): bool
    {
        return self::NODE_ATTRIBUTE === strtolower($name);
    }

    /**
     * Static-site-importer still reads this contract to exclude capture-only identity.
     * @return list<\DOMAttr> Authored attributes, without capture-only identity.
     */
    public static function authoredAttributes(DOMElement $element): array
    {
        return array_values(array_filter(iterator_to_array($element->attributes), static fn (\DOMAttr $attribute): bool => ! self::isEvidenceAttribute($attribute->name)));
    }

    /** Remove capture identity from a subtree, including its root. */
    public static function removeEvidenceAttributes(\DOMNode $root): void
    {
        if ($root instanceof DOMElement) {
            foreach (iterator_to_array($root->attributes) as $attribute) {
                if (self::isEvidenceAttribute($attribute->name)) $root->removeAttributeNode($attribute);
            }
        }
        foreach ($root->childNodes as $child) self::removeEvidenceAttributes($child);
    }

    /** Static-site-importer still reads this to recognize sidecars, regardless of role. */
    public static function isSidecarPath(string $path): bool
    {
        return 1 === preg_match('~(?:^|/)box-tree/.+\.json$~D', $path);
    }

    /**
     * The document a sidecar's own path pairs it with, or null when the
     * artifact has none: `site/box-tree/a/b.json` describes `site/a/b.html`.
     * No two sidecars pair with the same document unless it exists twice.
     *
     * @param array<string,mixed> $documents Artifact document paths as keys.
     */
    public static function pairedDocument(string $sidecarPath, array $documents): ?string
    {
        if (1 !== preg_match('~^(|.*?/)box-tree/(.+)\.json$~', $sidecarPath, $match)) return null;
        foreach (array('.html', '.htm') as $extension) {
            if (isset($documents[$match[1] . $match[2] . $extension])) return $match[1] . $match[2] . $extension;
        }
        return null;
    }

    /**
     * SHA-256 of a document without the markup a client-script policy
     * strips: comments, `script` elements (start tag through end tag), and
     * `link` tags that preload script (`rel` lists `modulepreload`, or
     * `preload` with `as="script"`). None of them has a box, so removing
     * them leaves every observation of the document true. Every other byte is
     * hashed as is. Tags are found as {@see HtmlTagScanner::scan()} finds
     * them, so raw text (a script body, a style sheet) hides tag examples.
     * Producers that write {@see self::SCRIPTLESS_HASH_KEY} must remove
     * exactly these ranges.
     */
    public static function scriptlessHash(string $html): string
    {
        $ranges = array();
        foreach (array('#comment', 'script') as $name) {
            foreach (HtmlTagScanner::scan($html, $name) as $tag) $ranges[$tag['offset']] = $tag['end_offset'];
        }
        foreach (HtmlTagScanner::scan($html, 'link') as $tag) {
            $attributes = HtmlTagScanner::attributes($tag['tag']);
            $relations = preg_split('/\s+/', strtolower(trim($attributes['rel'] ?? ''))) ?: array();
            if (in_array('modulepreload', $relations, true) || (in_array('preload', $relations, true) && 'script' === strtolower(trim($attributes['as'] ?? '')))) {
                $ranges[$tag['offset']] = $tag['end_offset'];
            }
        }
        ksort($ranges);
        $kept = '';
        $cursor = 0;
        foreach ($ranges as $offset => $end) {
            if ($offset < $cursor) continue;
            $kept .= substr($html, $cursor, $offset - $cursor);
            $cursor = $end;
        }
        return hash('sha256', $kept . substr($html, $cursor));
    }

    public static function isSupportedSchema(mixed $schema): bool
    {
        return in_array($schema, self::SCHEMAS, true);
    }

    /**
     * The one contract reader for decoded sidecars. A v2 tree is returned as
     * is; a v3 tree is expanded into the v2 shape: every `used_styles` index
     * is replaced by the style object it names, the `styles` table is
     * dropped, and `schema` becomes {@see self::SCHEMA}. Any other schema, or
     * a v3 tree with a style index that names no style object, reads as null.
     *
     * @return array<string, mixed>|null
     */
    public static function read(mixed $tree): ?array
    {
        if (! is_array($tree) || ! self::isSupportedSchema($tree['schema'] ?? null)) return null;
        if (self::SCHEMA === $tree['schema']) return $tree;
        $styles = $tree['styles'] ?? null;
        if (! is_array($styles) || ! array_is_list($styles) || ! is_array($tree['nodes'] ?? null)) return null;
        foreach ($styles as $style) {
            if (! is_array($style)) return null;
        }
        $expand = static function (mixed $observation) use ($styles): mixed {
            if (! is_array($observation) || ! array_key_exists('used_styles', $observation)) return $observation;
            $index = $observation['used_styles'];
            if (! is_int($index) || ! isset($styles[$index])) return null;
            $observation['used_styles'] = $styles[$index];
            return $observation;
        };
        foreach ($tree['nodes'] as $id => $node) {
            if (! is_array($node) || ! is_array($node['viewports'] ?? null)) continue;
            foreach ($node['viewports'] as $viewport => $observation) {
                $observation = $expand($observation);
                if (null === $observation) return null;
                if (is_array($observation) && is_array($observation['pseudo'] ?? null)) {
                    foreach ($observation['pseudo'] as $pseudo => $pseudoObservation) {
                        $pseudoObservation = $expand($pseudoObservation);
                        if (null === $pseudoObservation) return null;
                        $observation['pseudo'][$pseudo] = $pseudoObservation;
                    }
                }
                $node['viewports'][$viewport] = $observation;
            }
            $tree['nodes'][$id] = $node;
        }
        unset($tree['styles']);
        $tree['schema'] = self::SCHEMA;
        return $tree;
    }

    /**
     * The sidecar's `rule_matches` table (schema {@see self::RULE_MATCHES_SCHEMA}):
     * for every author style rule, the node ids each selector of its list
     * matched in the capture browser, per captured viewport. `$tree` is a
     * sidecar as {@see self::read()} returns it. A missing table, another
     * schema, or any malformed part reads as null, so evidence is all or
     * nothing.
     *
     * Each rule is returned with its sheet's `unreadable` reason (or null),
     * and `matches` keyed by viewport: null where the rule was not in the
     * document observed at that viewport, otherwise one id list per selector.
     *
     * @param array<string, mixed>|null $tree
     * @return list<array{sheet: int, path: list<int>, selector: string, conditions: list<string>, unreadable: string|null, selectors: list<array{text: string, matched_as: string, state: list<string>, pseudo_element: string|null, unmatched_reason: string|null}>, matches: array<string, list<list<string>>|null>}>|null
     */
    public static function ruleMatches(?array $tree): ?array
    {
        $table = $tree['rule_matches'] ?? null;
        if (! is_array($table) || self::RULE_MATCHES_SCHEMA !== ($table['schema'] ?? null)) return null;
        $sheets = $table['sheets'] ?? null;
        $rules = $table['rules'] ?? null;
        $viewports = $table['viewports'] ?? null;
        if (! is_array($sheets) || ! array_is_list($sheets) || ! is_array($rules) || ! array_is_list($rules) || ! is_array($viewports) || array() === $viewports) return null;
        $unreadable = array();
        foreach ($sheets as $index => $sheet) {
            if (! is_array($sheet)) return null;
            $reason = $sheet['unreadable'] ?? null;
            if (null !== $reason && ! is_string($reason)) return null;
            $unreadable[$index] = $reason;
        }
        $read = array();
        foreach ($rules as $rule) {
            if (! is_array($rule) || ! is_int($rule['sheet'] ?? null) || ! array_key_exists($rule['sheet'], $unreadable)
                || ! is_string($rule['selector'] ?? null) || ! is_array($rule['path'] ?? null) || ! array_is_list($rule['path'])
                || ! is_array($rule['selectors'] ?? null) || ! array_is_list($rule['selectors'])) return null;
            foreach ($rule['path'] as $step) {
                if (! is_int($step) || $step < 0) return null;
            }
            $conditions = $rule['conditions'] ?? array();
            if (! is_array($conditions) || ! array_is_list($conditions)) return null;
            foreach ($conditions as $condition) {
                if (! is_string($condition)) return null;
            }
            $selectors = array();
            foreach ($rule['selectors'] as $selector) {
                if (! is_array($selector) || ! is_string($selector['text'] ?? null)) return null;
                $matchedAs = $selector['matched_as'] ?? $selector['text'];
                $state = $selector['state'] ?? array();
                $pseudo = $selector['pseudo_element'] ?? null;
                $reason = $selector['unmatched_reason'] ?? null;
                if (! is_string($matchedAs) || ! is_array($state) || ! array_is_list($state) || (null !== $pseudo && ! is_string($pseudo)) || (null !== $reason && ! is_string($reason))) return null;
                foreach ($state as $name) {
                    if (! is_string($name)) return null;
                }
                $selectors[] = array('text' => $selector['text'], 'matched_as' => $matchedAs, 'state' => $state, 'pseudo_element' => $pseudo, 'unmatched_reason' => $reason);
            }
            $read[] = array('sheet' => $rule['sheet'], 'path' => $rule['path'], 'selector' => $rule['selector'], 'conditions' => $conditions, 'unreadable' => $unreadable[$rule['sheet']], 'selectors' => $selectors, 'matches' => array());
        }
        foreach ($viewports as $name => $observed) {
            if (! is_string($name) || '' === $name || ! is_array($observed) || ! array_is_list($observed) || count($observed) !== count($read)) return null;
            foreach ($observed as $index => $matches) {
                if (null !== $matches) {
                    if (! is_array($matches) || ! array_is_list($matches) || count($matches) !== count($read[$index]['selectors'])) return null;
                    foreach ($matches as $ids) {
                        if (! is_array($ids) || ! array_is_list($ids)) return null;
                        foreach ($ids as $id) {
                            if (! self::validId($id)) return null;
                        }
                    }
                }
                $read[$index]['matches'][$name] = $matches;
            }
        }
        return $read;
    }

    /**
     * The page document's id in a node attribute value, or '' when it holds
     * none. A dialog's one copy may carry `<page id> <state id>…`: its place in
     * the page's sidecar and in the evidence of each opened state.
     */
    public static function pageNodeId(string $value): string
    {
        $id = preg_split('/\s+/', trim($value))[0] ?? '';
        return self::isStateNodeId($id) ? '' : $id;
    }

    /** The opened state's id in a node attribute value, the last of several, or '' when it holds none. */
    public static function stateNodeId(string $value): string
    {
        return (string) (array_reverse(self::stateNodeIds($value))[0] ?? '');
    }

    /**
     * Every opened state's id in a node attribute value: one copy of a dialog
     * that serves several devices names the state each of them observed.
     *
     * @return list<string>
     */
    public static function stateNodeIds(string $value): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($value)) ?: array(), self::isStateNodeId(...)));
    }

    /** Whether an id numbers a node of a captured state (`state-<hash>:n<index>`), never one of a page document. */
    public static function isStateNodeId(mixed $id): bool
    {
        return self::validId($id) && 1 === preg_match('/^state-[A-Za-z0-9._-]+:n[0-9]+$/D', (string) $id);
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && 1 === preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $id);
    }

}
