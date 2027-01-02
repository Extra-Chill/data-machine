<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;
use DOMText;

/**
 * Coarse, structural classifier for source subtrees (issue #497).
 *
 * Given a {@see DOMElement} subtree plus its {@see ClassificationContext} (declared
 * CSS, associated JS, ancestry), it returns the fundamental BUCKET the subtree
 * represents. This is the layer ABOVE the recognizers: it decides *what a thing
 * is* (presentation vs content unit vs application vs site-wide functionality) so
 * downstream routing (theme vs companion plugin, native-vs-carry) can be correct.
 * It does NOT duplicate recognizer-level conversion logic.
 *
 * Design principles:
 *  - GENERIC structural signals only — no fixture/site-specific strings.
 *  - Conservative and confidence-scored: when evidence is weak or conflicting it
 *    returns {@see self::BUCKET_UNKNOWN} (low confidence) so the caller can fall
 *    back to `core/html` + a diagnostic rather than misclassify.
 *  - Pure: no I/O, no global state; the same inputs always yield the same verdict.
 */
final class SubtreeClassifier
{
    public const BUCKET_THEME_PRESENTATION = 'theme_presentation';
    public const BUCKET_CUSTOM_BLOCK       = 'custom_block';
    public const BUCKET_CUSTOM_APPLICATION = 'custom_application';
    public const BUCKET_CUSTOM_PLUGIN      = 'custom_plugin';
    public const BUCKET_UNKNOWN            = 'unknown';

    /**
     * Minimum winning score for a confident verdict; below this we stay UNKNOWN.
     */
    private const MIN_SCORE = 2.0;

    /**
     * Minimum lead a winner must have over the runner-up; ties stay UNKNOWN.
     */
    private const MIN_MARGIN = 1.5;

