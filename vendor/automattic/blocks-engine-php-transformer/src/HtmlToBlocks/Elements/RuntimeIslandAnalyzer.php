<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ResponsiveMediaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;

/**
 * Runtime-target and runtime-island recognition.
 *
 * Decides which elements carry a runtime contract the block output cannot
 * express natively — canvas and DOM targets, app-shell roots, workspace
 * surfaces, bounded data-attribute targets — and records the islands and
 * preservation fallbacks that follow. It owns its DOM queries and is
 * exercised without a transformer.
 */
final class RuntimeIslandAnalyzer implements RuntimeDomTargets
{
    /**
     * Tags a bare runtime selector may name.
     *
     * @var array<int, string>
     */
    private const RUNTIME_TAG_SELECTORS = array( 'button', 'input', 'select', 'textarea', 'ul', 'ol', 'li', 'span', 'menu', 'menuitem' );

    /**
     * Generic class/id tokens that usually mark a JS-owned application surface
     * rather than editorial content. Used only with runtime selector evidence.
     *
     * @var array<int, string>
     */
    private const RUNTIME_APP_ROOT_TOKENS = array(
        'app', 'application', 'board', 'canvas', 'dashboard', 'desktop', 'editor',
        'explorer', 'instrument', 'lab', 'playground', 'rack', 'scene', 'shell',
        'simulator', 'stage', 'studio', 'terminal', 'viewport', 'workspace', 'world',
    );

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier $sourceElementClassifier,
        private readonly PseudoFormAnalyzer $pseudoFormAnalyzer
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function captureCanvasFallback(DOMElement $element, array &$fallbacks): void
    {
        $this->session->fallbackEmitter()->captureCanvasFallback($element, $fallbacks, $this->session->runtimeDomState());
    }

    public function isRuntimeCanvasTarget(DOMElement $element): bool
    {
        return $this->session->runtimeSelectorState()->targetsCanvas($element);
    }

    /**
     * Whether the element is a canvas that stays blank: no shipped script
     * names it, and it has no fallback content or accessible name to keep.
     */
    public function isInertCanvas(DOMElement $element): bool
    {
        if ( 'canvas' !== strtolower($element->tagName) || '' !== trim($element->textContent ?? '') || 0 !== SourceDom::childElementCount($element) ) {
            return false;
        }
        // The effect attribute binds the canvas block's own view script.
        foreach ( array( 'aria-label', 'aria-labelledby', 'title', 'data-blocks-engine-canvas-effect' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                return false;
            }
        }

        return array() === SourceDom::eventMetadata($element)
            && ! $this->isRuntimeCanvasTarget($element)
            && ! $this->isRuntimeDomTarget($element)
            && ! DataAttributeReferences::isCanvasScriptReferenced($this->session, $element);
    }

