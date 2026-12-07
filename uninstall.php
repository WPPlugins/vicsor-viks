<?php
/**
 * Uninstall: removes everything the free plugin stored — its two tables (conversations), options,
 * transients and cron events — on every site of a network. The add-ons (Pro, Insights) remove their own
 * data when they are deleted.
 *
 * @package ViksAI
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The old "Viks — AI Manager" copy (folder viks-ai-manager) is still active and uses the same settings and data: keep them.
if ( in_array( 'viks-ai-manager/viks-ai-manager.php', (array) get_option( 'active_plugins', array() ), true )
	|| ( is_multisite() && array_key_exists( 'viks-ai-manager/viks-ai-manager.php', (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) ) {
	return;
}

/**
 * Cleans one site.
 *
 * @return void
 */
function viks_am_uninstall_site() {
	global $wpdb;

	foreach ( array( 'viksam_messages', 'viksam_sessions' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall of the plugin's own tables.
	}

	$options = array(
		'viks_am_settings',
		'viks_am_db',
		'viks_am_usage',
		'viks_am_last_error',
		'viks_am_last_bad_json',
		'viks_am_no_reasoning',
		'viks_am_kb',
		'viks_am_kb_log',
		'viks_am_kb_state',
		'viks_am_kb_lock',
		'viks_am_kb_built',
		'viks_am_sitemap_ver',
		'viks_am_wp_ai',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients: the site map cache (one per language and version), the model list and the per-visitor
	// hourly counters (viksam_rl_<hash>).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_viks_am_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_viks_am_' ) . '%',
			$wpdb->esc_like( '_transient_viksam_rl_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_viksam_rl_' ) . '%'
		)
	);

	foreach ( array( 'viks_am_kb_one', 'viks_am_kb_nightly', 'viks_am_kb_night_step' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	wp_cache_flush();
}

if ( is_multisite() ) {
	$viks_am_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $viks_am_sites as $viks_am_site_id ) {
		switch_to_blog( (int) $viks_am_site_id );
		viks_am_uninstall_site();
		restore_current_blog();
	}
} else {
	viks_am_uninstall_site();
}
