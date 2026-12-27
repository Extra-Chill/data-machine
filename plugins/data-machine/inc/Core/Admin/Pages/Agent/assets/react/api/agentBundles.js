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
import { executeAbility } from '@shared/utils/api';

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

// Pending-action abilities are not annotated `readonly`, so they run via POST.
export const fetchBundlePendingActions = () =>
	executeAbility( 'agents/list-pending-actions', {
		filters: { kind: 'bundle_upgrade', status: 'pending' },
	} );

// Input: { action_id, decision: 'accepted'|'rejected' }.
export const resolvePendingAction = ( data ) =>
	executeAbility( 'agents/resolve-pending-action', data );
