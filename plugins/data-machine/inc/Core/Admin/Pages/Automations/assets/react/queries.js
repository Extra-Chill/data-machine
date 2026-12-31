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

const run = async ( ability, input ) => {
	const result = await executeAbility( ability, input );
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
		queryFn: async () => ( await run( 'list-automations', {} ) ).sites,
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

const readFlow = async ( site, id ) => {
	const [ flow ] = ( await runOn( site, 'get-flows', { flow_id: id } ) ).flows ?? [];
	if ( ! flow ) {
		throw new Error( __( 'This automation is no longer there.', 'data-machine' ) );
	}
	return flow;
};

/**
 * What an automation is asked to do each time, or null when it takes turns with several.
 *
 * @param {string} site               Address of the site it's on.
 * @param {Object} automation         Automation.
 * @param {number} automation.flow_id Its ID.
 * @param {Object} automation.work    The step that asks it.
 */
export const useInstruction = ( site, { flow_id: id, work } ) =>
	useQuery( {
		queryKey: [ 'automation-instruction', site, id ],
		queryFn: async () => {
			const step = ( await readFlow( site, id ) ).flow_config?.[ work.step_id ] ?? {};
			if ( work.type === 'message' ) {
				return step.flow_step_settings?.message ?? '';
			}
			const prompts = step.prompt_queue ?? [];
			return prompts.length > 1 ? null : prompts[ 0 ]?.prompt ?? '';
		},
		enabled: !! work,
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
