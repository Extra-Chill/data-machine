<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use DOMElement;

/**
 * The one definition of engine marker classes.
 *
 * `AuthorStyleAnalysis::allocateMarker()` hands out classes shaped
 * `blocks-engine-<kind>-<seed>-<counter>`. Per-element markers take their seed
 * from the element's source context (`allocateContextMarker()`): the same
 * element under the same author CSS gets the same marker in every document, so
 * a stylesheet projected for two such documents is byte-identical, while any
 * difference a selector could observe yields a different marker. Without a
 * resolvable context the seed falls back to the compiled document. Source-tag
 * and attribute-state markers use a seed derived from the tag or the source
 * predicate they stand for.
 *
 * Control, semantic and RichText carriers also carry their kind's role class
 * and the subject classes of their source element (see subjectTagClass()). A
 * RichText carrier states its marker in its style or data attribute, not as a
 * class. Neither the role nor the subject classes are markers: both are the same on every page, so arms that only need "every
 * carrier of this kind" or "every carrier whose source matches this
 * context-free compound" name them instead of enumerating markers.
 *
 * Consumers previously each kept their own list of kinds, and the lists drifted:
 * shell identity missed `semantic`, so identical chrome compiled per page never
 * clustered into a shared template part under staged compilation. The allocator
 * now rejects any kind this class does not declare, so a new kind cannot fall
 * outside the consumers' normalization.
 */
final class EngineMarker
{
    /** Transient inline identity, consumed by script-hook projection. */
    public const SCRIPT_HOOK_INLINE = 'data-blocks-engine-script-hook-inline';

    /** Internal, collision-allocated specificity tokens; punctuation determines weight. */
    public const SPECIFICITY_PREFIXES = array(
        'specificity' => 'be-t-',
        'specificity-class' => 'be-c-',
        'specificity-id' => 'be-i-',
    );

    /**
     * `source_role` of a generated stylesheet whose rules name only engine
     * markup (no author selector), so routes that ship engine-owned styles
     * still deliver it.
     */
    public const ENGINE_OWNED_STYLESHEET_ROLE = 'engine-owned';

    /** Fixed classes shared by converted block markup and editor styles. */
    public const CSS_OWNED_GRID_CLASS = 'blocks-engine-css-owned-grid';
    public const KEPT_BUTTON_CLASS = 'blocks-engine-kept-button';
    public const EMPTY_VISUAL_GROUP_CLASS = 'blocks-engine-empty-visual-group';

    /** Block metadata marking a visual box as editable content in a structured list. */
    public const LIST_VISUAL_BOX_METADATA = 'blocksEngineListVisualBox';

    /** Compact output alias for CaptureEvidence::DEVICE_DOCUMENT. */
    public const DEVICE_SCOPE_ATTRIBUTE = 'data-be-d';

    /** Compiler-only marker for a button adopted with its wrapped native dialog. */
    public const WRAPPED_NATIVE_DIALOG_TRIGGER = 'data-blocks-engine-wrapped-native-dialog-trigger';

    /**
     * Compact only the zero-weight document gate, never authored text or
     * scripts. A gate can list several documents
     * (`:where([…="desktop"],[…="tablet"])`): each prints the alias, so each
     * alternative takes it.
     */
    public static function compactDeviceScope(string $css): string
    {
        $gate = ':where([' . CaptureEvidence::DEVICE_DOCUMENT;
        if (!str_contains($css, $gate)) return $css;
        $name = preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/');
        $listed = '/:where\(\[' . $name . '(?:="[^"]*"\](?:\s*,\s*\[' . $name . '(?==))?)*+/';
        return (new CssStylesheetTransformer())->transformStyleRules(
            $css,
            static fn (string $selector, string $body): string => (preg_replace_callback(
                $listed,
                static fn (array $match): string => str_replace('[' . CaptureEvidence::DEVICE_DOCUMENT, '[' . self::DEVICE_SCOPE_ATTRIBUTE, $match[0]),
                $selector
            ) ?? $selector) . '{' . $body . '}'
        );
    }

    /**
     * A selector with its zero-specificity device-document gates removed:
     * `:where([data-blocks-engine-capture-device-document="desktop"]) .a`
     * and its compact `data-be-d` form both become `.a`. The output document
     * still carries that gate, so it is no author scope.
     */
    public static function withoutDeviceDocumentGate(string $selector): string
    {
        $predicate = '\[\s*(?:' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '|' . preg_quote(self::DEVICE_SCOPE_ATTRIBUTE, '/') . ')\s*=\s*(?:"[^"\r\n]*"|\'[^\'\r\n]*\')\s*\]';
        return trim((string) preg_replace('/:where\(\s*' . $predicate . '(?:\s*,\s*' . $predicate . ')*\s*\)\s*/i', '', $selector));
    }

