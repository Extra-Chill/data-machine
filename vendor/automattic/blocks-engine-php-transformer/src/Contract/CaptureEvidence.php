<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Contract;

/**
 * Blocks Engine's producer-neutral capture-evidence vocabulary.
 *
 * A capture tool records what it observed in the rendered source (document
 * variants, dialog and disclosure bindings, galleries, collections, glyph
 * colour, ...) as attributes, classes and sidecar schemas on the captured
 * HTML. These names are the input contract Blocks Engine reads; any capture
 * producer may emit them. Values and their grammar are documented in
 * docs/contracts/capture-evidence.md. Every name the transformer reads or
 * emits is declared here once and referenced by constant; the
 * capture-evidence contract test fails on a literal elsewhere in src/ and on
 * an entry nothing uses. Names listed in PUBLISHED_FOR_DOWNSTREAM are not read
 * by Blocks Engine; they are published for downstream importers or ahead of
 * engine reader support so producers can emit them first.
 */
final class CaptureEvidence
{
    /** Prefix of every capture-evidence data attribute. */
    public const ATTRIBUTE_PREFIX = 'data-blocks-engine-capture-';

    /** Unsupported component marker; removed only when its owning evidence is projected. */
    public const UNSUPPORTED = 'data-blocks-engine-capture-unsupported';

    /**
     * On a `<picture>`'s `<img>`: the rendition the browser rendered at the
     * capture viewport (an absolute or capture-relative URL, like `src`). It
     * resolves the picture's source selection; never emitted.
     */
    public const CURRENT_SOURCE = 'data-blocks-engine-capture-current-src';

    /** On `<html>`: `wordpress` when capture restored core runtime emoji images to text. */
    public const RUNTIME_EMOJI = 'data-blocks-engine-capture-runtime-emoji';

    /** On an iframe: its src names an opaque captured document asset. */
    public const EMBEDDED_DOCUMENT = 'data-blocks-engine-capture-embedded-document';

    /**
     * Class on the root element of a frame's document that the capture put in
     * the frame's place. Its parent is the frame's own box, whose capture
     * classes scope the document's styles.
     */
    public const INLINED_FRAME_ROOT_CLASS = 'data-blocks-engine-capture-frame-html';

    // Document variants and responsive documents.

    /** Presence marks an element as a body-equivalent captured document root. */
    public const DOCUMENT_SCOPE = 'data-blocks-engine-capture-document-scope';
    /** Profile identifier (`[a-z][a-z0-9_-]{0,63}`) of a declared document scope. */
    public const DEVICE_DOCUMENT = 'data-blocks-engine-capture-device-document';

    /**
     * On a captured document root: JSON list of the native scroll animations
     * the capture could not reproduce. A report about the capture that no
     * rule or script reads; never emitted.
     */
    public const NATIVE_LOSSES = 'data-blocks-engine-capture-native-losses';

    /** Device profile whose folded subtree this element represents. */
    public const DEVICE_ONLY = 'data-blocks-engine-capture-device-only';
    /** Device profile on which this element's subtree is hidden. */
    public const DEVICE_HIDE = 'data-blocks-engine-capture-device-hide';
    /** On `<html>`: the profile the device-selection runtime selected; written at runtime. */
    public const SELECTED_DOCUMENT = 'data-blocks-engine-capture-selected-document';

    /** Presence marks capture-runtime notice chrome, omitted from compiled content. */
    public const DEVICE_UNAVAILABLE = 'data-blocks-engine-capture-device-unavailable';

    /** Capture runtime stylesheet selecting which device document or subtree is shown. */
    public const DEVICE_VISIBILITY = 'data-blocks-engine-capture-device-visibility';
    /** Class on the root of the mobile copy of a responsive capture. */
    public const MOBILE_DOCUMENT_CLASS = 'data-blocks-engine-capture-mobile-document';
    /** Class on the root of the desktop (default) copy of a responsive capture. */
    public const DESKTOP_DOCUMENT_CLASS = 'data-blocks-engine-capture-desktop-document';

