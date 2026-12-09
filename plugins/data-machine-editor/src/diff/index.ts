/**
 * datamachine/diff block — entry point.
 */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
/**
 * External dependencies
 */
import '@extrachill/components/styles/components.scss';
/**
 * Internal dependencies
 */
import Edit from './edit';
import Save from './save';
import './style.css';

registerBlockType( 'datamachine/diff', {
	title: __( 'Data Machine Diff', 'data-machine-editor' ),
	description: __(
		'A block containing AI-suggested changes that can be accepted or rejected.',
		'data-machine-editor'
	),
	category: 'common',
	icon: 'editor-code',
	supports: {
		html: false,
		align: false,
		anchor: true,
	},
	attributes: {
		actionId: { type: 'string', default: '' },
		diffType: { type: 'string', default: 'edit' },
		originalContent: { type: 'string', default: '' },
		replacementContent: { type: 'string', default: '' },
		summary: { type: 'string', default: '' },
		status: { type: 'string', default: 'pending' },
		toolCallId: { type: 'string', default: '' },
		editType: { type: 'string', default: 'content' },
		searchPattern: { type: 'string', default: '' },
		caseSensitive: { type: 'boolean', default: false },
		isPreview: { type: 'boolean', default: true },
		originalBlockContent: { type: 'string', default: '' },
		originalBlockType: { type: 'string', default: 'core/paragraph' },
		position: { type: 'string', default: '' },
		insertionPoint: { type: 'string', default: '' },
		previewBlockContent: { type: 'string', default: '' },
	},
	edit: Edit,
	save: Save,
} );
