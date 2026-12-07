<?php
/**
 * Multilingual sites: current language, language-aware paths and locales. Polylang is built in; another
 * plugin (e.g. WPML through the Pro add-on) can plug in with the filters below. Per-language texts are
 * not part of the free plugin: Lang::text() returns the main field unless the `viks_am_text` filter
 * (Pro) gives a translation. Without a multilingual plugin every method falls back to the site language.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Language helper.
 */
final class Lang {

	/**
	 * Keys that can be translated per language (the default language uses the main fields).
	 */
	const TEXT_KEYS = array( 'name', 'greeting', 'quick_replies', 'business_info', 'limit_message' );

	/**
	 * Polylang is active.
	 *
	 * @return bool
	 */
	public static function active() {
		/**
		 * Filter whether the site is multilingual (true when Polylang is active).
		 *
		 * @param bool $active Active.
		 */
		return (bool) apply_filters( 'viks_am_multilingual', self::polylang() );
	}

	/**
	 * Polylang is the provider.
	 *
	 * @return bool
	 */
	private static function polylang() {
		return function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' );
	}

	/**
	 * Languages: slug => [name, locale, flag].
	 *
	 * @return array
	 */
	public static function languages() {
		$out = array();
		if ( self::polylang() ) {
			foreach ( (array) pll_languages_list( array( 'fields' => '' ) ) as $l ) {
				if ( is_object( $l ) && ! empty( $l->slug ) ) {
					$out[ $l->slug ] = array(
						'name'   => isset( $l->name ) ? (string) $l->name : $l->slug,
						'locale' => isset( $l->locale ) ? (string) $l->locale : '',
						'flag'   => isset( $l->flag_url ) ? (string) $l->flag_url : '',
					);
				}
			}
		}
		/**
		 * Filter the site languages: slug => [ name, locale, flag ].
		 *
		 * @param array $out Languages.
		 */
		return self::active() ? (array) apply_filters( 'viks_am_languages', $out ) : array();
	}

	/**
	 * Default language slug ('' without Polylang).
	 *
	 * @return string
	 */
	public static function default_slug() {
		if ( ! self::active() ) {
			return '';
		}
		/**
		 * Filter the default language slug.
		 *
		 * @param string $slug Slug.
		 */
		return (string) apply_filters( 'viks_am_default_language', self::polylang() ? (string) pll_default_language() : '' );
	}

	/**
	 * Language of the current front-end request.
	 *
	 * @return string
	 */
	public static function current() {
		if ( ! self::active() ) {
			return '';
		}
		$cur = self::polylang() && function_exists( 'pll_current_language' ) ? (string) pll_current_language() : '';
		/**
		 * Filter the language of the current front-end request.
		 *
		 * @param string $cur Slug ('' = unknown).
		 */
		$cur = (string) apply_filters( 'viks_am_current_language', $cur );
		return '' !== $cur ? $cur : self::default_slug();
	}

	/**
	 * Validate a slug sent by the browser.
	 *
	 * @param string $slug Slug.
	 * @return string Valid slug or the default one.
	 */
	public static function sanitize( $slug ) {
		$slug = sanitize_key( (string) $slug );
		return isset( self::languages()[ $slug ] ) ? $slug : self::default_slug();
	}

	/**
	 * Whether the slug is a non-default language.
	 *
	 * @param string $lang Slug.
	 * @return bool
	 */
	public static function is_secondary( $lang ) {
		return '' !== (string) $lang && self::active() && $lang !== self::default_slug();
	}

	/**
	 * Text domains whose strings go to the visitor (the free plugin and its add-ons): domain => languages folder.
	 *
	 * @return array
	 */
	public static function domains() {
		/**
		 * Filter the text domains switched to the page language while answering a visitor (add-ons add theirs).
		 *
		 * @param array $domains Domain => absolute path of its languages folder.
		 */
		return (array) apply_filters( 'viks_am_text_domains', array( 'vicsor-viks' => VIKS_AM_DIR . 'languages' ) );
	}

	/**
	 * Translation file of a domain for a locale: the plugin's own languages folder first, then the folder where
	 * WordPress keeps the translations it downloads from translate.wordpress.org (wp-content/languages/plugins).
	 *
	 * @param string $domain Text domain.
	 * @param string $dir    Plugin languages folder.
	 * @param string $locale Locale, e.g. de_DE.
	 * @return string Path of the .mo file to pass to load_textdomain() (WordPress prefers a .l10n.php next to it), or ''.
	 */
	private static function translation_file( $domain, $dir, $locale ) {
		foreach ( array( trailingslashit( $dir ), trailingslashit( WP_LANG_DIR ) . 'plugins/' ) as $folder ) {
			$base = $folder . $domain . '-' . $locale;
			if ( file_exists( $base . '.l10n.php' ) || file_exists( $base . '.mo' ) ) {
				return $base . '.mo';
			}
		}
		return '';
	}

	/**
	 * Load the plugins' own translations for a locale. switch_to_locale() refuses locales whose WordPress core
	 * language pack is not installed (common for extra Polylang languages), so the plugin domains are swapped directly.
	 *
	 * @param string $locale Locale, e.g. de_DE.
	 * @return bool Switched.
	 */
	public static function use_locale( $locale ) {
		foreach ( self::domains() as $domain => $dir ) {
			unload_textdomain( $domain );
			$file = self::translation_file( $domain, $dir, $locale );
			if ( '' !== $file ) {
				load_textdomain( $domain, $file, $locale );
				continue;
			}
			// No translation: English strings. Mark the domain as unloaded (through the core API, even if it was
			// never loaded), or WordPress would load the site-language file again just in time.
			add_filter( 'override_unload_textdomain', '__return_true' );
			unload_textdomain( $domain );
			remove_filter( 'override_unload_textdomain', '__return_true' );
		}
		return true;
	}

