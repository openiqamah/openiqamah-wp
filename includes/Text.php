<?php
/**
 * Plain text for the feed (SPEC 3.10): valid UTF-8, no markup, no control characters, and at most a given length.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Text {

	/** Text shaped like a tag or a comment: "<", then a letter, "/", "!" or "?", up to the next ">". */
	const TAG = '/<[a-zA-Z\/!?][^<>]*>/';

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
		// Only what is shaped like a tag or a comment: strip_tags also drops everything after a lone "<", such as the end
		// of "parking <5 min walk". Removing a tag can join the text around it into another tag: that is markup on
		// purpose, and strip_tags takes all of it.
		$text = preg_replace( self::TAG, '', $text );
		if ( preg_match( self::TAG, $text ) ) {
			$text = strip_tags( $text );
		}
		$text = preg_replace( '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{2028}\x{2029}]+/u', ' ', $text );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, $max, 'UTF-8' ); // WordPress has mb_substr even without the mbstring extension
	}

	/** Whether text is valid UTF-8, without the mbstring extension, which WordPress doesn't require. */
	public static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}
