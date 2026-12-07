<?php
/**
 * Proactive scenario rules: when Viks walks up on his own and what he says.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Rule schema, defaults and sanitizing.
 *
 * A rule: {
 *   "id": "pricing",            unique id (shown at most once per visit)
 *   "path": "^/products/",      regex on the URL path, optional
 *   "trigger": "dwell",         load | dwell | idle | scroll | exit
 *   "selector": ".pricing",     dwell: the element the visitor looks at
 *   "seconds": 8,               load / dwell / idle delay
 *   "percent": 70,              scroll depth
 *   "say": "Text, {label} = the pointed element's text",
 *   "point": "a.buy",           CSS selector to walk to and point at; "auto:cta" = the main button of the page
 *   "quick": ["Yes", "No"],     quick reply chips
 *   "ai": false                 true = AI writes the hint from what the visitor reads (needs a key)
 * }
 */
final class Rules {

	const TRIGGERS = array( 'load', 'dwell', 'idle', 'scroll', 'exit' );

	/**
	 * Built-in rules, used when the admin has not written their own.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			array(
				'id'      => 'cta',
				'trigger' => 'load',
				'seconds' => 35,
				'point'   => 'auto:cta',
				/* translators: {label} is the text of the button Viks points at. Keep {label}. */
				'say'     => __( 'If this looks right for you, the next step is here: «{label}».', 'vicsor-viks' ),
			),
			array(
				'id'      => 'read',
				'trigger' => 'dwell',
				'seconds' => 25,
				'ai'      => true,
				'say'     => __( 'Reading carefully? I can explain this part in plain words.', 'vicsor-viks' ),
				'quick'   => array( __( 'Explain', 'vicsor-viks' ), __( 'Not now', 'vicsor-viks' ) ),
			),
			array(
				'id'      => 'idle',
				'trigger' => 'idle',
				'seconds' => 60,
				'say'     => __( 'Still here? Tell me what you are looking for and I will show you where it is.', 'vicsor-viks' ),
			),
			array(
				'id'      => 'exit',
				'trigger' => 'exit',
				'say'     => __( 'Leaving already? Ask me one question first — I answer in seconds.', 'vicsor-viks' ),
				'quick'   => array( __( 'Help me choose', 'vicsor-viks' ) ),
			),
		);
	}

	/**
	 * Rules in effect.
	 *
	 * @return array
	 */
	public static function active() {
		$raw = (string) Settings::get( 'rules' );
		if ( '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return self::sanitize( $decoded );
			}
		}
		return self::sanitize( self::defaults() );
	}

	/**
	 * Keep known keys with safe values.
	 *
	 * @param array $rules Raw rules.
	 * @return array
	 */
	public static function sanitize( $rules ) {
		$out = array();
		foreach ( array_slice( array_values( $rules ), 0, 50 ) as $i => $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$trigger = isset( $r['trigger'] ) && in_array( $r['trigger'], self::TRIGGERS, true ) ? $r['trigger'] : 'load';
			$rule    = array(
				'id'      => isset( $r['id'] ) ? sanitize_key( $r['id'] ) : 'rule' . $i,
				'trigger' => $trigger,
				'say'     => isset( $r['say'] ) ? sanitize_text_field( $r['say'] ) : '',
			);
			if ( '' === $rule['id'] ) {
				$rule['id'] = 'rule' . $i;
			}
			if ( ! empty( $r['path'] ) && false !== @preg_match( '#' . str_replace( '#', '\#', (string) $r['path'] ) . '#', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$rule['path'] = (string) $r['path'];
			}
			foreach ( array( 'selector', 'point' ) as $k ) {
				if ( ! empty( $r[ $k ] ) ) {
					$rule[ $k ] = wp_strip_all_tags( (string) $r[ $k ] );
				}
			}
			if ( isset( $r['seconds'] ) ) {
				$rule['seconds'] = min( 600, absint( $r['seconds'] ) );
			}
			if ( isset( $r['percent'] ) ) {
				$rule['percent'] = min( 100, absint( $r['percent'] ) );
			}
			if ( ! empty( $r['quick'] ) && is_array( $r['quick'] ) ) {
				$rule['quick'] = array_slice( array_map( 'sanitize_text_field', array_map( 'strval', $r['quick'] ) ), 0, 4 );
			}
			if ( ! empty( $r['ai'] ) ) {
				$rule['ai'] = true;
			}
			$out[] = $rule;
		}
		return $out;
	}
}