    /** Class on a root island holding the whole desktop frame of a route; its sibling island holds the phone frame. */
    public const DESKTOP_ONLY_CLASS = 'data-blocks-engine-capture-desktop-only';
    /** Class on a root island holding the whole phone frame of a route, beside its desktop-only island. */
    public const MOBILE_ONLY_CLASS = 'data-blocks-engine-capture-mobile-only';

    /** Whether a class marks one island of a root desktop-only/mobile-only island pair. */
    public static function isDeviceIslandClass(string $class): bool
    {
        return self::DESKTOP_ONLY_CLASS === $class || self::MOBILE_ONLY_CLASS === $class;
    }

    /** Device profile named by a capture document class (`data-blocks-engine-capture-<profile>-document`), or null. */
    public static function deviceDocumentProfile(string $class): ?string
    {
        return 1 === preg_match('/^' . preg_quote(self::ATTRIBUTE_PREFIX, '/') . '([a-z][a-z0-9_-]{0,63})-document$/', $class, $match) ? $match[1] : null;
    }

    /** Whether a class is the root class of one device document of a responsive capture. */
    public static function isDeviceDocumentClass(string $class): bool
    {
        return null !== self::deviceDocumentProfile($class);
    }

    /** Class prefix hooking an id-less element's width-scoped style rules; followed by 12 lowercase hex digits. */
    public const RESPONSIVE_PROJECTION_CLASS_PREFIX = 'data-blocks-engine-capture-responsive-';
    /**
     * Class prefix of a width-scoped alias for a class token a source script
     * toggles with the viewport; followed by 12 lowercase hex digits. The
     * alias name encodes the widths measured on its own route, and only the
     * rules the capture copied for it give it presentation.
     */
    public const VIEWPORT_CLASS_PREFIX = 'data-blocks-engine-capture-width-class-';
    /** Class prefix pairing responsive counterparts; followed by 12 lowercase hex digits. */
    public const RESPONSIVE_COUNTERPART_CLASS_PREFIX = 'data-blocks-engine-capture-responsive-counterpart-';
    /** Capture alias for a responsive dialog root class. */
    public const RESPONSIVE_CLASS_PREFIX = 'data-blocks-engine-capture-responsive-class-';
    /** Authored fragment shared by responsive target copies; ids remain variant-specific. */
    public const RESPONSIVE_FRAGMENT = 'data-blocks-engine-capture-responsive-fragment';
    /** Marks the capture's responsive-fragment resolver script; the theme ships its own runtime. */
    public const RESPONSIVE_FRAGMENT_RESOLVER = 'data-blocks-engine-capture-responsive-fragments';
    /** Source identity of a responsive counterpart element. */
    public const RESPONSIVE_SOURCE = 'data-blocks-engine-capture-responsive-source';
    /** Id suffix prefix for a non-default variant's copy of a shared id: `<id>--blocks-engine-capture-<variant>`. */
    public const VARIANT_ID_SUFFIX_PREFIX = '--data-blocks-engine-capture-';
    /** On `<style>`/`<link>`: the authored media condition, independent of the serialized `media` activation state. */
    public const SOURCE_MEDIA = 'data-blocks-engine-capture-source-media';
    /** Query token on the font URLs of a capture's device stylesheet variant, which a width-gated `<style>` `@import`s after the default response's `<link>`. */
    public const WIDTH_GATED_FONT_SOURCE = 'blocks-engine-capture-width-gated';
    /** On the document root: `BackCompat` when the source rendered in quirks mode. */
    public const COMPAT_MODE = 'data-blocks-engine-capture-compat-mode';
    /** On the document root: its classes that only a startup script set, which the import leaves out. */
    public const SCRIPT_CLASS = 'data-blocks-engine-capture-script-class';

    /** Presence: captured padding is script-owned, not a responsive authored constant. */
    public static function fluidIgnorePaddingAttribute(): string
    {
        return self::ATTRIBUTE_PREFIX . 'fluid-ignore-padding';
    }

    // Dialogs, dropdowns and their runtime state.

