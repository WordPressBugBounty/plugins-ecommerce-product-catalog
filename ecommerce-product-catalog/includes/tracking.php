<?php
/**
 * Loads the plugin tracking integration.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once AL_BASE_PATH . '/includes/class-ic-epc-tracking.php';

add_action( 'admin_init', 'ic_epc_get_actions', 99 );

/**
 * Dispatches the tracking opt-in and opt-out actions from the query string.
 *
 * Only the allowlisted actions are dispatched, only for users who can manage
 * options, and only with a valid per-action nonce in `_ic_epc_nonce`. AJAX
 * requests are ignored. Every rejection returns silently.
 *
 * @return void
 */
function ic_epc_get_actions() {
	if ( wp_doing_ajax() || ! isset( $_GET['ic_epc_action'] ) ) {
		return;
	}

	$action = sanitize_key( wp_unslash( $_GET['ic_epc_action'] ) );

	if ( ! in_array( $action, array( 'opt_into_tracking', 'opt_out_of_tracking' ), true ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$nonce = isset( $_GET['_ic_epc_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_ic_epc_nonce'] ) ) : '';

	if ( ! wp_verify_nonce( $nonce, 'ic_epc_' . $action ) ) {
		return;
	}

	do_action( 'ic_epc_' . $action, array() );
}

$ic_epc_tracking = new IC_EPC_Tracking();
