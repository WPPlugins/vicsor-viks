<?php
/**
 * Conversations: one row per visitor (a browser, identified by a random ID kept in localStorage) and one row
 * per message, with the page and the scroll position the visitor was at. Conversations are never deleted
 * automatically.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * DB storage.
 */
final class Store {

	const DB_VERSION = 2;

	/**
	 * Table names.
	 *
	 * @return array [sessions, messages]
	 */
	public static function tables() {
		global $wpdb;
		return array( $wpdb->prefix . 'viksam_sessions', $wpdb->prefix . 'viksam_messages' );
	}

	/**
	 * Install/upgrade on load (the plugin may be updated without re-activation).
	 */
	public static function hooks() {
		if ( (int) get_option( 'viks_am_db', 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create / upgrade tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		list( $s, $m ) = self::tables();
		$charset       = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$s} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sid char(32) NOT NULL,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				lang varchar(12) NOT NULL DEFAULT '',
				ua varchar(190) NOT NULL DEFAULT '',
				first_page varchar(255) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				journey text NULL,
				messages int(10) unsigned NOT NULL DEFAULT 0,
				used int(10) unsigned NOT NULL DEFAULT 0,
				period_start datetime NOT NULL,
				resets int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY sid (sid),
				KEY updated (updated),
				KEY user_id (user_id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$m} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id bigint(20) unsigned NOT NULL,
				created datetime NOT NULL,
				role varchar(12) NOT NULL DEFAULT 'user',
				source varchar(12) NOT NULL DEFAULT '',
				text text NOT NULL,
				page_url varchar(255) NOT NULL DEFAULT '',
				page_title varchar(190) NOT NULL DEFAULT '',
				scroll_y int(10) unsigned NOT NULL DEFAULT 0,
				scroll_pct tinyint(3) unsigned NOT NULL DEFAULT 0,
				doc_h int(10) unsigned NOT NULL DEFAULT 0,
				view_h int(10) unsigned NOT NULL DEFAULT 0,
				reading varchar(600) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY session_id (session_id)
			) {$charset};"
		);
		update_option( 'viks_am_db', self::DB_VERSION, false );
	}

	/**
	 * Drop everything (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		foreach ( self::tables() as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall of the plugin's own tables.
		}
		delete_option( 'viks_am_db' );
	}

	/**
	 * Find or create the session row and refresh its metadata.
	 *
	 * @param array $req Sanitized request.
	 * @return object|null Session row.
	 */
	public static function session( array $req ) {
		global $wpdb;
		if ( '' === $req['sid'] ) {
			return null;
		}
		list( $s ) = self::tables();
		$now       = current_time( 'mysql', true );
		$journey   = wp_json_encode( $req['journey'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$row       = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE sid = %s', $s, $req['sid'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
		if ( ! $row ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 190 ) : '';
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$s,
				array(
					'sid'          => $req['sid'],
					'period_start' => $now,
					'created'    => $now,
					'updated'    => $now,
					'lang'       => $req['lang'],
					'ua'         => $ua,
					'first_page' => substr( $req['page']['url'], 0, 255 ),
					'journey'    => $journey,
				)
			);
			return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE sid = %s', $s, $req['sid'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
		}
		$wpdb->update( $s, array( 'updated' => $now, 'journey' => $journey ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// The message limit renews by itself every N days (setting "limit_reset_days", 0 = never).
		$days = (int) Settings::get( 'limit_reset_days' );
		if ( $days > 0 && (int) $row->used > 0 && strtotime( $row->period_start . ' UTC' ) <= time() - $days * DAY_IN_SECONDS ) {
			$wpdb->update( $s, array( 'used' => 0, 'period_start' => $now ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row->used         = 0;
			$row->period_start = $now;
		}
		return $row;
	}

	/**
	 * Count one visitor message towards the session limit.
	 *
	 * @param object $session Row.
	 */
	public static function use_one( $session ) {
		global $wpdb;
		list( $s ) = self::tables();
		// A new period starts with the first counted message, so "every 7 days" means 7 days after it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET period_start = IF(used = 0, %s, period_start), used = used + 1 WHERE id = %d', $s, current_time( 'mysql', true ), $session->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Save a message (only when conversation logging is on).
	 *
	 * @param object|null $session Row.
	 * @param string      $role    user|assistant.
	 * @param string      $text    Text.
	 * @param string      $source  chat|ai|offline|limit|hint, or an add-on's own kind (e.g. offer).
	 * @param array       $page    Page data from the request.
	 */
	public static function log( $session, $role, $text, $source, array $page ) {
		global $wpdb;
		if ( ! $session || ! Settings::get( 'log_chats' ) || '' === trim( (string) $text ) ) {
			return;
		}
		list( $s, $m ) = self::tables();
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$m,
			array(
				'session_id' => (int) $session->id,
				'created'    => current_time( 'mysql', true ),
				'role'       => $role,
				'source'     => mb_substr( (string) $source, 0, 12 ),
				'text'       => $text,
				// Cut by characters, not bytes: a cut inside a multi-byte character makes wpdb refuse the whole row.
				'page_url'   => mb_substr( (string) $page['url'], 0, 255 ),
				'page_title' => mb_substr( (string) $page['title'], 0, 190 ),
				'scroll_y'   => $page['scroll_y'],
				'scroll_pct' => $page['scroll_pct'],
				'doc_h'      => $page['doc_h'],
				'view_h'     => $page['view_h'],
				'reading'    => mb_substr( (string) $page['reading'], 0, 600 ),
			)
		);
		if ( ! $saved ) {
			return; // Not stored: the message counter must match the conversation.
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET messages = messages + 1 WHERE id = %d', $s, $session->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Sessions page.
	 *
	 * @param int $page     1-based.
	 * @param int $per_page Per page.
	 * @return array [rows, total]
	 */
	public static function sessions( $page = 1, $per_page = 20 ) {
		global $wpdb;
		list( $s ) = self::tables();
		$total     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE messages > 0', $s ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
		$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE messages > 0 ORDER BY updated DESC LIMIT %d OFFSET %d', $s, $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
		return array( (array) $rows, $total );
	}

	/**
	 * First visitor question of each session (for the list).
	 *
	 * @param array $ids Session IDs.
	 * @return array id => text
	 */
	public static function first_questions( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		list( , $m ) = self::tables();
		$ids         = array_values( array_map( 'absint', $ids ) );
		$marks       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Own table; $marks is a list of %d placeholders, one per ID.
		$rows        = $wpdb->get_results( $wpdb->prepare( "SELECT session_id, text FROM %i WHERE id IN (SELECT MIN(id) FROM %i WHERE role = 'user' AND session_id IN ({$marks}) GROUP BY session_id)", array_merge( array( $m, $m ), $ids ) ) );
		$out         = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->session_id ] = $r->text;
		}
		return $out;
	}

	/**
	 * One session.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		list( $s ) = self::tables();
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $s, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Session by its browser ID (the visitor ID of the analytics is the same value).
	 *
	 * @param string $sid ID.
	 * @return object|null
	 */
	public static function find_by_sid( $sid ) {
		global $wpdb;
		list( $s ) = self::tables();
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE sid = %s', $s, $sid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Whether the visitor wrote at least one message in a session.
	 *
	 * @param int $id Session ID.
	 * @return bool
	 */
	public static function has_visitor_message( $id ) {
		global $wpdb;
		list( , $m ) = self::tables();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE session_id = %d AND role = 'user' LIMIT 1", $m, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Messages of a session.
	 *
	 * @param int $id Session ID.
	 * @return array
	 */
	public static function messages( $id ) {
		global $wpdb;
		list( , $m ) = self::tables();
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE session_id = %d ORDER BY id ASC', $m, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Link a conversation to a WordPress account (an add-on that recognises signed-in visitors).
	 *
	 * @param object|null $session Session row.
	 * @param int         $user_id User.
	 */
	public static function link_user( $session, $user_id ) {
		global $wpdb;
		if ( ! $session || ! $user_id || (int) ( isset( $session->user_id ) ? $session->user_id : 0 ) === (int) $user_id ) {
			return;
		}
		list( $s ) = self::tables();
		$wpdb->update( $s, array( 'user_id' => (int) $user_id ), array( 'id' => (int) $session->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session->user_id = (int) $user_id;
	}

	/**
	 * Conversations of a WordPress account, newest first.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public static function sessions_of( $user_id ) {
		global $wpdb;
		list( $s ) = self::tables();
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY updated DESC LIMIT 50', $s, (int) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}

	/**
	 * Delete a conversation with all its messages (admin, on request of the visitor).
	 *
	 * @param int $id Session ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		list( $s, $m ) = self::tables();
		$row = self::get( $id );
		$wpdb->delete( $m, array( 'session_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $s, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		/**
		 * Fires after a conversation was deleted (add-ons delete their data of this visitor).
		 *
		 * @param int    $id  Session ID.
		 * @param string $sid The visitor's browser ID ('' if unknown).
		 */
		do_action( 'viks_am_session_deleted', (int) $id, $row ? (string) $row->sid : '' );
	}

	/**
	 * Give the session a fresh limit.
	 *
	 * @param int $id Session ID.
	 */
	public static function reset_limit( $id ) {
		global $wpdb;
		list( $s ) = self::tables();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = 0, period_start = %s, resets = resets + 1 WHERE id = %d', $s, current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}



	/**
	 * Sessions active in the last N days (overview).
	 *
	 * @param int $days Days.
	 * @return int
	 */
	public static function count_recent( $days = 7 ) {
		global $wpdb;
		list( $s ) = self::tables();
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE messages > 0 AND updated >= %s', $s, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables of the plugin.
	}
}
