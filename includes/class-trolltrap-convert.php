<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Text manipulation class.

class Mahangu_Troll_Trap_Convert {

	/**
	 * Apply a per-word transformation while preserving every whitespace run
	 * (spaces, tabs, newlines) exactly as it appeared in the input.
	 *
	 * @param string   $text      The text to transform.
	 * @param callable $transform Receives a single word, returns its replacement.
	 * @return string
	 */
	private function map_words( $text, callable $transform ) {

		$tokens = preg_split( '/(\s+)/u', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( false === $tokens || null === $tokens ) {
			return (string) $text;
		}

		foreach ( $tokens as $i => $token ) {
			// Even indices are words; odd indices are the captured whitespace runs.
			if ( 0 === $i % 2 && '' !== $token ) {
				$tokens[ $i ] = $transform( $token );
			}
		}

		return implode( '', $tokens );
	}

	public function pig_latin( $text ) {

		return $this->map_words(
			$text,
			function ( $word ) {

				$first = mb_substr( $word, 0, 1 );

				if ( '' === $first ) {
					return $word;
				}

				// A word that begins with a vowel just takes a 'way' suffix.
				if ( preg_match( '/[aeiou]/iu', $first ) ) {
					return $word . 'way';
				}

				// Otherwise move the leading consonant cluster to the end.
				// 'y' counts as a consonant throughout (e.g. "myth" -> "hmytay").
				if ( preg_match( '/^([^aeiou]+)(.+)$/iu', $word, $matches ) ) {
					return $matches[2] . $matches[1] . 'ay';
				}

				// A token with no vowel at all: nothing to move.
				return $word . 'ay';
			}
		);
	}

	public function reverse( $text ) {

		return $this->map_words(
			$text,
			function ( $word ) {
				return implode( '', array_reverse( mb_str_split( $word ) ) );
			}
		);
	}

	public function disemvowel( $text ) {

		static $vowels = null;

		if ( null === $vowels ) {
			// The plain ASCII vowels plus the common Latin-1 accented vowels, so
			// a troll writing in accented English (or French/German/Portuguese/...)
			// cannot keep their vowels just by switching to a diacritic. The
			// accented letters are built from their Unicode codepoints with mb_chr()
			// so this file stays pure ASCII and there is no risk of mojibake from a
			// mis-encoded editor. str_replace is byte-safe here because every entry
			// is a complete UTF-8 sequence.
			$vowels = array( 'a', 'e', 'i', 'o', 'u', 'A', 'E', 'I', 'O', 'U' );

			// Latin-1 Supplement accented vowel codepoints (precomposed),
			// grouped by base letter. Built with range()/array_merge() so the
			// multi-line array stays WPCS-compliant (one item per line) without
			// listing every codepoint individually.
			$codepoints = array_merge(
				range( 0xC0, 0xC5 ), // uppercase A variants.
				range( 0xE0, 0xE5 ), // lowercase a variants.
				array( 0xC6, 0xE6 ), // AE ligature (U+00C6/U+00E6).
				range( 0xC8, 0xCB ), // uppercase E variants.
				range( 0xE8, 0xEB ), // lowercase e variants.
				range( 0xCC, 0xCF ), // uppercase I variants.
				range( 0xEC, 0xEF ), // lowercase i variants.
				range( 0xD2, 0xD6 ), // uppercase O variants.
				array( 0xD8, 0xF8 ), // O with stroke (U+00D8/U+00F8).
				range( 0xF2, 0xF6 ), // lowercase o variants.
				range( 0xD9, 0xDC ), // uppercase U variants.
				range( 0xF9, 0xFC ), // lowercase u variants.
				array( 0xDD, 0xFD, 0xFF, 0x178 ) // Y, y, y-diaeresis variants.
			);

			foreach ( $codepoints as $cp ) {
				$vowels[] = mb_chr( $cp, 'UTF-8' );
			}
		}

		$input = (string) $text;

		// Normalize NFD decomposed accented vowels (e.g. 'e' + U+0301) to NFC
		// so they are stripped cleanly without leaving orphaned combining marks.
		if ( class_exists( 'Normalizer' ) ) {
			$nfc = Normalizer::normalize( $input, Normalizer::FORM_C );
			if ( is_string( $nfc ) ) {
				$input = $nfc;
			}
		}

		return str_replace( $vowels, '', $input );
	}

	/**
	 * Alternate the case of each letter — "mOcKiNg cAsE".
	 *
	 * @param string $text The text to transform.
	 * @return string
	 */
	public function mocking( $text ) {

		$chars = mb_str_split( (string) $text );
		$out   = '';
		$upper = false;

		foreach ( $chars as $char ) {
			$lower = mb_strtolower( $char );
			$caps  = mb_strtoupper( $char );

			// A character with no case (digit, space, emoji) passes through
			// untouched and does not advance the alternation.
			if ( $lower === $caps ) {
				$out .= $char;
				continue;
			}

			$out  .= $upper ? $caps : $lower;
			$upper = ! $upper;
		}

		return $out;
	}

	/**
	 * Replace letters with their leetspeak equivalents — "l33t 5p34k".
	 *
	 * @param string $text The text to transform.
	 * @return string
	 */
	public function leetspeak( $text ) {

		$map = array(
			'a' => '4',
			'A' => '4',
			'e' => '3',
			'E' => '3',
			'i' => '1',
			'I' => '1',
			'o' => '0',
			'O' => '0',
			's' => '5',
			'S' => '5',
			't' => '7',
			'T' => '7',
			'b' => '8',
			'B' => '8',
			'g' => '9',
			'G' => '9',
		);

		return str_replace( array_keys( $map ), array_values( $map ), (string) $text );
	}

	/**
	 * Apply the ROT13 letter-substitution cipher.
	 *
	 * @param string $text The text to transform.
	 * @return string
	 */
	public function rot13( $text ) {

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_str_rot13 -- ROT13 is the user-facing comment transform itself, not code obfuscation.
		return str_rot13( (string) $text );
	}

	/**
	 * Soften the text into uwu-speak by turning r and l into w.
	 *
	 * @param string $text The text to transform.
	 * @return string
	 */
	public function uwu( $text ) {

		return str_replace(
			array( 'r', 'l', 'R', 'L' ),
			array( 'w', 'w', 'W', 'W' ),
			(string) $text
		);
	}

	/**
	 * Decorate each visible character with combining marks — "cursed" text.
	 *
	 * The marks are chosen deterministically, so the output is stable for a
	 * given input.
	 *
	 * @param string $text The text to transform.
	 * @return string
	 */
	public function zalgo( $text ) {

		$chars = mb_str_split( (string) $text );
		$out   = '';
		$index = 0;

		foreach ( $chars as $char ) {
			$out .= $char;

			// Leave whitespace undecorated.
			if ( '' === trim( $char ) ) {
				continue;
			}

			$count = ( $index % 4 ) + 2;
			for ( $mark = 0; $mark < $count; $mark++ ) {
				// Combining diacritical marks live in U+0300..U+036F.
				$out .= mb_chr( 0x0300 + ( ( $index * 7 + $mark * 13 ) % 0x70 ) );
			}

			++$index;
		}

		return $out;
	}

	/**
	 * Plain-text preview representation for the Collapse (disclosure) mode.
	 * Front-end rendering wraps the comment in an accessible <details> element.
	 *
	 * @param string $text The text (unused in preview summary).
	 * @return string
	 */
	public function collapse( $text ) {

		unset( $text );

		return __( '[Comment collapsed by moderation — click to view]', 'troll-trap' );
	}

	/**
	 * Plain-text preview representation for the Shadow-hide (author-only) mode.
	 * Front-end rendering keeps the comment visible to its author and moderators
	 * while hiding it from every other visitor.
	 *
	 * @param string $text The text (unused in preview summary).
	 * @return string
	 */
	public function shadow( $text ) {

		unset( $text );

		return __( '[Shadow-hidden — visible only to the comment author and moderators]', 'troll-trap' );
	}
}
