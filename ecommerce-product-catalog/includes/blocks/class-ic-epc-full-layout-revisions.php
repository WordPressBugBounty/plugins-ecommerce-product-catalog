<?php
/**
 * Scoped native product history.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Provides isolated revision support for catalog products. */
class IC_EPC_Full_Layout_Revisions {
	/** Register revisioned fields without changing the catalog's durable supports.
	 *
	 * @param string   $type Post type.
	 * @param callable $callback Callback.
	 * @return mixed Callback result.
	 */
	public static function register( $type, $callback ) {
		$prior = get_all_post_type_supports( $type );
		add_post_type_support( $type, 'revisions' );
		try {
			return $callback();
		} finally {
			self::restore( $type, $prior ); }
	}
	/** Execute trusted native work in the saved product's revision context.
	 *
	 * @param int      $id Product ID.
	 * @param callable $callback Callback.
	 * @param bool     $full_context Whether to force full context.
	 * @return mixed Callback result.
	 */
	public static function with_product( $id, $callback, $full_context = false ) {
		$post = get_post( $id );
		if ( ! ic_epc_full_layout_editor_available() || ! $post || 'al_product' !== get_quasi_post_type( $post->post_type ) || wp_is_post_revision( $id ) ) {
			return new WP_Error( 'ic_epc_layout_revision_context', __( 'A supported catalog context is required.', 'ecommerce-product-catalog' ) );
		}
		$type            = $post->post_type;
		$prior           = get_all_post_type_supports( $type );
		static $original = array();
		$outer           = ! isset( $original[ $type ] );
		if ( $outer ) {
			$original[ $type ] = $prior; }
		$baseline = $original[ $type ];
		$enabled  = get_post_meta( $id, IC_EPC_Full_Layout::ENABLED, false );
		$active   = true === $full_context || isset( $baseline['revisions'] ) || ( 1 === count( $enabled ) && in_array( $enabled[0], array( true, 1, '1' ), true ) );
		if ( $active ) {
			add_post_type_support( $type, 'revisions' ); } else {
					remove_post_type_support( $type, 'revisions' ); }
			$policy = static function ( $number, $candidate ) use ( $type, $baseline, $id, $active ) {
				if ( $active && (int) $candidate->ID === (int) $id ) {
					return $number; }
				if ( $candidate->post_type === $type && ! isset( $baseline['revisions'] ) ) {
					$flag = get_post_meta( $candidate->ID, IC_EPC_Full_Layout::ENABLED, false );
					if ( 1 !== count( $flag ) || ! in_array( $flag[0], array( true, 1, '1' ), true ) ) {
						return 0; }
				}
				return $number;
			};
		add_filter( 'wp_revisions_to_keep', $policy, PHP_INT_MAX, 2 );
		try {
			return $callback(); } finally {
				remove_filter( 'wp_revisions_to_keep', $policy, PHP_INT_MAX );
				self::restore( $type, $prior );
			if ( $outer ) {
				unset( $original[ $type ] ); }
			}
	}
	/**
	 * Keep native history readable without enabling revisions for other products.
	 *
	 * @return void
	 */
	public static function admin_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only native history selection; core and this method check read/edit capabilities, and restores retain their native nonce boundary.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only revision selection, never a write or restore.
		$id = isset( $_GET['revision'] ) ? absint( $_GET['revision'] ) : ( isset( $_GET['to'] ) ? absint( $_GET['to'] ) : 0 );
		if ( ! in_array( $action, array( '', 'view', 'edit' ), true ) || ! ic_epc_full_layout_editor_available() ) {
			return;
		}
		$revision = wp_get_post_revision( $id );
		$post     = $revision ? get_post( $revision->post_parent ) : null;
		if ( ! $post || 'al_product' !== get_quasi_post_type( $post->post_type ) || ! current_user_can( 'read_post', $id ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$bearing = false;
		foreach ( array( $id, $post->ID ) as $candidate ) {
			foreach ( array( IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE ) as $key ) {
				$bearing = $bearing || metadata_exists( 'post', $candidate, $key );
			}
		}
		if ( ! $bearing ) {
			return;
		}
		add_filter(
			'wp_revisions_to_keep',
			static function ( $number, $candidate ) use ( $post ) {
				if ( (int) $candidate->ID !== (int) $post->ID || 0 !== (int) $number || post_type_supports( $post->post_type, 'revisions' ) ) {
					return $number;
				}
				return true === WP_POST_REVISIONS ? -1 : (int) WP_POST_REVISIONS;
			},
			0,
			2
		);
	}
	/** Restore original supports.
	 *
	 * @param string $type Post type.
	 * @param array  $prior Prior supports.
	 * @return void
	 */
	private static function restore( $type, $prior ) {
		if ( isset( $prior['revisions'] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the exact prior revision support value, including third-party support arguments.
			$GLOBALS['_wp_post_type_features'][ $type ]['revisions'] = $prior['revisions'];
		} else {
			remove_post_type_support( $type, 'revisions' ); }
	}
}
