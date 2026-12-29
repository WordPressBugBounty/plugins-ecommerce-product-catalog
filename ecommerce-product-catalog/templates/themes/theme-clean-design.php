<?php
/**
 * Clean listing and single-product designs.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Indicates that the EPC-only Clean templates are installed.
 *
 * @return bool
 */
function ic_epc_clean_design_available() {
	return true;
}

add_filter( 'ic_epc_available_templates', 'ic_epc_clean_archive_template_choices' );

/**
 * Adds Clean Modern Grid to shared listing choices.
 *
 * @param array $templates Existing listing templates.
 * @return array
 */
function ic_epc_clean_archive_template_choices( $templates ) {
	$templates['clean-modern-grid'] = __( 'Clean Modern Grid', 'ecommerce-product-catalog' );
	return $templates;
}

/**
 * Returns plain single-product labels for the Customizer.
 *
 * @return array
 */
function ic_epc_clean_single_template_choices() {
	$choices                    = apply_filters(
		'ic_catalog_single_template_available_options',
		array(
			'boxed' => __( 'Formatted', 'ecommerce-product-catalog' ),
			'plain' => __( 'Plain', 'ecommerce-product-catalog' ),
		)
	);
	$choices['clean-formatted'] = __( 'Clean Formatted', 'ecommerce-product-catalog' );
	return array_map( 'wp_strip_all_tags', $choices );
}

/**
 * Enqueues the assets for a rendered Clean surface.
 */
function ic_epc_clean_enqueue_assets() {
	$asset = 'templates/assets/clean-design.min';
	if ( ! wp_script_is( 'ic-epc-clean-design', 'registered' ) ) {
		$style_dependencies = wp_style_is( 'al_product_styles', 'registered' ) ? array( 'al_product_styles' ) : array();
		wp_register_style( 'ic-epc-clean-design', AL_PLUGIN_BASE_PATH . $asset . '.css', $style_dependencies, ic_filemtime( AL_BASE_PATH . '/' . $asset . '.css', true ) );
		wp_register_script( 'ic-epc-clean-design', AL_PLUGIN_BASE_PATH . $asset . '.js', array( 'jquery' ), ic_filemtime( AL_BASE_PATH . '/' . $asset . '.js', true ), true );
		wp_localize_script(
			'ic-epc-clean-design',
			'icEpcCleanDesign',
			array(
				'filter'   => __( 'Filter', 'ecommerce-product-catalog' ),
				'search'   => __( 'Search products', 'ecommerce-product-catalog' ),
				'sort'     => __( 'Sort by', 'ecommerce-product-catalog' ),
				'minPrice' => __( 'Minimum price', 'ecommerce-product-catalog' ),
				'maxPrice' => __( 'Maximum price', 'ecommerce-product-catalog' ),
				'quantity' => __( 'Quantity', 'ecommerce-product-catalog' ),
				'details'  => __( 'Product details', 'ecommerce-product-catalog' ),
			)
		);
	}
	if ( ! wp_style_is( 'ic-epc-clean-grid-product', 'registered' ) ) {
		$product_asset = 'templates/assets/clean-grid-product.min.css';
		if ( ! is_file( AL_BASE_PATH . '/' . $product_asset ) ) {
			$product_asset = 'templates/assets/clean-grid-product.css';
		}
		wp_register_style( 'ic-epc-clean-grid-product', AL_PLUGIN_BASE_PATH . $product_asset, array( 'ic-epc-clean-design' ), ic_filemtime( AL_BASE_PATH . '/' . $product_asset, true ) );
	}
	wp_enqueue_style( 'ic-epc-clean-design' );
	wp_enqueue_style( 'ic-epc-clean-grid-product' );
	wp_enqueue_script( 'ic-epc-clean-design' );
}

/**
 * Normalizes the category display setting.
 *
 * @param mixed $value Submitted checkbox value.
 * @return int
 */
function ic_epc_clean_sanitize_category_option( $value ) {
	return in_array( $value, array( '1', 1 ), true ) ? 1 : 0;
}

/**
 * Normalizes the independently saved Clean grid column counts.
 *
 * @param mixed $value Submitted or stored settings.
 * @return array
 */
