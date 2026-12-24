<?php
/**
 * Validated layered product layouts and read-only source resolution.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Full-layout data API. Native saves and revisions never change its state. */
class IC_EPC_Full_Layout {
	const MARKER       = '_ic_epc_full_layout';
	const VERSION      = '_ic_epc_full_layout_version';
	const ORIGINAL     = '_ic_epc_full_layout_original';
	const ARCHIVES     = '_ic_epc_full_layout_archives';
	const SCHEMA       = 1;
	const BLOCK        = 'ic-epc/description';
	const ENABLED      = '_ic_epc_full_layout_enabled';
	const OVERRIDE     = '_ic_epc_product_layout';
	const LAYOUT_BLOCK = 'ic-epc/layout';

	/**
	 * Single owner of the storage and API hooks.
	 *
	 * @var IC_EPC_Full_Layout
	 */
	private static $instance;
	/**
	 * Request-only structural data; never rendered HTML or authorization state.
	 *
	 * @var array<string,array|WP_Error>
	 */
	private $parsed_layouts = array();

	/**
	 * Return the single hook owner.
	 *
	 * @return IC_EPC_Full_Layout
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Register neutral storage and API hooks. */
	private function __construct() {
		add_action( 'init', array( $this, 'register_meta' ), 60 );
		add_action( 'registered_post_type', array( $this, 'register_type_meta' ) );
		add_filter( 'ic_ai_detected_meta_blocklist', array( $this, 'ai_meta_blocklist' ) );
	}

	/**
	 * Exclude internal layout state from AI custom-meta selection.
	 *
	 * @param array $blocklist Existing blocklisted meta-key prefixes.
	 * @return array Blocklisted prefixes including Full-layout state.
	 */
	public function ai_meta_blocklist( $blocklist ) {
		$blocklist[] = self::ENABLED;
		$blocklist[] = self::OVERRIDE;
		$blocklist[] = IC_EPC_Full_Layout_Data::COVERAGE;
		return $blocklist;
	}

