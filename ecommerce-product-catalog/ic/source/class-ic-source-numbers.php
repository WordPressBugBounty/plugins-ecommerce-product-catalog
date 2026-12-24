<?php
/**
 * Number extraction and parsing for source document evidence.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Numbers', false ) ) {
	/**
	 * Parses numbers written with "," or "." decimals and thousands groups.
	 */
	class IC_Source_Numbers {
		/**
		 * Minus and dash spellings folded to "-".
		 *
		 * @var string[]
		 */
		const MINUS = array( '−', '–', '—' );

		/**
		 * Extracts every number in a string.
		 *
		 * @param string $text Text.
		 * @return float[]
		 */
		public static function extract( $text ) {
			$out  = array();
			$text = str_replace( self::MINUS, '-', (string) $text );
			if ( ! preg_match_all( "/-?\d+(?:(?:[\.,\x{2009} ]|['\x{2019}](?=\d{3}(?!\d)))\d+)*/u", $text, $matches ) ) {
				return $out;
			}
			foreach ( $matches[0] as $raw ) {
				$number = self::parse( $raw );
				if ( null === $number && preg_match( "/['\x{2019}]/u", $raw ) ) {
					// Not a valid apostrophe-grouped number: read its parts separately.
					foreach ( preg_split( "/['\x{2019}]/u", $raw ) as $part ) {
						$part_number = self::parse( $part );
						if ( null !== $part_number ) {
							$out[] = $part_number;
						}
					}
					continue;
				}
				if ( null !== $number ) {
					$out[] = $number;
				}
			}
			return $out;
		}

		/**
		 * Reads the numbers of each whitespace-separated token.
		 *
		 * Numbers are read inside one token only, so spaces never join two
		 * numbers ("1.234,5 1,234.5" gives two values, "100 x 70 x 7 mm" three).
		 *
		 * @param string $text Text.
		 * @return float[]
		 */
		public static function tokens( $text ) {
			$out    = array();
			$text   = str_replace( self::MINUS, '-', (string) $text );
			$tokens = preg_split( '/[\s\x{00A0}\x{2009}\x{202F}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( (array) $tokens as $token ) {
				if ( ! preg_match_all( "/-?\d+(?:(?:[\.,]|['\x{2019}](?=\d{3}(?!\d)))\d+)*/u", $token, $matches ) ) {
					continue;
				}
				foreach ( $matches[0] as $raw ) {
					$number = self::parse( $raw );
					if ( null === $number && preg_match( "/['\x{2019}]/u", $raw ) ) {
						// Not a valid apostrophe-grouped number: read its parts separately.
						foreach ( preg_split( "/['\x{2019}]/u", $raw ) as $part ) {
							$part_number = self::parse( $part );
							if ( null !== $part_number ) {
								$out[] = $part_number;
							}
						}
						continue;
					}
					if ( null !== $number ) {
						$out[] = $number;
					}
				}
			}
			return $out;
		}

		/**
		 * Every reading of the numbers in a text: the per-token numbers plus each
		 * space-grouped thousands number ("1 000" also reads as 1000), unique.
		 *
		 * @param string $text Text.
		 * @return float[]
		 */
		public static function readings( $text ) {
			$values = self::tokens( $text );
			$folded = str_replace( self::MINUS, '-', (string) $text );
			if ( preg_match_all( '/(?<![\d.,])-?\d{1,3}(?:[ \x{00A0}\x{2009}\x{202F}]\d{3})+(?:[.,]\d+)?(?!\d)/u', $folded, $matches ) ) {
				foreach ( $matches[0] as $raw ) {
					$number = self::parse( (string) preg_replace( '/[ \x{00A0}\x{2009}\x{202F}]/u', '', $raw ) );
					if ( null !== $number ) {
						$values[] = $number;
					}
				}
			}
			$out = array();
			foreach ( $values as $value ) {
				if ( ! in_array( $value, $out, true ) ) {
					$out[] = $value;
				}
			}
			return $out;
		}

		/**
		 * Removes apostrophe thousands separators (' and U+2019) between a digit and a 3-digit group.
		 *
		 * @param string $value Value as written.
		 * @return string "1'000" gives "1000".
		 */
		public static function strip_apostrophe_groups( $value ) {
			$value    = (string) $value;
			$stripped = preg_replace( "/(?<=\d)['\x{2019}](?=\d{3}(?!\d))/u", '', $value );
			return null === $stripped ? $value : $stripped;
		}

		/**
		 * Parses one number.
		 *
		 * A separator followed by exactly 3 digits counts as a thousands separator
		 * when a decimal separator of the other kind follows, or when the same
		 * separator repeats. Apostrophes (' and U+2019) are thousands separators
		 * only between 1-3 leading digits and 3-digit groups.
		 *
		 * @param string $raw Number as written.
		 * @return float|null Null when the string is not a number.
		 */
		public static function parse( $raw ) {
			$n = preg_replace( '/[\x{2009} ]/u', '', trim( str_replace( self::MINUS, '-', (string) $raw ) ) );
			if ( null === $n || '' === $n || ! preg_match( '/\d/', $n ) ) {
				return null;
			}
			if ( preg_match( "/['\x{2019}]/u", $n ) ) {
				if ( ! preg_match( "/^-?\d{1,3}(?:['\x{2019}]\d{3})+(?:[\.,]\d+)?$/u", $n ) ) {
					return null;
				}
				$n = preg_replace( "/['\x{2019}]/u", '', $n );
			}
			if ( preg_match( '/^-?\d{1,3}([\.,])\d{3}([\.,]\d+)?$/', $n, $m ) && isset( $m[2] ) && '' !== $m[2] && $m[2][0] !== $m[1] ) {
				$n = str_replace( $m[1], '', $n );
			} elseif ( preg_match( '/^-?\d{1,3}([\.,])\d{3}\1\d{3}/', $n, $m ) ) {
				$n = str_replace( $m[1], '', $n );
			}
			$n = str_replace( ',', '.', $n );
			if ( substr_count( $n, '.' ) > 1 || ! preg_match( '/^-?\d+(?:\.\d+)?$/', $n ) ) {
				return null;
			}
			return (float) $n;
		}
	}
}