function ic_epc_clean_sanitize_grid_settings( $value ) {
	$settings = array(
		'per-row'            => 3,
		'per-row-categories' => 3,
	);
	foreach ( $settings as $key => $default ) {
		$count = is_array( $value ) ? ( $value[ $key ] ?? $default ) : $default;
		if ( is_int( $count ) || ( is_string( $count ) && preg_match( '/^[+-]?[0-9]+$/D', $count ) ) ) {
			$settings[ $key ] = max( 1, min( 5, (int) $count ) );
		}
	}
	return $settings;
}

/**
 * Returns the effective Clean grid column counts.
 *
 * @return array
 */
function ic_epc_get_clean_grid_settings() {
	return ic_epc_clean_sanitize_grid_settings( get_option( 'ic_epc_clean_grid_settings' ) );
}

/**
 * Outputs settings for the Clean grid row.
 */
function ic_epc_clean_listing_settings() {
	?>
	<label><input type="checkbox" name="ic_epc_clean_show_category" value="1" <?php checked( 1, get_option( 'ic_epc_clean_show_category', 1 ) ); ?>> <?php esc_html_e( 'Show the category above the product name', 'ecommerce-product-catalog' ); ?></label>
	<?php
}

/**
 * Shows the Clean grid preview on the settings page.
 */
function ic_epc_clean_listing_preview() {
	ic_epc_clean_enqueue_assets();
	?>
	<div class="ic-clean-settings-preview">
		<div class="ic-clean-card">
			<div class="ic-clean-card-media ic-clean-card-media-product"><img src="<?php echo esc_url( AL_PLUGIN_BASE_PATH . 'templates/themes/img/example-product.jpg' ); ?>" alt=""></div>
			<div class="ic-clean-card-details">
				<div class="ic-clean-card-category"><?php esc_html_e( 'Lighting', 'ecommerce-product-catalog' ); ?></div>
				<h3 class="product-name"><?php esc_html_e( 'White Lamp', 'ecommerce-product-catalog' ); ?></h3>
				<div class="product-price">10 USD</div>
			</div>
		</div>
	</div>
	<?php
}

add_filter( 'ic_listing_template_file_paths', 'ic_epc_clean_listing_template_path' );

/**
 * Registers the theme-overridable Clean product card.
 *
 * @param array $paths Listing template paths.
 * @return array
 */
function ic_epc_clean_listing_template_path( $paths ) {
	$paths['clean-modern-grid'] = array(
		'file' => 'product-listing/clean-modern-grid.php',
		'base' => '',
	);
	return $paths;
}

add_filter( 'ecommerce_catalog_templates', 'ic_epc_clean_product_card', 10, 5 );

/**
 * Renders the product card for the Clean slug.
 *
 * @param array   $templates Existing markup.
 * @param WP_Post $product   Product post.
 * @param int     $index     Listing index.
 * @param string  $scheme    Design scheme.
 * @param string  $template  Resolved template.
 * @return array
 */
function ic_epc_clean_product_card( $templates, $product, $index, $scheme, $template ) {
	if ( 'clean-modern-grid' === $template ) {
		ic_epc_clean_enqueue_assets();
		ob_start();
		ic_show_template_file( 'product-listing/clean-modern-grid.php', AL_BASE_TEMPLATES_PATH, $product->ID );
		$templates[ $template ] = ob_get_clean();
	}
	return $templates;
}

add_filter( 'ecommerce_category_templates', 'ic_epc_clean_category_card', 10, 5 );

/**
 * Renders the category card for the Clean slug.
 *
 * @param array   $templates Existing markup.
 * @param WP_Term $category  Category term.
 * @param int     $index     Listing index.
 * @param string  $scheme    Design scheme.
 * @param string  $template  Resolved template.
 * @return array
 */
function ic_epc_clean_category_card( $templates, $category, $index, $scheme, $template ) {
	if ( 'clean-modern-grid' === $template ) {
		ic_epc_clean_enqueue_assets();
		$previous = ic_get_global( 'ic_current_product_cat' );
		ic_save_global( 'ic_current_product_cat', $category );
		try {
			ob_start();
			ic_show_template_file( 'product-listing/clean-modern-grid-category.php' );
			$templates[ $template ] = ob_get_clean();
		} finally {
			if ( false === $previous ) {
				ic_delete_global( 'ic_current_product_cat' );
			} else {
				ic_save_global( 'ic_current_product_cat', $previous );
			}
		}
	}
	return $templates;
}

