<?php
/** Saved-data fallback for classic hook output without a registered owner.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** One independently removable part per classic hook area. */
class IC_EPC_Full_Layout_Extension_Output {
	/** The hooks owned by product-page-inside.php, in shell order. */
	public static function areas() {
		return array(
			'before_product_details'        => array( 'before-details', __( 'Before Details', 'ecommerce-product-catalog' ) ),
			'product_details'               => array( 'product-details', __( 'Product Details', 'ecommerce-product-catalog' ) ),
			'product_details_container_end' => array( 'details-container-end', __( 'Details Container End', 'ecommerce-product-catalog' ) ),
			'ic_product_admin_actions'      => array( 'admin-actions', __( 'Admin Actions', 'ecommerce-product-catalog' ) ),
			'after_product_details'         => array( 'after-details', __( 'After Details', 'ecommerce-product-catalog' ) ),
			'after_after_product_details'   => array( 'below-details', __( 'Below Details', 'ecommerce-product-catalog' ) ),
			'single_product_end'            => array( 'page-end', __( 'Page End', 'ecommerce-product-catalog' ) ),
		);
	}
	/** Register saved-only blocks and descriptors, after every owner registered. */
	public static function register() {
		foreach ( self::areas() as $hook => $area ) {
			$name = 'ic-epc/extension-' . $area[0];
			/* translators: %s: classic product-page hook area. */
			$title  = sprintf( __( 'Extension Output — %s', 'ecommerce-product-catalog' ), $area[1] );
			$render = static function ( $attrs, $content, $block ) use ( $hook ) {
				$id = (int) ( $attrs['ic_context_id'] ?? $block->context['postId'] ?? ic_get_product_id() );
				return self::render( $hook, $id );
			};
			register_block_type(
				$name,
				array(
					'api_version'     => 3,
					'title'           => $title,
					'category'        => 'widgets',
					'uses_context'    => array( 'postId', 'postType' ),
					'attributes'      => array( 'ic_context_id' => array( 'type' => 'number' ) ),
					'supports'        => array(
						'html'     => false,
						'inserter' => false,
					),
					'render_callback' => $render,
				)
			);
			ic_epc_register_product_page_part(
				'epc/extension-' . $area[0],
				array(
					'block_name'      => $name,
					'label'           => $title,
					'extension_name'  => 'ecommerce-product-catalog' === IC_CATALOG_PLUGIN_SLUG ? __( 'eCommerce Product Catalog', 'ecommerce-product-catalog' ) : IC_CATALOG_PLUGIN_NAME,
					'order'           => 1000 + array_search( $hook, array_keys( self::areas() ), true ),
					'offer'           => true,
					'auto_default'    => true,
					'default_anchor'  => 'classic',
					'classic_hook'    => $hook,
					'render_callback' => static function ( $id ) use ( $hook ) {
						return self::render( $hook, $id ); },
				)
			);
		}
	}
	/**
	 * Find parts that own a registered callback.
	 *
	 * Descriptor owners remain authoritative when callbacks are removed or unavailable.
	 *
	 * @param callable|string|array $callback Registered callback.
	 * @return string[] Owning part identifiers.
	 */
	public static function owners( $callback ) {
		$key = _wp_filter_build_unique_id( '', $callback, 0 );
		$ids = array();
		foreach ( IC_EPC_Full_Layout_Registry::classic_owners() as $id => $callbacks ) {
			foreach ( $callbacks as $owned ) {
				if ( _wp_filter_build_unique_id( '', $owned, 0 ) === $key ) {
					$ids[] = $id;
					break; }
			}
		}
		return $ids;
	}
	/**
	 * Get default placement around unowned callbacks.
	 *
	 * Default placement uses the first unowned callback. Later callbacks retain
	 * their mutual priority/registration order inside this one part, including
	 * those originally interleaved with owned parts (DO-FIX2-EXT-CATCHALL).
	 * Each neighboring part occupies one position, at its first callback on the hook.
	 *
	 * @param string      $hook Hook name.
	 * @param string|null $target Target part identifier.
	 * @param int|null    $projected_priority Priority used only when the owner has no live occurrence.
	 * @return array Placement identifiers and priority.
	 */
	public static function position( $hook, $target = null, $projected_priority = null ) {
		global $wp_filter;
		$first  = $projected_priority;
		$before = array();
		$after  = array();
		$found  = false;
		$seen   = array();
		foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$owners = self::owners( $callback['function'] );
				if ( null !== $projected_priority && $priority >= $projected_priority ) {
					$found = true;
				}
				if ( ! $found && ( null === $target ? ! $owners : in_array( $target, $owners, true ) ) ) {
					$found = true;
					$first = $priority; }
				foreach ( $owners as $owner ) {
					if ( $target === $owner || isset( $seen[ $owner ] ) ) {
						continue;
					}
					$seen[ $owner ] = true;
					if ( $found ) {
						$before[] = $owner;
					} else {
						$after[] = $owner;
					}
				}
			}
		}
		return array(
			'before'   => $before,
			'after'    => array_reverse( $after ),
			'priority' => $first,
		);
	}
	/**
	 * Find a valid insertion point without moving authored children.
	 *
	 * @param array      $nodes Product layout block entries.
	 * @param array      $part Product part descriptor.
	 * @param array|null $parts Already resolved descriptors for this product.
	 * @return array|null Insertion path and index, or null when no point exists.
	 */
	public static function insertion( $nodes, $part, $parts = null ) {
		$parts = $parts ?? IC_EPC_Full_Layout_Registry::get();
		foreach ( array( 'before', 'after' ) as $direction ) {
			foreach ( $part['classic_position'][ $direction ] ?? array() as $id ) {
				foreach ( $nodes as $entry ) {
					$node = $entry['node'];
					// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- The operands are dynamic identifiers, so neither value is a constant to move first.
					if ( ( 'ic-epc/part' === $node['blockName'] ? $id === ( $node['attrs']['partId'] ?? '' ) : $node['blockName'] === ( $parts[ $id ]['block_name'] ?? '' ) ) ) {
						$path = $entry['path'];
						if ( 'before' === $direction && 'epc/description' === $id && 'after_product_details' === $part['classic_hook'] && 'plain' === IC_EPC_Product_Tabs::page_template() ) {
							$path = self::before_description_path( $nodes, $path );
						}
						$index = array_pop( $path );
						return array(
							'path'  => $path,
							'index' => $index + ( 'after' === $direction ? 1 : 0 ),
						);
					}
				}
			}
		}
		foreach ( $nodes as $entry ) {
			$node  = $entry['node'];
			$class = $node['attrs']['className'] ?? '';
			if ( 'product_details' === $part['classic_hook'] && 'core/column' === $node['blockName'] && preg_match( '/(?:^|\s)ic-epc-details-column(?:\s|$)/', $class ) ) {
				return array(
					'path'  => $entry['path'],
					'index' => count( $node['innerBlocks'] ),
				);
			}
			if ( 'single_product_end' === $part['classic_hook'] && 'after-product-description' === $class ) {
				return array(
					'path'  => $entry['path'],
					'index' => count( $node['innerBlocks'] ),
				);
			}
		}
		foreach ( $nodes as $entry ) {
			if ( 'ic-epc/layout' !== $entry['node']['blockName'] ) {
				continue; }
			$children = $entry['node']['innerBlocks'];
			$index    = count( $children );
			foreach ( $children as $i => $child ) {
				$class = $child['attrs']['className'] ?? '';
				if ( 'ic-epc-product-details' === $class && in_array( $part['classic_hook'], array( 'before_product_details', 'product_details_container_end', 'ic_product_admin_actions' ), true ) ) {
					$index = $i + ( 'before_product_details' === $part['classic_hook'] ? 0 : 1 );
				}
				if ( 'ic_product_admin_actions' === $part['classic_hook'] && 'epc/extension-details-container-end' === ( $child['attrs']['partId'] ?? '' ) ) {
					$index = $i + 1; }
				if ( in_array( $part['classic_hook'], array( 'after_product_details', 'after_after_product_details' ), true ) && 'after-product-description' === $class ) {
					$index = $i;
					break; }
			}
			return array(
				'path'  => $entry['path'],
				'index' => $index,
			);
		}
		return null;
	}

	/**
	 * Anchor early plain-template output before the container that supplies the Description heading.
	 *
	 * @param array $nodes Indexed product layout nodes.
	 * @param array $path Path to the matched Description block.
	 * @return array Path to the tabs container, or to Description when it stands alone.
	 */
	private static function before_description_path( $nodes, $path ) {
		if ( count( $path ) < 3 ) {
			return $path;
		}
		$tab_path = array_slice( $path, 0, -1 );
		foreach ( $nodes as $entry ) {
			if ( $tab_path === $entry['path'] && 'ic-epc/tab' === $entry['node']['blockName'] && IC_EPC_Product_Tabs::builtin( $entry['node'] ) && 'epc/description' === $entry['node']['attrs']['tabId'] ) {
				return array_slice( $tab_path, 0, -1 );
			}
		}
		return $path;
	}
	/**
	 * List callback occurrences in shell, priority, and registration order.
	 *
	 * @param array $callbacks Registered callback list.
	 * @return array Callback rows with hook, priority, sequence, and callable.
	 */
	public static function occurrences( $callbacks ) {
		global $wp_filter;
		$keys = array_map(
			static function ( $callback ) {
				return _wp_filter_build_unique_id( '', $callback, 0 );
			},
			$callbacks
		);
		$rows = array();
		foreach ( self::areas() as $hook => $area ) {
			$sequence = 0;
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $entries ) {
				foreach ( $entries as $key => $entry ) {
					if ( in_array( $key, $keys, true ) ) {
						$rows[] = array(
							'hook'     => $hook,
							'priority' => $priority,
							'sequence' => $sequence,
							'function' => $entry['function'],
						); }
					++$sequence;
				}
			}
		}
		return $rows;
	}
	/**
	 * Capture registered owned callbacks, never a request-supplied callable.
	 *
	 * @param array|null $callbacks Registered callbacks, or null for unowned output.
	 * @param int        $id Product identifier.
	 * @return string Captured callback output.
	 */
	public static function capture( $callbacks, $id ) {
		$html = '';
		foreach ( self::areas() as $hook => $area ) {
			$html .= self::capture_hook( $hook, $id, $callbacks ); }
		return $html;
	}
	/** Snapshot actual skipped-hook registrations, excluding projected editor positions. */
	public static function runtime_signature() {
		global $wp_filter;
		$areas = array();
		foreach ( self::areas() as $hook => $area ) {
			$areas[ $hook ] = array_map( 'array_keys', $wp_filter[ $hook ]->callbacks ?? array() );
		}
		return $areas;
	}

	/**
	 * Render declared callbacks from a single live position.
	 *
	 * @param array  $callbacks Trusted callback identities.
	 * @param int    $id Product ID.
	 * @param string $hook Classic hook.
	 * @return string
	 */
	public static function capture_area( $callbacks, $id, $hook ) {
		return self::capture_hook( $hook, $id, $callbacks );
	}

	/**
	 * Render a trusted callback at a projected classic editor position.
	 *
	 * @param callable $callback Trusted callback.
	 * @param int      $id Product ID.
	 * @param string   $hook Classic action.
	 * @param int      $priority Classic priority.
	 * @param int      $accepted_args Classic accepted argument count.
	 * @return string
	 */
	public static function capture_projected( $callback, $id, $hook, $priority, $accepted_args = 1 ) {
		return self::capture_hook( $hook, $id, array( $callback ), array( $callback, $priority, $accepted_args ) );
	}

	/** Neutral classic callback positions used only by fresh default generation. */
	public static function positions() {
		$rows = array();
		foreach ( IC_EPC_Full_Layout_Registry::classic_owners()as$id => $callbacks ) {
			foreach ( self::occurrences( $callbacks )as$row ) {
				$row['part_id'] = $id;
					$rows[]     = $row;}
		}
		return apply_filters( 'ic_epc_product_page_classic_positions', $rows );
	}
	/**
	 * Capture unowned callbacks with classic arguments and hook semantics.
	 *
	 * @param string $hook Classic hook name.
	 * @param int    $id Product identifier.
	 * @return string Captured callback output.
	 */
	public static function render( $hook, $id ) {
		return self::capture_hook( $hook, $id, null ); }
	/**
	 * Safely run a filtered copy of one classic action.
	 *
	 * @param string     $hook Classic hook name.
	 * @param int        $id Product identifier.
	 * @param array|null $callbacks Registered callbacks, or null for unowned output.
	 * @param array|null $projected Trusted callback, priority and accepted argument count.
	 * @return string Captured callback output.
	 */
	private static function capture_hook( $hook, $id, $callbacks, $projected = null ) {
		global $wp_filter, $wp_current_filter, $wp_actions;
		if ( ! isset( self::areas()[ $hook ] ) || ! $id || ! is_ic_product( $id ) || post_password_required( $id ) || ( 'ic_product_admin_actions' === $hook && ! current_user_can( 'edit_products' ) ) ) {
			return ''; }
		$original = $wp_filter[ $hook ] ?? null;
		if ( ! $original instanceof WP_Hook && ! $projected ) {
			return ''; }
		$keys     = null === $callbacks ? null : array_map(
			static function ( $callback ) {
				return _wp_filter_build_unique_id( '', $callback, 0 );
			},
			$callbacks
		);
		$filtered = $original instanceof WP_Hook ? clone $original : new WP_Hook();
		if ( $projected ) {
			$filtered->add_filter( $hook, $projected[0], $projected[1], $projected[2] );
		}
		foreach ( $original->callbacks ?? array() as $priority => $entries ) {
			foreach ( $entries as $key => $entry ) {
				if ( null === $keys ? self::owners( $entry['function'] ) : ! in_array( $key, $keys, true ) ) {
					$filtered->remove_filter( $hook, $entry['function'], $priority ); }
			}
		}
		if ( ! $filtered->callbacks ) {
			return '';}
		$guard = 'classic-capture:' . $hook . ':' . $id . ':' . hash( 'sha256', implode( '|', array_keys( $filtered->callbacks ) ) . ( null === $keys ? 'fallback' : implode( '|', $keys ) ) );
		if ( ! ic_epc_product_output_guard( $guard ) ) {
			return '';}
		$level        = ob_get_level();
		$stack        = $wp_current_filter;
		$action_count = $wp_actions[ $hook ] ?? null;
		$front_query  = $GLOBALS['implecode']['is_front_query'] ?? null;
		$had_front    = array_key_exists( 'is_front_query', (array) ( $GLOBALS['implecode'] ?? array() ) );
		try {
			return IC_EPC_Full_Layout_Renderer::instance()->with_product(
				$id,
				static function () use ( $id, $hook, $filtered ) {
					global $wp_filter,$wp_query,$wp_the_query;
					$query                    = $wp_query instanceof WP_Query ? clone $wp_query : new WP_Query();
					$query->queried_object    = get_post( $id );
					$query->queried_object_id = $id;
					$query->post              = get_post( $id );
					$query->is_single         = true;
					$query->is_singular       = true;
					$query->is_page           = false;
					$query->is_home           = false;
					$query->is_archive        = false;
					$query->is_search         = false;
					$query->is_404            = false;
					$query->set( 'post_type', get_post_type( $id ) );
					$GLOBALS['implecode']['is_front_query'] = 1;
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Provide the product query context while running copied classic callbacks; restore the original query after capture.
					$wp_query = $query;
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Keep the main query aligned with the temporary product query until the callback capture ends.
					$wp_the_query = $query;
					$args         = 'before_product_details' === $hook ? array( $id, get_product_page_settings() ) : array( get_post( $id ), get_single_names() );
					if ( 'single_product_end' === $hook ) {
						$args[] = get_current_screen_tax();}
					if ( 'ic_product_admin_actions' === $hook ) {
						$args = array( get_post( $id ) );}
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swap the isolated hook callback set for this capture only.
						$wp_filter[ $hook ] = $filtered;
					ob_start();
					do_action_ref_array( $hook, $args );
					return ob_get_clean();
				}
			);
		} finally {
			if ( $had_front ) {
				$GLOBALS['implecode']['is_front_query'] = $front_query;
			} else {
				unset( $GLOBALS['implecode']['is_front_query'] );
			}
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original hook callbacks after the isolated capture.
			if ( null === $original ) {
				unset( $wp_filter[ $hook ] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original callback set after capture.
				$wp_filter[ $hook ] = $original;
			}
			if ( null === $action_count ) {
				unset( $wp_actions[ $hook ] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action count after capture.
				$wp_actions[ $hook ] = $action_count;
			}
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore WordPress hook-stack state after the isolated capture.
			$wp_current_filter = $stack;
			while ( ob_get_level() > $level ) {
				ob_end_clean();}
			ic_epc_product_output_guard( $guard, false );
		}
	}
}
