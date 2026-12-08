<?php
/**
 * The plugin's settings: their defaults, and turning what the settings form sends into settings that always make a
 * valid feed. Needs nothing of WordPress but __() for its messages, which the tests stand in for.
 *
 * Iqamah times come from schedules: weekly tables of times, each in effect from its date until the next one starts.
 * A cell holds a time, "none" (no congregation that day), nothing (the feed doesn't say), or for Maghrib "+N", which
 * is N minutes after sunset. Exceptions change one prayer on one date.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'openiqamah_settings';
	const MAX_SCHEDULES = 20;
	const MAX_EXCEPTIONS = 200;
	const MAX_SESSIONS = 10;
	const MAX_NO_JUMUAH = 50;
	const MAX_SPECIAL = 100;
	const MAX_AFTER_SUNSET = 90;

	/** The settings of a new installation. */
	public static function defaults(): array {
		return array(
			'name'        => '',
			'timezone'    => '',
			'address'     => '',
			'latitude'    => null,
			'longitude'   => null,
			'schedules'   => array( self::empty_schedule( '' ) ),
			'exceptions'  => array(),
			'jumuah'      => array(),
			'no_jumuah'   => array(),
			'special'     => array(),
			'days'        => 30,
			'max_age'     => 3600,
			'home_link'   => true,
			'static_file' => false,
			'modified'    => 0,
		);
	}

	/** A schedule with no times, in effect from $from ('' for the first one). */
	public static function empty_schedule( string $from ): array {
		$times = array();
		foreach ( Times::PRAYERS as $prayer ) {
			$times[ $prayer ] = array_fill_keys( array( 'all', 0, 1, 2, 3, 4, 5, 6 ), '' );
		}
		return array(
			'from'  => $from,
			'times' => $times,
		);
	}

	/** Whether a time zone name can be used: one PHP knows, written as IANA writes it. */
	public static function is_timezone( string $name ): bool {
		return strlen( $name ) <= 64 && preg_match( '/^[A-Za-z_]+(\/[A-Za-z0-9_+-]+)*$/D', $name )
			&& in_array( $name, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true );
	}

	/**
	 * Turns what the form sent into settings. Anything that can't be used is left out, with a message saying why.
	 * Exceptions and special prayers dated before yesterday are removed, since they will never be in the feed again.
	 * Yesterday's stay: the feed keeps yesterday while one of its times written from 24:00 is still to come.
	 *
	 * @param mixed  $input What the form sent, or settings to check again.
	 * @param string $today Today in the masjid's time zone (or the site's, when it has none yet).
	 * @return array{0: array, 1: string[]} The settings, and messages for the person who sent them.
	 */
	public static function sanitize( $input, string $today ): array {
		$input = is_array( $input ) ? $input : array();
		$errors = array();
		$out = self::defaults();

		$out['name'] = Text::clean( $input['name'] ?? '', 200 );
		if ( '' === $out['name'] ) {
			$errors[] = __( "The masjid's name is required: there is no feed without it.", 'openiqamah' );
		}
		$zone = Text::clean( $input['timezone'] ?? '', 64 );
		if ( self::is_timezone( $zone ) ) {
			$out['timezone'] = $zone;
		} elseif ( '' === $zone ) {
			$errors[] = __( 'Choose a time zone: there is no feed without it.', 'openiqamah' );
		} else {
			/* translators: %s: what was sent as the time zone. */
			$errors[] = sprintf( __( '"%s" is not a time zone.', 'openiqamah' ), $zone );
		}
		$out['address'] = Text::clean( $input['address'] ?? '', 300 );

		$coordinates = array();
		foreach ( array( 'latitude' => 90, 'longitude' => 180 ) as $key => $limit ) {
			$value = $input[ $key ] ?? null;
			// A stored number stays a number: PHP 7.4 writes a float as text the way the locale does, and "40,7128" is
			// not a number.
			if ( ! is_int( $value ) && ! is_float( $value ) ) {
				$value = trim( (string) ( is_scalar( $value ) ? $value : '' ) );
				if ( '' === $value ) {
					continue;
				}
				$value = is_numeric( $value ) ? (float) $value : null;
			}
			if ( null === $value || ! is_finite( (float) $value ) || abs( (float) $value ) > $limit ) {
				$errors[] = 'latitude' === $key
					? __( 'Latitude must be a number from -90 to 90.', 'openiqamah' )
					: __( 'Longitude must be a number from -180 to 180.', 'openiqamah' );
				continue;
			}
			$coordinates[ $key ] = round( (float) $value, 6 );
		}
		if ( 2 === count( $coordinates ) ) {
			$out['latitude'] = $coordinates['latitude'];
			$out['longitude'] = $coordinates['longitude'];
		} elseif ( $coordinates ) {
			$errors[] = __( 'Give both the latitude and the longitude, or neither.', 'openiqamah' );
		}
		$has_coordinates = null !== $out['latitude'];

		$yesterday = Times::add_days( $today, -1 );
		$out['schedules'] = self::schedules( $input['schedules'] ?? array(), $has_coordinates, $today, $errors );
		$out['exceptions'] = self::exceptions( $input['exceptions'] ?? array(), $yesterday, $errors );
		$out['jumuah'] = self::sessions( $input['jumuah'] ?? array(), $errors );
		$out['no_jumuah'] = self::no_jumuah( $input['no_jumuah'] ?? array(), $today, $errors );
		$out['special'] = self::special( $input['special'] ?? array(), $yesterday, $errors );

		$out['days'] = self::number( $input['days'] ?? 30, 14, 60, 30 );
		$out['max_age'] = self::number( $input['max_age'] ?? 3600, 300, 86400, 3600 );
		$out['home_link'] = ! empty( $input['home_link'] );
		$out['static_file'] = ! empty( $input['static_file'] );
		$out['modified'] = (int) ( $input['modified'] ?? 0 );
		return array( $out, $errors );
	}

	/** The settings without when they were saved, to tell whether anything changed. */
	public static function content( array $settings ): array {
		unset( $settings['modified'] );
		return $settings;
	}

	private static function rows( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	private static function field( array $row, string $key ): string {
		return is_scalar( $row[ $key ] ?? null ) ? trim( (string) $row[ $key ] ) : '';
	}

	private static function removed( array $row ): bool {
		return ! empty( $row['remove'] );
	}

	private static function number( $value, int $min, int $max, int $default ): int {
		return is_numeric( $value ) ? max( $min, min( $max, (int) $value ) ) : $default;
	}

	/** A cell of a schedule: '' | 'none' | 'HH:MM' | '+N' (Maghrib only). Null when it can't be read. */
	private static function cell( string $text, string $prayer, bool $has_coordinates, ?string &$error ): ?string {
		$error = null;
		$text = strtolower( trim( $text ) );
		if ( '' === $text ) {
			return '';
		}
		if ( in_array( $text, array( 'none', 'no', '-' ), true ) ) {
			return 'none';
		}
		if ( preg_match( '/^(?:sunset)?\s*\+\s*([0-9]{1,2})$/D', $text, $m ) ) {
			if ( 'maghrib' !== $prayer ) {
				$error = __( 'Only Maghrib can be a number of minutes after sunset.', 'openiqamah' );
				return null;
			}
			if ( ! $has_coordinates ) {
				$error = __( "Maghrib after sunset needs the masjid's latitude and longitude.", 'openiqamah' );
				return null;
			}
			if ( (int) $m[1] > self::MAX_AFTER_SUNSET ) {
				/* translators: %d: a number of minutes. */
				$error = sprintf( __( 'Maghrib can be at most %d minutes after sunset.', 'openiqamah' ), self::MAX_AFTER_SUNSET );
				return null;
			}
			return '+' . (int) $m[1];
		}
		$minutes = Times::read( $text, $prayer );
		if ( null === $minutes ) {
			/* translators: %s: what was typed. */
			$error = sprintf( __( '"%s" is not a time (such as 13:30 or 1:30 pm), "none", or empty.', 'openiqamah' ), $text );
			return null;
		}
		// A time written with 12 hours and no pm is not published as the night or the morning: it is asked for again.
		$error = Times::doubt( $text, $minutes, $prayer );
		return null === $error ? Times::time_of( $minutes ) : null;
	}

	private static function schedules( $input, bool $has_coordinates, string $today, array &$errors ): array {
		$schedules = array();
		$first = true;
		foreach ( self::rows( $input ) as $row ) {
			$from = self::field( $row, 'from' );
			$schedule = self::empty_schedule( $first ? '' : $from );
			$filled = false;
			foreach ( Times::PRAYERS as $prayer ) {
				$cells = is_array( $row['times'][ $prayer ] ?? null ) ? $row['times'][ $prayer ] : array();
				foreach ( array_keys( $schedule['times'][ $prayer ] ) as $key ) {
					$text = is_scalar( $cells[ $key ] ?? null ) ? (string) $cells[ $key ] : '';
					$value = self::cell( $text, $prayer, $has_coordinates, $error );
					if ( null === $value ) {
						$label = Times::labels()[ $prayer ];
						if ( $first ) {
							/* translators: 1: a prayer, 2: what is wrong with the time written for it. */
							$errors[] = sprintf( __( '%1$s: %2$s', 'openiqamah' ), $label, $error );
						} else {
							/* translators: 1: a prayer, 2: the date a schedule starts, 3: what is wrong with the time written for it. */
							$errors[] = sprintf( __( '%1$s (from %2$s): %3$s', 'openiqamah' ), $label, $from, $error );
						}
						$value = '';
					}
					$schedule['times'][ $prayer ][ $key ] = $value;
					$filled = $filled || '' !== $value;
				}
			}
			if ( $first ) {
				$first = false;
				$schedules[] = $schedule;
				continue;
			}
			if ( self::removed( $row ) || ( '' === $from && ! $filled ) ) {
				continue;
			}
			if ( ! Times::is_date( $from ) ) {
				if ( '' === $from ) {
					$errors[] = __( 'A new schedule needs the date it starts.', 'openiqamah' );
				} else {
					/* translators: %s: what was sent as a date. */
					$errors[] = sprintf( __( '"%s" is not a date (YYYY-MM-DD).', 'openiqamah' ), $from );
				}
				continue;
			}
			$schedules[] = $schedule;
		}
		if ( ! $schedules ) {
			$schedules[] = self::empty_schedule( '' );
		}
		$later = array_slice( $schedules, 1 );
		usort(
			$later,
			function ( $a, $b ) {
				return strcmp( $a['from'], $b['from'] );
			}
		);
		$schedules = self::in_force( array_merge( array( $schedules[0] ), $later ), $today );
		$kept = array( $schedules[0] );
		foreach ( array_slice( $schedules, 1 ) as $schedule ) {
			if ( end( $kept )['from'] !== $schedule['from'] ) {
				$kept[] = $schedule;
			} else {
				/* translators: %s: a date. */
				$errors[] = sprintf( __( 'Two schedules start on %s: the second is left out.', 'openiqamah' ), $schedule['from'] );
			}
		}
		return array_slice( $kept, 0, self::MAX_SCHEDULES );
	}

	/**
	 * The schedules as they stand on $today: one that has started takes the place of those before it, as the first.
	 * Saving does this, and so does the settings page before it shows them: the first table is then always the
	 * schedule in force, and a change made to it is kept.
	 *
	 * @param array  $schedules The first schedule, then the later ones in the order of their dates.
	 * @param string $today     Today in the masjid's time zone.
	 */
	public static function in_force( array $schedules, string $today ): array {
		$schedules = array_values( $schedules );
		if ( ! $schedules ) {
			return array( self::empty_schedule( '' ) );
		}
		$first = $schedules[0];
		$later = array();
		foreach ( array_slice( $schedules, 1 ) as $schedule ) {
			if ( $schedule['from'] <= $today ) {
				$first = array_merge( $schedule, array( 'from' => '' ) );
			} else {
				$later[] = $schedule;
			}
		}
		return array_merge( array( $first ), $later );
	}

	private static function exceptions( $input, string $from, array &$errors ): array {
		$out = array();
		foreach ( self::rows( $input ) as $row ) {
			$date = self::field( $row, 'date' );
			$text = self::field( $row, 'iqamah' );
			if ( self::removed( $row ) || ( '' === $date && '' === $text ) ) {
				continue;
			}
			$prayer = self::field( $row, 'prayer' );
			if ( ! Times::is_date( $date ) || ! in_array( $prayer, Times::PRAYERS, true ) ) {
				/* translators: %s: what was sent as a date. */
				$errors[] = sprintf( __( 'An exception needs a date (YYYY-MM-DD) and a prayer: "%s" is left out.', 'openiqamah' ), $date );
				continue;
			}
			if ( $date < $from ) {
				continue;
			}
			$value = self::cell( $text, $prayer, false, $error );
			if ( null === $value || '' === $value || '+' === $value[0] ) {
				$why = null === $error || false !== strpos( $text, '+' ) ? __( 'give a time, or "none".', 'openiqamah' ) : $error;
				/* translators: 1: a date, 2: what is wrong with the time written for it. */
				$errors[] = sprintf( __( 'The exception on %1$s: %2$s', 'openiqamah' ), $date, $why );
				continue;
			}
			$out[ "$date $prayer" ] = array(
				'date'   => $date,
				'prayer' => $prayer,
				'iqamah' => $value,
				'note'   => Text::clean( $row['note'] ?? '', 300 ),
			);
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_EXCEPTIONS );
	}

	private static function sessions( $input, array &$errors ): array {
		$out = array();
		foreach ( self::rows( $input ) as $row ) {
			$khutbah = self::field( $row, 'khutbah' );
			if ( self::removed( $row ) || '' === $khutbah ) {
				continue;
			}
			$start = self::jumuah_time( $khutbah, $errors );
			if ( null === $start ) {
				continue;
			}
			$session = array( 'khutbah' => $start );
			$iqamah = self::field( $row, 'iqamah' );
			$iqamah = '' === $iqamah ? null : self::jumuah_time( $iqamah, $errors );
			if ( null !== $iqamah ) {
				$session['iqamah'] = $iqamah;
			}
			$language = self::field( $row, 'language' );
			if ( '' !== $language ) {
				if ( preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D', $language ) && strlen( $language ) <= 35 ) {
					$session['language'] = $language;
				} else {
					/* translators: %s: what was typed as the language. */
					$errors[] = sprintf( __( 'Jumu\'ah: "%s" is not a language tag, such as en, ar or ur.', 'openiqamah' ), $language );
				}
			}
			foreach ( array( 'khateeb', 'location' ) as $key ) {
				$text = Text::clean( $row[ $key ] ?? '', 200 );
				if ( '' !== $text ) {
					$session[ $key ] = $text;
				}
			}
			$out[] = $session;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['khutbah'], $b['khutbah'] );
			}
		);
		return array_slice( $out, 0, self::MAX_SESSIONS );
	}

	/** A Jumu'ah time as HH:MM, or null, with a message, when it can't be used. */
	private static function jumuah_time( string $text, array &$errors ): ?string {
		$minutes = Times::read( $text );
		if ( null === $minutes ) {
			/* translators: %s: what was typed. */
			$errors[] = sprintf( __( 'Jumu\'ah: "%s" is not a time.', 'openiqamah' ), $text );
			return null;
		}
		$doubt = Times::doubt( $text, $minutes, 'jumuah' );
		if ( null !== $doubt ) {
			/* translators: %s: what is wrong with a time. */
			$errors[] = sprintf( __( "Jumu'ah: %s", 'openiqamah' ), $doubt );
			return null;
		}
		return Times::time_of( $minutes );
	}

	private static function no_jumuah( $input, string $today, array &$errors ): array {
		$out = array();
		foreach ( self::rows( $input ) as $row ) {
			$date = self::field( $row, 'date' );
			if ( self::removed( $row ) || '' === $date ) {
				continue;
			}
			if ( ! Times::is_date( $date ) || 5 !== Times::weekday( $date ) ) {
				/* translators: %s: what was sent as a date. */
				$errors[] = sprintf( __( 'No Jumu\'ah: "%s" is not a Friday (YYYY-MM-DD).', 'openiqamah' ), $date );
				continue;
			}
			if ( $date >= $today ) {
				$out[ $date ] = array(
					'date' => $date,
					'note' => Text::clean( $row['note'] ?? '', 300 ),
				);
			}
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_NO_JUMUAH );
	}

	private static function special( $input, string $from, array &$errors ): array {
		$out = array();
		foreach ( self::rows( $input ) as $row ) {
			$date = self::field( $row, 'date' );
			$name = Text::clean( $row['name'] ?? '', 100 );
			$times = $row['times'] ?? '';
			$times = is_array( $times ) ? $times : explode( ',', is_scalar( $times ) ? (string) $times : '' );
			$times = array_values( array_filter( array_map( 'trim', array_filter( $times, 'is_scalar' ) ), 'strlen' ) );
			if ( self::removed( $row ) || ( '' === $date && '' === $name && ! $times ) ) {
				continue;
			}
			if ( ! Times::is_date( $date ) || '' === $name || ! $times ) {
				/* translators: %s: the name of a special prayer. */
				$errors[] = sprintf( __( 'A special prayer needs a date (YYYY-MM-DD), a name and at least one time: "%s" is left out.', 'openiqamah' ), $name );
				continue;
			}
			if ( $date < $from ) {
				continue;
			}
			$read = array();
			foreach ( array_slice( $times, 0, 10 ) as $text ) {
				$minutes = Times::read( $text, null, true );
				if ( null === $minutes ) {
					/* translators: 1: the name of a special prayer, 2: a date, 3: what was typed as a time. */
					$errors[] = sprintf( __( '%1$s on %2$s: "%3$s" is not a time.', 'openiqamah' ), $name, $date, $text );
				} else {
					$read[] = Times::time_of( $minutes );
				}
			}
			if ( ! $read ) {
				continue;
			}
			sort( $read );
			$special = array(
				'date'  => $date,
				'name'  => $name,
				'times' => array_values( array_unique( $read ) ),
			);
			foreach ( array( 'location' => 200, 'note' => 300 ) as $key => $max ) {
				$text = Text::clean( $row[ $key ] ?? '', $max );
				if ( '' !== $text ) {
					$special[ $key ] = $text;
				}
			}
			$out[] = $special;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['date'] . $a['times'][0], $b['date'] . $b['times'][0] );
			}
		);
		return array_slice( $out, 0, self::MAX_SPECIAL );
	}
}
