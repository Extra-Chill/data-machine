<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;
use DOMText;
use DOMComment;

/** Recognizes Core's comment form by its endpoint or its own field contract, not arbitrary contact forms. */
final class WordPressCommentForm
{
    /** Field ids the labels of Core's rendered comment form name. */
    private const LABELLED_FIELDS = array('comment', 'author', 'email', 'url', 'wp-comment-cookies-consent');

    /** Names of the text fields Core's rendered comment form prints. */
    private const TEXT_FIELDS = array('comment', 'author', 'email', 'url');

    private const SUBMIT = 'input[type="submit"]';

    public static function isCapturedComposer(DOMElement $element): bool
    {
        return 'true' === trim($element->getAttribute(CaptureEvidence::COMMENT_FORM));
    }

    /** The collapsed composer holds only a launch button, possibly inside decorative boxes. */
    public static function hasComposerLauncher(DOMElement $element): bool
    {
        for ($box = $element; 1 === $box->childElementCount; $box = $child) {
            $child = $box->firstElementChild;
            foreach ($box->childNodes as $node) {
                if ($node instanceof DOMText && '' !== trim($node->textContent)) return false;
            }
            if ('button' === strtolower($child->tagName)) {
                return !$child->hasAttribute('disabled') && '' !== trim($child->textContent . $child->getAttribute('aria-label'));
            }
            if (!in_array(strtolower($child->tagName), array('div', 'span'), true)) return false;
        }
        return false;
    }

