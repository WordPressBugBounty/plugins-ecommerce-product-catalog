<?php
/**
 * Default product layout administration.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Owns the explicit management destination and read-only source preview. */
class IC_EPC_Product_Layout_Admin {
	const PAGE = 'ic-epc-product-layout';
	/**
	 * Authorized product for the current render request only.
	 *
	 * @var int
	 */
	private static $preview_product = 0;
	/** Register administration hooks. */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 99 );
		add_action( 'admin_post_ic_epc_create_default_layout', array( $this, 'create' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ), 25 );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_canvas' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'preview_request' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'clear_preview' ) );
	}
	/** Stable management destination, including when a source is missing. */
	public static function management_url() {
		return admin_url( 'edit.php?post_type=al_product&page=' . self::PAGE );
	}
	/**
	 * Products menu row for product layouts, filterable by extensions.
	 *
	 * @return array{title:string,url:string} Visible title and optional replacement URL.
	 */
	public static function menu_row() {
		$default = array(
			'title' => __( 'Product Layout', 'ecommerce-product-catalog' ),
			'url'   => '',
		);
		/**
		 * Filters the Products submenu row for product layouts.
		 *
		 * A non-empty url replaces the visible row; the default layout page stays registered.
		 *
		 * @param array $row Title and url.
		 */
		$row = apply_filters( 'ic_epc_product_layout_menu', $default );
		if ( ! is_array( $row ) ) {
			return $default; }
		return array(
			'title' => isset( $row['title'] ) && is_string( $row['title'] ) && '' !== $row['title'] ? $row['title'] : $default['title'],
			'url'   => isset( $row['url'] ) && is_string( $row['url'] ) ? $row['url'] : '',
		);
	}
	/**
	 * Whether the named layouts promo shows in a context.
	 *
	 * @param string $context 'layout-editor' or 'product-panel'.
	 * @return bool
	 */
	public static function promo_visible( $context ) {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Custom capability is registered by the plugin.
		if ( ! current_user_can( 'manage_product_settings' ) ) {
			return false; }
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
		$plugin = 'product-page-customizer/product-page-customizer.php';
		$show   = ! is_plugin_active( $plugin ) && ! ( is_multisite() && is_plugin_active_for_network( $plugin ) );
		/**
		 * Filters whether the named product layouts promo shows.
		 *
		 * @param bool   $show    Whether to show it.
		 * @param string $context 'layout-editor' or 'product-panel'.
		 */
		return (bool) apply_filters( 'ic_epc_show_named_layouts_promo', $show, $context );
	}
	/**
	 * Promo link for a context.
	 *
	 * @param string $context 'layout-editor' or 'product-panel'.
	 * @return string URL.
	 */
	public static function promo_url( $context ) {
		return 'https://implecode.com/wordpress/plugins/product-page-customizer/#cam=named-layouts&key=' . rawurlencode( $context );
	}
	/** Destination for the source editor's fullscreen back button. */
	public static function source_back_url() {
		$row = self::menu_row();
		if ( '' !== $row['url'] ) {
			return admin_url( $row['url'] ); }
		$counts = (array) wp_count_posts( IC_EPC_Product_Layouts::POST_TYPE, 'readable' );
		unset( $counts['trash'], $counts['auto-draft'], $counts['inherit'] );
		$type = array_sum( $counts ) > 1 ? IC_EPC_Product_Layouts::POST_TYPE : 'al_product';
		return admin_url( 'edit.php?post_type=' . $type );
	}
	/** Register before Settings without a layout listing or Add New action. */
	public function menu() {
		if ( ! ic_epc_full_layout_product_editor_available() || ! current_user_can( 'manage_product_settings' ) ) {
			return; }
		$parent = 'edit.php?post_type=al_product';
		$row    = self::menu_row();
		$hook   = add_submenu_page( $parent, $row['title'], $row['title'], 'manage_product_settings', self::PAGE, array( $this, 'screen' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Custom capability is registered by the plugin.
		add_action( 'load-' . $hook, array( $this, 'open_source' ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reordering this plugin's own submenu entry.
		global $submenu;
		$rows  = $submenu[ $parent ] ?? array();
		$entry = null;
		foreach ( $rows as $index => $row ) {
			if ( self::PAGE === $row[2] ) {
				$entry = $row;
				unset( $rows[ $index ] ); }
		}
		if ( $entry && '' !== self::menu_row()['url'] ) {
			// The page stays registered for management_url(); only the visible row changes.
			$entry[2] = self::menu_row()['url']; }
		if ( $entry ) {
			$ordered  = array();
			$inserted = false;
			foreach ( $rows as $row ) {
				if ( ! $inserted && 'product-settings.php' === $row[2] ) {
					$ordered[] = $entry;
					$inserted  = true; }
				$ordered[] = $row;
			}
			if ( ! $inserted ) {
				$ordered[] = $entry; }
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reordering this plugin's own submenu entry.
			$submenu[ $parent ] = $ordered;
		}
	}
	/** Open the selected source without creating or repairing it. */
	public function open_source() {
		$source = IC_EPC_Product_Layouts::read_source( get_option( IC_EPC_Product_Layouts::OPTION, 0 ) );
		if ( 'available' === $source['status'] ) {
			wp_safe_redirect( get_edit_post_link( $source['id'], 'raw' ) );
			exit;
		}
	}
	/** Missing/default-deleted screen. */
	public function screen() {
		if ( ! ic_epc_full_layout_editor_available() || ! current_user_can( 'manage_product_settings' ) ) {
			wp_die( esc_html__( 'You cannot access product layouts.', 'ecommerce-product-catalog' ) ); }
		if ( 'ecommerce-product-catalog' === IC_CATALOG_PLUGIN_SLUG ) {
			$description = __( "There's no default product layout yet, so products use EPC's built-in layout, which looks like the standard product page.", 'ecommerce-product-catalog' );
		} else {
			$description = sprintf(
				/* translators: %s: catalog plugin name. */
				__( "There's no default product layout yet, so products use %s's built-in layout, which looks like the standard product page.", 'ecommerce-product-catalog' ),
				IC_CATALOG_PLUGIN_NAME
			);
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Product Layout', 'ecommerce-product-catalog' ) . '</h1><p>' . esc_html( $description ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ic_epc_create_default_layout">';
		wp_nonce_field( IC_EPC_Product_Layouts::NONCE_ACTION );
		submit_button( __( 'Create default layout', 'ecommerce-product-catalog' ), 'primary', 'submit', false );
		echo '</form></div>';
	}
	/** Explicit nonce-protected creation/recreation. */
	public function create() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $request_method ) {
			wp_die( esc_html__( 'Use the Create default layout button.', 'ecommerce-product-catalog' ), '', array( 'response' => 405 ) ); }
		if ( ! ic_epc_full_layout_editor_available() || ! current_user_can( 'manage_product_settings' ) ) {
			wp_die( esc_html__( 'You cannot access product layouts.', 'ecommerce-product-catalog' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( IC_EPC_Product_Layouts::NONCE_ACTION );
		$service = new IC_EPC_Product_Layouts();
		$result  = $service->create_default(
			array(
				'nonce'    => wp_create_nonce( IC_EPC_Product_Layouts::NONCE_ACTION ),
				'recreate' => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409 ) ); }
		wp_safe_redirect( get_edit_post_link( $result['id'], 'raw' ) );
		exit;
	}
	/**
	 * Read-only counts across every registered catalog.
	 *
	 * @param int $source_id Source layout ID.
	 * @return array Usage counts.
	 */
	public static function used_by( $source_id ) {
		$counts = array(
			'inherited' => 0,
			'own'       => 0,
		);
		$types  = array_filter(
			get_post_types(),
			static function ( $type ) {
				return 'al_product' === get_quasi_post_type( $type );
			}
		);
		$ids    = get_posts(
			array(
				'post_type'        => array_values( $types ),
				'post_status'      => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		foreach ( array_unique( $ids ) as $id ) {
			$layout = ic_epc_get_product_layout( $id );
			if ( is_wp_error( $layout ) || empty( $layout['enabled'] ) ) {
				continue; }
			if ( 'override' === $layout['source'] ) {
				++$counts['own']; } elseif ( 'default' === $layout['source'] && (int) $source_id === (int) $layout['source_id'] ) {
				++$counts['inherited']; }
		}
		return $counts;
	}
	/**
	 * Authorize sample context for one native block-renderer GET only.
	 *
	 * @param mixed           $result Dispatch result.
	 * @param WP_REST_Server  $server REST server.
	 * @param WP_REST_Request $request REST request.
	 * @return mixed Dispatch result.
	 */
	public function preview_request( $result, $server, $request ) {
		self::$preview_product = 0;
		if ( $request->get_header( 'X-IC-EPC-Layout-Source' ) && ! in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
				if ( 'al_product' !== get_quasi_post_type( $type->name ) ) {
					continue; }
				$route = '/' . ( ! empty( $type->rest_namespace ) ? $type->rest_namespace : 'wp/v2' ) . '/' . ( ! empty( $type->rest_base ) ? $type->rest_base : $type->name );
				if ( $route === $request->get_route() || 0 === strpos( $request->get_route(), $route . '/' ) ) {
					return new WP_Error( 'ic_epc_layout_read_only', __( 'Product data cannot be edited in the default layout.', 'ecommerce-product-catalog' ), array( 'status' => 403 ) );
				}
			}
		}
		if ( 'GET' !== $request->get_method() || 0 !== strpos( $request->get_route(), '/wp/v2/block-renderer/' ) || ! ic_epc_full_layout_editor_available() || ! current_user_can( 'manage_product_settings' ) ) {
			return $result; }
		$source  = absint( $request->get_header( 'X-IC-EPC-Layout-Source' ) );
		$product = absint( $request['post_id'] );
		if ( IC_EPC_Product_Layouts::POST_TYPE === get_post_type( $source ) && current_user_can( 'edit_post', $source ) && is_ic_product( $product ) && current_user_can( 'edit_post', $product ) ) {
			self::$preview_product = $product; }
		return $result;
	}
	/**
	 * Clear ephemeral context after the response.
	 *
	 * @param mixed $result Dispatch result.
	 * @return mixed Dispatch result.
	 */
	public function clear_preview( $result ) {
		self::$preview_product = 0;
		return $result; }
	/** Current authorized sample ID, never persisted. */
	public static function preview_product() {
		return self::$preview_product; }
	/** Load source preview geometry inside the native editor iframe. */
	public function enqueue_canvas() {
		global $post;
		if ( ! is_admin() || ! $post instanceof WP_Post || IC_EPC_Product_Layouts::POST_TYPE !== $post->post_type || ! ic_epc_full_layout_editor_available() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return; }
		IC_EPC_Full_Layout_Editor::enqueue_canvas_styles();
	}
	/** Enqueue only native source editor assets and the Site Editor link. */
	public function enqueue() {
		if ( ! ic_epc_full_layout_editor_available() || ! current_user_can( 'manage_product_settings' ) ) {
			return; }
		wp_add_inline_script( 'ic_blocks_framework', 'window.icEpcProductLayoutUrl=' . wp_json_encode( self::management_url() ) . ';', 'before' );
		global $post;
		$screen = get_current_screen();
		if ( ! $post instanceof WP_Post || IC_EPC_Product_Layouts::POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) || ! $screen || ! $screen->is_block_editor() ) {
			return; }
		wp_enqueue_script( 'ic-epc-product-tabs' );
		wp_enqueue_script( 'ic-epc-layout' );
		wp_enqueue_script( 'ic-epc-layout-canonicalizer' );
		wp_enqueue_script( 'ic-epc-description' );
		// Native serialization must retain the required schema marker, even at version one.
		wp_add_inline_script( 'ic-epc-layout', "wp.hooks.addFilter('blocks.registerBlockType','ic-epc/source-schema',function(settings,name){if(name==='ic-epc/layout'){settings=Object.assign({},settings,{attributes:Object.assign({},settings.attributes,{schemaVersion:{type:'number'}})});}return settings;});", 'before' );
		$source     = IC_EPC_Product_Layouts::read_source( $post->ID );
		$available  = 'available' === $source['status'] && isset( $source['validated']['layout'] );
		$effective  = $available ? IC_EPC_Product_Layouts::effective_layout( $source['validated']['layout'] ) : $post->post_content;
		$factory    = $available ? $source : IC_EPC_Product_Layouts::source_factory();
		$is_default = (int) get_option( IC_EPC_Product_Layouts::OPTION, 0 ) === (int) $post->ID;
		$config     = array(
			'tabs'            => IC_EPC_Product_Tabs::config( $effective, 'layout:' . $post->ID ),
			'isDefault'       => $is_default,
			'promo'           => array(
				'visible' => $is_default && self::promo_visible( 'layout-editor' ),
				'url'     => self::promo_url( 'layout-editor' ),
			),
			'id'              => (int) $post->ID,
			'backUrl'         => self::source_back_url(),
			'storedLayout'    => $effective,
			'settingsChanged' => $available && $source['settings_changed'],
			'factoryHash'     => $factory['factory_hash'],
			'rawStoredLayout' => $post->post_content,
			'factory'         => $factory['factory'],
			'counts'          => $is_default ? self::used_by( $post->ID ) : array(
				'inherited' => 0,
				'own'       => 0,
			),
			'partRegistry'    => array_values( IC_EPC_Full_Layout_Registry::client( 0 ) ),
			'productTypes'    => array(),
		);
		$config     = array_merge( $config, IC_EPC_Full_Layout_Editor::canvas_config( 0 ) );
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( 'al_product' === get_quasi_post_type( $type->name ) ) {
				$config['productTypes'][] = array(
					'name'  => $type->name,
					'route' => '/wp/v2/' . ( ! empty( $type->rest_base ) ? $type->rest_base : $type->name ),
				); }
		}
		if ( 'ecommerce-product-catalog' !== IC_CATALOG_PLUGIN_SLUG ) {
			$config['catalogName'] = IC_CATALOG_PLUGIN_NAME;
		}
		wp_add_inline_script( 'ic-epc-product-tabs', 'window.icEpcTabsConfig=' . wp_json_encode( $config['tabs'] ) . ';', 'before' );
		wp_add_inline_script( 'ic-epc-description', 'window.icEpcProductLayoutConfig=' . wp_json_encode( $config ) . ';window.icEpcFullDescription=true;', 'before' );
		$deps = array( 'ic-epc-product-tabs', 'wp-api-fetch', 'wp-blocks', 'wp-data', 'wp-block-editor', 'wp-editor', 'wp-i18n', 'ic-epc-layout-canonicalizer', 'wp-plugins', 'wp-edit-post', 'wp-components', 'wp-element', 'wp-hooks', 'wp-server-side-render', 'wp-html-entities' );
		wp_enqueue_script( 'ic-epc-full-layout-toolkit', AL_PLUGIN_BASE_PATH . 'includes/blocks/js/full-layout-editor.min.js' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/js/full-layout-editor.min.js' ), $deps, IC_EPC_VERSION, true );
		wp_enqueue_script( 'ic-epc-product-layout-editor', AL_PLUGIN_BASE_PATH . 'includes/blocks/js/product-layout-editor.min.js' . ic_filemtime( AL_BASE_PATH . '/includes/blocks/js/product-layout-editor.min.js' ), array( 'ic-epc-full-layout-toolkit', 'ic-epc-description' ), IC_EPC_VERSION, true );
	}
}
