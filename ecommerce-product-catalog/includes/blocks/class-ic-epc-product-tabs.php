<?php
/**
 * Neutral Product Tabs blocks, conversion proof and feature boundary.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Owns tab structure without depending on an extension. */
class IC_EPC_Product_Tabs {
	const FEATURE = 'custom-product-tabs';
	/** Trusted render allowlists, scoped to a resolved layout.
	 *
	 * @var array
	 */
	private static $scopes = array();
	/** Exact provider part whose heading is supplied by the current tab.
	 *
	 * @var string
	 */
	private static $native_part = '';
	/** Header suppression depth.
	 *
	 * @var int
	 */
	private static $depth = 0;
	/** Canonical product data never supplies layout provenance.
	 *
	 * @var int
	 */
	private static $description_depth = 0;

	/** Register neutral blocks and lock display names. */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ), 55 );
		add_filter( 'ic_settings_lock_extension_names', array( $this, 'names' ), 100, 2 );
	}
	/**
	 * Supply the approved fallback through the standard names mechanism.
	 *
	 * @param array  $names Names.
	 * @param string $feature Feature key.
	 */
	public function names( $names, $feature ) {
		return self::FEATURE === $feature && empty( $names ) ? array( 'Product Page Customizer' ) : $names;
	}
	/** Register metadata and the shared native editor script. */
	public function register() {
		wp_register_script( 'ic-epc-product-tabs', AL_PLUGIN_BASE_PATH . 'includes/blocks/tabs/block.js' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/tabs/block.js' ), array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-data', 'wp-components', 'wp-hooks', 'wp-i18n' ), IC_EPC_VERSION, true );
		register_block_type(
			__DIR__ . '/tabs',
			array(
				'editor_script'   => 'ic-epc-product-tabs',
				'render_callback' => '__return_empty_string',
			)
		);
		register_block_type(
			__DIR__ . '/tab',
			array(
				'editor_script'   => 'ic-epc-product-tabs',
				'render_callback' => '__return_empty_string',
			)
		);
	}
	/** Whether an active extension supplies the feature. */
	public static function unlocked() {
		return IC_Settings_Lock::is_unlocked( self::FEATURE ); }
	/**
	 * Exact legacy details group shape.
	 *
	 * @param array $block Block.
	 * @return bool Whether this is a legacy group.
	 */
	public static function legacy_group( $block ) {
		return 'core/group' === ( $block['blockName'] ?? '' ) && is_string( $block['attrs']['className'] ?? null ) && 'after-product-details' === ( $block['attrs']['anchor'] ?? '' ) && preg_match( '/(?:^|\s)after-product-details(?:\s|$)/', $block['attrs']['className'] ?? '' );
	}
	/** Encode a provenance record with stable key order.
	 *
	 * @param array $origin Origin.
	 * @return string JSON.
	 */
	private static function origin_json( $origin ) {
		return wp_json_encode(
			array(
				'version'    => $origin['version'],
				'donorScope' => $origin['donorScope'],
				'donorHash'  => $origin['donorHash'],
				'donorPath'  => $origin['donorPath'],
				'childIndex' => $origin['childIndex'],
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}
	/** Deterministic identity for exactly one stored donor slot.
	 *
	 * @param array $origin Origin.
	 * @return string ID.
	 */
	public static function legacy_id( $origin ) {
		return 'legacy-' . hash( 'sha256', 'legacy-tab-v1:' . self::origin_json( $origin ) ); }
	/**
	 * Validate the provenance shape independently of feature activation.
	 *
	 * @param mixed $origin Origin.
	 * @return bool Whether valid.
	 */
	private static function valid_origin( $origin ) {
		if ( ! is_array( $origin ) || count( $origin ) !== 5 || 1 !== ( $origin['version'] ?? null ) || ! is_string( $origin['donorScope'] ?? null ) || ! is_string( $origin['donorHash'] ?? null ) || ! preg_match( '/^(?:product|layout):[1-9][0-9]*$/D', $origin['donorScope'] ?? '' ) || ! preg_match( '/^[a-f0-9]{64}$/D', $origin['donorHash'] ?? '' ) || ! isset( $origin['donorPath'] ) || ! is_array( $origin['donorPath'] ) || array_values( $origin['donorPath'] ) !== $origin['donorPath'] || ! is_int( $origin['childIndex'] ?? null ) || $origin['childIndex'] < 0 ) {
			return false; }
		foreach ( $origin['donorPath'] as $index ) {
			if ( ! is_int( $index ) || $index < 0 ) {
				return false; }
		}
		return true;
	}
	/**
	 * Walk layout nodes, excluding description data.
	 *
	 * @param array    $blocks Blocks.
	 * @param callable $callback Callback.
	 * @param array    $path Path.
	 * @param string   $parent Parent.
	 * @return void
	 */
	// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Keep the established public method parameter name for compatibility.
	public static function walk( $blocks, $callback, $path = array(), $parent = '' ) {
		foreach ( $blocks as $index => $block ) {
			$here = array_merge( $path, array( $index ) );
			$callback( $block, $here, $parent );
			if ( IC_EPC_Full_Layout::BLOCK !== ( $block['blockName'] ?? '' ) ) {
				self::walk( $block['innerBlocks'] ?? array(), $callback, $here, $block['blockName'] ?? '' ); }
		}
	}
	/**
	 * Built-ins are reserved identities containing their matching EPC part.
	 *
	 * @param array $block Block.
	 * @return bool Whether built-in.
	 */
	public static function builtin( $block ) {
		$id = $block['attrs']['tabId'] ?? '';
		if ( ! in_array( $id, array( 'epc/description', 'epc/attributes' ), true ) || isset( $block['attrs']['legacyOrigin'] ) ) {
			return false; }
		$found = false;
		self::walk(
			$block['innerBlocks'] ?? array(),
			static function ( $child ) use ( $id, &$found ) {
				if ( ( $child['blockName'] ?? '' ) === 'ic-' . $id ) {
					$found = true;
				} }
		);
		return $found;
	}
	/**
	 * Check the reserved native tab shape, independently of provider activation.
	 *
	 * @param array $block Tab block.
	 * @return array|null Part identity and membership, or null for a different or invalid block.
	 */
	public static function native_tab( $block ) {
		$attrs = $block['attrs'] ?? array();
		$id    = $attrs['tabId'] ?? '';
		if ( 'ic-epc/tab' !== ( $block['blockName'] ?? '' ) || ! is_string( $id ) ||
			! preg_match( '~^native-([a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*)$~D', $id, $match ) ||
			! is_string( $attrs['title'] ?? null ) || array_key_exists( 'legacyOrigin', $attrs ) ||
			'' !== trim( $block['innerHTML'] ?? '' ) ) {
			return null;
		}

		$part_id = $match[1];
		$filled  = false;
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			if ( null === ( $child['blockName'] ?? null ) && '' === trim( $child['innerHTML'] ?? '' ) && empty( $child['innerBlocks'] ) ) {
				continue;
			}
			if ( $filled || 'ic-epc/part' !== ( $child['blockName'] ?? '' ) || ( $child['attrs']['partId'] ?? '' ) !== $part_id ||
				! empty( $child['innerBlocks'] ) || '' !== trim( $child['innerHTML'] ?? '' ) ) {
				return null;
			}
			$filled = true;
		}
		return array(
			'part_id' => $part_id,
			'filled'  => $filled,
		);
	}

	/**
	 * Find structurally valid saved native identities and reject ambiguous duplicates.
	 *
	 * @param array $blocks Trusted layout blocks.
	 * @return array Native tab membership.
	 */
	private static function native_memberships( $blocks ) {
		$tabs = array();
		$seen = array();
		self::walk(
			$blocks,
			static function ( $block, $path, $parent ) use ( &$tabs, &$seen ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Keep the established walk callback argument name.
				$id = $block['attrs']['tabId'] ?? '';
				if ( 'ic-epc/tab' !== ( $block['blockName'] ?? '' ) || ! is_string( $id ) || 0 !== strpos( $id, 'native-' ) ) {
					return;
				}
				if ( isset( $seen[ $id ] ) ) {
					unset( $tabs[ $id ] );
					return;
				}
				$seen[ $id ] = true;
				$native      = self::native_tab( $block );
				if ( 'ic-epc/tabs' === $parent && $native ) {
					$tabs[ $id ] = $native + array( 'attrs' => $block['attrs'] );
				}
			}
		);
		return $tabs;
	}

	/**
	 * Whether the current native tab supplies a provider's heading.
	 *
	 * @param string $part_id Registered provider part ID.
	 * @return bool Whether the provider should omit its own heading.
	 */
	public static function native_heading( $part_id ) {
		return '' !== self::$native_part && self::$native_part === $part_id;
	}

	/**
	 * Validate nesting, stable identities and immutable provenance syntax.
	 *
	 * @param array $blocks Blocks.
	 * @return true|WP_Error Validation result.
	 */
	public static function validate( $blocks ) {
		$ids   = array();
		$valid = true;
		self::walk(
			$blocks,
			static function ( $block, $path, $parent ) use ( &$ids, &$valid ) {
				$name  = $block['blockName'] ?? '';
				$attrs = $block['attrs'] ?? array();
				if ( 'ic-epc/tabs' === $parent && 'ic-epc/tab' !== $name && ( $name || '' !== trim( $block['innerHTML'] ?? '' ) ) ) {
					$valid = false; }
				if ( 'ic-epc/tabs' === $name && ! in_array( $attrs['showAs'] ?? 'follow', array( 'follow', 'tabs', 'sections', 'accordion' ), true ) ) {
					$valid = false; }
				if ( 'ic-epc/tab' !== $name ) {
					return; }
				$id = $attrs['tabId'] ?? '';
				if ( 'ic-epc/tabs' !== $parent || ! is_string( $id ) || ( ! preg_match( '~^(?:epc/(?:description|attributes)|legacy-[a-f0-9]{64}|custom-[a-zA-Z0-9-]{8,80})$~D', $id ) && ! self::native_tab( $block ) ) || isset( $ids[ $id ] ) || ! is_string( $attrs['title'] ?? '' ) ) {
					$valid = false;
					return; }
				$ids[ $id ] = true;
				if ( 0 === strpos( $id, 'epc/' ) && ! self::builtin( $block ) ) {
					$valid = false; }
				if ( isset( $attrs['legacyOrigin'] ) ) {
					if ( ! self::valid_origin( $attrs['legacyOrigin'] ) || self::legacy_id( $attrs['legacyOrigin'] ) !== $id ) {
						$valid = false; }
				} elseif ( 0 === strpos( $id, 'legacy-' ) ) {
					$valid = false; }
			}
		);
		return $valid ? true : IC_EPC_Full_Layout::instance()->layout_error( 'tabs' );
	}
	/** Enumerate the trusted stored groups offered for explicit conversion.
	 *
	 * @param array|string $layout Layout.
	 * @param string       $scope Scope.
	 * @return array Donors.
	 */
	public static function donors( $layout, $scope ) {
		$donors = array();
		self::walk(
			is_string( $layout ) ? parse_blocks( $layout ) : $layout,
			static function ( $block, $path ) use ( &$donors, $scope ) {
				if ( ! self::legacy_group( $block ) ) {
					return; }
				$unit     = array(
					'version'    => 1,
					'donorScope' => $scope,
					'donorHash'  => hash( 'sha256', IC_EPC_Layout_Canonicalizer::canonicalize( array( $block ) )['canonical'] ),
					'donorPath'  => $path,
				);
				$children = array();
				foreach ( $block['innerBlocks'] as $index => $child ) {
					$origin     = array_merge( $unit, array( 'childIndex' => $index ) );
					$reserved   = IC_EPC_Full_Layout::BLOCK === ( $child['blockName'] ?? '' ) ? 'epc/description' : ( 'ic-epc/attributes' === ( $child['blockName'] ?? '' ) ? 'epc/attributes' : '' );
					$children[] = array(
						'origin'   => $origin,
						'tabId'    => $reserved ? $reserved : self::legacy_id( $origin ),
						'reserved' => $reserved,
					);
				}
				$donors[] = array(
					'unit'     => $unit,
					'children' => $children,
				);
			}
		);
		return $donors;
	}
	/** Compare a candidate with fresh trusted storage before any save callback.
	 *
	 * @param array|string $candidate Candidate.
	 * @param array|string $baseline Baseline.
	 * @param string       $scope Scope.
	 * @return true|WP_Error Result.
	 */
	public static function validate_save( $candidate, $baseline, $scope ) {
		$blocks = is_string( $candidate ) ? parse_blocks( $candidate ) : $candidate;
		$valid  = self::validate( $blocks );
		if ( is_wp_error( $valid ) ) {
			return $valid; }
		$old_blocks = is_string( $baseline ) ? parse_blocks( $baseline ) : $baseline;
		$old_native = self::native_memberships( $old_blocks );
		$registered = IC_EPC_Full_Layout_Registry::native_tabs();
		$old        = array();
		self::walk(
			$old_blocks,
			static function ( $block ) use ( &$old ) {
				if ( 'ic-epc/tab' === ( $block['blockName'] ?? '' ) ) {
					$old[ $block['attrs']['tabId'] ] = $block['attrs'];
				} }
		);
		$donors    = self::donors( $baseline, $scope );
		$admitted  = array();
		$remaining = array();
		$units     = array();
		self::walk(
			$blocks,
			static function ( $block ) use ( &$remaining, &$units ) {
				if ( self::legacy_group( $block ) ) {
					$remaining[] = hash( 'sha256', IC_EPC_Layout_Canonicalizer::canonicalize( array( $block ) )['canonical'] ); }
				if ( 'ic-epc/tabs' === ( $block['blockName'] ?? '' ) && isset( $block['attrs']['legacyConversion'] ) ) {
					$units[] = $block; }
			}
		);
		foreach ( $donors as $donor ) {
			if ( $remaining ) {
				continue; }
			$matches = array_filter(
				$units,
				static function ( $unit ) use ( $donor ) {
						// phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison -- Legacy provenance arrays intentionally use loose comparison for mixed decoded scalar types.
					return $unit['attrs']['legacyConversion'] == $donor['unit'];
				}
			);
			if ( count( $matches ) !== 1 ) {
				continue; }
			$unit  = reset( $matches );
			$slots = array_column(
				array_filter(
					$donor['children'],
					static function ( $child ) {
						return empty( $child['reserved'] );
					}
				),
				'origin',
				'tabId'
			);
			foreach ( $unit['innerBlocks'] as $tab ) {
				$id = $tab['attrs']['tabId'] ?? '';
				// phpcs:ignore WordPress.PHP.YodaConditions, WordPress.PHP.StrictComparisons.LooseComparison -- Legacy provenance arrays intentionally use loose comparison for mixed decoded scalar types.
				if ( isset( $slots[ $id ] ) && $slots[ $id ] == ( $tab['attrs']['legacyOrigin'] ?? null ) ) {
					$admitted[ $id ] = $slots[ $id ]; }
			}
		}
		$part_counts = static function ( $tree ) {
			$counts   = array();
			$registry = IC_EPC_Full_Layout_Registry::get();
			self::walk(
				$tree,
				static function ( $node ) use ( &$counts, $registry ) {
					$a       = $node['attrs'] ?? array();
					$part    = 'ic-epc/part' === ( $node['blockName'] ?? '' ) ? ( $registry[ $a['partId'] ?? '' ] ?? null ) : null;
					$feature = $part['required_feature'] ?? $a['requiredFeature'] ?? '';
					foreach ( $registry as $descriptor ) {
						if ( ( $node['blockName'] ?? '' ) === $descriptor['block_name'] && ! empty( $descriptor['required_feature'] ) ) {
										$feature = $descriptor['required_feature']; }
					}
					if ( self::FEATURE === $feature ) {
						$key            = 'ic-epc/part' === $node['blockName'] ? ( $a['partId'] ?? '' ) : $node['blockName'];
						$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1; }
				}
			);
			return $counts;
		};
		$error       = false;
		if ( ! self::unlocked() ) {
			$previous = $part_counts( $old_blocks );
			foreach ( $part_counts( $blocks ) as $key => $count ) {
				if ( $count > ( $previous[ $key ] ?? 0 ) ) {
					$error = true; }
			}
		}
		self::walk(
			$blocks,
			static function ( $block ) use ( $old, $old_native, $registered, $admitted, &$error ) {
				if ( 'ic-epc/tab' !== ( $block['blockName'] ?? '' ) ) {
					return; }
				$a      = $block['attrs'];
				$id     = $a['tabId'];
				$native = self::native_tab( $block );
				if ( $native ) {
					if ( ! isset( $registered[ $id ] ) && ( ! isset( $old_native[ $id ] ) || ( $native['filled'] && ! $old_native[ $id ]['filled'] ) ) ) {
						$error = true;
					}
					return;
				}
				if ( isset( $old[ $id ] ) ) {
					// phpcs:ignore WordPress.PHP.YodaConditions, WordPress.PHP.StrictComparisons.LooseComparison -- Legacy provenance arrays intentionally use loose comparison for mixed decoded scalar types.
					if ( ( $old[ $id ]['legacyOrigin'] ?? null ) != ( $a['legacyOrigin'] ?? null ) ) {
						$error = true; }
					return;
				}
				if ( self::builtin( $block ) ) {
					return; }
				if ( isset( $a['legacyOrigin'] ) ) {
					if ( ! isset( $admitted[ $id ] ) ) {
								$error = true;
					} return; }
				if ( ! self::unlocked() ) {
					$error = true; }
			}
		);
		return $error ? new WP_Error( 'ic_epc_custom_product_tabs_locked', __( 'The layout was not saved. Adding a tab requires a premium extension.', 'ecommerce-product-catalog' ), array( 'status' => 403 ) ) : true;
	}
	/** Resolve the baseline using server storage, never request bodies.
	 *
	 * @param int $product_id Product ID.
	 * @return array Baseline.
	 */
	public static function baseline( $product_id ) {
		$pair     = IC_EPC_Full_Layout_Save::instance()->stored_pair( $product_id );
		$override = ! is_wp_error( $pair ) ? ( $pair[ IC_EPC_Full_Layout::OVERRIDE ][0] ?? '' ) : '';
		if ( $override ) {
			return array(
				'layout' => $override,
				'scope'  => 'product:' . $product_id,
			); }
		$selected = apply_filters( 'ic_epc_product_default_layout_id', get_option( IC_EPC_Product_Layouts::OPTION, 0 ), get_post_type( $product_id ), $product_id );
		$assigned = IC_EPC_Full_Layout::assigned_layout_id( $product_id );
		if ( $assigned > 0 && $assigned !== (int) $selected ) {
			$source = IC_EPC_Product_Layouts::read_source( $assigned );
			if ( 'available' === $source['status'] ) {
				return array(
					'layout' => $source['validated']['layout'],
					'scope'  => 'layout:' . $source['id'],
				); }
		}
		$source = IC_EPC_Product_Layouts::read_source( $selected );
		return array(
			'layout' => $source['validated']['layout'] ?? '',
			'scope'  => 'layout:' . ( $source['id'] ?? 0 ),
		);
	}
	/** Editor-only proof descriptors and standard locked-setting markup.
	 *
	 * @param array|string $layout Layout.
	 * @param string       $scope Scope.
	 * @return array Configuration.
	 */
	public static function config( $layout, $scope ) {
		$blocks = is_string( $layout ) ? parse_blocks( $layout ) : $layout;
		$native = IC_EPC_Full_Layout_Registry::native_tabs() + self::native_memberships( $blocks );
		return array(
			'pageTemplate'      => self::page_template(),
			'formattedSections' => self::formatted_sections(),
			'unlocked'          => self::unlocked(),
			'note'              => IC_Settings_Lock::note( self::FEATURE, 'ic-epc-tabs-lock-note' ),
			'url'               => IC_Settings_Lock::extensions_url( self::FEATURE ),
			'donors'            => self::donors( $layout, $scope ),
			'nativeTabs'        => array_map(
				static function ( $tab ) {
					return $tab['part_id'];
				},
				$native
			),
		);
	}
	/** Enter/leave a validated layout render.
	 *
	 * @param array $blocks Blocks.
	 * @return void
	 */
	public static function begin( $blocks ) {
		$free = array(); self::walk(
			$blocks,
			static function ( $block ) use ( &$free ) {
				if ( 'ic-epc/tab' === ( $block['blockName'] ?? '' ) && ( self::builtin( $block ) || ( isset( $block['attrs']['legacyOrigin'] ) && self::valid_origin( $block['attrs']['legacyOrigin'] ) && self::legacy_id( $block['attrs']['legacyOrigin'] ) === $block['attrs']['tabId'] ) ) ) {
					$free[ $block['attrs']['tabId'] ] = $block['attrs']; }
			}
		);
		$native     = array();
		$registered = IC_EPC_Full_Layout_Registry::native_tabs();
		foreach ( self::native_memberships( $blocks ) as $id => $saved ) {
			if ( isset( $registered[ $id ] ) ) {
				$native[ $id ] = $registered[ $id ] + $saved;
			}
		}
		self::$scopes[] = array(
			'free'   => $free,
			'native' => $native,
		);
	}
	/** Leave the current layout. */
	public static function end() {
		array_pop( self::$scopes ); }
	/** Scope canonical product data separately from its trusted layout.
	 *
	 * @param bool $enter Whether entering.
	 * @return void
	 */
	public static function description_scope( $enter ) {
		self::$description_depth += $enter ? 1 : -1; }
	/** Part-owned headings only; authored Heading blocks remain intact.
	 *
	 * @param array $names Names.
	 * @return array Names.
	 */
	public static function headings( $names ) {
		if ( self::$depth ) {
			foreach ( array( 'product_description', 'product_features', 'other_categories' ) as $key ) {
				$names[ $key ] = ''; }
		}
		return $names;
	}
	/** Whether rendered output has product-visible content.
	 *
	 * @param string $html HTML.
	 * @return bool Whether meaningful.
	 */
	public static function meaningful( $html ) {
		$html = preg_replace( '/<!--[\s\S]*?-->/', '', $html );
		return '' !== preg_replace( '/[\s\p{Z}\x{200B}\x{FEFF}]+/u', '', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) || (bool) preg_match( '/<(?:img|svg|video|audio|iframe|table|input|button|select|textarea|canvas|hr)\b/i', $html );
	}
	/** Whether an extension supplies the classic formatted section presentation.
	 *
	 * @return bool Whether section links and panels are styled.
	 */
	public static function formatted_sections() {
		return (bool) apply_filters( 'ic_epc_product_tabs_formatted_sections', false );
	}
	/** Read the saved style without the legacy Full-layout compatibility mapping.
	 *
	 * @return string Product page template.
	 */
	public static function page_template() {
		$renderer = IC_EPC_Full_Layout_Renderer::instance();
		$priority = has_filter( 'ic_product_page_settings', array( $renderer, 'page_settings' ) );
		if ( false !== $priority ) {
			remove_filter( 'ic_product_page_settings', array( $renderer, 'page_settings' ), $priority ); }
		try {
			$page = get_product_page_settings();
		} finally {
			if ( false !== $priority ) {
				add_filter( 'ic_product_page_settings', array( $renderer, 'page_settings' ), $priority ); }
		}
		return $page['template'];
	}
	/** Find real layout tabs, excluding canonical Description descendants.
	 *
	 * @param array $blocks Layout blocks.
	 * @return bool Whether tabs exist.
	 */
	public static function contains_tabs( $blocks ) {
		$found = false;
		self::walk(
			$blocks,
			static function ( $block ) use ( &$found ) {
				if ( 'ic-epc/tabs' === ( $block['blockName'] ?? '' ) ) {
					$found = true;
				}
			}
		);
		return $found;
	}
	/** Render exactly once, skipping locked/empty bodies before publishing headers.
	 *
	 * @param array $block Block.
	 * @return string HTML.
	 */
	public static function render( $block ) {
		if ( empty( self::$scopes ) || self::$description_depth ) {
			return ''; }
		$mode = $block['attrs']['showAs'] ?? 'follow';
		$page = array( 'template' => self::page_template() );
		$clean_follow = 'follow' === $mode && 'clean-formatted' === $page['template'];
		if ( 'follow' === $mode ) {
			$mode = in_array( $page['template'], array( 'boxed', 'tabs', 'clean-formatted' ), true ) ? 'tabs' : 'sections';
		}

		// Preserve classic's setting-derived attributes ID before heading suppression
		// and the stable semantic tab ID replace its presentation provenance.
		$names         = get_single_names();
		$attributes_id = ! empty( $names['product_features'] ) ? sanitize_title( $names['product_features'] ) : 'product_features';
		if ( ic_string_contains( $attributes_id, '%' ) ) {
			$attributes_id = 'product_features';
		}
		$items = array();
		$scope = end( self::$scopes );
		foreach ( $block['innerBlocks'] as $tab ) {
			if ( 'ic-epc/tab' !== $tab['blockName'] ) {
				continue;
			}
			$a      = $tab['attrs'];
			$tab_id = $a['tabId'] ?? '';
			if ( ! is_string( $tab_id ) || '' === $tab_id ) {
				continue;
			}
			$native = $scope['native'][ $tab_id ] ?? null;
			if ( 0 === strpos( $tab_id, 'native-' ) ) {
				$shape = self::native_tab( $tab );
				if ( ! $native || ! $shape || $native['attrs'] !== $a || $native['filled'] !== $shape['filled'] ) {
					continue;
				}
			} elseif ( ! self::unlocked() && ( ! isset( $scope['free'][ $tab_id ] ) || $scope['free'][ $tab_id ] !== $a ) ) {
				continue;
			}
			$previous_native   = self::$native_part;
			self::$native_part = $native['part_id'] ?? '';
			++self::$depth;
			add_filter( 'ic_get_single_names', array( __CLASS__, 'headings' ), PHP_INT_MAX );
			try {
				$body = implode( '', array_map( 'render_block', $tab['innerBlocks'] ) );
			} finally {
				self::$native_part = $previous_native;
				--self::$depth;
				if ( ! self::$depth ) {
					remove_filter( 'ic_get_single_names', array( __CLASS__, 'headings' ), PHP_INT_MAX );
				}
			}
			if ( ! self::meaningful( $body ) ) {
				continue;
			}
			$id      = 'epc-tab-' . substr( hash( 'sha256', $tab_id ), 0, 16 );
			$aliases = 'epc/description' === $tab_id ? 'product_description_tab' : ( 'epc/attributes' === $tab_id ? 'product_features_tab' : '' );
			$items[] = array(
				'id'           => $id,
				'alias'        => $native['alias'] ?? $aliases,
				'section_link' => ! empty( $native['alias'] ) ? $native['alias'] : $id . '_tab',
				'title'        => $a['title'] ?? '',
				'body'         => $body,
				'native'       => 1 === count( $tab['innerBlocks'] ) && in_array( $tab['innerBlocks'][0]['blockName'], array( 'ic-epc/description', 'ic-epc/attributes' ), true ),
			);
		}
		if ( ! $items ) {
			return ''; }
		$classes = 'after-product-details ic-epc-product-tabs ic-epc-tabs-' . $mode . ' ' . ( is_string( $block['attrs']['className'] ?? null ) ? $block['attrs']['className'] : '' );
		$anchor  = is_string( $block['attrs']['anchor'] ?? null ) ? $block['attrs']['anchor'] : '';
		$out     = '<div class="' . esc_attr( trim( $classes ) ) . '"' . ( $anchor ? ' id="' . esc_attr( $anchor ) . '"' : '' ) . ' data-show-as="' . esc_attr( $mode ) . '"' . ( $clean_follow ? ' data-ic-clean-follow="1"' : '' ) . '>';
		if ( 'sections' === $mode && 'sections' === $page['template'] && self::formatted_sections() ) {
			$out .= '<div class="ic-sections-headers ic-epc-section-links">';
			foreach ( $items as $item ) {
					// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep the separately assembled anchor and heading fragments to preserve legacy markup generation.
					$out .= '<a href="#' . esc_attr( $item['section_link'] ) . '">' . '<h3 class="catalog-header">' . esc_html( $item['title'] ) . '</h3></a>';
			} $out .= '</div>'; }
		foreach ( $items as $item ) {
			$header  = '<h3 class="catalog-header ic-epc-tab-header">' . esc_html( $item['title'] ) . '</h3>';
			$classes = 'ic-epc-tab-panel' . ( 'sections' === $page['template'] && 'sections' === $mode && self::formatted_sections() ? ' ic-section' : '' );
			// These two EPC renderers own a single native div. Reuse its semantic
			// classes without parsing or stripping any authored body markup.
			$panel = $item['native'] ? new WP_HTML_Tag_Processor( $item['body'] ) : null;
			if ( $panel && $panel->next_tag( 'DIV' ) && ( $panel->has_class( 'product-description' ) || $panel->has_class( 'product-features' ) ) ) {
				if ( $panel->has_class( 'product-features' ) ) {
					$panel->set_attribute( 'data-ic-classic-id', $attributes_id );
				}
				$panel->set_attribute( 'id', $item['id'] );
				$panel->set_attribute( 'data-tab-alias', $item['alias'] );
				foreach ( explode( ' ', $classes ) as $class ) {
					$panel->add_class( $class );
				}
				$html   = $panel->get_updated_html();
				$offset = strpos( $html, '>' ) + 1;
				$out   .= substr( $html, 0, $offset ) . $header . substr( $html, $offset );
			} else {
				$out .= '<div id="' . esc_attr( $item['id'] ) . '" class="' . esc_attr( $classes ) . '" data-tab-alias="' . esc_attr( $item['alias'] ) . '">' . $header . $item['body'] . '</div>';
			}
		}
		return $out . '</div>';
	}
}