    /** Dialog binding key on the control that opens a captured panel. */
    public const DIALOG_TRIGGER = 'data-blocks-engine-capture-dialog-trigger';
    /** Dialog binding key on the captured panel; equals its trigger's key. */
    public const DIALOG_PANEL = 'data-blocks-engine-capture-dialog-panel';
    /** On a close control: the key of the dialog it closes. */
    public const DIALOG_CLOSE = 'data-blocks-engine-capture-dialog-close';
    /** Class on the close control the capture adds for a panel that has none. */
    public const GENERATED_CLOSE_CLASS = 'data-blocks-engine-capture-generated-close';
    /** JSON snapshot of the opened panel state, on the trigger. */
    public const DIALOG_PANEL_STATE = 'data-blocks-engine-capture-dialog-panel-state';
    /**
     * JSON {resting, opened} snapshots on an existing in-place panel.
     * Resting class/style/hidden own at-rest markup (style:null removes the
     * captured inline style); opened presentation belongs only to interaction.
     * hidden:false does not imply visibility: authored CSS can close the panel.
     */
    public const EXISTING_PANEL = 'data-blocks-engine-capture-existing-panel';
    /** Presence: capture replay has exposed the panel's resting presentation. */
    public const RESTING_PANEL = 'data-blocks-engine-capture-resting-panel';
    /** JSON list of ancestor attribute bindings toggled with the panel, on the trigger. */
    public const DIALOG_ANCESTOR_STATE = 'data-blocks-engine-capture-dialog-ancestor-state';
    /** Class-token deltas addressed relative to the authored dialog trigger. */
    public const DIALOG_TRIGGER_STATE = 'data-blocks-engine-capture-dialog-trigger-state';
    /** JSON {closed, opened}: the dialog trigger's own text at rest and while its panel is open, when they differ. */
    public const DIALOG_TRIGGER_LABEL = 'data-blocks-engine-capture-dialog-trigger-label';
    /** Reason the ancestor bindings could not be verified (for example `ancestor-limit`); carried onto the native dialog. */
    public const DIALOG_ANCESTOR_UNVERIFIED = 'data-blocks-engine-capture-dialog-ancestor-unverified';
    /** JSON {x, y} on a dropdown panel: CSS-pixel offset of its top-left corner from its trigger's, when source script placed it there. */
    public const DIALOG_ANCHOR = 'data-blocks-engine-capture-dialog-anchor';
    /** Presence: the panel was observed in place rather than in a portal. */
    public const OBSERVED_PLACEMENT = 'data-blocks-engine-capture-observed-placement';
    /** Class on an in-place dropdown panel. */
    public const DROPDOWN_CLASS = 'data-blocks-engine-capture-dropdown';
    /** Class on a captured dialog panel wrapper. */
    public const DIALOG_CLASS = 'data-blocks-engine-capture-dialog';
    /** Class on a captured `<details>` disclosure wrapper. */
    public const DISCLOSURE_CLASS = 'data-blocks-engine-capture-disclosure';

    // Disclosures.

    /** Marker on the capture's generated disclosure interpreter `<script>`. */
    public const DISCLOSURE_RUNTIME = 'data-blocks-engine-capture-disclosure-runtime';
    /** Observed accessible label of a disclosure control. */
    public const DISCLOSURE_LABEL = 'data-blocks-engine-capture-disclosure-label';
    /** Prefix of an SVG attribute value observed in the open state: `<prefix><attribute>`. */
    public const DISCLOSURE_OPEN_PREFIX = 'data-blocks-engine-capture-disclosure-open-';
    /** Prefix of an SVG attribute value observed in the closed state: `<prefix><attribute>`. */
    public const DISCLOSURE_CLOSED_PREFIX = 'data-blocks-engine-capture-disclosure-closed-';
    /** `true` on a disclosure panel driven by the capture's local disclosure shim. */
    public const LOCAL_DISCLOSURE = 'data-blocks-engine-capture-local-disclosure';
    /** Marker on the local disclosure shim `<script>`. */
    public const LOCAL_DISCLOSURE_RUNTIME = 'data-blocks-engine-capture-local-disclosure-runtime';
    /** `true` on a container whose disclosures are mutually exclusive. */
    public const EXCLUSIVE_DISCLOSURES = 'data-blocks-engine-capture-exclusive-disclosures';

    // Semantic component replay.

