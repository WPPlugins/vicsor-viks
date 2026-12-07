<?php
/**
 * One door to the AI: the WordPress AI Client (WordPress 7.0+, the provider and its key are set once in
 * Settings → Connectors) or, when the owner prefers or runs an older WordPress, OpenAI (ChatGPT) or Anthropic
 * (Claude) with the owner's own key.
 *
 * The plugin builds every request in the OpenAI chat-completions shape (model, messages, max_completion_tokens,
 * response_format with a JSON schema, reasoning_effort). When the owner picked Claude, this class turns that body
 * into a Claude Messages API request and turns the answer back into the
 * OpenAI shape, so the rest of the plugin (and the add-ons) read both the same way. Raw HTTP through the WordPress
 * HTTP API: the official SDKs need Composer and PHP 8.1+, the plugin supports PHP 7.4.
 *
 * Public helpers for add-ons (since 0.2.0): Llm::post() for a whole request; Llm::url(), Llm::headers(),
 * Llm::to_claude(), Llm::from_claude() and Llm::retry_body() for a request the add-on sends itself (streaming).
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Provider adapter.
 */
final class Llm {

	const OPENAI = 'openai';
	const CLAUDE = 'anthropic';
	const WP     = 'wordpress';

	/**
	 * Option: what is known about the WordPress AI Client on this site (see wp_probe()).
	 */
	const WP_STATE = 'viks_am_wp_ai';

	/**
	 * Claude API version (anthropic-version header).
	 */
	const CLAUDE_VERSION = '2026-10-21';

	/**
	 * Beta that lets the Claude API answer from a fallback model when a safety classifier declines the request.
	 */
	const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

	/**
	 * Models that take the server-side fallback.
	 */
	const FALLBACK_MODELS = array( 'claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5' );

