<?php
/**
 * Uninstall handler for Opti-Behavior
 *
 * Removes plugin options, transients, database tables, cron jobs,
 * and file storage when the plugin is deleted via the WordPress Plugins admin page.
 *
 * @package opti-behavior
 * @since   1.2.4
 */

// Exit if not called by WordPress uninstall process.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$opti_behavior_delete_on_uninstall = get_option( 'opti_behavior_delete_on_uninstall', false );

if ( ! $opti_behavior_delete_on_uninstall ) {
	return;
}

// Prevent data deletion if multiple plugin instances exist.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$opti_behavior_installed = 0;
foreach ( array_keys( get_plugins() ) as $plugin ) {
	if ( 'Opti-Behavior.php' !== basename( $plugin ) ) {
		continue;
	}
	++$opti_behavior_installed;
	if ( 1 < $opti_behavior_installed ) {
		return;
	}
}

global $wpdb;

/*
 * Where the plugin tables live, resolved BEFORE the options are wiped.
 *
 * They can sit in a SEPARATE database (Settings → Storage, or the
 * OPTI_BEHAVIOR_DB_* constants). Once the location option is deleted the
 * router answers "the WordPress database" and the real tables would survive
 * the uninstall. A migration also leaves the old copies in the WordPress
 * database until they are deleted by hand, so both places are dropped.
 */
$opti_behavior_db_file = plugin_dir_path( __FILE__ ) . 'includes/class-opti-behavior-db.php';
if ( ! class_exists( 'Opti_Behavior_DB' ) && is_readable( $opti_behavior_db_file ) ) {
	foreach ( array( 'class-opti-behavior-db-connection.php', 'class-opti-behavior-db-dead-end.php' ) as $opti_behavior_db_dep ) {
		$opti_behavior_db_dep_file = plugin_dir_path( __FILE__ ) . 'includes/' . $opti_behavior_db_dep;
		if ( is_readable( $opti_behavior_db_dep_file ) ) {
			require_once $opti_behavior_db_dep_file;
		}
	}
	require_once $opti_behavior_db_file;
}

$opti_behavior_drop_targets = array(
	array(
		'db'     => $wpdb,
		'prefix' => $wpdb->prefix,
	),
);
if ( class_exists( 'Opti_Behavior_DB' ) && Opti_Behavior_DB::is_separate() ) {
	// `db()` hands back the dead-end object when that database is unreachable:
	// the DROPs then do nothing instead of killing the uninstall.
	array_unshift(
		$opti_behavior_drop_targets,
		array(
			'db'     => Opti_Behavior_DB::db(),
			'prefix' => Opti_Behavior_DB::prefix(),
		)
	);
}

/*
 * Drops one plugin table wherever it lives. A closure, not a function: WordPress
 * includes this file inside `uninstall_plugin()`, so its variables are local and
 * a function could not read the target list.
 */
