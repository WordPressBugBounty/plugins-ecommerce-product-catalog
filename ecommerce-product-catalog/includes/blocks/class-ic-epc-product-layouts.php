<?php
/**
 * Private shared layout sources and explicit creation.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Registers and manages private product layout sources. */
class IC_EPC_Product_Layouts {
	const POST_TYPE    = 'ic_epc_layout';
	const OPTION       = 'ic_epc_default_layout_id';
	const NONCE_ACTION = 'ic_epc_create_default_layout';
	const ORIGIN       = '_ic_epc_layout_origin';
	/**
	 * Current trusted write provenance, or null outside a scoped write.
	 *
	 * @var string|null
	 */
	private static $origin_scope = null;
	/** Register hooks. */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ), 55 );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'record_origin' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_empty_content', array( $this, 'native_preflight' ), 10, 2 ); }
	/** Register the private layout post type and validation filter. */
	public function register() {
		if ( ! ic_epc_full_layout_editor_available() ) {
			return; }
		if ( ! has_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this, 'validate_update' ) ) ) {
			add_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this, 'validate_update' ), 10, 2 ); }
		if ( post_type_exists( self::POST_TYPE ) ) {
			return; }
		$caps                 = array_fill_keys( array( 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'read', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts' ), 'manage_product_settings' );
		$caps['create_posts'] = 'do_not_allow';
		register_post_type(
			self::POST_TYPE,
			array(
				'label'                 => __( 'Product Layout', 'ecommerce-product-catalog' ),
				'labels'                => array(
					'singular_name' => __( 'Layout', 'ecommerce-product-catalog' ),
					'edit_item'     => __( 'Edit product layout', 'ecommerce-product-catalog' ),
				),
				'public'                => false,
				'publicly_queryable'    => false,
				'exclude_from_search'   => true,
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_rest'          => true,
				'show_in_nav_menus'     => false,
				'rewrite'               => false,
				'query_var'             => false,
				'has_archive'           => false,
				'can_export'            => true,
				'supports'              => array( 'title', 'editor', 'revisions' ),
				'capability_type'       => array( 'ic_epc_layout', 'ic_epc_layouts' ),
				'map_meta_cap'          => true,
				'capabilities'          => $caps,
				'rest_base'             => 'ic-epc-layouts',
				'rest_controller_class' => 'IC_EPC_Layout_REST_Controller',
			)
		);
	}
	/** Validate REST updates.
	 *
	 * @param WP_Post         $prepared Prepared post.
	 * @param WP_REST_Request $request Request.
	 * @return WP_Post|WP_Error Prepared post or validation error.
	 */
	public function validate_update( $prepared, $request ) {
		foreach ( array( 'meta', 'meta_input', 'tax_input', 'ic_epc_layout_save', 'selectedProduct', 'previewProductId', 'ic_context_id' ) as $key ) {
			if ( $request->has_param( $key ) && ! empty( $request[ $key ] ) ) {
				return new WP_Error( 'ic_epc_layout_preview_data', __( 'Preview product data cannot be saved in a product layout. Remove it or reset to EPC default.', 'ecommerce-product-catalog' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $prepared->post_content ) ) {
			$valid = self::validate_source( $prepared->post_content );
			if ( ! is_wp_error( $valid ) ) {
				$valid = self::validate_tabs_write( $prepared->post_content, (int) ( $request['id'] ?? 0 ) ); }
			if ( is_wp_error( $valid ) ) {
				return new WP_Error( $valid->get_error_code(), __( 'The layout was not saved. Keep one empty Product Description block, remove preview product data, or reset to EPC default.', 'ecommerce-product-catalog' ), array( 'status' => 400 ) ); }
		}
		return $prepared;
	}
	/**
	 * Validate every source write, including native revisions and opaque attributes.
	 *
	 * @param string $content Layout content.
	 * @return array|WP_Error Validated layout or error.
	 */
	public static function validate_source( $content ) {
		$valid = IC_EPC_Full_Layout::instance()->validate_layout( $content );
		if ( is_wp_error( $valid ) ) {
			return $valid; }
		$clean = $valid['blocks'];
		self::strip_preview( $clean );
		if ( $clean !== $valid['blocks'] ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'preview_data' );
		}
		return $valid;
	}
	/**
	 * Abort a malformed native source/revision write before any row is changed.
	 *
	 * @param bool  $empty Whether the post is empty.
	 * @param array $postarr Post data.
	 */
	public function native_preflight( $empty, $postarr ) {
		$type = $postarr['post_type'] ?? 'post';
		if ( 'revision' === $type ) {
			$type = get_post_type( (int) ( $postarr['post_parent'] ?? 0 ) ); }
		if ( self::POST_TYPE !== $type ) {
			return $empty; }
		if ( ! empty( $postarr['meta_input'] ) || ! empty( $postarr['tax_input'] ) ) {
			return true; }
		$content = wp_unslash( $postarr['post_content'] ?? '' );
		$id      = 'revision' === ( $postarr['post_type'] ?? '' ) ? (int) ( $postarr['post_parent'] ?? 0 ) : (int) ( $postarr['ID'] ?? 0 );
		return $empty || is_wp_error( self::validate_source( $content ) ) || is_wp_error( self::validate_tabs_write( $content, $id ) );
	}

	/**
	 * Enforce feature admission against this source's fresh stored tree.
	 *
	 * @param string $content Candidate content.
	 * @param int    $id Source ID.
	 * @return bool|WP_Error
	 */
	public static function validate_tabs_write( $content, $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare fresh source bytes before a native write, bypassing preview substitutions.
		$stored = $id ? $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID=%d AND post_type=%s", $id, self::POST_TYPE ) ) : '';
		$valid  = IC_EPC_Product_Tabs::validate_save( $content, $stored ? $stored : '', 'layout:' . $id );
		if ( ! is_wp_error( $valid ) || ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return $valid; }
		// Native history restores can only reuse a complete, same-parent stored tree.
		foreach ( wp_get_post_revisions( $id, array( 'check_enabled' => false ) ) as $revision ) {
			if ( $content === $revision->post_content && ! is_wp_error( self::validate_source( $content ) ) ) {
				return true; }
		}
		return $valid;
	}
	/**
	 * Build catalog-neutral B3 parity geometry with description data removed.
	 *
	 * @param int $product_id Product used to obtain default layout settings.
	 * @return string Serialized factory layout.
	 */
	public static function factory_layout( $product_id = 0 ) {
		return self::build_factory_layout( $product_id, false );
	}
	/**
	 * Build the factory for a product or a shared layout source.
	 *
	 * @param int  $product_id Product used to obtain default layout settings.
	 * @param bool $shared_factory Whether to project shared source defaults.
	 * @return string Serialized factory layout.
	 */
	private static function build_factory_layout( $product_id, $shared_factory ) {
		$multiple = get_multiple_settings();
		$page     = get_product_page_settings();
		$names    = get_single_names();
		$blocks   = array();
		if ( empty( $multiple['disable_name'] ) && ! IC_EPC_Full_Layout_Parts::has_theme_title( $product_id ) ) {
			$blocks[] = self::node( 'ic-epc/name' ); }
		$gallery     = ! empty( $page['enable_product_gallery'] ) ? array( self::node( 'ic-epc/image-gallery' ) ) : array();
		$details     = array( self::node( 'ic-epc/short-description' ) );
		$registry    = IC_EPC_Full_Layout_Registry::get( is_ic_product( $product_id ) ? $product_id : 0 );
		$price       = ! empty( $registry['epc/price-table']['available'] ) ? array( self::node( $registry['epc/price-table']['block_name'] ) ) : array();
		$after_price = array();
		$seen        = array();
		foreach ( $registry as $part ) {
			if ( $part['available'] && $part['default'] && ! $part['auto_default'] ) {
				if ( 'price-area' === $part['slot'] ) {
					$price[] = IC_EPC_Full_Layout_Registry::wrapper( $part ); } elseif ( 'after-price' === $part['slot'] ) {
					$after_price[] = IC_EPC_Full_Layout_Registry::wrapper( $part ); }
					$seen[] = $part['id'];
			}
		}
		$details[] = self::node( 'ic-epc/part-slot', $price, array( 'slot' => 'price-area' ) );
		$details[] = self::node( 'ic-epc/part-slot', $after_price, array( 'slot' => 'after-price' ) );
		foreach ( self::factory_detail_order() as $part ) {
			if ( ! IC_EPC_Full_Layout_Parts::hidden( $part ) ) {
					$details[] = self::node( 'ic-epc/' . $part ); }
		}
		$columns = array();
		if ( $gallery ) {
			$columns[] = self::node( 'core/column', $gallery, array( 'className' => 'ic-epc-gallery-column' ), array( '<div class="wp-block-column ic-epc-gallery-column">', '</div>' ) ); }
		$columns[] = self::node(
			'core/column',
			$details,
			array(
				'className' => 'ic-epc-details-column product-details',
				'anchor'    => 'product_details',
			),
			array( '<div id="product_details" class="wp-block-column ic-epc-details-column product-details">', '</div>' )
		);
		$blocks[]  = self::node(
			'core/columns',
			$columns,
			array(
				'className' => 'ic-epc-product-details',
				'anchor'    => 'product_details_container',
			),
			array( '<div id="product_details_container" class="wp-block-columns ic-epc-product-details">', '</div>' )
		);
		$blocks[]  = self::node(
			'ic-epc/tabs',
			array(
				self::node(
					'ic-epc/tab',
					array( self::node( IC_EPC_Full_Layout::BLOCK, array(), array( 'lock' => array( 'remove' => true ) ) ) ),
					array(
						'title' => $names['product_description'],
						'tabId' => 'epc/description',
					)
				),
				self::node(
					'ic-epc/tab',
					array( self::node( 'ic-epc/attributes' ) ),
					array(
						'title' => $names['product_features'],
						'tabId' => 'epc/attributes',
					)
				),
			)
		);
		$after     = array();
		if ( 'products' === $multiple['related'] ) {
			$after[] = self::node( 'ic-epc/related-products' );
		}
		if ( 'categories' === $multiple['related'] ) {
			$after[] = self::node( 'ic-epc/related-categories' );
		} elseif ( apply_filters( 'ic_epc_full_layout_related_categories_present', false, $product_id ) ) {
			$after[] = self::node( 'ic-epc/related-categories', array(), array( 'supplementOnly' => true ) );
		}
			$after[]  = self::node( 'ic-epc/return-to-products' );
			$blocks[] = self::node( 'core/group', $after, array( 'className' => 'after-product-description' ), array( '<div class="wp-block-group after-product-description">', '</div>' ) );
			$blocks   = self::relocate_factory( $blocks );
			$raw      = serialize_block(
				self::node(
					IC_EPC_Full_Layout::LAYOUT_BLOCK,
					$blocks,
					array(
						'schemaVersion'    => 1,
						'lock'             => array(
							'move'   => true,
							'remove' => true,
						),
						'icEpcPartHistory' => array(
							'version'   => 1,
							'seen'      => $seen,
							'removed'   => array(),
							'dismissed' => array(),
						),
					)
				)
			);
		$factory      = self::effective_layout( $raw, $product_id, $shared_factory );
		if ( 'clean-formatted' === $page['template'] && function_exists( 'ic_epc_clean_design_available' ) && ic_epc_clean_design_available() ) {
			$factory = self::order_clean_factory( $factory );
		}
		return $factory;
	}

	/**
	 * Place the generated measurement and identifier nodes at the completed factory anchors.
	 *
	 * @param string $layout Effective generated layout.
	 * @return string Serialized factory.
	 */
	private static function order_clean_factory( $layout ) {
		$blocks  = parse_blocks( $layout );
		$fields  = array();
		$anchors = array();
		$scan    = static function ( $nodes, $parent = '' ) use ( &$scan, &$fields, &$anchors ) {
			foreach ( $nodes as $index => $node ) {
				$path = $parent . '/' . $index;
				$name = $node['blockName'];
				switch ( $name ) {
					case 'ic-epc/size':
					case 'ic-epc/weight':
					case 'ic-epc/sku':
					case 'ic-epc/mpn':
						$fields[ $name ] = $node;
						break;
					case 'ic-epc/part-slot':
						$anchors[ $node['attrs']['slot'] ?? '' ] ??= $path;
						break;
				}
				$part = $node['attrs']['partId'] ?? $name;
				if ( in_array( $part, array( 'ic-price-field/ic-price-table', 'ic-epc/price-table', 'epc/price-table' ), true ) ) {
					$anchors['price'] ??= $path;
				} elseif ( in_array( $part, array( 'ic-epc/quote-action', 'epc/quote-action', 'ic-epc/external-button', 'epc/external-button' ), true ) ) {
					$anchors['action'] ??= $path;
				}
				$scan( $node['innerBlocks'], $path );
			}
		};
		$scan( $blocks );

		$measurements = array_intersect_key( $fields, array_flip( array( 'ic-epc/size', 'ic-epc/weight' ) ) );
		$identifiers  = array_intersect_key( $fields, array_flip( array( 'ic-epc/sku', 'ic-epc/mpn' ) ) );
		$tiles        = $anchors['price'] ?? $anchors['price-area'] ?? $anchors['after-price'] ?? null;
		$meta         = $anchors['action'] ?? $anchors['after-price'] ?? $tiles;
		if ( ! $fields || null === $tiles ) {
			return $layout;
		}
		$insert          = array( $tiles => array_values( $measurements ) );
		$insert[ $meta ] = array_merge( $insert[ $meta ] ?? array(), array_values( $identifiers ) );

		$reorder = static function ( $node, $path ) use ( &$reorder, $fields, $insert ) {
			$children = array();
			$content  = array();
			$index    = 0;
			foreach ( $node['innerContent'] as $piece ) {
				if ( null !== $piece ) {
					$content[] = $piece;
					continue;
				}
				$child      = $node['innerBlocks'][ $index ];
				$child_path = $path . '/' . ( $index++ );
				if ( isset( $fields[ $child['blockName'] ] ) ) {
					continue;
				}
				$children[] = $reorder( $child, $child_path );
				$content[]  = null;
				foreach ( $insert[ $child_path ] ?? array() as $field ) {
					$children[] = $field;
					$content[]  = null;
				}
			}
			$node['innerBlocks']  = $children;
			$node['innerContent'] = $content;
			return $node;
		};
		foreach ( $blocks as $index => &$block ) {
			$block = $reorder( $block, '/' . $index );
		}
		return serialize_blocks( $blocks );
	}
	/**
	 * Move freshly generated core nodes according to neutral classic positions.
	 *
	 * @param array $blocks Product block nodes.
	 * @return array Relocated product block nodes.
	 */
	private static function relocate_factory( $blocks ) {
		$rows      = IC_EPC_Full_Layout_Extension_Output::positions();
		$moves     = array();
		$positions = array();
		foreach ( $rows as$row ) {
			if ( ! isset( $positions[ $row['part_id'] ] ) ) {
				$positions[ $row['part_id'] ] = $row;
			}if ( ! empty( $row['relocated'] ) ) {
				$moves[ $row['part_id'] ]     = $row;
				$positions[ $row['part_id'] ] = $row;}
		}
		if ( ! $moves ) {
			return $blocks;}
		$taken    = array();
		$identity = static function ( $n ) {
			if ( 'ic-epc/part' === $n['blockName'] ) {
				return $n['attrs']['partId'] ?? '';
			}if ( 'ic-price-field/ic-price-table' === $n['blockName'] ) {
				return 'epc/price-table';
			}return str_replace( 'ic-epc/', 'epc/', $n['blockName'] ?? '' );
		};
		$extract  = static function ( $items ) use ( &$extract, &$taken, $moves, $identity ) {
			$out = array();
			foreach ( $items as$n ) {
				$id       = $identity( $n );
					$slot = $n['attrs']['slot'] ?? '';
				if ( isset( $moves[ $id ] ) ) {
					$taken[ $id ][] = $n;
					continue;
				}if ( isset( $moves['epc/price-table'] ) && 'ic-epc/part-slot' === $n['blockName'] && in_array( $slot, array( 'price-area', 'after-price' ), true ) ) {
					$taken['epc/price-table'][] = $n;
					continue;
				}$n['innerBlocks'] = $extract( $n['innerBlocks'] ?? array() );
				if ( in_array( $n['blockName'], array( 'ic-epc/tab', 'ic-epc/tabs' ), true ) && ! $n['innerBlocks'] ) {
					continue;
				}$out[] = $n;
			}return $out;
		};
		$blocks   = $extract( $blocks );
		$buckets  = array();
		foreach ( $moves as$id => $row ) {
			foreach ( $taken[ $id ] ?? array()as$n ) {
				$buckets[ $row['hook'] ][] = array(
					'node' => $n,
					'row'  => $row,
				);}
		}
		$rank = static function ( $a, $b ) {
			return array( $a['priority'], $a['sequence'] ) <=> array( $b['priority'], $b['sequence'] );
		};
		foreach ( $buckets as$hook => $entries ) {
			usort(
				$entries,
				static function ( $a, $b ) use ( $rank ) {
					return $rank( $a['row'], $b['row'] );
				}
			);
			$insert = static function ( $items ) use ( $entries, $positions, $identity, $rank ) {
				foreach ( $entries as$entry ) {
					$at = count( $items );
					foreach ( $items as$i => $n ) {
						$id = $identity( $n );
						$r  = $positions[ $id ] ?? null;
						if ( ! $r && 'ic-epc/part-slot' === $n['blockName'] ) {
							$r = $positions['epc/price-table'] ?? array(
								'priority' => 7,
								'sequence' => 0,
							);
						}if ( $r && $rank( $entry['row'], $r ) < 0 ) {
							$at = $i;
							break;
						}
					}array_splice( $items, $at, 0, array( $entry['node'] ) );
				}return $items;
			};
			if ( 'product_details' === $hook || 'single_product_end' === $hook ) {
				$visit = static function ( &$items ) use ( &$visit, $hook, $insert ) {
					foreach ( $items as&$n ) {
						$class = $n['attrs']['className'] ?? '';
						if ( ( 'product_details' === $hook && strpos( $class, 'ic-epc-details-column' ) !== false ) || ( 'single_product_end' === $hook && 'after-product-description' === $class ) ) {
							$n['innerBlocks'] = $insert( $n['innerBlocks'] );
							return true;
						}if ( $visit( $n['innerBlocks'] ) ) {
							return true;
						}
					}return false;
				};
				$visit( $blocks );
			} else {
				$at = count( $blocks );
				foreach ( $blocks as$i => $n ) {
					if ( 'ic-epc/tabs' === $n['blockName'] ) {
						$at = $i + ( ( $entries[0]['row']['priority'] ?? 0 ) > 10 ? 1 : 0 );
						break;
					}if ( 'after-product-description' === ( $n['attrs']['className'] ?? '' ) ) {
						$at = $i;
						break;
					}
				}array_splice( $blocks, $at, 0, array_column( $entries, 'node' ) );}
		}
		$rebuild = static function ( $items ) use ( &$rebuild ) {
			foreach ( $items as&$n ) {
				$children = $rebuild( $n['innerBlocks'] );
					$html = array_values(
						array_filter(
							$n['innerContent'],
							static function ( $piece ) {
								return null !== $piece;
							}
						)
					);
					$n    = self::node( $n['blockName'], $children, $n['attrs'], $html ? $html : null );
			}return $items;
		};
		return $rebuild( $blocks );
	}
	/**
	 * Read classic core detail order without invoking frontend callbacks.
	 *
	 * @return string[] Core part identities in classic callback order.
	 */
	private static function factory_detail_order() {
		global $wp_filter;
		$fallback  = array( 'sku', 'mpn', 'shipping', 'size', 'weight', 'comparison', 'external-button' );
		$functions = array(
			'show_sku'              => 'sku',
			'show_mpn'              => 'mpn',
			'ic_show_size'          => 'size',
			'ic_show_weight'        => 'weight',
			'show_shipping_options' => 'shipping',
		);
		$order     = array();
		$hook      = $wp_filter['product_details'] ?? null;
		if ( $hook instanceof WP_Hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$part     = is_string( $function ) ? ( $functions[ $function ] ?? '' ) : '';
					if ( is_array( $function ) && is_object( $function[0] ) ) {
						if ( $function[0] instanceof ic_attribute_comparison && 'button' === $function[1] ) {
							$part = 'comparison';
						} elseif ( $function[0] instanceof ic_catalog_button && 'show' === $function[1] ) {
							$part = 'external-button';
						}
					}
					if ( $part && ! in_array( $part, $order, true ) ) {
						$order[] = $part;
					}
				}
			}
		}
		return array_merge( $order, array_values( array_diff( $fallback, $order ) ) );
	}
	/** Resolve the current default projection without mutating its stored source.
	 *
	 * @param string $content Layout content.
	 * @param int    $product_id Product identifier.
	 * @param bool   $shared_factory Whether to complete the shared factory.
	 * @return string Effective layout content.
	 */
	public static function effective_layout( $content, $product_id = 0, $shared_factory = false ) {
		$valid = IC_EPC_Full_Layout::instance()->validate_layout( $content );
		if ( is_wp_error( $valid ) ) {
			return $content; }
		$valid = IC_EPC_Full_Layout_Registry::complete_defaults( $valid, $product_id, $shared_factory );
		return is_wp_error( $valid ) ? $content : $valid['layout'];
	}

	/**
	 * Run trusted factory/reset writes without accepting origin from the client.
	 *
	 * @param string   $mode Trusted provenance mode.
	 * @param callable $callback Write callback.
	 * @return mixed Callback result.
	 */
	public static function with_origin_scope( $mode, $callback ) {
		$prior              = self::$origin_scope;
		self::$origin_scope = $mode;
		try {
			return call_user_func( $callback );
		} finally {
			self::$origin_scope = $prior;}
	}
	/**
	 * Get the canonical layout fingerprint without preview product context.
	 *
	 * @param array $layout Product layout data.
	 * @return string SHA-256 canonical layout fingerprint.
	 */
	public static function canonical_hash( $layout ) {
		return hash( 'sha256', IC_EPC_Layout_Canonicalizer::canonicalize( $layout )['canonical'] ); }
	/**
	 * Get the canonical fingerprint for the current factory layout.
	 *
	 * @return string SHA-256 factory layout fingerprint.
	 */
	public static function factory_hash() {
		return self::source_factory()['factory_hash'];
	}

	/**
	 * Get the shared factory and fingerprint of the same serialized layout.
	 *
	 * @return array Shared factory content and canonical SHA-256 fingerprint.
	 */
	public static function source_factory() {
		$factory = self::build_factory_layout( 0, true );
		return array(
			'factory'      => $factory,
			'factory_hash' => self::canonical_hash( $factory ),
		);
	}
	/**
	 * Read private provenance conservatively without migrating legacy sources.
	 *
	 * @param int    $id Product or layout identifier.
	 * @param string $content Layout content.
	 * @return array|null Valid provenance record, or null when unavailable.
	 */
	public static function origin( $id, $content ) {
		$rows  = get_post_meta( $id, self::ORIGIN, false );
		$valid = self::validate_source( $content );
		if ( count( $rows ) !== 1 || is_wp_error( $valid ) || ! is_array( $rows[0] ) ) {
			return null;}
		$row = $rows[0];
		if ( array_keys( $row ) !== array( 'version', 'mode', 'stored_hash', 'factory_hash' ) || 1 !== $row['version'] || ! in_array( $row['mode'], array( 'generated', 'authored' ), true ) || ! is_string( $row['stored_hash'] ) || ! is_string( $row['factory_hash'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $row['factory_hash'] ) || ! hash_equals( self::canonical_hash( $valid['layout'] ), $row['stored_hash'] ) ) {
			return null;}
		return $row;
	}
	/**
	 * Record provenance after a successful native parent write.
	 *
	 * Equal-byte saves still establish authored provenance.
	 *
	 * @param int     $id Product or layout identifier.
	 * @param WP_Post $post Saved layout post.
	 * @return void
	 * @throws RuntimeException When persisted provenance cannot be read back.
	 */
	public static function record_origin( $id, $post ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return;}
		$valid = self::validate_source( $post->post_content );
		if ( is_wp_error( $valid ) ) {
			return;}
		$record = array(
			'version'      => 1,
			'mode'         => self::$origin_scope ?? 'authored',
			'stored_hash'  => self::canonical_hash( $valid['layout'] ),
			'factory_hash' => self::factory_hash(),
		);
		if ( count( get_post_meta( $id, self::ORIGIN, false ) ) > 1 ) {
			delete_post_meta( $id, self::ORIGIN );}
		update_post_meta( $id, self::ORIGIN, $record );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Immediate read-after-write verifies the private provenance row persisted exactly.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id) WHERE post_id=%d AND meta_key=%s", $id, self::ORIGIN ) );
		if ( $wpdb->last_error || count( $rows ) !== 1 || maybe_unserialize( $rows[0] ) !== $record ) {
			throw new RuntimeException( 'layout_origin' );}
	}
	/**
	 * Compare core placement for the legacy notice, never authorship inference.
	 *
	 * @param string $content Layout content.
	 * @return string[] Core part identities and their layout areas.
	 */
	private static function placement_signature( $content ) {
		$ids  = array();
		$walk = static function ( $nodes, $area = 'root' ) use ( &$walk, &$ids ) {
			foreach ( $nodes as$n ) {
				$name  = $n['blockName'];
				$class = $n['attrs']['className'] ?? '';
				$next  = $area;
				if ( strpos( $class, 'ic-epc-details-column' ) !== false ) {
					$next = 'details';
				} elseif ( 'ic-epc-gallery-column' === $class ) {
					$next = 'gallery';
				} elseif ( 'after-product-description' === $class ) {
					$next = 'page-end';
				} elseif ( 'ic-epc/tab' === $name ) {
					$next = 'tab:' . ( $n['attrs']['tabId'] ?? '' );}
				$identity = 'ic-epc/part' === $name ? ( $n['attrs']['partId'] ?? '' ) : ( 'ic-price-field/ic-price-table' === $name ? 'epc/price-table' : str_replace( 'ic-epc/', 'epc/', $name ?? '' ) );
				if ( in_array( $identity, array( 'epc/name', 'epc/image-gallery', 'epc/short-description', 'epc/description', 'epc/price-table', 'epc/sku', 'epc/mpn', 'epc/size', 'epc/weight', 'epc/shipping', 'epc/attributes', 'epc/related-categories', 'epc/related-products', 'epc/return-to-products' ), true ) ) {
					$ids[] = $identity . ':' . $area;
				}$walk( $n['innerBlocks'] ?? array(), $next );
			}};
		$walk( parse_blocks( $content ) );
		return $ids;
	}
	/**
	 * Read a saved source internally; REST authorization is enforced separately.
	 *
	 * @param int|string $id Source ID.
	 * @return array Source identity, status and validated layout.
	 */
	public static function read_source( $id ) {
		if ( ! $id ) {
			return array(
				'status' => 'uncreated',
				'id'     => 0,
			); }
		if ( ( ! is_int( $id ) && ( ! is_string( $id ) || ! ctype_digit( $id ) ) ) || (int) $id <= 0 ) {
			return array(
				'status' => 'invalid',
				'id'     => 0,
			); }
		$post = get_post( (int) $id );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return array(
				'status' => 'missing',
				'id'     => (int) $id,
			); }
		if ( self::POST_TYPE !== $post->post_type ) {
			return array(
				'status' => 'invalid',
				'id'     => (int) $id,
			); }
		$valid     = self::validate_source( $post->post_content );
		$raw_valid = $valid;
		$origin    = self::origin( $post->ID, $post->post_content );
		$factory   = self::source_factory();
		$generated = $origin && 'generated' === $origin['mode'];
		if ( $generated ) {
			$valid = self::validate_source( $factory['factory'] ); }
		if ( ! $generated && ! is_wp_error( $valid ) ) {
			$valid['authored_source'] = true;
		}
		$changed = ! $generated && ( $origin ? ! hash_equals( $origin['factory_hash'], $factory['factory_hash'] ) : self::placement_signature( $post->post_content ) !== self::placement_signature( $factory['factory'] ) );
		return is_wp_error( $valid ) ? array(
			'status' => 'invalid',
			'id'     => (int) $id,
		) : array(
			'status'           => 'available',
			'id'               => (int) $id,
			'validated'        => $valid,
			'stored_validated' => $raw_valid,
			'origin'           => $origin,
			'factory_hash'     => $factory['factory_hash'],
			'factory'          => $factory['factory'],
			'settings_changed' => $changed,
		);
	}
	/**
	 * Create or recreate a source explicitly with nonce authorization.
	 *
	 * @param array $args Nonce, candidate layout and recreation intent.
	 * @return array|WP_Error Source or error.
	 * @throws RuntimeException Internally caught when a transaction postcondition fails.
	 */
	public function create_default( $args = array() ) {
		global $wpdb;
		$api = IC_EPC_Full_Layout::instance();
		if ( ! ic_epc_full_layout_editor_available() ) {
			return $api->layout_error( 'disabled', 403 ); }
		if ( ! current_user_can( 'manage_product_settings' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EPC registers this custom capability for settings managers.
			return $api->layout_error( 'forbidden', 403 ); }
		if ( ! wp_verify_nonce( $args['nonce'] ?? '', self::NONCE_ACTION ) ) {
			return $api->layout_error( 'nonce', 403 ); }
		$candidate = $args['layout'] ?? self::source_factory()['factory'];
		if ( is_wp_error( self::validate_source( $candidate ) ) ) {
			return $api->layout_error( 'candidate' ); }
		$tabs_valid = IC_EPC_Product_Tabs::validate_save( $candidate, '', 'layout:0' );
		if ( is_wp_error( $tabs_valid ) ) {
			return $tabs_valid; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction preflight checks required storage engines.
		$tables = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s)', $wpdb->posts, $wpdb->postmeta, $wpdb->options ), ARRAY_A );
		if ( 3 !== count( $tables ) || $wpdb->last_error ) {
			return $api->layout_error( 'storage', 500 ); }
		foreach ( $tables as $table ) {
			if ( 'INNODB' !== strtoupper( $table['ENGINE'] ) ) {
					return $api->layout_error( 'storage', 500 ); }
		}
		$boundary = $this->begin();
		if ( is_wp_error( $boundary ) ) {
			return $boundary; }
		$created   = 0;
		$cache_ids = array();
		$success   = false;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic option reservation inside transaction.
			if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)", self::OPTION, '0', 'off' ) ) ) {
				throw new RuntimeException( 'option' ); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock option pointer for the creation transaction.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_id,option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", self::OPTION ), ARRAY_A );
			if ( ! $row || $wpdb->last_error ) {
				throw new RuntimeException( 'lock' ); }
			$current = self::read_source( $row['option_value'] );
			if ( 'available' === $current['status'] ) {
				if ( ! $this->finish( $boundary, true ) ) {
					throw new RuntimeException( 'commit' ); }
				$success = true;
				return $current;
			}
			if ( 'uncreated' !== $current['status'] && empty( $args['recreate'] ) ) {
				$this->finish( $boundary, false );
				$success = true;
				return $api->layout_error( 'recreate_required', 409 ); }
			$this->register();
			$created = self::with_origin_scope(
				self::$origin_scope ?? ( isset( $args['layout'] ) ? 'authored' : 'generated' ),
				static function () use ( $candidate ) {
					return wp_insert_post(
						wp_slash(
							array(
								'post_type'    => self::POST_TYPE,
								'post_status'  => 'private',
								'post_title'   => __( 'Default product layout', 'ecommerce-product-catalog' ),
								'post_content' => $candidate,
							)
						),
						true
					);
				}
			);
			if ( is_wp_error( $created ) || ! $created ) {
				$created = 0;
				throw new RuntimeException( 'source' ); }
			$cache_ids[] = $created;
			wp_save_post_revision( $created );
			foreach ( wp_get_post_revisions( $created ) as $revision ) {
				$cache_ids[] = $revision->ID; }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Update pointer atomically within transaction.
			if ( false === $wpdb->update(
				$wpdb->options,
				array(
					'option_value' => (string) $created,
					'autoload'     => 'off',
				),
				array( 'option_id' => $row['option_id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			) ) {
				throw new RuntimeException( 'pointer' ); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify committed transaction postconditions.
			$stored = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID=%d", $created ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify committed transaction pointer.
			$pointer = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_id=%d", $row['option_id'] ) );
			if ( (string) $created !== $pointer || $stored !== $candidate || is_wp_error( $api->validate_layout( $stored ) ) || $wpdb->last_error ) {
				throw new RuntimeException( 'postcondition' ); }
			if ( ! $this->finish( $boundary, true ) ) {
				throw new RuntimeException( 'commit' ); }
			$success = true;
			return self::read_source( $created );
		} catch ( Throwable $error ) {
			return $api->layout_error( 'storage', 500 );
		} finally {
			if ( ! $success ) {
				$this->finish( $boundary, false ); }
			foreach ( $cache_ids as $cache_id ) {
				clean_post_cache( $cache_id ); }
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}
	/**
	 * Begin an ambient savepoint or transaction.
	 *
	 * @return array|WP_Error Transaction boundary or error.
	 */
	private function begin() {
		global $wpdb;
		$name  = 'ic_epc_source_' . str_replace( '-', '', wp_generate_uuid4() );
		$prior = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
		$probe = $wpdb->query( 'SAVEPOINT ' . $name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
		$ambient = false !== $probe && false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $name );
		$wpdb->suppress_errors( $prior );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
		if ( false === $wpdb->query( $ambient ? 'SAVEPOINT ' . $name : 'START TRANSACTION' ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'storage', 500 ); }
		return array(
			'ambient' => $ambient,
			'name'    => $name,
		);
	}
	/**
	 * Finish the active savepoint or transaction.
	 *
	 * @param array $boundary Internally generated transaction boundary.
	 * @param bool  $commit Whether to commit the work.
	 * @return bool Whether the operation succeeded.
	 */
	private function finish( $boundary, $commit ) {
		global $wpdb;
		if ( $boundary['ambient'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
			if ( ! $commit && false === $wpdb->query( 'ROLLBACK TO SAVEPOINT ' . $boundary['name'] ) ) {
				return false; }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
			return false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $boundary['name'] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Uncached transaction control; the private boundary uses only a UUID-derived identifier and fixed SQL keywords.
		return false !== $wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' );
	}

	/**
	 * Build a native parsed block node.
	 *
	 * @param string     $name Block name.
	 * @param array      $children Child blocks.
	 * @param array      $attrs Block attributes.
	 * @param array|null $html Opening and closing HTML.
	 * @return array Parsed block node.
	 */
	public static function node( $name, $children = array(), $attrs = array(), $html = null ) {
		$content = array();
		if ( null !== $html ) {
			$content[] = $html[0]; }
		foreach ( $children as $child ) {
			$content[] = null; }
		if ( null !== $html ) {
			$content[] = $html[1]; }
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $children,
			'innerHTML'    => null === $html ? '' : implode( '', $html ),
			'innerContent' => $content,
		);
	}

	/**
	 * Remove product preview values from layout structure.
	 *
	 * @param array $blocks Layout blocks, modified in place.
	 * @return void
	 */
	public static function strip_preview( &$blocks ) {
		foreach ( $blocks as &$block ) {
			$name = $block['blockName'] ?? '';
			$keys = IC_EPC_Layout_Canonicalizer::preview_keys( $name );
			if ( 'ic-epc/part' === $name ) {
				$keys = array_merge( $keys, IC_EPC_Layout_Canonicalizer::preview_keys( $block['attrs']['blockName'] ?? '' ) );
			}
			self::strip_preview_attributes( $block['attrs'], $keys );
			self::strip_preview( $block['innerBlocks'] );
		}
	}
	/**
	 * Scrub reserved context recursively without changing unknown business configuration.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $keys Reserved keys.
	 */
	private static function strip_preview_attributes( &$attributes, $keys ) {
		if ( ! is_array( $attributes ) ) {
			return; }
		$keys = array_unique( array_merge( $keys, array( 'icEpcPreviewProductId', 'icEpcContext', 'previewProductId', 'selectedProduct', 'ic_context_id', 'ic_context_post_type', 'previewProduct', 'productSearch' ) ) );
		foreach ( $attributes as $key => &$value ) {
			if ( in_array( $key, $keys, true ) ) {
				unset( $attributes[ $key ] ); } elseif ( is_array( $value ) ) {
				self::strip_preview_attributes( $value, $keys ); }
		}
	}
}