	/**
	 * JSON schema keywords the Claude structured outputs do not take (validated in code instead).
	 */
	const SCHEMA_DROP = array( 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties' );

	/**
	 * Provider forced for this request ("Test connection" of the provider shown on the screen).
	 *
	 * @var string|null
	 */
	private static $force = null;

	/**
	 * Use another provider for the rest of this request.
	 *
	 * @param string|null $provider Llm::OPENAI, Llm::CLAUDE, Llm::WP or null for the saved one.
	 */
	public static function force( $provider ) {
		self::$force = in_array( $provider, array( self::OPENAI, self::CLAUDE, self::WP ), true ) ? $provider : null;
	}

	/**
	 * Active provider.
	 *
	 * @return string
	 */
	public static function provider() {
		if ( null !== self::$force ) {
			return self::$force;
		}
		$saved = (string) Settings::get( 'provider' );
		if ( in_array( $saved, array( self::OPENAI, self::CLAUDE, self::WP ), true ) ) {
			return $saved;
		}
		// Nothing chosen yet: a key saved earlier, else the WordPress AI Client (WordPress 7.0+).
		if ( '' !== trim( (string) Settings::get( 'api_key' ) ) ) {
			return self::OPENAI;
		}
		if ( '' !== trim( (string) Settings::get( 'claude_key' ) ) ) {
			return self::CLAUDE;
		}
		return self::wp_available() ? self::WP : self::OPENAI;
	}

	/**
	 * Whether the answers come through the WordPress AI Client.
	 *
	 * @return bool
	 */
	public static function is_wp() {
		return self::WP === self::provider();
	}

	/**
	 * Whether this WordPress has the AI Client (7.0+) and AI is not switched off on the site.
	 *
	 * @return bool
	 */
	public static function wp_available() {
		return function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();
	}

	/**
	 * Whether the WordPress AI Client has a provider that can write text. The answer of the last check is used:
	 * a check may ask the provider for its models, so it never runs on a visitor's page view.
	 *
	 * @return bool
	 */
	public static function wp_ready() {
		$state = get_option( self::WP_STATE, array() );
		return self::wp_available() && ! empty( $state['ready'] );
	}

	/**
	 * Checks the WordPress AI Client now (our admin pages, "Test connection", the nightly run).
	 *
	 * @return bool
	 */
	public static function wp_probe() {
		$ready = self::wp_available() && true === wp_ai_client_prompt( 'OK' )->is_supported_for_text_generation();
		self::wp_remember( array( 'ready' => $ready ) );
		return $ready;
	}

	/**
	 * Remembers something about the WordPress AI Client.
	 *
	 * @param array $values ready (bool), company (string), model (string).
	 */
	private static function wp_remember( array $values ) {
		$old = get_option( self::WP_STATE, array() );
		$old = is_array( $old ) ? $old : array();
		$new = array_merge( $old, $values );
		if ( $new !== $old ) {
			update_option( self::WP_STATE, $new, true );
		}
	}

	/**
	 * Company and model that answered last through the WordPress AI Client ('' = not known yet).
	 *
	 * @return array{company: string, model: string}
	 */
	public static function wp_last() {
		$state = get_option( self::WP_STATE, array() );
		return array(
			'company' => isset( $state['company'] ) ? (string) $state['company'] : '',
			'model'   => isset( $state['model'] ) ? (string) $state['model'] : '',
		);
	}

	/**
	 * Whether the active provider is Claude.
	 *
	 * @return bool
	 */
	public static function is_claude() {
		return self::CLAUDE === self::provider();
	}

	/**
	 * Human name of a provider (for messages).
	 *
	 * @param string|null $provider Provider, default the active one.
	 * @return string
	 */
	public static function name( $provider = null ) {
		$provider = null === $provider ? self::provider() : $provider;
		if ( self::WP === $provider ) {
			return 'WordPress AI';
		}
		return self::CLAUDE === $provider ? 'Claude (Anthropic)' : 'ChatGPT (OpenAI)';
	}

	/**
	 * Company that processes the data (privacy texts): "OpenAI", "Anthropic" or, with the WordPress AI Client, the
	 * company of the provider that answered last.
	 *
	 * @param string|null $provider Provider, default the active one.
	 * @return string
	 */
	public static function company( $provider = null ) {
		$provider = null === $provider ? self::provider() : $provider;
		if ( self::WP === $provider ) {
			$last = self::wp_last();
			return '' !== $last['company'] ? $last['company'] : __( 'our AI provider', 'vicsor-viks' );
		}
		return self::CLAUDE === $provider ? 'Anthropic' : 'OpenAI';
	}

	/**
	 * Company with its country for the privacy paragraph, when the country is known.
	 *
	 * @return string
	 */
	public static function company_with_country() {
		if ( self::is_wp() ) {
			$last = self::wp_last();
			return '' !== $last['company'] ? $last['company'] : _x( 'our AI provider', 'sent to our AI provider', 'vicsor-viks' );
		}
		/* translators: %s: AI company, "OpenAI" or "Anthropic". */
		return sprintf( __( '%s (USA)', 'vicsor-viks' ), self::company() );
	}

	/**
	 * API key of the active provider ('' with the WordPress AI Client: WordPress keeps the credentials).
	 *
	 * @return string
	 */
	public static function key() {
		if ( self::is_wp() ) {
			return '';
		}
		return trim( (string) Settings::get( self::is_claude() ? 'claude_key' : 'api_key' ) );
	}

	/**
	 * API URL of the active provider.
	 *
	 * @param string $path Path in the OpenAI shape: /chat/completions or /models.
	 * @return string
	 */
	public static function url( $path ) {
		if ( self::is_claude() ) {
			/**
			 * Filter the Claude API base (e.g. a proxy).
			 *
			 * @param string $base Base URL.
			 */
			$base = untrailingslashit( (string) apply_filters( 'viks_am_anthropic_base', 'https://api.anthropic.com/v1' ) ); // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- WordPress 6.5–6.9 has no AI Client; on 7.0+ it is the default (Llm::post_wp()) and this is the owner's own key, if they choose it.
			if ( '/chat/completions' === $path ) {
				return $base . '/messages';
			}
			return $base . ( '/models' === $path ? '/models?limit=1000' : $path );
		}
		return Brain::url( $path );
	}

	/**
	 * Request headers of the active provider.
	 *
	 * @param array $body Claude body (to know whether the fallback beta is needed).
	 * @return array
	 */
	public static function headers( array $body = array() ) {
		if ( ! self::is_claude() ) {
			return array(
				'Authorization' => 'Bearer ' . self::key(),
				'Content-Type'  => 'application/json',
			);
		}
		$h = array(
			'x-api-key'         => self::key(),
			'anthropic-version' => self::CLAUDE_VERSION,
			'Content-Type'      => 'application/json',
		);
		if ( isset( $body['fallbacks'] ) ) {
			$h['anthropic-beta'] = self::FALLBACK_BETA;
		}
		return $h;
	}

	/**
	 * Turn an OpenAI chat-completions body into a Claude Messages body.
	 *
	 * System messages become the top-level system prompt. When the body has a prompt_cache_key (the OpenAI hint
	 * that the leading system message is the same for many requests), the system prompt is sent as blocks and
	 * the first one is marked for the Claude prompt cache.
	 *
	 * @param array $body OpenAI body.
	 * @return array
	 */
	public static function to_claude( array $body ) {
		$system = array();
		$msgs   = array();
		foreach ( isset( $body['messages'] ) ? (array) $body['messages'] : array() as $m ) {
			$role    = isset( $m['role'] ) ? (string) $m['role'] : 'user';
			$content = isset( $m['content'] ) ? $m['content'] : '';
			if ( 'system' === $role || 'developer' === $role ) {
				$system[] = is_array( $content ) ? self::parts_text( $content ) : (string) $content;
				continue;
			}
			$role  = 'assistant' === $role ? 'assistant' : 'user';
			$parts = is_array( $content ) ? self::parts( $content ) : array(
				array(
					'type' => 'text',
					'text' => '' !== trim( (string) $content ) ? (string) $content : '.',
				),
			);
			$last  = count( $msgs ) - 1;
			if ( $last >= 0 && $msgs[ $last ]['role'] === $role ) {
				$msgs[ $last ]['content'] = array_merge( $msgs[ $last ]['content'], $parts ); // Roles must alternate.
			} else {
				$msgs[] = array(
					'role'    => $role,
					'content' => $parts,
				);
			}
		}
		if ( ! $msgs || 'user' !== $msgs[0]['role'] ) {
			array_unshift(
				$msgs,
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'text',
							'text' => '.',
						),
					),
				)
			);
		}
		$model = isset( $body['model'] ) ? (string) $body['model'] : '';
		$out   = array(
			'model'      => $model,
			// Claude thinks before it answers and the thinking counts against max_tokens: never go below 1,024.
			'max_tokens' => max( 1024, isset( $body['max_completion_tokens'] ) ? (int) $body['max_completion_tokens'] : ( isset( $body['max_tokens'] ) ? (int) $body['max_tokens'] : 4096 ) ),
			'messages'   => $msgs,
		);
		$cfg   = array();
		$rf    = isset( $body['response_format'] ) ? (array) $body['response_format'] : array();
		if ( isset( $rf['type'] ) && 'json_schema' === $rf['type'] && ! empty( $rf['json_schema']['schema'] ) ) {
			$cfg['format'] = array(
				'type'   => 'json_schema',
				'schema' => self::schema( (array) $rf['json_schema']['schema'] ),
			);
		} elseif ( isset( $rf['type'] ) && 'json_object' === $rf['type'] ) {
			$system[] = 'Reply with one JSON object only, no other text.';
		}
		if ( ! empty( $body['reasoning_effort'] ) ) {
			$e             = (string) $body['reasoning_effort'];
			$cfg['effort'] = in_array( $e, array( 'medium', 'high' ), true ) ? $e : 'low';
		}
		if ( $cfg ) {
			$out['output_config'] = $cfg;
		}
		$system = array_values( array_filter( array_map( 'trim', $system ), 'strlen' ) );
		if ( $system && ! empty( $body['prompt_cache_key'] ) ) {
			$blocks = array();
			foreach ( $system as $i => $text ) {
				$b = array(
					'type' => 'text',
					'text' => $text,
				);
				if ( 0 === $i ) {
					$b['cache_control'] = array( 'type' => 'ephemeral' ); // The rules: the same for every visitor of a language.
				}
				$blocks[] = $b;
			}
			$out['system'] = $blocks;
		} elseif ( $system ) {
			$out['system'] = implode( "\n\n", $system );
		}
		if ( ! empty( $body['stream'] ) ) {
			$out['stream'] = true;
		}
		/**
		 * Filter whether a declined Claude request may be answered by a fallback model (server side).
		 *
		 * @param bool   $on    On.
		 * @param string $model Model.
		 */
		if ( in_array( $model, self::FALLBACK_MODELS, true ) && apply_filters( 'viks_am_claude_fallbacks', true, $model ) ) {
			$out['fallbacks'] = 'default';
		}
		/**
		 * Filter the Claude request body.
		 *
		 * @param array $out  Claude body.
		 * @param array $body The OpenAI-shaped body it came from.
		 */
		return (array) apply_filters( 'viks_am_claude_body', $out, $body );
	}

	/**
	 * OpenAI content parts → Claude content blocks.
	 *
	 * @param array $parts Parts.
	 * @return array
	 */
	private static function parts( array $parts ) {
		$out = array();
		foreach ( $parts as $p ) {
			$type = isset( $p['type'] ) ? (string) $p['type'] : '';
			if ( ( 'text' === $type || 'input_text' === $type ) && isset( $p['text'] ) && '' !== trim( (string) $p['text'] ) ) {
				$out[] = array(
					'type' => 'text',
					'text' => (string) $p['text'],
				);
			} elseif ( 'image_url' === $type && isset( $p['image_url'] ) ) {
				$url = is_array( $p['image_url'] ) ? (string) ( isset( $p['image_url']['url'] ) ? $p['image_url']['url'] : '' ) : (string) $p['image_url'];
				if ( preg_match( '#^data:(image/[a-z+.\-]+);base64,(.+)$#is', $url, $mm ) ) {
					$out[] = array(
						'type'   => 'image',
						'source' => array(
							'type'       => 'base64',
							'media_type' => strtolower( $mm[1] ),
							'data'       => $mm[2],
						),
					);
				} elseif ( '' !== $url ) {
					$out[] = array(
						'type'   => 'image',
						'source' => array(
							'type' => 'url',
							'url'  => $url,
						),
					);
				}
			}
		}
		return $out ? $out : array(
			array(
				'type' => 'text',
				'text' => '.',
			),
		);
	}

	/**
	 * Text of OpenAI content parts.
	 *
	 * @param array $parts Parts.
	 * @return string
	 */
	private static function parts_text( array $parts ) {
		$t = array();
		foreach ( $parts as $p ) {
			if ( isset( $p['text'] ) ) {
				$t[] = (string) $p['text'];
			}
		}
		return implode( "\n", $t );
	}

	/**
	 * Drop the schema keywords Claude does not take.
	 *
	 * @param array $s Schema.
	 * @return array
	 */
	public static function schema( array $s ) {
		foreach ( self::SCHEMA_DROP as $k ) {
			unset( $s[ $k ] );
		}
		foreach ( $s as $k => $v ) {
			if ( is_array( $v ) ) {
				$s[ $k ] = self::schema( $v );
			}
		}
		return $s;
	}

	/**
	 * Turn a Claude Messages answer into the OpenAI chat-completions shape.
	 *
	 * @param array $data Claude answer.
	 * @return array
	 */
	public static function from_claude( array $data ) {
		if ( isset( $data['error'] ) ) {
			return array( 'error' => array( 'message' => isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'Error' ) );
		}
		$text  = '';
		$model = isset( $data['model'] ) ? (string) $data['model'] : '';
		foreach ( isset( $data['content'] ) ? (array) $data['content'] : array() as $b ) {
			if ( isset( $b['type'] ) && 'fallback' === $b['type'] ) {
				$text = ''; // Only what the model that finished wrote.
				if ( ! empty( $b['to']['model'] ) ) {
					$model = (string) $b['to']['model'];
				}
			} elseif ( isset( $b['type'], $b['text'] ) && 'text' === $b['type'] ) {
				$text .= (string) $b['text'];
			}
		}
		$stop = isset( $data['stop_reason'] ) ? (string) $data['stop_reason'] : '';
		$map  = array(
			'max_tokens' => 'length',
			'refusal'    => 'content_filter',
		);
		$u    = isset( $data['usage'] ) ? (array) $data['usage'] : array();
		$in   = 0;
		foreach ( array( 'input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens' ) as $k ) {
			$in += isset( $u[ $k ] ) ? (int) $u[ $k ] : 0;
		}
		return array(
			'model'   => $model,
			'choices' => array(
				array(
					'message'       => array(
						'role'    => 'assistant',
						'content' => $text,
					),
					'finish_reason' => isset( $map[ $stop ] ) ? $map[ $stop ] : 'stop',
				),
			),
			'usage'   => array(
				'prompt_tokens'         => $in,
				'completion_tokens'     => isset( $u['output_tokens'] ) ? (int) $u['output_tokens'] : 0,
				'prompt_tokens_details' => array( 'cached_tokens' => isset( $u['cache_read_input_tokens'] ) ? (int) $u['cache_read_input_tokens'] : 0 ),
			),
		);
	}

	/**
	 * A Claude body to retry after a 400 (a model ID typed by hand may not take effort or fallbacks), or null.
	 *
	 * @param array  $send    Claude body that was sent.
	 * @param int    $code    HTTP code.
	 * @param string $message API error text.
	 * @return array|null
	 */
	public static function retry_body( array $send, $code, $message ) {
		if ( 400 !== (int) $code ) {
			return null;
		}
		if ( isset( $send['output_config']['effort'] ) && false !== stripos( (string) $message, 'effort' ) ) {
			unset( $send['output_config']['effort'] );
			if ( ! $send['output_config'] ) {
				unset( $send['output_config'] );
			}
			return $send;
		}
		if ( isset( $send['fallbacks'] ) && false !== stripos( (string) $message, 'fallback' ) ) {
			unset( $send['fallbacks'] );
			return $send;
		}
		return null;
	}

	/**
	 * POST a chat request to the active provider and get the answer in the OpenAI shape.
	 *
	 * @param array $body    OpenAI-shaped body.
	 * @param int   $timeout Seconds.
	 * @return array|\WP_Error [ 'code' => HTTP code, 'message' => API error text, 'data' => OpenAI-shaped answer ]
	 */
	public static function post( array $body, $timeout = 60 ) {
		if ( self::is_wp() ) {
			return self::post_wp( $body, $timeout );
		}
		$claude = self::is_claude();
		$send   = $claude ? self::to_claude( $body ) : $body;
		for ( $try = 0; $try < 3; $try++ ) {
			$res = wp_remote_post(
				self::url( '/chat/completions' ),
				array(
					'timeout' => (int) $timeout,
					'headers' => self::headers( $send ),
					'body'    => wp_json_encode( $send ),
				)
			);
			if ( is_wp_error( $res ) ) {
				/* translators: %s: AI provider, e.g. "Claude (Anthropic)". */
				return new \WP_Error( 'viks_http', sprintf( __( '%s could not be reached:', 'vicsor-viks' ), self::name() ) . ' ' . $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$data = is_array( $data ) ? $data : array();
			$msg  = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
			$next = $claude ? self::retry_body( $send, $code, $msg ) : null;
			if ( null === $next ) {
				break;
			}
			$send = $next;
		}
		return array(
			'code'    => $code,
			'message' => $msg,
			'data'    => $claude && 200 === $code ? self::from_claude( $data ) : $data,
		);
	}

	/**
	 * Send a chat request through the WordPress AI Client and get the answer in the OpenAI shape.
	 *
	 * @param array $body    OpenAI-shaped body.
	 * @param int   $timeout Seconds.
	 * @return array|\WP_Error See post().
	 */
	private static function post_wp( array $body, $timeout ) {
		if ( ! self::wp_available() ) {
			return new \WP_Error( 'viks_wp_ai', __( 'The WordPress AI Client is not available on this site.', 'vicsor-viks' ) );
		}
		$system   = array();
		$messages = array();
		foreach ( isset( $body['messages'] ) ? (array) $body['messages'] : array() as $m ) {
			$role    = isset( $m['role'] ) ? (string) $m['role'] : 'user';
			$content = isset( $m['content'] ) ? $m['content'] : '';
			$text    = trim( is_array( $content ) ? self::parts_text( $content ) : (string) $content );
			if ( '' === $text ) {
				continue;
			}
			if ( 'system' === $role || 'developer' === $role ) {
				$system[] = $text;
				continue;
			}
			$role = 'assistant' === $role ? 'model' : 'user';
			$last = count( $messages ) - 1;
			if ( $last >= 0 && $messages[ $last ][0] === $role ) {
				$messages[ $last ][1] .= "\n\n" . $text; // Roles must alternate.
			} elseif ( $last >= 0 || 'user' === $role ) {
				$messages[] = array( $role, $text );
			}
		}
		if ( ! $messages || 'user' !== $messages[ count( $messages ) - 1 ][0] ) {
			$messages[] = array( 'user', '.' );
		}
		$schema = null;
		$rf     = isset( $body['response_format'] ) ? (array) $body['response_format'] : array();
		if ( isset( $rf['type'] ) && 'json_schema' === $rf['type'] && ! empty( $rf['json_schema']['schema'] ) ) {
			$schema = self::schema( (array) $rf['json_schema']['schema'] );
		}
		$json   = null !== $schema || ( isset( $rf['type'] ) && 'json_object' === $rf['type'] );
		$result = self::wp_generate( $messages, $system, $schema, $json, $body, $timeout );
		if ( is_wp_error( $result ) && $json && ! self::wp_supported( $schema ) ) {
			// No connected model takes a JSON schema: describe it in the instructions instead.
			$system[] = 'Reply with one JSON object only, no other text and no code fences.' . ( null !== $schema ? ' It must match this JSON schema: ' . wp_json_encode( $schema ) : '' );
			$result   = self::wp_generate( $messages, $system, null, false, $body, $timeout );
		}
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 500;
			return array(
				'code'    => 200 === $code ? 500 : $code,
				'message' => $result->get_error_message(),
				'data'    => array( 'error' => array( 'message' => $result->get_error_message() ) ),
			);
		}
		try {
			$candidates = $result->getCandidates();
			$finish     = $candidates ? $candidates[0]->getFinishReason() : null;
			$usage      = $result->getTokenUsage();
			$model      = $result->getModelMetadata()->getId();
			self::wp_remember(
				array(
					'ready'   => true,
					'company' => $result->getProviderMetadata()->getName(),
					'model'   => $model,
				)
			);
			$reason = null !== $finish && $finish->isContentFilter() ? 'content_filter' : ( null !== $finish && $finish->isLength() ? 'length' : 'stop' );
			$text   = 'content_filter' === $reason ? '' : self::unfence( $result->toText() );
			return array(
				'code'    => 200,
				'message' => '',
				'data'    => array(
					'model'   => $model,
					'choices' => array(
						array(
							'message'       => array(
								'role'    => 'assistant',
								'content' => $text,
							),
							'finish_reason' => $reason,
						),
					),
					'usage'   => array(
						'prompt_tokens'     => $usage->getPromptTokens(),
						'completion_tokens' => $usage->getCompletionTokens(),
					),
				),
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'viks_wp_ai', $e->getMessage() );
		}
	}

	/**
	 * One request to the WordPress AI Client.
	 *
	 * @param array      $messages [ role (user|model), text ].
	 * @param string[]   $system   System instructions.
	 * @param array|null $schema   JSON schema of the answer.
	 * @param bool       $json     JSON answer.
	 * @param array      $body     OpenAI-shaped body (max_completion_tokens).
	 * @param int        $timeout  Seconds.
	 * @return \WordPress\AiClient\Results\DTO\GenerativeAiResult|\WP_Error
	 */
	private static function wp_generate( array $messages, array $system, $schema, $json, array $body, $timeout ) {
		try {
			$list = array();
			foreach ( $messages as $m ) {
				$parts  = array( new \WordPress\AiClient\Messages\DTO\MessagePart( $m[1] ) );
				$list[] = 'model' === $m[0] ? new \WordPress\AiClient\Messages\DTO\ModelMessage( $parts ) : new \WordPress\AiClient\Messages\DTO\UserMessage( $parts );
			}
			$b = wp_ai_client_prompt( $list )
				// Models may think before they answer and the thinking can count against the limit.
				->using_max_tokens( max( 2048, isset( $body['max_completion_tokens'] ) ? (int) $body['max_completion_tokens'] : 4096 ) )
				->using_request_options( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::fromArray( array( 'timeout' => (float) $timeout ) ) );
			if ( $system ) {
				$b = $b->using_system_instruction( implode( "\n\n", $system ) );
			}
			if ( $json ) {
				$b = $b->as_json_response( $schema );
			}
			/**
			 * Filter the WordPress AI Client prompt, e.g. ->using_model_preference( … ).
			 *
			 * @param \WP_AI_Client_Prompt_Builder $b    Prompt builder.
			 * @param array                        $body The OpenAI-shaped body it came from.
			 */
			$b = apply_filters( 'viks_am_wp_ai_prompt', $b, $body );
			return $b->generate_text_result();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'viks_wp_ai', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * Whether a connected model can answer in JSON with this schema.
	 *
	 * @param array|null $schema JSON schema.
	 * @return bool
	 */
	private static function wp_supported( $schema ) {
		return true === wp_ai_client_prompt( 'OK' )->as_json_response( $schema )->is_supported_for_text_generation();
	}

	/**
	 * Text without a Markdown code fence around it.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function unfence( $text ) {
		return preg_match( '/^\s*```[a-z]*\s*(.*?)\s*```\s*$/si', (string) $text, $m ) ? $m[1] : (string) $text;
	}

	/**
	 * Model IDs the saved key can use.
	 *
	 * @return array|\WP_Error
	 */
	public static function list_models() {
		if ( self::is_wp() ) {
			return array(); // WordPress chooses the model.
		}
		$res = wp_remote_get(
			self::url( '/models' ),
			array(
				'timeout' => 20,
				'headers' => self::headers(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || empty( $data['data'] ) ) {
			return new \WP_Error( 'viks_models', isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
		}
		$ids = array();
		foreach ( $data['data'] as $m ) {
			if ( ! empty( $m['id'] ) ) {
				$ids[] = (string) $m['id'];
			}
		}
		return $ids;
	}

	/**
	 * Plain explanation of an API error.
	 *
	 * @param int    $code    HTTP code.
	 * @param string $message API message.
	 * @return string
	 */
	public static function explain( $code, $message ) {
		if ( self::is_wp() ) {
			return in_array( (int) $code, array( 401, 402, 403 ), true )
				? __( 'The AI provider refused the request. Check its key in Settings → Connectors.', 'vicsor-viks' ) . ( '' !== $message ? ' (' . $message . ')' : '' )
				: ( '' !== $message ? $message : 'HTTP ' . (int) $code );
		}
		$claude = self::is_claude();
		$tail   = '' !== $message ? ' (' . $message . ')' : '';
		switch ( (int) $code ) {
			case 401:
				return $claude
					? __( 'The API key was rejected. Create a new key at platform.claude.com → API keys and paste it here.', 'vicsor-viks' )
					: __( 'The API key was rejected. Create a new key at platform.openai.com → API keys and paste it here.', 'vicsor-viks' );
			case 402:
			case 403:
				return ( $claude
					? __( 'Claude refused the key: check Billing and the key permissions at platform.claude.com.', 'vicsor-viks' )
					: __( 'OpenAI refused the key: check Billing and the key permissions at platform.openai.com.', 'vicsor-viks' ) ) . $tail;
			case 404:
				return __( 'This model is not available for your key. Pick another model.', 'vicsor-viks' ) . $tail;
			case 429:
				return ( $claude
					? __( 'Claude refused: rate limit or no credit left. Check Billing at platform.claude.com.', 'vicsor-viks' )
					: __( 'OpenAI refused: rate limit or no credit left. Check Billing at platform.openai.com.', 'vicsor-viks' ) ) . $tail;
			case 500:
			case 502:
			case 503:
			case 529:
				/* translators: %s: AI provider. */
				return sprintf( __( '%s is busy or unavailable right now. Try again in a few minutes.', 'vicsor-viks' ), self::name() ) . $tail;
		}
		return '' !== $message ? $message : 'HTTP ' . (int) $code;
	}
}
