/**
 * The schedules the form can show, as cron expressions on the site's clock.
 */

/**
 * @param {string} schedule Cron expression.
 * @return {{repeat: string, time: string, day: string}|undefined} Its parts, or nothing for one the form can't show.
 */
export const parseSchedule = ( schedule ) => {
	const [ , minute, hour, days ] =
		schedule.trim().match( /^([0-5]?\d) (\*|[01]?\d|2[0-3]) \* \* (\*|1-5|[0-7])$/ ) ?? [];
	if ( ! minute || ( hour === '*' && days !== '*' ) ) {
		return undefined;
	}
	const time = `${ hour === '*' ? '09' : hour.padStart( 2, '0' ) }:${ minute.padStart( 2, '0' ) }`;
	if ( hour === '*' ) {
		return { repeat: 'hour', time, day: '1' };
	}
	const repeat = { '*': 'day', '1-5': 'weekday' }[ days ];
	return repeat
		? { repeat, time, day: '1' }
		: { repeat: 'week', time, day: String( Number( days ) % 7 ) };
};

/**
 * @param {Object} parts        Parts of a schedule.
 * @param {string} parts.repeat How often.
 * @param {string} parts.time   Like "09:00". An hourly one only uses its minutes.
 * @param {string} parts.day    Day of the week, where 0 is Sunday.
 * @param {string} parts.date   Like "2027-01-04", for a single run.
 * @return {string} What the site takes, or nothing while it's incomplete.
 */
export const toSchedule = ( { repeat, time, day, date } ) => {
	if ( ! time || ( repeat === 'once' && ! date ) ) {
		return '';
	}
	if ( repeat === 'once' ) {
		return `${ date } ${ time }`;
	}
	const [ hour, minute ] = time.split( ':' ).map( Number );
	return `${ minute } ${
		{
			hour: '* * * *',
			day: `${ hour } * * *`,
			weekday: `${ hour } * * 1-5`,
			week: `${ hour } * * ${ day }`,
		}[ repeat ]
	}`;
};
