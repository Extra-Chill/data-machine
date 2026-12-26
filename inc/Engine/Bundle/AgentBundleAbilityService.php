<?php
/**
 * Ability-backed agent bundle lifecycle service.
 *
 * @package DataMachine\Engine\Bundle
 */

namespace DataMachine\Engine\Bundle;

use WP_Agent_Package_Artifact_Hasher;

use DataMachine\Core\Agents\AgentBundler;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;

use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical implementation for bundle lifecycle abilities.
 */
final class AgentBundleAbilityService {

	private Agents $agents;
	private Pipelines $pipelines;
	private Flows $flows;
	private AgentBundler $bundler;
	private AgentBundleLifecycleProjection $projection;

	public function __construct( ?Agents $agents = null, ?Pipelines $pipelines = null, ?Flows $flows = null, ?AgentBundler $bundler = null, ?AgentBundleLifecycleProjection $projection = null ) {
		$this->agents     = $agents ?? new Agents();
		$this->pipelines  = $pipelines ?? new Pipelines();
		$this->flows      = $flows ?? new Flows();
		$this->bundler    = $bundler ?? new AgentBundler();
		$this->projection = $projection ?? new AgentBundleLifecycleProjection( $this->pipelines, $this->flows );
	}

	/** @return array<string,mixed> */
	public function list_installed(): array {
		$items = array();
		foreach ( $this->agents->get_all() as $agent ) {
			$bundle = $agent['agent_config']['datamachine_bundle'] ?? array();
			if ( empty( $bundle['bundle_slug'] ) ) {
				continue;
			}

			$items[] = array(
				'agent_id'         => (int) $agent['agent_id'],
				'agent_slug'       => (string) $agent['agent_slug'],
				'template_slug'    => (string) ( $bundle['template_slug'] ?? '' ),
				'template_version' => (string) ( $bundle['template_version'] ?? '' ),
				'bundle_slug'      => (string) $bundle['bundle_slug'],
				'bundle_version'   => (string) ( $bundle['bundle_version'] ?? '' ),
				'source_ref'       => (string) ( $bundle['source_ref'] ?? '' ),
				'source_revision'  => (string) ( $bundle['source_revision'] ?? '' ),
				'artifacts'        => count( AgentBundleArtifactState::installed_for_agent( $agent ) ),
			);
		}

		return array(
			'success' => true,
			'bundles' => $items,
		);
	}

	/** @return array<string,mixed> */
	public function status( string $slug ): array {
		$agent = $this->resolve_installed_agent( $slug );
		if ( ! $agent ) {
			return array(
				'success' => false,
				'error'   => 'Installed bundle not found.',
			);
		}

		$status = array_merge( array( 'success' => true ), $this->installed_status( $agent ) );

		// Manifest drift detection (#2860): compare the on-disk bundle
		// manifest against the installed row so operators can see when a
		// deployed manifest change has not yet reached the live agent.
		$drift = $this->manifest_drift( $agent );
		if ( null !== $drift ) {
			$status['manifest']           = $drift;
			$status['has_manifest_drift'] = ! empty( $drift['has_drift'] );
		}

		return $status;
	}

	/** @return array<string,mixed> */
	public function plan( array $input ): array {
		$loaded = $this->load_bundle_from_input( $input );
		if ( empty( $loaded['success'] ) ) {
			return $loaded;
		}

		$bundle            = $loaded['bundle'];
		$slug              = (string) ( $input['slug'] ?? '' );
		$reconcile_runtime = ! empty( $input['reconcile_runtime'] );
		$plan              = $this->add_runtime_drift_to_plan(
			$this->plan_for_bundle( $bundle, $slug )->to_array(),
			$bundle,
			$slug,
			$reconcile_runtime ? 'replace_bundle_seed' : 'preserve_existing'
		);

		return array(
			'success' => true,
			'plan'    => $plan,
			'bundle'  => $this->bundle_summary( $bundle, $slug ),
		);
	}

	/** @return array<string,mixed> */
	public function inspect( array $input ): array {
		$loaded = $this->load_bundle_from_input( $input );
		if ( empty( $loaded['success'] ) ) {
			return $loaded;
		}

		$bundle        = $loaded['bundle'];
		$package       = AgentPackageProjection::from_array_bundle( $bundle );
		$compatibility = self::capability_report( $package )->to_array();

		return array(
			'success'       => true,
			'bundle'        => $this->bundle_summary( $bundle, (string) ( $input['slug'] ?? '' ) ),
			'package'       => $package->to_array(),
			'compatibility' => $compatibility,
		);
	}

	/** @return array<string,mixed> */
	public function validate( array $input ): array {
		$inspect = $this->inspect( $input );
		if ( empty( $inspect['success'] ) ) {
			return array_merge(
				$inspect,
				array(
					'valid'  => false,
					'status' => 'invalid',
				)
			);
		}

		$compatibility = is_array( $inspect['compatibility'] ?? null ) ? $inspect['compatibility'] : array();
		$compatible    = ! empty( $compatibility['compatible'] );

		return array(
			'success'       => true,
			'valid'         => $compatible,
			'status'        => $compatible ? 'valid' : 'unsupported',
			'bundle'        => $inspect['bundle'],
			'compatibility' => $compatibility,
		);
	}

