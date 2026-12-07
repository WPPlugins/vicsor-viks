<?php
/**
 * Admin screen "Conversations": every visitor who wrote to Viks, and the full chat with the page and the
 * scroll position of each message. The limit of a visitor can be renewed by hand.
 *
 * @package ViksAI
 */

namespace ViksAI;

defined( 'ABSPATH' ) || exit;

/**
 * Conversations screen.
 */
final class Conversations {

	/**
	 * Render list or one conversation.
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$id   = isset( $_GET['session'] ) ? absint( $_GET['session'] ) : 0;
		$done = isset( $_GET['viks_done'] ) ? sanitize_key( wp_unslash( $_GET['viks_done'] ) ) : '';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		if ( 'reset' === $done ) {
			echo '<div class="viks-ui-toast" role="status">' . esc_html__( '✓ The limit was renewed', 'vicsor-viks' ) . '</div>';
		} elseif ( 'deleted' === $done ) {
			echo '<div class="viks-ui-toast" role="status">' . esc_html__( '✓ The conversation is deleted.', 'vicsor-viks' ) . '</div>';
		}
		if ( ! Settings::get( 'log_chats' ) ) {
			echo '<p class="viks-ui-alert viks-ui-alert--info">' . esc_html__( 'Saving conversations is off (Limits & privacy), so new chats are not stored.', 'vicsor-viks' ) . '</p>';
		}
		if ( $id ) {
			self::single( $id );
		} else {
			self::table( $page );
		}
	}

	/**
	 * "5 min ago" + the date.
	 *
	 * @param string $gmt MySQL GMT datetime.
	 * @return string HTML-safe.
	 */
	private static function when( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		/* translators: %s: human time difference. */
		$ago = sprintf( __( '%s ago', 'vicsor-viks' ), human_time_diff( $ts, time() ) );
		return '<span title="' . esc_attr( get_date_from_gmt( $gmt, 'd.m.Y H:i' ) ) . '">' . esc_html( $ago ) . '</span>';
	}

