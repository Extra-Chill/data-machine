<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CopyToClipboardBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\PassiveIcon;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Closure;
use DOMDocument;
use DOMElement;
use DOMText;
use LogicException;
use SplObjectStorage;

/**
 * Keeps a copy-to-clipboard control's behavior. A control core/button can
 * express (a text label) stays that core button, and its metadata names the
 * payload the theme publishes as the copy contract. An SVG-only media action
 * can use the native button box around an editable image. Other controls use
 * the companion block.
 */
final class CopyToClipboardConverter implements ElementConverter
{
    /** @var list<string> */
    private const COPY_VERBS = array(
        'copy', 'copied',
        'copier', 'copie',
        'kopieren', 'kopiert',
        'copiar', 'copiado', 'copiada',
        'copia', 'copiare', 'copiato',
        'kopiuj', 'kopiera', 'kopier', 'kopioi',
    );

    /** Nouns that make a copy label name a link, whose payload is a URL. */
    private const LINK_NOUNS = array(
        'link', 'url', 'address',
        'enlace', 'vinculo', 'hipervinculo',
        'lien', 'adresse',
        'collegamento',
        'odnosnik', 'lank', 'lenke', 'linkki',
    );

    /** Controls and control captions, whose text is never a copy payload. */
    private const CONTROL_TAGS = array( 'button' => true, 'select' => true, 'label' => true );

    /** A clipboard write in source script. */
    private const CLIPBOARD_WRITE = '/\\bclipboard\\s*(?:\\?\\.|\\.)\\s*write(?:Text)?\\s*\\(|\\bexecCommand\\s*\\(\\s*[\'"]copy[\'"]/';

