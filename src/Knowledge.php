<?php
/**
 * Site knowledge base: Viks reads every page of the site map (rendered HTML, so ACF/page-builder content counts),
 * and keeps a compact entry per page — summary, key facts, prices and the other products / services it mentions.
 * The AI gets these entries instead of 120-character excerpts, and a block that mentions another page gets that
 * page's entry in full, so Viks can talk about it and link to it.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Knowledge base.
 */
final class Knowledge {

	const OPTION = 'viks_am_kb';
	const CRON   = 'viks_am_kb_one';
	const NIGHTLY    = 'viks_am_kb_nightly';
	const NIGHT_STEP = 'viks_am_kb_night_step';
	const LOG    = 'viks_am_kb_log';
	const STATE  = 'viks_am_kb_state';
	const LOCK   = 'viks_am_kb_lock';

	/**
	 * A lock older than this many seconds belongs to a run that died (one step reads at most a few pages, each
	 * with one AI request of up to 60 s) and may be taken over.
	 */
	const LOCK_TTL = 300;

	/**
	 * What the last index() call did: new | updated | same | ai_failed.
	 *
	 * @var string
	 */
	private static $last = '';

	/**
	 * Why the AI summary of the last page failed ('' when it did not).
	 *
	 * @var string
	 */
	private static $ai_error = '';

	/**
	 * Whether the last step() found the knowledge base locked by another run and did nothing.
	 *
	 * @var bool
	 */
	private static $busy = false;

