/**
 * ActionResolver — accept or reject the pending action behind a diff block.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
/**
 * Internal dependencies
 */
import { ContentUpdater } from './ContentUpdater';
import type { ActionDecision } from '../types';

/** Document event announcing every decision, e.g. for datamachine/show-diff. */
export const RESOLVED_EVENT = 'datamachine-editor:resolved';

/**
 * Resolves the pending action through the Agents API's resolve-pending-action ability, which
 * applies an accepted change. On success the diff block is replaced by the accepted or original
 * content. The outcome is announced as a `datamachine-editor:resolved` document event
 * (`detail`: actionId, decision, success, error).
 *
 * @param actionId Pending action ID.
 * @param decision The user's decision.
 * @param clientId Client ID of the diff block.
 * @return Whether the action was resolved.
 */
export async function resolveAction(
	actionId: string,
	decision: ActionDecision,
	clientId: string
): Promise< boolean > {
	let error: string | undefined;
	try {
		const output = await apiFetch< { success?: boolean; error?: string } >(
			{
				path: '/wp-abilities/v1/abilities/agents/resolve-pending-action/run',
				method: 'POST',
				data: { input: { action_id: actionId, decision } },
			}
		);
		if ( output?.success === false ) {
			error = output.error ?? 'Resolution failed.';
		}
	} catch ( caught ) {
		error = ( caught as { message?: string } )?.message ?? String( caught );
	}

	const success = error === undefined;
	if ( success ) {
		ContentUpdater.removeDiffWrapper( clientId, decision === 'accepted' );
	}
	document.dispatchEvent(
		new CustomEvent( RESOLVED_EVENT, {
			detail: { actionId, decision, success, error },
		} )
	);
	return success;
}
