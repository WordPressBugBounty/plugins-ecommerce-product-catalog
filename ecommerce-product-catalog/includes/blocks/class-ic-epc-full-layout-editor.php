<?php
/**
 * Native product editor representation. Stored product content is always canonical.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Coordinates the native product editor representation. */
class IC_EPC_Full_Layout_Editor {
	/** Request-local read-only part rendering depth, including nested callbacks.
	 *
	 * @var int
	 */
	private static $preview_depth = 0;
	/** Whether a registered unsaved preview currently owns part rendering. */
	public static function is_previewing() {
		return self::$preview_depth > 0; }
	const HEADER                = 'X-IC-EPC-Layout-Editor';
	const NATIVE_PREVIEW_HEADER = 'X-IC-EPC-Native-Preview';
	/** Initial descriptions keyed by product ID.
	 *
	 * @var array<int,string>
	 */
	private $initial_description = array();
	/** Register editor integrations. */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'fields' ) );
		add_action( 'load-post.php', array( $this, 'restore_navigation' ) );
		add_action( 'load-revision.php', array( 'IC_EPC_Full_Layout_Revisions', 'admin_view' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'rest_api_init', array( $this, 'revision_routes' ), 100 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'response' ), 20, 3 );
		add_filter( 'rest_dispatch_request', array( $this, 'guard' ), 5, 4 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ), 20 );
		add_filter( 'block_editor_rest_api_preload_paths', array( $this, 'preload' ), 20, 2 );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_canvas' ) );
		add_filter( 'admin_post_thumbnail_html', array( $this, 'thumbnail_boundary' ), 9, 2 );
	}
	/** Isolate core image markup from adjacent extension fields.
	 *
	 * @param string $html Native image box markup.
	 * @param int    $id Product ID.
	 * @return string
	 */
	public function thumbnail_boundary( $html, $id ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.YodaConditions.NotYoda -- Preserve the exact native action identifier and read-only selector semantics; native AJAX verifies its nonce and product edit authority is checked below.
		$ajax = wp_doing_ajax() && 'get-post-thumbnail-html' === ( $_REQUEST['action'] ?? '' ) && $id === absint( $_REQUEST['post_id'] ?? 0 );
		if ( ! ic_epc_full_layout_product_editor_available() || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) || ! current_user_can( 'edit_post', $id ) || ( ! $ajax && ( ! $screen || ! $screen->is_block_editor() || $screen->post_type !== get_post_type( $id ) ) ) || str_contains( $html, 'data-ic-epc-native-thumbnail' ) ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Preserve exact native selector semantics.
			return $html;
		}
		return '<div data-ic-epc-native-thumbnail>' . $html . '</div>';
	}
	/** Current native box labels and display metadata; never private product data.
	 *
	 * @param int $id Editable product ID.
	 * @return array
	 */
	private function thumbnail_config( $id ) {
		$type    = get_post_type_object( get_post_type( $id ) );
		$image   = (int) get_post_thumbnail_id( $id );
		$display = $image ? wp_get_attachment_image_src( $image, array( 266, 266 ) ) : false;
		return array(
			'set_label'    => $type->labels->set_featured_image,
			'remove_label' => $type->labels->remove_featured_image,
			'description'  => __( 'Click the image to edit or update' ),
			'href'         => get_upload_iframe_src( 'image', $id ),
			'image'        => $display ? array(
				'id'         => $image,
				'source_url' => $display[0],
				'alt_text'   => get_post_meta( $image, '_wp_attachment_image_alt', true ),
				'width'      => $display[1],
				'height'     => $display[2],
			) : null,
		);
	}
	/** Register virtual editor REST fields. */
	public function fields() {
		// Actor-scoped rollout filters can become available only once REST authentication
		// has initialized. Reuse the C1 definitions before core builds native schemas.
		if ( ic_epc_full_layout_product_editor_available() ) {
			IC_EPC_Full_Layout::instance()->register_meta();
			if ( ! post_type_exists( IC_EPC_Product_Layouts::POST_TYPE ) ) {
				( new IC_EPC_Product_Layouts() )->register();
			}
		}
		foreach ( get_post_types() as $type ) {
			if ( 'al_product' === get_quasi_post_type( $type ) ) {
				if ( ic_epc_full_layout_product_editor_available() ) {
					foreach ( IC_EPC_Full_Layout_Data::measurement_fields() as $field ) {
						register_post_meta(
							$type,
							'_' . $field,
							array(
								'type'              => 'string',
								'single'            => true,
								'show_in_rest'      => array(
									'schema' => array(
										'type'    => 'string',
										'context' => array( 'edit' ),
									),
								),
								'auth_callback'     => array( 'IC_EPC_Full_Layout_Data', 'authorize_meta' ),
								'sanitize_callback' => static function ( $value ) use ( $field ) {
									return IC_EPC_Full_Layout_Data::normalize_measurement( $value, $field ); },
							)
						);
					}
				}

				register_rest_field(
					$type,
					'ic_epc_inline_providers',
					array(
						'get_callback'    => static function ( $post, $field, $request ) {
							$id = (int) $post['id'];
							if ( 'edit' !== $request['context'] || ! IC_EPC_Full_Layout_Data::owns( $id ) ) {
								return null; }
							$snapshots = IC_EPC_Full_Layout_Data::provider_snapshots( $id );
							return is_wp_error( $snapshots ) ? null : IC_EPC_Full_Layout_Data::provider_entity( $snapshots );
						},
						'update_callback' => static function () {
							return IC_EPC_Full_Layout_Data::provider_error( 403 ); },
						'schema'          => IC_EPC_Full_Layout_Data::provider_schema(),
					)
				);
				register_rest_field(
					$type,
					'ic_epc_full_layout_state',
					array(
						'get_callback' => array( $this, 'read_field' ),
						'schema'       => array(
							'type'     => 'object',
							'context'  => array( 'edit' ),
							'readonly' => true,
						),
					)
				);
			}
		}
	}
	/**
	 * Expose native recovery reads without changing durable catalog supports.
	 *
	 * Core registers revision routes only while the post type supports revisions.
	 * Full's C2 saves deliberately scope that support to the coupled transaction;
	 * native recovery screens still need the same permission-checked controller.
	 */
	public function revision_routes() {
		if ( ! ic_epc_full_layout_product_editor_available() ) {
			return;
		}
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( 'al_product' !== get_quasi_post_type( $type->name ) || post_type_supports( $type->name, 'revisions' ) ) {
				continue;
			}
			IC_EPC_Full_Layout_Revisions::register(
				$type->name,
				static function () use ( $type ) {
					$controller = $type->get_revisions_rest_controller();
					if ( $controller ) {
						$controller->register_routes();
					}
				}
			);
		}
	}
	/** Read the virtual editor state for a product.
	 *
	 * @param array $post Product data.
	 */
	public function read_field( $post ) {
		return current_user_can( 'edit_post', (int) $post['id'] ) ? $this->state( (int) $post['id'] ) : null;
	}
	/** Build the virtual editor state.
	 *
	 * @param int $id Product ID.
	 */
	public function state( $id ) {
		if ( ! ic_epc_full_layout_editor_available() || ! current_user_can( 'edit_post', $id ) ) {
			return array();
		}
		$layered = IC_EPC_Full_Layout_Save::instance()->state( $id );
		return array(
			'layered'        => is_wp_error( $layered ) ? array( 'error' => $layered->get_error_code() ) : $layered,
			'canvas_classes' => self::canvas_classes( $id ),
			'inline_data'    => IC_EPC_Full_Layout_Data::editor( $id ),
		);
	}
	/** Exact native route identity, never a substring or arbitrary entity.
	 *
	 * @param WP_REST_Request $request Native request.
	 */
	public function identity( $request ) {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( 'al_product' !== get_quasi_post_type( $type->name ) ) {
				continue;
			}
			// phpcs:ignore Universal.Operators.DisallowShortTernary -- Preserve native REST defaults without changing token behavior.
			$base = '/' . ( $type->rest_namespace ?: 'wp/v2' ) . '/' . ( $type->rest_base ?: $type->name );
			if ( preg_match( '#^' . preg_quote( $base, '#' ) . '/([1-9][0-9]*)(?:/(autosaves|revisions)(?:/([1-9][0-9]*))?)?$#D', $request->get_route(), $match ) ) {
				$id = (int) $match[1];
				if ( get_post_type( $id ) !== $type->name ) {
					return false;
				}
				return array(
					'id'     => $id,
					'child'  => $match[2] ?? '',
					'entity' => isset( $match[3] ) ? (int) $match[3] : 0,
				);
			}
		}
		return false;
	}
	/** An authenticated in-page request or the exact native editor preload.
	 *
	 * @param WP_REST_Request $request Native request.
	 * @param array|false     $identity Route identity.
	 */
	private function authorized( $request, $identity ) {
		if ( ! $identity || ! in_array( $request->get_method(), array( 'GET', 'POST', 'PUT', 'PATCH' ), true ) || ( 'revisions' === $identity['child'] && 'GET' !== $request->get_method() ) || ! ic_epc_full_layout_product_editor_available() || ! current_user_can( 'edit_post', $identity['id'] ) ) {
			return false;
		}
		$tag = (string) $request->get_header( self::HEADER );
		if ( '' !== $tag ) {
			return (string) $identity['id'] === $tag && (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) && ( 'GET' !== $request->get_method() || 'edit' === $request->get_param( 'context' ) );
		}
		global $post;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return 'GET' === $request->get_method() && 'edit' === $request->get_param( 'context' ) && is_admin() && $screen && $screen->is_block_editor() && $post instanceof WP_Post && (int) $post->ID === $identity['id'];
	}
	/**
	 * Parse native blocks without collapsing opaque JSON objects into arrays.
	 *
	 * Native PHP parsing uses associative JSON decoding. Restore the original
	 * attribute values, as C1 canonicalization does, before serializing a virtual
	 * editor representation. Empty and numeric-key objects remain objects.
	 *
	 * @param string $content Native serialized block content.
	 * @return array Parsed blocks with original JSON attribute types.
	 */
	private static function editor_blocks( $content ) {
		$blocks = parse_blocks( $content );
		preg_match_all( '/<!--\s+wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)\s*(\{.*?\})?\s*\/?-->/s', $content, $comments, PREG_SET_ORDER );
		$position = 0;
		$recover  = static function ( &$nodes ) use ( &$recover, &$position, $comments ) {
			foreach ( $nodes as &$node ) {
				if ( ! empty( $node['blockName'] ) ) {
						$raw        = $comments[ $position++ ][2] ?? '{}';
						$attributes = json_decode( $raw );
					if ( is_object( $attributes ) ) {
						$node['attrs'] = get_object_vars( $attributes );
					}
				}
				$recover( $node['innerBlocks'] );
			}
		};
		$recover( $blocks );
		return $blocks;
	}
	/** The only merger; empty and unformatted HTML remain bytes inside the placeholder.
	 *
	 * @param string $layout Layout content.
	 * @param string $description Description content.
	 */
	public static function merge( $layout, $description ) {
		$blocks = self::editor_blocks( $layout );
		$walk   = function ( &$nodes ) use ( &$walk, $description ) {
			foreach ( $nodes as &$node ) {
				if ( IC_EPC_Full_Layout::BLOCK === $node['blockName'] ) {
						$node['innerBlocks'] = self::editor_blocks( $description );
						// Bare classic HTML would become this placeholder's own HTML,
						// which cannot validate against InnerBlocks.Content. Give every
						// non-empty raw segment an explicit native child in this virtual
						// representation; the transport preserves unchanged canonical bytes.
					foreach ( $node['innerBlocks'] as &$child ) {
						if ( empty( $child['blockName'] ) && '' !== trim( $child['innerHTML'] ) ) {
							$child['blockName'] = 'core/html';
						}
					}
						unset( $child );
						$node['innerHTML']    = '';
						$node['innerContent'] = array_fill( 0, count( $node['innerBlocks'] ), null );
				} else {
					$walk( $node['innerBlocks'] );
				}
			}
		};
		$walk( $blocks );
		return serialize_blocks( $blocks );
	}
	/** Body transport is ephemeral and scoped to one permission-checked entity response.
	 *
	 * @param int $id Product ID.
	 * @param int $entity Entity ID.
	 */
	public function transport( $id, $entity = 0 ) {
		$layout = IC_EPC_Full_Layout::instance()->resolve_layout( $id );
		if ( is_wp_error( $layout ) ) {
			return $layout;
		}
		$entity = $entity ? $entity : $id;
		$kind   = 'product';
		$raw    = IC_EPC_Full_Layout_Save::instance()->raw_state( $entity );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		if ( $entity !== $id ) {
			$revision = wp_get_post_revision( $entity );
			if ( ! $revision || (int) $revision->post_parent !== $id || ! current_user_can( 'read_post', $entity ) ) {
				return IC_EPC_Full_Layout::instance()->layout_error( 'revision', 403 );
			}
			$kind = wp_is_post_autosave( $entity ) ? 'autosave' : 'revision';
			if ( 'autosave' === $kind ) {
				$pair = IC_EPC_Full_Layout_Save::instance()->preview_pair(
					$id,
					array(
						'nonce'       => wp_create_nonce( 'post_preview_' . $id ),
						'actor_id'    => get_current_user_id(),
						'revision_id' => $entity,
					)
				);
				if ( is_wp_error( $pair ) ) {
					return $pair;
				}
			}
		}
		$override = $raw['values'][ IC_EPC_Full_Layout::OVERRIDE ] ?? null;
		$image    = $raw['data']['image'];
		if ( $entity !== $id && ! IC_EPC_Full_Layout_Data::covers_image( $raw['data'] ) ) {
			$parent = IC_EPC_Full_Layout_Save::instance()->raw_state( $id );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$image = $parent['data']['image'];
		}
		$identifiers = array();
		foreach ( array( 'sku', 'mpn', 'price', 'size_length', 'size_width', 'size_height', 'weight' ) as $field ) {
			if ( $entity !== $id && ! IC_EPC_Full_Layout_Data::covers( $raw['data'], $field ) ) {
				$parent = $parent ?? IC_EPC_Full_Layout_Save::instance()->raw_state( $id );
				if ( is_wp_error( $parent ) ) {
					return $parent; }
				$identifiers[ '_' . $field ] = $parent['data'][ $field ];
			} else {
				$identifiers[ '_' . $field ] = $raw['data'][ $field ]; }
		}
		$canonical_price       = $identifiers['_price'];
		$identifiers['_price'] = IC_EPC_Full_Layout_Data::price_locale( $canonical_price );
		if ( null !== $override && is_wp_error( IC_EPC_Full_Layout::instance()->validate_layout( $override ) ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'override' );
		}
		return array(
			'version'          => 1,
			'product_id'       => $id,
			'entity_id'        => $entity,
			'entity_kind'      => $kind,
			'enabled'          => isset( $raw['values'][ IC_EPC_Full_Layout::ENABLED ] ),
			'layout'           => $override ?? $layout['inherited_layout'],
			'inherited_layout' => $layout['inherited_layout'],
			'saved_override'   => $override,
			'featured_media'   => $image,
			'excerpt'          => $raw['post']['post_excerpt'],
			'inline_meta'      => $identifiers,
			'canonical_price'  => $canonical_price,
			'providers'        => IC_EPC_Full_Layout_Data::editor( $id )['providers'],
			'price_context'    => IC_EPC_Full_Layout_Data::price_context( $id ),
		);
	}
	/** Map native responses to the virtual editor representation.
	 *
	 * @param mixed           $response Native response.
	 * @param mixed           $handler Native handler.
	 * @param WP_REST_Request $request Native request.
	 */
	public function response( $response, $handler, $request ) {
		$identity = $this->identity( $request );
		if ( is_wp_error( $response ) || ! $this->authorized( $request, $identity ) ) {
			return $response;
		}
		$response = rest_ensure_response( $response );
		if ( $response->get_status() >= 400 ) {
			return $response;
		}
		$map        = function ( $data ) use ( $identity, $request ) {
			$entity = (int) ( $data['id'] ?? 0 );
			if ( ! $entity || ( ! $identity['child'] && $entity !== $identity['id'] ) || ( $identity['entity'] && $entity !== $identity['entity'] ) ) {
				return $data;
			}
			$transport = $this->transport( $identity['id'], $entity );
			if ( is_wp_error( $transport ) ) {
				// Foreign autosaves are never exposed as a combined editor entity.
				return null;
			}
			$data['ic_epc_full_layout_state']  = $this->state( $identity['id'] );
			$data['ic_epc_full_layout_editor'] = $transport;
			$data['featured_media']            = $transport['featured_media'];
			$data['excerpt']['raw']            = $transport['excerpt'];
			$data['meta']                      = array_replace( $data['meta'] ?? array(), $transport['inline_meta'] );
			if ( '' === (string) $request->get_header( self::HEADER ) ) {
					unset( $data['meta'][ IC_EPC_Full_Layout::OVERRIDE ] ); }
			// Only the initial preload merges server-side. Tagged responses stay canonical
			// until the in-page mapper, so readback can verify a lost response safely.
			return $data;
		};
		$data       = $response->get_data();
		$collection = ! empty( $identity['child'] ) && ! $identity['entity'] && 'GET' === $request->get_method();
		$data       = $collection ? array_values( array_filter( array_map( $map, $data ) ) ) : $map( $data );
		if ( ! $data && ! $collection ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'revision', 403 );
		}
		if ( '' === (string) $request->get_header( self::HEADER ) ) {
			$merge = function ( $item ) {
				$transport = $item['ic_epc_full_layout_editor'];
				$enabled   = $transport['enabled'] || 'auto-draft' === get_post_status( $transport['product_id'] );
				if ( 'auto-draft' === get_post_status( $transport['product_id'] ) ) {
					$item['meta'][ IC_EPC_Full_Layout::ENABLED ] = true;
				}
				if ( $enabled && isset( $item['content']['raw'] ) ) {
					$item['content']['raw'] = self::merge( $transport['layout'], $item['content']['raw'] );
				}
				return $item;
			};
			$data  = $collection ? array_map( $merge, $data ) : $merge( $data );
		}
		$response->set_data( $data );
		return $response;
	}
	/** Scope native part previews and reject virtual content before a write callback.
	 *
	 * @param mixed           $result Current result.
	 * @param WP_REST_Request $request Native request.
	 * @param string          $route Route.
	 * @param mixed           $handler Native handler.
	 */
	public function guard( $result, $request, $route, $handler ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( 'GET' === $request->get_method() && '1' === $request->get_header( self::NATIVE_PREVIEW_HEADER ) ) {
			$preview = $this->clean_block_preview( $request, $handler );
			if ( null !== $preview ) {
				return $preview;
			}
		}
		$identity = $this->identity( $request );
		if ( ! $identity ) {
			return $result;
		}
		if ( 'revisions' === $identity['child'] && in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) && ic_epc_full_layout_product_editor_available() && current_user_can( 'edit_post', $identity['id'] ) ) {
			return IC_EPC_Full_Layout_Revisions::with_product(
				$identity['id'],
				static function () use ( $handler, $request, $identity, $result ) {
					$type     = get_post_type_object( get_post_type( $identity['id'] ) );
					$callback = $handler['callback'] ?? null;
					$method   = $identity['entity'] ? 'get_item' : 'get_items';
					if ( ! is_array( $callback ) || $callback[0] !== $type->get_revisions_rest_controller() || $method !== $callback[1] ) {
						return $result;
					}
					return call_user_func( $callback, $request );
				},
				true
			);
		}
		if ( in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) || '' === (string) $request->get_header( self::HEADER ) ) {
			return $result;
		}
		if ( ! $this->authorized( $request, $identity ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'forbidden', 403 );
		}
		$content = $request->get_param( 'content' );
		$content = is_array( $content ) ? ( $content['raw'] ?? '' ) : $content;
		if ( ! is_string( $content ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'representation' );
		}
		if ( has_block( IC_EPC_Full_Layout::LAYOUT_BLOCK, $content ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'unsplit' );
		}
		if ( null === $request->get_param( 'ic_epc_layout_save' ) ) {
			return IC_EPC_Full_Layout::instance()->layout_error( 'envelope' );
		}
		return $result;
	}

	/**
	 * Run the permission-checked core callback inside the native Clean preview.
	 *
	 * @param WP_REST_Request $request Native request.
	 * @param array           $handler Matched REST handler.
	 * @return WP_REST_Response|WP_Error|null Null leaves ordinary dispatch in place.
	 */
	private function clean_block_preview( $request, $handler ) {
		$name     = $request->get_param( 'name' );
		$callback = $handler['callback'] ?? null;
		if ( ! in_array( $name, array( 'ic-epc/size', 'ic-epc/weight', 'ic-epc/sku', 'ic-epc/mpn' ), true ) || '/wp/v2/block-renderer/' . $name !== $request->get_route() || 'edit' !== $request->get_param( 'context' ) ) {
			return null;
		}
		if ( ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) || WP_REST_Block_Renderer_Controller::class !== get_class( $callback[0] ) || 'get_item' !== ( $callback[1] ?? null ) ) {
			return null;
		}
		$id         = (int) $request->get_param( 'post_id' );
		$attributes = $request->get_param( 'attributes' );
		// Core sanitizes this block attribute using its REST "number" schema.
		if ( $id < 1 || ( $attributes['ic_context_id'] ?? null ) !== (float) $id || ! ic_epc_full_layout_product_editor_available() || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) || ! current_user_can( 'edit_post', $id ) || post_password_required( $id ) || wp_is_post_revision( $id ) ) {
			return null;
		}
		if ( null !== $request->get_header( 'X-IC-EPC-Layout-Source' ) && IC_EPC_Product_Layout_Admin::preview_product() !== $id ) {
			return null;
		}
		if ( ! self::clean_canvas_enabled() || ! function_exists( 'ic_epc_clean_body_context' ) ) {
			return null;
		}
		return self::with_clean_preview(
			$id,
			static function () use ( $callback, $request ) {
				return call_user_func( $callback, $request );
			}
		);
	}

	/**
	 * Render one populated measurement or identifier with Clean markup.
	 *
	 * @param int      $id Product ID.
	 * @param callable $callback Preview renderer.
	 * @return mixed Rendered part.
	 */
	private static function with_clean_preview( $id, $callback ) {
		$scope            = ic_epc_clean_body_context( $id, 'push' );
		$scope->measuring = true;
		try {
			return $callback();
		} finally {
			ic_epc_clean_body_context( $id, 'pop' );
		}
	}
	/** Register editor action routes. */
	public function routes() {
		foreach ( array( 'dismiss', 'recreate-default', 'preview' ) as $action ) {
			register_rest_route(
				'ic-epc/v1',
				'/product-layout-editor/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'permission' ),
					'callback'            => array( $this, 'preview' === $action ? 'preview' : 'action' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				)
			);
		}
	}
	/** Check editor action permissions.
	 *
	 * @param WP_REST_Request $request Native request.
	 */
	public function permission( $request ) {
		$id = (int) $request['id'];
		return ic_epc_full_layout_product_editor_available() && 'al_product' === get_quasi_post_type( get_post_type( $id ) ) && current_user_can( 'edit_post', $id ) && wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}
	/**
	 * Read-only, settled input preview; every renderer is registered server-side.
	 *
	 * @param mixed $request REST request data.
	 */
	public function preview( $request ) {
		$id = (int) $request['id'];
		if ( post_password_required( $id ) || wp_is_post_revision( $id ) ) {
			return IC_EPC_Full_Layout_Data::provider_error( 403 ); }
		$generation = $request['generation'];
		$values     = $request['parts'];
		if ( ! is_int( $generation ) || $generation < 0 || ! is_array( $values ) || count( $values ) > 100 ) {
			return IC_EPC_Full_Layout_Data::provider_error(); }
		$fields = IC_EPC_Full_Layout_Data::preview_fields( $id, $request['fields'] ?? array() );
		if ( is_wp_error( $fields ) ) {
			return $fields; }
		$parts = IC_EPC_Full_Layout_Registry::get( $id );
		foreach ( $values as $key => $value ) {
			$part = $parts[ $key ] ?? null;
			if ( ! $part || ! $part['preview_callback'] || ( ! $part['available'] && 0 !== strpos( $key, 'epc/' ) ) || ! is_array( $value ) ) {
				return IC_EPC_Full_Layout_Data::provider_error( 403 ); }
			$valid = rest_validate_value_from_schema( $value, $part['preview_schema'], 'parts.' . $key );
			if ( is_wp_error( $valid ) ) {
				$valid->add_data( array( 'status' => 400 ) );
				return $valid; }
		}
		$meta = array();
		foreach ( $fields as $key => $value ) {
			if ( 'excerpt' !== $key ) {
				$meta[ '_' . $key ] = $value; }
		}
		$selection = $request['selection'];
		if ( null !== $selection && ! isset( $values['epc/variations'] ) ) {
			return IC_EPC_Full_Layout_Data::provider_error(); }
		$clean_preview = self::clean_canvas_enabled() && function_exists( 'ic_epc_clean_body_context' );
		return self::with_preview(
			$id,
			$meta,
			$fields,
			static function () use ( $id, $generation, $values, $parts, $selection, $clean_preview ) {
				$render = static function () use ( $id, $generation, $values, $parts, $clean_preview ) {
					$html = array();
					foreach ( $values as $key => $value ) {
						$callback = static function () use ( $parts, $key, $id, $value ) {
							return call_user_func( $parts[ $key ]['preview_callback'], $id, $value );
						};
						// The editor always displays the editable product price, even after a variation choice.
						$result = $clean_preview && in_array( $key, array( 'epc/size', 'epc/weight', 'epc/sku', 'epc/mpn' ), true ) ? self::with_clean_preview( $id, $callback ) : $callback();
						if ( is_wp_error( $result ) ) {
							return $result; }
						$html[ $key ] = (string) $result;
					}
					return array(
						'generation' => $generation,
						'html'       => $html,
					);
				};
				return isset( $values['epc/variations'] ) && is_callable( array( 'ic_cart_variations_front', 'preview' ) ) ? ic_cart_variations_front::preview( $id, $values['epc/variations'], $render, $selection ) : $render();
			}
		);
	}
	/**
	 * Project a product's metadata and object for one render, including nested calls.
	 *
	 * @param mixed $id Product or part identifier.
	 * @param mixed $meta Product metadata.
	 * @param mixed $fields Field definitions.
	 * @param mixed $callback Callback callable.
	 */
	public static function with_preview( $id, $meta, $fields, $callback ) {
		$project = static function ( $value, $object_id, $key ) use ( $id, $meta ) {
			return (int) $object_id === (int) $id && array_key_exists( $key, $meta ) ? array( $meta[ $key ] ) : $value;
		};
		$key     = 'ic_product_' . $id;
		$present = isset( $GLOBALS['implecode'] ) && array_key_exists( $key, $GLOBALS['implecode'] );
		$prior   = $GLOBALS['implecode'][ $key ] ?? null;
		// A box renderer nests inside the field projection. Keep that projected
		// excerpt instead of reloading the saved post for the inner render.
		$post = clone ( self::$preview_depth && $prior instanceof IC_Product && $prior->post instanceof WP_Post ? $prior->post : get_post( $id ) );
		if ( array_key_exists( 'excerpt', $fields ) ) {
			$post->post_excerpt = $fields['excerpt']; }
		add_filter( 'get_post_metadata', $project, PHP_INT_MAX, 3 );
		$GLOBALS['implecode'][ $key ] = new IC_Product( $id, $post );
		++self::$preview_depth;
		try {
			return IC_EPC_Full_Layout_Renderer::instance()->with_product( $id, $callback );
		} finally {
			--self::$preview_depth;
			remove_filter( 'get_post_metadata', $project, PHP_INT_MAX );
			if ( $present ) {
				$GLOBALS['implecode'][ $key ] = $prior;
			} else {
				unset( $GLOBALS['implecode'][ $key ] ); }
		}
	}

	/** Handle editor action requests.
	 *
	 * @param WP_REST_Request $request Native request.
	 */
	public function action( $request ) {
		$id = (int) $request['id'];
		if ( '/ic-epc/v1/product-layout-editor/dismiss' === $request->get_route() ) {
			update_user_meta( get_current_user_id(), '_ic_epc_full_layout_notice_dismissed_' . $id, true );
			return array( 'dismissed' => true );
		}
		$result = ( new IC_EPC_Product_Layouts() )->create_default(
			array(
				'nonce'    => $request['source_nonce'],
				'recreate' => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'state'          => $this->state( $id ),
			'editor'         => $this->transport( $id ),
			'management_url' => IC_EPC_Product_Layout_Admin::management_url(),
		);
	}
	/**
	 * Return the normal editor destination after consuming an actor autosave.
	 *
	 * @param int $product_id Editable catalog parent.
	 * @param int $revision_id Actor autosave just restored by native navigation.
	 * @return string Safe native editor URL, or empty for unrelated navigation.
	 */
	private function restored_autosave_url( $product_id, $revision_id ) {
		$post     = get_post( $product_id );
		$revision = wp_get_post_revision( $revision_id );
		if ( ! ic_epc_full_layout_product_editor_available() || ! $post || 'al_product' !== get_quasi_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) || ! $revision || (int) $revision->post_parent !== (int) $post->ID || get_current_user_id() !== (int) $revision->post_author || ! wp_is_post_autosave( $revision ) ) {
			return '';
		}
		return add_query_arg( 'message', 5, get_edit_post_link( $post->ID, 'raw' ) );
	}
	/**
	 * Finish successful autosave navigation before core consumes that revision.
	 *
	 * Current core deletes a consumed autosave during editor load, while its new
	 * revision browser would reopen the same now-deleted query identity. This is
	 * read-only navigation after the native restore; C2 remains the only writer.
	 */
	public function restore_navigation() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'GET' !== $request_method ) {
			return;
		}
	 // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only native success navigation; no writes or authority are inferred from the notice query arguments.
		if ( 5 !== absint( $_GET['message'] ?? 0 ) || 'edit' !== sanitize_key( wp_unslash( $_GET['action'] ?? '' ) ) ) {
			return;
		}
	 // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Identity lookup only; the destination helper checks parent, actor, editor context and edit capability without mutation.
		$url = $this->restored_autosave_url( absint( $_GET['post'] ?? 0 ), absint( $_GET['revision'] ?? 0 ) );
	 // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only native editor context, after the helper has authorized this parent/actor identity.
		if ( $url && use_block_editor_for_post( absint( $_GET['post'] ?? 0 ) ) ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
	/** Core supplies separate initial edits for an auto-draft after its entity preload.
	 *
	 * @param array  $paths Preload paths.
	 * @param object $context Editor context.
	 */
	public function preload( $paths, $context ) {
		global $post;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! ic_epc_full_layout_product_editor_available() || ! $post instanceof WP_Post || ! $screen || ! $screen->is_block_editor() || ! isset( $context->post ) || (int) $context->post->ID !== (int) $post->ID || 'al_product' !== get_quasi_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $paths;
		}
		if ( 'auto-draft' !== $post->post_status || isset( $this->initial_description[ $post->ID ] ) ) {
			return $paths;
		}
		$editor = $this->transport( (int) $post->ID );
		if ( ! is_wp_error( $editor ) ) {
			$this->initial_description[ $post->ID ] = $post->post_content;
			// A screen-local clone feeds core's initial_edits; cached/persisted posts stay canonical.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Screen-local clone prevents virtual content from persisting.
			$post               = clone $post;
			$post->post_content = self::merge( $editor['layout'], $this->initial_description[ $post->ID ] );
		}
		return $paths;
	}

	/**
	 * Frontend shell classes for an ephemeral editor preview.
	 *
	 * @param int $id Saved preview product ID, or zero before sample selection.
	 * @return string Product page classes.
	 */
	public static function canvas_classes( $id ) {
		$settings = get_product_page_settings();
		$template = 'sections' === $settings['template'] ? 'boxed' : $settings['template'];
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Preserve the established product-class hook for extensions.
		$classes = 'al_product responsive type-page product-' . (int) $id . ' ' . $template . ' ' . apply_filters( 'product-class', '', $id );
		return implode( ' ', array_unique( array_merge( get_post_class( $classes, $id ), array( 'ic-epc-full-layout' ) ) ) );
	}

	/** Whether the current product design can use the native Clean canvas. */
	private static function clean_canvas_enabled() {
		return function_exists( 'ic_epc_clean_design_available' ) && ic_epc_clean_design_available() && 'clean-formatted' === get_product_page_settings()['template'];
	}

	/**
	 * Shared native preview canvas presentation.
	 *
	 * @param int $id Saved preview product ID, or zero before sample selection.
	 * @return array Editor canvas configuration.
	 */
	public static function canvas_config( $id ) {
		$config = array( 'canvasClasses' => self::canvas_classes( $id ) );
		if ( self::clean_canvas_enabled() ) {
			$config['cleanCanvas']        = true;
			$config['cleanCanvasClasses'] = 'ic-epc-clean-native-canvas ic-clean-full ic-clean-mode-' . ic_get_catalog_mode() . ' ' . design_schemes( 'box', 0 );
			$config['canvasClasses']     .= ' ' . $config['cleanCanvasClasses'];
		}
		return $config;
	}

	/** Load styles through core's iframe-aware block-assets entrypoint. */
	public function enqueue_canvas() {
		global $post;
		if ( ! is_admin() || ! ic_epc_full_layout_product_editor_available() || ! $post instanceof WP_Post || 'al_product' !== get_quasi_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		self::enqueue_canvas_styles();
	}
	/** Shared product and source canvas assets; callers authorize their screen. */
	public static function enqueue_canvas_styles() {
		wp_enqueue_style( 'al_product_styles' );
		if ( function_exists( 'ic_variations_register_styles' ) ) {
			ic_variations_register_styles();
			wp_enqueue_style( 'ic_variations' ); }
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'al_product_admin_styles' );
		IC_EPC_Full_Layout_Parts::register_style();
		wp_enqueue_style( 'ic-epc-full-layout' );
		wp_enqueue_style( 'ic-epc-full-layout-editor', AL_PLUGIN_BASE_PATH . 'includes/blocks/full-layout-editor.min.css' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/full-layout-editor.min.css' ), array(), IC_EPC_VERSION );
		do_action( 'ic_epc_full_layout_canvas_styles' );
		$additional_css = wp_strip_all_tags( apply_filters( 'product_page_additional_styles', '' ) );
		if ( $additional_css && ! in_array( $additional_css, (array) wp_styles()->get_data( 'ic-epc-full-layout-editor', 'after' ), true ) ) {
			wp_add_inline_style( 'ic-epc-full-layout-editor', $additional_css );
		}
		// Core collects this handle for the native iframe as well as the outer editor.
		$lock_css = IC_Settings_Lock::css();
		if ( ! in_array( $lock_css, (array) wp_styles()->get_data( 'ic-epc-full-layout-editor', 'after' ), true ) ) {
			wp_add_inline_style( 'ic-epc-full-layout-editor', $lock_css );
		}
		$screen = get_current_screen();
		if ( ! $screen || ! $screen->is_block_editor() || wp_should_load_block_editor_scripts_and_styles() || ! self::clean_canvas_enabled() ) {
			return;
		}
		$asset        = 'templates/assets/clean-design.min.css';
		$dependencies = wp_style_is( 'al_product_styles', 'registered' ) ? array( 'al_product_styles' ) : array();
		wp_enqueue_style( 'ic-epc-clean-design', AL_PLUGIN_BASE_PATH . $asset, $dependencies, ic_filemtime( AL_BASE_PATH . '/' . $asset, true ) );
		// Native source SSR wraps the image; let the image itself own the
		// same natural-aspect border as the product editor's inline image.
		if ( IC_EPC_Product_Layouts::POST_TYPE === $screen->post_type ) {
			$source_image_css = '.editor-styles-wrapper #product_page.ic-epc-clean-native-canvas .ic-epc-source-part.wp-block-ic-epc-image-gallery .entry-thumbnail.product-image { border: 0; border-radius: 0; }'
				. '.editor-styles-wrapper #product_page.ic-epc-clean-native-canvas .ic-epc-source-part.wp-block-ic-epc-image-gallery .entry-thumbnail.product-image :is(img) { display: block; width: 100%; height: auto; aspect-ratio: auto; object-fit: fill; border-radius: 8px; background: transparent; }';
			if ( ! in_array( $source_image_css, (array) wp_styles()->get_data( 'ic-epc-clean-design', 'after' ), true ) ) {
				wp_add_inline_style( 'ic-epc-clean-design', $source_image_css );
			}
		}
	}

	/** Enqueue editor assets. */
	public function enqueue() {
		global $post;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! ic_epc_full_layout_product_editor_available() || ! $post instanceof WP_Post || 'al_product' !== get_quasi_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) || ! $screen || ! $screen->is_block_editor() ) {
			return;
		}
		$transport = $this->transport( (int) $post->ID );
		if ( is_wp_error( $transport ) ) {
			return;
		}
		wp_enqueue_script( 'ic-epc-product-tabs' );
		wp_enqueue_script( 'ic-epc-layout' );
		wp_enqueue_script( 'ic-epc-layout-canonicalizer' );
		wp_enqueue_script( 'ic-epc-description' );
		wp_add_inline_script( 'ic-epc-description', 'window.icEpcFullDescription=true;', 'before' );
		$dependencies = array( 'wp-api-fetch', 'wp-blocks', 'wp-data', 'wp-block-editor', 'wp-editor', 'wp-i18n', 'ic-epc-layout-canonicalizer', 'wp-hooks' );
		wp_enqueue_media( array( 'post' => $post->ID ) );
		wp_enqueue_script( 'ic-epc-full-layout-transport', AL_PLUGIN_BASE_PATH . 'includes/blocks/js/full-layout-transport.min.js' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/js/full-layout-transport.min.js' ), $dependencies, IC_EPC_VERSION, true );
		$tab_baseline = IC_EPC_Product_Tabs::baseline( $post->ID );
		$config       = array(
			'tabs'           => IC_EPC_Product_Tabs::config( $tab_baseline['layout'], $tab_baseline['scope'] ),
			'id'             => (int) $post->ID,
			'type'           => $post->post_type,
			'path'           => rest_get_route_for_post( $post->ID ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'sourceNonce'    => wp_create_nonce( IC_EPC_Product_Layouts::NONCE_ACTION ),
			'description'    => $this->initial_description[ $post->ID ] ?? $post->post_content,
			'autoDraft'      => 'auto-draft' === $post->post_status,
			'state'          => $this->state( $post->ID ),
			'editor'         => $transport,
			'dismissed'      => (bool) get_user_meta( get_current_user_id(), '_ic_epc_full_layout_notice_dismissed_' . $post->ID, true ),
			'partRegistry'   => array_values( IC_EPC_Full_Layout_Registry::client( $post->ID ) ),
			'legacyImage'    => $this->thumbnail_config( $post->ID ),
			// Same decision as the inline saves: metabox values of non-writable fields stay with their module saver.
			'inlineWritable' => array(
				'_sku'   => IC_EPC_Full_Layout_Data::inline_writable( 'sku' ),
				'_mpn'   => IC_EPC_Full_Layout_Data::inline_writable( 'mpn' ),
				'_price' => IC_EPC_Full_Layout_Data::inline_writable( 'price' ),
			),
			'promo'          => array(
				'visible' => IC_EPC_Product_Layout_Admin::promo_visible( 'product-panel' ),
				'url'     => IC_EPC_Product_Layout_Admin::promo_url( 'product-panel' ),
			),
		);
		if ( 'ecommerce-product-catalog' !== IC_CATALOG_PLUGIN_SLUG ) {
			$config['catalogName'] = IC_CATALOG_PLUGIN_NAME;
		}
		$config = array_merge( $config, self::canvas_config( $post->ID ) );
		wp_add_inline_script( 'ic-epc-product-tabs', 'window.icEpcTabsConfig=' . wp_json_encode( $config['tabs'] ) . ';', 'before' );
		wp_add_inline_script( 'ic-epc-full-layout-transport', 'window.icEpcFullLayoutConfig=' . wp_json_encode( $config ) . ';', 'before' );
		wp_enqueue_script( 'ic-epc-full-layout-editor', AL_PLUGIN_BASE_PATH . 'includes/blocks/js/full-layout-editor.min.js' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/js/full-layout-editor.min.js' ), array( 'media-editor', 'wp-compose', 'ic-epc-product-tabs', 'ic-epc-full-layout-transport', 'wp-plugins', 'wp-edit-post', 'wp-components', 'wp-element', 'wp-hooks', 'wp-server-side-render' ), IC_EPC_VERSION, true );
		do_action( 'ic_epc_inline_editor_enqueued', (int) $post->ID, 'ic-epc-full-layout-editor' );
	}
}
