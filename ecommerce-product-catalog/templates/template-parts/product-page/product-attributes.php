<?php
/**
 * Product attributes template part.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The template to display product attributes on product page or with a shortcode
 *
 * Copy it to your theme implecode folder to edit the output: your-theme-folder-name/implecode/product-attributes.php
 *
 * @version        1.1.3
 * @package        ecommerce-product-catalog/templates/template-parts/product-page
 * @author        impleCode
 */
if ( function_exists( 'get_single_names' ) ) {
	$single_names = get_single_names();
}
$product_id = function_exists( 'ic_get_product_id' ) ? ic_get_product_id() : get_the_ID();
	$clean  = function_exists( 'ic_epc_clean_is_product_render' ) && ic_epc_clean_is_product_render( $product_id );
if ( has_product_any_attributes( $product_id ) && function_exists( 'is_ic_attribute_table_visible' ) && is_ic_attribute_table_visible( $product_id ) ) {
	$attributes_number = product_attributes_number();
	if ( ! empty( $single_names['product_features'] ) ) {
		$container_id = sanitize_title( $single_names['product_features'] );
		if ( ic_string_contains( $container_id, '%' ) ) {
			$container_id = 'product_features';
		}
	} else {
		$container_id = 'product_features';
	}
	?>
	<div id="<?php echo esc_attr( $container_id ); ?>" class="product-features">
		<?php if ( ! empty( $single_names['product_features'] ) ) { ?>
			<h3 class="catalog-header"><?php echo esc_html( $single_names['product_features'] ); ?></h3>
		<?php } ?>
		<table class="features-table">
			<?php
			for ( $i = 1; $i <= $attributes_number; $i++ ) {
				$attribute_value = get_attribute_value( $i, $product_id );
				if ( $clean && function_exists( 'ic_attribute_has_value' ) ? ic_attribute_has_value( $attribute_value ) : ! empty( $attribute_value ) ) {
					$label         = get_attribute_label( $i, $product_id );
					$display_value = apply_filters( 'ic_catalog_attr_val_display', $attribute_value, $label, $i, $product_id );
					$unit          = get_attribute_unit( $i, $product_id );
					?>
					<tr>
						<?php echo $clean ? '<th scope="row"' : '<td'; ?> class="attribute-label-single <?php echo esc_attr( sanitize_title( $label . '-label' ) ); ?>"><?php echo esc_html( $label ); ?><?php do_action( 'ic_product_attribute_label_after', $label, $i, $product_id ); ?><?php echo $clean ? "</th>\n" : "</td>\n"; ?>
						<td class="attribute-value-unit-single"><span
									class="attribute-value-single <?php echo esc_attr( sanitize_title( $label . '-value' ) ); ?> <?php echo esc_attr( sanitize_title( $display_value ) ); ?>">
									<?php
									// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prepared markup, not text: HTML assembled earlier in this scope, so escaping it here would print the tags.
									echo $display_value;
									?>
									</span>
							<span
									class="attribute-unit-single <?php echo esc_attr( sanitize_title( $label . '-unit' ) ); ?> <?php echo esc_attr( sanitize_title( $unit ) ); ?>"><?php echo esc_html( $unit ); ?></span>
						</td>
					</tr>
					<?php
				}
			}
			do_action( 'ic_attributes_table', $product_id );
			?>
		</table>
	</div>
	<?php
}
