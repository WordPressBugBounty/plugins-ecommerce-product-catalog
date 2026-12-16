<?php
/**
 * Block helper functions.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! function_exists( 'ic_blocks_context' ) ) {

	/**
	 * Gets the current block rendering context.
	 *
	 * @return array<string,int|string>
	 */
	function ic_blocks_context() {
		$context = array(
			'id'   => apply_filters( 'ic_block_context_id', get_the_ID() ),
			'type' => apply_filters( 'ic_block_context_type', get_post_type(), get_the_ID() ),
		);
		if ( empty( $context['id'] ) ) {
			$context['id'] = 0;
		}
		if ( empty( $context['type'] ) ) {
			$context['type'] = '';
		}

		return $context;
	}
}

/** Whether the Full editor and managed patterns are available. */
function ic_epc_full_layout_editor_available() {
	global $wp_version;
	$version = apply_filters( 'ic_epc_full_layout_wordpress_version', $wp_version );
	return version_compare( $version, '6.7', '>=' ) && function_exists( 'wp_post_revision_meta_keys' ) && function_exists( 'wp_restore_post_revision_meta' ) && (bool) apply_filters( 'ic_epc_full_block_edit_enabled', true );
}

/** Whether the combined native product editor is available. */
function ic_epc_full_layout_product_editor_available() {
	$settings = get_multiple_settings();
	return ic_epc_full_layout_editor_available() && 'full' === ( $settings['edit_mode'] ?? '' );
}

/** Scoped part rendering, leaving standalone blocks untouched. */
function ic_epc_full_layout_part_scope() {
	if ( IC_EPC_Full_Layout_Editor::is_previewing() || IC_EPC_Product_Layout_Admin::preview_product() || IC_EPC_Full_Layout_Renderer::instance()->uses_blocks() ) {
		return true; }
	$settings = get_multiple_settings();
	return ic_is_rendering_block() && ic_epc_full_layout_editor_available() && 'full' === $settings['edit_mode'];
}

/** Read a product's saved layered layout without creating persisted state. */
/**
 * Resolve a product layout.
 *
 * @param int   $product_id Product ID.
 * @param array $args       Resolver arguments.
 */
function ic_epc_get_product_layout( $product_id, $args = array() ) {
	return IC_EPC_Full_Layout::instance()->resolve_layout( $product_id, $args );
}
