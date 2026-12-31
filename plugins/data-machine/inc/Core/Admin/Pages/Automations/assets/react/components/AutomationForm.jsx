/**
 * Adds an automation, or changes the name, instruction and schedule of one.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import PlaceField from './PlaceField';
import ScheduleField from './ScheduleField';
import {
	useAutomationOptions,
	useCreateAutomation,
	useInstruction,
	useSaveAutomation,
} from '../queries';

const FormModal = ( { title, submitLabel, canSubmit, mutation, onSubmit, onClose, children } ) => (
	<Modal
		title={ title }
		size="medium"
		onRequestClose={ () => ! mutation.isPending && onClose() }
		// Half a form is easily lost.
		shouldCloseOnClickOutside={ false }
	>
		<form
			className="datamachine-automation-form"
			onSubmit={ ( event ) => {
				event.preventDefault();
				if ( canSubmit && ! mutation.isPending ) {
					onSubmit();
				}
			} }
		>
			{ children }
			{ mutation.error && (
				<Notice status="error" isDismissible={ false }>
					{ mutation.error.message }
				</Notice>
			) }
			<div className="datamachine-modal-actions">
				<Button variant="tertiary" onClick={ onClose } disabled={ mutation.isPending }>
					{ __( 'Cancel', 'data-machine' ) }
				</Button>
				<Button
					variant="primary"
					type="submit"
					disabled={ ! canSubmit || mutation.isPending }
					isBusy={ mutation.isPending }
				>
					{ submitLabel }
				</Button>
			</div>
		</form>
	</Modal>
);

const Name = ( props ) => (
	<TextControl
		__next40pxDefaultSize
		__nextHasNoMarginBottom
		label={ __( 'Name', 'data-machine' ) }
		{ ...props }
	/>
);

const Instruction = ( props ) => (
	<TextareaControl
		__nextHasNoMarginBottom
		label={ __( 'What should it do?', 'data-machine' ) }
		rows={ 6 }
		{ ...props }
	/>
);

/**
 * @param {Object}   props         Component props.
 * @param {Object[]} props.sites   The sites it can be added to, the current one first.
 * @param {Function} props.onAdded Gets its name.
 * @param {Function} props.onClose Closes the form.
 */
export const AddAutomation = ( { sites, onAdded, onClose } ) => {
	const [ site, setSite ] = useState( sites[ 0 ].site );
	const [ name, setName ] = useState( '' );
	const [ instruction, setInstruction ] = useState( '' );
	const [ schedule, setSchedule ] = useState( '0 9 * * *' );
	const [ source, setSource ] = useState();
	const [ destination, setDestination ] = useState();
	const [ agent, setAgent ] = useState();
	const { data: options, error, isPending } = useAutomationOptions( site );
	const create = useCreateAutomation();
	const agents = options?.agents ?? [];
	const agentId = agent ?? agents[ 0 ]?.id;
	return (
		<FormModal
			title={ __( 'Add automation', 'data-machine' ) }
			submitLabel={ __( 'Add automation', 'data-machine' ) }
			canSubmit={ !! name.trim() && !! instruction.trim() && !! schedule && !! agentId }
			mutation={ create }
			onClose={ onClose }
			onSubmit={ () =>
				create.mutate(
					{
						site,
						input: {
							name,
							instruction,
							schedule,
							agent_id: agentId,
							...( source && { source } ),
							...( destination && { destination } ),
						},
					},
					{
						onSuccess: () => {
							onAdded( name.trim() );
							onClose();
						},
					}
				)
			}
		>
			{ sites.length > 1 && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Site', 'data-machine' ) }
					value={ site }
					options={ sites.map( ( { site: value, name: label } ) => ( { value, label } ) ) }
					onChange={ ( next ) => {
						// Sites offer different things.
						setSite( next );
						setSource( undefined );
						setDestination( undefined );
						setAgent( undefined );
					} }
				/>
			) }
			<Name value={ name } onChange={ setName } />
			<Instruction
				value={ instruction }
				onChange={ setInstruction }
				placeholder={ __( 'Write a short post about what’s new, with a link to it.', 'data-machine' ) }
			/>
			<ScheduleField onChange={ setSchedule } />
			{ isPending && <Spinner /> }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error.message }
				</Notice>
			) }
			{ options && (
				<>
					<PlaceField
						site={ site }
						label={ __( 'Read first', 'data-machine' ) }
						none={ __( 'Nothing', 'data-machine' ) }
						help={ __( 'It gets what’s new there, and does nothing when nothing is.', 'data-machine' ) }
						places={ options.sources }
						place={ source }
						onChange={ setSource }
					/>
					<PlaceField
						site={ site }
						label={ __( 'Send the result to', 'data-machine' ) }
						none={ __( 'A new conversation with the agent', 'data-machine' ) }
						places={ options.destinations }
						place={ destination }
						onChange={ setDestination }
					/>
					{ agents.length > 1 && (
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Agent', 'data-machine' ) }
							value={ String( agentId ) }
							options={ agents.map( ( { id, name: label } ) => ( { value: String( id ), label } ) ) }
							onChange={ ( id ) => setAgent( Number( id ) ) }
						/>
					) }
					{ agents.length === 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ __( 'This site has no agent to do it. Add one under Agents first.', 'data-machine' ) }
						</Notice>
					) }
				</>
			) }
		</FormModal>
	);
};

/**
 * @param {Object}   props                 Component props.
 * @param {Object}   props.item            Row of the list.
 * @param {string}   props.item.site       Address of the site it's on.
 * @param {Object}   props.item.automation Automation.
 * @param {Function} props.onClose         Closes the form.
 */
export const EditAutomation = ( { item: { site, automation }, onClose } ) => {
	const [ initial ] = useState( automation );
	const saved = useInstruction( site, initial );
	const save = useSaveAutomation();
	const [ name, setName ] = useState( initial.flow_name );
	const [ written, setWritten ] = useState();
	const [ schedule, setSchedule ] = useState( initial.schedule );
	const instruction = written ?? saved.data;
	const changes = {
		...( name.trim() !== initial.flow_name && { name: name.trim() } ),
		...( instruction && instruction !== saved.data && { instruction } ),
		...( schedule !== initial.schedule && { schedule } ),
	};
	return (
		<FormModal
			title={ __( 'Edit automation', 'data-machine' ) }
			submitLabel={ __( 'Save', 'data-machine' ) }
			canSubmit={
				!! name.trim() &&
				( written === undefined || !! written.trim() ) &&
				!! schedule &&
				Object.keys( changes ).length > 0
			}
			mutation={ save }
			onClose={ onClose }
			onSubmit={ () =>
				save.mutate( { site, automation: initial, changes }, { onSuccess: onClose } )
			}
		>
			<Name value={ name } onChange={ setName } />
			{ initial.work && saved.isPending && <Spinner /> }
			{ saved.error && (
				<Notice status="error" isDismissible={ false }>
					{ saved.error.message }
				</Notice>
			) }
			{ saved.data === null && (
				<p>
					{ __(
						'It takes turns with several instructions. Use Edit steps to change them.',
						'data-machine'
					) }
				</p>
			) }
			{ typeof instruction === 'string' && (
				<Instruction value={ instruction } onChange={ setWritten } />
			) }
			{ initial.schedule !== 'webhook' && (
				<ScheduleField initial={ initial.schedule } onChange={ setSchedule } />
			) }
		</FormModal>
	);
};