    public const TABS = 'data-blocks-engine-capture-tabs';
    public const COMPONENT_RUNTIME = 'data-blocks-engine-capture-component-runtime';
    public const COMPONENT_DISCLOSURE = 'data-blocks-engine-capture-component-disclosure';
    public const COMPONENT_DISCLOSURE_RUNTIME = 'data-blocks-engine-capture-component-disclosure-runtime';
    public const COMPONENT_CAROUSEL_RUNTIME = 'data-blocks-engine-capture-component-carousel-runtime';

    // Listboxes.

    /** Listbox binding key on the button that opens a captured listbox. */
    public const LISTBOX_TRIGGER = 'data-blocks-engine-capture-listbox-trigger';

    /** The script that opens a captured list and picks from it. */
    public const LISTBOX_RUNTIME = 'data-blocks-engine-capture-listbox-runtime';
    /** Listbox binding key on the captured option panel; equals its trigger's key. */
    public const LISTBOX_PANEL = 'data-blocks-engine-capture-listbox-panel';

    // Slideshows and galleries.

    /** Index of an observed slideshow slide. */
    public const CAPTURED_SLIDE = 'data-blocks-engine-capture-captured-slide';

    /** JSON list of `{width, framesPerView, start}`, one per captured width range, on a carousel's slide list. */
    public const CAROUSEL_VIEWS = 'data-blocks-engine-capture-carousel-views';

    /** Presence marks a captured gallery root. */
    public const GALLERY = 'data-blocks-engine-capture-gallery';
    /** JSON frame sequence of a captured gallery root. */
    public const GALLERY_SEQUENCE = 'data-blocks-engine-capture-gallery-sequence';
    /** Integer slot offset of a gallery image relative to the current frame. */
    public const GALLERY_SLOT = 'data-blocks-engine-capture-gallery-slot';
    /** Presence marks the gallery stage element. */
    public const GALLERY_STAGE = 'data-blocks-engine-capture-gallery-stage';
    /** Integer index of one captured frame inside the gallery stage. */
    public const GALLERY_FRAME = 'data-blocks-engine-capture-gallery-frame';
    /** Integer initial frame of a gallery list. */
    public const GALLERY_INITIAL = 'data-blocks-engine-capture-gallery-initial';
    /** Observed CSS `display` keyword of a gallery item. */
    public const GALLERY_DISPLAY = 'data-blocks-engine-capture-gallery-display';
    /** `-1` (previous) or `1` (next) on a gallery control. */
    public const GALLERY_DIRECTION = 'data-blocks-engine-capture-gallery-direction';
    /** `-1` (left) or `1` (right) on a control that scrolls the menu it sits in. */
    public const SCROLL_DIRECTION = 'data-blocks-engine-capture-scroll-direction';
    /** Source frame index carried on an emitted gallery item. */
    public const GALLERY_INDEX = 'data-blocks-engine-capture-gallery-index';
    /** Selector binding a gallery root to its interaction evidence. */
    public const GALLERY_SOURCE = 'data-blocks-engine-capture-gallery-source';
    /** Viewport width the gallery root was captured at. */
    public const GALLERY_CAPTURE_WIDTH = 'data-blocks-engine-capture-gallery-capture-width';
    /** Marker on the capture's gallery helper `<script>`. */
    public const GALLERY_RUNTIME = 'data-blocks-engine-capture-gallery-runtime';

    // Collections and filters.

