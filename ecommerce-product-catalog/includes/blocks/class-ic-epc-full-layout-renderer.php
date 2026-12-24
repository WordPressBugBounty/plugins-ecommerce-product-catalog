<?php
/**
 * Read-only full-layout frontend dispatch.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps full-layout rendering inside the existing product-page lifecycle. */
class IC_EPC_Full_Layout_Renderer {
	/**
	 * Replacement stack.
	 *
	 * @var array
	 */
	private $replacement_stack = array();
	/** Canonical description input for each active dispatch. */
	/**
	 * Canonical descriptions.
	 *
	 * @var array
	 */
	private $description_stack = array();
	/** Whether native editor actions have run in each active layout. */
	/**
	 * Native admin actions.
	 *
	 * @var array
	 */
	private $admin_actions = array();
	/**
	 * Nesting guard for the marked generic-template entry.
	 *
	 * @var int
	 */
	private $generic_depth = 0;
	/**
	 * Request-only selected-template inspection.
	 *
	 * @var array<string,bool>
	 */
	private $template_paths = array();
	/** Shared renderer instance.
	 *
	 * @var self Singleton.
	 */
	private static $instance;
	/** Cached read-only eligibility results.
	 *
	 * @var array Read-only eligibility cache.
	 */
	private $layouts = array();
	/** Active product render stack.
	 *
	 * @var array Active product render stack.
	 */
	private $active = array();
	/** Per-body Clean projections, indexed by active render depth.
	 *
	 * @var array
	 */
	private $clean_projections = array();
	/** Current PHP shell scopes.
	 *
	 * @var array Standard/custom PHP shell scope.
	 */
	private $shells = array();
	/** Products already reported to editors.
	 *
	 * @var array Diagnostics already emitted.
	 */
	private $notices = array();