add_filter( 'product-list-class', 'ic_epc_clean_grid_class', 9, 3 );

/**
 * Adds bounded grid tracks and enqueues styles even for an empty Clean listing.
 *
 * @param string $classes  Existing classes.
 * @param string $where    Product or category list.
 * @param string $template Resolved template.
 * @return string
 */
function ic_epc_clean_grid_class( $classes, $where, $template ) {
	if ( 'clean-modern-grid' === $template ) {
		ic_epc_clean_enqueue_assets();
		$settings = ic_epc_get_clean_grid_settings();
		$key      = 'category-list' === $where ? 'per-row-categories' : 'per-row';
		$columns  = ( is_ic_shortcode_query() || 'category-list' === $where ) ? ic_get_global( 'shortcode_per_row' ) : false;
		$columns  = max( 1, min( 5, (int) ( $columns ? $columns : $settings[ $key ] ) ) );
		$classes .= ' ic-clean-grid ic-clean-columns-' . $columns;
	}
	return $classes;
}

/**
 * Emits a shared set of numbered links for the desktop and narrow page windows.
 *
 * @param int $current Current page.
 * @param int $max Last page.
 */
function ic_epc_clean_pagination_tiles( $current, $max ) {
	$current      = max( 1, min( $max, $current ) );
	$desktop      = array_unique( array_merge( array( 1 ), range( max( 1, $current - 2 ), min( $max, $current + 2 ) ), array( $max ) ) );
	$mobile       = array_unique( array_merge( array( 1 ), range( max( 1, $current - 1 ), min( $max, $current + 1 ) ), array( $max ) ) );
	$last_desktop = 1;
	$last_mobile  = 1;
	foreach ( $desktop as $page ) {
		$on_mobile   = in_array( $page, $mobile, true );
		$desktop_gap = $page > $last_desktop + 1;
		$mobile_gap  = $on_mobile && $page > $last_mobile + 1;
		if ( $desktop_gap || $mobile_gap ) {
			$dot_class = $desktop_gap === $mobile_gap ? '' : ( $desktop_gap ? ' ic-clean-page-wide' : ' ic-clean-page-narrow' );
			echo '<li class="nav-dots' . esc_attr( $dot_class ) . '" aria-hidden="true">...</li>';
		}
		$class_name = $current === $page ? 'active' : '';
		if ( 1 === $page ) {
			$class_name .= ' first-num';
		} elseif ( $max === $page ) {
			$class_name .= ' last-num';
		}
		if ( ! $on_mobile ) {
			$class_name .= ' ic-clean-page-wide';
		}
		ic_epc_archive_page_tile( $page, $current, trim( $class_name ) );
		$last_desktop = $page;
		if ( $on_mobile ) {
			$last_mobile = $page;
		}
	}
}

/**
 * Invokes native listing image filters without sharing the legacy grid's cache.
 *
 * @param IC_Product $product        Catalog product.
 * @param bool       $is_placeholder Whether the rendered image is a placeholder, set by reference.
 * @return string
 */