    public function isRuntimeDomTarget(DOMElement $element): bool
    {
        // The dialog's view script finds a close control it can name without
        // the capture binding; any other one closes only through it.
        $captureClose = '' !== trim(SourceDom::attr($element, CaptureEvidence::DIALOG_CLOSE));
        if ($captureClose && ! SourceDom::isNamedDialogCloseControl($element)) return true;
        // The capture's disclosure script addresses every close control by
        // that binding. A projected dialog no longer closes through it.
        $spentSelector = $captureClose && SourceDom::isInsideProjectedDialog($element) ? '[' . CaptureEvidence::DIALOG_CLOSE . ']' : null;
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id && $this->session->runtimeSelectorState()->hasDom('#' . $id) && ! $this->isPresentationalRuntimeSelector('#' . $id) ) {
            return true;
        }

        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $class ) {
            if ( '' !== $class && $this->session->runtimeSelectorState()->hasDom('.' . $class) && ! $this->isPresentationalRuntimeSelector('.' . $class) ) {
                return true;
            }
        }

        foreach ( array_keys($this->session->runtimeSelectorState()->domSelectors()) as $selector ) {
            if ( $selector !== $spentSelector && ! $this->isPresentationalRuntimeSelector((string) $selector) && $this->elementMatchesRuntimeSelector($element, (string) $selector) ) {
                return true;
            }
        }

        return false;
    }

    public function hasRuntimeTargetInSubtree(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $this->isDeclaredRuntimeDomTarget($descendant) ) {
                return true;
            }
        }
        return false;
    }

    private function isDeclaredRuntimeDomTarget(DOMElement $element): bool
    {
        foreach (array_keys($this->session->runtimeSelectorState()->domSelectors()) as $selector) {
            if (str_starts_with((string) $selector, '#') && substr((string) $selector, 1) === SourceDom::attr($element, 'id')) {
                return true;
            }
            if (str_starts_with((string) $selector, '.') && in_array(substr((string) $selector, 1), SourceDom::classNames($element), true)) {
                return true;
            }
            if ($this->elementMatchesRuntimeSelector($element, (string) $selector)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int,string> */
    public function runtimeDomSelectorsForElement(DOMElement $element): array
    {
        $selectors = array();
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id && $this->session->runtimeSelectorState()->hasDom('#' . $id) ) $selectors[] = '#' . $id;
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $class ) if ( '' !== $class && $this->session->runtimeSelectorState()->hasDom('.' . $class) ) $selectors[] = '.' . $class;
        foreach ( array_keys($this->session->runtimeSelectorState()->domSelectors()) as $selector ) {
            if ( str_starts_with((string) $selector, '.') || str_starts_with((string) $selector, '#') || strtolower((string) $selector) === strtolower($element->tagName) ) continue;
            if ( ! $this->isPresentationalRuntimeSelector((string) $selector) && $this->elementMatchesRuntimeSelector($element, (string) $selector) ) $selectors[] = (string) $selector;
        }
        return array_values(array_unique($selectors));
    }

    /**
     * Whether a table without rows must stay the source `<table>`. Scripts fill
     * such tables, often through lookups the selector evidence cannot read
     * (`#rows tbody`), so an id is enough. Malformed markup can also leave
     * content between the sections, which no block can own.
     */
    public function shouldPreserveRowlessTable(DOMElement $table): bool
    {
        if ( $this->isRuntimeDomTarget($table) || $this->hasRuntimeTargetInSubtree($table) ) {
            return true;
        }
        foreach ( SourceDom::subtreeElements($table) as $element ) {
            if ( '' !== SourceDom::attr($element, 'id') || array() !== SourceDom::eventMetadata($element) ) {
                return true;
            }
            if ( null === SourceDom::ancestorElement($element, 'caption')
                && ! in_array(strtolower($element->tagName), array( 'table', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot' ), true)
            ) {
                return true;
            }
        }

        return false;
    }

    /** Core table rows and sections cannot save selector hooks, even when populated. */
    public function shouldPreserveRuntimeTable(DOMElement $element): bool
    {
        if ( 'table' !== strtolower($element->tagName) ) {
            return false;
        }

        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( in_array(strtolower($descendant->tagName), array( 'thead', 'tbody', 'tfoot', 'tr' ), true)
                && $this->isRuntimeDomTarget($descendant)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records a client-rendered app shell as a runtime island when it must be
     * preserved, so the caller keeps its markup.
     */
    public function recordRuntimeAppShell(DOMElement $element): bool
    {
        if ( ! $this->shouldPreserveRuntimeAppShell($element) ) {
            return false;
        }
        $targets = $this->runtimeTargetsInSubtree($element, 8);
        $this->recordRuntimeIsland($element, 'app_shell', 'runtime_app_shell', 'client_script_execution', array(
            'events' => SourceDom::eventMetadata($element),
            'target_count' => count($targets),
            'targets' => $targets,
            'app_shell_signals' => $this->runtimeAppShellSignals($element),
            'required_scripts' => $this->session->fallbackEmitter()->requiredScriptsForElement($element),
        ));

        return true;
    }

    public function shouldPreserveRuntimeAppShell(DOMElement $element): bool
    {
        if ( ! $this->session->runtimeSelectorState()->hasRuntimeTargets() ) {
            return false;
        }

        $tagName = strtolower($element->tagName);
        if ( ShellLandmarkPolicy::isGlobalShellLandmarkTag($tagName) ) {
            return false;
        }

        // Every container asks this about its whole subtree. Few carry a
        // signal, so read those before matching descendants against every
        // runtime selector.
        if ( ! $this->hasRuntimeAppRootToken($element)
            && ( in_array($tagName, array( 'body', 'main' ), true) || ! $this->hasWorkspaceSurface($element) )
        ) {
            return false;
        }

        // A frame around the site's own navigation is the page layout. Its
        // chrome and content convert natively, and the script surfaces inside
        // it are judged on their own.
        return $this->appShellRuntimeTargetCount($element, 2) >= 2 && ! $this->holdsSiteNavigation($element);
    }

    /** Whether a subtree holds a navigation landmark with links of its own. */
    private function holdsSiteNavigation(DOMElement $element): bool
    {
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( 'nav' !== strtolower($descendant->tagName) && 'navigation' !== SourceDom::role($descendant) ) {
                continue;
            }
            $links = 0;
            foreach ( $descendant->getElementsByTagName('a') as $link ) {
                if ( '' !== trim(SourceDom::attr($link, 'href')) && 2 <= ++$links ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Runtime targets that make a subtree an application surface. A captured
     * document scope is a rendered snapshot whose runtime is declared through
     * attribute bindings; native owners retain those attributes element by
     * element (authored buttons, layout shells, captured dialogs), so such a
     * binding is not evidence that a script owns the whole subtree. Captured
     * disclosure toggles likewise own bounded panels, not the surrounding page.
     */
    private function appShellRuntimeTargetCount(DOMElement $element, int $limit): int
    {
        $count = 0;
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( $this->isRuntimeCanvasTarget($descendant)
                || ( $this->isRuntimeDomTarget($descendant)
                    && ! $this->isCapturedAttributeRuntimeBinding($descendant)
                    && ! $this->isCapturedDialogRuntimeBinding($descendant)
                    && ! $descendant->hasAttribute(CaptureEvidence::COMPONENT_DISCLOSURE)
                )
            ) {
                if ( ++$count >= $limit ) {
                    break;
                }
            }
        }

        return $count;
    }

    /** Dialog controls own a bounded panel, not the surrounding page. */
    public function isCapturedDialogRuntimeBinding(DOMElement $element, bool $allowUnboundCapture = false): bool
    {
        if ( SourceDom::isBoundCapturedDialogTrigger($element) || SourceDom::isBoundCapturedDialogCloser($element) ) {
            return true;
        }

        foreach ( array(CaptureEvidence::DIALOG_TRIGGER, CaptureEvidence::DIALOG_CLOSE, CaptureEvidence::DIALOG_PANEL) as $binding ) {
            $key = trim(SourceDom::attr($element, $binding));
            if ( '' === $key ) continue;
            // Transparent child conversion can retain an isolated capture
            // binding even when its corresponding panel is absent.
            if ( $allowUnboundCapture ) return true;
            $panel = $element->ownerDocument?->getElementById($key);
            if ( $panel instanceof DOMElement && $key === SourceDom::attr($panel, CaptureEvidence::DIALOG_PANEL) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a runtime DOM target inside a declared capture document scope is
     * addressed only through attribute selectors (never by its id or classes).
     */
    private function isCapturedAttributeRuntimeBinding(DOMElement $element): bool
    {
        $root = SourceDom::documentVariantRoot($element);
        if ( ! $root || ! $root->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) ) {
            return false;
        }

        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id && $this->session->runtimeSelectorState()->hasDom('#' . $id) && ! $this->isPresentationalRuntimeSelector('#' . $id) ) {
            return false;
        }
        foreach ( SourceDom::classNames($element) as $class ) {
            if ( $this->session->runtimeSelectorState()->hasDom('.' . $class) && ! $this->isPresentationalRuntimeSelector('.' . $class) ) {
                return false;
            }
        }
        foreach ( array_keys($this->session->runtimeSelectorState()->domSelectors()) as $selector ) {
            $selector = (string) $selector;
            if ( $this->isPresentationalRuntimeSelector($selector) || ! $this->elementMatchesRuntimeSelector($element, $selector) ) {
                continue;
            }
            $identity = (string) preg_replace('/\[[^\]]*\]/', '', $selector);
            if ( ! str_contains($selector, '[') || str_contains($identity, '#') || str_contains($identity, '.') ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function runtimeTargetsInSubtree(DOMElement $element, int $limit): array
    {
        $targets = array();
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( $this->isRuntimeDomTarget($descendant) || $this->isRuntimeCanvasTarget($descendant) ) {
                $targets[] = array_filter(array(
                    'selector'   => SourceDom::runtimeIslandSelector($descendant),
                    'tag'        => strtolower($descendant->tagName),
                    'attributes' => $this->boundedRuntimeTargetAttributes($descendant),
                ), static fn (mixed $value): bool => '' !== $value && array() !== $value);
            }

            if ( count($targets) >= $limit ) {
                break;
            }
        }

        return $targets;
    }

    public function shouldRecordRuntimeHtmlSubtreeIsland(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'article', 'aside', 'div', 'main', 'section' ), true) ) {
            return false;
        }

        if ( $this->isRuntimeDomTarget($element) ) {
            return false;
        }

        if ( 0 < count($this->runtimeTargetsInSubtree($element, 1)) ) {
            return true;
        }

        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            $tagName = strtolower($descendant->tagName);
            if ( 'form' === $tagName && FormControlClassifier::hasDataEntryControls($descendant) ) {
                return true;
            }
            if ( in_array($tagName, array( 'canvas', 'template' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    public function recordRuntimeIslandsForPreservedHtmlBlocks(array $blocks): void
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }

            if ( 'core/html' === ($block['blockName'] ?? '') ) {
                $content = is_array($block['attrs'] ?? null) && is_scalar($block['attrs']['content'] ?? null) ? (string) $block['attrs']['content'] : '';
                $element = $this->preservedHtmlRootElement($content);
                if ( $element instanceof DOMElement && $this->shouldRecordRuntimeHtmlSubtreeIsland($element) ) {
                    $targets = $this->runtimeTargetsInSubtree($element, 8);
                    $this->recordRuntimeIsland($element, 'app_shell', 'runtime_html_subtree', 'client_script_execution', array(
                        'events'            => SourceDom::eventMetadata($element),
                        'target_count'      => count($targets),
                        'targets'           => $targets,
                        'app_shell_signals' => $this->runtimeAppShellSignals($element),
                        'required_scripts'  => $this->session->fallbackEmitter()->requiredScriptsForElement($element),
                    ));
                }
            }

            if ( isset($block['innerBlocks']) && is_array($block['innerBlocks']) ) {
                $this->recordRuntimeIslandsForPreservedHtmlBlocks($block['innerBlocks']);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    public function runtimeAppShellSignals(DOMElement $element): array
    {
        $signals = array();
        if ( $this->hasRuntimeAppRootToken($element) ) {
            $signals[] = 'app_root_token';
        }
        if ( $this->hasWorkspaceSurface($element) ) {
            $signals[] = 'workspace_surface';
        }

        return array_values(array_unique($signals));
    }

    public function hasRuntimeAppRootToken(DOMElement $element): bool
    {
        $tokens = preg_split('/[^A-Za-z0-9]+/', strtolower(trim(SourceDom::authorIdentityAttribute($element, 'id') . ' ' . SourceDom::authorIdentityAttribute($element, 'class')))) ?: array();
        foreach ( $tokens as $token ) {
            if ( in_array($token, self::RUNTIME_APP_ROOT_TOKENS, true) ) {
                return true;
            }
        }

        return false;
    }

    public function textareaIsRuntimeWorkspaceSurface(DOMElement $textarea, DOMElement $root): bool
    {
        if ( ! $this->isRuntimeDomTarget($textarea) || FormControlClassifier::hasFormAncestor($textarea) ) {
            return false;
        }

        // A plain wrapper that pairs data entry with a submit action is a
        // pseudo-form, not an editor surface. Only a non-control target inside
        // that same candidate upgrades it to a runtime workspace.
        for ( $ancestor = $textarea->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( $this->pseudoFormAnalyzer->isPseudoForm($ancestor) ) {
                return $ancestor === $root && $this->hasNonFormControlRuntimeTarget($ancestor);
            }
            if ( $ancestor === $root ) {
                break;
            }
        }

        return true;
    }

    public function hasNonFormControlRuntimeTarget(DOMElement $element): bool
    {
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( $this->isRuntimeDomTarget($descendant) && ! FormControlClassifier::isControlElement($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    public function boundedRuntimeTargetAttributes(DOMElement $element): array
    {
        $attributes = array();
        foreach ( array( 'id', 'class', 'role', 'aria-label', 'type', 'name' ) as $name ) {
            $value = trim(SourceDom::attr($element, $name));
            if ( '' !== $value ) {
                $attributes[$name] = mb_strcut($value, 0, 160, 'UTF-8');
            }
        }

        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( str_starts_with(strtolower($attribute->name), 'data-') ) {
                $attributes[$attribute->name] = mb_strcut((string) $attribute->value, 0, 160, 'UTF-8');
            }
        }

        return $attributes;
    }

    public function shouldPreserveDataAttributeRuntimeTarget(DOMElement $element): bool
    {
        return $this->isDataAttributeRuntimeTarget($element)
            && ! $this->retainsDataAttributeRuntimeTargetInShell($element)
            && ! $this->retainsRuntimeTextLeafInRichText($element)
            && ! $this->retainsRuntimeParagraph($element)
            // An image-only custom element host belongs to the media path, which
            // keeps a non-inert host verbatim as responsive media.
            && null === SourceDom::imageOnlyCustomElement($element);
    }

    /**
     * A plain container addressed through a data attribute keeps its source
     * attributes on an editable layout-shell wrapper around native children,
     * so no native pattern may claim it and drop the attribute. Presentation-only
     * animation hooks are not runtime targets and keep decomposing.
     */
    public function retainsDataAttributeRuntimeTargetInShell(DOMElement $element): bool
    {
        return $this->isDataAttributeRuntimeTarget($element)
            && $this->isRuntimeDomTarget($element)
            && $this->canRetainRuntimeDomContractNatively($element, ($this->session->generatedBlockRegistry()?->blockName('layout-shell') ?? ''));
    }

    private function isDataAttributeRuntimeTarget(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'canvas', 'form', 'script' ), true) || FormControlClassifier::isControlElement($element) || AuthoredButtonBlockGenerator::canRetainRoleButton($element) || SourceDom::isDocumentVariantRoot($element) ) {
            return false;
        }
        // Declared document scopes preserve wrapper state through the existing
        // layout-shell save contract while children remain editable blocks.
        $root = SourceDom::documentVariantRoot($element);
        if ($root && $root->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && in_array($tagName, array('div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav'), true)) foreach ($element->attributes ?? array() as $attribute) {
            if (LayoutShellBlockGenerator::isBooleanAttribute(strtolower($attribute->name))) return false;
        }

        foreach ( array_keys($this->session->runtimeSelectorState()->domSelectors()) as $selector ) {
            if ( str_contains((string) $selector, '[') && $this->elementMatchesRuntimeSelector($element, (string) $selector) ) {
                return true;
            }
        }

        return false;
    }

    public function isPresentationalRuntimeSelector(string $selector): bool
    {
        return $this->sourceElementClassifier->isPresentationalAnimationSelector($selector) && ! $this->session->runtimeSelectorState()->hasBehavioral($selector);
    }

    public function elementMatchesRuntimeSelector(DOMElement $element, string $selector): bool
    {
        return RuntimeSelectorVocabulary::matchesElement($element, $selector, array( 'canvas', 'svg', ...self::RUNTIME_TAG_SELECTORS ));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordRuntimeIsland(DOMElement $element, string $kind, string $reason, string $runtimeRequirement, array $metadata = array()): void
    {
        $this->session->fallbackEmitter()->recordRuntimeIsland($element, $kind, $reason, $runtimeRequirement, $metadata, $this->session->runtimeDomState());
    }

    public function recordNativeRuntimeDomPreservation(DOMElement $element, string $blockName, bool $includeRichTextDescendants = false): void
    {
        $elements = array($element);
        if ($includeRichTextDescendants) {
            foreach (SourceDom::descendantElements($element) as $descendant) {
                if ($this->sourceElementClassifier->isInlineContentElement(strtolower($descendant->tagName))) {
                    $elements[] = $descendant;
                }
            }
        }
        foreach ($elements as $target) {
            foreach ($this->runtimeDomSelectorsForElement($target) as $selector) {
                $this->session->runtimeDomState()->recordPreservation($blockName, strtolower($target->tagName), $selector);
            }
        }
    }

    public function recordRuntimeDomFallback(DOMElement $element, string $blockName): void
    {
        foreach ($this->runtimeDomSelectorsForElement($element) as $selector) {
            $this->session->runtimeDomState()->recordFallback($blockName, strtolower($element->tagName), $selector);
        }
    }

    public function recordBlockRuntimeDomContract(DOMElement $element, string $blockName): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ! $this->isRuntimeDomTarget($element)
            || FormControlClassifier::isControlElement($element)
            || in_array($tagName, array( 'canvas', 'form', 'script' ), true)
        ) {
            return false;
        }

        if ( ! $this->canRetainRuntimeDomContractNatively($element, $blockName) ) {
            $this->recordRuntimeIsland($element, 'dom', 'runtime_dom_target', 'client_script_execution', array(
                'events'           => SourceDom::eventMetadata($element),
                'required_scripts' => $this->session->fallbackEmitter()->requiredScriptsForElement($element),
            ));
            $this->recordRuntimeDomFallback($element, $blockName);
        } else {
            $this->recordNativeRuntimeDomPreservation($element, $blockName, in_array($blockName, array( 'core/paragraph', 'core/heading' ), true));
        }

        return true;
    }

    /**
     * Source hooks a dynamic block cannot save but must render for the script
     * that finds it: its data-* attributes, role and aria state other than the
     * label. They ride in block metadata and are applied when WordPress renders
     * the block (WordPressSitePlan's runtime attribute filter).
     *
     * @return array<string, string>
     */
    public function runtimeAttributesCarriedBy(DOMElement $element, string $blockName): array
    {
        $attributes = $this->authorSelectorAttributesCarriedBy($element);
        // Generated content reads its text from the element's own attribute
        // (`content:attr(data-initials)`), which no core block saves.
        $read = array_flip($this->session->sourceStyleResolutionState()->generatedContentDataAttributes($element));
        if (array() !== $read) $attributes += array_intersect_key(\Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute::staticAttributes(SourceDom::htmlAttributes($element)), $read);
        if (! ('core/navigation' === $blockName && 'nav' === strtolower($element->tagName))
            && ! ('core/paragraph' === $blockName && $this->retainsRuntimeParagraph($element))) return $attributes;
        if (! $this->isRuntimeDomTarget($element)) return $attributes;
        foreach ($element->attributes ?? array() as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (str_starts_with($name, 'data-blocks-engine-') || ! preg_match('/^(?:data-(?!wp-)[a-z0-9_.:-]+|aria-(?!label$)[a-z]+|role)$/D', $name)) continue;
            $value = (string) $attribute->nodeValue;
            if (strlen($value) > 300 || preg_match('/javascript\s*:/i', $value)) continue;
            $attributes[$name] = $value;
        }
        ksort($attributes);

        return $attributes;
    }

    /**
     * Source data predicates without a marker must remain live on their carrier.
     * Use the existing render-attribute transport rather than freeze dynamic
     * pseudo states or retain every presentation-only source attribute.
     *
     * @return array<string, string>
     */
    private function authorSelectorAttributesCarriedBy(DOMElement $element): array
    {
        $attributes = array();
        $sourceAttributes = \Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute::staticAttributes(SourceDom::htmlAttributes($element));
        if (array() === array_filter(array_keys($sourceAttributes), static fn (string $name): bool => str_starts_with($name, 'data-'))) return array();
        $author = $this->session->authorStyleAnalysis();
        foreach ($author->dataAttributeSelectorCompoundCandidates($element) as $selector) {
            $carried = array_intersect_key($sourceAttributes, array_flip($selector['names']));
            if (array() === $carried || !\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches($element, $selector['parsed'])['matches']) continue;
            $marker = $this->session->authorSelectorProjectionState()->attributeMarker($element->getNodePath() ?? '', $selector['selector']);
            if ('' !== $marker) continue;
            foreach ($carried as $name => $value) {
                $attributes[$name] = $value;
            }
        }
        return $attributes;
    }

    private function hasBlockLevelChildElement(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $this->sourceElementClassifier->isInlineContentElement(strtolower($child->tagName)) ) {
                return true;
            }
        }

        return false;
    }

    /** Inline text saves its script-addressed source element verbatim in rich text. */
    public function retainsRuntimeTextLeafInRichText(DOMElement $element): bool
    {
        return $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName))
            && $this->isRuntimeDomTarget($element)
            && ((SourceDom::isStandaloneTextLeaf($element) && $this->isAddressedOnlyByAttributes($element))
                || $this->hasTextOnlyRuntimeContent($element));
    }

    public function retainsRuntimeParagraph(DOMElement $element): bool
    {
        return 'p' === strtolower($element->tagName)
            && $element->hasChildNodes()
            && $this->isRuntimeDomTarget($element)
            && $this->hasTextOnlyRuntimeContent($element);
    }

    private function hasTextOnlyRuntimeContent(DOMElement $element): bool
    {
        if (array() !== SourceDom::eventMetadata($element)) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && 'br' !== strtolower($child->tagName)) return false;
        }
        $scripts = array_column($this->session->runtimeBehaviorState()->runtimeProjectionScriptAssets(), 'content');
        foreach ($element->ownerDocument?->getElementsByTagName('script') ?? array() as $script) {
            $scripts[] = $script->textContent;
        }
        $analyzer = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeScriptEvidenceAnalyzer();
        $hasMutation = false;
        foreach ($this->runtimeDomSelectorsForElement($element) as $selector) {
            if (! $analyzer->hasTextOnlyMutations(implode("\n", $scripts), (string) $selector)) return false;
            $hasMutation = true;
        }
        return $hasMutation;
    }

    private function isAddressedOnlyByAttributes(DOMElement $element): bool
    {
        foreach ($this->runtimeDomSelectorsForElement($element) as $selector) {
            if ( ! str_starts_with((string) $selector, '[') ) {
                return false;
            }
        }

        return true;
    }

    public function canRetainRuntimeDomContractNatively(DOMElement $element, string $blockName): bool
    {
        if ($blockName === ($this->session->generatedBlockRegistry()?->blockName('authored-button') ?? '') && AuthoredButtonBlockGenerator::isRoleButton($element)) return true;
        // Responsive media saves the source element verbatim, so every id, class
        // and attribute a runtime selector addresses survives on the frontend.
        $responsiveMedia = ($this->session->generatedBlockRegistry()?->blockName(ResponsiveMediaBlockGenerator::LOCAL_NAME) ?? '');
        if ('' !== $responsiveMedia && $blockName === $responsiveMedia) return true;
        if ($blockName === ($this->session->generatedBlockRegistry()?->blockName('layout-shell') ?? '') && in_array(strtolower($element->tagName), array('div', 'span', 'article', 'aside', 'header', 'footer', 'main', 'section', 'nav'), true)) {
            $root = SourceDom::documentVariantRoot($element);
            if ($root && $root->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE)) return true;
            // A captured gallery frame is the gallery runtime's own contract:
            // the shell saves its frame attributes and `hidden` state verbatim,
            // and the runtime only flips them, so the frame stays editable.
            if ($element->hasAttribute(CaptureEvidence::GALLERY_FRAME) && $element->parentNode instanceof DOMElement && $element->parentNode->hasAttribute(CaptureEvidence::GALLERY_STAGE)) return true;
        }
        // The authored hidden marker is the exact save() DOM contract for these
        // companion blocks. A native editable marker is not a runtime island.
        if ('span' === strtolower($element->tagName) && $element->hasAttribute('hidden') && (
            ($blockName === ($this->session->generatedBlockRegistry()?->blockName('live-clock') ?? '') && $element->hasAttribute('data-blocks-engine-live-clock'))
            || ($blockName === ($this->session->generatedBlockRegistry()?->blockName('motion-sequence') ?? '') && $element->hasAttribute('data-blocks-engine-motion-steps'))
        )) return true;
        // Core navigation renders its <nav> dynamically: the anchor and aria-label
        // supports carry id and label, and the remaining hooks travel as
        // render-time attributes (see runtimeAttributesCarriedBy()).
        if ('core/navigation' === $blockName && 'nav' === strtolower($element->tagName)) return true;
        $isLayoutShell = $blockName === ($this->session->generatedBlockRegistry()?->blockName('layout-shell') ?? '');
        if ( ! $isLayoutShell && ! in_array($blockName, array('core/group', 'core/paragraph', 'core/heading'), true) ) {
            return false;
        }

        // Group can serialize these semantic wrappers exactly. Generic div app
        // surfaces retain their existing bounded-island treatment, unless a
        // layout-shell carries the source attributes verbatim around editable
        // children.
        if ('core/group' === $blockName && ! in_array(strtolower($element->tagName), array('article', 'aside', 'footer', 'header', 'main', 'section'), true)) {
            return false;
        }
        // The shell saves the source wrapper verbatim, so an empty mount point the
        // script fills, a `hidden` panel the script reveals, and a container of
        // controls the script binds all keep their exact DOM contract while their
        // children stay editable blocks (a hidden shell shows itself in the editor
        // while selected). A text-only wrapper lowers to a paragraph instead, which
        // cannot carry the attribute.
        // An empty paragraph is the same mount point: a status line the script
        // reveals and writes once a form is sent. With nothing inside, the shell
        // saves it exactly as the source wrote it.
        $emptyParagraph = 'p' === strtolower($element->tagName) && ! $element->hasChildNodes();
        if ( $isLayoutShell && (
            ( ! in_array(strtolower($element->tagName), array('article', 'aside', 'div', 'footer', 'header', 'main', 'section'), true) && ! $emptyParagraph )
            || ( ! $this->hasBlockLevelChildElement($element) && '' !== trim($element->textContent) )
        ) ) {
            return false;
        }

        if (array_intersect($this->runtimeAppShellSignals($element), array('app_root_token', 'workspace_surface'))) {
            return false;
        }

        foreach (SourceDom::descendantElements($element) as $descendant) {
            $tagName = strtolower($descendant->tagName);
            if (in_array($tagName, array('canvas', 'form', 'template'), true)) {
                return false;
            }
            // Inside a shell, a control converts to a native block that saves the
            // `data-*` hooks a script finds it by. A control the script finds any
            // other way (its class or id, whose state the script rewrites) keeps
            // the whole container as one island.
            if (in_array($tagName, array('button', 'input', 'select', 'textarea'), true)
                && ( ! $isLayoutShell || ( $this->isRuntimeDomTarget($descendant) && ! $this->isAddressedOnlyByAttributes($descendant) ) )
            ) {
                return false;
            }
        }

        return true;
    }

    public function isSafeTransparentCustomElement(DOMElement $element, bool $allowMotionStructure = false, bool $requireOrdinaryFlow = false): bool
    {
        if ( $requireOrdinaryFlow ) {
            foreach ( array( 'role', 'aria-label', 'aria-labelledby' ) as $attribute ) {
                if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                    return false;
                }
            }
            if ( ( new CustomElementRuntimeDependency() )->hasProvenRuntimeDependency(
                $element,
                $this->session->runtimeBehaviorState()->runtimeScriptMetadata(),
                $this->session->runtimeBehaviorState()->runtimeProjectionScriptAssets()
            ) ) {
                return false;
            }
        }
        foreach ( SourceDom::subtreeElements($element) as $candidate ) {
            if ( ! $candidate instanceof DOMElement ) {
                continue;
            }

            if ( $requireOrdinaryFlow && (
                $candidate->hasAttribute('slot')
                || $candidate->hasAttribute('hidden')
                || in_array(strtolower($candidate->tagName), array( 'slot', 'shadow', 'content', 'template', 'script', 'style', 'math', 'img', 'picture', 'video', 'audio', 'iframe', 'object', 'embed', 'canvas', 'details', 'dialog', 'form', 'input', 'select', 'textarea' ), true)
                || ( $candidate !== $element && \Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags::isUnknownHtmlElement($candidate) )
            ) ) {
                return false;
            }

            // Captured dialog bindings retain their bounded control or panel
            // during child conversion; they do not own the surrounding host.
            // Other runtime targets still require the complete custom element.
            if ( ( $this->isRuntimeDomTarget($candidate) && ! $this->isCapturedDialogRuntimeBinding($candidate, true) )
                || array() !== SourceDom::eventMetadata($candidate)
                || (! $allowMotionStructure && $this->hasMotionPresentation($candidate))
            ) {
                return false;
            }

            foreach ( $candidate->attributes as $attribute ) {
                if ( str_starts_with(strtolower($attribute->name), 'data-wp-') ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether an element with a motion word in its class or id may move: it
     * presents motion, or a script of the page spells out one of its names. A
     * slider whose script the page no longer loads does neither.
     */
    public function isMotionSurface(DOMElement $element): bool
    {
        return $this->sourceElementClassifier->hasMotionStructureToken($element)
            && ( $this->session->runtimeSelectorState()->mayNameMotion(array_values(array_filter(array_merge(SourceDom::classNames($element), array( trim(SourceDom::attr($element, 'id')) )))))
                || $this->hasMotionPresentation($element) );
    }

    /** Class/id motion words alone do not establish a runtime-owned surface. */
    private function hasMotionPresentation(DOMElement $element): bool
    {
        if ( ! $this->sourceElementClassifier->hasMotionStructureToken($element) ) {
            return false;
        }

        $declarations = SourceDeclarations::inline($element);
        foreach ( $this->session->authorStyleRuleCandidates($element) as $candidate ) {
            if ( ($candidate['parsed']['supported'] ?? false)
                && $this->session->sourceStyleResolutionState()->selectorMatchCache->matches($element, $candidate['selector'], $candidate['parsed'])['matches']
            ) {
                $declarations = array_merge($declarations, $candidate['declarations']);
            }
        }
        if ( \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EntranceAnimation::matches(
            $declarations,
            $this->session->authorStyleAnalysis()->combinedCss(),
            (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade($this->session->sourceStyleResolutionState()))->customProperties($element)
        ) ) {
            $declarations = array_filter($declarations, static fn (string $property): bool => ! str_starts_with($property, 'animation') && 'transform' !== $property, ARRAY_FILTER_USE_KEY);
        }
        foreach ( $declarations as $property => $value ) {
            if ( 1 === preg_match('/^(?:animation(?:-|$)|transform$|translate$|rotate$|scale$|perspective$)/', $property)
                && ! in_array(strtolower(trim($value)), array('', 'none', 'initial', 'inherit', 'unset'), true)
            ) {
                return true;
            }
        }
        // Positioned slide stacks are also motion topology, even before a
        // runtime has written its first transform onto the track.
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $this->sourceElementClassifier->isCarouselSlideChild($descendant)
                && in_array(SourceDeclarations::inline($descendant)['position'] ?? '', array('absolute', 'fixed'), true)
            ) {
                return true;
            }
        }
        return false;
    }

    private function hasWorkspaceSurface(DOMElement $element): bool
    {
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            $tagName = strtolower($descendant->tagName);
            // Only these can be a surface; skip the ancestor walk for the rest.
            if ( ! in_array($tagName, array( 'canvas', 'iframe', 'textarea' ), true) && ! $descendant->hasAttribute('contenteditable') ) {
                continue;
            }
            // Templates and their contents are inert, not visitor workspaces.
            if ( 'template' === $tagName || SourceDom::hasNonAuthoredAncestor($descendant) ) {
                continue;
            }
            // A canvas hidden from assistive technology is a decorative backdrop,
            // not a surface the visitor works in, so it does not make its wrapper
            // an application shell.
            if ( 'canvas' === $tagName && ! SourceDom::hasAriaHiddenAncestor($descendant) ) {
                return true;
            }
            // An iframe loading a third-party document by https URL is a content
            // embed. Inline (srcdoc), blank or relative-URL frames host an app surface.
            if ( 'iframe' === $tagName && ( $descendant->hasAttribute('srcdoc') || ! $this->sourceElementClassifier->isSafeVisualIframeUrl(trim(SourceDom::attr($descendant, 'src'))) ) ) {
                return true;
            }
            if ( 'textarea' === $tagName && $this->textareaIsRuntimeWorkspaceSurface($descendant, $element) ) {
                return true;
            }
            if ( in_array(strtolower(trim(SourceDom::attr($descendant, 'contenteditable'))), array('true', 'plaintext-only'), true) ) {
                return true;
            }
        }

        return false;
    }

    private function preservedHtmlRootElement(string $html): ?DOMElement
    {
        if ( '' === trim($html) ) {
            return null;
        }

        $document = HtmlSerialization::parseFragment('<body>' . SourceDom::normalizeHtml5VoidElements($html) . '</body>');

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return null;
        }

        foreach ( $body->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return $child;
            }
        }

        return null;
    }
}