	/**
	 * Whether exactly one saved enable row opts this product in.
	 *
	 * @param int $id Product ID.
	 * @return bool Whether enabled.
	 */
	public static function is_enabled( $id ) {
		if ( ! $id || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) ) {
			return false;
		}
		$pair = IC_EPC_Full_Layout_Save::instance()->stored_pair( $id, true );
		return ! is_wp_error( $pair ) && 1 === count( $pair[ self::ENABLED ] ) && in_array( $pair[ self::ENABLED ][0], array( true, 1, '1' ), true );
	}

	/** Register metadata for already registered catalogs. */
	public function register_meta() {
		foreach ( get_post_types() as $type ) {
			$this->register_type_meta( $type );
		}
	}

	/**
	 * Whether a registered type is a catalog.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	private function is_product_type( $type ) {
		return post_type_exists( $type ) && 'al_product' === get_quasi_post_type( $type );
	}

	/**
	 * Register protected state for one catalog.
	 *
	 * @param string $type Type.
	 */
	public function register_type_meta( $type ) {
		if ( $this->is_product_type( $type ) ) {
			$this->register_layered_meta( $type );
		}
	}

	/**
	 * Meta visibility follows the product's edit capability.
	 *
	 * @param bool   $allowed Previous decision.
	 * @param string $key Key.
	 * @param int    $id Product.
	 * @return bool
	 */
	public function authorize_meta( $allowed, $key, $id ) {
		return ! is_wp_error( $this->authorize( $id ) );
	}

	/**
	 * Validate the actor and target.
	 *
	 * @param int $id Product.
	 * @return true|WP_Error
	 */
	private function authorize( $id ) {
		$post = get_post( $id );
		if ( ! $post || ! $this->is_product_type( $post->post_type ) || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return $this->error( 'invalid_product', __( 'A catalog product is required.', 'ecommerce-product-catalog' ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $this->error( 'forbidden', __( 'You cannot edit this product.', 'ecommerce-product-catalog' ), 403 );
		}
		return true;
	}

	/**
	 * Validate stored schema-1 layout bytes without repairing them.
	 *
	 * @param string $layout Serialized layout.
	 * @return array|WP_Error Validated layout or error.
	 */
	public function validate_layout( $layout ) {
		if ( ! is_string( $layout ) || '' === trim( $layout ) ) {
			return $this->layout_error( 'empty' ); }
		// Core's tree parser recovers unclosed/mismatched delimiters. Stored layouts
		// must be complete, so check the same native tokens before accepting its tree.
		$parser           = new WP_Block_Parser();
		$parser->document = $layout;
		$parser->offset   = 0;
		$stack            = array();
		while ( true ) {
			list( $kind, $name, $attributes, $offset, $length ) = $parser->next_token();
			$end = 'no-more-tokens' === $kind ? strlen( $layout ) : $offset;
			if ( preg_match( '/<!--\s*\/?wp:/', substr( $layout, $parser->offset, $end - $parser->offset ) ) ) {
				return $this->layout_error( 'syntax' ); }
			if ( 'no-more-tokens' === $kind ) {
				break; }
			if ( 'block-closer' === $kind ) {
				if ( array_pop( $stack ) !== $name || ! preg_match( '/^<!--\s*\/wp:[a-z0-9_\/-]+\s+-->$/', substr( $layout, $offset, $length ) ) ) {
					return $this->layout_error( 'syntax' ); }
			} else {
				if ( ! is_array( $attributes ) ) {
					return $this->layout_error( 'syntax' ); }
				if ( 'block-opener' === $kind ) {
					$stack[] = $name; }
			}
			$parser->offset = $offset + $length;
		}
		if ( $stack ) {
			return $this->layout_error( 'syntax' ); }
		$parsed = parse_blocks( $layout );
		$roots  = array();
		foreach ( $parsed as $block ) {
			if ( empty( $block['blockName'] ) && '' === trim( $block['innerHTML'] ) ) {
				continue; }
			$roots[] = $block;
		}
		if ( 1 !== count( $roots ) || self::LAYOUT_BLOCK !== $roots[0]['blockName'] ) {
			return $this->layout_error( 'root' ); }
		$root = $roots[0];
		if ( array_intersect( array_keys( $root['attrs'] ), IC_EPC_Layout_Canonicalizer::preview_keys( self::LAYOUT_BLOCK ) ) ) {
			return $this->layout_error( 'preview_data' ); }
		if ( 1 !== ( $root['attrs']['schemaVersion'] ?? null ) ) {
			return $this->layout_error( 'schema' ); }
		if ( isset( $root['attrs']['icEpcPartHistory'] ) && ! $this->valid_layout_history( $root['attrs']['icEpcPartHistory'] ) ) {
			return $this->layout_error( 'history' ); }
		$count   = 0;
		$invalid = false;
		$walk    = function ( $blocks ) use ( &$walk, &$count, &$invalid ) {
			foreach ( $blocks as $block ) {
				if ( array_intersect( array_keys( $block['attrs'] ?? array() ), IC_EPC_Layout_Canonicalizer::preview_keys( $block['blockName'] ) ) ) {
					$invalid = true; }
				if ( self::LAYOUT_BLOCK === $block['blockName'] ) {
					$invalid = true; }
				if ( self::BLOCK === $block['blockName'] ) {
					++$count;
					if ( ! empty( $block['innerBlocks'] ) || '' !== ( $block['innerHTML'] ?? '' ) || true !== ( $block['attrs']['lock']['remove'] ?? false ) || ! empty( $block['attrs']['lock']['move'] ) || isset( $block['attrs']['icEpcPartHistory'] ) ) {
						$invalid = true; }
				}
				$walk( $block['innerBlocks'] ?? array() );
			}
		};
		$walk( $root['innerBlocks'] );
		if ( 1 !== $count || $invalid ) {
			return $this->layout_error( 'description' ); }
		$tabs = IC_EPC_Product_Tabs::validate( $roots );
		if ( is_wp_error( $tabs ) ) {
			return $tabs; }
		return array(
			'layout'      => $layout,
			'blocks'      => $roots,
			'fingerprint' => IC_EPC_Layout_Canonicalizer::canonicalize( $layout )['fingerprint'],
		);
	}
	/**
	 * Validate layout history data.
	 *
	 * @param array $history Stored history.
	 * @return bool Whether the history is valid.
	 */
	private function valid_layout_history( $history ) {
		if ( ! is_array( $history ) || 1 !== ( $history['version'] ?? null ) || array_diff( array_keys( $history ), array( 'version', 'seen', 'removed', 'dismissed' ) ) ) {
			return false; }
		foreach ( array( 'seen', 'removed', 'dismissed' ) as $key ) {
			if ( ! isset( $history[ $key ] ) || ! is_array( $history[ $key ] ) || array_values( $history[ $key ] ) !== $history[ $key ] ) {
				return false; }
			foreach ( $history[ $key ] as $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
						return false; }
			}
			if ( count( array_unique( $history[ $key ] ) ) !== count( $history[ $key ] ) ) {
				return false; }
		}
		return true;
	}
	/**
	 * Build an error without source or description bodies.
	 *
	 * @param string $code Error code.
	 * @param int    $status HTTP status.
	 * @return WP_Error Layout error.
	 */
	public function layout_error( $code, $status = 400 ) {
		return new WP_Error( 'ic_epc_layout_' . $code, __( 'The product layout is unavailable or invalid.', 'ecommerce-product-catalog' ), array( 'status' => $status ) ); }
	/**
	 * Layout post assigned to a product by an extension (0 = none).
	 *
	 * @param int    $product_id Product ID.
	 * @param string $post_type  Catalog post type.
	 * @return int Layout post ID.
	 */
	public static function assigned_layout_id( $product_id, $post_type = '' ) {
		$product_id = absint( $product_id );
		$post_type  = $post_type ? $post_type : (string) get_post_type( $product_id );
		$ids        = self::inherited_source_ids( $product_id, $post_type );
		return $ids['assigned'];
	}

	/**
	 * Inherited layout source IDs for a product: assigned (extension hook) and shared default.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $post_type  Catalog post type.
	 * @return array{assigned:int,default:mixed}
	 */
	private static function inherited_source_ids( $product_id, $post_type ) {
		/**
		 * Filters the layout post assigned to a product before the shared default applies.
		 *
		 * @param int    $layout_id  Layout post ID, 0 for none.
		 * @param int    $product_id Product ID.
		 * @param string $post_type  Catalog post type.
		 */
		$assigned = apply_filters( 'ic_epc_product_assigned_layout_id', 0, $product_id, $post_type );
		return array(
			'assigned' => is_numeric( $assigned ) ? max( 0, (int) $assigned ) : 0,
			'default'  => apply_filters( 'ic_epc_product_default_layout_id', get_option( IC_EPC_Product_Layouts::OPTION, 0 ), $post_type, $product_id ),
		);
	}

	/**
	 * Read saved layout precedence without any writes or inferred opt-in.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $args Saved context arguments.
	 * @return array|WP_Error Resolved layout or error.
	 */
	public function resolve_layout( $product_id, $args = array() ) {
		$id   = absint( $product_id );
		$post = get_post( $id );
		if ( ! ic_epc_full_layout_editor_available() ) {
			return $this->layout_error( 'disabled', 403 ); }
		if ( ! $post || ! $this->is_product_type( $post->post_type ) || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return $this->layout_error( 'product' ); }
		if ( array_diff( array_keys( $args ), array( 'context', 'nonce', 'revision_id', 'actor_id' ) ) || ! in_array( $args['context'] ?? 'saved', array( 'saved', 'preview' ), true ) ) {
			return $this->layout_error( 'context' ); }
		$context = $args['context'] ?? 'saved';
		$preview = null;
		if ( 'preview' === $context ) {
			$preview = IC_EPC_Full_Layout_Save::instance()->preview_pair( $id, $args );
			if ( is_wp_error( $preview ) ) {
				return $preview; }
		}
		$saved = $preview ? null : IC_EPC_Full_Layout_Save::instance()->stored_pair( $id, true );
		if ( is_wp_error( $saved ) ) {
			return $saved; }
		$warnings = array();
		$flag     = $preview ? ( $preview['enabled'] ? array( '1' ) : array() ) : $saved[ self::ENABLED ];
		$enabled  = 1 === count( $flag ) && in_array( $flag[0], array( true, 1, '1' ), true );
		if ( count( $flag ) > 1 || ( $flag && ! in_array( $flag[0], array( true, false, 1, 0, '1', '0', '' ), true ) ) ) {
			$warnings[] = 'flag_invalid'; }
		$factory   = IC_EPC_Product_Layouts::factory_layout( $id );
		$factory   = apply_filters( 'ic_epc_product_factory_layout', $factory, $id );
		$inherited = $this->validate_layout( $factory );
		if ( is_wp_error( $inherited ) ) {
			return $this->layout_error( 'factory' ); }
		$source    = 'factory';
		$source_id = 0;
		// Preserve source bytes as well as the completed tree in the CAS generation.
		$source_layout = $inherited['layout'];
		$sources       = self::inherited_source_ids( $id, $post->post_type );
		$default       = IC_EPC_Product_Layouts::read_source( $sources['default'] );
		$assigned      = $sources['assigned'] > 0 ? IC_EPC_Product_Layouts::read_source( $sources['assigned'] ) : null;
		if ( $assigned && 'available' === $assigned['status'] && ( 'available' !== $default['status'] || (int) $assigned['id'] !== (int) $default['id'] ) ) {
			$source_layout = $assigned['stored_validated']['layout'] . ':' . wp_json_encode( $assigned['origin'] ) . ':' . $assigned['factory_hash'];
			$inherited     = IC_EPC_Full_Layout_Registry::complete_defaults( $assigned['validated'], $id );
			if ( is_wp_error( $inherited ) ) {
				return $inherited; }
			$source    = 'assigned';
			$source_id = $assigned['id'];
			if ( 'available' !== $default['status'] && 'uncreated' !== $default['status'] ) {
				$warnings[] = 'default_' . $default['status']; }
		} elseif ( 'available' === $default['status'] ) {
			if ( $assigned && 'available' !== $assigned['status'] ) {
				$warnings[] = 'assigned_' . $assigned['status']; }
			$source_layout = $default['stored_validated']['layout'] . ':' . wp_json_encode( $default['origin'] ) . ':' . $default['factory_hash'];
			$inherited     = IC_EPC_Full_Layout_Registry::complete_defaults( $default['validated'], $id );
			if ( is_wp_error( $inherited ) ) {
				return $inherited; }
			$source    = 'default';
			$source_id = $default['id']; } else {
			if ( $assigned && 'available' !== $assigned['status'] ) {
				$warnings[] = 'assigned_' . $assigned['status']; }
			if ( 'uncreated' !== $default['status'] ) {
				$warnings[] = 'default_' . $default['status']; }
			}
			$chosen           = $inherited;
			$inherited_source = $source;
			$inherited_id     = $source_id;
			$overrides        = $preview ? ( null !== $preview['override'] ? array( $preview['override'] ) : array() ) : $saved[ self::OVERRIDE ];
			if ( 1 === count( $overrides ) ) {
				$own = $this->validate_layout( $overrides[0] );
				if ( ! is_wp_error( $own ) ) {
					$chosen    = $own;
					$source    = 'override';
					$source_id = $id; } else {
								$warnings[] = 'override_invalid'; }
			} elseif ( count( $overrides ) > 1 ) {
				$warnings[] = 'override_duplicate'; }
			$generation = hash( 'sha256', $inherited_source . ':' . $inherited_id . ':' . $source_layout . ':' . $inherited['layout'] );
			$result     = array(
				'schema_version'        => 1,
				'enabled'               => $enabled,
				'source'                => $source,
				'source_id'             => $source_id,
				'source_status'         => $default['status'],
				'inherited_source'      => $inherited_source,
				'inherited_source_id'   => $inherited_id,
				'source_generation'     => $generation,
				'layout'                => $chosen['layout'],
				'blocks'                => $chosen['blocks'],
				'inherited_layout'      => $inherited['layout'],
				'inherited_fingerprint' => $inherited['fingerprint'],
				'fingerprint'           => $chosen['fingerprint'],
				'warnings'              => $warnings,
			);
			if ( current_user_can( 'edit_post', $id ) ) {
				$raw = IC_EPC_Full_Layout_Save::instance()->raw_state( $id );
				if ( ! is_wp_error( $raw ) ) {
					$result['state_token'] = $raw['token']; }
			}
			if ( $preview ) {
				$result['preview_pair'] = $preview;
			}
			$filtered = apply_filters( 'ic_epc_product_layout_resolved', $result, $id, $context );
			if ( ! is_array( $filtered ) || is_wp_error( $this->validate_layout( $filtered['layout'] ?? null ) ) ) {
				$result['warnings'][] = 'resolved_filter_invalid';
				return $result; }
			// Filters may replace layout bytes; identity, opt-in and generation remain authoritative.
			$valid                 = $this->validate_layout( $filtered['layout'] );
			$result['layout']      = $valid['layout'];
			$result['blocks']      = $valid['blocks'];
			$result['fingerprint'] = $valid['fingerprint'];
			if ( 'override' !== $result['source'] ) {
				$result['inherited_layout']      = $valid['layout'];
				$result['inherited_fingerprint'] = $valid['fingerprint'];
				$result['source_generation']     = hash( 'sha256', $inherited_source . ':' . $inherited_id . ':' . $source_layout . ':' . $valid['layout'] ); }
			return $result;
	}
	/**
	 * Register native revision keys with no durable supports change.
	 *
	 * @param string $type Catalog post type.
	 */
	private function register_layered_meta( $type ) {
		if ( ! ic_epc_full_layout_editor_available() ) {
			return; }
		IC_EPC_Full_Layout_Revisions::register(
			$type,
			function () use ( $type ) {
				foreach ( array(
					self::ENABLED  => 'boolean',
					self::OVERRIDE => 'string',
				) as $key => $kind ) {
					register_post_meta(
						$type,
						$key,
						array(
							'type'              => $kind,
							'single'            => true,
							'show_in_rest'      => array(
								'schema' => array(
									'type'    => $kind,
									'context' => array( 'edit' ),
								),
							),
							'auth_callback'     => array( $this, 'authorize_meta' ),
							'revisions_enabled' => true,
						)
					);
				}
			}
		);
	}

	/**
	 * Parse and locate exactly one Description.
	 *
	 * @param string $content Layout bytes.
	 * @return array|WP_Error
	 */
	private function layout( $content ) {
		$key = hash( 'sha256', $content );
		if ( array_key_exists( $key, $this->parsed_layouts ) ) {
			return $this->parsed_layouts[ $key ];
		}
		$blocks = parse_blocks( $content );
		$paths  = array();
		$this->find_descriptions( $blocks, array(), $paths );
		if ( 1 !== count( $paths ) ) {
			// phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Memoize and return the same parsed-layout error without reparsing this content.
			return $this->parsed_layouts[ $key ] = $this->error( 'ambiguous', __( 'A full layout requires exactly one Description block.', 'ecommerce-product-catalog' ), 409 );
		}
		$node = $blocks;
		foreach ( $paths[0] as $index ) {
			$block = $node[ $index ];
			$node  = $block['innerBlocks'];
		}
		// Raw HTML/text lives in innerContent, not innerBlocks. Interleave native
		// child serialization so classic descriptions retain their exact raw nodes.
		$inner = '';
		$child = 0;
		foreach ( $block['innerContent'] as $piece ) {
			$inner .= is_string( $piece ) ? $piece : serialize_block( $block['innerBlocks'][ $child++ ] );
		}
		// phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- Memoize and return the same structural layout value.
		return $this->parsed_layouts[ $key ] = array(
			'blocks'      => $blocks,
			'path'        => $paths[0],
			'description' => $inner,
		);
	}

	/**
	 * Collect Description paths, including nested invalid containers.
	 *
	 * @param array $blocks Blocks.
	 * @param array $prefix Path.
	 * @param array $paths Collected paths.
	 */
	private function find_descriptions( $blocks, $prefix, &$paths ) {
		foreach ( $blocks as $index => $block ) {
			$path = array_merge( $prefix, array( $index ) );
			if ( self::BLOCK === $block['blockName'] ) {
				$paths[] = $path;
			}
			$this->find_descriptions( $block['innerBlocks'], $path, $paths );
		}
	}

	/**
	 * Read a validated active layout without capabilities, rollout gates or writes.
	 *
	 * @param int $product_id Product.
	 * @return array|WP_Error Parsed layout or invalid state.
	 */
	public function get_render_layout( $product_id ) {
		$layout = $this->resolve_layout( $product_id );
		if ( is_wp_error( $layout ) ) {
			return $layout;
		}
		return $layout['enabled'] ? $layout : $this->layout_error( 'disabled', 409 );
	}

	/**
	 * Validate editor-supplied layout using the established native parser.
	 *
	 * @param string $content Candidate layout content.
	 * @return array|WP_Error Validated layout or an error.
	 */
	public function validate_candidate_layout( $content ) {
		return $this->layout( $content );
	}

	/**
	 * Consistent, body-free errors.
	 *
	 * @param string $code Suffix.
	 * @param string $message Explanation.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private function error( $code, $message, $status ) {
		return new WP_Error( 'ic_epc_full_layout_' . $code, $message, array( 'status' => $status ) );
	}
}
