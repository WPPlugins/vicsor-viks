<?php
/**
 * AI models offered in the admin dropdown (OpenAI and Claude), with prices and a cost estimate per answer.
 *
 * Prices: USD per 1M text tokens, standard tier, short context, from https://developers.openai.com/api/docs/pricing
 * (checked 2026-11-19; gpt-6.2-sol is the current Sol) and https://platform.claude.com/docs/en/about-claude/pricing
 * (checked 2026-11-24). They change — the lists can be replaced with the viks_am_models / viks_am_claude_models
 * filters, and the admin can type any other model ID.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Model catalog.
 */
final class Models {

	const PRICES_DATE        = '2026-11-19';
	const PRICING_URL        = 'https://developers.openai.com/api/docs/pricing';
	const CLAUDE_PRICES_DATE = '2026-11-24';
	const CLAUDE_PRICING_URL = 'https://platform.claude.com/docs/en/about-claude/pricing';
	const CLAUDE_DEFAULT     = 'claude-opus-5-5';
	const AVAILABLE          = 'viks_am_models_available';

	/**
	 * Typical request of a site with ~40 pages read into the knowledge base: ~7,000 prompt tokens of which
	 * ~6,000 are the cached static part (rules, business facts, site map), plus ~150 output tokens.
	 */
	const EST_UNCACHED = 1000;
	const EST_CACHED   = 6000;
	const EST_OUTPUT   = 150;

	/**
	 * Groups => [ id => [input, cached input, output, note] ] of one provider.
	 *
	 * @param string|null $provider Llm::OPENAI or Llm::CLAUDE; default the active one.
	 * @return array
	 */
	public static function catalog( $provider = null ) {
		$provider = null === $provider ? Llm::provider() : $provider;
		if ( Llm::CLAUDE === $provider ) {
			return self::claude();
		}
		$c = array(
			__( 'Recommended', 'vicsor-viks' ) => array(
				'gpt-6.2-sol'   => array( 2.00, 0.10, 10.00, __( 'Best balance of quality, speed and price for a sales guide.', 'vicsor-viks' ) ),
				'gpt-6.1-terra' => array( 1.00, 0.05, 5.00, __( 'Half the price of Sol; good for simple consultations.', 'vicsor-viks' ) ),
				'gpt-6-luna'    => array( 0.10, 0.01, 0.50, __( 'The cheapest of the new models; shorter, simpler answers.', 'vicsor-viks' ) ),
			),
			__( 'GPT-6 family', 'vicsor-viks' ) => array(
				'gpt-6.2-astra' => array( 8.00, 0.40, 40.00, __( 'Top tier, 4× the price of Sol. Rarely worth it for a site guide.', 'vicsor-viks' ) ),
				'gpt-6.1-sol'   => array( 2.00, 0.10, 10.00, __( 'Previous Sol; same price as 6.2.', 'vicsor-viks' ) ),
				'gpt-6-astra'   => array( 10.00, 1.00, 50.00, __( 'Older top tier, the most expensive.', 'vicsor-viks' ) ),
				'gpt-6-sol'     => array( 2.00, 0.20, 10.00, __( 'Older Sol; cached input costs twice as much as 6.2.', 'vicsor-viks' ) ),
			),
			__( 'GPT-5 family', 'vicsor-viks' ) => array(
				'gpt-5.6-sol'   => array( 4.00, 0.40, 20.00, __( 'Twice the price of gpt-6.2-sol (OpenAI lists a promotional price until 30 Nov 2026).', 'vicsor-viks' ) ),
				'gpt-5.6-terra' => array( 2.00, 0.20, 12.00, '' ),
				'gpt-5.6-luna'  => array( 0.20, 0.02, 1.20, '' ),
				'gpt-5.5'       => array( 5.00, 0.50, 30.00, '' ),
				'gpt-5.4'       => array( 2.50, 0.25, 15.00, '' ),
				'gpt-5.4-mini'  => array( 0.75, 0.075, 4.50, '' ),
				'gpt-5.4-nano'  => array( 0.20, 0.02, 1.25, '' ),
				'gpt-5.2'       => array( 1.75, 0.175, 14.00, '' ),
				'gpt-5-mini'    => array( 0.25, 0.025, 2.00, '' ),
				'gpt-5-nano'    => array( 0.05, 0.005, 0.40, __( 'Very cheap, weakest answers.', 'vicsor-viks' ) ),
			),
			__( 'Older, budget', 'vicsor-viks' ) => array(
				'gpt-4.1-mini'  => array( 0.40, 0.10, 1.60, '' ),
				'gpt-4o-mini'   => array( 0.15, 0.075, 0.60, '' ),
			),
		);
		/**
		 * Filter the model dropdown: [ group label => [ model id => [input $, cached $, output $ per 1M, note] ] ].
		 *
		 * @param array $c Catalog.
		 */
		return (array) apply_filters( 'viks_am_models', $c );
	}

	/**
	 * Claude models: groups => [ id => [input, cached input, output, note] ].
	 *
	 * @return array
	 */
	public static function claude() {
		$c = array(
			__( 'Recommended', 'vicsor-viks' ) => array(
				'claude-opus-5-5'   => array( 4.00, 0.20, 20.00, __( 'Best answers: precise, warm and to the point.', 'vicsor-viks' ) ),
				'claude-sonnet-5-5' => array( 2.00, 0.10, 10.00, __( 'Half the price of Opus; good for most sites.', 'vicsor-viks' ) ),
				'claude-haiku-5-5'  => array( 0.10, 0.01, 0.50, __( 'The cheapest and fastest; shorter, simpler answers.', 'vicsor-viks' ) ),
			),
			__( 'Top tier', 'vicsor-viks' )    => array(
				'claude-fable-5-2' => array( 8.00, 0.20, 40.00, __( 'The most capable Claude, 2× the price of Opus. Rarely worth it for a site guide.', 'vicsor-viks' ) ),
			),
		);
		/**
		 * Filter the Claude model dropdown: [ group label => [ model id => [input $, cached $, output $ per 1M, note] ] ].
		 *
		 * @param array $c Catalog.
		 */
		return (array) apply_filters( 'viks_am_claude_models', $c );
	}

	/**
	 * Flat list id => [in, cached, out, note] of both providers (prices are looked up by model ID).
	 *
	 * @return array
	 */
	public static function flat() {
		$out = array();
		foreach ( array( self::catalog( Llm::OPENAI ), self::claude() ) as $groups ) { // Same group labels: not array_merge.
			foreach ( $groups as $models ) {
				foreach ( (array) $models as $id => $m ) {
					$out[ $id ] = $m;
				}
			}
		}
		return $out;
	}

	/**
	 * Estimated USD cost of 1,000 typical answers.
	 *
	 * @param array $m [in, cached, out].
	 * @return float
	 */
	public static function per_thousand( array $m ) {
		return ( self::EST_UNCACHED * $m[0] + self::EST_CACHED * $m[1] + self::EST_OUTPUT * $m[2] ) / 1000;
	}

	/**
	 * Model IDs the saved key can use (cached after "Test connection"), or null if unknown.
	 *
	 * @return array|null
	 */
	public static function available() {
		$a = get_transient( self::AVAILABLE );
		return is_array( $a ) ? $a : null;
	}

	/**
	 * Ask the active provider which models the key can use and cache the answer for a day.
	 *
	 * @return array|\WP_Error
	 */
	public static function refresh_available() {
		$ids = Llm::list_models();
		if ( ! is_wp_error( $ids ) ) {
			set_transient( self::AVAILABLE, $ids, DAY_IN_SECONDS );
		}
		return $ids;
	}
}
