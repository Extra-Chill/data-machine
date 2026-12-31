/**
 * One automation in the list.
 */

/**
 * WordPress dependencies
 */
import { DropdownMenu, MenuGroup, MenuItem, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import { describeSchedule, describeWork, formatDate, formatRelative, toDate } from '../describe';

const Time = ( { date } ) => (
	<time dateTime={ date.toISOString() } title={ formatDate( date ) }>
		{ formatRelative( date ) }
	</time>
);

const LastRun = ( { automation: { is_running: running, last_run: last, last_run_status: status } } ) => {
	if ( running ) {
		return __( 'Running…', 'data-machine' );
	}
	if ( ! last ) {
		return __( 'Hasn’t run yet', 'data-machine' );
	}
	const [ outcome, ...reason ] = ( status ?? '' ).split( ' - ' );
	const outcomes = {
		failed: __( 'Failed', 'data-machine' ),
		completed_no_items: __( 'Nothing new', 'data-machine' ),
		agent_skipped: __( 'Skipped by the agent', 'data-machine' ),
		cancelled: __( 'Cancelled', 'data-machine' ),
	};
	return (
		<>
			<Time date={ toDate( last ) } />
			{ outcomes[ outcome ] && (
				<span
					className={ `datamachine-automations-note ${
						outcome === 'failed' ? 'datamachine-status--error' : ''
					}` }
				>
					{ outcomes[ outcome ] }
					{ outcome === 'failed' && reason.length > 0 && `: ${ reason.join( ' - ' ).replaceAll( '_', ' ' ) }` }
				</span>
			) }
		</>
	);
};

const AutomationRow = ( { item, showSite, change, onChange, onEdit, onAddAnother, onDelete } ) => {
	const { automation, group, siteName, editUrl } = item;
	const { flow_name: name, enabled, next_run: next } = automation;
	const isBusy = change?.isPending;
	const isOn =
		isBusy && [ 'pause', 'resume' ].includes( change.variables.change )
			? change.variables.change === 'resume'
			: enabled;
	return (
		<tr>
			<td className="column-primary">
				<strong>{ name }</strong>
				{ group && group !== name && (
					<span className="datamachine-automations-note">{ group }</span>
				) }
				{ change?.error && (
					<span role="alert" className="datamachine-automations-note datamachine-status--error">
						{ change.error.message }
					</span>
				) }
			</td>
			<td className="datamachine-automations-does">
				{ describeWork( automation ) }
				{ automation.source?.url && (
					<span className="datamachine-automations-note" title={ automation.source.url }>
						{ automation.source.url.replace( /^https?:\/\/(www\.)?/, '' ) }
					</span>
				) }
			</td>
			{ showSite && <td>{ siteName }</td> }
			<td>
				{ describeSchedule( automation.schedule ) }
				{ isOn && toDate( next ) > new Date() && (
					<span className="datamachine-automations-note">
						{ __( 'Next:', 'data-machine' ) } <Time date={ toDate( next ) } />
					</span>
				) }
			</td>
			<td>
				<LastRun
					automation={
						isBusy && change.variables.change === 'run'
							? { ...automation, is_running: true }
							: automation
					}
				/>
			</td>
			<td className="datamachine-automations-actions">
				<ToggleControl
					__nextHasNoMarginBottom
					label={
						<span className="screen-reader-text">
							{ sprintf(
								/* translators: %s: an automation's name. */
								__( 'Run %s', 'data-machine' ),
								name
							) }
						</span>
					}
					checked={ isOn }
					disabled={ isBusy }
					onChange={ ( on ) => onChange( on ? 'resume' : 'pause' ) }
				/>
				<DropdownMenu
					icon="ellipsis"
					label={ sprintf(
						/* translators: %s: an automation's name. */
						__( 'Actions for %s', 'data-machine' ),
						name
					) }
					popoverProps={ { placement: 'bottom-end' } }
				>
					{ ( { onClose } ) => {
						const choose = ( action ) => () => {
							onClose();
							action();
						};
						return (
							<>
								<MenuGroup>
									<MenuItem
										disabled={ isBusy || automation.is_running }
										onClick={ choose( () => onChange( 'run' ) ) }
									>
										{ __( 'Run now', 'data-machine' ) }
									</MenuItem>
									<MenuItem disabled={ isBusy } onClick={ choose( onEdit ) }>
										{ __( 'Edit', 'data-machine' ) }
									</MenuItem>
									<MenuItem disabled={ isBusy } onClick={ choose( onAddAnother ) }>
										{ __( 'Add another like this', 'data-machine' ) }
									</MenuItem>
									{ editUrl && (
										<MenuItem href={ editUrl }>{ __( 'Edit steps', 'data-machine' ) }</MenuItem>
									) }
								</MenuGroup>
								<MenuGroup>
									<MenuItem isDestructive disabled={ isBusy } onClick={ choose( onDelete ) }>
										{ __( 'Delete', 'data-machine' ) }
									</MenuItem>
								</MenuGroup>
							</>
						);
					} }
				</DropdownMenu>
			</td>
		</tr>
	);
};

export default AutomationRow;
