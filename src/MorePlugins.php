<?php
/**
 * "More plugins from Vicsor": one quiet card at the bottom of the plugin's own Overview and two links in
 * the row of the plugin on the Plugins screen. Static list, nothing is loaded from the internet.
 * Hidden when the plugin is white-labelled (another name or author).
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Links to the other free plugins of the same author.
 */
final class MorePlugins {

	/** This plugin in the list below (left out of the card). */
	const SELF = 'vicsor-viks';

	/** The plugin page on WordPress.org (reviews). */
	const WPORG = 'vicsor-viks';

	/**
	 * Registers the Plugins screen links.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 3 );
	}

	/**
	 * Whether the links are shown: not when the admin shows the plugin under another name.
	 *
	 * @return bool
	 */
	private static function enabled() {
		$own = __( 'Vicsor Viks', 'vicsor-viks' ) === Admin::brand()['name'];
		/**
		 * Filter whether Viks shows links to the other free plugins of Vicsor (Overview card, Plugins screen).
		 *
		 * @param bool $show Default: true unless the plugin is shown under another name.
		 */
		return (bool) apply_filters( 'viks_am_more_plugins', $own );
	}

	/**
	 * The free plugins: slug => [name, product page path on vicsor.eu, one line].
	 *
	 * @return array<string, array{0:string, 1:string, 2:string}>
	 */
	private static function plugins() {
		return array(
			'bottally'                => array( 'BotTally', 'products/ai-bot-insights/', __( 'See which AI bots read your site and decide which of them may.', 'vicsor-viks' ) ),
			'vicsor-social-publisher' => array( 'Vicsor Social Publisher', 'products/skypost/', __( 'New posts go to Bluesky and Mastodon automatically.', 'vicsor-viks' ) ),
			'siteprobe'               => array( 'Siteprobe', 'products/siteprobe/', __( 'A technical audit of your site with an AI action plan.', 'vicsor-viks' ) ),
			'rankprobe'               => array( 'Rankprobe', 'products/rankprobe/', __( 'An SEO audit of every page with AI tips.', 'vicsor-viks' ) ),
			'buyerpulse'              => array( 'Buyerpulse', 'products/buyerpulse/', __( 'Win back WooCommerce customers who stopped buying.', 'vicsor-viks' ) ),
			'replyline'               => array( 'Replyline', 'products/chatbridge/', __( 'A chat on your site that you answer from Telegram.', 'vicsor-viks' ) ),
			'tablecast'               => array( 'Tablecast', 'products/syncbase/', __( 'Orders and form entries straight to Notion and Airtable.', 'vicsor-viks' ) ),
			'pinloom'                 => array( 'Pinloom', 'products/pin-feed-for-woocommerce/', __( 'A Pinterest product feed for WooCommerce.', 'vicsor-viks' ) ),
			'cartreel'                => array( 'Cartreel', 'products/pixel-feed-for-tiktok/', __( 'The TikTok pixel and product feed for WooCommerce.', 'vicsor-viks' ) ),
		);
	}

	/**
	 * vicsor.eu URL in the language of the admin (the site has uk, en, ru, de, fr, es, it, pl).
	 *
	 * @param string $path     Path without the leading slash.
	 * @param string $campaign utm_campaign.
	 * @return string
	 */
	private static function url( $path, $campaign ) {
		$map    = array(
			'uk' => '',
			'ru' => 'ru/',
			'de' => 'de/',
			'fr' => 'fr/',
			'es' => 'es/',
			'it' => 'it/',
			'pl' => 'pl/',
		);
		$lang   = strtolower( substr( (string) determine_locale(), 0, 2 ) );
		$prefix = isset( $map[ $lang ] ) ? $map[ $lang ] : 'en/';
		return add_query_arg(
			array(
				'utm_source'   => self::SELF,
				'utm_medium'   => 'plugin',
				'utm_campaign' => $campaign,
			),
			'https://vicsor.eu/' . $prefix . $path
		);
	}

	/**
	 * Plugins screen: "Other plugins" and "Rate" under the description of this plugin.
	 *
	 * @param string[] $meta Row links.
	 * @param string   $file Plugin file.
	 * @param array    $data Plugin data as the Plugins screen shows it.
	 * @return string[]
	 */
	public static function row_meta( $meta, $file, $data = array() ) {
		if ( plugin_basename( VIKS_AM_FILE ) !== $file || ! self::enabled() ) {
			return $meta;
		}
		if ( is_array( $data ) && isset( $data['Author'] ) && 'Vicsor' !== wp_strip_all_tags( (string) $data['Author'] ) ) {
			return $meta; // Another author is shown (white label).
		}
		$meta[] = '<a href="' . esc_url( self::url( 'products/', 'plugins-screen' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Other plugins', 'vicsor-viks' ) . '</a>';
		$meta[] = '<a href="' . esc_url( 'https://wordpress.org/support/plugin/' . self::WPORG . '/reviews/#new-post' ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr__( 'Rate this plugin on WordPress.org', 'vicsor-viks' ) . '">' . esc_html__( 'Rate ★★★★★', 'vicsor-viks' ) . '</a>';
		return $meta;
	}

	/**
	 * The card (at the bottom of the Overview).
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! self::enabled() ) {
			return;
		}
		echo '<section class="viks-ui-card viks-ui-more"><header class="viks-ui-card__head"><span class="viks-ui-card__icon dashicons dashicons-admin-plugins" aria-hidden="true"></span><div>';
		echo '<h2>' . esc_html__( 'More free plugins from Vicsor', 'vicsor-viks' ) . '</h2>';
		echo '<p class="viks-ui-lead">' . esc_html__( 'The team behind Viks also makes these plugins. Each one has a free version.', 'vicsor-viks' ) . '</p>';
		echo '</div></header><ul class="viks-ui-more__list">';
		foreach ( self::plugins() as $slug => $p ) {
			if ( self::SELF === $slug ) {
				continue;
			}
			echo '<li><a href="' . esc_url( self::url( $p[1], 'more-plugins' ) ) . '" target="_blank" rel="noopener noreferrer"><strong>' . esc_html( $p[0] ) . '</strong></a><span>' . esc_html( $p[2] ) . '</span></li>';
		}
		echo '</ul><p class="viks-ui-more__foot">';
		echo '<a href="' . esc_url( self::url( 'products/', 'more-plugins' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'All plugins on vicsor.eu', 'vicsor-viks' ) . ' ↗</a>';
		echo ' · <a href="' . esc_url( 'https://wordpress.org/support/plugin/' . self::WPORG . '/reviews/#new-post' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Like Viks? Rate it on WordPress.org', 'vicsor-viks' ) . ' ↗</a>';
		echo '</p></section>';
	}
}
