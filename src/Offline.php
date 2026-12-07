<?php
/**
 * Offline brain: answers without AI (no key, limit reached or the API failed) by matching words
 * against the page elements and the site map.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Keyword matcher.
 */
final class Offline {

	/**
	 * Reply.
	 *
	 * @param array $req Sanitized request.
	 * @return array
	 */
	public static function answer( array $req ) {
		if ( 'nudge' === $req['mode'] ) {
			return array(
				'reply'   => '',
				'actions' => array(),
				'quick'   => array(),
			);
		}

		$words = self::stems( $req['message'] );

		// Best element on this page.
		$best_ref   = null;
		$best_score = 0;
		foreach ( $req['refs'] as $r ) {
			$s = self::score( $words, $r['label'] );
			if ( 'heading' !== $r['kind'] ) {
				$s += 0.1 * ( $s > 0 ? 1 : 0 );
			}
			if ( $s > $best_score ) {
				$best_score = $s;
				$best_ref   = $r;
			}
		}

		// Best pages of the site.
		$pages = array();
		foreach ( SiteMap::items( $req['lang'] ) as $it ) {
			$s = self::score( $words, $it['title'] ) * 2 + self::score( $words, $it['about'] );
			if ( $s > 0 ) {
				$pages[] = array( $s, $it );
			}
		}
		usort(
			$pages,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);
		$pages = array_slice( $pages, 0, 3 );

		$actions = array();
		if ( $best_ref && $best_score >= 1 ) {
			$actions[] = array(
				'type'  => 'heading' === $best_ref['kind'] ? 'scroll' : 'point',
				'ref'   => $best_ref['id'],
				'url'   => '',
				'label' => '',
			);
		}
		foreach ( $pages as $p ) {
			$actions[] = array(
				'type'  => 'link',
				'ref'   => '',
				'url'   => $p[1]['url'],
				'label' => $p[1]['title'],
			);
		}

		$contact = false;
		if ( $actions ) {
			$reply = $best_ref && $best_score >= 1
				? __( 'Look here — I think this is what you need.', 'vicsor-viks' )
				: __( 'Here is what I found on the site:', 'vicsor-viks' );
		} else {
			$reply   = __( 'I could not find that right away. Here are the main sections — or write to us and a human will answer.', 'vicsor-viks' );
			$contact = true;
			foreach ( array_slice( SiteMap::items( $req['lang'] ), 0, 4 ) as $it ) {
				$actions[] = array(
					'type'  => 'link',
					'ref'   => '',
					'url'   => $it['url'],
					'label' => $it['title'],
				);
			}
		}

		return array(
			'reply'   => $reply,
			'actions' => $actions,
			'quick'   => array(),
			'contact' => $contact,
		);
	}

	/**
	 * Lower-case word stems (first 5 letters), 3+ letters.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	private static function stems( $text ) {
		$text  = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text ) : strtolower( (string) $text );
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $parts as $w ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w );
			if ( $len >= 3 ) {
				$out[] = function_exists( 'mb_substr' ) ? mb_substr( $w, 0, 5 ) : substr( $w, 0, 5 );
			}
		}
		return array_unique( $out );
	}

	/**
	 * How many stems occur in the text.
	 *
	 * @param array  $stems Stems.
	 * @param string $text  Text.
	 * @return float
	 */
	private static function score( array $stems, $text ) {
		if ( ! $stems || '' === (string) $text ) {
			return 0;
		}
		$hay = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text ) : strtolower( (string) $text );
		$s   = 0;
		foreach ( $stems as $st ) {
			if ( false !== strpos( $hay, $st ) ) {
				++$s;
			}
		}
		return $s;
	}
}
