<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Manages license functions
 *
 * Here all plugin functions are defined and managed.
 *
 * @version        1.0.0
 * @package        implecode-digital-customers/functions
 * @author        Norbert Dreszer
 */
function ic_get_user_urls( $customer_id, $meta_name ) {
	$customer_urls = get_user_meta( $customer_id, $meta_name, true );
	$customer_urls = explode( ',', $customer_urls );
	$urls          = '';
	foreach ( $customer_urls as $url ) {
		$urls .= '<a href="' . get_edit_post_link( $url ) . '">' . $url . '</a>';
	}

	return $urls;
}

function ic_get_customer_url( $customer_id, $anchor = null ) {
	if ( empty( $anchor ) && ! empty( $customer_id ) ) {
		$user_info = get_userdata( $customer_id );
		if ( ! empty( $user_info->user_login ) ) {
			$anchor = $user_info->user_login;
		} else {
			$anchor = '';
		}
	}
	if ( ! empty( $customer_id ) ) {
		$customer_url = '<a href="' . admin_url( 'user-edit.php?user_id=' . $customer_id, 'http' ) . '">' . $anchor . '</a>';
	} else {
		$customer_url = $anchor;
	}

	return $customer_url;
}

add_action( 'digital-order-summary', 'ic_show_customer_url', 10, 1 );

function ic_show_customer_url( $content_id ) {
	$customer_id = get_post_meta( $content_id, '_customer_id', true );
	if ( ! empty( $customer_id ) ) {
			echo '<label>' . esc_html__( 'Customer Login', 'ecommerce-product-catalog' ) . '</label>';
			echo '<div class="license-detail">' . esc_url( ic_get_customer_url( $customer_id ) ) . '</div>';
	}
}


if ( ! function_exists( 'ic_get_customer_id_from_email' ) ) {
	/**
	 * Resolves a customer user ID from an address.
	 *
	 * The address is looked up as an email first, which is what the function name
	 * promises and the only lookup that works when a customer's WordPress login
	 * differs from the email used on their order. The historical username_exists()
	 * lookup is kept as a fallback so no install that resolves today stops
	 * resolving; where login equals email both lookups return the same user.
	 *
	 * @param string $email Customer email address.
	 *
	 * @return int|false Customer user ID or false when no user matches.
	 */
	function ic_get_customer_id_from_email( $email ) {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			return $user->ID;
		}
		$customer_id = username_exists( $email );

		return ! empty( $customer_id ) ? $customer_id : false;
	}
}

function ic_get_customer_id_from_order_id( $order_id ) {
	$payment_details = ic_get_order_payment_details( $order_id );

	return ic_get_customer_id_from_email( $payment_details['shipping_email'] );
}

if ( ! function_exists( 'ic_get_logged_customer_id' ) ) {
	function ic_get_logged_customer_id() {
		$id = get_current_user_id();

		return $id;
	}
}

function ic_get_customer_fields() {
	return apply_filters(
		'ic_customer_fields',
		array(
			'name'  => __( 'Name', 'ecommerce-product-catalog' ),
			'email' => __( 'Email', 'ecommerce-product-catalog' ),
			'phone' => __( 'Phone', 'ecommerce-product-catalog' ),
		)
	);
}

add_shortcode( 'customer_info', 'ic_customer_data_shortcode' );

function ic_customer_data_shortcode( $atts ) {
	$available_args = array(
		'order_id' => '',
	);
	$args           = shortcode_atts( $available_args, $atts );
	$order_id       = intval( $args['order_id'] );
	$user_data      = ic_get_customer_data( true, $order_id );
	if ( empty( $user_data ) ) {
		return;
	}
	$p              = ic_email_paragraph( 'margin-bottom:0;' );
	$p_line         = ic_email_paragraph( 'margin:0;padding-left: 15px;' );
	$ep             = ic_email_paragraph_end();
	$user_data_html = $p . __( 'Customer', 'ecommerce-product-catalog' ) . ':' . $ep;
	foreach ( $user_data as $data_label => $data_value ) {
		$user_data_html .= $p_line . $data_label . ': ' . $data_value . $ep;
	}

	return $user_data_html;
}

