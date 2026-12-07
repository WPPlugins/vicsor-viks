<?php
/**
 * Bootstrap: front-end widget, REST route, admin.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything.
	 */
	public function boot() {
		SiteMap::hooks();
		Store::hooks();
		Knowledge::hooks();
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		if ( is_admin() ) {
			Admin::hooks();
		}
		/**
		 * Fires when Vicsor Viks is loaded: the place for add-ons to hook in.
		 *
		 * @param string $version Version of the free plugin.
		 */
		do_action( 'viks_am_loaded', VIKS_AM_VERSION );
	}

	/**
	 * Whether the widget shows on this request.
	 *
	 * @return bool
	 */
	private function should_show() {
		if ( ! Settings::get( 'enabled' ) || is_admin() || wp_doing_ajax() || is_feed() || is_embed() ) {
			return false;
		}
		if ( Settings::get( 'admins_only' ) && ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
		$path = Lang::strip_prefix( $path );
		foreach ( preg_split( '/\R/', (string) Settings::get( 'exclude_paths' ) ) as $ex ) {
			$ex = trim( $ex );
			if ( '' !== $ex && 0 === strpos( $path, $ex ) ) {
				return false;
			}
		}
		/**
		 * Filter whether Viks shows on the current page (add-ons hide him e.g. in their preview frames).
		 *
		 * @param bool $show Show.
		 */
		return (bool) apply_filters( 'viks_am_show', true );
	}

	/**
	 * Front-end assets + config.
	 */
	public function enqueue() {
		if ( ! $this->should_show() ) {
			return;
		}
		$s    = Settings::all();
		$lang = Lang::current();
		wp_enqueue_script(
			'viks-ai-manager',
			VIKS_AM_URL . 'assets/viks.js',
			array(),
			VIKS_AM_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$quick = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', Lang::text( 'quick_replies', $lang ) ) ) ) );
		$cfg   = array(
			'rest'       => esc_url_raw( rest_url( Rest::NS . '/chat' ) ),
			'nonce'      => $s['admins_only'] ? wp_create_nonce( 'wp_rest' ) : '',
			'css'        => VIKS_AM_URL . 'assets/viks.css?ver=' . VIKS_AM_VERSION,
			'sprite'     => VIKS_AM_URL . 'assets/viks.webp',
			// Frame-by-frame sprite sheets of the fox (frames of equal width in one row). An add-on may
			// replace them with its own character (sheets = null + sprite = a single static image).
			'sheets'     => array(
				'idle'  => VIKS_AM_URL . 'assets/viks-idle.png?ver=' . VIKS_AM_VERSION,
				'point' => VIKS_AM_URL . 'assets/viks-point.png?ver=' . VIKS_AM_VERSION,
			),
			'frames'     => 8,
			'paw'        => array( 0.94, 0.6 ),
			'size'       => (int) $s['size'],
			'name'       => Lang::text( 'name', $lang ),
			'greeting'   => Lang::text( 'greeting', $lang ),
			'lang'       => $lang,
			'langPrefix' => Lang::path_prefix( $lang ),
			'quick'      => array_slice( $quick, 0, 4 ),
			'mobile'     => (bool) $s['show_on_mobile'],
			'ai'         => Settings::has_ai(),
			'nudges'     => false, // AI-written tips: an add-on turns them on (and serves them, see viks_am_allow_nudge)
			'proact'     => (bool) $s['proactive'],
			'stream'     => false, // streamed replies: an add-on turns them on (see viks_am_stream_start)
			'delay'      => (int) $s['welcome_delay'],
			'maxHints'   => (int) $s['max_hints'],
			'rules'      => Lang::localize_rules( Rules::active(), $lang ),
			'i18n'       => array(
				'placeholder' => __( 'Ask me anything…', 'vicsor-viks' ),
				'send'        => __( 'Send', 'vicsor-viks' ),
				'close'       => __( 'Hide', 'vicsor-viks' ),
				'open'        => __( 'Open the guide', 'vicsor-viks' ),
				'thinking'    => __( 'Thinking…', 'vicsor-viks' ),
				'error'       => __( 'Oops, my connection dropped. Try again in a moment.', 'vicsor-viks' ),
				'notnow'      => __( 'Not now', 'vicsor-viks' ),
				'sleep'       => __( 'Hide the guide for today', 'vicsor-viks' ),
				'expand'      => __( 'Expand the chat', 'vicsor-viks' ),
				/* translators: %d: messages left in this session. */
				'left'        => __( 'Messages left: %d', 'vicsor-viks' ),
				'lastOne'     => __( 'That was the last message for this visit. A manager will gladly help further:', 'vicsor-viks' ),
				'limitPh'     => __( 'Message limit reached — contact a manager', 'vicsor-viks' ),
				/* translators: %d: days. */
				'renews'      => __( 'New messages will be available in %d day(s).', 'vicsor-viks' ),
				/* translators: %d: number of hidden earlier messages. */
				'earlier'     => __( '↑ Earlier messages (%d)', 'vicsor-viks' ),
				'restart'     => __( 'Start over', 'vicsor-viks' ),
			),
		);
		/**
		 * Filter the front-end config.
		 *
		 * @param array $cfg Config.
		 */
		$cfg = apply_filters( 'viks_am_front_config', $cfg );
		wp_add_inline_script( 'viks-ai-manager', 'window.ViksAIConfig=' . wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		/**
		 * Fires after the guide script is enqueued on a page. Add-ons enqueue their front scripts here with
		 * the dependency "viks-ai-manager" and register through window.ViksAI.hooks (see assets/viks.js).
		 *
		 * @param array $cfg Front config.
		 */
		do_action( 'viks_am_enqueued', $cfg );
	}
}
