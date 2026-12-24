<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Compatibility save-service filename also houses its private native-preparation bridge.
/**
 * Atomic native description and layout saves.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Exposes native preparation without registering another REST controller. */
class IC_EPC_Full_Layout_Preparation extends WP_REST_Posts_Controller {
	/**
	 * Prepare through the resolved native controller, including its filters.
	 *
	 * @param WP_REST_Posts_Controller $controller Native controller.
	 * @param WP_REST_Request          $request Validated native request.
	 * @return object|WP_Error Native prepared post or preparation error.
	 */
	public static function prepare( $controller, $request ) {
		return $controller->prepare_item_for_database( $request );
	}
}

/** Owns the paired native save boundary. */
class IC_EPC_Full_Layout_Save /* phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The service and its nonregistered preparation bridge share one native callback boundary. */ {
	/**
	 * Single request hook owner.
	 *
	 * @var IC_EPC_Full_Layout_Save|null
	 */
	private static $instance;
	/**
	 * Parent completions awaiting an explicit outer transaction commit.
	 *
	 * @var array
	 */
	private $pending = array();
	/**
	 * Numeric driver error from the current read-only preparation attempt.
	 *
	 * @var int
	 */
	private $preparation_errno = 0;
	/**
	 * Source caches touched by the current preparation attempt.
	 *
	 * @var array
	 */
	private $preparation_sources = array();

	/**
	 * Return the single hook owner.
	 *
	 * @return IC_EPC_Full_Layout_Save Service instance.
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register the native write schema, dispatch and restore hooks.
	 */
	private function __construct() {
		add_filter( 'rest_endpoints', array( $this, 'endpoints' ) );
		add_filter( 'rest_dispatch_request', array( $this, 'dispatch' ), 10, 4 );
		add_action( 'load-revision.php', array( $this, 'admin_restore' ) );
	}

	/**
	 * Build a body-free layout error.
	 *
	 * @param string $code Error suffix.
	 * @param int    $status HTTP status.
	 * @return WP_Error Layout error.
	 */
	private function error( $code, $status = 400 ) {
		return IC_EPC_Full_Layout::instance()->layout_error( $code, $status );
	}

	/**
	 * Return authoritative pair keys in their stable order.
	 *
	 * @return array Enabled and override keys.
	 */
	private function keys() {
		return array( IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE );
	}

