/**
 * Registers the datamachine/diff block in the editor.
 */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
/**
 * Internal dependencies
 */
import metadata from '../../inc/Blocks/Diff/block.json';
import Edit from './edit';
import Save from './save';
import './style.css';

registerBlockType( metadata.name, { ...metadata, edit: Edit, save: Save } );
