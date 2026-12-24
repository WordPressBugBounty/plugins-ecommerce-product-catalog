<?php
/**
 * Product price template part.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The template to display product price on product page or with a shortcode
 *
 * Copy it to your theme implecode folder to edit the output: your-theme-folder-name/implecode/product-price.php
 *
 * @version        1.1.2
 * @package        ecommerce-product-catalog/templates/template-parts/product-page
 * @author        impleCode
 */
$product_id = function_exists( 'ic_get_product_id' ) ? ic_get_product_id() : get_the_ID();
do_action( 'begin_product-price.php', $product_id );
if ( function_exists( 'get_single_names' ) ) {
	$single_names = get_single_names();
}
$raw_price = product_price( $product_id );
$price     = price_format( $raw_price );
if ( ! empty( $price ) || '' !== $raw_price ) {
	$class = 'price-value price-value-' . $product_id;
	if ( function_exists( 'design_schemes' ) ) {
		$class .= ' ' . design_schemes( null, 0 );
	}
	$container_class = apply_filters( 'ic_price_container_class', 'price-container', $product_id );
	$container_attr  = apply_filters( 'ic_price_container_attr', '', $product_id );
	?>
	<div class="<?php echo esc_attr( $container_class ); ?>"
	<?php
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prepared markup, not text: HTML assembled earlier in this scope, so escaping it here would print the tags.
	echo $container_attr;
	?>
	>
		<?php do_action( 'before_price_table', $product_id ); ?>
		<table class="price-table">
			<?php do_action( 'price_table_start', $product_id ); ?>
			<tr>
				<?php if ( ! empty( $single_names['product_price'] ) ) { ?>
					<td class="price-label"><?php echo esc_html( $single_names['product_price'] ); ?></td>
				<?php } ?>
				<td class="<?php echo esc_attr( $class ); ?>">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prepared markup, not text: the return value of the 'ic_product_page_price_display' filter, which extensions and themes legitimately use to inject their own HTML.
					echo apply_filters( 'ic_product_page_price_display', $price, $product_id );
					?>
				</td>
			</tr>
			<?php
			if ( function_exists( 'ic_epc_clean_summary_tiles_pending' ) && ic_epc_clean_summary_tiles_pending( $product_id ) ) {
				ob_start();
				ic_epc_clean_attribute_tiles( $product_id );
				$tiles = ob_get_clean();
				if ( '' !== $tiles ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Tiles are escaped during assembly.
					echo '<tr class="ic-clean-price-tiles"><td colspan="2">' . $tiles . '</td></tr>';
				}
			}
			do_action( 'price_table', $product_id );
			?>
		</table>
		<?php
		do_action( 'after_price_table', $product_id )
		?>
	</div>
	<?php
}
