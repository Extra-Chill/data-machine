/**
 * Events Map API Client
 *
 * Fetches venue data from the public REST endpoint.
 *
 * @package
 * @since 0.5.0
 */

/**
 * Internal dependencies
 */
import type { MapBounds, VenueListResponse } from './types';

interface FetchVenuesParams {
	signal?: AbortSignal;
	bounds?: MapBounds;
	lat?: number;
	lng?: number;
	radius?: number;
	radiusUnit?: 'mi' | 'km';
	taxonomy?: string;
	termId?: number;
	/**
	 * When true, request the opt-in `upcoming_events_at_venue` payload by
	 * appending `include=events`. Only meaningful in combination with a
	 * taxonomy/term filter (e.g. chronological-route mode).
	 */
	includeEvents?: boolean;
	/**
	 * Opaque consumer-minted scope token. Sent as `scope_token` so a
	 * consumer's server-side venue scoping (e.g. owner scoping) survives
	 * the REST round-trip. data-machine-events does not interpret it. #160.
	 */
	scopeToken?: string;
}

/**
 * Fetch venues from the REST API.
 *
 * On a public calendar the endpoint is open and the block renders no
 * nonce, so none is sent: a stale nonce from a cached page would make
 * WordPress return 403 (rest_cookie_invalid_nonce) even on public routes.
 * A private calendar renders a nonce so the reader's cookie auth reaches
 * the endpoint; those pages are never publicly cached.
 *
 * @param restUrl Base REST URL (e.g. /wp-json/datamachine/v1/events/venues).
 * @param nonce   REST nonce, rendered only on private calendars.
 * @param params  Optional filter parameters.
 * @return Promise resolving to the venue list response.
 */
export async function fetchVenues(
	restUrl: string,
	nonce: string,
	params: FetchVenuesParams = {}
): Promise< VenueListResponse > {
	const url = new URL( restUrl, window.location.origin );

	if ( params.bounds ) {
		const { swLat, swLng, neLat, neLng } = params.bounds;
		url.searchParams.set(
			'bounds',
			`${ swLat },${ swLng },${ neLat },${ neLng }`
		);
	}

	if ( params.lat !== undefined && params.lng !== undefined ) {
		url.searchParams.set( 'lat', String( params.lat ) );
		url.searchParams.set( 'lng', String( params.lng ) );
	}

	if ( params.radius !== undefined ) {
		url.searchParams.set( 'radius', String( params.radius ) );
	}

	if ( params.radiusUnit ) {
		url.searchParams.set( 'radius_unit', params.radiusUnit );
	}

	if ( params.taxonomy ) {
		url.searchParams.set( 'taxonomy', params.taxonomy );
	}

	if ( params.termId ) {
		url.searchParams.set( 'term_id', String( params.termId ) );
	}

	if ( params.includeEvents ) {
		url.searchParams.set( 'include', 'events' );
	}

	if ( params.scopeToken ) {
		url.searchParams.set( 'scope_token', params.scopeToken );
	}

	const headers: Record< string, string > = { Accept: 'application/json' };
	if ( nonce ) {
		headers[ 'X-WP-Nonce' ] = nonce;
	}
	const response = await fetch( url.toString(), {
		headers,
		signal: params.signal,
	} );

	if ( ! response.ok ) {
		throw new Error(
			`Venue fetch failed: ${ response.status } ${ response.statusText }`
		);
	}

	return response.json() as Promise< VenueListResponse >;
}