if ( ! function_exists( 'ic_customers_created_in_request' ) ) {
	/**
	 * Tells whether the account was created earlier in this request.
	 *
	 * @param int $customer_id Account ID.
	 *
	 * @return bool
	 */
	function ic_customers_created_in_request( $customer_id ) {
		$created = ic_get_global( 'ic_new_customer_data' );
		if ( empty( $customer_id ) || ! is_array( $created ) || empty( $created['user_login'] ) ) {
			return false;
		}

		return (int) username_exists( $created['user_login'] ) === (int) $customer_id;
	}
}

if ( ! function_exists( 'ic_customers_order_account_source' ) ) {
	/**
	 * Returns who submitted an order and which account the order created.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return array Keys version, user, created and data; empty for an order without the marker.
	 */
	function ic_customers_order_account_source( $order_id ) {
		$marker = empty( $order_id ) ? '' : get_post_meta( $order_id, '_ic_customer_account_source', true );
		if ( ! is_array( $marker ) || ! isset( $marker['version'], $marker['user'], $marker['created'] ) ) {
			return array();
		}

		return array(
			'version' => (int) $marker['version'],
			'user'    => absint( $marker['user'] ),
			'created' => absint( $marker['created'] ),
			'data'    => isset( $marker['data'] ) && is_string( $marker['data'] ) ? $marker['data'] : '',
		);
	}
}

if ( ! function_exists( 'ic_customers_mark_order_account_source' ) ) {
	/**
	 * Stores who submitted an order and which account the order created.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $changes  Marker values to change.
	 *
	 * @return void
	 */
	function ic_customers_mark_order_account_source( $order_id, $changes ) {
		if ( empty( $order_id ) || is_wp_error( $order_id ) ) {
			return;
		}
		$marker = array_merge(
			array(
				'version' => 1,
				'user'    => 0,
				'created' => 0,
				'data'    => '',
			),
			ic_customers_order_account_source( $order_id ),
			$changes
		);
		update_post_meta( $order_id, '_ic_customer_account_source', $marker );
	}
}

if ( ! function_exists( 'ic_customers_order_owns_account' ) ) {
	/**
	 * Tells whether the order created the account and is still its only order.
	 *
	 * @param int $customer_id Account ID.
	 * @param int $order_id    Order ID.
	 *
	 * @return bool
	 */
	function ic_customers_order_owns_account( $customer_id, $order_id ) {
		$customer_id     = absint( $customer_id );
		$order_id        = absint( $order_id );
		$user            = get_userdata( $customer_id );
		$order           = get_post( $order_id );
		$transaction_ids = (string) get_user_meta( $customer_id, 'transaction_ids', true );
		if ( empty( $user ) || empty( $order ) ) {
			return false;
		}
		$marker = ic_customers_order_account_source( $order_id );
		if ( ! empty( $marker ) ) {
			if ( $marker['created'] !== $customer_id ) {
				return false;
			}
		} else {
			// An account that existed before its first order gets a leading comma here.
			if ( (string) $order_id !== $transaction_ids || absint( get_post_meta( $order_id, '_customer_id', true ) ) !== $customer_id ) {
				return false;
			}
			$ordered    = strtotime( $order->post_date_gmt . ' UTC' );
			$registered = strtotime( $user->user_registered . ' UTC' );
			if ( empty( $ordered ) || empty( $registered ) || $registered < $ordered || $registered - $ordered > MINUTE_IN_SECONDS ) {
				return false;
			}
		}
		if ( array_diff( array_filter( array_map( 'absint', explode( ',', $transaction_ids ) ) ), array( $order_id ) ) ) {
			return false;
		}
		$orders = get_posts(
			array(
				'post_type'      => 'al_digital_orders',
				'post_status'    => array_values( get_post_stati() ),
				'fields'         => 'ids',
				'posts_per_page' => 2,
				'meta_key'       => '_customer_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded to two IDs of one account.
				'meta_value'     => (string) $customer_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded to two IDs of one account.
			)
		);

		return ! array_diff( array_map( 'absint', $orders ), array( $order_id ) );
	}
}

