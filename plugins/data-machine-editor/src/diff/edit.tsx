/**
 * Edit component for the datamachine/diff block.
 */

/**
 * WordPress dependencies
 */
import { useBlockProps, InnerBlocks } from '@wordpress/block-editor';
import { Button } from '@wordpress/components';
import { useState, useEffect } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
/**
 * Internal dependencies
 */
import { DiffRenderer } from './DiffRenderer';
import { resolveAction } from './resolve-action';
import type {
	ActionDecision,
	DiffBlockAttributes,
	GutenbergBlock,
} from '../types';

const DIFF_TYPE_LABELS: Partial< Record< string, string > > = {
	write: 'Full Post Replacement',
	replace: 'Content Replacement',
	edit: 'Text Edit',
	insert: 'Text Insertion',
};

interface EditProps {
	attributes: DiffBlockAttributes;
	clientId: string;
}

export default function Edit( { attributes, clientId }: EditProps ) {
	const {
		actionId,
		diffType,
		status,
		originalBlockContent,
		previewBlockContent,
		summary,
	} = attributes;
	const [ resolving, setResolving ] = useState< ActionDecision | null >(
		null
	);
	const { replaceInnerBlocks } = useDispatch( 'core/block-editor' );

	// Seed the inner blocks with the original content, marked up with the change.
	useEffect( () => {
		const seed =
			diffType === 'insert'
				? previewBlockContent || originalBlockContent
				: originalBlockContent;
		const parsed = seed
			? ( wp.blocks.parse( seed ) as GutenbergBlock[] )
			: [];
		if ( parsed.length > 0 ) {
			replaceInnerBlocks(
				clientId,
				status === 'pending'
					? DiffRenderer.applyDiffTagsToBlocks( parsed, attributes )
					: parsed,
				false
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ clientId ] );

	const decide = async ( decision: ActionDecision ) => {
		setResolving( decision );
		if ( ! ( await resolveAction( actionId, decision, clientId ) ) ) {
			setResolving( null );
		}
	};

	return (
		<div
			{ ...useBlockProps( {
				className: `datamachine-diff-block datamachine-diff-${ diffType } datamachine-diff-${ status }`,
			} ) }
		>
			<div className="datamachine-diff-header">
				<span className="datamachine-diff-type-label">
					{ DIFF_TYPE_LABELS[ diffType ] ?? 'Text Change' }
				</span>
				<div className="datamachine-diff-actions">
					<Button
						variant="primary"
						onClick={ () => decide( 'accepted' ) }
						disabled={ resolving !== null }
						className="datamachine-accept-btn"
					>
						{ resolving === 'accepted' ? 'Accepting…' : 'Accept' }
					</Button>
					<Button
						variant="secondary"
						onClick={ () => decide( 'rejected' ) }
						disabled={ resolving !== null }
						className="datamachine-reject-btn"
					>
						{ resolving === 'rejected' ? 'Rejecting…' : 'Reject' }
					</Button>
				</div>
			</div>

			{ summary ? (
				<p className="datamachine-diff-summary">{ summary }</p>
			) : null }

			<div className="datamachine-diff-content">
				<InnerBlocks templateLock="all" />
			</div>
		</div>
	);
}
