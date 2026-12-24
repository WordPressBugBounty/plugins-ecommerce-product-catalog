<?php
/**
 * Text folds for source document page text and evidence.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Text', false ) ) {
	/**
	 * Control-character, Private Use Area and evidence normalization folds.
	 */
	class IC_Source_Text {
		/**
		 * Replaces every C0 control character and DEL with a space.
		 *
		 * Poppler emits PDF bullet and icon glyphs as C0 controls; the fold is
		 * applied to stored page text, snippets and values alike.
		 *
		 * @param string $text         Text.
		 * @param bool   $keep_newline Keep "\n" (page text) when true.
		 * @return string
		 */
		public static function fold_controls( $text, $keep_newline = true ) {
			$pattern = $keep_newline ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
			return (string) preg_replace( $pattern, ' ', (string) $text );
		}

		/**
		 * Folds the symbol-font Private Use Area U+F020..U+F07E to ASCII.
		 *
		 * @param string $text UTF-8 text.
		 * @return string The input unchanged when it is not valid UTF-8.
		 */
		public static function fold_pua( $text ) {
			$text   = (string) $text;
			$folded = preg_replace_callback(
				'/[\x{F020}-\x{F07E}]/u',
				static function ( $m ) {
					return chr( mb_ord( $m[0], 'UTF-8' ) - 0xF000 );
				},
				$text
			);
			return null === $folded ? $text : $folded;
		}

		/**
		 * Evidence normalization: PUA fold, control fold, NFKC (when intl is
		 * available), lower case, whitespace collapse and trim. Never stored.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		public static function evidence( $text ) {
			$text = self::fold_controls( self::fold_pua( (string) $text ), false );
			if ( class_exists( 'Normalizer' ) ) {
				$normalized = Normalizer::normalize( $text, Normalizer::FORM_KC );
				if ( false !== $normalized && null !== $normalized ) {
					$text = $normalized;
				}
			}
			$text      = mb_strtolower( $text, 'UTF-8' );
			$collapsed = preg_replace( '/\s+/u', ' ', $text );
			return trim( null === $collapsed ? $text : $collapsed );
		}
	}
}