	/**
	 * Match the registered native controller identity and exact route.
	 *
	 * @param string $route Registered route expression or concrete request route.
	 * @param array  $handler Resolved REST handler.
	 * @return array|false Native controller context, or false for unrelated handlers.
	 */
	private function native( $route, $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( ! is_array( $callback ) || ! is_object( $callback[0] ) ) {
			return false;
		}
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( 'al_product' !== get_quasi_post_type( $type->name ) || ! $type->show_in_rest ) {
				continue;
			}
			$base   = '/' . ( $type->rest_namespace ? $type->rest_namespace : 'wp/v2' ) . '/' . ( $type->rest_base ? $type->rest_base : $type->name );
			$parent = $type->get_rest_controller();
			if ( $callback[0] === $parent && 'create_item' === $callback[1] && $base === $route ) {
				return array(
					'type'       => $type,
					'controller' => $parent,
					'kind'       => 'create',
				);
			}
			if ( $callback[0] === $parent && 'update_item' === $callback[1] && ( in_array( $route, array( $base . '/(?P<id>[\\d]+)', $base . '/(?P<id>\\d+)' ), true ) || preg_match( '#^' . preg_quote( $base, '#' ) . '/[0-9]+$#', $route ) ) ) {
				return array(
					'type'       => $type,
					'controller' => $parent,
					'kind'       => 'update',
				);
			}
			$autosaves = $type->get_autosave_rest_controller();
			if ( $callback[0] === $autosaves && 'create_item' === $callback[1] && ( in_array( $route, array( $base . '/(?P<id>[\\d]+)/autosaves', $base . '/(?P<id>\\d+)/autosaves' ), true ) || preg_match( '#^' . preg_quote( $base, '#' ) . '/[0-9]+/autosaves$#', $route ) ) ) {
				return array(
					'type'       => $type,
					'controller' => $parent,
					'kind'       => 'autosave',
				);
			}
		}
		return false;
	}

	/**
	 * Add the optional nonpersistent envelope to native write schemas.
	 *
	 * @param array $routes Registered REST routes.
	 * @return array Routes with the strict envelope argument.
	 */
	public function endpoints( $routes ) {
		foreach ( $routes as $route => &$handlers ) {
			foreach ( $handlers as &$handler ) {
				if ( ! is_array( $handler ) || ! $this->native( $route, $handler ) ) {
					continue;
				}
				$handler['args']['ic_epc_layout_save'] = array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'version'           => array(
							'type' => 'integer',
							'enum' => array( 1 ),
						),
						'expected_state'    => array(
							'type'    => 'string',
							'pattern' => '^[a-f0-9]{64}$',
						),
						'source_generation' => array(
							'type'    => 'string',
							'pattern' => '^[a-f0-9]{64}$',
						),
						'layout_operation'  => array(
							'type' => 'string',
							'enum' => array( 'keep', 'set', 'reset' ),
						),
						'enabled_operation' => array(
							'type' => 'string',
							'enum' => array( 'keep', 'enable', 'disable' ),
						),
					),
					'required'             => false,
					'validate_callback'    => array( $this, 'validate_envelope' ),
				);
			}
		}
		return $routes;
	}

	/**
	 * Validate envelope field presence independently of route required-parameter handling.
	 *
	 * @param mixed $value Submitted envelope.
	 * @return true|WP_Error True for exactly the declared fields; save_native also validates their schema.
	 */
	public function validate_envelope( $value ) {
		$fields = array( 'version', 'expected_state', 'source_generation', 'layout_operation', 'enabled_operation' );
		if ( ! is_array( $value ) || array_diff( $fields, array_keys( $value ) ) || array_diff( array_keys( $value ), $fields ) ) {
			return $this->error( 'envelope' );
		}
		return true;
	}

	/**
	 * Reject protected writes before preparation and wrap one native callback.
	 *
	 * @param mixed           $result Incoming dispatch short-circuit result.
	 * @param WP_REST_Request $request Permission-checked native request.
	 * @param string          $route Matched registered route.
	 * @param array           $handler Resolved native handler.
	 * @return mixed Preserved result, native response, error, or null for ordinary dispatch.
	 */
	public function dispatch( $result, $request, $route, $handler ) {
		if ( null !== $result ) {
			return $result;
		}
		$native = $this->native( $route, $handler );
		if ( ! $native ) {
			return $result;
		}
		$meta = $request->get_param( 'meta' );
		$meta = is_array( $meta ) ? $meta : array();
		if ( array_intersect( array_keys( $meta ), array( IC_EPC_Full_Layout::MARKER, IC_EPC_Full_Layout::VERSION, IC_EPC_Full_Layout::ORIGINAL, IC_EPC_Full_Layout::ARCHIVES ) ) ) {
			return $this->error( 'legacy_write', 403 );
		}
		if ( null !== $request->get_param( 'ic_epc_layout_save' ) ) {
			if ( 'create' === $native['kind'] ) {
				return $this->error( 'product', 400 );
			}
			return $this->save_native( $request, $handler );
		}
		if ( null !== $request->get_param( 'ic_epc_inline_providers' ) || null !== $request->get_param( 'ic_epc_inline_price_format' ) ) {
			return $this->error( 'paired_save_required', 403 ); }
		$state = 'create' === $native['kind'] ? array( 'values' => array() ) : $this->raw_state( (int) $request['id'] );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		foreach ( $this->keys() as $key ) {
			if ( ! array_key_exists( $key, $meta ) ) {
				continue;
			}
			$old  = $state['values'][ $key ] ?? ( IC_EPC_Full_Layout::ENABLED === $key ? false : '' );
			$same = IC_EPC_Full_Layout::ENABLED === $key ? rest_sanitize_boolean( $old ) === $meta[ $key ] : $old === $meta[ $key ];
			if ( ! $same ) {
				return $this->error( 'paired_save_required', 403 );
			}
			unset( $meta[ $key ] );
		}
		$request->set_param( 'meta', $meta );
		if ( 'autosave' === $native['kind'] ) {
			$prepared = IC_EPC_Full_Layout_Preparation::prepare( $native['controller'], $request );
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
		}
		if ( ! empty( $state['values'][ IC_EPC_Full_Layout::ENABLED ] ) && ic_epc_full_layout_editor_available() ) {
			return IC_EPC_Full_Layout_Revisions::with_product(
				(int) $request['id'],
				function () use ( $handler, $request ) {
					return call_user_func( $handler['callback'], $request );
				}
			);
		}
		return null;
	}

	/**
	 * Read saved layout rows without global preview-meta substitution.
	 *
	 * @param int  $id Product ID.
	 * @param bool $use_cache Whether a read-only consumer may use the native metadata cache.
	 * @return array|WP_Error Raw saved value lists, preserving absence and duplicate rows.
	 */
	public function stored_pair( $id, $use_cache = false ) {
		if ( $use_cache ) {
			$cache = wp_cache_get( $id, 'post_meta' );
			if ( false === $cache ) {
				$primed = update_meta_cache( 'post', array( $id ) );
				$cache  = $primed[ $id ] ?? null;
			}
			if ( ! is_array( $cache ) ) {
				return $this->error( 'storage', 500 );
			}
			$result = array();
			foreach ( $this->keys() as $key ) {
				$result[ $key ] = array_map( 'maybe_unserialize', $cache[ $key ] ?? array() );
			}
			return $result;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact saved row lists must bypass caches and preview metadata filters, preserving duplicates and absence; core table plus prepared ID and keys only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN (%s,%s) ORDER BY meta_id", $id, IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return $this->error( 'storage', 500 );
		}
		$result = array_fill_keys( $this->keys(), array() );
		foreach ( $rows as $row ) {
			$result[ $row['meta_key'] ][] = maybe_unserialize( $row['meta_value'] );
		}
		return $result;
	}

	/**
	 * Read the uncached product tuple and authoritative pair without resolver recursion.
	 *
	 * @param int  $id Product or native revision ID.
	 * @param bool $lock Whether to lock rows inside an active boundary.
	 * @return array|WP_Error Schema-checked rows, values, description tuple and SHA256 state token.
	 */
	public function raw_state( $id, $lock = false ) {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$index  = $lock ? ' FORCE INDEX (post_id)' : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- CAS requires uncached product rows and optional locks; core table and prepared ID, with suffix restricted locally to empty or literal FOR UPDATE.
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_excerpt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID=%d" . $suffix, $id ), ARRAY_A );
		if ( ! $post || $wpdb->last_error ) {
			return $this->storage_error( $lock );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Read exact authoritative rows for CAS and duplicate detection; core table and prepared ID/keys, with a fixed post_id index and empty-or-literal FOR UPDATE suffix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta}{$index} WHERE post_id=%d AND meta_key IN (%s,%s) ORDER BY meta_id" . $suffix, $id, IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return $this->storage_error( $lock );
		}
		$values = array();
		foreach ( $rows as $row ) {
			if ( array_key_exists( $row['meta_key'], $values ) ) {
				return $this->error( 'ambiguous', 409 );
			}
			$values[ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] );
		}
		if ( isset( $values[ IC_EPC_Full_Layout::ENABLED ] ) && '1' !== $values[ IC_EPC_Full_Layout::ENABLED ] ) {
			return $this->error( 'flag', 409 );
		}
		if ( isset( $values[ IC_EPC_Full_Layout::OVERRIDE ] ) && is_wp_error( IC_EPC_Full_Layout::instance()->validate_layout( $values[ IC_EPC_Full_Layout::OVERRIDE ] ) ) ) {
			return $this->error( 'override', 409 );
		}
		$values = array_intersect_key( array_replace( array_fill_keys( $this->keys(), null ), $values ), $values );
		$data   = IC_EPC_Full_Layout_Data::snapshot( $id, $lock );
		if ( is_wp_error( $data ) ) {
			return $lock && 500 === ( $data->get_error_data()['status'] ?? 0 ) ? $this->storage_error( true ) : $data;
		}
		$providers = IC_EPC_Full_Layout_Data::provider_snapshots( $id, $lock );
		if ( is_wp_error( $providers ) ) {
			return $lock && 500 === ( $providers->get_error_data()['status'] ?? 0 ) ? $this->storage_error( true ) : $providers; }
		$provider_cas = array();
		foreach ( $providers as $name => $snapshot ) {
			$provider_cas[ $name ] = $snapshot['cas']; }
		return array(
			'post'          => $post,
			'rows'          => $rows,
			'values'        => $values,
			'data'          => $data,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deterministic in-memory SHA256 input from database scalar rows; this tuple is never stored or unserialized.
			'providers'     => $providers,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deterministic in-memory SHA256 input from database scalar rows; this tuple is never stored or unserialized.
			'storage_token' => hash( 'sha256', serialize( array( $post, $rows, $data['rows'], $providers ) ) ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deterministic in-memory SHA256 input from database scalar rows; this tuple is never stored or unserialized.
			'token'         => hash( 'sha256', serialize( array( $post, $rows, $data['cas_rows'], $provider_cas, IC_EPC_Full_Layout_Data::projection_signature() ) ) ),
		);
	}

	/**
	 * Read edit-authorized layered state without description or layout bodies.
	 *
	 * @param int $id Product ID.
	 * @return array|WP_Error Body-free layered state or authorization/storage error.
	 */
	public function state( $id ) {
		$allowed = $this->authorize( $id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$raw = $this->raw_state( $id );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$layout = IC_EPC_Full_Layout::instance()->resolve_layout( $id );
		if ( is_wp_error( $layout ) ) {
			return $layout;
		}
		$result                = array_intersect_key( $layout, array_flip( array( 'schema_version', 'enabled', 'source', 'source_id', 'source_status', 'inherited_source', 'inherited_source_id', 'source_generation', 'fingerprint', 'inherited_fingerprint', 'warnings' ) ) );
		$result['state_token'] = $raw['token'];
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Existing EPC settings capability granted by catalog role setup; this service introduces no new role or capability.
		$result['can_edit_default'] = current_user_can( 'manage_product_settings' );
		$result['management_url']   = $result['can_edit_default'] ? IC_EPC_Product_Layout_Admin::management_url() : '';
		return $result;
	}

	/**
	 * Require an editable supported catalog product and optionally its native nonce.
	 *
	 * @param int         $id Parent product ID.
	 * @param string|null $nonce Nonce to verify; null is reserved for trusted read authorization.
	 * @param string      $action Core nonce action.
	 * @return true|WP_Error Authorization decision.
	 */
	private function authorize( $id, $nonce = null, $action = 'wp_rest' ) {
		$post = get_post( $id );
		if ( ! ic_epc_full_layout_editor_available() ) {
			return $this->error( 'disabled', 403 );
		}
		if ( ! $post || 'al_product' !== get_quasi_post_type( $post->post_type ) || wp_is_post_revision( $id ) ) {
			return $this->error( 'product', 404 );
		}
		if ( ! current_user_can( 'edit_post', $id ) || ( null !== $nonce && ! wp_verify_nonce( $nonce, $action ) ) ) {
			return $this->error( 'forbidden', 403 );
		}
		return true;
	}

	/**
	 * Verify all core tables participating in the atomic lock boundary.
	 *
	 * @return bool Whether all authoritative tables support InnoDB transactions.
	 */
	private function transactional_storage() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic storage safety requires live table engines, not cached metadata; all core table names are prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s)', $wpdb->posts, $wpdb->postmeta, $wpdb->options ), ARRAY_A );
		return ! $wpdb->last_error && 3 === count( $rows ) && 3 === count(
			array_filter(
				$rows,
				static function ( $row ) {
					return 'INNODB' === strtoupper( $row['ENGINE'] );
				}
			)
		);
	}

	/**
	 * Open a private boundary without committing an ambient transaction.
	 *
	 * @return array|WP_Error Owned transaction or unique ambient savepoint descriptor.
	 */
	private function begin() {
		global $wpdb;
		$name = 'ic_epc_pair_' . str_replace( '-', '', wp_generate_uuid4() );
		$old  = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Probe the current connection without committing caller work; identifier is exclusively a fixed prefix and internally generated UUID hex, never request data.
		$created = $wpdb->query( 'SAVEPOINT ' . $name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Release only the liveness probe from the preceding statement; same private prefix/UUID identifier, and transaction results cannot be cached.
		$ambient = false !== $created && false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $name );
		$wpdb->suppress_errors( $old );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Open the isolated boundary using constant transaction control or the locally generated prefix/UUID savepoint; no external SQL fragment.
		if ( false === $wpdb->query( $ambient ? 'SAVEPOINT ' . $name : 'START TRANSACTION' ) ) {
			return $this->error( 'storage', 500 );
		}
		return array(
			'ambient' => $ambient,
			'name'    => $name,
		);
	}

	/**
	 * Close only the transaction or savepoint owned by this service.
	 *
	 * @param array $boundary Private descriptor created exclusively by begin().
	 * @param bool  $commit Whether the paired operation passed its postconditions.
	 * @return bool Whether transaction control succeeded.
	 */
	private function finish( $boundary, $commit ) {
		global $wpdb;
		if ( $boundary['ambient'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Rollback only the private savepoint descriptor created by begin(); its name is a fixed prefix/internal UUID, not caller or request data.
			if ( ! $commit && false === $wpdb->query( 'ROLLBACK TO SAVEPOINT ' . $boundary['name'] ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Release only the same private prefix/UUID savepoint from begin(); preserve the ambient transaction and avoid caching transaction control.
			return false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $boundary['name'] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Owned transaction control is exclusively the literal COMMIT or ROLLBACK; there is no interpolated value and no cacheable result.
		return false !== $wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' );
	}

	/**
	 * Preserve a preparation query's numeric driver error before cleanup queries.
	 *
	 * @param bool $capture Whether this is a locking preparation query.
	 * @return WP_Error Body-free storage failure.
	 */
	private function storage_error( $capture = true ) {
		global $wpdb;
		if ( $capture && $wpdb->last_error && $wpdb instanceof wpdb && $wpdb->dbh instanceof mysqli ) {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- Read the driver error from the active wpdb connection to classify an owned retry; no query is issued.
			$this->preparation_errno = mysqli_errno( $wpdb->dbh );
		}
		return $this->error( 'storage', 500 );
	}

	/**
	 * Check the current uncached edit lock inside the product boundary.
	 *
	 * @param int $id Locked product ID.
	 * @return bool|WP_Error Whether another actor has an active lock, or a storage error.
	 */
	private function locked( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The active edit lock must be current inside the boundary; core table and prepared product ID only.
		$lock = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id) WHERE post_id=%d AND meta_key='_edit_lock' ORDER BY meta_id DESC LIMIT 1 FOR UPDATE", $id ) );
		if ( $wpdb->last_error ) {
			return $this->storage_error();
		}
		$parts = explode( ':', (string) $lock );
		return isset( $parts[1] ) && get_current_user_id() !== (int) $parts[1] && (int) $parts[0] > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 );
	}

	/**
	 * Lock persisted selection and source before option/type/filter consistent reads.
	 *
	 * @param int $id Product whose inherited source is being resolved.
	 * @return true|WP_Error Whether all source locks succeeded.
	 */
	private function lock_source( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock and read the authoritative selector before any consistent resolver read; core table and prepared constant name only.
		$option = $wpdb->get_row( $wpdb->prepare( "SELECT option_id,option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", IC_EPC_Product_Layouts::OPTION ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return $this->storage_error();
		}
		$persisted = $option ? maybe_unserialize( $option['option_value'] ) : 0;
		if ( is_numeric( $persisted ) && (int) $persisted > 0 ) {
			$locked = $this->lock_source_row( (int) $persisted );
			if ( is_wp_error( $locked ) ) {
				return $locked;
			}
		}
		wp_cache_delete( IC_EPC_Product_Layouts::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$type     = get_post_type( $id );
		$selected = apply_filters( 'ic_epc_product_default_layout_id', get_option( IC_EPC_Product_Layouts::OPTION, 0 ), $type, $id );
		if ( is_numeric( $selected ) && (int) $selected > 0 && (int) $selected !== (int) $persisted ) {
			$locked = $this->lock_source_row( (int) $selected );
			if ( is_wp_error( $locked ) ) {
				return $locked;
			}
		}
		$assigned = IC_EPC_Full_Layout::assigned_layout_id( $id, (string) $type );
		if ( $assigned > 0 && $assigned !== (int) $selected && $assigned !== (int) $persisted ) {
			return $this->lock_source_row( $assigned );
		}
		return true;
	}

	/** Lock the shared selector before taking any product-specific locks or snapshots. */
	private function lock_selector() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A current locking read of the prepared constant selector orders shared resources before product metadata; no consistent read or option write.
		$wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", IC_EPC_Product_Layouts::OPTION ) );
		return $wpdb->last_error ? $this->storage_error() : true;
	}

	/**
	 * Lock one numeric source and refresh only its cache after successful locking.
	 *
	 * @param int $id Persisted or filtered source ID.
	 * @return true|WP_Error Lock success or storage error.
	 */
	private function lock_source_row( $id ) {
		global $wpdb;
		$this->preparation_sources[] = $id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the numeric persisted/filtered source before any generation read; core table and prepared source ID only.
		$wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $id ) );
		if ( $wpdb->last_error ) {
			return $this->storage_error();
		}
		clean_post_cache( $id );
		return true;
	}

	/**
	 * Apply the validated pair and verify its exact presence and bytes.
	 *
	 * @param int   $id Parent or native recovery revision ID.
	 * @param array $values Validated authoritative values; missing keys are deleted.
	 * @return bool Whether uncached storage matches the intended pair.
	 */
	private function pair( $id, $values ) {
		foreach ( $this->keys() as $key ) {
			if ( array_key_exists( $key, $values ) ) {
				update_metadata( 'post', $id, $key, wp_slash( $values[ $key ] ) );
			} else {
				delete_metadata( 'post', $id, $key );
			}
		}
		$stored = $this->raw_state( $id );
		return ! is_wp_error( $stored ) && $stored['values'] === $values;
	}

	/**
	 * Resolve only the declared layout and flag operations.
	 *
	 * @param array           $raw Locked current product tuple.
	 * @param WP_REST_Request $request Validated native envelope and meta request.
	 * @param array           $layout Current resolved inherited and saved layout context.
	 * @return array|WP_Error Intended authoritative values or invalid-operation error.
	 */
	private function desired( $raw, $request, $layout ) {
		$envelope  = $request['ic_epc_layout_save'];
		$meta      = $request['meta'] ?? array();
		$values    = $raw['values'];
		$override  = IC_EPC_Full_Layout::OVERRIDE;
		$flag      = IC_EPC_Full_Layout::ENABLED;
		$operation = $envelope['layout_operation'];
		if ( 'set' === $operation ) {
			$valid = IC_EPC_Full_Layout::instance()->validate_layout( $meta[ $override ] ?? null );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$stored_baseline = IC_EPC_Product_Tabs::baseline( (int) $request['id'] );
			$baseline        = $values[ $override ] ?? $stored_baseline['layout'];
			$scope           = isset( $values[ $override ] ) ? 'product:' . (int) $request['id'] : $stored_baseline['scope'];
			$tabs            = IC_EPC_Product_Tabs::validate_save( $valid['layout'], $baseline, $scope );
			if ( is_wp_error( $tabs ) ) {
				return $tabs; }
			$equal = IC_EPC_Layout_Canonicalizer::compare( $valid['layout'], $layout['inherited_layout'], $values[ $override ] ?? null );
			if ( $equal['inherited_equal'] ) {
				unset( $values[ $override ] );
			} elseif ( ! $equal['override_equal'] ) {
				$values[ $override ] = $valid['layout'];
			}
		} elseif ( 'reset' === $operation ) {
			if ( isset( $meta[ $override ] ) ) {
				return $this->error( 'operation' );
			}
			unset( $values[ $override ] );
		} elseif ( array_key_exists( $override, $meta ) && ( $values[ $override ] ?? '' ) !== $meta[ $override ] ) {
			return $this->error( 'operation' );
		}
		$enabled = $envelope['enabled_operation'];
		if ( 'enable' === $enabled ) {
			$values[ $flag ] = '1';
		} elseif ( 'disable' === $enabled ) {
			unset( $values[ $flag ] );
		}
		if ( array_key_exists( $flag, $meta ) && rest_sanitize_boolean( $values[ $flag ] ?? false ) !== $meta[ $flag ] ) {
			return $this->error( 'operation' );
		}
		// Use a stable key order, independent of operation sequence.
		return array_intersect_key( array_replace( array_fill_keys( $this->keys(), null ), $values ), $values );
	}

	/**
	 * Check validated provider edits for a value, including zero and nested fields.
	 *
	 * @param mixed $value Submitted field value or collection of field values.
	 * @return bool Whether the value contains product data.
	 */
	private static function has_inline_value( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_inline_value( $item ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) ? '' !== trim( $value ) : is_int( $value ) || is_float( $value ) || true === $value;
	}

	/**
	 * Wrap one resolved native REST write in the paired save boundary.
	 *
	 * @param WP_REST_Request $request Validated item update or autosave request.
	 * @param array           $handler Resolved native handler with its original callback.
	 * @return WP_REST_Response|WP_Error Original native response or paired-save failure.
	 */
	public function save_native( $request, $handler ) {
		$id      = (int) $request['id'];
		$allowed = $this->authorize( $id, (string) $request->get_header( 'X-WP-Nonce' ) );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$native = $this->native( $request->get_route(), $handler );
		if ( ! $native || 'create' === $native['kind'] ) {
			return $this->error( 'route' );
		}
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'version'           => array(
					'type' => 'integer',
					'enum' => array( 1 ),
				),
				'expected_state'    => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				),
				'source_generation' => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				),
				'layout_operation'  => array(
					'type' => 'string',
					'enum' => array( 'keep', 'set', 'reset' ),
				),
				'enabled_operation' => array(
					'type' => 'string',
					'enum' => array( 'keep', 'enable', 'disable' ),
				),
			),
			'required'             => array( 'version', 'expected_state', 'source_generation', 'layout_operation', 'enabled_operation' ),
		);
		$valid  = rest_validate_value_from_schema( $request['ic_epc_layout_save'], $schema, 'ic_epc_layout_save' );
		if ( is_wp_error( $valid ) ) {
			return $this->error( 'envelope' );
		}
		$prepared = IC_EPC_Full_Layout_Preparation::prepare( $native['controller'], $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		if ( ! $this->transactional_storage() ) {
			return $this->error( 'storage', 500 );
		}
		return $this->boundary(
			$id,
			$request['ic_epc_layout_save']['expected_state'],
			function ( $before ) use ( $id, $request, $handler, $native ) {
				$layout = IC_EPC_Full_Layout::instance()->resolve_layout( $id );
				if ( is_wp_error( $layout ) ) {
					return $layout;
				}
				$envelope = $request['ic_epc_layout_save'];
				if ( ( 'reset' === $envelope['layout_operation'] || ( 'set' === $envelope['layout_operation'] && ! isset( $before['values'][ IC_EPC_Full_Layout::OVERRIDE ] ) ) ) && ! hash_equals( $layout['source_generation'], $envelope['source_generation'] ) ) {
					return $this->error( 'source_conflict', 409 );
				}
				$values = $this->desired( $before, $request, $layout );
				if ( is_wp_error( $values ) ) {
					return $values;
				}
				$post   = get_post( $id );
				$inline = isset( $values[ IC_EPC_Full_Layout::ENABLED ] ) || isset( $before['values'][ IC_EPC_Full_Layout::ENABLED ] );
				$image  = $before['data']['image'];
				if ( $inline && null !== $request->get_param( 'featured_media' ) ) {
					$image = IC_EPC_Full_Layout_Data::validate_image( $request['featured_media'], $id );
					if ( is_wp_error( $image ) ) {
						return $image;
					}
				}
				$has_inline_data = $inline && null !== $request->get_param( 'featured_media' ) && 0 < $image;
				$identifiers     = array_intersect_key( $before['data'], array_flip( array( 'sku', 'mpn', 'size_length', 'size_width', 'size_height', 'weight' ) ) );
				$parent_fields   = array(
					'sku' => true,
					'mpn' => true,
				);
				if ( $inline ) {
					foreach ( $identifiers as $field => $value ) {
						if ( array_key_exists( '_' . $field, $request['meta'] ?? array() ) ) {
							if ( ! IC_EPC_Full_Layout_Data::inline_writable( $field ) ) {
								// The editor never offers a field without its normalizer; keep the stored value.
								continue; }
							$candidate = $request['meta'][ '_' . $field ];
							if ( ! is_string( $candidate ) ) {
								return $this->error( 'field', 400 ); }
							$identifiers[ $field ]   = in_array( $field, IC_EPC_Full_Layout_Data::measurement_fields(), true ) ? IC_EPC_Full_Layout_Data::normalize_measurement( $candidate, $field ) : call_user_func( 'ic_normalize_product_' . $field, $candidate );
							$has_inline_data         = $has_inline_data || '' !== $identifiers[ $field ];
							$parent_fields[ $field ] = true;
						}
					}
				}
				$price  = $before['data']['price'];
				$format = $request['ic_epc_inline_price_format'] ?? 'canonical';
				if ( ! in_array( $format, array( 'canonical', 'locale' ), true ) ) {
					return IC_EPC_Full_Layout_Data::provider_error(); }
				if ( $inline && array_key_exists( '_price', $request['meta'] ?? array() ) && IC_EPC_Full_Layout_Data::inline_writable( 'price' ) ) {
					$submitted_price = $request['meta']['_price'];
					// An untouched rounded locale echo must preserve the exact stored price.
					if ( 'locale' !== $format || $submitted_price !== IC_EPC_Full_Layout_Data::price_locale( $price ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve exact mixed legacy price comparison semantics.
						$price = ic_normalize_product_price( $submitted_price, $format );
						if ( is_wp_error( $price ) ) {
							return $price; }
					}
					$has_inline_data = $has_inline_data || '' !== $price;
				}
				$provider_intents = $request['ic_epc_inline_providers'] ?? array();
				$providers        = $inline ? IC_EPC_Full_Layout_Data::prepare_providers(
					$id,
					$before['providers'],
					$provider_intents,
					array(
						'operation'   => 'autosave' === $native['kind'] ? 'autosave' : 'update',
						'base_price'  => $before['data']['price'],
						'final_price' => $price,
					)
				) : array();
				if ( is_wp_error( $providers ) ) {
					return $providers; }
				$allow_field_only_draft = false;
				if ( $inline && 'update' === $native['kind'] && in_array( $post->post_status, array( 'auto-draft', 'draft' ), true ) && ic_epc_full_layout_product_editor_available() ) {
					foreach ( $provider_intents as $intent ) {
						$has_inline_data = $has_inline_data || self::has_inline_value( $intent['changes'] ?? array() );
					}
					$allow_field_only_draft = $has_inline_data;
				}
				unset( $request['ic_epc_inline_providers'], $request['ic_epc_inline_price_format'] );
				$recovery = 'autosave' === $native['kind'] && ! ( in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) && get_current_user_id() === (int) $post->post_author );
				$meta     = $request['meta'] ?? array();
				if ( $inline ) {
					if ( isset( $meta['_thumbnail_id'] ) && (int) $meta['_thumbnail_id'] !== $image ) {
						return $this->error( 'conflict', 409 );
					}
					unset( $meta['_thumbnail_id'], $meta['_sku'], $meta['_mpn'], $meta['_price'], $meta['_size_length'], $meta['_size_width'], $meta['_size_height'], $meta['_weight'], $request['featured_media'] );
				}
				foreach ( $this->keys() as $key ) {
					unset( $meta[ $key ] );
				}
				if ( $recovery ) {
					// Core uses this complete pair for layout-only difference detection.
					foreach ( $this->keys() as $key ) {
						$meta[ $key ] = IC_EPC_Full_Layout::ENABLED === $key ? isset( $values[ $key ] ) : ( $values[ $key ] ?? '' );
					}
				} elseif ( ! $this->pair( $id, $values ) ) {
					return $this->error( 'meta_write', 500 );
				}
				if ( $inline ) {
					if ( $recovery ) {
						// Core's native difference detection must see image-only edits.
						$meta['_thumbnail_id'] = $image;
						foreach ( $identifiers as $field => $value ) {
							$meta[ '_' . $field ] = $value; }
						$meta['_price']                            = $price;
						$meta[ IC_EPC_Full_Layout_Data::COVERAGE ] = IC_EPC_Full_Layout_Data::coverage();
					} elseif ( ! IC_EPC_Full_Layout_Data::persist_image( $id, $image ) || ! IC_EPC_Full_Layout_Data::persist_identifiers( $id, array_intersect_key( $identifiers, $parent_fields ) ) || ! IC_EPC_Full_Layout_Data::persist_price( $id, $price ) || ! IC_EPC_Full_Layout_Data::persist_providers( $id, $providers ) ) {
						return $this->error( 'image_write', 500 );
					}
				}
				$request->set_param( 'meta', $meta );
				$expected = null;
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Retain the four-argument native wp_insert_post_data signature while observing only final sanitized data and identity.
				$capture = function ( $data, $postarr, $unsanitized, $update ) use ( $id, $recovery, &$expected ) {
					if ( ( ! $recovery && (int) ( $postarr['ID'] ?? 0 ) === $id ) || ( $recovery && 'revision' === $data['post_type'] && (int) $data['post_parent'] === $id ) ) {
						$expected = array(
							'post_content' => wp_unslash( $data['post_content'] ),
							'post_excerpt' => wp_unslash( $data['post_excerpt'] ),
						);
					}
					return $data;
				};
				// Only the authorized native draft update may skip core's text-only emptiness check.
				$allow_inline     = static function ( $empty, $postarr ) use ( $id, $post ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.emptyFound -- Native wp_insert_post_empty_content callback parameter name.
					if ( (int) ( $postarr['ID'] ?? 0 ) === $id && $post->post_type === $postarr['post_type'] && 'draft' === $postarr['post_status'] && empty( $postarr['post_title'] ) && empty( $postarr['post_content'] ) && empty( $postarr['post_excerpt'] ) ) {
						return false;
					}
					return $empty;
				};
				$created_revision = null;
				add_filter( 'wp_insert_post_data', $capture, PHP_INT_MAX, 4 );
				if ( $allow_field_only_draft ) {
					add_filter( 'wp_insert_post_empty_content', $allow_inline, PHP_INT_MAX, 2 );
				}
				try {
					$callback = static function () use ( $handler, $request ) {
						return call_user_func( $handler['callback'], $request );
					};
					$response = $inline ? IC_EPC_Full_Layout_Data::with_history( $post->post_type, $callback, $recovery ? 0 : $id, $image, $created_revision ) : $callback();
				} finally {
					if ( $allow_field_only_draft ) {
						remove_filter( 'wp_insert_post_empty_content', $allow_inline, PHP_INT_MAX );
					}
					remove_filter( 'wp_insert_post_data', $capture, PHP_INT_MAX );
				}
				if ( is_wp_error( $response ) || ( $response instanceof WP_HTTP_Response && $response->get_status() >= 400 ) ) {
					return is_wp_error( $response ) ? $response : $this->error( 'native_response', 500 );
				}
				$data = $response instanceof WP_HTTP_Response ? $response->get_data() : null;
				if ( ! is_array( $data ) || empty( $data['id'] ) ) {
					return $this->error( 'native_response', 500 );
				}
				$storage_id = (int) $data['id'];
				if ( $recovery ) {
					$autosave = wp_get_post_autosave( $id, get_current_user_id() );
					if ( ! $autosave || (int) $autosave->ID !== $storage_id || get_current_user_id() !== (int) $autosave->post_author || ! wp_is_post_autosave( $storage_id ) ) {
						return $this->error( 'autosave_target', 500 );
					}
					if ( ! $this->pair( $storage_id, $values ) ) {
						return $this->error( 'meta_write', 500 );
					}
					if ( $inline && ( ! IC_EPC_Full_Layout_Data::persist_image( $storage_id, $image, true ) || ! IC_EPC_Full_Layout_Data::persist_identifiers( $storage_id, $identifiers, true ) || ! IC_EPC_Full_Layout_Data::persist_price( $storage_id, $price, true ) ) ) {
						return $this->error( 'image_write', 500 );
					}
					if ( null === $expected ) {
						// Core may reuse an unchanged autosave. Preparation is still native.
						$prepared = IC_EPC_Full_Layout_Preparation::prepare( $native['controller'], $request );
						$expected = array(
							'post_content' => $prepared->post_content ?? $before['post']['post_content'],
							'post_excerpt' => $prepared->post_excerpt ?? $before['post']['post_excerpt'],
						);
					}
					$parent = $this->raw_state( $id );
					if ( is_wp_error( $parent ) || $parent !== $before ) {
						return $this->error( 'parent_changed', 500 );
					}
				} elseif ( $storage_id !== $id ) {
					return $this->error( 'native_target', 500 );
				}
				$after = $this->raw_state( $storage_id );
				if ( is_wp_error( $after ) || null === $expected || array_intersect_key( $after['post'], $expected ) !== $expected || $after['values'] !== $values ) {
					return $this->error( 'postcondition', 500 );
				}
				if ( $inline && ( $after['data']['image'] !== $image || ( ! $recovery && ! IC_EPC_Full_Layout_Data::preserves_unrelated_bundle( $before['data'], $after['data'] ) ) || array_diff_assoc( $identifiers, $after['data'] ) || $after['data']['sku'] !== $identifiers['sku'] || $after['data']['mpn'] !== $identifiers['mpn'] || $after['data']['price'] !== $price || ( ! $recovery && ! IC_EPC_Full_Layout_Data::verify_providers( $id, $providers ) ) || ! IC_EPC_Full_Layout_Data::covers( $after['data'], 'mpn' ) ) ) {
					return $this->error( 'image_postcondition', 500 );
				}
				if ( ! $recovery && 'autosave' !== $native['kind'] && ! $this->history_matches( $id, $after, $inline, $created_revision ) ) {
					return $this->error( 'history', 500 );
				}
				return array(
					'response'       => $response,
					'notify'         => ! $recovery,
					'operation'      => 'autosave' === $native['kind'] ? 'autosave' : 'update',
					'storage_id'     => $storage_id,
					'providers'      => $recovery ? array() : $providers,
					'changed_fields' => $inline ? array_keys(
						array_filter(
							array(
								'price'       => $price !== $before['data']['price'],
								'size_length' => $identifiers['size_length'] !== $before['data']['size_length'],
								'size_width'  => $identifiers['size_width'] !== $before['data']['size_width'],
								'size_height' => $identifiers['size_height'] !== $before['data']['size_height'],
								'weight'      => $identifiers['weight'] !== $before['data']['weight'],
								'image'       => $image !== $before['data']['image'],
								'sku'         => $identifiers['sku'] !== $before['data']['sku'],
								'mpn'         => $identifiers['mpn'] !== $before['data']['mpn'],
								'excerpt'     => $after['post']['post_excerpt'] !== $before['post']['post_excerpt'],
							)
						)
					) : array(),
				);
			},
			function () use ( $id ) {
				return $this->lock_source( $id );
			}
		);
	}

	/**
	 * Verify the latest locked native revision against the committed candidate pair.
	 *
	 * @param int      $id Parent product ID.
	 * @param array    $after Uncached candidate parent tuple inside the boundary.
	 * @param bool     $inline Whether inline data is present.
	 * @param int|null $created_revision Native revision created by this operation, when present.
	 * @return bool Whether native history suppression applies or its stored pair matches.
	 */
	private function history_matches( $id, $after, $inline = false, $created_revision = null ) {
		if ( 'auto-draft' === get_post_status( $id ) || ! wp_revisions_enabled( get_post( $id ) ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return true;
		}
		global $wpdb;
		// A new native revision is authoritative even when the clock or imported dates
		// sort an older row first. If core created none, retain its latest-date baseline.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic history postconditions require the current locked native revision row; core table and prepared parent/autosave prefix only.
		$revision_id = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent=%d AND post_type='revision' AND post_status='inherit' AND post_name NOT LIKE %s AND (%d=0 OR ID=%d) ORDER BY post_date DESC,ID DESC LIMIT 1 FOR UPDATE", $id, $wpdb->esc_like( $id . '-autosave' ) . '%', (int) $created_revision, (int) $created_revision ) );
		if ( ! $revision_id || $wpdb->last_error ) {
			return false;
		}
		$stored  = $this->raw_state( (int) $revision_id, true );
		$matches = ! is_wp_error( $stored ) && $stored['post']['post_content'] === $after['post']['post_content'] && $stored['post']['post_excerpt'] === $after['post']['post_excerpt'] && $stored['values'] === $after['values'] && ( ! $inline || ( $stored['data']['image'] === $after['data']['image'] && ! array_diff_assoc( array_intersect_key( $stored['data'], array_flip( array( 'sku', 'mpn', 'size_length', 'size_width', 'size_height', 'weight' ) ) ), $after['data'] ) && $stored['data']['sku'] === $after['data']['sku'] && $stored['data']['mpn'] === $after['data']['mpn'] && $stored['data']['price'] === $after['data']['price'] && IC_EPC_Full_Layout_Data::covers( $stored['data'], 'mpn' ) ) );
		return $matches;
	}

	/**
	 * Retry only fully rolled-back read-only preparation on owned transactions.
	 *
	 * @param int           $id Parent product ID.
	 * @param string|null   $token Original expected state, preserved across attempts.
	 * @param callable      $callback Work which must never be replayed.
	 * @param callable|null $prepare Optional read-only lock preparation.
	 * @return mixed Native result or body-free save error.
	 */
	private function boundary( $id, $token, $callback, $prepare = null ) {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$retry  = false;
			$result = $this->boundary_attempt( $id, $token, $callback, $prepare, $retry );
			if ( ! $retry || 2 === $attempt ) {
				return $result;
			}
			usleep( 10000 * ( $attempt + 1 ) );
		}
		return $this->error( 'storage', 500 );
	}

	/**
	 * Execute one preparation/work attempt and close only its owned boundary.
	 *
	 * @param int           $id Parent product ID.
	 * @param string|null   $token Expected SHA256 product token; null for an authorized restore without CAS.
	 * @param callable      $callback Native operation returning response and completion metadata.
	 * @param callable|null $prepare Read-only lock preparation before work.
	 * @param bool          $retry Whether a fresh owned attempt is safe after rollback.
	 * @return mixed Native operation result or rolled-back error.
	 * @throws Throwable A completion listener exception after physical commit is propagated, never reported as a rolled-back native failure.
	 */
	private function boundary_attempt( $id, $token, $callback, $prepare, &$retry ) {
		global $wpdb;
		$retry                     = false;
		$this->preparation_errno   = 0;
		$this->preparation_sources = array();
		$boundary                  = $this->begin();
		if ( is_wp_error( $boundary ) ) {
			return $boundary;
		}
		$touched = array( $id );
		$observe = function ( $post_id, $post ) use ( $id, &$touched ) {
			if ( (int) $post_id === $id || ( 'revision' === $post->post_type && (int) $post->post_parent === $id ) ) {
				$touched[] = (int) $post_id;
			}
		};
		add_action( 'wp_after_insert_post', $observe, PHP_INT_MAX, 2 );
		$closed    = false;
		$preparing = true;
		try {
			// Acquire shared resources before product/meta ranges. Taking them later
			// lets one editor hold a shared row while waiting on another product's gap.
			$shared = $this->lock_selector();
			if ( is_wp_error( $shared ) ) {
				return $shared;
			}
			$shared = IC_EPC_Full_Layout_Data::lock_providers( $id );
			if ( is_wp_error( $shared ) ) {
				return 500 === ( $shared->get_error_data()['status'] ?? 0 ) ? $this->storage_error() : $shared;
			}
			$before = $this->raw_state( $id, true );
			if ( is_wp_error( $before ) ) {
				return $before;
			}
			$locked = $this->locked( $id );
			if ( is_wp_error( $locked ) ) {
				return $locked;
			}
			if ( $locked ) {
				return $this->error( 'locked', 409 );
			}
			if ( null !== $token && ! hash_equals( $before['token'], $token ) ) {
				return $this->error( 'conflict', 409 );
			}
			$prepared = $prepare ? $prepare( $before ) : null;
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			// No retry can cross this point: with_product and the work callback may write.
			$preparing = false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate cache invalidation IDs only after authoritative locks, so this consistent read cannot create a stale pre-lock snapshot.
			$touched = array_merge( $touched, $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='revision' AND post_parent=%d", $id ) ) );
			if ( $wpdb->last_error ) {
				return $this->error( 'storage', 500 );
			}
			clean_post_cache( $id );
			$result = IC_EPC_Full_Layout_Revisions::with_product(
				$id,
				function () use ( $callback, $before, $prepared ) {
					return $callback( $before, $prepared );
				},
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! $this->finish( $boundary, true ) ) {
				return $this->error( 'commit', 500 );
			}
			$closed = true;
			if ( $result['notify'] ) {
				$state      = $this->state( $id );
				$completion = array(
					'operation'      => $result['operation'],
					'storage_id'     => $result['storage_id'],
					'changed_fields' => $result['changed_fields'] ?? array(),
					'state'          => $state,
					'providers'      => $result['providers'] ?? array(),
					'storage_token'  => $this->raw_state( $id )['storage_token'],
				);
				if ( $boundary['ambient'] ) {
					$this->pending[] = array( $id, $completion );
				} else {
					IC_EPC_Full_Layout_Data::complete_providers( $id, $completion['providers'], $completion );
					do_action( 'ic_epc_full_layout_saved', $id, array_diff_key( $completion, array_flip( array( 'providers', 'storage_token' ) ) ) );
				}
			}
			return $result['response'];
		} catch ( Throwable $error ) {
			if ( $closed ) {
				// A committed save cannot be represented as a rolled-back native failure.
				throw $error;
			}
			return $this->error( 'native_failure', 500 );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Collect generated IDs before rollback removes them so their caches are invalidated; uncached core table with prepared parent ID only.
			$touched     = array_merge( $touched, $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='revision' AND post_parent=%d", $id ) ) );
			$cleanup_ok  = ! $wpdb->last_error;
			$rolled_back = $closed || $this->finish( $boundary, false );
			$retry       = ! $closed && $rolled_back && $cleanup_ok && $preparing && ! $boundary['ambient'] && in_array( $this->preparation_errno, array( 1020, 1213, 1205 ), true );
			remove_action( 'wp_after_insert_post', $observe, PHP_INT_MAX );
			$touched = array_merge( $touched, $this->preparation_sources );
			do_action( 'ic_epc_inline_boundary_finished', $id );
			foreach ( array_unique( $touched ) as $post_id ) {
				clean_post_cache( $post_id );
				wp_cache_delete( $post_id, 'post_meta' );
			}
			if ( ! $closed && ( ! $rolled_back || ! $cleanup_ok ) ) {
				return $this->error( 'storage', 500 );
			}
		}
	}

	/**
	 * Publish matching ambient completions only after the outer physical commit.
	 *
	 * @return int|WP_Error Number emitted, or an active-transaction error.
	 */
	public function flush_committed() {
		global $wpdb;
		$name = 'ic_epc_flush_' . str_replace( '-', '', wp_generate_uuid4() );
		$old  = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Probe the current connection without committing caller work; identifier is exclusively a fixed prefix and internally generated UUID hex, never request data.
		$created = $wpdb->query( 'SAVEPOINT ' . $name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Check liveness only for the preceding private prefix/UUID probe; never infer a physical commit from a cached transaction result.
		$active = false !== $created && false !== $wpdb->query( 'RELEASE SAVEPOINT ' . $name );
		$wpdb->suppress_errors( $old );
		if ( $active ) {
			return $this->error( 'transaction_active', 409 );
		}
		$pending       = $this->pending;
		$this->pending = array();
		$count         = 0;
		foreach ( $pending as $entry ) {
			$raw = $this->raw_state( $entry[0] );
			if ( ! is_wp_error( $raw ) && ! is_wp_error( $entry[1]['state'] ) && hash_equals( $entry[1]['storage_token'], $raw['storage_token'] ) ) {
				IC_EPC_Full_Layout_Data::complete_providers( $entry[0], $entry[1]['providers'], $entry[1] );
				do_action( 'ic_epc_full_layout_saved', $entry[0], array_diff_key( $entry[1], array_flip( array( 'providers', 'storage_token' ) ) ) );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Read one authenticated native preview description and layout identity.
	 *
	 * @param int   $id Parent product ID.
	 * @param array $args Core preview nonce and optional actor_id/revision_id constraints.
	 * @return array|WP_Error Same-identity preview pair or validation error.
	 */
	public function preview_pair( $id, $args = array() ) {
		$allowed = $this->authorize( $id, (string) ( $args['nonce'] ?? '' ), 'post_preview_' . $id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( isset( $args['actor_id'] ) && get_current_user_id() !== (int) $args['actor_id'] ) {
			return $this->error( 'preview_actor', 403 );
		}
		$autosave = wp_get_post_autosave( $id, get_current_user_id() );
		$revision = $autosave ? (int) $autosave->ID : 0;
		if ( isset( $args['revision_id'] ) && (int) $args['revision_id'] !== $revision ) {
			return $this->error( 'preview_revision', 403 );
		}
		if ( $autosave && ( (int) $autosave->post_parent !== (int) $id || get_current_user_id() !== (int) $autosave->post_author || ! wp_is_post_autosave( $autosave ) ) ) {
			return $this->error( 'preview_revision', 403 );
		}
		$raw = $this->raw_state( $revision ? $revision : $id );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$image = $raw['data']['image'];
		if ( $revision && ! IC_EPC_Full_Layout_Data::covers_image( $raw['data'] ) ) {
			$parent = $this->raw_state( $id );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$image = $parent['data']['image'];
		}
		$identifiers = array();
		foreach ( array( 'sku', 'mpn', 'price', 'size_length', 'size_width', 'size_height', 'weight' ) as $field ) {
			if ( $revision && ! IC_EPC_Full_Layout_Data::covers( $raw['data'], $field ) ) {
				$parent = $parent ?? $this->raw_state( $id );
				if ( is_wp_error( $parent ) ) {
					return $parent; }
				$identifiers[ $field ] = $parent['data'][ $field ];
			} else {
				$identifiers[ $field ] = $raw['data'][ $field ]; }
		}
		return array(
			'excerpt'     => $raw['post']['post_excerpt'],
			'price'       => $identifiers['price'],
			'identifiers' => array_intersect_key( $identifiers, array_flip( array( 'sku', 'mpn', 'size_length', 'size_width', 'size_height', 'weight' ) ) ),
			'product_id'  => (int) $id,
			'revision_id' => $revision,
			'description' => $raw['post']['post_content'],
			'enabled'     => isset( $raw['values'][ IC_EPC_Full_Layout::ENABLED ] ),
			'override'    => $raw['values'][ IC_EPC_Full_Layout::OVERRIDE ] ?? null,
			'image'       => $image,
		);
	}

	/**
	 * Restore a validated pair once through core within the native boundary.
	 *
	 * @param int   $revision_id Native revision ID.
	 * @param array $args Core restore nonce and optional expected_state token.
	 * @return int|WP_Error Restored parent ID or rolled-back error.
	 */
	public function restore_revision( $revision_id, $args = array() ) {
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision ) {
			return $this->error( 'revision', 404 );
		}
		$id      = (int) $revision->post_parent;
		$allowed = $this->authorize( $id, (string) ( $args['nonce'] ?? '' ), 'restore-post_' . $revision_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'read_post', $revision_id ) || ! $this->transactional_storage() ) {
			return $this->error( 'forbidden', 403 );
		}
		return $this->boundary(
			$id,
			$args['expected_state'] ?? null,
			// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Closure shape is part of the existing native callback contract.
			function ( $parent, $source ) use ( $id, $revision_id ) {
				if ( ! isset( $source['values'][ IC_EPC_Full_Layout::ENABLED ] ) && ! isset( $parent['values'][ IC_EPC_Full_Layout::ENABLED ] ) && ! $source['values'] && ! $parent['values'] ) {
					return $this->error( 'revision_context', 400 );
				}
				if ( ! $this->pair( $id, $source['values'] ) ) {
					return $this->error( 'meta_write', 500 );
				}
				$identifiers   = array();
				$parent_fields = array(
					'sku' => true,
					'mpn' => true,
				);
				foreach ( array( 'sku', 'mpn', 'size_length', 'size_width', 'size_height', 'weight' ) as $field ) {
					$covered               = IC_EPC_Full_Layout_Data::covers( $source['data'], $field );
					$identifiers[ $field ] = $covered ? $source['data'][ $field ] : $parent['data'][ $field ];
					if ( $covered ) {
						$parent_fields[ $field ] = true;
					}
				}
				$price     = IC_EPC_Full_Layout_Data::covers( $source['data'], 'price' ) ? $source['data']['price'] : $parent['data']['price'];
				$providers = IC_EPC_Full_Layout_Data::prepare_providers(
					$id,
					$parent['providers'],
					array(),
					array(
						'operation'   => 'restore',
						'base_price'  => $parent['data']['price'],
						'final_price' => $price,
					)
				);
				if ( is_wp_error( $providers ) ) {
					return $providers; }
				$image = IC_EPC_Full_Layout_Data::covers_image( $source['data'] ) ? $source['data']['image'] : $parent['data']['image'];
				if ( ! IC_EPC_Full_Layout_Data::persist_image( $id, $image ) || ! IC_EPC_Full_Layout_Data::persist_identifiers( $id, array_intersect_key( $identifiers, $parent_fields ) ) || ! IC_EPC_Full_Layout_Data::persist_price( $id, $price ) || ! IC_EPC_Full_Layout_Data::persist_providers( $id, $providers ) ) {
					return $this->error( 'image_write', 500 );
				}
				$result = IC_EPC_Full_Layout_Data::with_history(
					get_post_type( $id ),
					static function () use ( $revision_id ) {
						return wp_restore_post_revision( $revision_id );
					},
					$id,
					$image,
					$created_revision
				);
				$after  = $this->raw_state( $id );
				if ( is_wp_error( $result ) || (int) $result !== $id || is_wp_error( $after ) || $after['values'] !== $source['values'] || $after['post']['post_content'] !== $source['post']['post_content'] || $after['post']['post_excerpt'] !== $source['post']['post_excerpt'] || $after['data']['image'] !== $image || array_diff_assoc( $identifiers, $after['data'] ) || $after['data']['sku'] !== $identifiers['sku'] || $after['data']['mpn'] !== $identifiers['mpn'] || $after['data']['price'] !== $price || ! IC_EPC_Full_Layout_Data::preserves_unrelated_bundle( $parent['data'], $after['data'] ) || ! IC_EPC_Full_Layout_Data::verify_providers( $id, $providers ) || ! $this->history_matches( $id, $after, true, $created_revision ) ) {
					return $this->error( 'restore', 500 );
				}
				return array(
					'response'       => $id,
					'notify'         => true,
					'operation'      => 'restore',
					'storage_id'     => $id,
					'providers'      => $providers,
					'changed_fields' => array_keys(
						array_filter(
							array(
								'price'       => $price !== $parent['data']['price'],
								'size_length' => $identifiers['size_length'] !== $parent['data']['size_length'],
								'size_width'  => $identifiers['size_width'] !== $parent['data']['size_width'],
								'size_height' => $identifiers['size_height'] !== $parent['data']['size_height'],
								'weight'      => $identifiers['weight'] !== $parent['data']['weight'],
								'image'       => $image !== $parent['data']['image'],
								'sku'         => $identifiers['sku'] !== $parent['data']['sku'],
								'mpn'         => $identifiers['mpn'] !== $parent['data']['mpn'],
								'excerpt'     => $after['post']['post_excerpt'] !== $parent['post']['post_excerpt'],
							)
						)
					),
				);
			},
			function () use ( $revision_id ) {
				return $this->raw_state( $revision_id, true );
			}
		);
	}

	/**
	 * Turn on the block layout opt-in for one product without touching anything else.
	 *
	 * Writes only the opt-in flag inside the save boundary. The stored override,
	 * the post content and product data are kept. A product held by another
	 * user's post lock is skipped.
	 *
	 * @param int $product_id Product ID.
	 * @return true|string|WP_Error True when switched, 'already' when already on, or an error.
	 */
	public function enable_flag( $product_id ) {
		$id      = absint( $product_id );
		$allowed = $this->authorize( $id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! $this->transactional_storage() ) {
			return $this->error( 'storage', 500 );
		}
		return $this->boundary(
			$id,
			null,
			// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Same closure shape as the other boundary callers.
			function ( $parent ) use ( $id ) {
				if ( isset( $parent['values'][ IC_EPC_Full_Layout::ENABLED ] ) ) {
					return array(
						'response' => 'already',
						'notify'   => false,
					);
				}
				// Keep the stored pair order (flag first) so the read-back comparison matches.
				$values = array( IC_EPC_Full_Layout::ENABLED => '1' ) + $parent['values'];
				if ( ! $this->pair( $id, $values ) ) {
					return $this->error( 'meta_write', 500 );
				}
				$after = $this->raw_state( $id, true );
				if ( is_wp_error( $after ) || $after['values'] !== $values || $after['post']['post_content'] !== $parent['post']['post_content'] || $after['post']['post_excerpt'] !== $parent['post']['post_excerpt'] ) {
					return $this->error( 'flag', 500 );
				}
				return array(
					'response'       => true,
					'notify'         => true,
					'operation'      => 'enable',
					'storage_id'     => $id,
					'changed_fields' => array(),
				);
			}
		);
	}

	/**
	 * Intercept only native restores bearing a layered parent or revision pair.
	 *
	 * @return void
	 */
	public function admin_restore() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selection-only admin read; restore_revision() verifies the core restore-post_<revision> nonce and edit/read capabilities before any mutation.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selection-only revision lookup; restore_revision() verifies the matching core restore nonce and edit/read capabilities before any mutation.
		$revision_id = isset( $_GET['revision'] ) ? absint( $_GET['revision'] ) : 0;
		$revision    = wp_get_post_revision( $revision_id );
		if ( 'restore' !== $action || ! $revision || 'al_product' !== get_quasi_post_type( get_post_type( $revision->post_parent ) ) || ! ic_epc_full_layout_editor_available() ) {
			return;
		}
		$keys    = $this->keys();
		$bearing = false;
		foreach ( $keys as $key ) {
			$bearing = $bearing || metadata_exists( 'post', $revision_id, $key ) || metadata_exists( 'post', $revision->post_parent, $key );
		}
		if ( ! $bearing ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pass the native nonce to restore_revision(), whose authorize() call verifies restore-post_<revision> and product edit capability before writes.
		$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$result = $this->restore_revision( $revision_id, array( 'nonce' => $nonce ) );
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Message is escaped with esc_html(), title is empty, and the status is a wp_die HTTP response option rather than HTML output.
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => $result->get_error_data()['status'] ?? 500 ) );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'message'  => 5,
					'revision' => $revision_id,
				),
				get_edit_post_link( $result, 'url' )
			)
		);
		exit;
	}
}
