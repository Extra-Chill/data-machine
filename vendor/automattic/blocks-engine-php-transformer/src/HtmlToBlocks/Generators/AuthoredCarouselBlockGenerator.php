<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\GeneratedBlockRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ResponsivePropertyFamily;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CarouselLoopCopies;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\GallerySequence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Closure;
use DOMElement;
use DOMText;
use LogicException;
use SplObjectStorage;

/** Builds an editable companion block for bounded authored carousels. */
final class AuthoredCarouselBlockGenerator
{
    /** @var SplObjectStorage<DOMElement, array<string, mixed>> Compilation-local predicates; retained wrappers keep native identity stable. */
    private SplObjectStorage $recognitions;

    public const LOCAL_NAME = 'authored-carousel';
    /** Marks a rebuilt control whose artwork is author-painted generated content. */
    private const SOURCE_PAINTED_CONTROL_CLASS = 'blocks-engine-authored-carousel__control--source-painted';
    /** Marks a rebuilt slideshow control that keeps the place its source rules give it over the slides. */
    private const SOURCE_PLACED_CONTROL_CLASS = 'blocks-engine-authored-carousel__control--source-placed';
    /** Marks a track carousel whose source slides float, so the engine owns the track row. */
    private const FLOATED_SLIDES_CLASS = 'blocks-engine-authored-carousel--floated-slides';
    private const CONTENT_HEIGHT_SLIDES_CLASS = 'blocks-engine-authored-carousel--content-height-slides';
    /**
     * Below a recorded breakpoint the rail is hidden and the stage spans the
     * carousel. The root attribute scopes each rule to opted-in instances.
     * Keys are selector suffixes after the root; values are declarations.
     */
    private const THUMBNAIL_VISIBILITY_RULES = array(
        '' => 'grid-template-columns:minmax(0,1fr)!important;grid-template-rows:auto!important;gap:0!important;--blocks-engine-carousel-stage-width:100%!important;--blocks-engine-carousel-height:auto!important;--blocks-engine-carousel-stage-min-height:0!important',
        '>.blocks-engine-authored-carousel__thumbnails' => 'display:none!important',
        '>.blocks-engine-authored-carousel__source-stage' => 'grid-column:1/-1!important;grid-row:1!important;width:100%;max-width:none',
        ' .blocks-engine-authored-carousel__previous' => 'left:1rem',
        ' .blocks-engine-authored-carousel__next' => 'right:1rem',
    );
    /**
     * The slideshow controls host overlays the slides. It carries the root's
     * classes only to scope source control selectors, so it resets the box
     * paint those classes give the root. PHP renders this style and the
     * registered save function rebuilds it: both read this one list, so the
     * block Gutenberg parses from the import validates against its own save.
     */
    private const SLIDESHOW_CONTROLS_STYLE = array(
        'position' => 'absolute', 'inset' => '0', 'z-index' => '4', 'pointer-events' => 'none', 'box-sizing' => 'border-box',
        'width' => 'auto', 'height' => 'auto', 'min-height' => '0', 'max-height' => 'none', 'margin' => '0', 'padding' => '0',
        'border' => '0', 'background' => 'none', 'box-shadow' => 'none',
    );
    /**
     * The editor lists a slideshow's slides one after another. Source CSS
     * stacks them in one absolutely positioned stage; in the editor no stage
     * clips them, so the stacked slides would cover each other and the blocks
     * around the carousel, and nothing under them could be selected. Each
     * slide keeps the captured stage height and contains its own positioned
     * content.
     *
     * The editor host is wrapped in a scope that carries the root's source
     * presentation classes, so source descendant selectors (a slideshow's
     * caption colour under its gallery class) style the slides as the saved
     * root does. The scope generates no box: those classes' root paint and
     * geometry belong to the frontend root, not the editor list.
     */
    private const SLIDESHOW_EDITOR_STYLE = '.blocks-engine-authored-carousel-editor__source-scope{display:contents!important}'
        . '.blocks-engine-authored-carousel-editor--slideshow{position:relative;isolation:isolate}'
        . '.blocks-engine-authored-carousel-editor--slideshow>.block-editor-inner-blocks>.block-editor-block-list__layout>.wp-block{position:relative!important;inset:auto!important;z-index:auto!important;transform:none!important;opacity:1!important;visibility:visible!important;height:var(--blocks-engine-carousel-height,auto)!important;overflow:hidden;contain:paint}';
    /** A slider script appends its state classes after the root's authored ones, so the bound leaves room for both. */
    private const MAX_SOURCE_ROOT_CLASSES = 32;
    private const ROOT_GEOMETRY_PROPERTIES = array('margin', 'margin-bottom', 'margin-top', 'margin-inline', 'margin-left', 'margin-right', 'position');
    private const SLIDE_INDEX_ATTRIBUTES = array('data-slide', 'data-slide-index', 'data-carousel-index', 'data-slideshow-item', 'data-uk-slideshow-item');
    private const GEOMETRY_VALUE_PATTERN = '^[0-9a-zA-Z.%()+*/,_ -]+(?:\\s*!important)?$';