	/**
	 * Back to the site locale after use_locale().
	 */
	public static function restore_locale() {
		$locale = determine_locale();
		foreach ( self::domains() as $domain => $dir ) {
			unload_textdomain( $domain, true );
			$file = self::translation_file( $domain, $dir, $locale );
			if ( '' !== $file ) {
				load_textdomain( $domain, $file, $locale );
				continue;
			}
			// Nothing to load: let WordPress load the domain just in time again (load_textdomain() clears the
			// "unloaded" mark when a pre_load_textdomain filter reports success).
			$allow = static function ( $loaded, $d ) use ( $domain ) {
				return $d === $domain ? true : $loaded;
			};
			add_filter( 'pre_load_textdomain', $allow, 10, 2 );
			load_textdomain( $domain, '', $locale );
			remove_filter( 'pre_load_textdomain', $allow, 10 );
		}
	}

	/**
	 * WordPress locale of a language.
	 *
	 * @param string $lang Slug.
	 * @return string
	 */
	public static function locale( $lang ) {
		$all = self::languages();
		return isset( $all[ $lang ]['locale'] ) && '' !== $all[ $lang ]['locale'] ? $all[ $lang ]['locale'] : get_locale();
	}

	/**
	 * A text setting in a language (falls back to the main field).
	 *
	 * @param string $key  One of TEXT_KEYS.
	 * @param string $lang Slug.
	 * @return string
	 */
	public static function text( $key, $lang ) {
		$s    = Settings::all();
		$main = isset( $s[ $key ] ) ? (string) $s[ $key ] : '';
		if ( ! self::is_secondary( $lang ) ) {
			return $main;
		}
		/**
		 * Filter a text setting for a non-default language (the Pro add-on keeps translations).
		 *
		 * @param string $main Text of the default language.
		 * @param string $key  Setting key (see TEXT_KEYS).
		 * @param string $lang Language slug.
		 */
		$tr = (string) apply_filters( 'viks_am_text', $main, $key, $lang );
		return '' !== trim( $tr ) ? $tr : $main;
	}

	/**
	 * Rules with texts in a language.
	 *
	 * @param array  $rules Rules.
	 * @param string $lang  Slug.
	 * @return array
	 */
	public static function localize_rules( array $rules, $lang ) {
		if ( ! self::is_secondary( $lang ) ) {
			return $rules;
		}
		/**
		 * Filter the scenario rules for a non-default language (texts of "say" and "quick").
		 *
		 * @param array  $rules Rules.
		 * @param string $lang  Language slug.
		 */
		return (array) apply_filters( 'viks_am_localize_rules', $rules, $lang );
	}

	/**
	 * URL path prefix of a language, e.g. "/en" (empty for the default language or no Polylang).
	 *
	 * @param string $lang Slug.
	 * @return string
	 */
	public static function path_prefix( $lang ) {
		if ( ! self::active() || '' === $lang ) {
			return '';
		}
		if ( ! self::polylang() || ! function_exists( 'pll_home_url' ) ) {
			/**
			 * Filter the URL path prefix of a language for other multilingual plugins, e.g. "/en".
			 *
			 * @param string $prefix Prefix ('' = none).
			 * @param string $lang   Slug.
			 */
			return (string) apply_filters( 'viks_am_language_prefix', '', $lang );
		}
		// pll_home_url() may point at the translated front page (/en/front-page-english/), so take only the
		// first path segment after the site root, and only when it is the language code (directory mode).
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$lh   = (string) wp_parse_url( pll_home_url( $lang ), PHP_URL_PATH );
		if ( '' !== $home && 0 === strpos( $lh, $home ) ) {
			$lh = substr( $lh, strlen( $home ) );
		}
		$first = strtok( ltrim( $lh, '/' ), '/' );
		return ( false !== $first && strtolower( $first ) === strtolower( $lang ) ) ? $home . '/' . $first : '';
	}

	/**
	 * Path without the language prefix ("/en/products/" → "/products/").
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function strip_prefix( $path ) {
		foreach ( array_keys( self::languages() ) as $slug ) {
			$pre = self::path_prefix( $slug );
			if ( '' !== $pre && ( $path === $pre || 0 === strpos( $path, $pre . '/' ) ) ) {
				$rest = substr( $path, strlen( $pre ) );
				return '' === $rest ? '/' : $rest;
			}
		}
		return $path;
	}

	/**
	 * Nav menu IDs for a language (Polylang keeps one menu per language and location).
	 *
	 * @param string $lang Slug.
	 * @return array
	 */
	public static function menu_ids( $lang ) {
		$locations = get_nav_menu_locations();
		if ( ! self::active() || '' === $lang || ! self::polylang() || ! function_exists( 'PLL' ) ) {
			/**
			 * Filter the nav menu IDs Viks reads for a language.
			 *
			 * @param array  $ids  Menu IDs.
			 * @param string $lang Slug.
			 */
			return (array) apply_filters( 'viks_am_menu_ids', array_values( $locations ), $lang );
		}
		$opts = PLL()->options;
		$per  = isset( $opts['nav_menus'][ get_stylesheet() ] ) ? (array) $opts['nav_menus'][ get_stylesheet() ] : array();
		$ids  = array();
		foreach ( array_keys( $locations ) as $loc ) {
			$ids[] = isset( $per[ $loc ][ $lang ] ) ? (int) $per[ $loc ][ $lang ] : (int) $locations[ $loc ];
		}
		return $ids;
	}
}
