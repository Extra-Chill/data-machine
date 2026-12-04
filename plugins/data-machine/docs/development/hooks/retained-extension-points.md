# Extension points retained for 1.0

These audited hooks remain supported even though the audit found no production consumer.

- `datamachine_agent_consent_policy` — Installations can supply their own consent policy implementation.
- `datamachine_analytics_default_hostname` — Multisite analytics integrations can derive the reporting hostname for the current site.
- `datamachine_bundle_run_artifact_egress_targets` — Artifact integrations can register additional destination types for portable runs.
- `datamachine_bundle_source_auth_resolvers` — Integrations can supply credential resolvers for private bundle sources.
- `datamachine_bundle_source_resolvers` — Integrations can register additional portable bundle source schemes.
- `datamachine_bundle_source_token_for_url` — Hosts can resolve credentials for private bundle URLs without embedding them in source descriptors.
- `datamachine_bundle_upgrade_apply_artifact` — Bundled extensions can apply custom artifact upgrades alongside core artifacts.
- `datamachine_cloudflare_config` — Hosts can provision Cloudflare credentials from a secret store instead of the database.
- `datamachine_daily_memory_storage` — Hosts can implement the daily memory storage interface with their own backend.
- `datamachine_events_is_human_owned_event` — Editorial integrations can protect imported events that have entered a human-owned workflow.
- `datamachine_ga_config` — Hosts can provision Analytics credentials and site mappings outside the database.
- `datamachine_hetzner_config` — Hosts can provision Hetzner credentials from a secret store instead of the database.
- `datamachine_job_artifact_ref_content` — Custom artifact backends can resolve content for authorized readers.
- `datamachine_job_artifact_ref_export_url` — Artifact stores can provide portable URLs for exported references.
- `datamachine_job_artifact_ref_signed_url` — Private artifact stores can issue short-lived URLs for authorized downloads.
- `datamachine_mediavine_default_site_id` — Multisite publishers can select a reporting account by site.
- `datamachine_persisted_agent_description_sources` — Hosts can supply agent descriptions from their own persisted data.
- `datamachine_persisted_agent_metadata_projectors` — Integrations can expose their stored agent metadata to the registry.
- `datamachine_resolve_oauth_account_for_user` — Hosts can map WordPress users to accounts in their external OAuth identity system.
- `datamachine_runtime_tool_declaration_sets` — Runtime integrations can advertise their tool declarations to an agent host.
- `datamachine_runtime_tool_result` — Host integrations can fulfill delegated runtime tool requests outside the local executor.
- `datamachine_sendy_config` — Hosts can provision Sendy credentials from a secret store instead of the database.
- `datamachine_should_load_full_runtime` — Integrations can opt a frontend route into the full runtime when making direct calls.
- `datamachine_socials_delegated_cross_post_execution_owner` — Multisite hosts can route delegated publication to the site and account that own execution.
- `datamachine_webhook_verifier_modes` — Webhook integrations can register custom authentication schemes.
- `datamachine_wp_ai_client_availability` — Hosts with a custom AI transport can declare provider readiness independently of the native registry.
- `datamachine_wp_ai_client_image_file` — Hosts can supply generated media through a private inference service instead of the native image transport.
- `datamachine_wp_ai_client_text_result` — Hosts can route text requests through a managed inference transport while preserving the native result contract.

## Consumed extension points

These hooks have production consumers and stay supported for them.

Retention windows filtered by `extrachill-events`:

- `datamachine_as_actions_max_age_days` — Operators can control how long to retain general scheduler history.
- `datamachine_log_max_age_days` — Operators can select a log retention period for their compliance needs.
- `datamachine_completed_jobs_max_age_days` — Operators can set a retention period for completed job history.
- `datamachine_failed_jobs_max_age_days` — Operators can preserve failed jobs longer to meet incident response needs.
- `datamachine_processed_items_max_age_days` — Operators can choose the window in which processed items are deduplicated.

Source callbacks filtered by `data-machine-code`:

- `datamachine_source_aggregate_page_callback` — Integrations can supply an executor for a custom aggregate source type.
- `datamachine_source_inventory_page_callback` — Integrations can supply a scanner for a custom inventory source type.
