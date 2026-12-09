<?php
/**
 * Checks for the newsletter extension points, run on a WordPress site with NUDGE active:
 *
 *   wp eval-file wp-content/plugins/Ace-Nudge/tests/wp-hooks.php
 *
 * Needs ACE_NUDGE_MODE 'test' or 'on'; in 'test' the first address in ACE_NUDGE_TEST_EMAILS
 * is used. Sends nothing: wp_mail is short-circuited. Anything the site itself hooks onto the
 * filters under test is set aside for the run and put back at the end, and the test
 * subscriber is removed.
 */

if ( ! defined( 'ABSPATH' ) || ! function_exists( 'ace_nudge_mode' ) ) {
	echo "Run with wp eval-file on a site with Ace NUDGE active.\n";
	return;
}

global $wpdb, $wp_filter;
$pass = 0;
$fail = 0;
$check = static function ( $ok, $label ) use ( &$pass, &$fail ) {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};

if ( 'off' === ace_nudge_mode() ) {
	echo "SKIP: ACE_NUDGE_MODE is off.\n";
	return;
}
$email = 'on' === ace_nudge_mode() ? 'nudge-hooks@example.com' : strtolower( (string) ( ( defined( 'ACE_NUDGE_TEST_EMAILS' ) ? (array) ACE_NUDGE_TEST_EMAILS : array() )[0] ?? '' ) );
if ( ! is_email( $email ) ) {
	echo "SKIP: no address in ACE_NUDGE_TEST_EMAILS.\n";
	return;
}

