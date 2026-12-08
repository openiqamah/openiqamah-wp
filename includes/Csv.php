<?php
/**
 * Imports a timetable from SalahAPI 1.0 CSV (SPEC 8): columns day, sunrise, and <prayer>_athan and <prayer>_iqama.
 * The same rules as the converter on openiqamah.org; and, since there is no validator report here, a time that can't
 * be right for its prayer, such as Maghrib in the morning, is refused rather than warned about (rule
 * late-times-written). What is imported replaces the schedule, so a file that doesn't fit is refused whole rather
 * than imported in part: one with no iqamah column, or with its dates in another order than the one chosen.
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
	 * @param string $text      The file.
	 * @param int    $max_rows  The most rows to read.
	 * @param string $separator What is between fields: a comma, or the semicolon some spreadsheets write.
	 * @return array<int, array{0: int, 1: string[]}>|null Each row with its line number.
	 */
	public static function parse( string $text, int $max_rows = PHP_INT_MAX, string $separator = ',' ): ?array {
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
			} elseif ( $separator === $c ) {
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

	/** The names of the columns that are read. */
	private static function known_columns(): array {
		$known = array( 'day', 'sunrise' );
		foreach ( Times::PRAYERS as $prayer ) {
			$known[] = $prayer . '_athan';
			$known[] = $prayer . '_iqama';
		}
		return $known;
	}

	/** What is between fields: a semicolon when the first line has more of them than commas, as some spreadsheets write. */
	private static function separator( string $text ): string {
		$first = substr( $text, 0, strcspn( $text, "\r\n" ) );
		return substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
	}

	/**
	 * The other order of day and month, when the dates of the file fit it better than the order chosen: more of them
	 * follow the line before by one day, or as many do and more of them are dates. Null when the order chosen fits.
	 * A timetable has a line a day, so the first says most: 1 to 12 December written DD/MM/YYYY are dates in either
	 * order, a month apart in the wrong one. One mistyped line doesn't outweigh that.
	 *
	 * @param string[] $dates  The day column, in the order of the lines.
	 * @param string   $format The order chosen.
	 */
	private static function better_order( array $dates, string $format ): ?string {
		if ( 'YYYY-MM-DD' === $format ) {
			return null;
		}
		$other = 'MM/DD/YYYY' === $format ? 'DD/MM/YYYY' : 'MM/DD/YYYY';
		$score = array();
		foreach ( array( $format, $other ) as $order ) {
			$fit = 0;
			$follow = 0;
			$before = null;
			foreach ( $dates as $text ) {
				$date = self::read_date( $text, $order );
				$day = null === $date ? null : Times::day_number( $date );
				$fit += null === $day ? 0 : 1;
				$follow += null !== $day && null !== $before && $day === $before + 1 ? 1 : 0;
				$before = $day;
			}
			$score[] = array( $follow, $fit );
		}
		return $score[1] > $score[0] ? $other : null;
	}

	/**
	 * Converts SalahAPI CSV to days for the feed, leaving out dates before $from.
	 *
	 * @return array{days: array<string, array>, problems: string[]} Days by date, in date order; and what could not be
	 *     read, by line. A row or prayer with a problem is left out. No days at all when the file doesn't fit.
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
		$refused = function ( string $message ) {
			return array(
				'days'     => array(),
				'problems' => array( $message ),
			);
		};
		if ( ! Text::is_utf8( $text ) ) {
			return $refused( __( 'The file is not UTF-8 text.', 'openiqamah' ) );
		}
		$rows = self::parse( $text, self::MAX_ROWS + 2, self::separator( $text ) );
		if ( null === $rows ) {
			return $refused( __( 'A quoted field is not closed.', 'openiqamah' ) );
		}
		if ( ! $rows ) {
			return $refused( __( 'The file is empty.', 'openiqamah' ) );
		}
		if ( count( $rows[0][1] ) > self::MAX_COLUMNS ) {
			/* translators: %d: a number of columns. */
			return $refused( sprintf( __( 'Line 1: a timetable has at most %d columns.', 'openiqamah' ), self::MAX_COLUMNS ) );
		}
		$columns = array(); // name => position, the first column with that name
		$unknown = array();
		$known = self::known_columns();
		foreach ( $rows[0][1] as $i => $name ) {
			$name = strtolower( trim( $name ) );
			if ( ! isset( $columns[ $name ] ) ) {
				$columns[ $name ] = $i;
				if ( '' !== $name && ! in_array( $name, $known, true ) ) {
					$unknown[] = '"' . Text::clean( $name, 40 ) . '"';
				}
			}
		}
		if ( ! isset( $columns['day'] ) ) {
			return $refused( __( 'Line 1: there is no "day" column. Is the first line the column names?', 'openiqamah' ) );
		}
		$not_read = '';
		if ( $unknown ) {
			$named = implode( ', ', array_slice( $unknown, 0, 10 ) ) . ( count( $unknown ) > 10 ? ', …' : '' );
			/* translators: %s: names of columns, between quotes. */
			$not_read = sprintf( __( 'Line 1: these columns are not read: %s. The columns are day, sunrise, and fajr_athan, fajr_iqama and so on for each prayer.', 'openiqamah' ), $named );
		}
		if ( ! array_filter(
			Times::PRAYERS,
			function ( $prayer ) use ( $columns ) {
				return isset( $columns[ $prayer . '_iqama' ] );
			}
		) ) {
			$none = __( 'Line 1: there is no iqamah column, such as fajr_iqama.', 'openiqamah' );
			return array(
				'days'     => array(),
				'problems' => '' === $not_read ? array( $none ) : array( $none, $not_read ),
			);
		}
		if ( count( $rows ) > self::MAX_ROWS + 1 ) {
			/* translators: %d: a number of lines. */
			$problem( sprintf( __( 'Only the first %d lines after the column names are read.', 'openiqamah' ), self::MAX_ROWS ) );
			$rows = array_slice( $rows, 0, self::MAX_ROWS + 1 );
		}
		if ( '' !== $not_read ) {
			$problem( $not_read );
		}
		$dates = array();
		foreach ( array_slice( $rows, 1 ) as $row ) {
			$dates[] = trim( $row[1][ $columns['day'] ] ?? '' );
		}
		$better = self::better_order( $dates, $format );
		if ( null !== $better ) {
			/* translators: 1: how the file writes dates, such as DD/MM/YYYY, 2: the way that was chosen. */
			return $refused( sprintf( __( 'The dates in the file look as if they are written %1$s, not %2$s. Choose %1$s and import it again. If they are %2$s after all, write them as YYYY-MM-DD.', 'openiqamah' ), $better, $format ) );
		}
		$labels = Times::labels();
		foreach ( array_slice( $rows, 1 ) as list( $line, $cells ) ) {
			$cell = function ( string $name ) use ( $columns, $cells ) {
				$i = $columns[ $name ] ?? null;
				return null === $i || ! isset( $cells[ $i ] ) ? '' : trim( $cells[ $i ] );
			};
			$date = self::read_date( $cell( 'day' ), $format );
			if ( null === $date ) {
				/* translators: 1: a line number, 2: what the line has as its date, 3: how dates are written, such as DD/MM/YYYY. */
				$problem( sprintf( __( 'Line %1$d: "%2$s" is not a date written %3$s.', 'openiqamah' ), $line, Text::clean( $cell( 'day' ), 40 ), $format ) );
				continue;
			}
			if ( isset( $days[ $date ] ) ) {
				/* translators: 1: a line number, 2: a date. */
				$problem( sprintf( __( 'Line %1$d: %2$s is already on an earlier line.', 'openiqamah' ), $line, $date ) );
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
					/* translators: 1: a line number, 2: the name of a column, 3: what the line has in it. */
					$problem( sprintf( __( 'Line %1$d: %2$s "%3$s" is not a time, or is after midnight, which only Maghrib and Isha can be.', 'openiqamah' ), $line, $name, Text::clean( $text, 40 ) ) );
					return null;
				}
				// A time written with 12 hours and no pm is not published as the night or the morning.
				$doubt = Times::doubt( Text::clean( $text, 40 ), $minutes, $prayer );
				if ( null !== $doubt ) {
					/* translators: 1: a line number, 2: the name of a column, 3: what is wrong with the time in it. */
					$problem( sprintf( __( 'Line %1$d: %2$s %3$s', 'openiqamah' ), $line, $name, $doubt ) );
					return null;
				}
				return $minutes;
			};
			$day = array( 'date' => $date );
			$sunrise = $time( 'sunrise', null );
			if ( null !== $sunrise ) {
				$day['sunrise'] = Times::time_of( $sunrise );
			}
			$prayers = 0;
			foreach ( Times::PRAYERS as $prayer ) {
				$iqamah = $time( $prayer . '_iqama', $prayer );
				$adhan = $time( $prayer . '_athan', $prayer );
				if ( null === $iqamah ) {
					continue;
				}
				if ( null !== $adhan && $iqamah < $adhan ) {
					/* translators: 1: a line number, 2: a prayer. */
					$problem( sprintf( __( 'Line %1$d: the %2$s iqamah is before its adhan.', 'openiqamah' ), $line, $labels[ $prayer ] ) );
					continue;
				}
				$day[ $prayer ] = null === $adhan
					? array( 'iqamah' => Times::time_of( $iqamah ) )
					: array(
						'adhan'  => Times::time_of( $adhan ),
						'iqamah' => Times::time_of( $iqamah ),
					);
				$prayers++;
			}
			// An imported date replaces the schedule: one with no iqamah at all would leave the date with no prayers.
			if ( ! $prayers ) {
				/* translators: 1: a line number, 2: a date. */
				$problem( sprintf( __( 'Line %1$d: %2$s has no iqamah time that can be used, so it is left out.', 'openiqamah' ), $line, $date ) );
				continue;
			}
			$days[ $date ] = $day;
		}
		ksort( $days );
		if ( count( $days ) > self::MAX_DAYS ) {
			/* translators: %d: a number of dates. */
			$problem( sprintf( __( 'A feed holds at most %1$d dates: only the first %1$d are kept.', 'openiqamah' ), self::MAX_DAYS ) );
			$days = array_slice( $days, 0, self::MAX_DAYS, true );
		}
		if ( $more ) {
			/* translators: %d: how many more problems there are. */
			$problems[] = sprintf( __( 'And %d more.', 'openiqamah' ), $more );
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
