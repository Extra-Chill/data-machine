/**
 * Empty-state fallbacks in REST-rendered calendar responses (#4307).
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
import type { CalendarDataResponse, CalendarEmptyFallback } from '../types';

function emptyResponse(
	fallback?: CalendarEmptyFallback
): CalendarDataResponse {
	return {
		success: true,
		events: [],
		grouping: { ordered_dates: [], by_date: {}, gaps: {} },
		pagination: {
			current_page: 1,
			total_pages: 1,
			total_items: 0,
			page_items: 0,
		},
		counter: {
			showing_count: 0,
			total_count: 0,
			page_start_date: '',
			page_end_date: '',
		},
		navigation: {
			show_past: false,
			past_count: 0,
			future_count: 0,
			has_past: false,
			has_future: false,
		},
		empty_fallback: fallback,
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

describe( 'calendar empty-state fallback rendering', () => {
	it( 'renders the wider scope under a header with a widen action', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			emptyResponse( {
				shown: true,
				count: 3,
				html: '',
				ladder: {
					requested_scope: 'tonight',
					scope: 'this-weekend',
					header: "Nothing tonight. Here's this weekend (3 events).",
					action_label: 'Show this weekend',
					events: [],
					grouping: {
						ordered_dates: [ '2027-01-08', '2027-01-09' ],
						by_date: {
							'2027-01-08': [ { post_id: 1 } ],
							'2027-01-09': [ { post_id: 2 }, { post_id: 3 } ],
						},
						gaps: {},
					},
				} as unknown as CalendarEmptyFallback[ 'ladder' ],
			} ),
			new URLSearchParams( 'scope=tonight' )
		);

		const empty = content( root ).querySelector< HTMLElement >(
			'.data-machine-events-no-events'
		)!;
		expect( empty.classList ).toContain(
			'data-machine-events-scope-fallback'
		);
		expect( empty.dataset.fallbackScope ).toBe( 'this-weekend' );
		expect(
			empty.querySelector( '.data-machine-events-fallback-header' )
				?.textContent
		).toBe( "Nothing tonight. Here's this weekend (3 events)." );
		const widen = empty.querySelector< HTMLButtonElement >(
			'.data-machine-events-fallback-widen'
		)!;
		expect( widen.dataset.scope ).toBe( 'this-weekend' );
		expect( widen.textContent ).toBe( 'Show this weekend' );
		expect(
			empty.querySelector( '.data-machine-events-no-events-today-link' )
		).toBeNull();
		const groups = content( root ).querySelectorAll< HTMLElement >(
			'.data-machine-events-fallback-results .data-machine-date-group'
		);
		expect( Array.from( groups ).map( ( g ) => g.dataset.date ) ).toEqual(
			[ '2027-01-08', '2027-01-09' ]
		);
	} );

	it( 'renders consumer fallback HTML inside the empty state', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			emptyResponse( {
				shown: true,
				count: 2,
				html: '<ul><li><a href="/nearby/">Nearby</a></li><li>Other</li></ul>',
				ladder: null,
			} ),
			new URLSearchParams()
		);
		const empty = content( root ).querySelector< HTMLElement >(
			'.data-machine-events-no-events'
		)!;
		expect( empty.textContent ).toContain( 'No events found.' );
		expect(
			empty.querySelectorAll( '.data-machine-events-empty-fallback li' )
		).toHaveLength( 2 );
		expect(
			empty.querySelector( '.data-machine-events-no-events-today-link' )
		).not.toBeNull();
	} );

	it( 'keeps the plain empty state when no fallback was shown', () => {
		const root = calendar();
		renderCalendarResponse(
			root,
			emptyResponse( { shown: false, count: 0, html: '', ladder: null } ),
			new URLSearchParams()
		);
		const empty = content( root ).querySelector< HTMLElement >(
			'.data-machine-events-no-events'
		)!;
		expect( empty.textContent ).toContain( 'No events found.' );
		expect(
			empty.querySelector( '.data-machine-events-empty-fallback' )
		).toBeNull();
		expect(
			content( root ).querySelector(
				'.data-machine-events-fallback-results'
			)
		).toBeNull();
	} );
} );
