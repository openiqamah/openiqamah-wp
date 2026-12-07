<?php
/**
 * Plain text for the feed (SPEC 3.10): valid UTF-8, no markup, no control characters, and at most a given length.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Text {

	/**
	 * Cleans a value to one line of plain text of at most $max code points. Invalid UTF-8 becomes ''.
	 *
	 * @param mixed $value Anything.
	 * @param int   $max   The most code points to keep.
	 */
	public static function clean( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = (string) $value;
		if ( ! self::is_utf8( $text ) ) {
			return '';
		}
		$text = strip_tags( $text );
		$text = preg_replace( '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{2028}\x{2029}]+/u', ' ', $text );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, $max, 'UTF-8' ); // WordPress has mb_substr even without the mbstring extension
	}

	/** Whether text is valid UTF-8, without the mbstring extension, which WordPress doesn't require. */
	public static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}