    /**
     * @param Closure(DOMElement, ?DOMElement=): ?array<string, mixed> $convertImage
     */
    public function __construct(
        private readonly SourceElementClassifier $sourceElementClassifier = new SourceElementClassifier(),
        private readonly ?StyleResolver $styleResolver = null,
        private readonly ?SourceBlockCreator $createBlock = null,
        private readonly ?BlockFactory $blockFactory = null,
        private readonly ?Runtime $runtime = null,
        private readonly ?HtmlTransformerSession $session = null,
        private readonly ?Closure $convertImage = null,
        private readonly ?PatternTreeConverter $tree = null
    ) {
        $this->recognitions = new SplObjectStorage();
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace, bool $capturedFrames = false): array
    {
        $blockName = $namespace . '/' . self::LOCAL_NAME;
        $attributes = array(
            'ariaLabel' => array('type' => 'string', 'default' => 'Carousel'),
            'controlPresentation' => array('type' => 'object', 'default' => array()),
            'previousControlPresentation' => array('type' => 'object', 'default' => array()),
            'nextControlPresentation' => array('type' => 'object', 'default' => array()),
            'previousControlOrientation' => array('type' => 'object', 'default' => array()),
            'nextControlOrientation' => array('type' => 'object', 'default' => array()),
            'sourcePresentationClasses' => array('type' => 'string', 'default' => ''),
            'sourceControlClasses' => array('type' => 'string', 'default' => ''),
            'sourceControlAttributes' => array('type' => 'object', 'default' => array()),
            'sourceControlTopology' => array('type' => 'string', 'default' => ''),
            'sourceIdentityAttributes' => array('type' => 'object', 'default' => array()),
            'srcSwapMarkup' => array('type' => 'string', 'default' => ''),
            'sourceCustomProperties' => array('type' => 'object', 'default' => array()),
            'previousControlClasses' => array('type' => 'string', 'default' => ''),
            'nextControlClasses' => array('type' => 'string', 'default' => ''),
            'previousControlVisual' => array('type' => 'string', 'default' => ''),
            'nextControlVisual' => array('type' => 'string', 'default' => ''),
            'itemsPerView' => array('type' => 'number', 'default' => 4),
            'wrap' => array('type' => 'boolean', 'default' => true),
            'presentation' => array('type' => 'string', 'default' => 'track'),
            'slideCount' => array('type' => 'number', 'default' => 0),
            'initialSlide' => array('type' => 'number', 'default' => 0),
            'showArrows' => array('type' => 'boolean', 'default' => true),
            'keyboard' => array('type' => 'boolean', 'default' => true),
            'swipe' => array('type' => 'boolean', 'default' => false),
            'capturedViews' => array('type' => 'array', 'default' => array()),
            'viewportHeight' => array('type' => 'number', 'default' => 0),
            'stageFillsRoot' => array('type' => 'boolean', 'default' => false),
            'stageMinHeight' => array('type' => 'string', 'default' => ''),
            'sourceControlArtwork' => array('type' => 'boolean', 'default' => false),
            'stageWrappers' => array('type' => 'array', 'default' => array()),
            'stageTrackClassName' => array('type' => 'string', 'default' => ''),
            'sourceRootGeometry' => array('type' => 'object', 'default' => array()),
            'transitionDuration' => array('type' => 'number', 'default' => 300),
            'autoplayInterval' => array('type' => 'number', 'default' => 0),
            'showDots' => array('type' => 'boolean', 'default' => false),
            'sourceDotsMarkup' => array('type' => 'string', 'default' => ''),
            'showStatus' => array('type' => 'boolean', 'default' => false),
            'statusFormat' => array('type' => 'string', 'default' => ''),
            'fullBleed' => array('type' => 'boolean', 'default' => false),
            'thumbnails' => array('type' => 'array', 'default' => array()),
            'thumbnailPosition' => array('type' => 'string', 'default' => 'right'),
            'thumbnailsHiddenBelow' => array('type' => 'integer'),
            'thumbnailWidth' => array('type' => 'string', 'default' => ''),
            'thumbnailGap' => array('type' => 'string', 'default' => ''),
            'stageGap' => array('type' => 'string', 'default' => ''),
            'stageAspectRatio' => array('type' => 'string', 'default' => ''),
            'stageMaxWidth' => array('type' => 'number', 'default' => 0),
            'transitionStyle' => array('type' => 'string', 'default' => 'fade'),
            'showPlayControl' => array('type' => 'boolean', 'default' => false),
            'playControlPosition' => array('type' => 'string', 'default' => 'bottom-left'),
            'playControlInset' => array('type' => 'number', 'default' => 0),
        );
        $editor = EditorAsset::load('authored-carousel/index.js');
        // The Interactivity API is WordPress's own front-end runtime for blocks,
        // so the behavior is declared on the markup and the module carries only
        // the state the directives read.
        $view = <<<'JS'
import { store, getContext, getElement, withScope } from '@wordpress/interactivity';

// Query Loop transport wrappers do not generate boxes. Page the rendered
// cards, not the query, post-template or display:contents post wrappers.
const slidesOf = ( ref ) => {
    const container = ref.querySelector( 'src-swap' === getContext().presentation
        ? '.blocks-engine-authored-carousel__sequence'
        : '.blocks-engine-authored-carousel__track' );
    const boxes = ( parent ) => Array.from( parent.children ).flatMap( ( child ) => {
        const display = window.getComputedStyle( child ).display;
        return 'contents' === display ? boxes( child ) : 'none' === display ? [] : [ child ];
    } );
    return container ? boxes( container ) : [];
};

const rootOf = ( ref ) => ref.closest( '.blocks-engine-authored-carousel' ) || ref.closest( '[data-wp-interactive="blocks-engine/carousel"]' );

// A slideshow showing several frames per view hides its inactive frames with
// display:none, which slidesOf skips. Its frames are read once, before that
// rule applies, so paging never loses the frames it has just hidden.
const slideshowFrames = new WeakMap();
const framesOf = ( root ) => slideshowFrames.get( root ) ?? slidesOf( root );

const visibleCount = ( ref ) => {
    const viewport = ref.querySelector( '.blocks-engine-authored-carousel__viewport' );
    const slides = slidesOf( ref );
    if ( ! viewport || 0 === slides.length ) {
        return 1;
    }
    // The laid out width: a slide its source styles scale still takes its place.
    const width = slides[ 0 ].offsetWidth;
    return width > 0 ? Math.max( 1, Math.min( slides.length, Math.round( viewport.clientWidth / width ) ) ) : 1;
};

const maximumIndex = ( context ) => Math.max( 0, context.count - context.visible );

const DEFAULT_AUTOPLAY_INTERVAL = 5000;

// A running timer is per-element runtime, not serialisable block state.
const timers = new WeakMap();

const stopAutoplay = ( root ) => {
    const timer = timers.get( root );
    if ( timer ) {
        window.clearInterval( timer );
        timers.delete( root );
    }
};

const startAutoplay = ( root, context ) => {
    stopAutoplay( root );
    if ( context.count < 2 || window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
        return;
    }
    const interval = context.autoplayInterval > 0 ? context.autoplayInterval : DEFAULT_AUTOPLAY_INTERVAL;
    timers.set(
        root,
        window.setInterval(
            withScope( () => {
                if ( ! context.paused ) show( context.index + 1, false );
            } ),
            interval
        )
    );
};

// Stay inside the carousel: never fall back to a document scrolling element.
const revealThumbnail = ( control, root ) => {
    for ( let container = control.parentElement; container && container !== root; container = container.parentElement ) {
        const style = window.getComputedStyle( container );
        const horizontal = /^(auto|scroll|hidden)$/.test( style.overflowX ) && container.scrollWidth > container.clientWidth;
        const vertical = /^(auto|scroll|hidden)$/.test( style.overflowY ) && container.scrollHeight > container.clientHeight;
        if ( ! horizontal && ! vertical ) continue;
        const bounds = container.getBoundingClientRect();
        const thumbnail = control.getBoundingClientRect();
        const left = bounds.left + container.clientLeft;
        const top = bounds.top + container.clientTop;
        if ( horizontal ) {
            container.scrollLeft += thumbnail.left < left ? thumbnail.left - left : Math.max( 0, thumbnail.right - left - container.clientWidth );
        }
        if ( vertical ) {
            container.scrollTop += thumbnail.top < top ? thumbnail.top - top : Math.max( 0, thumbnail.bottom - top - container.clientHeight );
        }
        return;
    }
};

const syncDots = ( root, context ) => {
    root.querySelectorAll( '.blocks-engine-authored-carousel__dot' ).forEach( ( control ) => {
        const index = Number( control.dataset.carouselIndex );
        const active = index === context.index;
        const item = control.parentElement?.matches( '.blocks-engine-authored-carousel__dots > li' ) ? control.parentElement : control;
        item.hidden = index > maximumIndex( context );
        ( item === control ? [ item ] : [ item, control ] ).forEach( ( node ) => ( node.dataset.carouselActiveClasses || '' ).split( /\s+/ ).filter( Boolean ).forEach( ( name ) => node.classList.toggle( name, active ) ) );
        // __SYNC_PRESSED__
        control.classList.toggle( 'blocks-engine-authored-carousel__dot--active', active );
        control.setAttribute( 'aria-current', active ? 'true' : 'false' );
    } );
};

// Captured widths are steps: the widest capture not wider than the
// viewport applies, and the narrowest capture covers smaller viewports.
const capturedView = ( root ) => {
    const views = JSON.parse( root.dataset.carouselViews || '[]' );
    const ordered = views.filter( ( item ) => Number( item.width ) > 0 ).sort( ( a, b ) => Number( b.width ) - Number( a.width ) );
    return ordered.find( ( item ) => Number( item.width ) <= window.innerWidth ) ?? ordered[ ordered.length - 1 ];
};

const syncSlideshow = ( root, context, reveal = false ) => {
    if ( 'slideshow' !== context.presentation ) {
        return;
    }
    const view = capturedView( root );
    const visible = Math.max( 1, Number( view?.framesPerView ) || 1 );
    root.classList.toggle( 'blocks-engine-authored-carousel--multiple', visible > 1 );
    root.style.setProperty( '--blocks-engine-carousel-visible', String( visible ) );
    framesOf( root ).forEach( ( slide, index ) => {
        const active = index >= context.index && index < context.index + visible;
        slide.classList.toggle( 'blocks-engine-authored-carousel__slide--active', active );
        slide.setAttribute( 'aria-hidden', active ? 'false' : 'true' );
        slide.toggleAttribute( 'inert', ! active );
    } );
    [ 'dot', 'thumbnail' ].forEach( ( kind ) => {
        root.querySelectorAll( '.blocks-engine-authored-carousel__' + kind ).forEach( ( control, index ) => {
            const active = index === context.index;
            control.classList.toggle( 'blocks-engine-authored-carousel__' + kind + '--active', active );
            if ( active ) {
                control.setAttribute( 'aria-current', 'true' );
                if ( reveal && 'thumbnail' === kind && ! window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
                    revealThumbnail( control, root );
                }
            } else {
                control.removeAttribute( 'aria-current' );
            }
        } );
    } );
};

const syncSrcSwap = ( root, context ) => {
    const slides = slidesOf( root );
    const images = slides.map( ( slide ) => slide.querySelector( 'img' ) );
    if ( images.some( ( image ) => ! image ) ) return;
    root.querySelectorAll( '[__GALLERY_SLOT__]' ).forEach( ( slot ) => {
        const offset = Number( slot.getAttribute( '__GALLERY_SLOT__' ) );
        if ( ! Number.isInteger( offset ) ) return;
        const index = ( context.index + offset + images.length ) % images.length;
        slot.setAttribute( 'src', images[ index ].getAttribute( 'src' ) );
        slot.removeAttribute( 'srcset' );
    } );
};

// A source list that clipped its own slides still does so as the track, which
// leaves the viewport nothing to scroll. Page the box that holds the overflow.
const scrollerOf = ( viewport ) => {
    const track = viewport.querySelector( '.blocks-engine-authored-carousel__track' );
    return track && track.scrollWidth > track.clientWidth && 'visible' !== window.getComputedStyle( track ).overflowX ? track : viewport;
};

// A source slider marks slides by their place in its window (the current one,
// the centred one) with classes its styles build on. They were saved for the
// resting window and move along with it. A capture names the ones that differ
// between its widths; their styles say at which widths each is in effect.
const slideStates = new WeakMap();
const STATE_CLASS = /(?:^|[-_])(?:active|current|selected|center|centered)$/;

const readSlideStates = ( root, context ) => {
    const slides = slidesOf( root );
    const captured = new Set( JSON.parse( root.dataset.carouselViews || '[]' ).flatMap( ( view ) => view.states ?? [] ) );
    const names = new Set( slides.flatMap( ( slide ) => [ ...slide.classList ].filter( ( name ) => captured.has( name ) || STATE_CLASS.test( name ) ) ) );
    const states = [ ...names ].map( ( name ) => [ name, slides.map( ( slide ) => slide.classList.contains( name ) ) ] );
    slideStates.set( root, { initial: context.index, states: states.filter( ( [ , marks ] ) => marks.includes( false ) ) } );
};

const syncSlideStates = ( root, context ) => {
    const { initial, states } = slideStates.get( root ) ?? { states: [] };
    const moved = context.index - ( capturedView( root ) ? restingIndex( root, context ) : initial );
    slidesOf( root ).forEach( ( slide, index, { length } ) => {
        states.forEach( ( [ name, marks ] ) => slide.classList.toggle( name, marks[ ( index - moved + length ) % length ] ) );
    } );
};

const show = ( requested, reveal = true ) => {
    const context = getContext();
    const { ref } = getElement();
    const root = rootOf( ref );
    if ( ! root ) {
        return;
    }
    const maximum = maximumIndex( context );
    const previousIndex = context.index;
    context.index = context.wrap
        ? ( requested < 0 ? maximum : requested > maximum ? 0 : requested )
        : Math.max( 0, Math.min( maximum, requested ) );
    root.dataset.direction = context.index < previousIndex ? 'backward' : 'forward';
    if ( 'src-swap' === context.presentation ) {
        syncSrcSwap( root, context );
        return;
    }
    syncDots( root, context );
    syncSlideshow( root, context, reveal );
    if ( 'slideshow' === context.presentation ) {
        return;
    }
    syncSlideStates( root, context );
    const viewport = root.querySelector( '.blocks-engine-authored-carousel__viewport' );
    const slide = slidesOf( root )[ context.index ];
    if ( viewport && slide ) {
        scrollerOf( viewport ).scrollTo( {
            left: slide.offsetLeft,
            behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth',
        } );
    }
};

// The slide a captured track opens on at this width.
const restingIndex = ( root, context ) => 'track' === context.presentation
    ? Math.min( Number( capturedView( root )?.start ) || 0, maximumIndex( context ) )
    : 0;

const restTrack = ( root, context ) => {
    context.index = restingIndex( root, context );
    const viewport = root.querySelector( '.blocks-engine-authored-carousel__viewport' );
    const slides = slidesOf( root );
    const slide = slides[ context.index ];
    if ( ! viewport || ! slide ) return;
    // The static page shifts its slides to the opening one; scrolling replaces that.
    slides.forEach( ( item ) => item.style.setProperty( 'translate', 'none', 'important' ) );
    scrollerOf( viewport ).scrollTo( { left: slide.offsetLeft, behavior: 'instant' } );
};

store( 'blocks-engine/carousel', {
    state: {
        get atStart() {
            const context = getContext();
            return 0 === maximumIndex( context ) || ( ! context.wrap && 0 === context.index );
        },
        get atEnd() {
            const context = getContext();
            const maximum = maximumIndex( context );
            return 0 === maximum || ( ! context.wrap && context.index === maximum );
        },
        get statusText() {
            const context = getContext();
            return context.statusFormat
                ? context.statusFormat.replace( '{index}', context.index + 1 ).replace( '{count}', context.count )
                : 'Slide ' + ( context.index + 1 ) + ' of ' + context.count;
        },
        get playing() {
            return true === getContext().playing;
        },
        get playbackLabel() {
            return getContext().playing ? 'Pause' : 'Play';
        },
    },
    callbacks: {
        init() {
            const context = getContext();
            const { ref } = getElement();
            if ( 'slideshow' === context.presentation ) slideshowFrames.set( ref, slidesOf( ref ) );
            context.count = slidesOf( ref ).length;
            context.visible = 'slideshow' === context.presentation || 'src-swap' === context.presentation ? 1 : visibleCount( ref );
            context.index = Math.min( context.index, maximumIndex( context ) );
            const root = rootOf( ref ) ?? ref;
            const captured = 'track' === context.presentation && undefined !== capturedView( root );
            if ( captured ) restTrack( root, context );
            let resting = context.index;
            if ( 'track' === context.presentation ) readSlideStates( root, context );
            syncSlideshow( ref, context );
            syncDots( ref, context );
            if ( 'src-swap' === context.presentation ) syncSrcSwap( root, context );
            let start = null;
            const touchStart = ( event ) => { start = event.touches[ 0 ] ? [ event.touches[ 0 ].clientX, event.touches[ 0 ].clientY ] : null; };
            const touchEnd = withScope( ( event ) => {
                const end = event.changedTouches[ 0 ];
                if ( ! start || ! end ) return;
                const dx = end.clientX - start[ 0 ], dy = end.clientY - start[ 1 ];
                start = null;
                if ( Math.abs( dx ) > 40 && Math.abs( dx ) > Math.abs( dy ) ) show( context.index + ( dx < 0 ? 1 : -1 ) );
            } );
            if ( root.dataset.carouselSwipe === 'true' ) {
                root.addEventListener( 'touchstart', touchStart, { passive: true } );
                root.addEventListener( 'touchend', touchEnd );
            }
            const select = withScope( ( event ) => {
                const index = event.detail?.index;
                if ( Number.isInteger( index ) && index >= 0 && index < context.count ) show( index );
            } );
            const resize = withScope( () => {
                if ( 'track' === context.presentation ) context.visible = visibleCount( root );
                // A track nobody has moved keeps to the slide its width opens on.
                if ( captured && context.index === resting ) {
                    restTrack( root, context );
                    resting = context.index;
                }
                context.index = Math.min( context.index, maximumIndex( context ) );
                if ( 'track' === context.presentation ) syncSlideStates( root, context );
                syncSlideshow( root, context );
                syncDots( root, context );
            } );
            window.addEventListener( 'resize', resize );
            root.addEventListener( 'blocks-engine-carousel-select', select );
            if ( context.playing ) startAutoplay( root, context );
            return () => { window.removeEventListener( 'resize', resize ); root.removeEventListener( 'touchstart', touchStart ); root.removeEventListener( 'touchend', touchEnd ); root.removeEventListener( 'blocks-engine-carousel-select', select ); stopAutoplay( root ); };
        },
    },
    actions: {
        previous() {
            show( getContext().index - 1 );
        },
        next() {
            show( getContext().index + 1 );
        },
        goTo( event ) {
            show( Number( event.currentTarget.dataset.carouselIndex ) || 0 );
        },
        toggleAutoplay() {
            const context = getContext();
            const root = rootOf( getElement().ref );
            if ( ! root ) return;
            context.playing = ! context.playing;
            context.paused = false;
            if ( context.playing ) startAutoplay( root, context );
            else stopAutoplay( root );
        },
        pause() {
            getContext().paused = true;
        },
        resume() {
            getContext().paused = false;
        },
        keydown( event ) {
            if ( rootOf( getElement().ref )?.dataset.carouselKeyboard === 'false' ) return;
            if ( 'ArrowLeft' !== event.key && 'ArrowRight' !== event.key ) {
                return;
            }
            event.preventDefault();
            show( getContext().index + ( 'ArrowLeft' === event.key ? -1 : 1 ) );
        },
    },
} );
JS;
        // The carousel replaces a source component that owned a positioned
        // box, so the root keeps one in every presentation. Without it the
        // rebuilt rail paints as non-positioned in-flow content and any
        // absolutely positioned background layer the source container puts
        // before it covers the slides completely.
        // Contain absolute source tracks inside the viewport so their grid-area
        // cannot resolve against the carousel's outer control grid. Carry the
        // sized stage through the inserted boxes for percentage-height tracks.
        $style = '.blocks-engine-authored-carousel{--blocks-engine-carousel-gap:1rem;position:relative;display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:var(--blocks-engine-carousel-gap);align-items:center;max-width:100%;min-width:0}.blocks-engine-authored-carousel__viewport{position:relative;min-width:0;overflow:hidden;scroll-behavior:smooth}.blocks-engine-authored-carousel__track{display:grid;grid-auto-flow:column;grid-auto-columns:calc((100% - 3*var(--blocks-engine-carousel-gap))/4);gap:var(--blocks-engine-carousel-gap)}.blocks-engine-authored-carousel--items-1 .blocks-engine-authored-carousel__track{grid-auto-columns:100%}.blocks-engine-authored-carousel--items-2 .blocks-engine-authored-carousel__track{grid-auto-columns:calc((100% - var(--blocks-engine-carousel-gap))/2)}.blocks-engine-authored-carousel--items-3 .blocks-engine-authored-carousel__track{grid-auto-columns:calc((100% - 2*var(--blocks-engine-carousel-gap))/3)}.blocks-engine-authored-carousel--items-5 .blocks-engine-authored-carousel__track{grid-auto-columns:calc((100% - 4*var(--blocks-engine-carousel-gap))/5)}.blocks-engine-authored-carousel--items-6 .blocks-engine-authored-carousel__track{grid-auto-columns:calc((100% - 5*var(--blocks-engine-carousel-gap))/6)}.blocks-engine-authored-carousel__track>*{box-sizing:border-box;min-width:0;margin:0}.blocks-engine-authored-carousel__track>.wp-block-image img{display:block;width:100%;aspect-ratio:3/4;object-fit:cover;border-radius:inherit}.blocks-engine-authored-carousel__previous,.blocks-engine-authored-carousel__next{cursor:pointer}.blocks-engine-authored-carousel__previous:disabled,.blocks-engine-authored-carousel__next:disabled{cursor:default;opacity:.45}.blocks-engine-authored-carousel__status{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}.blocks-engine-authored-carousel--src-swap .blocks-engine-authored-carousel__sequence{position:absolute!important;width:1px!important;height:1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;clip-path:inset(50%)!important}@media(max-width:900px){.blocks-engine-authored-carousel .blocks-engine-authored-carousel__track{grid-auto-columns:calc((100% - var(--blocks-engine-carousel-gap))/2)}}@media(max-width:600px){.blocks-engine-authored-carousel .blocks-engine-authored-carousel__track{grid-auto-columns:100%}}@media(prefers-reduced-motion:reduce){.blocks-engine-authored-carousel__viewport{scroll-behavior:auto}}';
        // Only positioned percentage-height tracks need a definite containing
        // block through the inserted wrappers. Min-height slideshows must keep
        // auto-height wrappers so their controls do not inflate normal flow.
        $style .= '.blocks-engine-authored-carousel--positioned-stage>.blocks-engine-authored-carousel__source-stage{height:100%;flex-shrink:0}.blocks-engine-authored-carousel--positioned-stage .blocks-engine-authored-carousel__viewport{height:100%}';
        // The in-flow active slide inherits the track's computed height, so it
        // fills a track sized by any rule (inline, stylesheet px, vh or vw)
        // and stays auto when the track is content-sized. A percentage would
        // resolve against an ancestor in quirks mode when the track is auto.
        // The slides' own z-index stays inside the stage, below the controls.
        $style .= '.blocks-engine-authored-carousel--full-bleed{width:100vw;max-width:none;margin-left:calc(50% - 50vw);margin-right:calc(50% - 50vw)}.blocks-engine-authored-carousel--slideshow{display:block;gap:0}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__viewport,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track{width:100%;height:var(--blocks-engine-carousel-height,auto)}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__viewport{isolation:isolate}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track{position:relative;display:block!important}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>*{position:absolute!important;inset:0!important;width:100%;opacity:0;visibility:hidden;transition:opacity var(--blocks-engine-carousel-transition,300ms) ease,visibility var(--blocks-engine-carousel-transition,300ms) ease}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>:first-child,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>.blocks-engine-authored-carousel__slide--active{position:relative!important;inset:auto!important;height:inherit!important;opacity:1;visibility:visible;z-index:1}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track:has(>.blocks-engine-authored-carousel__slide--active)>:first-child:not(.blocks-engine-authored-carousel__slide--active){position:absolute!important;inset:0!important;height:auto!important;opacity:0;visibility:hidden;z-index:0}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>.wp-block-image img{width:100%;height:100%;aspect-ratio:auto;object-fit:cover}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__previous:not(:where(.blocks-engine-authored-carousel__control--source-painted,.blocks-engine-authored-carousel__control--source-placed)),.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted,.blocks-engine-authored-carousel__control--source-placed)){position:absolute;top:50%;z-index:3;width:3rem;height:3rem}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__previous:not(:where(.blocks-engine-authored-carousel__control--source-painted)),.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted)){padding:0;border:0;border-radius:50%;background:rgba(0,0,0,.32);color:#fff;font-size:0}:where(.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__previous:not(.blocks-engine-authored-carousel__control--source-painted):not(.blocks-engine-authored-carousel__control--source-placed),.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__next:not(.blocks-engine-authored-carousel__control--source-painted):not(.blocks-engine-authored-carousel__control--source-placed)){transform:translateY(-50%)}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__previous:not(:where(.blocks-engine-authored-carousel__control--source-painted,.blocks-engine-authored-carousel__control--source-placed)){left:1rem}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted,.blocks-engine-authored-carousel__control--source-placed)){right:1rem}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__previous:not(:where(.blocks-engine-authored-carousel__control--source-painted))::before,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted))::before{display:block;font-size:2rem;line-height:1;content:"\\2039"}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted))::before{content:"\\203a"}.blocks-engine-authored-carousel__dots{position:absolute;right:0;bottom:1.25rem;left:0;z-index:3;display:flex;justify-content:center;gap:.65rem}.blocks-engine-authored-carousel__dot{width:.75rem;height:.75rem;padding:0;border:1px solid currentColor;border-radius:50%;background:transparent;color:#fff;cursor:pointer}.blocks-engine-authored-carousel__dot--active{background:currentColor}@media(prefers-reduced-motion:reduce){.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>*{transition:none}}';
        // A positioned slideshow stage fills its root: the viewport and track
        // take the root height (a pixel viewport height still wins inline) and
        // every slide fills the track, as the source percentage chain did.
        $style .= '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--positioned-stage{--blocks-engine-carousel-height:100%}.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--positioned-stage .blocks-engine-authored-carousel__track>*{height:100%!important}';
        $style .= '.blocks-engine-authored-carousel__dots--source{position:static;inset:auto;gap:0;grid-column:1/-1}:where(.blocks-engine-authored-carousel__dots--source) .blocks-engine-authored-carousel__dot{width:revert;height:revert;border:revert;border-radius:revert;background:revert;color:inherit}';
        // A captured orientation is carried by the separate translate and scale
        // properties, as core/icon does, so the source's own transform cannot
        // combine with it. Inline rotation uses the rotate property.
        $style .= '.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__control--oriented{translate:0 -50%;transform:none!important}.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__control--oriented.is-flip-horizontal{scale:-1 1}.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__control--oriented.is-flip-vertical{scale:1 -1}.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--source-control-topology) .blocks-engine-authored-carousel__control--oriented.is-flip-horizontal.is-flip-vertical{scale:-1 -1}';
        $style .= '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__viewport,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__previous,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__next,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__dot{pointer-events:auto}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>*{visibility:hidden!important}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>:first-child,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>.blocks-engine-authored-carousel__slide--active{visibility:visible!important}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track:has(>.blocks-engine-authored-carousel__slide--active)>:first-child:not(.blocks-engine-authored-carousel__slide--active){visibility:hidden!important}';

        // A slide is positioned, hidden and sized as a box. An image that was
        // inline in its source slide gets a box-less synthetic figure, which
        // would leave every hidden slide stacked in the flow below the active one.
        $style .= ':root .blocks-engine-authored-carousel__track>.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS
            . ',:root .blocks-engine-authored-carousel__track>.' . SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS . '{display:block}';
        $style .= '.blocks-engine-authored-carousel__source-stage{width:100%;min-width:0}.blocks-engine-authored-carousel--slideshow{margin-block-start:0;margin-block-end:0}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__viewport,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track{min-height:var(--blocks-engine-carousel-stage-min-height,0)}.blocks-engine-authored-carousel__track>.wp-block-group{min-height:var(--blocks-engine-carousel-stage-min-height,auto);margin-block-start:0;margin-block-end:0}';
        // Overlay controls do not occupy the outer grid's auto tracks. If
        // source CSS restores display:grid, the stage must occupy its content
        // columns rather than auto-placing into an empty control track, and its
        // full row, as a percentage-height frame did in the source.
        // Thumbnail layouts below instead own their stage/pager tracks.
        $style .= '.blocks-engine-authored-carousel--slideshow:not(.blocks-engine-authored-carousel--thumbnails)>.blocks-engine-authored-carousel__source-stage{grid-column:1/-1;align-self:stretch}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--source-control-topology>.blocks-engine-authored-carousel__controls{display:block!important}';
        // Controls the source positions over the track take no grid column,
        // so the stage spans the root as the source track did instead of
        // shrinking into the first auto column and clipping its slides there.
        // A control rebuilt from a non-button element paints as that element:
        // zero specificity lets every author rule still win over the reset.
        $style .= '.blocks-engine-authored-carousel--overlay-controls>.blocks-engine-authored-carousel__source-stage{grid-column:1/-1}'
            . ':where(.blocks-engine-authored-carousel__control--source-box){display:grid;align-content:start;padding:0;border:0;background:none;color:inherit;font:inherit;text-align:inherit}';
        $style .= '.blocks-engine-authored-carousel--source-control-artwork .blocks-engine-authored-carousel__previous:not(:where(.blocks-engine-authored-carousel__control--source-painted))::before,.blocks-engine-authored-carousel--source-control-artwork .blocks-engine-authored-carousel__next:not(:where(.blocks-engine-authored-carousel__control--source-painted))::before{content:none}';
        // Floated slides line up only inside a track wide enough to hold them,
        // a width the source runtime set inline and the rebuilt track does not
        // carry. A source track rule (`display:block` on its class) must not
        // replace the engine row with a block that wraps the floats into rows.
        // The grid needs no float clearing: the source's generated clearfix
        // boxes would otherwise take grid slots ahead of the first slide.
        // The grid owns the sizes the runtime measured: the track fills its
        // window and each slide fills its column, so the window shows the
        // slides per view the source showed. A runtime width a capture froze
        // into an id-weighted or important rule (the whole track, or one
        // slide's measured box) would otherwise leave one wide column in the
        // window or slides overflowing their columns, so the reset carries id
        // weight through a reserved engine id no element has.
        $style .= '.' . self::FLOATED_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track{display:grid}'
            . '.' . self::FLOATED_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track::before,.' . self::FLOATED_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track::after{content:none}'
            . '.' . self::FLOATED_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track:not(#blocks-engine-authored-carousel-track),.' . self::FLOATED_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track>:not(#blocks-engine-authored-carousel-slide){width:auto!important}';
        // Floated slides are each as tall as their content. A grid would stretch
        // them to the tallest one, directly or through a percentage height that
        // has no basis in the source, which moves whatever is centred in or
        // scaled about a shorter slide.
        $style .= '.' . self::CONTENT_HEIGHT_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track{align-items:start}'
            . '.' . self::CONTENT_HEIGHT_SLIDES_CLASS . ' .blocks-engine-authored-carousel__viewport>.blocks-engine-authored-carousel__track>:not(#blocks-engine-authored-carousel-slide){height:auto!important}';
        $style .= '.blocks-engine-authored-carousel--multiple .blocks-engine-authored-carousel__track{display:flex!important}.blocks-engine-authored-carousel--multiple .blocks-engine-authored-carousel__track>*{display:none!important}.blocks-engine-authored-carousel--multiple .blocks-engine-authored-carousel__track>.blocks-engine-authored-carousel__slide--active{display:block!important;position:relative!important;flex:0 0 calc(100% / var(--blocks-engine-carousel-visible));width:calc(100% / var(--blocks-engine-carousel-visible))}';
        $style .= '[data-carousel-arrows="false"]>.blocks-engine-authored-carousel__controls{display:none!important}';
        $style .= '.blocks-engine-authored-carousel--show-status>.blocks-engine-authored-carousel__status{position:static;width:auto;height:auto;margin:0;clip:auto;overflow:visible;white-space:normal}';
        $style .= '.blocks-engine-authored-carousel--source-control-topology .blocks-engine-authored-carousel__previous,.blocks-engine-authored-carousel--source-control-topology .blocks-engine-authored-carousel__next{position:static;inset:auto;width:auto;height:auto;padding:0;border:0;border-radius:0;background:transparent;color:inherit;transform:none}';
        $style .= '.blocks-engine-authored-carousel__controls{display:contents}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__controls{display:block;position:absolute!important;inset:0!important;z-index:4;pointer-events:none;box-sizing:border-box;width:auto;height:auto;margin:0!important;padding:0!important}.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__controls [data-carousel-previous],.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__controls [data-carousel-next]{pointer-events:auto}.blocks-engine-authored-carousel__control-group{display:flex;align-items:center;justify-content:center;gap:.5rem}';

        // A slideshow transition is a source characteristic, not a house style,
        // so the shape is a parameter and each variant is expressed here rather
        // than baked into the stacking rules above.
        // A fading slideshow stacks every slide in one box. Offsets a source
        // runtime left on its slides to stack them (translated back by their own
        // index) would move a slide out of that box once it becomes active. Those
        // offsets can arrive as id-weighted captured state, so the reset carries
        // id weight through a reserved engine id no slide has.
        // A slide that only paints a scaled background photo gets its height
        // from the source box, never from the photo. The active slide stays in
        // flow to size the stage, so the photo's percentage height has no
        // definite basis there; it fills the positioned slide instead.
        $style .= '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>*>:is(.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'cover,.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'contain):only-child{position:absolute;inset:0;width:auto;height:auto}';
        // A slide is stacked and faded as a box, which an image that stood
        // without a figure in the source (`display:contents`) would not be.
        $style .= '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track>.wp-block-image{display:block}';
        $style .= '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--transition-fade .blocks-engine-authored-carousel__track>:not(#blocks-engine-authored-carousel-slide){transform:none!important;translate:none!important}';
        $style .= '.blocks-engine-authored-carousel--transition-slide .blocks-engine-authored-carousel__track>*{transition:opacity var(--blocks-engine-carousel-transition,300ms) ease,visibility var(--blocks-engine-carousel-transition,300ms) ease,transform var(--blocks-engine-carousel-transition,300ms) ease}'
            . '.blocks-engine-authored-carousel--transition-slide .blocks-engine-authored-carousel__track>:not(.blocks-engine-authored-carousel__slide--active){transform:translateX(100%)}'
            . '.blocks-engine-authored-carousel--transition-slide[data-direction="backward"] .blocks-engine-authored-carousel__track>:not(.blocks-engine-authored-carousel__slide--active){transform:translateX(-100%)}'
            . '.blocks-engine-authored-carousel--transition-slide .blocks-engine-authored-carousel__track>.blocks-engine-authored-carousel__slide--active{transform:translateX(0)}'
            . '.blocks-engine-authored-carousel__playback{position:absolute;z-index:3;padding:.35rem .75rem;border:0;background:rgba(0,0,0,.32);color:#fff;font:inherit;cursor:pointer}'
            . '.blocks-engine-authored-carousel__playback--top-left{top:var(--blocks-engine-carousel-control-inset,0);left:var(--blocks-engine-carousel-control-inset,0)}'
            . '.blocks-engine-authored-carousel__playback--top-right{top:var(--blocks-engine-carousel-control-inset,0);right:var(--blocks-engine-carousel-control-inset,0)}'
            . '.blocks-engine-authored-carousel__playback--bottom-left{bottom:var(--blocks-engine-carousel-control-inset,0);left:var(--blocks-engine-carousel-control-inset,0)}'
            . '.blocks-engine-authored-carousel__playback--bottom-right{bottom:var(--blocks-engine-carousel-control-inset,0);right:var(--blocks-engine-carousel-control-inset,0)}'
            . '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__playback{pointer-events:auto}'
            . '@media(prefers-reduced-motion:reduce){.blocks-engine-authored-carousel--transition-slide .blocks-engine-authored-carousel__track>*{transition:none}}';

        // The source sized its stage with a runtime script the artifact cannot
        // carry, but every slide declares a centered layer scaled to fit that
        // box. The recovered box keeps the stage one steady frame that every
        // slide is fitted and centred inside, whatever its orientation, and
        // stays responsive instead of pinning the source pixel height.
        $style .= '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--stage-aspect .blocks-engine-authored-carousel__viewport{height:auto;max-width:var(--blocks-engine-carousel-stage-width,none);margin-inline:auto}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--stage-aspect .blocks-engine-authored-carousel__track{height:auto;aspect-ratio:var(--blocks-engine-carousel-stage-aspect)}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--stage-aspect .blocks-engine-authored-carousel__track>*{position:absolute!important;inset:0!important;height:auto!important}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--stage-aspect .blocks-engine-authored-carousel__track>.wp-block-image{display:flex}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--stage-aspect .blocks-engine-authored-carousel__track>.wp-block-image img{width:100%;height:100%;aspect-ratio:auto;object-fit:contain;object-position:center}'
            // A rail beside a stage whose height comes from a ratio has no
            // length to measure against, so it would run past the stage instead
            // of scrolling inside it. Contributing no height of its own leaves
            // the stage to size the row, and filling that row gives the rail a
            // definite length to scroll within.
            . '.blocks-engine-authored-carousel--stage-aspect.blocks-engine-authored-carousel--thumbnails-right{align-items:stretch}'
            . '.blocks-engine-authored-carousel--stage-aspect.blocks-engine-authored-carousel--thumbnails-right .blocks-engine-authored-carousel__thumbnails{height:0;min-height:100%;max-height:none}';

        // A thumbnail pager is the source's own slide selector, so the rail is a
        // scrollable column beside the stage rather than a second slide track.
        $style .= '.blocks-engine-authored-carousel--thumbnails{--blocks-engine-carousel-thumbnail-size:80px}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--thumbnails-right{display:grid;position:relative;grid-template-columns:minmax(0,1fr) var(--blocks-engine-carousel-thumbnail-size);gap:var(--blocks-engine-carousel-gap);align-items:start}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--thumbnails-bottom{display:grid;position:relative;grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(0,1fr) auto;gap:var(--blocks-engine-carousel-gap)}'
            . '.blocks-engine-authored-carousel--thumbnails .blocks-engine-authored-carousel__thumbnails{display:grid;gap:var(--blocks-engine-carousel-thumbnail-gap,calc(var(--blocks-engine-carousel-gap)/2));min-width:0;margin:0;padding:0}'
            . '.blocks-engine-authored-carousel--thumbnails-right .blocks-engine-authored-carousel__thumbnails{grid-auto-flow:row;grid-auto-rows:max-content;max-height:var(--blocks-engine-carousel-height,100%);overflow-y:auto;overscroll-behavior:contain}'
            . '.blocks-engine-authored-carousel--thumbnails-bottom .blocks-engine-authored-carousel__thumbnails{grid-auto-flow:column;grid-auto-columns:var(--blocks-engine-carousel-thumbnail-size);overflow-x:auto;overscroll-behavior:contain}'
            . '.blocks-engine-authored-carousel__thumbnail{display:block;box-sizing:border-box;padding:0;border:0;background:none;cursor:pointer;opacity:.55;transition:opacity 150ms ease}'
            . '.blocks-engine-authored-carousel__thumbnail img{display:block;width:100%;height:100%;aspect-ratio:1;object-fit:cover}'
            . '.blocks-engine-authored-carousel__thumbnail:hover,.blocks-engine-authored-carousel__thumbnail:focus-visible,.blocks-engine-authored-carousel__thumbnail--active{opacity:1}'
            . '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__thumbnails,.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__thumbnail{pointer-events:auto}'
            . '.blocks-engine-authored-carousel--thumbnails-right .blocks-engine-authored-carousel__next{right:calc(var(--blocks-engine-carousel-thumbnail-size) + var(--blocks-engine-carousel-gap))}'
            . '@media(max-width:600px){.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--thumbnails-right{grid-template-columns:minmax(0,1fr)}.blocks-engine-authored-carousel--thumbnails-right .blocks-engine-authored-carousel__thumbnails{grid-auto-flow:column;grid-auto-columns:var(--blocks-engine-carousel-thumbnail-size);max-height:none;overflow-x:auto}.blocks-engine-authored-carousel--thumbnails-right .blocks-engine-authored-carousel__next{right:0}}'
            . '@media(prefers-reduced-motion:reduce){.blocks-engine-authored-carousel__thumbnail{transition:none}}';

        $style .= '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--thumbnails-left{display:grid;position:relative;grid-template-columns:var(--blocks-engine-carousel-thumbnail-size) minmax(0,1fr);gap:var(--blocks-engine-carousel-gap);align-items:start}'
            . '.blocks-engine-authored-carousel--thumbnails-left>.blocks-engine-authored-carousel__source-stage{grid-column:2;grid-row:1}'
            . '.blocks-engine-authored-carousel--thumbnails-left>.blocks-engine-authored-carousel__thumbnails{grid-column:1;grid-row:1;grid-auto-flow:row;grid-auto-rows:max-content;max-height:var(--blocks-engine-carousel-height,100%);overflow-y:auto;overscroll-behavior:contain}'
            . '.blocks-engine-authored-carousel--stage-aspect.blocks-engine-authored-carousel--thumbnails-left{align-items:stretch}'
            . '.blocks-engine-authored-carousel--stage-aspect.blocks-engine-authored-carousel--thumbnails-left>.blocks-engine-authored-carousel__thumbnails{height:0;min-height:100%;max-height:none}'
            . '.blocks-engine-authored-carousel--thumbnails-left .blocks-engine-authored-carousel__previous{left:calc(var(--blocks-engine-carousel-thumbnail-size) + var(--blocks-engine-carousel-gap))}'
            . '.blocks-engine-authored-carousel--slideshow.blocks-engine-authored-carousel--thumbnails-top{display:grid;position:relative;grid-template-columns:minmax(0,1fr);grid-template-rows:auto minmax(0,1fr);gap:var(--blocks-engine-carousel-gap)}'
            . '.blocks-engine-authored-carousel--thumbnails-top>.blocks-engine-authored-carousel__source-stage{grid-row:2}'
            . '.blocks-engine-authored-carousel--thumbnails-top>.blocks-engine-authored-carousel__thumbnails{grid-row:1;grid-auto-flow:column;grid-auto-columns:var(--blocks-engine-carousel-thumbnail-size);overflow-x:auto;overscroll-behavior:contain}';

        if ($capturedFrames) {
            $view = str_replace('// __SYNC_PRESSED__', "if ( control.hasAttribute( 'aria-pressed' ) ) control.setAttribute( 'aria-pressed', String( active ) );", $view);
            $track = '.blocks-engine-authored-carousel--slideshow .blocks-engine-authored-carousel__track';
            $active = $track . '>:first-child,' . $track . '>.blocks-engine-authored-carousel__slide--active';
            $style = str_replace($active . '{position:relative!important;inset:auto!important;height:inherit!important;', $active . '{position:relative!important;inset:auto!important;', $style);
            $outsideFrameSized = ':not(:where([data-carousel-frame-sized] *))';
            $style .= str_replace(',', $outsideFrameSized . ',', $active) . $outsideFrameSized . '{height:inherit!important}'
                . ':where([data-carousel-source-dots]){z-index:3}';
            // Source dots and grouped arrows are native controls: do not apply the generic button chrome.
            $style = str_replace(
                array('.blocks-engine-authored-carousel__dot{width:', '.blocks-engine-authored-carousel__dot--active{', '.blocks-engine-authored-carousel__dots{position:', '.blocks-engine-authored-carousel__dots--source{', '.blocks-engine-authored-carousel__dots--source) .blocks-engine-authored-carousel__dot{', '__previous,.blocks-engine-authored-carousel--source-control-topology', '__next{position:static;'),
                array('.blocks-engine-authored-carousel__dot:not(:where([data-carousel-source-dot])){width:', '.blocks-engine-authored-carousel__dot--active:not(:where([data-carousel-source-dot])){', '.blocks-engine-authored-carousel__dots:not(:where([data-carousel-source-dots])){position:', '.blocks-engine-authored-carousel__dots--source:not(:where([data-carousel-source-dots])){', '.blocks-engine-authored-carousel__dots--source:not([data-carousel-source-dots])) .blocks-engine-authored-carousel__dot{', '__previous:not(:where(.blocks-engine-authored-carousel__control--captured)),.blocks-engine-authored-carousel--source-control-topology', '__next:not(:where(.blocks-engine-authored-carousel__control--captured)){position:static;'),
                $style
            );
        } else {
            $view = str_replace("        // __SYNC_PRESSED__\n", '', $view);
        }
        return array(
            'name' => self::LOCAL_NAME,
            'runtime_class_names' => self::savedClassNames(),
            'block_json' => array(
                'apiVersion' => 3,
                'name' => $blockName,
                'title' => 'Carousel',
                'category' => 'media',
                'description' => 'An editable carousel with bounded previous and next navigation.',
                'editorScript' => 'file:./index.js',
                'viewScriptModule' => 'file:./view.js',
                'style' => 'file:./style.css',
                'editorStyle' => 'file:./editor.css',
                'attributes' => $attributes,
                'supports' => array('html' => false, 'customClassName' => false, 'interactivity' => true),
            ),
            'assets' => array(
                'index.js' => EditorScript::bind($editor, $blockName, $attributes, array(
                    '__ROOT_GEOMETRY_PROPERTIES__' => json_encode(self::ROOT_GEOMETRY_PROPERTIES, JSON_THROW_ON_ERROR),
                    '__GEOMETRY_VALUE_PATTERN__' => json_encode(self::GEOMETRY_VALUE_PATTERN, JSON_THROW_ON_ERROR),
                    '__SLIDESHOW_CONTROLS_STYLE__' => json_encode(self::slideshowControlsStyleProperties(), JSON_THROW_ON_ERROR),
                )),
                'style.css' => $style,
                'editor.css' => self::SLIDESHOW_EDITOR_STYLE,
            ),
            'view_js' => str_replace('__GALLERY_SLOT__', CaptureEvidence::GALLERY_SLOT, $view),
            'script_dependencies' => array(
                'index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components'),
                'view.js' => array('@wordpress/interactivity'),
            ),
        );
    }

    /** @return list<string> Classes reconstructed by the companion save function. */
    private static function savedClassNames(): array
    {
        $root = 'blocks-engine-authored-carousel';
        $classes = array($root);
        foreach (array('track', 'slideshow', 'src-swap', 'full-bleed', 'thumbnails', 'stage-aspect', 'transition-fade', 'transition-slide', 'source-control-artwork', 'show-status', 'source-control-topology') as $modifier) $classes[] = $root . '--' . $modifier;
        foreach (range(1, 6) as $items) $classes[] = $root . '--items-' . $items;
        foreach (array('left', 'right', 'top', 'bottom') as $position) $classes[] = $root . '--thumbnails-' . $position;
        foreach (array('controls', 'previous', 'next', 'control--oriented', 'viewport', 'track', 'source-stage', 'sequence', 'dot', 'dots', 'playback', 'thumbnails', 'thumbnail', 'status') as $part) $classes[] = $root . '__' . $part;
        foreach (array('top-left', 'top-right', 'bottom-left', 'bottom-right') as $position) $classes[] = $root . '__playback--' . $position;
        return $classes;
    }

