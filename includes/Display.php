<?php
/**
 * Shows the times on the site: the block "Iqamah times", and the shortcode [openiqamah days="7"]. Both show what the
 * feed says, so that the site and the apps always agree.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class Display {

	const MAX_DAYS = 14;

	public static function boot(): void {
		add_shortcode( 'openiqamah', array( self::class, 'shortcode' ) );
		add_action( 'init', array( self::class, 'register_block' ) );
	}

	public static function register_block(): void {
		register_block_type( dirname( __DIR__ ) . '/blocks/times' );
	}

	/** [openiqamah days="7"] */
	public static function shortcode( $attributes ): string {
		$attributes = shortcode_atts( array( 'days' => 1 ), is_array( $attributes ) ? $attributes : array(), 'openiqamah' );
		wp_enqueue_style( 'openiqamah-times-style' ); // the block's style, registered from block.json
		return self::render( (int) $attributes['days'] );
	}

	/** The times of the next $days days and the next Jumu'ah, as HTML. Empty when there is no feed yet. */
	public static function render( int $days ): string {
		$feed = Plugin::feed();
		if ( null === $feed ) {
			return '';
		}
		$zone = new DateTimeZone( $feed['masjid']['timezone'] );
		// From today: just after midnight the feed still starts at yesterday, while its times after midnight are to come.
		$today = ( new DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' );
		$from = isset( $feed['days'][1] ) && $feed['days'][0]['date'] < $today ? 1 : 0;
		$days = array_slice( $feed['days'], $from, max( 1, min( self::MAX_DAYS, $days ) ) );
		$labels = array(
			'fajr'    => __( 'Fajr', 'openiqamah' ),
			'sunrise' => __( 'Sunrise', 'openiqamah' ),
			'dhuhr'   => __( 'Dhuhr', 'openiqamah' ),
			'asr'     => __( 'Asr', 'openiqamah' ),
			'maghrib' => __( 'Maghrib', 'openiqamah' ),
			'isha'    => __( 'Isha', 'openiqamah' ),
		);
		$several = count( $days ) > 1;

		$html = '<div class="openiqamah-times"><div class="openiqamah-scroll"><table><caption>' . self::text( $feed['masjid']['name'] );
		if ( ! $several ) {
			$html .= ' · ' . esc_html( self::date( $days[0]['date'], $zone ) );
		}
		$html .= '</caption><thead><tr>' . ( $several ? '<th scope="col">' . esc_html__( 'Date', 'openiqamah' ) . '</th>' : '' );
		foreach ( $labels as $label ) {
			$html .= '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $days as $day ) {
			$html .= '<tr>' . ( $several ? '<th scope="row">' . esc_html( self::date( $day['date'], $zone ) ) . '</th>' : '' );
			foreach ( array_keys( $labels ) as $key ) {
				$html .= '<td>' . self::cell( $day[ $key ] ?? null ) . '</td>';
			}
			$html .= '</tr>';
			if ( isset( $day['note'] ) ) {
				$html .= '<tr><td colspan="' . ( count( $labels ) + ( $several ? 1 : 0 ) ) . '">' . self::text( $day['note'] ) . '</td></tr>';
			}
		}
		$html .= '</tbody></table></div>' . self::jumuah( $feed, $days[0]['date'], $zone ) . '</div>';
		return $html;
	}

	/** A table cell: the iqamah time; a dash for no congregation; nothing when the feed doesn't say. */
	private static function cell( $value ): string {
		if ( is_string( $value ) ) {
			return esc_html( self::time( $value ) );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		if ( null === $value['iqamah'] ) {
			return '<span title="' . esc_attr__( 'No congregation', 'openiqamah' ) . '">—</span>';
		}
		return esc_html( self::time( $value['iqamah'] ) );
	}

	/** The next Friday's Jumu'ah, from today: its dated entries, or else the regular ones (SPEC 3.6). */
	private static function jumuah( array $feed, string $today, DateTimeZone $zone ): string {
		$entries = $feed['jumuah'] ?? array();
		if ( ! $entries ) {
			return '';
		}
		$friday = Times::add_days( $today, ( 12 - Times::weekday( $today ) ) % 7 );
		$dated = array_values(
			array_filter(
				$entries,
				function ( $e ) use ( $friday ) {
					return ( $e['date'] ?? null ) === $friday;
				}
			)
		);
		$sessions = $dated ? $dated : array_values(
			array_filter(
				$entries,
				function ( $e ) {
					return ! isset( $e['date'] );
				}
			)
		);
		if ( ! $sessions ) {
			return '';
		}
		/* translators: %s: a date. */
		$html = '<p><strong>' . esc_html( sprintf( __( "Jumu'ah, %s", 'openiqamah' ), self::date( $friday, $zone ) ) ) . '</strong></p>';
		if ( null === $sessions[0]['khutbah'] ) {
			return $html . '<p>' . esc_html__( "No Jumu'ah at the masjid this Friday.", 'openiqamah' ) . ( isset( $sessions[0]['note'] ) ? ' ' . self::text( $sessions[0]['note'] ) : '' ) . '</p>';
		}
		$html .= '<ul>';
		foreach ( $sessions as $s ) {
			/* translators: %s: a time. */
			$parts = array( esc_html( sprintf( __( 'Khutbah %s', 'openiqamah' ), self::time( $s['khutbah'] ) ) ) );
			if ( isset( $s['iqamah'] ) ) {
				/* translators: %s: a time. */
				$parts[] = esc_html( sprintf( __( 'iqamah %s', 'openiqamah' ), self::time( $s['iqamah'] ) ) );
			}
			foreach ( array( 'khateeb', 'language', 'location', 'note' ) as $key ) {
				if ( isset( $s[ $key ] ) ) {
					$parts[] = self::text( $s[ $key ] );
				}
			}
			$html .= '<li>' . implode( ' · ', $parts ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Text the masjid wrote, as HTML: escaped, and isolated from the text around it, so that a name or a note in Arabic
	 * or Urdu can't change the order of a date or a time shown next to it (SPEC 5.3, rule display-isolate). A span
	 * with dir, not bdi: wp_kses_post, which some themes put shortcode output through, keeps the first only.
	 */
	private static function text( string $text ): string {
		return '<span dir="auto">' . esc_html( $text ) . '</span>';
	}

	/** A time of the feed (HH:MM, up to 29:59), as the site writes times: 00:30 for 24:30. */
	private static function time( string $time ): string {
		$minutes = Times::minutes( $time );
		return null === $minutes ? '' : wp_date( get_option( 'time_format' ), ( $minutes % 1440 ) * 60, new DateTimeZone( 'UTC' ) );
	}

	private static function date( string $date, DateTimeZone $zone ): string {
		return wp_date( get_option( 'date_format' ), ( new DateTimeImmutable( $date . ' 12:00:00', $zone ) )->getTimestamp(), $zone );
	}
}