	/** Return the shared renderer instance.
	 *
	 * @return self Renderer.
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Register neutral frontend signals and scoped core block filters. */
	private function __construct() {
		add_action( 'clean_post_cache', array( $this, 'invalidate' ) );
		add_action( 'ic_epc_product_layout_invalidate', array( $this, 'invalidate' ) );
		foreach ( array( 'add_option_' . IC_EPC_Product_Layouts::OPTION, 'update_option_' . IC_EPC_Product_Layouts::OPTION, 'delete_option_' . IC_EPC_Product_Layouts::OPTION ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate' ) );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate_meta' ), 10, 3 );
		}
		add_filter( 'the_content', array( $this, 'generic_content' ), 8 );
		add_filter( 'post_class', array( $this, 'post_classes' ), 20 );
		add_filter( 'ic_product_page_settings', array( $this, 'page_settings' ) );
		add_filter( 'ic_epc_full_layout_uses_blocks', array( $this, 'uses_blocks' ), 10, 2 );
		add_filter( 'render_block_data', array( $this, 'block_data' ), 10, 3 );
		add_filter( 'render_block_context', array( $this, 'block_context' ), 10, 3 );
		add_filter( 'pre_render_block', array( $this, 'pre_render' ), PHP_INT_MAX, 3 );
		add_filter( 'render_block', array( $this, 'rendered_block' ), 30, 2 );
		foreach ( array( 'size', 'weight', 'sku', 'mpn' ) as $field ) {
			add_filter( 'render_block_ic-epc/' . $field, array( $this, 'project_clean_field' ), PHP_INT_MAX, 2 );
		}
	}

	/** Invalidate cached layout state for a product.
	 *
	 * @param int $id Product.
	 */
	public function invalidate( $id = 0 ) {
		$this->layouts = array();
		unset( $GLOBALS['implecode'][ 'ic_product_' . $id ] );
	}

	/**
	 * Invalidate cached metadata-dependent layout state.
	 *
	 * @param int|array $meta_id Metadata row.
	 * @param int       $id Product.
	 * @param string    $key Metadata key.
	 */
	public function invalidate_meta( $meta_id, $id, $key ) {
		if ( IC_EPC_Product_Layouts::ORIGIN === $key ) {
			$this->invalidate( $id ); }
		if ( in_array( $key, array( IC_EPC_Full_Layout::ENABLED, IC_EPC_Full_Layout::OVERRIDE ), true ) ) {
			$this->invalidate( $id );
		}
	}

	/**
	 * Check the cheap marker before any uncached state query or block parse.
	 *
	 * @param int  $id Product.
	 * @param bool $refresh Recheck inherited layout at the body boundary.
	 * @return array|null Valid layout, or legacy.
	 */
	public function eligibility( $id, $refresh = false ) {
		$id = (int) $id;
		if ( ! $id ) {
			return null;
		}
		$args = array();
		$pair = null;
		// Selection only; preview_pair verifies the native nonce, actor and revision.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Passed to the C2 authorization boundary below.
		// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda,WordPress.Security.NonceVerification.Recommended -- Both IDs are dynamic values, and the request ID is only a selection hint before the C2 authorization boundary.
		if ( is_preview() && $id === absint( $_GET['preview_id'] ?? 0 ) ) {
			$args = array(
				'context'  => 'preview',
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- C2 validates this exact native preview nonce.
				'nonce'    => sanitize_text_field( wp_unslash( $_GET['preview_nonce'] ?? '' ) ),
				'actor_id' => get_current_user_id(),
			);
		}
		$cache_key = $id . ':' . get_current_user_id() . ':' . ( $args ? $args['nonce'] : 'saved' );
		if ( array_key_exists( $cache_key, $this->layouts ) ) {
			$cached = $this->layouts[ $cache_key ];
			// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both signatures are computed runtime values.
			if ( ! $refresh || ! $cached || 'override' === $cached['source'] || $cached['classic_runtime_signature'] === IC_EPC_Full_Layout_Extension_Output::runtime_signature() ) {
				return $cached;
			}
		}
		$this->layouts[ $cache_key ] = null;
		if ( ! $args && ! IC_EPC_Full_Layout::is_enabled( $id ) ) {
			return null;
		}
		try {
			$layout = ic_epc_get_product_layout( $id, $args );
			if ( ! is_wp_error( $layout ) && ! empty( $layout['enabled'] ) ) {
				$pair = $layout['preview_pair'] ?? null;
				if ( ! $pair ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Canonical saved content must bypass core preview substitution and invalid optional layout metadata; prepared product ID only.
					$saved = $wpdb->get_row( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID=%d", $id ), ARRAY_A );
					if ( ! is_array( $saved ) || $wpdb->last_error ) {
						return null;
					}
					$description = $saved['post_content'];
				} else {
					$description = $pair['description'];
				}
				unset( $layout['state_token'] );
				$layout['description_input']         = $description;
				$layout['classic_runtime_signature'] = IC_EPC_Full_Layout_Extension_Output::runtime_signature();
				$this->layouts[ $cache_key ]         = $layout;
			} elseif ( is_wp_error( $layout ) ) {
				$this->notice( $layout, $id );
			}
		} catch ( Throwable $error ) {
			$this->notice( new WP_Error( 'ic_epc_layout_render', 'Cannot resolve product layout.' ), $id );
		}
		return $this->layouts[ $cache_key ];
	}

	/** Emit an editor-only diagnostic notice.
	 *
	 * @param WP_Error $error Diagnostic without content.
	 * @param int      $id Product.
	 */
	private function notice( $error, $id ) {
		if ( isset( $this->notices[ $id ] ) || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$this->notices[ $id ] = true;
		$message              = apply_filters( 'ic_epc_full_layout_render_notice', $error->get_error_message(), $error, $id );
		if ( $message ) {
			do_action( 'ic_epc_full_layout_render_error', $error, $id, $message );
		}
	}

	/** Check whether a product is already being rendered.
	 *
	 * @param int $id Product.
	 * @return bool Product is already rendering, or depth limit reached.
	 */
	public function is_active( $id ) {
		return count( $this->active ) >= 32 || in_array( (int) $id, $this->active, true );
	}

	/** Enter a product PHP shell scope.
	 *
	 * @param int  $id Product.
	 * @param bool $standard Resolved shell belongs to EPC.
	 */
	public function begin_shell( $id, $standard ) {
		$parent         = empty( $this->shells ) ? true : end( $this->shells )['standard'];
		$this->shells[] = array(
			'id'       => (int) $id,
			'standard' => $standard && $parent,
		);
	}

	/** Restore the enclosing PHP shell scope. */
	public function end_shell() {
		array_pop( $this->shells );
	}

	/** Determine whether the current shell uses a validated layout.
	 *
	 * @param bool $value Neutral signal default.
	 * @param int  $id Product.
	 * @return bool Current shell uses valid full blocks.
	 */
	public function uses_blocks( $value = false, $id = 0 ) {
		if ( empty( $this->shells ) ) {
			return false;
		}
		$scope = end( $this->shells );
		$id    = $id ? (int) $id : $scope['id'];
		return $id === $scope['id'] && $scope['standard'] && ! file_exists( get_custom_product_page_inside_path() ) && ! post_password_required( $id ) && null !== $this->eligibility( $id );
	}

	/** Add the neutral converted-layout wrapper class.
	 *
	 * @param array $classes Original wrapper classes.
	 * @return array Wrapper classes.
	 */
	public function post_classes( $classes ) {
		if ( $this->uses_blocks() ) {
			$classes[] = 'ic-epc-full-layout';
		}
		return $classes;
	}

	/** Apply converted-layout template styling.
	 *
	 * @param array $settings Saved settings.
	 * @return array Effective styling, never stored.
	 */
	public function page_settings( $settings ) {
		if ( $this->uses_blocks() && 'sections' === $settings['template'] ) {
			$scope = end( $this->shells );
			if ( IC_EPC_Product_Tabs::contains_tabs( $this->eligibility( $scope['id'] )['blocks'] ?? array() ) ) {
				return $settings;
			}
			$settings['template'] = 'boxed';
		}
		return $settings;
	}

	/**
	 * Render the body at the common built-in PHP body boundary only.
	 *
	 * @param int $id Product.
	 * @return string|null Handled body, or legacy fallback.
	 */
	public function render_body( $id ) {
		$id = (int) $id;
		if ( $this->is_active( $id ) ) {
			return '';
		}
		if ( ! $this->uses_blocks( false, $id ) ) {
			return null;
		}
		$layout = $this->eligibility( $id, true );
		if ( ! $layout ) {
			return null;
		}
		IC_EPC_Product_Tabs::begin( $layout['blocks'] );
		$this->active[]            = $id;
		$this->admin_actions[]     = false;
		$this->description_stack[] = $layout['description_input'];
		$this->replacement_stack[] = IC_EPC_Full_Layout_Registry::replacements( $layout['blocks'], $id );
		try {
			return $this->with_product(
				$id,
				function () use ( $layout, $id ) {
					$level      = ob_get_level();
					$depth      = count( $this->active );
					$projection = null;
					ob_start();
					try {
						IC_EPC_Full_Layout_Parts::late_style();
						$blocks = $layout['blocks'];
						if ( ! is_admin() && 'clean-formatted' === get_product_page_settings()['template'] && function_exists( 'ic_epc_clean_body_context' ) ) {
							$projection                        = (object) array(
								'prefix'  => 'IC_EPC_CLEAN_' . wp_generate_uuid4() . '_',
								'fields'  => array(),
								'pending' => array(),
								'flow'    => 0,
							);
							$this->clean_projections[ $depth ] = $projection;
							$blocks                            = $this->mark_clean_fields( $blocks, $projection, 0 );
						}
						foreach ( $blocks as $block ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core block rendering returns prepared markup.
							echo render_block( $block );
						}
						$html = ob_get_clean();
						return $projection ? $this->expand_clean_fields( $html, $projection ) : $html;
					} finally {
						if ( $projection ) {
							foreach ( $projection->pending as $marker ) {
								ic_epc_clean_body_context( $id, 'pop' );
							}
							unset( $this->clean_projections[ $depth ] );
						}
						while ( ob_get_level() > $level ) {
							ob_end_clean();
						}
					}
				}
			);
		} catch ( Throwable $error ) {
			$this->notice( new WP_Error( 'ic_epc_full_layout_ambiguous', 'Cannot render full-layout blocks.' ), $id );
			return null;
		} finally {
			IC_EPC_Product_Tabs::end();
			array_pop( $this->active );
			array_pop( $this->admin_actions );
			array_pop( $this->description_stack );
			array_pop( $this->replacement_stack );
		}
	}

	/**
	 * Mark resolved native fields without changing the WordPress block structure.
	 *
	 * @param array  $blocks Resolved runtime nodes.
	 * @param object $projection Current Clean render.
	 * @param int    $flow Authored sibling group, shared across neutral slots.
	 * @return array Runtime nodes.
	 */
	private function mark_clean_fields( $blocks, $projection, $flow ) {
		foreach ( $blocks as &$block ) {
			$name   = $block['blockName'];
			$part   = 'ic-epc/part' === $name ? ( $block['attrs']['partId'] ?? '' ) : 'epc/' . substr( (string) $name, 7 );
			$native = 'ic-epc/' . substr( $part, 4 ) === $name;
			if ( ( $native || 'ic-epc/part' === $name ) && in_array( $part, array( 'epc/size', 'epc/weight', 'epc/sku', 'epc/mpn' ), true ) ) {
				$marker                        = $projection->prefix . count( $projection->fields ) . '_END';
				$block['ic_epc_clean_field']   = $marker;
				$projection->fields[ $marker ] = array(
					'part' => $part,
					'flow' => $flow,
					'kind' => in_array( $part, array( 'epc/size', 'epc/weight' ), true ) ? 'tiles' : 'meta',
					'html' => '',
				);
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$transparent          = IC_EPC_Full_Layout::LAYOUT_BLOCK === $name
					|| ( 'ic-epc/part-slot' === $name && in_array( $block['attrs']['slot'] ?? '', array( 'price-area', 'after-price' ), true ) );
				$block['innerBlocks'] = $this->mark_clean_fields( $block['innerBlocks'], $projection, $transparent ? $flow : ++$projection->flow );
			}
		}
		return $blocks;
	}

	/**
	 * Capture native markup after the ordinary block callback and close its scope.
	 *
	 * @param string $html Rendered content.
	 * @param array  $block Runtime node.
	 * @return string Render marker or ordinary content.
	 */
	public function project_clean_field( $html, $block ) {
		$projection = $this->clean_projections[ count( $this->active ) ] ?? null;
		$marker     = $block['ic_epc_clean_field'] ?? '';
		if ( ! $projection || ! isset( $projection->pending[ $marker ] ) ) {
			return $html;
		}
		unset( $projection->pending[ $marker ] );
		ic_epc_clean_body_context( end( $this->active ), 'pop' );
		return $this->capture_clean_field( $html, $projection, $marker );
	}

	/**
	 * Keep only populated native field tables for the current projection.
	 *
	 * @param string $html Rendered content.
	 * @param object $projection Current Clean render.
	 * @param string $marker Runtime field marker.
	 * @return string Marker for a populated field.
	 */
	private function capture_clean_field( $html, $projection, $marker ) {
		$html = trim( $html );
		if ( false === strpos( $html, '<table' ) ) {
			return '';
		}
		$projection->fields[ $marker ]['html'] = $html;
		return $marker;
	}

	/**
	 * Join adjacent populated fields in the buffered output at their authored positions.
	 *
	 * @param string $html Rendered Clean body.
	 * @param object $projection Current Clean render.
	 * @return string Body with native tiles and identifier lines.
	 */
	private function expand_clean_fields( $html, $projection ) {
		$pieces = preg_split( '/(' . preg_quote( $projection->prefix, '/' ) . '[0-9]+_END)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$seen   = array();
		$output = '';
		$group  = null;
		$gap    = '';
		foreach ( $pieces as $piece ) {
			$field = $projection->fields[ $piece ] ?? null;
			if ( $field ) {
				if ( '' === $field['html'] || isset( $seen[ $field['flow'] ][ $field['part'] ] ) ) {
					continue;
				}
				$seen[ $field['flow'] ][ $field['part'] ] = true;
				$tiles                                    = 'tiles' === $field['kind'];
				$join                                     = $group && $group['kind'] === $field['kind'] && $group['flow'] === $field['flow'];
				if ( ! $join ) {
					$output .= ( $group ? '</div>' : '' ) . $gap;
					$output .= $tiles ? '<div class="ic-clean-attribute-tiles">' : '<div class="ic-clean-product-meta">';
				} else {
					$output .= $gap;
				}
				$output .= $tiles ? '<div class="ic-clean-measurement">' . $field['html'] . '</div>' : $field['html'];
				$group   = $field;
				$gap     = '';
			} elseif ( $group && '' === trim( preg_replace( '/<!--.*?-->/s', '', $piece ) ) ) {
				$gap .= $piece;
			} else {
				$output .= ( $group ? '</div>' : '' ) . $gap . $piece;
				$group   = null;
				$gap     = '';
			}
		}
		return $output . ( $group ? '</div>' : '' ) . $gap;
	}

	/** Run under one product, restoring exact nested EPC and WP context keys.
	 *
	 * @param int      $id Product.
	 * @param callable $callback Work.
	 * @param bool     $set_post Whether to set the global post.
	 * @return mixed Callback result.
	 */
	public function with_product( $id, $callback, $set_post = true ) {
		$layout  = is_preview() ? $this->eligibility( $id ) : null;
		$pair    = $layout['preview_pair'] ?? null;
		$project = static function ( $value, $object_id, $key ) use ( $id, $pair ) {
			if ( ! $pair || (int) $object_id !== (int) $id ) {
				return $value; }
			if ( '_price' === $key ) {
				return array( $pair['price'] ); }
			if ( '_thumbnail_id' === $key ) {
				return array( $pair['image'] ); }
			return in_array( $key, array( '_sku', '_mpn', '_size_length', '_size_width', '_size_height', '_weight' ), true ) ? array( $pair['identifiers'][ substr( $key, 1 ) ] ) : apply_filters( 'ic_epc_inline_preview_meta', $value, $id, $key, $pair );
		};
		if ( $pair ) {
			add_filter( 'get_post_metadata', $project, PHP_INT_MAX, 3 );
		}
		$keys  = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'wp_query', 'wp_the_query' );
		$saved = array();
		foreach ( $keys as $key ) {
			$saved[ $key ] = array( array_key_exists( $key, $GLOBALS ), $GLOBALS[ $key ] ?? null );
		}
		$products = array();
		foreach ( array_merge( array( 'product_id', 'prev_product_id' ), $pair ? array( $id . '_product_image', 'ic_product_' . $id ) : array() ) as $key ) {
			$products[ $key ] = array( isset( $GLOBALS['implecode'] ) && array_key_exists( $key, $GLOBALS['implecode'] ), $GLOBALS['implecode'][ $key ] ?? null );
		}
		if ( $pair ) {
			unset( $GLOBALS['implecode'][ $id . '_product_image' ] );
			$preview_post                                = clone get_post( $id );
			$preview_post->post_excerpt                  = $pair['excerpt'];
			$GLOBALS['implecode'][ 'ic_product_' . $id ] = new IC_Product( $id, $preview_post );
		}
		try {
			if ( $pair ) {
				do_action( 'ic_epc_inline_preview_enter', $id, $pair ); }
			if ( $set_post ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Product rendering requires temporary post context.
					$GLOBALS['post'] = $pair ? $preview_post : get_post( $id );
				setup_postdata( $GLOBALS['post'] );
			}
			ic_set_product_id( $id, false, false, true );
			return call_user_func( $callback );
		} finally {
			try {
				if ( $pair ) {
					do_action( 'ic_epc_inline_preview_leave', $id, $pair ); }
			} finally {
				if ( $pair ) {
					remove_filter( 'get_post_metadata', $project, PHP_INT_MAX ); }
				foreach ( $saved as $key => $value ) {
					if ( $value[0] ) {
						$GLOBALS[ $key ] = $value[1];
					} else {
						unset( $GLOBALS[ $key ] );
					}
				}
				foreach ( $products as $key => $value ) {
					if ( $value[0] ) {
						$GLOBALS['implecode'][ $key ] = $value[1];
					} else {
						unset( $GLOBALS['implecode'][ $key ] );
					}
				}
			}
		}
	}

	/** Add current-product context to parsed blocks.
	 *
	 * @param array         $block Parsed node.
	 * @param array         $source Original node.
	 * @param WP_Block|null $parent Parent.
	 * @return array Context-only attributes; storage is untouched.
	 */
	public function block_data( $block, $source, $parent ) {
		if ( ! empty( $this->active ) && in_array(
			$block['blockName'],
			array_merge(
				array( 'ic-epc/name', 'ic-epc/image-gallery', 'ic-epc/short-description', 'ic-price-field/ic-price-table' ),
				array_map(
					static function ( $name ) {
						return 'ic-epc/' . $name; },
					array_keys( IC_EPC_Full_Layout_Parts::titles() )
				)
			),
			true
		) ) {
			unset( $block['attrs']['selectedProduct'] );
			$block['attrs']['ic_context_id'] = end( $this->active );
		}
		return $block;
	}

	/** Add current-product context to block rendering.
	 *
	 * @param array    $context Core block context.
	 * @param array    $block Parsed node.
	 * @param WP_Block $parent Parent.
	 * @return array Current product post context.
	 */
	public function block_context( $context, $block, $parent ) {
		if ( ! empty( $this->active ) ) {
			$id                  = end( $this->active );
			$context['postId']   = $id;
			$context['postType'] = get_post_type( $id );
		}
		return $context;
	}

	/**
	 * Resolve only the outer queried marked product; unmarked requests exit immediately.
	 *
	 * @param int $context_id Optional product ID from the content context.
	 * @return int Eligible marked product ID, or zero.
	 */
	private function generic_product( $context_id = 0 ) {
		if ( $this->generic_depth || $this->active || $this->shells || is_admin() || doing_filter( 'get_the_excerpt' ) || ! is_singular() ) {
			return 0;
		}
		$id = (int) get_queried_object_id();
		if ( ! $id || ( $context_id && $id !== (int) $context_id ) || 'al_product' !== get_quasi_post_type( get_post_type( $id ) ) || null === $this->eligibility( $id ) ) {
			return 0;
		}
		$content = $GLOBALS['_wp_current_template_content'] ?? '';
		$key     = hash( 'sha256', $content );
		if ( ! isset( $this->template_paths[ $key ] ) ) {
			$visited                      = array();
			$this->template_paths[ $key ] = $this->has_product_page( parse_blocks( $content ), $visited );
		}
		return $this->template_paths[ $key ] ? 0 : $id;
	}

	/**
	 * Inspect read-only template references with bounded recursive patterns and parts.
	 *
	 * @param array $blocks Parsed template blocks.
	 * @param array $visited Previously inspected template references, updated in place.
	 * @return bool Whether a Product Page entrypoint is present.
	 */
	private function has_product_page( $blocks, &$visited ) {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'];
			if ( 'ic-epc/product-page' === $name ) {
				return true;
			}
			if ( $this->has_product_page( $block['innerBlocks'], $visited ) ) {
				return true;
			}
			$content = '';
			$key     = $name . ':' . wp_json_encode( $block['attrs'] );
			if ( isset( $visited[ $key ] ) || count( $visited ) >= 64 ) {
				continue;
			}
			$visited[ $key ] = true;
			if ( 'core/template-part' === $name && ! empty( $block['attrs']['slug'] ) ) {
				$part    = get_block_template( ( $block['attrs']['theme'] ?? get_stylesheet() ) . '//' . $block['attrs']['slug'], 'wp_template_part' );
				$content = $part ? $part->content : '';
			} elseif ( 'core/block' === $name && ! empty( $block['attrs']['ref'] ) ) {
				$part    = get_post( (int) $block['attrs']['ref'] );
				$content = $part && 'wp_block' === $part->post_type ? $part->post_content : '';
			} elseif ( 'core/pattern' === $name && ! empty( $block['attrs']['slug'] ) ) {
				$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $block['attrs']['slug'] );
				$content = $pattern['content'] ?? '';
			}
			if ( $content && $this->has_product_page( parse_blocks( $content ), $visited ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Dispatch marked content in a generic or PHP template through the product shell.
	 *
	 * @param string $content Native post content.
	 * @return string Product shell output or unchanged native content.
	 */
	public function generic_content( $content ) {
		$id = $this->generic_product( get_the_ID() );
		return $id ? $this->generic_dispatch( $id ) : $content;
	}

	/**
	 * Check whether marked generic-template content has already passed through the shell.
	 *
	 * @param string $content Filtered post content.
	 * @return bool Whether the current marked product shell is present.
	 */
	public function generic_dispatched( $content ) {
		return $this->generic_product( get_the_ID() ) && false !== strpos( $content, 'id="product_page"' );
	}

	/**
	 * Reuse the B2 shell/body path and restore all ambient product and buffer state.
	 *
	 * @param int $id Marked product ID.
	 * @return string Buffered native product shell output.
	 */
	private function generic_dispatch( $id ) {
		++$this->generic_depth;
		$level = ob_get_level();
		ob_start();
		try {
			$this->with_product(
				$id,
				static function () {
					content_product_adder_single();
				}
			);
			return ob_get_clean();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			--$this->generic_depth;
		}
	}

	/** Preserve the native editor-action boundary in the default details section.
	 *
	 * @param string $html Rendered section.
	 * @param array  $block Parsed layout block.
	 * @return string Section with the existing native actions, once per dispatch.
	 */
	public function rendered_block( $html, $block ) {
		if ( ! $this->active || 'core/columns' !== $block['blockName'] || 'product_details_container' !== ( $block['attrs']['anchor'] ?? '' ) || ! preg_match( '/(?:^|\s)ic-epc-product-details(?:\s|$)/', $block['attrs']['className'] ?? '' ) ) {
			return $html;
		}
		// The removable hook-area part owns this boundary. Unconditional output
		// here would duplicate it and resurrect explicitly removed output.
		if ( isset( IC_EPC_Full_Layout_Registry::get()['epc/extension-admin-actions'] ) ) {
			return $html; }
		$index = count( $this->admin_actions ) - 1;
		if ( $this->admin_actions[ $index ] ) {
			return $html;
		}
		$this->admin_actions[ $index ] = true;
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- EPC registers this native product-editor capability.
		if ( ! current_user_can( 'edit_products' ) ) {
			return $html;
		}
		$level = ob_get_level();
		ob_start();
		try {
			do_action( 'ic_product_admin_actions', get_post( end( $this->active ) ) );
			return $html . ob_get_clean();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/** Intercept blocks so Description receives one content pipeline.
	 *
	 * @param string|null   $content Pre-rendered result.
	 * @param array         $block Native node.
	 * @param WP_Block|null $parent Parent.
	 * @return string|null Result or core rendering.
	 */
	public function pre_render( $content, $block, $parent ) {
		$projection = $this->clean_projections[ count( $this->active ) ] ?? null;
		$marker     = $block['ic_epc_clean_field'] ?? '';
		if ( ! $projection || ! isset( $projection->fields[ $marker ] ) ) {
			return $this->render_layout_part( $content, $block, $parent );
		}

		if ( null !== $content ) {
			return $this->capture_clean_field( $content, $projection, $marker );
		}
		$id               = end( $this->active );
		$scope            = ic_epc_clean_body_context( $id, 'push' );
		$scope->measuring = true;
		$defer            = false;
		try {
			$html = $this->render_layout_part( null, $block, $parent );
			if ( null === $html ) {
				// Let WP render the original native leaf with its original parent and filters.
				$projection->pending[ $marker ] = true;
				$defer                          = true;
				return null;
			}
			return $this->capture_clean_field( $html, $projection, $marker );
		} finally {
			if ( ! $defer ) {
				ic_epc_clean_body_context( $id, 'pop' );
			}
		}
	}

	/**
	 * Dispatch EPC-owned shortcuts and let WordPress render the remaining nodes.
	 *
	 * @param string|null   $content Pre-rendered result.
	 * @param array         $block Native node.
	 * @param WP_Block|null $parent Parent.
	 * @return string|null Result or core rendering.
	 */
	private function render_layout_part( $content, $block, $parent ) {
		if ( null === $content && empty( $this->active ) && 'core/post-content' === $block['blockName'] ) {
			$id = $this->generic_product( $parent->context['postId'] ?? 0 );
			if ( $id ) {
				return $this->generic_dispatch( $id );
			}
		}
		if ( empty( $this->active ) && in_array( $block['blockName'], array( 'ic-epc/tabs', 'ic-epc/tab' ), true ) ) {
			return ''; }
		if ( null === $content ) {
			$id = $this->active ? end( $this->active ) : (int) ( $block['attrs']['ic_context_id'] ?? $parent->context['postId'] ?? 0 );
			if ( $id && ! ( $this->replacement_stack && in_array( $block['blockName'], end( $this->replacement_stack ), true ) ) ) {
				$composed = $this->compose_native_part( $block, $id );
				if ( null !== $composed ) {
					return $composed;
				}
				$registered = IC_EPC_Full_Layout_Registry::render_native( $block['blockName'], $id, $block['attrs'] ?? array() );
				if ( null !== $registered ) {
					return $registered;
				}
			}
		}
		if ( empty( $this->active ) ) {
			return $content;
		}
		$id   = end( $this->active );
		$name = $block['blockName'];
		if ( $this->replacement_stack && in_array( $name, end( $this->replacement_stack ), true ) ) {
			return ''; }
		if ( 'ic-epc/tabs' === $name ) {
			return IC_EPC_Product_Tabs::render( $block ); }
		if ( 'ic-epc/tab' === $name ) {
			return ''; }
		if ( 'ic-epc/part' === $name ) {
			$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
			return $type ? call_user_func(
				$type->render_callback,
				$block['attrs'] ?? array(),
				'',
				new WP_Block(
					$block,
					array(
						'postId'   => $id,
						'postType' => get_post_type( $id ),
					)
				)
			) : '';
		}
		// An unconfigured layout part follows the native product-page related
		// template; configured standalone widget blocks keep their own contract.
		if ( 'ic-epc/related-products' === $name && empty( $block['attrs'] ) ) {
			$key = 'block:ic-epc/related-products:' . $id;
			if ( ! ic_epc_product_output_guard( $key ) ) {
				return '';
			}
			try {
				return get_related_products( null, true, $id );
			} finally {
				ic_epc_product_output_guard( $key, false );
			}
		}
		if ( IC_EPC_Full_Layout::LAYOUT_BLOCK === $name ) {
			return implode( '', array_map( 'render_block', $block['innerBlocks'] ) );
		}
		if ( IC_EPC_Full_Layout::BLOCK === $name ) {
			return $this->description( $id );
		}
		if ( 'core/post-content' === $name && ( ! $parent || empty( $parent->context['postId'] ) || $id === (int) $parent->context['postId'] ) ) {
			return '';
		}
		if ( $name && ! WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			return '';
		}
		return $content;
	}


	/**
	 * Apply trusted plugin composition around the normal Full block renderer.
	 *
	 * @param array $block Native block.
	 * @param int   $id Resolved product ID.
	 * @return string|null Composed output or null to leave core rendering in place.
	 */
	private function compose_native_part( $block, $id ) {
		$name = $block['blockName'];
		$part = 'ic-price-field/ic-price-table' === $name ? 'price-table' : substr( (string) $name, 7 );
		if ( 'ic-epc/' . $part !== $name && 'ic-price-field/ic-price-table' !== $name ) {
			return null;
		}
		$hook          = 'ic_epc_full_layout_native_renderer_' . $part;
		$compose_price = 'price-table' === $part && IC_EPC_Full_Layout_Registry::has_sold_notice( $id );
		if ( ( ! has_filter( $hook ) && ! $compose_price ) || ! ic_epc_full_layout_part_scope() || ! is_ic_product( $id ) || post_password_required( $id ) ) {
			return null;
		}
		$key = 'native-composition:' . $part . ':' . $id;
		if ( ! ic_epc_product_output_guard( $key ) ) {
			return null;
		}
		try {
			$block['attrs']['ic_context_id'] = $id;
			$native                          = static function () use ( $block ) {
				return render_block( $block );
			};
			return $this->with_product(
				$id,
				static function () use ( $part, $id, $block, $native ) {
					return IC_EPC_Full_Layout_Registry::compose( $part, $id, $block['attrs'], $native );
				}
			);
		} finally {
			ic_epc_product_output_guard( $key, false );
		}
	}

	/**
	 * Apply the established Description pipeline with only EPC substitution paused.
	 *
	 * @param int $id Product.
	 * @return string Filtered Description.
	 */
	private function description( $id ) {
		global $wp_filter;
		if ( ! ic_epc_product_text_guard( $id, 'long' ) ) {
			return ''; }
		IC_EPC_Product_Tabs::description_scope( true );
		$removed = array();
		$order   = isset( $wp_filter['the_content'] ) ? $wp_filter['the_content']->callbacks : array();
		foreach ( $order as $priority => $callbacks ) {
			foreach ( $callbacks as $key => $callback ) {
				$fn = $callback['function'];
				if ( ! is_array( $fn ) ) {
					continue;
				}
				$class = is_object( $fn[0] ) ? get_class( $fn[0] ) : $fn[0];
				if ( ( 0 === strcasecmp( $class, 'IC_Catalog_Template' ) && 'product_page_content' === $fn[1] ) || ( 0 === strcasecmp( $class, 'IC_Shortcode_Catalog' ) && in_array( $fn[1], array( 'set_content', 'auto_add_shortcode', 'the_content_filter', 'catalog_query', 'overwrite_query' ), true ) ) ) {
					$removed[ $priority ][ $key ] = $callback;
					remove_filter( 'the_content', $fn, $priority );
				}
			}
		}
		try {
			ic_register_product_description_filters();
			$description = apply_filters( 'get_product_description', end( $this->description_stack ), $id );
			if ( '' === $description ) {
				return ''; }
			$names   = get_single_names();
			$heading = empty( $names['product_description'] ) ? '' : '<h3 class="catalog-header">' . esc_html( $names['product_description'] ) . '</h3>';
			return '<div id="product_description" class="product-description">' . $heading . "\n" . apply_filters( 'simple' === get_integration_type() && ! is_ic_shortcode_integration() ? 'product_simple_description' : 'the_content', $description ) . '</div>';
		} finally {
			IC_EPC_Product_Tabs::description_scope( false );
			ic_epc_product_text_guard( $id, 'long', false );
			foreach ( $removed as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					add_filter( 'the_content', $callback['function'], $priority, $callback['accepted_args'] );
				}
				$current = $wp_filter['the_content']->callbacks[ $priority ] ?? array();
				$restore = array();
				foreach ( $order[ $priority ] as $key => $original ) {
					if ( isset( $callbacks[ $key ] ) ) {
						$restore[ $key ] = $callbacks[ $key ];
					} elseif ( isset( $current[ $key ] ) ) {
						$restore[ $key ] = $current[ $key ];
					}
				}
				$wp_filter['the_content']->callbacks[ $priority ] = $restore + $current;
			}
			if ( $removed ) {
				ksort( $wp_filter['the_content']->callbacks, SORT_NUMERIC );
			}
		}
	}
}
