/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { CalendarDataResponse } from '../types';
import { renderDateGroup } from './date-group-renderer';
import { renderGapSeparator } from './gap-renderer';
import { destroyDayLoader } from './day-loader';
import { destroyLazyRender } from './lazy-render';
import { destroyCarousel, initCarousel } from './carousel';
import { destroyLoadMore, initLoadMore } from './load-more';
import { buildPastToggleParams, syncTodayRecovery } from './navigation';

export function renderCalendarResponse(
	calendar: HTMLElement,
	data: CalendarDataResponse,
	params: URLSearchParams,
	gridMode = false
): void {
	const content = calendar.querySelector< HTMLElement >(
		'.data-machine-events-content'
	);
	if ( ! content ) {
		return;
	}
	const fragment = document.createDocumentFragment();
	const prelude = renderSearchPrelude( data.search?.prelude ?? '' );
	const events = new Map(
		data.events.map( ( event ) => [ event.id, event ] )
	);
	for ( const date of data.grouping.ordered_dates ) {
		const occurrences = data.grouping.by_date[ date ];
		if ( ! occurrences?.length ) {
			continue;
		}
		const gap = data.grouping.gaps[ date ];
		if ( gap >= 2 ) {
			fragment.append( renderGapSeparator( gap ) );
		}
		fragment.append( renderDateGroup( date, occurrences, events ) );
	}
	if ( ! fragment.hasChildNodes() ) {
		fragment.append( ...renderEmptyState( data, prelude ) );
	} else {
		if ( prelude ) {
			fragment.prepend( prelude );
		}
		const notice = renderSearchNotice( data.search?.notice ?? '' );
		if ( notice ) {
			fragment.prepend( notice );
		}
	}

	// Tear down initial-render observers once. REST cards are complete nodes,
	// so neither lazy rendering nor deferred-day fetching needs to restart.
	destroyDayLoader( calendar );
	destroyLazyRender( calendar );
	destroyCarousel( calendar );
	destroyLoadMore( calendar );
	content.replaceChildren( fragment );
	const counter = renderCounter( data.counter );
	replaceRegion(
		calendar,
		'.data-machine-events-results-counter',
		counter,
		content
	);
	replaceRegion(
		calendar,
		'.data-machine-events-pagination, .data-machine-events-load-more-nav',
		renderPagination( data.pagination, params ),
		counter || content
	);
	replaceRegion(
		calendar,
		'.data-machine-events-past-navigation',
		gridMode ? null : renderNavigation( data.navigation, params )
	);
	syncTodayRecovery( calendar, params );

	const scope = params.get( 'scope' ) || calendar.dataset.scope;
	const singleDay =
		! gridMode && ( scope === 'today' || scope === 'tonight' );
	calendar.classList.toggle(
		'data-machine-events-single-day-list',
		singleDay
	);
	if ( ! gridMode ) {
		if ( ! singleDay ) {
			initCarousel( calendar );
		}
		initLoadMore( calendar, data.pagination );
	}
}

/**
 * Empty state for a zero-result requested query (#4307): a scope-ladder
 * fallback with a widen action, consumer fallback HTML, or the plain notice.
 * @param data
 * @param prelude
 */
function renderEmptyState(
	data: CalendarDataResponse,
	prelude: HTMLElement | null
): HTMLElement[] {
	const fallback = data.empty_fallback;
	const empty = document.createElement( 'div' );
	empty.className = 'data-machine-events-no-events';
	const action = document.createElement( 'p' );

	if ( fallback?.shown && fallback.ladder ) {
		const ladder = fallback.ladder;
		empty.classList.add( 'data-machine-events-scope-fallback' );
		empty.dataset.fallbackScope = ladder.scope;
		const header = document.createElement( 'p' );
		header.className = 'data-machine-events-fallback-header';
		header.textContent = ladder.header;
		const widen = document.createElement( 'button' );
		widen.type = 'button';
		widen.className = 'data-machine-events-fallback-widen';
		widen.dataset.scope = ladder.scope;
		widen.textContent = ladder.action_label;
		action.append( widen );
		empty.append( header );
		if ( prelude ) {
			empty.append( prelude );
		}
		empty.append( action );

		const results = document.createElement( 'div' );
		results.className = 'data-machine-events-fallback-results';
		const events = new Map(
			ladder.events.map( ( event ) => [ event.id, event ] )
		);
		for ( const date of ladder.grouping.ordered_dates ) {
			const occurrences = ladder.grouping.by_date[ date ];
			if ( ! occurrences?.length ) {
				continue;
			}
			const gap = ladder.grouping.gaps[ date ];
			if ( gap >= 2 ) {
				results.append( renderGapSeparator( gap ) );
			}
			results.append( renderDateGroup( date, occurrences, events ) );
		}
		return [ empty, results ];
	}

	const message = document.createElement( 'p' );
	message.textContent = __( 'No events found.', 'data-machine-events' );
	const today = document.createElement( 'button' );
	today.type = 'button';
	today.className = 'data-machine-events-no-events-today-link';
	today.textContent = __( 'Show events from Today', 'data-machine-events' );
	action.append( today );
	empty.append( message );
	if ( prelude ) {
		empty.append( prelude );
	}
	if ( fallback?.shown && fallback.html ) {
		// Sanitized server-side with wp_kses_post(), matching the PHP render path.
		empty.classList.add( 'data-machine-events-has-empty-fallback' );
		const custom = document.createElement( 'div' );
		custom.className = 'data-machine-events-empty-fallback';
		custom.innerHTML = fallback.html;
		empty.append( custom );
	}
	empty.append( action );
	return [ empty ];
}

