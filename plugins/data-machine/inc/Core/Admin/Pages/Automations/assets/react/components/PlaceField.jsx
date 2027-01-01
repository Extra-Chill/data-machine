/**
 * What an automation reads, or where its result goes, with the settings of that.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	CheckboxControl,
	ComboboxControl,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import { usePlaceSettings } from '../queries';

// What people want to see of a destination, though it works without them choosing.
const ALWAYS_SHOWN = [ 'post_type', 'post_status' ];

const toOptions = ( choices ) =>
	Object.entries( choices )
		.map( ( [ value, label ] ) => ( { value, label } ) )
		// JavaScript puts numbers, such as category IDs, in their own order.
		.sort( ( a, b ) =>
			/^\d+$/.test( a.value ) && /^\d+$/.test( b.value ) ? a.label.localeCompare( b.label ) : 0
		);

const Setting = ( { setting, value, onChange, onSearch } ) => {
	const { name: label, type, description: help, choices, more, required } = setting;
	const props = {
		__nextHasNoMarginBottom: true,
		label: required
			? label
			: /* translators: %s: the name of a setting. */
			  sprintf( __( '%s (optional)', 'data-machine' ), label ),
		help,
		onChange,
	};
	if ( more ) {
		return (
			<ComboboxControl
				{ ...props }
				__next40pxDefaultSize
				value={ String( value ) }
				options={ toOptions( choices ) }
				onFilterValueChange={ onSearch }
			/>
		);
	}
	if ( choices ) {
		return (
			<SelectControl
				{ ...props }
				__next40pxDefaultSize
				value={ String( value ) }
				options={ [
					...( '' in choices || value !== '' ? [] : [ { value: '', label: '—' } ] ),
					...toOptions( choices ),
				] }
			/>
		);
	}
	if ( type === 'checkbox' ) {
		return <CheckboxControl { ...props } label={ label } checked={ !! value } />;
	}
	if ( type === 'textarea' || type === 'json' ) {
		return <TextareaControl { ...props } required={ !! required } rows={ 3 } value={ value } />;
	}
	return (
		<TextControl
			{ ...props }
			required={ !! required }
			__next40pxDefaultSize
			type={ [ 'number', 'url', 'date' ].includes( type ) ? type : 'text' }
			value={ value }
		/>
	);
};

/**
 * @param {Object}   props          Component props.
 * @param {string}   props.site     Address of the site it's on.
 * @param {Object}   props.place    A `type` and its `settings`.
 * @param {Function} props.onChange Gets the same.
 */
export const Settings = ( { site, place, onChange } ) => {
	const [ search, setSearch ] = useState( '' );
	const [ showsAll, setShowsAll ] = useState( false );
	const { data, error, isPending } = usePlaceSettings( site, place.type, search );
	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error.message }
			</Notice>
		);
	}
	if ( isPending ) {
		return <Spinner />;
	}
	const all = Object.entries( data );
	const shown = all.filter(
		( [ key, { required } ] ) => showsAll || required || ALWAYS_SHOWN.includes( key )
	);
	return (
		<div className="datamachine-automation-form__settings">
			{ shown.map( ( [ key, setting ] ) => (
				<Setting
					key={ key }
					setting={ setting }
					value={ place.settings[ key ] ?? setting.default ?? '' }
					onSearch={ setSearch }
					onChange={ ( value ) =>
						onChange( { ...place, settings: { ...place.settings, [ key ]: value ?? '' } } )
					}
				/>
			) ) }
			{ shown.length < all.length && (
				<Button variant="link" onClick={ () => setShowsAll( true ) }>
					{ sprintf(
						/* translators: %d: a number of settings. */
						__( 'More settings (%d)', 'data-machine' ),
						all.length - shown.length
					) }
				</Button>
			) }
		</div>
	);
};

/**
 * @param {Object}   props          Component props.
 * @param {string}   props.site     Address of the site it's on.
 * @param {string}   props.label    What it's for.
 * @param {string}   props.none     What choosing nothing means.
 * @param {string}   props.help     What it does.
 * @param {Object[]} props.places   The types there are.
 * @param {Object}   props.place    The chosen `type` and its `settings`, if any.
 * @param {Function} props.onChange Gets the same.
 */
const PlaceField = ( { site, label, none, help, places, place, onChange } ) => (
	<div>
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			help={ places.find( ( { type } ) => type === place?.type )?.description || help }
			value={ place?.type ?? '' }
			options={ [
				{ value: '', label: none },
				...places.map( ( { type, name, needs } ) => ( {
					value: type,
					label: needs
						? /* translators: %s: a service, like "Reddit". */
						  sprintf( __( '%s (connect an account first)', 'data-machine' ), name )
						: name,
					disabled: !! needs,
				} ) ),
			] }
			onChange={ ( type ) => onChange( type ? { type, settings: {} } : undefined ) }
		/>
		{ place && (
			<Settings key={ place.type } site={ site } place={ place } onChange={ onChange } />
		) }
	</div>
);

export default PlaceField;