    /** Class for a device-only marker controlled by document selection rather than core viewports. */
    public const DEVICE_ONLY_CLASS_PREFIX = 'blocks-engine-device-only-';
    /** Class for a device-hide marker controlled by document selection rather than core viewports. */
    public const DEVICE_HIDE_CLASS_PREFIX = 'blocks-engine-device-hide-';
    /** Class for a disclosure only one device has: the others show its content without a toggle. */
    public const DEVICE_DISCLOSURE_CLASS_PREFIX = 'blocks-engine-device-disclosure-';
    /**
     * Prefix of the generated class that restates a dropped device copy on a
     * kept element, followed by sixteen hash digits. Only kept elements carry it.
     */
    public const DEVICE_COPY_CLASS_PREFIX = 'be-device-copy-';
    /**
     * Prefix of the classes a captured play button finds its media and covers
     * by. The runtime completes the name from the button's token, so no shipped
     * text names one in full: they keep their names and are never idle.
     */
    public const CAPTURED_MEDIA_CLASS_PREFIX = 'be-captured-media-';
    public const CORE_VIEWPORTS = array('mobile', 'tablet', 'desktop');

    /**
     * Core block visibility for an element's device markers: each viewport the element is hidden on, set to false.
     *
     * @return array<string, false>
     */
    public static function deviceViewportVisibility(DOMElement $element, bool $selectedDocument = false): array
    {
        if ($selectedDocument) return array();
        $hidden = array_intersect(self::CORE_VIEWPORTS, self::deviceHideProfiles($element));
        $only = trim($element->getAttribute(CaptureEvidence::DEVICE_ONLY));
        if (in_array($only, self::CORE_VIEWPORTS, true)) {
            $hidden = array_merge($hidden, array_diff(self::CORE_VIEWPORTS, array($only)));
        }
        return array_fill_keys(array_values(array_unique($hidden)), false);
    }

    /**
     * Classes for profiles outside core's viewports, or any profile selected by document identity.
     *
     * @return list<string>
     */
    public static function deviceVisibilityClasses(DOMElement $element, bool $selectedDocument = false): array
    {
        $classes = array();
        $only = trim($element->getAttribute(CaptureEvidence::DEVICE_ONLY));
        if (self::isDeviceClassProfile($only, $selectedDocument)) $classes[] = self::DEVICE_ONLY_CLASS_PREFIX . $only;
        foreach (self::deviceHideProfiles($element) as $hidden) {
            if (self::isDeviceClassProfile($hidden, $selectedDocument)) $classes[] = self::DEVICE_HIDE_CLASS_PREFIX . $hidden;
        }
        return $classes;
    }

    /**
     * Whether every device profile the element is tagged for can travel on a
     * native block: as core block visibility or as a device class.
     */
    public static function deviceVisibilityIsClassCarried(DOMElement $element): bool
    {
        $only = trim($element->getAttribute(CaptureEvidence::DEVICE_ONLY));
        foreach (array_merge('' === $only ? array() : array($only), self::deviceHideProfiles($element)) as $profile) {
            if (!self::isDeviceClassProfile($profile, true)) return false;
        }
        return true;
    }

    /**
     * The one device that shows an element inside a root all devices share;
     * empty when the element, or the root itself, is not split that way.
     */
    public static function onlyDeviceWithin(DOMElement $element, DOMElement $root): string
    {
        for ($node = $element; $node instanceof DOMElement && ! $node->isSameNode($root); $node = $node->parentNode) {
            $only = trim($node->getAttribute(CaptureEvidence::DEVICE_ONLY));
            if ('' !== $only) return self::isDeviceClassProfile($only, true) ? $only : '';
        }
        return '';
    }

