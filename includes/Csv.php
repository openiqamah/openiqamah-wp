<?php
/**
 * Imports a timetable from SalahAPI 1.0 CSV (SPEC 8): columns day, sunrise, and <prayer>_athan and <prayer>_iqama.
 * The same rules as the converter on openiqamah.org.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Csv {

	const FORMATS = array( 'YYYY-MM-DD', 'MM/DD/YYYY', 'DD/MM/YYYY' );
	const MAX_DAYS = 400;
	const MAX_PROBLEMS = 20;

	/**
	 * Reads CSV (RFC 4180): quoted fields with doubled quotes, CRLF or LF line ends, a byte order mark ignored.
	 * Rows with nothing in them are left out. Null when a quoted field isn't closed.
	 *
	 * @return array<int, array{0: int, 1: string[]}>|null Each row with its line number.
	 */
	public static function parse( string $text ): ?array {
		$rows = array();
		$row = array();
		$field = '';
		$quoted = false;
		$field_start = true;
		$line = 1;
		$row_line = 1;
		$length = strlen( $text );
		for ( $i = 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ? 3 : 0; $i < $length; $i++ ) {
			$c = $text[ $i ];
			if ( $quoted ) {
				if ( '"' !== $c ) {
					$field .= $c;
					$line += "\n" === $c ? 1 : 0;
				} elseif ( $i + 1 < $length && '"' === $text[ $i + 1 ] ) {
					$field .= '"';
					$i++;
				} else {
					$quoted = false;
				}
			} elseif ( '"' === $c && $field_start ) {
				$quoted = true;
				$field_start = false;
			} elseif ( ',' === $c ) {
				$row[] = $field;
				$field = '';
				$field_start = true;
			} elseif ( "\n" === $c || "\r" === $c ) {
				if ( "\r" === $c && $i + 1 < $length && "\n" === $text[ $i + 1 ] ) {
					$i++;
				}
				$row[] = $field;
				$rows[] = array( $row_line, $row );
				$row = array();
				$field = '';
				$field_start = true;
				$line++;
				$row_line = $line;
			} else {
				$field .= $c;
				$field_start = false;
			}
		}
		if ( $quoted ) {
			return null;
		}
		if ( ! $field_start || $row ) {
			$row[] = $field;
			$rows[] = array( $row_line, $row );
		}
		return array_values(
			array_filter(
				$rows,
				function ( $r ) {
					return '' !== trim( implode( '', $r[1] ) );
				}
			)
		);
	}

	/**
	 * Converts SalahAPI CSV to days for the feed, leaving out dates before $from.
	 *
	 * @return array{days: array<string, array>, problems: string[]} Days by date, in date order; and what could not be
	 *     read, by line. A row or prayer with a problem is left out.
	 */
	public static function import( string $text, string $format, string $from ): array {
		$problems = array();
		$days = array();
		$problem = function ( string $message ) use ( &$problems ) {
			$problems[] = $message;
		};
		if ( ! Text::is_utf8( $text ) ) {
			return array( 'days' => array(), 'problems' => array( 'The file is not UTF-8 text.' ) );
		}
		$rows = self::parse( $text );
		if ( null === $rows ) {
			return array( 'days' => array(), 'problems' => array( 'A quoted field is not closed.' ) );
		}
		if ( ! $rows ) {
			return array( 'days' => array(), 'problems' => array( 'The file is empty.' ) );
		}
		$header = array_map(
			function ( $h ) {
				return strtolower( trim( $h ) );
			},
			$rows[0][1]
		);
		$day_column = array_search( 'day', $header, true );
		if ( false === $day_column ) {
			return array(
				'days'     => array(),
				'problems' => array( 'Line 1: there is no "day" column. Is the first line the column names?' ),
			);
		}
		foreach ( array_slice( $rows, 1 ) as list( $line, $cells ) ) {
			$cell = function ( string $name ) use ( $header, $cells ) {
				$i = array_search( $name, $header, true );
				return false === $i || ! isset( $cells[ $i ] ) ? '' : trim( $cells[ $i ] );
			};
			$date = self::read_date( $cell( 'day' ), $format );
			if ( null === $date ) {
				$problem( sprintf( 'Line %d: "%s" is not a date written %s.', $line, Text::clean( $cell( 'day' ), 40 ), $format ) );
				continue;
			}
			if ( isset( $days[ $date ] ) ) {
				$problem( sprintf( 'Line %d: %s is already on an earlier line.', $line, $date ) );
				continue;
			}
			if ( $date < $from ) {
				continue;
			}
			$time = function ( string $name, ?string $prayer ) use ( $cell, $line, $problem ) {
				$text = $cell( $name );
				if ( '' === $text ) {
					return null;
				}
				$minutes = Times::read( $text, $prayer );
				if ( null === $minutes ) {
					$problem( sprintf( 'Line %d: %s "%s" is not a time, or is after midnight, which only Maghrib and Isha can be.', $line, $name, Text::clean( $text, 40 ) ) );
				}
				return $minutes;
			};
			$day = array( 'date' => $date );
			$sunrise = $time( 'sunrise', null );
			if ( null !== $sunrise ) {
				$day['sunrise'] = Times::time_of( $sunrise );
			}
			foreach ( Times::PRAYERS as $prayer ) {
				$iqamah = $time( $prayer . '_iqama', $prayer );
				$adhan = $time( $prayer . '_athan', $prayer );
				if ( null === $iqamah ) {
					continue;
				}
				if ( null !== $adhan && $iqamah < $adhan ) {
					$problem( sprintf( 'Line %d: the %s iqamah is before its adhan.', $line, $prayer ) );
					continue;
				}
				$day[ $prayer ] = null === $adhan
					? array( 'iqamah' => Times::time_of( $iqamah ) )
					: array(
						'adhan'  => Times::time_of( $adhan ),
						'iqamah' => Times::time_of( $iqamah ),
					);
			}
			$days[ $date ] = $day;
		}
		ksort( $days );
		if ( count( $days ) > self::MAX_DAYS ) {
			$problem( sprintf( 'A feed holds at most %d dates: only the first %d are kept.', self::MAX_DAYS, self::MAX_DAYS ) );
			$days = array_slice( $days, 0, self::MAX_DAYS, true );
		}
		if ( count( $problems ) > self::MAX_PROBLEMS ) {
			$more = count( $problems ) - self::MAX_PROBLEMS;
			$problems = array_slice( $problems, 0, self::MAX_PROBLEMS );
			$problems[] = sprintf( 'And %d more.', $more );
		}
		return array(
			'days'     => $days,
			'problems' => $problems,
		);
	}

	private static function read_date( string $text, string $format ): ?string {
		$date = null;
		if ( 'YYYY-MM-DD' === $format ) {
			$date = $text;
		} elseif ( preg_match( '/^([0-9]{1,2})\/([0-9]{1,2})\/([0-9]{4})$/D', $text, $m ) ) {
			list( $month, $day ) = 'MM/DD/YYYY' === $format ? array( $m[1], $m[2] ) : array( $m[2], $m[1] );
			$date = sprintf( '%s-%02d-%02d', $m[3], $month, $day );
		}
		return null !== $date && Times::is_date( $date ) ? $date : null;
	}
}
