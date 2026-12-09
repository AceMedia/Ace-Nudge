<?php
/**
 * Everything that sends: game alerts, batched category alerts and the email digest.
 *
 * Scores are read from the snapshot Ace Sports Feed already cached, so following a game adds
 * no outbound calls. Sites can hold back promotional wording on posts with ace_nudge_promo_pattern.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Ace_Nudge_Dispatch {
	const BATCH_HOOK = 'ace_nudge_hourly';
	const LIVE_HOOK  = 'ace_nudge_minute';
	const MAIL_HOOK  = 'ace_nudge_digest';

	/** The title of a selection list notification. A site names its own list through ace_nudge_slip_title. */
	public static function slip_title() {
		return (string) apply_filters( 'ace_nudge_slip_title', 'Your selections' );
	}

	public static function boot() {
		add_filter( 'cron_schedules', function ( $s ) {
			$s['ace_nudge_minute'] = array( 'interval' => MINUTE_IN_SECONDS, 'display' => 'Every minute (Ace Notifications)' );
			return $s;
		} );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::LIVE_HOOK, array( __CLASS__, 'run_live' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ) );
		add_action( self::MAIL_HOOK, array( __CLASS__, 'run_digest' ) );
		add_action( 'post_updated', array( __CLASS__, 'note_update' ), 10, 3 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'note_product_change' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::LIVE_HOOK ) ) { wp_schedule_event( time() + 60, 'ace_nudge_minute', self::LIVE_HOOK ); }
		if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) { wp_schedule_event( time() + 300, 'hourly', self::BATCH_HOOK ); }
		if ( ! wp_next_scheduled( self::MAIL_HOOK ) ) { self::schedule_digest(); }
	}

	/**
	 * The digest goes at 08:00 site time. A daily interval drifts an hour when the clocks change, so each
	 * run books the next 08:00 itself instead of repeating every 86,400 seconds.
	 */
	public static function schedule_digest() {
		wp_schedule_single_event( ( new DateTimeImmutable( 'tomorrow 08:00', wp_timezone() ) )->getTimestamp(), self::MAIL_HOOK );
	}

	/** Every event this plugin books, for deactivation and for a site that switches NUDGE off. */
	public static function unschedule() {
		foreach ( array( self::LIVE_HOOK, self::BATCH_HOOK, self::MAIL_HOOK ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Cron can start the next run while a slow one is still sending, and both would send the same alert.
	 * add_option fails when the row exists, which makes it a lock that works without an object cache.
	 */
	private static function lock( $name, $ttl = 600 ) {
		$key = 'ace_nudge_lock_' . $name;
		if ( add_option( $key, time() + $ttl, '', false ) ) {
			return true;
		}
		wp_cache_delete( $key, 'options' );
		if ( (int) get_option( $key ) < time() ) {
			delete_option( $key );
			return (bool) add_option( $key, time() + $ttl, '', false );
		}
		return false;
	}

	private static function unlock( $name ) {
		delete_option( 'ace_nudge_lock_' . $name );
	}

	public static function run_live() {
		if ( self::lock( 'live' ) ) {
			try {
				self::fixtures_tick();
				self::slips_tick();
				self::slip_prices_tick();
			} finally {
				self::unlock( 'live' );
			}
		}
	}

	public static function run_batch() {
		if ( self::lock( 'batch', 1800 ) ) {
			try {
				self::tips_tick();
				self::category_batch();
			} finally {
				self::unlock( 'batch' );
			}
		}
	}

	public static function run_digest() {
		if ( self::lock( 'digest', 3600 ) ) {
			try {
				self::digest();
			} finally {
				self::unlock( 'digest' );
				// Replace whatever the next run was booked as (an older install repeats daily) with the next 08:00.
				wp_clear_scheduled_hook( self::MAIL_HOOK );
				self::schedule_digest();
			}
		}
	}

	/** The site's day, as the daily cap counts it (it used to follow UTC while quiet hours followed the clock). */
	public static function today() {
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );
	}

	/**
	 * A push link names the post it is about (ref=nudge-ID), so opening it marks that notification read.
	 * ref is a tracking parameter the page cache already leaves out of its keys, and the browser takes
	 * it off the address as soon as the page loads.
	 */
	public static function opened( $url, $post_id ) {
		return $post_id ? add_query_arg( 'ref', 'nudge-' . (int) $post_id, $url ) : $url;
	}

	public static function is_promotional( $text ) {
		$pattern = (string) apply_filters( 'ace_nudge_promo_pattern', '' );
		return '' !== $pattern && preg_match( $pattern, $text );
	}

	public static function email_allowed( $email ) {
		if ( 'on' === ace_nudge_mode() ) {
			return true;
		}
		$allowed = defined( 'ACE_NUDGE_TEST_EMAILS' ) ? (array) ACE_NUDGE_TEST_EMAILS : array();
		return in_array( strtolower( $email ), array_map( 'strtolower', $allowed ), true );
	}

	public static function deliver( $sub, array $message, $urgency = 'normal' ) {
		$status = Ace_Nudge_Push::send( $sub, $message, $urgency );
		if ( $status >= 200 && $status < 300 ) {
			self::count_sent( 'push' );
		}
		if ( 404 === $status || 410 === $status ) {
			Ace_Nudge_Store::withdraw( $sub, 'expired' );
		}
		return $status >= 200 && $status < 300;
	}

	/** Daily send counts for the admin overview. Totals only, kept for 30 days. */
	public static function count_sent( $channel ) {
		$log = (array) get_option( 'ace_nudge_sent', array() );
		$day = gmdate( 'Y-m-d' );
		$log[ $day ][ $channel ] = (int) ( $log[ $day ][ $channel ] ?? 0 ) + 1;
		update_option( 'ace_nudge_sent', array_slice( $log, -30, null, true ), false );
	}

	/**
	 * Selection list reminder, for people who switched it on (site:slipremind): once, fifteen minutes before
	 * the first scheduled event on the slip, with no price projections in it, inside quiet hours and the
	 * daily cap. There is no "still thinking it over?" nudge: a repeated prompt is out.
	 * Slips whose events have all started, or that have not changed for two days, are forgotten
	 * whether or not the reminder is on.
	 */
	public static function slips_tick() {
		global $wpdb;
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$rows    = $wpdb->get_results( "SELECT f.id AS follow_id, f.meta, s.*, (SELECT 1 FROM $follows o WHERE o.subscriber_id = s.id AND o.type = 'site' AND o.object_id = 'slipremind' LIMIT 1) AS wants_reminder
			FROM $follows f JOIN $subs s ON s.id = f.subscriber_id WHERE f.type = 'slip' AND s.channel = 'push' AND s.status = 'active'" );
		$now     = time();
		$today   = self::today();
		$quiet   = self::quiet_now();
		foreach ( $rows as $row ) {
			$meta = json_decode( (string) $row->meta, true );
			if ( ! is_array( $meta ) || empty( $meta['count'] ) ) {
				continue;
			}
			$first = (int) ( $meta['first'] ?? 0 );
			if ( ( $first && $first < $now ) || (int) ( $meta['updated_at'] ?? 0 ) < $now - 2 * DAY_IN_SECONDS ) {
				$wpdb->delete( $follows, array( 'id' => $row->follow_id ), array( '%d' ) );
				continue;
			}
			if ( empty( $row->wants_reminder ) || $quiet || ( $row->sent_day === $today && (int) $row->sent_count >= (int) Ace_Nudge_Settings::get( 'daily_cap' ) ) ) {
				continue;
			}
			$n    = (int) $meta['count'];
			if ( ! empty( $meta['kick_sent'] ) || ! $first || $first - $now > 15 * MINUTE_IN_SECONDS ) {
				continue;
			}
			// Factual only: what starts when and what the slip holds. No potential returns, no "still waiting".
			$what = $n . ' pick' . ( 1 === $n ? '' : 's' ) . ( ! empty( $meta['type'] ) ? ' as a ' . strtolower( (string) $meta['type'] ) : '' );
			$pick = null;
			foreach ( (array) $meta['picks'] as $p ) {
				if ( (int) $p['start'] === $first ) {
					$pick = $p;
					break;
				}
			}
			$when = $pick && ! empty( $pick['event'] ) ? $pick['event'] . ' starts in ' . max( 1, (int) ceil( ( $first - $now ) / MINUTE_IN_SECONDS ) ) . ' minutes' : 'The first event on your slip starts soon';
			$sent = self::deliver( $row, array( 'title' => self::slip_title(), 'body' => $when . '. Your slip has ' . $what . '.', 'url' => $meta['url'] ?? home_url( '/' ), 'tag' => 'slip' ) );
			// Only a reminder that went is marked sent, so a failed one is tried again on the next minute while the window lasts.
			if ( $sent ) {
				$meta['kick_sent'] = $now;
				$wpdb->update( $follows, array( 'meta' => wp_json_encode( $meta ) ), array( 'id' => $row->follow_id ), array( '%s' ), array( '%d' ) );
				$count = $row->sent_day === $today ? (int) $row->sent_count : 0;
				$wpdb->update( $subs, array( 'sent_day' => $today, 'sent_count' => $count + 1, 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );
			}
		}
	}

	/**
	 * Price changes on a slip, for people who switched them on (site:slipprices): every five minutes
	 * each pick's cached price is compared with the one on their slip, and a real move (or a market
	 * closing, or a result) is told once. The site supplies the cache reader (ace_nudge_slip_state);
	 * without one nothing happens. Quiet hours and the daily cap apply.
	 */
	public static function slip_prices_tick() {
		global $wpdb;
		if ( (int) gmdate( 'i' ) % 5 || ! has_filter( 'ace_nudge_slip_state' ) || self::quiet_now() ) {
			return;
		}
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$rows    = $wpdb->get_results( "SELECT f.id AS follow_id, f.meta, s.* FROM $follows f JOIN $subs s ON s.id = f.subscriber_id
			JOIN $follows o ON o.subscriber_id = s.id AND o.type = 'site' AND o.object_id = 'slipprices'
			WHERE f.type = 'slip' AND s.channel = 'push' AND s.status = 'active'" );
		$today   = self::today();
		foreach ( $rows as $row ) {
			$meta  = json_decode( (string) $row->meta, true );
			$picks = is_array( $meta ) ? array_filter( (array) ( $meta['picks'] ?? array() ), fn( $p ) => ! empty( $p['market'] ) && ! empty( $p['sel'] ) ) : array();
			if ( ! $picks || ( $row->sent_day === $today && (int) $row->sent_count >= (int) Ace_Nudge_Settings::get( 'daily_cap' ) ) ) {
				continue;
			}
			$pairs = array();
			foreach ( $picks as $p ) {
				$pairs[ $p['market'] . ':' . $p['sel'] ] = array( $p['market'], $p['sel'] );
			}
			$state = (array) apply_filters( 'ace_nudge_slip_state', array(), $pairs );
			$told  = (array) ( $meta['told'] ?? array() );
			$lines = array();
			foreach ( $picks as $p ) {
				$key = $p['market'] . ':' . $p['sel'];
				$now = (array) ( $state[ $key ] ?? array() );
				$msg = self::slip_change( $p, $now );
				if ( '' === $msg || ( $told[ $key ] ?? '' ) === $msg ) {
					continue;
				}
				$told[ $key ] = $msg;
				$lines[]      = $msg;
			}
			if ( ! $lines ) {
				continue;
			}
			$body = $lines[0] . ( count( $lines ) > 1 ? ' (+' . ( count( $lines ) - 1 ) . ' more)' : '' );
			if ( self::deliver( $row, array( 'title' => self::slip_title(), 'body' => $body, 'url' => $meta['url'] ?? home_url( '/' ), 'tag' => 'slip-prices' ) ) ) {
				// What was told is only remembered once it has gone, so a failed alert is tried again.
				$meta['told'] = $told;
				$wpdb->update( $follows, array( 'meta' => wp_json_encode( $meta ) ), array( 'id' => $row->follow_id ), array( '%s' ), array( '%d' ) );
				$sent = $row->sent_day === $today ? (int) $row->sent_count : 0;
				$wpdb->update( $subs, array( 'sent_day' => $today, 'sent_count' => $sent + 1, 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );
			}
		}
	}

	/** What changed for one pick, in a line, or '' when nothing worth telling has. */
	public static function slip_change( array $pick, array $now ) {
		$name = '' !== (string) ( $pick['runner'] ?? '' ) ? $pick['runner'] : 'A pick';
		$st   = (string) ( $now['state'] ?? 'unknown' );
		if ( 'settled' === $st && in_array( $now['result'] ?? '', array( 'won', 'placed' ), true ) ) {
			return $name . ( 'placed' === $now['result'] ? ' placed' : ' won' );
		}
		if ( 'settled' === $st ) {
			return 'removed' === ( $now['result'] ?? '' ) ? $name . ' is a non-runner' : $name . ' lost';
		}
		if ( in_array( $st, array( 'closed', 'suspended' ), true ) ) {
			return $name . ': market ' . $st;
		}
		$was = (float) ( $pick['dec'] ?? 0 );
		$dec = (float) ( $now['dec'] ?? 0 );
		if ( 'open' === $st && $was > 1 && $dec > 1 && abs( $dec - $was ) / $was >= 0.04 ) {
			return $name . ( $dec > $was ? ' drifted to ' : ' shortened to ' ) . ( '' !== (string) ( $now['frac'] ?? '' ) ? $now['frac'] : $dec );
		}
		return '';
	}

	/**
	 * New tips in what someone follows, for people who switched them on (site:tips): a post published
	 * since the last run with tips in it (the site names them, ace_nudge_post_tips) in a followed sport
	 * or competition, or anywhere for whole-site followers. One alert per run, quiet hours and the
	 * daily cap apply, and only to subscribers who passed the age check to subscribe at all.
	 */
	public static function tips_tick() {
		global $wpdb;
		if ( ! has_filter( 'ace_nudge_post_tips' ) || self::quiet_now() ) {
			return;
		}
		$since = (int) get_option( 'ace_nudge_tips_since', time() - HOUR_IN_SECONDS );
		update_option( 'ace_nudge_tips_since', time(), false );
		$posts = get_posts( array(
			'post_type' => 'post', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 30, 'no_found_rows' => true,
			'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', $since ), 'column' => 'post_date_gmt' ) ),
		) );
		$found = array();
		foreach ( $posts as $p ) {
			$tips = (array) apply_filters( 'ace_nudge_post_tips', array(), $p->ID );
			if ( $tips && ! self::is_promotional( $p->post_title ) ) {
				$found[ $p->ID ] = array( 'post' => $p, 'tip' => $tips[0], 'terms' => array_map( 'intval', (array) wp_get_object_terms( $p->ID, Ace_Nudge_Settings::taxonomies(), array( 'fields' => 'ids' ) ) ) );
			}
		}
		if ( ! $found ) {
			return;
		}
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		self::wide_group_concat();
		$rows    = $wpdb->get_results( "SELECT s.*, GROUP_CONCAT(CONCAT(f.type, ':', f.object_id)) AS wants FROM $subs s JOIN $follows f ON f.subscriber_id = s.id
			WHERE s.channel = 'push' AND s.status = 'active' AND f.type IN ('category','site') GROUP BY s.id HAVING FIND_IN_SET('site:tips', wants)" );
		$today   = self::today();
		foreach ( $rows as $sub ) {
			$sent = $sub->sent_day === $today ? (int) $sub->sent_count : 0;
			if ( $sent >= (int) Ace_Nudge_Settings::get( 'daily_cap' ) ) {
				continue;
			}
			$wants = explode( ',', $sub->wants );
			$all   = in_array( 'site:all', $wants, true );
			$pick  = null;
			foreach ( $found as $id => $f ) {
				if ( $all || array_intersect( array_map( fn( $t ) => 'category:' . $t, $f['terms'] ), $wants ) ) {
					$pick = $f;
					break;
				}
			}
			if ( ! $pick ) {
				continue;
			}
			$tip  = $pick['tip'];
			$body = trim( (string) ( $tip['runner'] ?? '' ) . ( '' !== (string) ( $tip['price'] ?? '' ) ? ' at ' . $tip['price'] : '' ) . ' in ' . html_entity_decode( get_the_title( $pick['post'] ), ENT_QUOTES ) );
			$msg  = array( 'title' => 'New tip', 'body' => $body . (string) apply_filters( 'ace_nudge_tip_notice', '' ), 'url' => self::opened( get_permalink( $pick['post'] ), $pick['post']->ID ), 'tag' => 'tip-' . $pick['post']->ID );
			if ( self::deliver( $sub, $msg ) ) {
				$wpdb->update( $subs, array( 'sent_day' => $today, 'sent_count' => $sent + 1, 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $sub->id ) );
			}
		}
	}

	/**
	 * Send one message to everyone who switched on an alert another plugin offers (site:<id>), within
	 * each reader's daily cap. Returns false without sending during quiet hours, so the caller tries
	 * again later; true once it has gone (to however many were due one).
	 */
	public static function broadcast( $id, array $message ) {
		global $wpdb;
		if ( ! array_key_exists( $id, Ace_Nudge_Settings::extra_site_follows() ) ) {
			return true;
		}
		if ( self::quiet_now() ) {
			return false;
		}
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT s.* FROM $subs s JOIN $follows f ON f.subscriber_id = s.id
			WHERE s.channel = 'push' AND s.status = 'active' AND f.type = 'site' AND f.object_id = %s", $id ) );
		$today   = self::today();
		foreach ( $rows as $sub ) {
			$sent = $sub->sent_day === $today ? (int) $sub->sent_count : 0;
			if ( $sent >= (int) Ace_Nudge_Settings::get( 'daily_cap' ) ) {
				continue;
			}
			if ( self::deliver( $sub, $message ) ) {
				$wpdb->update( $subs, array( 'sent_day' => $today, 'sent_count' => $sent + 1, 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $sub->id ) );
			}
		}
		return true;
	}

	/** MySQL cuts GROUP_CONCAT at 1,024 bytes by default, which silently dropped the follows of anyone with a long list. */
	private static function wide_group_concat() {
		global $wpdb;
		$wpdb->query( 'SET SESSION group_concat_max_len = 1048576' );
	}

	/** Whether it is within the quiet hours (site time) that grouped alerts wait out. */
	public static function quiet_now() {
		return Ace_Nudge_Util::is_quiet( ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'G' ), Ace_Nudge_Settings::get( 'quiet_start' ), Ace_Nudge_Settings::get( 'quiet_end' ) );
	}

	/** Compare each followed game with what was last seen and alert on real changes. */
	public static function fixtures_tick() {
		global $wpdb;
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$ids     = $wpdb->get_col( "SELECT DISTINCT object_id FROM $follows WHERE type = 'fixture'" );
		if ( ! $ids ) {
			return;
		}
		$seen = (array) get_option( 'ace_nudge_fixture_state', array() );
		foreach ( $ids as $fid ) {
			$meta = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM $follows WHERE type = 'fixture' AND object_id = %s LIMIT 1", $fid ) ), true );
			$item = self::scoreboard_item( (array) ( $meta['hubs'] ?? array() ), $fid );
			$seen = self::send_reminder( $fid, (array) $meta, $item, $seen );
			if ( ! $item ) {
				// A game that has left the snapshot a day after kick-off is not coming back: forget its follows.
				if ( ! empty( $meta['kickoff'] ) && (int) $meta['kickoff'] < time() - DAY_IN_SECONDS ) {
					$wpdb->delete( $follows, array( 'type' => 'fixture', 'object_id' => $fid ), array( '%s', '%s' ) );
					unset( $seen[ $fid ] );
				}
				continue;
			}
			$now     = array( 'state' => (string) ( $item['state'] ?? '' ), 'h' => (int) ( $item['home_score'] ?? 0 ), 'a' => (int) ( $item['away_score'] ?? 0 ) );
			$message = isset( $seen[ $fid ]['state'] ) ? self::fixture_message( $seen[ $fid ], $now, $item ) : null;
			$seen[ $fid ] = $now + array_intersect_key( (array) ( $seen[ $fid ] ?? array() ), array( 'reminded' => 1 ) );
			if ( $message ) {
				$message['url'] = self::opened( $meta['url'] ?? home_url( '/' ), (int) ( $meta['post_id'] ?? 0 ) );
				$rows = $wpdb->get_results( $wpdb->prepare(
					"SELECT s.* FROM $subs s JOIN $follows f ON f.subscriber_id = s.id WHERE f.type = 'fixture' AND f.object_id = %s AND s.channel = 'push' AND s.status = 'active'",
					$fid
				) );
				foreach ( $rows as $sub ) {
					self::deliver( $sub, $message, 'high' );
				}
			}
			if ( 'post' === $now['state'] ) {
				$wpdb->delete( $follows, array( 'type' => 'fixture', 'object_id' => $fid ), array( '%s', '%s' ) );
				unset( $seen[ $fid ] );
			}
		}
		update_option( 'ace_nudge_fixture_state', $seen, false );
	}

	/** The next reminder due, in minutes before kick-off, or 0. Only the latest step ever sends. */
	public static function reminder_due( $minutes_left, $last_sent ) {
		foreach ( array( 5, 30, 60 ) as $step ) {
			if ( $minutes_left <= $step ) {
				return $minutes_left > 0 && ( ! $last_sent || $step < $last_sent ) ? $step : 0;
			}
		}
		return 0;
	}

	private static function send_reminder( $fid, array $meta, $item, array $seen ) {
		global $wpdb;
		$kickoff = (int) ( $item['kickoff'] ?? $meta['kickoff'] ?? 0 );
		if ( ! $kickoff || ( $item && 'pre' !== ( $item['state'] ?? 'pre' ) ) ) {
			return $seen;
		}
		$left = (int) ceil( ( $kickoff - time() ) / MINUTE_IN_SECONDS );
		$step = self::reminder_due( $left, (int) ( $seen[ $fid ]['reminded'] ?? 0 ) );
		if ( ! $step ) {
			return $seen;
		}
		$seen[ $fid ]['reminded'] = $step;
		$when = 60 === $step ? 'in an hour' : 'in ' . $step . ' minutes';
		$msg  = array( 'title' => 'Starts ' . $when, 'body' => (string) ( $item['title'] ?? $meta['label'] ?? '' ), 'url' => self::opened( $meta['url'] ?? home_url( '/' ), (int) ( $meta['post_id'] ?? 0 ) ), 'tag' => 'fixture' );
		$subs = Ace_Nudge_Store::t( 'subscribers' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.* FROM $subs s JOIN " . Ace_Nudge_Store::t( 'follows' ) . " f ON f.subscriber_id = s.id WHERE f.type = 'fixture' AND f.object_id = %s AND s.channel = 'push' AND s.status = 'active'",
			$fid
		) );
		foreach ( $rows as $sub ) {
			self::deliver( $sub, $msg, 'high' );
		}
		return $seen;
	}

	private static function scoreboard_item( array $hubs, $fid ) {
		foreach ( $hubs as $hub ) {
			$snap = get_transient( 'ace_sf_live_' . $hub );
			if ( ! is_array( $snap ) ) {
				$snap = get_transient( 'ace_sf_live_' . $hub . '_stale' );
			}
			if ( is_array( $snap ) && isset( $snap[ $fid ] ) ) {
				return $snap[ $fid ];
			}
		}
		return null;
	}

	public static function fixture_message( array $was, array $now, array $item ) {
		$line = $item['home'] . ' ' . $now['h'] . '-' . $now['a'] . ' ' . $item['away'];
		if ( 'post' === $now['state'] && 'post' !== $was['state'] ) {
			return array( 'title' => 'Full time', 'body' => $line, 'tag' => 'fixture' );
		}
		if ( 'in' === $now['state'] && 'pre' === $was['state'] ) {
			return array( 'title' => 'Kick-off', 'body' => $item['title'], 'tag' => 'fixture' );
		}
		if ( 'in' === $now['state'] && ( $now['h'] !== $was['h'] || $now['a'] !== $was['a'] ) ) {
			$up = $now['h'] + $now['a'] > $was['h'] + $was['a'];
			return array( 'title' => $up ? 'Goal' : 'Score corrected', 'body' => $line, 'tag' => 'fixture' );
		}
		return null;
	}

	/** Only a real change counts: a new title or a good chunk of text, not a typo fix. */
	public static function is_real_update( $before, $after ) {
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status || 'product' === $after->post_type || ! in_array( $after->post_type, Ace_Nudge_Settings::post_types(), true ) ) {
			return false;
		}
		$diff = abs( strlen( wp_strip_all_tags( $after->post_content ) ) - strlen( wp_strip_all_tags( $before->post_content ) ) );
		return (bool) apply_filters( 'ace_nudge_is_real_update', $before->post_title !== $after->post_title || $diff >= 200, $after, $before );
	}

	public static function note_update( $post_id, $after, $before ) {
		if ( self::is_real_update( $before, $after ) && ! self::is_promotional( $after->post_title ) ) {
			$queue             = (array) get_option( 'ace_nudge_updated', array() );
			$queue[ $post_id ] = 'updated';
			update_option( 'ace_nudge_updated', $queue, false );
		}
	}

	/** What about a product change is worth telling someone: 'stock', 'price' or ''. */
	public static function product_reason( array $was, array $changes ) {
		if ( ( $changes['stock_status'] ?? '' ) === 'instock' && ( $was['stock_status'] ?? '' ) !== 'instock' ) {
			return 'stock';
		}
		foreach ( array( 'sale_price', 'regular_price' ) as $field ) {
			if ( isset( $changes[ $field ] ) && '' !== $changes[ $field ] ) {
				$before = (float) ( $was['price'] ?? 0 );
				if ( $before > 0 && (float) $changes[ $field ] < $before ) {
					return 'price';
				}
			}
		}
		return '';
	}

	public static function note_product_change( $product ) {
		if ( ! in_array( 'product', Ace_Nudge_Settings::post_types(), true ) || ! $product->get_id() || 'publish' !== $product->get_status() ) {
			return;
		}
		$reason = self::product_reason( $product->get_data(), $product->get_changes() );
		if ( $reason ) {
			// People follow and buy the parent, whichever variation changed.
			$queue         = (array) get_option( 'ace_nudge_updated', array() );
			$id            = $product->get_parent_id() ?: $product->get_id();
			$queue[ $id ] = $reason;
			update_option( 'ace_nudge_updated', $queue, false );
		}
	}

	/** One message per person per run, whatever was published or changed, and nothing overnight. */
	public static function category_batch() {
		global $wpdb;
		if ( self::quiet_now() ) {
			return;
		}
		$follows = Ace_Nudge_Store::t( 'follows' );
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $follows WHERE type = 'read' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		self::purge_lapsed();

		$since = (int) get_option( 'ace_nudge_batch_since', time() - HOUR_IN_SECONDS );
		update_option( 'ace_nudge_batch_since', time(), false );
		$updated = (array) get_option( 'ace_nudge_updated', array() );
		delete_option( 'ace_nudge_updated' );
		do_action( 'ace_nudge_updates_ready', $updated );
		$posts = get_posts( array(
			'post_type' => Ace_Nudge_Settings::post_types(), 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 50, 'no_found_rows' => true,
			'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', $since ), 'column' => 'post_date_gmt' ) ),
		) );
		$fresh  = array();
		$by_cat = array();
		foreach ( $posts as $p ) {
			if ( 'post' === $p->post_type && self::is_promotional( $p->post_title ) ) {
				continue;
			}
			$fresh[ $p->ID ]                = $p;
			$by_cat[ 'ptype:' . $p->post_type ][ $p->ID ] = $p;
			foreach ( wp_get_object_terms( $p->ID, Ace_Nudge_Settings::taxonomies(), array( 'fields' => 'ids' ) ) as $cat ) {
				$by_cat[ $cat ][ $p->ID ] = $p;
			}
		}
		if ( ! $fresh && ! $updated ) {
			return;
		}
		$today = self::today();
		self::wide_group_concat();
		$rows  = $wpdb->get_results( "SELECT s.*, GROUP_CONCAT(CONCAT(f.type, ':', f.object_id)) AS wants FROM $subs s JOIN $follows f ON f.subscriber_id = s.id WHERE s.channel = 'push' AND s.status = 'active' AND f.type IN ('category','ptype','site','post','read') GROUP BY s.id" );
		foreach ( $rows as $sub ) {
			$sent = $sub->sent_day === $today ? (int) $sub->sent_count : 0;
			if ( $sent >= (int) Ace_Nudge_Settings::get( 'daily_cap' ) ) {
				continue;
			}
			$msg = self::batch_message( explode( ',', $sub->wants ), $fresh, $by_cat, $updated );
			if ( $msg && self::deliver( $sub, $msg ) ) {
				$wpdb->update( $subs, array( 'sent_day' => $today, 'sent_count' => $sent + 1, 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $sub->id ) );
			}
		}
	}

	/** Follows made for a set number of days (meta.until) end quietly when their time is up. */
	public static function purge_lapsed() {
		global $wpdb;
		$follows = Ace_Nudge_Store::t( 'follows' );
		$rows    = $wpdb->get_results( "SELECT id, meta FROM $follows WHERE meta LIKE '%\"until\"%'" );
		foreach ( $rows as $row ) {
			$meta = json_decode( (string) $row->meta, true );
			if ( ! empty( $meta['until'] ) && (int) $meta['until'] < time() ) {
				$wpdb->delete( $follows, array( 'id' => $row->id ), array( '%d' ) );
			}
		}
	}

	/** What one person should hear about in this run, or null. */
	public static function batch_message( array $wants, array $fresh, array $by_cat, array $updated ) {
		$new     = in_array( 'site:all', $wants, true ) ? $fresh : array();
		$changes = array();
		$link    = home_url( '/' );
		foreach ( $wants as $want ) {
			[ $type, $id ] = array_pad( explode( ':', $want, 2 ), 2, '' );
			if ( 'category' === $type && ! empty( $by_cat[ $id ] ) ) {
				$new += $by_cat[ $id ];
				$term = get_term_link( (int) $id );
				$link = is_wp_error( $term ) ? $link : $term;
			}
			if ( 'ptype' === $type && ! empty( $by_cat[ 'ptype:' . $id ] ) ) {
				$new += $by_cat[ 'ptype:' . $id ];
				$link = (string) get_post_type_archive_link( $id ) ?: $link;
			}
			if ( in_array( $type, array( 'post', 'read' ), true ) && isset( $updated[ (int) $id ] ) ) {
				$changes[ (int) $id ] = $updated[ (int) $id ];
			}
		}
		$changes = array_diff_key( $changes, $new );
		$total   = count( $new ) + count( $changes );
		$name    = Ace_Nudge_Settings::brand()['name'];
		if ( ! $total ) {
			return null;
		}
		if ( 1 === $total ) {
			$post = $new ? reset( $new ) : get_post( (int) array_key_first( $changes ) );
			if ( ! $post ) {
				return null;
			}
			return array(
				'title' => $new ? $name : ( array( 'stock' => 'Back in stock', 'price' => 'Price drop' )[ reset( $changes ) ] ?? 'Updated' ),
				'body'  => html_entity_decode( get_the_title( $post ) ),
				'url'   => self::opened( get_permalink( $post ), $post->ID ),
				'tag'   => 'news',
			);
		}
		$parts = array();
		if ( $new ) {
			$parts[] = count( $new ) . ( 1 === count( $new ) ? ' new item' : ' new items' );
		}
		if ( $changes ) {
			$parts[] = count( $changes ) . ' updated';
		}
		return array( 'title' => $name, 'body' => implode( ' and ', $parts ) . ' in what you follow', 'url' => $link, 'tag' => 'news' );
	}

	public static function send_confirmation( $email, $token ) {
		$url = add_query_arg( 'ace_nudge_confirm', rawurlencode( $token ), home_url( '/' ) );
		$name = Ace_Nudge_Settings::brand()['name'];
		$age  = Ace_Nudge_Settings::min_age();
		wp_mail( $email, "Confirm your $name newsletter", "Please confirm you asked for the $name newsletter" . ( $age ? " and that you are $age or over" : '' ) . ":\n\n$url\n\nIf this wasn't you, ignore this email and you won't hear from us again." );
	}

	/** The weekly digest's day, ISO 1 (Monday) to 7 (Sunday), from ace_nudge_digest_weekday. Anything else means Monday. */
	public static function weekday() {
		$day = (int) apply_filters( 'ace_nudge_digest_weekday', 1 );
		return $day >= 1 && $day <= 7 ? $day : 1;
	}

	public static function digest() {
		if ( ! Ace_Nudge_Settings::channel( 'email' ) ) {
			return;
		}
		global $wpdb;
		$subs    = Ace_Nudge_Store::t( 'subscribers' );
		$follows = Ace_Nudge_Store::t( 'follows' );
		// ISO day of the week the weekly digest goes on: 1 (Monday, the default) to 7 (Sunday).
		$weekly_day = (int) wp_date( 'N' ) === self::weekday();
		// Unconfirmed requests are not kept.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $subs WHERE channel = 'email' AND status = 'pending' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) );
		// Newsletter requests from active customers that were never confirmed, and follows left without a subscriber.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $follows WHERE type = 'digestreq' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) );
		$wpdb->query( "DELETE f FROM $follows f LEFT JOIN $subs s ON s.id = f.subscriber_id WHERE s.id IS NULL" );
		$rows = $wpdb->get_results( "SELECT * FROM $subs WHERE channel = 'email' AND status = 'active'" );
		foreach ( $rows as $sub ) {
			if ( Ace_Nudge_Store::is_suppressed( $sub->email ) ) {
				Ace_Nudge_Store::withdraw( $sub, 'suppressed' );
				continue;
			}
			if ( ! self::email_allowed( $sub->email ) ) {
				continue;
			}
			// A customer who only asked for product emails isn't on the newsletter.
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $follows WHERE subscriber_id = %d AND type = 'digest'", $sub->id ) ) ) {
				continue;
			}
			$weekly = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $follows WHERE subscriber_id = %d AND type = 'digest' AND object_id = 'weekly'", $sub->id ) );
			if ( $weekly && ! $weekly_day ) {
				continue;
			}
			// A site can leave someone out of this run (they get its email another way, say) without withdrawing them.
			if ( ! apply_filters( 'ace_nudge_digest_recipient', true, $sub ) ) {
				continue;
			}
			$cats = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM $follows WHERE subscriber_id = %d AND type = 'category'", $sub->id ) );
			self::send_digest( $sub, $cats, $weekly ? 7 : 1 );
		}
	}

	/** The digest's sections: up to three stories from each chosen top category, or from all of them. */
	public static function digest_sections( array $cats, $days ) {
		$sections = array();
		$seen     = array();
		foreach ( Ace_Nudge_Front::top_categories() as $top ) {
			if ( $cats && ! array_intersect( $top['ids'], array_map( 'intval', $cats ) ) ) {
				continue;
			}
			$posts = get_posts( array(
				'post_type' => Ace_Nudge_Settings::post_types(), 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 8, 'no_found_rows' => true,
				'tax_query' => array( array( 'taxonomy' => $top['taxonomy'], 'terms' => $top['ids'] ) ),
				'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
			) );
			$keep = array();
			foreach ( $posts as $p ) {
				if ( count( $keep ) < 3 && empty( $seen[ $p->ID ] ) && ! ( 'post' === $p->post_type && self::is_promotional( $p->post_title ) ) ) {
					$seen[ $p->ID ] = true;
					$keep[]         = $p;
				}
			}
			if ( $keep ) {
				$sections[] = array( 'label' => $top['label'], 'url' => get_term_link( (int) $top['ids'][0] ), 'posts' => $keep );
			}
		}
		return $sections;
	}

	/**
	 * Tables and inline styles, because that is what email clients honour. Colours and logo come
	 * from ace_nudge_brand. Web fonts don't load in most clients, so headings fall back to a heavy sans.
	 */
	public static function render_digest( array $sections, $unsub ) {
		$brand  = Ace_Nudge_Settings::brand();
		$green  = esc_attr( $brand['primary'] );
		$bright = esc_attr( $brand['accent'] );
		$page   = esc_attr( $brand['page'] );
		$name   = esc_html( $brand['name'] );
		$font   = "Arial, Helvetica, sans-serif";
		$logo   = $brand['logo'];
		$body   = '';
		foreach ( $sections as $section ) {
			$body .= '<tr><td style="padding:24px 24px 8px;font:900 22px/1.2 ' . $font . ';text-transform:uppercase;color:' . $green . ';border-top:4px solid ' . $bright . '">' . esc_html( $section['label'] ) . '</td></tr>';
			foreach ( $section['posts'] as $p ) {
				$img  = get_the_post_thumbnail_url( $p, 'medium' );
				$link = esc_url( get_permalink( $p ) );
				$body .= '<tr><td style="padding:8px 24px 16px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>';
				if ( $img ) {
					$body .= '<td width="132" valign="top" style="padding-right:12px"><a href="' . $link . '"><img src="' . esc_url( $img ) . '" width="120" alt="" style="display:block;width:120px;height:auto;border-radius:8px;border:0"></a></td>';
				}
				$body .= '<td valign="top" style="font:700 16px/1.35 ' . $font . '"><a href="' . $link . '" style="color:#000;text-decoration:none">' . esc_html( get_the_title( $p ) ) . '</a></td></tr></table></td></tr>';
			}
			$body .= '<tr><td style="padding:0 24px 24px"><a href="' . esc_url( $section['url'] ) . '" style="display:inline-block;padding:10px 16px;border-radius:8px;background:' . $green . ';color:#fff;font:700 14px ' . $font . ';text-decoration:none">More ' . esc_html( $section['label'] ) . '</a></td></tr>';
		}
		$link_style = 'color:' . $green . ';font-weight:700';
		$footer     = (string) apply_filters( 'ace_nudge_email_footer', '', $link_style );
		$masthead   = $logo
			? '<img src="' . esc_url( $logo ) . '" height="40" alt="' . $name . '" style="display:block;height:40px;width:auto;border:0;color:#fff;font:700 20px ' . $font . '">'
			: '<span style="color:#fff;font:700 22px ' . $font . ';text-decoration:none">' . $name . '</span>';
		return '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $name . '</title></head>'
			. '<body style="margin:0;padding:0;background:' . $page . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $page . '"><tr><td align="center" style="padding:16px 8px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border-radius:12px;overflow:hidden">'
			. '<tr><td style="padding:20px 24px;background:' . $green . '"><a href="' . esc_url( home_url( '/' ) ) . '" style="text-decoration:none">' . $masthead . '</a></td></tr>'
			. $body
			. '<tr><td style="padding:20px 24px;background:#f3f5f4;font:400 13px/1.6 ' . $font . ';color:#222">'
			. ( '' !== $footer ? $footer . '<br><br>' : '' )
			. 'You asked for this newsletter from ' . $name . '. <a style="' . $link_style . '" href="' . esc_url( $unsub ) . '">Unsubscribe</a>'
			. '</td></tr></table></td></tr></table></body></html>';
	}

	/**
	 * One subscriber's digest. A site can replace it through ace_nudge_digest_email: return an array with
	 * subject, html and headers to send that instead, add 'sent' => bool when the site sent (or queued)
	 * it itself, or return null to send nothing to this subscriber this time.
	 */
	public static function send_digest( $sub, array $cats, $days ) {
		global $wpdb;
		$sections = self::digest_sections( $cats, $days );
		$unsub    = add_query_arg( 'ace_nudge_unsub', rawurlencode( Ace_Nudge_Store::token( $sub->id ) ), home_url( '/' ) );
		$email    = $sections ? array(
			'subject' => 'Your ' . Ace_Nudge_Settings::brand()['name'] . ' round-up',
			'html'    => self::render_digest( $sections, $unsub ),
			'headers' => array(
				'Content-Type: text/html; charset=UTF-8',
				'List-Unsubscribe: <' . esc_url_raw( $unsub ) . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			),
		) : null;
		$email = apply_filters( 'ace_nudge_digest_email', $email, $sub, $cats, $days, $unsub );
		if ( ! is_array( $email ) ) {
			return false;
		}
		$ok = array_key_exists( 'sent', $email )
			? (bool) $email['sent']
			: wp_mail( $sub->email, (string) ( $email['subject'] ?? '' ), (string) ( $email['html'] ?? '' ), (array) ( $email['headers'] ?? array() ) );
		if ( $ok ) {
			self::count_sent( 'email' );
			$wpdb->update( Ace_Nudge_Store::t( 'subscribers' ), array( 'last_sent_at' => current_time( 'mysql', true ) ), array( 'id' => $sub->id ) );
		}
		return $ok;
	}
}
