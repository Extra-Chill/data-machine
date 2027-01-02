<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorInnerBlocksLayer;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/**
 * Editor-canvas restatement across a proven third-party inner-blocks layer.
 *
 * Layout shells add no layer. Jetpack contact forms do; the caller supplies
 * emitted markup so only child steps whose parent matches an emitted form
 * are relaxed. The additional arm is also scoped to that block type at
 * runtime, and the layer itself cannot match a shell wrapper.
 *
 * Restating every placement as its own selector multiplies a selector by
 * 2^k for k boundaries. A nested rule states each boundary once instead:
 *
 *     :where(:root .editor-styles-wrapper) a{&>b,&:where(<form>)>:where(<layer>)>b{…}}
 *
 * `&` is the parent rule's selector list, so each level adds one tolerant
 * step and the rule grows linearly with k. `&` weighs what its parent
 * selector weighs and both arms of a step weigh alike, so the rule ties with
 * the authored selector; the editor scope adds nothing. The scope never
 * matches the front end, so the rule is inert outside the editor canvas.
 */
final class EditorShellBoundary
{
    public const EDITOR_SCOPE = ':where(:root .editor-styles-wrapper)';

    /** The unadorned element the editor renders around an empty Group. */
    private const EMPTY_GROUP_LAYER = 'div:not([class],[id],[style])';

    /**
     * The layer as a weightless compound, `:where(<layers>)`, optionally
     * extended by further layer selectors. Every translation-side consumer
     * that restates a `parent>child` step through the layer builds it here.
     */
    public static function layer(string ...$extra): string
    {
        return EditorInnerBlocksLayer::compound(...$extra);
    }

    /**
     * The editor rule for `$selector`, or null when no child combinator of
     * it can cross a proven third-party layer.
     *
     * @return array{prelude: string, body: string}|null
     */
    public static function rule(string $selector, string $body, string $markup = ''): ?array
    {
        if ( ! str_contains($markup, '<!-- wp:jetpack/contact-form') ) return null;
        $segments = self::segments(trim($selector), $markup);
        if ( null === $segments ) {
            return null;
        }
        $head = array_shift($segments);
        $prelude = self::EDITOR_SCOPE . ' ' . $head;
        $rule = $body;
        foreach ( array_reverse($segments) as $segment ) {
            $rule = '&>' . $segment . ',&:where(.wp-block-jetpack-contact-form)>' . self::layer() . '>' . $segment . '{' . $rule . '}';
        }

        return array( 'prelude' => $prelude, 'body' => $rule );
    }

    /** @param array{prelude: string, body: string}|null $rule */
    public static function css(?array $rule): string
    {
        return null === $rule ? '' : $rule['prelude'] . '{' . $rule['body'] . '}';
    }

    /**
     * The selector split at every top-level `>` that could cross a
     * third-party layer, or null when there is none or the selector is malformed.
     * Relationships below a core/navigation root are native internals, and a
     * template part hosts its blocks directly; neither ever has the layer
     * between them.
     *
     * @return list<string>|null
     */
    private static function segments(string $selector, string $markup): ?array
    {
        if ( '' === $selector || str_contains($selector, '&') ) {
            return null;
        }
        $offsets = array();
        $state = CssSyntaxScanner::state();
        $length = strlen($selector);
        for ( $index = 0; $index < $length; ++$index ) {
            $next = CssSyntaxScanner::consume($selector, $index, $state);
            if ( null === $next ) {
                return null;
            }
            if ( CssSyntaxScanner::isTopLevel($state) && $next === $index + 1 && '>' === $selector[ $index ] ) {
                $offsets[] = $index;
            }
            $index = $next - 1;
        }
        if ( ! CssSyntaxScanner::isComplete($state) ) {
            return null;
        }
        $segments = array();
        $cursor = 0;
        foreach ( $offsets as $offset ) {
            $left = trim(substr($selector, $cursor, $offset - $cursor));
            if ( '' === $left || str_ends_with($left, ':where(.wp-block-template-part)') || 1 === preg_match('/\.wp-block-navigation(?![\w-])/', substr($selector, 0, $offset)) ) {
                continue;
            }
            if ( ! self::matchesLayerParent(substr($selector, 0, $offset), $markup) ) {
                continue;
            }
            $segments[] = $left;
            $cursor = $offset + 1;
        }
        if ( array() === $segments ) {
            return null;
        }
        $segments[] = trim(substr($selector, $cursor));

        return $segments;
    }

