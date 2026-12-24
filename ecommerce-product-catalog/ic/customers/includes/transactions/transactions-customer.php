<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 *
 *
 *
 * Package: transactions-customer.php
 */
if ( ! class_exists( 'ic_orders_customer' ) ) {
class ic_orders_customer {
	public $settings;

	/**
	 * User signed in when the checkout form of this request was submitted, null without a submission.
	 *
	 * @var int|null
	 */
	private $checkout_user = null;

	function __construct() {
		add_action( 'order_completed', array( $this, 'create' ), 10, 4 );
		add_action( 'order_completed_updated', array( $this, 'create' ), 10, 4 );
		add_action( 'ic_new_order_created', array( $this, 'new_create' ), 10, 5 );
		add_action( 'ic_formbuilder_submission_started', array( $this, 'checkout_form_submitted' ), 0, 2 );
		add_action( 'ic_before_fast_checkout_user_submit', array( $this, 'checkout_submitted' ), 0, 0 );
		add_action( 'ic_new_order_created', array( $this, 'mark_new_order' ), 0, 5 );
		add_action( 'ic_order_save_context', array( $this, 'mark_submitted_order' ), 5, 2 );
		add_action( 'payment_status_change', array( $this, 'remember_payment' ), 0, 4 );
		add_action( 'deleted_post_meta', array( $this, 'forget_order_source' ), 10, 3 );
		add_filter( 'ic_formbuilder_user_email', array( $this, 'login' ), 6, 2 );
		$this->settings = get_shopping_cart_settings();
		if ( ! empty( $this->settings['choose_form_save'] ) ) {
			add_filter( 'ic_form_fields', array( $this, 'save_checkout_row' ), 5, 2 );
		}
	}

	/**
	 * Remembers who submitted a checkout form.
	 *
	 * @param object $contact  Form fields.
	 * @param string $pre_name Form prefix.
	 *
	 * @return void
	 */
	public function checkout_form_submitted( $contact, $pre_name ) {
		if ( in_array( $pre_name, array( 'cart_', 'quote_cart_', 'order_form_' ), true ) ) {
			$this->checkout_submitted();
		}
	}

	/**
	 * Remembers who submitted the checkout.
	 *
	 * @return void
	 */
	public function checkout_submitted() {
		$this->checkout_user = get_current_user_id();
	}

	/**
	 * Stores on a new order who submitted it, before any account is touched.
	 *
	 * @param array  $payment_details Payment details.
	 * @param array  $order_products  Order products.
	 * @param array  $order_summary   Order summary.
	 * @param string $trans_id        Order reference.
	 * @param int    $order_id        Order ID.
	 *
	 * @return void
	 */
	public function mark_new_order( $payment_details, $order_products, $order_summary, $trans_id, $order_id ) {
		if ( function_exists( 'ic_customers_mark_order_account_source' ) ) {
			ic_customers_mark_order_account_source( $order_id, array( 'user' => null === $this->checkout_user ? get_current_user_id() : $this->checkout_user ) );
		}
	}

	/**
	 * Stores who submitted the order last. An order submitted again keeps the account
	 * it created only when the same browser session submits it.
	 *
	 * @param int  $order_id     Order ID.
	 * @param bool $just_created Whether the order was created now.
	 *
	 * @return void
	 */
	public function mark_submitted_order( $order_id, $just_created ) {
		if ( null === $this->checkout_user || ! function_exists( 'ic_customers_mark_order_account_source' ) ) {
			return;
		}
		$changes = array( 'user' => $this->checkout_user );
		if ( ! $just_created ) {
			$marker      = ic_customers_order_account_source( $order_id );
			$customer_id = absint( get_post_meta( $order_id, '_customer_id', true ) );
			if ( ! empty( $marker ) ) {
				$created = $marker['created'];
			} else {
				$created = ic_customers_order_owns_account( $customer_id, $order_id ) ? $customer_id : 0;
			}
			$changes['created'] = ic_customers_order_from_this_session( $order_id ) ? $created : 0;
		}
		ic_customers_mark_order_account_source( $order_id, $changes );
		$this->checkout_user = null;
	}

	/**
	 * Remembers the reference of the payment being confirmed.
	 *
	 * @param array  $payment_details Payment details.
	 * @param array  $order_products  Order products.
	 * @param array  $order_summary   Order summary.
	 * @param string $trans_id        Order reference.
	 *
	 * @return void
	 */
	public function remember_payment( $payment_details = array(), $order_products = array(), $order_summary = array(), $trans_id = '' ) {
		if ( function_exists( 'ic_customers_payment_order_id' ) ) {
			ic_customers_payment_order_id( $trans_id );
		}
	}

	/**
	 * Removes the account IDs from an order that is severed from its account.
	 *
	 * @param array  $meta_ids Deleted meta IDs.
	 * @param int    $order_id Post ID.
	 * @param string $meta_key Meta key.
	 *
	 * @return void
	 */
	public function forget_order_source( $meta_ids, $order_id, $meta_key ) {
		if ( '_customer_id' === $meta_key ) {
			delete_post_meta( $order_id, '_ic_customer_account_source' );
		}
	}

	function new_create( $payment_details, $order_products, $order_summary, $trans_id, $order_id ) {
		$this->create( $order_id, $payment_details, $order_products );
	}

	/**
	 *
	 * @param int   $trans_id
	 * @param array $payment_details
	 * @param array $order_products
	 * @param array $manual_order_product
	 *
	 * @return int|void
	 */
	function create( $trans_id, $payment_details, $order_products, $manual_order_product = null ) {
		if ( ! apply_filters( 'ic_orders_customer_create', true, $trans_id, $payment_details, $order_products ) ) {
			return;
		}
		remove_action( 'order_completed', array( $this, 'create' ), 10, 4 );
		remove_action( 'ic_new_order_created', array( $this, 'new_create' ), 10, 4 );
		remove_action( 'order_completed_updated', array( $this, 'create' ), 10, 4 );
		$email = isset( $payment_details['customer_email'] ) ? $payment_details['customer_email'] : '';
		if ( empty( $email ) ) {
			$email = isset( $payment_details['shipping_email'] ) ? $payment_details['shipping_email'] : '';
		}
		if ( ! empty( $email ) ) {
			$product_id = isset( $order_products['product_id'] ) ? $order_products['product_id'] : '';
			if ( is_array( $product_id ) ) {
				$product_id = implode( ',', $product_id );
			}
			$manual_products = ic_get_manual_products( $manual_order_product, 1 );
			$account         = ic_customers_ensure_email_account( $email );
			$customer_id     = $account['id'];
			$just_created    = ! empty( $account['created'] );
			$may_update      = $just_created;
			if ( function_exists( 'ic_customers_may_update_account' ) && ! is_wp_error( $customer_id ) ) {
				if ( ( $just_created || ic_customers_created_in_request( $customer_id ) ) && ( ic_customers_order_account_source( $trans_id ) || ! ic_customers_is_manual_order_save( $trans_id ) ) ) {
					ic_customers_mark_order_account_source( $trans_id, array( 'created' => (int) $customer_id ) );
				}
				// Decided before the order is added to the account.
				$may_update = $just_created || ic_customers_may_update_account( $customer_id, $trans_id, 'data' );
			}
			if ( ! is_ic_digital_customer( $customer_id ) ) {
				$just_created = true;
				add_ic_role( $customer_id, 'customer' );
			}
			if ( $just_created ) {
				if ( $may_update ) {
					$this->update_order_data( $customer_id, $payment_details, $trans_id );
				}
				update_user_meta( $customer_id, 'transaction_ids', $trans_id );
				update_user_meta( $customer_id, 'product_ids', $product_id );
				do_action( 'new_digital_customer', $customer_id, $trans_id );
			} else {
				$prev_trans_id    = get_user_meta( $customer_id, 'transaction_ids', true );
				$prev_product_id  = get_user_meta( $customer_id, 'product_ids', true );
				$customer_license = get_user_meta( $customer_id, '_customer_license', true );
				$prev_trans_array = explode( ',', $prev_trans_id );
				if ( ! in_array( $trans_id, $prev_trans_array ) ) {
					$prev_trans_id .= ',' . $trans_id;
					$new_trans_ids  = $prev_trans_id;
					update_user_meta( $customer_id, 'transaction_ids', $new_trans_ids );
				}
				if ( ! empty( $product_id ) ) {
					$prev_product_id .= ',' . $product_id;
					$new_product_ids  = $prev_product_id;
					update_user_meta( $customer_id, 'product_ids', $new_product_ids );
				}
				if ( $may_update && ! empty( $payment_details ) ) {
					$this->update_order_data( $customer_id, $payment_details, $trans_id );
				}
			}

			$manual_products['manual_product_ids']     = isset( $manual_products['manual_product_ids'] ) ? $manual_products['manual_product_ids'] : '';
			$manual_products['custom_manual_products'] = isset( $manual_products['custom_manual_products'] ) ? $manual_products['custom_manual_products'] : '';
			if ( ! empty( $manual_products['manual_product_ids'] ) ) {
				$old_manual_products = get_user_meta( $customer_id, 'manual_product_ids', true );
				if ( ! empty( $old_manual_products ) ) {
					$old_manual_products .= ',' . $manual_products['manual_product_ids'];
					$new_manual_products  = $old_manual_products;
				} else {
					$new_manual_products = $manual_products['manual_product_ids'];
				}
				update_user_meta( $customer_id, 'manual_product_ids', $new_manual_products );
			}
			if ( ! empty( $manual_products['custom_manual_products'] ) ) {
				$old_custom_manual_products = get_user_meta( $customer_id, 'custom_manual_products', true );
				if ( ! empty( $old_custom_manual_products ) ) {
					$old_custom_manual_products .= ',' . $manual_products['custom_manual_products'];
					$new_custom_manual_products  = $old_custom_manual_products;
				} else {
					$new_custom_manual_products = $manual_products['custom_manual_products'];
				}
				update_user_meta( $customer_id, 'custom_manual_products', $new_custom_manual_products );
			}

			update_post_meta( $trans_id, '_customer_id', $customer_id );

			do_action( 'existing_customer_buy', $customer_id, $trans_id, $product_id, $manual_products['manual_product_ids'], $manual_products['custom_manual_products'], $payment_details );

			if ( ! is_wp_error( $customer_id ) ) {
				return $customer_id;
			}
		}
	}

	function save_checkout_row( $fields, $pre_name ) {
		if ( $pre_name == 'quote_cart_' || $pre_name == 'cart_' ) {
			$field                         = new stdClass();
			$field->label                  = '';
			$field->cid                    = 'ic_save_form';
			$field->field_type             = 'checkboxes';
			$field->required               = false;
			$field->field_options          = new stdClass();
			$option                        = new stdClass();
			$option->label                 = __( 'Save address for future orders', 'ecommerce-product-catalog' );
			$option->checked               = false;
			$field->field_options->options = array( $option );
			$fields->fields[]              = $field;
		}

		return $fields;
	}

	function update_data( $customer_id, $customer_data ) {
		if ( ! empty( $this->settings['choose_form_save'] ) && empty( $customer_data['quote_cart_ic_save_form'] ) ) {

			return;
		}
		update_user_meta( $customer_id, '_customer_data', $customer_data );
		do_action( 'ic_customer_data_updated', '', $customer_id, $customer_data );
	}

	/**
	 * Saves the data of an order to the account and remembers what the order that created the account stored there.
	 *
	 * @param int   $customer_id     Account ID.
	 * @param array $payment_details Submitted payment details.
	 * @param int   $order_id        Order ID.
	 *
	 * @return void
	 */
	private function update_order_data( $customer_id, $payment_details, $order_id ) {
		$this->update_data( $customer_id, $this->normalized_customer_data( $payment_details, $order_id ) );
		$marker = function_exists( 'ic_customers_order_account_source' ) ? ic_customers_order_account_source( $order_id ) : array();
		if ( empty( $marker ) || (int) $customer_id !== $marker['created'] ) {
			return;
		}
		$stored = get_user_meta( $customer_id, '_customer_data', true );
		ic_customers_mark_order_account_source( $order_id, array( 'data' => empty( $stored ) ? '' : wp_hash( maybe_serialize( $stored ) ) ) );
	}

	/**
	 * Normalizes checkout aliases into canonical customer fields.
	 *
	 * @param array $payment_details Submitted payment details.
	 * @param int   $trans_id        Order ID.
	 *
	 * @return array
	 */
	private function normalized_customer_data( $payment_details, $trans_id ) {
		$saved_details = get_post_meta( $trans_id, '_payment_details', true );
		if ( ! is_array( $saved_details ) ) {
			$saved_details = array();
		}
		if ( ! is_array( $payment_details ) ) {
			$payment_details = array();
		}

		$customer_data = array_merge( $saved_details, $payment_details );
		if ( empty( $customer_data['name'] ) && ! empty( $customer_data['customer_name'] ) ) {
			$customer_data['name'] = $customer_data['customer_name'];
		}
		if ( empty( $customer_data['email'] ) && ! empty( $customer_data['customer_email'] ) ) {
			$customer_data['email'] = $customer_data['customer_email'];
		}
		if ( empty( $customer_data['shipping_email'] ) && ! empty( $customer_data['customer_email'] ) ) {
			$customer_data['shipping_email'] = $customer_data['customer_email'];
		}
		if ( empty( $customer_data['billing_name'] ) && ! empty( $customer_data['name'] ) ) {
			$customer_data['billing_name'] = $customer_data['name'];
		}
		$filtered_customer_data = apply_filters( 'ic_order_customer_data', $customer_data, $trans_id, $payment_details );
		if ( is_array( $filtered_customer_data ) ) {
			$customer_data = $filtered_customer_data;
		}

		return $customer_data;
	}

	function login( $message, $pre_name ) {
		if ( $pre_name == 'cart_' ) {
			$userdata  = ic_get_global( 'ic_new_customer_data' );
			$panel_url = function_exists( 'ic_customer_panel_panel_url' ) ? ic_customer_panel_panel_url() : '';
			if ( ! empty( $panel_url ) ) {
				$message = ic_customers_replace_account_info_placeholder(
					$message,
					$userdata,
					array(
						'context'    => 'shopping_cart',
						'button_url' => $panel_url,
					)
				);
			} else {
				$message = str_replace( '[account_info]', '', $message );
			}
		}

		return $message;
	}
}

$ic_orders_customer = new ic_orders_customer();
}
