/**
 * Shared types for the Data Machine Editor plugin.
 */

/** How the change applies to the content. */
export type DiffType = 'edit' | 'replace' | 'insert' | 'write' | 'delete';

/** Review status of a diff block. */
export type DiffStatus = 'pending' | 'accepted' | 'rejected';

/** Decision the user makes on a pending action. */
export type ActionDecision = 'accepted' | 'rejected';

/** Attributes stored on the datamachine/diff block. */
export interface DiffBlockAttributes {
	[ key: string ]: unknown;
	actionId: string;
	diffType: DiffType;
	originalContent: string;
	replacementContent: string;
	searchPattern: string;
	summary: string;
	status: DiffStatus;
	originalBlockContent: string;
	previewBlockContent: string;
}

/** A Gutenberg block as returned by the block-editor store. */
export interface GutenbergBlock {
	clientId: string;
	name: string;
	attributes: Record< string, unknown >;
	innerBlocks: GutenbergBlock[];
}