	/** @return array<string,mixed> */
	public function rebase( array $input ): array {
		$loaded = $this->load_bundle_from_input( $input );
		if ( empty( $loaded['success'] ) ) {
			return $loaded;
		}

		$bundle      = $loaded['bundle'];
		$slug        = (string) ( $input['slug'] ?? '' );
		$policy_name = (string) ( $input['policy'] ?? AgentBundleArtifactRebase::POLICY_CONSERVATIVE );
		$only        = isset( $input['artifact'] ) ? (string) $input['artifact'] : '';
		$plan        = $this->plan_for_bundle( $bundle, $slug );
		$rebased     = $this->rebase_locally_modified( $plan, $bundle, $slug, $policy_name );

		if ( '' !== $only ) {
			$rebased = array_values(
				array_filter(
					$rebased,
					static fn( array $entry ) => ( $entry['artifact_key'] ?? '' ) === $only
				)
			);
		}

		return array(
			'success' => true,
			'policy'  => $policy_name,
			'count'   => count( $rebased ),
			'rebased' => $rebased,
		);
	}

	/** @return array<string,mixed> */
	public function upgrade( array $input ): array {
		$loaded = $this->load_bundle_from_input( $input );
		if ( empty( $loaded['success'] ) ) {
			return $loaded;
		}

		$bundle            = $loaded['bundle'];
		$slug              = (string) ( $input['slug'] ?? '' );
		$dry_run           = ! empty( $input['dry_run'] );
		$reconcile_runtime = ! empty( $input['reconcile_runtime'] );
		$rebase_local      = ! empty( $input['rebase_local'] );
		$policy_name       = (string) ( $input['policy'] ?? AgentBundleArtifactRebase::POLICY_CONSERVATIVE );
		$plan              = $this->plan_for_bundle( $bundle, $slug );

		if ( $dry_run ) {
			$plan_array = $this->add_runtime_drift_to_plan(
				$plan->to_array(),
				$bundle,
				$slug,
				$reconcile_runtime ? 'replace_bundle_seed' : 'preserve_existing'
			);
			if ( $rebase_local ) {
				$plan_array['rebase'] = $this->rebase_locally_modified( $plan, $bundle, $slug, $policy_name );
			}

			return array(
				'success' => true,
				'plan'    => $plan_array,
				'bundle'  => $this->bundle_summary( $bundle, $slug ),
			);
		}

		$result = $this->bundler->import(
			$bundle,
			'' !== $slug ? $slug : null,
			isset( $input['owner_id'] ) ? (int) $input['owner_id'] : 0,
			false,
			array(
				'reconcile_runtime' => $reconcile_runtime,
				'is_upgrade'        => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'success'    => false,
				'error'      => $result->get_error_message(),
				'error_code' => $result->get_error_code(),
			);
		}
		if ( empty( $result['success'] ) ) {
			return $result;
		}

		$response = array(
			'success' => true,
			'import'  => $result,
			'plan'    => $plan->to_array(),
		);

		if ( $plan->has_pending_approval() ) {
			$agent                      = $this->resolve_bundle_agent( $bundle, $slug );
			$rebased_artifacts          = $rebase_local
				? $this->rebase_locally_modified( $plan, $bundle, $slug, $policy_name )
				: array();
			$pending                    = AgentBundleUpgradePendingAction::stage(
				$plan,
				array(
					'bundle'             => $this->bundle_summary( $bundle, $slug ),
					'agent'              => $agent ? $agent : array(),
					'target_artifacts'   => $this->projection->target_artifacts( $bundle, $agent ? $agent : null ),
					'approved_artifacts' => $this->approved_rebased_artifact_keys( $rebased_artifacts ),
					'rebased_artifacts'  => $rebased_artifacts,
					'summary'            => 'Review locally modified bundle artifacts before applying.',
					'agent_id'           => $agent ? (int) $agent['agent_id'] : 0,
					'user_id'            => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
				)
			);
			$response['pending_action'] = $pending;
			if ( ! empty( $rebased_artifacts ) ) {
				$response['rebase'] = $rebased_artifacts;
			}
		}

		return $response;
	}

