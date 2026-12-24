<?php
/**
 * Chosen asset registration.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

add_action( 'init', 'ic_register_legacy_chosen_assets', 9 );

/**
 * Registers the Chosen library and the alias used by legacy consumers.
 */
function ic_register_legacy_chosen_assets() {
	$script = 'ext/chosen/chosen.jquery.min.js';
	$style  = 'ext/chosen/chosen.min.css';

	wp_register_script(
		'ic-chosen-general',
		plugins_url( $script, __FILE__ ),
		array( 'jquery' ),
		(string) ic_filemtime( __DIR__ . '/' . $script, true ),
		true
	);
	wp_register_style(
		'ic-chosen-general',
		plugins_url( $style, __FILE__ ),
		array(),
		(string) ic_filemtime( __DIR__ . '/' . $style, true )
	);

	// phpcs:ignore WordPress.WP.EnqueuedResources.NoExplicitVersion -- The alias has no source URL and depends on the versioned shared handle.
	wp_register_script( 'ic_chosen', false, array( 'ic-chosen-general' ), false, true );
	// phpcs:ignore WordPress.WP.EnqueuedResources.MissingVersion -- The alias has no source URL and depends on the versioned shared handle.
	wp_register_style( 'ic_chosen', false, array( 'ic-chosen-general' ) );
}
