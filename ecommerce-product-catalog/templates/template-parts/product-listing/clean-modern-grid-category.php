<?php
/**
 * Clean Modern Grid category card.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$category = ic_get_global( 'ic_current_product_cat' );
if ( ! $category instanceof WP_Term ) {
	return;
}
$image = wp_get_attachment_image( get_product_category_image_id( $category->term_id ), 'modern-grid-listing', false, array( 'alt' => $category->name ) );
?>
<div class="al_archive ic-clean-card category-<?php echo esc_attr( $category->term_id ); ?> <?php echo esc_attr( product_category_class( $category->term_id ) ); ?>">
	<a href="<?php echo esc_url( ic_get_category_url( $category->term_id ) ); ?>">
		<div class="ic-clean-card-media">
			<?php if ( $image ) : ?>
				<?php echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress attachment markup. ?>
			<?php else : ?>
				<img src="<?php echo esc_url( default_product_thumbnail_url() ); ?>" alt="">
			<?php endif; ?>
		</div>
		<div class="ic-clean-card-details">
			<h3 class="product-name"><?php echo esc_html( $category->name ); ?></h3>
		</div>
	</a>
</div>