	/**
	 * Browser · OS from a user agent.
	 *
	 * @param string $ua User agent.
	 * @return string
	 */
	private static function device( $ua ) {
		$b = 'Browser';
		foreach ( array( 'Edg/' => 'Edge', 'OPR/' => 'Opera', 'YaBrowser' => 'Yandex', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari' ) as $needle => $name ) {
			if ( false !== strpos( $ua, $needle ) ) {
				$b = $name;
				break;
			}
		}
		$o = '';
		foreach ( array( 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Mac OS X' => 'macOS', 'Windows' => 'Windows', 'Linux' => 'Linux' ) as $needle => $name ) {
			if ( false !== strpos( $ua, $needle ) ) {
				$o = $name;
				break;
			}
		}
		return trim( $b . ( $o ? ' · ' . $o : '' ) );
	}

	/**
	 * Path of a URL for display.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path( $url ) {
		$p = (string) wp_parse_url( $url, PHP_URL_PATH );
		$q = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $p ? '/' : rawurldecode( $p ) ) . ( '' !== $q ? '?' . $q : '' );
	}

	/**
	 * Limit pill for a session.
	 *
	 * @param object $s Session.
	 * @return string HTML.
	 */
	private static function limit_pill( $s ) {
		$limit = (int) Settings::get( 'session_limit' );
		if ( $limit <= 0 ) {
			return '<span class="viks-ui-tag">' . esc_html( (string) (int) $s->used ) . '</span>';
		}
		$out = (int) $s->used >= $limit;
		return '<span class="viks-ui-tag' . ( $out ? ' viks-ui-tag--danger' : '' ) . '">' . esc_html( (int) $s->used . ' / ' . $limit ) . ( $out ? ' · ' . esc_html__( 'limit reached', 'vicsor-viks' ) : '' ) . '</span>';
	}

	/**
	 * List of visitors.
	 *
	 * @param int $page Page.
	 */
	private static function table( $page ) {
		$per             = 20;
		list( $rows, $total ) = Store::sessions( $page, $per );
		$firsts          = Store::first_questions( wp_list_pluck( $rows, 'id' ) );
		$langs           = Lang::languages();
		echo '<section class="viks-ui-card"><header class="viks-ui-card__head"><span class="viks-ui-card__icon dashicons dashicons-format-chat" aria-hidden="true"></span><div><h2>' . esc_html__( 'Conversations', 'vicsor-viks' ) . '</h2><p class="viks-ui-lead">';
		/* translators: %d: number of visitors. */
		echo esc_html( sprintf( _n( '%d visitor wrote to Viks.', '%d visitors wrote to Viks.', $total, 'vicsor-viks' ), $total ) );
		echo ' ' . esc_html__( 'Newest activity first. Open a chat to see every message with its page and scroll position.', 'vicsor-viks' ) . '</p></div></header>';

		if ( ! $rows ) {
			echo '<div class="viks-ui-rules__empty">' . esc_html__( 'No conversations yet. They appear here as soon as a visitor writes to Viks.', 'vicsor-viks' ) . '</div></section>';
			return;
		}
		echo '<div class="viks-ui-convs">';
		foreach ( $rows as $s ) {
			$url   = add_query_arg( 'session', (int) $s->id, Admin::url( 'conversations' ) );
			$first = isset( $firsts[ (int) $s->id ] ) ? $firsts[ (int) $s->id ] : '';
			$lang  = $s->lang && isset( $langs[ $s->lang ]['flag'] ) && $langs[ $s->lang ]['flag'] ? '<img class="viks-ui-flag-sm" src="' . esc_url( $langs[ $s->lang ]['flag'] ) . '" alt="' . esc_attr( $s->lang ) . '">' : '';
			printf(
				'<a class="viks-ui-conv" href="%1$s"><span class="viks-ui-conv__q">%2$s%3$s</span><span class="viks-ui-conv__meta">%4$s · %5$s · %6$s</span><span class="viks-ui-conv__side">%7$s<span class="viks-ui-conv__when">%8$s</span></span></a>',
				esc_url( $url ),
				wp_kses( $lang, Admin::allowed_html() ),
				esc_html( '' !== $first ? SiteMap::excerpt( $first, 110 ) : '—' ),
				/* translators: %d: number of messages. */
				esc_html( sprintf( _n( '%d message', '%d messages', (int) $s->messages, 'vicsor-viks' ), (int) $s->messages ) ),
				esc_html( self::path( $s->first_page ) ),
				esc_html( self::device( $s->ua ) ),
				wp_kses( self::limit_pill( $s ), Admin::allowed_html() ),
				wp_kses( self::when( $s->updated ), Admin::allowed_html() )
			);
		}
		echo '</div>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<nav class="viks-ui-pager">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				printf( '<a class="viks-ui-tab%1$s" href="%2$s">%3$d</a>', $i === $page ? ' is-active' : '', esc_url( add_query_arg( 'paged', $i, Admin::url( 'conversations' ) ) ), (int) $i );
			}
			echo '</nav>';
		}
		echo '</section>';
	}

