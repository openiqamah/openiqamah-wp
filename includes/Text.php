<?php
/**
 * Plain text for the feed (SPEC 3.10): valid UTF-8, no markup, no control characters, line breaks, bidirectional
 * formatting characters or noncharacters, and at most a given length.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Text {

	/** Text shaped like a tag or a comment: "<", then a letter, "/", "!" or "?", up to the next ">". */
	const TAG = '/<[a-zA-Z\/!?][^<>]*>/';

	/** Control characters and line breaks (SPEC 3.10, rule text-chars): each run becomes one space. */
	const BREAKS = '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{2028}\x{2029}]+/u';

	/**
	 * Removed: bidirectional embeddings, overrides and isolates, which can make text show in another order (SPEC 3.10,
	 * rule text-chars), and noncharacters, which make every consumer reject the whole feed (SPEC 3.1, rule json-ijson).
	 * Direction marks (U+200E, U+200F, U+061C) and joiners stay: Arabic and Urdu text needs them.
	 */
	const INVISIBLE = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}\x{1FFFE}\x{1FFFF}\x{2FFFE}\x{2FFFF}\x{3FFFE}\x{3FFFF}\x{4FFFE}\x{4FFFF}\x{5FFFE}\x{5FFFF}\x{6FFFE}\x{6FFFF}\x{7FFFE}\x{7FFFF}\x{8FFFE}\x{8FFFF}\x{9FFFE}\x{9FFFF}\x{AFFFE}\x{AFFFF}\x{BFFFE}\x{BFFFF}\x{CFFFE}\x{CFFFF}\x{DFFFE}\x{DFFFF}\x{EFFFE}\x{EFFFF}\x{FFFFE}\x{FFFFF}\x{10FFFE}\x{10FFFF}]/u';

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
		// First, so that removing a character can't join "<" and a letter into a tag after tags are removed.
		$text = self::strip( $text );
		// Only what is shaped like a tag or a comment: strip_tags also drops everything after a lone "<", such as the end
		// of "parking <5 min walk". Removing a tag can join the text around it into another tag: that is markup on
		// purpose, and strip_tags takes all of it.
		$text = preg_replace( self::TAG, '', $text );
		if ( preg_match( self::TAG, $text ) ) {
			$text = strip_tags( $text );
		}
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, $max, 'UTF-8' ); // WordPress has mb_substr even without the mbstring extension
	}

	/**
	 * Valid UTF-8 text without the characters SPEC 3.10 and 3.1 forbid: controls and line breaks become a space, and
	 * bidirectional formatting characters and noncharacters are removed.
	 *
	 * @param string $text Valid UTF-8.
	 */
	public static function strip( string $text ): string {
		return (string) preg_replace( self::INVISIBLE, '', (string) preg_replace( self::BREAKS, ' ', $text ) );
	}

	/** Whether text is valid UTF-8, without the mbstring extension, which WordPress doesn't require. */
	public static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}