$opti_behavior_drop_table = function ( $base ) use ( $opti_behavior_drop_targets ) {
	foreach ( $opti_behavior_drop_targets as $opti_behavior_target ) {
		if ( ! is_object( $opti_behavior_target['db'] ) ) {
			continue;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall drops its own tables; the name is built from the site prefix.
		$opti_behavior_target['db']->query( 'DROP TABLE IF EXISTS `' . $opti_behavior_target['prefix'] . $base . '`' );
	}
};

// Snapshot the debug-log location BEFORE the options are wiped: the log
// folder is removed further down, after the data directory.
$opti_behavior_debug_settings = get_option( 'opti_behavior_heatmap_debug_settings', array() );
$opti_behavior_debug_settings = is_array( $opti_behavior_debug_settings ) ? $opti_behavior_debug_settings : array();

// Delete all plugin options.
delete_option( 'opti_behavior_heatmap_option' );
delete_option( 'opti_behavior_delete_on_uninstall' );
delete_option( 'opti_behavior_db_size_cap_state' );
delete_option( 'opti_behavior_db_schema_migration_state' );
delete_option( 'opti_behavior_db_space_reclaim_state' );
delete_option( 'opti_behavior_cold_compress_state' );
delete_option( 'opti_behavior_cold_compress_lock' );
delete_option( 'opti_behavior_db_space_reclaim_lock' );
// Separate database (OPT-3199): write journal counters + table migration state.
delete_option( 'opti_behavior_db_buffer_state' );
delete_option( 'opti_behavior_db_buffer_pending' );
delete_option( 'opti_behavior_db_buffer_secret' );
delete_option( 'opti_behavior_db_table_migration' );
delete_option( 'opti_behavior_db_leftover_question' );
delete_option( 'opti_behavior_db_last_error' );
delete_option( 'opti_behavior_db_key_fallback' );
delete_option( 'opti_behavior_page_type_prune_migrated' );
delete_option( 'opti_behavior_page_type_prune_state' );
delete_option( 'opti_behavior_spam_few_scrolls_repair' );
delete_option( 'opti_behavior_spam_referrer_repair' );
delete_option( 'opti_behavior_spam_referrer_list_repair' );
delete_option( 'opti_behavior_url_privacy_repair' );
// Resume point of an unfinished retention purge (OPT-3374).
delete_option( 'opti_behavior_retention_resume' );
// Site change log (Pages tab "what changed in WordPress").
delete_option( 'opti_behavior_site_changes' );
delete_option( 'opti_behavior_site_changes_snapshot' );
// Page X-Ray: buttons the owner picked per page.
delete_option( 'opti_behavior_xray_picked_ctas' );
delete_option( 'opti_behavior_heatmap_debug_settings' );
delete_option( 'opti_behavior_heatmap_data_protection' );
delete_option( 'opti_behavior_heatmap_last_integrity_check' );
delete_option( 'opti_behavior_db_version' );
delete_option( 'opti_behavior_db_optimization_status' );
delete_option( 'opti_behavior_file_storage_settings' );
// Orphaned recording-file sweep (Ticket C, scheduled by Pro).
delete_option( 'opti_behavior_orphan_sweep_done' );
delete_option( 'opti_behavior_orphan_sweep_state' );
delete_option( 'opti_behavior_heatmap_migration_status' );
delete_option( 'opti_behavior_heatmap_migration_complete' );
delete_option( 'opti_behavior_hm_pages_deduped' );
delete_option( 'opti_behavior_master_secret' );
delete_option( 'opti_behavior_auto_cleanup_settings' );
delete_option( 'opti_behavior_cleanup_logs' );
delete_option( 'opti_behavior_cleanup_task_runs' );
delete_option( 'opti_behavior_cleanup_task_manual' );
delete_option( 'opti_behavior_admin_language' );
delete_option( 'opti_behavior_i18n_migrated_1815' );
delete_option( 'opti_behavior_traffic_settings' );
delete_option( 'opti_behavior_intent_rules' );
// Site-wide saved advanced-filter profiles (FREE-owned; PRO must never delete it).
delete_option( 'opti_behavior_filter_profiles' );
delete_option( 'opti_behavior_form_analytics_settings' );
// Free tracker options
delete_option( 'opti_behavior_tracker_last_heartbeat' );
// Tracker heartbeat notice + collection test (OPT-1943).
delete_option( 'opti_behavior_heartbeat_dismissed_until' );
delete_option( 'opti_behavior_heartbeat_probe' );
delete_option( 'opti_behavior_tracked' );
delete_option( 'opti_behavior_has_data_7d' );
// Consent / welcome options
delete_option( 'opti_behavior_consent_accepted' );
delete_option( 'opti_behavior_consent_choice' );
delete_option( 'opti_behavior_consent_version' );
delete_option( 'opti_behavior_activation_redirect' );
// Onboarding popup options
delete_option( 'opti_behavior_onboarding_dismissed' );
delete_option( 'opti_behavior_onboarding_goal' );
// Review reminder banner options
delete_option( 'opti_behavior_review_installed_at' );
delete_option( 'opti_behavior_review_banner_status' );
delete_option( 'opti_behavior_review_banner_remind_at' );
delete_option( 'opti_behavior_review_has_clicks' );
delete_option( 'opti_behavior_review_value_seen_at' );
// Setup guide (setup check + one-time messages)
delete_option( 'opti_behavior_admin_visits_choice' );
delete_option( 'opti_behavior_menu_notice' );
delete_option( 'opti_behavior_guide_seen_version' );
delete_option( 'opti_behavior_first_visit_seen' );
delete_option( 'opti_behavior_storage_error' );
// Local country database (the file lives in uploads/opti-behavior-data/geo/, deleted with that folder below).
delete_option( 'opti_behavior_geo_db_optin' );
delete_option( 'opti_behavior_geo_db_monthly' );
delete_option( 'opti_behavior_geo_db_status' );
delete_option( 'opti_behavior_geo_db_notice_dismissed' );
// A/B testing options.
delete_option( 'opti_behavior_ab_free_limits' );
delete_option( 'opti_behavior_ab_settings' );
delete_option( 'opti_behavior_ab_db_version' );
delete_option( 'opti_behavior_funnel_db_version' );
delete_option( 'opti_behavior_ab_ga4_settings' );
// Trial-related options.
delete_option( 'opti_behavior_trial_license_key' );
delete_option( 'opti_behavior_trial_expires_at' );
delete_option( 'opti_behavior_trial_choice' );
delete_option( 'opti_behavior_installation_id' );
delete_option( 'opti_behavior_active_trial_key' );
// Trial notice: closed flag + date of the old one-click trial (before OPT-763).
delete_option( 'opti_behavior_pro_trial_banner_dismissed' );
delete_option( 'opti_behavior_pro_trial_started' );
// Last licence answer cached by Pro (left behind when Pro is removed without its own uninstall).
delete_option( 'opti_behavior_license_status_last' );
// Scheduled heatmap sync auto-repair (Danger Zone toggle).
delete_option( 'opti_behavior_heatmap_auto_repair_enabled' );
delete_option( 'opti_behavior_heatmap_auto_repair_cursor' );
// File-first heatmap registry rebuild (Danger Zone tool).
delete_option( 'opti_behavior_heatmap_rebuild_cursor' );
delete_option( 'opti_behavior_heatmap_rebuild_progress' );
delete_option( 'opti_behavior_heatmap_rebuild_control' );
// Product auto-rebuild triggers (one-shot migration flag + weekly probe).
delete_option( 'opti_behavior_heatmap_rebuild_migration_done' );
delete_option( 'opti_behavior_heatmap_rebuild_probe_last_run' );
delete_option( 'opti_behavior_heatmap_rebuild_probe_baseline' );
// `_orphaned/` archive dry-run report (Danger Zone tool, report-only).
delete_option( 'opti_behavior_heatmap_orphan_report_cursor' );
delete_option( 'opti_behavior_heatmap_orphan_report_progress' );
delete_option( 'opti_behavior_heatmap_orphan_report_control' );
// `_orphaned/` archive retention purge (daily auto-protection).
delete_option( 'opti_behavior_heatmap_orphan_purge_cursor' );
delete_option( 'opti_behavior_heatmap_orphan_purge_progress' );
delete_option( 'opti_behavior_heatmap_orphan_retention_days' );
// `_orphaned/` archive restore (Danger Zone recovery tool).
delete_option( 'opti_behavior_heatmap_orphan_restore_cursor' );
delete_option( 'opti_behavior_heatmap_orphan_restore_progress' );
delete_option( 'opti_behavior_heatmap_orphan_restore_hold_until' );
// Unified Retention Protocol (master raw-data retention + dimension backfill flag).
delete_option( 'opti_behavior_data_retention' );
delete_option( 'opti_behavior_dimension_backfill_done' );
// Tiered Retention (round 2): heavy-files tier "files archived" page flags.
delete_option( 'opti_behavior_heatmap_files_expired_pages' );
// Pending "debug auto-disabled after 3 hours" admin notice.
delete_option( 'opti_behavior_debug_auto_disabled_notice' );

// Settings groups written by the settings page / subsystems.
delete_option( 'opti_behavior_debug_settings' );
delete_option( 'opti_behavior_privacy_settings' );
delete_option( 'opti_behavior_recording_settings' );
delete_option( 'opti_behavior_errors_tracking_settings' );
delete_option( 'opti_behavior_report_email_settings' );
delete_option( 'opti_behavior_report_schedules' );
delete_option( 'opti_behavior_frontend_stats_bar' );
delete_option( 'opti_behavior_onboarding_goal_recipe' );
delete_option( 'opti_behavior_onboarding_create_funnels' );

// Smart Insights (generator, scheduler, notifications, segment cache salt).
delete_option( 'opti_behavior_smart_insights_last_generation' );
delete_option( 'opti_behavior_smart_insights_notifications' );
delete_option( 'opti_behavior_smart_insights_scheduler' );
delete_option( 'opti_behavior_smart_insights_scheduler_state' );
delete_option( 'opti_behavior_si_rules_version' );
delete_option( 'opti_behavior_si_parent_loop_repair' );
delete_option( 'opti_behavior_hm_variant_repair' ); // Heatmap query-variant mapping repair state (OPT-365).
delete_option( 'opti_behavior_si_menu_severity' ); // Admin-menu lightbulb colour (Smart Insights repository).
delete_option( 'opti_behavior_smart_insights_segment_cache_salt' );

// Privacy salts + registration / API heartbeat state.
delete_option( 'opti_behavior_daily_salt' );
delete_option( 'opti_behavior_daily_salt_date' );
// Anonymous daily salts: one option per UTC day (opti_behavior_anon_salt_Ymd).
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'opti\_behavior\_anon\_salt\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_option( 'opti_behavior_first_activated_at' );
delete_option( 'opti_behavior_dash_cache_gen' );
delete_option( 'opti_behavior_registered_site_url' );
delete_option( 'opti_behavior_registration_date' );
delete_option( 'opti_behavior_last_api_success' );

// Engagement counters + funnel autopilot / suggestions state.
delete_option( 'opti_behavior_engagement_counters' );
delete_option( 'opti_behavior_funnel_autopilot_last_scan' );
delete_option( 'opti_behavior_funnel_suggestions_dismissed' );
delete_option( 'opti_behavior_bl_last_sweep' );

// Heatmap sync / reconcile / tier cursors and cache version.
delete_option( 'opti_behavior_heatmap_auto_repair_last_complete' );
delete_option( 'opti_behavior_heatmap_backfill_complete' );
delete_option( 'opti_behavior_heatmap_backfill_cursor' );
delete_option( 'opti_behavior_heatmap_cache_ver' );
delete_option( 'opti_behavior_heatmap_cache_ver_at' );
delete_option( 'opti_behavior_heatmap_ingest_scale' );
delete_option( 'opti_behavior_heatmap_files_tier_cursor' );
delete_option( 'opti_behavior_heatmap_page_resets' );
delete_option( 'opti_behavior_heatmap_force_indexed_until' );
delete_option( 'opti_behavior_heatmap_reconcile_cursor' );
delete_option( 'opti_behavior_heatmap_sync_cursor' );
delete_option( 'opti_behavior_heatmap_total_files_estimate' );
delete_option( 'opti_behavior_stale_finalize_watermark' );

// Cleanup-sweep watermarks (dashboard / errors / recordings tiers).
delete_option( 'opti_behavior_sweep_dashboard' );
delete_option( 'opti_behavior_sweep_dashboard_dirty' );
delete_option( 'opti_behavior_sweep_errors' );
delete_option( 'opti_behavior_sweep_errors_dirty' );
delete_option( 'opti_behavior_sweep_recordings' );
delete_option( 'opti_behavior_sweep_recordings_dirty' );

// One-shot migration / backfill flags (never re-created after uninstall).
delete_option( 'opti_behavior_ab_metadata_backfill' );
delete_option( 'opti_behavior_auto_cleanup_defaults_migrated' );
delete_option( 'opti_behavior_empty_titles_backfilled' );
delete_option( 'opti_behavior_error_origin_backfill_done' );
delete_option( 'opti_behavior_error_origin_backfill_v2_done' );
delete_option( 'opti_behavior_error_origin_backfill_v3_done' );
delete_option( 'opti_behavior_error_visitor_backfill_done' );
delete_option( 'opti_behavior_exit_pages_backfilled' );
delete_option( 'opti_behavior_friction_error_group_backfill_done' );
delete_option( 'opti_behavior_friction_error_group_gap_drain_done' );
delete_option( 'opti_behavior_friction_error_signature_backfill_done' );
delete_option( 'opti_behavior_friction_noise_cleanup_done' );
delete_option( 'opti_behavior_friction_target_key_backfill_done' );
delete_option( 'opti_behavior_hm_agg_allowlist_url_resynced' );
delete_option( 'opti_behavior_hm_agg_click_dedupe_resynced' ); // OPT-589 one-time list resync.
delete_option( 'opti_behavior_hm_orphan_files_archived' );
delete_option( 'opti_behavior_hm_qa_mappings_purged' );
delete_option( 'opti_behavior_invalid_data_cleaned_ver' );
delete_option( 'opti_behavior_large_indexes_ver' );
delete_option( 'opti_behavior_null_ip_migrated' );
delete_option( 'opti_behavior_pageview_exit_flags_backfilled' );
delete_option( 'opti_behavior_sc_max_rows_50k_migrated' );
delete_option( 'opti_behavior_session_duration_cap_migrated' );
delete_option( 'opti_behavior_session_duration_cap_migrated_v2' );
delete_option( 'opti_behavior_session_duration_cap_v2_daily_cursor' );
delete_option( 'opti_behavior_short_session_default_migrated' );
delete_option( 'opti_behavior_spam_duration_default_migrated' );
delete_option( 'opti_behavior_spam_reclassify_v1_done' );
delete_option( 'opti_behavior_spam_scroll_default_migrated' );
delete_option( 'opti_behavior_url2_canonical_v2_migrated' );
delete_option( 'opti_behavior_widened_indexes_ver' );

// Settings, cursors and cleanup run state that were left behind (OPT-2273,
// guarded by tests/uninstall-options-inventory-opt2273-test.php).
delete_option( 'opti_behavior_funnel_purge_mode' );
delete_option( 'opti_behavior_smart_insights_conversion_value' );
delete_option( 'opti_behavior_invalid_cleanup_cursor' );
delete_option( 'optibehavior_indexes_last_checked' );
delete_option( 'optibehavior_referrers_last_backfill' );
delete_option( 'optibehavior_bot_cleanup_total' );
delete_option( 'optibehavior_bot_cleanup_deleted' );
delete_option( 'optibehavior_bot_cleanup_rows_deleted_by_table' );
delete_option( 'optibehavior_bot_cleanup_files_deleted' );
delete_option( 'optibehavior_bot_cleanup_orphaned_visitors_deleted' );
delete_option( 'optibehavior_smart_cleanup_total' );
delete_option( 'optibehavior_smart_cleanup_deleted' );
delete_option( 'optibehavior_smart_cleanup_rows_deleted_by_table' );
delete_option( 'optibehavior_smart_cleanup_files_deleted' );
delete_option( 'optibehavior_smart_cleanup_orphaned_visitors_deleted' );
delete_option( 'optibehavior_smart_cleanup_estimated_bytes_reclaimed' );
delete_option( 'optibehavior_smart_cleanup_warnings' );
delete_option( 'optibehavior_smart_cleanup_optimize_after_cleanup' );

// Transients.
delete_transient( 'opti_behavior_trial_failed' );
delete_transient( 'opti_behavior_pro_download_url' );

// Clear all scheduled cron jobs.
//
// Opti_Behavior_Heatmap_Core::get_all_cron_hooks() is the single source of
// truth for this list (QA-B-SCHEMA-002 / QA-F-SCHEMA-003). It is iterated
// below when the class file can be loaded, so a hook added there is cleared
// here automatically; the literal calls that follow keep the uninstall safe
// when the plugin files are already gone and keep the static parity check
// able to read the list without executing this script.
$opti_behavior_core_file = plugin_dir_path( __FILE__ ) . 'includes/class-opti-behavior-heatmap-core.php';
if ( ! class_exists( 'Opti_Behavior_Heatmap_Core' ) && is_readable( $opti_behavior_core_file ) ) {
	require_once $opti_behavior_core_file;
}
if ( class_exists( 'Opti_Behavior_Heatmap_Core' ) && method_exists( 'Opti_Behavior_Heatmap_Core', 'get_all_cron_hooks' ) ) {
	foreach ( (array) Opti_Behavior_Heatmap_Core::get_all_cron_hooks() as $opti_behavior_cron_hook ) {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( (string) $opti_behavior_cron_hook );
		} else {
			wp_clear_scheduled_hook( (string) $opti_behavior_cron_hook );
		}
	}
}

