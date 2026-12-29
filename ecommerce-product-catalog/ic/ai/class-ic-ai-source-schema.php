<?php
/**
 * Source document schema and product identifiers of an AI target.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_Source_Schema', false ) ) {
	/**
	 * Builds the source schema ({key, label, type, units} entries) and the
	 * product identifier configuration of a post target from its field map.
	 *
	 * Every ic/source member used is checked first, so a site without the
	 * ic/source module (or with an older copy) reports "documents unavailable".
	 */
	class IC_AI_Source_Schema {
		/**
		 * Identifier types in output order.
		 */
		const IDENTIFIER_TYPES = array( 'mpn', 'gtin', 'sku' );

		/**
		 * Maximum schema entries (IC_Source_Schema::MAX_ENTRIES).
		 */
		const MAX_ENTRIES = 60;

		/**
		 * Maximum stored identifier value length in bytes.
		 */
		const IDENTIFIER_VALUE_BYTES = 120;

		/**
		 * Maximum length of an unknown unit kept verbatim.
		 */
		const UNIT_BYTES = 16;

		/**
		 * Results of schema_for() keyed by "target key|post ID" while memoizing, else null.
		 *
		 * @var array|null
		 */
		private static $memo = null;

		/**
		 * Whether the ic/source members this class uses are loaded.
		 *
		 * @return bool
		 */
		public static function source_available() {
			return class_exists( 'IC_Source_Schema', false )
				&& is_callable( array( 'IC_Source_Schema', 'canonical' ) )
				&& is_callable( array( 'IC_Source_Schema', 'hash' ) )
				&& class_exists( 'IC_Source_Units', false )
				&& is_callable( array( 'IC_Source_Units', 'normalize' ) )
				&& is_callable( array( 'IC_Source_Units', 'family' ) )
				&& defined( 'IC_Source_Units::UNITS' )
				&& class_exists( 'IC_Source_Identity', false )
				&& defined( 'IC_Source_Identity::SKU_LABEL_KINDS' );
		}

		/**
		 * Returns the accepted units for a field unit.
		 *
		 * All known units of the unit's family (or of $dimension when the unit
		 * is unknown), plus an unknown non-empty unit verbatim.
		 *
		 * @param string $unit      Field unit as configured.
		 * @param string $dimension Fallback unit family.
		 * @return string[]
		 */
		public static function units_for( $unit, $dimension = '' ) {
			if ( ! self::source_available() ) {
				return array();
			}
			$unit   = is_scalar( $unit ) ? trim( (string) $unit ) : '';
			$family = '' === $unit ? '' : IC_Source_Units::family( $unit );
			$known  = '' !== $family;
			if ( ! $known ) {
				$family = is_scalar( $dimension ) ? (string) $dimension : '';
			}
			$units = array();
			if ( '' !== $family ) {
				foreach ( IC_Source_Units::UNITS as $id => $definition ) {
					if ( is_array( $definition ) && isset( $definition[0] ) && $family === $definition[0] ) {
						$units[] = (string) $id;
					}
				}
			}
			if ( '' !== $unit && ! $known && strlen( $unit ) <= self::UNIT_BYTES ) {
				$units[] = $unit;
			}
			$units = array_values( array_unique( $units ) );
			sort( $units, SORT_STRING );
			return $units;
		}

		/**
		 * Returns the canonical source schema of a post target.
		 *
		 * Without a post ID this is the catalogue profile; with one, the
		 * ic_ai_source_schema filter may use that post's own labels and units.
		 * Never writes data.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int|null     $post_id Post ID, or null (0) for the catalogue profile.
		 * @return array Canonical schema entries, or an empty array when unavailable.
		 */
		public static function schema_for( $target, $post_id = null ) {
			if ( ! is_array( self::$memo ) || ! self::valid_target( $target ) ) {
				return self::build_schema_for( $target, $post_id );
			}
			$key = $target->key() . '|' . ( null === $post_id ? 0 : absint( $post_id ) );
			if ( ! array_key_exists( $key, self::$memo ) ) {
				self::$memo[ $key ] = self::build_schema_for( $target, $post_id );
			}
			return self::$memo[ $key ];
		}

		/**
		 * Turns the request memo of schema_for() on (empty) or off (cleared).
		 *
		 * Off by default. Only a read-only computation over many products turns it
		 * on, and turns it off in a finally block; nothing may write while it is on.
		 *
		 * @param bool $on Whether to memoize.
		 * @return void
		 */
		public static function memoize( $on ) {
			self::$memo = $on ? array() : null;
		}

		/**
		 * Whether the schema_for() memo is on.
		 *
		 * @return bool
		 */
		public static function memoizing() {
			return is_array( self::$memo );
		}

		/**
		 * Builds the canonical source schema of a post target (schema_for() without the memo).
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int|null     $post_id Post ID, or null (0) for the catalogue profile.
		 * @return array Canonical schema entries, or an empty array when unavailable.
		 */
		private static function build_schema_for( $target, $post_id = null ) {
			if ( ! self::source_available() || ! self::valid_target( $target ) ) {
				return array();
			}
			$post_id = null === $post_id ? 0 : absint( $post_id );
			if ( 0 === $post_id ) {
				$post_id = null;
			} elseif ( get_post_type( $post_id ) !== $target->post_type() ) {
				return array();
			}

			$entries = array();
			foreach ( $target->field_map() as $field_key => $field ) {
				if ( ! is_array( $field ) || empty( $field['source_fillable'] ) ) {
					continue;
				}
				$field_key = (string) $field_key;
				if ( isset( $field['type'] ) && 'group' === $field['type'] ) {
					$sub_fields = isset( $field['group_fields'] ) && is_array( $field['group_fields'] ) ? $field['group_fields'] : array();
					$labels     = isset( $field['source_labels'] ) && is_array( $field['source_labels'] ) ? $field['source_labels'] : array();
					foreach ( $sub_fields as $sub_key => $sub_field ) {
						$key   = $field_key . '.' . $sub_key;
						$label = isset( $labels[ $sub_key ] ) ? $labels[ $sub_key ] : ( is_array( $sub_field ) && isset( $sub_field['label'] ) ? $sub_field['label'] : '' );

						$entries[ $key ] = self::field_entry( $key, $label, $field );
					}
					continue;
				}
				$label = isset( $field['source_label'] ) ? $field['source_label'] : ( isset( $field['label'] ) ? $field['label'] : '' );

				$entries[ $field_key ] = self::field_entry( $field_key, $label, $field );
			}

			/**
			 * Filters the source schema entries of a target before canonicalization.
			 *
			 * @param array        $entries {key, label, type, units} entries keyed by key.
			 * @param IC_AI_Target $target  Target.
			 * @param int|null     $post_id Post ID, or null for the catalogue profile.
			 */
			$entries = apply_filters( 'ic_ai_source_schema', $entries, $target, $post_id );
			if ( ! is_array( $entries ) ) {
				return array();
			}

			$list = array();
			$seen = array();
			foreach ( $entries as $entry ) {
				if ( count( $list ) >= self::MAX_ENTRIES ) {
					break;
				}
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$entry = array(
					'key'   => isset( $entry['key'] ) && is_string( $entry['key'] ) ? $entry['key'] : '',
					'label' => isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? wp_strip_all_tags( (string) $entry['label'] ) : '',
					'type'  => isset( $entry['type'] ) && is_string( $entry['type'] ) ? $entry['type'] : '',
					'units' => isset( $entry['units'] ) && is_array( $entry['units'] ) ? array_values( $entry['units'] ) : array(),
				);
				if ( isset( $seen[ $entry['key'] ] ) || null === IC_Source_Schema::canonical( array( $entry ) ) ) {
					continue;
				}
				$seen[ $entry['key'] ] = true;
				$list[]                = $entry;
			}
			if ( empty( $list ) ) {
				return array();
			}
			$canonical = IC_Source_Schema::canonical( $list );
			return is_array( $canonical ) ? $canonical : array();
		}

		/**
		 * Returns the schema hash of a target, or '' when no schema is available.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int|null     $post_id Post ID, or null for the catalogue profile.
		 * @return string
		 */
		public static function schema_hash( $target, $post_id = null ) {
			$schema = self::schema_for( $target, $post_id );
			if ( empty( $schema ) ) {
				return '';
			}
			return (string) IC_Source_Schema::hash( $schema );
		}

		/**
		 * Returns the product identifier fields of a target keyed by type (mpn, gtin, sku).
		 *
		 * @param IC_AI_Target $target Target.
		 * @return array Each {type, field, meta_key, strength, matches_label_kinds}.
		 */
		public static function identifier_fields( $target ) {
			if ( ! self::source_available() || ! self::valid_target( $target ) ) {
				return array();
			}
			$field_map = $target->field_map();
			$fields    = array();
			foreach ( $field_map as $field_key => $field ) {
				if ( ! is_array( $field ) || ! isset( $field['source_identifier'] ) || ! is_string( $field['source_identifier'] ) ) {
					continue;
				}
				$type = sanitize_key( $field['source_identifier'] );
				if ( ! in_array( $type, self::IDENTIFIER_TYPES, true ) || isset( $fields[ $type ] ) ) {
					continue;
				}
				$fields[ $type ] = array(
					'type'                => $type,
					'field'               => (string) $field_key,
					'meta_key'            => isset( $field['meta_key'] ) && is_scalar( $field['meta_key'] ) ? (string) $field['meta_key'] : '', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Identifier definition, not a query.
					'strength'            => 'sku' === $type ? 'weak' : 'strong',
					'matches_label_kinds' => array(),
				);
			}

			/**
			 * Filters the product identifier fields of a target.
			 *
			 * @param array        $fields {type, field, meta_key, strength, matches_label_kinds} keyed by type.
			 * @param IC_AI_Target $target Target.
			 */
			$fields = apply_filters( 'ic_ai_product_identifier_fields', $fields, $target );
			if ( ! is_array( $fields ) ) {
				return array();
			}

			$normalized = array();
			foreach ( $fields as $entry ) {
				$entry = self::identifier_entry( $entry, $field_map );
				if ( null !== $entry ) {
					$normalized[ $entry['type'] ] = $entry;
				}
			}
			$out = array();
			foreach ( self::IDENTIFIER_TYPES as $type ) {
				if ( isset( $normalized[ $type ] ) ) {
					$out[ $type ] = $normalized[ $type ];
				}
			}
			return $out;
		}

		/**
		 * Returns the product identifiers in the wire product_identity shape.
		 *
		 * An identifier field present in $values (field key => raw value, for
		 * example the editor's unsaved form values) wins over the stored meta.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param array|null   $values  Optional field key => raw value overrides.
		 * @return array {mpn?: string, gtin?: string, sku?: {value, strength, matches_label_kinds}}.
		 */
		public static function product_identity( $target, $post_id, $values = null ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || ! self::valid_target( $target ) || get_post_type( $post_id ) !== $target->post_type() ) {
				return array();
			}
			$values   = is_array( $values ) ? $values : array();
			$identity = array();
			foreach ( self::identifier_fields( $target ) as $type => $field ) {
				$value = array_key_exists( $field['field'], $values ) ? $values[ $field['field'] ] : self::stored_meta( $target, $post_id, $field['meta_key'] );
				if ( ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( (string) $value );
				if ( '' === $value || strlen( $value ) > self::IDENTIFIER_VALUE_BYTES ) {
					continue;
				}
				if ( 'sku' === $type ) {
					$identity['sku'] = array(
						'value'               => $value,
						'strength'            => $field['strength'],
						'matches_label_kinds' => $field['matches_label_kinds'],
					);
					continue;
				}
				$identity[ $type ] = $value;
			}
			return $identity;
		}

		/**
		 * Returns the stored meta value of a post as a string ('' when missing or not scalar).
		 *
		 * A host that keeps some meta outside the plain meta rows (for example a
		 * compressed store for hidden posts) can supply the value through the
		 * `ic_ai_source_stored_meta` filter; it runs only when the plain value is empty.
		 *
		 * @param IC_AI_Target|null $target   Target.
		 * @param int               $post_id  Post ID.
		 * @param string            $meta_key Meta key.
		 * @return string
		 */
		public static function stored_meta( $target, $post_id, $meta_key ) {
			$value = get_post_meta( absint( $post_id ), (string) $meta_key, true );
			if ( ! is_scalar( $value ) || is_bool( $value ) || '' === (string) $value ) {
				/**
				 * Filters an empty stored meta value read for source documents.
				 *
				 * @param mixed             $value    Plain stored value ('' when missing).
				 * @param int               $post_id  Post ID.
				 * @param string            $meta_key Meta key.
				 * @param IC_AI_Target|null $target   Target.
				 */
				$value = apply_filters( 'ic_ai_source_stored_meta', $value, absint( $post_id ), (string) $meta_key, $target );
			}
			return is_scalar( $value ) && ! is_bool( $value ) ? (string) $value : '';
		}

		/**
		 * Returns the store unit of every number/range schema entry that has one.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int|null     $post_id Post ID, or null for the catalogue profile.
		 * @return array Schema key => unit.
		 */
		public static function store_units( $target, $post_id = null ) {
			$schema = self::schema_for( $target, $post_id );
			if ( empty( $schema ) ) {
				return array();
			}
			$measured = array();
			$keys     = array();
			foreach ( $schema as $entry ) {
				$keys[ $entry['key'] ] = true;
				if ( 'number' === $entry['type'] || 'range' === $entry['type'] ) {
					$measured[ $entry['key'] ] = true;
				}
			}
			$units = array();
			foreach ( $target->field_map() as $field_key => $field ) {
				if ( ! is_array( $field ) || empty( $field['source_unit'] ) || ! is_string( $field['source_unit'] ) ) {
					continue;
				}
				$field_key = (string) $field_key;
				if ( isset( $field['type'] ) && 'group' === $field['type'] ) {
					$sub_fields = isset( $field['group_fields'] ) && is_array( $field['group_fields'] ) ? $field['group_fields'] : array();
					foreach ( array_keys( $sub_fields ) as $sub_key ) {
						$key = $field_key . '.' . $sub_key;
						if ( isset( $measured[ $key ] ) ) {
							$units[ $key ] = $field['source_unit'];
						}
					}
					continue;
				}
				if ( isset( $measured[ $field_key ] ) ) {
					$units[ $field_key ] = $field['source_unit'];
				}
			}

			/**
			 * Filters the store unit of each number/range source schema entry.
			 *
			 * @param array        $units   Schema key => unit.
			 * @param IC_AI_Target $target  Target.
			 * @param int|null     $post_id Post ID, or null for the catalogue profile.
			 */
			$units = apply_filters( 'ic_ai_source_store_units', $units, $target, null === $post_id || 0 === absint( $post_id ) ? null : absint( $post_id ) );
			if ( ! is_array( $units ) ) {
				return array();
			}
			$out = array();
			foreach ( $units as $key => $unit ) {
				if ( isset( $keys[ $key ] ) && is_string( $unit ) && '' !== $unit && strlen( $unit ) <= self::UNIT_BYTES ) {
					$out[ (string) $key ] = $unit;
				}
			}
			return $out;
		}

		/**
		 * Whether the target is a valid post target.
		 *
		 * @param mixed $target Target.
		 * @return bool
		 */
		private static function valid_target( $target ) {
			return $target instanceof IC_AI_Target && $target->is_valid() && 'post' === $target->kind();
		}

		/**
		 * Builds one schema entry from a field definition.
		 *
		 * @param string $key   Entry key.
		 * @param mixed  $label Label.
		 * @param array  $field Field definition carrying the source keys.
		 * @return array
		 */
		private static function field_entry( $key, $label, array $field ) {
			$type  = self::field_type( $field );
			$units = array();
			if ( 'number' === $type || 'range' === $type ) {
				$units = self::units_for(
					isset( $field['source_unit'] ) ? $field['source_unit'] : '',
					isset( $field['source_dimension'] ) ? $field['source_dimension'] : ''
				);
			}
			return array(
				'key'   => $key,
				'label' => is_scalar( $label ) ? wp_strip_all_tags( (string) $label ) : '',
				'type'  => $type,
				'units' => $units,
			);
		}

		/**
		 * Maps a field definition to its schema type.
		 *
		 * @param array $field Field definition.
		 * @return string
		 */
		private static function field_type( array $field ) {
			$identifier = isset( $field['source_identifier'] ) && is_string( $field['source_identifier'] ) ? $field['source_identifier'] : '';
			if ( 'mpn' === $identifier || 'gtin' === $identifier ) {
				return $identifier;
			}
			$kind = isset( $field['source_value_kind'] ) && is_string( $field['source_value_kind'] ) ? $field['source_value_kind'] : '';
			switch ( $kind ) {
				case 'measure':
				case 'number':
					return 'number';
				case 'range':
					return 'range';
				case 'enum_text':
					return 'enum_text';
			}
			return 'text';
		}

		/**
		 * Normalizes one filtered identifier field, or returns null to drop it.
		 *
		 * @param mixed $entry     Filtered entry.
		 * @param array $field_map Target field map.
		 * @return array|null
		 */
		private static function identifier_entry( $entry, array $field_map ) {
			if ( ! is_array( $entry ) || ! isset( $entry['type'] ) || ! is_string( $entry['type'] ) ) {
				return null;
			}
			$type = sanitize_key( $entry['type'] );
			if ( ! in_array( $type, self::IDENTIFIER_TYPES, true ) ) {
				return null;
			}
			$field    = isset( $entry['field'] ) && is_string( $entry['field'] ) ? $entry['field'] : '';
			$meta_key = isset( $entry['meta_key'] ) && is_string( $entry['meta_key'] ) ? $entry['meta_key'] : '';
			if ( '' === $meta_key && '' !== $field && isset( $field_map[ $field ]['meta_key'] ) && is_string( $field_map[ $field ]['meta_key'] ) ) {
				$meta_key = $field_map[ $field ]['meta_key'];
			}
			if ( '' === $meta_key ) {
				return null;
			}
			$strength = 'strong';
			$kinds    = array();
			if ( 'sku' === $type ) {
				$strength = isset( $entry['strength'] ) && in_array( $entry['strength'], array( 'strong', 'weak' ), true ) ? $entry['strength'] : 'weak';
				if ( 'strong' === $strength ) {
					$given = isset( $entry['matches_label_kinds'] ) ? array_filter( (array) $entry['matches_label_kinds'], 'is_string' ) : array();
					$kinds = empty( $given ) ? IC_Source_Identity::SKU_LABEL_KINDS : array_intersect( IC_Source_Identity::SKU_LABEL_KINDS, $given );
					$kinds = array_values( $kinds );
				}
			}
			return array(
				'type'                => $type,
				'field'               => $field,
				'meta_key'            => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Identifier definition, not a query.
				'strength'            => $strength,
				'matches_label_kinds' => $kinds,
			);
		}
	}
}
