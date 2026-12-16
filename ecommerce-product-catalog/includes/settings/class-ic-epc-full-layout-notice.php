<?php
/**
 * Full block edit announcement.
 *
 * @package ecommerce-product-catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Show and dismiss the Full editor announcement for catalog managers. */
final class IC_EPC_Full_Layout_Notice {
	const ACTION           = 'ic_epc_full_layout_notice_dismiss';
	const META             = 'ic_epc_full_layout_notice_dismissed';
	const SCRIPT           = 'ic-epc-full-layout-notice';
	const EDIT_MODE_TARGET = 'archive_multiple_settings[edit_mode]_full';

	const SETTINGS_QUERY = array(
		'post_type' => 'al_product',
		'page'      => 'product-settings.php',
		'tab'       => 'product-settings',
		'submenu'   => 'general-settings',
	);

	/** Register admin callbacks. */
	public static function boot() {
		add_action( 'ic_catalog_admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_ic_epc_full_layout_notice_dismiss', array( __CLASS__, 'dismiss' ) );
	}

	/** Whether the notice is relevant on the current catalog screen. */
	private static function is_visible() {
		if ( ! current_user_can( 'manage_product_settings' ) || ! IC_Email_Design_Settings::catalog_screen() || get_user_meta( get_current_user_id(), self::META, true ) ) {
			return false;
		}
		if ( ! function_exists( 'ic_epc_full_layout_editor_available' ) || ! IC_EPC_Block_Edit::instance()->enable_switcher() || ! ic_epc_full_layout_editor_available() ) {
			return false;
		}
		$settings = get_multiple_settings();
		return in_array( $settings['edit_mode'] ?? '', array( 'classic', 'blocks' ), true );
	}

	/** Render the announcement with native dismissal and settings links. */
	public static function notice() {
		if ( ! self::is_visible() ) {
			return;
		}
		$settings_url = add_query_arg( self::SETTINGS_QUERY, admin_url( 'edit.php' ) ) . '#' . rawurlencode( self::EDIT_MODE_TARGET );
		$docs_url     = apply_filters( 'ic_epc_full_layout_docs_url', 'https://implecode.com/docs/ecommerce-product-catalog/full-block-edit/' );
		?>
		<div class="notice notice-info is-dismissible ic-epc-full-layout-notice">
			<p>
				<strong><?php esc_html_e( 'New: design the product page with blocks.', 'ecommerce-product-catalog' ); ?></strong>
				<?php esc_html_e( "Full block edit lets you arrange the whole product page in the block editor, with one shared layout for all products and your own layout for any single product. Your current product pages don't change until you switch a product to it.", 'ecommerce-product-catalog' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Turn on Full block edit', 'ecommerce-product-catalog' ); ?></a>
				<a href="<?php echo esc_url( $docs_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How it works', 'ecommerce-product-catalog' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Load dismissal and settings-link handling on eligible screens. */
	public static function assets() {
		if ( ! self::is_visible() ) {
			return;
		}
		$script_url = plugins_url( 'js/full-layout-notice.js', AL_BASE_PATH . '/ecommerce-product-catalog.php' );
		wp_enqueue_script( self::SCRIPT, $script_url . ic_filemtime( AL_BASE_PATH . '/js/full-layout-notice.js' ), array(), IC_EPC_VERSION, true );
		wp_localize_script(
			self::SCRIPT,
			'icEpcFullLayoutNotice',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'action'         => self::ACTION,
				'nonce'          => wp_create_nonce( self::ACTION ),
				'editModeTarget' => self::EDIT_MODE_TARGET,
			)
		);
	}

	/** Persist an authenticated dismissal only for the current user. */
	public static function dismiss() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$nonce          = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( 'POST' !== $request_method || ! wp_verify_nonce( $nonce, self::ACTION ) || ! current_user_can( 'manage_product_settings' ) ) {
			wp_send_json_error( null, 403 );
		}
		$user = get_current_user_id();
		if ( ! get_user_meta( $user, self::META, true ) && ! update_user_meta( $user, self::META, 1 ) && ! get_user_meta( $user, self::META, true ) ) {
			wp_send_json_error( null, 500 );
		}
		wp_send_json_success();
	}
}

IC_EPC_Full_Layout_Notice::boot();
