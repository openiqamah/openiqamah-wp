<?php
/**
 * Dates (YYYY-MM-DD) and times (HH:MM, up to 29:59 for late evening times), as SPEC 3.4 defines them.
 *
 * Dates are counted as days on the proleptic Gregorian calendar, so no time zone can shift them.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Times {

	const PRAYERS = array( 'fajr', 'dhuhr', 'asr', 'maghrib', 'isha' );

	/** Prayers whose times may be written from 24:00 to 29:59 (SPEC 3.4). */
	const EVENING = array( 'maghrib', 'isha' );

	/** Days since 1970-01-01 of a date that exists, or null. */
	public static function day_number( string $date ): ?int {
		if ( ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $m ) ) {
			return null;
		}
		$y = (int) $m[1];
		$mo = (int) $m[2];
		$d = (int) $m[3];
		if ( $mo < 1 || $mo > 12 || $d < 1 || $d > self::days_in_month( $y, $mo ) ) {
			return null;
		}
		// Howard Hinnant's days_from_civil.
		$y -= $mo <= 2 ? 1 : 0;
		$era = intdiv( $y >= 0 ? $y : $y - 399, 400 );
		$yoe = $y - $era * 400;
		$doy = intdiv( 153 * ( $mo + ( $mo > 2 ? -3 : 9 ) ) + 2, 5 ) + $d - 1;
		$doe = $yoe * 365 + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) + $doy;
		return $era * 146097 + $doe - 719468;
	}

	/** The date of a day number. */
	public static function date_of( int $days ): string {
		$z = $days + 719468;
		$era = intdiv( $z >= 0 ? $z : $z - 146096, 146097 );
		$doe = $z - $era * 146097;
		$yoe = intdiv( $doe - intdiv( $doe, 1460 ) + intdiv( $doe, 36524 ) - intdiv( $doe, 146096 ), 365 );
		$doy = $doe - ( 365 * $yoe + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) );
		$mp = intdiv( 5 * $doy + 2, 153 );
		$d = $doy - intdiv( 153 * $mp + 2, 5 ) + 1;
		$m = $mp < 10 ? $mp + 3 : $mp - 9;
		$y = $yoe + $era * 400 + ( $m <= 2 ? 1 : 0 );
		return sprintf( '%04d-%02d-%02d', $y, $m, $d );
	}

	public static function is_date( string $date ): bool {
		return null !== self::day_number( $date );
	}

	public static function add_days( string $date, int $days ): string {
		return self::date_of( self::day_number( $date ) + $days );
	}

	/** 0 for Sunday to 6 for Saturday. */
	public static function weekday( string $date ): int {
		return ( ( self::day_number( $date ) % 7 ) + 7 + 4 ) % 7; // 1970-01-01 was a Thursday.
	}

	/** Minutes from the start of the date of a time from 00:00 to 29:59, or null. */
	public static function minutes( string $time ): ?int {
		if ( ! preg_match( '/^([01][0-9]|2[0-9]):([0-5][0-9])$/D', $time, $m ) ) {
			return null;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	/** HH:MM for minutes from the start of a date. */
	public static function time_of( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * Reads a time someone typed: H:MM or HH:MM, 24-hour, or h:mm am/pm. Returns minutes from the start of the
	 * date, or null. An evening prayer's time before 06:00 is taken to be after midnight (SPEC 3.4, rule
	 * late-times-written), and only evening prayers may be after midnight.
	 *
	 * @param string      $text   What was typed.
	 * @param string|null $prayer The prayer, or null for a time that isn't a daily prayer's.
	 * @param bool        $late   Whether this time may be after midnight at all.
	 */
	public static function read( string $text, ?string $prayer = null, bool $late = false ): ?int {
		if ( ! preg_match( '/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?\s*([ap]\.?m\.?)?$/Di', trim( $text ), $m ) ) {
			return null;
		}
		$hour = (int) $m[1];
		$minute = (int) $m[2];
		if ( $minute > 59 || ( isset( $m[3] ) && '' !== $m[3] && (int) $m[3] > 59 ) ) {
			return null;
		}
		if ( ! empty( $m[4] ) ) {
			if ( $hour < 1 || $hour > 12 ) {
				return null;
			}
			$hour = $hour % 12 + ( 'p' === strtolower( $m[4][0] ) ? 12 : 0 );
		} elseif ( $hour > 29 ) {
			return null;
		}
		$minutes = $hour * 60 + $minute;
		$evening = $late || in_array( $prayer, self::EVENING, true );
		if ( $evening && null !== $prayer && $minutes < 6 * 60 ) {
			$minutes += 24 * 60;
		}
		if ( $minutes >= 24 * 60 && ! $evening ) {
			return null;
		}
		return $minutes;
	}

	/**
	 * Whether a Maghrib or Isha time is in the morning, from 06:00 to 11:59: a time written with 12 hours but no pm,
	 * which the feed would give as the morning (SPEC 3.4, rule late-times-written).
	 */
	public static function is_morning_evening( int $minutes, ?string $prayer ): bool {
		return in_array( $prayer, self::EVENING, true ) && $minutes >= 6 * 60 && $minutes < 12 * 60;
	}

	private static function days_in_month( int $y, int $m ): int {
		if ( 2 === $m ) {
			return ( 0 === $y % 4 && 0 !== $y % 100 ) || 0 === $y % 400 ? 29 : 28;
		}
		return in_array( $m, array( 4, 6, 9, 11 ), true ) ? 30 : 31;
	}
}
