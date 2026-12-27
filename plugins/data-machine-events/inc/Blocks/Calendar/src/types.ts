/**
 * Shared type definitions for the Calendar block frontend.
 *
 * These interfaces mirror the PHP data shapes from CalendarAbilities,
 * FilterAbilities, and the REST API controllers.
 */

/* ------------------------------------------------------------------ */
/*  Geo                                                                */
/* ------------------------------------------------------------------ */

export interface GeoContext {
	lat: string;
	lng: string;
	radius: number;
	radius_unit: 'mi' | 'km';
	label?: string;
}

/** Stored geo preference in localStorage. */
export interface StoredGeo extends GeoContext {
	label: string;
}

/* ------------------------------------------------------------------ */
/*  Date                                                               */
/* ------------------------------------------------------------------ */

export interface DateContext {
	date_start: string;
	date_end: string;
	past: string;
}

/* ------------------------------------------------------------------ */
/*  Archive                                                            */
/* ------------------------------------------------------------------ */

export interface ArchiveContext {
	taxonomy: string;
	term_id: number;
	term_name: string;
}

/* ------------------------------------------------------------------ */
/*  Taxonomy filters                                                   */
/* ------------------------------------------------------------------ */

/** Keyed by taxonomy slug, values are term IDs. */
export type TaxFilters = Record< string, number[] >;

export interface TaxonomyTerm {
	term_id: number;
	name: string;
	slug: string;
	event_count: number;
	children?: TaxonomyTerm[];
}

export interface FlatTaxonomyTerm extends TaxonomyTerm {
	level: number;
}

export interface TaxonomyData {
	label: string;
	terms: TaxonomyTerm[];
}

/* ------------------------------------------------------------------ */
/*  REST API request shape                                             */
/* ------------------------------------------------------------------ */

/**
 * The complete set of calendar URL params understood by the
 * `/wp-json/datamachine/v1/events/calendar` endpoint, expressed as
 * URL-wire strings (everything that ends up in URLSearchParams is a
 * string at the network boundary).
 *
 * This is the single source of truth used by `buildCalendarRequest()`
 * to drive passthrough from `window.location.search` and to type the
 * `overrides` map. Adding a new calendar URL param means adding it
 * here once.
 *
 * `tax_filter[*]` is intentionally not modeled here — it's a dynamic
 * key family, not a fixed param, and `buildCalendarRequest()` walks
 * `urlParams.entries()` to passthrough every `tax_filter[...]` key.
 */
export interface CalendarRequest {
	event_search: string;
	scope: string;
	past: string;
	paged: string;
	date_start: string;
	date_end: string;
	archive_taxonomy: string;
	archive_term_id: string;
	lat: string;
	lng: string;
	radius: string;
	radius_unit: string;
	/**
	 * Opaque consumer-minted scope token. data-machine-events does not
	 * interpret it; it round-trips from the calendar root's
	 * `data-scope-token` attribute to the REST endpoint so a server-side
	 * query constraint (e.g. owner scoping) survives the prev/next month
	 * fetch. See Extra-Chill/data-machine-events#160.
	 */
	scope_token: string;
	venue_tier: string;
}

export interface FilterRequestContext {
	event_search: string;
	scope: string;
	scope_token: string;
}

/* ------------------------------------------------------------------ */
/*  REST API responses                                                 */
/* ------------------------------------------------------------------ */

export interface CalendarDataSchemaMeta {
	name: 'calendar-data';
	version: number;
	phase: 1;
	issue: 298;
}

export interface CalendarBadges {
	wrapper_classes: string;
	items: {
		classes: string;
		taxonomy: string;
		term: string;
		label: string;
		url: string;
	}[];
}

/** Date / time slot for a single event, sourced from EventHydrator. */
export interface CalendarEventDate {
	start_date: string;
	start_time: string;
	end_date: string;
	end_time: string;
	venue_timezone: string;
}

/** Venue term attached to an event, or null when none. */
export interface CalendarEventVenue {
	term_id: number;
	name: string;
	slug: string;
	address: string;
	formatted_address: string;
	city: string;
	state: string;
	zip: string;
	country: string;
	coordinates: string;
	timezone: string;
	website: string;
}