	/**
	 * Take the knowledge-base lock, so that two runs (the admin's rebuild, the nightly run, the re-read of a
	 * saved page, WP-CLI) never write the base at the same time. Atomic: the INSERT IGNORE on the unique
	 * option_name succeeds for exactly one process; a stale lock (older than LOCK_TTL) is taken over with a
	 * compare-and-swap UPDATE, which also succeeds for one process only.
	 *
	 * @return string Lock token, or '' when another run holds the lock.
	 */
	private static function lock() {
		global $wpdb;
		$token = time() . '|' . wp_generate_password( 12, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock row; the options API cannot insert-if-absent atomically.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, self::LOCK, $token ) );
		if ( 1 !== (int) $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must read the row itself, not a cached copy.
			$current = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) );
			if ( '' === $current || (int) strtok( $current, '|' ) > time() - self::LOCK_TTL ) {
				return '';
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap of the stale lock row.
			$swapped = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $token, self::LOCK, $current ) );
			if ( 1 !== (int) $swapped ) {
				return '';
			}
		}
		// Another run may have just written the base or the build state: read them fresh.
		foreach ( array( self::LOCK, self::OPTION, self::STATE, self::LOG, 'notoptions', 'alloptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		return $token;
	}

	/**
	 * Release the lock, but only our own (a run that took over a stale lock keeps it).
	 *
	 * @param string $token Token from lock().
	 */
	private static function unlock( $token ) {
		global $wpdb;
		if ( '' === $token ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row of lock().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, $token ) );
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Keep the nightly "changed pages" run scheduled only while it is on and an AI key is set.
	 *
	 * @return void
	 */
	public static function schedule_nightly() {
		$on = Settings::get( 'kb_nightly' ) && Settings::has_ai();
		if ( $on && ! wp_next_scheduled( self::NIGHTLY ) ) {
			$at = ( new \DateTimeImmutable( 'today 03:00', wp_timezone() ) )->getTimestamp();
			wp_schedule_event( $at > time() ? $at : $at + DAY_IN_SECONDS, 'daily', self::NIGHTLY ); // the next 03:00
		} elseif ( ! $on && wp_next_scheduled( self::NIGHTLY ) ) {
			wp_clear_scheduled_hook( self::NIGHTLY );
		}
	}

	/**
	 * Hooks: re-read a page after it is saved.
	 */
	public static function hooks() {
		add_action( self::CRON, array( __CLASS__, 'index_post' ) );
		// Nightly "changed pages" run at 03:00 site time: new and changed pages are read again, deleted
		// ones leave the base, extra documents are refreshed. Only changed pages cost AI requests.
		add_action( self::NIGHTLY, array( __CLASS__, 'nightly_start' ) );
		add_action( self::NIGHT_STEP, array( __CLASS__, 'nightly_step' ) );
		// Settings are read on init: their defaults are translated, and translations load from init on.
		add_action( 'init', array( __CLASS__, 'schedule_nightly' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'viks-ai-manager kb', array( __CLASS__, 'cli' ) );
		}
		add_action(
			'save_post',
			static function ( $post_id, $post ) {
				if ( wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status || ! in_array( $post->post_type, (array) Settings::get( 'post_types' ), true ) || ! self::in_default_language( $post_id ) ) {
					return;
				}
				wp_clear_scheduled_hook( self::CRON, array( (int) $post_id ) );
				wp_schedule_single_event( time() + 60, self::CRON, array( (int) $post_id ) );
			},
			20,
			2
		);
	}

	/**
	 * All entries: url => [title, url, type, post_id, summary, facts[], prices, mentions[], hash, updated].
	 *
	 * @return array
	 */
	public static function all() {
		$kb = get_option( self::OPTION, array() );
		return is_array( $kb ) ? $kb : array();
	}

	/**
	 * The base holds the default language only (translations are reached through Polylang links).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function in_default_language( $post_id ) {
		if ( ! Lang::active() ) {
			return true;
		}
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			/**
			 * Filter the language of a post for other multilingual plugins ('' = unknown).
			 *
			 * @param string $lang    Slug.
			 * @param int    $post_id Post.
			 */
			$lang = (string) apply_filters( 'viks_am_post_language', '', $post_id );
			return '' === $lang || Lang::default_slug() === $lang;
		}
		$lang = pll_get_post_language( $post_id );
		return ! $lang || Lang::default_slug() === $lang;
	}

	/**
	 * Pages to read (the default-language site map).
	 *
	 * @return array [ ['title','url','type'], ... ]
	 */
	public static function targets() {
		$items = SiteMap::items( Lang::active() ? Lang::default_slug() : '', true );
		/**
		 * Extra documents for the knowledge base that are not pages of the site map (plugin readmes, guides).
		 * Each: [ 'title' => …, 'url' => a page URL (may have a #fragment, must be unique), 'text' => plain text ].
		 *
		 * @param array $docs Documents.
		 */
		foreach ( (array) apply_filters( 'viks_am_kb_sources', array() ) as $d ) {
			if ( is_array( $d ) && ! empty( $d['url'] ) && ! empty( $d['text'] ) ) {
				$items[] = array(
					'title' => isset( $d['title'] ) ? (string) $d['title'] : (string) $d['url'],
					'url'   => (string) $d['url'],
					'type'  => 'doc',
					'text'  => (string) $d['text'],
				);
			}
		}
		return $items;
	}

	/**
	 * Plain text of a rendered page: main content without header, footer, navigation, scripts and our widget.
	 *
	 * @param string $url URL.
	 * @return string|\WP_Error
	 */
	public static function fetch_text( $url ) {
		// Only pages of this site are read, and redirects are followed only inside it.
		$url = add_query_arg( 'viksam_kb', '1', $url );
		for ( $hop = 0; ; $hop++ ) {
			if ( $hop > 3 || ! SiteMap::is_own_url( $url ) ) {
				return new \WP_Error( 'viks_kb_url', __( 'This address is not a page of this site.', 'vicsor-viks' ) );
			}
			$res = wp_safe_remote_get(
				$url,
				array(
					'timeout'     => 25,
					'redirection' => 0,
					'user-agent'  => 'Vicsor Viks knowledge reader',
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$to = wp_remote_retrieve_header( $res, 'location' );
			$to = is_array( $to ) ? (string) end( $to ) : (string) $to;
			if ( '' === $to || ! in_array( (int) wp_remote_retrieve_response_code( $res ), array( 301, 302, 303, 307, 308 ), true ) ) {
				break;
			}
			$url = \WP_Http::make_absolute_url( $to, $url );
		}
		$html = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || '' === $html ) {
			return new \WP_Error( 'viks_kb_http', 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return SiteMap::excerpt( wp_strip_all_tags( $html ), 12000 );
		}
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		$xp = new \DOMXPath( $dom );
		/**
		 * Filter the parts of a page the knowledge reader drops (XPath), e.g. a cookie banner.
		 *
		 * @param array $skip XPath queries.
		 */
		$skip = (array) apply_filters( 'viks_am_kb_skip', array( '//script', '//style', '//noscript', '//svg', '//template', '//header[not(ancestor::main)]', '//footer[not(ancestor::main)]', '//nav[not(ancestor::main)]', '//*[@id="wpadminbar"]', '//*[@id="viks-ai-manager"]', '//*[contains(@class,"cookie")]', '//*[contains(@id,"cookie")]', '//form//input', '//select', '//textarea' ) );
		foreach ( $skip as $q ) {
			foreach ( iterator_to_array( $xp->query( $q ) ) as $n ) {
				$n->parentNode->removeChild( $n ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		}
		$main = $xp->query( '//main' )->item( 0 );
		$root = $main ? $main : $dom->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $root ) {
			return '';
		}
		// Keep block boundaries readable: headings and paragraphs on their own lines.
		$text = '';
		$walk = static function ( $node ) use ( &$walk, &$text ) {
			foreach ( $node->childNodes as $c ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( XML_TEXT_NODE === $c->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$text .= $c->nodeValue; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				} elseif ( XML_ELEMENT_NODE === $c->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$block = preg_match( '/^(h[1-6]|p|li|div|section|article|tr|br|dt|dd|blockquote)$/i', $c->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					if ( preg_match( '/^h[1-6]$/i', $c->nodeName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						$text .= "\n## ";
					}
					$walk( $c );
					if ( $block ) {
						$text .= "\n";
					}
				}
			}
		};
		$walk( $root );
		$text = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $text );
		$text = preg_replace( "/\n\s*\n+/", "\n", $text );
		return trim( mb_substr( (string) $text, 0, 12000 ) );
	}

	/**
	 * Read one page and store its entry (AI summary when a key is set, otherwise an extract).
	 *
	 * @param array $t   Target [title, url, type].
	 * @param bool  $force Re-summarize even if the text did not change.
	 * @return array|\WP_Error Entry.
	 */
	public static function index( array $t, $force = false ) {
		$text = isset( $t['text'] ) ? trim( mb_substr( (string) $t['text'], 0, 20000 ) ) : self::fetch_text( $t['url'] );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$kb             = self::all();
		$hash           = md5( $text );
		self::$ai_error = '';
		if ( ! $force && isset( $kb[ $t['url'] ] ) && $kb[ $t['url'] ]['hash'] === $hash ) {
			self::$last = 'same';
			self::indexed( $t, $text, $hash, false );
			return $kb[ $t['url'] ];
		}
		self::$last = isset( $kb[ $t['url'] ] ) ? 'updated' : 'new';
		$entry = array(
			'title'    => $t['title'],
			'url'      => $t['url'],
			'type'     => $t['type'],
			'post_id'  => url_to_postid( $t['url'] ),
			'summary'  => SiteMap::excerpt( preg_replace( '/^## /m', '', $text ), 400 ),
			'facts'    => array(),
			'prices'   => '',
			'mentions' => array(),
			'topics'   => array(),
			'case'     => '',
			'hash'     => $hash,
			'updated'  => time(),
		);
		if ( Settings::has_ai() && '' !== $text ) {
			$ai = Brain::summarize_page( $t['title'], wp_make_link_relative( $t['url'] ), $text );
			if ( ! is_wp_error( $ai ) ) {
				$entry['summary']  = SiteMap::excerpt( (string) $ai['summary'], 600 );
				$entry['facts']    = array_slice( array_map( 'sanitize_text_field', (array) $ai['facts'] ), 0, 8 );
				$entry['prices']   = sanitize_text_field( (string) $ai['prices'] );
				$entry['mentions'] = array_slice( array_map( 'sanitize_text_field', (array) $ai['mentions'] ), 0, 15 );
				$entry['topics']   = array_slice( array_map( 'sanitize_text_field', isset( $ai['topics'] ) ? (array) $ai['topics'] : array() ), 0, 10 );
				$entry['case']     = isset( $ai['case'] ) ? SiteMap::excerpt( sanitize_text_field( (string) $ai['case'] ), 300 ) : '';
				if ( ! self::indexed( $t, $text, $hash, true ) ) {
					$entry['hash'] = ''; // an add-on failed on this page: read it again next time
				}
			} else {
				self::$last     = 'ai_failed';
				self::$ai_error = $ai->get_error_message();
				$entry['hash']  = ''; // try this page again on the next "changed pages" read
			}
		}
		// Mentions of other pages of the site found literally in the text (titles' first words).
		foreach ( self::targets() as $o ) {
			$name = self::short_name( $o['title'] );
			if ( $o['url'] !== $t['url'] && mb_strlen( $name ) > 3 && false !== mb_stripos( $text, $name ) && ! in_array( $name, $entry['mentions'], true ) ) {
				$entry['mentions'][] = $name;
			}
		}
		$kb[ $t['url'] ] = $entry;
		update_option( self::OPTION, $kb, false );
		return $entry;
	}

	/**
	 * Tell add-ons a page was read (e.g. to split it into searchable passages).
	 *
	 * @param array  $t       Target.
	 * @param string $text    Plain text.
	 * @param string $hash    Text hash.
	 * @param bool   $changed The text changed since the last read.
	 * @return bool False when an add-on reported an error.
	 */
	private static function indexed( array $t, $text, $hash, $changed ) {
		if ( '' === $text ) {
			return true;
		}
		$before = self::$ai_error;
		/**
		 * Fires after the knowledge reader read a page (also an unchanged one). Report a failure with
		 * Knowledge::report_error() so the page is read again next time.
		 *
		 * @param string $url     Page URL.
		 * @param string $title   Title.
		 * @param string $text    Plain text of the page.
		 * @param string $hash    md5 of the text.
		 * @param bool   $changed Whether the text changed.
		 */
		do_action( 'viks_am_kb_indexed', $t['url'], $t['title'], $text, $hash, $changed );
		return self::$ai_error === $before;
	}

	/**
	 * An add-on failed to process the page that is being read.
	 *
	 * @param string $message Message.
	 */
	public static function report_error( $message ) {
		self::$last     = 'ai_failed';
		self::$ai_error = (string) $message;
	}

	/**
	 * Re-read one post after it was saved (cron).
	 *
	 * @param int $post_id Post.
	 */
	public static function index_post( $post_id ) {
		$url = get_permalink( $post_id );
		if ( ! $url || ! self::in_default_language( $post_id ) ) {
			return;
		}
		$token = self::lock();
		if ( '' === $token ) {
			// A rebuild is writing the base right now: read this page a minute later.
			wp_schedule_single_event( time() + 60, self::CRON, array( (int) $post_id ) );
			return;
		}
		try {
			self::index_post_locked( $post_id, $url );
		} finally {
			self::unlock( $token );
		}
	}

	/**
	 * index_post() under the lock.
	 *
	 * @param int    $post_id Post.
	 * @param string $url     Its permalink.
	 */
	private static function index_post_locked( $post_id, $url ) {
		$t0 = time();
		$r  = self::index(
			array(
				'title' => get_the_title( $post_id ),
				'url'   => $url,
				'type'  => get_post_type( $post_id ),
			)
		);
		$errors = array();
		if ( is_wp_error( $r ) ) {
			$errors[] = $r->get_error_message();
		} elseif ( 'ai_failed' === self::$last ) {
			$errors[] = 'AI: ' . self::$ai_error;
		}
		self::log(
			array(
				'kind'     => 'page',
				'source'   => 'save',
				'started'  => $t0,
				'finished' => time(),
				'title'    => get_the_title( $post_id ),
				'url'      => $url,
				'total'    => 1,
				'read'     => ( ! is_wp_error( $r ) && 'same' !== self::$last ) ? 1 : 0,
				'same'     => ( ! is_wp_error( $r ) && 'same' === self::$last ) ? 1 : 0,
				'ai_fail'  => 'ai_failed' === self::$last ? 1 : 0,
				'errors'   => $errors,
				'count'    => count( self::all() ),
				'status'   => $errors ? 'errors' : 'ok',
			)
		);
	}

	/**
	 * Process the next pages of a full rebuild.
	 *
	 * @param int $n How many pages now.
	 * @return array [done, total, errors]
	 */
	public static function step( $n = 3 ) {
		self::$busy = false;
		$token      = self::lock();
		if ( '' === $token ) {
			// Another run is writing the base: report its progress and do nothing now.
			self::$busy = true;
			$state      = self::state();
			$total      = count( self::targets() );
			return $state ? array( min( (int) $state['pos'], $total ), $total, (array) $state['errors'] ) : array( $total, $total, array() );
		}
		try {
			return self::step_locked( $n );
		} finally {
			self::unlock( $token );
		}
	}

	/**
	 * step() under the lock.
	 *
	 * @param int $n How many pages now.
	 * @return array [done, total, errors]
	 */
	private static function step_locked( $n ) {
		$targets = self::targets();
		$state   = self::state();
		if ( ! $state ) {
			// Nothing running: a finished build. Report the result instead of starting over.
			$last = self::history( 1 );
			$last = $last ? $last[0] : array();
			return array( count( $targets ), count( $targets ), isset( $last['errors'] ) ? (array) $last['errors'] : array() );
		}
		$pos    = (int) $state['pos'];
		$errors = (array) $state['errors'];
		for ( $i = 0; $i < $n && $pos < count( $targets ); $i++, $pos++ ) {
			$r = self::index( $targets[ $pos ], ! empty( $state['force'] ) );
			if ( is_wp_error( $r ) ) {
				$errors[] = wp_make_link_relative( $targets[ $pos ]['url'] ) . ': ' . $r->get_error_message();
				continue;
			}
			if ( 'same' === self::$last ) {
				++$state['same'];
			} else {
				++$state['read'];
			}
			if ( 'ai_failed' === self::$last ) {
				++$state['ai_fail'];
				$errors[] = wp_make_link_relative( $targets[ $pos ]['url'] ) . ': AI: ' . self::$ai_error;
			}
		}
		$state['pos']    = $pos;
		$state['errors'] = array_slice( $errors, -20 );
		if ( $pos >= count( $targets ) ) {
			// Forget pages that left the site map.
			$urls = wp_list_pluck( $targets, 'url' );
			$kb   = array_intersect_key( self::all(), array_flip( $urls ) );
			// Names found on almost every page (menu items like "Contacts") are noise, not real mentions.
			$freq = array();
			foreach ( $kb as $e ) {
				foreach ( array_unique( $e['mentions'] ) as $m ) {
					$freq[ $m ] = ( isset( $freq[ $m ] ) ? $freq[ $m ] : 0 ) + 1;
				}
			}
			$cut = max( 3, (int) ceil( count( $kb ) * 0.4 ) );
			foreach ( $kb as &$e ) {
				$e['mentions'] = array_values(
					array_filter(
						$e['mentions'],
						static function ( $m ) use ( $freq, $cut ) {
							return $freq[ $m ] < $cut;
						}
					)
				);
			}
			unset( $e );
			$removed = count( self::all() ) - count( $kb );
			/**
			 * Fires when a full read of the site finished.
			 *
			 * @param array $urls URLs of every page in the knowledge base now.
			 */
			do_action( 'viks_am_kb_built', $urls );
			update_option( self::OPTION, $kb, false );
			update_option( 'viks_am_kb_built', time(), false );
			delete_option( self::STATE );
			self::log(
				array(
					'kind'     => ! empty( $state['force'] ) ? 'full' : 'update',
					'source'   => $state['source'],
					'user'     => $state['user'],
					'started'  => $state['started'],
					'finished' => time(),
					'total'    => count( $targets ),
					'read'     => $state['read'],
					'same'     => $state['same'],
					'ai_fail'  => $state['ai_fail'],
					'removed'  => max( 0, $removed ),
					'errors'   => $state['errors'],
					'count'    => count( $kb ),
					'status'   => $state['errors'] ? 'errors' : 'ok',
				)
			);
		} else {
			update_option( self::STATE, $state, false );
		}
		return array( $pos, count( $targets ), $errors );
	}

	/**
	 * Rebuild the knowledge base: wp viks-ai-manager kb [--force]
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Ask the AI again for every page, also the unchanged ones.
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public static function cli( $args, $assoc ) {
		if ( ! self::start( ! empty( $assoc['force'] ), 'cli' ) ) {
			\WP_CLI::error( 'Another knowledge-base run is in progress. Try again in a few minutes.' );
		}
		do {
			list( $done, $total ) = self::step( 3 );
			\WP_CLI::log( sprintf( '%d / %d', $done, $total ) . ( self::$busy ? ' (waiting for another run)' : '' ) );
			if ( self::$busy ) {
				sleep( 5 );
			}
		} while ( self::state() );
		$last = self::history( 1 );
		$last = $last ? $last[0] : array();
		foreach ( isset( $last['errors'] ) ? (array) $last['errors'] : array() as $e ) {
			\WP_CLI::warning( $e );
		}
		\WP_CLI::success( sprintf( '%d pages in the knowledge base (read anew %d, unchanged %d) in %d s.', count( self::all() ), isset( $last['read'] ) ? $last['read'] : 0, isset( $last['same'] ) ? $last['same'] : 0, isset( $last['finished'], $last['started'] ) ? $last['finished'] - $last['started'] : 0 ) );
	}

	/**
	 * The build in progress, or an empty array.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE, array() );
		if ( ! is_array( $s ) || ! isset( $s['pos'] ) ) {
			return array();
		}
		return $s + array(
			'force'   => false,
			'errors'  => array(),
			'started' => 0,
			'source'  => 'button',
			'user'    => '',
			'read'    => 0,
			'same'    => 0,
			'ai_fail' => 0,
		);
	}

	/**
	 * Add a record to the build history (newest first, last 60 kept).
	 *
	 * @param array $rec Record.
	 */
	private static function log( array $rec ) {
		$log = self::history();
		array_unshift( $log, $rec );
		update_option( self::LOG, array_slice( $log, 0, 60 ), false );
	}

	/**
	 * Build history, newest first.
	 *
	 * @param int $limit Max records (0 = all).
	 * @return array
	 */
	public static function history( $limit = 0 ) {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		return $limit ? array_slice( $log, 0, $limit ) : $log;
	}

	/**
	 * Nightly cron: start a "changed pages" run unless a build is already running.
	 */
	public static function nightly_start() {
		if ( Llm::is_wp() ) {
			Llm::wp_probe();
		}
		if ( ! Settings::has_ai() ) {
			return;
		}
		// Only when no build is running: someone may be rebuilding by hand right now.
		if ( self::start( false, 'nightly', true ) ) {
			self::nightly_step();
		}
	}

	/**
	 * Nightly run: as many pages as fit in ~40 s of one cron request, then the next request continues.
	 */
	public static function nightly_step() {
		$state = self::state();
		if ( ! $state || 'nightly' !== $state['source'] ) {
			return;
		}
		$t0 = time();
		while ( self::state() && time() - $t0 < 40 ) {
			self::step( 3 );
			if ( self::$busy ) {
				break; // another run holds the lock; the next cron request continues
			}
		}
		if ( self::state() ) {
			wp_schedule_single_event( time() + 10, self::NIGHT_STEP );
		}
	}

	/**
	 * Start a full rebuild.
	 *
	 * @param bool   $force     Re-summarize unchanged pages too.
	 * @param string $source    button | cli | nightly.
	 * @param bool   $when_idle Start only if no build is in progress.
	 * @return bool Whether a build was started.
	 */
	public static function start( $force = false, $source = 'button', $when_idle = false ) {
		$token = self::lock();
		if ( '' === $token ) {
			return false; // another run is writing the base right now
		}
		try {
			if ( $when_idle && self::state() ) {
				return false;
			}
			self::start_locked( $force, $source );
			return true;
		} finally {
			self::unlock( $token );
		}
	}

	/**
	 * start() under the lock.
	 *
	 * @param bool   $force  Re-summarize unchanged pages too.
	 * @param string $source button | cli | nightly.
	 */
	private static function start_locked( $force, $source ) {
		// A build that never reached its end (closed tab, timeout) goes to the history as interrupted.
		$old = self::state();
		if ( $old ) {
			self::log(
				array(
					'kind'     => ! empty( $old['force'] ) ? 'full' : 'update',
					'source'   => $old['source'],
					'user'     => $old['user'],
					'started'  => $old['started'],
					'finished' => 0,
					'total'    => count( self::targets() ),
					'read'     => $old['read'],
					'same'     => $old['same'],
					'ai_fail'  => $old['ai_fail'],
					'errors'   => $old['errors'],
					'count'    => count( self::all() ),
					'pos'      => (int) $old['pos'],
					'status'   => 'interrupted',
				)
			);
		}
		SiteMap::flush(); // Read the site as it is now, not a cached page list.
		$user = wp_get_current_user();
		update_option(
			self::STATE,
			array(
				'pos'     => 0,
				'force'   => (bool) $force,
				'errors'  => array(),
				'started' => time(),
				'source'  => $source,
				'user'    => $user && $user->exists() ? $user->display_name : '',
				'read'    => 0,
				'same'    => 0,
				'ai_fail' => 0,
			),
			false
		);
	}

	/**
	 * Topic words too generic to link pages (they occur everywhere on a web studio site).
	 *
	 * @return array
	 */
	private static function common_words() {
		/**
		 * Filter the topic words that are too common on this site to link pages to each other.
		 *
		 * @param array $words Lower-case words.
		 */
		return (array) apply_filters( 'viks_am_kb_common_words', array( 'wordpress', 'website', 'online', 'business', 'service', 'services', 'company', 'contact', 'contacts', 'support', 'customers', 'clients' ) );
	}

	/**
	 * "Replyline — чат на сайті…" → "Replyline".
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function short_name( $title ) {
		$t = trim( preg_split( '/\s[—–\-:|]\s/u', (string) $title )[0] );
		return mb_strlen( $t ) > 60 ? mb_substr( $t, 0, 60 ) : $t;
	}

	/**
	 * URL of an entry in a language (Polylang translation when it exists).
	 *
	 * @param array  $e    Entry.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function url_in( array $e, $lang ) {
		if ( $lang && ! empty( $e['post_id'] ) ) {
			/**
			 * Filter the ID of a post's translation (0 = none). Polylang is built in.
			 *
			 * @param int    $tr      Translated post ID.
			 * @param int    $post_id Post.
			 * @param string $lang    Language slug.
			 */
			$tr = (int) apply_filters( 'viks_am_translated_post', function_exists( 'pll_get_post' ) ? (int) pll_get_post( (int) $e['post_id'], $lang ) : 0, (int) $e['post_id'], $lang );
			if ( $tr ) {
				return (string) get_permalink( $tr );
			}
		}
		return (string) $e['url'];
	}

	/**
	 * One entry as prompt text.
	 *
	 * @param array  $e    Entry.
	 * @param string $lang Language.
	 * @param bool   $full Include facts and mentions.
	 * @return string
	 */
	private static function line( array $e, $lang, $full ) {
		$s = '- ' . $e['title'] . ' — ' . wp_make_link_relative( self::url_in( $e, $lang ) ) . ' — ' . $e['summary'];
		if ( '' !== $e['prices'] ) {
			$s .= ' Prices: ' . $e['prices'] . '.';
		}
		if ( ! empty( $e['case'] ) ) {
			$s .= ' Case: ' . $e['case'] . '.';
		}
		if ( $full && $e['facts'] ) {
			$s .= ' Facts: ' . implode( '; ', $e['facts'] ) . '.';
		}
		if ( $full && ! empty( $e['topics'] ) ) {
			$s .= ' Topics: ' . implode( ', ', $e['topics'] ) . '.';
		}
		if ( $full && $e['mentions'] ) {
			$s .= ' Mentions: ' . implode( ', ', $e['mentions'] ) . '.';
		}
		return $s;
	}

	/**
	 * The whole knowledge base for the prompt (short form), or '' if not built yet.
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function as_text( $lang ) {
		$kb = self::all();
		if ( ! $kb ) {
			return '';
		}
		$lines = array();
		foreach ( $kb as $e ) {
			$lines[] = self::line( $e, $lang, false );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Entries relevant to a text (a block or a question): pages whose name or mentions occur in it, plus the
	 * current page. Full form with facts.
	 *
	 * @param string $text Text.
	 * @param string $path Current page path.
	 * @param string $lang Language.
	 * @return string
	 */
	public static function related( $text, $path, $lang ) {
		$kb   = self::all();
		$out  = array();
		$path = untrailingslashit( Lang::strip_prefix( (string) $path ) );
		foreach ( $kb as $e ) {
			$own  = untrailingslashit( (string) wp_parse_url( $e['url'], PHP_URL_PATH ) ) === $path;
			$name = self::short_name( $e['title'] );
			$hit  = mb_strlen( $name ) > 3 && false !== mb_stripos( (string) $text, $name );
			// Topics: the page is the answer for "Pinterest feed" → a block that says "Pinterest" relates to it.
			foreach ( isset( $e['topics'] ) ? (array) $e['topics'] : array() as $topic ) {
				foreach ( preg_split( '/[\s,\/]+/u', (string) $topic ) as $word ) {
					if ( ! $hit && mb_strlen( $word ) >= 6 && ! in_array( mb_strtolower( $word ), self::common_words(), true ) && false !== mb_stripos( (string) $text, $word ) ) {
						$hit = true;
					}
				}
			}
			if ( $own || $hit ) {
				$out[ $own ? 'a' . $e['url'] : 'b' . $e['url'] ] = self::line( $e, $lang, true );
			}
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		ksort( $out );
		return implode( "\n", $out );
	}
}