// --- Recurring events ---
wp_clear_scheduled_hook( 'opti_behavior_heatmap_cron_daily' );
wp_clear_scheduled_hook( 'opti_behavior_aggregate_daily_stats' );
wp_clear_scheduled_hook( 'opti_behavior_send_scheduled_reports' );
wp_clear_scheduled_hook( 'opti_behavior_scheduled_smart_cleanup' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_auto_repair' );
wp_clear_scheduled_hook( 'opti_behavior_smart_insights_generate_daily' );
wp_clear_scheduled_hook( 'opti_behavior_smart_insights_outcome_check' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_sync_reconcile' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_reconcile' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_registry_backfill' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_orphan_purge_daily' );
wp_clear_scheduled_hook( 'opti_behavior_finalize_stale_sessions' );
wp_clear_scheduled_hook( 'opti_behavior_ab_aggregate_daily' );
wp_clear_scheduled_hook( 'opti_behavior_ab_auto_winner_check' );
wp_clear_scheduled_hook( 'opti_behavior_ab_cleanup' );
wp_clear_scheduled_hook( 'opti_behavior_db_size_cap_run' );
wp_clear_scheduled_hook( 'opti_behavior_db_schema_migration_run' );
wp_clear_scheduled_hook( 'opti_behavior_db_space_reclaim_run' );
wp_clear_scheduled_hook( 'opti_behavior_cold_file_compress_run' );
wp_clear_scheduled_hook( 'opti_behavior_daily_heartbeat' );
wp_clear_scheduled_hook( 'opti_behavior_shop_weekly_report' );
// --- One-off events ---
wp_clear_scheduled_hook( 'opti_behavior_debug_auto_disable' );
wp_clear_scheduled_hook( 'opti_behavior_wporg_info_refresh' );
wp_clear_scheduled_hook( 'opti_behavior_heartbeat_probe_run' );
wp_clear_scheduled_hook( 'opti_behavior_smart_insights_scheduler_batch' );
wp_clear_scheduled_hook( 'opti_behavior_smart_insights_upgrade_regenerate' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_agg_sync' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_daily_sync' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_stats_warm' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_registry_rebuild_files' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_orphan_report_scan' );
wp_clear_scheduled_hook( 'opti_behavior_canonlist_refresh' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_canon_sync' );
wp_clear_scheduled_hook( 'opti_behavior_reclassify_spam_batch' );
wp_clear_scheduled_hook( 'opti_behavior_heavy_migrations' );
wp_clear_scheduled_hook( 'opti_behavior_dimension_backfill' );
wp_clear_scheduled_hook( 'opti_behavior_deep_integrity_check' );
wp_clear_scheduled_hook( 'opti_behavior_files_tier_continue' );
wp_clear_scheduled_hook( 'opti_behavior_recording_fallback_continue' );
wp_clear_scheduled_hook( 'opti_behavior_spam_tier_run' );
wp_clear_scheduled_hook( 'opti_behavior_engagement_counters_tick' );
wp_clear_scheduled_hook( 'opti_behavior_page_type_prune_run' );
wp_clear_scheduled_hook( 'opti_behavior_page_type_prune_restore' );
wp_clear_scheduled_hook( 'opti_behavior_geo_db_check' );
wp_clear_scheduled_hook( 'opti_behavior_page_type_prune_purge' );
wp_clear_scheduled_hook( 'opti_behavior_spam_few_scrolls_repair' );
wp_clear_scheduled_hook( 'opti_behavior_spam_referrer_repair' );
wp_clear_scheduled_hook( 'opti_behavior_spam_referrer_list_repair' );
wp_clear_scheduled_hook( 'opti_behavior_heatmap_migration_batch' );
wp_clear_scheduled_hook( 'opti_behavior_recording_orphan_sweep' );
// OPT-3827: storage lot background jobs (data-folder migration, write buffer
// replay, table migration, retention continuation) — never cleared before.
wp_clear_scheduled_hook( 'opti_behavior_storage_migration_run' );
wp_clear_scheduled_hook( 'opti_behavior_db_buffer_replay' );
wp_clear_scheduled_hook( 'opti_behavior_db_table_migration_run' );
wp_clear_scheduled_hook( 'opti_behavior_retention_continue' );

// Drop all database tables.
$opti_behavior_drop_table( 'optibehavior_events' );
$opti_behavior_drop_table( 'optibehavior_pages' );
$opti_behavior_drop_table( 'optibehavior_sessions' );
$opti_behavior_drop_table( 'optibehavior_visitors' );
$opti_behavior_drop_table( 'optibehavior_pageviews' );
$opti_behavior_drop_table( 'optibehavior_recordings' );
$opti_behavior_drop_table( 'optibehavior_session_pages' );
$opti_behavior_drop_table( 'optibehavior_referrers' );
$opti_behavior_drop_table( 'optibehavior_outbound_clicks' );
$opti_behavior_drop_table( 'optibehavior_bot_visits' );
$opti_behavior_drop_table( 'optibehavior_report_schedules' );
$opti_behavior_drop_table( 'optibehavior_report_logs' );
$opti_behavior_drop_table( 'optibehavior_heatmap_pages' );
$opti_behavior_drop_table( 'optibehavior_daily_stats' );
$opti_behavior_drop_table( 'optibehavior_daily_dimension_stats' );
$opti_behavior_drop_table( 'optibehavior_errors' );
$opti_behavior_drop_table( 'optibehavior_error_types' );
$opti_behavior_drop_table( 'optibehavior_friction' );
$opti_behavior_drop_table( 'optibehavior_performance' );
$opti_behavior_drop_table( 'optibehavior_broken_links' );
$opti_behavior_drop_table( 'optibehavior_journey_groups' );
$opti_behavior_drop_table( 'opti_behavior_funnels' );
$opti_behavior_drop_table( 'opti_behavior_funnel_tracking' );
$opti_behavior_drop_table( 'optibehavior_form_interactions' );
$opti_behavior_drop_table( 'optibehavior_form_submissions' );
$opti_behavior_drop_table( 'optibehavior_heatmap_daily' );
$opti_behavior_drop_table( 'optibehavior_insights' );
// AI bot daily counters (OPT-2859).
$opti_behavior_drop_table( 'optibehavior_ai_bot_daily' );
delete_option( 'opti_behavior_ai_bot_daily_db_version' );
delete_option( 'opti_behavior_ai_bot_daily_backfill' );
// Shop events (WooCommerce daily counters) + the Pro rows linked to a session.
$opti_behavior_drop_table( 'optibehavior_shop_daily' );
$opti_behavior_drop_table( 'optibehavior_shop_session_events' );
delete_option( 'opti_behavior_shop_db_version' );
delete_option( 'opti_behavior_shop_add_origins' );
delete_option( 'opti_behavior_shop_tracking' );
delete_option( 'opti_behavior_shop_report' );
delete_option( 'opti_behavior_shop_report_state' );
// "Made with Opti-Behavior" box of the reports (OPT-1348).
delete_option( 'opti_behavior_report_credit' );
// Technical signature choice (OPT-2952).
delete_option( 'opti_behavior_signature' );

// Drop A/B testing tables.
$opti_behavior_drop_table( 'optibehavior_ab_daily_stats' );
$opti_behavior_drop_table( 'optibehavior_ab_conversions' );
$opti_behavior_drop_table( 'optibehavior_ab_impressions' );
$opti_behavior_drop_table( 'optibehavior_ab_goals' );
$opti_behavior_drop_table( 'optibehavior_ab_variants' );
$opti_behavior_drop_table( 'optibehavior_ab_tests' );
$opti_behavior_drop_table( 'optibehavior_ab_decision_log' );
$opti_behavior_drop_table( 'optibehavior_ab_targeting_rules' );
$opti_behavior_drop_table( 'optibehavior_ab_schedule' );

// Delete file storage directory (heatmaps, session recordings, events, etc.).
// The folder can have been moved outside WordPress (Settings → Storage, or the
// OPTI_BEHAVIOR_DATA_DIR constant); the previous folder is wiped too when the
// site was still reading from it. The class is not loaded during uninstall, so
// the location is read straight from its option.
$opti_behavior_upload_dir = wp_upload_dir();
$opti_behavior_data_dirs  = array();

if ( ! empty( $opti_behavior_upload_dir['basedir'] ) ) {
	$opti_behavior_data_dirs[] = trailingslashit( $opti_behavior_upload_dir['basedir'] ) . 'opti-behavior-data/';
}

$opti_behavior_location = get_option( 'opti_behavior_storage_location', array() );
if ( ! is_array( $opti_behavior_location ) ) {
	$opti_behavior_location = array();
}

$opti_behavior_custom_dirs = array();
if ( defined( 'OPTI_BEHAVIOR_DATA_DIR' ) && '' !== trim( (string) OPTI_BEHAVIOR_DATA_DIR ) ) {
	$opti_behavior_custom_dirs[] = (string) OPTI_BEHAVIOR_DATA_DIR;
}
if ( ! empty( $opti_behavior_location['path'] ) ) {
	$opti_behavior_custom_dirs[] = (string) $opti_behavior_location['path'];
}
foreach ( $opti_behavior_custom_dirs as $opti_behavior_custom_dir ) {
	$opti_behavior_custom_dir = trailingslashit( str_replace( '\\', '/', $opti_behavior_custom_dir ) );
	// A custom folder is shared by a network: only this site's sub-folder goes.
	$opti_behavior_data_dirs[] = is_multisite()
		? $opti_behavior_custom_dir . 'site-' . get_current_blog_id() . '/'
		: $opti_behavior_custom_dir;
}

if ( ! empty( $opti_behavior_location['legacy_path'] ) ) {
	$opti_behavior_data_dirs[] = trailingslashit( str_replace( '\\', '/', (string) $opti_behavior_location['legacy_path'] ) );
}

foreach ( array_unique( $opti_behavior_data_dirs ) as $opti_behavior_data_dir ) {
	if ( file_exists( $opti_behavior_data_dir ) ) {
		opti_behavior_uninstall_delete_directory( $opti_behavior_data_dir );
	}
}

delete_option( 'opti_behavior_storage_location' );
delete_option( 'opti_behavior_storage_migration' );

// OPT-3827: storage lot options left behind until now (data-folder choice,
// background-job mode / speed / activity flag, slow-page sync list, Shop
// add-to-cart guard timestamp, table-creation marker).
delete_option( 'opti_behavior_db_location' );
delete_option( 'opti_behavior_db_activated' );
delete_option( 'opti_behavior_background_mode' );
delete_option( 'opti_behavior_background_speed' );
delete_option( 'opti_behavior_bg_jobs_active' );
delete_option( 'opti_behavior_heatmap_sync_slow_pages' );
delete_option( 'opti_behavior_shop_add_guard_since' );
// OPT-3822: CDN / reverse-proxy probe (hashed samples of announced clients).
delete_option( 'opti_behavior_proxy_probe' );
// OPT-3935 (QA OPT-3932): markers of the deferred table creation.
delete_option( 'opti_behavior_feature_tables_deferred' );
delete_option( 'opti_behavior_shared_tables_deferred' );

// Delete the debug log folder (default uploads/opti-behavior-logs/; honours
// custom_log_path + log_folder). Only OUR files are removed and the folder is
// dropped only when that leaves it empty — a customer pointing log_folder at
// a shared directory must never lose foreign files.
$opti_behavior_log_base = ! empty( $opti_behavior_debug_settings['custom_log_path'] )
	? trailingslashit( (string) $opti_behavior_debug_settings['custom_log_path'] )
	: trailingslashit( $opti_behavior_upload_dir['basedir'] );
$opti_behavior_log_folder = isset( $opti_behavior_debug_settings['log_folder'] )
	? trim( (string) $opti_behavior_debug_settings['log_folder'], "/\\ \t" )
	: 'opti-behavior-logs';
if ( '' !== $opti_behavior_log_folder ) {
	$opti_behavior_log_dir = $opti_behavior_log_base . $opti_behavior_log_folder . '/';
	if ( is_dir( $opti_behavior_log_dir ) ) {
		foreach ( (array) glob( $opti_behavior_log_dir . 'opti-behavior-heatmap-debug*.log' ) as $opti_behavior_log_file ) {
			if ( is_file( $opti_behavior_log_file ) ) {
				wp_delete_file( $opti_behavior_log_file );
			}
		}
		foreach ( array( '.htaccess', 'index.php' ) as $opti_behavior_guard_file ) {
			if ( is_file( $opti_behavior_log_dir . $opti_behavior_guard_file ) ) {
				wp_delete_file( $opti_behavior_log_dir . $opti_behavior_guard_file );
			}
		}
		$opti_behavior_log_left = @scandir( $opti_behavior_log_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable dir simply stays.
		if ( is_array( $opti_behavior_log_left ) && count( $opti_behavior_log_left ) <= 2 ) {
			@rmdir( $opti_behavior_log_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty-dir removal; failure is non-fatal.
		}
	}
}

// Delete legacy recordings directory.
$opti_behavior_legacy_dir = WP_CONTENT_DIR . '/opti-behavior-recordings';
if ( file_exists( $opti_behavior_legacy_dir ) ) {
	opti_behavior_uninstall_delete_directory( $opti_behavior_legacy_dir );
}

// Clean up transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_opti_behavior_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_timeout_opti_behavior_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

/**
 * Recursively delete a directory and all its contents.
 *
 * @param string $dir Directory path to delete.
 * @return bool True on success, false on failure.
 */
function opti_behavior_uninstall_delete_directory( $dir ) {
	if ( ! file_exists( $dir ) ) {
		return true;
	}

	if ( ! is_dir( $dir ) ) {
		wp_delete_file( $dir );
		return ! file_exists( $dir );
	}

	foreach ( scandir( $dir ) as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}

		if ( ! opti_behavior_uninstall_delete_directory( $dir . DIRECTORY_SEPARATOR . $item ) ) {
			return false;
		}
	}

	global $wp_filesystem;
	if ( empty( $wp_filesystem ) ) {
		require_once ABSPATH . '/wp-admin/includes/file.php';
		WP_Filesystem();
	}
	return $wp_filesystem->rmdir( $dir );
}
