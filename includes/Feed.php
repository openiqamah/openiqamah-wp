<?php
/**
 * Makes the feed from the settings: from today in the masjid's time zone, for the number of days the settings say.
 * Yesterday comes first while one of its times written from 24:00 is still to come. Doesn't need WordPress, so that it
 * can be tested alone.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class Feed {

	/**
	 * The feed, as an array to encode as JSON; null when the settings don't make one yet (no name or time zone).
	 *
	 * @param array                 $settings Sanitized settings (Settings::sanitize).
	 * @param array                 $imported Imported days: array{days: array<string, array>, modified: int}.
	 * @param DateTimeImmutable     $now      The current time.
	 * @param string|null           $website  The masjid's https:// website, or null.
	 */
	public static function build( array $settings, array $imported, DateTimeImmutable $now, ?string $website ): ?array {
		// Settings saved before Text::clean removed everything it does now. Here, and not only in encode(), because the
		// shortcode and the block show this array too.
		$settings = self::stripped( $settings );
		if ( '' === $settings['name'] || ! Settings::is_timezone( $settings['timezone'] ) ) {
			return null;
		}
		$zone = new DateTimeZone( $settings['timezone'] );
		$local = $now->setTimezone( $zone );
		$today = $local->format( 'Y-m-d' );

		$masjid = array(
			'name'     => $settings['name'],
			'timezone' => $settings['timezone'],
		);
		if ( null !== $website && 0 === strpos( $website, 'https://' ) && strlen( $website ) <= 2048 ) {
			$masjid['website'] = $website;
		}
		if ( '' !== $settings['address'] ) {
			$masjid['address'] = $settings['address'];
		}
		if ( null !== $settings['latitude'] ) {
			$masjid['latitude'] = (float) $settings['latitude'];
			$masjid['longitude'] = (float) $settings['longitude'];
		}

		$exceptions = array();
		foreach ( $settings['exceptions'] as $e ) {
			$exceptions[ $e['date'] ][ $e['prayer'] ] = $e;
		}
		// Yesterday stays while one of its times written from 24:00 is still to come (SPEC 3.4): at 00:10, yesterday's
		// Isha at 24:30 or Qiyam at 26:00 is where people are about to go. $first is the first date of the feed.
		$yesterday = Times::add_days( $today, -1 );
		$before = self::day( $yesterday, $settings, $imported['days'][ $yesterday ] ?? null, $exceptions[ $yesterday ] ?? array(), $zone );
		$latest = self::latest( $before, $settings['special'] );
		$clock = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$first = $latest - 24 * 60 >= $clock ? $yesterday : $today;
		$days = $first === $yesterday ? array( $before ) : array();
		for ( $i = 0; $i < $settings['days']; $i++ ) {
			$date = Times::add_days( $today, $i );
			$days[] = self::day( $date, $settings, $imported['days'][ $date ] ?? null, $exceptions[ $date ] ?? array(), $zone );
		}

		// When the content last changed: the settings, an import, or when the oldest date left. Today's last date came
		// in at the start of today; yesterday left then too, or the minute after the last of its times after midnight.
		$left = $first === $today && $latest >= 24 * 60 ? Times::time_of( $latest - 24 * 60 + 1 ) : '00:00';
		$rolled = new DateTimeImmutable( $today . ' ' . $left . ':00', $zone );
		$updated = max( (int) $settings['modified'], (int) ( $imported['modified'] ?? 0 ), $rolled->getTimestamp() );
		$feed = array(
			'openiqamah' => '0.1',
			'masjid'     => $masjid,
			'updatedAt'  => gmdate( 'Y-m-d\TH:i:s\Z', $updated ),
			'days'       => $days,
		);

		$jumuah = $settings['jumuah'];
		$last = Times::add_days( $today, max( $settings['days'] - 1, 0 ) );
		foreach ( $settings['no_jumuah'] as $cancelled ) {
			if ( $cancelled['date'] < $first || $cancelled['date'] > $last ) {
				continue;
			}
			$entry = array(
				'date'    => $cancelled['date'],
				'khutbah' => null,
			);
			if ( '' !== $cancelled['note'] ) {
				$entry['note'] = $cancelled['note'];
			}
			$jumuah[] = $entry;
		}
		if ( $jumuah ) {
			$feed['jumuah'] = $jumuah;
		}
		$special = array_values(
			array_filter(
				$settings['special'],
				function ( $s ) use ( $first ) {
					return $s['date'] >= $first;
				}
			)
		);
		if ( $special ) {
			$feed['special'] = $special;
		}
		$feed['openiqamah'] = self::version( $feed );
		return $feed;
	}

	/**
	 * The oldest version the feed is valid in (rule oldest-version): 0.2 only for what 0.1 can't say, which is a
	 * time after midnight, an additional congregation, or no Jumu'ah on a date.
	 */
	public static function version( array $feed ): string {
		foreach ( $feed['days'] as $day ) {
			foreach ( Times::EVENING as $prayer ) {
				if ( isset( $day[ $prayer ] ) && ( self::late( $day[ $prayer ]['iqamah'] ) || self::late( $day[ $prayer ]['adhan'] ?? null ) ) ) {
					return '0.2';
				}
			}
			foreach ( Times::PRAYERS as $prayer ) {
				if ( isset( $day[ $prayer ]['additional'] ) ) {
					return '0.2';
				}
			}
		}
		foreach ( $feed['jumuah'] ?? array() as $j ) {
			if ( null === $j['khutbah'] ) {
				return '0.2';
			}
		}
		foreach ( $feed['special'] ?? array() as $s ) {
			foreach ( $s['times'] as $time ) {
				if ( self::late( $time ) ) {
					return '0.2';
				}
			}
		}
		return count( $feed['jumuah'] ?? array() ) > 100 ? '0.2' : '0.1';
	}

	/**
	 * The feed as JSON: UTF-8, without escaped slashes or characters, so that it is small and readable. Every string
	 * goes through Text::strip once more, whatever made the array.
	 */
	public static function encode( array $feed ): string {
		return json_encode( self::stripped( $feed ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
	}

	/**
	 * $data with every string, at any depth, without the characters Text::strip removes, and trimmed. A string that
	 * isn't UTF-8 is left as it is, for json_encode to refuse: Text::strip would make it '' without a word.
	 */
	private static function stripped( array $data ): array {
		array_walk_recursive(
			$data,
			static function ( &$value ): void {
				if ( is_string( $value ) && Text::is_utf8( $value ) ) {
					$value = trim( Text::strip( $value ) );
				}
			}
		);
		return $data;
	}

	private static function late( ?string $time ): bool {
		return null !== $time && Times::minutes( $time ) >= 24 * 60;
	}

	/**
	 * The last time of a day, in minutes from the start of its date: of its prayers, and of the special prayers on its
	 * date. 0 when it has none.
	 */
	private static function latest( array $day, array $special ): int {
		$times = array();
		foreach ( Times::PRAYERS as $prayer ) {
			$times[] = $day[ $prayer ]['iqamah'] ?? null;
			$times[] = $day[ $prayer ]['adhan'] ?? null;
		}
		foreach ( $special as $s ) {
			if ( $s['date'] === $day['date'] ) {
				$times = array_merge( $times, $s['times'] );
			}
		}
		$latest = 0;
		foreach ( $times as $time ) {
			$latest = max( $latest, is_string( $time ) ? (int) Times::minutes( $time ) : 0 );
		}
		return $latest;
	}

	private static function day( string $date, array $settings, ?array $imported, array $exceptions, DateTimeZone $zone ): array {
		$sun = null;
		$sun_times = function () use ( &$sun, $date, $settings, $zone ) {
			if ( null === $sun ) {
				$sun = null === $settings['latitude'] ? array( null, null )
					: Sun::times( $date, (float) $settings['latitude'], (float) $settings['longitude'], $zone );
			}
			return $sun;
		};

		if ( null !== $imported ) {
			$day = $imported;
		} else {
			$day = array( 'date' => $date );
			$schedule = $settings['schedules'][0];
			foreach ( $settings['schedules'] as $s ) {
				if ( $s['from'] <= $date ) {
					$schedule = $s;
				}
			}
			$weekday = Times::weekday( $date );
			foreach ( Times::PRAYERS as $prayer ) {
				$cell = $schedule['times'][ $prayer ][ $weekday ];
				$cell = '' === $cell ? $schedule['times'][ $prayer ]['all'] : $cell;
				if ( '' === $cell ) {
					continue;
				}
				if ( 'none' === $cell ) {
					$day[ $prayer ] = array( 'iqamah' => null );
				} elseif ( '+' === $cell[0] ) {
					$sunset = $sun_times()[1];
					$late = null !== $sunset && $sunset + (int) substr( $cell, 1 ) >= 30 * 60;
					if ( null !== $sunset && $sunset >= 12 * 60 && ! $late ) {
						$day['maghrib'] = array(
							'adhan'  => Times::time_of( $sunset ),
							'iqamah' => Times::time_of( $sunset + (int) substr( $cell, 1 ) ),
						);
					}
				} else {
					$day[ $prayer ] = array( 'iqamah' => $cell );
				}
			}
		}
		if ( ! isset( $day['sunrise'] ) && null !== $settings['latitude'] ) {
			$sunrise = $sun_times()[0];
			if ( null !== $sunrise && $sunrise >= 0 && $sunrise < 24 * 60 ) {
				$day['sunrise'] = Times::time_of( $sunrise );
			}
		}

		$notes = array();
		foreach ( Times::PRAYERS as $prayer ) {
			if ( ! isset( $exceptions[ $prayer ] ) ) {
				continue;
			}
			$e = $exceptions[ $prayer ];
			if ( 'none' === $e['iqamah'] ) {
				$day[ $prayer ] = array( 'iqamah' => null );
			} else {
				$adhan = $day[ $prayer ]['adhan'] ?? null;
				$day[ $prayer ] = null !== $adhan && Times::minutes( $adhan ) <= Times::minutes( $e['iqamah'] )
					? array(
						'adhan'  => $adhan,
						'iqamah' => $e['iqamah'],
					)
					: array( 'iqamah' => $e['iqamah'] );
			}
			if ( '' !== $e['note'] ) {
				$notes[] = $e['note'];
			}
		}
		if ( $notes ) {
			$day['note'] = mb_substr( implode( ' ', $notes ), 0, 300, 'UTF-8' );
		}

		// Keys in the order SPEC 3.5 shows them.
		$ordered = array( 'date' => $date );
		foreach ( array_merge( array( 'sunrise' ), Times::PRAYERS, array( 'note' ) ) as $key ) {
			if ( isset( $day[ $key ] ) || array_key_exists( $key, $day ) ) {
				$ordered[ $key ] = $day[ $key ];
			}
		}
		return $ordered;
	}
}