    /** Collection id on a collection's item container. */
    public const COLLECTION = 'data-blocks-engine-capture-collection';
    /** Collection id on the collection's search field. */
    public const COLLECTION_FIELD = 'data-blocks-engine-capture-collection-field';
    /** Collection id on a category control. */
    public const COLLECTION_CATEGORY_CONTROL = 'data-blocks-engine-capture-collection-category-control';
    /** Category index of a category control. */
    public const COLLECTION_INDEX = 'data-blocks-engine-capture-collection-index';
    /** Collection id on the collection's empty state. */
    public const COLLECTION_EMPTY = 'data-blocks-engine-capture-collection-empty';
    /** Canonical item key of a collection item. */
    public const COLLECTION_ITEM = 'data-blocks-engine-capture-collection-item';
    /** JSON list of category memberships of a collection item. */
    public const COLLECTION_MEMBERS = 'data-blocks-engine-capture-collection-members';
    /** Copy id of a collection status label. */
    public const COLLECTION_STATUS = 'data-blocks-engine-capture-collection-status';
    /** Marker on the capture's collection helper `<script>`. */
    public const COLLECTION_RUNTIME = 'data-blocks-engine-capture-collection-runtime';
    /** Marker on the capture's collection visibility `<style>`. */
    public const COLLECTION_VISIBILITY = 'data-blocks-engine-capture-collection-visibility';
    /** Status label template with `{count}` / `{query}` tokens. */
    public const STATUS_TEMPLATE = 'data-blocks-engine-capture-status-template';
    /** Presence: the status label hides at a zero count. */
    public const STATUS_HIDE_ZERO = 'data-blocks-engine-capture-status-hide-zero';
    /** Probe token a finite-bootstrap status template must not contain. */
    public const NO_MATCH_PROBE = 'data-blocks-engine-capture-no-match';
    /** Probe token a finite-bootstrap status template must not contain. */
    public const FINITE_PROBE = 'data-blocks-engine-capture-finite-probe';

    // Choice groups and native controls.

    /** `true` when capture observed no effect from activating this control. */
    public const INERT_CONTROL = 'data-blocks-engine-capture-inert-control';
    public const COMMENT_FORM = 'data-blocks-engine-capture-comment-form';
    public const AUTHOR_PROFILE = 'data-blocks-engine-capture-author-profile';

    /** Observed page-address copy, print, or media playback action on a button. */
    public const ACTION = 'data-blocks-engine-capture-action';
    /** Media key referenced by a play-media button. */
    public const ACTION_MEDIA = 'data-blocks-engine-capture-action-media';
    /** Document-local key on a video or audio element. */
    public const MEDIA_KEY = 'data-blocks-engine-capture-media-key';
    /** Key of the media a disappearing overlay covered. */
    public const MEDIA_COVER = 'data-blocks-engine-capture-media-cover';

    /** Config key of a choice group the capture's choice runtime replays. */
    public const CHOICE_GROUP = 'data-blocks-engine-capture-choice-group';
    /** Capture-internal option index; stripped from projected choice markup. */
    public const CHOICE_INDEX = 'data-blocks-engine-capture-choice-index';
    /** Config key of the choice group that scrolls this container; stripped once projected. */
    public const CHOICE_SCROLLER = 'data-blocks-engine-capture-choice-scroller';
    /** JSON `{group, hidden?, text?}` on an element outside a choice group that its choices hide, show or relabel; stripped once projected. */
    public const CHOICE_EFFECT = 'data-blocks-engine-capture-choice-effect';
    /** Marker on the capture's choice-group runtime `<script>`. */
    public const CHOICE_RUNTIME = 'data-blocks-engine-capture-choice-runtime';
    /**
     * JSON version-1 native control state facts. Optional boolean `rendered`
     * records observed rendering: false makes the control non-authored;
     * omission preserves classification from markup alone.
     */
    public const NATIVE_CONTROL_STATE = 'data-blocks-engine-capture-native-control-state';
    /** Marker on the capture's native control helper `<script>`. */
    public const NATIVE_CONTROL_RUNTIME = 'data-blocks-engine-capture-native-control-runtime';

    // Presentation and diagnostics.

