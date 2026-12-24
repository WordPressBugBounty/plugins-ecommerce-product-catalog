<?php
/**
 * Target schema canonicalization and schema_hash.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Schema', false ) ) {
	/**
	 * Canonicalizes a target schema ({key,label,type,units} entries) and hashes it.
	 */
	class IC_Source_Schema {
		const VERSION = 'schema@1';

		/**
		 * Maximum number of schema entries.
		 */
		const MAX_ENTRIES = 60;

		/**
		 * Returns the canonical schema, or null when the schema is invalid.
		 *
		 * Entries are sorted by key; labels have whitespace runs collapsed and
		 * are trimmed; units are normalized (unknown units kept as trimmed
		 * originals), deduplicated and sorted.
		 *
		 * @param array $schema List of {key, label, type, units} entries.
		 * @return array|null
		 */
		public static function canonical( array $schema ) {
			if ( empty( $schema ) || count( $schema ) > self::MAX_ENTRIES || ! self::is_list( $schema ) ) {
				return null;
			}
			$out = array();
			foreach ( $schema as $entry ) {
				$canonical = self::canonical_entry( $entry );
				if ( null === $canonical || isset( $out[ $canonical['key'] ] ) ) {
					return null;
				}
				$out[ $canonical['key'] ] = $canonical;
			}
			ksort( $out, SORT_STRING );
			return array_values( $out );
		}

		/**
		 * Canonical JSON: object keys sorted recursively in byte order, lists kept in order.
		 *
		 * @param mixed $value Value.
		 * @return string
		 */
		public static function canonical_json( $value ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP module with no WordPress API; canonical JSON must be the exact json_encode output and fail on invalid UTF-8.
			return (string) json_encode( self::sort_keys( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		/**
		 * Schema hash: sha256 of VERSION, "\n" and the canonical JSON; '' when invalid.
		 *
		 * @param array $schema Schema entries.
		 * @return string
		 */
		public static function hash( array $schema ) {
			$canonical = self::canonical( $schema );
			if ( null === $canonical ) {
				return '';
			}
			return hash( 'sha256', self::VERSION . "\n" . self::canonical_json( $canonical ) );
		}

		/**
		 * Canonicalizes one entry.
		 *
		 * @param mixed $entry Entry.
		 * @return array|null
		 */
		private static function canonical_entry( $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['key'], $entry['label'], $entry['type'] ) ) {
				return null;
			}
			$key   = $entry['key'];
			$label = $entry['label'];
			$type  = $entry['type'];
			if ( ! is_string( $key ) || ! is_string( $label ) || ! is_string( $type ) ) {
				return null;
			}
			if ( strlen( $key ) > 64 || ! preg_match( '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/', $key ) ) {
				return null;
			}
			if ( ! preg_match( '/^[a-z_]{1,32}$/', $type ) ) {
				return null;
			}
			$label = preg_replace( '/\s+/u', ' ', $label );
			if ( null === $label ) {
				return null;
			}
			$label = trim( $label );
			if ( '' === $label || strlen( $label ) > 120 ) {
				return null;
			}
			$units = self::canonical_units( isset( $entry['units'] ) ? $entry['units'] : array() );
			if ( null === $units ) {
				return null;
			}
			return array(
				'key'   => $key,
				'label' => $label,
				'type'  => $type,
				'units' => $units,
			);
		}

		/**
		 * Canonical unit list, or null when invalid.
		 *
		 * @param mixed $units Units.
		 * @return string[]|null
		 */
		private static function canonical_units( $units ) {
			if ( ! is_array( $units ) || ! self::is_list( $units ) ) {
				return null;
			}
			$out = array();
			foreach ( $units as $unit ) {
				if ( ! is_string( $unit ) || strlen( $unit ) > 16 ) {
					return null;
				}
				$unit = trim( $unit );
				if ( '' === $unit ) {
					continue;
				}
				$id    = IC_Source_Units::normalize( $unit );
				$out[] = '' === $id ? $unit : $id;
			}
			$out = array_values( array_unique( $out ) );
			sort( $out, SORT_STRING );
			return $out;
		}

		/**
		 * Sorts object keys recursively; lists keep their order.
		 *
		 * @param mixed $value Value.
		 * @return mixed
		 */
		private static function sort_keys( $value ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			$is_list = self::is_list( $value );
			foreach ( $value as $k => $item ) {
				$value[ $k ] = self::sort_keys( $item );
			}
			if ( $is_list ) {
				return $value;
			}
			ksort( $value, SORT_STRING );
			return (object) $value;
		}

		/**
		 * Whether an array is a list (keys 0..n-1 in order).
		 *
		 * @param array $value Array.
		 * @return bool
		 */
		private static function is_list( array $value ) {
			return array_keys( $value ) === range( 0, count( $value ) - 1 ) || array() === $value;
		}
	}
}
