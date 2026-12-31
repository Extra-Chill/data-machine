/**
 * When an automation runs.
 */

/**
 * WordPress dependencies
 */
import { SelectControl, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import { describeSchedule, weekdayName } from '../describe';
import { parseSchedule, toSchedule } from '../schedule';

/**
 * @param {Object}   props          Component props.
 * @param {string}   props.initial  The schedule there is, for an automation that has one.
 * @param {Function} props.onChange Gets a schedule, or nothing while it's incomplete.
 */
const ScheduleField = ( { initial, onChange } ) => {
	const known = parseSchedule( initial ?? '0 9 * * *' );
	const [ parts, setParts ] = useState( known );
	const update = ( change ) => {
		const next = { time: '09:00', day: '1', date: '', ...parts, ...change };
		setParts( next );
		onChange( toSchedule( next ) );
	};
	const repeats = [
		// One the form can't show stays as it is until the person picks another.
		...( known ? [] : [ { value: 'other', label: describeSchedule( initial ) } ] ),
		{ value: 'hour', label: __( 'Every hour', 'data-machine' ) },
		{ value: 'day', label: __( 'Every day', 'data-machine' ) },
		{ value: 'weekday', label: __( 'Every weekday', 'data-machine' ) },
		{ value: 'week', label: __( 'Every week', 'data-machine' ) },
		...( initial ? [] : [ { value: 'once', label: __( 'Once', 'data-machine' ) } ] ),
	];
	const repeat = parts?.repeat ?? 'other';
	return (
		<div className="datamachine-automation-form__row">
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'When', 'data-machine' ) }
				value={ repeat }
				options={ repeats }
				onChange={ ( value ) => {
					if ( value === 'other' ) {
						setParts( undefined );
						onChange( initial );
					} else {
						update( { repeat: value } );
					}
				} }
			/>
			{ repeat === 'week' && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Day', 'data-machine' ) }
					value={ parts.day }
					options={ [ '1', '2', '3', '4', '5', '6', '0' ].map( ( day ) => ( {
						value: day,
						label: weekdayName( day ),
					} ) ) }
					onChange={ ( day ) => update( { day } ) }
				/>
			) }
			{ repeat === 'once' && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="date"
					label={ __( 'Date', 'data-machine' ) }
					value={ parts.date ?? '' }
					onChange={ ( date ) => update( { date } ) }
				/>
			) }
			{ ! [ 'other', 'hour' ].includes( repeat ) && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="time"
					label={ __( 'Time on the site’s clock', 'data-machine' ) }
					value={ parts.time }
					onChange={ ( time ) => update( { time } ) }
				/>
			) }
		</div>
	);
};

export default ScheduleField;
