/**
 * Search fallback notice and prelude in REST-rendered calendar responses (#4190).
 */
jest.mock( './date-group-renderer', () => ( {
	renderDateGroup: jest.fn( ( date: string ) => {
		const group = global.document.createElement( 'div' );
		group.className = 'data-machine-date-group';
		group.dataset.date = date;
		return group;
	} ),
} ) );
jest.mock( './gap-renderer', () => ( { renderGapSeparator: jest.fn() } ) );
jest.mock( './day-loader', () => ( { destroyDayLoader: jest.fn() } ) );
jest.mock( './lazy-render', () => ( { destroyLazyRender: jest.fn() } ) );
jest.mock( './carousel', () => ( {
	destroyCarousel: jest.fn(),
	initCarousel: jest.fn(),
} ) );
jest.mock( './load-more', () => ( {
	destroyLoadMore: jest.fn(),
	initLoadMore: jest.fn(),
} ) );
jest.mock( './navigation', () => ( {
	buildPastToggleParams: jest.fn( () => new URLSearchParams() ),
	syncTodayRecovery: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import { renderCalendarResponse } from './calendar-response-renderer';
import type { CalendarDataResponse, CalendarDataSearch } from '../types';

function response(
	dates: string[],
	search?: CalendarDataSearch
): CalendarDataResponse {
	const byDate: Record< string, unknown[] > = {};
	dates.forEach( ( date ) => {
		byDate[ date ] = [ { post_id: 1 } ];
	} );
	return {
		success: true,
		events: [],
		grouping: { ordered_dates: dates, by_date: byDate, gaps: {} },
		pagination: {
			current_page: 1,
			total_pages: 1,
			total_items: dates.length,
			page_items: dates.length,
		},
		counter: {
			showing_count: dates.length,
			total_count: dates.length,
			page_start_date: '',
			page_end_date: '',
		},
		navigation: {
			show_past: false,
			past_count: 0,
			future_count: dates.length,
			has_past: false,
			has_future: false,
		},
		search,
	} as unknown as CalendarDataResponse;
}

function calendar(): HTMLElement {
	const root = document.createElement( 'div' );
	root.innerHTML = '<div class="data-machine-events-content"></div>';
	document.body.replaceChildren( root );
	return root;
}

function content( root: HTMLElement ): HTMLElement {
	return root.querySelector( '.data-machine-events-content' ) as HTMLElement;
}

describe( 'calendar search fallback rendering', () => {
	it( 'renders the notice and prelude above fallback results', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			response( [ '2027-01-02' ], {
				fallback: true,
				notice: 'No exact matches, showing close results.',
				prelude: '<p>Did you mean <a href="/artist/emancipator/">Emancipator</a>?</p>',
			} ),
			new URLSearchParams( 'event_search=Emancipater' )
		);
		const children = Array.from( content( root ).children );
		expect( children[ 0 ].className ).toBe(
			'data-machine-events-search-notice'
		);
		expect( children[ 0 ].textContent ).toBe(
			'No exact matches, showing close results.'
		);
		expect( children[ 1 ].className ).toBe(
			'data-machine-events-search-prelude'
		);
		expect( children[ 1 ].querySelector( 'a' )?.textContent ).toBe(
			'Emancipator'
		);
		expect( children[ 2 ].className ).toBe( 'data-machine-date-group' );
	} );

	it( 'renders the prelude inside the empty state', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			response( [], {
				fallback: false,
				notice: '',
				prelude: '<p>Did you mean Charleston Pour House?</p>',
			} ),
			new URLSearchParams( 'event_search=zzz' )
		);
		const empty = content( root ).querySelector(
			'.data-machine-events-no-events'
		) as HTMLElement;
		const parts = Array.from( empty.children ).map( ( el ) =>
			el.className || el.tagName
		);
		expect( empty.textContent ).toContain( 'No events found.' );
		expect( parts ).toEqual( [
			'P',
			'data-machine-events-search-prelude',
			'P',
		] );
		expect(
			content( root ).querySelector( '.data-machine-events-search-notice' )
		).toBeNull();
	} );

	it( 'is unchanged without a search block', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			response( [ '2027-01-02' ] ),
			new URLSearchParams()
		);
		expect(
			content( root ).querySelector(
				'.data-machine-events-search-notice, .data-machine-events-search-prelude'
			)
		).toBeNull();
		expect( content( root ).children ).toHaveLength( 1 );
	} );
} );
