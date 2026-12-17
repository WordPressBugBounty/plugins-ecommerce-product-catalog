<?php
/**
 * Dynamic base product parts.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Registers and renders Full layout product parts. */
class IC_EPC_Full_Layout_Parts {
	/**
	 * Constructs the product parts renderer.

	 * @return mixed Result of the operation.
	 * @throws \Throwable When rendering a registered part fails.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ), 55 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_style' ), 99 );
		add_filter( 'render_block', array( $this, 'details_class' ), 20, 2 );
		add_filter( 'pre_render_block', array( $this, 'inquiry_price' ), PHP_INT_MAX, 2 ); }
	/**
	 * Keep inquiry actions outside the Full price part, restoring the native hook exactly.
	 *
	 * @param mixed $content Content being processed.
	 * @param mixed $block Block data.
	 */
	public function inquiry_price( $content, $block ) {
		if ( null !== $content || 'ic-price-field/ic-price-table' !== $block['blockName'] || ! function_exists( 'ic_block_price_table_render' ) || 'inquiry' !== ic_get_catalog_mode() || ! ic_epc_full_layout_part_scope() ) {
			return $content;
		}
		$id = ! empty( $block['attrs']['ic_context_id'] ) ? (int) $block['attrs']['ic_context_id'] : ic_get_product_id();
		// Only a loaded separate action owner can take the native action out of Price.
		if ( ! apply_filters( 'ic_epc_full_layout_separate_price_action', ! self::hidden( 'quote-action' ), $id ) ) {
			return $content;
		}
		global $wp_filter;
		$priority = has_action( 'price_table', 'ic_cart_add_button' );
		$accepted = false !== $priority ? $wp_filter['price_table']->callbacks[ $priority ]['ic_cart_add_button']['accepted_args'] : 0;
		if ( false !== $priority ) {
			remove_action( 'price_table', 'ic_cart_add_button', $priority );
		}
		try {
			$type       = WP_Block_Type_Registry::get_instance()->get_registered( 'ic-price-field/ic-price-table' );
			$attributes = $type ? $type->prepare_attributes_for_render( $block['attrs'] ?? array() ) : ( $block['attrs'] ?? array() );
			return ic_block_price_table_render( array_merge( $attributes, array( 'no_add_to_cart' => true ) ) );
		} finally {
			if ( false !== $priority ) {
				add_action( 'price_table', 'ic_cart_add_button', $priority, $accepted );
			}
		}
	}
	/**
	 * Register style.

	 * @return mixed Result of the operation.
	 */
	public static function register_style() {
		wp_register_style( 'ic-epc-full-layout', AL_PLUGIN_BASE_PATH . 'includes/blocks/full-layout.min.css', array( 'ic_blocks' ), IC_EPC_VERSION );
		wp_register_script( 'ic-epc-full-layout-view', AL_PLUGIN_BASE_PATH . 'includes/blocks/js/full-layout-view.min.js', array( 'jquery' ), IC_EPC_VERSION, true );
		wp_set_script_translations( 'ic-epc-full-layout-view', 'ecommerce-product-catalog' ); }
	/**
	 * Enqueue style.

	 * @return mixed Result of the operation.
	 */
	public function enqueue_style() {
		if ( IC_EPC_Full_Layout_Renderer::instance()->eligibility( ic_get_product_id() ) ) {
			self::register_style();
			wp_enqueue_style( 'ic-epc-full-layout' );
			wp_enqueue_script( 'ic-epc-full-layout-view' ); } }
	/**
	 * Late style.

	 * @return mixed Result of the operation.
	 */
	public static function late_style() {
		self::register_style();
		wp_enqueue_style( 'ic-epc-full-layout' );
		wp_enqueue_script( 'ic-epc-full-layout-view' );
		if ( did_action( 'wp_head' ) ) {
			wp_print_styles( 'ic-epc-full-layout' ); } }

