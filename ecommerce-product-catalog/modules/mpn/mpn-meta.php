<?php
/** MPN metadata and REST registration.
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
add_filter( 'admin_product_details', 'ic_mpn_metabox', 10, 2 );
add_filter( 'ic_epc_ai_product_fields', 'ic_mpn_ai_product_field', 10, 3 );

/**
 * Adds the AI MPN field when the MPN module is enabled.
 *
 * @param array  $fields    AI field definitions.
 * @param string $post_type Product post type.
 * @param object $taxonomy  EPC AI integration context.
 *
 * @return array
 */
function ic_mpn_ai_product_field( $fields, $post_type, $taxonomy ) {
	if ( ! class_exists( 'IC_Product_Details' ) || ! IC_Product_Details::is_ai_product_post_type( $post_type ) || ! is_ic_mpn_enabled() ) {
		return $fields;
	}

	$fields['mpn'] = array(
		'type'              => 'meta',
		'label'             => __( 'MPN', 'ecommerce-product-catalog' ),
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This declaration binds MPN to its established product meta key.
		'meta_key'          => '_mpn',
		'form_field'        => '_mpn',
		'input_selector'    => '[name="_mpn"]',
		'enhancement_mode'  => 'preserve',
		'default_enabled'   => true,
		'source_fillable'   => true,
		'source_value_kind' => 'text',
		'source_identifier' => 'mpn',
		'source_label'      => 'MPN',
	);

	return $fields;
}

/**
 * Adds attributes meatbox
 *
 * @param string      $product_details Existing markup.
 * @param int         $product_id Product ID.
 * @param string      $field_name Field name.
 * @param string|null $mpn MPN value.
 * @return string
 */
function ic_mpn_metabox( $product_details, $product_id, $field_name = '_mpn', $mpn = null ) {
	if ( is_ic_mpn_enabled() ) {
		if ( null === $mpn ) {
			$mpn = get_product_mpn( $product_id );
		}
		$single_names     = get_single_names();
		$product_details .= apply_filters( 'admin_mpn_table', '<table><tr><td class="label-column">' . str_replace( ':', '', $single_names['product_mpn'] ) . ':</td><td class="mpn-column"><input type="text" name="' . $field_name . '" value="' . $mpn . '" class="widefat" /></td></tr></table>', $product_id );
	}

	return $product_details;
}

add_filter( 'product_meta_save', 'ic_save_product_mpn', 1 );

/**
 * Saves product attributes
 *
 * @param array $product_meta Product metadata.
 *
 * @return type
 */
function ic_save_product_mpn( $product_meta ) {
	// The enclosing product writer verifies the nonce and edit capability.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Enclosing product writer verifies nonce/capability; value is immediately unslashed and normalized.
	$product_meta['_mpn'] = isset( $_POST['_mpn'] ) ? wp_slash( ic_normalize_product_mpn( wp_unslash( $_POST['_mpn'] ) ) ) : '';

	return $product_meta;
}

/** Normalize the established identifier text on an unslashed boundary.
 *
 * @param mixed $value Candidate value.
 * @return string
 */
function ic_normalize_product_mpn( $value ) {
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

add_action( 'ic_register_post_meta', 'ic_register_mpn_rest_meta' );
/** Register only the public key's edit-context scalar value.
 *
 * @param string $type Post type.
 * @return void
 */
function ic_register_mpn_rest_meta( $type ) {
		register_post_meta(
			$type,
			'_mpn',
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => 'ic_normalize_product_mpn',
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
