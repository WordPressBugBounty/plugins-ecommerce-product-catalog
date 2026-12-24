<?php
/**
 * Related products template part.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The template to display related products on product page or with a shortcode
 *
 * Copy it to your theme implecode folder to edit the output: your-theme-folder-name/implecode/related-products.php
 *
 * @version        1.1.2
 * @package        ecommerce-product-catalog/templates/template-parts/product-page
 * @author        impleCode
 */
$single_names      = get_single_names();
$products          = ic_get_global( 'current_related_products' ); // Comma separated related products IDs.
$related_post_type = get_current_screen_post_type();
$clean             = function_exists( 'ic_epc_clean_is_product_render' ) && ic_epc_clean_is_product_render( ic_get_product_id() );
if ( $clean ) {
	$single_names['other_categories'] = ic_epc_clean_single_name( $single_names, 'other_categories', __( 'Related products', 'ecommerce-product-catalog' ) );
}
?>
<div class="related-products<?php echo $clean ? ' ic-clean-related' : ''; ?>">
	<?php
	if ( ! empty( $single_names['other_categories'] ) ) {
		?>
		<h2 class="catalog-header"><?php echo esc_html( $single_names['other_categories'] ); ?></h2>
		<?php
	}

	echo do_shortcode( '[show_products post_type="' . $related_post_type . '" product="' . $products . '" sort="0"' . ( $clean ? ' archive_template="clean-modern-grid" per_row="3"' : '' ) . ']' );
	?>
</div>
