/**
 * Agent bundle lifecycle API.
 *
 * Bundle lifecycle operations run through the `datamachine/*-agent-bundle*`
 * abilities. Read-only abilities (list, status, plan, rebase preview) are
 * annotated `readonly`, so the core runner requires GET for them.
 */

/**
 * External dependencies
 */
import { client, executeAbility } from '@shared/utils/api';

const READ = { method: 'GET' };

export const fetchBundles = () =>
	executeAbility( 'list-agent-bundles', {}, READ );

export const fetchBundleStatus = ( slug ) =>
	executeAbility( 'get-agent-bundle-status', { slug }, READ );

export const planBundleUpgrade = ( data ) =>
	executeAbility( 'plan-agent-bundle-upgrade', data, READ );

export const rebaseBundleArtifacts = ( data ) =>
	executeAbility( 'rebase-agent-bundle-artifacts', data, READ );

export const applyBundleUpgrade = ( data ) =>
	executeAbility( 'apply-agent-bundle-upgrade', data );

export const fetchBundlePendingActions = () =>
	client.get( '/actions', { kind: 'bundle_upgrade', status: 'pending' } );

export const resolvePendingAction = ( data ) =>
	client.post( '/actions/resolve', data );
