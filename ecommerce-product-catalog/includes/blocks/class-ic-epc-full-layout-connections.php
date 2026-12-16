<?php
/**
 * Live-editor connections for the layered product description.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps external field protocols separate from layout storage. */
class IC_EPC_Full_Layout_Connections {
	/** Install adapters; every legacy path returns its incoming value. */
	public function __construct() {
		add_filter( 'ic_ai_collect_field_value', array( $this, 'collect' ), 10, 4 );
		add_filter( 'ic_epc_ai_product_fields', array( $this, 'field_map' ), PHP_INT_MAX, 2 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_ai_adapter' ), 30 );
	}

	/** Cheap marker check, including numbered catalog types.
	 *
	 * @param int $id Product ID.
	 * @return bool Whether marked.
	 */
	public static function marked( $id ) {
		return $id && 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && (bool) get_post_meta( $id, IC_EPC_Full_Layout::MARKER, true );
	}

	/** Runtime capability, independent of plugin version/load order. */
	public static function ai_supported() {
		return class_exists( 'IC_AI_Admin' ) && defined( 'IC_AI_Admin::POST_FIELD_HOOKS' ) && true === constant( 'IC_AI_Admin::POST_FIELD_HOOKS' );
	}

	/** Explicit native edit request only; never infer a bulk task's object. */
	private function requested_product() {
		global $pagenow;
		if ( 'post.php' === $pagenow ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Read-only product context detection.
			return absint( $_GET['post'] ?? $_POST['post_ID'] ?? 0 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only action routing.
		if ( wp_doing_ajax() && in_array( sanitize_key( wp_unslash( $_POST['action'] ?? '' ) ), array( 'ic_ai_preview_post', 'ic_ai_submit_answers', 'ic_ai_generate_list_preview', 'ic_ai_apply_saved_preview' ), true ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only product context detection.
			return absint( $_POST['object_id'] ?? $_POST['post_id'] ?? 0 );
		}
		return 0;
	}

	/** Apply the explicit single-product field contract; usable without request globals.
	 *
	 * @param array $fields    Field map.
	 *
	 * @param int   $id        Product ID.
	 *
	 * @param bool  $supported Whether hooks are supported.
	 * @return array Field map.
	 */
	public static function product_fields( $fields, $id, $supported ) {
		if ( ! ic_epc_full_layout_product_editor_available() || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) || ! isset( $fields['long_description'] ) ) {
			return $fields;
		}
		if ( ! $supported ) {
			unset( $fields['long_description'] );
		} else {
			$fields['long_description']['editor']['adapter'] = 'ic-epc/full-description';
			foreach ( array( 'short_description', 'sku', 'mpn', 'price' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$fields[ $field ]['editor']['adapter'] = 'ic-epc/full-' . $field; }
			}
		}
		return $fields;
	}

	/** Add editor protocol only for an explicitly edited marked product.
	 *
	 * @param array  $fields Field map.
	 *
	 * @param string $type   Product type.
	 * @return array Field map.
	 */
	public function field_map( $fields, $type ) {
		$id = $this->requested_product();
		return $id && get_post_type( $id ) === $type ? self::product_fields( $fields, $id, self::ai_supported() ) : $fields;
	}

	/** Match only EPC's long-description post field on a marked catalog object.
	 *
	 * @param int         $id     Product ID.
	 * @param string      $key    Field key.
	 * @param array       $field  Field.
	 * @param object|null $target Target.
	 * @return bool Whether matched.
	 */
	private function ai_field( $id, $key, $field, $target = null ) {
		return 'long_description' === $key && 'post_content' === ( $field['post_field'] ?? '' ) && 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && ( ! $target || ( $target instanceof IC_AI_Target && 'post' === $target->kind() && get_post_type( $id ) === $target->post_type() ) );
	}

	/** Admin single/list/bulk payload collection.
	 *
	 * @param array $result Result.
	 * @param array $field  Field.
	 * @param int   $id     Product ID.
	 * @param array $parsed Parsed data.
	 * @return array Result.
	 */
	public function collect( $result, $field, $id, $parsed ) {
		if ( ! ic_epc_full_layout_product_editor_available() || ! isset( $parsed['content'] ) || ! is_string( $parsed['content'] ) || ! preg_match( '/<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/', $parsed['content'] ) || ! empty( $result['handled'] ) || ! $this->ai_field( $id, $field['field_key'] ?? '', $field, $field['target'] ?? null ) ) {
			return $result;
		}
		$content = isset( $parsed['content'] ) && is_string( $parsed['content'] ) ? $parsed['content'] : get_post_field( 'post_content', $id, 'raw' );
		return array(
			'handled' => true,
			'value'   => $this->virtual_description( $content ),
		);
	}

	/** Load the same small adapter even when the rollout UI is disabled for an existing layout. */
	public function enqueue_ai_adapter() {
		// Loaded with the active native product editor by its coordinator.
	}

	/**
	 * Parse virtual description content.
	 *
	 * @param string $content Candidate content.
	 * @return string Parsed description.
	 */
	private function virtual_description( $content ) {
		$layout = IC_EPC_Full_Layout::instance()->validate_candidate_layout( $content );
		return is_wp_error( $layout ) ? '' : $layout['description'];
	}
}
