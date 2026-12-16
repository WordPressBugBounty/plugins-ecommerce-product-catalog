<?php
/**
 * Versioned semantic layout representation.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Canonicalizes editor layouts for semantic comparisons. */
class IC_EPC_Layout_Canonicalizer {
	const VERSION = 1;
	/** Shared explicit defaults; do not infer defaults from runtime extension registrations. */
	public static function defaults() {
		return array(
			'ic-epc/layout' => array(
				'schemaVersion' => 1,
				'lock'          => array(
					'move'   => true,
					'remove' => true,
				),
			),
			'ic-epc/tabs'   => array( 'showAs' => 'follow' ),
			'ic-epc/tab'    => array( 'title' => '' ),
			'core/columns'  => array( 'isStackedOnMobile' => true ),
		); }
	/** Finite editor-only data attributes; opaque extension attributes are retained. */
	/** Return editor-only attribute keys.
	 *
	 * @param string|null $name Block name.
	 * @return array Attribute keys.
	 */
	public static function preview_keys( $name ) {
		$keys  = is_string( $name ) && 0 === strpos( $name, 'ic-epc/' ) ? array( 'icEpcPreviewProductId', 'icEpcContext', 'previewProductId', 'selectedProduct', 'ic_context_id', 'ic_context_post_type', 'previewProduct' ) : array();
		$parts = array( 'ic-epc/name', 'ic-epc/image-gallery', 'ic-epc/short-description', 'ic-price-field/ic-price-table', 'ic-epc/variations', 'ic-epc/sku', 'ic-epc/mpn', 'ic-epc/size', 'ic-epc/weight', 'ic-epc/shipping', 'ic-epc/external-button', 'ic-epc/attributes', 'ic-epc/comparison', 'ic-epc/quote-action', 'ic-epc/related-categories', 'ic-epc/return-to-products' );
		if ( in_array( $name, $parts, true ) ) {
			$keys = array_merge( $keys, array( 'selectedProduct', 'ic_context_id', 'ic_context_post_type', 'previewProduct', 'previewProductId', 'productSearch', 'metaField', 'image', 'imageId', 'imageUrl', 'title', 'price', 'shortDescription' ) ); }
		return array_unique( $keys );
	}
	/**
	 * Canonicalize a serialized or parsed layout.
	 *
	 * @param string|array $layout Serialized layout or parsed blocks.
	 * @return array Canonical JSON and fingerprint.
	 */
	public static function canonicalize( $layout ) {
		$blocks = is_string( $layout ) ? parse_blocks( $layout ) : $layout;
		if ( is_string( $layout ) ) {
			// Native PHP parsing collapses empty JSON objects into arrays. Recover raw
			// attribute objects so opaque extension configuration retains its type.
			preg_match_all( '/<!--\s+wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)\s*(\{.*?\})?\s*\/?-->/s', $layout, $comments, PREG_SET_ORDER );
			$position = 0;
			$recover  = static function ( &$nodes ) use ( &$recover, &$position, $comments ) {
				foreach ( $nodes as &$node ) {
					if ( ! empty( $node['blockName'] ) ) {
						$raw   = $comments[ $position++ ][2] ?? '{}';
						$attrs = json_decode( $raw );
						if ( is_object( $attrs ) ) {
										$node['attrs'] = get_object_vars( $attrs ); }
					}
					$recover( $node['innerBlocks'] );
				}
			};
			$recover( $blocks );
		}
		$tree = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) && '' === trim( $block['innerHTML'] ?? '' ) ) {
				continue; }
			$tree[] = self::node( $block );
		}
		$json = wp_json_encode(
			self::sort_object(
				(object) array(
					'version' => self::VERSION,
					'blocks'  => $tree,
				)
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
		);
		return array(
			'canonical'   => $json,
			'fingerprint' => 'v1:' . hash( 'fnv1a32', $json ),
		);
	}
	/** Convert one parsed block to its semantic representation.
	 *
	 * @param array $block Parsed block.
	 * @return array Semantic block.
	 */
	private static function node( $block ) {
		$name     = $block['blockName'] ?? null;
		$defaults = self::defaults();
		$attrs    = array_merge( $defaults[ $name ] ?? array(), $block['attrs'] ?? array() );
		foreach ( array( 'clientId', 'isValid', 'validationIssues', '__internalWidgetId' ) as $key ) {
			unset( $attrs[ $key ] ); }
		foreach ( self::preview_keys( $name ) as $key ) {
			unset( $attrs[ $key ] ); }
		if ( isset( $attrs['icEpcPartHistory'] ) && ( is_array( $attrs['icEpcPartHistory'] ) || is_object( $attrs['icEpcPartHistory'] ) ) ) {
			$history = (array) $attrs['icEpcPartHistory'];
			if ( ! empty( $history['removed'] ) ) {
				$removed = array_values( array_unique( $history['removed'] ) );
				sort( $removed, SORT_STRING );
				$attrs['icEpcPartHistory'] = array(
					'version' => $history['version'] ?? 1,
					'removed' => $removed,
				); } else {
					unset( $attrs['icEpcPartHistory'] ); }
		}
		$children = array();
		if ( IC_EPC_Full_Layout::BLOCK !== $name ) {
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
					$children[] = self::node( $child ); }
		}
		// The wrapperless root's native serializer inserts formatting around children.
		// Only ignore that formatting when no authored HTML/text exists in the root.
		if ( in_array( $name, array( IC_EPC_Full_Layout::LAYOUT_BLOCK, 'ic-epc/tabs', 'ic-epc/tab' ), true ) && '' === trim( $block['innerHTML'] ?? '' ) ) {
			$block['innerHTML']    = '';
			$block['innerContent'] = array_values(
				array_filter(
					$block['innerContent'] ?? array(),
					static function ( $piece ) {
						return null === $piece || '' !== trim( $piece );
					}
				)
			);
		}
		return array(
			'name'       => $name,
			'attributes' => self::sort_object( (object) $attrs ),
			'children'   => $children,
			'html'       => IC_EPC_Full_Layout::BLOCK === $name ? '' : ( $block['innerHTML'] ?? '' ),
			'content'    => IC_EPC_Full_Layout::BLOCK === $name ? array() : ( $block['innerContent'] ?? array() ),
		);
	}
	/** Recursively sort object keys. */
	/** Recursively sort object keys.
	 *
	 * @param mixed $value Value.
	 * @return mixed Sorted value.
	 */
	private static function sort_object( $value ) {
		if ( is_object( $value ) ) {
			$vars = get_object_vars( $value );
			ksort( $vars, SORT_STRING );
			foreach ( $vars as &$item ) {
					$item = self::sort_object( $item );
			} return (object) $vars; }
		if ( is_array( $value ) ) {
			if ( $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				return self::sort_object( (object) $value ); }
			return array_map( array( __CLASS__, 'sort_object' ), $value );
		}
		return $value;
	}
	/**
	 * Compare layouts without persisting or deleting bytes.
	 *
	 * @param string|array      $candidate Candidate layout.
	 * @param string|array      $inherited Inherited layout.
	 * @param string|array|null $override Saved override, if present.
	 * @return array Equality results and fingerprint.
	 */
	public static function compare( $candidate, $inherited, $override = null ) {
		$value = self::canonicalize( $candidate );
		return array(
			'inherited_equal' => self::canonicalize( $inherited )['canonical'] === $value['canonical'],
			'override_equal'  => null !== $override && self::canonicalize( $override )['canonical'] === $value['canonical'],
			'fingerprint'     => $value['fingerprint'],
		);
	}
}
