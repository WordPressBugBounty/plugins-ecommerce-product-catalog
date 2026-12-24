<?php
/**
 * Loads catalog feature modules.
 *
 * @package ecommerce-product-catalog/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
/**
 * Manages product includes folder
 *
 * Here all plugin includes folder is defined and managed.
 *
 * @version     1.0.0
 * @package     ecommerce-product-catalog/includes
 * @author      impleCode
 */
require_once AL_BASE_PATH . '/modules/price/index.php';
require_once AL_BASE_PATH . '/modules/attributes/index.php';
require_once AL_BASE_PATH . '/modules/shipping/index.php';
require_once AL_BASE_PATH . '/modules/sku/index.php';
require_once AL_BASE_PATH . '/modules/mpn/index.php';
$catalog_mode = ic_get_catalog_mode();
if ( ( 'store' === $catalog_mode || 'inquiry' === $catalog_mode ) && ! function_exists( 'start_quote_cart' ) && ! class_exists( 'ic_shopping_ecommerce_cart' ) ) {
	require_once AL_BASE_PATH . '/modules/cart/index.php';
	if ( 'inquiry' === $catalog_mode ) {
		require_once AL_BASE_PATH . '/modules/quote-cart/index.php';
	}
} elseif ( 'affiliate' === $catalog_mode ) {
	require_once AL_BASE_PATH . '/modules/button/index.php';
}

/**
 * Makes the built-in cart widget available when no cart module supplies it.
 *
 * @return void
 */
function ic_epc_load_cart_widget() {
	if ( ! class_exists( 'product_shopping_cart' ) ) {
		require_once AL_BASE_PATH . '/modules/cart/includes/cart-widget.php';
	}
}

add_action( 'widgets_init', 'ic_epc_load_cart_widget', 9 );
