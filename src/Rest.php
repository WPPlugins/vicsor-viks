<?php
/**
 * REST route POST viks-ai-manager/v1/chat — the visitor's question (or a proactive nudge) with the page context.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
final class Rest {

	const NS = 'viks-ai-manager/v1';

	/**
	 * Register routes.
	 */
	public static function register() {
		register_rest_route(
			self::NS,
			'/chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'chat' ),
				'permission_callback' => '__return_true', // Public by design: anonymous visitors chat. Guarded by origin check + rate limits.
			)
		);
	}

	/**
	 * Handle a chat request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function chat( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'enabled' ) ) {
			return new \WP_Error( 'viks_off', 'Disabled.', array( 'status' => 403 ) );
		}
		// Test mode: only logged-in administrators (the front sends the REST nonce + cookies in this mode).
		if ( Settings::get( 'admins_only' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'viks_admins_only', 'Forbidden.', array( 'status' => 403 ) );
		}
		$origin = $request->get_header( 'origin' );
		if ( $origin && wp_parse_url( $origin, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return new \WP_Error( 'viks_origin', 'Forbidden.', array( 'status' => 403 ) );
		}

		$req = self::read_request( (array) $request->get_json_params() );
		if ( 'chat' === $req['mode'] && '' === $req['message'] ) {
			return new \WP_Error( 'viks_empty', 'Empty message.', array( 'status' => 400 ) );
		}
		/**
		 * Filter whether proactive AI tips (mode "nudge") are served. The free plugin sends none.
		 *
		 * @param bool  $allowed Allowed.
		 * @param array $req     Visitor request.
		 */
		if ( 'nudge' === $req['mode'] && ! apply_filters( 'viks_am_allow_nudge', false, $req ) ) {
			return rest_ensure_response( self::empty_reply( 'off' ) );
		}

		if ( ! self::visitor_allowed() ) {
			$res          = self::empty_reply( 'limit' );
			$res['reply'] = 'nudge' === $req['mode'] ? '' : __( 'You are asking faster than I can run! Give me a few minutes, please.', 'vicsor-viks' );
			return rest_ensure_response( $res );
		}

		if ( 'nudge' === $req['mode'] ) {
			// A tip the fox shows by itself is not a conversation: it never starts one on the server and never
			// sends the visitor's page history to the AI (only the page being read). It is kept only in a
			// conversation the visitor has already started by writing.
			$req['journey'] = array();
			$session        = '' !== $req['sid'] ? Store::find_by_sid( $req['sid'] ) : null;
			if ( $session && ! Store::has_visitor_message( (int) $session->id ) ) {
				$session = null;
			}
		} else {
			$session = Store::session( $req );
		}
		$limit   = (int) Settings::get( 'session_limit' );
		$left    = null;
		if ( 'chat' === $req['mode'] ) {
			Store::log( $session, 'user', $req['message'], 'chat', $req['page'] );
			// Per-session limit: after N visitor messages Viks hands over to a human.
			if ( $session && $limit > 0 ) {
				if ( (int) $session->used >= $limit ) {
					$reply = Lang::text( 'limit_message', $req['lang'] );
					Store::log( $session, 'assistant', $reply, 'limit', $req['page'] );
					return rest_ensure_response(
						array(
							'reply'    => $reply,
							'actions'  => array(),
							'quick'    => array(),
							'contacts'   => self::contacts(),
							'left'       => 0,
							'renew_days' => self::renew_days( $session ),
							'source'     => 'session_limit',
						)
					);
				}
				Store::use_one( $session );
				$left = $limit - (int) $session->used - 1;
			}
		}

		$switched = '' !== $req['lang'] && $req['locale'] !== determine_locale() ? Lang::use_locale( $req['locale'] ) : false;
		$source   = 'offline';
		$out      = null;
		$use_ai   = Settings::has_ai() && self::daily_allowed();
		// Streaming (the visitor sees the reply while it is written): only for questions, never for tips.
		$params = (array) $request->get_json_params();
		$emit   = null;
		if ( $use_ai && 'chat' === $req['mode'] && ! empty( $params['stream'] ) ) {
			/**
			 * Start a streamed answer (the Pro add-on): return a callable that receives each new piece of the
			 * reply text, or null to answer in one piece. The final answer goes to `viks_am_stream_end`.
			 *
			 * @param callable|null $emit Emitter.
			 * @param array         $req  Visitor request.
			 */
			$emit = apply_filters( 'viks_am_stream_start', null, $req );
			$emit = is_callable( $emit ) ? $emit : null;
		}
		if ( $use_ai ) {
			$ai = Brain::ask( $req, $emit );
			if ( is_wp_error( $ai ) ) {
				/**
				 * Fires when the AI request fails (the visitor gets the offline answer).
				 *
				 * @param \WP_Error $ai Error.
				 */
				do_action( 'viks_am_ai_failed', $ai );
				update_option( 'viks_am_last_error', array( time(), $ai->get_error_message() ), false );
			} else {
				$out    = $ai;
				$source = 'ai';
				self::count_daily();
			}
		}
		if ( null === $out ) {
			$out = Offline::answer( $req );
		}
		$res = self::finish( $req, $out, $source, $session, $left );
		if ( $switched ) {
			Lang::restore_locale();
		}
		if ( $emit ) {
			/**
			 * Finish a streamed answer: send the final result (the request ends right after).
			 *
			 * @param array $res Final answer.
			 */
			do_action( 'viks_am_stream_end', $res );
			exit;
		}
		return rest_ensure_response( $res );
	}

	/**
	 * A reply with nothing to say.
	 *
	 * @param string $source Why.
	 * @return array
	 */
	private static function empty_reply( $source ) {
		return array(
			'reply'   => '',
			'actions' => array(),
			'quick'   => array(),
			'source'  => $source,
		);
	}

	/**
	 * The final answer: log it, keep only safe actions, add the contact buttons when needed.
	 *
	 * @param array       $req     Request.
	 * @param array       $out     Brain / Offline output.
	 * @param string      $source  ai|offline.
	 * @param object|null $session Session row.
	 * @param int|null    $left    Messages left.
	 * @return array
	 */
	private static function finish( array $req, array $out, $source, $session, $left ) {
		$reply = sanitize_textarea_field( (string) $out['reply'] );
		Store::log( $session, 'assistant', $reply, 'nudge' === $req['mode'] ? 'hint' : $source, $req['page'] );
		$contact = 0 === $left || ( 'chat' === $req['mode'] && ! empty( $out['contact'] ) );
		$res     = array(
			'reply'      => $reply,
			'actions'    => self::clean_actions( $out['actions'], $req['refs'] ),
			'quick'      => array_slice( array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $out['quick'] ) ) ) ), 0, 3 ),
			'contacts'   => $contact ? self::contacts() : array(),
			'left'       => $left,
			'renew_days' => 0 === $left ? self::renew_days( $session ) : 0,
			'source'     => $source,
		);
		/**
		 * Filter the answer sent to the browser (add-ons add their fields, e.g. a button or a visit card).
		 *
		 * @param array       $res     Answer.
		 * @param array       $req     Visitor request.
		 * @param array       $out     Brain output (with 'raw' = the decoded AI reply) or the offline answer.
		 * @param string      $source  ai|offline.
		 * @param object|null $session Conversation row (null without a visitor ID).
		 */
		$res = (array) apply_filters( 'viks_am_response', $res, $req, $out, $source, $session );
		/**
		 * Fires after an answer is ready (logged, before it is sent).
		 *
		 * @param array       $res     Answer.
		 * @param array       $req     Visitor request.
		 * @param object|null $session Conversation row.
		 */
		do_action( 'viks_am_finished', $res, $req, $session );
		return $res;
	}

	/**
	 * Days until the visitor's limit renews by itself (0 = never / unknown).
	 *
	 * @param object|null $session Row.
	 * @return int
	 */
	private static function renew_days( $session ) {
		$days = (int) Settings::get( 'limit_reset_days' );
		if ( ! $session || $days <= 0 ) {
			return 0;
		}
		$at = strtotime( $session->period_start . ' UTC' ) + $days * DAY_IN_SECONDS;
		return max( 1, (int) ceil( ( $at - time() ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Contact links shown when the session limit is reached: [ ['type'=>..,'label'=>..,'url'=>..], ... ].
	 *
	 * @return array
	 */
	public static function contacts() {
		$out   = array();
		$phone = trim( (string) Settings::get( 'contact_phone' ) );
		if ( '' !== $phone ) {
			$out[] = array(
				'type'  => 'phone',
				'label' => '📞 ' . $phone,
				'url'   => 'tel:' . preg_replace( '/[^0-9+]/', '', $phone ),
			);
		}
		$email = (string) Settings::get( 'contact_email' );
		if ( is_email( $email ) ) {
			$out[] = array(
				'type'  => 'email',
				'label' => '✉ ' . $email,
				'url'   => 'mailto:' . $email,
			);
		}
		$msgr = (string) Settings::get( 'contact_messenger' );
		if ( '' !== $msgr ) {
			$host  = (string) wp_parse_url( $msgr, PHP_URL_HOST );
			$out[] = array(
				'type'  => 'messenger',
				'label' => '💬 ' . ( false !== strpos( $host, 'wa.me' ) || false !== strpos( $host, 'whatsapp' ) ? 'WhatsApp' : ( false !== strpos( $host, 't.me' ) ? 'Telegram' : ( false !== strpos( $msgr, 'viber' ) ? 'Viber' : $host ) ) ),
				'url'   => esc_url_raw( $msgr ),
			);
		}
		$page = (string) Settings::get( 'contact_page' );
		if ( '' !== $page ) {
			$out[] = array(
				'type'  => 'page',
				'label' => '→ ' . __( 'Contact page', 'vicsor-viks' ),
				'url'   => esc_url_raw( $page ),
			);
		}
		/**
		 * Filter the contact links shown when the session limit is reached.
		 *
		 * @param array $out Links.
		 */
		return (array) apply_filters( 'viks_am_contacts', $out );
	}

	/**
	 * Sanitize and bound the visitor payload.
	 *
	 * @param array $p Raw JSON.
	 * @return array
	 */
	public static function read_request( array $p ) {
		$str = static function ( $v, $len ) {
			return SiteMap::excerpt( is_scalar( $v ) ? (string) $v : '', $len );
		};

		$page = isset( $p['page'] ) && is_array( $p['page'] ) ? $p['page'] : array();
		$path = isset( $page['path'] ) ? (string) wp_parse_url( (string) $page['path'], PHP_URL_PATH ) : '/';

		$history = array();
		foreach ( array_slice( isset( $p['history'] ) && is_array( $p['history'] ) ? $p['history'] : array(), -8 ) as $h ) {
			if ( is_array( $h ) && isset( $h['role'], $h['text'] ) && in_array( $h['role'], array( 'user', 'assistant' ), true ) ) {
				$t = $str( $h['text'], 600 );
				if ( '' !== $t ) {
					$history[] = array(
						'role' => $h['role'],
						'text' => $t,
					);
				}
			}
		}

		$refs = array();
		foreach ( array_slice( isset( $p['refs'] ) && is_array( $p['refs'] ) ? $p['refs'] : array(), 0, 45 ) as $r ) {
			if ( ! is_array( $r ) || empty( $r['id'] ) || ! preg_match( '/^r\d{1,4}$/', (string) $r['id'] ) ) {
				continue;
			}
			$href   = isset( $r['href'] ) ? (string) $r['href'] : '';
			$refs[] = array(
				'id'      => (string) $r['id'],
				'kind'    => isset( $r['kind'] ) && in_array( $r['kind'], array( 'button', 'link', 'heading', 'field' ), true ) ? $r['kind'] : 'link',
				'label'   => $str( isset( $r['label'] ) ? $r['label'] : '', 80 ),
				'href'    => self::same_site_path( $href ),
				'visible' => ! empty( $r['visible'] ),
			);
		}

		$journey = array();
		foreach ( array_slice( isset( $p['journey'] ) && is_array( $p['journey'] ) ? $p['journey'] : array(), -10 ) as $j ) {
			if ( is_array( $j ) ) {
				$journey[] = array(
					'title' => $str( isset( $j['title'] ) ? $j['title'] : '', 100 ),
					'path'  => (string) wp_parse_url( isset( $j['path'] ) ? (string) $j['path'] : '/', PHP_URL_PATH ),
				);
			}
		}

		$lang = Lang::active() ? Lang::sanitize( isset( $p['lang'] ) ? $p['lang'] : '' ) : '';
		$sid  = isset( $p['sid'] ) && is_string( $p['sid'] ) && preg_match( '/^[a-f0-9]{32}$/', $p['sid'] ) ? $p['sid'] : '';
		$num  = static function ( $k, $max ) use ( $page ) {
			return isset( $page[ $k ] ) && is_numeric( $page[ $k ] ) ? max( 0, min( $max, (int) $page[ $k ] ) ) : 0;
		};
		$full = $path ? $path : '/';
		if ( isset( $page['path'] ) ) {
			$q = (string) wp_parse_url( (string) $page['path'], PHP_URL_QUERY );
			if ( '' !== $q ) {
				$full .= '?' . $q;
			}
		}
		$req  = array(
			'lang'    => $lang,
			'locale'  => '' !== $lang ? Lang::locale( $lang ) : get_locale(),
			'mode'    => isset( $p['mode'] ) && 'nudge' === $p['mode'] ? 'nudge' : 'chat',
			'message' => $str( isset( $p['message'] ) ? $p['message'] : '', 500 ),
			'history' => $history,
			'sid'     => $sid,
			'block_refs' => array_values(
				array_intersect(
					array_slice( isset( $p['blockRefs'] ) && is_array( $p['blockRefs'] ) ? array_map( 'strval', $p['blockRefs'] ) : array(), 0, 30 ),
					wp_list_pluck( $refs, 'id' )
				)
			),
			'dwell'   => isset( $p['dwell'] ) ? min( 600, absint( $p['dwell'] ) ) : 0,
			'page'    => array(
				'url'         => home_url( $full ),
				'scroll_y'    => $num( 'scrollY', 1000000 ),
				'scroll_pct'  => $num( 'scrollPct', 100 ),
				'doc_h'       => $num( 'docH', 1000000 ),
				'view_h'      => $num( 'viewH', 100000 ),
				'path'        => $path ? $path : '/',
				'title'       => $str( isset( $page['title'] ) ? $page['title'] : '', 160 ),
				'description' => $str( isset( $page['description'] ) ? $page['description'] : '', 300 ),
				'reading'     => $str( isset( $page['reading'] ) ? $page['reading'] : '', 600 ),
				'text'        => $str( isset( $page['text'] ) ? $page['text'] : '', 2000 ),
			),
			'refs'    => $refs,
			'journey' => $journey,
		);
		/**
		 * Filter the sanitized visitor request (add-ons read and clean their own fields from the payload).
		 *
		 * @param array $req Request.
		 * @param array $p   Raw JSON payload.
		 */
		return (array) apply_filters( 'viks_am_request', $req, $p );
	}

	/**
	 * Keep only actions that target real elements / same-site URLs.
	 *
	 * @param array $actions Raw actions.
	 * @param array $refs    Known refs.
	 * @return array
	 */
	private static function clean_actions( $actions, array $refs ) {
		$ids = wp_list_pluck( $refs, 'id' );
		$out = array();
		foreach ( (array) $actions as $a ) {
			if ( ! is_array( $a ) || empty( $a['type'] ) ) {
				continue;
			}
			if ( in_array( $a['type'], array( 'point', 'scroll' ), true ) && ! empty( $a['ref'] ) && in_array( $a['ref'], $ids, true ) ) {
				$out[] = array(
					'type' => $a['type'],
					'ref'  => $a['ref'],
				);
			} elseif ( 'link' === $a['type'] && ! empty( $a['url'] ) ) {
				$path = self::same_site_path( (string) $a['url'] );
				if ( '' !== $path ) {
					$out[] = array(
						'type'  => 'link',
						'url'   => home_url( $path ),
						'label' => sanitize_text_field( isset( $a['label'] ) && '' !== $a['label'] ? (string) $a['label'] : $path ),
					);
				}
			}
		}
		return array_slice( $out, 0, 4 );
	}

	/**
	 * Path (+query) of a same-site URL, or '' for other hosts.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	public static function same_site_path( $url ) {
		$url = trim( $url );
		if ( '' === $url || 0 === strpos( $url, '#' ) ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) {
			return '';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( $scheme && ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $path || '/' !== $path[0] ) {
			return '';
		}
		return $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Per-visitor hourly limit. The key is a salted hash of IP + user agent, kept for one hour only.
	 *
	 * @return bool
	 */
	private static function visitor_allowed() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$key = 'viksam_rl_' . substr( hash_hmac( 'sha256', $ip . '|' . $ua, wp_salt( 'nonce' ) ), 0, 24 );
		$now = time();
		$st  = get_transient( $key );
		if ( ! is_array( $st ) || $now - (int) $st[1] >= HOUR_IN_SECONDS ) {
			$st = array( 0, $now );
		}
		if ( $st[0] >= (int) Settings::get( 'visitor_hourly' ) ) {
			return false;
		}
		++$st[0];
		set_transient( $key, $st, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Site-wide daily AI cap (protects the owner's AI bill).
	 *
	 * @return bool
	 */
	private static function daily_allowed() {
		$u = get_option( 'viks_am_usage', array() );
		return ! is_array( $u ) || ! isset( $u['day'] ) || gmdate( 'Y-m-d' ) !== $u['day'] || (int) $u['count'] < (int) Settings::get( 'daily_limit' );
	}

	/**
	 * Count one AI answer.
	 */
	private static function count_daily() {
		$u   = get_option( 'viks_am_usage', array() );
		$day = gmdate( 'Y-m-d' );
		if ( ! is_array( $u ) || ! isset( $u['day'] ) || $day !== $u['day'] ) {
			$u = array(
				'day'   => $day,
				'count' => 0,
			);
		}
		++$u['count'];
		update_option( 'viks_am_usage', $u, false );
	}
}
