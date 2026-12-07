<?php
/**
 * Imports a timetable from SalahAPI 1.0 CSV (SPEC 8): columns day, sunrise, and <prayer>_athan and <prayer>_iqama.
 * The same rules as the converter on openiqamah.org; and, since there is no validator report here, Maghrib and Isha in
 * the morning are refused rather than warned about (rule late-times-written).
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Csv {

	const FORMATS = array( 'YYYY-MM-DD', 'MM/DD/YYYY', 'DD/MM/YYYY' );
	const MAX_DAYS = 400;
	const MAX_ROWS = 1000;
	const MAX_COLUMNS = 64;
	const MAX_PROBLEMS = 20;

	/**
	 * Reads CSV (RFC 4180): quoted fields with doubled quotes, CRLF or LF line ends, a byte order mark ignored.
	 * Rows with nothing in them are left out. Null when a quoted field isn't closed.
	 *
	 * Bounded, whatever the file: it stops after $max_rows rows, and keeps at most MAX_COLUMNS + 1 fields of a row (one
	 * more than allowed, so that a reader can tell there were too many).
	 *
	 * @return array<int, array{0: int, 1: string[]}>|null Each row with its line number.
	 */
	public static function parse( string $text, int $max_rows = PHP_INT_MAX ): ?array {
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
				self::add_field( $row, $field );
				$field = '';
				$field_start = true;
			} elseif ( "\n" === $c || "\r" === $c ) {
				if ( "\r" === $c && $i + 1 < $length && "\n" === $text[ $i + 1 ] ) {
					$i++;
				}
				self::add_row( $rows, $row, $field, $row_line );
				if ( count( $rows ) >= $max_rows ) {
					return $rows;
				}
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
			self::add_row( $rows, $row, $field, $row_line );
		}
		return $rows;
	}

	private static function add_field( array &$row, string $field ): void {
		if ( count( $row ) <= self::MAX_COLUMNS ) {
			$row[] = $field;
		}
	}

	/** Ends a row: kept unless there is nothing in it. */
	private static function add_row( array &$rows, array $row, string $field, int $line ): void {
		self::add_field( $row, $field );
		if ( '' !== trim( implode( '', $row ) ) ) {
			$rows[] = array( $line, $row );
		}
	}

	/**
	 * Converts SalahAPI CSV to days for the feed, leaving out dates before $from.
	 *
	 * @return array{days: array<string, array>, problems: string[]} Days by date, in date order; and what could not be
	 *     read, by line. A row or prayer with a problem is left out.
	 */
	public static function import( string $text, string $format, string $from ): array {
		$problems = array();
		$more = 0;
		$days = array();
		$problem = function ( string $message ) use ( &$problems, &$more ) {
			if ( count( $problems ) < self::MAX_PROBLEMS ) {
				$problems[] = $message;
			} else {
				$more++;
			}
		};
		if ( ! Text::is_utf8( $text ) ) {
			return array( 'days' => array(), 'problems' => array( 'The file is not UTF-8 text.' ) );
		}
		$rows = self::parse( $text, self::MAX_ROWS + 2 );
		if ( null === $rows ) {
			return array( 'days' => array(), 'problems' => array( 'A quoted field is not closed.' ) );
		}
		if ( ! $rows ) {
			return array( 'days' => array(), 'problems' => array( 'The file is empty.' ) );
		}
		if ( count( $rows[0][1] ) > self::MAX_COLUMNS ) {
			return array(
				'days'     => array(),
				'problems' => array( sprintf( 'Line 1: a timetable has at most %d columns.', self::MAX_COLUMNS ) ),
			);
		}
		$columns = array(); // name => position, the first column with that name
		foreach ( $rows[0][1] as $i => $name ) {
			$name = strtolower( trim( $name ) );
			if ( ! isset( $columns[ $name ] ) ) {
				$columns[ $name ] = $i;
			}
		}
		if ( ! isset( $columns['day'] ) ) {
			return array(
				'days'     => array(),
				'problems' => array( 'Line 1: there is no "day" column. Is the first line the column names?' ),
			);
		}
		if ( count( $rows ) > self::MAX_ROWS + 1 ) {
			$problem( sprintf( 'Only the first %d lines after the column names are read.', self::MAX_ROWS ) );
			$rows = array_slice( $rows, 0, self::MAX_ROWS + 1 );
		}
		foreach ( array_slice( $rows, 1 ) as list( $line, $cells ) ) {
			$cell = function ( string $name ) use ( $columns, $cells ) {
				$i = $columns[ $name ] ?? null;
				return null === $i || ! isset( $cells[ $i ] ) ? '' : trim( $cells[ $i ] );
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
				} elseif ( Times::is_morning_evening( $minutes, $prayer ) ) {
					$problem( sprintf( 'Line %d: %s "%s" would be in the morning: write evening times with 24 hours, such as 19:45, or with pm.', $line, $name, Text::clean( $text, 40 ) ) );
					return null;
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
		if ( $more ) {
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
