<?php
/**
 * A compact map of the site (menus + chosen post types) that the AI and the offline brain use.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Site map builder.
 */
final class SiteMap {

	const TRANSIENT = 'viks_am_sitemap';
	const MAX_ITEMS = 80;

	/**
	 * Register cache invalidation.
	 */
	public static function hooks() {
		$flush = static function () {
			self::flush();
		};
		add_action( 'save_post', $flush );
		add_action( 'deleted_post', $flush );
		add_action( 'wp_update_nav_menu', $flush );
	}

	/**
	 * Drop every cached map (all languages).
	 */
	public static function flush() {
		update_option( 'viks_am_sitemap_ver', (int) get_option( 'viks_am_sitemap_ver', 0 ) + 1, false );
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Cache key for a language.
	 *
	 * @param string $lang Slug.
	 * @return string
	 */
	private static function key( $lang, $all = false ) {
		return self::TRANSIENT . '_' . (int) get_option( 'viks_am_sitemap_ver', 0 ) . ( '' !== $lang ? '_' . $lang : '' ) . ( $all ? '_all' : '' );
	}

	/**
	 * Items: [ ['title'=>..,'url'=>..,'about'=>..,'type'=>..], ... ] in a language (Polylang) or the only one.
	 *
	 * @param string $lang Polylang slug or ''.
	 * @return array
	 */
	public static function items( $lang = '', $all = false ) {
		$lang   = Lang::active() ? ( '' === $lang ? Lang::default_slug() : $lang ) : '';
		// The prompt's site map is capped; the knowledge base reads every page, product and case
		// (only the blog keeps its newest 15 posts), so a new page is never left out.
		$max    = $all ? 400 : self::MAX_ITEMS;
		$cached = get_transient( self::key( $lang, $all ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$items = array();
		$seen  = array();
		$add   = static function ( $title, $url, $about, $type ) use ( &$items, &$seen, $max ) {
			$title = trim( wp_strip_all_tags( html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) ) );
			$key   = untrailingslashit( strtok( (string) $url, '#?' ) );
			if ( '' === $title || '' === $key || isset( $seen[ $key ] ) || count( $items ) >= $max ) {
				return;
			}
			$seen[ $key ] = true;
			$items[]      = array(
				'title' => $title,
				'url'   => esc_url_raw( $url ),
				'about' => self::excerpt( $about, 120 ),
				'type'  => $type,
			);
		};

		foreach ( Lang::menu_ids( $lang ) as $menu_id ) {
			$menu_items = $menu_id ? wp_get_nav_menu_items( $menu_id ) : false;
			foreach ( (array) $menu_items as $mi ) {
				if ( is_object( $mi ) && ! empty( $mi->url ) && self::is_own_url( $mi->url ) ) {
					$add( $mi->title, $mi->url, isset( $mi->description ) ? $mi->description : '', 'menu' );
				}
			}
		}

		// Products/pages first, blog posts last (newest first), each type gets its own share,
		// so a big blog never pushes the products out of the map.
		$types = (array) Settings::get( 'post_types' );
		usort(
			$types,
			static function ( $a, $b ) {
				return (int) ( 'post' === $a ) - (int) ( 'post' === $b );
			}
		);
		foreach ( $types as $n => $type ) {
			$left = $max - count( $items );
			if ( $left <= 0 ) {
				break;
			}
			$share = 'post' === $type ? min( 15, $left ) : ( $all ? $left : (int) ceil( $left / ( count( $types ) - $n ) ) );
			$posts = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => 'publish',
					'posts_per_page'   => max( 1, $share ),
					'orderby'          => 'page' === $type ? 'menu_order title' : 'date',
					'order'            => 'page' === $type ? 'ASC' : 'DESC',
					'has_password'     => false,
					'suppress_filters' => false,
				) + ( '' !== $lang ? array( 'lang' => $lang ) : array() )
			);
			foreach ( $posts as $p ) {
				$about = has_excerpt( $p ) ? $p->post_excerpt : $p->post_content;
				$add( get_the_title( $p ), get_permalink( $p ), $about, $p->post_type );
			}
		}

		/**
		 * Filter the site map Viks knows about.
		 *
		 * @param array  $items Items with title, url, about, type.
		 * @param string $lang  Polylang language slug ('' without Polylang).
		 */
		$items = (array) apply_filters( 'viks_am_site_map', $items, $lang );
		set_transient( self::key( $lang, $all ), $items, 12 * HOUR_IN_SECONDS );
		return $items;
	}

	/**
	 * Whether an address belongs to this site: http(s), the same host and port as the site (or as one of its
	 * Polylang language domains), no user name or password in it.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own_url( $url ) {
		$u = wp_parse_url( (string) $url );
		if ( ! is_array( $u ) || empty( $u['host'] ) || empty( $u['scheme'] ) || isset( $u['user'] ) || isset( $u['pass'] ) || ! in_array( strtolower( $u['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$homes = array( home_url( '/' ), site_url( '/' ) );
		if ( Lang::active() && function_exists( 'pll_home_url' ) ) {
			foreach ( array_keys( Lang::languages() ) as $slug ) {
				$homes[] = (string) pll_home_url( $slug );
			}
		}
		foreach ( $homes as $home ) {
			$h = wp_parse_url( $home );
			if ( ! empty( $h['host'] ) && strtolower( $h['host'] ) === strtolower( $u['host'] ) && self::port( $h ) === self::port( $u ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Port of a parsed URL; the default ports of http and https are the same site.
	 *
	 * @param array $u Parsed URL.
	 * @return int
	 */
	private static function port( array $u ) {
		$port = isset( $u['port'] ) ? (int) $u['port'] : 0;
		return in_array( $port, array( 80, 443 ), true ) ? 0 : $port;
	}

	/**
	 * Plain-text excerpt.
	 *
	 * @param string $text Text or HTML.
	 * @param int    $len  Max characters.
	 * @return string
	 */
	public static function excerpt( $text, $len ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $text ) ) ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $len ) {
			return rtrim( mb_substr( $text, 0, $len - 1 ) ) . '…';
		}
		return $text;
	}

	/**
	 * Text for the AI prompt.
	 *
	 * @param string $lang Language slug.
	 * @return string
	 */
	public static function as_text( $lang = '' ) {
		$lines = array();
		foreach ( self::items( $lang ) as $it ) {
			$lines[] = '- ' . $it['title'] . ' — ' . wp_make_link_relative( $it['url'] ) . ( '' !== $it['about'] ? ' — ' . $it['about'] : '' );
		}
		return implode( "\n", $lines );
	}
}
