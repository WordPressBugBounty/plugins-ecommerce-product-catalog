<?php
/**
 * Unit normalization and conversion for source document facts.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_Source_Units', false ) ) {
	/**
	 * Maps unit spellings to canonical unit ids and converts within a unit family.
	 */
	class IC_Source_Units {
		/**
		 * Canonical unit id => array( family, factor to the family base unit ).
		 *
		 * Temperature uses the marker 'F' for Fahrenheit (offset conversion).
		 *
		 * @var array<string,array{0:string,1:float|int|string}>
		 */
		const UNITS = array(
			'g'      => array( 'mass', 1 ),
			'kg'     => array( 'mass', 1000 ),
			'lb'     => array( 'mass', 453.59237 ),
			'oz'     => array( 'mass', 28.349523 ),
			'mm'     => array( 'length', 1 ),
			'cm'     => array( 'length', 10 ),
			'm'      => array( 'length', 1000 ),
			'in'     => array( 'length', 25.4 ),
			'ft'     => array( 'length', 304.8 ),
			'W'      => array( 'power', 1 ),
			'kW'     => array( 'power', 1000 ),
			'mW'     => array( 'power', 0.001 ),
			'V'      => array( 'voltage', 1 ),
			'kV'     => array( 'voltage', 1000 ),
			'mV'     => array( 'voltage', 0.001 ),
			'A'      => array( 'current', 1 ),
			'mA'     => array( 'current', 0.001 ),
			'Hz'     => array( 'frequency', 1 ),
			'kHz'    => array( 'frequency', 1000 ),
			'MHz'    => array( 'frequency', 1000000 ),
			'C'      => array( 'temperature', 1 ),
			'F'      => array( 'temperature', 'F' ),
			'dB'     => array( 'sound', 1 ),
			'mAh'    => array( 'charge', 0.001 ),
			'Ah'     => array( 'charge', 1 ),
			'Wh'     => array( 'energy', 1 ),
			'GB'     => array( 'data', 1 ),
			'TB'     => array( 'data', 1000 ),
			'l'      => array( 'volume', 1 ),
			'lm'     => array( 'luminous_flux', 1 ),
			'months' => array( 'time', 1 ),
			'years'  => array( 'time', 12 ),
			'N'      => array( 'force', 1 ),
		);

		/**
		 * Lower-case spelling => canonical unit id (canonical ids included in lower case).
		 *
		 * @var array<string,string>
		 */
		const ALIASES = array(
			'g'         => 'g',
			'gram'      => 'g',
			'grams'     => 'g',
			'kg'        => 'kg',
			'kilogram'  => 'kg',
			'kilograms' => 'kg',
			'lb'        => 'lb',
			'lbs'       => 'lb',
			'pound'     => 'lb',
			'pounds'    => 'lb',
			'oz'        => 'oz',
			'mm'        => 'mm',
			'cm'        => 'cm',
			'm'         => 'm',
			'meter'     => 'm',
			'meters'    => 'm',
			'metre'     => 'm',
			'metres'    => 'm',
			'in'        => 'in',
			'inch'      => 'in',
			'inches'    => 'in',
			'"'         => 'in',
			'ft'        => 'ft',
			'feet'      => 'ft',
			'w'         => 'W',
			'watt'      => 'W',
			'watts'     => 'W',
			'kw'        => 'kW',
			'mw'        => 'mW',
			'v'         => 'V',
			'vac'       => 'V',
			'vdc'       => 'V',
			'v ac'      => 'V',
			'v dc'      => 'V',
			'kv'        => 'kV',
			'mv'        => 'mV',
			'a'         => 'A',
			'ma'        => 'mA',
			'hz'        => 'Hz',
			'khz'       => 'kHz',
			'mhz'       => 'MHz',
			'c'         => 'C',
			'°c'        => 'C',
			'ºc'        => 'C',
			'℃'         => 'C',
			'f'         => 'F',
			'°f'        => 'F',
			'ºf'        => 'F',
			'℉'         => 'F',
			'db'        => 'dB',
			'db(a)'     => 'dB',
			'dba'       => 'dB',
			'mah'       => 'mAh',
			'ah'        => 'Ah',
			'wh'        => 'Wh',
			'gb'        => 'GB',
			'tb'        => 'TB',
			'l'         => 'l',
			'liter'     => 'l',
			'litre'     => 'l',
			'lm'        => 'lm',
			'lumen'     => 'lm',
			'months'    => 'months',
			'month'     => 'months',
			'monate'    => 'months',
			'mois'      => 'months',
			'years'     => 'years',
			'year'      => 'years',
			'yr'        => 'years',
			'yrs'       => 'years',
			'jahre'     => 'years',
			'jahr'      => 'years',
			'ans'       => 'years',
			'an'        => 'years',
			'n'         => 'N',
		);

		/**
		 * Returns the canonical unit id for a spelling, or '' when the unit is unknown.
		 *
		 * Case-folds, collapses whitespace and drops a trailing period ("lbs." -> lb).
		 *
		 * @param string $unit Unit as written.
		 * @return string
		 */
		public static function normalize( $unit ) {
			$unit = trim( mb_strtolower( (string) $unit, 'UTF-8' ) );
			$unit = preg_replace( '/\s+/u', ' ', $unit );
			if ( null === $unit ) {
				return '';
			}
			$unit = rtrim( $unit, '.' );
			return isset( self::ALIASES[ $unit ] ) ? self::ALIASES[ $unit ] : '';
		}

		/**
		 * Returns the unit family ("mass", "length" ...) or '' when unknown.
		 *
		 * @param string $unit Unit as written or canonical id.
		 * @return string
		 */
		public static function family( $unit ) {
			$id = self::normalize( $unit );
			return '' === $id ? '' : self::UNITS[ $id ][0];
		}

		/**
		 * Converts a value between two units of the same family.
		 *
		 * @param float  $value Value in the $from unit.
		 * @param string $from  Source unit.
		 * @param string $to    Target unit.
		 * @return float|null Null when a unit is unknown or the families differ.
		 */
		public static function convert( $value, $from, $to ) {
			$from_id = self::normalize( $from );
			$to_id   = self::normalize( $to );
			if ( '' === $from_id || '' === $to_id ) {
				return null;
			}
			list( $from_family, $from_factor ) = self::UNITS[ $from_id ];
			list( $to_family, $to_factor )     = self::UNITS[ $to_id ];
			if ( $from_family !== $to_family ) {
				return null;
			}
			$value = (float) $value;
			if ( $from_id === $to_id ) {
				return $value;
			}
			if ( 'temperature' === $from_family ) {
				return 'F' === $from_factor ? ( $value - 32 ) * 5 / 9 : $value * 9 / 5 + 32;
			}
			return $value * $from_factor / $to_factor;
		}

		/**
		 * Whether a unit is one of the allowed units.
		 *
		 * Known units compare by canonical id; unknown units compare by their
		 * case-folded, trimmed spelling.
		 *
		 * @param string   $unit    Unit as written.
		 * @param string[] $allowed Allowed units (any spelling).
		 * @return bool
		 */
		public static function in_list( $unit, array $allowed ) {
			$key = self::compare_key( $unit );
			if ( '' === $key ) {
				return false;
			}
			foreach ( $allowed as $candidate ) {
				if ( is_scalar( $candidate ) && self::compare_key( $candidate ) === $key ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Comparison key: canonical id, or the folded spelling of an unknown unit.
		 *
		 * @param string $unit Unit.
		 * @return string
		 */
		private static function compare_key( $unit ) {
			$id = self::normalize( $unit );
			if ( '' !== $id ) {
				return $id;
			}
			return trim( mb_strtolower( (string) $unit, 'UTF-8' ) );
		}
	}
}