function renderSearchNotice( notice: string ): HTMLElement | null {
	if ( ! notice ) {
		return null;
	}
	const node = document.createElement( 'div' );
	node.className = 'data-machine-events-search-notice';
	node.setAttribute( 'role', 'status' );
	const text = document.createElement( 'p' );
	text.textContent = notice;
	node.append( text );
	return node;
}

function renderSearchPrelude( prelude: string ): HTMLElement | null {
	if ( ! prelude ) {
		return null;
	}
	// Sanitized server-side with wp_kses_post(), matching the PHP render path.
	const node = document.createElement( 'div' );
	node.className = 'data-machine-events-search-prelude';
	node.innerHTML = prelude;
	return node;
}

function replaceRegion(
	calendar: HTMLElement,
	selector: string,
	node: HTMLElement | null,
	after?: HTMLElement
): void {
	const current = calendar.querySelector( selector );
	if ( current ) {
		if ( node ) {
			current.replaceWith( node );
		} else {
			current.remove();
		}
	} else if ( node ) {
		if ( after ) {
			after.after( node );
		} else {
			calendar.append( node );
		}
	}
}

function renderCounter(
	counter: CalendarDataResponse[ 'counter' ]
): HTMLElement | null {
	const {
		showing_count: showing,
		total_count: total,
		page_start_date: start,
		page_end_date: end,
	} = counter;
	if ( ! start || ! end || showing < 1 ) {
		return null;
	}
	const counterNode = document.createElement( 'div' );
	counterNode.className = 'data-machine-events-results-counter';
	const range =
		start === end
			? formatDate( start )
			: `${ formatDate( start ) } - ${ formatDate( end ) }`;
	const count =
		showing < total
			? sprintf(
					/* translators: %1$d: visible events, %2$d: total events. */
					__( '%1$d of %2$d', 'data-machine-events' ),
					showing,
					total
			  )
			: String( showing );
	counterNode.textContent = sprintf(
		/* translators: %1$s: date range, %2$s: event count, %3$s: event label. */
		__( 'Viewing %1$s (%2$s %3$s)', 'data-machine-events' ),
		range,
		count,
		_n( 'Event', 'Events', total, 'data-machine-events' )
	);
	return counterNode;
}

function formatDate( date: string ): string {
	const [ year, month, day ] = date.split( '-' ).map( Number );
	return new Date( year, month - 1, day ).toLocaleDateString( undefined, {
		month: 'short',
		day: 'numeric',
	} );
}

function renderPagination(
	pagination: CalendarDataResponse[ 'pagination' ],
	params: URLSearchParams
): HTMLElement | null {
	const { current_page: current, total_pages: total } = pagination;
	if ( total <= 1 ) {
		return null;
	}
	const nav = document.createElement( 'nav' );
	nav.className = 'data-machine-events-pagination';
	nav.setAttribute(
		'aria-label',
		__( 'Events pagination', 'data-machine-events' )
	);
	const visible = [
		...new Set( [ 1, current - 1, current, current + 1, total ] ),
	].filter( ( page ) => page > 0 && page <= total );
	visible.forEach( ( page ) => {
		const link = document.createElement( 'a' );
		const query = new URLSearchParams( params );
		if ( page === 1 ) {
			query.delete( 'paged' );
		} else {
			query.set( 'paged', String( page ) );
		}
		link.className = 'page-numbers';
		link.href = publicCalendarUrl( query );
		link.textContent = String( page );
		if ( page === current ) {
			link.classList.add( 'current' );
			link.setAttribute( 'aria-current', 'page' );
		}
		nav.append( link );
	} );
	return nav;
}

function renderNavigation(
	navigation: CalendarDataResponse[ 'navigation' ],
	params: URLSearchParams
): HTMLElement | null {
	const {
		show_past: past,
		has_past: hasPast,
		has_future: hasFuture,
	} = navigation;
	if ( past ? ! hasFuture : ! hasPast ) {
		return null;
	}
	const nav = document.createElement( 'div' );
	nav.className = 'data-machine-events-past-navigation';
	const link = document.createElement( 'a' );
	link.className = past
		? 'data-machine-events-upcoming-btn'
		: 'data-machine-events-past-btn';
	link.textContent = past
		? __( 'Upcoming Events →', 'data-machine-events' )
		: __( '← Past Events', 'data-machine-events' );
	link.href = publicCalendarUrl( buildPastToggleParams( params, ! past ) );
	nav.append( link );
	return nav;
}

function publicCalendarUrl( params: URLSearchParams ): string {
	const url = new URL( window.location.href );
	const query = new URLSearchParams( params );
	[ 'archive_taxonomy', 'archive_term_id', 'format', 'scope_token' ].forEach(
		( key ) => query.delete( key )
	);
	url.search = query.toString();
	return url.href;
}