    /** @return list<string> */
    private static function deviceHideProfiles(DOMElement $element): array
    {
        return preg_split('/\s+/', trim($element->getAttribute(CaptureEvidence::DEVICE_HIDE)), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    private static function isDeviceClassProfile(string $profile, bool $selectedDocument): bool
    {
        return 1 === preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $profile) && ($selectedDocument || ! in_array($profile, self::CORE_VIEWPORTS, true));
    }

    /** The capture's live document gate, not a profile's spelling, owns visibility. */
    public static function usesSelectedDocumentVisibility(string $html): bool
    {
        foreach (StyleTagScanner::scan($html) as $style) {
            if (array_key_exists(CaptureEvidence::DEVICE_VISIBILITY, HtmlTagScanner::attributes($style['attributes']))
                && str_contains($style['content'], CaptureEvidence::SELECTED_DOCUMENT)) return true;
        }
        return false;
    }

    public static function deviceScopeValue(DOMElement $element): string
    {
        return $element->getAttribute(self::DEVICE_SCOPE_ATTRIBUTE) ?: $element->getAttribute(CaptureEvidence::DEVICE_DOCUMENT);
    }

    /** Regex body for a collision-allocated shim of the given kind (or any kind). */
    public static function specificityPatternBody(?string $kind = null): string
    {
        $prefixes = null === $kind ? array_values(self::SPECIFICITY_PREFIXES) : array(self::SPECIFICITY_PREFIXES[$kind]);
        return '(?:' . implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes)) . ')\d+';
    }

    public static function isSpecificityShim(string $token): bool
    {
        return 1 === preg_match('/^' . self::specificityPatternBody() . '$/D', $token);
    }

    /** Fixed marker kinds. `source-<tag>` is the one parameterized kind. */
    public const DOCUMENT_KINDS = array(
        'attribute',
        'attribute-state',
        'control',
        'media-text-image',
        'native-button',
        'navigation-anchor',
        'navigation-item',
        'navigation-instance',
        'navigation-box',
        'navigation-list-box',
        'navigation-label-width',
        'navigation-artwork',
        'richtext',
        'root-child',
        'semantic',
        'table',
    );

    /**
     * Any engine identifier in emitted text, read whole. It may follow a
     * non-identifier character, `\b` in an emitted regex, or the JSON escape
     * of a quote or whitespace: markup held in a block attribute (an SVG's
     * `class=\u0022blocks-engine-...`) puts an escape digit right before it.
     */
    public const EMITTED_IDENT = '/(?:(?<![A-Za-z0-9_-])|(?<=\\\\b|\\\\[nrtf]|\\\\u0022|\\\\u0027))(?:blocks-engine-|be-)[A-Za-z0-9_-]+/';

    /** Regex body (no delimiters or anchors) matching any allocated marker. */
    public static function patternBody(): string
    {
        static $body = null;
        return $body ??= 'blocks-engine-(?:' . implode('|', array_map(static fn (string $kind): string => preg_quote($kind, '/'), self::DOCUMENT_KINDS)) . '|source-[a-z][a-z0-9-]*)-[a-f0-9]{12}-\d+';
    }

    public static function pattern(): string
    {
        return '/' . self::patternBody() . '/';
    }

    /**
     * The declared kind a marker was allocated for, or null.
     */
    public static function markerKind(string $marker): ?string
    {
        if ( ! str_starts_with($marker, 'blocks-engine-') ) {
            return null;
        }
        $body = substr($marker, strlen('blocks-engine-'));
        if ( 1 === preg_match('/^(source-[a-z][a-z0-9-]*)-[a-f0-9]{12}-\d+$/', $body, $match) ) {
            return $match[1];
        }
        foreach ( self::DOCUMENT_KINDS as $kind ) {
            if ( 1 === preg_match('/^' . preg_quote($kind, '/') . '-[a-f0-9]{12}-\d+$/', $body) ) {
                return $kind;
            }
        }
        return null;
    }

    /** Marker kinds whose every carrier also carries the kind's role class. */
    public const ROLE_KINDS = array('control', 'richtext', 'semantic');

    /**
     * Shared role class every element carrying `$marker` inherits, e.g.
     * `blocks-engine-role-control`, or '' for a kind without one. A projected
     * rule that only has to keep its authored arm off marker carriers excludes
     * them through this one constant-size class instead of enumerating each
     * per-element marker; the exclusion sits in `:not(:where())`, so it adds
     * no specificity.
     */
    public static function roleClass(string $marker): string
    {
        $kind = self::markerKind($marker);
        return null !== $kind && in_array($kind, self::ROLE_KINDS, true) ? 'blocks-engine-role-' . $kind : '';
    }

    /** @param list<string> $markers @return list<string> */
    public static function roleClasses(array $markers): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (string $marker): string => self::roleClass($marker), $markers))));
    }

    /**
     * Every carrier with subject classes also carries this class, so even a
     * universal subject (`*`) addresses only carriers that state their source;
     * a carrier withheld from subject arms keeps only its marker and role.
     */
    public const SUBJECT_BASE_CLASS = 'blocks-engine-subject';
    public const SUBJECT_TAG_PREFIX = 'blocks-engine-subject-tag-';
    public const SUBJECT_CLASS_PREFIX = 'blocks-engine-subject-class-';

    /**
     * Class restating a carrier's source tag, e.g. `blocks-engine-subject-tag-a`.
     *
     * Subject classes describe the source element a marker carrier stands for
     * by what a context-free compound (`a`, `.btn`, `a.btn`, `*`) can test: its
     * tag and its class tokens. They depend on nothing else, so they are the
     * same on every page and under any author CSS. A projected arm that has to
     * reach every carrier whose source matches such a compound names these
     * classes once instead of enumerating each carrier's per-element marker,
     * which differs on every page that has other content.
     */
    public static function subjectTagClass(string $tagName): string
    {
        $tagName = strtolower($tagName);
        return self::SUBJECT_TAG_PREFIX . (1 === preg_match('/^[a-z][a-z0-9-]*$/D', $tagName) ? $tagName : 'x' . substr(hash('sha256', $tagName), 0, 12));
    }

    /**
     * Compound matching a carrier that stands in for a source tag other than
     * `$tagName`, e.g. a `<p>` lowered to a `<span>` carrier. A projected type
     * selector for the carrier's own tag excludes it through
     * `:not(:where(...))`, so the carrier matches the rules its source
     * element matched and not those for real elements of its rendered tag.
     */
    public static function foreignSubjectCarrier(string $tagName): string
    {
        return '.' . self::SUBJECT_BASE_CLASS . ':not(.' . self::subjectTagClass($tagName) . ')';
    }

    /** Class restating one source class token; hashed, so any token is a valid class. */
    public static function subjectClassClass(string $className): string
    {
        return self::SUBJECT_CLASS_PREFIX . substr(hash('sha256', $className), 0, 12);
    }

    /**
     * Subject classes for a source element with this tag and class tokens.
     *
     * @param list<string> $classTokens
     * @return list<string>
     */
    public static function subjectClasses(string $tagName, array $classTokens): array
    {
        $classes = array(self::SUBJECT_BASE_CLASS, self::subjectTagClass($tagName));
        foreach ( array_values(array_unique($classTokens)) as $token ) {
            if ( '' !== $token ) {
                $classes[] = self::subjectClassClass($token);
            }
        }
        return $classes;
    }

    public static function isDeclaredKind(string $kind): bool
    {
        return in_array($kind, self::DOCUMENT_KINDS, true) || 1 === preg_match('/^source-[a-z][a-z0-9-]*$/D', $kind);
    }

    public static function matchesAny(string $text): bool
    {
        return 1 === preg_match(self::pattern(), $text);
    }

    /** @return list<string> */
    public static function all(string $text): array
    {
        return preg_match_all(self::pattern(), $text, $matches) ? $matches[0] : array();
    }

    /**
     * Markers on the document's `<html>` root class, where selector projection
     * installs root-owned attribute states.
     *
     * @return list<string>
     */
    public static function onDocumentRoot(\DOMDocument $document): array
    {
        $root = $document->documentElement;
        return $root instanceof DOMElement && 'html' === strtolower($root->tagName) ? self::all($root->getAttribute('class')) : array();
    }

    /**
     * Text with every marker reduced to its kind: `blocks-engine-control-<seed>-7`
     * becomes `blocks-engine-control`. Use it to derive an identity that must
     * agree for the same element compiled in different documents.
     */
    public static function withoutDocumentSeeds(string $text): string
    {
        return preg_replace_callback(self::pattern(), static fn (array $match): string => (string) preg_replace('/-[a-f0-9]{12}-\d+$/', '', $match[0]), $text) ?? $text;
    }

    /**
     * Class that re-expresses a source element id for editor parity. Unlike the
     * document markers above it is stable across documents: it is the id.
     */
    public const EDITOR_ANCHOR_PREFIX = 'blocks-engine-editor-anchor-';

    public static function editorAnchorClass(string $id): string
    {
        return self::EDITOR_ANCHOR_PREFIX . $id;
    }

    /**
     * Whether a class exists only for emitted stylesheets and scripts to name:
     * an allocated marker, a role class, a subject class or an editor anchor.
     * Such a class does nothing on its own, so a carrier no emitted rule or
     * runtime names renders the same without it.
     */
    public static function isSelectorHook(string $class): bool
    {
        return null !== self::markerKind($class)
            || in_array($class, array_map(static fn (string $kind): string => 'blocks-engine-role-' . $kind, self::ROLE_KINDS), true)
            || self::SUBJECT_BASE_CLASS === $class
            || str_starts_with($class, self::SUBJECT_TAG_PREFIX)
            || str_starts_with($class, self::SUBJECT_CLASS_PREFIX)
            || null !== self::editorAnchorId($class);
    }

    /** The source id an editor-anchor class stands for, or null for any other class. */
    public static function editorAnchorId(string $class): ?string
    {
        return str_starts_with($class, self::EDITOR_ANCHOR_PREFIX) && strlen($class) > strlen(self::EDITOR_ANCHOR_PREFIX)
            ? substr($class, strlen(self::EDITOR_ANCHOR_PREFIX))
            : null;
    }
}
