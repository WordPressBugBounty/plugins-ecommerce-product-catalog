<?php
/**
 * Neutral product page part registry.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Request-local descriptors; registering a part never changes stored layouts. */
class IC_EPC_Full_Layout_Registry {
	/**
	 * Request-local part descriptors keyed by stable part ID.
	 *
	 * @var array
	 */
	private static $parts = array();
	/**
	 * Attach request-local registration to initialization.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ), 60 );
	}
	/**
	 * Get the supported placement slots.
	 *
	 * @return array
	 */
	public static function slots() {
		return array(
			'price-area'   => __( 'in the price area', 'ecommerce-product-catalog' ),
			'product-tabs' => __( 'in a new product tab', 'ecommerce-product-catalog' ),
			'after-price'  => __( 'after the price', 'ecommerce-product-catalog' ),
		);
	}
	/**
	 * Register a validated descriptor in this request.
	 *
	 * @param string $id Stable namespaced part ID.
	 * @param array  $descriptor Trusted part configuration.
	 * @return bool
	 */
	public static function add( $id, $descriptor ) {
		if ( ! is_string( $id ) || ! preg_match( '~^[a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*$~D', $id ) || isset( self::$parts[ $id ] ) || ! is_array( $descriptor ) ) {
			return false; }
		$descriptor = apply_filters( 'ic_epc_product_page_part_descriptor', $descriptor, $id );
		if ( ! is_array( $descriptor ) ) {
			return false; }
		$minimal     = ! isset( $descriptor['block_name'] ) && ! empty( $descriptor['classic_callbacks'] );
		$infer       = ( empty( $descriptor['default_anchor'] ) || 'classic' === $descriptor['default_anchor'] ) && empty( $descriptor['slot'] );
		$infer_order = ! array_key_exists( 'order', $descriptor );
		$descriptor  = wp_parse_args(
			$descriptor,
			array(
				'required_feature'          => '',
				'tab_title'                 => '',
				'native_tab'                => null,
				'block_name'                => $minimal ? 'ic-epc/part' : '',
				'label'                     => '',
				'extension_name'            => '',
				'slot'                      => '',
				'order'                     => 100,
				'available_callback'        => null,
				'hidden_callback'           => null,
				'settings_url'              => '',
				'classic_position_callback' => null,
				'render_callback'           => null,
				'replaces'                  => array(),
				'offer'                     => $minimal,
				'default'                   => false,
				'auto_default'              => $minimal,
				'default_anchor'            => '',
				'editor_box'                => null,
				'preview_schema'            => null,
				'preview_callback'          => null,
				'classic_callbacks'         => array(),
				'classic_hook'              => '',
			)
		);
		if ( ! is_string( $descriptor['block_name'] ) || ! preg_match( '~^[a-z0-9-]+/[a-z0-9-]+$~D', $descriptor['block_name'] ) || ! is_string( $descriptor['label'] ) || '' === $descriptor['label'] || ! is_string( $descriptor['extension_name'] ) || ! is_string( $descriptor['slot'] ) || ( '' !== $descriptor['slot'] && ! isset( self::slots()[ $descriptor['slot'] ] ) ) || ! is_numeric( $descriptor['order'] ) || ! is_array( $descriptor['replaces'] ) ) {
			return false; }
		if ( ! is_string( $descriptor['required_feature'] ) || sanitize_key( $descriptor['required_feature'] ) !== $descriptor['required_feature'] || ! is_string( $descriptor['tab_title'] ) ) {
			return false; }
		if ( ! is_bool( $descriptor['auto_default'] ) || ! in_array( $descriptor['default_anchor'], array( '', 'before-price', 'after-price', 'after-data', 'classic' ), true ) ) {
			return false; }
		if ( ! is_array( $descriptor['classic_callbacks'] ) || ! is_string( $descriptor['classic_hook'] ) || ( '' !== $descriptor['classic_hook'] && ! isset( IC_EPC_Full_Layout_Extension_Output::areas()[ $descriptor['classic_hook'] ] ) ) ) {
			return false; }
		foreach ( $descriptor['classic_callbacks'] as $callback ) {
			if ( ! is_string( $callback ) && ! ( is_array( $callback ) && 2 === count( $callback ) && isset( $callback[0], $callback[1] ) && ( is_string( $callback[0] ) || is_object( $callback[0] ) ) && is_string( $callback[1] ) ) && ! ( is_object( $callback ) && is_callable( $callback ) ) ) {
				return false; }
		}
		$native = $descriptor['native_tab'];
		if ( null !== $native && (
			'ic-epc/part' !== $descriptor['block_name'] || ! $descriptor['classic_callbacks'] || $descriptor['required_feature'] || $descriptor['slot'] ||
			! is_array( $native ) || array_diff( array_keys( $native ), array( 'title', 'alias' ) ) ||
			! is_string( $native['title'] ?? null ) || '' === trim( $native['title'] ) ||
			( array_key_exists( 'alias', $native ) && ( ! is_string( $native['alias'] ) || ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $native['alias'] ) ) )
		) ) {
			return false;
		}
		$box = $descriptor['editor_box'];
		if ( null !== $box && ( ! is_array( $box ) || array_diff( array_keys( $box ), array( 'id', 'section', 'field', 'what' ) ) || count( $box ) !== 4 || count( array_filter( $box, 'is_string' ) ) !== 4 || ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $box['id'] ) || '' === $box['field'] || '' === $box['what'] ) ) {
			return false; }

		if ( ( null === $descriptor['preview_schema'] ) !== ( null === $descriptor['preview_callback'] ) || ( null !== $descriptor['preview_schema'] && ( ! IC_EPC_Full_Layout_Data::valid_schema( $descriptor['preview_schema'] ) || ! is_callable( $descriptor['preview_callback'] ) ) ) ) {
			return false;
		}
		if ( ! is_string( $descriptor['settings_url'] ) || ( '' !== $descriptor['settings_url'] && ( ! wp_parse_url( $descriptor['settings_url'], PHP_URL_HOST ) || ! in_array( wp_parse_url( $descriptor['settings_url'], PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) ) ) {
			return false;
		}
		foreach ( array( 'available_callback', 'render_callback', 'hidden_callback', 'classic_position_callback' ) as $callback ) {
			if ( null !== $descriptor[ $callback ] && ! is_callable( $descriptor[ $callback ] ) ) {
				return false; }
		}
		foreach ( $descriptor['replaces'] as $replacement ) {
			if ( ! is_string( $replacement ) || ! isset( self::$parts[ $replacement ] ) ) {
				return false; }
		}
		$descriptor['infer_classic'] = $infer;
		$descriptor['infer_order']   = $infer_order;
		$descriptor['id']            = $id;
		$descriptor['order']         = (int) $descriptor['order'];
		$descriptor['placement']     = self::slots()[ $descriptor['slot'] ] ?? '';
		$descriptor['offer']         = (bool) $descriptor['offer'];
		$descriptor['default']       = (bool) $descriptor['default'];
		self::$parts[ $id ]          = $descriptor;
		return true;
	}
	/**
	 * Unregister a part in this request.
	 *
	 * @param string $id Stable part ID.
	 * @return bool
	 */
	public static function remove( $id ) {
		if ( ! isset( self::$parts[ $id ] ) ) {
			return false; }
		unset( self::$parts[ $id ] );
		return true;
	}
	/**
	 * Check a descriptor against the current runtime.
	 *
	 * @param array $part Registered descriptor.
	 * @param int   $product_id Optional catalog product ID.
	 * @return bool
	 */
	public static function available( $part, $product_id = 0 ) {
		if ( ( ! empty( $part['required_feature'] ) && ! IC_Settings_Lock::is_unlocked( $part['required_feature'] ) ) || ( $product_id && ! is_ic_product( $product_id ) ) || ! WP_Block_Type_Registry::get_instance()->is_registered( $part['block_name'] ) ) {
			return false;
		}
		if ( self::settings_hidden( $part, $product_id ) ) {
			return true;
		}
		if ( null !== $part['available_callback'] ) {
			return (bool) call_user_func( $part['available_callback'], $product_id );
		}
		return ! $part['classic_callbacks'] || (bool) self::classic_position( $part, $product_id );
	}

	/**
	 * Whether the loaded provider has disabled output in its settings.
	 *
	 * @param array $part Registered part descriptor.
	 * @param int   $product_id Product ID, if any.
	 * @return bool
	 */
	private static function settings_hidden( $part, $product_id ) {
		return $part['hidden_callback'] && call_user_func( $part['hidden_callback'], $product_id );
	}

	/**
	 * Locate the first live callback or the provider's projection for an editor request.
	 *
	 * @param array $part Registered part descriptor.
	 * @param int   $product_id Product ID, if any.
	 * @return array|null Hook position or null when unavailable.
	 */
	private static function classic_position( $part, $product_id ) {
		$first = IC_EPC_Full_Layout_Extension_Output::occurrences( $part['classic_callbacks'] )[0] ?? null;
		if ( $first || ! $part['classic_position_callback'] ) {
			return $first;
		}
		$first = call_user_func( $part['classic_position_callback'], $product_id );
		if ( ! is_array( $first ) || ! isset( $first['hook'], $first['priority'] ) || ! is_string( $first['hook'] ) || ! isset( IC_EPC_Full_Layout_Extension_Output::areas()[ $first['hook'] ] ) || ! is_int( $first['priority'] ) ) {
			return null;
		}
		return array(
			'hook'     => $first['hook'],
			'priority' => $first['priority'],
		);
	}
	/**
	 * Get ordered descriptors with runtime availability.
	 *
	 * @param int $product_id Optional catalog product ID.
	 * @return array
	 */
	public static function get( $product_id = 0 ) {
		$parts = self::$parts;
		foreach ( $parts as &$part ) {
			$part['available'] = self::available( $part, $product_id );
			$part['hidden']    = self::settings_hidden( $part, $product_id );
			$first             = $part['infer_classic'] ? self::classic_position( $part, $product_id ) : null;
			if ( $first ) {
				$part['default_anchor'] = 'classic';
				$part['classic_hook']   = $first['hook'];
				if ( $part['infer_order'] ) {
					$part['order'] = $first['priority'];
				}
			}
			$fallback = 0 === strpos( $part['id'], 'epc/extension-' );
			if ( $part['classic_hook'] ) {
				$part['classic_position'] = IC_EPC_Full_Layout_Extension_Output::position( $part['classic_hook'], $fallback ? null : $part['id'], isset( $first['function'] ) ? null : ( $first['priority'] ?? null ) );
			}
			if ( $part['hidden'] || ( $fallback && null === ( $part['classic_position']['priority'] ?? null ) ) ) {
				$part['offer']        = false;
				$part['default']      = false;
				$part['auto_default'] = false;
			}
		}
		unset( $part );
		uasort(
			$parts,
			static function ( $a, $b ) {
				return $a['order'] <=> $b['order'];
			}
		);
		return $parts;
	}
	/**
	 * Native tab identities from registered descriptors, independent of availability.
	 *
	 * @return array Native tab descriptors indexed by tab ID.
	 */
	public static function native_tabs() {
		$tabs = array();
		foreach ( self::$parts as $id => $part ) {
			if ( null !== $part['native_tab'] ) {
				$tabs[ 'native-' . $id ] = array(
					'part_id' => $id,
					'alias'   => $part['native_tab']['alias'] ?? '',
				);
			}
		}
		return $tabs;
	}

	/**
	 * Get descriptors without server callbacks for the editor.
	 *
	 * @param int $product_id Optional catalog product ID.
	 * @return array
	 */
	public static function client( $product_id = 0 ) {
		$parts      = self::get( $product_id );
		$native_ids = array_column( self::native_tabs(), 'part_id' );
		foreach ( $parts as &$part ) {
			foreach ( array( 'before', 'after' ) as $direction ) {
				if ( isset( $part['classic_position'][ $direction ] ) ) {
					$part['classic_position'][ $direction ] = $part['native_tab'] ? array() : array_values( array_diff( $part['classic_position'][ $direction ], $native_ids ) );
				}
			}
			unset( $part['native_tab'], $part['available_callback'], $part['render_callback'], $part['preview_callback'], $part['classic_callbacks'], $part['hidden_callback'], $part['classic_position_callback'], $part['infer_classic'], $part['infer_order'] ); }
		return array_values( $parts );
	}
	/**
	 * Register neutral blocks and request-local part descriptors.
	 */
	public function register() {
		register_block_type(
			'ic-epc/part',
			array(
				'api_version'     => 3,
				'title'           => __( 'Product part', 'ecommerce-product-catalog' ),
				'category'        => 'widgets',
				'uses_context'    => array( 'postId', 'postType' ),
				'attributes'      => array(
					'requiredFeature' => array( 'type' => 'string' ),
					'partId'          => array( 'type' => 'string' ),
					'partLabel'       => array( 'type' => 'string' ),
					'extensionName'   => array( 'type' => 'string' ),
					'blockName'       => array( 'type' => 'string' ),
					'partAttributes'  => array( 'type' => 'object' ),
					'ic_context_id'   => array( 'type' => 'number' ),
				),
				'supports'        => array( 'html' => false ),
				'render_callback' => array( $this, 'render' ),
			)
		);
		register_block_type(
			'ic-epc/part-slot',
			array(
				'api_version'     => 3,
				'title'           => __( 'Product part slot', 'ecommerce-product-catalog' ),
				'attributes'      => array( 'slot' => array( 'type' => 'string' ) ),
				'supports'        => array(
					'inserter' => false,
					'html'     => false,
				),
				'render_callback' => static function ( $attrs, $content ) {
							return $content;
				},
			)
		);
		foreach ( self::base() as $id => $part ) {
			self::add( $id, $part ); }
		do_action( 'ic_epc_register_product_page_parts' );
		IC_EPC_Full_Layout_Extension_Output::register();
	}
	/**
	 * Build descriptors for the existing EPC parts.
	 *
	 * @return array
	 */
	public static function base() {
		$names        = array_merge(
			array(
				'name'              => __( 'Product Name', 'ecommerce-product-catalog' ),
				'image-gallery'     => __( 'Product Image Gallery', 'ecommerce-product-catalog' ),
				'short-description' => __( 'Product Short Description', 'ecommerce-product-catalog' ),
				'description'       => __( 'Product Description', 'ecommerce-product-catalog' ),
				'price-table'       => __( 'Product Price Table', 'ecommerce-product-catalog' ),
			),
			IC_EPC_Full_Layout_Parts::titles(),
			array( 'related-products' => __( 'Product Related Products', 'ecommerce-product-catalog' ) )
		);
		$parts        = array();
		$single_names = get_single_names();
		foreach ( $names as $name => $label ) {
			$parts[ 'epc/' . $name ] = array(
				'tab_title'          => 'description' === $name ? $single_names['product_description'] : ( 'attributes' === $name ? $single_names['product_features'] : '' ),
				'block_name'         => 'price-table' === $name ? 'ic-price-field/ic-price-table' : 'ic-epc/' . $name,
				'label'              => $label,
				'extension_name'     => '',
				'order'              => count( $parts ),
				'render_callback'    => '__return_null',
				'available_callback' => static function ( $product_id ) use ( $name ) {
					return ! IC_EPC_Full_Layout_Parts::hidden( $name, $product_id ) || ( 'price-table' === $name && self::has_sold_notice( $product_id ) );
				},
			);
		}
		foreach ( array(
			'variations'   => 'before-price',
			'quote-action' => 'after-price',
		) as $name => $anchor ) {
			$parts[ 'epc/' . $name ]                  += array(
				'offer'          => true,
				'auto_default'   => true,
				'default_anchor' => $anchor,
				'slot'           => 'before-price' === $anchor ? 'price-area' : 'after-price',
			);
			$parts[ 'epc/' . $name ]['extension_name'] = 'ecommerce-product-catalog' === IC_CATALOG_PLUGIN_SLUG ? __( 'eCommerce Product Catalog', 'ecommerce-product-catalog' ) : IC_CATALOG_PLUGIN_NAME;
		}
		$parts['epc/shipping']['editor_box']        = array(
			'id'      => 'al_product_shipping',
			'section' => '#al_product_shipping .sort-settings.shipping',
			'field'   => 'input:not([type="hidden"]),select',
			'what'    => __( 'shipping', 'ecommerce-product-catalog' ),
		);
		$parts['epc/attributes']['editor_box']      = array(
			'id'      => 'al_product_attributes',
			'section' => '#al_product_attributes .sort-settings.attributes',
			'field'   => 'input:not([type="hidden"]),textarea,select',
			'what'    => __( 'attributes', 'ecommerce-product-catalog' ),
		);
		$parts['epc/size']['editor_box']            = array(
			'id'      => 'al_product_details',
			'section' => '.ic-size-table',
			'field'   => '[name="_size_length"]',
			'what'    => __( 'size', 'ecommerce-product-catalog' ),
		);
		$parts['epc/weight']['editor_box']          = array(
			'id'      => 'al_product_details',
			'section' => '.ic-weight-table',
			'field'   => '[name="_weight"]',
			'what'    => __( 'weight', 'ecommerce-product-catalog' ),
		);
		$parts['epc/external-button']['editor_box'] = array(
			'id'      => 'ic_catalog_button',
			'section' => '',
			'field'   => '[name="_ic_button_url"]',
			'what'    => __( 'external button', 'ecommerce-product-catalog' ),
		);
		$parts['epc/variations']['editor_box']      = array(
			'id'      => 'al_cart_variations',
			'section' => 'table.variations',
			'field'   => '.product-variation-label',
			'what'    => __( 'variations', 'ecommerce-product-catalog' ),
		);

		foreach ( $parts as $id => &$part ) {
			$part['classic_callbacks'] = self::base_classic_callbacks( $id );
			$part['preview_schema']    = self::core_preview_schema( $id );
			$part['preview_callback']  = static function ( $product_id, $values ) use ( $id ) {
				return self::core_preview( $id, $product_id, $values );
			};
		}
		unset( $part );
		return $parts;
	}
	/** Trusted ownership is independent of part availability or saved removal. */
	public static function classic_owners() {
		return array_map(
			static function ( $part ) {
				return $part['classic_callbacks'];
			},
			self::$parts
		);
	}
	/**
	 * Let an existing native part use its extension-owned registered renderer.
	 *
	 * Null leaves the native block contract unchanged; an empty string is hidden output.
	 *
	 * @param string $name Native block name.
	 * @param int    $id Product ID.
	 * @param array  $settings Authored block settings.
	 * @return string|null
	 */
	public static function render_native( $name, $id, $settings = array() ) {
		if ( ! is_string( $name ) || 0 !== strpos( $name, 'ic-epc/' ) ) {
			return null;
		}
		$part = self::$parts[ 'epc/' . substr( $name, 7 ) ] ?? null;
		if ( ! $part || '__return_null' === $part['render_callback'] || ( ! $part['render_callback'] && ! $part['classic_callbacks'] ) ) {
			return null;
		}
		if ( ! $id || ! is_ic_product( $id ) || post_password_required( $id ) || ! self::available( $part, $id ) ) {
			return '';
		}
		$key = 'native-part:' . $part['id'] . ':' . $id;
		if ( ! ic_epc_product_output_guard( $key ) ) {
			return '';
		}
		try {
			return IC_EPC_Full_Layout_Renderer::instance()->with_product(
				$id,
				static function () use ( $part, $id, $settings ) {
					$result = $part['render_callback'] ? call_user_func( $part['render_callback'], $id, $settings ) : IC_EPC_Full_Layout_Extension_Output::capture( $part['classic_callbacks'], $id );
					return null === $result ? null : (string) $result;
				}
			);
		} finally {
			ic_epc_product_output_guard( $key, false );
		}
	}
	/**
	 * Compose trusted additions or replacements around the native Full renderer.
	 *
	 * @param string   $part Native part suffix.
	 * @param int      $product_id Product ID.
	 * @param array    $settings Authored block settings.
	 * @param callable $native Native renderer.
	 * @return string|null
	 */
	public static function compose( $part, $product_id, $settings, $native ) {
		$render = apply_filters( 'ic_epc_full_layout_native_renderer_' . $part, $native, $product_id, $settings );
		$html   = call_user_func( is_callable( $render ) ? $render : $native );
		if ( null !== $html && 'price-table' === $part && self::has_sold_notice( $product_id ) ) {
			$html .= IC_EPC_Full_Layout_Extension_Output::capture_area( array( self::sold_notice_callback() ), $product_id, 'product_details' );
		}
		return $html;
	}

	/**
	 * Whether the saved product has a notice from the shared sold status runtime.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	public static function has_sold_notice( $product_id ) {
		if ( ! $product_id || 'sold' !== get_post_status( $product_id ) ) {
			return false;
		}
		return null !== self::sold_notice_callback();
	}

	/**
	 * Resolve the live shared sold status callback without starting the module.
	 *
	 * @return array|null
	 */
	private static function sold_notice_callback() {
		global $wp_filter;
		foreach ( $wp_filter['product_details']->callbacks[10] ?? array() as $entry ) {
			$callback = $entry['function'];
			if ( is_array( $callback ) && $callback[0] instanceof ic_sold_product_status && 'front_sold_info' === $callback[1] ) {
				return $callback;
			}
		}
		return null;
	}

	/**
	 * Core-owned classic callback identities; extensions add their own descriptors.
	 *
	 * @param mixed $id Product or part identifier.
	 */
	private static function base_classic_callbacks( $id ) {
		global $ic_catalog_button, $ic_attribute_comparison, $ic_simple_quote_cart;
		$callbacks   = array(
			'epc/image-gallery'      => array( 'show_product_gallery' ),
			'epc/short-description'  => array( 'show_short_desc' ),
			'epc/description'        => array( 'show_product_description' ),
			'epc/price-table'        => array( array( 'ic_price_display', 'show_price' ) ),
			'epc/variations'         => array( array( 'ic_cart_variations_front', 'show_selectors' ) ),
			'epc/sku'                => array( 'show_sku' ),
			'epc/mpn'                => array( 'show_mpn' ),
			'epc/size'               => array( 'ic_show_size' ),
			'epc/weight'             => array( 'ic_show_weight' ),
			'epc/shipping'           => array( 'show_shipping_options' ),
			'epc/attributes'         => array( 'show_product_attributes' ),
			'epc/related-products'   => array( 'show_related_products' ),
			'epc/related-categories' => array( 'show_related_categories' ),
			'epc/return-to-products' => array( 'add_back_to_products_url' ),
		);
		$sold_notice = self::sold_notice_callback();
		if ( $sold_notice ) {
			$callbacks['epc/price-table'][] = $sold_notice;
		}
		foreach ( array(
			'epc/external-button' => array( $ic_catalog_button, 'show' ),
			'epc/comparison'      => array( $ic_attribute_comparison, 'button' ),
			'epc/quote-action'    => array( $ic_simple_quote_cart, 'show_add_button' ),
		) as $part => $callback ) {
			if ( is_object( $callback[0] ) ) {
				$callbacks[ $part ] = array( $callback ); }
		}
		return $callbacks[ $id ] ?? array();
	}
	/**
	 * Trusted per-box input keys; the request cannot nominate metadata keys.
	 *
	 * @param mixed $id Product or part identifier.
	 */
	public static function core_preview_schema( $id ) {
		$properties = array();
		if ( 'epc/shipping' === $id && ic_epc_module_available( 'shipping' ) ) {
			for ( $i = 1; $i <= get_shipping_options_number(); ++$i ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed -- Re-evaluate configured shipping slots as the native renderer does.
				if ( ic_product_shipping_prices_per_product() ) {
					$properties[ '_shipping' . $i ] = array( 'type' => 'string' ); }
				if ( ic_product_shipping_labels_per_product() ) {
					$properties[ '_shipping-label' . $i ] = array( 'type' => 'string' ); }
			}
		} elseif ( 'epc/attributes' === $id && ic_epc_module_available( 'attributes' ) ) {
			for ( $i = 1; $i <= product_attributes_number(); ++$i ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed -- Re-evaluate configured attribute slots as the native renderer does.
				if ( ic_product_attribute_values_per_product() ) {
					$properties[ '_attribute' . $i ] = array( 'type' => 'string' ); }
				if ( ic_product_attribute_labels_per_product() ) {
					$properties[ '_attribute-label' . $i ] = array( 'type' => 'string' );
					$properties[ '_attribute-unit' . $i ]  = array( 'type' => 'string' );
				}
			}
		} elseif ( 'epc/variations' === $id && is_callable( array( 'ic_cart_variations_meta', 'preview_schema' ) ) ) {
			return ic_cart_variations_meta::preview_schema();
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
		);
	}
	/**
	 * Render the registered native helper with a read-only box projection.
	 *
	 * @param mixed $id Product or part identifier.
	 * @param mixed $product_id Product identifier.
	 * @param mixed $values Product values.
	 */
	public static function core_preview( $id, $product_id, $values ) {
		if ( 'epc/variations' === $id && IC_EPC_Full_Layout_Parts::has_native_variations() && is_callable( array( 'ic_cart_variations_front', 'preview' ) ) ) {
			return self::compose(
				'variations',
				$product_id,
				array(),
				static function () use ( $product_id, $values ) {
					return ic_cart_variations_front::preview( $product_id, $values );
				}
			);
		}
		$meta = array();
		foreach ( $values as $key => $value ) {
			$meta[ $key ] = preg_match( '/^_shipping[0-9]+$/D', $key ) ? ( '' === $value ? '' : (string) floatval( $value ) ) : ic_sanitize( $value, strpos( $key, '_attribute' ) !== 0 || strpos( $key, '-' ) !== false );
		}
		return IC_EPC_Full_Layout_Editor::with_preview(
			$product_id,
			$meta,
			array(),
			static function () use ( $id, $product_id ) {
				$part = self::get( $product_id )[ $id ];
				if ( 'ic-epc/part' === $part['block_name'] ) {
					return ''; }
					return render_block( IC_EPC_Product_Layouts::node( $part['block_name'], array(), array( 'ic_context_id' => $product_id ) ) );
			}
		);
	}
	/** Complete only an inherited/source tree, without writing or moving authored nodes.
	 *
	 * @param array $validated Validated layout structure.
	 * @param int   $product_id Product identifier.
	 * @param bool  $shared_factory Whether to project the shared factory. Kept for compatibility; every source gets the same projection.
	 * @return array|WP_Error Completed layout or validation error.
	 */
	public static function complete_defaults( $validated, $product_id = 0, $shared_factory = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Kept for public signature compatibility; callers still pass it.
		$blocks        = $validated['blocks'];
		$parts         = self::get( $product_id );
		$admin_actions = 'epc/extension-admin-actions';
		if ( isset( $parts[ $admin_actions ] ) && null === ( $parts[ $admin_actions ]['classic_position']['priority'] ?? null ) ) {
			// The native frontend callback runs at priority 10 but is loaded only for logged-in
			// frontend and REST requests. Project it for every inherited source so the editor
			// page, REST, frontend and WP-CLI resolve the same layout and source generation.
			$parts[ $admin_actions ]['classic_position'] = IC_EPC_Full_Layout_Extension_Output::position( 'ic_product_admin_actions', null, 10 );
			$parts[ $admin_actions ]['auto_default']     = true;
		}
		$present = array();
		$removed = array();
		$nodes   = array();
		$walk    = static function ( $items, $path = array(), $native_parent = false ) use ( &$walk, &$present, &$removed, &$nodes, $parts ) {
			foreach ( $items as $index => $node ) {
				$next    = array_merge( $path, array( $index ) );
				$nodes[] = array(
					'node'          => $node,
					'path'          => $next,
					'native_parent' => $native_parent,
				);
				if ( 'ic-epc/layout' === $node['blockName'] ) {
					$removed = array_merge( $removed, $node['attrs']['icEpcPartHistory']['removed'] ?? array() ); }
				foreach ( $parts as $id => $part ) {
					if ( ( 'ic-epc/part' === $node['blockName'] ? ( $node['attrs']['partId'] ?? '' ) === $id : $part['block_name'] === $node['blockName'] ) ) {
						$present[] = $id; }
				}
				$native = IC_EPC_Product_Tabs::native_tab( $node );
				if ( $native ) {
					$present[] = $native['part_id'];
				}
				$walk( $node['innerBlocks'] ?? array(), $next, $native_parent || (bool) $native );
			}
		};
		foreach ( $parts as $id => $part ) {
			$present = array();
			$removed = array();
			$nodes   = array();
			$walk( $blocks );
			if ( ! $part['auto_default'] || ! $part['available'] || in_array( $id, array_merge( $present, $removed ), true ) || ( ! empty( $validated['authored_source'] ) && 0 === strpos( $id, 'epc/extension-' ) ) ) {
				continue; }
			if ( $part['native_tab'] ) {
				self::insert_native_tab( $blocks, $nodes, $part );
				continue;
			}
			$anchor = $part['default_anchor'];
			$target = null;
			$index  = 0;
			if ( 'classic' === $anchor ) {
				$neighbors = array_filter(
					$nodes,
					static function ( $entry ) {
						return ! $entry['native_parent'];
					}
				);
				$point     = IC_EPC_Full_Layout_Extension_Output::insertion( $neighbors, $part, $parts );
				if ( $point ) {
					$node                            = self::wrapper( $part );
					$node['attrs']['partAttributes'] = array();
					self::insert_default( $blocks, $point['path'], $point['index'], $node );
				}
				continue;
			}
			foreach ( $nodes as $entry ) {
				$n = $entry['node'];
				if ( 'ic-epc/part-slot' === $n['blockName'] && ( $n['attrs']['slot'] ?? '' ) === ( 'before-price' === $anchor ? 'price-area' : 'after-price' ) && 'after-data' !== $anchor ) {
					$target = $entry['path'];
					$index  = 'after-price' === $anchor ? 0 : count( $n['innerBlocks'] );
					if ( 'before-price' === $anchor ) {
						foreach ( $n['innerBlocks'] as $i => $child ) {
							if ( 'ic-price-field/ic-price-table' === $child['blockName'] || 'epc/price-table' === ( $child['attrs']['partId'] ?? '' ) ) {
								$index = $i;
								break; }
						}
					}
					break;
				}
			}
			if ( null === $target ) {
				foreach ( $nodes as $entry ) {
					$n = $entry['node'];
					if ( 'core/column' === $n['blockName'] && preg_match( '/(?:^|\s)ic-epc-details-column(?:\s|$)/', $n['attrs']['className'] ?? '' ) ) {
						$target = $entry['path'];
						$index  = self::default_index( $n['innerBlocks'], $anchor );
						break;
					}
				}
			}
			if ( null === $target ) {
				foreach ( array( 'ic-price-field/ic-price-table', 'ic-epc/short-description' ) as $name ) {
					foreach ( $nodes as $entry ) {
						if ( $name === $entry['node']['blockName'] ) {
							$target = $entry['path'];
							$index  = array_pop( $target ) + ( 'before-price' === $anchor ? 0 : 1 );
							break 2; }
					}
				}
			}
			if ( null === $target ) {
				foreach ( $nodes as $entry ) {
					if ( 'ic-epc/layout' === $entry['node']['blockName'] ) {
						$target = $entry['path'];
						$index  = count( $entry['node']['innerBlocks'] );
						foreach ( $nodes as $candidate ) {
							if ( 'ic-epc/description' === $candidate['node']['blockName'] ) {
											$index = $candidate['path'][ count( $target ) ];
											break;
							}
						} break; }
				}
			}
			if ( null !== $target ) {
				$node                            = self::wrapper( $part );
				$node['attrs']['partAttributes'] = array();
				self::insert_default( $blocks, $target, $index, $node ); }
		}
		return IC_EPC_Full_Layout::instance()->validate_layout( serialize_blocks( $blocks ) );
	}
	/**
	 * Append a provider tab to the core tabs, or insert a separate container.
	 *
	 * @param array $blocks Layout tree, passed by reference.
	 * @param array $nodes Indexed layout nodes.
	 * @param array $part Registered part.
	 */
	private static function insert_native_tab( &$blocks, $nodes, $part ) {
		$wrapper                            = self::wrapper( $part );
		$wrapper['attrs']['partAttributes'] = array();
		$tab                                = IC_EPC_Product_Layouts::node(
			'ic-epc/tab',
			array( $wrapper ),
			array(
				'tabId' => 'native-' . $part['id'],
				'title' => $part['native_tab']['title'],
			)
		);
		foreach ( $nodes as $entry ) {
			if ( 'ic-epc/layout' !== $entry['node']['blockName'] ) {
				continue;
			}
			$children = $entry['node']['innerBlocks'];
			$index    = count( $children );
			foreach ( $children as $i => $child ) {
				if ( 'ic-epc/tabs' === $child['blockName'] ) {
					foreach ( $child['innerBlocks'] as $sibling ) {
						if ( 'ic-epc/tab' === $sibling['blockName'] && IC_EPC_Product_Tabs::builtin( $sibling ) ) {
							self::insert_default( $blocks, array_merge( $entry['path'], array( $i ) ), count( $child['innerBlocks'] ), $tab );
							return;
						}
					}
				}
				if ( 'after-product-description' === ( $child['attrs']['className'] ?? '' ) ) {
					$index = min( $index, $i );
				}
			}
			self::insert_default( $blocks, $entry['path'], $index, IC_EPC_Product_Layouts::node( 'ic-epc/tabs', array( $tab ) ) );
			return;
		}
	}

	/** Locate a classic data anchor in a details column without named slots.
	 *
	 * @param array  $children Detail blocks.
	 * @param string $anchor Requested anchor.
	 * @return int Insertion index.
	 */
	private static function default_index( $children, $anchor ) {
		$start      = 0;
		$after_data = 0;
		$price      = null;
		foreach ( $children as $i => $child ) {
			$id   = $child['attrs']['partId'] ?? str_replace( 'ic-epc/', 'epc/', $child['blockName'] );
			$slot = $child['attrs']['slot'] ?? '';
			if ( in_array( $id, array( 'epc/name', 'epc/short-description' ), true ) ) {
				$start = $i + 1; }
			if ( 'ic-price-field/ic-price-table' === $child['blockName'] || 'epc/price-table' === $id || 'price-area' === $slot ) {
				$price = $i; }
			if ( in_array( $id, array( 'epc/name', 'epc/short-description', 'epc/variations', 'epc/quote-action', 'epc/price-table', 'epc/sku', 'epc/mpn', 'epc/shipping', 'epc/size', 'epc/weight' ), true ) || 'ic-price-field/ic-price-table' === $child['blockName'] || in_array( $slot, array( 'price-area', 'after-price' ), true ) ) {
				$after_data = $i + 1; }
		}
		if ( 'after-data' === $anchor ) {
			return $after_data; }
		if ( null !== $price ) {
			return $price + ( 'after-price' === $anchor ? 1 : 0 ); }
		if ( 'after-price' === $anchor ) {
			foreach ( $children as $i => $child ) {
				$id = $child['attrs']['partId'] ?? '';
				if ( isset( self::$parts[ $id ] ) && 'before-price' === self::$parts[ $id ]['default_anchor'] ) {
					return $i + 1; }
			}
		}
		return $start;
	}
	/** Insert a child while retaining every existing HTML fragment.
	 *
	 * @param array $blocks Block tree, passed by reference.
	 * @param array $path Parent path.
	 * @param int   $index Child index.
	 * @param array $block Block to insert.
	 * @return void
	 */
	private static function insert_default( &$blocks, $path, $index, $block ) {
		if ( ! $path ) {
			array_splice( $blocks, $index, 0, array( $block ) );
			return; }
		$key = array_shift( $path );
		if ( $path ) {
			self::insert_default( $blocks[ $key ]['innerBlocks'], $path, $index, $block );
			return; }
		$node     =& $blocks[ $key ];
		$position = count( $node['innerContent'] );
		$seen     = 0;
		foreach ( $node['innerContent'] as $i => $html ) {
			if ( null === $html && $seen++ === $index ) {
				$position = $i;
				break; }
		}
		if ( count( $node['innerBlocks'] ) === $index && $position && null !== $node['innerContent'][ $position - 1 ] ) {
			--$position; }
		array_splice( $node['innerContent'], $position, 0, array( null ) );
		array_splice( $node['innerBlocks'], $index, 0, array( $block ) );
	}

	/**
	 * Build a saved wrapper containing only part identity and settings.
	 *
	 * @param array $part Registered descriptor.
	 * @return array
	 */
	public static function wrapper( $part ) {
		return IC_EPC_Product_Layouts::node(
			'ic-epc/part',
			array(),
			array_merge(
				empty( $part['required_feature'] ) ? array() : array( 'requiredFeature' => $part['required_feature'] ),
				array(
					'partId'         => $part['id'],
					'partLabel'      => $part['label'],
					'extensionName'  => $part['extension_name'],
					'blockName'      => $part['block_name'],
					'partAttributes' => (object) array(),
				)
			)
		);
	}
	/**
	 * Resolve only a registered descriptor, never a saved callback or block name.
	 *
	 * @param array    $attrs Saved block attributes.
	 * @param string   $content Saved inner content.
	 * @param WP_Block $block Current block instance.
	 * @return string
	 */
	public function render( $attrs, $content, $block ) {
		$id   = IC_EPC_Full_Layout_Renderer::instance()->uses_blocks() ? ic_get_product_id() : (int) ( $attrs['ic_context_id'] ?? $block->context['postId'] ?? ic_get_product_id() );
		$part = self::get( $id )[ $attrs['partId'] ?? '' ] ?? null;
		if ( ! $id || ! is_ic_product( $id ) || ! $part || ! $part['available'] || post_password_required( $id ) ) {
			return ''; }
		if ( $part['hidden'] ) {
			return ic_is_rendering_block() && current_user_can( 'edit_post', $id ) && ic_epc_full_layout_editor_available() ? IC_EPC_Full_Layout_Parts::placeholder( '', $part['label'], $part['settings_url'] ) : '';
		}
		$key = 'part:' . $part['id'] . ':' . $id;
		if ( ! ic_epc_product_output_guard( $key ) ) {
			return ''; }
		try {
			return IC_EPC_Full_Layout_Renderer::instance()->with_product(
				$id,
				static function () use ( $part, $id, $attrs ) {
					$settings = (array) ( $attrs['partAttributes'] ?? array() );
					unset( $settings['selectedProduct'], $settings['metaField'], $settings['productSearch'] );
					$settings['ic_context_id'] = $id;
					if ( $part['render_callback'] ) {
						$native = static function () use ( $part, $id, $settings ) {
							$result = call_user_func( $part['render_callback'], $id, $settings );
							return null === $result ? null : (string) $result;
						};
						$result = in_array( 'epc/price-table', $part['replaces'], true ) ? self::compose( 'price-table', $id, $settings, $native ) : $native();
						if ( null !== $result ) {
							return (string) $result; }
					} elseif ( $part['classic_callbacks'] ) {
						return IC_EPC_Full_Layout_Extension_Output::capture( $part['classic_callbacks'], $id ); }
					if ( 'ic-epc/part' === $part['block_name'] ) {
						return ''; }
					return render_block( IC_EPC_Product_Layouts::node( $part['block_name'], array(), $settings ) );
				}
			);
		} finally {
			ic_epc_product_output_guard( $key, false ); }
	}
	/**
	 * Get base block names replaced by available saved wrappers.
	 *
	 * @param array $blocks Parsed layout blocks.
	 * @param int   $product_id Catalog product ID.
	 * @return array
	 */
	public static function replacements( $blocks, $product_id ) {
		$parts = self::get( $product_id );
		$names = array();
		foreach ( $blocks as $block ) {
			$part = 'ic-epc/part' === $block['blockName'] ? ( $parts[ $block['attrs']['partId'] ?? '' ] ?? null ) : null;
			if ( $part && $part['available'] && ! $part['hidden'] ) {
				foreach ( $part['replaces'] as $id ) {
					if ( isset( $parts[ $id ] ) ) {
						$names[] = $parts[ $id ]['block_name']; }
				}
			}
			$names = array_merge( $names, self::replacements( $block['innerBlocks'] ?? array(), $product_id ) );
		}
		return array_unique( $names );
	}
}
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Keep neutral API facades with their registry so both load atomically.
/**
 * Register a trusted product page part for this request.
 *
 * @param string $id Stable namespaced part ID.
 * @param array  $descriptor Trusted part configuration.
 * @return bool
 */
function ic_epc_register_product_page_part( $id, $descriptor ) {
	return IC_EPC_Full_Layout_Registry::add( $id, $descriptor ); }
// phpcs:enable Universal.Files.SeparateFunctionsFromOO.Mixed
/**
 * Unregister a product page part for this request.
 *
 * @param string $id Stable part ID.
 * @return bool
 */
function ic_epc_unregister_product_page_part( $id ) {
	return IC_EPC_Full_Layout_Registry::remove( $id ); }
/**
 * Get the registered product page parts.
 *
 * @param int $product_id Optional catalog product ID.
 * @return array
 */
function ic_epc_get_product_page_parts( $product_id = 0 ) {
	return IC_EPC_Full_Layout_Registry::get( $product_id ); }

require_once __DIR__ . '/class-ic-epc-full-layout-extension-output.php';