    /** Rendered glyph colour (`#rrggbb`) of an icon glyph. */
    public const GLYPH_COLOR = 'data-blocks-engine-capture-glyph-color';
    /** Diagnostic recording an anchor the capture could not resolve; not render-significant. */
    public const ANCHOR_UNRESOLVED = 'data-blocks-engine-capture-anchor-unresolved';
    /** On an empty placeholder: the fragment a route's link scrolls to. It belongs to that route, not to the element it sits in. */
    public const ANCHOR_TARGET = 'data-blocks-engine-capture-anchor-target';
    /** JSON scroll-entrance states, with optional `customProperties` listing CSS custom property names to keep inline. */
    public const VIEWPORT_ENTRANCE = 'data-blocks-engine-capture-viewport-entrance';
    /** Marks the capture's viewport-entrance activator script; engine-owned, not source behavior. */
    public const VIEWPORT_ENTRANCE_ACTIVATOR = 'data-blocks-engine-capture-viewport-entrances';
    /** JSON `{poses: [resting, activated]}`: the two CSS transforms a press turns the element between, showing content that faced away. */
    public const TRANSFORM_TOGGLE = 'data-blocks-engine-capture-transform-toggle';
    /** Marks the element whose activation turns the transform toggle it is or contains. */
    public const TRANSFORM_TOGGLE_TRIGGER = 'data-blocks-engine-capture-transform-toggle-trigger';
    /** Marks the capture's transform-toggle script; the theme ships its own runtime. */
    public const TRANSFORM_TOGGLE_RUNTIME = 'data-blocks-engine-capture-transform-toggle-runtime';
    /** JSON `{add, remove}`: the class tokens an element around a button and a text field gains and loses while the field is shown. */
    public const FIELD_REVEAL = 'data-blocks-engine-capture-field-reveal';
    /** Marks the button whose press shows and focuses that field. */
    public const FIELD_REVEAL_TRIGGER = 'data-blocks-engine-capture-field-reveal-trigger';
    /** Marks the capture's field-reveal script; the theme ships its own runtime. */
    public const FIELD_REVEAL_RUNTIME = 'data-blocks-engine-capture-field-reveal-runtime';
    /** On a runtime-owned region's root: the id of its record in the runtime-owned-regions sidecar. */
    public const RUNTIME_OWNER = 'data-blocks-engine-capture-runtime-owner';
    /** On an inline JSON `<script>`: names the capture sidecar it carries. */
    public const SOURCE_EVIDENCE = 'data-blocks-engine-capture-source-evidence';

    // Source-evidence keys.

    /** SOURCE_EVIDENCE value for capture-proven runtime roots handed to site owners. */
    public const RUNTIME_OWNED_REGIONS_EVIDENCE_KEY = 'runtime-owned-regions';

    // Sidecar schemas.

    /** Legacy inline captured interaction report, still accepted by readers. */
    public const CAPTURED_INTERACTIONS_V2_SCHEMA = 'blocks-engine-capture/captured-interactions/v2';

    /** `interaction-states.json`: captured interaction report. */
    public const CAPTURED_INTERACTIONS_SCHEMA = 'blocks-engine-capture/captured-interactions/v3';
    /** Capture receipt. */
    public const CAPTURE_RECEIPT_SCHEMA = 'blocks-engine-capture/capture-receipt/v1';
    /** Capture receipt `sourceInteractivity` record. */
    public const SOURCE_INTERACTIVITY_SCHEMA = 'blocks-engine-capture/source-interactivity/v1';
    /** Collection filter `finiteBootstrap` record. */
    public const FINITE_BOOTSTRAP_SCHEMA = 'blocks-engine-capture/finite-bootstrap/v1';
    /** Collection filter `finiteBootstrap.status` record. */
    public const COLLECTION_STATUS_SCHEMA = 'blocks-engine-capture/collection-status/v1';
    /** Inline `runtime-owned-regions` source evidence: capture-proven runtime roots handed to site owners. */
    public const RUNTIME_OWNED_REGIONS_SCHEMA = 'blocks-engine-capture/' . self::RUNTIME_OWNED_REGIONS_EVIDENCE_KEY . '/v1';

    // Recognized capture runtimes: sha256 of the trimmed `<script>` body.

    /** The site-independent disclosure interpreter (DISCLOSURE_RUNTIME). */
    public const DISCLOSURE_RUNTIME_SHA256 = '086fc8248547e7c1109e0f6a28e691cea966f7057b3e36eaa8ccad177d2cf737';
    /** Disclosure interpreter with trigger-subtree class-token replay. */
    public const DISCLOSURE_RUNTIME_TRIGGER_SHA256 = '5dd2db81c39f8f39c3756df8f8588fec6fe84e4a2ea2186fdf81b019f1aa2d6e';
    /** The gallery helper (GALLERY_RUNTIME) that may coexist with a replaced disclosure interpreter. */
    public const GALLERY_RUNTIME_SHA256 = '456af76323601e51d851d3a4d6fe4ff6e3989c9969562f425fd72103c5c57c6b';
    /** The choice-group runtime (CHOICE_GROUP_RUNTIME) with an empty config list (`var configs=[];`). */
    public const CHOICE_RUNTIME_SHA256 = '82806634d813434b72ca5cbc9532c88f26aa4bd3cec880c2e6c12580dd6849eb';