/** Organizer (promoter) attached to an event, or null when none. */
export interface CalendarEventOrganizer {
	name: string;
	url: string;
	type: string;
}

/** Single taxonomy term summary as surfaced in `event.taxonomies`. */
export interface CalendarEventTaxonomyTerm {
	term_id: number;
	name: string;
	slug: string;
	link: string;
}

/** Structured event object. One entry per post_id regardless of multi-day expansion. */
export interface CalendarEventItem {
	id: number;
	title: string;
	permalink: string;
	date: CalendarEventDate;
	venue: CalendarEventVenue | null;
	organizer: CalendarEventOrganizer | null;
	/** Original listing attribution (schema v8 and later). */
	source?: { url: string; name: string };
	/**
	 * `url` is empty and `is_affiliate` is true when the ticket URL is an
	 * affiliate/redirect wrapper (Ticketmaster compliance, issue #816) —
	 * the raw URL never ships in the JSON envelope. Consumers gate a
	 * `data-ticket-ref="<id>"` element instead, using this event's own
	 * `id` as the ref; `ticket-link-gate.js` resolves the real
	 * destination first-party at click/pointerdown time.
	 * `is_affiliate` is optional for backward compatibility with cached
	 * envelopes from before schema v6.
	 */
	ticket: { url: string; is_affiliate?: boolean };
	performer: { name: string; type: string };
	status: string;
	address: string;
	taxonomies: Record< string, CalendarEventTaxonomyTerm[] >;
	badges: CalendarBadges;
	/**
	 * Server-filtered "More Info" button class list from the
	 * `data_machine_events_more_info_button_classes` filter. When present,
	 * the event renderer applies it to client-appended (Load More) cards so
	 * the button honors theme/plugin class customization instead of falling
	 * back to the default class only. See #381.
	 */
	button_classes?: string;
}

/**
 * Per-occurrence display context carried by `grouping.by_date`.
 * Mirrors the `display_context` slot produced by `DateGrouper::group_events_by_date()`:
 * an event can appear under multiple dates (multi-day), and each occurrence
 * carries its own continuation / start-day / day-number flags.
 */
export interface CalendarEventOccurrenceContext {
	is_multi_day?: boolean;
	is_start_day?: boolean;
	is_end_day?: boolean;
	is_continuation?: boolean;
	display_date?: string;
	original_start_date?: string;
	original_end_date?: string;
	day_number?: number;
	total_days?: number;
}

/**
 * Server-computed display strings for a single occurrence, produced by
 * `DisplayVars::build()` (the one source of truth for all render paths).
 *
 * The client renderer consumes these verbatim rather than re-deriving
 * time / date / unicode logic in JS. Lives per-occurrence because the
 * formatted time string varies by occurrence for multi-day events. See #381.
 */
export interface CalendarEventDisplay {
	/** Ready-to-print time string, e.g. "7:30 - 10:00 PM" or "Ongoing · ends Mar 22". */
	formatted_time_display: string;
	/** Multi-day "through Mar 22" label shown on a start day, or "". */
	multi_day_label: string;
	/** ISO 8601 start for `data-date`: a bare date when the start time is unknown. */
	iso_start_date: string;
	/** Unicode-decoded venue name for the `data-venue` attribute. */
	venue_name: string;
	/** Unicode-decoded performer name for the `data-performer` attribute. */
	performer_name: string;
	show_performer: boolean;
	show_ticket_link: boolean;
	is_continuation: boolean;
	is_multi_day: boolean;
}

/** A single occurrence of an event on a specific date. */
export interface CalendarEventOccurrence {
	post_id: number;
	display_context: CalendarEventOccurrenceContext;
	/** Server-computed display strings for this occurrence. See #381. */
	display: CalendarEventDisplay;
}

/** Date grouping index. Date keys are `Y-m-d` strings. */
export interface CalendarGrouping {
	/** Ordered list of dates as rendered on this page. */
	ordered_dates: string[];
	/** `Y-m-d => occurrence[]` map matching `ordered_dates`. */
	by_date: Record< string, CalendarEventOccurrence[] >;
	/** `Y-m-d => gap_days` map; gaps >= 2 days from `DateGrouper::detect_time_gaps`. */
	gaps: Record< string, number >;
}

