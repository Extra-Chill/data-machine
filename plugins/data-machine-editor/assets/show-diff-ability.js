/**
 * Registers datamachine/show-diff with the WordPress client-side Abilities API, so any editor
 * assistant that reads abilities from the @wordpress/abilities store can offer it.
 *
 * The caller stages a change with a Data Machine content ability in preview mode, which returns an
 * action_id, then runs show-diff with it. The ability shows the change as a datamachine/diff block
 * in place of the block it edits and resolves once the user accepts or rejects it.
 *
 * Loaded as a script module in the block editor; it uses the editor's wp globals.
 */
/**
 * WordPress dependencies
 */
import {
	getAbilityCategory,
	registerAbility,
	registerAbilityCategory,
} from '@wordpress/abilities';

const CATEGORY = 'datamachine-editor';
const SHOW_DIFF = 'datamachine/show-diff';
const RESOLVED_EVENT = 'datamachine-editor:resolved';

const showDiffAbility = {
	name: SHOW_DIFF,
	label: 'Show a change for review',
	category: CATEGORY,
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
	output_schema: {
		type: 'object',
		properties: {
			decision: { type: 'string', enum: [ 'accepted', 'rejected' ] },
			action_id: { type: 'string' },
		},
		required: [ 'decision', 'action_id' ],
	},
};

const editorReady = () =>
	typeof wp !== 'undefined' &&
	wp.data?.select( 'core/block-editor' ) &&
	wp.data?.select( 'core/editor' )?.getCurrentPostId?.() &&
	wp.blocks?.getBlockType( 'datamachine/diff' );

async function getAction( actionId ) {
	const response = await wp.apiFetch( {
		path: '/wp-abilities/v1/abilities/agents/get-pending-action/run',
		method: 'POST',
		data: { input: { action_id: actionId } },
	} );
	return response?.action ?? null;
}

/**
 * The diff block for a staged single-block edit, or an error message. A diff block shows one
 * find-and-replace inside one block and resolves the whole action, so larger changes are refused.
 *
 * @param {Object}   action Pending action from agents/get-pending-action.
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
		} ),
	};
}

async function showDiff( args ) {
	const actionId = typeof args?.action_id === 'string' ? args.action_id : '';
	if ( ! actionId ) {
		throw new Error( 'action_id is required.' );
	}
	if ( ! editorReady() ) {
		throw new Error( 'No post is open in the block editor.' );
	}
	const action = await getAction( actionId );
	if ( ! action || action.status !== 'pending' ) {
		throw new Error( `No pending change ${ actionId }.` );
	}
	const postId = wp.data.select( 'core/editor' ).getCurrentPostId();
	const actionPostId = Number(
		action.metadata?.datamachine?.context?.post_id ??
			action.apply_input?.post_id ??
			0
	);
	if ( actionPostId && actionPostId !== postId ) {
		throw new Error(
			`Change ${ actionId } is for post ${ actionPostId }, not the open post ${ postId }.`
		);
	}

	const { target, block, error } = diffBlock(
		action,
		wp.data.select( 'core/block-editor' ).getBlocks()
	);
	if ( error ) {
		throw new Error( error );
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

	// A diff block saves nothing, so hold saves until the user decides.
	const lock = `datamachine-diff-${ actionId }`;
	wp.data.dispatch( 'core/editor' ).lockPostSaving( lock );
	wp.data
		.dispatch( 'core/block-editor' )
		.replaceBlock( target.clientId, block );

	const outcome = await decided;
	wp.data.dispatch( 'core/editor' ).unlockPostSaving( lock );
	if ( ! outcome.success ) {
		throw new Error(
			`Resolving the change failed: ${
				outcome.error ?? 'unknown error'
			}.`
		);
	}
	return { decision: outcome.decision, action_id: actionId };
}

if ( ! getAbilityCategory( CATEGORY ) ) {
	await registerAbilityCategory( CATEGORY, {
		label: 'Data Machine Editor',
		description:
			'Reviewing Data Machine content changes in the block editor.',
	} );
}
await registerAbility( { ...showDiffAbility, callback: showDiff } );