    public static function isDefaultComposer(DOMElement $element): bool
    {
        $root = SourceDom::documentVariantRoot($element);
        if ($root instanceof DOMElement && 'desktop' !== trim(EngineMarker::deviceScopeValue($root)) && '' !== SourceDom::documentVariantIdSuffix($element)) return false;
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $only = trim($node->getAttribute(CaptureEvidence::DEVICE_ONLY));
            if (SourceDom::hasClass($node, CaptureEvidence::MOBILE_ONLY_CLASS) || ('' !== $only && 'desktop' !== $only)) return false;
        }
        return true;
    }

    public static function matches(DOMElement $element): bool
    {
        if ('form' !== strtolower($element->tagName)) return false;
        if ('commentform' !== $element->getAttribute('id') && !SourceDom::hasClass($element, 'comment-form')) return false;
        $fields = array();
        foreach ($element->getElementsByTagName('*') as $control) {
            if (in_array(strtolower($control->tagName), array('input', 'textarea'), true)) $fields[$control->getAttribute('name')] = true;
        }
        // Logged-in forms omit author/email/url. The comment and destination
        // fields are always present; none of their captured values are reused.
        if (!isset($fields['comment'], $fields['comment_post_ID'])) return false;
        $path = parse_url($element->getAttribute('action'), PHP_URL_PATH);
        if (is_string($path) && preg_match('~(?:^|/)wp-comments-post\.php$~', $path)) return true;
        // Security plugins rename the endpoint. Core's form id and its reply
        // field together still name the form.
        return 'commentform' === $element->getAttribute('id') && isset($fields['comment_parent']);
    }

    /**
     * The title Core prints directly before its form. Themes choose its markup,
     * so it is known by the cancel link Core puts inside it, or by Core's own
     * heading when replies are not threaded.
     */
    public static function isReplyTitle(DOMElement $element): bool
    {
        if (null === self::cancelLink($element) && ('reply-title' !== $element->getAttribute('id') || !preg_match('/^h[1-6]$/i', $element->tagName))) return false;
        $next = $element->nextSibling;
        while ($next instanceof DOMComment || ($next instanceof DOMText && '' === trim($next->textContent))) $next = $next->nextSibling;
        return $next instanceof DOMElement && self::matches($next);
    }

    /**
     * The form's source title for the block that renders it. Null when Core's
     * own title already says and is the same.
     *
     * @return array{text: string, tag: string, style?: string}|null
     */
    public static function replyTitle(DOMElement $form): ?array
    {
        $title = $form->previousElementSibling;
        if (null === $title || !self::isReplyTitle($title)) return null;
        $text = $title->textContent;
        $cancel = self::cancelLink($title)?->textContent ?? '';
        // Core prints the link last in the title.
        if ('' !== $cancel && false !== ($at = strrpos($text, $cancel))) $text = substr_replace($text, '', $at, strlen($cancel));
        $record = array('text' => trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'tag' => strtolower($title->tagName));
        $style = trim($title->getAttribute('style'));
        if ('' !== $style) $record['style'] = $style;
        return array('text' => 'Leave a Reply', 'tag' => 'h3') === $record ? null : $record;
    }

    private static function cancelLink(DOMElement $element): ?DOMElement
    {
        foreach ($element->getElementsByTagName('a') as $link) {
            if ('cancel-comment-reply-link' === $link->getAttribute('id')) return $link;
        }
        return null;
    }

    /**
     * Selectors, inside the form Core renders, for the labels and submit button
     * among these source elements. A label is addressed by the Core field it
     * names, so a rule for one field's label does not reach the others; a rule
     * for every label of the form addresses every rendered label.
     *
     * @param list<DOMElement> $elements
     * @return array{labels: list<string>, submit: string|null}
     */
    public static function renderedControls(array $elements): array
    {
        $labels = array();
        $submit = null;
        $forms = new \SplObjectStorage();
        foreach ($elements as $element) {
            $tag = strtolower($element->tagName);
            $isLabel = 'label' === $tag;
            if (!$isLabel && !self::isSubmit($element)) continue;
            $form = SourceDom::ancestorElement($element, 'form');
            if (null === $form || !self::matches($form)) continue;
            if (!$isLabel) {
                $submit = self::SUBMIT;
                continue;
            }
            $forms[$form] = (isset($forms[$form]) ? $forms[$form] : 0) + 1;
            $field = $element->getAttribute('for');
            if (in_array($field, self::LABELLED_FIELDS, true)) $labels[] = 'label[for="' . $field . '"]';
        }
        foreach ($forms as $form) {
            $count = $form->getElementsByTagName('label')->length;
            // A sole label says nothing about the labels of other fields.
            if ($count === $forms[$form] && ($count > 1 || array() === $labels)) return array('labels' => array('label'), 'submit' => $submit);
        }
        return array('labels' => array_values(array_unique($labels)), 'submit' => $submit);
    }

    /**
     * Rules that give the rendered controls back the browser's font wherever
     * the source form's own controls leave it unstated. Core's block styles and
     * the global button style make them inherit the page's instead.
     */
    public static function browserFontRules(DOMElement $form, StyleResolver $resolver): string
    {
        $rules = array();
        foreach ($form->getElementsByTagName('*') as $control) {
            $name = $control->getAttribute('name');
            if (self::isSubmit($control)) {
                // Two classes: above the global button style, which can print later.
                $selector = '.wp-block-post-comments-form.wp-block-post-comments-form :where(.comment-form ' . self::SUBMIT . ')';
            } elseif (in_array(strtolower($control->tagName), array('input', 'textarea'), true) && in_array($name, self::TEXT_FIELDS, true)) {
                // One type: above Core's :where() defaults, below the source's state rules.
                $selector = ':where(.wp-block-post-comments-form .comment-form) ' . strtolower($control->tagName) . ':where([name="' . $name . '"])';
            } else {
                continue;
            }
            $properties = NativeButtonChrome::userAgentFontProperties($control, $resolver);
            if (array() !== $properties) $rules[$selector] = $selector . '{' . implode(';', array_map(static fn (string $property): string => $property . ':revert', $properties)) . '}';
        }
        return implode('', $rules);
    }

    /** A button without a type submits its form; an input does not. */
    private static function isSubmit(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        $type = strtolower(trim($element->getAttribute('type')));
        return 'submit' === $type ? in_array($tag, array('input', 'button'), true) : 'button' === $tag && '' === $type;
    }
}
