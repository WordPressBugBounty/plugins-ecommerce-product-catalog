<?php
/**
 * Deterministic classification of verified source facts against target values.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Classifier', false ) ) {
	/**
	 * Classifies facts per target key (fill, match, conflict, ambiguous, uncomparable, not_found)
	 * and projects the stage B input.
	 */
	class IC_Source_Classifier {
		/**
		 * Classification statuses.
		 *
		 * @var string[]
		 */
		const STATUSES = array( 'fill', 'match', 'conflict', 'ambiguous', 'uncomparable', 'not_found', 'source_conflict' );

		/**
		 * Identity results that do not quarantine the facts.
		 *
		 * @var string[]
		 */
		const TRUSTED_IDENTITY = array( 'MATCH', 'INSUFFICIENT' );

		/**
		 * Classifies facts for every schema target.
		 *
		 * Identifier targets (schema type mpn or gtin) ignore bundle facts and take
		 * their candidates from the selected identity group only. Every other type
		 * (model, manufacturer and variant included) never takes identity values.
		 *
		 * @param array $fact_sets       List of facts@1 results (bundles), each with facts[] {target, candidates[] {value, unit, raw_value, loc, snippet}}, optional bundle_id and item {id, identities[]}.
		 * @param array $schema          Schema entries {key, label, type, units}.
		 * @param array $current         Current target values keyed by target key.
		 * @param array $identity_result Identity result {result, overridden?, selected?: {item_id, group}|null, group_count?: int}.
		 * @return array {by_target: {key: {status, candidates}}, counts: {status: int}, quarantined_by_identity: bool}
		 */
		public static function classify( array $fact_sets, array $schema, array $current, array $identity_result ) {
			$candidates = self::candidates_by_target( $fact_sets );
			$entries    = self::schema_entries( $schema );
			$counts     = array_fill_keys( self::STATUSES, 0 );
			$by_target  = array();
			foreach ( self::target_keys( $schema ) as $key ) {
				$type  = isset( $entries[ $key ]['type'] ) && is_string( $entries[ $key ]['type'] ) ? $entries[ $key ]['type'] : '';
				$units = isset( $entries[ $key ]['units'] ) && is_array( $entries[ $key ]['units'] ) ? array_values( $entries[ $key ]['units'] ) : array();
				$value = isset( $current[ $key ] ) ? $current[ $key ] : null;
				if ( in_array( $type, IC_Source_Identity::TARGET_TYPES, true ) ) {
					list( $status, $list ) = self::identifier_target( $type, $fact_sets, $identity_result, $value );
				} else {
					$list   = isset( $candidates[ $key ] ) ? $candidates[ $key ] : array();
					$status = self::status( $list, $value, $type, $units );
				}

				$by_target[ $key ] = array(
					'status'     => $status,
					'candidates' => $list,
				);
				++$counts[ $status ];
			}
			return array(
				'by_target'               => $by_target,
				'counts'                  => $counts,
				'quarantined_by_identity' => self::quarantined( $identity_result ),
			);
		}

		/**
		 * Whether one candidate equals a current value by the classifier's own comparison.
		 *
		 * Read-only: the same rule classify() uses for a single distinct candidate
		 * ("230 V" equals "0.23 kV" for a number with a known unit). It has no effect
		 * on classify().
		 *
		 * @param string   $type      Schema type.
		 * @param mixed    $candidate Candidate {value, unit, raw_value}.
		 * @param mixed    $current   Current value.
		 * @param string[] $units     Schema units.
		 * @return bool
		 */
		public static function matches( $type, $candidate, $current, array $units = array() ) {
			return is_array( $candidate ) && is_scalar( $current ) && 'match' === self::compare( (string) $type, $candidate, $current, array_values( $units ) );
		}

		/**
		 * Status rules: not_found, ambiguous, fill, then match / conflict / uncomparable.
		 *
		 * @param array    $candidates Candidates for one target.
		 * @param mixed    $current    Current value.
		 * @param string   $type       Schema type.
		 * @param string[] $units      Schema units.
		 * @return string
		 */
		private static function status( array $candidates, $current, $type = '', array $units = array() ) {
			if ( empty( $candidates ) ) {
				return 'not_found';
			}
			$distinct = array();
			foreach ( $candidates as $candidate ) {
				$distinct[ self::distinct_key( $type, $candidate ) ] = true;
			}
			if ( count( $distinct ) > 1 ) {
				return 'ambiguous';
			}
			if ( self::is_empty_value( $current ) ) {
				return 'fill';
			}
			return self::compare( $type, reset( $candidates ), $current, $units );
		}

		/**
		 * Key that tells two candidates apart.
		 *
		 * @param string $type      Schema type.
		 * @param array  $candidate Candidate.
		 * @return string
		 */
		private static function distinct_key( $type, array $candidate ) {
			$value = isset( $candidate['value'] ) && is_scalar( $candidate['value'] ) ? (string) $candidate['value'] : '';
			if ( in_array( $type, IC_Source_Identity::TARGET_TYPES, true ) ) {
				return IC_Source_Identity::by_type( $type, $value );
			}
			$unit = isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? (string) $candidate['unit'] : '';
			return IC_Source_Text::evidence( $value ) . '|' . IC_Source_Units::normalize( $unit );
		}

		/**
		 * Compares the single distinct candidate with a non-empty current value.
		 *
		 * Text and enum_text compare by evidence normalization of the candidate value
		 * or its verified raw_value (strict equality only); a candidate with a
		 * unit also matches its value written with that unit ("230 V", "230V") or,
		 * for a known unit, the same quantity in a convertible unit ("0.23 kV").
		 * Identifier targets compare by their normalizer, numbers only when both
		 * sides are one number with a known unit (or no unit and exactly one schema
		 * unit), converted and equal within 1e-9 relative. Anything else is uncomparable.
		 *
		 * @param string   $type      Schema type.
		 * @param array    $candidate Candidate.
		 * @param mixed    $current   Current value.
		 * @param string[] $units     Schema units.
		 * @return string match, conflict or uncomparable.
		 */
		private static function compare( $type, $candidate, $current, array $units ) {
			if ( ! is_array( $candidate ) || ! is_scalar( $current ) ) {
				return 'uncomparable';
			}
			$value   = isset( $candidate['value'] ) && is_scalar( $candidate['value'] ) ? (string) $candidate['value'] : '';
			$current = (string) $current;
			if ( in_array( $type, IC_Source_Identity::TARGET_TYPES, true ) ) {
				$a = IC_Source_Identity::by_type( $type, $value );
				$b = IC_Source_Identity::by_type( $type, $current );
				if ( '' === $a || '' === $b ) {
					return 'uncomparable';
				}
				return $a === $b ? 'match' : 'conflict';
			}
			if ( 'text' === $type || 'enum_text' === $type ) {
				return '' === self::text_match_rule( $candidate, $current ) ? 'conflict' : 'match';
			}
			if ( 'number' !== $type ) {
				return 'uncomparable';
			}
			$unit = isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? (string) $candidate['unit'] : '';
			$a    = self::quantity( $value, $unit, $units );
			$b    = self::quantity_text( $current, $units );
			if ( null === $a || null === $b ) {
				return 'uncomparable';
			}
			$converted = IC_Source_Units::convert( $a[0], $a[1], $b[1] );
			if ( null === $converted ) {
				return 'uncomparable';
			}
			$scale = max( abs( $converted ), abs( $b[0] ) );
			return abs( $converted - $b[0] ) <= 1e-9 * $scale ? 'match' : 'conflict';
		}

		/**
		 * Which text rule matches a text or enum_text candidate with a current value.
		 *
		 * Rules in order: evidence-equal candidate value, evidence-equal verified
		 * raw_value (strict equality only), then the value written with its unit.
		 *
		 * @param array  $candidate Candidate.
		 * @param string $current   Current value.
		 * @return string value, raw_value, unit or '' when none matches.
		 */
		private static function text_match_rule( array $candidate, $current ) {
			$value   = isset( $candidate['value'] ) && is_scalar( $candidate['value'] ) ? (string) $candidate['value'] : '';
			$current = (string) $current;
			if ( IC_Source_Text::evidence( $value ) === IC_Source_Text::evidence( $current ) ) {
				return 'value';
			}
			$raw = isset( $candidate['raw_value'] ) && is_scalar( $candidate['raw_value'] ) ? (string) $candidate['raw_value'] : '';
			if ( '' !== trim( $raw ) && IC_Source_Text::evidence( $raw ) === IC_Source_Text::evidence( $current ) ) {
				return 'raw_value';
			}
			$unit = isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? (string) $candidate['unit'] : '';
			return self::text_with_unit_matches( $value, $unit, $current ) ? 'unit' : '';
		}

		/**
		 * Whether a text current value is the candidate value written with its unit.
		 *
		 * Matches "<value> <unit>" and "<value><unit>" by evidence normalization,
		 * and for a known unit the same quantity in a convertible unit within
		 * 1e-9 relative. An empty unit never matches.
		 *
		 * @param string $value   Candidate value.
		 * @param string $unit    Candidate unit.
		 * @param string $current Current value.
		 * @return bool
		 */
		private static function text_with_unit_matches( $value, $unit, $current ) {
			$unit = trim( (string) $unit );
			if ( '' === $unit ) {
				return false;
			}
			$evidence = IC_Source_Text::evidence( $current );
			if ( IC_Source_Text::evidence( $value . ' ' . $unit ) === $evidence || IC_Source_Text::evidence( $value . $unit ) === $evidence ) {
				return true;
			}
			if ( '' === IC_Source_Units::normalize( $unit ) ) {
				return false;
			}
			$a = self::quantity( $value, $unit, array() );
			$b = self::quantity_text( $current, array() );
			if ( null === $a || null === $b ) {
				return false;
			}
			$converted = IC_Source_Units::convert( $a[0], $a[1], $b[1] );
			if ( null === $converted ) {
				return false;
			}
			$scale = max( abs( $converted ), abs( $b[0] ) );
			return abs( $converted - $b[0] ) <= 1e-9 * $scale;
		}

		/**
		 * Reads "<number> <unit>" (unit optional) as one quantity.
		 *
		 * @param string   $text  Text.
		 * @param string[] $units Schema units.
		 * @return array|null {0: float, 1: unit}
		 */
		private static function quantity_text( $text, array $units ) {
			if ( ! preg_match( '/^\s*(.*?\d)\s*([^\d]*?)\s*$/su', $text, $m ) ) {
				return null;
			}
			return self::quantity( $m[1], $m[2], $units );
		}

		/**
		 * One number with a known unit; an empty unit takes the only schema unit.
		 *
		 * @param string   $number Number as written.
		 * @param string   $unit   Unit as written.
		 * @param string[] $units  Schema units.
		 * @return array|null {0: float, 1: unit}
		 */
		private static function quantity( $number, $unit, array $units ) {
			$number = trim( (string) $number );
			if ( ! preg_match( "/^-?[\d.,'\x{2019}]+$/u", $number ) ) {
				return null;
			}
			$parsed = IC_Source_Numbers::parse( $number );
			if ( null === $parsed ) {
				return null;
			}
			$unit = trim( (string) $unit );
			if ( '' === $unit ) {
				if ( 1 !== count( $units ) || ! is_scalar( $units[0] ) ) {
					return null;
				}
				$unit = (string) $units[0];
			}
			if ( '' === IC_Source_Units::normalize( $unit ) ) {
				return null;
			}
			return array( (float) $parsed, $unit );
		}

		/**
		 * Status and candidates of an identifier target (schema type mpn or gtin).
		 *
		 * @param string $type            mpn or gtin.
		 * @param array  $fact_sets       Fact sets (bundles).
		 * @param array  $identity_result Identity result with selected / group_count.
		 * @param mixed  $current         Current value.
		 * @return array {0: status, 1: candidates}
		 */
		private static function identifier_target( $type, array $fact_sets, array $identity_result, $current ) {
			$selected = isset( $identity_result['selected'] ) && is_array( $identity_result['selected'] ) && isset( $identity_result['selected']['group'] ) && is_array( $identity_result['selected']['group'] ) ? $identity_result['selected'] : null;
			if ( null !== $selected ) {
				$item_id = isset( $selected['item_id'] ) && is_scalar( $selected['item_id'] ) ? (string) $selected['item_id'] : '';
				$list    = self::group_candidates( $type, $selected['group'], self::from_for_item( $fact_sets, $item_id ) );
				return array( self::status( $list, $current, $type ), $list );
			}
			$groups = array();
			foreach ( $fact_sets as $set ) {
				if ( ! is_array( $set ) || ! isset( $set['item'] ) || ! is_array( $set['item'] ) || empty( $set['item']['identities'] ) || ! is_array( $set['item']['identities'] ) ) {
					continue;
				}
				$item_id = isset( $set['item']['id'] ) && is_scalar( $set['item']['id'] ) ? (string) $set['item']['id'] : '';
				foreach ( $set['item']['identities'] as $group ) {
					if ( is_array( $group ) ) {
						$groups[] = array( $group, self::from_for_item( array( $set ), $item_id ) );
					}
				}
			}
			$group_count = isset( $identity_result['group_count'] ) ? (int) $identity_result['group_count'] : count( $groups );
			if ( $group_count <= 1 ) {
				return array( 'not_found', array() );
			}
			$list = array();
			$seen = array();
			foreach ( $groups as $entry ) {
				foreach ( self::group_candidates( $type, $entry[0], $entry[1] ) as $candidate ) {
					$key = IC_Source_Identity::by_type( $type, $candidate['value'] );
					if ( ! isset( $seen[ $key ] ) ) {
						$seen[ $key ] = true;
						$list[]       = $candidate;
					}
				}
			}
			return array( empty( $list ) ? 'not_found' : 'ambiguous', $list );
		}

		/**
		 * Candidates of one identity group for an identifier type (valid values; packaging GTINs left out).
		 *
		 * @param string     $type  mpn or gtin.
		 * @param array      $group Identity group.
		 * @param array|null $from  Candidate origin {bundle_id, item_id}.
		 * @return array
		 */
		private static function group_candidates( $type, array $group, $from ) {
			$out = array();
			foreach ( isset( $group[ $type ] ) && is_array( $group[ $type ] ) ? $group[ $type ] : array() as $value ) {
				$object = is_array( $value ) ? $value : array( 'value' => $value );
				if ( ! isset( $object['value'] ) || ! is_scalar( $object['value'] ) || '' === IC_Source_Identity::by_type( $type, (string) $object['value'] ) ) {
					continue;
				}
				if ( 'gtin' === $type && IC_Source_Identity::is_packaging_label( IC_Source_Identity::gtin_label( $object ) ) ) {
					continue;
				}
				$candidate = array(
					'value'     => (string) $object['value'],
					'unit'      => '',
					'raw_value' => isset( $object['raw_value'] ) && is_scalar( $object['raw_value'] ) ? (string) $object['raw_value'] : (string) $object['value'],
					'loc'       => isset( $object['loc'] ) ? $object['loc'] : ( isset( $group['loc'] ) ? $group['loc'] : null ),
					'snippet'   => isset( $object['snippet'] ) && is_scalar( $object['snippet'] ) ? (string) $object['snippet'] : '',
				);
				if ( null !== $from ) {
					$candidate['from'] = $from;
				}
				$out[] = $candidate;
			}
			return $out;
		}

		/**
		 * Candidate origin for an item: the first fact set whose item id matches.
		 *
		 * @param array  $fact_sets Fact sets.
		 * @param string $item_id   Item ID.
		 * @return array|null {bundle_id, item_id}
		 */
		private static function from_for_item( array $fact_sets, $item_id ) {
			foreach ( $fact_sets as $set ) {
				$from = is_array( $set ) ? self::from( $set ) : null;
				if ( null !== $from && $from['item_id'] === $item_id ) {
					return $from;
				}
			}
			return null;
		}

		/**
		 * Origin of a fact set's candidates, when it carries a bundle ID and an item ID.
		 *
		 * @param array $set Fact set.
		 * @return array|null
		 */
		private static function from( array $set ) {
			if ( ! isset( $set['bundle_id'], $set['item']['id'] ) || ! is_string( $set['bundle_id'] ) || ! is_scalar( $set['item']['id'] ) ) {
				return null;
			}
			return array(
				'bundle_id' => $set['bundle_id'],
				'item_id'   => (string) $set['item']['id'],
			);
		}

		/**
		 * Stage B input: verified facts (fill + match) and the do-not-state labels
		 * (conflict, ambiguous, uncomparable), in schema order.
		 *
		 * A text or enum_text fact is stated as printed, as the candidate's verified
		 * raw_value with no unit, when it is a fill (the product field is empty) with a
		 * non-empty raw_value, or a match whose current value matched only that
		 * raw_value (the product's own value). Every other fact, numeric targets
		 * included, keeps the candidate value and unit.
		 *
		 * Empty when the facts are quarantined by identity or when both lists are empty.
		 *
		 * @param array $classification Result of classify().
		 * @param array $schema         Schema entries.
		 * @param array $current        Current target values keyed by target key, as given to classify().
		 * @return array {facts: [{key, label, value, unit}], do_not_state: [label]} or array().
		 */
		public static function stage_b_input( array $classification, array $schema, array $current = array() ) {
			if ( ! empty( $classification['quarantined_by_identity'] ) || empty( $classification['by_target'] ) || ! is_array( $classification['by_target'] ) ) {
				return array();
			}
			$facts        = array();
			$do_not_state = array();
			foreach ( self::schema_entries( $schema ) as $key => $entry ) {
				if ( ! isset( $classification['by_target'][ $key ]['status'] ) ) {
					continue;
				}
				$target = $classification['by_target'][ $key ];
				$label  = isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? (string) $entry['label'] : (string) $key;
				if ( in_array( $target['status'], array( 'fill', 'match' ), true ) && ! empty( $target['candidates'] ) && is_array( $target['candidates'] ) ) {
					$candidate = reset( $target['candidates'] );
					$fact      = array(
						'key'   => (string) $key,
						'label' => $label,
						'value' => isset( $candidate['value'] ) && is_scalar( $candidate['value'] ) ? (string) $candidate['value'] : '',
						'unit'  => isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? (string) $candidate['unit'] : '',
					);
					$type      = isset( $entry['type'] ) && is_string( $entry['type'] ) ? $entry['type'] : '';
					$is_text   = ( 'text' === $type || 'enum_text' === $type ) && is_array( $candidate );
					if ( $is_text && 'fill' === $target['status'] && isset( $candidate['raw_value'] ) && is_scalar( $candidate['raw_value'] ) && '' !== trim( (string) $candidate['raw_value'] ) ) {
						$fact['value'] = (string) $candidate['raw_value'];
						$fact['unit']  = '';
					} elseif ( $is_text && 'match' === $target['status'] && isset( $current[ $key ] ) && is_scalar( $current[ $key ] ) && 'raw_value' === self::text_match_rule( $candidate, $current[ $key ] ) ) {
						$fact['value'] = (string) $candidate['raw_value'];
						$fact['unit']  = '';
					}
					$facts[] = $fact;
				} elseif ( in_array( $target['status'], array( 'conflict', 'ambiguous', 'uncomparable' ), true ) ) {
					$do_not_state[] = $label;
				}
			}
			if ( empty( $facts ) && empty( $do_not_state ) ) {
				return array();
			}
			return array(
				'facts'        => $facts,
				'do_not_state' => $do_not_state,
			);
		}

		/**
		 * Schema entries keyed by target key, in schema order (first entry wins).
		 *
		 * @param array $schema Schema entries.
		 * @return array<string,array>
		 */
		private static function schema_entries( array $schema ) {
			$out = array();
			foreach ( $schema as $entry ) {
				if ( is_array( $entry ) && isset( $entry['key'] ) && is_string( $entry['key'] ) && '' !== $entry['key'] && ! isset( $out[ $entry['key'] ] ) ) {
					$out[ $entry['key'] ] = $entry;
				}
			}
			return $out;
		}

		/**
		 * Candidates per target key, across all fact sets, in input order.
		 *
		 * @param array $fact_sets Fact sets.
		 * @return array<string,array>
		 */
		private static function candidates_by_target( array $fact_sets ) {
			$out = array();
			foreach ( $fact_sets as $set ) {
				if ( ! is_array( $set ) || empty( $set['facts'] ) || ! is_array( $set['facts'] ) ) {
					continue;
				}
				$from = self::from( $set );
				foreach ( $set['facts'] as $fact ) {
					if ( ! is_array( $fact ) || ! isset( $fact['target'] ) || ! is_string( $fact['target'] ) || empty( $fact['candidates'] ) || ! is_array( $fact['candidates'] ) ) {
						continue;
					}
					foreach ( $fact['candidates'] as $candidate ) {
						if ( is_array( $candidate ) ) {
							if ( null !== $from ) {
								$candidate['from'] = $from;
							}
							$out[ $fact['target'] ][] = $candidate;
						}
					}
				}
			}
			return $out;
		}

		/**
		 * Unique target keys of the schema, sorted.
		 *
		 * @param array $schema Schema entries.
		 * @return string[]
		 */
		private static function target_keys( array $schema ) {
			$keys = array();
			foreach ( $schema as $entry ) {
				if ( is_array( $entry ) && isset( $entry['key'] ) && is_string( $entry['key'] ) && '' !== $entry['key'] ) {
					$keys[ $entry['key'] ] = true;
				}
			}
			$keys = array_keys( $keys );
			sort( $keys, SORT_STRING );
			return $keys;
		}

		/**
		 * Whether a current value counts as empty.
		 *
		 * @param mixed $value Current value.
		 * @return bool
		 */
		private static function is_empty_value( $value ) {
			if ( null === $value || array() === $value || false === $value ) {
				return true;
			}
			return is_string( $value ) && '' === trim( $value );
		}

		/**
		 * Whether the identity result quarantines the facts.
		 *
		 * @param array $identity_result Identity result.
		 * @return bool
		 */
		private static function quarantined( array $identity_result ) {
			if ( ! empty( $identity_result['overridden'] ) ) {
				return false;
			}
			$result = isset( $identity_result['result'] ) && is_string( $identity_result['result'] ) ? $identity_result['result'] : '';
			return ! in_array( $result, self::TRUSTED_IDENTITY, true );
		}
	}
}