    /**
     * Heading tags used as the structural landmark in a child's repetition
     * signature.
     */
    private const HEADING_TAGS = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );

    /**
     * Upper bound on descendants inspected when profiling a child's headings;
     * the profile is deliberately coarse, so deep subtrees need no full walk.
     */
    private const HEADING_PROFILE_SCAN_LIMIT = 256;

    /** Text blocks: a run of them is prose, which native text blocks carry. */
    private const TEXT_BLOCK_TAGS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre' );

    /** Replaced and embedded elements that render content without text. */
    private const EMBEDDED_CONTENT_TAGS = array( 'img', 'picture', 'video', 'audio', 'svg', 'canvas', 'iframe', 'object', 'embed', 'input', 'select', 'textarea' );

    private const INTERACTIVE_ROLES = array(
        'tablist',
        'tab',
        'tabpanel',
        'dialog',
        'menu',
        'menubar',
        'combobox',
        'listbox',
        'slider',
        'spinbutton',
        'accordion',
    );

    public function classify(DOMElement $element, ?ClassificationContext $context = null): ClassificationResult
    {
        $context = $context ?? new ClassificationContext();
        $signals = $this->gatherSignals($element, $context);
        $scores  = $this->scoreBuckets($signals);

        arsort($scores);
        $buckets = array_keys($scores);
        $max     = $scores[$buckets[0]];
        $second  = $scores[$buckets[1]] ?? 0.0;
        $total   = array_sum($scores);

        $signals['scores'] = $scores;

        if ( $max < self::MIN_SCORE || ( $max - $second ) < self::MIN_MARGIN ) {
            $strength   = min(1.0, $max / 6.0);
            $dominance  = $total > 0.0 ? $max / $total : 0.0;
            $confidence = round(min(0.4, 0.1 + $dominance * 0.3 + $strength * 0.2), 2);

            return new ClassificationResult(self::BUCKET_UNKNOWN, $confidence, $signals);
        }

        $dominance  = $total > 0.0 ? $max / $total : 0.0;
        $strength   = min(1.0, $max / 6.0);
        $confidence = round(min(0.97, 0.35 + $dominance * 0.4 + $strength * 0.25), 2);

        return new ClassificationResult($buckets[0], $confidence, $signals);
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, float>
     */
    private function scoreBuckets(array $s): array
    {
        $scores = array(
            self::BUCKET_THEME_PRESENTATION => 0.0,
            self::BUCKET_CUSTOM_BLOCK       => 0.0,
            self::BUCKET_CUSTOM_APPLICATION => 0.0,
            self::BUCKET_CUSTOM_PLUGIN      => 0.0,
        );

        $formControls   = (int) $s['form_controls'];
        $inputDriven    = $formControls > 0 || $s['js_reads_input'] || $s['canvas'];
        $functionalJs   = $s['js_network'] || $s['js_storage'] || $s['js_state_mutation'];
        $isContentUnit  = $s['repeatable_children'] >= 3
            || $s['media_gallery']
            || $s['interactive_role']
            || $s['cohesive_content_unit'];
        $decorativeJs   = ( $s['js_classlist_toggle'] || $s['js_scroll_listener'] || $s['js_parallax'] )
            && ! $functionalJs
            && ! $s['js_reads_input'];

        // --- custom_application: input drives logic / state, or canvas / Interactivity API.
        if ( $formControls >= 1 ) {
            $scores[self::BUCKET_CUSTOM_APPLICATION] += 2.0;
        }
        if ( $formControls >= 2 ) {
            $scores[self::BUCKET_CUSTOM_APPLICATION] += 1.0;
        }
        if ( $s['js_reads_input'] ) {
            $scores[self::BUCKET_CUSTOM_APPLICATION] += 3.0;
        }
        if ( $s['canvas'] ) {
            $scores[self::BUCKET_CUSTOM_APPLICATION] += 3.0;
        }
        if ( $s['interactivity_api'] ) {
            $scores[self::BUCKET_CUSTOM_APPLICATION] += 2.0;
        }
        // Functional JS only reinforces an application when the subtree is itself
        // input-driven; otherwise site-wide functional JS belongs to custom_plugin.
        if ( $inputDriven || $s['interactivity_api'] ) {
            if ( $s['js_network'] ) {
                $scores[self::BUCKET_CUSTOM_APPLICATION] += 1.0;
            }
            if ( $s['js_storage'] ) {
                $scores[self::BUCKET_CUSTOM_APPLICATION] += 1.0;
            }
            if ( $s['js_state_mutation'] ) {
                $scores[self::BUCKET_CUSTOM_APPLICATION] += 1.0;
            }
        }

        // --- custom_plugin: site-wide functional JS not tied to one component.
        if (
            $s['js_global_scope']
            && ( $functionalJs || $s['js_style_mutation'] || $s['js_classlist_toggle'] )
            && ! $inputDriven
            && ! $isContentUnit
            && ! $decorativeJs
            && ! $s['interactivity_api']
        ) {
            $scores[self::BUCKET_CUSTOM_PLUGIN] += 2.0;
            if ( $s['js_network'] ) {
                $scores[self::BUCKET_CUSTOM_PLUGIN] += 2.0;
            }
            if ( $s['js_storage'] ) {
                $scores[self::BUCKET_CUSTOM_PLUGIN] += 1.0;
            }
            if ( $s['js_state_mutation'] ) {
                $scores[self::BUCKET_CUSTOM_PLUGIN] += 1.0;
            }
        }

        // --- theme_presentation: appearance only (CSS animation / JS that only
        //     toggles classes/styles for visual effect; no input/data/state).
        if ( $s['css_keyframes'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 3.0;
        }
        if ( $s['css_animation'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 2.0;
        }
        if ( $s['css_transition'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 2.0;
        }
        if ( $s['css_transform'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 1.0;
        }
        if ( $s['css_sticky_fixed'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 1.0;
        }
        if ( $s['js_parallax'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 3.0;
        } elseif ( $s['js_scroll_listener'] ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 1.0;
        }
        if ( $s['js_classlist_toggle'] && ! $inputDriven && ! $functionalJs ) {
            $scores[self::BUCKET_THEME_PRESENTATION] += 2.0;
        }
        // Animation on an interactive app is incidental polish, not the essence.
        if ( $inputDriven ) {
            $scores[self::BUCKET_THEME_PRESENTATION] *= 0.3;
        }

        // --- custom_block: cohesive, repeatable content unit a user edits, with
        //     at most component-local interactivity.
        if ( $s['repeatable_children'] >= 3 ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 3.0;
        } elseif ( $s['repeatable_children'] === 2 ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 2.0;
        }
        if ( $s['media_gallery'] ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 2.0;
        }
        if ( $s['interactive_role'] ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 2.0;
        }
        if ( $s['cohesive_content_unit'] ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 1.0;
        }
        // Component-local interactivity that is neither input-driven nor site-wide.
        if (
            ( $s['inline_event_handlers'] || $s['js_component_scoped'] )
            && ! $inputDriven
            && ! ( $s['js_global_scope'] && $functionalJs )
        ) {
            $scores[self::BUCKET_CUSTOM_BLOCK] += 1.0;
        }

        return $scores;
    }

    /**
     * @return array<string, mixed>
     */
    private function gatherSignals(DOMElement $element, ClassificationContext $context): array
    {
        $elements = SourceDom::subtreeElements($element);
        $css      = $context->cssText();
        $js       = $context->jsText();

        $jsClasslist = $this->matches($js, '/classList\s*\.\s*(?:add|remove|toggle|replace)\s*\(/i');
        $jsStyle     = $this->matches($js, '/\.style\s*\.\s*[a-zA-Z$_]/i');
        $jsScroll    = $this->matches($js, '/addEventListener\s*\(\s*[\'"](?:scroll|mousemove|wheel)[\'"]/i')
            || $this->matches($js, '/on(?:scroll|mousemove|wheel)\b/i');
        $jsTransform = $this->matches($js, '/transform/i');
        $jsReadsInput = $this->matches($js, '/\.value\b/i')
            || $this->matches($js, '/\bFormData\b/i')
            || $this->matches($js, '/\.checked\b/i')
            || $this->matches($js, '/\.files\b/i')
            || $this->matches($js, '/addEventListener\s*\(\s*[\'"](?:input|change|submit|keyup|keydown)[\'"]/i');
        $jsNetwork = $this->matches($js, '/\bfetch\s*\(/i')
            || $this->matches($js, '/\bXMLHttpRequest\b/i')
            || $this->matches($js, '/\$\.ajax\b/i')
            || $this->matches($js, '/\.ajax\s*\(/i')
            || $this->matches($js, '/\baxios\s*\./i');
        $jsStorage = $this->matches($js, '/\blocalStorage\b/i')
            || $this->matches($js, '/\bsessionStorage\b/i')
            || $this->matches($js, '/document\s*\.\s*cookie\b/i');
        $jsState = $this->matches($js, '/\bsetState\b/i')
            || $this->matches($js, '/\bthis\s*\.\s*state\b/i')
            || $this->matches($js, '/\bstate\s*\.\s*\w+\s*=/i')
            || $this->matches($js, '/\bstate\s*\[[^\]]+\]\s*=/i');
        $jsGlobal = $this->matches($js, '/document\s*\.\s*(?:addEventListener|querySelector|querySelectorAll|getElementById|getElementsBy)/i')
            || $this->matches($js, '/window\s*\.\s*addEventListener/i');
        $jsScoped = $this->matches($js, '/\b(?:this|el|element|root|container|node|self)\s*\.\s*(?:querySelector|addEventListener|classList|closest)/i');

        return array(
            // DOM-derived structural signals.
            'form_controls'         => $this->countDescendants($elements, FormControlClassifier::DATA_ENTRY_TAGS),
            'submit_or_form'        => $this->hasTag($elements, array( 'form' )) || $this->hasSubmit($elements),
            'canvas'               => $this->hasTag($elements, array( 'canvas' )),
            'contenteditable'      => $this->hasAttributeNamed($elements, 'contenteditable'),
            'interactivity_api'    => $this->hasAttributePrefix($elements, 'data-wp-'),
            'interactive_role'     => $this->hasInteractiveRole($elements),
            'inline_event_handlers' => $this->hasInlineEventHandler($elements),
            'repeatable_children'  => $this->repeatableChildCount($element),
            'media_gallery'        => $this->countDescendants($elements, array( 'img', 'picture', 'figure', 'video' )) >= 2,
            'cohesive_content_unit' => $this->isCohesiveContentUnit($elements),
            'ancestor_form'        => in_array('form', $this->resolveAncestorTags($element, $context), true),

            // CSS-derived signals (appearance only).
            'css_keyframes'    => $this->matches($css, '/@(?:-[a-z]+-)?keyframes\b/i'),
            'css_animation'    => $this->matches($css, '/(?:^|[;{\s])animation(?:-[a-z]+)?\s*:/i'),
            'css_transition'   => $this->matches($css, '/(?:^|[;{\s])transition(?:-[a-z]+)?\s*:/i'),
            'css_transform'    => $this->matches($css, '/(?:^|[;{\s])transform\s*:/i'),
            'css_sticky_fixed' => $this->matches($css, '/position\s*:\s*(?:sticky|fixed)\b/i'),

            // JS-derived signals.
            'js_present'         => trim($js) !== '',
            'js_classlist_toggle' => $jsClasslist,
            'js_style_mutation'  => $jsStyle,
            'js_scroll_listener' => $jsScroll,
            'js_parallax'        => $jsScroll && ( $jsStyle || $jsTransform ),
            'js_reads_input'     => $jsReadsInput,
            'js_network'         => $jsNetwork,
            'js_storage'         => $jsStorage,
            'js_state_mutation'  => $jsState,
            'js_global_scope'    => $jsGlobal,
            'js_component_scoped' => $jsScoped,
        );
    }

    /**
     * @param array<int, DOMElement> $elements
     * @param array<int, string>     $tags
     */
    private function countDescendants(array $elements, array $tags): int
    {
        $count = 0;
        foreach ( $elements as $element ) {
            if ( in_array(strtolower($element->tagName), $tags, true) ) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param array<int, DOMElement> $elements
     * @param array<int, string>     $tags
     */
    private function hasTag(array $elements, array $tags): bool
    {
        return $this->countDescendants($elements, $tags) > 0;
    }

    /**
     * @param array<int, DOMElement> $elements
     */
    private function hasSubmit(array $elements): bool
    {
        foreach ( $elements as $element ) {
            $tag = strtolower($element->tagName);
            if ( 'button' === $tag && 'submit' === strtolower(SourceDom::attr($element, 'type')) ) {
                return true;
            }
            if ( 'input' === $tag && in_array(strtolower(SourceDom::attr($element, 'type')), array( 'submit', 'button' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, DOMElement> $elements
     */
    private function hasAttributeNamed(array $elements, string $name): bool
    {
        foreach ( $elements as $element ) {
            if ( $element->hasAttribute($name) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, DOMElement> $elements
     */
    private function hasAttributePrefix(array $elements, string $prefix): bool
    {
        foreach ( $elements as $element ) {
            foreach ( $element->attributes ?? array() as $attribute ) {
                if ( ! \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isEvidenceAttribute($attribute->nodeName) && str_starts_with(strtolower($attribute->nodeName), $prefix) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, DOMElement> $elements
     */
    private function hasInlineEventHandler(array $elements): bool
    {
        foreach ( $elements as $element ) {
            foreach ( $element->attributes ?? array() as $attribute ) {
                $name = strtolower($attribute->nodeName);
                if ( str_starts_with($name, 'on') && strlen($name) > 2 ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, DOMElement> $elements
     */
    private function hasInteractiveRole(array $elements): bool
    {
        foreach ( $elements as $element ) {
            $role = SourceDom::role($element);
            if ( '' !== $role && in_array($role, self::INTERACTIVE_ROLES, true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A heading grouped with media or body text — the shape of an editable
     * content unit (card / pricing / feature panel).
     *
     * @param array<int, DOMElement> $elements
     */
    private function isCohesiveContentUnit(array $elements): bool
    {
        $hasHeading = false;
        $hasBody    = false;
        foreach ( $elements as $element ) {
            $tag = strtolower($element->tagName);
            if ( in_array($tag, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true) ) {
                $hasHeading = true;
            }
            if ( in_array($tag, array( 'p', 'img', 'figure', 'picture' ), true) ) {
                $hasBody = true;
            }
        }

        return $hasHeading && $hasBody;
    }

    /**
     * Largest group of direct child elements that share the same structural
     * signature — the hallmark of a repeatable content unit. Returns the size of
     * that group (0 or 1 means "not repeatable").
     *
     * The signature pairs the child's own tag + class shape with the heading
     * levels it carries. Sources routinely wrap every element in an identical
     * wrapper (custom elements, class-less layout divs), so wrapper shape alone
     * reports repetition the content does not have. Peers in a collection agree
     * on their heading structure; a section heading and the body copy beside it
     * do not, even when their wrappers match exactly.
     *
     * Headings are the landmark rather than a full content profile so that
     * genuine peers still match when they differ in incidental content, such as
     * one card carrying an icon its siblings omit.
     *
     * Only content-bearing children are peers. Sources emit runs of identical
     * empty wrappers (slot placeholders, layout spacers) beside the content
     * they frame; matching empty shells are not a collection of units a user
     * edits, so they never make the parent repeatable.
     *
     * An anonymous wrapper (no class, no role) around a single element has no
     * shape of its own, so its signature is the shape of the element it wraps.
     * Peers in a collection also agree on whether they carry text: layout
     * cells sharing one class, an image beside the copy it illustrates, are
     * not peers. Peers share one shape and make up most of the content;
     * a document flow that wraps each paragraph, figure, and button in the
     * same bare wrapper repeats a kind or two among many, which is not a
     * collection. Nor is a run of paragraphs, headings, or styled inline
     * text: prose is the
     * content native text blocks own, however uniformly it is styled.
     */
    private function repeatableChildCount(DOMElement $element): int
    {
        $signatures = array();
        $contentChildren = array();
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || ! $this->carriesContent($child) ) {
                continue;
            }
            // A page shows one device's copies at a time, so the phone and
            // desktop copies of an item are one item, not two repeated ones.
            $device = SourceDom::attr($child, CaptureEvidence::DEVICE_ONLY) . '|' . SourceDom::attr($child, CaptureEvidence::DEVICE_HIDE);
            $contentChildren[$device] = ( $contentChildren[$device] ?? 0 ) + 1;
            $shape = $this->wrappedShape($child);
            if ( in_array(strtolower($shape->tagName), self::TEXT_BLOCK_TAGS, true) || $this->isPhrasingRun($shape) ) {
                continue;
            }
            $classes = $this->authoredClassNames($shape);
            sort($classes);
            $signature = strtolower($shape->tagName) . '|' . implode('.', $classes)
                . '|' . implode('.', $this->headingProfile($child))
                . '|' . ( $this->carriesText($child) ? 'text' : 'media' );
            $signatures[$signature][$device] = ( $signatures[$signature][$device] ?? 0 ) + 1;
        }
        if ( empty($signatures) ) {
            return 0;
        }
        $largest = max(array_map(self::shownTogether(...), $signatures));

        return $largest * 2 >= self::shownTogether($contentChildren) ? $largest : 1;
    }

    /** @param array<string,int> $counts Children by device markers; '|' marks those every device shows. */
    private static function shownTogether(array $counts): int
    {
        $everywhere = $counts['|'] ?? 0;
        unset($counts['|']);

        return $everywhere + (array() === $counts ? 0 : max($counts));
    }

    /**
     * A run of styled text: an inline formatting element holding only
     * phrasing. Such runs are pieces of one text flow, which native text
     * blocks own, not units a collection repeats.
     */
    private function isPhrasingRun(DOMElement $element): bool
    {
        $phrasing = static fn (string $tag): bool => 'a' === $tag || 'br' === $tag || InlineContentElementConverter::handlesTag($tag);
        if ( ! InlineContentElementConverter::handlesTag(strtolower($element->tagName)) ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! $phrasing(strtolower($descendant->tagName)) ) {
                return false;
            }
        }

        return true;
    }

    /** The element that gives a child its shape, seen through anonymous single-element wrappers. */
    private function wrappedShape(DOMElement $element): DOMElement
    {
        while ( array() === $this->authoredClassNames($element) && '' === trim(SourceDom::attr($element, 'role')) ) {
            $only = null;
            foreach ( $element->childNodes as $node ) {
                if ( $node instanceof DOMText && '' !== trim($node->wholeText) ) {
                    return $element;
                }
                if ( $node instanceof DOMElement ) {
                    if ( null !== $only ) {
                        return $element;
                    }
                    $only = $node;
                }
            }
            if ( null === $only ) {
                return $element;
            }
            $element = $only;
        }

        return $element;
    }

    /**
     * Class tokens the source authored. Engine markers record per-document
     * attribute and style state, not the shape peers share.
     *
     * @return array<int, string>
     */
    private function authoredClassNames(DOMElement $element): array
    {
        return array_values(array_filter(
            SourceDom::classNames($element),
            static fn (string $token): bool => 1 !== preg_match('/^' . EngineMarker::patternBody() . '$/D', $token)
        ));
    }

    /** Whether a subtree renders text or embedded media of its own. */
    private function carriesContent(DOMElement $element): bool
    {
        if ( $this->carriesText($element) ) {
            return true;
        }
        if ( in_array(strtolower($element->tagName), self::EMBEDDED_CONTENT_TAGS, true) ) {
            return true;
        }
        foreach ( self::EMBEDDED_CONTENT_TAGS as $tag ) {
            if ( 0 < $element->getElementsByTagName($tag)->length ) {
                return true;
            }
        }

        return false;
    }

    private function carriesText(DOMElement $element): bool
    {
        return '' !== trim(str_replace("\u{00A0}", ' ', $element->textContent));
    }

    /**
     * Distinct heading levels carried by a child subtree, including the child
     * itself when it is a heading.
     *
     * @return array<int, string> Sorted distinct heading tag names.
     */
    private function headingProfile(DOMElement $element): array
    {
        $profile = array();
        if ( in_array(strtolower($element->tagName), self::HEADING_TAGS, true) ) {
            $profile[strtolower($element->tagName)] = true;
        }

        $scanned = 0;
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ++$scanned > self::HEADING_PROFILE_SCAN_LIMIT ) {
                break;
            }
            $tag = strtolower($descendant->tagName);
            if ( in_array($tag, self::HEADING_TAGS, true) ) {
                $profile[$tag] = true;
            }
        }

        $tags = array_keys($profile);
        sort($tags);

        return $tags;
    }

    /**
     * @return array<int, string>
     */
    private function resolveAncestorTags(DOMElement $element, ClassificationContext $context): array
    {
        $explicit = $context->explicitAncestorTags();
        if ( ! empty($explicit) ) {
            return array_map('strtolower', $explicit);
        }

        return SourceDom::ancestorTags($element);
    }

    private function matches(string $haystack, string $pattern): bool
    {
        return '' !== $haystack && 1 === preg_match($pattern, $haystack);
    }
}
