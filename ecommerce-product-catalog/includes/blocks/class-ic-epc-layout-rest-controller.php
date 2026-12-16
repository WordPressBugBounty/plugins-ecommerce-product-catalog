<?php
/**
 * Private source authorization even for published layouts.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Restricts layout REST operations to catalog managers. */
class IC_EPC_Layout_REST_Controller extends WP_REST_Posts_Controller {
	/** Project authorized root source reads only; opening an editor never writes.
	 *
	 * @param WP_Post         $post    Layout post.
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function prepare_item_for_response( $post, $request ) {
		$response = parent::prepare_item_for_response( $post, $request );
		if ( 'edit' === $request['context'] && IC_EPC_Product_Layouts::POST_TYPE === $post->post_type && ! wp_is_post_revision( $post ) && true === $this->allowed() && current_user_can( 'edit_post', $post->ID ) && ! is_wp_error( $response ) ) {
			$data = $response->get_data();
			if ( isset( $data['content']['raw'] ) ) {
				$source = IC_EPC_Product_Layouts::read_source( $post->ID );
				if ( 'available' !== $source['status'] || ! isset( $source['validated']['layout'] ) ) {
					return $response;
				}
				$data['content']['raw']       = IC_EPC_Product_Layouts::effective_layout( $source['validated']['layout'] );
				$data['ic_epc_layout_source'] = array(
					'settings_changed' => $source['settings_changed'],
					'factory_hash'     => $source['factory_hash'],
					'factory'          => $source['factory'],
					'mode'             => $source['origin']['mode'] ?? 'authored',
				);
				$response->set_data( $data ); }
		}
		return $response;
	}

	/** Add the narrow reset command to the native root source update. */
	public function get_item_schema() {
		$schema                                      = parent::get_item_schema();
		$schema['properties']['ic_epc_layout_reset'] = array(
			'type'                 => 'object',
			'context'              => array( 'edit' ),
			'additionalProperties' => false,
			'properties'           => array(
				'factory_hash' => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				),
			),
		);
		return $schema;
	}
	/**
	 * Native source writes and private provenance commit or roll back together.
	 *
	 * @param mixed $request REST request data.
	 * @throws RuntimeException When the guarded storage transaction fails.
	 */
	public function update_item( $request ) {
		global $wpdb;
		$allowed = $this->update_item_permissions_check( $request );
		if ( is_wp_error( $allowed ) || ! $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : IC_EPC_Full_Layout::instance()->layout_error( 'forbidden', 403 );}
		$id    = (int) $request['id'];
		$reset = $request['ic_epc_layout_reset'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify live storage engines before opening the atomic source update; table names are passed as prepared values.
		$engines = $wpdb->get_results( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s)', $wpdb->posts, $wpdb->postmeta, $wpdb->options ), ARRAY_A );
		if ( $wpdb->last_error || count( $engines ) !== 3 || count(
			array_filter(
				$engines,
				static function ( $row ) {
					return 'INNODB' === strtoupper( $row['ENGINE'] );
				}
			)
		) !== 3 ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'storage', 500 );}
		$savepoint = 'ic_epc_source_' . str_replace( '-', '', wp_generate_uuid4() );
		$old       = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Probe caller transaction state; savepoint name is a fixed prefix plus server-generated UUID hex.
		$probe = $wpdb->query( 'SAVEPOINT ' . $savepoint );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Release the private liveness probe; identifier remains the fixed prefix plus server-generated UUID hex.
		$ambient = false !== $probe && false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $savepoint );
		$wpdb->suppress_errors( $old );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Open a transaction or private generated savepoint using fixed SQL control words and the server-generated UUID identifier.
		if ( false === $wpdb->query( $ambient ? 'SAVEPOINT ' . $savepoint : 'START TRANSACTION' ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'storage', 500 );}
		$committed = false;
		$touched   = array( $id );
		$observe   = static function ( $post_id, $post ) use ( $id, &$touched ) {
			if ( $id === (int) $post_id || ( 'revision' === $post->post_type && $id === (int) $post->post_parent ) ) {
				$touched[] = (int) $post_id;
			}};
		add_action( 'wp_after_insert_post', $observe, PHP_INT_MAX, 2 );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the selector row for this atomic write; core table name and prepared constant option key.
			$wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", IC_EPC_Product_Layouts::OPTION ) );
			if ( $wpdb->last_error ) {
				throw new RuntimeException( 'selector' );}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the selected post row within the transaction; core table name and prepared product ID.
			$wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $id ) );
			if ( $wpdb->last_error ) {
				throw new RuntimeException( 'source' );}
			clean_post_cache( $id );
			if ( null !== $reset ) {
				$factory_hash = IC_EPC_Product_Layouts::source_factory()['factory_hash'];
				$submitted    = $request['content'];
				if ( is_array( $submitted ) ) {
					$submitted = $submitted['raw'] ?? '';
				}
				$valid = IC_EPC_Product_Layouts::validate_source( $submitted ?? '' );
				if ( ! is_array( $reset ) || ! is_string( $reset['factory_hash'] ?? null ) || ! hash_equals( $factory_hash, $reset['factory_hash'] ) || is_wp_error( $valid ) || IC_EPC_Product_Layouts::canonical_hash( $valid['layout'] ) !== $factory_hash ) {
					return new WP_Error(
						'ic_epc_layout_reset_conflict',
						__( 'The default layout changed since you opened this page. Reload the page and reset again.', 'ecommerce-product-catalog' ),
						array( 'status' => 409 )
					);
				}
			}
			$result = IC_EPC_Product_Layouts::with_origin_scope(
				null !== $reset ? 'generated' : 'authored',
				function () use ( $request ) {
					return parent::update_item( $request );
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Commit owned transaction or release private savepoint; fixed SQL control words and server-generated UUID identifier.
			if ( false === $wpdb->query( $ambient ? 'RELEASE SAVEPOINT ' . $savepoint : 'COMMIT' ) ) {
				throw new RuntimeException( 'commit' );
			}$committed = true;
			return $result;
		} catch ( Throwable $error ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'storage', 500 );
		} finally {
			remove_action( 'wp_after_insert_post', $observe, PHP_INT_MAX );
			if ( ! $committed ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Roll back owned transaction or private savepoint; fixed SQL control words and server-generated UUID identifier.
				$wpdb->query( $ambient ? 'ROLLBACK TO SAVEPOINT ' . $savepoint : 'ROLLBACK' );
				if ( $ambient ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Release the private generated savepoint after rollback; identifier is not request-controlled.
					$wpdb->query( 'RELEASE SAVEPOINT ' . $savepoint );
				}foreach ( array_unique( $touched )as$cache_id ) {
					clean_post_cache( $cache_id );
					wp_cache_delete( $cache_id, 'post_meta' );}
			}
		}
	}

	/**
	 * Check read access.
	 *
	 * @param WP_Post $post Requested layout post.
	 * @return bool Whether the actor can read the layout.
	 */
	public function check_read_permission( $post ) {
		return ic_epc_full_layout_editor_available() && current_user_can( 'manage_product_settings' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EPC registers this custom capability.
	}
	/** Check manager capability. */
	private function allowed() {
		return ic_epc_full_layout_editor_available() && current_user_can( 'manage_product_settings' ) ? true : new WP_Error( 'ic_epc_layout_forbidden', __( 'You cannot access product layouts.', 'ecommerce-product-catalog' ), array( 'status' => 403 ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EPC registers this custom capability.
	}
	/**
	 * Check collection read access.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error Permission result.
	 */
	public function get_items_permissions_check( $request ) {
		$allowed = $this->allowed();
		return is_wp_error( $allowed ) ? $allowed : parent::get_items_permissions_check( $request ); }
	/**
	 * Check item read access.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error Permission result.
	 */
	public function get_item_permissions_check( $request ) {
		$allowed = $this->allowed();
		return is_wp_error( $allowed ) ? $allowed : parent::get_item_permissions_check( $request ); }
	/**
	 * Check item update access.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error Permission result.
	 */
	public function update_item_permissions_check( $request ) {
		$allowed = $this->allowed();
		return is_wp_error( $allowed ) ? $allowed : parent::update_item_permissions_check( $request ); }
	/**
	 * Check item delete access.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error Permission result.
	 */
	public function delete_item_permissions_check( $request ) {
		$allowed = $this->allowed();
		return is_wp_error( $allowed ) ? $allowed : parent::delete_item_permissions_check( $request ); }
	/**
	 * Check item creation access.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error Permission result.
	 */
	public function create_item_permissions_check( $request ) {
		return new WP_Error( 'ic_epc_layout_explicit_create', __( 'Use explicit default layout creation.', 'ecommerce-product-catalog' ), array( 'status' => 403 ) ); }
}