function ic_epc_clean_listing_image( $product, &$is_placeholder = false ) {
	global $wp_filter;
	$is_placeholder = false;
	$key            = 'ic_listing_image_html_' . $product->ID;
	$previous       = ic_get_global( $key );
	$image_tag      = 'ic_listing_image_html';
	$hook           = $wp_filter[ $image_tag ] ?? null;
	$render_hook    = $hook ? clone $hook : new WP_Hook();

	// Legacy renderers leave their native formatter on the shared image hook.
	// Use a scoped copy so Clean can keep other attached image formatters.
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporarily swaps the native image callback registry; restored in finally.
	$wp_filter[ $image_tag ] = $render_hook;
	if ( $hook ) {
		foreach ( array( 'ic_set_modern_grid_image_html', 'ic_set_classic_grid_image_html', 'ic_set_classic_list_image_html' ) as $legacy ) {
			remove_filter( $image_tag, $legacy );
		}
	}
	$render_default = static function ( $html, $product_id, $listing_product ) use ( $product, $image_tag, $render_hook, &$is_placeholder ) {
		global $wp_filter;
		// Nested Clean renders copy this callback into their own hook instance.
		if ( $listing_product !== $product || ( $wp_filter[ $image_tag ] ?? null ) !== $render_hook ) {
			return $html;
		}
		return ic_epc_clean_default_listing_image( $html, $product_id, $listing_product, $is_placeholder );
	};
	add_filter( $image_tag, $render_default, PHP_INT_MAX, 3 );
	ic_delete_global( $key );
	try {
		$html = $product->listing_image_html();
	} finally {
		if ( $hook ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the native image callback registry after scoped rendering.
			$wp_filter[ $image_tag ] = $hook;
		} else {
			remove_filter( $image_tag, $render_default, PHP_INT_MAX );
		}
		if ( false === $previous ) {
			ic_delete_global( $key );
		} else {
			ic_save_global( $key, $previous );
		}
	}

	/**
	 * Filters whether the final Clean product card image is a no-image placeholder.
	 *
	 * @param bool       $is_placeholder Whether EPC used the default no-image placeholder URL.
	 * @param IC_Product $product        Catalog product.
	 * @param string     $html           Final filtered listing image HTML.
	 */
	$is_placeholder = (bool) apply_filters( 'ic_epc_clean_listing_image_is_placeholder', $is_placeholder, $product, $html );
	return $html;
}

/**
 * Provides the proportional attachment or configured fallback for Clean product cards.
 *
 * @param string     $html           Image supplied by an earlier filter.
 * @param int        $product_id     Product ID.
 * @param IC_Product $product        Product object.
 * @param bool       $is_placeholder Whether the default no-image placeholder URL was used, set by reference.
 * @return string
 */
function ic_epc_clean_default_listing_image( $html, $product_id, $product, &$is_placeholder = false ) {
	if ( $html ) {
		return $html;
	}
	$image_id = $product->image_id();
	$html     = $image_id ? wp_get_attachment_image( $image_id, 'clean-grid-listing' ) : '';
	if ( ! $html ) {
		$html = apply_filters( 'ic_default_product_listing_image', '' );
	}
	if ( ! $html ) {
		$default_id = ic_default_product_image_id();
		$default    = $default_id ? wp_get_attachment_image_src( $default_id, 'full' ) : false;
		$url        = $default[0] ?? '';
		if ( ! $url ) {
			$url            = default_product_thumbnail_url( true, false );
			$is_placeholder = true;
		}
		$html = '<img src="' . esc_url( $url ) . '" alt="" loading="lazy">';
	}
	return $html;
}

/**
 * Resolves the presentation of a filter bar or widget in the current request.
 *
 * @param string|null $template Explicit or signed archive template.
 * @param string      $action   Display scope operation.
 * @return bool
 */
function ic_epc_clean_filter_context( $template = null, $action = '' ) {
	global $ic_ajax_query_vars;
	static $stack = array();
	if ( 'push' === $action ) {
		$stack[] = $template;
	} elseif ( 'pop' === $action ) {
		array_pop( $stack );
	}
	$ajax_template = is_ic_ajax() ? ( $ic_ajax_query_vars['archive_template'] ?? null ) : null;
	// phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Intentional fallback when the scoped filter stack is empty.
	$template = $template ?? $ajax_template ?? ( end( $stack ) ?: get_product_listing_template() );
	return 'clean-modern-grid' === $template;
}

/**
 * Passes category links through the scoped Clean customization, if installed.
 *
 * @param int|string $id       Term ID or clear action.
 * @param string     $classes  Link classes.
 * @param string     $attrs    Existing escaped attributes.
 * @param string     $url      Link URL.
 * @return array
 */
function ic_epc_clean_category_link_args( $id, $classes, $attrs, $url ) {
	return apply_filters( 'ic_epc_clean_category_link', array( $classes, $attrs, $url ), $id, $attrs, $url );
}

/**
 * Marks at most the first rendered category link for the selected term.
 *
 * @param int|array $current    Current category selection.
 * @return Closure
 */
function ic_epc_clean_category_link_marker( $current ) {
	$selected = array_map( 'absint', (array) $current );
	$marked   = false;
	return static function ( $link, $id ) use ( $selected, &$marked ) {
		if ( ! $marked && is_numeric( $id ) && in_array( (int) $id, $selected, true ) ) {
			$link[1] .= ' aria-current="page"';
			$marked   = true;
		}
		return $link;
	};
}

