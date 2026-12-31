/**
 * Everything Data Machine does by itself, here and on the other sites of a network that works
 * together. What failed comes first, then what people set up, then the rest.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, SearchControl, SelectControl, Spinner } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
/**
 * External dependencies
 */
import ConfirmationModal from '@shared/components/ConfirmationModal';
import Pagination from '@shared/components/Pagination';
/**
 * Internal dependencies
 */
import { AddAnother, AddAutomation, EditAutomation } from './components/AutomationForm';
import AutomationRow from './components/AutomationRow';
import { describeWork } from './describe';
import { useAutomations, useChangeAutomation } from './queries';

const PER_PAGE = 50;

// A paused one that failed waits for nobody.
const hasFailed = ( { enabled, is_running: running, last_run_status: status } ) =>
	enabled && ! running && !! status?.startsWith( 'failed' );

const FILTERS = {
	all: { label: __( 'All', 'data-machine' ), matches: () => true },
	failed: { label: __( 'Failed', 'data-machine' ), matches: hasFailed },
	paused: { label: __( 'Paused', 'data-machine' ), matches: ( { enabled } ) => ! enabled },
};

const rank = ( automation ) => ( hasFailed( automation ) ? 0 : 2 ) - ( automation.owned ? 1 : 0 );

// A pipeline is a group once it has several.
const countByPipeline = ( automations ) => {
	const counts = {};
	automations.forEach( ( { pipeline_id: id } ) => ( counts[ id ] = ( counts[ id ] ?? 0 ) + 1 ) );
	return counts;
};

const toItems = ( sites ) =>
	sites
		.flatMap( ( { site, name: siteName, editor, automations } ) => {
			const counts = countByPipeline( automations );
			return automations.map( ( automation ) => ( {
				key: `${ site } ${ automation.flow_id }`,
				site,
				siteName,
				automation,
				group: counts[ automation.pipeline_id ] > 1 ? automation.group : '',
				editUrl:
					editor &&
					addQueryArgs( editor, { pipeline: automation.pipeline_id, flow: automation.flow_id } ),
				words: [
					automation.flow_name,
					automation.group,
					describeWork( automation ),
					automation.source?.url,
					siteName,
					site,
				]
					.join( ' ' )
					.toLowerCase(),
			} ) );
		} )
		.sort(
			( a, b ) =>
				rank( a.automation ) - rank( b.automation ) ||
				a.automation.flow_name.localeCompare( b.automation.flow_name, undefined, { numeric: true } )
		);

