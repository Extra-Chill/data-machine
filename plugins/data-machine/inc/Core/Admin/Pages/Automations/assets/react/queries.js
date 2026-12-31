/**
 * The automations and what can be done to them.
 */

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
			run( 'run-on-site', {
				site,
				ability: `datamachine/${ change }-flow`,
				input: { flow_id: id },
			} ),
		onSettled: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
};