if ( ! function_exists( 'ic_customers_account_field_untouched' ) ) {
	/**
	 * Tells whether nobody changed an account field since the order that created the account filled it.
	 *
	 * @param int    $customer_id Account ID.
	 * @param string $field       Field: data, name or phone.
	 * @param array  $marker      Marker of the order, empty when it has none.
	 *
	 * @return bool
	 */
	function ic_customers_account_field_untouched( $customer_id, $field, $marker ) {
		if ( 'data' === $field ) {
			$data = get_user_meta( $customer_id, '_customer_data', true );
			if ( ! empty( $marker['data'] ) ) {
				return hash_equals( $marker['data'], wp_hash( maybe_serialize( $data ) ) );
			}

			return empty( $data );
		}
		if ( 'phone' === $field ) {
			return '' === (string) get_user_meta( $customer_id, '_phone', true );
		}
		$user = get_userdata( $customer_id );

		return 'name' === $field && ! empty( $user ) && in_array( $user->display_name, array( '', $user->user_login, $user->user_email ), true );
	}
}

if ( ! function_exists( 'ic_customers_order_from_this_session' ) ) {
	/**
	 * Tells whether the visitor's own session submitted the order.
	 *
	 * Both values are stored by the server. The reference alone proves nothing: another visitor can use it first.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return bool
	 */
	function ic_customers_order_from_this_session( $order_id ) {
		$session   = function_exists( 'get_product_catalog_session' ) ? get_product_catalog_session() : array();
		$reference = (string) get_post_meta( $order_id, '_order_id', true );
		if ( '' === $reference || ! isset( $session['trans_id'], $session['latest_order_id'] ) || ! is_scalar( $session['trans_id'] ) || ! is_scalar( $session['latest_order_id'] ) ) {
			return false;
		}

		return hash_equals( $reference, (string) $session['trans_id'] ) && absint( $session['latest_order_id'] ) === absint( $order_id );
	}
}

