<?php
/**
 * Clean Formatted body for the built-in classic product shell.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

ic_epc_clean_enqueue_assets();
ic_epc_clean_body_context( $product_id, 'push' );
$details_class = product_gallery_enabled( $single_options['enable_product_gallery'], $single_options['enable_product_gallery_only_when_exist'], $product );
try {
	?>
	<div class="ic-clean-single ic-clean-mode-<?php echo esc_attr( ic_get_catalog_mode() . ' ' . design_schemes( 'box', 0 ) ); ?>">
		<div id="product_details_container" class="ic-clean-product-layout <?php echo esc_attr( $details_class ); ?>">
			<?php
			ob_start();
			do_action( 'before_product_details', $product_id, $single_options );
			$media = ob_get_clean();
			if ( '' !== trim( $media ) ) :
				?>
				<div class="ic-clean-product-media">
					<?php echo $media; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native gallery and extension action markup. ?>
				</div>
			<?php endif; ?>
			<div id="product_details" class="product-details <?php echo esc_attr( $details_class ); ?>">
				<?php
				$clean_shell = ic_epc_clean_shell_context( $product_id );
				if ( $clean_shell && $clean_shell->breadcrumbs ) {
					add_product_breadcrumbs();
				}
				if ( $clean_shell && $clean_shell->name ) {
					add_product_name( $product_id );
				}
				ic_epc_clean_product_details( $product, $single_names );
				?>
			</div>
			<?php do_action( 'product_details_container_end', $product, $single_names ); ?>
		</div>
		<?php
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- edit_products is registered by the catalog capability helper.
		if ( current_user_can( 'edit_products' ) ) {
			do_action( 'ic_product_admin_actions', $product );
		}
		ob_start();
		do_action( 'after_product_details', $product, $single_names );
		$after_product_details = ob_get_clean();
		if ( '' !== trim( $after_product_details ) ) :
			?>
			<div id="after-product-details" class="after-product-details ic-clean-sections" data-description="<?php /* phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Intentional fallback for an optional localized tab label. */ echo esc_attr( ic_epc_clean_single_name( $single_names, 'product_description', __( 'Description', 'ecommerce-product-catalog' ) ) ?: __( 'Description', 'ecommerce-product-catalog' ) ); ?>" data-specifications="<?php /* phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Intentional fallback for an optional localized tab label. */ echo esc_attr( ic_epc_clean_single_name( $single_names, 'product_features', __( 'Specifications', 'ecommerce-product-catalog' ) ) ?: __( 'Specifications', 'ecommerce-product-catalog' ) ); ?>">
				<?php echo $after_product_details; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native action output is escaped by callbacks. ?>
			</div>
			<?php
		endif;
		do_action( 'after_after_product_details', $product, $single_names );
		?>
		<div class="after-product-description">
			<?php do_action( 'single_product_end', $product, $single_names, $current_taxonomy ); ?>
		</div>
	</div>
	<?php
} finally {
	ic_epc_clean_body_context( $product_id, 'pop' );
}