/**
 * Checks whether a marked chip survived the widget's output filters.
 *
 * @param string $html Category link markup.
 * @return bool
 */
function ic_epc_clean_has_current_category_link( $html ) {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		// Match the exact attribute emitted by the Clean link builder on WordPress 5.9–6.1.
		return false !== strpos( $html, ' aria-current="page"' );
	}
	$links = new WP_HTML_Tag_Processor( $html );
	while ( $links->next_tag( 'A' ) ) {
		if ( $links->has_class( 'filter-url' ) && 'page' === $links->get_attribute( 'aria-current' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Builds the Clean All chip, retaining search and other active filters.
 *
 * @param array|string $post_ids        Eligible posts, or the all sentinel.
 * @param array        $eligible_query  Arguments for an exact count query.
 * @param WP_Term|null $archive         Native archive term.
 * @param bool         $show_count      Whether to output a count.
 * @param bool         $current         Whether to mark All as selected.
 * @return string
 */
function ic_epc_clean_all_categories_link( $post_ids, $eligible_query, $archive, $show_count, $current ) {
	$label = esc_html__( 'All', 'ecommerce-product-catalog' );
	if ( $show_count ) {
		if ( 'all' === $post_ids ) {
			$force_count = static function () {
				return true;
			};
			add_filter( 'ic_force_query_count_calculation', $force_count, PHP_INT_MAX );
			try {
				$post_ids = ic_get_current_products( ...$eligible_query );
			} finally {
				remove_filter( 'ic_force_query_count_calculation', $force_count, PHP_INT_MAX );
			}
		}
		$ids    = ic_catalog_normalize_id_list( is_array( $post_ids ) ? $post_ids : array() );
		$count  = $archive ? total_product_category_count( $archive->term_id, $archive->taxonomy, $ids ) : count( $ids );
		$label .= ' <span class="ic-catalog-category-count">(' . esc_html( $count ) . ')</span>';
	}
	$adjust_link = static function ( $link, $id ) use ( $archive, $current ) {
		if ( 'clear' !== $id ) {
			return $link;
		}
		$filters = get_active_product_filters( true, true );
		unset( $filters['product_category'], $filters[ apply_filters( 'ic_filter_url_filter_name', 'product_category' ) ] );
		if ( $archive ) {
			$term_url = get_term_link( $archive );
			if ( ! is_wp_error( $term_url ) ) {
				$query = wp_parse_url( $link[2], PHP_URL_QUERY );
				wp_parse_str( (string) $query, $query_args );
				unset( $query_args['paged'], $query_args['page'] );
				$link[2] = add_query_arg( ic_urlencode( $query_args ), $term_url );
			}
		}
		$link[2] = add_query_arg( $filters, $link[2] );
		if ( $current ) {
			$link[1] .= ' aria-current="page"';
		}
		return $link;
	};
	add_filter( 'ic_epc_clean_category_link', $adjust_link, 10, 2 );
	try {
		return product_filter_element( 'clear', 'product_category', $label, 'ic-clean-all-categories' );
	} finally {
		remove_filter( 'ic_epc_clean_category_link', $adjust_link, 10 );
	}
}

/**
 * Checks the native classic shell before moving its entry callbacks.
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function ic_epc_clean_classic_shell( $product_id ) {
	return 'clean-formatted' === get_product_page_settings()['template']
		&& ! post_password_required( $product_id )
		&& ! file_exists( get_custom_product_page_inside_path() )
		&& ! IC_EPC_Full_Layout_Renderer::instance()->uses_blocks( false, $product_id );
}

/**
 * Tracks whether the current entry header is being moved into the Clean summary.
 *
 * @param int|WP_Post $product Product.
 * @param bool        $clean   Whether this shell owns the Clean header.
 * @param string      $action  Scope operation.
 * @return object|null
 */
function ic_epc_clean_shell_context( $product, $clean = false, $action = '' ) {
	static $stack = array();
	$id           = $product instanceof WP_Post ? $product->ID : (int) $product;
	if ( 'push' === $action ) {
		$stack[] = $clean ? (object) array(
			'id'          => $id,
			'name'        => false,
			'breadcrumbs' => false,
		) : null;
	} elseif ( 'pop' === $action ) {
		array_pop( $stack );
	}
	$scope = end( $stack );
	return $scope && $id === $scope->id ? $scope : null;
}

/**
 * Tracks the active native Clean body and the summary's one tile placement.
 *
 * @param int    $product_id Product ID.
 * @param string $operation  Scope operation.
 * @return object|null
 */
function ic_epc_clean_body_context( $product_id, $operation = '' ) {
	static $stack = array();
	if ( 'push' === $operation ) {
		$stack[] = (object) array(
			'id'           => (int) $product_id,
			'summary'      => false,
			'tiles'        => false,
			'measurements' => array(),
			'measuring'    => false,
		);
	} elseif ( 'pop' === $operation ) {
		array_pop( $stack );
	}
	$scope = end( $stack );
	return $scope && $scope->id === (int) $product_id ? $scope : null;
}

/**
 * Identifies native parts rendered in a Clean classic or authored layout.
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function ic_epc_clean_is_product_render( $product_id ) {
	return null !== ic_epc_clean_body_context( $product_id )
		|| ( IC_EPC_Full_Layout_Renderer::instance()->is_active( $product_id ) && 'clean-formatted' === get_product_page_settings()['template'] );
}

/**
 * Checks whether tiles belong at this price's native rendering boundary.
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function ic_epc_clean_summary_tiles_pending( $product_id ) {
	$scope = ic_epc_clean_body_context( $product_id );
	return $scope && $scope->summary && ! $scope->tiles && 'product_details' === current_filter();
}

/**
 * Renders populated native measurements and up to four visible attributes.
 *
 * @param int $product_id Product ID.
 */
function ic_epc_clean_attribute_tiles( $product_id ) {
	if ( ! ic_epc_clean_summary_tiles_pending( $product_id ) ) {
		return;
	}
	$scope            = ic_epc_clean_body_context( $product_id );
	$scope->tiles     = true;
	$tiles            = array();
	$scope->measuring = true;
	try {
		foreach ( $scope->measurements as $render ) {
			ob_start();
			try {
				$render();
			} finally {
				$measurement = ob_get_clean();
			}
			if ( '' !== trim( $measurement ) ) {
				$tiles[] = '<div class="ic-clean-measurement">' . $measurement . '</div>';
			}
		}
	} finally {
		$scope->measuring = false;
	}
	$limit = function_exists( 'is_ic_attribute_table_visible' ) && function_exists( 'product_attributes_number' ) && function_exists( 'get_attribute_value' ) && function_exists( 'ic_attribute_has_value' ) && function_exists( 'get_attribute_label' ) && function_exists( 'get_attribute_unit' ) && is_ic_attribute_table_visible( $product_id ) ? product_attributes_number() : 0;
	for ( $slot = 1, $attributes = 0; $slot <= $limit && $attributes < 4; ++$slot ) {
		$value = get_attribute_value( $slot, $product_id );
		if ( ! ic_attribute_has_value( $value ) ) {
			continue;
		}
		$label = get_attribute_label( $slot, $product_id );
		$value = apply_filters( 'ic_catalog_attr_val_display', $value, $label, $slot, $product_id );
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			continue;
		}
		$unit    = get_attribute_unit( $slot, $product_id );
		$tiles[] = '<dl><dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( $value ) . ( '' !== $unit ? ' ' . esc_html( $unit ) : '' ) . '</dd></dl>';
		++$attributes;
	}
	if ( $tiles ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Tile labels, values and units were escaped above.
		echo '<div class="ic-clean-attribute-tiles">' . implode( '', $tiles ) . '</div>';
	}
}

/**
 * Renders the native details hook, completes its price slot, and defers metadata.
 *
 * @param WP_Post $product      Product post.
 * @param array   $single_names Catalog labels.
 */
function ic_epc_clean_product_details( $product, $single_names ) {
	global $wp_filter;
	$scope          = ic_epc_clean_body_context( $product->ID );
	$scope->summary = true;
	$deferred       = array();
	$hook           = $wp_filter['product_details'] ?? null;
	$wrapped        = array();
	$price_callback = 'ic_price_display::show_price';
	$price_priority = has_action( 'product_details', $price_callback );
	if ( false !== $price_priority ) {
		$original = $hook->callbacks[ $price_priority ][ $price_callback ]['function'];
		$wrapper  = static function ( ...$args ) use ( $scope, $original ) {
			$product_id = ic_get_product_id();
			$original( ...$args );
			// Complete the price slot before the next callback at this priority.
			if ( ic_epc_clean_body_context( $product_id ) === $scope ) {
				ic_epc_clean_attribute_tiles( $product_id );
			}
		};
		$hook->callbacks[ $price_priority ][ $price_callback ]['function'] = $wrapper;
		$wrapped[] = array( $price_callback, $price_priority, $original, $wrapper );
	}
	foreach ( array( 'ic_show_size', 'ic_show_weight' ) as $callback ) {
		$priority = has_action( 'product_details', $callback );
		if ( false === $priority ) {
			continue;
		}
		$original              = $hook->callbacks[ $priority ][ $callback ]['function'];
		$scope->measurements[] = static function () use ( $original, $product ) {
			$original( $product );
		};
		$wrapper               = static function ( ...$args ) use ( $scope, $original ) {
			$id = isset( $args[0] ) && $args[0] instanceof WP_Post ? $args[0]->ID : ic_get_product_id();
			if ( ic_epc_clean_body_context( $id ) !== $scope ) {
				$original( ...$args );
			}
		};
		$hook->callbacks[ $priority ][ $callback ]['function'] = $wrapper;
		$wrapped[] = array( $callback, $priority, $original, $wrapper );
	}
	foreach ( array( 'show_sku', 'show_mpn' ) as $callback ) {
		$priority = has_action( 'product_details', $callback );
		if ( false === $priority ) {
			continue;
		}
		$original = $hook->callbacks[ $priority ][ $callback ]['function'];
		$wrapper  = static function ( ...$args ) use ( $scope, $original, &$deferred ) {
			$id = isset( $args[0] ) && $args[0] instanceof WP_Post ? $args[0]->ID : ic_get_product_id();
			if ( ic_epc_clean_body_context( $id ) === $scope ) {
				$deferred[] = static function () use ( $original, $args ) {
					$original( ...$args );
				};
			} else {
				$original( ...$args );
			}
		};
		$hook->callbacks[ $priority ][ $callback ]['function'] = $wrapper;
		$wrapped[] = array( $callback, $priority, $original, $wrapper );
	}
	$tiles = static function ( $details_product ) use ( $scope ) {
		if ( $details_product instanceof WP_Post && ic_epc_clean_body_context( $details_product->ID ) === $scope ) {
			ic_epc_clean_attribute_tiles( $details_product->ID );
		}
	};
	if ( false === $price_priority ) {
		// With the native price callback absent, use the slot before native actions.
		add_action( 'product_details', $tiles, 5 );
	}
	try {
		do_action( 'product_details', $product, $single_names );
	} finally {
		if ( false === $price_priority ) {
			remove_action( 'product_details', $tiles, 5 );
		}
		foreach ( $wrapped as list( $callback, $priority, $original, $wrapper ) ) {
			if ( ( $hook->callbacks[ $priority ][ $callback ]['function'] ?? null ) === $wrapper ) {
				$hook->callbacks[ $priority ][ $callback ]['function'] = $original;
			}
		}
		$scope->summary      = false;
		$scope->measurements = array();
	}
	if ( $deferred ) {
		ob_start();
		foreach ( $deferred as $callback ) {
			$callback();
		}
		$metadata = ob_get_clean();
		if ( '' !== trim( $metadata ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native product metadata is escaped by its callbacks.
			echo '<div class="ic-clean-product-meta">' . $metadata . '</div>';
		}
	}
}

/**
 * Uses a Clean default label while preserving saved or filtered names.
 *
 * @param array  $names    Effective native labels.
 * @param string $key      Label key.
 * @param string $fallback Clean default label.
 * @return string
 */
function ic_epc_clean_single_name( $names, $key, $fallback ) {
	$defaults = default_single_names();
	if ( ( $names[ $key ] ?? '' ) !== ( $defaults[ $key ] ?? '' ) ) {
		return $names[ $key ] ?? '';
	}
	return $fallback;
}
