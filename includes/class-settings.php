<?php
/**
 * Settings, and the helpers that follow from them.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Ace_Nudge_Settings {
	const OPTION = 'ace_nudge_settings';

	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), apply_filters( 'ace_nudge_defaults', array(
			'post_types'  => array( 'post' ),
			'daily_cap'   => 3,
			'quiet_start' => 21,
			'quiet_end'   => 8,
			'auto_bar'    => 1,
			'min_age'     => 0,
			'order_statuses' => array( 'processing', 'completed', 'refunded', 'cancelled' ),
			'wc_optional_emails' => array( 'customer_note' ),
			'newsletter'  => 1,
		) ) );
	}

	public static function get( $key ) {
		return self::all()[ $key ] ?? null;
	}

	/** Enabled post types that still exist, so WooCommerce can come and go. */
	public static function post_types() {
		return array_values( array_filter( (array) self::get( 'post_types' ), 'post_type_exists' ) );
	}

	/** Taxonomies people can follow: categories for posts, product categories for products. */
	public static function taxonomies() {
		$out = array();
		foreach ( self::post_types() as $type ) {
			if ( 'post' === $type ) {
				$out[] = 'category';
			} elseif ( 'product' === $type && taxonomy_exists( 'product_cat' ) ) {
				$out[] = 'product_cat';
			}
		}
		return apply_filters( 'ace_nudge_taxonomies', $out );
	}

	/** Taxonomies offered as switches in the panel. Extras, such as teams, are followed from their buttons. */
	public static function menu_taxonomies() {
		return array_values( array_intersect( self::taxonomies(), array( 'category', 'product_cat' ) ) );
	}

	/**
	 * Whether a channel is offered: 'push' (browser notifications, with the bell, follow bar, bubble and
	 * tour) or 'email' (the newsletter). Both by default; ace_nudge_channels narrows it, so a site can run
	 * the newsletter alone.
	 */
	public static function channel( $name ) {
		return in_array( $name, (array) apply_filters( 'ace_nudge_channels', array( 'push', 'email' ) ), true );
	}

	public static function min_age() {
		return max( 0, (int) apply_filters( 'ace_nudge_min_age', (int) self::get( 'min_age' ) ) );
	}

	public static function brand() {
		return wp_parse_args( apply_filters( 'ace_nudge_brand', array() ), array(
			'name'    => get_bloginfo( 'name' ),
			'primary' => '#1d2327',
			'accent'  => '#2271b1',
			'page'    => '#f0f0f1',
			'logo'    => '',
		) );
	}

	/**
	 * Opt-in alerts other plugins offer (a bracket predictor's round updates, say), as id => label. Ids
	 * are lower case letters, digits and hyphens; anything else is dropped. Each is off until a reader
	 * switches it on, and is sent with Ace_Nudge_Dispatch::broadcast().
	 */
	public static function extra_site_follows() {
		$out = array();
		foreach ( (array) apply_filters( 'ace_nudge_site_follows', array() ) as $id => $label ) {
			if ( preg_match( '/^[a-z0-9-]{1,40}$/', (string) $id ) && ! in_array( $id, array( 'all', 'reads', 'slipprices', 'slipremind', 'tips' ), true ) ) {
				$out[ (string) $id ] = wp_strip_all_tags( (string) $label );
			}
		}
		return $out;
	}
}