    private static function matchesLayerParent(string $selector, string $markup): bool
    {
        $parsed = CssSelectorMatcher::parse(trim($selector));
        foreach ( self::layerHosts($markup) as $element ) {
            $match = CssSelectorMatcher::matches($element, $parsed);
            if ( $match['supported'] && $match['matches'] ) return true;
        }
        return false;
    }

    /**
     * Emitted elements that host a third-party inner-blocks layer, parsed
     * once per markup string.
     *
     * @return list<\DOMElement>
     */
    private static function layerHosts(string $markup): array
    {
        static $cache = array();
        $key = md5($markup);
        if ( ! isset($cache[ $key ]) ) {
            $document = HtmlSerialization::parseDocument($markup);
            $hosts = array();
            foreach ( ( new \DOMXPath($document) )->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-jetpack-contact-form ")]') ?: array() as $element ) {
                if ( $element instanceof \DOMElement ) $hosts[] = $element;
            }
            $cache = array( $key => $hosts );
        }
        return $cache[ $key ];
    }

    /**
     * `$selector` with its last child step also crossing the unadorned element
     * the editor renders around an empty Group, or null when its subject is no
     * emitted empty Group reached by a child step, or none whose parent can be
     * the container before that step.
     */
    public static function emptyGroupSelector(string $selector, string $markup): ?string
    {
        $step = self::emptyGroupStep($selector, $markup, true);
        return null === $step ? null : self::EDITOR_SCOPE . ' ' . $step[0] . '>:where(' . self::EMPTY_GROUP_LAYER . '):where(:has(>.wp-block-group__placeholder))>' . $step[1];
    }

    /**
     * `$selector` kept off an empty Group it reaches only by taking the
     * editor's element for the Group's parent, as `.row > * > *` does with a
     * child of the row; null when its last step cannot. No element outside the
     * editor matches the exclusion, which weighs nothing.
     */
    public static function withoutEmptyGroupLayer(string $selector, string $markup): ?string
    {
        $step = self::emptyGroupStep($selector, $markup);
        if ( null === $step || 1 !== preg_match('/[\s>+~]([^\s>+~]+)$/', $step[0], $parent) ) {
            return null;
        }
        $match = CssSelectorMatcher::matches(( new \DOMDocument() )->createElement('div'), CssSelectorMatcher::parse($parent[1]));
        return $match['supported'] && $match['matches'] ? $step[0] . ':not(:where(' . self::EMPTY_GROUP_LAYER . ':has(>.wp-block-group__placeholder)))>' . $step[1] : null;
    }

    /**
     * What stands before and after the last child step of `$selector`, or null
     * when its subject is no emitted empty Group reached by a child step. With
     * `$inContainer`, the Group's own parent must be able to be the container.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function emptyGroupStep(string $selector, string $markup, bool $inContainer = false): ?array
    {
        // Every rule of the page asks twice, and only a child step can match.
        if ( ! str_contains($selector, '>') ) {
            return null;
        }
        static $page = null, $steps = array();
        if ( $page !== $markup ) {
            $page = $markup;
            $steps = array();
        }
        $step = $steps[ $selector ] ??= self::findEmptyGroupStep($selector, $markup) ?? array();
        return array() === $step || ( $inContainer && ! $step[2] ) ? null : array( $step[0], $step[1] );
    }

    /** @return array{0:string,1:string,2:bool}|null The step, and whether a Group it names can have its container as parent. */
    private static function findEmptyGroupStep(string $selector, string $markup): ?array
    {
        $selector = trim($selector);
        if ( str_contains($selector, '::') || str_contains($selector, '&') || str_contains($selector, '.editor-styles-wrapper') ) {
            return null;
        }
        if ( ! self::subjectNamesEmptyGroup($selector, $markup) ) {
            return null;
        }
        $step = null;
        $state = CssSyntaxScanner::state();
        for ( $index = 0, $length = strlen($selector); $index < $length; $index = $next ) {
            // Only a combinator or a space outside of any group is a step.
            $next = CssSyntaxScanner::inertEnd($selector, $index, $state, ">+~ \t\n\r\f\v");
            if ( $next > $index ) {
                continue;
            }
            $next = CssSyntaxScanner::consume($selector, $index, $state);
            if ( null === $next ) {
                return null;
            }
            if ( ! CssSyntaxScanner::isTopLevel($state) || $next !== $index + 1 ) {
                continue;
            }
            if ( '>' === $selector[ $index ] ) {
                $step = $index;
            } elseif ( null !== $step && 1 === preg_match('/[\s+~]/', $selector[ $index ]) && '' !== trim(substr($selector, $step + 1, $index - $step - 1)) ) {
                $step = null;
            }
        }
        if ( null === $step || ! CssSyntaxScanner::isComplete($state) || '' === trim(substr($selector, 0, $step)) ) {
            return null;
        }
        $subject = trim(substr($selector, $step + 1));
        $parsed = CssSelectorMatcher::parse($subject);
        $parent = trim(substr($selector, 0, $step));
        $container = CssSelectorCompoundInspector::rightmost(CssSelectorMatcher::parse($parent)['compounds'] ?? array());
        $named = false;
        foreach ( self::emptyGroups($markup) as $element ) {
            $match = CssSelectorMatcher::matches($element, $parsed);
            if ( ! $match['supported'] || ! $match['matches'] ) {
                continue;
            }
            if ( self::canBeContainer($element->parentNode, $container) ) {
                return array( $parent, $subject, true );
            }
            $named = true;
        }
        return $named ? array( $parent, $subject, false ) : null;
    }