/** Pagination metadata as JSON — no HTML. */
export interface CalendarDataPagination {
	current_page: number;
	total_pages: number;
	total_items: number;
	page_items: number;
}

/** "Showing X of Y events between A and B" counter as JSON. */
export interface CalendarDataCounter {
	showing_count: number;
	total_count: number;
	page_start_date: string;
	page_end_date: string;
}

/** Past / future navigation state as JSON. */
export interface CalendarDataNavigation {
	show_past: boolean;
	past_count: number;
	future_count: number;
	has_past: boolean;
	has_future: boolean;
}

/** Search fallback state and consumer prelude for the current query. */
export interface CalendarDataSearch {
	/** True when a zero-result search was answered by a corrected query or fallback terms. */
	fallback: boolean;
	/** Host-corrected query whose full search answered the request; empty otherwise. */
	corrected_query?: string;
	/** Plain-text notice shown above fallback results; empty otherwise. */
	notice: string;
	/** Server-sanitized (wp_kses_post) prelude HTML; empty without a search. */
	prelude: string;
}

/** Full data-only response envelope. */
export interface CalendarDataResponse {
	success: boolean;
	schema: CalendarDataSchemaMeta;
	events: CalendarEventItem[];
	grouping: CalendarGrouping;
	pagination: CalendarDataPagination;
	counter: CalendarDataCounter;
	navigation: CalendarDataNavigation;
	search?: CalendarDataSearch;
	matched_terms?: {
		taxonomy: string;
		term_id: number;
		name: string;
		slug: string;
	}[];
	empty_fallback?: CalendarEmptyFallback;
}

/**
 * Empty-state fallback (#4307). Present when the requested query returned
 * zero events; `pagination` / `counter` still describe the requested query.
 */
export interface CalendarEmptyFallback {
	shown: boolean;
	/** Events or items shown by the fallback. */
	count: number;
	/** Consumer fallback HTML, sanitized server-side with wp_kses_post(). */
	html: string;
	/** Wider-scope results when the scope ladder found events. */
	ladder: {
		requested_scope: string;
		scope: string;
		header: string;
		action_label: string;
		events: CalendarEventItem[];
		grouping: CalendarGrouping;
	} | null;
}

export interface FilterResponse {
	success: boolean;
	taxonomies: Record< string, TaxonomyData >;
	archive_context?: ArchiveContext;
	geo_context?: {
		active: boolean;
		venue_count: number;
	};
}

/* ------------------------------------------------------------------ */
/*  Lazy render — event placeholder JSON payload                       */
/* ------------------------------------------------------------------ */

export interface EventDisplayVars {
	formatted_time_display: string;
	performer_name: string;
	show_performer: boolean;
	multi_day_label: string;
	venue_name: string;
	/** A floating YYYY-MM-DD date or an offset-bearing start datetime. */
	iso_start_date: string;
	/** Empty when the ticket URL is an affiliate/redirect wrapper. See `is_affiliate_ticket`. */
	ticket_url: string;
	/**
	 * True when the ticket URL is an affiliate/redirect wrapper (issue
	 * #816) — `ticket_url` above is empty in that case, and the gated
	 * ref is this placeholder's own `id` (top-level on `EventPlaceholderData`).
	 */
	is_affiliate_ticket?: boolean;
	show_ticket_link: boolean;
	is_continuation?: boolean;
	is_multi_day?: boolean;
}

export interface EventPlaceholderData {
	/** Event post ID. Also the gated ticket ref for `data-ticket-ref` (issue #816). */
	id: number;
	title: string;
	permalink: string;
	badges: CalendarBadges;
	button_classes: string;
	display_vars?: EventDisplayVars;
}

/* ------------------------------------------------------------------ */
/*  Flatpickr (minimal type surface we use)                            */
/* ------------------------------------------------------------------ */

export interface FlatpickrInstance {
	selectedDates: Date[];
	clear: () => void;
	setDate: (
		date: string | string[] | Date | Date[],
		triggerChange?: boolean
	) => void;
	destroy: () => void;
}