const AutomationsApp = () => {
	const change = useChangeAutomation();
	const { data: sites, isPending, error, refetch } = useAutomations( change.variables );
	const [ filter, setFilter ] = useState( 'all' );
	const [ site, setSite ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ deleting, setDeleting ] = useState();
	const [ editing, setEditing ] = useState();
	const [ adding, setAdding ] = useState( false );
	const [ copying, setCopying ] = useState();
	const [ added, setAdded ] = useState();
	const items = useMemo( () => toItems( sites ?? [] ), [ sites ] );

	const onSite = items.filter( ( item ) => ! site || item.site === site );
	const wanted = search.trim().toLowerCase();
	const found = onSite.filter(
		( { automation, words } ) => FILTERS[ filter ].matches( automation ) && words.includes( wanted )
	);
	// Deleting the last ones of a page leaves an earlier one.
	const shownPage = Math.min( page, Math.max( 1, Math.ceil( found.length / PER_PAGE ) ) );
	const shown = found.slice( ( shownPage - 1 ) * PER_PAGE, shownPage * PER_PAGE );
	const showSite = ( sites?.length ?? 0 ) > 1;
	const narrow =
		( set ) =>
		( value ) => {
			set( value );
			setPage( 1 );
		};
	const pipelinesUrl = window.dataMachineConfig?.pipelinesUrl;

	return (
		<div className="datamachine-automations">
			<h1 className="wp-heading-inline">{ __( 'Automations', 'data-machine' ) }</h1>
			<Button
				variant="primary"
				size="compact"
				disabled={ ! sites }
				onClick={ () => setAdding( true ) }
			>
				{ __( 'Add automation', 'data-machine' ) }
			</Button>
			<p>
				{ __( 'What Data Machine does by itself.', 'data-machine' ) }{ ' ' }
				<a href={ pipelinesUrl }>{ __( 'Build one from steps', 'data-machine' ) }</a>
			</p>
			{ added && (
				<Notice status="success" onRemove={ () => setAdded( undefined ) }>
					{ sprintf(
						/* translators: %s: an automation's name. */
						__( 'Added %s.', 'data-machine' ),
						added
					) }
				</Notice>
			) }
			{ sites
				?.filter( ( listed ) => listed.error )
				.map( ( listed ) => (
					<Notice key={ listed.site } status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: a site's name. 2: what went wrong. */
							__( 'Couldn’t load the automations of %1$s: %2$s', 'data-machine' ),
							listed.name,
							listed.error
						) }
					</Notice>
				) ) }
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [ { label: __( 'Try again', 'data-machine' ), onClick: refetch } ] }
				>
					{ error.message }
				</Notice>
			) }
			{ isPending && (
				<div className="datamachine-automations-loading">
					<Spinner /> { __( 'Loading automations…', 'data-machine' ) }
				</div>
			) }
			{ sites && items.length === 0 && (
				<div className="datamachine-automations-empty">
					{ __( 'Nothing runs by itself yet.', 'data-machine' ) }
				</div>
			) }
			{ items.length > 0 && (
				<>
					<div className="datamachine-automations-filters">
						<ul className="subsubsub">
							{ Object.entries( FILTERS ).map( ( [ id, { label, matches } ] ) => (
								<li key={ id }>
									<button
										type="button"
										className={ `button-link ${ id === filter ? 'current' : '' }` }
										aria-current={ id === filter ? 'true' : undefined }
										onClick={ () => narrow( setFilter )( id ) }
									>
										{ label }{ ' ' }
										<span className="count">
											({ onSite.filter( ( { automation } ) => matches( automation ) ).length.toLocaleString() })
										</span>
									</button>
								</li>
							) ) }
						</ul>
						{ showSite && (
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								hideLabelFromVision
								label={ __( 'Site', 'data-machine' ) }
								value={ site }
								options={ [
									{ value: '', label: __( 'All sites', 'data-machine' ) },
									...sites.map( ( listed ) => ( { value: listed.site, label: listed.name } ) ),
								] }
								onChange={ narrow( setSite ) }
							/>
						) }
						<SearchControl
							__nextHasNoMarginBottom
							label={ __( 'Search automations', 'data-machine' ) }
							placeholder={ __( 'Search automations', 'data-machine' ) }
							value={ search }
							onChange={ narrow( setSearch ) }
						/>
					</div>
					{ shown.length > 0 ? (
						<div className="datamachine-automations-table">
							<table className="widefat striped">
								<thead>
									<tr>
										<th scope="col" className="column-primary">{ __( 'Name', 'data-machine' ) }</th>
										<th scope="col">{ __( 'What it does', 'data-machine' ) }</th>
										{ showSite && <th scope="col">{ __( 'Site', 'data-machine' ) }</th> }
										<th scope="col">{ __( 'Schedule', 'data-machine' ) }</th>
										<th scope="col">{ __( 'Last run', 'data-machine' ) }</th>
										<th scope="col">
											<span className="screen-reader-text">{ __( 'Actions', 'data-machine' ) }</span>
										</th>
									</tr>
								</thead>
								<tbody>
									{ shown.map( ( item ) => (
										<AutomationRow
											key={ item.key }
											item={ item }
											showSite={ showSite }
											change={ change.variables?.key === item.key ? change : undefined }
											onChange={ ( wantedChange ) =>
												change.mutate( {
													key: item.key,
													site: item.site,
													id: item.automation.flow_id,
													change: wantedChange,
												} )
											}
											onEdit={ () => setEditing( item ) }
											onAddAnother={ () => setCopying( item ) }
											onDelete={ () => setDeleting( item ) }
										/>
									) ) }
								</tbody>
							</table>
						</div>
					) : (
						<div className="datamachine-automations-empty">
							{ __( 'No automations match.', 'data-machine' ) }
						</div>
					) }
					<Pagination
						page={ shownPage }
						perPage={ PER_PAGE }
						total={ found.length }
						onPageChange={ setPage }
						itemLabel={ __( 'automations', 'data-machine' ) }
					/>
				</>
			) }
			{ adding && (
				<AddAutomation
					sites={ sites.filter( ( listed ) => ! listed.error ) }
					onAdded={ setAdded }
					onClose={ () => setAdding( false ) }
				/>
			) }
			{ copying && (
				<AddAnother
					item={ copying }
					onAdded={ setAdded }
					onClose={ () => setCopying( undefined ) }
				/>
			) }
			{ editing && (
				<EditAutomation item={ editing } onClose={ () => setEditing( undefined ) } />
			) }
			{ deleting && (
				<ConfirmationModal
					title={ sprintf(
						/* translators: %s: an automation's name. */
						__( 'Delete %s?', 'data-machine' ),
						deleting.automation.flow_name
					) }
					confirmButtonText={ __( 'Delete', 'data-machine' ) }
					onCancel={ () => setDeleting( undefined ) }
					onConfirm={ () => {
						change.mutate( {
							key: deleting.key,
							site: deleting.site,
							id: deleting.automation.flow_id,
							change: 'delete',
						} );
						setDeleting( undefined );
					} }
				>
					<p>
						{ __(
							'It won’t run again. What it made stays. You can’t undo this.',
							'data-machine'
						) }
					</p>
				</ConfirmationModal>
			) }
		</div>
	);
};

export default AutomationsApp;
