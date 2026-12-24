<?php
/**
 * Product size template part.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The template to display product size on product page or with a shortcode
 *
 * Copy it to your theme implecode folder to edit the output: your-theme-folder-name/implecode/product-size.php
 *
 * @version        1.1.2
 * @package        ecommerce-product-catalog/templates/template-parts/product-page
 * @author        impleCode
 */
$product_id = ic_get_product_id();
$size       = ic_get_product_size( $product_id );
$clean      = function_exists( 'ic_epc_clean_body_context' ) ? ic_epc_clean_body_context( $product_id ) : null;
if ( is_ic_attributes_size_enabled() && ! empty( $size ) && is_string( $size ) ) {
	?>

	<table class="size-table">
		<tr>
			<td><?php echo esc_html( ic_attributes_get_size_label() ); ?><?php if ( empty( $clean->measuring ) ) : // phpcs:ignore Squiz.ControlStructures.ControlSignature.NewlineAfterOpenBrace -- Keep adjacent PHP tags to preserve exact legacy output. ?>:<?php endif; ?></td>
			<td class="size-value"><?php echo $size; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already escaped. ?></td>
		</tr>
	</table>

	<?php
}
