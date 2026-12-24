<?php
/** SKU metadata and REST registration.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}
/**
 * Manages product attributes
 *
 * Here all product attributes are defined and managed.
 *
 * @version        1.0.0
 * @package        ecommerce-product-catalog/includes
 * @author        impleCode
 */
add_filter( 'admin_product_details', 'ic_sku_metabox', 10, 2 );
add_filter( 'ic_epc_ai_product_fields', 'ic_sku_ai_product_field', 10, 3 );

/**
 * Adds the AI SKU field when the SKU module is enabled.
 *
 * @param array  $fields    AI field definitions.
 * @param string $post_type Product post type.
 * @param object $taxonomy  EPC AI integration context.
 *
 * @return array
 */
function ic_sku_ai_product_field( $fields, $post_type, $taxonomy ) {
	if ( ! class_exists( 'IC_Product_Details' ) || ! IC_Product_Details::is_ai_product_post_type( $post_type ) || ! is_ic_sku_enabled() ) {
		return $fields;
	}

	$single_names  = get_single_names();
	$fields['sku'] = array(
		'type'              => 'meta',
		'label'             => ! empty( $single_names['product_sku'] ) ? $single_names['product_sku'] : __( 'SKU', 'ecommerce-product-catalog' ),
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This declaration binds SKU to its established product meta key.
		'meta_key'          => '_sku',
		'form_field'        => '_sku',
		'input_selector'    => '[name="_sku"]',
		'enhancement_mode'  => 'preserve',
		'default_enabled'   => true,
		'source_identifier' => 'sku',
	);

	return $fields;
}

/**
 * Adds attributes meatbox
 *
 * @param string      $product_details Existing markup.
 * @param int         $product_id Product ID.
 * @param string      $field_name Field name.
 * @param string|null $sku SKU value.
 * @return string
 */
function ic_sku_metabox( $product_details, $product_id, $field_name = '_sku', $sku = null ) {
	if ( is_ic_sku_enabled() ) {
		if ( null === $sku ) {
			$sku = get_product_sku( $product_id );
		}
		$single_names     = get_single_names();
		$product_details .= apply_filters( 'admin_sku_table', '<table><tr><td class="label-column">' . str_replace( ':', '', $single_names['product_sku'] ) . ':</td><td class="sku-column"><input type="text" name="' . $field_name . '" value="' . $sku . '" class="widefat" /></td></tr></table>', $product_id );
	}

	return $product_details;
}

add_filter( 'product_meta_save', 'ic_save_product_sku', 1 );

/**
 * Saves product attributes
 *
 * @param array $product_meta Product metadata.
 *
 * @return type
 */
function ic_save_product_sku( $product_meta ) {
	// The enclosing product writer verifies the nonce and edit capability.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Enclosing product writer verifies nonce/capability; value is immediately unslashed and normalized.
	$product_meta['_sku'] = isset( $_POST['_sku'] ) ? wp_slash( ic_normalize_product_sku( wp_unslash( $_POST['_sku'] ) ) ) : '';

	return $product_meta;
}

/** Normalize the established identifier text on an unslashed boundary.
 *
 * @param mixed $value Candidate value.
 * @return string
 */
function ic_normalize_product_sku( $value ) {
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

add_action( 'ic_register_post_meta', 'ic_register_sku_rest_meta' );
/** Register only the public key's edit-context scalar value.
 *
 * @param string $type Post type.
 * @return void
 */
function ic_register_sku_rest_meta( $type ) {
		register_post_meta(
			$type,
			'_sku',
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => 'ic_normalize_product_sku',
				'auth_callback'     => array( 'IC_EPC_Full_Layout_Data', 'authorize_meta' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'edit' ),
					),
				),
			)
		);
}
