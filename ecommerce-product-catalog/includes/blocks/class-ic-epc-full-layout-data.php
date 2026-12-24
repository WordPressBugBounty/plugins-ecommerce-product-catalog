<?php
/**
 * Product data owned by the native Full editor save boundary.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps inline product data separate from layout identity. */
class IC_EPC_Full_Layout_Data {
	const DISCOUNT_FEATURE = 'product-discounts-2';
	const COVERAGE         = '_ic_epc_inline_data_coverage';
	/** Registered field providers. Never included in editor responses.
	 *
	 * @var array
	 */
	private $fields = array();
	/** Registered provider callbacks.
	 *
	 * @var array
	 */
	private $providers = array();
	/** Singleton registry.
	 *
	 * @var IC_EPC_Full_Layout_Data
	 */
	private static $instance;
	/** Return the neutral registry.
	 *
	 * @return IC_EPC_Full_Layout_Data
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
			add_filter( 'ic_settings_lock_extension_names', array( __CLASS__, 'discount_names' ), 100, 2 );
			self::$instance->register(
				'image',
				array(
					'property' => 'featured_media',
					'validate' => array( __CLASS__, 'validate_image' ),
					'schema'   => array( 'type' => 'integer' ),
				)
			);
			self::$instance->register(
				'excerpt',
				array(
					'property'     => 'excerpt',
					'validate'     => array( __CLASS__, 'validate_text' ),
					'schema'       => array( 'type' => 'string' ),
					'box_controls' => array(
						'selector' => '[name="excerpt"]',
						'name'     => 'excerpt',
					),
				)
			);
			foreach ( array( 'sku', 'mpn' ) as $field ) {
				self::$instance->register(
					$field,
					array(
						'property'     => 'meta._' . $field,
						'validate'     => 'ic_normalize_product_' . $field,
						'schema'       => array( 'type' => 'string' ),
						'box_controls' => array(
							'selector' => '[name="_' . $field . '"]',
							'name'     => '_' . $field,
						),
					)
				);
			}
			self::$instance->register(
				'price',
				array(
					'property'     => 'meta._price',
					'validate'     => 'ic_normalize_product_price',
					'schema'       => array( 'type' => 'string' ),
					'box_controls' => array(
						'selector' => '[name="_price"]',
						'name'     => '_price',
					),
				)
			);
			foreach ( self::measurement_fields() as $field ) {
				self::$instance->register(
					$field,
					array(
						'property'     => 'meta._' . $field,
						'validate'     => static function ( $value ) use ( $field ) {
							return self::normalize_measurement( $value, $field ); },
						'schema'       => array( 'type' => 'string' ),
						'box_controls' => array(
							'selector' => '[name="_' . $field . '"]',
							'name'     => '_' . $field,
						),
					)
				);
			}

			do_action( 'ic_epc_register_inline_product_data', self::$instance );
		}
		return self::$instance;
	}
	/** Register an explicit field provider; callbacks never travel over REST.
	 *
	 * @param string $id Field identity.
	 * @param array  $descriptor Native property and validation callback.
	 * @return bool Whether accepted.
	 */
	public function register( $id, $descriptor ) {
		if ( ! is_string( $id ) || sanitize_key( $id ) !== $id || '' === $id || isset( $this->fields[ $id ] ) || ! is_array( $descriptor ) || empty( $descriptor['property'] ) || ! is_string( $descriptor['property'] ) || ! is_callable( $descriptor['validate'] ?? null ) ) {
			return false;
		}
		if ( ! preg_match( '/^(?:featured_media|excerpt|meta\._[a-zA-Z0-9_]+)$/', $descriptor['property'] ) || array_diff( array_keys( $descriptor ), array( 'property', 'schema', 'authorize', 'validate', 'normalize', 'storage', 'revisioned', 'box_controls' ) ) ) {
			return false; }
		if ( empty( $descriptor['schema']['type'] ) || ! in_array( $descriptor['schema']['type'], array( 'string', 'integer', 'number', 'boolean' ), true ) || ( isset( $descriptor['authorize'] ) && ! is_callable( $descriptor['authorize'] ) ) ) {
			return false;
		}
		if ( array_diff( array_keys( $descriptor['schema'] ), array( 'type', 'enum', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern' ) ) ) {
			return false; }
		foreach ( $descriptor['schema'] as $key => $value ) {
			if ( 'enum' === $key ? ( ! is_array( $value ) || count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) : ! is_scalar( $value ) ) {
				return false; }
		}
		$control = $descriptor['box_controls'] ?? null;
		if ( $control && ( ! is_array( $control ) || array_diff( array_keys( $control ), array( 'selector', 'name' ) ) || empty( $control['name'] ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/', $control['name'] ) || ( $control['selector'] ?? '' ) !== '[name="' . $control['name'] . '"]' ) ) {
			return false;
		}
		foreach ( $this->fields as $field ) {
			if ( $field['property'] === $descriptor['property'] || ( $control && ( $field['box_controls']['name'] ?? null ) === $control['name'] ) ) {
				return false;
			}
		}
		$this->fields[ $id ] = $descriptor;
		return true;
	}
	/** Validate the same attachment authority and image support as native featured media.
	 *
	 * @param mixed $value Attachment ID, or zero to remove.
	 * @param int   $id Editable parent product.
	 * @return int|WP_Error Validated ID or error.
	 */
	public static function validate_image( $value, $id ) {
		if ( ! current_user_can( 'edit_post', $id ) || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) || wp_is_post_revision( $id ) ) {
			return new WP_Error( 'ic_epc_inline_forbidden', __( 'You cannot edit this product.', 'ecommerce-product-catalog' ), array( 'status' => 403 ) );
		}
		if ( ! is_numeric( $value ) || (string) (int) $value !== (string) $value || (int) $value < 0 ) {
			return self::image_error();
		}
		$value = (int) $value;
		if ( $value && ( 'attachment' !== get_post_type( $value ) || ! current_user_can( 'read_post', $value ) || ! wp_attachment_is_image( $value ) || ! wp_get_attachment_image( $value, 'thumbnail' ) ) ) {
			return self::image_error();
		}
		return $value;
	}
	/** Approved deleted/invalid attachment notice.
	 *
	 * @return WP_Error
	 */
	private static function image_error() {
		return new WP_Error( 'ic_epc_inline_image', __( 'The selected image is no longer in the media library. Choose another image, then click Update.', 'ecommerce-product-catalog' ), array( 'status' => 400 ) );
	}
	/** Read exact direct/bundled rows after the parent lock, without metadata filters.
	 *
	 * @param int  $id Product or revision.
	 * @param bool $lock Whether to use a current locking read.
	 * @return array|WP_Error Canonical image and coverage with exact CAS rows.
	 */
	public static function snapshot( $id, $lock = false ) {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$index  = $lock ? ' FORCE INDEX (post_id)' : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Authoritative CAS storage, including absent-key ranges; core table, prepared ID/keys, fixed index and empty-or-literal FOR UPDATE suffix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta}{$index} WHERE post_id=%d AND meta_key IN (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) ORDER BY meta_id" . $suffix, $id, '_thumbnail_id', '_ic_hidden_product_data', self::COVERAGE, '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight' ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'ic_epc_layout_storage', __( 'The product could not be saved.', 'ecommerce-product-catalog' ), array( 'status' => 500 ) );
		}
		$values = array();
		foreach ( $rows as $row ) {
			if ( array_key_exists( $row['meta_key'], $values ) ) {
				return new WP_Error( 'ic_epc_layout_ambiguous', __( 'This product was changed by someone else since you opened it. Reload the editor and try again. Your changes weren\'t saved.', 'ecommerce-product-catalog' ), array( 'status' => 409 ) );
			}
			$values[ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] );
		}
		$bundle = $values['_ic_hidden_product_data'] ?? array();
		if ( ! is_array( $bundle ) ) {
			return new WP_Error( 'ic_epc_layout_ambiguous', __( 'The product data could not be read.', 'ecommerce-product-catalog' ), array( 'status' => 409 ) );
		}
		$image = $bundle['_thumbnail_id'] ?? ( $values['_thumbnail_id'] ?? 0 );
		// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Numeric identity check is clearer in this validation expression.
		if ( ! is_numeric( $image ) || 0 > (int) $image || (float) $image !== (float) (int) $image ) {
			return new WP_Error( 'ic_epc_layout_ambiguous', __( 'The product data could not be read.', 'ecommerce-product-catalog' ), array( 'status' => 409 ) );
		}
		$result = array(
			'rows'     => $rows,
			'image'    => (int) $image,
			'coverage' => $values[ self::COVERAGE ] ?? null,
		);
		foreach ( array( 'sku', 'mpn', 'price', 'size_length', 'size_width', 'size_height', 'weight' ) as $field ) {
			$value = $bundle[ '_' . $field ] ?? ( $values[ '_' . $field ] ?? '' );
			if ( ! is_scalar( $value ) ) {
				return new WP_Error( 'ic_epc_layout_ambiguous', __( 'The product data could not be read.', 'ecommerce-product-catalog' ), array( 'status' => 409 ) );
			}
			$result[ $field ] = (string) $value;
		}
		$result['cas_rows'] = self::project_rows( $rows );
		return $result;
	}
	/** Whether a revision explicitly includes image history (including clear).
	 *
	 * @param array $data Snapshot.
	 * @return bool
	 */
	public static function covers_image( $data ) {
		return self::covers( $data, 'image' );
	}
	/** Test explicit per-field history coverage.
	 *
	 * @param array  $data  Snapshot.
	 * @param string $field Field key.
	 * @return bool
	 */
	public static function covers( $data, $field ) {
		$coverage = $data['coverage'];
		return is_array( $coverage ) && 1 === ( $coverage['version'] ?? null ) && in_array( $field, $coverage['fields'] ?? array(), true );
	}
	/** Scope native image history keys to a single Full save or restore.
	 *
	 * @param string   $type Product type.
	 * @param callable $callback Native work.
	 * @param int      $id Parent whose canonical image was already locked and persisted.
	 * @param int|null $image Canonical image, including explicit zero.
	 * @param int|null $revision_id Receives the native non-autosave revision created by this operation.
	 * @return mixed
	 */
	public static function with_history( $type, $callback, $id = 0, $image = null, &$revision_id = null ) {
		$revision_id = null;
		$observe     = static function ( $created, $parent_id ) use ( $id, &$revision_id ) {
			if ( (int) $parent_id === (int) $id && ! wp_is_post_autosave( $created ) ) {
				$revision_id = (int) $created;
			}
		};
		$keys        = static function ( $registered, $candidate ) use ( $type ) {
			if ( $type !== $candidate ) {
				return $registered;
			}
			// The service restores the canonical association before core updates the
			// post. Avoid core copying raw public meta over compressed storage, and
			// avoid clearing a pre-feature revision's absent image/coverage.
			if ( doing_action( 'wp_restore_post_revision' ) ) {
				return array_values( array_diff( $registered, array( '_thumbnail_id', '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight', self::COVERAGE ) ) );
			}
			return array_values( array_unique( array_merge( $registered, array( '_thumbnail_id', '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight', self::COVERAGE ) ) ) );
		};
		// Legacy post_updated writers may temporarily remove the compressed-meta
		// reader. Keep native history and final-state observers on this same locked
		// image association without exposing the private bundle or changing caches.
		$reader          = array( $GLOBALS['ic_register_product'], 'hidden_product_data' );
		$reader_priority = has_filter( 'get_post_metadata', $reader );
		$canonical       = $id ? self::snapshot( $id ) : null;
		$project         = static function ( $value, $object_id, $key ) use ( $id, $image, $canonical ) {
			if ( ! $id || (int) $object_id !== $id || is_wp_error( $canonical ) ) {
				return $value; }
			if ( '_thumbnail_id' === $key && null !== $image ) {
				return array( $image ); }
			if ( in_array( $key, array( '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight' ), true ) ) {
				return array( $canonical[ substr( $key, 1 ) ] ); }
			return $value;
		};
		add_action( '_wp_put_post_revision', $observe, PHP_INT_MAX, 2 );
		add_filter( 'wp_post_revision_meta_keys', $keys, PHP_INT_MAX, 2 );
		add_filter( 'get_post_metadata', $project, PHP_INT_MAX, 3 );
		try {
			return $callback();
		} finally {
			remove_action( '_wp_put_post_revision', $observe, PHP_INT_MAX );
			remove_filter( 'wp_post_revision_meta_keys', $keys, PHP_INT_MAX );
			remove_filter( 'get_post_metadata', $project, PHP_INT_MAX );
			if ( false !== $reader_priority && false === has_filter( 'get_post_metadata', $reader ) ) {
				add_filter( 'get_post_metadata', $reader, $reader_priority, 4 ); }
		}
	}
	/** Persist through existing image writers and verify actual storage, including removal.
	 *
	 * @param int  $id Product or revision ID.
	 * @param int  $image Canonical attachment ID.
	 * @param bool $revision Whether the target is recovery history.
	 * @return bool Whether storage matches.
	 */
	public static function persist_image( $id, $image, $revision = false ) {
		global $ic_register_product;
		if ( $revision ) {
			// update_post_meta redirects revisions to parents. Recovery owns its own row.
			if ( $image ) {
				update_metadata( 'post', $id, '_thumbnail_id', $image );
			} else {
				delete_metadata( 'post', $id, '_thumbnail_id' );
			}
		} elseif ( ic_data_should_be_hidden( get_post_status( $id ) ) ) {
			$ic_register_product->save_single_meta( $id, '_thumbnail_id', $image, true );
			delete_post_meta( $id, '_thumbnail_id' );
		} elseif ( $image ) {
			set_post_thumbnail( $id, $image );
		} else {
			delete_post_thumbnail( $id );
		}
		update_metadata( 'post', $id, self::COVERAGE, self::coverage() );
		$after = self::snapshot( $id );
		return ! is_wp_error( $after ) && $image === $after['image'] && self::covers_image( $after );
	}
	/** Released history coverage, never writable through public REST. */
	public static function coverage() {
		return array(
			'version' => 1,
			'fields'  => array( 'image', 'excerpt', 'sku', 'mpn', 'price', 'size_length', 'size_width', 'size_height', 'weight' ),
		);
	}
	/**
	 * Whether an inline field's canonical normalizer is loaded.
	 *
	 * The editor, the REST layout save and the classic save share this test, so a field is
	 * never offered as editable when its save would be skipped (module or newer module missing).
	 *
	 * @param string $field Field name.
	 * @return bool
	 */
	public static function inline_writable( $field ) {
		return ! in_array( $field, array( 'price', 'sku', 'mpn' ), true ) || function_exists( 'ic_normalize_product_' . $field );
	}
	/** Measurement keys share the identifier atomic/history boundary. */
	public static function measurement_fields() {
		return array( 'size_length', 'size_width', 'size_height', 'weight' );
	}
	/** Match the established attribute writer, including explicit blank and zero.
	 *
	 * @param mixed  $value Raw measurement value.
	 * @param string $field Measurement field name.
	 * @return string|WP_Error Normalized value or validation error.
	 */
	public static function normalize_measurement( $value, $field ) {
		if ( ! is_scalar( $value ) ) {
			return new WP_Error( 'ic_epc_inline_text', __( 'The product could not be saved.', 'ecommerce-product-catalog' ), array( 'status' => 400 ) );
		}
		$value = (string) $value;
		return '' === $value ? '' : ( 'weight' === $field ? (string) floatval( $value ) : (string) ic_sanitize( $value ) );
	}

