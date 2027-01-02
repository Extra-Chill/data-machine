/**
 * System Task Prompts Queries
 *
 * TanStack Query hooks for system task prompt CRUD via the
 * `datamachine/*-system-task-prompt*` abilities.
 *
 * @since 0.43.0
 */

/**
 * External dependencies
 */
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { executeAbility } from '@shared/utils/api';

const PROMPTS_KEY = [ 'system-task-prompts' ];

/**
 * Fetch all system task prompt definitions with overrides.
 */
export const useSystemTaskPrompts = () =>
	useQuery( {
		queryKey: PROMPTS_KEY,
		queryFn: async () => {
			const result = await executeAbility( 'list-system-task-prompts', {}, { method: 'GET' } );
			if ( ! result.success ) {
				throw new Error(
					result.message || 'Failed to fetch task prompts'
				);
			}
			return result.prompts || [];
		},
		staleTime: 60 * 1000,
	} );

/**
 * Save a prompt override.
 */
export const useSavePrompt = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: async ( { taskType, promptKey, prompt } ) => {
			const result = await executeAbility( 'set-system-task-prompt', {
				task_type: taskType,
				prompt_key: promptKey,
				prompt,
			} );
			if ( ! result.success ) {
				throw new Error(
					result.message || 'Failed to save prompt'
				);
			}
			return result;
		},
		onSuccess: () => {
			queryClient.invalidateQueries( { queryKey: PROMPTS_KEY } );
		},
	} );
};

/**
 * Reset a prompt to its default.
 */
export const useResetPrompt = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: async ( { taskType, promptKey } ) => {
			const result = await executeAbility( 'reset-system-task-prompt', {
				task_type: taskType,
				prompt_key: promptKey,
			} );
			if ( ! result.success ) {
				throw new Error(
					result.message || 'Failed to reset prompt'
				);
			}
			return result;
		},
		onSuccess: () => {
			queryClient.invalidateQueries( { queryKey: PROMPTS_KEY } );
		},
	} );
};