	/**
	 * Bind an already-live agent to a bundle without re-importing its data.
	 *
	 * Live-origin agents (built in the UI/CLI, then exported into a bundle)
	 * carry no package provenance: pipeline/flow rows have portable_slug NULL,
	 * the bundle_artifacts ledger is empty, and agent_config has no
	 * datamachine_bundle header. A subsequent `upgrade` therefore matches zero
	 * artifacts and would INSERT a full duplicate set.
	 *
	 * adopt() is the one-time, idempotent bind that:
	 * - matches each bundle pipeline/flow to the live row by normalized
	 *   portable_slug-or-name (refusing to guess on ambiguous name collisions),
	 * - backfills portable_slug on each matched live row,
	 * - writes the datamachine_bundle header onto agent_config,
	 * - seeds the ledger from the bundle version, tracking live state separately
	 *   so the next upgrade can detect local edits.
	 *
	 * @param array<string,mixed> $input { source, slug, dry_run, token, token_env }.
	 * @return array<string,mixed>
	 */
	public function adopt( array $input ): array {
		$loaded = $this->load_bundle_from_input( $input );
		if ( empty( $loaded['success'] ) ) {
			return $loaded;
		}

		$bundle  = $loaded['bundle'];
		$slug    = (string) ( $input['slug'] ?? '' );
		$dry_run = ! empty( $input['dry_run'] );

		$agent = $this->resolve_bundle_agent( $bundle, $slug );
		if ( ! $agent ) {
			return array(
				'success' => false,
				'error'   => sprintf(
					'No live agent found for slug "%s". adopt binds an existing live agent to a bundle; use import to create a new one.',
					'' !== $slug ? sanitize_title( $slug ) : sanitize_title( (string) ( $bundle['agent']['agent_slug'] ?? '' ) )
				),
			);
		}

		$agent_id           = (int) $agent['agent_id'];
		$summary            = $this->bundle_summary( $bundle, $slug );
		$matched            = array();
		$unmatched          = array();
		$ambiguous          = array();
		$installed_payloads = array();

		// ---- Pipelines: match bundle entries to live rows by normalized slug.
		$pipeline_rows  = $this->pipelines->get_all_pipelines( null, $agent_id );
		$pipeline_index = AgentBundleSlugMatcher::index_existing( $pipeline_rows, 'pipeline_name', 'pipeline' );

		// Map original bundle pipeline id -> live pipeline id so flows can be
		// scoped to the right live pipeline. The in-memory bundle adopt loads
		// (AgentBundleArrayAdapter::to_array_bundle) synthesizes `original_id` on
		// every pipeline and `original_pipeline_id` on every flow, so this keys
		// the scope correctly for live-origin bundles.
		$pipeline_id_map = array();

		foreach ( $bundle['pipelines'] ?? array() as $bundle_pipeline ) {
			if ( ! is_array( $bundle_pipeline ) ) {
				continue;
			}
			$slug_key = AgentBundleSlugMatcher::bundle_slug( $bundle_pipeline, 'pipeline_name', 'pipeline' );

			if ( isset( $pipeline_index['ambiguous'][ $slug_key ] ) ) {
				$ambiguous[] = array(
					'artifact_type' => 'pipeline',
					'artifact_id'   => $slug_key,
					'reason'        => sprintf( '%d live pipelines resolve to slug "%s".', count( $pipeline_index['ambiguous'][ $slug_key ] ), $slug_key ),
				);
				continue;
			}

			$live = $pipeline_index['matched'][ $slug_key ] ?? null;
			if ( null === $live ) {
				$unmatched[] = array(
					'artifact_type' => 'pipeline',
					'artifact_id'   => $slug_key,
				);
				continue;
			}

			$live_id         = (int) ( $live['pipeline_id'] ?? 0 );
			$old_pipeline_id = (int) ( $bundle_pipeline['original_id'] ?? 0 );

			$pipeline_id_map[ $old_pipeline_id ] = $live_id;
			$bundle_pipeline['pipeline_config']  = BundleStepIdRemapper::remap_pipeline_step_ids(
				is_array( $bundle_pipeline['pipeline_config'] ?? null ) ? $bundle_pipeline['pipeline_config'] : array(),
				$old_pipeline_id,
				$live_id
			);
			$installed_payloads[]                = AgentBundleArtifactPayloads::pipeline_payload( $bundle_pipeline, $slug_key );

			$matched[] = array(
				'artifact_type'  => 'pipeline',
				'artifact_id'    => $slug_key,
				'record_id'      => $live_id,
				'needs_backfill' => '' === trim( (string) ( $live['portable_slug'] ?? '' ) ),
				'payload'        => AgentBundleArtifactPayloads::pipeline_payload( $live, $slug_key ),
			);
		}

		// ---- Flows: scope each to its matched live pipeline, match by slug.
		$flow_rows         = $this->flows->get_all_flows( null, $agent_id );
		$flows_by_pipeline = array();
		foreach ( $flow_rows as $flow_row ) {
			if ( ! is_array( $flow_row ) ) {
				continue;
			}
			$flows_by_pipeline[ (int) ( $flow_row['pipeline_id'] ?? 0 ) ][] = $flow_row;
		}

		foreach ( $bundle['flows'] ?? array() as $bundle_flow ) {
			if ( ! is_array( $bundle_flow ) ) {
				continue;
			}
			$slug_key        = AgentBundleSlugMatcher::bundle_slug( $bundle_flow, 'flow_name', 'flow' );
			$old_pipeline_id = (int) ( $bundle_flow['original_pipeline_id'] ?? 0 );
			$live_pipeline   = (int) ( $pipeline_id_map[ $old_pipeline_id ] ?? 0 );

			if ( $live_pipeline <= 0 ) {
				$unmatched[] = array(
					'artifact_type' => 'flow',
					'artifact_id'   => $slug_key,
					'reason'        => 'parent pipeline unmatched',
				);
				continue;
			}

			$scoped_rows = $flows_by_pipeline[ $live_pipeline ] ?? array();
			$flow_index  = AgentBundleSlugMatcher::index_existing( $scoped_rows, 'flow_name', 'flow' );

			if ( isset( $flow_index['ambiguous'][ $slug_key ] ) ) {
				$ambiguous[] = array(
					'artifact_type' => 'flow',
					'artifact_id'   => $slug_key,
					'reason'        => sprintf( '%d live flows on pipeline %d resolve to slug "%s".', count( $flow_index['ambiguous'][ $slug_key ] ), $live_pipeline, $slug_key ),
				);
				continue;
			}

			$live = $flow_index['matched'][ $slug_key ] ?? null;

			// Pipeline-scoped handler fallback (primary): the unique-slug pass
			// above misses for live-origin source flows because the bundle's slug
			// was deduped at export ("catalog-import-101") and its `name` was
			// renamed to a contextual label, while the live row still carries the
			// bare source label ("Catalog Import"). Neither editable label
			// can meet the live row. The flow's import HANDLER, however, is
			// rename-proof: within this already-matched parent pipeline a given
			// source ("catalog_import", "source_api") appears once; shared handlers
			// already resolved on the unique
			// slug pass before reaching here. So re-key BOTH sides on the
			// normalized handler identity (bundle `steps[]` vs live `flow_config`).
			// A unique match is unambiguous; a genuine in-pipeline handler
			// collision stays ambiguous and is never guessed.
			if ( null === $live ) {
				$handler_key = AgentBundleSlugMatcher::bundle_handler_key( $bundle_flow, 'flow' );
				if ( '' !== $handler_key ) {
					$handler_index = AgentBundleSlugMatcher::index_existing_by_handler( $scoped_rows, 'flow' );

					if ( isset( $handler_index['ambiguous'][ $handler_key ] ) ) {
						$ambiguous[] = array(
							'artifact_type' => 'flow',
							'artifact_id'   => $slug_key,
							'reason'        => sprintf( '%d live flows on pipeline %d resolve to handler "%s".', count( $handler_index['ambiguous'][ $handler_key ] ), $live_pipeline, $handler_key ),
						);
						continue;
					}

					$live = $handler_index['matched'][ $handler_key ] ?? null;
				}
			}

			// Pipeline-scoped name fallback (last resort): when a flow carries no
			// usable handler signal, fall back to the normalized source label
			// within this single pipeline. Preserved for flows whose only stable
			// cross-side identity is the (unrenamed) display name; the unique
			// bundle slug is still what gets backfilled. A genuine in-pipeline
			// name collision stays ambiguous.
			if ( null === $live ) {
				$name_key   = AgentBundleSlugMatcher::bundle_name_key( $bundle_flow, 'flow_name', 'flow' );
				$name_index = AgentBundleSlugMatcher::index_existing_by_name( $scoped_rows, 'flow_name', 'flow' );

				if ( isset( $name_index['ambiguous'][ $name_key ] ) ) {
					$ambiguous[] = array(
						'artifact_type' => 'flow',
						'artifact_id'   => $slug_key,
						'reason'        => sprintf( '%d live flows on pipeline %d resolve to source label "%s".', count( $name_index['ambiguous'][ $name_key ] ), $live_pipeline, $name_key ),
					);
					continue;
				}

				$live = $name_index['matched'][ $name_key ] ?? null;
			}

			if ( null === $live ) {
				$unmatched[] = array(
					'artifact_type' => 'flow',
					'artifact_id'   => $slug_key,
				);
				continue;
			}

			$live_id                    = (int) ( $live['flow_id'] ?? 0 );
			$bundle_flow['flow_config'] = BundleStepIdRemapper::remap_flow_step_ids(
				is_array( $bundle_flow['flow_config'] ?? null ) ? $bundle_flow['flow_config'] : array(),
				$old_pipeline_id,
				$live_pipeline,
				$live_id
			);
			$installed_payload          = AgentBundleArtifactPayloads::flow_payload( $bundle_flow, $slug_key );
			$installed_payloads[]       = $installed_payload;

			// Compare the same tracked fields as upgrade, excluding live runtime overlays.
			$matched[] = array(
				'artifact_type'  => 'flow',
				'artifact_id'    => $slug_key,
				'record_id'      => $live_id,
				'needs_backfill' => '' === trim( (string) ( $live['portable_slug'] ?? '' ) ),
				'payload'        => AgentBundleArtifactPayloads::flow_payload( $live, $slug_key, $installed_payload ),
			);
		}

		$result = array(
			'success'    => true,
			'dry_run'    => $dry_run,
			'agent_id'   => $agent_id,
			'agent_slug' => (string) $agent['agent_slug'],
			'bundle'     => $summary,
			'counts'     => array(
				'matched'   => count( $matched ),
				'unmatched' => count( $unmatched ),
				'ambiguous' => count( $ambiguous ),
			),
			'matched'    => $matched,
			'unmatched'  => $unmatched,
			'ambiguous'  => $ambiguous,
		);

		if ( ! empty( $ambiguous ) ) {
			$result['success'] = false;
			$result['error']   = sprintf(
				'Refusing to adopt: %d artifact slug(s) are ambiguous (duplicate names collide). Rename or disambiguate the live rows, then retry.',
				count( $ambiguous )
			);
			return $result;
		}

		if ( $dry_run ) {
			return $result;
		}

		// ---- Write provenance: backfill slugs, ledger, bundle header. -------
		$ledger_rows = array();
		foreach ( $matched as $index => $entry ) {
			$type              = (string) $entry['artifact_type'];
			$slug_key          = (string) $entry['artifact_id'];
			$record_id         = (int) $entry['record_id'];
			$installed_payload = $installed_payloads[ $index ];

			if ( ! empty( $entry['needs_backfill'] ) && $record_id > 0 ) {
				if ( 'pipeline' === $type ) {
					$this->pipelines->update_pipeline( $record_id, array( 'portable_slug' => $slug_key ) );
				} else {
					$this->flows->update_flow( $record_id, array( 'portable_slug' => $slug_key ) );
				}
			}

			$ledger_rows[] = array(
				'bundle_slug'       => (string) $summary['bundle_slug'],
				'bundle_version'    => (string) $summary['bundle_version'],
				'artifact_type'     => $type,
				'artifact_id'       => $slug_key,
				'source_path'       => ( 'pipeline' === $type ? 'pipelines/' : 'flows/' ) . $slug_key . '.json',
				'installed_hash'    => WP_Agent_Package_Artifact_Hasher::hash( $installed_payload ),
				'current_hash'      => WP_Agent_Package_Artifact_Hasher::hash( $entry['payload'] ),
				'installed_payload' => $installed_payload,
				'installed_at'      => current_time( 'mysql', true ),
				'updated_at'        => current_time( 'mysql', true ),
			);
		}

		$persisted = AgentBundleArtifactState::persist_for_agent_result( $agent_id, $ledger_rows );
		if ( is_wp_error( $persisted ) ) {
			return array(
				'success' => false,
				'error'   => $persisted->get_error_message(),
			);
		}

		$config = is_array( $agent['agent_config'] ?? null ) ? $agent['agent_config'] : array();
		if ( ! isset( $config['datamachine_bundle'] ) || ! is_array( $config['datamachine_bundle'] ) ) {
			$config['datamachine_bundle'] = array();
		}
		$header = is_array( $bundle['agent']['agent_config']['datamachine_bundle'] ?? null ) ? $bundle['agent']['agent_config']['datamachine_bundle'] : array();

		$config['datamachine_bundle']['bundle_slug']      = (string) $summary['bundle_slug'];
		$config['datamachine_bundle']['bundle_version']   = (string) $summary['bundle_version'];
		$config['datamachine_bundle']['template_slug']    = (string) ( $header['template_slug'] ?? $summary['bundle_slug'] );
		$config['datamachine_bundle']['template_version'] = (string) ( $header['template_version'] ?? $summary['bundle_version'] );
		$config['datamachine_bundle']['source_ref']       = (string) ( $bundle['source_ref'] ?? $header['source_ref'] ?? '' );
		$config['datamachine_bundle']['source_revision']  = (string) ( $bundle['source_revision'] ?? $header['source_revision'] ?? '' );
		$config['datamachine_bundle']['adopted']          = true;

		if ( ! $this->agents->update_agent( $agent_id, array( 'agent_config' => $config ) ) ) {
			return array(
				'success' => false,
				'error'   => 'Ledger written, but updating the agent_config bundle header failed.',
			);
		}

		return $result;
	}

