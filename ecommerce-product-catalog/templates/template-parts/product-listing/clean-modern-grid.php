<?php
/**
 * Clean Modern Grid product card.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product  = ic_get_product_object();
$settings = get_modern_grid_settings();
$category = '';
if ( get_option( 'ic_epc_clean_show_category', 1 ) ) {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Iterates category terms in this renderer's template scope.
	foreach ( (array) ic_get_product_categories( $product->ID ) as $term ) {
		if ( $term instanceof WP_Term && '' !== trim( wp_strip_all_tags( $term->name ) ) ) {
			$category = $term->name;
			break;
		}
	}
}
?>
<div class="al_archive ic-clean-card product-<?php echo esc_attr( $product->ID ); ?> <?php echo esc_attr( product_class( $product->ID ) ); ?>">
	<?php do_action( 'modern_grid_product_start', $product->ID, $settings ); ?>
	<a href="<?php echo esc_url( $product->url() ); ?>">
		<?php
		$is_placeholder = false;
		$image_html     = ic_epc_clean_listing_image( $product, $is_placeholder );
		?>
		<div class="ic-clean-card-media ic-clean-card-media-product<?php echo $is_placeholder ? ' ic-clean-card-media-placeholder' : ''; ?>">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native filtered listing image markup.
			echo $image_html;
			?>
		</div>
		<div class="ic-clean-card-details">
			<?php if ( '' !== $category ) : ?>
				<div class="ic-clean-card-category"><?php echo esc_html( $category ); ?></div>
			<?php endif; ?>
			<h3 class="product-name"><?php echo esc_html( wp_strip_all_tags( $product->name() ) ); ?></h3>
			<?php
			do_action( 'ic_product_listing_element_inside', $product->ID, $settings );
			do_action( 'modern_grid_entry_inside', $product->ID, $settings );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native formatted listing price.
			echo $product->archive_price_html();
			?>
		</div>
	</a>
	<?php do_action( 'modern_grid_product_end', $product->ID, $settings ); ?>
</div>