$hooks = array( 'ace_nudge_digest_email', 'ace_nudge_digest_recipient', 'ace_nudge_digest_weekday', 'ace_nudge_channels', 'ace_nudge_email_confirmed', 'ace_nudge_email_withdrawn' );
$saved = array();
foreach ( $hooks as $hook ) {
	$saved[ $hook ] = $wp_filter[ $hook ] ?? null;
	unset( $wp_filter[ $hook ] );
}
$mails = array();
$mail_hook = static function ( $null, $atts ) use ( &$mails ) {
	$mails[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $mail_hook, 1, 2 );

$subs    = Ace_Nudge_Store::t( 'subscribers' );
$hash    = Ace_Nudge_Store::email_hash( $email );
$cleanup = static function () use ( $wpdb, $subs, $hash ) {
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $subs WHERE endpoint_hash = %s", $hash ) );
	if ( $id ) {
		$wpdb->delete( Ace_Nudge_Store::t( 'follows' ), array( 'subscriber_id' => $id ) );
		$wpdb->delete( $subs, array( 'id' => $id ) );
	}
	$wpdb->delete( Ace_Nudge_Store::t( 'consent_log' ), array( 'subject_hash' => $hash ) );
};
$make = static function ( $status ) use ( $wpdb, $subs, $hash, $email ) {
	$wpdb->insert( $subs, array( 'channel' => 'email', 'status' => $status, 'email' => $email, 'endpoint_hash' => $hash, 'created_at' => current_time( 'mysql', true ) ) );
	$id = (int) $wpdb->insert_id;
	Ace_Nudge_Store::add_follow( $id, 'digest', 'weekly', array() );
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $subs WHERE id = %d", $id ) );
};

try {
	$cleanup();

	// Weekly day.
	$check( 1 === Ace_Nudge_Dispatch::weekday(), 'the weekly day is Monday by default' );
	add_filter( 'ace_nudge_digest_weekday', fn() => 4 );
	$check( 4 === Ace_Nudge_Dispatch::weekday(), 'ace_nudge_digest_weekday moves it' );
	remove_all_filters( 'ace_nudge_digest_weekday' );
	add_filter( 'ace_nudge_digest_weekday', fn() => 9 );
	$check( 1 === Ace_Nudge_Dispatch::weekday(), 'a day outside 1 to 7 falls back to Monday' );
	remove_all_filters( 'ace_nudge_digest_weekday' );

	// Channels.
	$check( Ace_Nudge_Settings::channel( 'push' ) && Ace_Nudge_Settings::channel( 'email' ), 'both channels are on by default' );
	add_filter( 'ace_nudge_channels', fn() => array( 'email' ) );
	$check( ! Ace_Nudge_Settings::channel( 'push' ) && Ace_Nudge_Settings::channel( 'email' ), 'ace_nudge_channels can leave push out' );
	$r = new WP_REST_Request( 'POST', '/ace-nudge/v1/subscribe' );
	$r->set_param( 'consent', true );
	$r->set_param( 'age_confirmed', true );
	$r->set_param( 'endpoint', 'https://fcm.googleapis.com/x' );
	$res = Ace_Nudge_Rest::subscribe( $r );
	$check( is_wp_error( $res ) && 403 === ( $res->get_error_data()['status'] ?? 0 ), 'newsletter only: a push sign-up is refused with 403' );
	wp_dequeue_script( 'ace-nudge' );
	Ace_Nudge_Front::assets();
	$check( ! wp_script_is( 'ace-nudge', 'enqueued' ) && ! wp_style_is( 'ace-nudge', 'enqueued' ), 'newsletter only: no script or styles are enqueued' );
	remove_all_filters( 'ace_nudge_channels' );

	// The digest filter.
	$sub  = $make( 'active' );
	$seen = array();
	add_filter( 'ace_nudge_digest_email', function ( $default, $s, $cats, $days, $unsub ) use ( &$seen ) {
		$seen = array( $default, $s, $cats, $days, $unsub );
		return array( 'subject' => 'Site subject', 'html' => '<p>Site email</p>', 'sent' => true );
	}, 10, 5 );
	$mails = array();
	$ok    = Ace_Nudge_Dispatch::send_digest( $sub, array(), 7 );
	$check( $ok && ! $mails, "'sent' => true counts as sent and wp_mail is not called" );
	$check( (int) $seen[1]->id === (int) $sub->id && 7 === $seen[3] && false !== strpos( $seen[4], 'ace_nudge_unsub=' ), 'the filter gets the subscriber, the days and the unsubscribe link' );
	$check( null === $seen[0] || ( is_array( $seen[0] ) && isset( $seen[0]['subject'], $seen[0]['html'], $seen[0]['headers'] ) ), 'the default is null or the default email' );
	remove_all_filters( 'ace_nudge_digest_email' );

	add_filter( 'ace_nudge_digest_email', fn( $d, $s, $c, $days, $unsub ) => array( 'subject' => 'S', 'html' => 'H', 'headers' => array( 'List-Unsubscribe: <' . $unsub . '>' ) ), 10, 5 );
	$mails = array();
	$ok    = Ace_Nudge_Dispatch::send_digest( $sub, array(), 7 );
	$check( $ok && 1 === count( $mails ) && 'S' === $mails[0]['subject'] && $email === $mails[0]['to'] && false !== strpos( implode( "\n", (array) $mails[0]['headers'] ), 'List-Unsubscribe' ), 'without sent, the returned email goes through wp_mail with its headers' );
	remove_all_filters( 'ace_nudge_digest_email' );

	add_filter( 'ace_nudge_digest_email', '__return_null' );
	$mails = array();
	$check( ! Ace_Nudge_Dispatch::send_digest( $sub, array(), 7 ) && ! $mails, 'null sends nothing' );
	remove_all_filters( 'ace_nudge_digest_email' );

	// The recipient filter, on today's day so the weekly is due.
	$today = (int) wp_date( 'N' );
	add_filter( 'ace_nudge_digest_weekday', fn() => $today );
	$calls = 0;
	add_filter( 'ace_nudge_digest_email', function () use ( &$calls ) {
		++$calls;
		return array( 'subject' => 'S', 'html' => 'H', 'sent' => true );
	} );
	add_filter( 'ace_nudge_digest_recipient', fn( $send, $s ) => $send && (int) $s->id !== (int) $sub->id, 10, 2 );
	Ace_Nudge_Dispatch::digest();
	$check( 0 === $calls && $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $subs WHERE id = %d", $sub->id ) ), 'a skipped recipient gets nothing and stays subscribed' );
	remove_all_filters( 'ace_nudge_digest_recipient' );
	Ace_Nudge_Dispatch::digest();
	$check( 1 === $calls, 'without the skip they are sent the digest on the weekly day' );
	remove_all_filters( 'ace_nudge_digest_weekday' );
	add_filter( 'ace_nudge_digest_weekday', fn() => 1 + ( $today % 7 ) );
	$calls = 0;
	Ace_Nudge_Dispatch::digest();
	$check( 0 === $calls, 'and not on any other day' );
	remove_all_filters( 'ace_nudge_digest_weekday' );
	remove_all_filters( 'ace_nudge_digest_email' );

	// Withdrawn action.
	$gone = array();
	add_action( 'ace_nudge_email_withdrawn', function ( $e, $reason ) use ( &$gone ) {
		$gone = array( $e, $reason );
	}, 10, 2 );
	Ace_Nudge_Store::withdraw( $sub, 'moved' );
	$check( array( $email, 'moved' ) === $gone, 'ace_nudge_email_withdrawn gets the address and the reason' );

	// Confirmed action, through the real confirmation link (a POST).
	$cleanup();
	$sub  = $make( 'pending' );
	$got  = array();
	add_action( 'ace_nudge_email_confirmed', function ( $e ) use ( &$got ) {
		$got[] = $e;
	} );
	$die = fn() => function () {
		throw new RuntimeException( 'die' );
	};
	add_filter( 'wp_die_handler', $die, 999 );
	$_SERVER['REQUEST_METHOD']  = 'POST';
	$_GET['ace_nudge_confirm'] = Ace_Nudge_Store::token( $sub->id );
	for ( $i = 0; $i < 2; $i++ ) {
		try {
			Ace_Nudge_Front::routes();
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
	}
	unset( $_GET['ace_nudge_confirm'] );
	$check( array( $email ) === $got, 'ace_nudge_email_confirmed fires once for a confirmation, however many clicks' );
	$check( 'active' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $subs WHERE id = %d", $sub->id ) ), 'and the subscriber is active' );
} finally {
	remove_filter( 'pre_wp_mail', $mail_hook, 1 );
	if ( isset( $die ) ) {
		remove_filter( 'wp_die_handler', $die, 999 );
	}
	foreach ( $hooks as $hook ) {
		unset( $wp_filter[ $hook ] );
		if ( $saved[ $hook ] ) {
			$wp_filter[ $hook ] = $saved[ $hook ];
		}
	}
	$cleanup();
}

echo "\n$pass passed, $fail failed\n";