    /** @param array<string, mixed> $attributes @return array{opening: string, closing: string} */
    public function shell(array $attributes): array
    {
        $label = htmlspecialchars((string) ($attributes['ariaLabel'] ?? 'Carousel'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $items = min(6, max(1, (int) ($attributes['itemsPerView'] ?? 4)));
        $wrap = false === ($attributes['wrap'] ?? true) ? 'false' : 'true';
        $presentation = in_array(($attributes['presentation'] ?? 'track'), array('slideshow', 'src-swap'), true) ? (string) $attributes['presentation'] : 'track';
        $slideCount = max(0, (int) ($attributes['slideCount'] ?? 0));
        $initialSlide = min(max(0, (int) ($attributes['initialSlide'] ?? 0)), max(0, $slideCount - 1));
        $viewportHeight = max(0, (int) ($attributes['viewportHeight'] ?? 0));
        $stageMinHeight = $this->safeCssDimension((string) ($attributes['stageMinHeight'] ?? ''));
        $transitionDuration = max(0, (int) ($attributes['transitionDuration'] ?? 300));
        $autoplayInterval = max(0, (int) ($attributes['autoplayInterval'] ?? 0));
        $fullBleed = true === ($attributes['fullBleed'] ?? false);
        $showDots = true === ($attributes['showDots'] ?? false) && 1 < $slideCount;
        $thumbnails = $this->normalizedThumbnails($attributes['thumbnails'] ?? array());
        $thumbnailPosition = in_array($attributes['thumbnailPosition'] ?? '', array('left', 'right', 'top', 'bottom'), true) ? $attributes['thumbnailPosition'] : 'right';
        $transitionStyle = 'slide' === ($attributes['transitionStyle'] ?? 'fade') ? 'slide' : 'fade';
        $showPlayControl = true === ($attributes['showPlayControl'] ?? false);
        $classes = 'blocks-engine-authored-carousel blocks-engine-authored-carousel--items-' . $items . ' blocks-engine-authored-carousel--' . $presentation . ' blocks-engine-authored-carousel--transition-' . $transitionStyle . ($fullBleed ? ' blocks-engine-authored-carousel--full-bleed' : '') . (!empty($attributes['sourceControlArtwork']) ? ' blocks-engine-authored-carousel--source-control-artwork' : '') . ('' !== trim((string) ($attributes['sourceControlTopology'] ?? '')) ? ' blocks-engine-authored-carousel--source-control-topology' : '')
            . (1 < count($thumbnails) ? ' blocks-engine-authored-carousel--thumbnails blocks-engine-authored-carousel--thumbnails-' . $thumbnailPosition : '');
        $classes .= '' !== trim((string) ($attributes['sourcePresentationClasses'] ?? ''))
            ? ' ' . implode(' ', SourceDom::boundedClassTokens((string) $attributes['sourcePresentationClasses'], self::MAX_SOURCE_ROOT_CLASSES))
            : '';
        if (!empty($attributes['showStatus'])) $classes .= ' blocks-engine-authored-carousel--show-status';
        if ('src-swap' === $presentation) $classes = 'blocks-engine-authored-carousel--src-swap' . ('' !== trim((string) ($attributes['sourcePresentationClasses'] ?? '')) ? ' ' . implode(' ', SourceDom::boundedClassTokens((string) $attributes['sourcePresentationClasses'])) : '');
        $classes = htmlspecialchars($classes, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $stageAspect = 0 < $viewportHeight ? '' : $this->normalizedAspectRatio($attributes['stageAspectRatio'] ?? '');
        if ( '' !== $stageAspect ) {
            $classes .= ' blocks-engine-authored-carousel--stage-aspect';
        }
        // The root is the controls' containing block: relative unless the
        // source root is already out of flow (a backdrop behind its section).
        $rootPosition = (string) (ArrayField::array($attributes, 'sourceRootGeometry')['position'] ?? '');
        $styleDeclarations = array('position:' . (in_array($rootPosition, array('absolute', 'fixed', 'sticky'), true) ? $rootPosition : 'relative'));
        foreach (array('thumbnailWidth' => 'thumbnail-size', 'thumbnailGap' => 'thumbnail-gap', 'stageGap' => 'gap') as $attribute => $variable) {
            $value = (string) ($attributes[$attribute] ?? '');
            if (preg_match('/^[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%)$/D', $value)) {
                $styleDeclarations[] = '--blocks-engine-carousel-' . $variable . ':' . $value;
            }
        }
        if ( 0 < $viewportHeight ) {
            // A stage that fills its root takes the height the author sheets give it.
            if (true !== ($attributes['stageFillsRoot'] ?? false)) $styleDeclarations[] = '--blocks-engine-carousel-height:' . $viewportHeight . 'px';
            $styleDeclarations[] = '--blocks-engine-carousel-transition:' . $transitionDuration . 'ms';
        } elseif ( '' !== $stageAspect ) {
            $stageMaxWidth = max(0, (int) ($attributes['stageMaxWidth'] ?? 0));
            $styleDeclarations[] = '--blocks-engine-carousel-stage-aspect:' . $stageAspect;
            if ( 0 < $stageMaxWidth ) {
                $styleDeclarations[] = '--blocks-engine-carousel-stage-width:' . $stageMaxWidth . 'px';
            }
            $styleDeclarations[] = '--blocks-engine-carousel-transition:' . $transitionDuration . 'ms';
        }
        if ( '' !== $stageMinHeight ) {
            $styleDeclarations[] = '--blocks-engine-carousel-stage-min-height:' . htmlspecialchars($stageMinHeight, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        foreach (ArrayField::array($attributes, 'controlPresentation') as $property => $value) {
            if (is_string($property) && preg_match('/^[a-z-]+$/D', $property) && is_string($value) && ! preg_match('/[;{}<>]/', $value)) {
                $styleDeclarations[] = '--blocks-engine-carousel-control-' . $property . ':' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        foreach (ArrayField::array($attributes, 'sourceCustomProperties') as $name => $value) {
            if (is_string($name) && preg_match('/^--[-_a-zA-Z0-9]+$/D', $name) && is_string($value) && ! preg_match('/[;{}<>]/', $value)) {
                $styleDeclarations[] = $name . ':' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        foreach (ArrayField::array($attributes, 'sourceRootGeometry') as $property => $value) {
            if ('position' !== $property && in_array($property, self::ROOT_GEOMETRY_PROPERTIES, true) && is_string($value) && '' !== $this->safeCssGeometryValue($value)) {
                $styleDeclarations[] = $property . ':' . htmlspecialchars($this->safeCssGeometryValue($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        $styleAttribute = array() === $styleDeclarations ? '' : ' style="' . implode(';', $styleDeclarations) . '"';

        $context = htmlspecialchars(
            (string) json_encode(array_merge(array('index' => $initialSlide, 'wrap' => 'true' === $wrap, 'count' => $slideCount, 'visible' => $items, 'presentation' => $presentation, 'autoplayInterval' => $autoplayInterval, 'paused' => false, 'playing' => 0 < $autoplayInterval), empty($attributes['statusFormat']) ? array() : array('statusFormat' => $attributes['statusFormat'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $stageWrappers = ArrayField::array($attributes, 'stageWrappers');
        $stageWrapperOpen = '<div class="blocks-engine-authored-carousel__source-stage">';
        foreach ($stageWrappers as $wrapper) {
            $className = is_array($wrapper) ? implode(' ', SourceDom::boundedClassTokens((string) ($wrapper['className'] ?? ''))) : '';
            $wrapperStyle = is_array($wrapper) ? $this->safeInlineStyle((string) ($wrapper['style'] ?? '')) : '';
            $wrapperAttributes = '';
            foreach (ArrayField::array($wrapper, 'attributes') as $name => $value) {
                if (is_string($name) && is_string($value) && preg_match('/^(?:id|tabindex|role|(?:data|aria)-[a-zA-Z0-9_-]+)$/D', $name) && !str_starts_with($name, 'data-wp-')) {
                    $wrapperAttributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                }
            }
            $stageWrapperOpen .= '<div' . ('' !== $className ? ' class="' . htmlspecialchars($className, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '') . $wrapperAttributes . ('' !== $wrapperStyle ? ' style="' . htmlspecialchars($wrapperStyle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '') . '>';
        }
        $trackClasses = implode(' ', array_merge(array('blocks-engine-authored-carousel__track'), SourceDom::boundedClassTokens((string) ($attributes['stageTrackClassName'] ?? ''))));
        $stageWrapperOpen .= '<div class="blocks-engine-authored-carousel__viewport" tabindex="0" data-wp-on--keydown="actions.keydown"><div class="' . htmlspecialchars($trackClasses, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        $stageWrapperClose = '</div></div>' . str_repeat('</div>', count($stageWrappers) + 1);

        $dots = '';
        if ( $showDots ) {
            $dots = '<div class="blocks-engine-authored-carousel__dots" role="group" aria-label="Choose slide">';
            for ( $index = 0; $index < $slideCount; ++$index ) {
                $dots .= '<button type="button" class="blocks-engine-authored-carousel__dot" aria-label="Show slide ' . ($index + 1) . '" data-carousel-index="' . $index . '" data-wp-on--click="actions.goTo"></button>';
            }
            $dots .= '</div>';
            if ('' !== ($attributes['sourceDotsMarkup'] ?? '')) {
                $dots = '<div>' . (string) $attributes['sourceDotsMarkup'] . '</div>';
            }
        }

        $playbackPosition = in_array($attributes['playControlPosition'] ?? '', array( 'top-left', 'top-right', 'bottom-left', 'bottom-right' ), true)
            ? (string) $attributes['playControlPosition']
            : 'bottom-left';
        $playbackInset = max(0, min(64, (int) ($attributes['playControlInset'] ?? 0)));
        $playback = $showPlayControl
            ? '<button type="button" class="blocks-engine-authored-carousel__playback blocks-engine-authored-carousel__playback--' . $playbackPosition . '"'
                . ' style="--blocks-engine-carousel-control-inset:' . $playbackInset . 'px"'
                . ' data-wp-on--click="actions.toggleAutoplay" data-wp-bind--aria-pressed="state.playing" data-wp-text="state.playbackLabel">'
                . ( 0 < $autoplayInterval ? 'Pause' : 'Play' ) . '</button>'
            : '';
        $rail = '';
        $hiddenBelow = max(0, (int) ($attributes['thumbnailsHiddenBelow'] ?? 0));
        if ( 1 < count($thumbnails) ) {
            $rail = '<div class="blocks-engine-authored-carousel__thumbnails" role="group" aria-label="Choose slide">';
            foreach ( $thumbnails as $index => $thumbnail ) {
                $rail .= '<button type="button" class="blocks-engine-authored-carousel__thumbnail" aria-label="Show slide ' . ($index + 1) . '" data-carousel-index="' . $index . '" data-wp-on--click="actions.goTo">'
                    . '<img src="' . htmlspecialchars($thumbnail['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="' . htmlspecialchars($thumbnail['alt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" loading="lazy" decoding="async"></button>';
            }
            $rail .= '</div>';
        }

        $identityAttributes = $hiddenBelow > 0 ? ' data-carousel-thumbnails-hidden-below="' . $hiddenBelow . '"' : '';
        foreach (array('showArrows' => 'arrows', 'keyboard' => 'keyboard', 'swipe' => 'swipe') as $key => $name) {
            if ('swipe' === $key ? !empty($attributes[$key]) : false === ($attributes[$key] ?? true)) $identityAttributes .= ' data-carousel-' . $name . '="' . ('swipe' === $key ? 'true' : 'false') . '"';
        }
        if (!empty($attributes['capturedViews'])) $identityAttributes .= ' data-carousel-views="' . htmlspecialchars(json_encode($attributes['capturedViews'], JSON_THROW_ON_ERROR), ENT_QUOTES) . '"';
        foreach (ArrayField::array($attributes, 'sourceIdentityAttributes') as $name => $value) {
            if (is_string($name) && preg_match('/^(?!(?i:data-wp-))(?:(?:data|aria)-[a-zA-Z0-9_-]+|id)$/D', $name) && is_string($value)) {
                $identityAttributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
        }
        $controlIdentityAttributes = '';
        foreach (ArrayField::array($attributes, 'sourceControlAttributes') as $name => $value) {
            if (is_string($name) && preg_match('/^(?!(?i:data-wp-))(?:data|aria)-[a-zA-Z0-9_-]+$/D', $name) && is_string($value)) {
                $controlIdentityAttributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
        }
        if ('src-swap' === $presentation && is_string($attributes['srcSwapMarkup'] ?? null)) {
            $parts = explode('<!-- blocks-engine-src-swap-sequence -->', $attributes['srcSwapMarkup'], 2);
            $sourceMarkup = $parts[0];
            $sourceTail = $parts[1] ?? '';
            $rootOpen = '<div class="' . $classes . '"' . $identityAttributes . $styleAttribute . ' role="region" aria-label="' . $label . '" aria-roledescription="carousel" data-wrap="true" data-wp-interactive="blocks-engine/carousel" data-wp-context="' . $context . '" data-wp-init="callbacks.init" data-wp-on--mouseenter="actions.pause" data-wp-on--mouseleave="actions.resume" data-wp-on--focusin="actions.pause" data-wp-on--focusout="actions.resume">';
            $status = '<span class="blocks-engine-authored-carousel__status" aria-live="polite" aria-atomic="true" data-wp-text="state.statusText"></span>';
            return array(
                'opening' => $rootOpen . $sourceMarkup . '<div class="blocks-engine-authored-carousel__sequence">',
                'closing' => '</div>' . $sourceTail . $status . '</div>',
            );
        }
        $previousButton = $this->navigationButtonMarkup(false, (string) ($attributes['previousControlClasses'] ?? ''), (string) ($attributes['previousControlVisual'] ?? ''), ArrayField::array($attributes, 'previousControlPresentation'), null, ArrayField::array($attributes, 'previousControlOrientation'));
        $nextButton = $this->navigationButtonMarkup(true, (string) ($attributes['nextControlClasses'] ?? ''), (string) ($attributes['nextControlVisual'] ?? ''), ArrayField::array($attributes, 'nextControlPresentation'), null, ArrayField::array($attributes, 'nextControlOrientation'));
        $controlTopology = $this->safeControlTopologyMarkup((string) ($attributes['sourceControlTopology'] ?? ''));
        $controlsMarkup = '' !== $controlTopology
            ? $controlTopology
            : $previousButton . $nextButton;
        // The host carries the root's classes only to scope source control
        // selectors; it overlays the slides, so it must not repeat the root's
        // own box paint above them.
        $controlsPositionStyle = 'slideshow' === $presentation
            ? ' style="' . self::slideshowControlsDeclarations() . '"'
            : '';
        return array(
            'opening' => '<div class="' . $classes . '"' . $identityAttributes . $styleAttribute . ' role="region" aria-label="' . $label . '" aria-roledescription="carousel" data-wrap="' . $wrap . '" data-wp-interactive="blocks-engine/carousel" data-wp-context="' . $context . '" data-wp-init="callbacks.init" data-wp-on--mouseenter="actions.pause" data-wp-on--mouseleave="actions.resume" data-wp-on--focusin="actions.pause" data-wp-on--focusout="actions.resume"><div class="blocks-engine-authored-carousel__controls ' . htmlspecialchars(implode(' ', SourceDom::boundedClassTokens((string) ($attributes['sourceControlClasses'] ?? ''))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' . $controlsPositionStyle . $controlIdentityAttributes . '>' . $controlsMarkup . '</div>' . $stageWrapperOpen,
            'closing' => $stageWrapperClose . $dots . $playback . $rail . '<span class="blocks-engine-authored-carousel__status" aria-live="polite" aria-atomic="true" data-wp-text="state.statusText"></span></div>',
        );
    }

    private static function slideshowControlsDeclarations(): string
    {
        $declarations = array();
        foreach (self::SLIDESHOW_CONTROLS_STYLE as $property => $value) $declarations[] = $property . ':' . $value;

        return implode(';', $declarations);
    }

    /** @return array<string, string> React style keys, in declaration order. */
    private static function slideshowControlsStyleProperties(): array
    {
        $style = array();
        foreach (self::SLIDESHOW_CONTROLS_STYLE as $property => $value) {
            $style[(string) preg_replace_callback('/-([a-z])/', static fn(array $match): string => strtoupper($match[1]), $property)] = $value;
        }

        return $style;
    }

    private function navigationButtonMarkup(bool $next, string $classes, string $visual, array $presentation, ?DOMElement $source = null, array $orientation = array()): string
    {
        $direction = $next ? 'next' : 'previous';
        $label = $next ? 'Next' : 'Previous';
        $boundedClasses = htmlspecialchars(implode(' ', SourceDom::boundedClassTokens($classes)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $action = $next ? 'actions.next' : 'actions.previous';
        $bound = $next ? 'state.atEnd' : 'state.atStart';
        $style = '';
        foreach ($presentation as $property => $value) {
            if (is_string($property) && in_array($property, array('width', 'height', 'padding', 'border', 'border-radius', 'background', 'background-color', 'color', 'font'), true)
                && is_string($value) && ! preg_match('/[;{}<>]/', $value)
            ) {
                $style .= ($style ? ';' : '') . $property . ':' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        $orientationClasses = '';
        if (array() !== $orientation) {
            $style .= ($style ? ';' : '') . 'transform:none!important';
            $orientationClasses = ' blocks-engine-authored-carousel__control--oriented'
                . (true === ($orientation['flipHorizontal'] ?? false) ? ' is-flip-horizontal' : '')
                . (true === ($orientation['flipVertical'] ?? false) ? ' is-flip-vertical' : '');
            $rotation = (((int) round((float) ($orientation['rotation'] ?? 0)) % 360) + 360) % 360;
            if (0 !== $rotation) {
                $style .= ($style ? ';' : '') . 'rotate:' . $rotation . 'deg';
            }
        }
        $sourceAttributes = '';
        if ($source instanceof DOMElement) {
            foreach ($source->attributes as $attribute) {
                $name = strtolower($attribute->name);
                if ('id' !== $name && !str_starts_with($name, 'data-') && !str_starts_with($name, 'aria-')) {
                    continue;
                }
                if (str_starts_with($name, 'data-wp-') || 'aria-label' === $name) {
                    continue;
                }
                $sourceAttributes .= ' ' . $name . '="' . htmlspecialchars($attribute->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
        }
        return '<button type="button" class="blocks-engine-authored-carousel__' . $direction . ' ' . $boundedClasses . $orientationClasses . '"' . ('' !== $style ? ' style="' . $style . '"' : '') . $sourceAttributes . ' data-carousel-' . $direction . '="true" data-wp-on--click="' . $action . '" data-wp-bind--disabled="' . $bound . '" aria-label="' . $label . ' slide">' . $this->safeControlVisual($visual) . '</button>';
    }

    /** A host-local slide with no interaction has only static light DOM. */
    public function isStaticSingleSlideCarousel(DOMElement $element): bool
    {
        $memo = $this->recognitions[$element] ?? array();
        if ( array_key_exists('static', $memo) ) {
            return $memo['static'];
        }
        $result = $this->recognizeIsStaticSingleSlideCarousel($element);
        // Recognition can populate another predicate for this same element.
        $memo = $this->recognitions[$element] ?? array();
        $memo['static'] = $result;
        $this->recognitions[$element] = $memo;
        return $result;
    }

    private function recognizeIsStaticSingleSlideCarousel(DOMElement $element): bool
    {
        if ( ! $this->sourceElementClassifier->hasCarouselIdentity($element) ) {
            return false;
        }
        [$list, $items] = $this->outermostCarouselList($element);
        // When the only list found is itself a slide, the host's real track
        // went unrecognized and its slide count is unknown.
        if ( ! $list instanceof DOMElement || 1 !== count($items)
            || $this->sourceElementClassifier->isCarouselSlideChild($list)
            || null !== $this->playbackToggleElement($element)
            || 0 !== $this->carouselPaginationCount($element)
            || array() !== $this->thumbnailPagerItems($element, $list)
        ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $this->sourceElementClassifier->isCarouselControl($candidate, $element) ) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed>|null */
    public function convert(DOMElement $element): ?array
    {
        // All callers, including flow-container dispatch, must leave static
        // hosts to ordinary content conversion. An ancestor must not combine
        // their media with controls belonging to a different carousel.
        if ( $this->isStaticSingleSlideCarousel($element) ) {
            return null;
        }
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $this->isStaticSingleSlideCarousel($candidate) ) {
                return null;
            }
        }
        $styleResolver = $this->styleResolver ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $createBlock = $this->createBlock ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $blockFactory = $this->blockFactory ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $runtime = $this->runtime ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $session = $this->session ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $convertImage = $this->convertImage ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $tree = $this->tree ?? throw new LogicException('AuthoredCarouselBlockGenerator was not wired for conversion.');
        $registry = $session->generatedBlockRegistry()
            ?? throw new LogicException('Generated block registry has not been prepared for this transform.');

        if ($element->hasAttribute('data-blocks-engine-slideshow')) {
            return $this->declaredSlideshow($element, $tree, $createBlock, $registry);
        }

        $gallery = GallerySequence::source($element);
        if ( null !== $gallery ) {
            return $this->srcSwapGallery($element, $gallery[0], $gallery[1], $convertImage, $registry);
        }

        if ( ! $this->hasCarouselIdentityToList($element) ) {
            return null;
        }

        [$hasPrevious, $hasNext] = $this->navigationDirections($element);
        $ownedList = $this->ownedCarouselList($element);
        if ( null === $ownedList ) {
            return null;
        }
        [$list, $items, $localList] = $ownedList;
        $paginationCount = $this->carouselPaginationCount($element);
        // An image-only control cluster beside the slides is the source's own
        // slide selector, so it is pagination even when the builder ships no
        // labelled previous/next control.
        $pagerItems = $list instanceof DOMElement ? $this->thumbnailPagerItems($element, $list) : array();
        if ( (! $hasPrevious && ! $hasNext && $paginationCount < 2 && count($pagerItems) < 2) || ! $list instanceof DOMElement || count($items) < 2 ) {
            return null;
        }

        // Even an explicitly named carousel cannot replace authored sections
        // outside its slide list. Controls and pagers are excluded by the same
        // content guard ownedCarouselList applies to enclosing page regions.
        $contentList = $this->containsNode($element, $list) ? $list : $localList;
        if ( $contentList instanceof DOMElement && $contentList !== $element
            && ! $this->isPagerCollection($contentList, array()) && $this->carouselPaginationCount($contentList) < 2
            && $this->hasAuthoredContentOutside($element, $contentList, $contentList, $items)
        ) {
            return null;
        }

        // A looping slider's copies of its own slides are not slides. The
        // source window and its state are still measured over the full list.
        $sourceItems = $items;
        [$items, $firstOriginal] = CarouselLoopCopies::originals(array_values($items));
        $slides = array();
        $capturedGallery = $list->hasAttribute(CaptureEvidence::GALLERY_INITIAL);
        if ($capturedGallery) foreach ($items as $item) {
            $item->removeAttribute('hidden');
            $display = $item->getAttribute(CaptureEvidence::GALLERY_DISPLAY);
            if (preg_match('/^[a-z-]+$/D', $display)) {
                $declarations = SourceDeclarations::parse($item->getAttribute('style'));
                $declarations['display'] = $display;
                $item->setAttribute('style', $styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
            }
        }
        $shownSlide = $capturedGallery ? null : $this->revealWaitingSlides($items, $styleResolver);
        $pagingOffsets = $this->withoutSharedPagingOffset($items, $styleResolver);
        $trackShareWidths = $this->withoutTrackShareWidths($items, $styleResolver);
        $stacked = $this->slidesShareOnePlace($items, $styleResolver);
        $captureFrames = array();
        try {
            foreach ( $items as $sourceItem ) {
                [$item, $temporary] = $this->carouselItemInRoot($sourceItem, $element, $localList);
                // The capture's visibility sheet must not take display away
                // from the rebuilt slide. The block runtime controls visibility.
                $captureFrame = $capturedGallery && $item->hasAttribute(CaptureEvidence::GALLERY_FRAME)
                    ? $item->getAttribute(CaptureEvidence::GALLERY_FRAME) : null;
                if (null !== $captureFrame) {
                    $captureFrames[] = array($item, $captureFrame);
                    $item->removeAttribute(CaptureEvidence::GALLERY_FRAME);
                }
                // Only simple image slides can use caption conversion. Rich slides
                // retain their media, links and authored text through child conversion.
                $image = $this->sourceElementClassifier->isSingleMediaSlide($item, 'img') && ! $this->ownsAuthoredSlideBox($item, $styleResolver) ? $item->getElementsByTagName('img')->item(0) : null;
                if ( $image instanceof DOMElement ) {
                    // A slide image wrapped in its own link keeps that link.
                    $link = $image->parentNode instanceof DOMElement && 'a' === strtolower($image->parentNode->tagName) && $image->parentNode !== $item ? $image->parentNode : null;
                    $slide = $convertImage($image, $link);
                    if ( null === $slide || 'core/image' !== ($slide['blockName'] ?? null) ) {
                        if ( $temporary ) {
                            $item->parentNode?->removeChild($item);
                        }
                        return null;
                    }
                    $caption = $this->carouselItemCaption($item, $runtime);
                    if ( '' !== $caption ) {
                        $slide['attrs']['caption'] = $caption;
                        $slide = $blockFactory->create('core/image', $slide['attrs'], array());
                    }
                    if ( $stacked ) {
                        $slide = $this->withDroppedBoxOffsets($slide, $image, $item, $styleResolver, $createBlock);
                    }
                    $slide = $this->imageSlideContainers($slide, $image, $item, $styleResolver, $createBlock);
                } else {
                    $geometryStyles = $this->carrySourceGeometryIntoBlockTree($item, $styleResolver);
                    try {
                        $slideFallbacks = array();
                        if ( $this->hasBackgroundImage($item) ) {
                            // Convert the painted owner itself: child-only conversion
                            // loses its background, including entirely empty slides.
                            $item->setAttribute('style', $styleResolver->specificityResolvedPresentationStyle($item));
                            // The track styles each slide as its own box.
                            $item->setAttribute(ImageLowering::KEEP_BACKGROUND_HOST_BOX_ATTRIBUTE, '');
                            try {
                                $slide = $tree->element($item, $slideFallbacks, true);
                            } finally {
                                $item->removeAttribute(ImageLowering::KEEP_BACKGROUND_HOST_BOX_ATTRIBUTE);
                            }
                            $children = null === $slide ? array() : array($slide);
                        } else {
                            $children = $tree->children($item, $slideFallbacks, true);
                            $slide = $createBlock->createBlock('core/group', $this->slidePresentationAttributes($item, $styleResolver), $children, $item);
                        }
                        if ( array() === $children || array() !== $slideFallbacks ) {
                            if ( $temporary ) {
                                $item->parentNode?->removeChild($item);
                            }
                            return null;
                        }
                    } finally {
                        $this->restoreInlineStyles($geometryStyles);
                    }
                }
                $slide = $this->carrySourceSlideLayout($slide, $item, $styleResolver);
                $slides[] = $slide;
                if ( $temporary ) {
                    $item->parentNode?->removeChild($item);
                }
            }
        } finally {
            foreach ($captureFrames as [$frame, $index]) $frame->setAttribute(CaptureEvidence::GALLERY_FRAME, $index);
            $this->restoreInlineStyles($trackShareWidths);
            $this->restoreInlineStyles($pagingOffsets);
        }

        [$presentation, $initialSlide, $visibleSlides] = $this->slidePresentation($element, $list, $sourceItems, $pagerItems, $capturedGallery, $styleResolver, $firstOriginal);
        if ( null !== $shownSlide ) {
            [$presentation, $initialSlide, $visibleSlides] = array('slideshow', $firstOriginal + $shownSlide, 0);
        }
        // A copy shown first stands for its original.
        $initialSlide = (($initialSlide - $firstOriginal) % count($items) + count($items)) % count($items);
        // A centred looping track rests on a window that opens on a copy (the
        // last slide before the first). Rotate the slides so the saved track
        // opens on the slide the source window opens on.
        $windowStart = 'track' === $presentation && count($items) < count($sourceItems) ? $this->loopWindowStart($sourceItems, $firstOriginal, count($items)) : 0;
        if ( 0 < $windowStart ) {
            $slides = array_merge(array_slice($slides, $windowStart), array_slice($slides, 0, $windowStart));
            $items = array_merge(array_slice($items, $windowStart), array_slice($items, 0, $windowStart));
            $initialSlide = 0;
        }

        $capturedViews = 'track' === $presentation ? $this->capturedTrackViews($list, count($slides)) : array();
        if ( array() !== $capturedViews ) {
            $visibleSlides = $capturedViews[0]['framesPerView'];
            $initialSlide = $capturedViews[0]['start'];
        }

        $bullets = $this->bulletControls($element, $list, count($slides));
        $showDots = $paginationCount >= 2 || $this->hasSlideIndexControl($element) || count($this->paginationControls($element)) >= 2 || array() !== $bullets;

        [$transitionDuration, $autoplayInterval] = $this->slideTimings($items);
        $declaredInterval = $this->declaredAutoplayInterval($element);

        $geometryList = $localList instanceof DOMElement ? $localList : $list;
        $geometryDeclarations = $styleResolver->structuralPresentationDeclarations($geometryList);
        [$positionedStage, $viewportHeight, $stageMinHeight, $fullBleed] = $this->stageGeometry($element, $geometryDeclarations, $styleResolver);
        $positionedStage = $positionedStage || ( 0 === $viewportHeight && $this->stageFillsRoot($element, $geometryList, $geometryDeclarations, $items, $styleResolver) );
        // The desktop pixel height would crop the slides of a width or device
        // whose own rule makes the root taller.
        $rootSizesStage = 0 < $viewportHeight
            && 1 !== preg_match('/^[0-9.]+px$/', CssValueInspector::declared($geometryDeclarations, 'height'))
            && $this->geometryVaries($element, 'height', array('height'), $styleResolver)
            && ($positionedStage || $this->stageFillsRoot($element, $geometryList, $geometryDeclarations, $items, $styleResolver));
        $positionedStage = $positionedStage || $rootSizesStage;

        $thumbnails = $this->thumbnails($pagerItems, count($slides));
        $thumbnailPosition = array() === $thumbnails
            ? 'bottom'
            : $this->thumbnailPagerPosition($this->commonAncestor($pagerItems), $element, $geometryList, $styleResolver);

        $playbackPlacement = $this->playbackControlPlacement($element, $styleResolver);
        $sourceControls = $this->navigationControls($element);
        $presentationTargets = array_merge(
            $this->controlPresentationTargets($element, $this->allNavigationControls($element)),
            $this->stageGeometryTargets($element, $geometryList),
            $this->controlPresentationTargets($element, $this->paginationControls($element)),
            $this->controlPresentationTargets($element, $bullets)
        );
        $sourceScope = $styleResolver->sourceCustomPropertyScope($element, $presentationTargets, $items);
        if ($list->hasAttribute(CaptureEvidence::DIALOG_TRIGGER) && '' !== $list->getAttribute('id')) $sourceScope['attributes']['id'] = $list->getAttribute('id');
        $capturedFrames = $capturedGallery && 'slideshow' === $presentation;
        if ($capturedFrames && !$positionedStage && 0 === $viewportHeight) {
            $sourceScope['attributes']['data-carousel-frame-sized'] = 'true';
        }
        $controlsTopology = $this->sourceControlTopology($element, $styleResolver, $capturedFrames);
        $controlClasses = array('previous' => '', 'next' => '');
        $overlayControls = 'track' === $presentation && '' === $controlsTopology;
        foreach ( $controlClasses as $direction => $_ ) {
            $control = $sourceControls[$direction];
            if ( ! $control instanceof DOMElement ) {
                $overlayControls = false;
                continue;
            }
            $tokens = $this->sourceClassTokens(SourceDom::attr($control, 'class'), $control, $styleResolver);
            // A track control rebuilt from a non-button element keeps that
            // element's box: no native button padding, border or centring.
            if ( 'track' === $presentation && '' === $controlsTopology && 'button' !== strtolower($control->tagName) ) {
                $tokens[] = 'blocks-engine-authored-carousel__control--source-box';
            }
            if ( $this->sourcePaintsControlArtwork($control, $styleResolver) ) {
                $tokens[] = self::SOURCE_PAINTED_CONTROL_CLASS;
            } elseif ( 'slideshow' === $presentation && '' === $controlsTopology && $this->sourcePlacesControl($control, $direction, $element, $styleResolver) ) {
                $tokens[] = self::SOURCE_PLACED_CONTROL_CLASS;
            }
            $controlClasses[$direction] = implode(' ', $tokens);
            $position = strtolower(trim(CssValueInspector::withoutImportant((string) ($styleResolver->structuralPresentationDeclarations($control)['position'] ?? ''))));
            $overlayControls = $overlayControls && in_array($position, array('absolute', 'fixed'), true);
        }
        $stageBox = 'slideshow' === $presentation && 0 === $viewportHeight
            ? $this->stageBoxForItems($items, $styleResolver)
            : array('ratio' => '', 'width' => 0);

        $declaredRatio = $styleResolver->customProperties->resolveCascaded((string) ($geometryDeclarations['aspect-ratio'] ?? ''), $geometryList);
        $declaredRatio = $this->normalizedAspectRatio(preg_replace('/\s+/', '', $declaredRatio));
        if ('' !== $declaredRatio && 0 === $viewportHeight) {
            $stageBox['ratio'] = $declaredRatio;
        }
        $thumbnailGeometry = array() === $thumbnails ? array() : $this->thumbnailGeometry($pagerItems, $thumbnailPosition, $geometryList, $styleResolver);

        $status = $this->slideStatus($list);
        $registry->register(self::class, $this->definition($registry->namespace(), $capturedFrames), $capturedFrames);
        if ( array() !== $thumbnails ) {
            $thumbnailGeometry = $this->thumbnailVisibility($thumbnailGeometry, $pagerItems, $element, $styleResolver, $session);
        }
        $attributes = $thumbnailGeometry + array(
            'ariaLabel' => trim(SourceDom::attr($element, 'aria-label')) ?: 'Carousel',
            'sourceControlTopology' => $controlsTopology,
            'controlPresentation' => array(),
            'sourcePresentationClasses' => implode(' ', array_unique(array_merge(
                SourceDom::boundedClassTokens((string) $sourceScope['className']),
                SourceDom::boundedClassTokens((string) $sourceScope['stageClassName']),
                $positionedStage ? array('blocks-engine-authored-carousel--positioned-stage') : array(),
                $overlayControls ? array('blocks-engine-authored-carousel--overlay-controls') : array(),
                array() !== $capturedViews ? array($this->recordCapturedTrackViews($capturedViews, $element, $session)) : array(),
                'track' === $presentation && $this->hasFloatedSlides($items, $styleResolver) ? array(self::FLOATED_SLIDES_CLASS) : array(),
                'track' === $presentation && $this->hasContentHeightSlides($list, $items, $styleResolver) ? array(self::CONTENT_HEIGHT_SLIDES_CLASS) : array(),
                $status instanceof DOMElement ? SourceDom::boundedClassTokens($styleResolver->hiddenState()->liveRegionVisibilityClassName($status)) : array()
            ))),
            'sourceControlClasses' => $sourceScope['controlClassName'],
            'sourceControlAttributes' => $sourceScope['controlAttributes'],
            'sourceIdentityAttributes' => $sourceScope['attributes'],
            'sourceCustomProperties' => $sourceScope['customProperties'],
            'previousControlClasses' => $controlClasses['previous'],
            'nextControlClasses' => $controlClasses['next'],
            'previousControlVisual' => $sourceControls['previous'] instanceof DOMElement ? $this->sourceControlVisual($sourceControls['previous'], $styleResolver) : '',
            'nextControlVisual' => $sourceControls['next'] instanceof DOMElement ? $this->sourceControlVisual($sourceControls['next'], $styleResolver) : '',
            'previousControlPresentation' => $sourceControls['previous'] instanceof DOMElement ? $this->resolvedControlPresentation($sourceControls['previous'], $styleResolver) : array(),
            'previousControlOrientation' => 'slideshow' === $presentation && '' === $controlsTopology && $sourceControls['previous'] instanceof DOMElement ? $this->sourceControlOrientation($sourceControls['previous'], $styleResolver) : array(),
            'nextControlPresentation' => $sourceControls['next'] instanceof DOMElement ? $this->resolvedControlPresentation($sourceControls['next'], $styleResolver) : array(),
            'nextControlOrientation' => 'slideshow' === $presentation && '' === $controlsTopology && $sourceControls['next'] instanceof DOMElement ? $this->sourceControlOrientation($sourceControls['next'], $styleResolver) : array(),
            'itemsPerView' => 'slideshow' === $presentation ? 1 : ($visibleSlides > 0 ? min(6, $visibleSlides) : min(4, count($slides))),
            // A slider that pads itself with copies of its slides goes round,
            // also one that shows no way back while it rests at its first slide.
            'wrap' => ( $hasPrevious && $hasNext ) || count($items) < count($sourceItems),
            'presentation' => $presentation,
            'slideCount' => count($slides),
            'initialSlide' => $initialSlide,
            'viewportHeight' => 'slideshow' === $presentation ? $viewportHeight : 0,
            'stageMinHeight' => 'slideshow' === $presentation ? $stageMinHeight : '',
            'sourceControlArtwork' => '' !== ($sourceControls['previous'] instanceof DOMElement ? $this->sourceControlVisual($sourceControls['previous'], $styleResolver) : '') || '' !== ($sourceControls['next'] instanceof DOMElement ? $this->sourceControlVisual($sourceControls['next'], $styleResolver) : ''),
            'stageWrappers' => $this->stageWrappers($element, $geometryList, $styleResolver, $items),
            'stageTrackClassName' => $styleResolver->safeTrackClassName($geometryList, $items),
            'stageGap' => $styleResolver->carouselTrackGap($items),
            'sourceRootGeometry' => $this->sourceRootGeometry($element, $styleResolver),
            'transitionDuration' => 'slideshow' === $presentation ? $transitionDuration : 300,
            // A declared interval is the source's own setting, whatever moves the
            // slides. One read from animation durations is only evidence of a
            // slideshow, and never of a captured cycle's timing.
            'autoplayInterval' => 0 < $declaredInterval ? $declaredInterval : (!$capturedGallery && 'slideshow' === $presentation ? $autoplayInterval : 0),
            // A counter beside the slides is painted only where the source paints one.
            'showStatus' => $status instanceof DOMElement || ($capturedGallery && $this->paintsStatus($element, $list, $styleResolver)),
            'showDots' => $showDots && array() === $thumbnails,
            'sourceDotsMarkup' => $showDots && array() === $thumbnails ? ($this->sourceDotsMarkup($element, $styleResolver) ?: $this->sourceBulletsMarkup($bullets, $styleResolver, $capturedFrames ? $initialSlide : null)) : '',
            'fullBleed' => 'slideshow' === $presentation && $fullBleed,
            'thumbnails' => $thumbnails,
            'thumbnailPosition' => $thumbnailPosition,
            'stageAspectRatio' => $stageBox['ratio'],
            'stageMaxWidth' => $stageBox['width'],
            'transitionStyle' => 'slideshow' === $presentation ? $this->sourceTransitionStyle($items, $styleResolver) : 'fade',
            'showPlayControl' => 'slideshow' === $presentation && $this->hasPlaybackToggle($element),
            'playControlPosition' => $playbackPlacement['position'],
            'playControlInset' => $playbackPlacement['inset'],
        );
        if ( array() !== $capturedViews ) $attributes['capturedViews'] = $capturedViews;
        if ( $rootSizesStage && 'slideshow' === $presentation ) $attributes['stageFillsRoot'] = true;
        if ($status instanceof DOMElement && preg_match('~^\s*[0-9]+(\s*/\s*)[0-9]+\s*$~', $status->textContent ?? '', $statusMatch)) {
            $attributes['statusFormat'] = '{index}' . $statusMatch[1] . '{count}';
        }
        return $this->carouselBlock($registry, $attributes, $slides);
    }


    /**
     * Captured slideshow settings can also appear in source HTML. Accept
     * only settings that cannot supply saved markup or attribute names.
     *
     * @return array<string, mixed>|null
     */
    private function declaredSlideshow(DOMElement $element, PatternTreeConverter $tree, SourceBlockCreator $createBlock, GeneratedBlockRegistry $registry): ?array
    {
        $attributes = json_decode($element->getAttribute('data-blocks-engine-slideshow'), true);
        if (!is_array($attributes)) return null;
        $settings = array('presentation' => 'slideshow');
        foreach (array('itemsPerView', 'initialSlide', 'autoplayInterval') as $key) {
            if (is_int($attributes[$key] ?? null) && $attributes[$key] >= 0) $settings[$key] = $attributes[$key];
        }
        foreach (array('showArrows', 'showDots', 'keyboard', 'swipe') as $key) {
            if (is_bool($attributes[$key] ?? null)) $settings[$key] = $attributes[$key];
        }
        if (is_array($attributes['capturedViews'] ?? null)) {
            $settings['capturedViews'] = array();
            foreach ($attributes['capturedViews'] as $view) {
                if (is_array($view) && is_int($view['width'] ?? null) && $view['width'] > 0
                    && is_int($view['framesPerView'] ?? null) && $view['framesPerView'] > 0) {
                    $settings['capturedViews'][] = array_intersect_key($view, array('width' => true, 'framesPerView' => true));
                }
            }
        }
        $slides = array();
        foreach ($element->childNodes as $item) {
            if (!$item instanceof DOMElement) continue;
            $fallbacks = array();
            $children = $tree->children($item, $fallbacks, true);
            if (1 === count($children)) $slides[] = $children[0];
            else $slides[] = $createBlock->createBlock('core/group', array('layout' => array('type' => 'default')), $children, $item);
        }
        $registry->register(self::class, $this->definition($registry->namespace()));
        $rootClasses = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'), self::MAX_SOURCE_ROOT_CLASSES);
        if (array() !== $rootClasses) $settings['sourcePresentationClasses'] = implode(' ', $rootClasses);
        // The saved dot count follows the actual slides, not a source-provided loop bound.
        $settings['slideCount'] = count($slides);
        return $this->carouselBlock($registry, $settings, $slides);
    }

    /**
     * Portable src-swap galleries expose a handful of live frame slots, not
     * one DOM node per slide. Their ordered sequence is the authored slide
     * collection; the offset-zero image is only an image template.
     *
     * @param array<int, string> $sequence
     * @param Closure(DOMElement): ?array<string, mixed> $convertImage
     * @return array<string, mixed>|null
     */
    private function srcSwapGallery(DOMElement $element, array $sequence, DOMElement $primary, Closure $convertImage, GeneratedBlockRegistry $registry): ?array
    {
        $slides = array();
        foreach ($sequence as $url) {
            $image = $primary->cloneNode(true);
            if (!$image instanceof DOMElement) return null;
            $image->setAttribute('src', $url);
            $image->removeAttribute('srcset');
            $image->removeAttribute('id');
            $image->removeAttribute(CaptureEvidence::GALLERY_SLOT);
            $slide = $convertImage($image);
            if (null === $slide || 'core/image' !== ($slide['blockName'] ?? null)) return null;
            $slides[] = $slide;
        }
        // Sanitize the borrowed markup before adding the carousel's own directives.
        $clean = SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($element), stripComments: true);
        if ('' === $clean) return null;
        $sourceDocument = HtmlSerialization::parseFragment($clean);
        $sourceRoot = $sourceDocument->documentElement;
        if (!$sourceRoot instanceof DOMElement) return null;
        foreach ($sourceRoot->getElementsByTagName('button') as $control) {
            if (!$control instanceof DOMElement) continue;
            $direction = trim($control->getAttribute(CaptureEvidence::GALLERY_DIRECTION));
            if (!in_array($direction, array('-1', '1'), true)) continue;
            $next = '1' === $direction;
            $control->setAttribute('data-carousel-' . ($next ? 'next' : 'previous'), 'true');
            $control->setAttribute('data-wp-on--click', $next ? 'actions.next' : 'actions.previous');
            $control->removeAttribute(CaptureEvidence::GALLERY_DIRECTION);
        }
        $sourceMarkup = '';
        foreach ($sourceRoot->childNodes as $child) $sourceMarkup .= $sourceDocument->saveHTML($child) ?: '';
        $sourceMarkup .= '<!-- blocks-engine-src-swap-sequence -->';
        $sourceIdentityAttributes = array();
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ('id' === $name || str_starts_with($name, 'data-') || str_starts_with($name, 'aria-')) {
                $safe = SourceDom::safeSourceAttribute($element, $name, $attribute->value);
                if (null !== $safe) $sourceIdentityAttributes[$name] = $safe;
            }
        }
        $sourceIdentityAttributes[CaptureEvidence::GALLERY_INDEX] = '0';
        $registry->register(self::class, $this->definition($registry->namespace()));
        $attributes = array(
            'ariaLabel' => trim(SourceDom::attr($element, 'aria-label')) ?: 'Carousel',
            'sourceIdentityAttributes' => $sourceIdentityAttributes,
            'sourcePresentationClasses' => implode(' ', SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'))),
            'srcSwapMarkup' => $sourceMarkup,
            'itemsPerView' => 1,
            'wrap' => true,
            'presentation' => 'src-swap',
            'slideCount' => count($slides),
            'initialSlide' => 0,
            'showDots' => false,
            'transitionStyle' => 'fade',
        );
        return $this->carouselBlock($registry, $attributes, $slides);
    }

    /** Whether the root, or an element between it and its richest list, names a carousel. */
    private function hasCarouselIdentityToList(DOMElement $element): bool
    {
        if ( $this->sourceElementClassifier->hasCarouselIdentity($element) ) {
            return true;
        }
        [$identityList] = $this->richestCarouselList($element);
        for ( $candidate = $identityList; $candidate instanceof DOMElement && $candidate !== $element; $candidate = $candidate->parentNode ) {
            if ( $this->sourceElementClassifier->hasCarouselIdentity($candidate) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the root's carousel controls name a previous and a next
     * direction, by metadata or by their visible label.
     *
     * @return array{0: bool, 1: bool}
     */
    private function navigationDirections(DOMElement $element): array
    {
        $hasPrevious = false;
        $hasNext = false;
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || ! $this->sourceElementClassifier->isCarouselControl($candidate, $element) ) {
                continue;
            }
            $capturedDirection = SourceDom::attr($candidate, CaptureEvidence::GALLERY_DIRECTION);
            if ( '-1' === $capturedDirection || '1' === $capturedDirection ) {
                $hasPrevious = $hasPrevious || '-1' === $capturedDirection;
                $hasNext = $hasNext || '1' === $capturedDirection;
                continue;
            }
            $metadataIdentity = strtolower((string) preg_replace(array('/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'), array('$1 $2', '$1 $2'), implode(' ', array(
                SourceDom::attr($candidate, 'aria-label'),
                SourceDom::attr($candidate, 'title'),
                SourceDom::attr($candidate, 'class'),
            ))));
            $text = strtolower(self::controlText($candidate));
            $identity = $metadataIdentity . ' ' . $text;
            $previous = false;
            $next = false;
            if ( 1 === preg_match('/(?:^|[^a-z0-9])(?:slide|item|carousel|gallery|prev|previous|next|nav[^a-z0-9]*arrow|arrow[^a-z0-9]*nav)(?:[^a-z0-9]|$)/', $metadataIdentity)
                || 1 === preg_match('/^(?:prev|previous|next)$/', $text)
            ) {
                $previous = 1 === preg_match('/(?:^|[^a-z])(?:prev|previous)(?:[^a-z]|$)/', $identity);
                $next = 1 === preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $identity);
            }
            if ( ! $previous && ! $next ) {
                // The localized and responsive testimonial fixtures lack direction evidence.
                $legacyControl = SourceDom::attr($candidate, 'data-testid');
                $previous = 'prevButton' === $legacyControl;
                $next = 'nextButton' === $legacyControl;
            }
            $hasPrevious = $hasPrevious || $previous;
            $hasNext = $hasNext || $next;
        }
        return array($hasPrevious, $hasNext);
    }

    /**
     * The slide list this root owns, its items, and the list found inside the
     * root itself; null when a smaller carousel or page region owns the list.
     * A root with too few local items borrows a richer list from a counterpart
     * sharing its carousel identity.
     *
     * @return array{0: DOMElement|null, 1: array<int, DOMElement>, 2: DOMElement|null}|null
     */
    private function ownedCarouselList(DOMElement $element): ?array
    {
        [$list, $items] = $this->richestCarouselList($element);
        if ( $this->sourceElementClassifier->hasCarouselIdentity($element) ) {
            [$outerList, $outerItems] = $this->outermostCarouselList($element);
            if ( $outerList instanceof DOMElement ) {
                $list = $outerList;
                $items = $outerItems;
            }
        }
        $localList = $list;
        // Let the smallest complete carousel own its list and controls. An
        // enclosing gallery section still converts its heading and other copy.
        if ( $list instanceof DOMElement ) {
            $rootControls = $this->allNavigationControls($element);
            for ( $owner = $list->parentNode; $owner instanceof DOMElement && $owner !== $element; $owner = $owner->parentNode ) {
                if ( $this->sourceElementClassifier->hasCarouselIdentity($owner) ) {
                    [$ownerList] = $this->outermostCarouselList($owner);
                    // An ancestor cannot promote a slide's nested media list
                    // into slides, even if controls exist elsewhere below it.
                    if ( $ownerList instanceof DOMElement && $ownerList !== $list && $this->containsNode($ownerList, $list) ) {
                        return null;
                    }
                }
                // A declared carousel may wrap its track and controls in a
                // neutral inner container. Keep that accessible root when it
                // owns no other authored content; otherwise defer as before.
                $declaredRoot = 'carousel' === strtolower(trim(SourceDom::attr($element, 'aria-roledescription')))
                    && ! $this->hasAuthoredContentOutside($element, $owner, $list, $items);
                if ( ! $declaredRoot && ( $this->containsNavigationPair($owner) || $this->carouselPaginationCount($owner) >= 2 || count($this->thumbnailPagerItems($owner, $list)) >= 2 ) ) {
                    return null;
                }
                // A lone previous or next control is still a complete carousel
                // when one inner owner holds it, the list and the carousel
                // identity. Converting the outer root would replace that
                // owner's authored siblings with slides, so let it own itself.
                if ( array() !== $rootControls
                    && $this->ownsCarouselIdentity($owner, $list)
                    && array() === array_filter($rootControls, fn(DOMElement $control): bool => ! $this->containsNode($owner, $control))
                    && $this->hasAuthoredContentOutside($element, $owner, $list, $items)
                ) {
                    return null;
                }
            }
            // Converting a root replaces everything in it with slides. When the
            // list and its controls sit inside a smaller owner and the root holds
            // other authored content, the root is a page region, not a carousel.
            // Text-less image links (thumbnail pagers) are not authored content,
            // so they never hold the owner open to the root.
            $owner = $this->commonAncestor(array_merge(
                array($list),
                $rootControls,
                array_filter(array($this->playbackToggleElement($element)))
            ));
            if ( $owner instanceof DOMElement && $owner !== $element && $this->containsNode($element, $owner)
                && ($this->hasAuthoredContentOutside($element, $owner, $list, $items)
                    || ($this->ownsCarouselIdentity($owner, $list) && $this->hasPaintedLayerAround($element, $owner)))
            ) {
                return null;
            }
        }
        if ( count($items) < 2 ) {
            $index = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DocumentReferenceIndex::forDocument($element->ownerDocument);
            $counterparts = null !== $index
                ? $index->elementsWithId(trim(SourceDom::attr($element, 'id')))
                : ($element->ownerDocument?->getElementsByTagName('*') ?? array());
            foreach ( $counterparts as $counterpart ) {
                if ( ! $counterpart instanceof DOMElement || $counterpart === $element || ! $this->sharesCarouselIdentity($element, $counterpart) ) {
                    continue;
                }
                [$candidateList, $candidateItems] = $this->richestCarouselList($counterpart);
                if ( count($candidateItems) > count($items) ) {
                    $list = $candidateList;
                    $items = $candidateItems;
                }
            }
        }
        return array($list, $items, $localList);
    }

    /**
     * Whether the slides move as a track or one at a time as a slideshow, and
     * which slide the source showed first.
     *
     * @param array<int, DOMElement> $items
     * @param array<int, DOMElement> $pagerItems
     * @param int $firstSlide The item shown first when no source state says otherwise.
     * @return array{0: string, 1: int, 2: int} Presentation, initial slide and the source's visible track slide count (0 when unknown).
     */
    private function slidePresentation(DOMElement $element, DOMElement $list, array $items, array $pagerItems, bool $capturedGallery, StyleResolver $styleResolver, int $firstSlide): array
    {
        $listIdentity = strtolower(implode(' ', array($list->tagName, SourceDom::attr($list, 'class'), SourceDom::attr($list, 'role'))));
        $rootIdentity = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', implode(' ', array($element->tagName, SourceDom::attr($element, 'id'), SourceDom::attr($element, 'class')))));
        $isTrackList = 1 === preg_match('/(?:^|[^a-z0-9])(?:track|rail|scroll(?:er)?|slider)(?:[^a-z0-9]|$)/', $listIdentity);
        $namedSlideshow = 1 === preg_match('/(?:^|[^a-z0-9])slideshow(?:[^a-z0-9]|$)/', $listIdentity . ' ' . $rootIdentity);
        $presentation = 'track';
        if ( ! $isTrackList && $this->sourceElementClassifier->isHomogeneousMediaSlideList($list) ) {
            $visible = 0;
            $hidden = 0;
            $active = 0;
            foreach ( $items as $item ) {
                $active += str_contains(' ' . strtolower(SourceDom::attr($item, 'class')) . ' ', ' active ') ? 1 : 0;
                $display = CssValueInspector::comparable((string) ($styleResolver->structuralPresentationDeclarations($item)['display'] ?? ''));
                if ( 'none' === $display ) {
                    ++$hidden;
                } elseif ( '' !== $display ) {
                    ++$visible;
                }
            }
            // A capture during a slide transition can expose both the outgoing
            // active frame and its incoming neighbour while the rest stay hidden.
            if ( (1 === $visible && count($items) - 1 === $hidden)
                || (1 === $active && $hidden > 0 && $hidden >= count($items) - 2 && $visible <= 2)
            ) {
                $presentation = 'slideshow';
            }
        }
        // Stacked frames: one item exposed, the rest hidden from assistive
        // technology, layered by z-index — one slide is on stage at a time.
        $exposed = array_filter($items, static fn (DOMElement $item): bool => 'true' !== strtolower(SourceDom::attr($item, 'aria-hidden')));
        if ( 1 < count($items) && 1 === count($exposed)
            && '' !== CssValueInspector::comparable((string) ($styleResolver->structuralPresentationDeclarations(reset($exposed))['z-index'] ?? ''))
        ) {
            $presentation = 'slideshow';
        }
        // Selecting a slide from a thumbnail means one slide is on stage.
        if ( 1 < count($pagerItems) ) {
            $presentation = 'slideshow';
        }
        $initialSlide = $firstSlide;
        // Cross-faded frames (FlexSlider's fade animation): every frame
        // declares its opacity and exactly one of them is opaque.
        $opaque = array();
        foreach ( $items as $index => $item ) {
            $opacity = CssValueInspector::comparable((string) ($styleResolver->structuralPresentationDeclarations($item)['opacity'] ?? ''));
            if ( '' === $opacity || ! is_numeric($opacity) ) {
                $opaque = array();
                break;
            }
            if ( 0.0 < (float) $opacity ) {
                $opaque[] = $index;
            }
        }
        if ( 1 < count($items) && 1 === count($opaque) ) {
            $presentation = 'slideshow';
            $initialSlide = $opaque[0];
        }
        // Several frames exposed together while the rest are hidden from
        // assistive technology is a multi-up track viewport, not a stage.
        $exposedTogether = count(array_filter($items, static fn (DOMElement $item): bool => 'false' === strtolower(trim(SourceDom::attr($item, 'aria-hidden')))));
        $stacked = $this->slidesShareOnePlace($items, $styleResolver);
        if ( $stacked ) {
            $presentation = 'slideshow';
        }
        $visibleCount = ! $stacked && 1 < $exposedTogether && count($exposed) === $exposedTogether && $exposedTogether < count($items) ? $exposedTogether : 0;
        if ( 0 === $visibleCount && count($exposed) < count($items) ) {
            $visibleCount = $this->translatedTrackWindowCount($element, $list, array_values($exposed), count($items), $styleResolver);
        }
        // A slideshow name (a `__slideshow-holder` wrapper around a track) is
        // only a hint; a measured multi-up track window outweighs it.
        if ( $namedSlideshow && 0 === $visibleCount ) {
            $presentation = 'slideshow';
        }
        foreach ( $items as $index => $item ) {
            if ( '' !== SourceDom::attr($item, 'data-slideshow-slide')
                || (0 === $visibleCount && ($item->hasAttribute(CaptureEvidence::CAPTURED_SLIDE)
                    || (! $isTrackList && '' !== SourceDom::attr($item, 'aria-hidden'))))
            ) {
                $presentation = 'slideshow';
            }
            if ( ('slideshow' === $presentation && 'false' === strtolower(trim(SourceDom::attr($item, 'aria-hidden')))) || str_contains(' ' . strtolower(SourceDom::attr($item, 'class')) . ' ', ' active ') ) {
                $initialSlide = $index;
            }
        }
        if ( $stacked ) {
            $shown = array_filter($items, fn (DOMElement $item): bool => ! $this->slideMediaIsTransparent($item, $styleResolver));
            $initialSlide = array_key_first($shown) ?? $firstSlide;
        }
        if ($capturedGallery) {
            $presentation = 'slideshow';
            $initialSlide = min(count($items) - 1, max(0, (int) $list->getAttribute(CaptureEvidence::GALLERY_INITIAL)));
        }
        return array($presentation, $initialSlide, 'track' === $presentation ? $visibleCount : 0);
    }

    /**
     * Show the slides a one-at-a-time slideshow keeps out of the page until
     * their turn. The block pages its slides itself and counts only the ones
     * that have a box. Hidden content inside a slide stays hidden.
     *
     * @param array<int, DOMElement> $items
     * @return int|null The position of the one slide the source shows, or null when it is no such slideshow.
     */
    private function revealWaitingSlides(array $items, StyleResolver $styleResolver): ?int
    {
        $items = array_values($items);
        $displays = array_map(static fn (DOMElement $item): string => $item->hasAttribute('hidden')
            ? 'none'
            : CssValueInspector::declared($styleResolver->structuralPresentationDeclarations($item), 'display'), $items);
        $shown = array_keys(array_filter($displays, static fn (string $display): bool => 'none' !== $display));
        if ( 1 !== count($shown) || 2 > count($items) ) {
            return null;
        }
        foreach ( $items as $index => $item ) {
            if ( $index === $shown[0] ) {
                continue;
            }
            $item->removeAttribute('hidden');
            if ( 'none' !== CssValueInspector::declared($styleResolver->structuralPresentationDeclarations($item), 'display') ) {
                continue;
            }
            $declarations = SourceDeclarations::parse($item->getAttribute('style'));
            $declarations['display'] = $displays[$shown[0]] ?: 'block';
            $item->setAttribute('style', $styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
        }

        return $shown[0];
    }

    /**
     * Whether every slide's box fills the same place: absolutely positioned at
     * the top left of one shared box and as wide as it. Only one can be seen,
     * whatever the slides say to assistive technology.
     *
     * @param array<int, DOMElement> $items
     */
    private function slidesShareOnePlace(array $items, StyleResolver $styleResolver): bool
    {
        foreach ( $items as $item ) {
            for ( $box = $item; ; $box = $children[0] ) {
                $style = $styleResolver->structuralPresentationDeclarations($box);
                // A moved slide has a place of its own.
                foreach ( array( 'transform', 'translate' ) as $move ) {
                    if ( ! in_array(CssValueInspector::declared($style, $move), array( '', 'none' ), true) ) {
                        return false;
                    }
                }
                $position = CssValueInspector::declared($style, 'position');
                $children = SourceDom::elementElementChildren($box);
                if ( ! in_array($position, array( '', 'static' ), true) || 1 !== count($children) ) {
                    break;
                }
            }
            $inset = preg_split('/\s+/', CssValueInspector::declared($style, 'inset')) ?: array();
            $top   = CssValueInspector::declared($style, 'top');
            $left  = CssValueInspector::declared($style, 'left');
            $place = ('' !== $top ? $top : ($inset[0] ?? '')) . ' ' . ('' !== $left ? $left : ($inset[3] ?? $inset[1] ?? $inset[0] ?? ''));
            if ( 'absolute' !== $position || '100%' !== CssValueInspector::declared($style, 'width') || 1 !== preg_match('/^0(?:px|%)? 0(?:px|%)?$/', $place) ) {
                return false;
            }
        }

        return 1 < count($items);
    }

    /**
     * A flattened slide keeps the place its image had in the boxes between
     * them, such as the margin that centres it in the stage.
     */
    private function withDroppedBoxOffsets(array $imageBlock, DOMElement $image, DOMElement $item, StyleResolver $styleResolver, SourceBlockCreator $createBlock): array
    {
        $offsets = array();
        for ( $box = $image->parentNode; $box instanceof DOMElement; $box = $box->parentNode ) {
            $style = $styleResolver->structuralPresentationDeclarations($box);
            foreach ( array( 'top', 'left' ) as $side ) {
                if ( 1 === preg_match('/^([0-9.]+)px$/', CssValueInspector::declared($style, 'margin-' . $side), $match) && 0.0 < (float) $match[1] ) {
                    $offsets[$side] = ($offsets[$side] ?? 0.0) + (float) $match[1];
                }
            }
            if ( $box->isSameNode($item) ) {
                break;
            }
        }
        if ( array() === $offsets ) {
            return $imageBlock;
        }
        $attributes = $imageBlock['attrs'];
        $attributes['style']['spacing']['margin'] = array_map(static fn (float $offset): string => $offset . 'px', $offsets) + ($attributes['style']['spacing']['margin'] ?? array());
        // The offset is the room a filling stage leaves around the image, so the image keeps its own height.
        $attributes['height'] = 'auto';

        return $createBlock->createBlock('core/image', $attributes, array(), $image);
    }

    /** Whether the slide's image is inside a box the source fades out. */
    private function slideMediaIsTransparent(DOMElement $item, StyleResolver $styleResolver): bool
    {
        for ( $box = $item->getElementsByTagName('img')->item(0); $box instanceof DOMElement; $box = $box->parentNode ) {
            $opacity = $styleResolver->authorViewport->atViewport($box, array( 'opacity' ), 1440)['opacity'] ?? '';
            if ( is_numeric($opacity) && 0.0 === (float) $opacity ) {
                return true;
            }
            if ( $box->isSameNode($item) ) {
                break;
            }
        }

        return false;
    }

    /**
     * The slides per view a capture measured at each width, widest first.
     * Evidence that is not a complete list of possible views is ignored.
     * `states` names the slide classes in effect at that width that move with
     * the window; a capture without any leaves it out.
     *
     * @return list<array{width: int, framesPerView: int, start: int, states?: list<string>}>
     */
    private function capturedTrackViews(DOMElement $list, int $slideCount): array
    {
        $captured = json_decode($list->getAttribute(CaptureEvidence::CAROUSEL_VIEWS), true);
        if ( ! is_array($captured) ) {
            return array();
        }
        $views = array();
        foreach ( $captured as $view ) {
            $width = is_array($view) ? ($view['width'] ?? null) : null;
            $visible = is_array($view) ? ($view['framesPerView'] ?? null) : null;
            $start = is_array($view) ? ($view['start'] ?? 0) : null;
            if ( ! is_int($width) || $width < 1 || ! is_int($visible) || $visible < 1 || $visible > min(6, $slideCount) || ! is_int($start) || $start < 0 || $start >= $slideCount ) {
                return array();
            }
            $views[$width] = array('width' => $width, 'framesPerView' => $visible, 'start' => $start);
            $states = is_array($view['states'] ?? null) ? $view['states'] : array();
            $states = array_values(array_filter($states, static fn(mixed $state): bool => is_string($state) && 1 === preg_match('/^[^\s"\'<>&]{1,200}$/D', $state)));
            if ( array() !== $states ) $views[$width]['states'] = $states;
        }
        krsort($views);
        return array_values($views);
    }

    /**
     * Size the track's slides for each captured width through the generated
     * stylesheet, which both canvases load, so the count is right before any
     * script runs.
     *
     * @param non-empty-list<array{width: int, framesPerView: int, start: int, states?: list<string>}> $views
     * @return string The root class the rules are scoped to.
     */
    private function recordCapturedTrackViews(array $views, DOMElement $element, HtmlTransformerSession $session): string
    {
        $class = 'blocks-engine-authored-carousel--views';
        foreach ( $views as $view ) {
            $class .= '-' . $view['width'] . 'x' . $view['framesPerView'];
        }
        foreach ( $views as $index => $view ) {
            $conditions = array();
            if ( $index < count($views) - 1 ) $conditions[] = '(min-width:' . $view['width'] . 'px)';
            if ( 0 < $index ) $conditions[] = '(max-width:' . ($views[$index - 1]['width'] - 1) . 'px)';
            $gaps = $view['framesPerView'] - 1;
            $session->sourceTargetProjectionState()->record(
                SourceDom::elementSelector($element),
                '.blocks-engine-authored-carousel.' . $class . ' .blocks-engine-authored-carousel__track',
                'grid-auto-columns:' . (0 === $gaps ? '100%' : 'calc((100% - ' . $gaps . '*var(--blocks-engine-carousel-gap))/' . $view['framesPerView'] . ')'),
                array() === $conditions ? array() : array('@media ' . implode(' and ', $conditions))
            );
        }
        return $class;
    }

    /**
     * The original slide a looping track's resting window opens on: its first
     * slide not hidden from assistive technology, a copy standing for its
     * original.
     *
     * @param array<DOMElement> $sourceItems Slides and their copies, in source order.
     */
    private function loopWindowStart(array $sourceItems, int $firstOriginal, int $originalCount): int
    {
        foreach ( array_values($sourceItems) as $index => $item ) {
            if ( 'false' === strtolower(trim(SourceDom::attr($item, 'aria-hidden'))) ) {
                return (($index - $firstOriginal) % $originalCount + $originalCount) % $originalCount;
            }
        }
        return 0;
    }

    /**
     * How many exposed slides a translated track window shows. Slides that
     * are not hidden from assistive technology, while their siblings are,
     * form the rendered window; each sits at an effective horizontal translate
     * on one regular pitch, and the window starts at offset zero. Offsets
     * inside the clipping holder are on view. Without a measured holder, a
     * leading buffer (slides at negative offsets) is mirrored by the same
     * number of trailing buffer slides past the window's end.
     *
     * A rotating track parks recycled slides at a far sentinel offset (well
     * beyond every slide's pitch from the window origin). A parked slide that
     * is still exposed is not part of the measured window; it stands in for
     * the trailing buffer slide it is being recycled into.
     *
     * @param list<DOMElement> $exposed
     * @return int The visible slide count, or 0 when the geometry is not a regular track window.
     */
    private function translatedTrackWindowCount(DOMElement $element, DOMElement $list, array $exposed, int $slideCount, StyleResolver $styleResolver): int
    {
        if ( count($exposed) < 2 ) {
            return 0;
        }
        $offsets = array();
        foreach ( $exposed as $item ) {
            // The structural allow-list omits transforms. Read the full author
            // cascade so capture fluid rules (including !important) and inline
            // positions resolve by the same rules as the rendered source.
            $transform = CssValueInspector::declared($styleResolver->authorViewport->reference($item, array('transform')), 'transform');
            if ( 1 !== preg_match('/^translate(?:3d|x)?\(\s*(-?\d+(?:\.\d+)?)px(?:\s*,\s*-?0(?:\.0+)?(?:px)?){0,2}\s*\)$/D', trim($transform), $match) ) {
                return 0;
            }
            $offsets[] = (float) $match[1];
        }
        sort($offsets);
        $count = $this->translatedOffsetWindowCount($element, $list, $offsets, $slideCount);
        if ( $count > 0 ) {
            return $count;
        }
        // A capture can catch one recycled slide overlapping the window or
        // moving between slots. Ignore that position only when at least three
        // remaining positions independently establish a regular origin window.
        if ( count($offsets) >= 4 ) {
            foreach ( array_keys($offsets) as $index ) {
                $remaining = $offsets;
                array_splice($remaining, $index, 1);
                $count = $this->translatedOffsetWindowCount($element, $list, $remaining, $slideCount);
                if ( $count >= 3 ) {
                    return $count;
                }
            }
        }
        return 0;
    }

    /**
     * Measure a sorted set of translated slide positions, excluding parked buffers.
     *
     * @param list<float> $offsets
     */
    private function translatedOffsetWindowCount(DOMElement $element, DOMElement $list, array $offsets, int $slideCount): int
    {
        $pitch = 0.0;
        foreach ( $offsets as $index => $offset ) {
            $gap = $index > 0 ? $offset - $offsets[$index - 1] : 0.0;
            if ( $gap >= 1.0 && (0.0 === $pitch || $gap < $pitch) ) {
                $pitch = $gap;
            }
        }
        if ( $pitch < 1.0 ) {
            return 0;
        }
        $reach = max($slideCount, count($offsets)) * $pitch;
        $placed = array_values(array_filter($offsets, static fn (float $offset): bool => abs($offset) <= $reach));
        $parked = count($offsets) - count($placed);
        $offsets = $placed;
        if ( count($offsets) < 2 ) {
            return 0;
        }
        $hasOrigin = false;
        foreach ( $offsets as $index => $offset ) {
            $hasOrigin = $hasOrigin || abs($offset) < 1.0;
            if ( $index > 0 && abs($offset - $offsets[$index - 1] - $pitch) > 1.0 ) {
                return 0;
            }
        }
        if ( ! $hasOrigin ) {
            return 0;
        }
        $holderWidth = 0.0;
        for ( $node = $list; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 1 === preg_match('/^(\d+(?:\.\d+)?)px$/D', trim(strtolower(SourceDeclarations::inline($node)['width'] ?? '')), $width) ) {
                $holderWidth = (float) $width[1];
                break;
            }
            if ( $node === $element ) {
                break;
            }
        }
        $leading = count(array_filter($offsets, static fn (float $offset): bool => $offset < 0.0));
        // Parked slides can replace trailing buffers only when a matching
        // leading buffer exists. An exposed parked slide without that buffer
        // is recycled offstage, not an additional visible slot.
        $inView = $holderWidth > 0.0
            ? count(array_filter($offsets, static fn (float $offset): bool => $offset >= 0.0 && $offset < $holderWidth))
            : count($offsets) + min($parked, $leading) - 2 * $leading;

        return $inView >= 2 ? $inView : 0;
    }

    /** Whether any element selects a slide by its numeric index. */
    private function hasSlideIndexControl(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement ) {
                continue;
            }
            foreach ( self::SLIDE_INDEX_ATTRIBUTES as $attribute ) {
                if ( ctype_digit(trim(SourceDom::attr($candidate, $attribute))) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The slide transition and autoplay interval, in milliseconds, read from
     * the slides' and their descendants' animation durations.
     *
     * @param array<int, DOMElement> $items
     * @return array{0: int, 1: int}
     */
    private function slideTimings(array $items): array
    {
        $durationMilliseconds = static function (string $value): int {
            if ( 1 !== preg_match('/^([0-9]+(?:\.[0-9]+)?)(ms|s)$/', strtolower(trim($value)), $matches) ) {
                return 0;
            }
            $milliseconds = (float) $matches[1] * ('s' === $matches[2] ? 1000 : 1);
            return (int) round($milliseconds);
        };
        $transitionDuration = 0;
        $autoplayInterval = 0;
        foreach ( $items as $item ) {
            $transitionDuration = max($transitionDuration, $durationMilliseconds((string) (SourceDeclarations::parse(SourceDom::attr($item, 'style'))['animation-duration'] ?? '')));
            foreach ( $item->getElementsByTagName('*') as $descendant ) {
                if ( ! $descendant instanceof DOMElement ) {
                    continue;
                }
                $autoplayInterval = max($autoplayInterval, $durationMilliseconds((string) (SourceDeclarations::parse(SourceDom::attr($descendant, 'style'))['animation-duration'] ?? '')));
            }
        }
        if ( $autoplayInterval <= $transitionDuration ) {
            $autoplayInterval = 0;
        }
        if ( 0 === $transitionDuration ) {
            $transitionDuration = 300;
        }
        return array($transitionDuration, $autoplayInterval);
    }

    /**
     * The autoplay interval the source declares on the carousel itself, in
     * milliseconds: `data-autoplay="true"` with its `data-delay`. Autoplay
     * without a readable delay, or with a limit after which the source stops
     * advancing, stays held rather than guessed.
     */
    private function declaredAutoplayInterval(DOMElement $element): int
    {
        if ( 'true' !== strtolower(trim(SourceDom::attr($element, 'data-autoplay'))) || 0 < (int) SourceDom::attr($element, 'data-autoplay-limit') ) {
            return 0;
        }
        $delay = trim(SourceDom::attr($element, 'data-delay'));
        return 1 === preg_match('/^[1-9][0-9]{2,5}$/D', $delay) ? (int) $delay : 0;
    }

    /**
     * The stage's positioning, pixel height, minimum height, and whether the
     * root bleeds past its container.
     *
     * @param array<string, mixed> $geometryDeclarations
     * @return array{0: bool, 1: int, 2: string, 3: bool}
     */
    private function stageGeometry(DOMElement $element, array $geometryDeclarations, StyleResolver $styleResolver): array
    {
        $listHeight = (string) ($geometryDeclarations['height'] ?? '');
        $rootHeight = (string) ($styleResolver->structuralPresentationDeclarations($element)['height'] ?? '');
        $positionedStage = 'absolute' === trim((string) ($geometryDeclarations['position'] ?? ''))
            && 1 === preg_match('/^[0-9]+(?:\.[0-9]+)?%$/D', trim($listHeight))
            && '' !== $this->safeCssDimension($rootHeight);
        $height = 1 === preg_match('/^[0-9]+(?:\.[0-9]+)?px$/', trim($listHeight)) ? $listHeight : $rootHeight;
        $viewportHeight = 1 === preg_match('/^([0-9]+(?:\.[0-9]+)?)px$/', trim($height), $heightMatch) ? (int) round((float) $heightMatch[1]) : 0;
        // A root that only reaches its rendered size through its minimum (a
        // framework default height raised by an authored min-height) sizes the
        // stage the same way.
        $stageMinHeight = $this->safeCssDimension((string) ($geometryDeclarations['min-height'] ?? ''))
            ?: $this->safeCssDimension((string) ($styleResolver->structuralPresentationDeclarations($element)['min-height'] ?? ''));
        $rootDeclarations = SourceDeclarations::parse(SourceDom::attr($element, 'style'));
        $rootWidth = strtolower((string) preg_replace('/\s+/', '', (string) ($rootDeclarations['width'] ?? '')));
        $fullBleed = ('100vw' === $rootWidth || 1 === preg_match('/^[0-9]+(?:\.[0-9]+)?px$/', $rootWidth))
            && 1 === preg_match('/^-\s*(?:[0-9]+|[0-9]*\.[0-9]+)(?:px|rem|em|%)$/', strtolower(trim((string) ($rootDeclarations['left'] ?? ''))));
        return array($positionedStage, $viewportHeight, $stageMinHeight, $fullBleed);
    }

    /**
     * Whether the source track fills a sized carousel root, through a full
     * percentage height or by growing along the root's flex column, with a
     * size its items either fill or, out of flow, leave as its only size, so
     * the inserted stage wrappers must keep that chain instead of collapsing
     * to the slide's natural ratio or to nothing.
     *
     * @param array<string, mixed> $geometryDeclarations
     * @param array<int, DOMElement> $items
     */
    private function stageFillsRoot(DOMElement $element, DOMElement $geometryList, array $geometryDeclarations, array $items, StyleResolver $styleResolver): bool
    {
        $rootDeclarations = $styleResolver->structuralPresentationDeclarations($element);
        if ( array() === $items || '' === $this->safeCssDimension(CssValueInspector::declared($rootDeclarations, 'height')) ) {
            return false;
        }
        // A track that grows in the root's flex column fills the root's free
        // height, as height:100% would.
        $flex = CssValueInspector::declared($geometryDeclarations, 'flex');
        $grow = CssValueInspector::declared($geometryDeclarations, 'flex-grow') ?: (string) (SourceDom::tokens($flex)[0] ?? '');
        $growsInRootColumn = $element->isSameNode($geometryList->parentNode)
            && CssValueInspector::isFlexColumn($rootDeclarations)
            && ( 'auto' === $flex || ( is_numeric($grow) && 0 < (float) $grow ) );
        // Slides stacked out of flow leave their track without a height. The
        // box around it is then the one that fills the root.
        $filling = $geometryList->parentNode instanceof DOMElement && ! $element->isSameNode($geometryList) && $this->slidesShareOnePlace($items, $styleResolver)
            ? $styleResolver->structuralPresentationDeclarations($geometryList->parentNode)
            : $geometryDeclarations;
        if ( ! $growsInRootColumn && '100%' !== CssValueInspector::declared($filling, 'height') ) {
            return false;
        }
        foreach ( $filling === $geometryDeclarations ? $items : array() as $item ) {
            $declarations = $styleResolver->structuralPresentationDeclarations($item);
            // An out-of-flow slide adds no height to the track, so the track's
            // percentage height is its only size, as with a filling slide.
            if ( '100%' !== CssValueInspector::declared($declarations, 'height')
                && ! in_array(CssValueInspector::declared($declarations, 'position'), array('absolute', 'fixed'), true)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Each thumbnail selects the slide at its own index, so a pager that does
     * not line up with the captured slides is not a usable selector.
     *
     * @param array<int, DOMElement> $pagerItems
     * @return array<int, array{url: string, alt: string}>
     */
    private function thumbnails(array $pagerItems, int $slideCount): array
    {
        $thumbnails = array();
        foreach ( array_slice($pagerItems, 0, $slideCount) as $pagerItem ) {
            $thumbnailImage = $pagerItem->getElementsByTagName('img')->item(0);
            $url = $thumbnailImage instanceof DOMElement ? trim(SourceDom::attr($thumbnailImage, 'src')) : '';
            if ( '' === $url ) {
                continue;
            }
            $thumbnails[] = array('url' => $url, 'alt' => trim(SourceDom::attr($thumbnailImage, 'alt')));
        }
        return count($thumbnails) < 2 || count($thumbnails) !== $slideCount ? array() : $thumbnails;
    }

    /**
     * The thumbnail rail's item width, gap between thumbnails, and gap to the
     * stage, kept only when each resolves to a plain length.
     *
     * @param array<int, DOMElement> $pagerItems
     * @return array<string, string>
     */
    private function thumbnailGeometry(array $pagerItems, string $thumbnailPosition, DOMElement $geometryList, StyleResolver $styleResolver): array
    {
        $thumbnailGeometry = array();
        $pagerRoot = $this->commonAncestor($pagerItems);
        $layoutRoot = $pagerRoot instanceof DOMElement ? $this->commonAncestor(array($pagerRoot, $geometryList)) : null;
        foreach (array('thumbnailWidth' => array($pagerItems[0], 'width'), 'thumbnailGap' => array($pagerRoot, in_array($thumbnailPosition, array('left', 'right'), true) ? 'row-gap' : 'column-gap'), 'stageGap' => array($layoutRoot, in_array($thumbnailPosition, array('left', 'right'), true) ? 'column-gap' : 'row-gap')) as $name => [$target, $property]) {
            if (!$target instanceof DOMElement) continue;
            $declarations = $styleResolver->structuralPresentationDeclarations($target);
            $value = $styleResolver->customProperties->resolveCascaded((string) ($declarations[$property] ?? ($property !== 'width' ? ($declarations['gap'] ?? '') : '')), $target);
            if (preg_match('/^[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%)$/D', trim($value))) $thumbnailGeometry[$name] = trim($value);
        }
        return $thumbnailGeometry;
    }

    /**
     * Record the widest breakpoint below which the source hid its thumbnail
     * rail, and the generated rules that hide it there.
     *
     * @param array<string, int|string> $thumbnailGeometry
     * @param array<int, DOMElement> $pagerItems
     * @return array<string, int|string>
     */
    private function thumbnailVisibility(array $thumbnailGeometry, array $pagerItems, DOMElement $element, StyleResolver $styleResolver, HtmlTransformerSession $session): array
    {
        for ( $node = $this->commonAncestor($pagerItems); $node instanceof DOMElement && ! $node->isSameNode($element); $node = $node->parentNode ) {
            $breakpoint = $styleResolver->conditionalStyle()->displayHiddenBelow($node);
            if ( null !== $breakpoint ) {
                $thumbnailGeometry['thumbnailsHiddenBelow'] = max($thumbnailGeometry['thumbnailsHiddenBelow'] ?? 0, $breakpoint);
            }
        }
        if ( 0 < ($thumbnailGeometry['thumbnailsHiddenBelow'] ?? 0) ) {
            // Saved markup carries only the breakpoint attribute; the rule goes
            // through the generated stylesheet, which both canvases load.
            $hiddenBelow = (int) $thumbnailGeometry['thumbnailsHiddenBelow'];
            $root = '.blocks-engine-authored-carousel[data-carousel-thumbnails-hidden-below="' . $hiddenBelow . '"]';
            foreach ( self::THUMBNAIL_VISIBILITY_RULES as $suffix => $declarations ) {
                $session->sourceTargetProjectionState()->record(SourceDom::elementSelector($element), $root . $suffix, $declarations, array('@media (max-width:' . ($hiddenBelow - 1) . 'px)'));
            }
        }
        return $thumbnailGeometry;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<int, array<string, mixed>> $slides
     * @return array<string, mixed>
     */
    private function carouselBlock(GeneratedBlockRegistry $registry, array $attributes, array $slides): array
    {
        $shell = $this->shell($attributes);
        return array(
            'blockName' => $registry->blockName(self::LOCAL_NAME),
            'attrs' => $attributes,
            'innerBlocks' => $slides,
            'innerHTML' => $shell['opening'] . $shell['closing'],
            'innerContent' => array_merge(array($shell['opening']), array_fill(0, count($slides), null), array($shell['closing'])),
        );
    }

    /**
     * Whether the source shipped its own playback affordance.
     *
     * A slideshow that can run on its own offers a way to start and stop it, and
     * that pair is what distinguishes real playback from a decorative label. The
     * accessible names carry the meaning, so no builder markup is named.
     */
    private function hasPlaybackToggle(DOMElement $root): bool
    {
        return $this->playbackToggleElement($root) instanceof DOMElement;
    }

    /** A control's text, with an arrow that stands alone read as the direction it points in. */
    private static function controlText(DOMElement $control): string
    {
        $text = trim((string) $control->textContent);

        return match ( str_replace(array("\u{FE0E}", "\u{FE0F}"), "", $text) ) {
            '←', '‹', '«', '❮', '◀', '<' => 'previous',
            '→', '›', '»', '❯', '▶', '>' => 'next',
            default => $text,
        };
    }

    /** @return array{previous: ?DOMElement, next: ?DOMElement} */
    private function navigationControls(DOMElement $root): array
    {
        $controls = array('previous' => null, 'next' => null);
        foreach ($root->getElementsByTagName('*') as $candidate) {
            if (!$candidate instanceof DOMElement || !$this->sourceElementClassifier->isCarouselControl($candidate, $root)) {
                continue;
            }
            $identity = strtolower(implode(' ', array(SourceDom::attr($candidate, 'aria-label'), SourceDom::attr($candidate, 'class'), self::controlText($candidate))));
            if (preg_match('/(?:^|[^a-z])(?:previous|prev)(?:[^a-z]|$)/', $identity)) {
                $controls['previous'] ??= $candidate;
            } elseif (preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $identity)) {
                $controls['next'] ??= $candidate;
            }
        }
        return $controls;
    }

    /** @return list<DOMElement> */
    private function allNavigationControls(DOMElement $root): array
    {
        $controls = array();
        foreach ($root->getElementsByTagName('*') as $candidate) {
            if (!$candidate instanceof DOMElement || !$this->sourceElementClassifier->isCarouselControl($candidate, $root)) {
                continue;
            }
            $identity = strtolower(implode(' ', array(SourceDom::attr($candidate, 'aria-label'), SourceDom::attr($candidate, 'title'), SourceDom::attr($candidate, 'class'), self::controlText($candidate))));
            if (preg_match('/(?:^|[^a-z])(?:previous|prev)(?:[^a-z]|$)/', $identity) || preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $identity)) {
                $controls[] = $candidate;
            }
        }
        return $controls;
    }

    private function sourceControlTopology(DOMElement $root, StyleResolver $styleResolver, bool $capturedFrames): string
    {
        $previous = array();
        $next = array();
        foreach ($root->getElementsByTagName('*') as $candidate) {
            if (!$candidate instanceof DOMElement || !$this->sourceElementClassifier->isCarouselControl($candidate, $root)) {
                continue;
            }
            $identity = strtolower(implode(' ', array(SourceDom::attr($candidate, 'aria-label'), SourceDom::attr($candidate, 'title'), SourceDom::attr($candidate, 'class'), self::controlText($candidate))));
            if (preg_match('/(?:^|[^a-z])(?:previous|prev)(?:[^a-z]|$)/', $identity)) {
                $previous[] = $candidate;
            } elseif (preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $identity)) {
                $next[] = $candidate;
            }
        }
        $groups = array();
        foreach ($previous as $previousControl) {
            foreach ($next as $nextControl) {
                $container = $this->navigationControlContainer($previousControl, $nextControl);
                if (!$container instanceof DOMElement) {
                    continue;
                }
                $key = spl_object_id($container);
                if (isset($groups[$key])) {
                    continue;
                }
                $mappedControls = array();
                foreach (array_merge($previous, $next) as $sourceControl) {
                    if (!$this->containsNode($container, $sourceControl)) {
                        continue;
                    }
                    $sourceIdentity = strtolower(implode(' ', array(SourceDom::attr($sourceControl, 'aria-label'), SourceDom::attr($sourceControl, 'title'), SourceDom::attr($sourceControl, 'class'), self::controlText($sourceControl))));
                    $mappedControls[spl_object_id($sourceControl)] = array('element' => $sourceControl, 'next' => 1 === preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $sourceIdentity));
                }
                $groups[$key] = array(
                    'root' => $container,
                    'controls' => $mappedControls,
                );
            }
        }
        if (array() === $groups) {
            return '';
        }
        $groups = array_merge($this->splitControlPairSegments($root, $previous, $next, $groups), array_values($groups));
        $order = array();
        foreach ($root->getElementsByTagName('*') as $index => $node) {
            $order[spl_object_id($node)] = $index;
        }
        usort($groups, static fn (array $left, array $right): int => ($order[spl_object_id($left['root'])] ?? 0) <=> ($order[spl_object_id($right['root'])] ?? 0));
        $markup = '';
        foreach ($groups as $group) {
            $markup .= $this->serializeControlTopologyNode($group['root'], $group['controls'], $styleResolver, $capturedFrames);
        }
        return $markup;
    }

    /**
     * A breakpoint copy of the previous/next pair whose arrows sit in
     * separate side wrappers (one each side of the slides) has no container
     * of its own, so it joins no control group. Each of those arrows keeps
     * its own outermost wrapper that holds no other control and no slide
     * content, beside the grouped pair, so the copy that shows at this
     * breakpoint still steps the track.
     *
     * @param list<DOMElement> $previous
     * @param list<DOMElement> $next
     * @param array<int, array{root: DOMElement, controls: array<int, array{element: DOMElement, next: bool}>}> $groups
     * @return list<array{root: DOMElement, controls: array<int, array{element: DOMElement, next: bool}>}>
     */
    private function splitControlPairSegments(DOMElement $root, array $previous, array $next, array $groups): array
    {
        $grouped = static function (DOMElement $control) use ($groups): bool {
            foreach ($groups as $group) {
                if (isset($group['controls'][spl_object_id($control)])) {
                    return true;
                }
            }
            return false;
        };
        $loosePrevious = array_values(array_filter($previous, static fn (DOMElement $control): bool => !$grouped($control)));
        $looseNext = array_values(array_filter($next, static fn (DOMElement $control): bool => !$grouped($control)));
        if (1 !== count($loosePrevious) || 1 !== count($looseNext)) {
            return array();
        }
        $controls = array_merge($previous, $next);
        $segments = array();
        foreach (array(array($loosePrevious[0], false), array($looseNext[0], true)) as [$control, $isNext]) {
            $wrapper = $control;
            for ($parent = $control->parentNode; $parent instanceof DOMElement && $parent !== $root; $parent = $parent->parentNode) {
                if (0 < $parent->getElementsByTagName('img')->length || 0 < $parent->getElementsByTagName('li')->length) {
                    break;
                }
                foreach ($controls as $other) {
                    if ($other !== $control && $this->containsNode($parent, $other)) {
                        break 2;
                    }
                }
                $wrapper = $parent;
            }
            $segments[] = array(
                'root' => $wrapper,
                'controls' => array(spl_object_id($control) => array('element' => $control, 'next' => $isNext)),
            );
        }
        return $segments;
    }

    /** @param array<int, array{element: DOMElement, next: bool}> $controls */
    private function serializeControlTopologyNode(DOMElement $element, array $controls, StyleResolver $styleResolver, bool $capturedFrames): string
    {
        $key = spl_object_id($element);
        if (isset($controls[$key])) {
            $control = $controls[$key]['element'];
            $class = $this->sourceClassTokens(SourceDom::attr($control, 'class'), $control, $styleResolver);
            $visual = $this->sourceControlVisual($control, $styleResolver);
            $authoredButton = $capturedFrames && 'button' === strtolower($control->tagName)
                && ('' !== $visual || $this->sourcePaintsControlArtwork($control, $styleResolver));
            if ($authoredButton) $class[] = 'blocks-engine-authored-carousel__control--captured';
            if ($authoredButton || $this->sourcePaintsControlArtwork($control, $styleResolver)) $class[] = self::SOURCE_PAINTED_CONTROL_CLASS;
            $direction = $controls[$key]['next'];
            $presentation = $authoredButton ? SourceDeclarations::inline($control) : $this->resolvedControlPresentation($control, $styleResolver);
            $markup = $this->navigationButtonMarkup($direction, implode(' ', $class), $visual, $presentation, $control);
            return $authoredButton ? substr_replace($markup, ' data-carousel-source-control="true"', strlen('<button'), 0) : $markup;
        }
        $tag = strtolower($element->tagName);
        if (!in_array($tag, array('div', 'span', 'nav', 'ul', 'ol', 'li', 'section'), true)) {
            return '';
        }
        $attributes = '';
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ('class' !== $name && 'id' !== $name && 'role' !== $name && !str_starts_with($name, 'aria-') && !str_starts_with($name, 'data-') && 'style' !== $name) {
                continue;
            }
            if (str_starts_with($name, 'data-wp-')) {
                continue;
            }
            $value = $attribute->value;
            if ('class' === $name) {
                $value = implode(' ', $this->sourceClassTokens($value, $element, $styleResolver));
            }
            if ('style' === $name) {
                $value = $this->safeInlineStyle($value);
                if ('' === $value) {
                    continue;
                }
            }
            $attributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $contents = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $contents .= $this->serializeControlTopologyNode($child, $controls, $styleResolver, $capturedFrames);
            }
        }
        return '<' . $tag . $attributes . '>' . $contents . '</' . $tag . '>';
    }

    /**
     * Keep compiled style hooks when rebuilding controls and their wrappers;
     * other transformer classes belong to the replaced component, not its source presentation.
     *
     * @return list<string>
     */
    private function sourceClassTokens(string $classes, DOMElement $element, StyleResolver $styleResolver): array
    {
        return array_values(array_unique(array_merge(
            array_values(array_filter(SourceDom::boundedClassTokens($classes), static fn (string $class): bool => !str_starts_with($class, 'blocks-engine-') || str_starts_with($class, 'blocks-engine-attribute-'))),
            $styleResolver->sourceAttributeSelectorMarkers($element)
        )));
    }

    /**
     * A rebuilt element's source classes plus the projection markers the
     * engine allocated for its source path, the identity any other emitted
     * source element carries, so scoped author rules projected onto those
     * markers still bind.
     *
     * @return list<string>
     */
    private function sourceIdentityTokens(DOMElement $element, StyleResolver $styleResolver): array
    {
        return array_values(array_unique(array_merge(
            $this->sourceClassTokens(SourceDom::attr($element, 'class'), $element, $styleResolver),
            array_filter($styleResolver->richTextSourceMarkers($element), static fn (string $marker): bool => '' !== $marker)
        )));
    }

    /**
     * Identities for sibling pagination items rebuilt as carousel dots. Each
     * keeps its source identity, but markers only a source-selected item owns
     * (its selected-state projection) follow carousel selection instead: they
     * are returned as toggled markers, and the source-selected item statically
     * carries the identity of an unselected sibling.
     *
     * @param list<DOMElement> $elements
     * @param list<bool> $sourceActive
     * @return array{0: list<list<string>>, 1: list<string>}
     */
    private function paginationIdentities(array $elements, array $sourceActive, StyleResolver $styleResolver): array
    {
        $identities = array_map(fn (DOMElement $element): array => $this->sourceIdentityTokens($element, $styleResolver), $elements);
        $inactive = array_keys(array_filter($sourceActive, static fn (bool $active): bool => !$active));
        if (array() === $inactive || count($inactive) === count($elements)) {
            return array($identities, array());
        }
        $shared = array_merge(...array_map(static fn (int $index): array => $identities[$index], $inactive));
        $activeOnly = array();
        foreach ($sourceActive as $index => $active) {
            if ($active) {
                $activeOnly = array_merge($activeOnly, array_diff($identities[$index], $shared));
            }
        }
        $activeOnly = array_values(array_unique($activeOnly));
        foreach ($sourceActive as $index => $active) {
            if ($active) {
                $identities[$index] = array_values(array_unique(array_merge(array_diff($identities[$index], $activeOnly), $identities[$inactive[0]])));
            }
        }
        return array($identities, $activeOnly);
    }

    private function safeInlineStyle(string $style): string
    {
        $safe = array();
        foreach (CssValueSplitter::splitTopLevel($style, array(';')) as $declaration) {
            if (1 !== preg_match('/^\s*([a-z-]+)\s*:\s*([^;{}<>]+)\s*$/i', $declaration, $matches)) {
                continue;
            }
            $property = strtolower($matches[1]);
            $value = trim($matches[2]);
            if (preg_match('/(?:url\s*\(|expression\s*\(|javascript:|behavior\s*:|-moz-binding)/i', $value)) {
                continue;
            }
            $safe[] = $property . ':' . $value;
        }
        return implode(';', $safe);
    }

    private function safeControlTopologyMarkup(string $markup): string
    {
        if ('' === trim($markup)) {
            return '';
        }
        $document = HtmlSerialization::parseFragment('<div>' . $markup . '</div>');
        $container = $document->getElementsByTagName('div')->item(0);
        $safe = '';
        if ($container instanceof DOMElement) {
            foreach ($container->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $safe .= $this->serializeControlTopologyOutputNode($child);
                }
            }
        }
        return $safe;
    }

    private function serializeControlTopologyOutputNode(DOMElement $element): string
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, array('svg', 'path', 'img'), true)) {
            return $this->serializeSafeControlNode($element);
        }
        if (!in_array($tag, array('div', 'span', 'nav', 'ul', 'ol', 'li', 'section', 'button'), true)) {
            return '';
        }
        $attributes = '';
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            $value = $attribute->value;
            if ('class' === $name) {
                $value = implode(' ', SourceDom::boundedClassTokens($value));
            } elseif ('style' === $name) {
                $value = $this->safeInlineStyle($value);
                if ('' === $value) {
                    continue;
                }
            } elseif ('button' === $tag && 'type' === $name && 'button' === strtolower($value)) {
                // The native button type is safe and avoids form submission.
            } elseif ('button' === $tag && 'data-wp-on--click' === $name && in_array($value, array('actions.previous', 'actions.next'), true)) {
                // Only the carousel's own navigation actions can be replayed.
            } elseif ('button' === $tag && 'data-wp-bind--disabled' === $name && in_array($value, array('state.atStart', 'state.atEnd'), true)) {
                // Disabled state is bound only to the matching navigation edge.
            } elseif ('button' === $tag && in_array($name, array('data-carousel-previous', 'data-carousel-next'), true) && 'true' === $value) {
                // Marker consumed by the carousel view module.
            } elseif ('button' === $tag && 'aria-label' === $name && preg_match('/^(?:Previous|Next) slide$/', $value)) {
                // The action's accessible name is emitted by the converter.
            } elseif ('id' !== $name && 'role' !== $name && !str_starts_with($name, 'data-') && !str_starts_with($name, 'aria-') && 'class' !== $name) {
                continue;
            } elseif (str_starts_with($name, 'data-wp-')) {
                continue;
            }
            $attributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $contents = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $contents .= $this->serializeControlTopologyOutputNode($child);
            } elseif ($child instanceof \DOMText) {
                $contents .= htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        return '<' . $tag . $attributes . '>' . $contents . '</' . $tag . '>';
    }

    private function navigationControlContainer(DOMElement $previous, DOMElement $next): ?DOMElement
    {
        $container = null;
        for ($candidate = $previous->parentNode instanceof DOMElement ? $previous->parentNode : null; $candidate instanceof DOMElement; $candidate = $candidate->parentNode instanceof DOMElement ? $candidate->parentNode : null) {
            if (!$this->containsNode($candidate, $next)) {
                continue;
            }
            $containsOtherContent = false;
            foreach ($candidate->getElementsByTagName('*') as $descendant) {
                if (!$descendant instanceof DOMElement || in_array(strtolower($descendant->tagName), array('svg', 'path'), true)) {
                    continue;
                }
                if ($descendant !== $previous && $descendant !== $next && $this->containsNavigationPair($descendant)) {
                    continue;
                }
                if ($descendant === $previous || $descendant === $next || $this->containsNode($descendant, $previous) || $this->containsNode($descendant, $next) || $this->containsNode($previous, $descendant) || $this->containsNode($next, $descendant)) {
                    continue;
                }
                $containsOtherContent = true;
                break;
            }
            if (!$containsOtherContent) {
                $container = $candidate;
                continue;
            }
            break;
        }
        return $container;
    }

    private function containsNode(DOMElement $ancestor, DOMElement $node): bool
    {
        for ($current = $node; null !== $current; $current = $current->parentNode) {
            if ($ancestor->isSameNode($current)) {
                return true;
            }
        }
        return false;
    }

    /** Whether $owner, or a node between $list and it, carries carousel identity. */
    private function ownsCarouselIdentity(DOMElement $owner, DOMElement $list): bool
    {
        for ( $candidate = $list; $candidate instanceof DOMElement; $candidate = $candidate->parentNode ) {
            if ( $this->sourceElementClassifier->hasCarouselIdentity($candidate) ) {
                return true;
            }
            if ( $candidate === $owner ) {
                return false;
            }
        }
        return false;
    }

    /**
     * Whether $root holds readable text, media or form controls outside
     * $owner. Parts the carousel shell rebuilds are not authored content
     * here: previous/next and pagination controls, thumbnail pager items and
     * pager collections (slide-indexed items, or images of the slides).
     *
     * @param array<int, DOMElement> $slides
     */
    private function hasAuthoredContentOutside(DOMElement $root, DOMElement $owner, DOMElement $list, array $slides): bool
    {
        $claimed = $this->thumbnailPagerItems($root, $list);
        $slideImages = array();
        foreach ( $slides as $slide ) {
            foreach ( $slide->getElementsByTagName('img') as $image ) {
                if ( $image instanceof DOMElement && '' !== ($identity = self::imageIdentity($image))['path'] ) {
                    $slideImages['path:' . $identity['path']] = true;
                    $slideImages['name:' . $identity['name']] = true;
                }
            }
        }
        $pending = array($root);
        while ( array() !== $pending ) {
            $node = array_pop($pending);
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMText ) {
                    if ( '' !== trim(str_replace("\xc2\xa0", ' ', $child->data)) ) {
                        return true;
                    }
                    continue;
                }
                if ( ! $child instanceof DOMElement || $child === $owner || $child === $this->playbackToggleElement($root) || in_array($child, $claimed, true) ) {
                    continue;
                }
                $tag = strtolower($child->tagName);
                if ( in_array($tag, array('script', 'style', 'template', 'svg'), true)
                    || $this->sourceElementClassifier->isExpandedCarouselState($child, $root)
                    || ($this->hasPlaybackToggle($root) && 'pause' === strtolower(trim($child->textContent ?? '')))
                    || $this->isNavigationControl($child, $root)
                    || $this->isPaginationControl($child)
                    || $this->isSlideStatus($child)
                    || $this->isPagerCollection($child, $slideImages)
                ) {
                    continue;
                }
                if ( in_array($tag, array('img', 'picture', 'video', 'iframe', 'input', 'select', 'textarea', 'form'), true) ) {
                    return true;
                }
                $pending[] = $child;
            }
        }
        return false;
    }

    /**
     * Whether an empty, absolutely positioned layer between $root and $owner
     * paints a background, such as a section's fill behind an inset gallery.
     */
    private function hasPaintedLayerAround(DOMElement $root, DOMElement $owner): bool
    {
        $styleResolver = $this->styleResolver;
        if ( null === $styleResolver ) {
            return false;
        }
        for ( $inner = $owner; $inner !== $root && $inner->parentNode instanceof DOMElement; $inner = $inner->parentNode ) {
            foreach ( SourceDom::elementElementChildren($inner->parentNode) as $layer ) {
                if ( $layer === $inner || $layer->hasChildNodes() ) {
                    continue;
                }
                $style = $styleResolver->authorViewport->atViewport($layer, array( 'position', 'background-color', 'background-image' ), 1440);
                if ( 'absolute' !== CssValueInspector::declared($style, 'position') ) {
                    continue;
                }
                $color = trim($styleResolver->customProperties->resolveAtViewport(CssValueInspector::declared($style, 'background-color'), $layer, 1440));
                $image = trim($styleResolver->customProperties->resolveAtViewport(CssValueInspector::declared($style, 'background-image'), $layer, 1440));
                if ( ! in_array($image, array( '', 'none' ), true) || ('' !== $color && ! str_contains($color, 'var(') && ! CssValueInspector::isTransparentColor($color)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A previous or next control, by its label, title, class or text. */
    private function isNavigationControl(DOMElement $element, DOMElement $root): bool
    {
        if ( ! $this->sourceElementClassifier->isCarouselControl($element, $root) ) {
            return false;
        }
        $identity = strtolower(implode(' ', array(SourceDom::attr($element, 'aria-label'), SourceDom::attr($element, 'title'), SourceDom::attr($element, 'class'), self::controlText($element))));
        return 1 === preg_match('/(?:^|[^a-z])(?:previous|prev|next)(?:[^a-z]|$)/', $identity);
    }

    /** A slide-indexed item, or a link or button that selects a numbered slide. */
    private function slideIndex(DOMElement $element): ?int
    {
        foreach ($element->attributes as $attribute) {
            if ((in_array($attribute->name, self::SLIDE_INDEX_ATTRIBUTES, true) || preg_match('/(?:^|-)slider-item$/', $attribute->name)) && ctype_digit(trim($attribute->value))) {
                return (int) trim($attribute->value);
            }
        }
        return null;
    }

    /** @return list<DOMElement> */
    private function paginationControls(DOMElement $root): array
    {
        $controls = array();
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($this->slideIndex($element) !== null) {
                $controls[] = $element;
            }
        }
        return $controls;
    }

    /** Preserve list/item/control topology so authored child selectors still match. */
    private function sourceDotsMarkup(DOMElement $root, StyleResolver $styleResolver): string
    {
        $controls = $this->paginationControls($root);
        if (count($controls) < 2 || !$controls[0]->firstElementChild instanceof DOMElement) {
            return '';
        }
        $list = $controls[0]->parentNode;
        if (!$list instanceof DOMElement || !in_array(strtolower($list->tagName), array('ul', 'ol'), true)) {
            return '';
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $markup = '<' . strtolower($list->tagName) . ' class="blocks-engine-authored-carousel__dots blocks-engine-authored-carousel__dots--source ' . $escape(implode(' ', $this->sourceIdentityTokens($list, $styleResolver))) . '" role="group" aria-label="Choose slide">';
        $controls = array_values(array_filter($controls, static fn (DOMElement $control): bool => $control->parentNode === $list));
        $activeClasses = array_map(static fn (DOMElement $control): array => $styleResolver->paginationActiveClasses($control), $controls);
        $sourceActive = array_map(static fn (DOMElement $control, array $classes): bool => array() !== array_intersect(SourceDom::tokens(SourceDom::attr($control, 'class')), $classes), $controls, $activeClasses);
        [$itemIdentities, $itemActiveMarkers] = $this->paginationIdentities($controls, $sourceActive, $styleResolver);
        $visuals = array_map(static fn (DOMElement $control): ?DOMElement => $control->firstElementChild, $controls);
        [$visualIdentities, $visualActiveMarkers] = in_array(null, $visuals, true) ? array(array_fill(0, count($controls), array()), array()) : $this->paginationIdentities($visuals, $sourceActive, $styleResolver);
        foreach ($controls as $position => $control) {
            $index = $this->slideIndex($control);
            $itemClasses = array_diff($itemIdentities[$position], $activeClasses[$position]);
            $markup .= '<li data-carousel-active-classes="' . $escape(implode(' ', array_unique(array_merge($activeClasses[$position], $itemActiveMarkers)))) . '" class="' . $escape(implode(' ', $itemClasses)) . '"><button type="button"'
                . (array() === $visualActiveMarkers ? '' : ' data-carousel-active-classes="' . $escape(implode(' ', $visualActiveMarkers)) . '"')
                . ' class="blocks-engine-authored-carousel__dot ' . $escape(implode(' ', $visualIdentities[$position])) . '" aria-label="Show slide ' . ($index + 1) . '" data-carousel-index="' . $index . '" data-wp-on--click="actions.goTo"></button></li>';
        }
        return $markup . '</' . strtolower($list->tagName) . '>';
    }

    /**
     * Runtime pagination without slide-index attributes: one container whose
     * children are all empty button-role bullets, one per slide.
     *
     * @return list<DOMElement>
     */
    private function bulletControls(DOMElement $root, DOMElement $list, int $slideCount): array
    {
        if ($slideCount < 2) {
            return array();
        }
        foreach ($root->getElementsByTagName('*') as $container) {
            if (!$container instanceof DOMElement || $container === $list || $this->containsNode($list, $container) || $this->containsNode($container, $list)) {
                continue;
            }
            $bullets = array();
            foreach ($container->childNodes as $child) {
                if ($child instanceof DOMText && '' === trim(str_replace("\xc2\xa0", ' ', $child->data))) {
                    continue;
                }
                if (!$child instanceof DOMElement || null !== $child->firstElementChild || '' !== trim((string) $child->textContent)
                    || !('button' === strtolower($child->tagName) || 'button' === SourceDom::role($child))
                    || $this->isNavigationControl($child, $root)
                ) {
                    $bullets = array();
                    break;
                }
                $bullets[] = $child;
            }
            if (count($bullets) === $slideCount) {
                return $bullets;
            }
        }
        return array();
    }

    /**
     * Keep the bullet container and each bullet's classes so authored bullet
     * selectors still match; the active classes follow carousel selection.
     *
     * @param list<DOMElement> $bullets
     */
    private function sourceBulletsMarkup(array $bullets, StyleResolver $styleResolver, ?int $initialSlide): string
    {
        $container = array() === $bullets ? null : $bullets[0]->parentNode;
        if (!$container instanceof DOMElement) {
            return '';
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tag = in_array(strtolower($container->tagName), array('div', 'nav', 'span', 'p'), true) ? strtolower($container->tagName) : 'div';
        $native = null !== $initialSlide && array() === array_filter($bullets, static fn (DOMElement $bullet): bool => 'button' !== strtolower($bullet->tagName));
        $markup = '<' . $tag . ' class="blocks-engine-authored-carousel__dots blocks-engine-authored-carousel__dots--source ' . $escape(implode(' ', $this->sourceIdentityTokens($container, $styleResolver))) . '" role="group" aria-label="Choose slide"' . ($native ? ' data-carousel-source-dots="true"' : '') . '>';
        $activeClasses = array_map(static fn (DOMElement $bullet): array => $styleResolver->paginationActiveClasses($bullet), $bullets);
        $sourceActive = array_map(static fn (DOMElement $bullet, array $classes): bool => array() !== array_intersect(SourceDom::tokens(SourceDom::attr($bullet, 'class')), $classes), $bullets, $activeClasses);
        [$identities, $activeMarkers] = $this->paginationIdentities($bullets, $sourceActive, $styleResolver);
        foreach ($bullets as $index => $bullet) {
            $button = 'button' === strtolower($bullet->tagName);
            $classes = array_diff($identities[$index], $activeClasses[$index]);
            $sourceState = '';
            if ($native) {
                $sourceState = ' data-carousel-source-dot="true" data-carousel-source-control="true"';
                if ($bullet->hasAttribute('aria-pressed')) $sourceState .= ' aria-pressed="' . ($index === $initialSlide ? 'true' : 'false') . '"';
                if ($index === $initialSlide) $classes = array_unique(array_merge($classes, $activeClasses[$index], $activeMarkers));
                foreach ($bullet->attributes as $attribute) {
                    $name = strtolower($attribute->name);
                    if ('id' !== $name && (!str_starts_with($name, 'data-') || preg_match('/^data-(?:wp|carousel)-/', $name))) continue;
                    $sourceState .= ' ' . $name . '="' . $escape($attribute->value) . '"';
                }
            }
            $markup .= ($button ? '<button type="button"' : '<span role="button" tabindex="0"') . $sourceState
                . ' data-carousel-active-classes="' . $escape(implode(' ', array_unique(array_merge($activeClasses[$index], $activeMarkers)))) . '" class="' . $escape(trim('blocks-engine-authored-carousel__dot ' . implode(' ', $classes))) . '" aria-label="Show slide ' . ($index + 1) . '" data-carousel-index="' . $index . '" data-wp-on--click="actions.goTo"></' . ($button ? 'button' : 'span') . '>';
        }
        return $markup . '</' . $tag . '>';
    }

    /** Whether the gallery shows a slide status beside its slides (`2 / 5`). An empty or clipped announcer is not painted. */
    private function paintsStatus(DOMElement $root, DOMElement $list, StyleResolver $styleResolver): bool
    {
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && $this->isSlideStatus($element)
                && !$this->containsNode($list, $element) && !$this->containsNode($element, $list)
                && '' !== trim(str_replace("\xc2\xa0", ' ', (string) $element->textContent))
                && !$styleResolver->hiddenState()->isVisuallyHiddenAtRest($element)
            ) {
                return true;
            }
        }
        return false;
    }

    private function isPaginationControl(DOMElement $element): bool
    {
        if ($this->slideIndex($element) !== null) {
            return true;
        }
        $tag = strtolower($element->tagName);
        $pagerItem = 'li' === $tag ? $element : ( in_array($tag, array('a', 'button'), true) ? $element->parentNode : null );
        if ( $pagerItem instanceof DOMElement && 'li' === strtolower($pagerItem->tagName)
            && ( 'li' === $tag || $pagerItem->firstElementChild === $element )
            && $pagerItem->parentNode instanceof DOMElement && $this->isNumberedSlidePager($pagerItem->parentNode)
        ) {
            return true;
        }
        if ( 'li' === strtolower($element->tagName) && ctype_digit(trim(SourceDom::attr($element, 'aria-label'))) ) {
            $list = $element->parentNode;
            if ( $list instanceof DOMElement && in_array(strtolower($list->tagName), array('ol', 'ul'), true)
                && 1 === preg_match('/(?:^|[^a-z0-9])(?:dots?|pagination|pager)(?:[^a-z0-9]|$)/', strtolower(SourceDom::attr($list, 'class') . ' ' . SourceDom::attr($list, 'id')))
            ) {
                return true;
            }
        }
        if ( ! in_array(strtolower($element->tagName), array('a', 'button'), true) ) {
            return false;
        }
        $identity = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', implode(' ', array(
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'class'),
        ))));
        return 1 === preg_match('/(?:^|[^a-z0-9])(?:slide|item)[^a-z0-9]*[0-9]+(?:[^a-z0-9]|$)/', $identity);
    }

    /**
     * The items of a numbered pager list (jQuery FlexSlider's
     * `ol.flex-control-paging`): two or more `li`, each holding only one link
     * or button whose text is its 1-based position.
     *
     * @return list<DOMElement>
     */
    private function numberedPagerItems(DOMElement $list): array
    {
        if ( ! in_array(strtolower($list->tagName), array('ol', 'ul'), true) ) {
            return array();
        }
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                if ( '' !== trim(str_replace("\xc2\xa0", ' ', $child->data)) ) {
                    return array();
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $control = $child->firstElementChild;
            if ( 'li' !== strtolower($child->tagName) || ! $control instanceof DOMElement || $control !== $child->lastElementChild
                || ! in_array(strtolower($control->tagName), array('a', 'button'), true)
                || null !== $control->firstElementChild
                || (string) (count($items) + 1) !== trim(str_replace("\xc2\xa0", ' ', $control->textContent ?? ''))
                || trim(str_replace("\xc2\xa0", ' ', $child->textContent ?? '')) !== trim(str_replace("\xc2\xa0", ' ', $control->textContent ?? ''))
            ) {
                return array();
            }
            $items[] = $child;
        }
        return count($items) >= 2 ? $items : array();
    }

    /**
     * A numbered pager is carousel pagination only inside a carousel-identified
     * root whose slide list has exactly one item per number. Numbered page
     * links elsewhere, or counting differently, stay ordinary navigation.
     */
    private function isNumberedSlidePager(DOMElement $list): bool
    {
        $memo = $this->recognitions[$list] ?? array();
        if ( array_key_exists('numberedPager', $memo) ) {
            return $memo['numberedPager'];
        }
        $result = false;
        $count = count($this->numberedPagerItems($list));
        if ( $count >= 2 ) {
            for ( $root = $list->parentNode; $root instanceof DOMElement; $root = $root->parentNode ) {
                if ( ! $this->sourceElementClassifier->hasCarouselIdentity($root) ) {
                    continue;
                }
                foreach ( $root->getElementsByTagName('*') as $candidate ) {
                    if ( $candidate instanceof DOMElement && $candidate !== $list
                        && ! $this->containsNode($candidate, $list) && ! $this->containsNode($list, $candidate)
                        && $this->sourceElementClassifier->isCarouselList($candidate)
                        && array() === $this->numberedPagerItems($candidate)
                    ) {
                        $items = $this->carouselListItems($candidate);
                        if ( count($items) === $count && $this->carouselItemsHaveContent($items) ) {
                            $result = true;
                            break 2;
                        }
                    }
                }
                break;
            }
        }
        $memo = $this->recognitions[$list] ?? array();
        $memo['numberedPager'] = $result;
        $this->recognitions[$list] = $memo;
        return $result;
    }

    /**
     * Two or more items that are each a pagination control, or a single image
     * with no readable text that shows one of the slides (a thumbnail strip).
     * Images that are not slides are authored content, however they repeat.
     *
     * @param array<string, true> $slideImages
     */
    private function isPagerCollection(DOMElement $element, array $slideImages): bool
    {
        $items = 0;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                if ( '' !== trim(str_replace("\xc2\xa0", ' ', $child->data)) ) {
                    return false;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $image = 'img' === strtolower($child->tagName) ? $child : $child->getElementsByTagName('img')->item(0);
            $slideThumbnail = $image instanceof DOMElement
                && ($image === $child || (1 === $child->getElementsByTagName('img')->length && '' === trim(str_replace("\xc2\xa0", ' ', $child->textContent ?? ''))))
                && self::isSlideImage($image, $slideImages);
            if ( ! $slideThumbnail && ! $this->isPaginationControl($child) ) {
                return false;
            }
            ++$items;
        }
        return $items >= 2;
    }

    /**
     * Whether $image shows one of the slides: the same media identity or
     * path, or a resized (-WxH) derivative of a slide file.
     *
     * @param array<string, true> $slideImages
     */
    private static function isSlideImage(DOMElement $image, array $slideImages): bool
    {
        $identity = self::imageIdentity($image);
        if ( '' === $identity['path'] ) {
            return false;
        }
        return isset($slideImages['path:' . $identity['path']])
            || ($identity['resized'] && isset($slideImages['name:' . $identity['name']]));
    }

    /**
     * A source image's identity, independent of host, query and rendition.
     * A media-library URL (`/media/<id>/v1/<op>/<params>/<name>`) is keyed by
     * its media id, since its trailing name is often generic. Any other URL
     * keeps its directory, so different files that share a generic name stay
     * different; only a -WxH size suffix is stripped from the file name.
     *
     * @return array{path: string, name: string, resized: bool}
     */
    private static function imageIdentity(DOMElement $image): array
    {
        $path = strtolower((string) parse_url(trim(SourceDom::attr($image, 'src')), PHP_URL_PATH));
        if ( 1 === preg_match('#/media/([^/]+)#', $path, $media) ) {
            return array('path' => 'media/' . $media[1], 'name' => 'media/' . $media[1], 'resized' => false);
        }
        $path = (string) preg_replace('#/v1/[^/]+/[^/]+/[^/]*$#', '', $path);
        if ( '' === trim($path, '/') ) {
            return array('path' => '', 'name' => '', 'resized' => false);
        }
        $name = basename($path);
        $bare = (string) preg_replace('/-\d+x\d+(?=\.[a-z0-9]+$)/', '', $name);
        return array('path' => rtrim(dirname($path), '/') . '/' . $bare, 'name' => $bare, 'resized' => $bare !== $name);
    }

    private function containsNavigationPair(DOMElement $element): bool
    {
        $previous = false;
        $next = false;
        foreach ($element->getElementsByTagName('*') as $candidate) {
            if (!$candidate instanceof DOMElement || !$this->sourceElementClassifier->isCarouselControl($candidate, $element)) {
                continue;
            }
            $identity = strtolower(implode(' ', array(SourceDom::attr($candidate, 'aria-label'), SourceDom::attr($candidate, 'title'), SourceDom::attr($candidate, 'class'), self::controlText($candidate))));
            $previous = $previous || 1 === preg_match('/(?:^|[^a-z])(?:previous|prev)(?:[^a-z]|$)/', $identity);
            $next = $next || 1 === preg_match('/(?:^|[^a-z])next(?:[^a-z]|$)/', $identity);
        }
        return $previous && $next;
    }

    /**
     * A control with no child artwork whose arrow the author stylesheet paints
     * as generated `::before`/`::after` content (an icon-font glyph, say). The
     * rebuilt button keeps the source classes that draw it, so the engine adds
     * no glyph or disc chrome of its own over it.
     */
    private function sourcePaintsControlArtwork(DOMElement $control, StyleResolver $styleResolver): bool
    {
        return '' === $this->sourceControlVisual($control, $styleResolver) && $styleResolver->paintsGeneratedContent($control);
    }

    /**
     * Whether the source positions a control over the carousel root by its top
     * and its own side. The rebuilt control sits in a box that covers the root,
     * so the source classes it keeps give it the same place there. A control
     * placed in another positioned box, or by other edges, keeps the engine's
     * place, since those rules would measure from a different box.
     */
    private function sourcePlacesControl(DOMElement $control, string $direction, DOMElement $root, StyleResolver $styleResolver): bool
    {
        $declared = static fn (array $declarations, string $property): string => strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations[$property] ?? ''))));
        $declarations = $styleResolver->structuralPresentationDeclarations($control);
        if ( 'absolute' !== $declared($declarations, 'position') ) return false;
        if ( in_array($declared($declarations, 'inset'), array('', 'auto'), true) ) {
            foreach ( array('top', 'previous' === $direction ? 'left' : 'right') as $edge ) {
                if ( in_array($declared($declarations, $edge), array('', 'auto'), true) ) return false;
            }
        }
        for ( $box = $control->parentNode; $box instanceof DOMElement; $box = $box->parentNode ) {
            $positioned = ! in_array($declared($styleResolver->structuralPresentationDeclarations($box), 'position'), array('', 'static'), true);
            if ( $box === $root || $positioned ) return $box === $root && $positioned;
        }
        return false;
    }

    private function sourceControlVisual(DOMElement $control, StyleResolver $styleResolver): string
    {
        $parts = array();
        foreach ($control->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $parts[] = htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }
            if (!$child instanceof DOMElement || !in_array(strtolower($child->tagName), array('div', 'span', 'svg', 'img'), true)) {
                continue;
            }
            $class = strtolower(SourceDom::attr($child, 'class'));
            // An arrow drawn by an image is the control's artwork just as an
            // inline SVG is; without it the rebuilt button paints nothing.
            if (in_array(strtolower($child->tagName), array('span', 'svg', 'img'), true) || $child->getElementsByTagName('svg')->length > 0 || $child->getElementsByTagName('img')->length > 0 || str_contains($class, 'background')
                // So is an element whose arrow is an icon-font glyph the author
                // stylesheet paints as its generated content.
                || $styleResolver->paintsGeneratedContent($child)) {
                $parts[] = $this->serializeSafeControlNode($child);
            }
        }
        return implode('', $parts);
    }

    /** @param array<string, ?DOMElement> $controls @return list<DOMElement> */
    private function controlPresentationTargets(DOMElement $root, array $controls): array
    {
        $targets = array();
        $seen = array();
        foreach ($controls as $control) {
            if (!$control instanceof DOMElement) {
                continue;
            }
            for ($current = $control; $current instanceof DOMElement && $current !== $root; $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null) {
                $key = spl_object_id($current);
                if (!isset($seen[$key])) {
                    $targets[] = $current;
                    $seen[$key] = true;
                }
            }
            foreach ($control->getElementsByTagName('*') as $descendant) {
                if (!$descendant instanceof DOMElement) {
                    continue;
                }
                $key = spl_object_id($descendant);
                if (!isset($seen[$key])) {
                    $targets[] = $descendant;
                    $seen[$key] = true;
                }
            }
        }
        return $targets;
    }

    private function serializeSafeControlNode(DOMElement $element, bool $capturedPaint = false): string
    {
        $capturedPaint = $capturedPaint || '' !== ($this->session?->capturedGlyphColor($element) ?? '');
        $tag = strtolower($element->tagName);
        if ('img' === $tag) {
            return $this->serializeSafeControlImage($element);
        }
        if (!in_array($tag, array('div', 'span', 'svg', 'g', 'path', 'polyline', 'polygon', 'line', 'circle', 'ellipse', 'rect'), true)) {
            return '';
        }
        $attributes = '';
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ('class' !== $name && !in_array($name, array('viewbox', 'xmlns', 'd', 'points', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'fill', 'color', 'width', 'height'), true)) {
                continue;
            }
            $attributes .= ' ' . ('viewbox' === $name ? 'viewBox' : $name) . '="' . htmlspecialchars($capturedPaint && in_array($name, array('fill', 'stroke'), true) && !in_array(strtolower($attribute->value), array('none', 'transparent'), true) ? 'currentColor' : $attribute->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $color = $this->session?->capturedGlyphColor($element) ?? '';
        if ('' !== $color) {
            $attributes .= ' color="' . htmlspecialchars($color, ENT_QUOTES, 'UTF-8') . '"';
        }
        $contents = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $contents .= $this->serializeSafeControlNode($child, $capturedPaint);
            } elseif ($child instanceof \DOMText) {
                $contents .= htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        return '<' . $tag . $attributes . '>' . $contents . '</' . $tag . '>';
    }

    /**
     * Control artwork drawn by an image keeps only its source, text
     * alternative, sizing and author class. A URL with any scheme other than
     * http(s), or a data URL that is not a safe image, drops the image.
     */
    private function serializeSafeControlImage(DOMElement $image): string
    {
        $src = trim(SourceDom::attr($image, 'src'));
        if ('' === $src) {
            return '';
        }
        if (preg_match('#^data:image/svg\+xml(?:[;,][^,]*)?,#i', $src)) {
            $parts = explode(',', $src, 2);
            $svg = str_contains(strtolower($parts[0]), ';base64') ? base64_decode($parts[1] ?? '', true) : rawurldecode($parts[1] ?? '');
            if (false === $svg || !SourceDom::isSafeSvgContent($svg)) {
                return '';
            }
        } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $src) && !preg_match('#^(?:https?:|data:image/(?:png|gif|jpe?g|webp|avif);base64,)#i', $src)) {
            return '';
        }
        $attributes = ' src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        foreach (array('alt', 'class', 'width', 'height') as $name) {
            if ($image->hasAttribute($name)) {
                $attributes .= ' ' . $name . '="' . htmlspecialchars($image->getAttribute($name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
        }
        return '<img' . $attributes . '>';
    }

    private function safeControlVisual(string $markup): string
    {
        // Match the native save contract: HTML-whitespace-only artwork is empty.
        if (preg_match('/^[\t\n\f\r ]*$/D', $markup)) {
            return '';
        }
        $document = HtmlSerialization::parseFragment('<div>' . $markup . '</div>');
        $container = $document->getElementsByTagName('div')->item(0);
        $safe = '';
        if ($container instanceof DOMElement) {
            foreach ($container->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $safe .= $this->serializeSafeControlNode($child);
                } elseif ($child instanceof \DOMText) {
                    $safe .= htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }
            }
        }
        return $safe;
    }

    /** @return array<string, string> */
    private function resolvedControlPresentation(DOMElement $control, StyleResolver $styleResolver): array
    {
        $resolved = $styleResolver->structuralPresentationDeclarations($control);
        $result = array();
        foreach (array('width' => 'width', 'height' => 'height', 'padding' => 'padding', 'border' => 'border', 'border-radius' => 'border-radius', 'background' => 'background', 'background-color' => 'background-color', 'color' => 'color', 'font' => 'font') as $property => $key) {
            if ($styleResolver->conditionalStyle()->hasConditionalStyleFamily($control, ResponsivePropertyFamily::of($property))) {
                continue;
            }
            $value = trim((string) ($resolved[$property] ?? ''));
            if ('' !== $value) {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * The flips and rotation a source transform gives an arrow, as block settings.
     * A transform these settings cannot express, or that changes by media query,
     * stays with the source's own rule.
     *
     * @return array{flipHorizontal?: bool, flipVertical?: bool, rotation?: int}
     */
    private function sourceControlOrientation(DOMElement $control, StyleResolver $styleResolver): array
    {
        $transforms = $styleResolver->conditionalStyle()->authoredControlPresentation($control, array('transform', 'translate', 'rotate', 'scale'));
        foreach ($transforms as $declarations) {
            foreach (array('translate', 'rotate', 'scale') as $property) {
                if (isset($declarations[$property]) && 'none' !== trim($declarations[$property])) {
                    return array();
                }
            }
        }
        foreach ($transforms as $condition => $declarations) {
            if ('' !== $condition && isset($declarations['transform'])) {
                return array();
            }
        }
        $transform = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', (string) ($transforms['']['transform'] ?? '')));
        if (1 !== preg_match('/^(?:(?:scale|scaleX|scaleY|rotate|rotateZ)\([^()]*\)\s*)+$/i', $transform)) {
            return array();
        }
        // Applied in CSS order, the result is rotate(rotation) then the flips.
        // A rotation following one flip turns the opposite way once reordered.
        $flipHorizontal = false;
        $flipVertical = false;
        $rotation = 0.0;
        preg_match_all('/([a-z]+)\(([^()]*)\)/i', $transform, $functions, PREG_SET_ORDER);
        foreach ($functions as $function) {
            $name = strtolower($function[1]);
            $arguments = array_map('trim', explode(',', $function[2]));
            if ('rotate' === $name || 'rotatez' === $name) {
                if (1 !== count($arguments) || 1 !== preg_match('/^(-?(?:\d+\.?\d*|\.\d+))(deg|turn)$/i', $arguments[0], $angle)) {
                    return array();
                }
                $degrees = (float) $angle[1] * ('turn' === strtolower($angle[2]) ? 360 : 1);
                $rotation += $flipHorizontal !== $flipVertical ? -$degrees : $degrees;
                continue;
            }
            $x = 'scaley' === $name ? '1' : $arguments[0];
            $y = 'scalex' === $name ? '1' : ('scaley' === $name ? $arguments[0] : ($arguments[1] ?? $arguments[0]));
            if (('scale' !== $name && 1 !== count($arguments)) || 2 < count($arguments) || ! in_array($x, array('1', '-1'), true) || ! in_array($y, array('1', '-1'), true)) {
                return array();
            }
            $flipHorizontal = $flipHorizontal !== ('-1' === $x);
            $flipVertical = $flipVertical !== ('-1' === $y);
        }
        if (abs($rotation - round($rotation)) > 0.001) {
            return array();
        }
        $rotation = (((int) round($rotation) % 360) + 360) % 360;
        if (! $flipHorizontal && ! $flipVertical && 0 === $rotation) {
            return array();
        }
        return array('flipHorizontal' => $flipHorizontal, 'flipVertical' => $flipVertical, 'rotation' => $rotation);
    }

    /** The source's own start control, when it ships a start and stop pair. */
    private function playbackToggleElement(DOMElement $root): ?DOMElement
    {
        $start = null;
        $stopped = false;
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement ) {
                continue;
            }
            $label = strtolower(trim(str_replace("\xc2\xa0", ' ', $candidate->textContent ?? '')));
            if ( '' === $label ) {
                $label = strtolower(trim(SourceDom::attr($candidate, 'aria-label')));
            }
            if ( 'play' === $label && ! $start instanceof DOMElement ) {
                $start = $candidate;
            }
            $stopped = $stopped || 'pause' === $label;
        }

        return $stopped ? $start : null;
    }

    /**
     * Where the source pinned its playback control.
     *
     * The control sits in a positioned box whose declared insets say which
     * corner of the stage it belongs to and how far in it sits. Reading those
     * declarations keeps the placement the source's own rather than a corner
     * this block picks for every site.
     *
     * @return array{position: string, inset: int}
     */
    private function playbackControlPlacement(DOMElement $root, StyleResolver $styleResolver): array
    {
        $placement = array('position' => 'bottom-left', 'inset' => 0);
        $control = $this->playbackToggleElement($root);
        if ( ! $control instanceof DOMElement ) {
            return $placement;
        }

        for ( $node = $control; $node instanceof DOMElement && $node !== $root; $node = $node->parentNode ) {
            $declarations = $styleResolver->structuralPresentationDeclarations($node);
            if ( ! in_array(strtolower(trim((string) ($declarations['position'] ?? ''))), array( 'absolute', 'fixed' ), true) ) {
                continue;
            }
            $top = $this->pixelLength((string) ($declarations['top'] ?? ''));
            $bottom = $this->pixelLength((string) ($declarations['bottom'] ?? ''));
            $left = $this->pixelLength((string) ($declarations['left'] ?? ''));
            $right = $this->pixelLength((string) ($declarations['right'] ?? ''));
            if ( null === $top && null === $bottom && null === $left && null === $right ) {
                continue;
            }
            $vertical = null !== $top && ( null === $bottom || $top <= $bottom ) ? 'top' : 'bottom';
            $horizontal = null !== $left && ( null === $right || $left <= $right ) ? 'left' : 'right';
            $inset = max(0.0, min(64.0, max($top ?? 0.0, $bottom ?? 0.0, $left ?? 0.0, $right ?? 0.0)));

            return array('position' => $vertical . '-' . $horizontal, 'inset' => (int) round($inset));
        }

        return $placement;
    }

    /**
     * How the source moved between slides. A transition the source declares on
     * the moving axis is a slide; anything else reads as a cross-fade, which is
     * what a script-driven swap leaves behind.
     *
     * @param array<int, DOMElement> $items
     */
    private function sourceTransitionStyle(array $items, StyleResolver $styleResolver): string
    {
        foreach ( $items as $item ) {
            $declarations = $styleResolver->structuralPresentationDeclarations($item);
            $transition = strtolower(
                (string) ($declarations['transition'] ?? '') . ' ' . (string) ($declarations['transition-property'] ?? '')
            );
            if ( str_contains($transition, 'transform') ) {
                return 'slide';
            }
        }

        return 'fade';
    }

    /**
     * The stage box a slideshow fitted its slides into, recovered from the
     * slides themselves.
     *
     * A builder that frames with overflow rather than `object-fit` scales each
     * slide's layer to fit inside a shared box and centres it by pulling the
     * layer back half its own size. Every slide therefore reports a layer no
     * larger than the box on either axis, and exactly equal to it on the axis
     * that constrained the fit, so the largest width and the largest height
     * across those layers reconstruct the box.
     *
     * @param array<int, DOMElement> $items
     * @return array{ratio: string, width: int}
     */
    private function stageBoxForItems(array $items, StyleResolver $styleResolver): array
    {
        $empty = array('ratio' => '', 'width' => 0);
        $width = null;
        $height = null;
        foreach ( $items as $item ) {
            $layer = $this->centeredCoverLayer($item, $styleResolver);
            if ( null === $layer ) {
                continue;
            }
            $width = null === $width ? $layer['width'] : max($width, $layer['width']);
            $height = null === $height ? $layer['height'] : max($height, $layer['height']);
        }
        if ( null === $width || null === $height || 0.0 >= $width || 0.0 >= $height ) {
            return $empty;
        }

        $ratio = $this->normalizedAspectRatio(
            rtrim(rtrim(number_format($width, 2, '.', ''), '0'), '.') . '/' . rtrim(rtrim(number_format($height, 2, '.', ''), '0'), '.')
        );

        return '' === $ratio ? $empty : array('ratio' => $ratio, 'width' => (int) round($width));
    }

    /** @return array{width: float, height: float}|null */
    private function centeredCoverLayer(DOMElement $item, StyleResolver $styleResolver): ?array
    {
        $candidates = array($item);
        foreach ( $item->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement ) {
                $candidates[] = $descendant;
            }
        }
        foreach ( $candidates as $candidate ) {
            $declarations = SourceDeclarations::parse(SourceDom::attr($candidate, 'style'));
            $width = $this->pixelLength((string) ($declarations['width'] ?? ''));
            $left = $this->pixelLength((string) ($declarations['left'] ?? ''));
            $top = $this->pixelLength((string) ($declarations['top'] ?? ''));
            if ( null === $width || null === $left || null === $top || 0.0 >= $width || 0.0 <= $left || 0.0 <= $top ) {
                continue;
            }
            // The layer is pulled back half its own width, which is what centres
            // it on the box; the same offset on the block axis reports the
            // rendered layer height the box framed.
            if ( 1.0 < abs(abs($left) - $width / 2) ) {
                continue;
            }

            return array('width' => $width, 'height' => abs($top) * 2);
        }

        return null;
    }

    private function pixelLength(string $value): ?float
    {
        return 1 === preg_match('/^(-?[0-9]+(?:\.[0-9]+)?)px$/', strtolower(trim($value)), $matches)
            ? (float) $matches[1]
            : null;
    }

    private function normalizedAspectRatio(mixed $value): string
    {
        return is_string($value) && 1 === preg_match('/^[0-9]+(?:\.[0-9]+)?\/[0-9]+(?:\.[0-9]+)?$/', trim($value))
            ? trim($value)
            : '';
    }

    private function safeCssDimension(string $value): string
    {
        $value = trim($value);
        return 1 === preg_match('~^(?:[0-9]+(?:\.[0-9]+)?(?:px|vh|vw|em|rem|%|svh|dvh)|(?:calc|min|max|clamp|var)\([0-9a-zA-Z.%+*/(), _-]+\))$~D', $value) ? $value : '';
    }

    /**
     * Root margins, plus its position when the source root is out of flow.
     *
     * @return array<string, string>
     */
    private function sourceRootGeometry(DOMElement $element, StyleResolver $styleResolver): array
    {
        $geometry = array_intersect_key($styleResolver->sourceGeometryPresentationDeclarations($element), array_flip(self::ROOT_GEOMETRY_PROPERTIES));
        $position = strtolower(trim(CssValueInspector::withoutImportant((string) ($geometry['position'] ?? ''))));
        unset($geometry['position']);
        // One inline margin would beat the margin another width or device has
        // in the author sheets, which already carry both.
        if ($this->geometryVaries($element, 'margin', array_values(array_diff(self::ROOT_GEOMETRY_PROPERTIES, array('position'))), $styleResolver)) {
            $inline = SourceDeclarations::parse(SourceDom::attr($element, 'style'));
            $geometry = array_filter($geometry, static fn (string $property): bool => $styleResolver->inlineStyle()->inlineOwnsResponsiveProperty($property, 'margin', $inline), ARRAY_FILTER_USE_KEY);
        }
        if (in_array($position, array('absolute', 'fixed', 'sticky'), true)) {
            $geometry['position'] = $position;
        }
        return $geometry;
    }

    /**
     * Whether a condition or a captured device gives the element another value
     * for a property family.
     *
     * @param list<string> $properties
     */
    private function geometryVaries(DOMElement $element, string $family, array $properties, StyleResolver $styleResolver): bool
    {
        return $styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, $family)
            || array() !== $styleResolver->authorViewport->propertiesDifferingByCaptureDevice($element, $properties);
    }

    private function safeCssGeometryValue(string $value): string
    {
        $value = trim($value);
        return '' !== $value && 1 === preg_match('~' . self::GEOMETRY_VALUE_PATTERN . '~D', $value) ? $value : '';
    }

    /**
     * Controls that carry only an image and no label are thumbnail pagination:
     * the source renders one slide on stage and lets a visitor pick the next
     * one from its own picture. Detection is structural, so any builder's
     * image-only selector is recognized without naming its classes.
     *
     * @return array<int, DOMElement>
     */
    private function thumbnailPagerItems(DOMElement $root, DOMElement $stageList): array
    {
        $items = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! in_array(strtolower($candidate->tagName), array('a', 'button'), true)
                || SourceDom::elementContains($stageList, $candidate)
                || 1 !== $candidate->getElementsByTagName('img')->length
                || '' !== trim(str_replace("\xc2\xa0", ' ', $candidate->textContent ?? ''))
            ) {
                continue;
            }
            $image = $candidate->getElementsByTagName('img')->item(0);
            if ( $image instanceof DOMElement && '' !== trim(SourceDom::attr($image, 'src')) ) {
                $items[] = $candidate;
            }
        }

        return $items;
    }

    /**
     * A pager box narrow enough to sit beside the stage is a side rail; a pager
     * that spans the carousel is a strip underneath it. The declared width can
     * live on any wrapper between the controls and the carousel root, so the
     * search walks that bounded chain.
     */
    private function thumbnailPagerPosition(?DOMElement $pagerRoot, DOMElement $carouselRoot, DOMElement $stageTrack, StyleResolver $styleResolver): string
    {
        $layout = $pagerRoot instanceof DOMElement ? $this->commonAncestor(array($pagerRoot, $stageTrack)) : null;
        if ($layout instanceof DOMElement && SourceDom::elementContains($carouselRoot, $layout)) {
            $declarations = $styleResolver->structuralPresentationDeclarations($layout);
            $display = CssValueInspector::declared($declarations, 'display');
            if (in_array($display, array('flex', 'inline-flex', 'grid', 'inline-grid'), true)) {
                $flex = str_contains($display, 'flex');
                $direction = trim((string) ($declarations[$flex ? 'flex-direction' : 'grid-auto-flow'] ?? 'row'));
                // Grid row flow fills columns first; column flow fills rows first.
                $horizontal = $flex ? str_starts_with($direction, 'row') : !str_starts_with($direction, 'column');
                $first = false;
                foreach ($layout->childNodes as $child) {
                    if (!$child instanceof DOMElement) continue;
                    if (SourceDom::elementContains($child, $pagerRoot)) { $first = true; break; }
                    if (SourceDom::elementContains($child, $stageTrack)) break;
                }
                if (str_ends_with($direction, '-reverse')) $first = !$first;
                return $horizontal ? ($first ? 'left' : 'right') : ($first ? 'top' : 'bottom');
            }
        }
        for ( $ancestor = $pagerRoot; $ancestor instanceof DOMElement && $ancestor !== $carouselRoot; $ancestor = $ancestor->parentNode ) {
            $width = trim((string) ($styleResolver->structuralPresentationDeclarations($ancestor)['width'] ?? ''));
            if ( 1 === preg_match('/^([0-9]+(?:\.[0-9]+)?)px$/', $width, $matches) ) {
                return 260.0 >= (float) $matches[1] ? 'right' : 'bottom';
            }
        }

        return 'bottom';
    }

    /** @param array<int, DOMElement> $elements */
    private function commonAncestor(array $elements): ?DOMElement
    {
        $first = $elements[0] ?? null;
        if ( ! $first instanceof DOMElement ) {
            return null;
        }
        for ( $ancestor = $first->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            foreach ( $elements as $element ) {
                if ( ! SourceDom::elementContains($ancestor, $element) ) {
                    continue 2;
                }
            }
            return $ancestor;
        }

        return null;
    }

    /** Rebinds authored holder ancestry around the generated viewport box. */
    private function stageWrappers(DOMElement $root, DOMElement $list, StyleResolver $styleResolver, array $slides): array
    {
        $ancestors = array();
        for ($ancestor = $list->parentNode; $ancestor instanceof DOMElement && $ancestor !== $root; $ancestor = $ancestor->parentNode) {
            $className = $styleResolver->safeStageClassName($ancestor, $slides);
            $attributes = array();
            foreach ($ancestor->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = $attribute->value;
                if (WrapperDecision::carouselStageWrapperAttribute($name, $value)) {
                    $attributes[$name] = $value;
                }
            }
            $sourceGeometry = $styleResolver->sourceGeometryPresentationDeclarations($ancestor);
            // Stated inline, a value would also hold at the widths where the
            // source changes it. A wrapper that keeps the source's id and
            // classes gets every value from the source's own rules.
            if ( isset($attributes['id']) && array() === array_diff(SourceDom::boundedClassTokens(SourceDom::attr($ancestor, 'class')), SourceDom::boundedClassTokens($className)) ) {
                foreach ( array_keys($sourceGeometry) as $property ) {
                    if ( array() !== $styleResolver->conditionalStyle()->declaredPresentation($ancestor, $property)->conditional() ) {
                        // A shorthand from another rule, such as a reset, would still hold.
                        unset($sourceGeometry[$property], $sourceGeometry[(string) preg_replace('/^(margin|padding)-.*$/', '$1', $property)]);
                    }
                }
            }
            $inlineStyle = $this->safeInlineStyle($styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($sourceGeometry) . ';' . SourceDom::attr($ancestor, 'style'));
            // Whether the stage ancestor is restated or folded is WrapperDecision's (#7471).
            if (WrapperDecision::carouselStageWrapper($className, $attributes, $inlineStyle)->isPreserve()) {
                array_unshift($ancestors, array('className' => $className, 'attributes' => $attributes, 'style' => $inlineStyle));
            }
        }
        return $ancestors;
    }

    /** @return list<DOMElement> */
    private function stageGeometryTargets(DOMElement $root, DOMElement $list): array
    {
        $targets = array($list);
        for ($ancestor = $list->parentNode; $ancestor instanceof DOMElement && $ancestor !== $root; $ancestor = $ancestor->parentNode) {
            $targets[] = $ancestor;
        }
        return $targets;
    }

    /**
     * A source `li` can own static flex/grid box layout in a selector that also
     * contains runtime slide transforms. Once `li` is replaced with core/group,
     * keep its static layout in the native Group API without carrying those
     * runtime declarations or restoring an unsafe root class around every slide.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function carrySourceSlideLayout(array $block, DOMElement $sourceItem, StyleResolver $styleResolver): array
    {
        if ('core/group' !== ($block['blockName'] ?? null)) {
            return $block;
        }
        $declarations = $styleResolver->sourceGeometryPresentationDeclarations($sourceItem);
        $display = CssValueInspector::declared($declarations, 'display');
        if (!in_array($display, array('flex', 'inline-flex'), true)) {
            return $block;
        }
        $attributes = ArrayField::array($block, 'attrs');
        $layout = ArrayField::array($attributes, 'layout');
        $layout['type'] = 'flex';
        if (preg_match('/^column(?:-reverse)?$/i', trim((string) ($declarations['flex-direction'] ?? '')))) {
            $layout['orientation'] = 'vertical';
        }
        $justify = strtolower(trim((string) ($declarations['justify-content'] ?? '')));
        $layout['justifyContent'] = array(
            'flex-start' => 'left', 'start' => 'left', 'left' => 'left',
            'center' => 'center', 'flex-end' => 'right', 'end' => 'right', 'right' => 'right',
            'space-between' => 'space-between',
        )[$justify] ?? ($layout['justifyContent'] ?? null);
        if (null === $layout['justifyContent']) {
            unset($layout['justifyContent']);
        }
        $flexWrap = strtolower(trim((string) ($declarations['flex-wrap'] ?? '')));
        if (in_array($flexWrap, array('wrap', 'nowrap'), true)) {
            $layout['flexWrap'] = $flexWrap;
        }
        $attributes['layout'] = $layout;
        $block['attrs'] = $attributes;
        return $block;
    }

    /**
     * A slide whose own rules size it, and that carries text beside its
     * image, owns its box in the track. Flattening it to its image would drop
     * that box, letting the track size the bare figure instead, and fold the
     * slide's own text box into a figure caption, so it converts as authored
     * content instead.
     *
     * A sized inline-level slide owns its box even around a lone image: the
     * slides sit side by side as inline boxes in the list's line, and the
     * block-level figure left by flattening would stack below its neighbours.
     */
    private function ownsAuthoredSlideBox(DOMElement $item, StyleResolver $styleResolver): bool
    {
        if (array() === $styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($item, array('width', 'max-width', 'flex-basis'))) {
            return false;
        }
        return '' !== trim($item->textContent ?? '')
            || str_starts_with(CssValueInspector::declared($styleResolver->sourceGeometryPresentationDeclarations($item), 'display'), 'inline-');
    }

    /**
     * Whether a source slide floats at the reference viewport.
     *
     * @param array<int, DOMElement> $items
     */
    private function hasFloatedSlides(array $items, StyleResolver $styleResolver): bool
    {
        foreach ($items as $item) {
            if (in_array(CssValueInspector::declared($styleResolver->authorViewport->reference($item, array('float')), 'float'), array('left', 'right', 'inline-start', 'inline-end'), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether floated slides take their height from their own content: nothing
     * lays them out as flex or grid items, and no height is declared that the
     * slides could resolve against.
     *
     * @param array<int, DOMElement> $items
     */
    private function hasContentHeightSlides(DOMElement $list, array $items, StyleResolver $styleResolver): bool
    {
        if ( ! $this->hasFloatedSlides($items, $styleResolver) ) {
            return false;
        }
        $declared = static fn (DOMElement $element, string $property): array => array_map(
            static fn (string $value): string => strtolower(trim(CssValueInspector::withoutImportant($value))),
            $styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array($property))[$property] ?? array()
        );
        if ( array() !== preg_grep('/(?:flex|grid)$/', $declared($list, 'display')) || array() !== array_diff($declared($list, 'height'), array('auto')) ) {
            return false;
        }
        foreach ( $items as $item ) {
            if ( array() !== preg_grep('/^(?:auto|[0-9.]+%)$/', $declared($item, 'height'), PREG_GREP_INVERT) ) {
                return false;
            }
        }
        return true;
    }

    /** Preserve authored responsive image holders below the runtime slide. */
    private function imageSlideContainers(array $imageBlock, DOMElement $image, DOMElement $item, StyleResolver $styleResolver, SourceBlockCreator $createBlock): array
    {
        $positions = $styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($image, array('position'))['position'] ?? array();
        $outOfFlow = in_array('absolute', array_map(static fn (string $value): string => strtolower(trim(CssValueInspector::withoutImportant($value))), $positions), true);
        $containers = array();
        for ( $node = $image->parentNode; $node instanceof DOMElement && $node !== $item; $node = $node->parentNode ) {
            if ( ! in_array(strtolower($node->tagName), array('div', 'span'), true)
                || 1 !== $node->getElementsByTagName('img')->length
                || '' !== trim($node->textContent ?? '')
            ) {
                return $outOfFlow ? $this->withoutSourceAttributeMarkers($imageBlock, $image, $styleResolver, $createBlock) : $imageBlock;
            }
            $containers[] = $node;
        }
        if ( array() !== $containers && $outOfFlow ) {
            // The source crop contains an out-of-flow image, not a figure.
            // Keep unowned native figure margins from adding flow height under
            // authored figure resets; use core/image's native spacing contract.
            $attributes = $imageBlock['attrs'];
            $attributes['style']['spacing']['margin'] = array_merge(array('top' => '0', 'bottom' => '0'), $attributes['style']['spacing']['margin'] ?? array());
            $imageBlock = $createBlock->createBlock('core/image', $attributes, array(), $image);
        }
        $block = $imageBlock;
        foreach ( $containers as $container ) {
            // A responsive crop holder owns the image even when all of its
            // geometry is conditional. Recognize it at any viewport; the
            // preserved source classes keep those conditions stylesheet-owned.
            $geometry = $styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($container, array('width', 'max-width', 'height', 'min-height', 'aspect-ratio', 'padding', 'padding-top', 'padding-bottom', 'position', 'container-type'));
            if ( array() === $geometry ) {
                continue;
            }
            $block = $createBlock->createBlock('core/group', $styleResolver->presentationAttributes($container), array($block), $container);
        }
        // An image can be cropped in units of the slide it fills (`100cqw`).
        // Without that box they would resolve against the page instead.
        $sizesItsImage = array() !== $styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($item, array('container-type'));
        if ( $block === $imageBlock && ! $sizesItsImage ) {
            return $outOfFlow ? $this->withoutSourceAttributeMarkers($imageBlock, $image, $styleResolver, $createBlock) : $imageBlock;
        }
        return $createBlock->createBlock('core/group', $this->slidePresentationAttributes($item, $styleResolver), array($block), $item);
    }

    /**
     * A flattened image slide drops the source boxes its out-of-flow image was
     * placed in. Attribute-marker rules re-target an author selector whose
     * ancestry named those boxes; carried onto the bare image they would place
     * every slide against the shared track, so they stay with the dropped boxes.
     */
    private function withoutSourceAttributeMarkers(array $imageBlock, DOMElement $image, StyleResolver $styleResolver, SourceBlockCreator $createBlock): array
    {
        $markers = $styleResolver->sourceAttributeSelectorMarkers($image);
        $classes = SourceDom::boundedClassTokens((string) ($imageBlock['attrs']['className'] ?? ''));
        $kept = array_values(array_diff($classes, $markers));
        if ( $kept === $classes ) {
            return $imageBlock;
        }
        $attributes = $imageBlock['attrs'];
        $attributes['className'] = implode(' ', $kept);
        if ( '' === $attributes['className'] ) {
            unset($attributes['className']);
        }
        return $createBlock->createBlock('core/image', $attributes);
    }

    /**
     * When a source root class also owns slide runtime transforms, that class
     * cannot safely surround converted RichText descendants. Restate only
     * unconditional core-mappable geometry on the converted source tree before
     * block attributes are resolved; all other declarations remain under the
     * author stylesheet's conditional/runtime ownership.
     *
     * @return array<int, array{element: DOMElement, style: ?string}>
     */
    private function carrySourceGeometryIntoBlockTree(DOMElement $sourceRoot, StyleResolver $styleResolver): array
    {
        $snapshot = array();
        $elements = array($sourceRoot);
        foreach ($sourceRoot->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement) {
                $elements[] = $descendant;
            }
        }
        $allowed = array_fill_keys(array(
            'display', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content',
            'gap', 'row-gap', 'column-gap', 'grid-template-columns', 'grid-template-rows',
            'grid-auto-flow', 'grid-auto-columns', 'grid-auto-rows', 'text-align',
            'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
            'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
            'margin-block', 'margin-block-start', 'margin-block-end', 'margin-inline', 'margin-inline-start', 'margin-inline-end',
            'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            'padding-block', 'padding-block-start', 'padding-block-end', 'padding-inline', 'padding-inline-start', 'padding-inline-end',
        ), true);
        foreach ($elements as $element) {
            $oldStyle = $element->hasAttribute('style') ? $element->getAttribute('style') : null;
            $snapshot[] = array('element' => $element, 'style' => $oldStyle);
            $inline = SourceDeclarations::parse($oldStyle ?? '');
            $missing = array_fill_keys(array_diff_key($allowed, $inline), true);
            if (array() === $missing) {
                continue;
            }
            $declarations = array_intersect_key($styleResolver->sourceGeometryPresentationDeclarations($element), $missing);
            if (array() !== $declarations) {
                $element->setAttribute('style', $styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations) . ';' . (string) $oldStyle);
            }
        }
        return $snapshot;
    }

    /**
     * Floated slides line up in a track the source runtime sized inline, and
     * an inline percentage width on a slide is a share of that track. The
     * rebuilt track is a grid that does not carry the runtime width: each
     * column is already one slide's slot, so the share would shrink the slide
     * to a sliver of its column. Its width is the column's.
     *
     * @param array<int, DOMElement> $items
     * @return array<int, array{element: DOMElement, style: ?string}> Snapshot for restoreInlineStyles().
     */
    private function withoutTrackShareWidths(array $items, StyleResolver $styleResolver): array
    {
        if ( ! $this->hasFloatedSlides($items, $styleResolver) ) {
            return array();
        }
        $snapshot = array();
        foreach ( $items as $item ) {
            $declarations = SourceDeclarations::parse(SourceDom::attr($item, 'style'));
            if ( ! str_ends_with(CssValueInspector::withoutImportant($declarations['width'] ?? ''), '%') ) {
                continue;
            }
            $snapshot[] = array('element' => $item, 'style' => $item->getAttribute('style'));
            unset($declarations['width']);
            $item->setAttribute('style', $styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
        }
        return $snapshot;
    }

    /**
     * A slideshow runtime hides the slides that are not current inline. The
     * carousel owns which slide shows, so carrying that state onto the slide's
     * block would keep it hidden after the carousel moves to it.
     *
     * @return array<string, mixed>
     */
    private function slidePresentationAttributes(DOMElement $item, StyleResolver $styleResolver): array
    {
        $inline = SourceDeclarations::inline($item);
        $resting = array_keys(array_filter(
            array( 'opacity' => '0', 'visibility' => 'hidden' ),
            static fn (string $hidden, string $property): bool => $hidden === CssValueInspector::declared($inline, $property),
            ARRAY_FILTER_USE_BOTH
        ));
        return $styleResolver->presentationAttributes($item, $resting);
    }

    /**
     * A slider that pages by moving its slides rather than their track leaves
     * the same horizontal translation inline on every slide: the page it was
     * captured on, measured at the capture width. The carousel owns paging, so
     * that offset is runtime state, not slide geometry. Offsets that differ
     * between slides place each slide and stay, as does a percentage below
     * 100%, which shifts a slide within its own slot.
     *
     * @param array<int, DOMElement> $items
     * @return array<int, array{element: DOMElement, style: ?string}> Snapshot for restoreInlineStyles().
     */
    private function withoutSharedPagingOffset(array $items, StyleResolver $styleResolver): array
    {
        $transforms = array_unique(array_map(static fn (DOMElement $item): string => CssValueInspector::declared(SourceDeclarations::inline($item), 'transform'), $items));
        if ( 1 !== count($transforms)
            || 1 !== preg_match('/^translate(?:3d|x)?\(\s*-?(?:\d+(?:\.\d+)?px|\d{3,}(?:\.\d+)?%)(?:\s*,\s*-?0(?:\.0+)?(?:px)?){0,2}\s*\)$/D', trim(reset($transforms)))
        ) {
            return array();
        }
        $snapshot = array();
        foreach ( $items as $item ) {
            $snapshot[] = array('element' => $item, 'style' => $item->getAttribute('style'));
            $declarations = SourceDeclarations::inline($item);
            unset($declarations['transform']);
            $item->setAttribute('style', $styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
        }
        return $snapshot;
    }

    /** @param array<int, array{element: DOMElement, style: ?string}> $snapshot */
    private function restoreInlineStyles(array $snapshot): void
    {
        foreach ($snapshot as $entry) {
            if (null === $entry['style']) {
                $entry['element']->removeAttribute('style');
            } else {
                $entry['element']->setAttribute('style', $entry['style']);
            }
        }
    }

    /** @return array<int, array{url: string, alt: string}> */
    private function normalizedThumbnails(mixed $value): array
    {
        if ( ! is_array($value) ) {
            return array();
        }
        $thumbnails = array();
        foreach ( $value as $thumbnail ) {
            $url = is_array($thumbnail) ? trim((string) ($thumbnail['url'] ?? '')) : '';
            if ( '' === $url ) {
                continue;
            }
            $thumbnails[] = array('url' => $url, 'alt' => is_array($thumbnail) ? trim((string) ($thumbnail['alt'] ?? '')) : '');
        }

        return $thumbnails;
    }

    /**
     * Only outermost lists describe the host's slides. Nested lists, such as
     * responsive image pairs in a slide background, are slide content.
     *
     * @return array{0: DOMElement|null, 1: array<int, DOMElement>}
     */
    private function outermostCarouselList(DOMElement $root): array
    {
        $memo = $this->recognitions[$root] ?? array();
        if ( array_key_exists('list', $memo) ) {
            return $memo['list'];
        }
        $result = $this->recognizeOutermostCarouselList($root);
        // Recognition can populate another predicate for this same element.
        $memo = $this->recognitions[$root] ?? array();
        $memo['list'] = $result;
        $this->recognitions[$root] = $memo;
        return $result;
    }

    private function recognizeOutermostCarouselList(DOMElement $root): array
    {
        $list = null;
        $items = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            // Items are children, so a list with no more of them than the richest holds fewer items.
            if ( ! $candidate instanceof DOMElement || $candidate->childElementCount <= count($items) || ! $this->sourceElementClassifier->isCarouselList($candidate) || $this->sourceElementClassifier->isExpandedCarouselState($candidate, $root)
                || $this->isNumberedSlidePager($candidate)
            ) {
                continue;
            }
            for ( $ancestor = $candidate->parentNode; $ancestor instanceof DOMElement && $ancestor !== $root; $ancestor = $ancestor->parentNode ) {
                if ( $this->sourceElementClassifier->isCarouselList($ancestor) ) {
                    continue 2;
                }
            }
            $candidateItems = $this->carouselListItems($candidate);
            if ( count($candidateItems) > count($items) && $this->carouselItemsHaveContent($candidateItems) ) {
                $list = $candidate;
                $items = $candidateItems;
            }
        }
        return array($list, $items);
    }

    /** @return array{0: DOMElement|null, 1: array<int, DOMElement>} */
    private function richestCarouselList(DOMElement $root): array
    {
        $list = null;
        $items = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || ! $this->sourceElementClassifier->isCarouselList($candidate) || $this->sourceElementClassifier->isExpandedCarouselState($candidate, $root)
                || $this->isNumberedSlidePager($candidate)
            ) {
                continue;
            }
            $candidateItems = $this->carouselListItems($candidate);
            if ( count($candidateItems) > count($items) && $this->carouselItemsHaveContent($candidateItems) ) {
                $list = $candidate;
                $items = $candidateItems;
            }
        }
        return array($list, $items);
    }

    /** @param array<int, DOMElement> $items */
    private function carouselItemsHaveContent(array $items): bool
    {
        foreach ( $items as $item ) {
            $image = $item->getElementsByTagName('img')->item(0);
            if ( $image instanceof DOMElement && '' === trim(SourceDom::attr($image, 'src')) ) {
                return false;
            }
            if ( 0 === $item->getElementsByTagName('img')->length
                && ! $this->sourceElementClassifier->isNativeVideoSlide($item)
                && ! $this->hasBackgroundImage($item)
                && '' === trim(str_replace("\xc2\xa0", ' ', $item->textContent ?? ''))
            ) {
                return false;
            }
        }
        return true;
    }

    private function hasBackgroundImage(DOMElement $element): bool
    {
        return null !== $this->styleResolver
            && '' !== (new BackgroundImageExtractor())->urlFromStyle($this->styleResolver->specificityResolvedPresentationStyle($element));
    }

    private function carouselPaginationCount(DOMElement $root): int
    {
        $count = 0;
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && in_array(strtolower($candidate->tagName), array('a', 'button', 'li'), true) && $this->isPaginationControl($candidate) ) {
                ++$count;
            }
        }
        return $count;
    }

    /** @return array{0: DOMElement, 1: bool} */
    private function carouselItemInRoot(DOMElement $item, DOMElement $root, ?DOMElement $localList): array
    {
        for ( $ancestor = $item; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( $ancestor === $root ) {
                return array($item, false);
            }
        }
        if ( $localList instanceof DOMElement ) {
            $itemId = trim(SourceDom::attr($item, 'id'));
            if ( '' !== $itemId ) {
                foreach ( $this->carouselListItems($localList) as $localItem ) {
                    if ( $itemId === trim(SourceDom::attr($localItem, 'id')) ) {
                        return array($localItem, false);
                    }
                }
            }
        }

        $clone = $item->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) {
            return array($item, false);
        }
        ($localList ?? $root)->appendChild($clone);
        return array($clone, true);
    }

    /** Responsive copies share an id; shared class tokens are not identity. */
    private function sharesCarouselIdentity(DOMElement $left, DOMElement $right): bool
    {
        $id = trim(SourceDom::attr($left, 'id'));
        return '' !== $id && $id === trim(SourceDom::attr($right, 'id'))
            && $this->sourceElementClassifier->hasCarouselIdentity($right);
    }

    private function isSlideStatus(DOMElement $element): bool
    {
        return 'status' === SourceDom::role($element)
            || $element->hasAttribute('aria-live')
            || 1 === preg_match('~^\s*[0-9]+\s*/\s*[0-9]+\s*$~', $element->textContent ?? '');
    }

    private function slideStatus(DOMElement $list): ?DOMElement
    {
        foreach ($list->childNodes as $child) {
            if ($child instanceof DOMElement && $this->isSlideStatus($child) && 'off' !== SourceDom::attr($child, 'aria-live')) return $child;
        }
        return null;
    }

    /** @return array<int, DOMElement> */
    private function carouselListItems(DOMElement $list): array
    {
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            // Navigation and slide status share the stage, but do not belong
            // to its content sequence (nor to the thumbnail/slide count).
            if ($this->sourceElementClassifier->isCarouselControl($child, $list)
                || $this->containsNavigationPair($child) || $this->isSlideStatus($child)
            ) {
                continue;
            }
            if ( 'listitem' === SourceDom::role($child) || 'li' === strtolower($child->tagName) ) {
                $items[] = $child;
                continue;
            }

            if ( $this->sourceElementClassifier->isCarouselSlideChild($child)
                && (0 < $child->getElementsByTagName('img')->length || $this->sourceElementClassifier->isNativeVideoSlide($child) || $this->hasBackgroundImage($child))
            ) {
                $items[] = $child;
                continue;
            }
            if ( '' !== trim(str_replace("\xc2\xa0", ' ', $child->textContent ?? ''))
                && ! in_array(strtolower($child->tagName), array('a', 'button', 'nav'), true)
            ) {
                $items[] = $child;
            }
        }

        return $items;
    }

    private function carouselItemCaption(DOMElement $item, Runtime $runtime): string
    {
        $title = '';
        $description = '';
        foreach ( $item->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement ) {
                continue;
            }
            $identity = strtolower(SourceDom::attr($candidate, 'class'));
            if ( '' === $title && 1 === preg_match('/(?:^|[^a-z0-9])title(?:[^a-z0-9]|$)/', $identity) ) {
                $title = trim($candidate->textContent ?? '');
            }
            if ( '' === $description && 1 === preg_match('/(?:^|[^a-z0-9])description(?:[^a-z0-9]|$)/', $identity) ) {
                $description = trim($candidate->textContent ?? '');
            }
        }
        if ( '' === $title ) {
            $title = trim(SourceDom::attr($item, 'aria-label'));
        }
        if ( '' === $title && '' === $description ) {
            $description = trim($item->textContent ?? '');
        }

        $title = '' === $title ? '' : '<strong>' . $runtime->escapeHtml($title) . '</strong>';
        $description = $runtime->escapeHtml($description);
        return trim($title . ('' !== $title && '' !== $description ? '<br>' : '') . $description);
    }
}
