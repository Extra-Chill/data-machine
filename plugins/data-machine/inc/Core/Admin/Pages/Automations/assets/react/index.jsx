/**
 * Automations page entry point.
 */

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
/**
 * External dependencies
 */
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from '@shared/lib/queryClient';
/**
 * Internal dependencies
 */
import AutomationsApp from './AutomationsApp';

domReady( () => {
	const root = document.getElementById( 'datamachine-automations-root' );
	if ( root ) {
		createRoot( root ).render(
			<QueryClientProvider client={ queryClient }>
				<AutomationsApp />
			</QueryClientProvider>
		);
	}
} );
