/**
 * What an automation does and when, in the words of a person.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

const locale = window.dataMachineConfig?.locale;

const minutes = ( count ) =>
	count === 1
		? __( 'Every minute', 'data-machine' )
		: sprintf(
				/* translators: %d: a number of minutes, 2 or more. */
				__( 'Every %d minutes', 'data-machine' ),
				count
		  );

const hours = ( count ) =>
	count === 1
		? __( 'Every hour', 'data-machine' )
		: sprintf(
				/* translators: %d: a number of hours, 2 or more. */
				__( 'Every %d hours', 'data-machine' ),
				count
		  );

const days = ( count ) =>
	count === 1
		? __( 'Every day', 'data-machine' )
		: sprintf(
				/* translators: %d: a number of days, 2 or more. */
				__( 'Every %d days', 'data-machine' ),
				count
		  );

// The intervals Data Machine has names for.
const NAMED = {
	every_5_minutes: () => minutes( 5 ),
	every_15_minutes: () => minutes( 15 ),
	hourly: () => hours( 1 ),
	every_2_hours: () => hours( 2 ),
	every_4_hours: () => hours( 4 ),
	qtrdaily: () => hours( 6 ),
	twicedaily: () => hours( 12 ),
	daily: () => days( 1 ),
	every_3_days: () => days( 3 ),
	weekly: () => __( 'Every week', 'data-machine' ),
	monthly: () => __( 'Every month', 'data-machine' ),
	one_time: () => __( 'Once', 'data-machine' ),
	manual: () => __( 'When someone starts it', 'data-machine' ),
	webhook: () => __( 'When another service calls it', 'data-machine' ),
};

const step = ( field ) => Number( field.match( /^\*\/([1-9]\d*)$/ )?.[ 1 ] );

const isNumber = ( field ) => /^\d+$/.test( field );

/**
 * @param {string} day Day of the week in cron, where 0 and 7 are Sunday.
 */
export const weekdayName = ( day ) =>
	// Day 4 of 1970 was a Sunday.
	new Intl.DateTimeFormat( locale, { weekday: 'long', timeZone: 'UTC' } ).format(
		Date.UTC( 1970, 0, 4 + ( Number( day ) % 7 ) )
	);

const describeDays = ( day, weekday ) => {
	if ( weekday === '*' ) {
		return day === '*'
			? days( 1 )
			: isNumber( day ) &&
					sprintf(
						/* translators: %d: a day of the month, 1 to 31. */
						__( 'Every month on day %d', 'data-machine' ),
						day
					);
	}
	if ( day !== '*' ) {
		return undefined;
	}
	if ( weekday === '1-5' ) {
		return __( 'Every weekday', 'data-machine' );
	}
	if ( ! /^[0-7](,[0-7])*$/.test( weekday ) ) {
		return undefined;
	}
	const names = weekday.split( ',' ).map( weekdayName );
	return sprintf(
		/* translators: %s: one or more days of the week, like "Monday and Friday". */
		__( 'Every %s', 'data-machine' ),
		new Intl.ListFormat( locale ).format( names )
	);
};

const describeTime = ( hour, minute ) =>
	new Intl.DateTimeFormat( locale, { timeStyle: 'short', timeZone: 'UTC' } ).format(
		Date.UTC( 1970, 0, 4, Number( hour ), Number( minute ) )
	);

// Nothing for one that takes more words than it saves.
const describeCron = ( [ minute, hour, day, month, weekday ] ) => {
	if ( month !== '*' ) {
		return undefined;
	}
	const everyDay = day === '*' && weekday === '*';
	if ( everyDay && hour === '*' && ( minute === '*' || step( minute ) ) ) {
		return minutes( step( minute ) || 1 );
	}
	if ( ! isNumber( minute ) ) {
		return undefined;
	}
	if ( everyDay && ( hour === '*' || step( hour ) ) ) {
		return hours( step( hour ) || 1 );
	}
	const on = isNumber( hour ) && describeDays( day, weekday );
	return (
		on &&
		sprintf(
			/* translators: 1: days, like "Every Monday". 2: a time, like "9:00 AM". */
			__( '%1$s at %2$s', 'data-machine' ),
			on,
			describeTime( hour, minute )
		)
	);
};

/**
 * How often an automation runs. Its clock is the site's.
 *
 * @param {string} schedule Interval name or cron expression.
 */
export const describeSchedule = ( schedule ) => {
	const named = NAMED[ schedule.replace( /^@/, '' ) ];
	if ( named ) {
		return named();
	}
	const fields = schedule.trim().split( /\s+/ );
	return ( fields.length === 5 && describeCron( fields ) ) || schedule;
};

/**
 * What it reads and where the result goes, like "Reddit → News Wire (drafts)".
 *
 * @param {Object} automation             Automation.
 * @param {Object} automation.source      What it reads.
 * @param {Object} automation.work        What works on it.
 * @param {Object} automation.destination Where the result goes.
 */
export const describeWork = ( { source, work, destination } ) => {
	let to = destination?.post_type || destination?.name;
	if ( destination?.post_type && destination.post_status === 'draft' ) {
		/* translators: %s: a kind of content, like "Posts". */
		to = sprintf( __( '%s (drafts)', 'data-machine' ), to );
	}
	if ( ! to && work?.type === 'message' ) {
		to = work.connector
			? __( 'Sends a message', 'data-machine' )
			: sprintf(
					/* translators: %s: an agent's name. */
					__( 'Asks %s', 'data-machine' ),
					work.agent || __( 'an agent', 'data-machine' )
			  );
	}
	return [ source?.name, to ].filter( Boolean ).join( ' → ' );
};

/**
 * @param {string|null} time UTC time as Data Machine writes it.
 * @return {Date|undefined} The same, or nothing without one.
 */
export const toDate = ( time ) =>
	time ? new Date( `${ time.replace( ' ', 'T' ) }Z` ) : undefined;

export const formatDate = ( date ) =>
	new Intl.DateTimeFormat( locale, { dateStyle: 'medium', timeStyle: 'short' } ).format( date );

const UNITS = [
	[ 'day', 86400 ],
	[ 'hour', 3600 ],
	[ 'minute', 60 ],
];

/**
 * How long ago or from now, like "2 hours ago".
 *
 * @param {Date} date Date.
 */
export const formatRelative = ( date ) => {
	const seconds = ( date - Date.now() ) / 1000;
	const [ unit, size ] =
		UNITS.find( ( [ , length ] ) => Math.abs( seconds ) >= length ) ?? UNITS[ 2 ];
	return new Intl.RelativeTimeFormat( locale, { numeric: 'auto' } ).format(
		Math.round( seconds / size ),
		unit
	);
};
