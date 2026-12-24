<?php
/**
 * Product identifier normalization for source document identity groups.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Identity', false ) ) {
	/**
	 * Normalizes MPN, GTIN and labelled codes, demotes packaging GTINs to codes,
	 * evaluates the product identity (rules 1-5) and binds identity overrides.
	 */
	class IC_Source_Identity {
		/**
		 * Allowed code label kinds.
		 *
		 * @var string[]
		 */
		const LABEL_KINDS = array( 'sku', 'product_code', 'article_number', 'order_code', 'packaging' );

		/**
		 * Identity group value types.
		 *
		 * @var string[]
		 */
		const TYPES = array( 'mpn', 'gtin', 'codes', 'sku', 'model', 'manufacturer', 'variant' );

		/**
		 * Words that mark a packaging-level identifier label.
		 */
		const PACKAGING_WORDS = 'case|carton|outer|inner|master|shipper|pallet|tray|karton|umkarton|verpackungseinheit|vpe|colis';

		/**
		 * Words that mark a product-level identifier label.
		 */
		const PRODUCT_WORDS = 'product|unit|item|each|consumer|retail|piece|einzel|stück|artikel';

		/**
		 * Maximum label length taken from the snippet before a GTIN, in bytes.
		 */
		const LABEL_BYTES = 40;

		/**
		 * MPN and labelled codes: NFKC, upper case, whitespace and - . / _ removed.
		 *
		 * @param string $value Code as written.
		 * @return string
		 */
		public static function normalize_code( $value ) {
			$value = (string) $value;
			if ( class_exists( 'Normalizer' ) ) {
				$normalized = Normalizer::normalize( $value, Normalizer::FORM_KC );
				if ( false !== $normalized && null !== $normalized ) {
					$value = $normalized;
				}
			}
			$value  = mb_strtoupper( $value, 'UTF-8' );
			$folded = preg_replace( '/[\s\-\.\/_]+/u', '', $value );
			return null === $folded ? '' : $folded;
		}

		/**
		 * GTIN: digits only, 8/12/13/14 digits, left-padded to 14, valid GS1 checksum.
		 *
		 * @param string $value GTIN as written.
		 * @return string 14 digits, or '' when invalid.
		 */
		public static function normalize_gtin( $value ) {
			$digits = preg_replace( '/\D+/', '', (string) $value );
			if ( ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) ) {
				return '';
			}
			$digits = str_pad( $digits, 14, '0', STR_PAD_LEFT );
			return self::gtin_checksum_ok( $digits ) ? $digits : '';
		}

		/**
		 * Whether a 14-digit GTIN has a valid GS1 check digit.
		 *
		 * @param string $digits14 14 digits.
		 * @return bool
		 */
		public static function gtin_checksum_ok( $digits14 ) {
			$digits14 = (string) $digits14;
			if ( ! preg_match( '/^\d{14}$/', $digits14 ) ) {
				return false;
			}
			$sum = 0;
			for ( $i = 0; $i < 13; $i++ ) {
				$sum += (int) $digits14[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
			}
			return ( ( 10 - $sum % 10 ) % 10 ) === (int) $digits14[13];
		}

		/**
		 * Regex that finds a normalized code in raw text, allowing whitespace and - . / _ between characters.
		 *
		 * @param string $normalized Normalized code.
		 * @return string
		 */
		public static function code_regex( $normalized ) {
			$chars = preg_split( '//u', (string) $normalized, -1, PREG_SPLIT_NO_EMPTY );
			$parts = array();
			foreach ( (array) $chars as $char ) {
				$parts[] = preg_quote( $char, '/' );
			}
			return '/' . implode( '[\s\-\.\/_]*', $parts ) . '/iu';
		}

		/**
		 * Normalizes a value by identity type (gtin, or code normalization for every other type).
		 *
		 * @param string $type  Identity type.
		 * @param string $value Value.
		 * @return string
		 */
		public static function by_type( $type, $value ) {
			return 'gtin' === $type ? self::normalize_gtin( $value ) : self::normalize_code( $value );
		}

		/**
		 * Whether an identifier label names a packaging level (case, carton ...) and no product level.
		 *
		 * @param string $label Label text.
		 * @return bool
		 */
		public static function is_packaging_label( $label ) {
			$label = mb_strtolower( (string) $label, 'UTF-8' );
			if ( '' === $label ) {
				return false;
			}
			$before = '(?<![\p{L}\p{N}])';
			$after  = '(?![\p{L}\p{N}])';
			if ( ! preg_match( '/' . $before . '(?:' . self::PACKAGING_WORDS . ')' . $after . '/u', $label ) ) {
				return false;
			}
			return ! preg_match( '/' . $before . '(?:' . self::PRODUCT_WORDS . ')' . $after . '/u', $label );
		}

		/**
		 * Normalizes one identity group.
		 *
		 * Values of every identity type are normalized; empty and invalid values
		 * (invalid GTINs included) are dropped. A GTIN whose label (the snippet
		 * text before its raw value, last 40 bytes) names a packaging level moves
		 * to `codes` with label_kind 'packaging'. A packaging code never moves into `gtin`.
		 *
		 * @param array $group Identity group {group_key, page, snippet, mpn[], gtin[], codes[], model[], manufacturer[], variant[]}.
		 * @return array
		 */
		public static function normalize_group( array $group ) {
			$packaging = array();
			foreach ( self::TYPES as $type ) {
				if ( ! isset( $group[ $type ] ) ) {
					continue;
				}
				$values = array();
				foreach ( (array) $group[ $type ] as $item ) {
					$normalized = self::normalize_item( $type, $item );
					if ( null === $normalized ) {
						continue;
					}
					if ( 'gtin' === $type && is_array( $normalized ) ) {
						$label = self::gtin_label( $normalized );
						if ( self::is_packaging_label( $label ) ) {
							$packaging[] = array(
								'value'      => $normalized['value'],
								'label_kind' => 'packaging',
								'label'      => $label,
								'raw_value'  => isset( $normalized['raw_value'] ) ? (string) $normalized['raw_value'] : '',
								'page'       => isset( $normalized['page'] ) ? (int) $normalized['page'] : 0,
								'snippet'    => isset( $normalized['snippet'] ) ? (string) $normalized['snippet'] : '',
							);
							continue;
						}
					}
					$values[] = $normalized;
				}
				$group[ $type ] = $values;
			}
			if ( ! empty( $packaging ) ) {
				$group['codes'] = array_merge( isset( $group['codes'] ) ? (array) $group['codes'] : array(), $packaging );
			}
			return $group;
		}

		/**
		 * Normalizes one group value (string or value object).
		 *
		 * @param string $type Identity type.
		 * @param mixed  $item Value.
		 * @return array|string|null Null when the value is dropped.
		 */
		private static function normalize_item( $type, $item ) {
			if ( is_array( $item ) ) {
				if ( ! isset( $item['value'] ) || ! is_scalar( $item['value'] ) ) {
					return null;
				}
				$value = self::by_type( $type, (string) $item['value'] );
				if ( '' === $value ) {
					return null;
				}
				$item['value'] = $value;
				return $item;
			}
			if ( ! is_scalar( $item ) ) {
				return null;
			}
			$value = self::by_type( $type, (string) $item );
			return '' === $value ? null : $value;
		}

		/**
		 * Label of a GTIN value object: snippet text before the first occurrence of its raw value.
		 *
		 * @param array $item GTIN value object.
		 * @return string
		 */
		public static function gtin_label( array $item ) {
			$raw     = isset( $item['raw_value'] ) && is_scalar( $item['raw_value'] ) ? (string) $item['raw_value'] : '';
			$snippet = isset( $item['snippet'] ) && is_scalar( $item['snippet'] ) ? (string) $item['snippet'] : '';
			if ( '' === $raw || '' === $snippet ) {
				return '';
			}
			$pos = strpos( $snippet, $raw );
			if ( false === $pos ) {
				return '';
			}
			$label = substr( $snippet, max( 0, $pos - self::LABEL_BYTES ), min( $pos, self::LABEL_BYTES ) );
			// Drop a UTF-8 sequence cut by the byte limit.
			$label = preg_replace( '/^[\x80-\xBF]+/', '', $label );
			return trim( (string) $label );
		}

		/**
		 * Trusted product identifier types (rules 1-3 compare these).
		 *
		 * @var string[]
		 */
		const TRUSTED_TYPES = array( 'mpn', 'gtin' );

		/**
		 * Code label kinds a strong SKU may be compared with (packaging never).
		 *
		 * @var string[]
		 */
		const SKU_LABEL_KINDS = array( 'sku', 'product_code', 'article_number', 'order_code' );

		/**
		 * Code label kinds the product MPN is compared with when a group has no MPN value (matching only;
		 * the MPN field never fills from a code). Design owner D1, 2026-12-21.
		 *
		 * @var string[]
		 */
		const MPN_CODE_KINDS = array( 'product_code', 'article_number', 'order_code' );

		/**
		 * Schema target types that are identifier targets (filled only from identity groups).
		 *
		 * @var string[]
		 */
		const TARGET_TYPES = array( 'mpn', 'gtin' );

		/**
		 * Identity results.
		 *
		 * @var string[]
		 */
		const RESULTS = array( 'MATCH', 'MISMATCH', 'AMBIGUOUS', 'INSUFFICIENT' );

		/**
		 * Override fields that must equal the bundle in use.
		 *
		 * @var string[]
		 */
		const OVERRIDE_BINDING = array( 'bundle_id', 'content_sha256', 'item_id', 'normalizer', 'facts_version', 'schema_hash' );

		/**
		 * Every identity_override key.
		 *
		 * @var string[]
		 */
		const OVERRIDE_KEYS = array( 'bundle_id', 'content_sha256', 'item_id', 'group_id', 'normalizer', 'facts_version', 'schema_hash', 'result', 'user_id', 'at' );

		/**
		 * Maximum product identifier length, in bytes.
		 */
		const PRODUCT_VALUE_BYTES = 120;

		/**
		 * Parses the wire product_identity {mpn?, gtin?, sku?: string|{value, strength, matches_label_kinds?}}.
		 *
		 * @param mixed $wire Wire value (null, absent or an empty array means no identifiers).
		 * @return array|null {product: {mpn?, gtin?, sku?}, config: {sku: {strength, matches_label_kinds}}}, null when invalid.
		 */
		public static function parse_product_identity( $wire ) {
			$product = array();
			$config  = array(
				'sku' => array(
					'strength'            => 'weak',
					'matches_label_kinds' => array(),
				),
			);
			if ( null === $wire || array() === $wire ) {
				return array(
					'product' => $product,
					'config'  => $config,
				);
			}
			if ( ! is_array( $wire ) ) {
				return null;
			}
			foreach ( $wire as $key => $value ) {
				if ( 'mpn' === $key || 'gtin' === $key ) {
					if ( ! self::short_string( $value, self::PRODUCT_VALUE_BYTES ) ) {
						return null;
					}
					$product[ $key ] = $value;
					continue;
				}
				if ( 'sku' !== $key ) {
					return null;
				}
				if ( is_string( $value ) ) {
					if ( ! self::short_string( $value, self::PRODUCT_VALUE_BYTES ) ) {
						return null;
					}
					$product['sku'] = $value;
					continue;
				}
				$sku = self::parse_sku( $value );
				if ( null === $sku ) {
					return null;
				}
				$product['sku'] = $sku['value'];
				$config['sku']  = array(
					'strength'            => $sku['strength'],
					'matches_label_kinds' => $sku['matches_label_kinds'],
				);
			}
			return array(
				'product' => $product,
				'config'  => $config,
			);
		}

		/**
		 * Parses a SKU object {value, strength, matches_label_kinds?}.
		 *
		 * @param mixed $value SKU object.
		 * @return array|null
		 */
		private static function parse_sku( $value ) {
			if ( ! is_array( $value ) || ! isset( $value['value'], $value['strength'] ) ) {
				return null;
			}
			foreach ( array_keys( $value ) as $key ) {
				if ( ! in_array( $key, array( 'value', 'strength', 'matches_label_kinds' ), true ) ) {
					return null;
				}
			}
			if ( ! self::short_string( $value['value'], self::PRODUCT_VALUE_BYTES ) || ! in_array( $value['strength'], array( 'strong', 'weak' ), true ) ) {
				return null;
			}
			$kinds = 'strong' === $value['strength'] ? self::SKU_LABEL_KINDS : array();
			if ( array_key_exists( 'matches_label_kinds', $value ) ) {
				$list = $value['matches_label_kinds'];
				if ( ! is_array( $list ) || array_values( $list ) !== $list ) {
					return null;
				}
				foreach ( $list as $kind ) {
					if ( ! is_string( $kind ) || ! in_array( $kind, self::SKU_LABEL_KINDS, true ) ) {
						return null;
					}
				}
				$kinds = array_values( array_unique( $list ) );
			}
			return array(
				'value'               => $value['value'],
				'strength'            => $value['strength'],
				'matches_label_kinds' => $kinds,
			);
		}

		/**
		 * Evaluates the product identity against the identity groups of the source items (rules 1-5).
		 *
		 * Candidates are every (item_id, group_id) pair. Never first-match-wins:
		 * more than one agreeing group is rule 1 AMBIGUOUS.
		 *
		 * @param array $items             Items [{item_id, identities[], identity_truncated?: bool}].
		 * @param array $product_identity  Product identifiers {mpn?, gtin?, sku?} as written.
		 * @param array $identifier_config {sku: {strength: strong|weak, matches_label_kinds: []}}.
		 * @return array {result, rule, item_id?, group_id?, basis[], details{comparable[], agreed[], candidates, reason?}}
		 */
		public static function evaluate( array $items, array $product_identity, array $identifier_config ) {
			$candidates = array();
			$truncated  = false;
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				if ( ! empty( $item['identity_truncated'] ) ) {
					$truncated = true;
				}
				$item_id = isset( $item['item_id'] ) && is_scalar( $item['item_id'] ) ? (string) $item['item_id'] : 'whole';
				foreach ( isset( $item['identities'] ) && is_array( $item['identities'] ) ? $item['identities'] : array() as $group ) {
					if ( ! is_array( $group ) ) {
						continue;
					}
					$candidates[] = array(
						'item_id'  => $item_id,
						'group_id' => isset( $group['group_id'] ) && is_scalar( $group['group_id'] ) ? (string) $group['group_id'] : '',
						'group'    => self::normalize_group( $group ),
					);
				}
			}
			$sku_config = isset( $identifier_config['sku'] ) && is_array( $identifier_config['sku'] ) ? $identifier_config['sku'] : array();
			$kinds      = isset( $sku_config['matches_label_kinds'] ) && is_array( $sku_config['matches_label_kinds'] ) ? array_values( array_intersect( $sku_config['matches_label_kinds'], self::SKU_LABEL_KINDS ) ) : self::SKU_LABEL_KINDS;
			$trusted    = self::TRUSTED_TYPES;
			if ( isset( $sku_config['strength'] ) && 'strong' === $sku_config['strength'] ) {
				$trusted[] = 'sku';
			}
			$product = array();
			foreach ( $trusted as $type ) {
				$raw        = isset( $product_identity[ $type ] ) && is_scalar( $product_identity[ $type ] ) ? (string) $product_identity[ $type ] : '';
				$normalized = self::by_type( $type, $raw );
				if ( '' !== $normalized ) {
					$product[ $type ] = $normalized;
				}
			}
			$comparable = array();
			$agree      = array();
			$values     = array();
			foreach ( $product as $type => $value ) {
				$any = false;
				foreach ( $candidates as $i => $candidate ) {
					$values[ $i ][ $type ] = self::group_values( $candidate['group'], $type, $kinds );
					if ( ! empty( $values[ $i ][ $type ] ) ) {
						$any = true;
					}
					if ( in_array( $value, $values[ $i ][ $type ], true ) ) {
						$agree[ $type ][ $i ] = true;
					}
				}
				if ( $any ) {
					$comparable[] = $type;
				}
			}
			$agreed = array();
			foreach ( $comparable as $type ) {
				foreach ( array_keys( isset( $agree[ $type ] ) ? $agree[ $type ] : array() ) as $i ) {
					$agreed[ $i ] = true;
				}
			}
			$agreed_ids = array();
			foreach ( array_keys( $agreed ) as $i ) {
				$agreed_ids[] = $candidates[ $i ]['group_id'];
			}
			$details = array(
				'comparable' => $comparable,
				'agreed'     => $agreed_ids,
				'candidates' => count( $candidates ),
			);
			if ( ! empty( $comparable ) ) {
				if ( count( $agreed ) > 1 ) {
					return self::result( 'AMBIGUOUS', 1, $comparable, $details, 'contradiction' );
				}
				if ( 1 === count( $agreed ) ) {
					$i = (int) key( $agreed );
					foreach ( $comparable as $type ) {
						if ( ! empty( $values[ $i ][ $type ] ) && ! in_array( $product[ $type ], $values[ $i ][ $type ], true ) ) {
							return self::result( 'AMBIGUOUS', 1, $comparable, $details, 'contradiction' );
						}
					}
					$basis = array();
					foreach ( $comparable as $type ) {
						if ( isset( $agree[ $type ][ $i ] ) ) {
							$basis[] = $type;
						}
					}
					return array(
						'result'   => 'MATCH',
						'rule'     => 2,
						'item_id'  => $candidates[ $i ]['item_id'],
						'group_id' => $candidates[ $i ]['group_id'],
						'basis'    => $basis,
						'details'  => $details,
					);
				}
				if ( $truncated ) {
					// The product's identifier may be among the groups that were not returned.
					return self::result( 'AMBIGUOUS', 3, $comparable, $details, 'identity_truncated' );
				}
				return self::result( 'MISMATCH', 3, $comparable, $details );
			}
			if ( count( $candidates ) > 1 ) {
				return self::result( 'AMBIGUOUS', 4, array(), $details, 'selection_required' );
			}
			return self::result( 'INSUFFICIENT', 5, array(), $details );
		}

		/**
		 * Builds an identity result without a selected group.
		 *
		 * @param string   $result  Result.
		 * @param int      $rule    Rule number.
		 * @param string[] $basis   Basis types.
		 * @param array    $details Details.
		 * @param string   $reason  Optional reason.
		 * @return array
		 */
		private static function result( $result, $rule, array $basis, array $details, $reason = '' ) {
			if ( '' !== $reason ) {
				$details['reason'] = $reason;
			}
			return array(
				'result'  => $result,
				'rule'    => $rule,
				'basis'   => $basis,
				'details' => $details,
			);
		}

		/**
		 * Normalized values of one trusted type in a normalized group. A group without an MPN value
		 * answers `mpn` with its codes of an MPN_CODE_KINDS label kind (D1).
		 *
		 * @param array    $group Normalized group.
		 * @param string   $type  mpn, gtin or sku.
		 * @param string[] $kinds Code label kinds a strong SKU compares with.
		 * @return string[]
		 */
		private static function group_values( array $group, $type, array $kinds ) {
			$out = array();
			if ( 'sku' === $type ) {
				foreach ( isset( $group['codes'] ) && is_array( $group['codes'] ) ? $group['codes'] : array() as $code ) {
					if ( is_array( $code ) && isset( $code['label_kind'], $code['value'] ) && in_array( $code['label_kind'], $kinds, true ) && is_scalar( $code['value'] ) ) {
						$out[] = (string) $code['value'];
					}
				}
			} else {
				foreach ( isset( $group[ $type ] ) && is_array( $group[ $type ] ) ? $group[ $type ] : array() as $value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) && is_scalar( $value['value'] ) ? (string) $value['value'] : '' ) : (string) $value;
					$out[] = $value;
				}
				$out = array_values( array_filter( $out, 'strlen' ) );
				if ( 'mpn' === $type && empty( $out ) ) {
					return self::group_values( $group, 'sku', self::MPN_CODE_KINDS );
				}
			}
			return array_values( array_filter( $out, 'strlen' ) );
		}

		/**
		 * Selects the group identifier-mapped fields come from.
		 *
		 * @param array       $items           Items [{item_id, identities[]}].
		 * @param array       $identity_result Identity result.
		 * @param string|null $group_id        Group chosen by an applied override.
		 * @return array|null {item_id, group}
		 */
		public static function select_group( array $items, array $identity_result, $group_id = null ) {
			$all = array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item_id = isset( $item['item_id'] ) && is_scalar( $item['item_id'] ) ? (string) $item['item_id'] : 'whole';
				foreach ( isset( $item['identities'] ) && is_array( $item['identities'] ) ? $item['identities'] : array() as $group ) {
					if ( is_array( $group ) ) {
						$all[] = array(
							'item_id' => $item_id,
							'group'   => $group,
						);
					}
				}
			}
			$wanted_item = null;
			if ( is_string( $group_id ) && '' !== $group_id ) {
				$wanted = $group_id;
			} elseif ( isset( $identity_result['result'], $identity_result['group_id'] ) && 'MATCH' === $identity_result['result'] ) {
				$wanted      = (string) $identity_result['group_id'];
				$wanted_item = isset( $identity_result['item_id'] ) ? (string) $identity_result['item_id'] : null;
			} else {
				$wanted = null;
			}
			if ( null !== $wanted ) {
				foreach ( $all as $entry ) {
					if ( isset( $entry['group']['group_id'] ) && (string) $entry['group']['group_id'] === $wanted && ( null === $wanted_item || $entry['item_id'] === $wanted_item ) ) {
						return $entry;
					}
				}
			}
			return 1 === count( $all ) ? $all[0] : null;
		}

		/**
		 * Whether an identity_override applies to the bundle in use.
		 *
		 * Every binding field must equal the bundle, its result must equal the
		 * evaluated result (MISMATCH or AMBIGUOUS) and its group must exist.
		 *
		 * @param mixed $override        identity_override or null.
		 * @param array $binding         {bundle_id, content_sha256, item_id, normalizer, facts_version, schema_hash, group_ids[]}.
		 * @param array $identity_result Evaluated identity result.
		 * @return bool
		 */
		public static function override_applies( $override, array $binding, array $identity_result ) {
			if ( null === $override || ! self::valid_override_shape( $override ) ) {
				return false;
			}
			foreach ( self::OVERRIDE_BINDING as $field ) {
				if ( ! isset( $binding[ $field ] ) || ! is_string( $binding[ $field ] ) || $override[ $field ] !== $binding[ $field ] ) {
					return false;
				}
			}
			$result = isset( $identity_result['result'] ) ? $identity_result['result'] : null;
			if ( $override['result'] !== $result || ! in_array( $result, array( 'MISMATCH', 'AMBIGUOUS' ), true ) ) {
				return false;
			}
			$group_ids = isset( $binding['group_ids'] ) && is_array( $binding['group_ids'] ) ? $binding['group_ids'] : array();
			return null === $override['group_id'] || in_array( $override['group_id'], $group_ids, true );
		}

		/**
		 * Whether an identity_override has the contract shape (null is valid: no override).
		 *
		 * @param mixed $override identity_override.
		 * @return bool
		 */
		public static function valid_override_shape( $override ) {
			if ( null === $override ) {
				return true;
			}
			if ( ! is_array( $override ) || count( $override ) !== count( self::OVERRIDE_KEYS ) ) {
				return false;
			}
			foreach ( self::OVERRIDE_KEYS as $key ) {
				if ( ! array_key_exists( $key, $override ) ) {
					return false;
				}
			}
			foreach ( array_merge( self::OVERRIDE_BINDING, array( 'result' ) ) as $key ) {
				if ( ! self::short_string( $override[ $key ], 128 ) ) {
					return false;
				}
			}
			if ( null !== $override['group_id'] && ! self::short_string( $override['group_id'], 128 ) ) {
				return false;
			}
			return in_array( $override['result'], self::RESULTS, true )
				&& is_int( $override['user_id'] ) && $override['user_id'] >= 0
				&& self::short_string( $override['at'], 40 );
		}

		/**
		 * Whether a value is a string of at most $bytes bytes.
		 *
		 * @param mixed $value Value.
		 * @param int   $bytes Maximum length.
		 * @return bool
		 */
		private static function short_string( $value, $bytes ) {
			return is_string( $value ) && strlen( $value ) <= $bytes;
		}
	}
}
