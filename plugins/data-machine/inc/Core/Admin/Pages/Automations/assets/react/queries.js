/**
 * The automations and what can be done to them.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
/**
 * External dependencies
 */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { executeAbility } from '@shared/utils/api';

const KEY = [ 'automations' ];

const run = async ( ability, input, options ) => {
	const result = await executeAbility( ability, input, options );
	if ( ! result.success ) {
		throw new Error( result.message );
	}
	return result;
};

const runOn = ( site, ability, input ) =>
	run( 'run-on-site', { site, ability: `datamachine/${ ability }`, input } );

/**
 * Every automation the user may manage, each with the site it's on.
 *
 * @param {Object} started The change the user made last. One they ran is followed until it ends: in a
 *                         long list something else always runs.
 */
export const useAutomations = ( started ) =>
	useQuery( {
		queryKey: KEY,
		queryFn: async () => ( await run( 'list-automations', {}, { method: 'GET' } ) ).sites,
		staleTime: 30_000,
		refetchInterval: ( { state } ) =>
			started?.change === 'run' &&
			state.data
				?.find( ( { site } ) => site === started.site )
				?.automations.find( ( { flow_id: id } ) => id === started.id )?.is_running
				? 5_000
				: false,
		retry: false,
	} );

/** Pauses, resumes, runs or deletes an automation, on the site it's on. */
export const useChangeAutomation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { site, id, change } ) =>
			runOn( site, `${ change }-flow`, { flow_id: id } ),
		onSettled: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
};

/**
 * What a new automation on a site can read from and send its result to, and who can do it.
 *
 * @param {string} site Address of the site.
 */
export const useAutomationOptions = ( site ) =>
	useQuery( {
		queryKey: [ 'automation-options', site ],
		queryFn: () => runOn( site, 'get-automation-options', {} ),
		retry: false,
	} );

/**
 * The settings of a source or destination, by key.
 *
 * @param {string} site   Address of the site.
 * @param {string} type   Its type.
 * @param {string} search Narrows settings with many choices.
 */
export const usePlaceSettings = ( site, type, search ) =>
	useQuery( {
		queryKey: [ 'automation-options', site, type, search ],
		queryFn: async () =>
			( await runOn( site, 'get-automation-options', { type, search } ) ).settings,
		placeholderData: ( previous ) => previous,
		retry: false,
	} );

export const useCreateAutomation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { site, input } ) => runOn( site, 'create-automation', input ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
};

/** Adds an automation that shares the steps of another. */
export const useAddAnother = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { site, input } ) => runOn( site, 'add-another-automation', input ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
};

const readFlow = async ( site, id ) => {
	const [ flow ] = ( await runOn( site, 'get-flows', { flow_id: id } ) ).flows ?? [];
	if ( ! flow ) {
		throw new Error( __( 'This automation is no longer there.', 'data-machine' ) );
	}
	return flow;
};

/**
 * The `instruction` of an automation, or null when it takes turns with several, and the `settings`
 * of what it reads.
 *
 * @param {string} site               Address of the site it's on.
 * @param {Object} automation         Automation.
 * @param {number} automation.flow_id Its ID.
 * @param {Object} automation.work    The step that asks it.
 * @param {Object} automation.source  What it reads.
 */
export const useDetails = ( site, { flow_id: id, work, source } ) =>
	useQuery( {
		queryKey: [ 'automation-details', site, id ],
		queryFn: async () => {
			const steps = ( await readFlow( site, id ) ).flow_config ?? {};
			const step = steps[ work?.step_id ] ?? {};
			const prompts = step.prompt_queue ?? [];
			const written =
				work?.type === 'message'
					? step.flow_step_settings?.message ?? ''
					: prompts[ 0 ]?.prompt ?? '';
			const reads = Object.values( steps ).find( ( { handler_slugs: types } ) =>
				types?.includes( source?.type )
			);
			return {
				instruction: prompts.length > 1 ? null : written,
				settings: reads?.handler_configs?.[ source.type ] ?? {},
			};
		},
		staleTime: 0,
		gcTime: 0,
		refetchOnWindowFocus: false,
		retry: false,
	} );

export const useSaveAutomation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: async ( { site, automation: { flow_id: id, work }, changes } ) => {
			const { name, instruction, schedule } = changes;
			if ( instruction ) {
				await runOn( site, 'update-flow-step', {
					flow_step_id: work.step_id,
					...( work.type === 'ai'
						? { user_message: instruction }
						: { flow_step_settings: { message: instruction } } ),
				} );
			}
			if ( name || schedule ) {
				await runOn( site, 'update-flow', {
					flow_id: id,
					...( name && { flow_name: name } ),
					...( schedule && {
						// Saving a schedule replaces all of it, such as whether it's paused.
						scheduling_config: {
							...( await readFlow( site, id ) ).scheduling_config,
							interval: 'cron',
							cron_expression: schedule,
						},
					} ),
				} );
			}
		},
		// The first of two changes may have been saved.
		onSettled: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
};
