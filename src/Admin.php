<?php
/**
 * Admin: own top-level menu with sub-pages (Overview, Conversations, AI & knowledge, Character, Scenarios,
 * Limits & privacy). Every page saves only its own settings (Settings::TABS).
 *
 * Add-ons:
 *  - `viks_am_admin_tabs` adds pages (rendered inside this screen, with the same header and styles);
 *  - `viks_am_admin_tab_{tab}` prints extra cards inside the form of a built-in tab. An add-on that saves
 *    there registers its option in the settings group "viks_am" (register_setting) and must return the
 *    stored value when its sanitize callback gets null (the form of another tab was saved);
 *  - `viks_am_brand` changes the name and icon (white label);
 *  - `viks_am_admin_pills`, `viks_am_setup_checks`, `viks_am_privacy_text`, `viks_am_admin_assets`.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
final class Admin {

	const SLUG = 'viks-ai-manager';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_viks_am_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_viks_am_reuse_key', array( __CLASS__, 'ajax_reuse_key' ) );
		add_action( 'admin_post_viks_am_session', array( __CLASS__, 'session_action' ) );
		add_action( 'wp_ajax_viks_am_kb', array( __CLASS__, 'ajax_kb' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VIKS_AM_FILE ), array( __CLASS__, 'action_links' ) );
		MorePlugins::register();
	}

	/**
	 * Sub-pages: tab => [page slug, menu title, dashicon].
	 *
	 * @return array
	 */
	public static function pages() {
		static $pages = null;
		if ( null !== $pages && did_action( 'admin_menu' ) ) {
			return $pages;
		}
		$core = array(
			'overview'      => array( self::SLUG, __( 'Overview', 'vicsor-viks' ), 'dashicons-dashboard' ),
			'conversations' => array( self::SLUG . '-conversations', __( 'Conversations', 'vicsor-viks' ), 'dashicons-format-chat', array( Conversations::class, 'render' ), false ),
			'ai'            => array( self::SLUG . '-ai', __( 'AI & knowledge', 'vicsor-viks' ), 'dashicons-lightbulb' ),
			'character'     => array( self::SLUG . '-character', __( 'Character', 'vicsor-viks' ), 'dashicons-admin-appearance' ),
			'scenarios'     => array( self::SLUG . '-scenarios', __( 'Scenarios', 'vicsor-viks' ), 'dashicons-randomize' ),
			'limits'        => array( self::SLUG . '-limits', __( 'Limits & privacy', 'vicsor-viks' ), 'dashicons-shield' ),
		);
		/**
		 * Filter the admin pages. Add one as
		 *   'my-tab' => [ page slug (start it with "viks-ai-manager-"), menu title, dashicon class,
		 *                 render callback, true = render inside the settings form with the Save bar ]
		 * Built-in tabs: overview, conversations, ai, character, scenarios, limits.
		 *
		 * @param array $pages Pages.
		 */
		$all = (array) apply_filters( 'viks_am_admin_tabs', $core );
		foreach ( $all as $tab => $p ) {
			if ( ! is_array( $p ) || count( $p ) < 3 || ( ! isset( $core[ $tab ] ) && ( empty( $p[3] ) || ! is_callable( $p[3] ) ) ) ) {
				unset( $all[ $tab ] );
			}
		}
		$all += $core;
		$pages = $all;
		return $pages;
	}

	/**
	 * Name and icon of the plugin in the admin (white label: filter `viks_am_brand`).
	 *
	 * @return array [ name, menu, tagline, icon (data URI), sheet (preview sprite sheet URL or '') ]
	 */
	public static function brand() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icon.
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M2 1l5 5h6l5-5v9c0 3-2 6-5 7l-3 2-3-2c-3-1-5-4-5-7V1zm4.5 9a1.3 1.3 0 100 2.6 1.3 1.3 0 000-2.6zm7 0a1.3 1.3 0 100 2.6 1.3 1.3 0 000-2.6zM10 14l-1.6 1.2h3.2L10 14z"/></svg>'
		);
		/**
		 * Filter the name and look of the plugin in the admin.
		 *
		 * @param array $brand name, menu, tagline, icon, sheet.
		 */
		return wp_parse_args(
			(array) apply_filters(
				'viks_am_brand',
				array(
					'name'    => __( 'Vicsor Viks', 'vicsor-viks' ),
					'menu'    => __( 'Viks AI', 'vicsor-viks' ),
					'tagline' => __( 'An animated AI guide that walks over your pages, answers from your content and leads visitors to the right page or to you.', 'vicsor-viks' ),
					'icon'    => $icon,
					'sheet'   => VIKS_AM_URL . 'assets/viks-idle.png?ver=' . VIKS_AM_VERSION,
				)
			),
			array(
				'name'    => '',
				'menu'    => '',
				'tagline' => '',
				'icon'    => $icon,
				'sheet'   => '',
			)
		);
	}

	/**
	 * Tags and attributes allowed in the small HTML fragments the admin screens build (links, pills, flags).
	 *
	 * @return array
	 */
	public static function allowed_html() {
		return array(
			'a'     => array( 'href' => true, 'class' => true, 'target' => true, 'rel' => true, 'title' => true ),
			'span'  => array( 'class' => true, 'title' => true, 'aria-hidden' => true ),
			'img'   => array( 'class' => true, 'src' => true, 'alt' => true, 'width' => true, 'height' => true ),
			'b'     => array(),
			'strong' => array(),
			'em'    => array(),
			'small' => array(),
			'code'  => array(),
			'br'    => array(),
		);
	}

	/**
	 * Admin URL of a tab.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = 'overview' ) {
		$pages = self::pages();
		return admin_url( 'admin.php?page=' . ( isset( $pages[ $tab ] ) ? $pages[ $tab ][0] : self::SLUG ) );
	}

	/**
	 * Menu: own top-level item with the fox icon.
	 */
	public static function menu() {
		$b = self::brand();
		add_menu_page( $b['name'], $b['menu'], 'manage_options', self::SLUG, array( __CLASS__, 'render' ), $b['icon'], 58.7 );
		foreach ( self::pages() as $tab => $p ) {
			add_submenu_page( self::SLUG, $p[1] . ' ‹ ' . $b['name'], $p[1], 'manage_options', $p[0], array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * Settings API.
	 */
	public static function register() {
		register_setting(
			'viks_am',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'vicsor-viks' ) . '</a>' );
		return $links;
	}

	/**
	 * Current tab from the page slug.
	 *
	 * @return string
	 */
	private static function current_tab() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( self::pages() as $tab => $p ) {
			if ( $p[0] === $page ) {
				return $tab;
			}
		}
		return 'overview';
	}

	/**
	 * Styles/scripts only on our pages.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'viks-ai-manager-admin', VIKS_AM_URL . 'assets/admin.css', array( 'dashicons' ), VIKS_AM_VERSION );
		wp_enqueue_script( 'viks-ai-manager-admin', VIKS_AM_URL . 'assets/admin.js', array(), VIKS_AM_VERSION, true );
		/**
		 * Fires on the plugin's own admin pages after its styles and scripts: add-ons enqueue theirs here.
		 *
		 * @param string $tab Current tab.
		 */
		do_action( 'viks_am_admin_assets', self::current_tab() );
		wp_localize_script(
			'viks-ai-manager-admin',
			'ViksAIAdmin',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'viks_am_test' ),
				/**
				 * Filter whether the scenario editor offers "Let the AI write this hint" (an add-on serves AI tips).
				 *
				 * @param bool $on On.
				 */
				'aiHints' => (bool) apply_filters( 'viks_am_ai_hints_available', false ),
				'i18n'    => array(
					'testing'   => __( 'Testing…', 'vicsor-viks' ),
					'ok'        => __( '✓ Connected — the model answered.', 'vicsor-viks' ),
					'fail'      => __( '✗ Failed:', 'vicsor-viks' ),
					'copied'    => __( 'Copied', 'vicsor-viks' ),
					/* translators: 1: done, 2: total. */
					'kbProgress' => __( 'Reading pages: %1$s of %2$s…', 'vicsor-viks' ),
					/* translators: %s: pages. */
					'kbDone'    => __( '✓ Done: %s pages in the knowledge base. Updating the history…', 'vicsor-viks' ),
					'kbFail'    => __( '✗ Stopped:', 'vicsor-viks' ),
					/* translators: 1: daily limit, 2: dollars. */
					'month'     => __( 'Worst case at your limit of %1$s AI answers a day: ≈ %2$s a month.', 'vicsor-viks' ),
					'customHint' => __( 'Price unknown for this model — check the pricing page of the provider.', 'vicsor-viks' ),
					'unavail'   => __( 'not available for your key', 'vicsor-viks' ),
					'trigger'   => array(
						'load'   => __( 'After some time on the page', 'vicsor-viks' ),
						'dwell'  => __( 'When the visitor reads a block', 'vicsor-viks' ),
						'idle'   => __( 'When the visitor is idle', 'vicsor-viks' ),
						'scroll' => __( 'After scrolling part of the page', 'vicsor-viks' ),
						'exit'   => __( 'When the visitor is about to leave', 'vicsor-viks' ),
					),
					'when'      => __( 'When', 'vicsor-viks' ),
					'seconds'   => __( 'Seconds', 'vicsor-viks' ),
					'percent'   => __( 'Scrolled, %', 'vicsor-viks' ),
					'path'      => __( 'Only on URLs (regex)', 'vicsor-viks' ),
					'pathPh'    => __( 'e.g. ^/products/ — empty = every page', 'vicsor-viks' ),
					'selector'  => __( 'Block to watch (CSS selector)', 'vicsor-viks' ),
					'selPh'     => __( 'e.g. .pricing — empty = any block', 'vicsor-viks' ),
					'point'     => __( 'Walk to and point at', 'vicsor-viks' ),
					'pointNone' => __( 'Nothing — just talk', 'vicsor-viks' ),
					'pointAuto' => __( 'The main button of the page', 'vicsor-viks' ),
					'pointSel'  => __( 'An element (CSS selector)', 'vicsor-viks' ),
					'say'       => __( 'Viks says', 'vicsor-viks' ),
					'sayHelp'   => __( '{label} is replaced with the text of the element Viks points at.', 'vicsor-viks' ),
					'quick'     => __( 'Quick replies (one per line)', 'vicsor-viks' ),
					'ai'        => __( 'Let the AI write this hint from what the visitor reads', 'vicsor-viks' ),
					'id'        => __( 'ID', 'vicsor-viks' ),
					'up'        => __( 'Move up', 'vicsor-viks' ),
					'down'      => __( 'Move down', 'vicsor-viks' ),
					'dup'       => __( 'Duplicate', 'vicsor-viks' ),
					'del'       => __( 'Delete', 'vicsor-viks' ),
					'delAsk'    => __( 'Delete this scenario?', 'vicsor-viks' ),
					'empty'     => __( 'No scenarios yet. Viks will only greet and answer questions.', 'vicsor-viks' ),
					'badJson'   => __( 'This is not valid JSON.', 'vicsor-viks' ),
					'everyPage' => __( 'every page', 'vicsor-viks' ),
					'sec'       => __( 's', 'vicsor-viks' ),
					'mainBtn'   => __( 'main button', 'vicsor-viks' ),
				),
			)
		);
	}

	/**
	 * admin-post: reset the limit of a session or delete it.
	 */
	public static function session_action() {
		$id = isset( $_POST['session'] ) ? absint( $_POST['session'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		check_admin_referer( 'viks_am_session_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'vicsor-viks' ) );
		}
		if ( isset( $_POST['do'] ) && 'delete' === $_POST['do'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			Store::delete( $id );
			wp_safe_redirect( add_query_arg( 'viks_done', 'deleted', self::url( 'conversations' ) ) );
			exit;
		}
		Store::reset_limit( $id );
		wp_safe_redirect(
			add_query_arg(
				array(
					'session'   => $id,
					'viks_done' => 'reset',
				),
				self::url( 'conversations' )
			)
		);
		exit;
	}

	/**
	 * AJAX: knowledge base rebuild — start, then process a few pages per call.
	 */
	public static function ajax_kb() {
		check_ajax_referer( 'viks_am_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! empty( $_POST['start'] ) ) {
			Knowledge::start( ! empty( $_POST['force'] ) );
		}
		list( $done, $total, $errors ) = Knowledge::step( 2 );
		wp_send_json_success(
			array(
				'done'   => $done,
				'total'  => $total,
				'errors' => $errors,
				'count'  => count( Knowledge::all() ),
			)
		);
	}

	/**
	 * AJAX: test the saved key + model of the provider shown on the screen (even before "Save changes").
	 */
	public static function ajax_test() {
		check_ajax_referer( 'viks_am_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'vicsor-viks' ) ), 403 );
		}
		$prov  = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$saved = Llm::provider();
		Llm::force( $prov );
		if ( Llm::is_wp() ) {
			Llm::wp_probe();
		}
		if ( ! Settings::has_ai() ) {
			wp_send_json_error( array( 'message' => Llm::is_wp() ? __( 'Connect an AI provider in Settings → Connectors first.', 'vicsor-viks' ) : __( 'Save an API key first.', 'vicsor-viks' ) ) );
		}
		$res = Brain::test();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$models = Llm::provider() === $saved ? Models::refresh_available() : Llm::list_models(); // The cache belongs to the saved provider.
		wp_send_json_success( array( 'models' => is_wp_error( $models ) ? null : $models ) );
	}

	/**
	 * AJAX: copy the AI key saved by another Vicsor plugin (server side: the key never reaches the browser) and
	 * switch to its provider.
	 */
	public static function ajax_reuse_key() {
		check_ajax_referer( 'viks_am_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'vicsor-viks' ) ), 403 );
		}
		$prov = isset( $_POST['provider'] ) && Llm::CLAUDE === sanitize_key( wp_unslash( $_POST['provider'] ) ) ? Llm::CLAUDE : Llm::OPENAI;
		$sib  = Settings::sibling_key( $prov );
		if ( ! $sib ) {
			wp_send_json_error( array( 'message' => __( 'No saved key was found.', 'vicsor-viks' ) ) );
		}
		Settings::update(
			array(
				Llm::CLAUDE === $prov ? 'claude_key' : 'api_key' => $sib[1],
				'provider' => $prov,
			)
		);
		delete_transient( Models::AVAILABLE );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ fields */

	/**
	 * Field name attribute.
	 *
	 * @param string $key Key (may contain "][" for nested).
	 * @return string
	 */
	private static function name( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Toggle for any option (add-ons use it for their own options).
	 *
	 * @param string $name    Field name.
	 * @param bool   $checked On.
	 * @param string $label   Label.
	 * @param string $help    What happens.
	 */
	public static function ui_toggle( $name, $checked, $label, $help ) {
		$id = 'viks-' . trim( preg_replace( '/[^a-z0-9_-]+/i', '-', $name ), '-' );
		?>
		<div class="viks-ui-field viks-ui-field--toggle">
			<label class="viks-ui-toggle" for="<?php echo esc_attr( $id ); ?>">
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( (bool) $checked ); ?>>
				<span class="viks-ui-toggle__track" aria-hidden="true"></span>
				<span class="viks-ui-toggle__text">
					<span class="viks-ui-toggle__label"><?php echo esc_html( $label ); ?></span>
					<span class="viks-ui-help"><?php echo esc_html( $help ); ?></span>
				</span>
			</label>
		</div>
		<?php
	}

	/**
	 * Text / number / textarea / url / email field for any option.
	 *
	 * @param string $name  Field name.
	 * @param mixed  $value Value.
	 * @param string $label Label.
	 * @param string $help  Help.
	 * @param string $type  text|number|textarea|url|email.
	 * @param array  $attrs Extra attributes.
	 */
	public static function ui_field( $name, $value, $label, $help, $type = 'text', $attrs = array() ) {
		self::field( '', $label, $help, $type, $attrs, $value, $name );
	}

	/**
	 * Select for any option.
	 *
	 * @param string $name    Field name.
	 * @param string $value   Current value.
	 * @param array  $options value => label.
	 * @param string $label   Label.
	 * @param string $help    Help.
	 */
	public static function ui_select( $name, $value, array $options, $label, $help = '' ) {
		$id = 'viks-' . trim( preg_replace( '/[^a-z0-9_-]+/i', '-', $name ), '-' );
		?>
		<div class="viks-ui-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
				<?php foreach ( $options as $k => $l ) : ?>
					<option value="<?php echo esc_attr( (string) $k ); ?>" <?php selected( (string) $value, (string) $k ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( '' !== $help ) : ?>
				<p class="viks-ui-help"><?php echo esc_html( $help ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Open a card (close it with `</section>`).
	 *
	 * @param string $title Title.
	 * @param string $lead  One sentence about the card.
	 * @param string $icon  Dashicon class.
	 * @param string $class Extra class.
	 */
	public static function ui_card( $title, $lead = '', $icon = '', $class = '' ) {
		self::card( $title, $lead, $icon, $class );
	}

	/**
	 * Toggle.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function toggle( $key, $label, $help ) {
		$id = 'viks-' . $key;
		?>
		<div class="viks-ui-field viks-ui-field--toggle">
			<label class="viks-ui-toggle" for="<?php echo esc_attr( $id ); ?>">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( $key ) ); ?>" value="1" <?php checked( 1, (int) Settings::get( $key ) ); ?>>
				<span class="viks-ui-toggle__track" aria-hidden="true"></span>
				<span class="viks-ui-toggle__text">
					<span class="viks-ui-toggle__label"><?php echo esc_html( $label ); ?></span>
					<span class="viks-ui-help"><?php echo esc_html( $help ); ?></span>
				</span>
			</label>
		</div>
		<?php
	}

	/**
	 * Prints extra HTML attributes, escaped.
	 *
	 * @param array $attrs Name => value.
	 * @return void
	 */
	private static function attrs( $attrs ) {
		foreach ( (array) $attrs as $k => $v ) {
			echo ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
	}

	/**
	 * Text / number / textarea / url field.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 * @param string $type  text|number|textarea|url.
	 * @param array  $attrs Extra attributes.
	 * @param mixed  $value Value override (null = stored setting).
	 * @param string $name  Name override.
	 */
	private static function field( $key, $label, $help, $type = 'text', $attrs = array(), $value = null, $name = '' ) {
		$name  = '' !== $name ? $name : self::name( $key );
		$id    = 'viks-' . trim( preg_replace( '/[^a-z0-9_-]+/i', '-', '' !== $key ? $key : $name ), '-' );
		$value = null === $value ? Settings::get( $key ) : $value;
		?>
		<div class="viks-ui-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php if ( 'textarea' === $type ) : ?>
				<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"<?php self::attrs( $attrs ); ?>><?php echo esc_textarea( (string) $value ); ?></textarea>
			<?php else : ?>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"<?php self::attrs( $attrs ); ?>>
			<?php endif; ?>
			<?php if ( '' !== $help ) : ?>
				<p class="viks-ui-help"><?php echo esc_html( $help ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Model dropdown of one provider with prices and the cost estimate of the selected model.
	 *
	 * @param string $prov Llm::OPENAI or Llm::CLAUDE.
	 */
	private static function model_field( $prov ) {
		$claude    = Llm::CLAUDE === $prov;
		$key       = $claude ? 'claude_model' : 'model';
		$current   = (string) Settings::get( $key );
		$catalog   = Models::catalog( $prov );
		$known     = array();
		foreach ( $catalog as $models ) {
			$known += (array) $models;
		}
		$available = Llm::provider() === $prov ? Models::available() : null;
		$custom    = ! isset( $known[ $current ] );
		$money     = static function ( $v ) {
			// Two decimals, three only when needed: $2.00, $0.10, $0.075.
			$three = $v < 1 && round( $v * 1000 ) % 10 !== 0;
			return '$' . number_format( $v, $three ? 3 : 2, '.', '' );
		};
		$id        = 'viks-' . $key;
		?>
		<div class="viks-ui-field viks-ui-model" data-daily="<?php echo esc_attr( (string) Settings::get( 'daily_limit' ) ); ?>">
			<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Model', 'vicsor-viks' ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( $key ) ); ?>" data-viks-model>
				<?php foreach ( $catalog as $group => $models ) : ?>
					<optgroup label="<?php echo esc_attr( $group ); ?>">
						<?php
						foreach ( (array) $models as $mid => $m ) :
							$k   = Models::per_thousand( $m );
							$off = is_array( $available ) && ! in_array( $mid, $available, true );
							?>
							<option value="<?php echo esc_attr( $mid ); ?>" <?php selected( $current, $mid ); ?>
								data-in="<?php echo esc_attr( $money( $m[0] ) ); ?>" data-cached="<?php echo esc_attr( $money( $m[1] ) ); ?>" data-out="<?php echo esc_attr( $money( $m[2] ) ); ?>"
								data-k="<?php echo esc_attr( (string) round( $k, 4 ) ); ?>" data-note="<?php echo esc_attr( $m[3] ); ?>"<?php echo $off ? ' data-unavailable="1"' : ''; ?>>
								<?php echo esc_html( $mid . '  —  ≈ ' . $money( $k ) . ' / 1000 ' . __( 'answers', 'vicsor-viks' ) . ( $off ? '  (' . __( 'not available for your key', 'vicsor-viks' ) . ')' : '' ) ); ?>
							</option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
				<optgroup label="<?php esc_attr_e( 'Other', 'vicsor-viks' ); ?>">
					<option value="__custom" <?php selected( $custom ); ?>><?php esc_html_e( 'Another model ID…', 'vicsor-viks' ); ?></option>
				</optgroup>
			</select>
			<input type="text" class="viks-ui-model-custom" name="<?php echo esc_attr( self::name( $key . '_custom' ) ); ?>" value="<?php echo $custom ? esc_attr( $current ) : ''; ?>" placeholder="<?php echo $claude ? 'claude-…' : 'gpt-…'; ?>" <?php echo $custom ? '' : 'hidden'; ?>>
			<div class="viks-ui-price" aria-live="polite">
				<div class="viks-ui-price__row">
					<span><b data-p="in"></b><small><?php esc_html_e( 'input', 'vicsor-viks' ); ?></small></span>
					<span><b data-p="cached"></b><small><?php esc_html_e( 'cached input', 'vicsor-viks' ); ?></small></span>
					<span><b data-p="out"></b><small><?php esc_html_e( 'output', 'vicsor-viks' ); ?></small></span>
					<span class="is-main"><b data-p="k"></b><small><?php esc_html_e( 'per 1,000 answers', 'vicsor-viks' ); ?></small></span>
				</div>
				<p class="viks-ui-help" data-p="note"></p>
				<p class="viks-ui-help" data-p="month"></p>
				<p class="viks-ui-help viks-ui-price__src">
					<?php
					printf(
						$claude
							/* translators: 1: date, 2: link. */
							? esc_html__( 'Prices per 1M tokens, Claude standard tier, checked %1$s — %2$s. One answer ≈ 7,000 prompt tokens (about 6,000 of them cached: rules, business facts, site map) + ~150 output tokens; writing the cache costs a little more the first time.', 'vicsor-viks' )
							/* translators: 1: date, 2: link. */
							: esc_html__( 'Prices per 1M tokens, OpenAI standard tier, checked %1$s — %2$s. One answer ≈ 7,000 prompt tokens (about 6,000 of them cached: rules, business facts, site map) + ~150 output tokens.', 'vicsor-viks' ),
						esc_html( $claude ? Models::CLAUDE_PRICES_DATE : Models::PRICES_DATE ),
						'<a href="' . esc_url( $claude ? Models::CLAUDE_PRICING_URL : Models::PRICING_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'current prices', 'vicsor-viks' ) . '</a>'
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Card open.
	 *
	 * @param string $title Title.
	 * @param string $lead  One sentence about the card.
	 * @param string $icon  Dashicon class.
	 * @param string $class Extra class.
	 */
	private static function card( $title, $lead = '', $icon = '', $class = '' ) {
		echo '<section class="viks-ui-card ' . esc_attr( $class ) . '"><header class="viks-ui-card__head">';
		if ( $icon ) {
			echo '<span class="viks-ui-card__icon dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		}
		echo '<div><h2>' . esc_html( $title ) . '</h2>';
		if ( $lead ) {
			echo '<p class="viks-ui-lead">' . esc_html( $lead ) . '</p>';
		}
		echo '</div></header>';
	}

	/* ------------------------------------------------------------------ page */

	/**
	 * Render any of our pages.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab    = self::current_tab();
		$s      = Settings::all();
		if ( Llm::is_wp() || ( 'ai' === $tab && Llm::wp_available() ) ) {
			Llm::wp_probe();
		}
		$has_ai = Settings::has_ai();
		$pages  = self::pages();
		$brand  = self::brand();

		if ( ! $s['enabled'] ) {
			$live = array( 'is-off', __( 'Off', 'vicsor-viks' ) );
		} elseif ( $s['admins_only'] ) {
			$live = array( 'is-warn', __( 'Test mode: only admins see Viks', 'vicsor-viks' ) );
		} else {
			$live = array( 'is-ok', __( 'Live for all visitors', 'vicsor-viks' ) );
		}
		?>
		<div class="wrap viks-ui" data-tab="<?php echo esc_attr( $tab ); ?>">
			<h1 class="screen-reader-text"><?php echo esc_html( $pages[ $tab ][1] . ' ‹ ' . $brand['name'] ); ?></h1>

			<div class="viks-ui-hero">
				<?php if ( '' !== $brand['sheet'] ) : ?>
					<span class="viks-ui-fox" style="background-image:url('<?php echo esc_url( $brand['sheet'] ); ?>')" aria-hidden="true"></span>
				<?php endif; ?>
				<div class="viks-ui-hero__text">
					<div class="viks-ui-hero__title"><?php echo esc_html( $brand['name'] ); ?> <span class="viks-ui-ver">v<?php echo esc_html( VIKS_AM_VERSION ); ?></span></div>
					<div class="viks-ui-hero__sub"><?php echo esc_html( $brand['tagline'] ); ?></div>
				</div>
				<div class="viks-ui-hero__side">
					<span class="viks-ui-pill <?php echo esc_attr( $live[0] ); ?>"><?php echo esc_html( $live[1] ); ?></span>
					<span class="viks-ui-pill <?php echo $has_ai ? 'is-ok' : 'is-warn'; ?>"><?php echo $has_ai ? esc_html__( 'AI connected', 'vicsor-viks' ) : esc_html__( 'Offline mode', 'vicsor-viks' ); ?></span>
					<?php
					/**
					 * Filter extra status pills in the header: [ [ 'class' => is-ok|is-warn|is-off, 'text' => … ] ].
					 *
					 * @param array $pills Pills.
					 */
					foreach ( (array) apply_filters( 'viks_am_admin_pills', array() ) as $pill ) {
						if ( is_array( $pill ) && ! empty( $pill['text'] ) ) {
							echo '<span class="viks-ui-pill ' . esc_attr( isset( $pill['class'] ) ? (string) $pill['class'] : '' ) . '">' . esc_html( (string) $pill['text'] ) . '</span>';
						}
					}
					?>
					<a class="viks-ui-btn viks-ui-btn--ghost" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the site', 'vicsor-viks' ); ?> ↗</a>
				</div>
			</div>

			<nav class="viks-ui-tabs" aria-label="<?php echo esc_attr( $brand['name'] ); ?>">
				<?php foreach ( $pages as $t => $p ) : ?>
					<a href="<?php echo esc_url( self::url( $t ) ); ?>" class="viks-ui-tab<?php echo $t === $tab ? ' is-active' : ''; ?>"<?php echo $t === $tab ? ' aria-current="page"' : ''; ?>>
						<span class="dashicons <?php echo esc_attr( $p[2] ); ?>" aria-hidden="true"></span><?php echo esc_html( $p[1] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			if ( isset( $_GET['settings-updated'] ) ) {
				// Errors of our option and of the add-on options saved in the same form.
				$errors = array_filter(
					get_settings_errors(),
					static function ( $e ) {
						return isset( $e['type'] ) && in_array( $e['type'], array( 'error', 'warning' ), true );
					}
				);
				if ( $errors ) {
					foreach ( $errors as $e ) {
						echo '<div class="viks-ui-toast is-error" role="alert">' . esc_html( $e['message'] ) . '</div>';
					}
				} else {
					echo '<div class="viks-ui-toast" role="status">' . esc_html__( '✓ Saved', 'vicsor-viks' ) . '</div>';
				}
			}
			?>

			<?php
			$custom = isset( $pages[ $tab ][3] ) && is_callable( $pages[ $tab ][3] ) ? $pages[ $tab ][3] : null;
			if ( $custom && empty( $pages[ $tab ][4] ) ) {
				call_user_func( $custom );
				echo '</div>';
				return;
			}
			?>
			<form method="post" action="options.php" class="viks-ui-form">
				<?php settings_fields( 'viks_am' ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::name( '_tab' ) ); ?>" value="<?php echo esc_attr( $tab ); ?>">
				<?php
				if ( $custom ) {
					call_user_func( $custom );
				}
				switch ( $custom ? '' : $tab ) {
					case '':
						break;
					case 'ai':
						self::tab_ai();
						break;
					case 'character':
						self::tab_character();
						break;
					case 'scenarios':
						self::tab_scenarios();
						break;
					case 'limits':
						self::tab_limits();
						break;
					default:
						self::tab_overview();
				}
				if ( ! $custom ) {
					/**
					 * Fires inside the settings form of a built-in tab, after its cards: add-ons add their cards.
					 * The dynamic part is the tab: overview, ai, character, scenarios, limits.
					 */
					do_action( 'viks_am_admin_tab_' . $tab );
				}
				?>
				<div class="viks-ui-savebar">
					<span class="viks-ui-dirty" hidden><?php esc_html_e( 'Unsaved changes', 'vicsor-viks' ); ?></span>
					<button type="submit" class="viks-ui-btn viks-ui-btn--primary"><?php esc_html_e( 'Save changes', 'vicsor-viks' ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ tabs */

	/**
	 * Overview.
	 */
	private static function tab_overview() {
		$s     = Settings::all();
		$usage = get_option( 'viks_am_usage', array() );
		$today = is_array( $usage ) && isset( $usage['day'] ) && gmdate( 'Y-m-d' ) === $usage['day'] ? (int) $usage['count'] : 0;
		$err   = get_option( 'viks_am_last_error' );
		$pct   = min( 100, (int) round( 100 * $today / max( 1, (int) $s['daily_limit'] ) ) );
		?>
		<div class="viks-ui-grid">
			<?php self::card( __( 'Status', 'vicsor-viks' ), __( 'Turn the guide on and choose who sees it.', 'vicsor-viks' ), 'dashicons-visibility' ); ?>
				<?php
				self::toggle( 'enabled', __( 'Show Viks on the site', 'vicsor-viks' ), __( 'The fox appears in the top-right corner of every public page.', 'vicsor-viks' ) );
				self::toggle( 'admins_only', __( 'Test mode: only administrators see him', 'vicsor-viks' ), __( 'Visitors see nothing and cannot use the chat until you turn this off.', 'vicsor-viks' ) );
				?>
			</section>

			<?php self::card( __( 'Today', 'vicsor-viks' ), __( 'AI answers since midnight (UTC).', 'vicsor-viks' ), 'dashicons-chart-bar' ); ?>
				<div class="viks-ui-stats">
					<div class="viks-ui-stat"><span class="viks-ui-stat__num"><?php echo esc_html( (string) $today ); ?></span><span class="viks-ui-stat__label"><?php esc_html_e( 'AI answers', 'vicsor-viks' ); ?></span></div>
					<div class="viks-ui-stat"><span class="viks-ui-stat__num"><?php echo esc_html( (string) $s['daily_limit'] ); ?></span><span class="viks-ui-stat__label"><?php esc_html_e( 'daily limit', 'vicsor-viks' ); ?></span></div>
					<div class="viks-ui-stat"><span class="viks-ui-stat__num"><?php echo esc_html( (string) Store::count_recent( 7 ) ); ?></span><span class="viks-ui-stat__label"><a href="<?php echo esc_url( self::url( 'conversations' ) ); ?>"><?php esc_html_e( 'chats, 7 days', 'vicsor-viks' ); ?></a></span></div>
					<div class="viks-ui-stat"><span class="viks-ui-stat__num viks-ui-stat__num--sm"><?php echo esc_html( self::model_label() ); ?></span><span class="viks-ui-stat__label"><?php esc_html_e( 'model', 'vicsor-viks' ); ?></span></div>
				</div>
				<div class="viks-ui-meter" role="img" aria-label="<?php echo esc_attr( $pct . '%' ); ?>"><span style="width:<?php echo esc_attr( (string) $pct ); ?>%"></span></div>
				<?php if ( is_array( $err ) && ! empty( $err[1] ) && time() - (int) $err[0] < DAY_IN_SECONDS ) : ?>
					<p class="viks-ui-alert"><?php echo esc_html( sprintf( /* translators: %s: error message. */ __( 'Last AI error: %s', 'vicsor-viks' ), $err[1] ) ); ?></p>
				<?php endif; ?>
			</section>
		</div>

		<?php
		self::card( __( 'Setup checklist', 'vicsor-viks' ), __( 'Everything Viks needs to help your visitors.', 'vicsor-viks' ), 'dashicons-yes-alt' );
		$checks = array(
			array( Settings::has_ai(), __( 'AI connected', 'vicsor-viks' ), __( 'Without it Viks answers by keywords only.', 'vicsor-viks' ), 'ai' ),
			array( '' !== trim( (string) $s['business_info'] ), __( 'Business facts written', 'vicsor-viks' ), __( 'Prices, delivery, guarantees — the AI uses only these facts and your pages.', 'vicsor-viks' ), 'ai' ),
			array( '' !== (string) $s['rules'], __( 'Scenarios tuned for your site', 'vicsor-viks' ), __( 'The built-in ones work everywhere; your own ones point at your real buttons.', 'vicsor-viks' ), 'scenarios' ),
			array( '' !== trim( (string) $s['contact_phone'] . $s['contact_email'] . $s['contact_messenger'] . $s['contact_page'] ), __( 'Contacts added', 'vicsor-viks' ), __( 'When a visitor wants to order or talk to a person, Viks shows these buttons.', 'vicsor-viks' ), 'limits' ),
			array( ! empty( Knowledge::all() ), __( 'The site is read', 'vicsor-viks' ), __( 'Viks reads your pages once and then knows what each page is about.', 'vicsor-viks' ), 'ai' ),
			array( ! $s['admins_only'] && $s['enabled'], __( 'Visible to visitors', 'vicsor-viks' ), __( 'Turn off test mode above when you are happy with him.', 'vicsor-viks' ), 'overview' ),
		);
		/**
		 * Filter the setup checklist on the Overview: [ done (bool), title, help, tab to link ].
		 *
		 * @param array $checks Checks.
		 */
		$checks = (array) apply_filters( 'viks_am_setup_checks', $checks );
		echo '<ul class="viks-ui-checklist">';
		$pages = self::pages();
		foreach ( $checks as $c ) {
			if ( ! is_array( $c ) || count( $c ) < 4 ) {
				continue;
			}
			$c[3] = isset( $pages[ $c[3] ] ) ? $c[3] : 'overview';
			printf(
				'<li class="%1$s"><span class="viks-ui-check" aria-hidden="true">%2$s</span><span><strong>%3$s</strong><br><span class="viks-ui-help">%4$s</span></span>%5$s</li>',
				$c[0] ? 'is-done' : '',
				$c[0] ? '✓' : '',
				esc_html( $c[1] ),
				esc_html( $c[2] ),
				$c[0] || 'overview' === $c[3] ? '' : '<a class="viks-ui-link" href="' . esc_url( self::url( $c[3] ) ) . '">' . esc_html__( 'Set up →', 'vicsor-viks' ) . '</a>'
			);
		}
		echo '</ul></section>';
		MorePlugins::render();
	}

	/**
	 * Model shown on the Overview.
	 *
	 * @return string
	 */
	private static function model_label() {
		if ( ! Settings::has_ai() ) {
			return '—';
		}
		if ( ! Llm::is_wp() ) {
			return Settings::model();
		}
		$last = Llm::wp_last();
		return '' !== $last['model'] ? $last['model'] : Llm::name();
	}

	/**
	 * The WordPress AI Client on the AI tab: its state, a link to Settings → Connectors and the test.
	 *
	 * @param bool $hidden Hidden (not the active provider).
	 */
	private static function ai_wordpress( $hidden ) {
		$ready = Llm::wp_ready();
		$last  = Llm::wp_last();
		?>
		<div class="viks-ui-provider" data-viks-prov="<?php echo esc_attr( Llm::WP ); ?>" <?php echo $hidden ? 'hidden' : ''; ?>>
		<div class="viks-ui-field">
			<p class="viks-ui-alert <?php echo $ready ? 'viks-ui-alert--info' : ''; ?>">
				<?php echo esc_html( $ready ? __( 'An AI provider is connected in WordPress. Viks uses it, no key is needed here.', 'vicsor-viks' ) : __( 'No AI provider that writes text is connected in WordPress yet. Until then Viks works in offline mode.', 'vicsor-viks' ) ); ?>
			</p>
			<?php if ( '' !== $last['model'] ) : ?>
				<p class="viks-ui-help">
					<?php
					/* translators: 1: company, 2: model. */
					echo esc_html( sprintf( __( 'Last answer: %1$s, %2$s.', 'vicsor-viks' ), $last['company'], $last['model'] ) );
					?>
				</p>
			<?php endif; ?>
			<div class="viks-ui-row">
				<a class="viks-ui-btn viks-ui-btn--ghost" href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Open Settings → Connectors', 'vicsor-viks' ); ?></a>
				<button type="button" class="viks-ui-btn viks-ui-btn--ghost viks-ui-test" data-provider="<?php echo esc_attr( Llm::WP ); ?>"><?php esc_html_e( 'Test connection', 'vicsor-viks' ); ?></button>
			</div>
			<p class="viks-ui-test-result" aria-live="polite"></p>
			<p class="viks-ui-help"><?php esc_html_e( 'The provider, its key and the model are managed by WordPress for the whole site. You pay that provider for what is used.', 'vicsor-viks' ); ?></p>
		</div>
		</div>
		<?php
	}

	/**
	 * Key, how-to and model of one AI provider on the AI tab.
	 *
	 * @param string $prov   Llm::OPENAI or Llm::CLAUDE.
	 * @param bool   $hidden Hidden (not the active provider).
	 */
	private static function ai_provider( $prov, $hidden ) {
		$claude = Llm::CLAUDE === $prov;
		$kf     = $claude ? 'claude_key' : 'api_key';
		$has    = '' !== trim( (string) Settings::get( $kf ) );
		$id     = 'viks-' . $kf;
		$link   = static function ( $url, $text ) {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . ' ↗</a>';
		};
		?>
		<div class="viks-ui-provider" data-viks-prov="<?php echo esc_attr( $prov ); ?>" <?php echo $hidden ? 'hidden' : ''; ?>>
		<div class="viks-ui-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $claude ? __( 'Claude API key', 'vicsor-viks' ) : __( 'OpenAI API key', 'vicsor-viks' ) ); ?></label>
			<div class="viks-ui-row">
				<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( $kf ) ); ?>" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has ? esc_attr__( 'Saved — leave empty to keep it', 'vicsor-viks' ) : ( $claude ? 'sk-ant-…' : 'sk-…' ); ?>">
				<button type="button" class="viks-ui-btn viks-ui-btn--ghost viks-ui-show" data-target="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Show', 'vicsor-viks' ); ?></button>
				<button type="button" class="viks-ui-btn viks-ui-btn--ghost viks-ui-test" data-provider="<?php echo esc_attr( $prov ); ?>"><?php esc_html_e( 'Test connection', 'vicsor-viks' ); ?></button>
			</div>
			<p class="viks-ui-test-result" aria-live="polite"></p>
			<?php
			$sib = $has ? array() : Settings::sibling_key( $prov );
			if ( $sib ) :
				?>
				<p class="viks-ui-alert viks-ui-alert--info">
					<?php
					echo esc_html(
						$claude
							/* translators: %s: plugin name. */
							? sprintf( __( '%s on this site already has a Claude key.', 'vicsor-viks' ), $sib[0] )
							/* translators: %s: plugin name. */
							: sprintf( __( '%s on this site already has an OpenAI key.', 'vicsor-viks' ), $sib[0] )
					);
					?>
					<button type="button" class="viks-ui-btn viks-ui-btn--primary" data-viks-reuse="<?php echo esc_attr( $prov ); ?>">
						<?php
						/* translators: %s: plugin name. */
						echo esc_html( sprintf( __( 'Use the key from %s', 'vicsor-viks' ), $sib[0] ) );
						?>
					</button>
				</p>
			<?php endif; ?>
			<p class="viks-ui-help"><?php echo esc_html( $claude ? __( 'Create a key at platform.claude.com → API keys. It stays on your server and is never sent to the browser.', 'vicsor-viks' ) : __( 'Create a key at platform.openai.com → API keys. It stays on your server and is never sent to the browser.', 'vicsor-viks' ) ); ?>
			<?php if ( $has ) : ?>
				<label class="viks-ui-inline"><input type="checkbox" name="<?php echo esc_attr( self::name( $kf . '_clear' ) ); ?>" value="1"> <?php esc_html_e( 'Remove the saved key', 'vicsor-viks' ); ?></label>
			<?php endif; ?>
			</p>
			<details class="viks-ui-howto" <?php echo $has ? '' : 'open'; ?>>
				<summary><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php echo esc_html( $claude ? __( 'How to get a Claude API key (5 minutes)', 'vicsor-viks' ) : __( 'How to get an OpenAI API key (5 minutes)', 'vicsor-viks' ) ); ?></summary>
				<ol>
					<?php
					if ( $claude ) {
						$steps = array(
							/* translators: %s: link to platform.claude.com. */
							sprintf( esc_html__( 'Open %s and sign in, or create an account with your e-mail or Google account.', 'vicsor-viks' ), $link( 'https://platform.claude.com/', 'platform.claude.com' ) ),
							/* translators: %s: link to the billing page. */
							sprintf( esc_html__( 'Add credit on the %s page: the API is paid separately from a Claude subscription. $5 is enough for hundreds of answers.', 'vicsor-viks' ), $link( 'https://platform.claude.com/settings/billing', __( 'Billing', 'vicsor-viks' ) ) ),
							/* translators: %s: link to the API keys page. */
							sprintf( esc_html__( 'Open %s and click "Create key". Name it "Viks".', 'vicsor-viks' ), $link( 'https://platform.claude.com/settings/keys', __( 'API keys', 'vicsor-viks' ) ) ),
							esc_html__( 'Copy the key (it starts with "sk-ant-" and is shown only once), paste it into the field above, click "Save changes", then "Test connection".', 'vicsor-viks' ),
							/* translators: %s: link to the limits page. */
							sprintf( esc_html__( 'Optional: set a monthly spend limit on the %s page, so the costs can never surprise you.', 'vicsor-viks' ), $link( 'https://platform.claude.com/settings/limits', __( 'Limits', 'vicsor-viks' ) ) ),
						);
					} else {
						$steps = array(
							/* translators: %s: link to platform.openai.com. */
							sprintf( esc_html__( 'Open %s and sign in, or create a free account with your e-mail or Google account.', 'vicsor-viks' ), $link( 'https://platform.openai.com/', 'platform.openai.com' ) ),
							/* translators: %s: link to the billing page. */
							sprintf( esc_html__( 'Add credit on the %s page: the API is paid separately from a ChatGPT subscription. $5 is enough for hundreds of answers.', 'vicsor-viks' ), $link( 'https://platform.openai.com/settings/organization/billing/overview', __( 'Billing', 'vicsor-viks' ) ) ),
							/* translators: %s: link to the API keys page. */
							sprintf( esc_html__( 'Open %s and click "Create new secret key". Name it "Viks" and keep the permissions at "All".', 'vicsor-viks' ), $link( 'https://platform.openai.com/api-keys', __( 'API keys', 'vicsor-viks' ) ) ),
							esc_html__( 'Copy the key (it starts with "sk-" and is shown only once), paste it into the field above, click "Save changes", then "Test connection".', 'vicsor-viks' ),
							/* translators: %s: link to the limits page. */
							sprintf( esc_html__( 'Optional: set a monthly budget on the %s page, so the costs can never surprise you.', 'vicsor-viks' ), $link( 'https://platform.openai.com/settings/organization/limits', __( 'Limits', 'vicsor-viks' ) ) ),
						);
					}
					foreach ( $steps as $step ) {
						echo '<li>' . wp_kses( $step, self::allowed_html() ) . '</li>';
					}
					?>
				</ol>
			</details>
		</div>
		<?php self::model_field( $prov ); ?>
		</div>
		<?php
	}

	/**
	 * AI & knowledge.
	 */
	private static function tab_ai() {
		$lang = (string) Settings::get( 'reply_lang' );
		$prov = Llm::provider();
		self::card( __( 'Connection', 'vicsor-viks' ), __( 'With a key Viks answers any question and decides himself what to point at.', 'vicsor-viks' ), 'dashicons-admin-network' );
		?>
		<div class="viks-ui-field">
			<span class="viks-ui-label" id="viks-provider-l"><?php esc_html_e( 'AI provider', 'vicsor-viks' ); ?></span>
			<div class="viks-ui-chips" role="radiogroup" aria-labelledby="viks-provider-l" data-viks-provider>
				<?php foreach ( Llm::wp_available() || Llm::WP === $prov ? array( Llm::WP, Llm::OPENAI, Llm::CLAUDE ) : array( Llm::OPENAI, Llm::CLAUDE ) as $p ) : ?>
					<label class="viks-ui-chip"><input type="radio" name="<?php echo esc_attr( self::name( 'provider' ) ); ?>" value="<?php echo esc_attr( $p ); ?>" <?php checked( $prov, $p ); ?>><span><?php echo esc_html( Llm::name( $p ) ); ?></span></label>
				<?php endforeach; ?>
			</div>
			<?php if ( Llm::wp_available() ) : ?>
				<p class="viks-ui-help"><?php esc_html_e( 'WordPress AI uses the provider connected once for the whole site in Settings → Connectors.', 'vicsor-viks' ); ?></p>
			<?php endif; ?>
			<p class="viks-ui-help"><?php esc_html_e( 'ChatGPT and Claude work the same way: you pay the provider directly with your own key. Each keeps its own key and model, so you can switch back at any time.', 'vicsor-viks' ); ?></p>
		</div>
		<?php
		self::ai_wordpress( Llm::WP !== $prov );
		self::ai_provider( Llm::OPENAI, Llm::OPENAI !== $prov );
		self::ai_provider( Llm::CLAUDE, Llm::CLAUDE !== $prov );
		?>
		<div class="viks-ui-field">
			<label for="viks-reply_lang"><?php esc_html_e( 'Reply language', 'vicsor-viks' ); ?></label>
			<select id="viks-reply_lang" name="<?php echo esc_attr( self::name( 'reply_lang' ) ); ?>">
				<option value="site" <?php selected( 'site', $lang ); ?>><?php esc_html_e( 'Always the language of the page', 'vicsor-viks' ); ?></option>
				<option value="visitor" <?php selected( 'visitor', $lang ); ?>><?php esc_html_e( 'The language the visitor writes in', 'vicsor-viks' ); ?></option>
			</select>
			<p class="viks-ui-help"><?php esc_html_e( 'The page language keeps answers consistent with greetings and hints. With Polylang it is the language of the current page.', 'vicsor-viks' ); ?></p>
		</div>
		</section>

		<?php
		self::card( __( 'Knowledge', 'vicsor-viks' ), __( 'What Viks knows. He uses only these facts and your pages — he never invents prices.', 'vicsor-viks' ), 'dashicons-book' );
		self::field( 'business_info', __( 'About your business', 'vicsor-viks' ), __( 'Services, prices, terms, guarantees, who you help, how to order or book. Write in the default language of the site.', 'vicsor-viks' ), 'textarea', array( 'rows' => 12 ) );
		?>
		<div class="viks-ui-field">
			<span class="viks-ui-label"><?php esc_html_e( 'Pages Viks knows about', 'vicsor-viks' ); ?></span>
			<div class="viks-ui-chips">
			<?php
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
				if ( 'attachment' === $pt->name ) {
					continue;
				}
				printf(
					'<label class="viks-ui-chip"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s><span>%4$s</span></label>',
					esc_attr( self::name( 'post_types' ) ),
					esc_attr( $pt->name ),
					checked( in_array( $pt->name, (array) Settings::get( 'post_types' ), true ), true, false ),
					esc_html( $pt->labels->name )
				);
			}
			?>
			</div>
			<p class="viks-ui-help"><?php esc_html_e( 'Menus are always included. Products and pages go first; blog posts last (15 newest). Up to 80 entries per language.', 'vicsor-viks' ); ?></p>
		</div>
		<?php
		$kb    = Knowledge::all();
		$built = (int) get_option( 'viks_am_kb_built', 0 );
		?>
		<div class="viks-ui-field viks-ui-kb">
			<span class="viks-ui-label"><?php esc_html_e( 'Knowledge base', 'vicsor-viks' ); ?></span>
			<p class="viks-ui-help">
				<?php
				if ( $kb ) {
					/* translators: 1: pages, 2: date. */
					echo esc_html( sprintf( __( 'Viks has read %1$d pages of the site (last full read: %2$s). For each page he keeps a summary, key facts, prices and the other products and services it mentions, so on any block he can talk about everything the block refers to. A page is re-read automatically a minute after you save it.', 'vicsor-viks' ), count( $kb ), $built ? wp_date( 'd.m.Y H:i', $built ) : '—' ) );
				} else {
					esc_html_e( 'Viks has not read the site yet. Read it once: he will open every page, summarize it (with AI: about 1 request per page) and remember prices and mentions of other products and services.', 'vicsor-viks' );
				}
				?>
			</p>
			<div class="viks-ui-row">
				<button type="button" class="viks-ui-btn viks-ui-btn--primary" data-kb-run="full"><?php esc_html_e( 'Rebuild the knowledge base', 'vicsor-viks' ); ?></button>
				<button type="button" class="viks-ui-btn viks-ui-btn--ghost" data-kb-run="update"><?php esc_html_e( 'Read only changed pages', 'vicsor-viks' ); ?></button>
				<span class="viks-ui-test-result" data-kb-status aria-live="polite">
					<?php
					$run = Knowledge::state();
					if ( $run ) {
						/* translators: 1: pages done, 2: all pages, 3: time. */
						echo esc_html( sprintf( __( 'A build is running or was interrupted: %1$d of %2$d pages (started %3$s).', 'vicsor-viks' ), (int) $run['pos'], count( Knowledge::targets() ), $run['started'] ? wp_date( 'd.m.Y H:i', (int) $run['started'] ) : '—' ) );
					}
					?>
				</span>
			</div>
			<p class="viks-ui-help"><?php esc_html_e( 'Rebuild: Viks reads every page again and asks the AI for a fresh summary of each (about 1 AI request per page, a few minutes). Changed pages only: pages whose text did not change are skipped, no AI requests for them. Keep this tab open until it finishes.', 'vicsor-viks' ); ?></p>
			<?php
			self::toggle( 'kb_nightly', __( 'Update the knowledge base every night (03:00)', 'vicsor-viks' ), __( 'Reads only the pages that changed, removes deleted pages and refreshes extra documents. Catches what saving a page does not: theme templates, menus, deleted pages. Only changed pages cost AI requests.', 'vicsor-viks' ) );
			$next = wp_next_scheduled( Knowledge::NIGHTLY );
			if ( $next ) {
				/* translators: %s: date and time. */
				echo '<p class="viks-ui-help">' . esc_html( sprintf( __( 'Next nightly update: %s.', 'vicsor-viks' ), wp_date( 'd.m.Y H:i', $next ) ) ) . '</p>';
			}
			self::kb_history();
			?>
			<?php if ( $kb ) : ?>
				<details class="viks-ui-advanced">
					<summary><?php echo esc_html( sprintf( /* translators: %d: pages. */ __( 'What Viks knows about each page (%d)', 'vicsor-viks' ), count( $kb ) ) ); ?></summary>
					<ul class="viks-ui-known">
						<?php foreach ( $kb as $e ) : ?>
							<li><a href="<?php echo esc_url( $e['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $e['title'] ); ?></a> <span>— <?php echo esc_html( $e['summary'] ); ?><?php echo '' !== $e['prices'] ? ' · 💰 ' . esc_html( $e['prices'] ) : ''; ?><?php echo $e['mentions'] ? ' · 🔗 ' . esc_html( implode( ', ', $e['mentions'] ) ) : ''; ?></span></li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		</div>
		<details class="viks-ui-advanced">
			<summary>
				<?php
				$items = SiteMap::items( Lang::default_slug() );
				/* translators: %d: number of entries. */
				echo esc_html( sprintf( __( 'What Viks knows now (%d entries)', 'vicsor-viks' ), count( $items ) ) );
				?>
			</summary>
			<ul class="viks-ui-known">
				<?php foreach ( $items as $it ) : ?>
					<li><a href="<?php echo esc_url( $it['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $it['title'] ); ?></a><?php echo '' !== $it['about'] ? ' <span>— ' . esc_html( $it['about'] ) . '</span>' : ''; ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
		</section>
		<?php
	}

	/**
	 * Knowledge base build history.
	 */
	private static function kb_history() {
		$log = Knowledge::history( 30 );
		?>
		<details class="viks-ui-advanced" <?php echo $log ? 'open' : ''; ?>>
			<summary><?php echo esc_html( sprintf( /* translators: %d: records. */ __( 'Build history (%d)', 'vicsor-viks' ), count( $log ) ) ); ?></summary>
			<?php if ( ! $log ) : ?>
				<p class="viks-ui-help"><?php esc_html_e( 'No builds recorded yet. The history starts with the next rebuild.', 'vicsor-viks' ); ?></p>
			<?php else : ?>
			<div class="viks-ui-kblog-wrap">
			<table class="viks-heat__table viks-ui-kblog">
				<tr>
					<th><?php esc_html_e( 'When', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'What', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'Pages', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'Read anew', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'Unchanged', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'Took', 'vicsor-viks' ); ?></th>
					<th><?php esc_html_e( 'Result', 'vicsor-viks' ); ?></th>
				</tr>
				<?php
				$kinds   = array(
					'full'   => __( 'Full rebuild', 'vicsor-viks' ),
					'update' => __( 'Changed pages', 'vicsor-viks' ),
					'page'   => __( 'Page re-read after saving', 'vicsor-viks' ),
				);
				$sources = array(
					'button' => __( 'button', 'vicsor-viks' ),
					'cli'    => __( 'WP-CLI', 'vicsor-viks' ),
					'save'    => __( 'automatic', 'vicsor-viks' ),
					'nightly' => __( 'nightly', 'vicsor-viks' ),
				);
				foreach ( $log as $r ) :
					$r      = (array) $r + array( 'kind' => '', 'source' => '', 'user' => '', 'started' => 0, 'finished' => 0, 'total' => 0, 'read' => 0, 'same' => 0, 'ai_fail' => 0, 'errors' => array(), 'count' => 0, 'status' => '', 'title' => '', 'url' => '', 'pos' => 0 );
					$took   = $r['finished'] && $r['started'] ? max( 0, $r['finished'] - $r['started'] ) : 0;
					$what   = isset( $kinds[ $r['kind'] ] ) ? $kinds[ $r['kind'] ] : $r['kind'];
					$by     = array_filter( array( isset( $sources[ $r['source'] ] ) ? $sources[ $r['source'] ] : $r['source'], $r['user'] ) );
					$errors = (array) $r['errors'];
					if ( 'interrupted' === $r['status'] ) {
						/* translators: 1: pages done, 2: all pages. */
						$result = '<span class="viks-ui-pill is-off">' . esc_html( sprintf( __( 'interrupted at %1$d of %2$d', 'vicsor-viks' ), $r['pos'], $r['total'] ) ) . '</span>';
					} elseif ( $errors ) {
						/* translators: %d: errors. */
						$result = '<span class="viks-ui-pill is-warn">' . esc_html( sprintf( _n( '%d error', '%d errors', count( $errors ), 'vicsor-viks' ), count( $errors ) ) ) . '</span>';
					} else {
						/* translators: %d: pages in the knowledge base. */
						$result = '<span class="viks-ui-pill is-ok">' . esc_html( sprintf( __( 'OK · %d in the base', 'vicsor-viks' ), $r['count'] ) ) . '</span>';
					}
					?>
					<tr>
						<td><?php echo esc_html( $r['started'] ? wp_date( 'd.m.Y H:i', (int) $r['started'] ) : '—' ); ?></td>
						<td>
							<?php echo esc_html( $what ); ?>
							<?php if ( '' !== $r['url'] ) : ?>
								<br><a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $r['title'] ? $r['title'] : wp_make_link_relative( $r['url'] ) ); ?></a>
							<?php endif; ?>
							<?php if ( $by ) : ?>
								<br><small><?php echo esc_html( implode( ' · ', $by ) ); ?></small>
							<?php endif; ?>
						</td>
						<td><?php echo (int) $r['total']; ?></td>
						<td><?php echo (int) $r['read']; ?></td>
						<td><?php echo (int) $r['same']; ?></td>
						<td><?php echo esc_html( $took ? ( $took >= 60 ? floor( $took / 60 ) . ' ' . __( 'min', 'vicsor-viks' ) . ' ' . ( $took % 60 ) . ' s' : $took . ' s' ) : '—' ); ?></td>
						<td>
							<?php echo wp_kses( $result, self::allowed_html() ); ?>
							<?php if ( $errors ) : ?>
								<details class="viks-ui-kblog-err"><summary><?php esc_html_e( 'Show', 'vicsor-viks' ); ?></summary><ul><?php foreach ( $errors as $e ) : ?><li><?php echo esc_html( $e ); ?></li><?php endforeach; ?></ul></details>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			</div>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Character + live preview.
	 */
	private static function tab_character() {
		$s     = Settings::all();
		$quick = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $s['quick_replies'] ) ) );
		?>
		<div class="viks-ui-split">
			<div>
				<?php
				self::card( __( 'Personality', 'vicsor-viks' ), Lang::active() ? __( 'Texts in the default language of the site.', 'vicsor-viks' ) : __( 'How Viks introduces himself.', 'vicsor-viks' ), 'dashicons-format-chat' );
				self::field( 'name', __( 'Name', 'vicsor-viks' ), __( 'Shown at the top of the chat. The AI also introduces himself with it.', 'vicsor-viks' ), 'text', array( 'data-preview' => 'name' ) );
				self::field( 'greeting', __( 'Greeting', 'vicsor-viks' ), __( 'The first message of a visit.', 'vicsor-viks' ), 'textarea', array( 'rows' => 3, 'data-preview' => 'greeting' ) );
				self::field( 'quick_replies', __( 'Quick replies under the greeting', 'vicsor-viks' ), __( 'One per line, up to 4. A tap sends the text as the visitor\'s question.', 'vicsor-viks' ), 'textarea', array( 'rows' => 4, 'data-preview' => 'quick' ) );
				?>
				</section>
				<?php self::card( __( 'Look', 'vicsor-viks' ), __( 'Size and where he appears.', 'vicsor-viks' ), 'dashicons-art' ); ?>
					<div class="viks-ui-field">
						<label for="viks-size"><?php esc_html_e( 'Size on desktop', 'vicsor-viks' ); ?> <output class="viks-ui-out" for="viks-size"><?php echo esc_html( (string) $s['size'] ); ?> px</output></label>
						<input type="range" id="viks-size" name="<?php echo esc_attr( self::name( 'size' ) ); ?>" min="64" max="220" step="4" value="<?php echo esc_attr( (string) $s['size'] ); ?>" data-preview="size">
						<p class="viks-ui-help"><?php esc_html_e( 'On phones the fox is two thirds of this and the chat opens as a bottom sheet.', 'vicsor-viks' ); ?></p>
					</div>
					<?php self::toggle( 'show_on_mobile', __( 'Show on phones', 'vicsor-viks' ), __( 'Screens under 640 px.', 'vicsor-viks' ) ); ?>
				</section>
			</div>
			<aside class="viks-ui-preview" aria-label="<?php esc_attr_e( 'Preview', 'vicsor-viks' ); ?>">
				<div class="viks-ui-preview__label"><?php esc_html_e( 'Live preview', 'vicsor-viks' ); ?></div>
				<div class="viks-ui-preview__stage">
					<div class="viks-ui-pbubble">
						<div class="viks-ui-pbubble__head"><span class="viks-ui-pbubble__dot"></span><span data-out="name"><?php echo esc_html( (string) $s['name'] ); ?></span></div>
						<div class="viks-ui-pbubble__msg" data-out="greeting"><?php echo esc_html( (string) $s['greeting'] ); ?></div>
						<div class="viks-ui-pbubble__chips" data-out="quick">
							<?php foreach ( array_slice( $quick, 0, 4 ) as $q ) : ?>
								<span><?php echo esc_html( $q ); ?></span>
							<?php endforeach; ?>
						</div>
					</div>
					<?php
					/**
					 * Filter the character in the admin preview: [ image URL, true = a single image (not a sheet of frames) ].
					 *
					 * @param array $look Look.
					 */
					$look = (array) apply_filters( 'viks_am_preview_character', array( VIKS_AM_URL . 'assets/viks-idle.png?ver=' . VIKS_AM_VERSION, false ) );
					?>
					<span class="viks-ui-pfox" style="--s:<?php echo esc_attr( (string) $s['size'] ); ?>px;background-image:url('<?php echo esc_url( (string) $look[0] ); ?>')" data-static="<?php echo empty( $look[1] ) ? '0' : '1'; ?>"></span>
				</div>
			</aside>
		</div>
		<?php
	}

	/**
	 * Scenarios: behaviour + visual rules editor.
	 */
	private static function tab_scenarios() {
		$rules = (string) Settings::get( 'rules' );
		if ( '' === $rules ) {
			$rules = wp_json_encode( Rules::defaults(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		}
		self::card( __( 'Behaviour', 'vicsor-viks' ), __( 'Viks never shows more hints than the limit and never interrupts a visitor who is typing. An unanswered hint pauses the next one for 90 s.', 'vicsor-viks' ), 'dashicons-admin-generic' );
		self::toggle( 'proactive', __( 'Proactive hints', 'vicsor-viks' ), __( 'Greets the visitor and follows the scenarios below.', 'vicsor-viks' ) );
		echo '<div class="viks-ui-cols">';
		self::field( 'welcome_delay', __( 'Greeting after, seconds', 'vicsor-viks' ), __( 'Once per visit, on the first page.', 'vicsor-viks' ), 'number', array( 'min' => 0, 'max' => 120 ) );
		self::field( 'max_hints', __( 'Hints per visit', 'vicsor-viks' ), __( 'After this many Viks only answers when asked.', 'vicsor-viks' ), 'number', array( 'min' => 0, 'max' => 20 ) );
		echo '</div></section>';

		self::card( __( 'Scenarios', 'vicsor-viks' ), __( 'When Viks walks up on his own, what he says and what he points at. Checked from top to bottom; each runs once per visit.', 'vicsor-viks' ), 'dashicons-randomize' );
		?>
		<textarea name="<?php echo esc_attr( self::name( 'rules' ) ); ?>" class="viks-ui-rules-data" hidden><?php echo esc_textarea( $rules ); ?></textarea>
		<div class="viks-ui-rules" data-rules></div>
		<div class="viks-ui-row">
			<button type="button" class="viks-ui-btn viks-ui-btn--ghost" data-rule-add>+ <?php esc_html_e( 'Add scenario', 'vicsor-viks' ); ?></button>
		</div>
		<details class="viks-ui-advanced">
			<summary><?php esc_html_e( 'Advanced: edit as JSON', 'vicsor-viks' ); ?></summary>
			<textarea class="viks-ui-code" rows="14" spellcheck="false" data-rules-json></textarea>
			<div class="viks-ui-row"><button type="button" class="viks-ui-btn viks-ui-btn--ghost" data-rules-apply><?php esc_html_e( 'Apply JSON', 'vicsor-viks' ); ?></button> <span class="viks-ui-error" data-rules-json-error></span></div>
		</details>
		</section>
		<?php
	}

	/**
	 * Limits & privacy.
	 */
	private static function tab_limits() {
		self::card( __( 'Contacts', 'vicsor-viks' ), __( 'Buttons Viks shows when a visitor wants to order, book or talk to a person, and when the message limit is reached.', 'vicsor-viks' ), 'dashicons-phone' );
		echo '<div class="viks-ui-cols">';
		self::field( 'contact_phone', __( 'Phone', 'vicsor-viks' ), __( 'Button "📞 call". Empty = no button.', 'vicsor-viks' ), 'text', array( 'placeholder' => '+1 555…' ) );
		self::field( 'contact_email', __( 'E-mail', 'vicsor-viks' ), '', 'text', array( 'placeholder' => 'hello@example.com' ) );
		self::field( 'contact_messenger', __( 'Messenger link', 'vicsor-viks' ), __( 'https://wa.me/…, https://t.me/… or viber://…', 'vicsor-viks' ), 'url' );
		self::field( 'contact_page', __( 'Contact page', 'vicsor-viks' ), '', 'url', array( 'placeholder' => home_url( '/contacts/' ) ) );
		echo '</div></section>';

		self::card( __( 'Messages per visitor', 'vicsor-viks' ), __( 'A visitor is one browser. After the limit Viks stops asking the AI and hands the visitor over to you with the contact buttons.', 'vicsor-viks' ), 'dashicons-groups' );
		echo '<div class="viks-ui-cols">';
		self::field( 'session_limit', __( 'AI messages per visitor', 'vicsor-viks' ), __( '0 = no limit. You can give a visitor a fresh limit any time on the Conversations screen.', 'vicsor-viks' ), 'number', array( 'min' => 0, 'max' => 1000 ) );
		self::field( 'limit_reset_days', __( 'The limit renews every, days', 'vicsor-viks' ), __( 'Counted from the first message after the previous renewal. 0 = only by hand.', 'vicsor-viks' ), 'number', array( 'min' => 0, 'max' => 365 ) );
		echo '</div>';
		self::field( 'limit_message', __( 'Message when the limit is reached', 'vicsor-viks' ), __( 'Shown above the contact buttons.', 'vicsor-viks' ), 'textarea', array( 'rows' => 2 ) );
		echo '</section>';

		self::card( __( 'Conversation history', 'vicsor-viks' ), __( 'Keep chats on the server to read them on the Conversations screen: every message with its page and scroll position. Nothing is deleted automatically.', 'vicsor-viks' ), 'dashicons-backup' );
		self::toggle( 'log_chats', __( 'Save conversations', 'vicsor-viks' ), __( 'Off = only the message counter of each visitor is stored.', 'vicsor-viks' ) );
		echo '</section>';

		self::card( __( 'Limits', 'vicsor-viks' ), __( 'Protect your AI bill and the site from spam.', 'vicsor-viks' ), 'dashicons-shield' );
		echo '<div class="viks-ui-cols">';
		self::field( 'visitor_hourly', __( 'Messages per visitor per hour', 'vicsor-viks' ), __( 'Counted by an anonymous hash kept for one hour.', 'vicsor-viks' ), 'number', array( 'min' => 1, 'max' => 500 ) );
		self::field( 'daily_limit', __( 'AI answers per day (whole site)', 'vicsor-viks' ), __( 'Above it Viks answers in offline mode until midnight (UTC).', 'vicsor-viks' ), 'number', array( 'min' => 1 ) );
		echo '</div>';
		self::field( 'exclude_paths', __( 'Hide Viks on these paths', 'vicsor-viks' ), __( 'One per line. Any URL that starts with it (also after a language prefix) has no fox.', 'vicsor-viks' ), 'textarea', array( 'rows' => 4 ) );
		echo '</section>';

		$switched = switch_to_locale( get_locale() );
		if ( Settings::get( 'log_chats' ) ) {
			/* translators: %s: AI company, e.g. "OpenAI (USA)". */
			$text = sprintf( __( 'Our site has an AI assistant (Viks). When you write to it, your message, the text of the page you are on and the list of pages you visited are sent to %s to prepare an answer. Do not share personal data in the chat. We store the conversation (messages, the page and the scroll position at which they were written, the browser type) on our server to improve our answers; to have it deleted, write to us. After your first message, your browser keeps a random identifier of the chat. To limit spam, our server keeps an anonymous hash of your IP address and browser for one hour.', 'vicsor-viks' ), Llm::company_with_country() );
		} else {
			/* translators: %s: AI company, e.g. "OpenAI (USA)". */
			$text = sprintf( __( 'Our site has an AI assistant (Viks). When you write to it, your message, the text of the page you are on and the list of pages you visited during this visit are sent to %s to prepare an answer. Do not share personal data in the chat. The chat history is stored only in your browser until the tab is closed. To limit spam, our server keeps an anonymous hash of your IP address and browser for one hour.', 'vicsor-viks' ), Llm::company_with_country() );
		}
		/**
		 * Filter the suggested privacy policy paragraph (add-ons append what they collect).
		 *
		 * @param string $text Text in the site language.
		 */
		$text = (string) apply_filters( 'viks_am_privacy_text', $text );
		if ( $switched ) {
			restore_previous_locale();
		}
		self::card( __( 'Privacy policy', 'vicsor-viks' ), __( 'Add this paragraph to your privacy policy before showing Viks to visitors.', 'vicsor-viks' ), 'dashicons-privacy' );
		?>
		<textarea class="viks-ui-policy" rows="6" readonly data-copy-src><?php echo esc_textarea( $text ); ?></textarea>
		<div class="viks-ui-row"><button type="button" class="viks-ui-btn viks-ui-btn--ghost" data-copy><?php esc_html_e( 'Copy text', 'vicsor-viks' ); ?></button>
		<?php if ( (int) get_option( 'wp_page_for_privacy_policy' ) ) : ?>
			<a class="viks-ui-link" href="<?php echo esc_url( (string) get_edit_post_link( (int) get_option( 'wp_page_for_privacy_policy' ) ) ); ?>"><?php esc_html_e( 'Edit the privacy policy page →', 'vicsor-viks' ); ?></a>
		<?php endif; ?>
		</div>
		</section>
		<?php
	}
}
