<?php
/**
 * Sunrise and sunset, with NOAA's solar calculator (Jean Meeus, Astronomical Algorithms): the sun's upper edge on the
 * horizon, with standard refraction (zenith 90.833 degrees). Good to about a minute between latitudes 72 N and 72 S.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class Sun {

	/**
	 * Sunrise and sunset on a date, as minutes from the start of that date in the time zone: sunrise rounded down and
	 * sunset rounded up to the minute, so that neither is late. Either is null when the sun doesn't rise or set that
	 * day, as in a polar day or night.
	 *
	 * @return array{0: ?int, 1: ?int}
	 */
	public static function times( string $date, float $latitude, float $longitude, DateTimeZone $zone ): array {
		// The UTC day whose solar noon at this longitude (720 - 4 x longitude minutes after 00:00 UTC) is nearest to
		// noon on the clock that day. Not the UTC date of local noon: in a zone 12 hours or more ahead of UTC, such as
		// New Zealand in summer, that is the day before, and the sun's times would be a day early.
		$noon = new DateTimeImmutable( $date . ' 12:00:00', $zone );
		$utc_day = (int) round( ( $noon->getTimestamp() / 60 - ( 720 - 4.0 * $longitude ) ) / 1440 );
		$jd = $utc_day + 2440587.5; // the Julian day at 00:00 UTC
		$out = array();
		foreach ( array( true, false ) as $rise ) {
			$minutes = self::utc_minutes( $rise, $jd, $latitude, $longitude );
			if ( null !== $minutes ) {
				$minutes = self::utc_minutes( $rise, $jd + $minutes / 1440.0, $latitude, $longitude );
			}
			if ( null === $minutes ) {
				$out[] = null;
				continue;
			}
			$wall = self::wall_minutes( $date, (int) round( $utc_day * 86400 + $minutes * 60 ), $zone );
			$out[] = $rise ? (int) floor( $wall + 1e-9 ) : (int) ceil( $wall - 1e-9 );
		}
		return $out;
	}

	/** The wall-clock minutes from the start of $date of an instant, with seconds as a fraction. */
	private static function wall_minutes( string $date, int $timestamp, DateTimeZone $zone ): float {
		$at = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone );
		$days = Times::day_number( $at->format( 'Y-m-d' ) ) - Times::day_number( $date );
		return $days * 1440 + (int) $at->format( 'G' ) * 60 + (int) $at->format( 'i' ) + (int) $at->format( 's' ) / 60;
	}

	/**
	 * Sunrise or sunset in minutes after 00:00 UTC of the day, or null. $jd is that day's Julian day, plus the
	 * fraction of a day of a first estimate when refining it.
	 */
	private static function utc_minutes( bool $rise, float $jd, float $latitude, float $longitude ): ?float {
		$t = ( $jd - 2451545.0 ) / 36525.0;
		$eq_time = self::equation_of_time( $t );
		$declination = self::declination( $t );
		$lat = deg2rad( $latitude );
		$arg = cos( deg2rad( 90.833 ) ) / ( cos( $lat ) * cos( $declination ) ) - tan( $lat ) * tan( $declination );
		if ( $arg < -1 || $arg > 1 ) {
			return null;
		}
		$hour_angle = rad2deg( acos( $arg ) ) * ( $rise ? 1 : -1 );
		return 720 - 4.0 * ( $longitude + $hour_angle ) - $eq_time;
	}

	private static function mean_longitude( float $t ): float {
		return fmod( 280.46646 + $t * ( 36000.76983 + 0.0003032 * $t ), 360.0 );
	}

	private static function mean_anomaly( float $t ): float {
		return 357.52911 + $t * ( 35999.05029 - 0.0001537 * $t );
	}

	private static function eccentricity( float $t ): float {
		return 0.016708634 - $t * ( 0.000042037 + 0.0000001267 * $t );
	}

	private static function obliquity( float $t ): float {
		$seconds = 21.448 - $t * ( 46.8150 + $t * ( 0.00059 - $t * 0.001813 ) );
		$mean = 23.0 + ( 26.0 + $seconds / 60.0 ) / 60.0;
		return $mean + 0.00256 * cos( deg2rad( 125.04 - 1934.136 * $t ) );
	}

	private static function apparent_longitude( float $t ): float {
		$m = deg2rad( self::mean_anomaly( $t ) );
		$center = sin( $m ) * ( 1.914602 - $t * ( 0.004817 + 0.000014 * $t ) )
			+ sin( 2 * $m ) * ( 0.019993 - 0.000101 * $t ) + sin( 3 * $m ) * 0.000289;
		$true_longitude = self::mean_longitude( $t ) + $center;
		return $true_longitude - 0.00569 - 0.00478 * sin( deg2rad( 125.04 - 1934.136 * $t ) );
	}

	/** The sun's declination, in radians. */
	private static function declination( float $t ): float {
		return asin( sin( deg2rad( self::obliquity( $t ) ) ) * sin( deg2rad( self::apparent_longitude( $t ) ) ) );
	}

	/** The equation of time, in minutes. */
	private static function equation_of_time( float $t ): float {
		$y = tan( deg2rad( self::obliquity( $t ) ) / 2.0 ) ** 2;
		$l0 = deg2rad( self::mean_longitude( $t ) );
		$e = self::eccentricity( $t );
		$m = deg2rad( self::mean_anomaly( $t ) );
		$value = $y * sin( 2.0 * $l0 ) - 2.0 * $e * sin( $m ) + 4.0 * $e * $y * sin( $m ) * cos( 2.0 * $l0 )
			- 0.5 * $y * $y * sin( 4.0 * $l0 ) - 1.25 * $e * $e * sin( 2.0 * $m );
		return rad2deg( $value ) * 4.0;
	}
}
