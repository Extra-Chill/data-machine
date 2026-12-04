/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Dashicon,
	PanelBody,
	SelectControl,
	ToggleControl,
} from '@wordpress/components';

interface CalendarBlockAttributes {
	defaultView: string;
	showSearch: boolean;
	showPastEvents: boolean;
	showFilters: boolean;
	showDateFilter: boolean;
	defaultDateRange: string;
	showScopePresets: boolean;
	scopePresets: string[];
	displayMode: 'date-groups' | 'month-grid';
}

interface EditProps {
	attributes: CalendarBlockAttributes;
	setAttributes: ( attrs: Partial< CalendarBlockAttributes > ) => void;
}

registerBlockType( 'data-machine-events/calendar', {
	edit: function Edit( { attributes, setAttributes }: EditProps ) {
		const { defaultView, showSearch, showScopePresets, displayMode } =
			attributes;

		const blockProps = useBlockProps( {
			className: 'data-machine-events-calendar-editor',
		} );

		return (
			<>
				<InspectorControls>
					<PanelBody
						title={ __(
							'Display Settings',
							'data-machine-events'
						) }
					>
						<SelectControl
							label={ __(
								'Default View',
								'data-machine-events'
							) }
							value={ defaultView }
							options={ [
								{
									label: __(
										'List View',
										'data-machine-events'
									),
									value: 'list',
								},
								{
									label: __(
										'Grid View',
										'data-machine-events'
									),
									value: 'grid',
								},
							] }
							onChange={ ( value ) =>
								setAttributes( { defaultView: value } )
							}
						/>

						<ToggleControl
							label={ __(
								'Show Search Box',
								'data-machine-events'
							) }
							checked={ showSearch }
							onChange={ ( value ) =>
								setAttributes( { showSearch: value } )
							}
						/>

						<ToggleControl
							label={ __(
								'Show Time Scope Presets',
								'data-machine-events'
							) }
							help={ __(
								'Show in-block filter chips (Today, Tonight, This Weekend, This Week, All) that re-filter this calendar via its scope mechanism. Default off (#373).',
								'data-machine-events'
							) }
							checked={ showScopePresets }
							onChange={ ( value ) =>
								setAttributes( { showScopePresets: value } )
							}
						/>

						<SelectControl
							label={ __(
								'Display Mode',
								'data-machine-events'
							) }
							help={ __(
								'Date-grouped list (default) or a month-grid calendar (issue #318). Mobile viewports fall back to the list automatically.',
								'data-machine-events'
							) }
							value={ displayMode ?? 'date-groups' }
							options={ [
								{
									label: __(
										'Date-grouped list',
										'data-machine-events'
									),
									value: 'date-groups',
								},
								{
									label: __(
										'Month grid',
										'data-machine-events'
									),
									value: 'month-grid',
								},
							] }
							onChange={ ( value ) =>
								setAttributes( {
									displayMode:
										value === 'month-grid'
											? 'month-grid'
											: 'date-groups',
								} )
							}
						/>
					</PanelBody>
				</InspectorControls>

				<div { ...blockProps }>
					<div className="data-machine-events-calendar-placeholder">
						<div className="data-machine-events-calendar-icon">
							<Dashicon icon="calendar-alt" size={ 48 } />
						</div>
						<h3>
							{ __(
								'Data Machine Events Calendar',
								'data-machine-events'
							) }
						</h3>
						<p>
							{ __(
								'Displaying upcoming events in',
								'data-machine-events'
							) }{ ' ' }
							{ defaultView }{ ' ' }
							{ __(
								'view with chronological pagination',
								'data-machine-events'
							) }
						</p>
						{ showSearch && (
							<div className="data-machine-events-calendar-filters-preview">
								<p>
									<strong>
										{ __(
											'Search enabled for filtering events',
											'data-machine-events'
										) }
									</strong>
								</p>
							</div>
						) }
					</div>
				</div>
			</>
		);
	},
} );