    /** How far, in bytes, an attribute read may sit from a clipboard write and still feed it. */
    private const SCRIPT_BINDING_WINDOW = 240;

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly ?PatternTreeConverter $tree = null,
        private readonly ?Closure $withDeviceVisibility = null,
        private readonly ?Closure $inlineSvgButton = null
    ) {
    }

    /**
     * Strip capture-only markup before even fallback islands can serialize it.
     *
     * @return SplObjectStorage<DOMElement, array{action: string, mediaToken: string}>
     */
    public static function detachActions(DOMElement $root): SplObjectStorage
    {
        /** @var SplObjectStorage<DOMElement, array{action: string, mediaToken: string}> $actions */
        $actions = new SplObjectStorage();
        $targets = $buttons = $covers = array();
        $attributes = CaptureEvidence::buttonActionAttributes();
        foreach ( $attributes as $attribute ) {
            $root->removeAttribute($attribute);
        }
        foreach ( $root->getElementsByTagName('*') as $element ) {
            $tag = strtolower($element->tagName);
            $action = $element->getAttribute(CaptureEvidence::ACTION);
            $key = $element->getAttribute(CaptureEvidence::MEDIA_KEY);
            $reference = $element->getAttribute(CaptureEvidence::ACTION_MEDIA);
            $cover = $element->getAttribute(CaptureEvidence::MEDIA_COVER);
            foreach ( $attributes as $attribute ) {
                $element->removeAttribute($attribute);
            }
            if ( 'button' === $tag ) {
                if ( in_array($action, array( 'copy-page-address', 'print' ), true) ) {
                    $actions[$element] = array( 'action' => $action, 'mediaToken' => '' );
                } elseif ( 'play-media' === $action && '' !== $reference ) {
                    $buttons[$reference][] = $element;
                }
            }
            if ( '' !== $key && in_array($tag, array( 'video', 'audio' ), true) && '' !== MediaLowering::sourceUrl($element) ) {
                $targets[$key][] = $element;
            }
            if ( '' !== $cover ) {
                $covers[$cover][] = $element;
            }
        }
        foreach ( $buttons as $key => $controls ) {
            if ( ! isset($targets[$key]) ) {
                continue;
            }
            // An opaque capture key need not be a CSS identifier. Encode it
            // losslessly so it is safe as a class token and in a selector.
            $token = bin2hex((string) $key);
            foreach ( $controls as $control ) {
                $actions[$control] = array( 'action' => 'play-media', 'mediaToken' => $token );
            }
            foreach ( array( 'target' => $targets[$key], 'cover' => $covers[$key] ?? array() ) as $role => $elements ) {
                foreach ( $elements as $element ) {
                    $className = EngineMarker::CAPTURED_MEDIA_CLASS_PREFIX . $role . '-' . $token;
                    if ( 'target' === $role && 'audio' === strtolower($element->tagName) && ! $element->hasAttribute('controls') ) {
                        $className .= ' ' . MediaLowering::DORMANT_AUDIO_CLASS;
                    }
                    $element->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($element, 'class'), $className));
                }
            }
        }

        return $actions;
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( ! $this->isCopyControlElement($element, $tagName) ) {
            return ConversionOutcome::unhandled();
        }

        $action = $this->session->capturedButtonAction($element);
        if ( null !== $action ) {
            $native = 'play-media' === $action['action'] ? $this->corePlayButton($element, $action['mediaToken']) : null;

            return ConversionOutcome::handled($native ?? $this->block($element, '', $action['action'], $action['mediaToken']));
        }

        if ( ! $this->hasCopyAffordance($element) ) {
            return ConversionOutcome::unhandled();
        }

        $copyText = $this->resolveCopyText($element);
        if ( '' === $copyText ) {
            // The control still lowers natively; nothing falls back to raw HTML,
            // so the lost copy behavior is a conversion diagnostic, not a fallback.
            $this->session->transformationEvidenceState()->recordConversionDiagnostic(FallbackDiagnostic::build(array(
                'code' => 'interactive_control_behavior_lost',
                'severity' => 'warning',
                'type' => 'html',
                'reason' => 'interactive_control_behavior_lost',
                'diagnostic_code' => 'interactive_control_behavior_lost',
                'message' => 'A copy control was recognized but its copy target could not be resolved from the source.',
                'source_format' => 'html',
                'tag' => strtolower($element->tagName),
                'selector' => SourceDom::elementSelector($element),
                'attributes' => SourceDom::htmlAttributes($element),
                'context' => array(
                    'parent_tag' => SourceDom::closestTagName($element) ?? '',
                    'ancestor_tags' => SourceDom::ancestorTags($element),
                ),
            )));

            return ConversionOutcome::unhandled();
        }

        return ConversionOutcome::handled($this->coreButton($element, $copyText, $fallbacks) ?? $this->block($element, $copyText));
    }

    /**
     * The control as the core/button the native button path lowers it to,
     * carrying the copy payload in metadata, or null when core/button cannot
     * hold its content.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    private function coreButton(DOMElement $element, string $copyText, array &$fallbacks): ?array
    {
        // core/button's label is phrasing RichText: artwork would become alt
        // text and a nested form-control payload would leave the control.
        if ( null === $this->tree || '' === $this->visibleLabel($element) || $this->hasNonPhrasingContent($element) ) {
            return null;
        }
        $candidateFallbacks = $fallbacks;
        $block = $this->tree->patterns($element, $candidateFallbacks, array( ButtonPattern::class ));
        if ( 'core/buttons' === ($block['blockName'] ?? null) && 1 === count($block['innerBlocks'] ?? array()) ) {
            $button = &$block['innerBlocks'][0];
        } elseif ( 'core/button' === ($block['blockName'] ?? null) ) {
            $button = &$block;
        } else {
            return null;
        }
        if ( 'core/button' !== ($button['blockName'] ?? null) || array() !== ($button['innerBlocks'] ?? array()) ) {
            return null;
        }
        // The theme's copy script works from the first click, so the control
        // does not keep a disabled state a source script would have lifted.
        unset($button['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY]['disabled']);
        if ( array() === ($button['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? null) ) {
            unset($button['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY]);
        }
        // core/button has no accessible-name attribute; the authored name
        // rides with the payload so the theme can publish it on the control.
        $button['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD] = array_filter(array(
            'text' => $copyText,
            'announcement' => 'Copied',
            'label' => trim(SourceDom::attr($element, 'aria-label')),
        ), static fn (string $value, string $key): bool => 'text' === $key || '' !== $value, ARRAY_FILTER_USE_BOTH);
        unset($button);
        $fallbacks = $candidateFallbacks;

        return $block;
    }

    /** @return array<string, mixed>|null */
    private function corePlayButton(DOMElement $element, string $mediaToken): ?array
    {
        $icon = $element->firstElementChild;
        if ( null === $this->inlineSvgButton || ! $icon instanceof DOMElement || 1 !== SourceDom::childElementCount($element)
            || 'svg' !== strtolower($icon->tagName) || '' !== $this->visibleTextExcluding($element, $icon)
            || '' === PassiveIcon::sanitize(SourceDom::outerHtml($icon)) ) {
            return null;
        }
        $block = ($this->inlineSvgButton)($element, $icon);
        if ( null === $block ) {
            return null;
        }
        // The editable group publishes as the actual button around its icon.
        // The action script binds to that button, not to an editor wrapper.
        $box = &$block['attrs']['metadata']['blocksEngineControlBox'];
        unset($box['disabled']);
        $box['type'] = 'button';
        $box['aria-label'] = $this->recordedActionName($element, '');
        if ( '' === $box['aria-label'] ) {
            $box['aria-label'] = 'Play';
        }
        $box['data-blocks-engine-button-action'] = 'play-media';
        $box['data-blocks-engine-action-media'] = $mediaToken;

        return $block;
    }

    private function hasNonPhrasingContent(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! in_array(strtolower($descendant->tagName), array( 'span', 'strong', 'b', 'em', 'i', 'u', 'small', 'mark', 'sub', 'sup', 'abbr', 'code', 'br' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function block(DOMElement $element, string $copyText, string $action = '', string $mediaToken = ''): array
    {
        $generator = new CopyToClipboardBlockGenerator();
        $registry = $this->session->generatedBlockRegistry()
            ?? throw new LogicException('Generated block registry has not been prepared for this transform.');
        $registry->register(CopyToClipboardBlockGenerator::class, $generator->definition($registry->namespace()));
        $label = $this->visibleLabel($element);
        $ariaLabel = trim(SourceDom::attr($element, 'aria-label'));
        if ( '' === $ariaLabel ) {
            $ariaLabel = trim(SourceDom::attr($element, 'title'));
        }
        $iconHtml = $this->iconHtml($element);
        if ( '' !== $action ) {
            // SVG titles are part of the icon's name, not a visible button label.
            $label = $this->visibleTextExcluding($element, null, array( 'svg' => true, 'img' => true ));
            $ariaLabel = $this->recordedActionName($element, $label);
            if ( '' === $iconHtml ) {
                $icon = $element->getElementsByTagName('svg')->item(0) ?? $element->getElementsByTagName('img')->item(0);
                $iconHtml = $icon instanceof DOMElement ? SourceDom::outerHtml($icon) : '';
            }
            // The generated block retains the button and its icon as source
            // boxes, so their author rules should still target those boxes.
            $selectors = $this->session->authorSelectorProjectionState();
            $selectors->markRetainedSourcePath($element->getNodePath() ?? '');
            foreach ( $element->getElementsByTagName('*') as $descendant ) {
                $selectors->markRetainedSourcePath($descendant->getNodePath() ?? '');
            }
        }
        $attrs = array_filter(array(
            'id' => SourceDom::attr($element, 'id'),
            'ariaLabel' => $ariaLabel,
            'className' => SourceDom::attr($element, 'class'),
            'style' => SourceDom::attr($element, 'style'),
            'label' => $label,
            'copyText' => $copyText,
            // Not named `action`: site plan steps resolve that name as a form's URL.
            'buttonAction' => $action,
            'mediaToken' => $mediaToken,
            'iconHtml' => $generator->safeIcon($iconHtml),
            'copiedAnnouncement' => in_array($action, array( 'print', 'play-media' ), true) ? '' : 'Copied',
        ), static fn (mixed $value): bool => '' !== $value);
        if ( 'play-media' === $action && null !== $this->withDeviceVisibility ) {
            $attrs = ($this->withDeviceVisibility)($attrs, $element);
        }
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($registry->blockName(CopyToClipboardBlockGenerator::LOCAL_NAME), $attrs, $markup);
    }

    private function isCopyControlElement(DOMElement $element, string $tagName = ''): bool
    {
        $tagName = '' !== $tagName ? $tagName : strtolower($element->tagName);
        if ( 'button' === $tagName ) {
            return true;
        }
        if ( 'button' === strtolower(SourceDom::attr($element, 'role')) ) {
            return true;
        }
        if ( 'a' !== $tagName ) {
            return false;
        }

        return $this->hasClipboardContract($element) || $this->isNonNavigatingHref($element);
    }

    /**
     * Copy evidence: a clipboard contract, a clipboard handler, a copy-intent
     * accessible name, or a source script that writes to the clipboard where
     * it reads the control's `data-copy*` attribute. A `data-copy*` attribute
     * alone is not evidence: "copy" also names duplicate and clone commands.
     */
    private function hasCopyAffordance(DOMElement $element): bool
    {
        return $this->hasClipboardContract($element)
            || $this->hasCopyHandler($element)
            || $this->isCopyIntentName($this->accessibleName($element))
            || $this->hasScriptBoundCopyAttribute($element);
    }

    /** A clipboard.js-style `data-clipboard*` attribute, or a `data-copy-*` attribute that names the copied payload. */
    private function hasClipboardContract(DOMElement $element): bool
    {
        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( 1 === preg_match('/^data-(?:clipboard(?:-[a-z0-9-]+)?|copy-(?:text|target|selector|value|content))$/', strtolower($attribute->nodeName)) ) {
                return true;
            }
        }

        return false;
    }

    private function hasScriptBoundCopyAttribute(DOMElement $element): bool
    {
        $references = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( 1 !== preg_match('/^data-copy(?:-([a-z0-9-]+))?$/', $name, $matches) ) {
                continue;
            }
            $property = 'copy' . str_replace(' ', '', ucwords(str_replace('-', ' ', $matches[1] ?? '')));
            $references[] = preg_quote($name, '/') . '(?![a-z0-9-])';
            $references[] = $this->datasetRead($property);
        }
        if ( array() === $references ) {
            return false;
        }
        $reference = '/' . implode('|', $references) . '/';
        foreach ( $this->session->runtimeBehaviorState()->runtimeProjectionScriptAssets() as $asset ) {
            $script = (string) ($asset['content'] ?? '');
            if ( '' === $script || ! preg_match_all(self::CLIPBOARD_WRITE, $script, $writes, PREG_OFFSET_CAPTURE) ) {
                continue;
            }
            foreach ( $writes[0] as list( $write, $offset ) ) {
                $start = max(0, $offset - self::SCRIPT_BINDING_WINDOW);
                $window = substr($script, $start, $offset - $start + strlen($write) + self::SCRIPT_BINDING_WINDOW);
                if ( 1 === preg_match($reference, $window) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function datasetRead(string $property): string
    {
        return 'dataset\\s*(?:(?:\\?\\.|\\.)\\s*' . $property . '(?![A-Za-z0-9_$])|\\[\\s*[\'"]' . $property . '[\'"]\\s*\\])';
    }

    /**
     * The element a bare `data-copy` value names by id, or null when the value
     * is the payload itself. A script that writes the value to the clipboard
     * makes it literal; one that looks the value up makes it a reference. A
     * capture can omit that script, so without either the value is a reference
     * only when the id belongs to the content beside the control.
     */
    private function referencedCopyTarget(DOMElement $element, string $value): ?DOMElement
    {
        $target = $this->elementBySelector($element, '#' . $value);
        if ( null === $target ) {
            return null;
        }
        $scripts = DataAttributeReferences::documentScripts($this->session, $element);
        $read = '(?:[\w$]+\s*(?:\?\.|\.)\s*)*(?:' . $this->datasetRead('copy') . '|getAttribute\s*\(\s*[\'"]data-copy[\'"]\s*\))';
        if ( $this->scriptPassesValue($scripts, '\bwriteText\s*\(\s*', '\s*\)', $read) ) {
            return null;
        }
        if ( $this->scriptPassesValue($scripts, '\bgetElementById\s*\(\s*', '\s*\)', $read)
            || $this->scriptPassesValue($scripts, '(?:\bquerySelector(?:All)?|\$|\bjQuery)\s*\(\s*(?:[\'"]#[\'"]\s*\+\s*|`#\$\{\s*)(?:CSS\s*\.\s*escape\s*\(\s*)?', '\s*[)}]', $read) ) {
            return $target;
        }

        return $this->isAdjacentCopyValue($element, $target) ? $target : null;
    }

    /** Whether a script passes the read value to a call, directly or through a variable assigned just before it. */
    private function scriptPassesValue(string $scripts, string $before, string $after, string $read): bool
    {
        return 1 === preg_match('/' . $before . $read . $after . '/', $scripts)
            || 1 === preg_match('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*=\s*' . $read . '(?=\s*[;,\r\n]).{0,' . self::SCRIPT_BINDING_WINDOW . '}?' . $before . '\1' . $after . '/s', $scripts);
    }

    /**
     * Whether the target is a value, not a heading or section whose id is a
     * link anchor, inside the nearest ancestor of the control with content.
     */
    private function isAdjacentCopyValue(DOMElement $element, DOMElement $target): bool
    {
        if ( 1 === preg_match('/^h[1-6]$/i', $target->tagName) || $this->hasNonPhrasingContent($target) || '' === $this->targetPayload($target) ) {
            return false;
        }
        for ( $scope = $element->parentNode; $scope instanceof DOMElement && ! $scope->isSameNode($target); $scope = $scope->parentNode ) {
            for ( $node = $target->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( $node->isSameNode($scope) ) {
                    return true;
                }
            }
            if ( '' !== $this->visibleTextExcluding($scope, $element, self::CONTROL_TAGS) ) {
                return false;
            }
        }

        return false;
    }

    /** The text a referenced element supplies: a form control's value verbatim, else its text. */
    private function targetPayload(DOMElement $target): string
    {
        return match ( strtolower($target->tagName) ) {
            'input' => SourceDom::attr($target, 'value'),
            'textarea' => $target->textContent ?? '',
            default => $this->normalizeText($target->textContent ?? ''),
        };
    }

    private function hasCopyHandler(DOMElement $element): bool
    {
        foreach ( array( 'onclick', 'onchange' ) as $attribute ) {
            $value = SourceDom::attr($element, $attribute);
            if ( '' !== $value && 1 === preg_match('/clipboard|execCommand\s*\(\s*[\'"]copy[\'"]/i', $value) ) {
                return true;
            }
        }

        return false;
    }

    private function isNonNavigatingHref(DOMElement $element): bool
    {
        $href = trim(SourceDom::attr($element, 'href'));

        return '' === $href || '#' === $href || 1 === preg_match('/^javascript:\s*(?:void\s*\(\s*0*\s*\)|void\s+0)?\s*;?\s*$/i', $href);
    }

    private function resolveCopyText(DOMElement $element): string
    {
        $contract = $this->clipboardContract($element);
        if ( '' !== $contract['text'] ) {
            return $this->normalizeText($contract['text']);
        }
        if ( '' !== $contract['target'] ) {
            $target = $this->elementBySelector($element, $contract['target']);
            if ( $target instanceof DOMElement ) {
                $text = $this->targetPayload($target);
                if ( '' !== trim($text) ) {
                    return $text;
                }
            }
        }

        $payload = $this->formControlPayload($element);
        if ( '' !== $payload ) {
            return $payload;
        }

        $handlerText = $this->handlerCopyText($element);
        if ( '' !== $handlerText ) {
            return $handlerText;
        }

        return $this->ancestorCopyText($element);
    }

    private function namesLink(string $name): bool
    {
        $words = preg_split('/[^a-z0-9]+/', $this->normalizeName($name), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($words) && array() !== array_intersect($words, self::LINK_NOUNS);
    }

    /** @return array{text: string, target: string} */
    private function clipboardContract(DOMElement $element): array
    {
        $text = '';
        $target = '';
        foreach ( $element->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( 1 !== preg_match('/^data-(?:clipboard|copy)(?:-([a-z0-9-]+))?$/', $name, $matches) ) {
                continue;
            }
            $suffix = $matches[1] ?? '';
            $value = trim((string) ($attribute->nodeValue ?? ''));
            if ( '' === $value ) {
                continue;
            }
            if ( in_array($suffix, array( 'target', 'selector' ), true) ) {
                $target = $value;
                continue;
            }
            if ( str_starts_with($value, '#') ) {
                $target = $value;
                continue;
            }
            if ( 'data-copy' === $name && null !== $this->referencedCopyTarget($element, $value) ) {
                $target = '#' . $value;
                continue;
            }
            if ( in_array($suffix, array( '', 'text', 'value', 'content' ), true) ) {
                $text = $value;
            }
        }

        return array( 'text' => $text, 'target' => $target );
    }

    private function handlerCopyText(DOMElement $element): string
    {
        foreach ( array( 'onclick', 'onchange' ) as $attribute ) {
            $value = SourceDom::attr($element, $attribute);
            if ( 1 === preg_match('/clipboard\.writeText\s*\(\s*([\'"])(.*?)\1/s', $value, $matches) ) {
                return $this->normalizeText(html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }

        return '';
    }

    private function ancestorCopyText(DOMElement $element): string
    {
        $label = $this->visibleLabel($element);
        $namesLink = $this->namesLink($this->accessibleName($element));
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $tag = strtolower($parent->tagName);
            if ( in_array($tag, array( 'body', 'html' ), true) ) {
                break;
            }
            if ( $this->containsOtherCopyControl($parent, $element) ) {
                break;
            }
            $payload = $this->formControlPayload($parent);
            if ( '' !== $payload ) {
                return $payload;
            }
            // Controls and their captions are not content. A scope whose only
            // text is links is an action row; its link labels are not copied.
            if ( '' === $this->visibleTextExcluding($parent, $element, self::CONTROL_TAGS + array( 'a' => true )) ) {
                continue;
            }
            $text = $this->visibleTextExcluding($parent, $element, self::CONTROL_TAGS);
            if ( '' === $text || $text === $label || $this->isCopyIntentName($text) ) {
                continue;
            }

            // "Copy link" copies a URL. Prose around the control, such as a
            // share drawer's heading and network labels, is not that link.
            return ! $namesLink || 1 === preg_match('~^https?://\S+$~i', $text) ? $text : '';
        }

        return '';
    }

    /**
     * The first rendered textarea or input value under the root, copied
     * verbatim so code keeps its line breaks and indentation. A `hidden`
     * subtree is not rendered, so it supplies no payload.
     */
    private function formControlPayload(DOMElement $root): string
    {
        foreach ( $root->getElementsByTagName('*') as $payload ) {
            $tag = strtolower($payload->tagName);
            if ( ! in_array($tag, array( 'textarea', 'input' ), true) || $this->isInHiddenSubtree($payload, $root) ) {
                continue;
            }
            $text = 'input' === $tag ? SourceDom::attr($payload, 'value') : ($payload->textContent ?? '');
            if ( '' !== trim($text) ) {
                return $text;
            }
        }

        return '';
    }

    private function isInHiddenSubtree(DOMElement $node, DOMElement $root): bool
    {
        for ( $current = $node; $current instanceof DOMElement && ! $current->isSameNode($root); $current = $current->parentNode ) {
            if ( $current->hasAttribute('hidden') ) {
                return true;
            }
        }

        return false;
    }

    private function containsOtherCopyControl(DOMElement $root, DOMElement $current): bool
    {
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || $candidate->isSameNode($current) ) {
                continue;
            }
            if ( $this->isCopyControlElement($candidate) && $this->hasCopyAffordance($candidate) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, true> $skippedTags Tags whose text is not counted, beyond form-control payloads. */
    private function visibleTextExcluding(DOMElement $root, ?DOMElement $excluded = null, array $skippedTags = array()): string
    {
        $text = '';
        $walk = function (mixed $node) use (&$walk, &$text, $excluded, $skippedTags): void {
            if ( $node instanceof DOMElement
                && ( ( null !== $excluded && $node->isSameNode($excluded) )
                    || $node->hasAttribute('hidden')
                    || 'true' === strtolower(SourceDom::attr($node, 'aria-hidden'))
                    || in_array(strtolower($node->tagName), array( 'textarea', 'input' ), true)
                    || isset($skippedTags[ strtolower($node->tagName) ])
                    || ( array() !== $skippedTags && 'button' === strtolower(SourceDom::attr($node, 'role')) ) ) ) {
                return;
            }
            if ( $node instanceof DOMText ) {
                $text .= $node->textContent;
                return;
            }
            if ( $node instanceof DOMElement ) {
                foreach ( $node->childNodes as $child ) {
                    $walk($child);
                }
            }
        };
        foreach ( $root->childNodes as $child ) {
            $walk($child);
        }

        return $this->normalizeText($text);
    }

    private function elementBySelector(DOMElement $context, string $selector): ?DOMElement
    {
        $selector = trim($selector);
        if ( 1 !== preg_match('/^#([A-Za-z][\w:-]*)$/', $selector, $matches) ) {
            return null;
        }
        $id = $matches[1];
        $document = $context->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return null;
        }
        $found = $document->getElementById($id);
        if ( $found instanceof DOMElement ) {
            return $found;
        }
        foreach ( $document->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $id === $candidate->getAttribute('id') ) {
                return $candidate;
            }
        }

        return null;
    }

    private function recordedActionName(DOMElement $element, string $label): string
    {
        $names = array();
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'aria-labelledby')) as $id ) {
            $target = $this->elementBySelector($element, '#' . $id);
            if ( null !== $target ) {
                $names[] = $this->normalizeText($target->textContent ?? '');
            }
        }
        $referencedName = trim(implode(' ', $names));
        $ariaLabel = trim(SourceDom::attr($element, 'aria-label'));
        foreach ( array( $referencedName, $ariaLabel, $label ) as $name ) {
            if ( '' !== $name ) {
                return $name;
            }
        }

        $image = $element->getElementsByTagName('img')->item(0);
        $alt = $image instanceof DOMElement ? trim(SourceDom::attr($image, 'alt')) : '';

        return '' !== $alt ? $alt : $this->accessibleName($element);
    }

    private function accessibleName(DOMElement $element): string
    {
        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $value = trim(SourceDom::attr($element, $attribute));
            if ( '' !== $value ) {
                return $value;
            }
        }
        $labelledBy = trim(SourceDom::attr($element, 'aria-labelledby'));
        if ( '' !== $labelledBy && $element->ownerDocument instanceof DOMDocument ) {
            $label = $this->elementBySelector($element, '#' . $labelledBy);
            if ( $label instanceof DOMElement ) {
                return $this->normalizeText($label->textContent ?? '');
            }
        }

        return $this->visibleLabel($element);
    }

    private function visibleLabel(DOMElement $element): string
    {
        return $this->visibleTextExcluding($element);
    }

    private function iconHtml(DOMElement $element): string
    {
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ( 'img' === $tag || 'svg' === $tag ) {
                return SourceDom::outerHtml($child);
            }
        }

        return '';
    }

    private function isCopyIntentName(string $name): bool
    {
        $normalized = $this->normalizeName($name);
        if ( '' === $normalized || str_contains($normalized, 'copyright') ) {
            return false;
        }
        if ( in_array($normalized, self::COPY_VERBS, true) ) {
            return true;
        }
        foreach ( self::COPY_VERBS as $verb ) {
            if ( str_starts_with($normalized, $verb . ' ') ) {
                return true;
            }
        }

        return false;
    }

    private function normalizeName(string $value): string
    {
        $value = mb_strtolower($this->normalizeText($value), 'UTF-8');
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return is_string($transliterated) && '' !== $transliterated ? strtolower($transliterated) : $value;
    }

    private function normalizeText(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
