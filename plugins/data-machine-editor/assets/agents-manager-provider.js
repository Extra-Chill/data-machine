/**
 * Agents Manager provider: gives the editor chat's agent the datamachine/show-diff tool.
 *
 * The agent stages a change with a Data Machine content ability in preview mode, which returns an
 * action_id, then calls show-diff with it. The tool shows the change as datamachine/diff blocks in
 * place of the blocks it edits and resolves once the user accepts or rejects it, so the agent's
 * next turn knows the decision.
 *
 * Loaded by Agents Manager as an ES module (agents_manager_agent_providers); it uses the block
 * editor's wp globals.
 */

export const providerId = 'data-machine-editor';

const SHOW_DIFF = 'datamachine/show-diff';
const RESOLVED_EVENT = 'datamachine-editor:resolved';

const showDiffAbility = {
	name: SHOW_DIFF,
	label: 'Show a change for review',
	category: 'data-machine',
	description:
		'Shows a staged Data Machine content change as an inline diff in the open block editor and waits for the user to accept or reject it. Input: the action_id a Data Machine content ability returned in preview mode, for the post open in the editor. Output: the decision, "accepted" or "rejected"; an accepted change is saved to the post.',
	input_schema: {
		type: 'object',
		properties: {
			action_id: {
				type: 'string',
				description: 'The action_id of the staged change.',
			},
		},
		required: [ 'action_id' ],
		additionalProperties: false,
	},
};

const result = ( success, message, details ) => ( {
	result: { success, message, ...( details ? { details } : {} ) },
	returnToAgent: true,
} );

const editorReady = () =>
	typeof wp !== 'undefined' &&
	wp.data?.select( 'core/block-editor' ) &&
	wp.data?.select( 'core/editor' )?.getCurrentPostId?.() &&
	wp.blocks?.getBlockType( 'datamachine/diff' );

async function getAction( actionId ) {
	const response = await wp.apiFetch( {
		path: '/wp-abilities/v1/abilities/datamachine/get-pending-action/run',
		method: 'POST',
		data: { input: { action_id: actionId } },
	} );
	return response?.success ? response.action : null;
}

/**
 * The diff block for a staged single-block edit, or an error message. A diff block shows one
 * find-and-replace inside one block and resolves the whole action, so larger changes are refused.
 *
 * @param {Object}   action Pending action from datamachine/get-pending-action.
 * @param {Object[]} blocks The editor's top-level blocks.
 * @return {Object} `{ target, block }` or `{ error }`.
 */
function diffBlock( action, blocks ) {
	const preview = action.preview ?? {};
	const items = Array.isArray( preview.items ) ? preview.items : [];
	if ( preview.diffType !== 'edit' || items.length !== 1 ) {
		return {
			error: 'show-diff shows one block edit per change; stage each edit as its own change.',
		};
	}
	const item = items[ 0 ];
	const target = blocks[ Number( item.block_index ) ];
	// block_index counts the saved post's blocks; unsaved editor changes can shift them.
	if (
		! target ||
		! wp.blocks
			.serialize( [ target ] )
			.includes( item.originalContent ?? '' )
	) {
		return {
			error: `Block ${ item.block_index } in the editor does not contain the text being replaced; save the post and stage the change again.`,
		};
	}
	return {
		target,
		block: wp.blocks.createBlock( 'datamachine/diff', {
			actionId: action.action_id,
			diffType: 'edit',
			originalContent: item.originalContent ?? '',
			replacementContent: item.replacementContent ?? '',
			summary: preview.summary ?? '',
			status: 'pending',
			originalBlockContent: wp.blocks.serialize( [ target ] ),
			originalBlockType: target.name,
		} ),
	};
}

async function showDiff( args ) {
	const actionId = typeof args?.action_id === 'string' ? args.action_id : '';
	if ( ! actionId ) {
		return result( false, 'action_id is required.' );
	}
	if ( ! editorReady() ) {
		return result( false, 'No post is open in the block editor.' );
	}
	const action = await getAction( actionId );
	if ( ! action || action.status !== 'pending' ) {
		return result( false, `No pending change ${ actionId }.` );
	}
	const postId = wp.data.select( 'core/editor' ).getCurrentPostId();
	const actionPostId = Number(
		action.context?.post_id ?? action.apply_input?.post_id ?? 0
	);
	if ( actionPostId && actionPostId !== postId ) {
		return result(
			false,
			`Change ${ actionId } is for post ${ actionPostId }, not the open post ${ postId }.`
		);
	}

	const { target, block, error } = diffBlock(
		action,
		wp.data.select( 'core/block-editor' ).getBlocks()
	);
	if ( error ) {
		return result( false, error );
	}

	const decided = new Promise( ( resolve ) => {
		const onResolved = ( event ) => {
			if ( event.detail?.actionId !== actionId ) {
				return;
			}
			document.removeEventListener( RESOLVED_EVENT, onResolved );
			resolve( event.detail );
		};
		document.addEventListener( RESOLVED_EVENT, onResolved );
	} );

	wp.data
		.dispatch( 'core/block-editor' )
		.replaceBlock( target.clientId, block );

	const outcome = await decided;
	const details = { decision: outcome.decision, action_id: actionId };
	return outcome.success
		? result( true, `The user ${ outcome.decision } the change.`, details )
		: result(
				false,
				`Resolving the change failed: ${
					outcome.error ?? 'unknown error'
				}.`,
				details
		  );
}

export const toolProvider = {
	// Offered on every block editor screen; the editor's own state is checked when the tool runs.
	getAbilities: async () =>
		document.body?.classList.contains( 'block-editor-page' )
			? [ showDiffAbility ]
			: [],
	executeAbility: async ( name, args ) => {
		if ( name !== SHOW_DIFF ) {
			throw new Error( `Unknown ability ${ name }` );
		}
		return showDiff( args );
	},
};