if ( ! function_exists( 'ic_customers_is_manual_order_save' ) ) {
	/**
	 * Tells whether staff is saving an order that was entered in the admin.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return bool
	 */
	function ic_customers_is_manual_order_save( $order_id ) {
		return ! empty( $order_id ) && is_admin()
			&& (string) get_post_meta( $order_id, '_order_id', true ) === (string) $order_id
			&& current_user_can( 'edit_digital_order', $order_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Capability of the orders post type.
	}
}

if ( ! function_exists( 'ic_customers_may_update_account' ) ) {
	/**
	 * Decides whether checkout data may be written to a customer account.
	 *
	 * An account that existed before the checkout changes only when its owner was signed in.
	 *
	 * @param int    $customer_id Account ID.
	 * @param int    $order_id    Order the data comes from, 0 when there is none.
	 * @param string $field       Field: data, name or phone.
	 *
	 * @return bool
	 */
	function ic_customers_may_update_account( $customer_id, $order_id = 0, $field = 'data' ) {
		$customer_id = is_scalar( $customer_id ) ? absint( $customer_id ) : 0;
		$order_id    = is_scalar( $order_id ) ? absint( $order_id ) : 0;
		if ( empty( $customer_id ) || ! get_userdata( $customer_id ) ) {
			return false;
		}
		$marker = ic_customers_order_account_source( $order_id );
		if ( ic_customers_created_in_request( $customer_id ) ) {
			$allowed = true;
		} elseif ( empty( $order_id ) ) {
			$allowed = get_current_user_id() === $customer_id;
		} elseif ( ! empty( $marker ) && $marker['user'] === $customer_id ) {
			$allowed = true;
		} elseif ( ic_customers_account_field_untouched( $customer_id, $field, $marker ) && ic_customers_order_owns_account( $customer_id, $order_id ) ) {
			$allowed = true;
		} else {
			// Never for a marked order: a visitor can choose a reference equal to the order ID.
			$allowed = empty( $marker ) && ic_customers_is_manual_order_save( $order_id );
		}

		/**
		 * Filters whether checkout data may be written to a customer account.
		 *
		 * @param bool   $allowed     Whether the write is allowed.
		 * @param int    $customer_id Account ID.
		 * @param int    $order_id    Order ID, 0 when there is none.
		 * @param array  $marker      Marker of the order, empty when it has none.
		 * @param string $field       Field: data, name or phone.
		 */
		return (bool) apply_filters( 'ic_customers_may_update_account', $allowed, $customer_id, $order_id, $marker, $field );
	}
}

if ( ! function_exists( 'ic_customers_may_show_account_value' ) ) {
	/**
	 * Decides whether a value of the account may be shown for an order that has no typed value.
	 *
	 * @param int    $customer_id Account ID.
	 * @param int    $order_id    Order ID, 0 when there is none.
	 * @param string $field       Field: name, email or phone.
	 *
	 * @return bool
	 */
	function ic_customers_may_show_account_value( $customer_id, $order_id, $field ) {
		$customer_id = absint( $customer_id );
		$order_id    = absint( $order_id );
		$marker      = ic_customers_order_account_source( $order_id );
		$show        = empty( $marker )
			|| get_current_user_id() === $customer_id
			|| ( is_admin() && ! wp_doing_ajax() && current_user_can( 'edit_digital_orders' ) ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Capability of the orders post type.
			|| ic_customers_may_update_account( $customer_id, $order_id, $field );

		/**
		 * Filters whether a value of the account may be shown for an order.
		 *
		 * @param bool   $show        Whether the account value is shown.
		 * @param int    $customer_id Account ID.
		 * @param int    $order_id    Order ID, 0 when there is none.
		 * @param string $field       Field: name, email or phone.
		 * @param array  $marker      Marker of the order, empty when it has none.
		 */
		return (bool) apply_filters( 'ic_customers_show_account_value', $show, $customer_id, $order_id, $field, $marker );
	}
}

if ( ! function_exists( 'ic_customers_payment_order_id' ) ) {
	/**
	 * Remembers the payment being confirmed and returns its order.
	 *
	 * @param string|null $trans_id Payment reference to remember, an empty string to forget it.
	 *
	 * @return int Order ID, 0 when there is none.
	 */
	function ic_customers_payment_order_id( $trans_id = null ) {
		static $reference = '';
		if ( null !== $trans_id ) {
			$reference = is_scalar( $trans_id ) ? (string) $trans_id : '';
		}

		return '' !== $reference && function_exists( 'ic_order_exists' ) ? absint( ic_order_exists( $reference ) ) : 0;
	}
}

if ( ! function_exists( 'ic_customers_order_typed_value' ) ) {
	/**
	 * Returns the name, email or phone typed for an order.
	 *
	 * @param string $field    Field: name, email or phone.
	 * @param int    $order_id Order ID.
	 *
	 * @return string
	 */
	function ic_customers_order_typed_value( $field, $order_id ) {
		if ( empty( $order_id ) || ! function_exists( 'ic_get_order_payment_details' ) ) {
			return '';
		}
		$details = ic_get_order_payment_details( $order_id );
		if ( 'email' === $field ) {
			$keys = array( 'customer_email', 'shipping_email', 'email' );
		} else {
			$pre_name = get_post_meta( $order_id, '_pre_name', true );
			$prefixes = is_string( $pre_name ) && '' !== $pre_name ? array( $pre_name ) : array( 'cart_', 'quote_cart_', 'order_form_' );
			$keys     = array( 'customer_' . $field );
			foreach ( $prefixes as $prefix ) {
				$keys[] = $prefix . $field;
			}
			$keys[] = $field;
			if ( 'name' === $field ) {
				$keys[] = 'billing_name';
			}
		}
		foreach ( $keys as $key ) {
			if ( ! empty( $details[ $key ] ) && is_scalar( $details[ $key ] ) ) {
				$value = 'email' === $field ? sanitize_email( $details[ $key ] ) : sanitize_text_field( $details[ $key ] );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}
}

if ( ! function_exists( 'ic_customers_rendered_account' ) ) {
	/**
	 * Resolves the account and the order that a customer value is rendered for.
	 *
	 * A signed-out visitor without an order gets the account of the payment being confirmed;
	 * then the order of that payment decides what may be shown.
	 *
	 * @param int|null $customer_id Account ID passed by the caller.
	 * @param int|null $order_id    Order ID passed by the caller.
	 *
	 * @return array Account ID, order ID and whether the account may be shown without an order.
	 */
	function ic_customers_rendered_account( $customer_id, $order_id ) {
		$known       = true;
		$order_id    = absint( $order_id );
		$customer_id = empty( $customer_id ) ? ic_get_logged_customer_id() : $customer_id;
		if ( empty( $customer_id ) ) {
			$payment_order = empty( $order_id ) ? ic_customers_payment_order_id() : $order_id;
			$customer_id   = function_exists( 'ic_get_active_order_customer_id' ) ? ic_get_active_order_customer_id() : 0;
			$payment_email = isset( $GLOBALS['verify_payment']['payment_details']['shipping_email'] ) ? $GLOBALS['verify_payment']['payment_details']['shipping_email'] : '';
			$from_payment  = is_email( $payment_email ) && (int) ic_get_customer_id_from_email( $payment_email ) === (int) $customer_id;
			if ( empty( $customer_id ) || $from_payment ) {
				$order_id = $payment_order;
				$known    = ! empty( $order_id );
			}
		}

		return array( absint( $customer_id ), $order_id, $known );
	}
}

function ic_get_customer_data( $labels = false, $order_id = null, $customer_id = '' ) {
	$fields    = ic_get_customer_fields();
	$user_data = array();
	if ( empty( $customer_id ) && ! empty( $order_id ) ) {
		$customer_id = get_post_meta( $order_id, '_customer_id', true );
	}
	foreach ( $fields as $name => $label ) {
		$value = '';
		if ( $name === 'name' ) {
			$value = ic_digital_customer_name( $customer_id, $order_id );
		} elseif ( $name === 'email' ) {
			$value = ic_get_digital_customer_email( $customer_id, $order_id );
		} elseif ( $name === 'phone' ) {
			$value = ic_digital_customer_phone( $customer_id, $order_id );
		}
		if ( ! empty( $value ) ) {
			if ( $labels ) {
				$user_data[ $label ] = $value;
			} else {
				$user_data[ $name ] = $value;
			}
		}
	}

	return $user_data;
}

function ic_get_digital_customer_email( $customer_id = null, $order_id = null ) {
	if ( ! is_user_logged_in() ) {
		$not_logged_email = sanitize_email( apply_filters( 'ic_not_logged_in_user_email', '' ) );
		if ( ! empty( $not_logged_email ) ) {
			return $not_logged_email;
		}
	}

	list( $customer_id, $shown_order_id, $known ) = ic_customers_rendered_account( $customer_id, $order_id );
	if ( ! empty( $customer_id ) ) {
		$customer_data = get_userdata( $customer_id );
		if ( ! empty( $customer_data ) && $known && ic_customers_may_show_account_value( $customer_id, $shown_order_id, 'email' ) ) {
			return $customer_data->user_email;
		}

		return ic_customers_order_typed_value( 'email', $shown_order_id );
	}

	return do_shortcode( '[form_field name="customer_email" order_id="' . $order_id . '"]' );
}

function ic_digital_customer_name( $customer_id = null, $order_id = null ) {
	if ( ! is_user_logged_in() ) {
		$not_logged_name = sanitize_text_field( apply_filters( 'ic_not_logged_in_user_name', '' ) );
		if ( ! empty( $not_logged_name ) ) {
			return $not_logged_name;
		}
	}
	$active_name = do_shortcode( '[form_field name="customer_name" order_id="' . $order_id . '"]' );

	list( $customer_id, $shown_order_id, $known ) = ic_customers_rendered_account( $customer_id, $order_id );

	$customer_data = empty( $customer_id ) ? false : get_userdata( $customer_id );
	if ( ! empty( $active_name ) ) {
		if ( ! empty( $customer_data ) && $customer_data->display_name !== $active_name && ic_customers_may_update_account( $customer_id, $order_id, 'name' ) ) {
			wp_update_user(
				array(
					'ID'           => $customer_id,
					'display_name' => $active_name,
				)
			);
		}

		return sanitize_text_field( $active_name );
	}
	$typed_name = ic_customers_order_typed_value( 'name', $shown_order_id );
	if ( '' !== $typed_name ) {
		return $typed_name;
	}
	if ( ! empty( $customer_data ) && $known && ic_customers_may_show_account_value( $customer_id, $shown_order_id, 'name' ) ) {
		return $customer_data->display_name;
	}

	return '';
}

function ic_digital_customer_phone( $customer_id = null, $order_id = null ) {
	$active_phone   = do_shortcode( '[form_field name="customer_phone" order_id="' . $order_id . '"]' );
	$shown_order_id = absint( $order_id );
	if ( is_user_logged_in() || ! empty( $customer_id ) ) {
		if ( empty( $customer_id ) ) {
			$customer_id = get_current_user_id();
		}
		if ( ! empty( $active_phone ) && get_user_meta( $customer_id, '_phone', true ) !== $active_phone && ic_customers_may_update_account( $customer_id, $order_id, 'phone' ) ) {
			update_user_meta( $customer_id, '_phone', $active_phone );
		}
	} else {
		$phone = apply_filters( 'ic_not_logged_in_user_phone', false );
		if ( ! empty( $phone ) ) {
			return $phone;
		}
		$shown_order_id = empty( $shown_order_id ) ? ic_customers_payment_order_id() : $shown_order_id;
	}
	if ( ! empty( $active_phone ) ) {
		return sanitize_text_field( $active_phone );
	}
	$typed_phone = ic_customers_order_typed_value( 'phone', $shown_order_id );
	if ( '' !== $typed_phone || empty( $customer_id ) ) {
		return $typed_phone;
	}

	return ic_customers_may_show_account_value( $customer_id, $shown_order_id, 'phone' ) ? get_user_meta( $customer_id, '_phone', true ) : '';
}

function ic_get_digital_customer_login( $customer_id = null ) {
	if ( empty( $customer_id ) ) {
		$customer_id = ic_get_logged_customer_id();
	}
	if ( ! empty( $customer_id ) ) {
		$customer_data = get_userdata( $customer_id );

		return $customer_data->user_login;
	}

	return '';
}

if ( ! function_exists( 'get_ic_roles' ) ) {

	function get_ic_roles( $user_id ) {
		$ic_roles = get_user_meta( $user_id, '_ic_roles', true );
		if ( empty( $ic_roles ) ) {
			$ic_roles = array();
		}

		return $ic_roles;
	}

}

if ( ! function_exists( 'add_ic_role' ) ) {

	function add_ic_role( $user_id, $role_name ) {
		$ic_roles = get_ic_roles( $user_id );
		if ( ! empty( $role_name ) ) {
			$ic_roles[] = $role_name;
			update_user_meta( $user_id, '_ic_roles', $ic_roles );
		}

		return $ic_roles;
	}

}

if ( ! function_exists( 'ic_get_login_redirect_url' ) ) {
	function ic_get_login_redirect_url( $customer_id = null, $current_redirect = '' ) {
		if ( function_exists( 'ic_customer_panel_panel_url' ) ) {
			$url = ic_customer_panel_panel_url();
			if ( empty( $customer_id ) ) {
				$customer_id = ic_get_logged_customer_id();
			}
			if ( ! empty( $customer_id ) ) {
				$orders = ic_get_customer_orders( $customer_id );

				if ( empty( $orders ) ) {
					$url = product_listing_url();
				}
			}
		} else {
			$url = product_listing_url();
		}
		$is_shopping_checkout = function_exists( 'is_ic_shopping_cart' ) &&
			function_exists( 'is_ic_shopping_order' ) &&
			( is_ic_shopping_cart() || is_ic_shopping_order() );
		$is_quote_checkout    = function_exists( 'is_ic_quote_cart' ) &&
			function_exists( 'is_ic_quote_order' ) &&
			( is_ic_quote_cart() || is_ic_quote_order() );
		if ( ( $is_shopping_checkout || $is_quote_checkout ) && function_exists( 'ic_current_page_url' ) ) {
			$url = ic_current_page_url();
		}

		if ( ! empty( $current_redirect ) ) {
			$checkout_pages = array();
			if ( function_exists( 'ic_shopping_submit_page_url' ) ) {
				$checkout_pages[] = ic_shopping_submit_page_url();
			}
			if ( function_exists( 'ic_shopping_cart_page_url' ) ) {
				$checkout_pages[] = ic_shopping_cart_page_url();
			}
			if ( function_exists( 'quote_submit_page_url' ) ) {
				$checkout_pages[] = quote_submit_page_url();
			}
			if ( function_exists( 'quote_cart_page_url' ) ) {
				$checkout_pages[] = quote_cart_page_url();
			}
			$current_redirect_path = wp_parse_url( $current_redirect, PHP_URL_PATH );
			foreach ( $checkout_pages as $checkout_page ) {
				$checkout_page_path = wp_parse_url( $checkout_page, PHP_URL_PATH );
				if (
					! empty( $checkout_page ) &&
					(
						false !== strpos( $current_redirect, $checkout_page ) ||
						( ! empty( $current_redirect_path ) && ! empty( $checkout_page_path ) && 0 === strpos( $current_redirect_path, $checkout_page_path ) )
					)
				) {
					$url = $current_redirect;
					break;
				}
			}
		}

		// Never resolve to an empty redirect (e.g. customer-panel page unconfigured).
		if ( empty( $url ) ) {
			$url = function_exists( 'product_listing_url' ) ? product_listing_url() : '';
		}
		if ( empty( $url ) ) {
			$url = home_url();
		}

		return $url;
	}
}
