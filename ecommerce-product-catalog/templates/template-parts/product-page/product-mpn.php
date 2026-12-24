<?php
/**
 * Product MPN template part.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The template to display product SKU on product page or with a shortcode
 *
 * Copy it to your theme implecode folder to edit the output: your-theme-folder-name/implecode/product-mpn.php
 *
 * @version     1.1.2
 * @package     ecommerce-product-catalog/templates/template-parts/product-page
 * @author      impleCode
 */
$product_id   = ic_get_product_id();
$single_names = get_single_names();
$mpn_value    = get_product_mpn( $product_id );
$label        = $single_names['product_mpn'];
if ( function_exists( 'ic_epc_clean_is_product_render' ) && ic_epc_clean_is_product_render( $product_id ) ) {
	$label = rtrim( rtrim( (string) $label ), ':' );
}
if ( is_ic_mpn_enabled() && ! empty( $mpn_value ) ) {
	?>

	<table class="mpn-table">
		<tr>
			<td><?php echo esc_html( $label ); ?></td>
			<td class="mpn-value"><?php echo esc_html( $mpn_value ); ?></td>
		</tr>
	</table>

	<?php
}