    /** Capture runtime marker => sha256 of its published, trimmed body. */
    public const RECOGNIZED_RUNTIMES = array(
        self::DISCLOSURE_RUNTIME => self::DISCLOSURE_RUNTIME_SHA256,
        self::GALLERY_RUNTIME => self::GALLERY_RUNTIME_SHA256,
    );

    /** @return list<string> Capture-only attributes consumed by the button action reader. */
    public static function buttonActionAttributes(): array
    {
        return array( self::ACTION, self::ACTION_MEDIA, self::MEDIA_KEY, self::MEDIA_COVER );
    }

    /** Exact runtime identity, also available after script extraction loses the marker. */
    public static function isRecognizedRuntime(string $content, ?string $marker = null): bool
    {
        $digest = hash('sha256', trim($content));
        if ((null === $marker || self::DISCLOSURE_RUNTIME === $marker) && self::DISCLOSURE_RUNTIME_TRIGGER_SHA256 === $digest) return true;
        return null === $marker ? in_array($digest, self::RECOGNIZED_RUNTIMES, true)
            : $digest === (self::RECOGNIZED_RUNTIMES[$marker] ?? null);
    }

    /** Capture-owned overlay script: excluded from author runtime evidence. */
    public const DEVICE_BODY = 'data-blocks-engine-capture-device-body';
    /** Per-device inline styles retained on native block roots for overlay replay. */
    public const DEVICE_INLINE = 'data-blocks-engine-capture-device-inline';
    /** Per-device class tokens retained on native block roots for overlay replay. */
    public const DEVICE_CLASS = 'data-blocks-engine-capture-device-class';

    /** On `<picture>`: the capture wrote its sources, each the files one device showed the image from. */
    public const DEVICE_SOURCES = 'data-blocks-engine-capture-device-sources';

    /** Marker on the capture's device-selection bootstrap `<script>` in `<head>`; without it, default-device stylesheets are activated. */
    public const DEVICE_SELECTION = 'data-blocks-engine-capture-device-selection';

    /** On `<style>` in `<head>`: the rules of the dialogs the capture opened on this page. */
    public const DIALOG_CSS = 'data-blocks-engine-capture-dialog-css';

    // Published for downstream importers; Blocks Engine does not read these.

    /** On `<html>`: set at runtime when no captured document applies to the device. */
    public const DOCUMENT_UNAVAILABLE = 'data-blocks-engine-capture-document-unavailable';
    /** On `<style>`/`<link>`: the device profile the stylesheet belongs to. */
    public const DEVICE_STYLE = 'data-blocks-engine-capture-device-style';
    /** Member-login provider on a link that leads to a member login. */
    public const MEMBER_LOGIN = 'data-blocks-engine-capture-member-login';
    /** Class prefix marking a member-login link: `<prefix><provider>`. */
    public const MEMBER_LOGIN_CLASS_PREFIX = 'data-blocks-engine-capture-member-login-';

    /** Space-separated class tokens a script added after load; ignored for chrome identity. */
    public const RUNTIME_STATE_CLASSES = 'data-blocks-engine-capture-runtime-state-classes';
    /** Marks a scripted interaction host; space-separated source attribute names to carry when it folds (or empty). */
    public const INTERACTION_HOST = 'data-blocks-engine-capture-interaction-host';
    /** On an `<img>`: the absolute or capture-relative original media URL behind a resized rendition. */
    public const ORIGINAL_SRC = 'data-blocks-engine-capture-original-src';

    /** Published constants that Blocks Engine does not yet read or that only downstream importers read. */
    public const PUBLISHED_FOR_DOWNSTREAM = array(
        'COMPONENT_DISCLOSURE_RUNTIME',
        'DOCUMENT_UNAVAILABLE',
        'MEMBER_LOGIN',
        'MEMBER_LOGIN_CLASS_PREFIX',
    );
}