	/** Validate scalar native text without adding a slash boundary.
	 *
	 * @param mixed $value Candidate value.
	 * @return string|WP_Error
	 */
	public static function validate_text( $value ) {
		return is_string( $value ) ? $value : new WP_Error( 'ic_epc_inline_text', __( 'The product could not be saved.', 'ecommerce-product-catalog' ), array( 'status' => 400 ) );
	}
	/** Persist identifiers through the existing canonical storage writer.
	 *
	 * @param int   $id       Product ID.
	 * @param array $values   Values.
	 * @param bool  $revision Whether this is a revision.
	 * @return bool
	 */
	public static function persist_identifiers( $id, $values, $revision = false ) {
		global $ic_register_product;
		foreach ( array( 'sku', 'mpn', 'size_length', 'size_width', 'size_height', 'weight' ) as $field ) {
			if ( ! array_key_exists( $field, $values ) ) {
				continue;
			}
			$key   = '_' . $field;
			$value = $values[ $field ];
			if ( $revision ) {
				update_metadata( 'post', $id, $key, wp_slash( $value ) );
			} else {
				$ic_register_product->save_single_meta( $id, $key, wp_slash( $value ), true );
			}
		}
		$after = self::snapshot( $id );
		if ( is_wp_error( $after ) || array_diff_assoc( $values, $after ) ) {
			return false; }
		$rows = array();
		foreach ( $after['rows'] as $row ) {
			$rows[ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] ); }
		$hidden = ! $revision && ic_data_should_be_hidden( get_post_status( $id ) );
		$bundle = $rows['_ic_hidden_product_data'] ?? array();
		foreach ( $values as $field => $value ) {
			$key = '_' . $field;
			if ( ! $revision && '' === $value && in_array( $field, self::measurement_fields(), true ) ) {
				if ( array_key_exists( $key, $rows ) || array_key_exists( $key, $bundle ) ) {
					return false;
				}
				continue;
			}
			if ( $hidden && ( $rows['_ic_hidden_product_data'][ $key ] ?? null ) !== $value ) {
				return false; }
			if ( ( $revision || ! $hidden || 'sku' === $field ) && (string) ( $rows[ $key ] ?? '' ) !== $value ) {
				return false; }
		}
		return true;
	}
	/** Product-aware permission shared by registered REST identifier keys.
	 *
	 * @param bool   $allowed Existing permission.
	 * @param string $key Meta key.
	 * @param int    $id Product ID.
	 * @return bool
	 */
	public static function authorize_meta( $allowed, $key, $id ) {
		return 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && ! wp_is_post_revision( $id ) && current_user_can( 'edit_post', $id );
	}
	/** Provide only image presentation and actual product authority to the editor.
	 *
	 * @param int  $id Product ID.
	 * @param bool $fields_only Return field authority without provider/sidebar presentation.
	 * @return array
	 */
	public static function editor( $id, $fields_only = false ) {
		$allowed = ic_epc_full_layout_product_editor_available() && current_user_can( 'edit_post', $id ) && 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && ! wp_is_post_revision( $id );
		$fields  = array();
		foreach ( self::instance()->fields as $field => $descriptor ) {
			$visible = ! IC_EPC_Full_Layout_Parts::hidden(
				array(
					'excerpt'     => 'short-description',
					'price'       => 'price-table',
					'size_length' => 'size',
					'size_width'  => 'size',
					'size_height' => 'size',
				)[ $field ] ?? $field
			);
			$granted = $allowed && $visible && self::inline_writable( $field ) && ( ! isset( $descriptor['authorize'] ) || call_user_func( $descriptor['authorize'], $id ) );
			if ( $granted ) {
				$fields[ $field ] = array_intersect_key( $descriptor, array_flip( array( 'property', 'schema', 'box_controls' ) ) );
				if ( in_array( $field, self::measurement_fields(), true ) ) {
					$fields[ $field ]['unit']  = 'weight' === $field ? ic_attributes_get_weight_unit() : ic_attributes_get_size_unit();
					$labels                    = array(
						'size_length' => __( 'Length', 'ecommerce-product-catalog' ),
						'size_width'  => __( 'Width', 'ecommerce-product-catalog' ),
						'size_height' => __( 'Height', 'ecommerce-product-catalog' ),
						'weight'      => wp_strip_all_tags( ic_attributes_get_weight_label() ),
					);
					$fields[ $field ]['label'] = $labels[ $field ];
				}

				if ( in_array( $field, array( 'sku', 'mpn' ), true ) ) {
					$names                     = get_single_names();
					$fields[ $field ]['label'] = trim( str_replace( ':', '', wp_strip_all_tags( $names[ 'product_' . $field ] ) ) ); }
			}
		}
		// Input previews need field authority only. Building sidebar lock copy can
		// schedule extension discovery, and must stay outside the read-only route.
		if ( $fields_only ) {
			return array( 'fields' => $fields ); }
		$providers = array();
		if ( $allowed ) {
			$snapshots = self::provider_snapshots( $id );
			if ( ! is_wp_error( $snapshots ) ) {
				foreach ( self::instance()->providers as $name => $provider ) {
					if ( call_user_func( $provider['authorize'], $id ) ) {
						$providers[ $name ] = array(
							'controls' => $provider['controls'],
							'values'   => $snapshots[ $name ]['values'],
							'expected' => $snapshots[ $name ]['expected'],
						); }
				}
			}
		}
		return array(
			'fields'         => $fields,
			'providers'      => $providers,
			'price_context'  => self::price_context( $id ),
			'can_edit_image' => $allowed && ! IC_EPC_Full_Layout_Parts::hidden( 'image-gallery' ),
			'default_image'  => default_product_thumbnail_url(),
			'settings_url'   => admin_url( 'edit.php?post_type=al_product&page=product-settings.php&tab=product-page' ),
		);
	}
	/**
	 * Validate authorized unsaved fields without preparing a storage operation.
	 *
	 * @param mixed $id Product or part identifier.
	 * @param mixed $fields Field definitions.
	 */
	public static function preview_fields( $id, $fields ) {
		if ( ! is_array( $fields ) ) {
			return self::provider_error(); }
		$allowed = self::editor( $id, true )['fields'];
		$result  = array();
		foreach ( $fields as $name => $value ) {
			if ( ! isset( $allowed[ $name ] ) || 'image' === $name ) {
				return self::provider_error( 403 ); }
			if ( ! is_string( $value ) ) {
				return self::provider_error(); }
			$descriptor = self::instance()->fields[ $name ];
			$value      = 'price' === $name ? ic_normalize_product_price( $value, 'locale' ) : call_user_func( $descriptor['validate'], $value, $id );
			if ( is_wp_error( $value ) ) {
				return $value; }
			$result[ $name ] = 'excerpt' === $name ? wp_kses_post( $value ) : $value;
		}
		return $result;
	}

	/** Register a trusted, server-only integration and its explicit form controls.
	 *
	 * @param string $id Provider ID.
	 * @param array  $descriptor Provider descriptor.
	 * @return bool
	 */
	public function register_provider( $id, $descriptor ) {
		if ( ! is_string( $id ) || '' === $id || sanitize_key( $id ) !== $id || isset( $this->providers[ $id ] ) || ! is_array( $descriptor ) || array_diff( array_keys( $descriptor ), array( 'authorize', 'schema', 'read', 'prepare', 'persist', 'verify', 'complete', 'lock', 'storage_keys', 'volatile_keys', 'controls' ) ) ) {
			return false; }
		foreach ( array( 'authorize', 'read', 'prepare', 'persist', 'verify' ) as $callback ) {
			if ( ! is_callable( $descriptor[ $callback ] ?? null ) ) {
				return false; }
		}
		if ( isset( $descriptor['complete'] ) && ! is_callable( $descriptor['complete'] ) ) {
			return false; }
		if ( isset( $descriptor['lock'] ) && ! is_callable( $descriptor['lock'] ) ) {
			return false;
		}
		if ( ! self::valid_schema( $descriptor['schema'] ?? null ) || 'object' !== $descriptor['schema']['type'] ) {
			return false; }
		$descriptor += array(
			'lock'          => null,
			'storage_keys'  => array(),
			'volatile_keys' => array(),
			'controls'      => array(),
		);
		$owned       = array( '_thumbnail_id', '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight', '_ic_hidden_product_data', self::COVERAGE, IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE, IC_EPC_Full_Layout::VERSION, IC_EPC_Full_Layout::ORIGINAL, IC_EPC_Full_Layout::ARCHIVES );
		$controls    = array( '_thumbnail_id', '_sku', '_mpn', '_price', '_size_length', '_size_width', '_size_height', '_weight', 'excerpt', 'post_excerpt', 'post_ID', 'ID', 'post_type', 'action', '_wpnonce', 'pricemeta_noncename', 'content', 'post_content', 'title', 'post_title', 'post_status' );
		foreach ( $this->providers as $provider ) {
			$owned    = array_merge( $owned, $provider['storage_keys'] );
			$controls = array_merge( $controls, array_keys( $provider['controls'] ) ); }
		foreach ( array( 'storage_keys', 'volatile_keys' ) as $list ) {
			if ( ! is_array( $descriptor[ $list ] ) || count( $descriptor[ $list ] ) !== count( array_unique( $descriptor[ $list ] ) ) ) {
				return false; }
			foreach ( $descriptor[ $list ] as $key ) {
				if ( ! is_string( $key ) || ! preg_match( '/^_[a-zA-Z0-9_]+$/D', $key ) ) {
					return false; }
			}
		}
		if ( array_intersect( $owned, $descriptor['storage_keys'] ) || array_diff( $descriptor['volatile_keys'], $descriptor['storage_keys'] ) ) {
			return false; }
		foreach ( $descriptor['controls'] as $name => $control ) {
			if ( in_array( $name, $controls, true ) || ! preg_match( '/^_?[a-zA-Z0-9_]+$/D', $name ) || ! isset( $descriptor['schema']['properties'][ $name ] ) || ! is_array( $control ) || array_diff( array_keys( $control ), array( 'storage_key', 'group', 'checkbox', 'array' ) ) || ( isset( $control['storage_key'] ) && ! in_array( $control['storage_key'], $descriptor['storage_keys'], true ) ) ) {
				return false; }
		}
		$this->providers[ $id ] = $descriptor;
		ksort( $this->providers );
		return true;
	}
	/** Accept only closed recursive typed schemas; no callbacks or open objects.
	 *
	 * @param array $schema Schema.
	 * @param int   $depth Recursion depth.
	 * @return bool
	 */
	public static function valid_schema( $schema, $depth = 0 ) {
		if ( $depth > 8 || ! is_array( $schema ) || array_diff( array_keys( $schema ), array( 'type', 'properties', 'additionalProperties', 'items', 'enum', 'required', 'minimum', 'maximum', 'maxItems', 'minItems', 'pattern', 'maxLength' ) ) || ! in_array( $schema['type'] ?? '', array( 'object', 'array', 'string', 'integer', 'number', 'boolean' ), true ) ) {
			return false; }
		foreach ( $schema as $key => $value ) {
			if ( in_array( $key, array( 'properties', 'items', 'required', 'enum' ), true ) ) {
				continue;
			} if ( ! is_scalar( $value ) ) {
				return false; }
		}
		foreach ( array( 'required', 'enum' ) as $key ) {
			if ( isset( $schema[ $key ] ) && ( ! is_array( $schema[ $key ] ) || count( array_filter( $schema[ $key ], 'is_scalar' ) ) !== count( $schema[ $key ] ) ) ) {
				return false; }
		}
		if ( 'object' === $schema['type'] ) {
			if ( false !== ( $schema['additionalProperties'] ?? null ) || ! is_array( $schema['properties'] ?? null ) ) {
				return false; }
			foreach ( $schema['properties'] as $name => $child ) {
				if ( ! is_string( $name ) || ! self::valid_schema( $child, $depth + 1 ) ) {
					return false; }
			}
		} elseif ( 'array' === $schema['type'] && ! self::valid_schema( $schema['items'] ?? null, $depth + 1 ) ) {
			return false; }
		return true;
	}
	/** Stable trusted key-set signature, never private values. */
	public static function projection_signature() {
		$keys = array();
		foreach ( self::instance()->providers as $id => $provider ) {
			$storage_keys  = $provider['storage_keys'];
			$volatile_keys = $provider['volatile_keys'];
			sort( $storage_keys );
			sort( $volatile_keys );
			$keys[ $id ] = array( $storage_keys, $volatile_keys, $provider['schema'], $provider['controls'] ); }
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stable signature needs PHP's canonical representation of trusted schema arrays.
		return hash( 'sha256', serialize( array( 1, $keys ) ) );
	}
	/** Exact raw storage stays separate from the editorial conflict projection.
	 *
	 * @param array $rows Raw rows.
	 * @return array
	 */
	public static function project_rows( $rows ) {
		$volatile = array();
		foreach ( self::instance()->providers as $provider ) {
			$volatile = array_merge( $volatile, $provider['volatile_keys'] ); }
		$result = array();
		foreach ( $rows as $row ) {
			if ( in_array( $row['meta_key'], $volatile, true ) ) {
				continue; }
			if ( '_ic_hidden_product_data' === $row['meta_key'] && $volatile ) {
				$bundle = maybe_unserialize( $row['meta_value'] );
				foreach ( $volatile as $key ) {
					unset( $bundle[ $key ] ); }
				if ( ! $bundle ) {
					continue; }
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This is an in-memory row projection, not a query clause.
				$row['meta_value'] = array(
					'projection' => 1,
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the existing serialized bundle representation for exact CAS projection.
					'bundle'     => serialize( $bundle ),
				);
			}
			$result[] = $row;
		}
		return $result;
	}
	/** Exact integration storage reader; keys are validated server descriptors.
	 *
	 * @param int   $id Product ID.
	 * @param array $keys Storage keys.
	 * @param bool  $lock Whether to lock rows.
	 * @return array|WP_Error
	 */
	public static function storage( $id, $keys, $lock = false ) {
		global $wpdb;
		$keys[] = '_ic_hidden_product_data';
		$keys   = array_unique( $keys );
		sort( $keys );
		$index = $lock ? ' FORCE INDEX (post_id)' : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table, fixed index, prepared ID/keys, and empty-or-literal FOR UPDATE suffix are internal storage inputs.
		$sql = $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta}{$index} WHERE post_id=%d AND meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_key,meta_id' . ( $lock ? ' FOR UPDATE' : '' ), array_merge( array( $id ), $keys ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Atomic storage read immediately follows the prepared query.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'ic_epc_layout_storage', 'The product could not be saved.', array( 'status' => 500 ) ); }
		$values = array();
		foreach ( $rows as $row ) {
			if ( array_key_exists( $row['meta_key'], $values ) ) {
				return self::provider_error( 409 );
			} $values[ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] ); }
		if ( isset( $values['_ic_hidden_product_data'] ) && ! is_array( $values['_ic_hidden_product_data'] ) ) {
			return self::provider_error( 409 ); }
		return array(
			'rows'   => $rows,
			'values' => $values,
		);
	}
	/** Return a stored provider value with a fallback.
	 *
	 * @param array  $snapshot Storage snapshot.
	 * @param string $key Value key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public static function stored_value( $snapshot, $key, $fallback = '' ) {
		return $snapshot['values']['_ic_hidden_product_data'][ $key ] ?? ( $snapshot['values'][ $key ] ?? $fallback ); }
		/** Fingerprint only this field's rows/key/placement, never siblings/envelope.
		 *
		 * @param array  $storage Storage snapshot.
		 * @param string $key Field key.
		 * @return string
		 */
	public static function field_fingerprint( $storage, $key ) {
		$direct = array();
		foreach ( $storage['rows'] as $row ) {
			if ( $row['meta_key'] === $key ) {
				$direct[] = $row; }
		}
		$bundle = $storage['values']['_ic_hidden_product_data'] ?? array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stable field fingerprint uses trusted scalar/array storage data.
		return hash( 'sha256', serialize( array( $direct, array_key_exists( $key, $bundle ), $bundle[ $key ] ?? null ) ) );
	}
	/** Build a provider validation error.
	 *
	 * @param int $status HTTP status.
	 * @return WP_Error
	 */
	public static function provider_error( $status = 400 ) {
		return new WP_Error( 409 === $status ? 'ic_epc_layout_conflict' : 'ic_epc_inline_provider', 409 === $status ? __( 'This product was changed by someone else since you opened it. Reload the editor and try again. Your changes weren\'t saved.', 'ecommerce-product-catalog' ) : __( 'The product couldn\'t be saved, so nothing was changed. Check the highlighted field and click Update again.', 'ecommerce-product-catalog' ), array( 'status' => $status ) ); }
	/** Capture current provider state after the product/base locks.
	 *
	 * @param int  $id Product ID.
	 * @param bool $lock Whether to lock rows.
	 * @return array|WP_Error
	 */
	public static function provider_snapshots( $id, $lock = false ) {
		if ( wp_is_post_revision( $id ) ) {
			return array(); }
		$result = array();
		foreach ( self::instance()->providers as $name => $provider ) {
			$snapshot = call_user_func( $provider['read'], $id, $lock );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot; }
			if ( ! is_array( $snapshot ) || ! isset( $snapshot['storage'], $snapshot['cas'], $snapshot['values'] ) || is_wp_error( rest_validate_value_from_schema( $snapshot['values'], $provider['schema'], 'inline_provider' ) ) ) {
				return self::provider_error( 500 ); }
			$snapshot['expected'] = array();
			foreach ( $provider['schema']['properties'] as $field => $schema ) {
					$key = $provider['controls'][ $field ]['storage_key'] ?? null;
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stable fingerprint of trusted provider values.
					$snapshot['expected'][ $field ] = $key ? self::field_fingerprint( $snapshot['storage'], $key ) : hash( 'sha256', serialize( array( $field, $snapshot['values'][ $field ] ?? null, $snapshot['cas'] ) ) );
			}
			$result[ $name ] = $snapshot;
		}
		return $result;
	}

	/**
	 * Lock provider-owned shared resources in stable provider order before product locks.
	 *
	 * Callbacks are private server declarations and must perform locking reads only.
	 *
	 * @param int $id Product ID.
	 * @return true|WP_Error
	 */
	public static function lock_providers( $id ) {
		foreach ( self::instance()->providers as $provider ) {
			if ( ! $provider['lock'] ) {
				continue;
			}
			$result = call_user_func( $provider['lock'], $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( true !== $result ) {
				return self::provider_error( 500 );
			}
		}
		return true;
	}
	/** Build the provider entity response.
	 *
	 * @param array $snapshots Provider snapshots.
	 * @return stdClass
	 */
	public static function provider_entity( $snapshots ) {
		$result = array();
		foreach ( $snapshots as $name => $snapshot ) {
			$result[ $name ] = array(
				'changes'  => (object) array(),
				'expected' => (object) $snapshot['expected'],
			);
		} return (object) $result;
	}
	/** Build the provider REST schema.
	 *
	 * @return array
	 */
	public static function provider_schema() {
		$properties = array();
		foreach ( self::instance()->providers as $name => $provider ) {
			$expected = array();
			foreach ( $provider['schema']['properties'] as $field => $schema ) {
				$expected[ $field ] = array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				); }
			$properties[ $name ] = array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'changes'  => $provider['schema'],
					'expected' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => $expected,
					),
				),
				'required'             => array( 'changes', 'expected' ),
			);
		}
		return array(
			'type'                 => 'object',
			'context'              => array( 'edit' ),
			'additionalProperties' => false,
			'properties'           => $properties,
		);
	}
	/** Pure validation/preparation before any writer is called.
	 *
	 * @param int   $id Product ID.
	 * @param array $snapshots Current snapshots.
	 * @param array $submitted Submitted changes.
	 * @param array $context Operation context.
	 * @return array|WP_Error
	 */
	public static function prepare_providers( $id, $snapshots, $submitted, $context ) {
		$submitted = (array) $submitted;
		if ( is_wp_error( rest_validate_value_from_schema( $submitted, self::provider_schema(), 'ic_epc_inline_providers' ) ) ) {
			return self::provider_error(); }
		$result = array();
		foreach ( self::instance()->providers as $name => $provider ) {
			$intent   = (array) ( $submitted[ $name ] ?? array() );
			$changes  = (array) ( $intent['changes'] ?? array() );
			$expected = (array) ( $intent['expected'] ?? array() );
			if ( $changes && ! call_user_func( $provider['authorize'], $id ) ) {
				return self::provider_error( 403 ); }
			if ( array_diff( array_keys( $changes ), array_keys( $expected ) ) || array_diff( array_keys( $expected ), array_keys( $changes ) ) ) {
				return self::provider_error(); }
			foreach ( $changes as $field => $value ) {
				if ( ! hash_equals( $snapshots[ $name ]['expected'][ $field ], $expected[ $field ] ) ) {
					return self::provider_error( 409 ); }
			}
			$context['changed_fields'] = array_keys( $changes );
			$candidate                 = call_user_func( $provider['prepare'], $id, $snapshots[ $name ], $changes, $context );
			if ( is_wp_error( $candidate ) ) {
				return $candidate;
			} if ( ! is_array( $candidate ) ) {
				return self::provider_error( 500 );
			} $result[ $name ] = $candidate;
		}
		return $result;
	}
	/** Persist prepared provider candidates.
	 *
	 * @param int   $id Product ID.
	 * @param array $candidates Candidates.
	 * @return bool
	 */
	public static function persist_providers( $id, $candidates ) {
		foreach ( $candidates as $name => $candidate ) {
			$provider  = self::instance()->providers[ $name ];
			$persisted = call_user_func( $provider['persist'], $id, $candidate );
			if ( false === $persisted || is_wp_error( $persisted ) || true !== call_user_func( $provider['verify'], $id, $candidate ) ) {
				return false;
			}
		} return true;
	}
	/** Verify persisted provider candidates.
	 *
	 * @param int   $id Product ID.
	 * @param array $candidates Candidates.
	 * @return bool
	 */
	public static function verify_providers( $id, $candidates ) {
		foreach ( $candidates as $name => $candidate ) {
			if ( true !== call_user_func( self::instance()->providers[ $name ]['verify'], $id, $candidate ) ) {
				return false;
			}
		} return true;
	}
	/** Complete provider operations after the native save.
	 *
	 * @param int   $id Product ID.
	 * @param array $candidates Candidates.
	 * @param array $completion Completion context.
	 * @return void
	 */
	public static function complete_providers( $id, $candidates, $completion ) {
		foreach ( $candidates as $name => $candidate ) {
			$callback = self::instance()->providers[ $name ]['complete'] ?? null;
			if ( $callback ) {
				call_user_func( $callback, $id, $candidate, $completion ); }
		}
	}
		/** Remove aliases from legacy writers only while actual Full ownership applies.
		 *
		 * @param int $id Product ID.
		 * @return bool
		 */
	public static function owns( $id ) {
		return $id && ic_epc_full_layout_product_editor_available() && current_user_can( 'edit_post', $id ) && 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && get_post_meta( $id, IC_EPC_Full_Layout::ENABLED, true ); }
	/** Return keys owned by inline storage.
	 *
	 * @return array
	 */
	public static function owned_keys() {
		$keys = array( '_price', '_sku', '_mpn', '_size_length', '_size_width', '_size_height', '_weight' );
		foreach ( self::instance()->providers as $provider ) {
			$keys = array_merge( $keys, $provider['storage_keys'] );
		} return $keys; }
	/** Persist the canonical price value.
	 *
	 * @param int    $id Product ID.
	 * @param string $value Price.
	 * @param bool   $revision Whether this is a revision.
	 * @return bool
	 */
	public static function persist_price( $id, $value, $revision = false ) {
		global $ic_register_product;
		if ( $revision ) {
			update_metadata( 'post', $id, '_price', wp_slash( $value ) );
		} else {
			$ic_register_product->save_single_meta( $id, '_price', wp_slash( $value ), true ); }
		$after = self::snapshot( $id );
		return ! is_wp_error( $after ) && $value === $after['price'];
	}
	/** Format the price for the editor locale.
	 *
	 * @param mixed $value Price.
	 * @return string
	 */
	public static function price_locale( $value ) {
		if ( ! function_exists( 'price_format' ) ) {
			return (string) $value; }
		return '' === (string) $value ? '' : ( ( is_numeric( $value ) && 0.0 === (float) $value ) ? '0' : (string) price_format( $value, 1, 0 ) ); }
	/** Approved fallback when the feature service has no extension names. */
	/** Supply the approved fallback extension name.
	 *
	 * @param array  $names Existing names.
	 * @param string $feature Feature key.
	 * @return array
	 */
	public static function discount_names( $names, $feature ) {
		return self::DISCOUNT_FEATURE === $feature && empty( $names ) ? array( 'Product Discounts' ) : $names;
	}
	/** Build neutral price and discount context.
	 *
	 * @param int $id Product ID.
	 * @return array
	 */
	public static function price_context( $id ) {
		self::instance();
		$discount = array(
			'available' => IC_Settings_Lock::is_unlocked( self::DISCOUNT_FEATURE ),
			'url'       => IC_Settings_Lock::extensions_url( self::DISCOUNT_FEATURE ),
			'note'      => str_replace( IC_Settings_Lock::lock_icon(), '', IC_Settings_Lock::note( self::DISCOUNT_FEATURE, 'ic-epc-price-discount-note', array(), false ) ),
		);
		if ( ! ic_epc_module_available( 'price' ) ) {
			// Neutral read-only context when the price module is not loaded.
			return apply_filters(
				'ic_epc_inline_price_context',
				array(
					'currency'  => '',
					'label'     => wp_strip_all_tags( get_single_names()['product_price'] ?? '' ),
					'position'  => '',
					'space'     => false,
					'decimal'   => '.',
					'thousands' => '',
					'precision' => 2,
					'discount'  => $discount,
					'readonly'  => true,
				),
				$id
			);
		}
		return apply_filters(
			'ic_epc_inline_price_context',
			array(
				'currency'  => html_entity_decode( wp_strip_all_tags( product_currency() ), ENT_QUOTES, 'UTF-8' ),
				'label'     => wp_strip_all_tags( get_single_names()['product_price'] ?? '' ),
				'position'  => get_currency_settings()['price_format'],
				'space'     => 'off' !== get_currency_settings()['price_space'],
				'decimal'   => get_currency_settings()['dec_sep'],
				'thousands' => get_currency_settings()['th_sep'],
				'precision' => ic_price_display::decimals(),
				'discount'  => $discount,
				'readonly'  => ! self::inline_writable( 'price' ),
			),
			$id
		);
	}
	/** Remove provider-owned legacy POST fields after validation.
	 *
	 * @param int   $id Product ID.
	 * @param array $posted Posted values.
	 * @return array|WP_Error
	 */
	public static function guard_provider_echoes( $id, $posted ) {
		$snapshots = self::provider_snapshots( $id );
		if ( is_wp_error( $snapshots ) ) {
			return $snapshots; }
		foreach ( self::instance()->providers as $name => $provider ) {
			$changes = array();
			foreach ( $provider['controls'] as $field => $control ) {
				if ( array_key_exists( $field, $posted ) ) {
					$changes[ $field ] = $posted[ $field ];
				} elseif ( ! empty( $control['checkbox'] ) && isset( $posted[ $control['group'] ?? '' ] ) ) {
					$changes[ $field ] = ''; }
			}
			if ( ! $changes ) {
				continue; }
			$context = array(
				'operation'      => 'echo',
				'base_price'     => get_post_meta( $id, '_price', true ),
				'final_price'    => get_post_meta( $id, '_price', true ),
				'changed_fields' => array_keys( $changes ),
			);
			$equal   = true;
			foreach ( $changes as $field => $value ) {
				if ( ( $snapshots[ $name ]['values'][ $field ] ?? null ) !== $value ) {
					$equal = false;
					break; }
			}
			if ( ! $equal ) {
				$candidate = call_user_func( $provider['prepare'], $id, $snapshots[ $name ], $changes, $context );
				if ( is_wp_error( $candidate ) || true !== call_user_func( $provider['verify'], $id, $candidate ) ) {
					return self::provider_error( 409 ); }
			}
			foreach ( $provider['controls'] as $field => $control ) {
				unset( $posted[ $field ] ); }
		}
		return $posted;
	}
	/** Verify the locked bundle's unowned typed values survived every writer.
	 *
	 * @param array $before Before snapshot.
	 * @param array $after After snapshot.
	 * @return bool
	 */
	public static function preserves_unrelated_bundle( $before, $after ) {
		$project = static function ( $snapshot ) {
			$bundle = array();
			foreach ( $snapshot['rows'] as $row ) {
				if ( '_ic_hidden_product_data' === $row['meta_key'] ) {
					$bundle = maybe_unserialize( $row['meta_value'] ); }
			}
			foreach ( array_merge( array( '_thumbnail_id' ), self::owned_keys() ) as $key ) {
				unset( $bundle[ $key ] ); }
			return $bundle;
		};
		return $project( $before ) === $project( $after );
	}
}