	/**
	 * One conversation.
	 *
	 * @param int $id Session ID.
	 */
	private static function single( $id ) {
		$s = Store::get( $id );
		echo '<p><a class="viks-ui-link" href="' . esc_url( Admin::url( 'conversations' ) ) . '">← ' . esc_html__( 'All conversations', 'vicsor-viks' ) . '</a></p>';
		if ( ! $s ) {
			echo '<div class="viks-ui-card">' . esc_html__( 'This conversation does not exist.', 'vicsor-viks' ) . '</div>';
			return;
		}
		$limit   = (int) Settings::get( 'session_limit' );
		$days    = (int) Settings::get( 'limit_reset_days' );
		$journey = json_decode( (string) $s->journey, true );
		$langs   = Lang::languages();
		?>
		<section class="viks-ui-card viks-ui-convhead">
			<div class="viks-ui-convhead__facts">
				<div><small><?php esc_html_e( 'First message', 'vicsor-viks' ); ?></small><b><?php echo esc_html( get_date_from_gmt( $s->created, 'd.m.Y H:i' ) ); ?></b></div>
				<div><small><?php esc_html_e( 'Last activity', 'vicsor-viks' ); ?></small><b><?php echo wp_kses( self::when( $s->updated ), Admin::allowed_html() ); ?></b></div>
				<div><small><?php esc_html_e( 'Messages', 'vicsor-viks' ); ?></small><b><?php echo esc_html( (string) (int) $s->messages ); ?></b></div>
				<div><small><?php esc_html_e( 'Device', 'vicsor-viks' ); ?></small><b><?php echo esc_html( self::device( $s->ua ) ); ?></b></div>
				<?php
				$account = ! empty( $s->user_id ) ? get_user_by( 'id', (int) $s->user_id ) : null;
				if ( $account ) :
					/**
					 * Filter the link of a signed-in visitor's account on the conversation screen (an add-on may link its customer card).
					 *
					 * @param string   $url  URL.
					 * @param \WP_User $user User.
					 */
					$account_url = (string) apply_filters( 'viks_am_account_url', get_edit_user_link( $account->ID ), $account );
					?>
					<div><small><?php esc_html_e( 'Account', 'vicsor-viks' ); ?></small><b><a href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html( $account->user_email ); ?></a></b></div>
				<?php endif; ?>
				<?php if ( $s->lang ) : ?>
					<div><small><?php esc_html_e( 'Language', 'vicsor-viks' ); ?></small><b><?php echo esc_html( isset( $langs[ $s->lang ] ) ? $langs[ $s->lang ]['name'] : $s->lang ); ?></b></div>
				<?php endif; ?>
			</div>
			<div class="viks-ui-convhead__limit">
				<small><?php esc_html_e( 'Message limit', 'vicsor-viks' ); ?></small>
				<div><?php echo wp_kses( self::limit_pill( $s ), Admin::allowed_html() ); ?></div>
				<?php if ( $limit > 0 ) : ?>
					<div class="viks-ui-meter"><span style="width:<?php echo esc_attr( (string) min( 100, round( 100 * (int) $s->used / $limit ) ) ); ?>%"></span></div>
					<p class="viks-ui-help">
						<?php
						if ( $days > 0 && (int) $s->used > 0 ) {
							$at = strtotime( $s->period_start . ' UTC' ) + $days * DAY_IN_SECONDS;
							/* translators: %s: date. */
							echo esc_html( sprintf( __( 'Renews by itself on %s.', 'vicsor-viks' ), wp_date( 'd.m.Y H:i', $at ) ) );
						}
						if ( (int) $s->resets ) {
							/* translators: %d: times. */
							echo ' ' . esc_html( sprintf( _n( 'Renewed by hand %d time.', 'Renewed by hand %d times.', (int) $s->resets, 'vicsor-viks' ), (int) $s->resets ) );
						}
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="viks_am_session">
						<input type="hidden" name="session" value="<?php echo esc_attr( (string) (int) $s->id ); ?>">
						<?php wp_nonce_field( 'viks_am_session_' . (int) $s->id ); ?>
						<button type="submit" class="viks-ui-btn viks-ui-btn--primary"<?php disabled( 0, (int) $s->used ); ?>><?php esc_html_e( 'Renew the limit now', 'vicsor-viks' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this conversation and all its messages? This cannot be undone.', 'vicsor-viks' ) ); ?>')">
				<input type="hidden" name="action" value="viks_am_session">
				<input type="hidden" name="do" value="delete">
				<input type="hidden" name="session" value="<?php echo esc_attr( (string) (int) $s->id ); ?>">
				<?php wp_nonce_field( 'viks_am_session_' . (int) $s->id ); ?>
				<p><button type="submit" class="viks-ui-btn viks-ui-btn--ghost"><?php esc_html_e( 'Delete this conversation', 'vicsor-viks' ); ?></button></p>
			</form>
		</section>

		<?php if ( is_array( $journey ) && $journey ) : ?>
			<section class="viks-ui-card">
				<header class="viks-ui-card__head"><span class="viks-ui-card__icon dashicons dashicons-location" aria-hidden="true"></span><div><h2><?php esc_html_e( 'Pages of the last visit', 'vicsor-viks' ); ?></h2></div></header>
				<ol class="viks-ui-journey">
					<?php foreach ( $journey as $j ) : ?>
						<li><a href="<?php echo esc_url( home_url( $j['path'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $j['title'] ? $j['title'] : $j['path'] ); ?></a> <span><?php echo esc_html( rawurldecode( $j['path'] ) ); ?></span></li>
					<?php endforeach; ?>
				</ol>
			</section>
		<?php endif; ?>

		<section class="viks-ui-card">
			<header class="viks-ui-card__head"><span class="viks-ui-card__icon dashicons dashicons-format-chat" aria-hidden="true"></span><div><h2><?php esc_html_e( 'Chat', 'vicsor-viks' ); ?></h2><p class="viks-ui-lead"><?php esc_html_e( 'Under each visitor message: the page, where on the page they were (the bar is the page, the orange part is the screen) and the block they were reading.', 'vicsor-viks' ); ?></p></div></header>
			<div class="viks-ui-chat">
			<?php
			$labels = array(
				'ai'      => 'AI',
				'offline' => __( 'offline', 'vicsor-viks' ),
				'limit'   => __( 'limit reached', 'vicsor-viks' ),
				'hint'    => __( 'hint', 'vicsor-viks' ),
				'offer'   => __( 'button', 'vicsor-viks' ),
			);
			foreach ( Store::messages( $id ) as $m ) {
				$user = 'user' === $m->role;
				echo '<div class="viks-ui-msg ' . ( $user ? 'is-user' : 'is-bot' ) . '">';
				echo '<div class="viks-ui-msg__bubble">' . nl2br( esc_html( $m->text ) ) . '</div>';
				echo '<div class="viks-ui-msg__meta"><span>' . esc_html( get_date_from_gmt( $m->created, 'd.m H:i' ) ) . '</span>';
				if ( ! $user && isset( $labels[ $m->source ] ) ) {
					echo '<span class="viks-ui-tag' . ( 'limit' === $m->source ? ' viks-ui-tag--danger' : ( 'ai' === $m->source ? ' viks-ui-tag--ai' : '' ) ) . '">' . esc_html( $labels[ $m->source ] ) . '</span>';
				}
				echo '</div>';
				if ( $user && $m->page_url ) {
					$doc  = max( 1, (int) $m->doc_h );
					$top  = min( 100, round( 100 * (int) $m->scroll_y / $doc, 1 ) );
					$size = max( 2, min( 100 - $top, round( 100 * (int) $m->view_h / $doc, 1 ) ) );
					echo '<div class="viks-ui-msg__where">';
					echo '<a href="' . esc_url( $m->page_url . '#viks-y=' . (int) $m->scroll_y ) . '" target="_blank" rel="noopener" title="' . esc_attr__( 'Open the page at this scroll position', 'vicsor-viks' ) . '">📄 ' . esc_html( '' !== $m->page_title ? $m->page_title : self::path( $m->page_url ) ) . '</a> <code>' . esc_html( self::path( $m->page_url ) ) . '</code>';
					echo '<div class="viks-ui-scroll"><div class="viks-ui-scroll__bar"><span style="left:' . esc_attr( (string) $top ) . '%;width:' . esc_attr( (string) $size ) . '%"></span></div><span class="viks-ui-scroll__txt">';
					/* translators: 1: percent, 2: px from the top, 3: page height px. */
					echo esc_html( sprintf( __( '↧ %1$d%% of the page · %2$s px from the top of %3$s px', 'vicsor-viks' ), (int) $m->scroll_pct, number_format_i18n( (int) $m->scroll_y ), number_format_i18n( (int) $m->doc_h ) ) );
					echo '</span></div>';
					if ( '' !== $m->reading ) {
						echo '<blockquote class="viks-ui-reading"><small>' . esc_html__( 'Was reading:', 'vicsor-viks' ) . '</small> ' . esc_html( SiteMap::excerpt( $m->reading, 260 ) ) . '</blockquote>';
					}
					echo '</div>';
				}
				echo '</div>';
			}
			?>
			</div>
		</section>
		<?php
	}
}
