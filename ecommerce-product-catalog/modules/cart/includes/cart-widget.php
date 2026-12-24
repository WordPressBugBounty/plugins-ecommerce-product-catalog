<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Public widget class name is persisted in widget options and cannot change.
/**
 * Registers the built-in shopping cart widget.
 *
 * @package implecode-shopping-cart/includes
 * @phpcsSuppress WordPress.Files.FileName.InvalidClassFileName
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Manages shopping cart widget
 *
 * Here shopping cart widget is defined and managed.
 *
 * @version     1.0.0
 * @package     implecode-shopping-cart/includes
 * @author      Norbert Dreszer
 */
add_action( 'implecode_register_widgets', 'ic_cart_register_cart_widget' );

/**
 * Registers the built-in shopping cart widget.
 *
 * @return void
 */
function ic_cart_register_cart_widget() {
	register_widget( 'product_shopping_cart' );
	add_filter( 'rest_request_after_callbacks', array( 'product_shopping_cart', 'add_encode_preview' ), 10, 3 );
}

/**
 * Built-in cart widget.
 *
 * The class name is persisted in widget options and must remain compatible.
 */
class product_shopping_cart extends WP_Widget { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed,PEAR.NamingConventions.ValidClassName.StartWithCapital,PEAR.NamingConventions.ValidClassName.Invalid,Generic.Classes.OpeningBraceSameLine.ContentAfterBrace -- Persisted public widget class and established file structure are compatibility contracts.

	/**
	 * Sets up the cart widget.
	 */
	public function __construct() {
		$labels     = ic_epc_cart_widget_labels();
		$widget_ops = array(
			'classname'   => 'product_shopping_cart',
			'description' => $labels['description'],
		);
		parent::__construct( 'product_shopping_cart', $labels['name'], $widget_ops );
	}

	/**
	 * Supplies the Simple mode message for core's non-iframe widget preview.
	 *
	 * @param WP_REST_Response|WP_Error $response REST callback result.
	 * @param array                     $handler  Matched route handler.
	 * @param WP_REST_Request           $request  REST request.
	 * @return WP_REST_Response|WP_Error REST callback result.
	 */
	public static function add_encode_preview( $response, $handler, $request ) {
		if ( '/wp/v2/widget-types/product_shopping_cart/encode' !== $request->get_route() || 'POST' !== $request->get_method()
			|| ! $response instanceof WP_REST_Response || 200 !== $response->get_status()
			|| ! current_user_can( 'edit_theme_options' ) || 'simple' !== ic_get_catalog_mode() ) {
			return $response;
		}

		$data = $response->get_data();
		if ( '' === ( $data['preview'] ?? null ) ) {
			$data['preview'] = '<p>' . esc_html__( 'Not shown in Simple mode.', 'ecommerce-product-catalog' ) . '</p>';
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Outputs the shopping cart widget.
	 *
	 * @param array $args     Display arguments.
	 * @param array $instance Saved widget instance.
	 */
	public function widget( $args, $instance ) {
		if ( 'simple' === ic_get_catalog_mode() ) {
			if ( ( is_admin() || ( defined( 'IFRAME_REQUEST' ) && IFRAME_REQUEST ) ) && current_user_can( 'edit_theme_options' ) ) {
				echo '<p>' . esc_html__( 'Not shown in Simple mode.', 'ecommerce-product-catalog' ) . '</p>';
			}

			return;
		}

		if ( ! function_exists( 'ic_shopping_cart_content' ) || ! function_exists( 'get_shopping_cart_settings' )
			|| ! function_exists( 'ic_get_cart_items_count' ) || ! function_exists( 'ic_shopping_cart_button' ) ) {
			return;
		}

		$title                   = apply_filters( 'widget_title', empty( $instance['title'] ) ? '' : $instance['title'], $instance, $this->id_base );
		$instance['show_search'] = isset( $instance['show_search'] ) ? $instance['show_search'] : '';
		$instance['hide_empty']  = isset( $instance['hide_empty'] ) ? $instance['hide_empty'] : '';
		$instance['text']        = isset( $instance['text'] ) ? $instance['text'] : '';
		$cart_content            = ic_shopping_cart_content( true );
		$shopping_cart_settings  = get_shopping_cart_settings();
		$how_many                = ic_get_cart_items_count( $cart_content );
		if ( $instance['hide_empty'] && empty( $how_many ) ) {
			echo '<div class="cart-hide-container ic_hidden">';
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Widget wrapper HTML is provided by WordPress/theme.
		echo $args['before_widget'];
		if ( $title ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Wrapper HTML comes from the theme; the title itself is escaped.
			echo $args['before_title'] . esc_html( $title ) . $args['after_title'];
		}
		$class = ! empty( $instance['hide_empty'] ) ? 'check-if-empty' : '';
		if ( ! empty( $class ) && empty( $how_many ) ) {
			$class .= ' ic_hidden';
		}
		echo '<div id="shopping_cart_widget_container" class="cart-widget-container ' . esc_attr( $class ) . '">';
		$show_empty = ! empty( $instance['hide_empty'] ) ? false : true;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prepared markup, not text: built by ic_shopping_cart_button().
		echo ic_shopping_cart_button( $show_empty, $instance['text'] );
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Legacy widget options may store this flag as either a string or integer.
		if ( 1 == $instance['show_search'] ) {
			the_widget( 'product_widget_search' );
		}
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Legacy settings may store this flag as either a string or integer.
		if ( 1 == $shopping_cart_settings['stick_cart'] ) {
			echo '<script>
			jQuery(window).load(function() {
			var widget = jQuery("#shopping_cart_widget_container"), offset = widget.offset();
			jQuery(window).scroll(function(){
			if (jQuery(this).scrollTop() > offset.top) {
				widget.addClass("fixed");
				widget.css("left", offset.left);
			} else {
				widget.removeClass("fixed");
				widget.css("left", "");
			}
			});
			});
			</script>';
		}
		echo '</div>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Widget wrapper HTML is provided by WordPress/theme.
		echo $args['after_widget'];
		if ( $instance['hide_empty'] && empty( $how_many ) ) {
			echo '</div>';
		}
	}

	/**
	 * Displays the cart widget settings form.
	 *
	 * @param array $instance Saved widget instance.
	 */
	public function form( $instance ) {
		if ( 'simple' === ic_get_catalog_mode() ) {
			echo '<p>' . esc_html__( 'Not shown in Simple mode.', 'ecommerce-product-catalog' ) . '</p>';
		}

		$instance                = wp_parse_args(
			(array) $instance,
			array(
				'title'      => '',
				'desc'       => '',
				'hide_empty' => '',
				'text'       => '',
			)
		);
		$title                   = $instance['title'];
		$instance['show_search'] = isset( $instance['show_search'] ) ? $instance['show_search'] : '';
		$instance['hide_empty']  = isset( $instance['hide_empty'] ) ? $instance['hide_empty'] : '';
		$instance['text']        = isset( $instance['text'] ) ? $instance['text'] : '';
		?>
		<p><label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'ecommerce-product-catalog' ); ?> <input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $title ); ?>" /></label></p>
		<?php
	}

	/**
	 * Updates the saved widget instance.
	 *
	 * @param array $new_instance Submitted widget values.
	 * @param array $old_instance Previously saved widget values.
	 * @return array Updated widget values.
	 */
	public function update( $new_instance, $old_instance ) {
		$instance = $new_instance;
		return $instance;
	}
}
