/**
 * ActionResolver — accept/reject logic with DM REST API communication.
 *
 * Delegates each decision to the editor bridge endpoint
 * `/datamachine/v1/editor/actions/resolve`, which in turn routes to core's
 * unified ResolvePendingActionAbility.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
/**
 * Internal dependencies
 */
import { ContentUpdater } from './ContentUpdater';
import { FindDiffBlocks } from './FindDiffBlocks';
import { actionTracker } from '../editor/ActionTracker';
import type {
	DiffBlockAttributes,
	ActionDecision,
	ResolvePayload,
	ResolveResponse,
} from '../types';

export class ActionResolver {
	/**
	 * Handle accepting a pending action.
	 * @param attributes
	 * @param clientId
	 * @param currentPostId
	 * @param suppressContinuation
	 */
	static async handleAccept(
		attributes: DiffBlockAttributes,
		clientId: string,
		currentPostId: number,
		suppressContinuation = false
	): Promise< { success: boolean } > {
		const { toolCallId, actionId } = attributes;

		try {
			ContentUpdater.removeDiffWrapper( clientId, true );

			const responseData = await ActionResolver.sendUserDecision(
				'accepted',
				{
					tool_call_id: toolCallId,
					action_id: actionId,
					post_id: currentPostId,
				}
			);

			if ( responseData.continue_chat && ! suppressContinuation ) {
				const remaining = FindDiffBlocks.findDiffBlocksByActionId(
					actionId
				).filter( ( b ) => b.attributes.status === 'pending' );

				if ( remaining.length === 0 ) {
					actionTracker.markDiffBlockResolved( clientId, 'accepted' );
				}
			}

			return { success: true };
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'Error accepting pending action:', error );
			throw error;
		}
	}

	/**
	 * Handle rejecting a pending action.
	 * @param attributes
	 * @param clientId
	 * @param currentPostId
	 * @param suppressContinuation
	 */
	static async handleReject(
		attributes: DiffBlockAttributes,
		clientId: string,
		currentPostId: number,
		suppressContinuation = false
	): Promise< { success: boolean } > {
		const { toolCallId, actionId } = attributes;

		try {
			ContentUpdater.removeDiffWrapper( clientId, false );

			const responseData = await ActionResolver.sendUserDecision(
				'rejected',
				{
					tool_call_id: toolCallId,
					action_id: actionId,
					post_id: currentPostId,
				}
			);

			if ( responseData.continue_chat && ! suppressContinuation ) {
				const remaining = FindDiffBlocks.findDiffBlocksByActionId(
					actionId
				).filter( ( b ) => b.attributes.status === 'pending' );

				if ( remaining.length === 0 ) {
					actionTracker.markDiffBlockResolved( clientId, 'rejected' );
				}
			}

			return { success: true };
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'Error rejecting pending action:', error );
			throw error;
		}
	}

	/**
	 * Resolves the pending action through the Agents API's resolve-pending-action ability, which
	 * applies an accepted change, and announces the decision on the document as
	 * `datamachine-editor:resolved` for whatever is waiting on it, such as the editor chat's
	 * show-diff tool.
	 * @param decision
	 * @param data
	 */
	static async sendUserDecision(
		decision: ActionDecision,
		data: ResolvePayload
	): Promise< ResolveResponse > {
		let response: ResolveResponse;
		try {
			const output = await apiFetch< {
				success?: boolean;
				error?: string;
			} >( {
				path: '/wp-abilities/v1/abilities/agents/resolve-pending-action/run',
				method: 'POST',
				data: { input: { action_id: data.action_id, decision } },
			} );
			const success = output?.success !== false;
			response = {
				success,
				continue_chat: success,
				decision,
				action_id: data.action_id,
				error: output?.error,
			};
		} catch ( error ) {
			response = {
				success: false,
				continue_chat: false,
				decision,
				action_id: data.action_id,
				error:
					error instanceof Error
						? error.message
						: ( error as { message?: string } )?.message ??
						  String( error ),
			};
		}
		document.dispatchEvent(
			new CustomEvent( 'datamachine-editor:resolved', {
				detail: {
					actionId: data.action_id,
					decision,
					success: response.success,
					error: response.error,
				},
			} )
		);
		return response;
	}

	/**
	 * Trigger chat continuation after all pending actions in a tool call are resolved.
	 * @param sessionId
	 */
	static async triggerChatContinuation(
		sessionId: string
	): Promise< unknown > {
		if ( ! sessionId ) {
			// eslint-disable-next-line no-console
			console.warn(
				'ActionResolver: No session ID for chat continuation'
			);
			return undefined;
		}

		try {
			const response = await apiFetch( {
				path: '/datamachine/v1/chat/continue',
				method: 'POST',
				data: { session_id: sessionId },
			} );

			return response;
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error( 'ActionResolver: Chat continuation failed:', error );
			throw error;
		}
	}

	/**
	 * Create action handlers with proper context.
	 * @param attributes
	 * @param clientId
	 * @param currentPostId
	 * @param setIsProcessing
	 * @param setAttributes
	 */
	static createActionHandlers(
		attributes: DiffBlockAttributes,
		clientId: string,
		currentPostId: number,
		setIsProcessing: ( v: boolean ) => void,
		setAttributes: ( attrs: Partial< DiffBlockAttributes > ) => void
	): {
		handleAccept: () => Promise< void >;
		handleReject: () => Promise< void >;
	} {
		const handleAccept = async () => {
			setIsProcessing( true );
			try {
				setAttributes( { status: 'accepted' } );
				await ActionResolver.handleAccept(
					attributes,
					clientId,
					currentPostId
				);
			} catch {
				setAttributes( { status: 'pending' } );
			} finally {
				setIsProcessing( false );
			}
		};

		const handleReject = async () => {
			setIsProcessing( true );
			try {
				setAttributes( { status: 'rejected' } );
				await ActionResolver.handleReject(
					attributes,
					clientId,
					currentPostId
				);
			} catch {
				setAttributes( { status: 'pending' } );
			} finally {
				setIsProcessing( false );
			}
		};

		return { handleAccept, handleReject };
	}
}
