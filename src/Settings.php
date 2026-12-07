<?php
/**
 * Stored settings (one option) with defaults and sanitizing.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Settings access.
 */
final class Settings {

	const OPTION = 'viks_am_settings';

	/**
	 * Cached merged settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Defaults that work for most sites.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'          => 1,
			'admins_only'      => 0,
			'name'             => __( 'Viks', 'vicsor-viks' ),
			'greeting'         => __( 'Hi! I am Viks. I can show you around and help you find the right thing. Ask me anything!', 'vicsor-viks' ),
			'quick_replies'    => __( "What is here?\nHelp me choose\nJust looking", 'vicsor-viks' ),
			'size'             => 144,
			'show_on_mobile'   => 1,
			'provider'         => '', // '' = chosen automatically, see Llm::provider().
			'api_key'          => '',
			'model'            => 'gpt-6.2-sol',
			'claude_key'       => '',
			'claude_model'     => 'claude-opus-5-5',
			'reply_lang'       => 'site',
			'business_info'    => '',
			'post_types'       => array( 'page' ),
			'kb_nightly'       => 1,
			'proactive'        => 1,
			'welcome_delay'    => 4,
			'max_hints'        => 4,
			'visitor_hourly'   => 30,
			'daily_limit'      => 500,
			'exclude_paths'    => "/cart\n/checkout", // The admin area never shows Viks (Plugin::should_show() checks is_admin()).
			'rules'            => '',
			'session_limit'    => 30,
			'limit_message'    => __( 'I have answered a lot of questions already 🦊 For the rest it is better to talk to a manager — here is how to reach us:', 'vicsor-viks' ),
			'contact_phone'    => '',
			'contact_email'    => '',
			'contact_page'     => '',
			'contact_messenger' => '',
			'log_chats'        => 1,
			'limit_reset_days' => 7,
		);
	}

	/**
	 * Merged settings.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Whether the active AI connection is ready: the WordPress AI Client has a provider, or the key of ChatGPT or
	 * Claude is saved.
	 *
	 * @return bool
	 */
	public static function has_ai() {
		return Llm::is_wp() ? Llm::wp_ready() : '' !== Llm::key();
	}

	/**
	 * Model of the active AI provider ('' with the WordPress AI Client).
	 *
	 * @return string
	 */
	public static function model() {
		if ( Llm::is_wp() ) {
			return ''; // WordPress chooses the model.
		}
		return (string) self::get( Llm::is_claude() ? 'claude_model' : 'model' );
	}

	/**
	 * Whether a key looks like a key of this provider (Claude keys start with "sk-ant-", OpenAI keys with "sk-").
	 *
	 * @param string $key      Key.
	 * @param string $provider Llm::OPENAI or Llm::CLAUDE.
	 * @return bool
	 */
	public static function key_ok( $key, $provider ) {
		$claude = 0 === strpos( (string) $key, 'sk-ant-' );
		return Llm::CLAUDE === $provider ? $claude : ( ! $claude && 0 === strpos( (string) $key, 'sk-' ) );
	}

	/**
	 * A key of a provider already saved by another Vicsor plugin on this site (so the owner does not paste it
	 * twice).
	 *
	 * @param string|null $provider Llm::OPENAI or Llm::CLAUDE; default the active one.
	 * @return array [ plugin name, key ] or empty.
	 */
	public static function sibling_key( $provider = null ) {
		$sources  = array(
			'rankprobe_settings' => 'Rankprobe',
			'siteprobe_settings' => 'Siteprobe',
		);
		$provider = null === $provider ? Llm::provider() : $provider;
		$field    = Llm::CLAUDE === $provider ? 'claude_key' : 'api_key';
		foreach ( $sources as $opt => $name ) {
			$o = get_option( $opt );
			if ( is_array( $o ) && ! empty( $o[ $field ] ) && self::key_ok( trim( (string) $o[ $field ] ), $provider ) ) {
				return array( $name, trim( (string) $o[ $field ] ) );
			}
		}
		return array();
	}

	/**
	 * Save some settings directly (not through the form).
	 *
	 * @param array $values Key => value.
	 */
	public static function update( array $values ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		update_option( self::OPTION, array_merge( $stored, array_intersect_key( $values, self::defaults() ) ) );
		self::$cache = null;
	}

	/**
	 * Forget the cached settings (after the option was changed outside this class).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Which settings each admin screen owns. A screen saves only its own keys, the rest stay as they are.
	 */
	const TABS = array(
		'overview'  => array( 'enabled', 'admins_only' ),
		'ai'        => array( 'provider', 'api_key', 'claude_key', 'model', 'claude_model', 'reply_lang', 'business_info', 'post_types', 'kb_nightly' ),
		'character' => array( 'name', 'greeting', 'quick_replies', 'size', 'show_on_mobile' ),
		'scenarios' => array( 'proactive', 'welcome_delay', 'max_hints', 'rules' ),
		'limits'    => array( 'session_limit', 'limit_message', 'contact_phone', 'contact_email', 'contact_page', 'contact_messenger', 'visitor_hourly', 'daily_limit', 'exclude_paths', 'log_chats', 'limit_reset_days' ),
	);