	/** @return array<string,mixed> */
	public function apply_pending_action( string $action_id ): array {
		$action_id = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $action_id ) : trim( $action_id );
		if ( '' === $action_id ) {
			return array(
				'success' => false,
				'error'   => 'Pending action ID is required.',
			);
		}

		LegacyPendingActionsMigration::import_one( $action_id );
		$result = agents_resolve_pending_action(
			array(
				'action_id' => $action_id,
				'decision'  => 'accepted',
			)
		);
		if ( ! is_wp_error( $result ) ) {
			return array( 'success' => true ) + $result;
		}

		$data = $result->get_error_data();
		return array(
			'success'     => false,
			'error'       => $result->get_error_message(),
			'code'        => (string) $result->get_error_code(),
			'action_id'   => $action_id,
			'status_code' => is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400,
		);
	}

	/** @return array<string,mixed> */
	private function load_bundle_from_input( array $input ): array {
		$source = trim( (string) ( $input['source'] ?? '' ) );
		if ( '' === $source ) {
			return array(
				'success' => false,
				'error'   => 'Bundle source is required.',
			);
		}

		// Slug resolution (#2860): when the source is neither a remote URL
		// nor an existing local path, treat it as a bundle/agent slug and
		// try to resolve the on-disk bundle directory registered by the
		// integration plugin. This lets operators run `agent diff <slug>`
		// / `agent upgrade <slug>` without knowing the filesystem path.
		if ( ! BundleSource::is_remote( $source ) && ! file_exists( $source ) ) {
			$resolved_dir = $this->resolve_bundle_directory_for_slug( $source );
			if ( null !== $resolved_dir ) {
				$source = $resolved_dir;
			}
		}

		$context  = BundleSourceAuth::build_resolve_context(
			isset( $input['token'] ) ? (string) $input['token'] : null,
			isset( $input['token_env'] ) ? (string) $input['token_env'] : null
		);
		$resolved = BundleSource::resolve( $source, $context );
		if ( is_wp_error( $resolved ) ) {
			return array(
				'success' => false,
				'error'   => $resolved->get_error_message(),
			);
		}

		$revision = BundleSource::is_remote( $source ) ? BundleSource::last_resolved_revision() : null;
		$bundle   = null;
		try {
			if ( is_dir( $resolved ) ) {
				$bundle = $this->bundler->from_directory( $resolved );
			} elseif ( preg_match( '/\.zip$/i', $resolved ) ) {
				$bundle = $this->bundler->from_zip( $resolved );
			} elseif ( preg_match( '/\.json$/i', $resolved ) ) {
				$bundle = $this->bundler->from_json( (string) file_get_contents( $resolved ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
		} catch ( BundleValidationException $e ) {
			BundleSource::cleanup( $resolved, $source );
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}

		BundleSource::cleanup( $resolved, $source );
		if ( ! is_array( $bundle ) ) {
			return array(
				'success' => false,
				'error'   => 'Failed to parse bundle. Use .zip, .json, or a bundle directory.',
			);
		}

		if ( BundleSource::is_remote( $source ) && empty( $bundle['source_ref'] ) ) {
			$bundle['source_ref'] = $source;
		}
		if ( null !== $revision && empty( $bundle['source_revision'] ) ) {
			$bundle['source_revision'] = $revision;
		}

		return array(
			'success' => true,
			'bundle'  => $bundle,
		);
	}

	private function plan_for_bundle( array $bundle, string $slug = '' ): AgentBundleUpgradePlan {
		$agent = $this->resolve_bundle_agent( $bundle, $slug );
		if ( ! $agent ) {
			return AgentBundleUpgradePlanner::plan( array(), array(), $this->projection->target_artifacts( $bundle ), $this->bundle_summary( $bundle, $slug ) );
		}

		$installed = AgentBundleArtifactState::installed_for_agent( $agent );

		return AgentBundleUpgradePlanner::plan(
			$installed,
			$this->projection->current_artifacts( $agent, $installed ),
			$this->projection->target_artifacts( $bundle, $agent ),
			$this->bundle_summary( $bundle, $slug )
		);
	}

	public static function capability_report( \WP_Agent_Package $package ): \WP_Agent_Package_Capability_Report {
		return AgentBundleCompatibility::report( $package );
	}

	/** @return array<int,string> */
	public static function host_capabilities(): array {
		return AgentBundleCompatibility::host_capabilities();
	}

	private function add_runtime_drift_to_plan( array $plan, array $bundle, string $slug = '', string $decision = 'preserve_existing' ): array {
		$agent = $this->resolve_bundle_agent( $bundle, $slug );
		if ( ! $agent ) {
			return $plan;
		}

		$drifts = $this->runtime_drifts_for_bundle( $bundle, $agent, $decision );
		if ( empty( $drifts ) ) {
			return $plan;
		}

		$plan['runtime_drift'] = $drifts;
		foreach ( $drifts as $drift ) {
			$plan['warnings'][] = $drift;
		}
		$plan['counts']['warnings'] = count( $plan['warnings'] ?? array() );

		return $plan;
	}

	/** @return array<int,array<string,mixed>> */
	private function runtime_drifts_for_bundle( array $bundle, array $agent, string $decision ): array {
		$agent_id        = (int) ( $agent['agent_id'] ?? 0 );
		$pipeline_id_map = array();
		$drifts          = array();

		// Key existing pipelines under the SAME normalized slug the bundle side
		// uses, falling back to the normalized pipeline_name when portable_slug
		// is empty. Without this fallback, live-origin agents (portable_slug
		// NULL on every row) never match and every artifact is misclassified.
		$existing_pipelines_by_slug = AgentBundleSlugMatcher::index_existing(
			$this->pipelines->get_all_pipelines( null, $agent_id ),
			'pipeline_name',
			'pipeline'
		)['matched'];

		// Index existing flows per pipeline once, with the same name fallback,
		// so flow rows with NULL portable_slug still resolve.
		$existing_flows_by_pipeline = array();
		foreach ( $this->flows->get_all_flows( null, $agent_id ) as $existing_flow_row ) {
			if ( ! is_array( $existing_flow_row ) ) {
				continue;
			}
			$existing_flows_by_pipeline[ (int) ( $existing_flow_row['pipeline_id'] ?? 0 ) ][] = $existing_flow_row;
		}

		foreach ( $bundle['pipelines'] ?? array() as $pipeline ) {
			if ( ! is_array( $pipeline ) ) {
				continue;
			}
			$slug = AgentBundleSlugMatcher::bundle_slug( $pipeline, 'pipeline_name', 'pipeline' );
			if ( isset( $existing_pipelines_by_slug[ $slug ] ) ) {
				$pipeline_id_map[ (int) ( $pipeline['original_id'] ?? 0 ) ] = (int) ( $existing_pipelines_by_slug[ $slug ]['pipeline_id'] ?? 0 );
			}
		}

		foreach ( $bundle['flows'] ?? array() as $flow ) {
			if ( ! is_array( $flow ) ) {
				continue;
			}
			$old_pipeline_id = (int) ( $flow['original_pipeline_id'] ?? 0 );
			$new_pipeline_id = (int) ( $pipeline_id_map[ $old_pipeline_id ] ?? 0 );
			if ( $new_pipeline_id <= 0 ) {
				continue;
			}
			$flow_slug     = AgentBundleSlugMatcher::bundle_slug( $flow, 'flow_name', 'flow' );
			$flow_index    = AgentBundleSlugMatcher::index_existing( $existing_flows_by_pipeline[ $new_pipeline_id ] ?? array(), 'flow_name', 'flow' );
			$existing_flow = $flow_index['matched'][ $flow_slug ] ?? null;
			if ( null === $existing_flow ) {
				continue;
			}
			$target_flow = array_merge(
				$flow,
				array(
					'flow_config' => BundleStepIdRemapper::remap_flow_step_ids( is_array( $flow['flow_config'] ?? null ) ? $flow['flow_config'] : array(), $old_pipeline_id, $new_pipeline_id, (int) $existing_flow['flow_id'] ),
				)
			);
			$preview     = AgentBundleRuntimeDrift::preview( $flow_slug, $existing_flow, $target_flow, $decision );
			if ( null !== $preview ) {
				$drifts[] = $preview;
			}
		}

		return $drifts;
	}

	private function rebase_locally_modified( AgentBundleUpgradePlan $plan, array $bundle, string $slug, string $policy_name ): array {
		$needs_approval = $plan->bucket( 'needs_approval' );
		if ( empty( $needs_approval ) ) {
			return array();
		}

		$agent = $this->resolve_bundle_agent( $bundle, $slug );
		if ( ! $agent ) {
			return array();
		}

		$installed       = AgentBundleArtifactState::installed_for_agent( $agent );
		$installed_index = array();
		foreach ( $installed as $row ) {
			$key                     = AgentBundleArtifactExtensions::artifact_key( (string) ( $row['artifact_type'] ?? '' ), (string) ( $row['artifact_id'] ?? '' ) );
			$installed_index[ $key ] = $row;
		}

		$current_index = array();
		foreach ( $this->projection->current_artifacts( $agent, $installed ) as $artifact ) {
			$key                   = AgentBundleArtifactExtensions::artifact_key( (string) $artifact['artifact_type'], (string) $artifact['artifact_id'] );
			$current_index[ $key ] = $artifact;
		}

		$target_index = array();
		foreach ( $this->projection->target_artifacts( $bundle, $agent ) as $artifact ) {
			$key                  = AgentBundleArtifactExtensions::artifact_key( (string) $artifact['artifact_type'], (string) $artifact['artifact_id'] );
			$target_index[ $key ] = $artifact;
		}

		$results = array();
		foreach ( $needs_approval as $entry ) {
			$key    = (string) ( $entry['artifact_key'] ?? '' );
			$target = $target_index[ $key ] ?? null;
			$local  = $current_index[ $key ] ?? null;
			if ( ! is_array( $target ) || ! is_array( $local ) ) {
				continue;
			}

			$base_payload  = null;
			$installed_row = $installed_index[ $key ] ?? null;
			if ( is_array( $installed_row ) ) {
				if ( array_key_exists( 'installed_payload', $installed_row ) ) {
					$base_payload = $installed_row['installed_payload'];
				} elseif ( array_key_exists( 'payload', $installed_row ) ) {
					$base_payload = $installed_row['payload'];
				}
			}

			$results[] = AgentBundleArtifactRebase::rebase(
				array(
					'artifact_type' => (string) $target['artifact_type'],
					'artifact_id'   => (string) $target['artifact_id'],
					'source_path'   => (string) ( $target['source_path'] ?? '' ),
					'base'          => $base_payload,
					'local'         => $local['payload'] ?? null,
					'remote'        => $target['payload'] ?? null,
				),
				$policy_name
			);
		}

		return $results;
	}

	private function approved_rebased_artifact_keys( array $rebased_artifacts ): array {
		$approved = array();
		foreach ( $rebased_artifacts as $artifact ) {
			if ( ! is_array( $artifact ) || ! empty( $artifact['requires_approval'] ) ) {
				continue;
			}
			$key = (string) ( $artifact['artifact_key'] ?? '' );
			if ( '' === $key ) {
				$key = AgentBundleArtifactExtensions::artifact_key( (string) ( $artifact['artifact_type'] ?? '' ), (string) ( $artifact['artifact_id'] ?? '' ) );
			}
			if ( '' !== $key ) {
				$approved[] = $key;
			}
		}

		return array_values( array_unique( $approved ) );
	}

	private function resolve_bundle_agent( array $bundle, string $slug = '' ): ?array {
		$target = '' !== $slug ? sanitize_title( $slug ) : sanitize_title( (string) ( $bundle['agent']['agent_slug'] ?? '' ) );
		return '' === $target ? null : $this->agents->get_by_slug( $target );
	}

	private function resolve_installed_agent( string $slug ): ?array {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}

		$agent = $this->agents->get_by_slug( $slug );
		if ( $agent && ! empty( $agent['agent_config']['datamachine_bundle']['bundle_slug'] ) ) {
			return $agent;
		}

		foreach ( $this->agents->get_all() as $candidate ) {
			$bundle = $candidate['agent_config']['datamachine_bundle'] ?? array();
			if ( sanitize_title( (string) ( $bundle['bundle_slug'] ?? '' ) ) === $slug ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Resolve a slug to a registered on-disk bundle directory.
	 *
	 * Tries a direct bundle-slug match against registered directories
	 * first, then falls back to resolving through an installed agent's
	 * stored bundle_slug.
	 *
	 * @param string $slug Agent slug or bundle slug.
	 * @return string|null Absolute directory path, or null when unresolved.
	 */
	private function resolve_bundle_directory_for_slug( string $slug ): ?string {
		$dir = AgentBundleDirectoryRegistry::resolve_for_bundle_slug( $slug );
		if ( null !== $dir ) {
			return $dir;
		}

		$agent = $this->resolve_installed_agent( $slug );
		if ( $agent ) {
			return AgentBundleDirectoryRegistry::resolve_for_agent( $agent );
		}

		return null;
	}

	private function installed_status( array $agent ): array {
		$bundle    = $agent['agent_config']['datamachine_bundle'] ?? array();
		$artifacts = AgentBundleArtifactState::installed_for_agent( $agent );

		return array(
			'agent_id'         => (int) $agent['agent_id'],
			'agent_slug'       => (string) $agent['agent_slug'],
			'template_slug'    => (string) ( $bundle['template_slug'] ?? '' ),
			'template_version' => (string) ( $bundle['template_version'] ?? '' ),
			'bundle_slug'      => (string) ( $bundle['bundle_slug'] ?? '' ),
			'bundle_version'   => (string) ( $bundle['bundle_version'] ?? '' ),
			'source_ref'       => (string) ( $bundle['source_ref'] ?? '' ),
			'source_revision'  => (string) ( $bundle['source_revision'] ?? '' ),
			'artifact_count'   => count( $artifacts ),
			'artifacts'        => $artifacts,
		);
	}

	/**
	 * Compare the on-disk bundle manifest against the installed agent row.
	 *
	 * Returns null when no registered bundle directory is available.
	 * Otherwise returns a drift report comparing bundle_version and the
	 * bundle-owned agent_config payload (via the same projection the
	 * upgrade planner uses).
	 *
	 * @param array<string,mixed> $agent Installed agent row.
	 * @return array<string,mixed>|null Drift report or null.
	 */
	private function manifest_drift( array $agent ): ?array {
		$dir = AgentBundleDirectoryRegistry::resolve_for_agent( $agent );
		if ( null === $dir ) {
			return null;
		}

		try {
			$directory = AgentBundleDirectory::read( $dir );
		} catch ( BundleValidationException $e ) {
			return array(
				'path'      => $dir,
				'available' => false,
				'error'     => $e->getMessage(),
				'has_drift' => false,
			);
		}

		$manifest         = $directory->manifest();
		$manifest_data    = $manifest->to_array();
		$installed_bundle = $agent['agent_config']['datamachine_bundle'] ?? array();

		$installed_version = (string) ( $installed_bundle['bundle_version'] ?? '' );
		$manifest_version  = $manifest->bundle_version();
		$version_drift     = $installed_version !== $manifest_version;

		$installed_config_payload = AgentBundleAgentConfig::tracked_payload(
			is_array( $agent['agent_config'] ?? null ) ? $agent['agent_config'] : array()
		);
		$manifest_config_payload  = AgentBundleAgentConfig::tracked_payload(
			is_array( $manifest_data['agent']['agent_config'] ?? null ) ? $manifest_data['agent']['agent_config'] : array()
		);

		$config_drift = self::config_drift_fields( $installed_config_payload, $manifest_config_payload );

		return array(
			'path'           => $dir,
			'available'      => true,
			'bundle_version' => array(
				'installed' => $installed_version,
				'manifest'  => $manifest_version,
				'drift'     => $version_drift,
			),
			'config_drift'   => $config_drift,
			'has_drift'      => $version_drift || ! empty( $config_drift ),
		);
	}

	/**
	 * Report top-level config fields that differ between two tracked payloads.
	 *
	 * @param array<string,mixed> $installed Tracked installed config.
	 * @param array<string,mixed> $manifest  Tracked manifest config.
	 * @return array<int,array<string,mixed>> List of {key, installed, manifest} entries.
	 */
	public static function config_drift_fields( array $installed, array $manifest ): array {
		$drift = array();
		$keys  = array_unique( array_merge( array_keys( $installed ), array_keys( $manifest ) ) );
		sort( $keys );

		foreach ( $keys as $key ) {
			$installed_value = array_key_exists( $key, $installed ) ? $installed[ $key ] : null;
			$manifest_value  = array_key_exists( $key, $manifest ) ? $manifest[ $key ] : null;

			if ( WP_Agent_Package_Artifact_Hasher::hash( $installed_value ) === WP_Agent_Package_Artifact_Hasher::hash( $manifest_value ) ) {
				continue;
			}

			$drift[] = array(
				'key'       => (string) $key,
				'installed' => $installed_value,
				'manifest'  => $manifest_value,
			);
		}

		return $drift;
	}

	/**
	 * Reconcile every installed bundle-backed agent against its on-disk manifest.
	 *
	 * Iterates all agents with a stored bundle_slug, resolves each one's
	 * registered bundle directory, and runs the standard upgrade path.
	 * Agents without a registered directory are reported as skipped.
	 *
	 * @param array<string,mixed> $input { dry_run?: bool }.
	 * @return array<string,mixed>
	 */
	public function reconcile_all( array $input ): array {
		$dry_run = ! empty( $input['dry_run'] );
		$results = array();

		foreach ( $this->agents->get_all() as $agent ) {
			if ( ! is_array( $agent ) ) {
				continue;
			}

			$bundle = $agent['agent_config']['datamachine_bundle'] ?? array();
			if ( empty( $bundle['bundle_slug'] ) ) {
				continue;
			}

			$slug = (string) $agent['agent_slug'];
			$dir  = AgentBundleDirectoryRegistry::resolve_for_agent( $agent );

			if ( null === $dir ) {
				$results[] = array(
					'agent_slug'  => $slug,
					'bundle_slug' => (string) $bundle['bundle_slug'],
					'success'     => false,
					'skipped'     => true,
					'error'       => 'No registered bundle directory for this agent.',
				);
				continue;
			}

			$result = $this->upgrade(
				array(
					'source'  => $dir,
					'slug'    => $slug,
					'dry_run' => $dry_run,
				)
			);

			$results[] = array_merge(
				$result,
				array(
					'agent_slug'  => $slug,
					'bundle_slug' => (string) $bundle['bundle_slug'],
				)
			);
		}

		return array(
			'success'    => true,
			'reconciled' => $results,
			'count'      => count( $results ),
		);
	}

	private function bundle_summary( array $bundle, string $slug = '' ): array {
		$package = AgentBundler::package_from_bundle( $bundle );

		return array(
			'bundle_slug'    => $package->get_slug(),
			'bundle_version' => $package->get_version(),
			'target_slug'    => '' !== $slug ? sanitize_title( $slug ) : $package->get_agent()->get_slug(),
			'pipelines'      => count( $bundle['pipelines'] ?? array() ),
			'flows'          => count( $bundle['flows'] ?? array() ),
			'artifacts'      => count( $package->get_artifacts() ),
		);
	}
}