	/**
	 * Details class.
	 *
	 * @param mixed $html Method argument.
	 * @param mixed $block Method argument.
	 * @return mixed Result of the operation.
	 * @throws \Throwable When rendering a part fails.
	 * @throws \Throwable When rendering a part fails.
	 */
	public function details_class( $html, $block ) {
		if ( IC_EPC_Full_Layout_Renderer::instance()->uses_blocks() && 'core/group' === $block['blockName'] && in_array( $block['attrs']['className'] ?? '', array( 'after-product-details', 'after-product-description' ), true ) && preg_match( '/^<div\b[^>]*>\s*<\/div>$/D', trim( $html ) ) ) {
			return ''; }
		if ( ! IC_EPC_Full_Layout_Renderer::instance()->uses_blocks() || 'core/column' !== $block['blockName'] || false === strpos( $block['attrs']['className'] ?? '', 'ic-epc-details-column' ) ) {
			return $html; }
		$settings = get_product_page_settings();
		$class    = product_gallery_enabled( $settings['enable_product_gallery'], $settings['enable_product_gallery_only_when_exist'], get_post( ic_get_product_id() ) );
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			if ( $processor->next_tag( 'DIV' ) ) {
				$processor->add_class( 'product-details' );
				$processor->remove_class( 'product_gallery_enabled' );
				$processor->remove_class( 'no-image' );
				if ( $class ) {
							$processor->add_class( $class ); }
			}
			return $processor->get_updated_html();
		}
		return str_replace( 'ic-epc-details-column', 'ic-epc-details-column ' . esc_attr( $class ), $html );
	}

	/**
	 * Titles.

	 * @return mixed Result of the operation.
	 */
	public static function titles() {
		return array(
			'variations'         => __( 'Product Variations', 'ecommerce-product-catalog' ),
			'sku'                => __( 'Product SKU', 'ecommerce-product-catalog' ),
			'mpn'                => __( 'Product MPN', 'ecommerce-product-catalog' ),
			'size'               => __( 'Product Dimensions', 'ecommerce-product-catalog' ),
			'weight'             => __( 'Product Weight', 'ecommerce-product-catalog' ),
			'shipping'           => __( 'Product Shipping', 'ecommerce-product-catalog' ),
			'external-button'    => __( 'Product External Button', 'ecommerce-product-catalog' ),
			'attributes'         => __( 'Product Attributes', 'ecommerce-product-catalog' ),
			'comparison'         => __( 'Product Compare', 'ecommerce-product-catalog' ),
			'quote-action'       => __( 'Product Quote Action', 'ecommerce-product-catalog' ),
			'related-categories' => __( 'Product Related Categories', 'ecommerce-product-catalog' ),
			'return-to-products' => __( 'Return to Products', 'ecommerce-product-catalog' ),
		);
	}
	/**
	 * Register.

	 * @return mixed Result of the operation.
	 */
	public function register() {
		foreach ( self::titles() as $name => $title ) {
			register_block_type(
				'ic-epc/' . $name,
				array(
					'api_version'     => 3,
					'title'           => $title,
					'category'        => 'widgets',
					'uses_context'    => array( 'postId', 'postType' ),
					'attributes'      => array(
						'ic_context_id'        => array( 'type' => 'number' ),
						'ic_context_post_type' => array( 'type' => 'string' ),
						'supplementOnly'       => array( 'type' => 'boolean' ),
					),
					'render_callback' => array( $this, 'render' ),
					'supports'        => array( 'html' => false ),
				)
			);
		}
	}
	/**
	 * Hidden.
	 *
	 * @param string $part Part slug.
	 * @param int    $id Product ID when available.
	 * @return mixed Result of the operation.
	 */
	public static function hidden( $part, $id = 0 ) {
		global $ic_catalog_button, $ic_attribute_comparison, $ic_simple_quote_cart;
		if ( 'variations' === $part ) {
			return ! self::has_native_variations() && ! apply_filters( 'ic_epc_full_layout_variations_present', false, $id );
		}
		// A part whose bundled module is not loaded (Post Type X without its module plugin) is never available.
		$modules = array(
			'price-table' => 'price',
			'attributes'  => 'attributes',
			'size'        => 'attributes',
			'weight'      => 'attributes',
			'shipping'    => 'shipping',
			'sku'         => 'sku',
			'mpn'         => 'mpn',
		);
		if ( isset( $modules[ $part ] ) && ! ic_epc_module_available( $modules[ $part ] ) ) {
			return true;
		}
		if ( 'attributes' === $part && apply_filters( 'ic_epc_full_layout_attributes_present', false, $id ) ) {
			return false;
		}
		if ( 'external-button' === $part ) {
			return 'affiliate' !== ic_get_catalog_mode() || ! is_callable( array( $ic_catalog_button, 'show' ) );
		}
		if ( 'quote-action' === $part ) {
			$callback = array( $ic_simple_quote_cart, 'show_add_button' );
			return 'inquiry' !== ic_get_catalog_mode() || ! is_callable( $callback ) || false === has_action( 'product_details', $callback );
		}
		if ( 'comparison' === $part ) {
			return ! is_callable( array( $ic_attribute_comparison, 'button' ) ) || ! is_callable( array( $ic_attribute_comparison, 'page_id' ) ) || ! $ic_attribute_comparison->page_id() || false === has_action( 'product_details', array( $ic_attribute_comparison, 'button' ) );
		}
		$checks = array(
			'sku'         => 'is_ic_sku_enabled',
			'mpn'         => 'is_ic_mpn_enabled',
			'size'        => 'is_ic_attributes_size_enabled',
			'weight'      => 'is_ic_attributes_weight_enabled',
			'shipping'    => 'is_ic_shipping_enabled',
			'attributes'  => 'is_ic_attributes_enabled',
			'name'        => 'is_ic_product_name_enabled',
			'price-table' => 'is_ic_price_enabled',
		);
		if ( isset( $checks[ $part ] ) && function_exists( $checks[ $part ] ) && ! call_user_func( $checks[ $part ] ) ) {
			return true; }
		if ( 'image-gallery' === $part ) {
			$page = get_product_page_settings();
			return empty( $page['enable_product_gallery'] ); }
		return false;
	}
	/** Whether the loaded cart supplies standalone selectors for Variations. */
	public static function has_native_variations() {
		$callback = array( 'ic_cart_variations_front', 'show_selectors' );
		return is_callable( $callback ) && function_exists( 'is_ic_variations_enabled' ) && is_ic_variations_enabled() && false !== has_action( 'product_details', $callback );
	}

	/**
	 * Placeholder.
	 *
	 * @param string $part Part slug.
	 * @param string $label Optional registered part label.
	 * @param string $settings_url Optional trusted settings page URL.
	 * @return string Editor placeholder markup.
	 */
	public static function placeholder( $part = '', $label = '', $settings_url = '' ) {
		// Legacy standalone Price Table previews call this helper without a slug.
		$label       = $label ? $label : ( '' === $part ? __( 'Product Price Table', 'ecommerce-product-catalog' ) : ( 'sku' === $part ? __( 'SKU', 'ecommerce-product-catalog' ) : ( self::titles()[ $part ] ?? __( 'Product part', 'ecommerce-product-catalog' ) ) ) );
		$message     = '<strong>' . esc_html( $label ) . '</strong> — ' . esc_html__( 'Hidden by the product page settings.', 'ecommerce-product-catalog' );
		$destination = 'edit.php?post_type=al_product&page=product-settings.php&submenu=single-design&tab=design-settings';
		if ( in_array( $part, array( 'quote-action', 'external-button' ), true ) ) {
			$destination = 'edit.php?post_type=al_product&page=product-settings.php&tab=product-settings&submenu=general-settings';
		} elseif ( 'comparison' === $part ) {
			$destination = 'edit.php?post_type=al_product&page=product-settings.php&tab=attributes-settings&submenu=attributes';
		}
		return '<div class="ic-epc-hidden-part" role="status">' . $message . ' <a target="_top" href="' . esc_url( $settings_url ? $settings_url : admin_url( $destination ) ) . '">' . esc_html__( 'Change settings', 'ecommerce-product-catalog' ) . '</a></div>';
	}
	/**
	 * Render.
	 *
	 * @param mixed $attrs Method argument.
	 * @param mixed $content Method argument.
	 * @param mixed $block Method argument.
	 * @return mixed Result of the operation.
	 * @throws \Throwable When rendering a part fails.
	 */
	public function render( $attrs, $content, $block ) {
		$id = (int) ( $attrs['ic_context_id'] ?? $block->context['postId'] ?? ic_get_product_id() );
		if ( ! $id || ! is_ic_product( $id ) ) {
			return ''; }
		$part = substr( $block->name, 7 );
		if ( self::hidden( $part, $id ) ) {
			return ic_is_rendering_block() && ic_epc_full_layout_editor_available() ? self::placeholder( $part ) : ''; }
		if ( 'shipping' === $part && ic_is_rendering_block() && 'none' === get_shipping_options( $id ) ) {
			return ''; }
		$callbacks = array(
			'sku'        => 'show_sku',
			'mpn'        => 'show_mpn',
			'size'       => 'ic_show_size',
			'weight'     => 'ic_show_weight',
			'shipping'   => 'show_shipping_options',
			'attributes' => 'show_product_attributes',
		);
		$key       = 'block:' . $block->name . ':' . $id;
		if ( ! ic_epc_product_output_guard( $key ) ) {
			return ''; }
		ob_start();
		try {
			if ( 'variations' === $part ) {
				if ( self::has_native_variations() ) {
					ic_cart_variations_front::show_selectors( $id );
				}
			} elseif ( 'attributes' === $part && is_user_logged_in() && ic_epc_full_layout_editor_available() && ( IC_EPC_Full_Layout_Editor::is_previewing() || IC_EPC_Product_Layout_Admin::preview_product() || ic_is_rendering_block() ) ) {
				self::editor_attributes( $id );
			} elseif ( isset( $callbacks[ $part ] ) ) {
				call_user_func( $callbacks[ $part ], $id ); } elseif ( 'return-to-products' === $part ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing URL helper returns an escaped URL.
							echo get_back_to_products_url(); } elseif ( 'related-categories' === $part ) {
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing category helper returns sanitized markup.
								echo empty( $attrs['supplementOnly'] ) ? get_related_categories( $id, null, get_current_screen_tax() ) : ''; } else {
								global $ic_catalog_button, $ic_attribute_comparison, $ic_simple_quote_cart;
								$active = array(
									'external-button' => array( $ic_catalog_button, 'show' ),
									'comparison'      => array( $ic_attribute_comparison, 'button' ),
									'quote-action'    => array( $ic_simple_quote_cart, 'show_add_button' ),
								);
								if ( isset( $active[ $part ] ) && is_callable( $active[ $part ] ) && ( false !== has_action( 'product_details', $active[ $part ] ) || ( 'external-button' === $part && ic_is_rendering_block() && ic_epc_full_layout_product_editor_available() ) ) ) {
									if ( 'quote-action' === $part ) {
										$ic_simple_quote_cart->show_full_layout_button( $id );
									} else {
										call_user_func( $active[ $part ], $id );
									}
								}
								}
								return ob_get_clean();
		} catch ( Throwable $error ) {
			ob_end_clean();
			throw $error;
		} finally {
			ic_epc_product_output_guard( $key, false ); }
	}
	/**
	 * Render current attribute metadata inside an authorized editor canvas.
	 *
	 * Native templates retain their display hooks and formatting; only the
	 * taxonomy-dependent reads are replaced for this product and this scope.
	 *
	 * @param int $id Product ID.
	 * @return void
	 */
	private static function editor_attributes( $id ) {
		$cache          = array();
		$has_attributes = false;
		$mode           = get_attributes_source_mode();
		$tax_values     = static function ( $use_taxonomy ) use ( $id ) {
			return (int) ic_get_product_id() === $id ? false : $use_taxonomy;
		};
		$visibility     = static function ( $has, $product_id ) use ( $id, &$has_attributes ) {
			return (int) $product_id === $id ? $has_attributes : $has;
		};
		try {
			for ( $i = 1; $i <= product_attributes_number(); ++$i ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed -- Re-evaluate the configured attribute count at each iteration, matching the native renderer.
				$label_key = apply_filters( 'ic_attribute_label_field_name', '_attribute-label' ) . $i;
				$value_key = ic_attr_value_field_name( $i );
				$unit_key  = apply_filters( 'ic_attribute_unit_field_name', '_attribute-unit' ) . $i;
				$label     = 'label_value_per_product' === $mode ? get_post_meta( $id, $label_key, true ) : '';
				$label     = empty( $label ) ? get_default_product_attribute_label( $i ) : $label;
				$value     = 'global' === $mode ? get_default_product_attribute_value( $i ) : get_post_meta( $id, $value_key, true );
				if ( 'value_per_product' === $mode && ! ic_attribute_has_value( $value ) ) {
					$value = get_default_product_attribute_value( $i );
				}
				$unit = 'label_value_per_product' === $mode ? get_post_meta( $id, $unit_key, true ) : '';
				$unit = empty( $unit ) ? get_default_product_attribute_unit( $i ) : $unit;
				foreach ( array(
					$label_key => $label,
					$value_key => $value,
					$unit_key  => $unit,
				) as $field => $projected ) {
					$key                          = $id . $field;
					$cache[ $key ]                = array( array_key_exists( $key, $GLOBALS['implecode'] ?? array() ), $GLOBALS['implecode'][ $key ] ?? null );
					$GLOBALS['implecode'][ $key ] = $projected;
				}
				$visible_value  = is_array( $value ) && ! function_exists( 'start_attributes_pro' ) ? implode( ',', $value ) : $value;
				$has_attributes = $has_attributes || ! empty( $visible_value );
			}
			add_filter( 'ic_get_attr_value_from_tax', $tax_values, PHP_INT_MAX );
			add_filter( 'ic_has_product_any_attributes', $visibility, PHP_INT_MAX, 2 );
			show_product_attributes( $id );
		} finally {
			remove_filter( 'ic_get_attr_value_from_tax', $tax_values, PHP_INT_MAX );
			remove_filter( 'ic_has_product_any_attributes', $visibility, PHP_INT_MAX );
			foreach ( $cache as $key => $prior ) {
				if ( $prior[0] ) {
					$GLOBALS['implecode'][ $key ] = $prior[1];
				} else {
					unset( $GLOBALS['implecode'][ $key ] );
				}
			}
		}
	}
	/**
	 * Has theme title.
	 *
	 * @param mixed $id Method argument.
	 * @return mixed Result of the operation.
	 */
	public static function has_theme_title( $id ) {
		if ( apply_filters( 'ic_catalog_force_product_header', false ) ) {
			return false; }
		$has = ! ( 'simple' !== get_integration_type() && ! is_ic_shortcode_integration() );
		// Simple/shortcode integration uses the theme's outer title, not EPC's
		// registered product template. Do not let that unused template override it.
		if ( ! $has && wp_is_block_theme() ) {
			if ( ! empty( $GLOBALS['_wp_current_template_content'] ) ) {
				return (bool) apply_filters( 'ic_epc_full_layout_has_theme_title', self::contains_title( parse_blocks( $GLOBALS['_wp_current_template_content'] ) ), $id ); }
			$type = get_post_type( $id ) ? get_post_type( $id ) : 'al_product';
			foreach ( array( 'single-' . $type, 'single', 'singular', 'index' ) as $slug ) {
				$template = get_block_template( get_stylesheet() . '//' . $slug, 'wp_template' );
				if ( $template ) {
					$has = self::contains_title( parse_blocks( $template->content ) );
					break; }
			}
		}
		return (bool) apply_filters( 'ic_epc_full_layout_has_theme_title', $has, $id );
	}
	/**
	 * Contains title.
	 *
	 * @param mixed $blocks Method argument.
	 * @param mixed $seen Method argument.
	 * @return mixed Result of the operation.
	 */
	private static function contains_title( $blocks, $seen = array() ) {
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'], array( 'core/query', 'ic-epc/product-page', 'ic-epc/show-catalog' ), true ) ) {
				continue; }
			if ( 'core/post-title' === $block['blockName'] ) {
				return true; }
			if ( 'core/template-part' === $block['blockName'] ) {
				$key = ( $block['attrs']['theme'] ?? get_stylesheet() ) . '//' . ( $block['attrs']['slug'] ?? '' );
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$template     = get_block_template( $key, 'wp_template_part' );
					if ( $template && self::contains_title( parse_blocks( $template->content ), $seen ) ) {
								return true; }
				}
			}
			if ( self::contains_title( $block['innerBlocks'], $seen ) ) {
				return true; }
		}
		return false;
	}
}