	/**
	 * Sanitize the posted form (options.php has already unslashed it).
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		if ( null === $in ) {
			// options.php saved a form of another option in the same group (an add-on tab): keep ours.
			return get_option( self::OPTION, array() );
		}
		$in  = is_array( $in ) ? $in : array();
		$old = self::all();
		$d   = self::defaults();
		$out = $old;

		$tab  = isset( $in['_tab'] ) && isset( self::TABS[ $in['_tab'] ] ) ? $in['_tab'] : '';
		$keys = '' !== $tab ? self::TABS[ $tab ] : array_keys( array_intersect_key( $in, $d ) );

		foreach ( $keys as $k ) {
			$v = isset( $in[ $k ] ) ? $in[ $k ] : null;
			switch ( $k ) {
				case 'enabled':
				case 'log_chats':
				case 'admins_only':
				case 'show_on_mobile':
				case 'proactive':
				case 'kb_nightly':
					$out[ $k ] = empty( $v ) ? 0 : 1;
					break;
				case 'provider':
					$p         = sanitize_key( (string) $v );
					$out[ $k ] = in_array( $p, array( Llm::OPENAI, Llm::CLAUDE, Llm::WP ), true ) ? $p : Llm::OPENAI;
					if ( $out[ $k ] !== $old[ $k ] ) {
						delete_transient( Models::AVAILABLE ); // The list of models belongs to the other provider.
					}
					break;
				case 'model':
				case 'claude_model':
					// The dropdown sends "__custom" when the admin types an ID that is not in the list.
					if ( '__custom' === $v ) {
						$v = isset( $in[ $k . '_custom' ] ) ? $in[ $k . '_custom' ] : '';
					}
					$v         = preg_replace( '/[^A-Za-z0-9._:@\/\-]/', '', sanitize_text_field( (string) $v ) );
					$out[ $k ] = '' === $v ? $d[ $k ] : $v;
					break;
				case 'name':
					$v         = sanitize_text_field( (string) $v );
					$out[ $k ] = '' === $v ? $d[ $k ] : $v;
					break;
				case 'limit_message':
				case 'greeting':
				case 'quick_replies':
				case 'business_info':
				case 'exclude_paths':
					$out[ $k ] = sanitize_textarea_field( (string) $v );
					break;
				case 'reply_lang':
					$out[ $k ] = 'visitor' === $v ? 'visitor' : 'site';
					break;
				case 'contact_page':
				case 'contact_messenger':
					$out[ $k ] = esc_url_raw( (string) $v );
					break;
				case 'contact_phone':
					$out[ $k ] = preg_replace( '/[^0-9+()\s-]/', '', (string) $v );
					break;
				case 'contact_email':
					$out[ $k ] = sanitize_email( (string) $v );
					break;
				case 'session_limit':
					$out[ $k ] = null === $v ? $d[ $k ] : min( 1000, absint( $v ) );
					break;
				case 'limit_reset_days':
					$out[ $k ] = null === $v ? $d[ $k ] : min( 365, absint( $v ) );
					break;
				case 'api_key':
				case 'claude_key':
					// A blank field keeps the stored key (the field is never echoed back).
					$prov = 'claude_key' === $k ? Llm::CLAUDE : Llm::OPENAI;
					$key  = trim( sanitize_text_field( (string) $v ) );
					if ( '' !== $key ) {
						if ( ! self::key_ok( $key, $prov ) ) {
							add_settings_error(
								self::OPTION,
								$k,
								Llm::CLAUDE === $prov
									? __( 'This does not look like a Claude key: it should start with "sk-ant-". The old key was kept.', 'vicsor-viks' )
									: __( 'This does not look like an OpenAI key: it should start with "sk-" (a key starting with "sk-ant-" is a Claude key). The old key was kept.', 'vicsor-viks' )
							);
						} else {
							$out[ $k ] = $key;
							delete_transient( Models::AVAILABLE );
						}
					}
					if ( ! empty( $in[ $k . '_clear' ] ) ) {
						$out[ $k ] = '';
						delete_transient( Models::AVAILABLE );
					}
					break;
				case 'size':
					$out[ $k ] = null === $v ? $d[ $k ] : max( 64, min( 220, absint( $v ) ) );
					break;
				case 'welcome_delay':
					$out[ $k ] = null === $v ? $d[ $k ] : min( 120, absint( $v ) );
					break;
				case 'max_hints':
					$out[ $k ] = null === $v ? $d[ $k ] : min( 20, absint( $v ) );
					break;
				case 'visitor_hourly':
					$out[ $k ] = null === $v ? $d[ $k ] : max( 1, min( 500, absint( $v ) ) );
					break;
				case 'daily_limit':
					$out[ $k ] = null === $v ? $d[ $k ] : max( 1, min( 100000, absint( $v ) ) );
					break;
				case 'post_types':
					$types     = is_array( $v ) ? array_map( 'sanitize_key', $v ) : array();
					$out[ $k ] = array_values( array_intersect( $types, get_post_types( array( 'public' => true ) ) ) );
					break;
				case 'rules':
					$rules = trim( (string) $v );
					if ( '' === $rules ) {
						$out[ $k ] = '';
						break;
					}
					$decoded = json_decode( $rules, true );
					if ( is_array( $decoded ) ) {
						$out[ $k ] = wp_json_encode( Rules::sanitize( $decoded ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
					} else {
						add_settings_error( self::OPTION, 'rules', __( 'The scenarios are not valid JSON, so the previous ones were kept. Check commas and quotes.', 'vicsor-viks' ) );
					}
					break;
			}
		}

		self::$cache = null;
		SiteMap::flush();
		return $out;
	}
}
