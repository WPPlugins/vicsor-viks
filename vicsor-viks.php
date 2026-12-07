<?php
/**
 * Plugin Name:       Vicsor Viks — AI Site Guide
 * Plugin URI:        https://vicsor.eu/products/viks-ai-manager/
 * Description:       An animated AI guide for your site: a fox that walks across your pages, answers visitors' questions from your own content (through the WordPress AI Client or your own OpenAI or Claude key), points at the right section and leads people to the right page or to your contacts.
 * Version:           0.4.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Vicsor
 * Author URI:        https://vicsor.eu
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vicsor-viks
 * Domain Path:       /languages
 *
 * @package ViksAI
 */

defined( 'ABSPATH' ) || exit;

/*
 * Earlier name of this plugin: "Viks — AI Manager" (folder viks-ai-manager). Both copies share the same
 * classes, constants, options and tables, so only one of them may run: while the old copy is active, this
 * one stays idle and asks to remove it. The data is kept.
 */

/**
 * Main file of the earlier copy.
 *
 * @return string
 */
function vicsor_viks_old_copy() {
	return 'viks-ai-manager/viks-ai-manager.php';
}

/**
 * Whether the earlier copy is active on this site or network (it loads after this copy: plugins load in
 * alphabetical order). A copy listed as active whose file is gone is not loaded by WordPress.
 *
 * @return bool
 */
function vicsor_viks_old_copy_active() {
	$old     = vicsor_viks_old_copy();
	$active  = (array) get_option( 'active_plugins', array() );
	$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
	return in_array( $old, array_merge( $active, $network ), true ) && file_exists( plugin_dir_path( __DIR__ ) . $old );
}

/**
 * Notice while the old copy is active.
 *
 * @return void
 */
function vicsor_viks_old_copy_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>' . esc_html__( 'Vicsor Viks replaces the plugin you used before (Viks — AI Manager). Please deactivate and delete the old plugin: Vicsor Viks keeps all its settings, conversations and knowledge base, and starts working as soon as the old plugin is deactivated.', 'vicsor-viks' ) . '</p></div>';
}

/*
 * Deleting the old copy runs its uninstall routine, which removes the options and tables both copies share.
 * Right before that, this copy sets its data aside under its own names (an option and renamed tables) and puts
 * it back when the request ends. No file of the other plugin is touched.
 */

/**
 * Options and tables shared with the old copy.
 *
 * @return array{options: string[], tables: string[]}
 */
function vicsor_viks_shared_data() {
	return array(
		'options' => array( 'viks_am_settings', 'viks_am_db', 'viks_am_usage', 'viks_am_last_error', 'viks_am_last_bad_json', 'viks_am_no_reasoning', 'viks_am_kb', 'viks_am_kb_log', 'viks_am_kb_state', 'viks_am_kb_built', 'viks_am_sitemap_ver', 'viks_am_wp_ai' ),
		'tables'  => array( 'viksam_sessions', 'viksam_messages' ),
	);
}

/**
 * Whether a table exists.
 *
 * @param string $table Full table name.
 * @return bool
 */
function vicsor_viks_table_exists( $table ) {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables, once while the old copy is deleted.
}

/**
 * Runs a callback on every site (of a network).
 *
 * @param callable $callback Callback.
 * @return void
 */
function vicsor_viks_each_site( $callback ) {
	if ( ! is_multisite() ) {
		$callback();
		return;
	}
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		switch_to_blog( (int) $site_id );
		$callback();
		restore_current_blog();
	}
}

/**
 * Sets the shared data of the current site aside.
 *
 * @return void
 */
function vicsor_viks_set_aside() {
	global $wpdb;
	$shared = vicsor_viks_shared_data();
	$kept   = array();
	foreach ( $shared['options'] as $name ) {
		$value = get_option( $name, null );
		if ( null !== $value ) {
			$kept[ $name ] = $value;
		}
	}
	if ( ! $kept ) {
		return;
	}
	update_option( 'vicsor_viks_kept', $kept, false );
	foreach ( $shared['tables'] as $table ) {
		$from = $wpdb->prefix . $table;
		$to   = $wpdb->prefix . 'vicsor_viks_kept_' . $table;
		if ( vicsor_viks_table_exists( $from ) && ! vicsor_viks_table_exists( $to ) ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $from, $to ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Own table.
		}
	}
}

/**
 * Puts the data of the current site back.
 *
 * @return void
 */
function vicsor_viks_put_back() {
	global $wpdb;
	$kept = get_option( 'vicsor_viks_kept', null );
	if ( ! is_array( $kept ) ) {
		return;
	}
	$shared = vicsor_viks_shared_data();
	foreach ( $shared['tables'] as $table ) {
		$to   = $wpdb->prefix . $table;
		$from = $wpdb->prefix . 'vicsor_viks_kept_' . $table;
		if ( ! vicsor_viks_table_exists( $from ) ) {
			continue;
		}
		// An empty table another request may have created in the meantime.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $to ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Own table.
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $from, $to ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Own table.
	}
	foreach ( $kept as $name => $value ) {
		if ( in_array( $name, $shared['options'], true ) ) {
			update_option( $name, $value, 'viks_am_settings' === $name || 'viks_am_db' === $name );
		}
	}
	delete_option( 'vicsor_viks_kept' );
}

/**
 * Puts the data back on every site.
 *
 * @return void
 */
function vicsor_viks_put_back_all() {
	vicsor_viks_each_site( 'vicsor_viks_put_back' );
}

/**
 * The old copy is about to be uninstalled.
 *
 * @param string $plugin Plugin file being uninstalled.
 * @return void
 */
function vicsor_viks_keep_data( $plugin ) {
	if ( plugin_basename( (string) $plugin ) !== vicsor_viks_old_copy() ) {
		return;
	}
	vicsor_viks_each_site( 'vicsor_viks_set_aside' );
	add_action( 'shutdown', 'vicsor_viks_put_back_all', 0 ); // Runs even when the uninstall routine fails.
}
add_action( 'pre_uninstall_plugin', 'vicsor_viks_keep_data' );
add_action( 'admin_init', 'vicsor_viks_put_back' ); // A request that was killed before its shutdown.

if ( vicsor_viks_old_copy_active() ) {
	add_action( 'admin_notices', 'vicsor_viks_old_copy_notice' );
	add_action( 'network_admin_notices', 'vicsor_viks_old_copy_notice' );
	return;
}

define( 'VIKS_AM_VERSION', '0.4.1' );
define( 'VIKS_AM_FILE', __FILE__ );
define( 'VIKS_AM_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIKS_AM_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'ViksAI\\' ) ) {
			return;
		}
		$file = VIKS_AM_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, 7 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook(
	__FILE__,
	static function () {
		\ViksAI\Store::install();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		// Settings and data stay; only our cron events stop (they are scheduled again on the next load).
		foreach ( array( 'viks_am_kb_one', 'viks_am_kb_nightly', 'viks_am_kb_night_step' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		\ViksAI\Plugin::instance()->boot();
	}
);