    /**
     * Whether some emitted empty Group has the class or id the subject starts
     * with, plain or as all of a `:where()`. Anything harder to read counts
     * as one: this only spares the scan of selectors that cannot match.
     */
    private static function subjectNamesEmptyGroup(string $selector, string $markup): bool
    {
        $subject = ltrim(substr($selector, (int) strrpos($selector, '>') + 1));
        // With its brackets closed, the last `>` stands outside of any.
        $plain = (string) preg_replace('/"[^"()\[\]]*"/', '', $subject);
        if ( strpbrk($plain, '"\'\\/') || substr_count($plain, '(') !== substr_count($plain, ')') || substr_count($plain, '[') !== substr_count($plain, ']')
            || 1 !== preg_match('/^(?::where\(([.#][\w-]+)\)|([.#][\w-]+))/', $subject, $name) ) {
            return true;
        }
        static $page = null, $names = array();
        if ( $page !== $markup ) {
            $page = $markup;
            $names = array();
            foreach ( self::emptyGroups($markup) as $element ) {
                $names[ '#' . $element->getAttribute('id') ] = true;
                foreach ( SourceDom::tokens($element->getAttribute('class')) as $class ) $names[ '.' . $class ] = true;
            }
        }
        return isset($names[ '' !== $name[1] ? $name[1] : $name[2] ]);
    }

    /**
     * Whether a Group's emitted parent has the classes and ids a container
     * compound requires. The rest of the compound can come and go with a state
     * (`[open]`, `:hover`), and a Group without a parent in this markup can
     * stand in any container.
     *
     * @param array<string, mixed> $container
     */
    private static function canBeContainer(?\DOMNode $parent, array $container): bool
    {
        if ( ! $parent instanceof \DOMElement || in_array(strtolower($parent->tagName), array( 'html', 'body' ), true) ) {
            return true;
        }
        $classes = SourceDom::tokens($parent->getAttribute('class'));
        foreach ( $container['ids'] ?? array() as $id ) {
            if ( $id !== $parent->getAttribute('id') && ! in_array(EngineMarker::editorAnchorClass((string) $id), $classes, true) ) {
                return false;
            }
        }
        return array() === array_diff($container['classes'] ?? array(), $classes);
    }

    /**
     * One element per distinct id and class list among the emitted empty
     * Groups, for each distinct parent.
     *
     * @return array<string, \DOMElement>
     */
    private static function emptyGroups(string $markup): array
    {
        static $page = null, $cached = array();
        if ( $page !== $markup ) {
            $groups = array();
            foreach ( ( new \DOMXPath(HtmlSerialization::parseDocument($markup)) )->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS . ' ")]') ?: array() as $element ) {
                if ( $element instanceof \DOMElement ) {
                    $parent = $element->parentNode instanceof \DOMElement ? $element->parentNode : null;
                    $groups[ $element->getAttribute('id') . ' ' . $element->getAttribute('class') . '<' . $parent?->tagName . ' ' . $parent?->getAttribute('id') . ' ' . $parent?->getAttribute('class') ] = $element;
                }
            }
            $page = $markup;
            $cached = $groups;
        }
        return $cached;
    }
}
