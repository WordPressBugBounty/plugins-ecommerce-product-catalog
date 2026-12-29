<?php
/**
 * Bulk "Check against PDFs": a results page for many products whose PDF facts are stored on this site.
 *
 * Local and free: every comparison uses IC_AI_Source_Document::display() and the single
 * check's panel, never a request to the service.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_Bulk_Check', false ) ) {
	/**
	 * The list panel line, the results page and its actions.
	 */
	class IC_AI_Bulk_Check {
		/**
		 * Results page slug prefix (followed by the post type).
		 */
		const PAGE_PREFIX = 'ic-ai-check-';

		/**
		 * Products per results page.
		 */
		const PER_PAGE = 20;

		/**
		 * Products with stored facts checked at once (filter ic_ai_bulk_check_limit).
		 */
		const DEFAULT_LIMIT = 300;

		/**
		 * Most selected IDs one scope keeps.
		 */
		const MAX_SELECTION = 1000;

		/**
		 * Most product IDs a check run's results scope keeps; only unusable PDFs are cut above it.
		 */
		const META_IDS_CAP = 2000;

		/**
		 * Scopes kept per user.
		 */
		const MAX_SCOPES = 5;

		/**
		 * User option of the stored scopes (per site, never autoloaded).
		 */
		const SCOPES_OPTION = 'ic_ai_check_scopes';

		/**
		 * User option of the last applied batch per target (per site, never autoloaded).
		 */
		const UNDO_OPTION = 'ic_ai_check_undo';

		/**
		 * Largest stored undo batch in bytes (serialized); a larger batch is applied without undo.
		 */
		const MAX_UNDO_BYTES = 262144;

		/**
		 * Manager.
		 *
		 * @var IC_AI_Manager
		 */
		private $manager;

		/**
		 * Constructor.
		 *
		 * @param IC_AI_Manager $manager Manager.
		 */
		public function __construct( $manager ) {
			$this->manager = $manager;
			add_action( 'admin_menu', array( $this, 'register_pages' ), 99 );
			add_action( 'wp_ajax_ic_ai_bulk_check_scope', array( $this, 'ajax_scope' ) );
			add_action( 'wp_ajax_ic_ai_bulk_check_apply', array( $this, 'ajax_apply' ) );
			add_action( 'wp_ajax_ic_ai_bulk_check_undo', array( $this, 'ajax_undo' ) );
			add_action( 'wp_ajax_ic_ai_bulk_check_keep', array( $this, 'ajax_keep' ) );
			add_action( 'wp_ajax_ic_ai_bulk_check_start', array( $this, 'ajax_start' ) );
		}

		/**
		 * Every new text of the bulk check, in one place.
		 *
		 * @return array
		 */
		public static function strings() {
			return array(
				/* translators: 1: formatted product count, 2: item label (singular for one, plural otherwise). */
				'button'        => __( 'Check %1$s %2$s against PDFs', 'ecommerce-product-catalog' ),
				'intro'         => __( 'Compares the product fields with what was already read from the PDFs.', 'ecommerce-product-catalog' ),
				/* translators: %d: number of PDFs. */
				'unusable'      => _n_noop( '%d PDF can\'t be used.', '%d PDFs can\'t be used.', 'ecommerce-product-catalog' ),
				/* translators: %d: most products checked at once. */
				'over'          => __( 'Only the first %d products are checked at once. Filter or select products to check the others.', 'ecommerce-product-catalog' ),
				'title'         => __( 'Check against PDFs', 'ecommerce-product-catalog' ),
				/* translators: %d: product count. */
				'view_review'   => __( 'To review (%d)', 'ecommerce-product-catalog' ),
				/* translators: %d: product count. */
				'view_nc'       => __( 'Not compared (%d)', 'ecommerce-product-catalog' ),
				/* translators: %d: product count. */
				'view_nothing'  => __( 'Nothing to change (%d)', 'ecommerce-product-catalog' ),
				'all_fields'    => __( 'All fields', 'ecommerce-product-catalog' ),
				'field_label'   => __( 'Show field', 'ecommerce-product-catalog' ),
				'tick'          => __( 'Tick all replacements on this page', 'ecommerce-product-catalog' ),
				'untick'        => __( 'Untick all replacements on this page', 'ecommerce-product-catalog' ),
				'pill_replace'  => __( 'Different', 'ecommerce-product-catalog' ),
				'pill_fill'     => __( 'Empty here', 'ecommerce-product-catalog' ),
				'pill_several'  => __( 'Several values', 'ecommerce-product-catalog' ),
				'pill_manual'   => __( 'Check yourself', 'ecommerce-product-catalog' ),
				'keep'          => __( 'Keep as is', 'ecommerce-product-catalog' ),
				/* translators: %d: number of fields. */
				'same'          => _n_noop( 'Same as in the PDF: %d field', 'Same as in the PDF: %d fields', 'ecommerce-product-catalog' ),
				/* translators: %d: number of fields. */
				'missing'       => _n_noop( 'Not in the PDF: %d field', 'Not in the PDF: %d fields', 'ecommerce-product-catalog' ),
				/* translators: 1: number of changes, 2: number of products. */
				'apply'         => __( 'Apply %1$s to %2$s', 'ecommerce-product-catalog' ),
				/* translators: %d: number of changes. */
				'changes'       => _n_noop( '%d change', '%d changes', 'ecommerce-product-catalog' ),
				/* translators: %d: number of products. */
				'products'      => _n_noop( '%d product', '%d products', 'ecommerce-product-catalog' ),
				'free'          => __( 'No AI Credit. Saved in the products at once.', 'ecommerce-product-catalog' ),
				/* translators: 1: number of changes, 2: number of products. */
				'applied'       => __( '%1$s applied to %2$s', 'ecommerce-product-catalog' ),
				/* translators: 1: field label, 2: value before, 3: applied PDF value. */
				'change'        => __( '%1$s %2$s → %3$s', 'ecommerce-product-catalog' ),
				/* translators: %d: number of products. */
				'more'          => _n_noop( '%d more product was also changed.', '%d more products were also changed.', 'ecommerce-product-catalog' ),
				'undo'          => __( 'Undo these changes', 'ecommerce-product-catalog' ),
				/* translators: %d: number of fields. */
				'skipped_head'  => _n_noop( '%d field wasn\'t changed', '%d fields weren\'t changed', 'ecommerce-product-catalog' ),
				/* translators: 1: product name, 2: field label. */
				'skipped_one'   => __( '%1$s: %2$s was edited after the check.', 'ecommerce-product-catalog' ),
				/* translators: 1: product name, 2: field labels. */
				'skipped_many'  => __( '%1$s: %2$s were edited after the check.', 'ecommerce-product-catalog' ),
				/* translators: %d: number of products. */
				'failed_head'   => _n_noop( '%d product wasn\'t changed', '%d products weren\'t changed', 'ecommerce-product-catalog' ),
				'failed_stale'  => __( 'its PDF facts changed after the check', 'ecommerce-product-catalog' ),
				/* translators: %d: number of changes. */
				'undone_head'   => _n_noop( '%d change undone', '%d changes undone', 'ecommerce-product-catalog' ),
				/* translators: %d: number of fields. */
				'restore_head'  => _n_noop( '%d field wasn\'t restored', '%d fields weren\'t restored', 'ecommerce-product-catalog' ),
				/* translators: 1: product name, 2: field label. */
				'restore_one'   => __( '%1$s: %2$s was edited after the change.', 'ecommerce-product-catalog' ),
				/* translators: 1: product name, 2: field labels. */
				'restore_many'  => __( '%1$s: %2$s were edited after the change.', 'ecommerce-product-catalog' ),
				/* translators: 1: product name, 2: field label or labels. */
				'restore_other' => __( '%1$s: %2$s can\'t be undone here.', 'ecommerce-product-catalog' ),
				'undo_refused'  => __( 'These changes can no longer be undone.', 'ecommerce-product-catalog' ),
				'undo_too_big'  => __( 'These changes are too many to undo here. They are saved in the products and recorded with each product.', 'ecommerce-product-catalog' ),
				'empty_scope'   => __( 'None of these products has a PDF that was already read.', 'ecommerce-product-catalog' ),
				/* translators: %d: number of compared products. */
				'all_same'      => _n_noop( 'All compared fields of this product are the same as in its PDF.', 'The fields of all %d compared products are the same as in their PDFs.', 'ecommerce-product-catalog' ), // phpcs:ignore WordPress.WP.I18n.MissingSingularPlaceholder -- The singular text is shown for exactly one product, so it has no count to show; the wording is user-approved.
				'col_product'   => __( 'Product', 'ecommerce-product-catalog' ),
				'col_pdf'       => __( 'PDF', 'ecommerce-product-catalog' ),
				'col_why'       => __( 'Why', 'ecommerce-product-catalog' ),
				/* translators: 1: identifier type, for example MPN, 2: identifiers in the PDF, 3: this product's identifier. */
				'mismatch'      => __( 'PDF seems to be for a different product: it\'s for %1$s %2$s; this product is %3$s.', 'ecommerce-product-catalog' ),
				'ambiguous'     => __( 'PDF covers several products: choose the right one.', 'ecommerce-product-catalog' ),
				'choose'        => __( 'Choose product', 'ecommerce-product-catalog' ),
				'edit'          => __( 'Edit product', 'ecommerce-product-catalog' ),
				/* translators: %d: product count. */
				'count'         => _n_noop( '%d product', '%d products', 'ecommerce-product-catalog' ),
				/* translators: %1$s: product count (bold). */
				'read_line'     => __( '%1$s already read: no AI Credit', 'ecommerce-product-catalog' ),
				/* translators: 1: product count (bold), 2: AI Credits per product, for example "1 AI Credit". */
				'to_read'       => _n_noop( '%1$s to read first: %2$s', '%1$s to read first: %2$s each', 'ecommerce-product-catalog' ),
				/* translators: 1: product count (bold), 2: AI Credits in total. */
				'to_read_total' => __( '%1$s to read first: %2$s in total', 'ecommerce-product-catalog' ),
				/* translators: %s: product count (bold). */
				'to_read_free'  => __( '%s to read first: no AI Credit', 'ecommerce-product-catalog' ),
				'hint'          => __( 'PDFs are sent to impleCode AI only when you click Check. The files aren\'t stored.', 'ecommerce-product-catalog' ),
				/* translators: %s: product count. */
				'only'          => __( 'Check only the %s already read', 'ecommerce-product-catalog' ),
				'running'       => __( 'Reading PDFs', 'ecommerce-product-catalog' ),
				/* translators: %d: product count. */
				'done_head'     => _n_noop( '%d product checked against its PDF', '%d products checked against their PDFs', 'ecommerce-product-catalog' ),
				/* translators: %s: product count (bold). */
				'done_review'   => __( '%s to review: differences, empty fields or several values', 'ecommerce-product-catalog' ),
				/* translators: %s: product count (bold). */
				'done_nothing'  => __( '%s with nothing to change', 'ecommerce-product-catalog' ),
				/* translators: %s: product count (bold). */
				'done_nc'       => __( '%s not compared, because the PDF seems to be for another product or covers several', 'ecommerce-product-catalog' ),
				'results'       => __( 'See results', 'ecommerce-product-catalog' ),
				/* translators: %d: number of PDFs. */
				'failed_read'   => _n_noop( '%d PDF couldn\'t be read', '%d PDFs couldn\'t be read', 'ecommerce-product-catalog' ),
				'read_waiting'  => _n_noop( 'Read the PDF', 'Read the PDFs', 'ecommerce-product-catalog' ),
				/* translators: %d: number of PDFs. */
				'not_stopped'   => _n_noop( '%d PDF wasn\'t read, because the check was stopped.', '%d PDFs weren\'t read, because the check was stopped.', 'ecommerce-product-catalog' ),
				/* translators: %d: number of PDFs. */
				'not_quota'     => _n_noop( '%d PDF wasn\'t read, because the AI Credits ran out.', '%d PDFs weren\'t read, because the AI Credits ran out.', 'ecommerce-product-catalog' ),
				'cost_changed'  => __( 'The cost changed. Check the new total and click Check again.', 'ecommerce-product-catalog' ),
				'low_body'      => __( 'The check stops when they are used up. What was read is kept, and you can check the others later.', 'ecommerce-product-catalog' ),
				/* translators: %d: minutes until the check continues. */
				'paused'        => _n_noop( 'Paused. Continues in about %d minute.', 'Paused. Continues in about %d minutes.', 'ecommerce-product-catalog' ),
			);
		}

		/**
		 * Returns one text, resolving plural pairs by count.
		 *
		 * @param string   $key   Text key.
		 * @param int|null $count Count for plural pairs.
		 * @return string
		 */
		public static function text( $key, $count = null ) {
			$strings = self::strings();
			$text    = isset( $strings[ $key ] ) ? $strings[ $key ] : '';
			if ( is_array( $text ) && isset( $text['singular'] ) ) {
				return translate_nooped_plural( $text, null === $count ? 1 : (int) $count, 'ecommerce-product-catalog' );
			}
			return is_string( $text ) ? $text : '';
		}

		/**
		 * Returns the admin service.
		 *
		 * @return IC_AI_Admin
		 */
		private function admin() {
			return $this->manager->admin();
		}

		/**
		 * Whether the bulk check is available for a target and the current user.
		 *
		 * @param IC_AI_Target|null $target Target.
		 * @return bool
		 */
		public static function available( $target ) {
			if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $target->is_valid() ) {
				return false;
			}
			if ( ! class_exists( 'IC_Source_Classifier', false ) || ! class_exists( 'IC_Source_Identity', false ) || ! class_exists( 'IC_Source_Units', false ) || ! class_exists( 'IC_AI_Source_Document', false ) ) {
				return false;
			}
			$admin = ic_ai_manager()->admin();
			return $admin->target_ui_available( $target ) && $target->list_enhance_enabled() && $admin->bulk_pdf_available( $target ) && IC_AI_Source_Document::check_available();
		}

		/**
		 * Returns how many products with stored facts are checked at once.
		 *
		 * @param IC_AI_Target $target Target.
		 * @return int
		 */
		public static function limit( $target ) {
			/**
			 * Filters how many products with stored PDF facts the bulk check compares at once.
			 *
			 * @param int          $limit  Products. Default 300.
			 * @param IC_AI_Target $target Target.
			 */
			return max( 1, absint( apply_filters( 'ic_ai_bulk_check_limit', self::DEFAULT_LIMIT, $target ) ) );
		}

		/**
		 * Returns the results page slug of an integration.
		 *
		 * @param IC_AI_Integration $integration Integration.
		 * @return string
		 */
		public static function page_slug( $integration ) {
			return self::PAGE_PREFIX . sanitize_key( $integration->post_type() );
		}

		/**
		 * Returns the results page URL.
		 *
		 * @param IC_AI_Integration $integration Integration.
		 * @param string            $scope_id    Scope ID.
		 * @param array             $args        Extra query args.
		 * @return string
		 */
		public static function page_url( $integration, $scope_id, array $args = array() ) {
			return add_query_arg(
				array_merge(
					array(
						'post_type' => $integration->post_type(),
						'page'      => self::page_slug( $integration ),
						'scope'     => $scope_id,
					),
					$args
				),
				admin_url( 'edit.php' )
			);
		}

		/**
		 * Registers the hidden results page per integration with a list-enabled post target.
		 *
		 * @return void
		 */
		public function register_pages() {
			foreach ( $this->manager->integrations() as $integration ) {
				$target = $integration->target( 'post' );
				if ( ! $target instanceof IC_AI_Target || ! $this->admin()->target_ui_available( $target ) || ! $target->list_enhance_enabled() ) {
					continue;
				}
				$hook = add_submenu_page( $integration->menu_parent(), self::text( 'title' ), self::text( 'title' ), 'read', self::page_slug( $integration ), array( $this, 'render_page' ) );
				if ( $hook ) {
					add_action( 'load-' . $hook, array( $this, 'handle_load' ) );
				}
				remove_submenu_page( $integration->menu_parent(), self::page_slug( $integration ) );
			}
		}

		/**
		 * Stores a scope for the current user: the selected IDs or the list's query string.
		 *
		 * @return void
		 */
		public function ajax_scope() {
			check_ajax_referer( 'ic-ai-admin', 'nonce' );
			$target = $this->request_target();
			if ( ! current_user_can( $target->edit_capability() ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$mode  = isset( $_POST['mode'] ) && 'ids' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'ids' : 'query';
			$scope = array(
				'id'     => substr( bin2hex( random_bytes( 6 ) ), 0, 12 ),
				'target' => $target->key(),
				'mode'   => $mode,
				'time'   => time(),
			);
			if ( 'ids' === $mode ) {
				$raw          = isset( $_POST['ids'] ) && is_string( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
				$scope['ids'] = $this->filter_ids( $target, array_slice( array_values( array_unique( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ) ) ) ), 0, self::MAX_SELECTION ) );
			} else {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw list query string is kept as is and sanitized per parameter by query_scope_post_ids() on every use.
				$scope['query'] = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? substr( (string) wp_unslash( $_POST['query'] ), 0, 4000 ) : '';
			}
			$user   = get_current_user_id();
			$stored = get_user_option( self::SCOPES_OPTION, $user );
			$stored = is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
			array_unshift( $stored, $scope );
			update_user_option( $user, self::SCOPES_OPTION, wp_slash( array_slice( $stored, 0, self::MAX_SCOPES ) ) );
			wp_send_json_success( array( 'url' => self::page_url( $target->integration(), $scope['id'] ) ) );
		}

		/**
		 * Returns a stored scope of the current user for a target, or null.
		 *
		 * @param IC_AI_Target $target   Target.
		 * @param string       $scope_id Scope ID.
		 * @return array|null
		 */
		public function scope( $target, $scope_id ) {
			$scope_id = is_string( $scope_id ) ? $scope_id : '';
			if ( 1 !== preg_match( '/^[0-9a-f]{12}$/', $scope_id ) ) {
				return null;
			}
			$stored = get_user_option( self::SCOPES_OPTION, get_current_user_id() );
			foreach ( is_array( $stored ) ? $stored : array() as $scope ) {
				if ( is_array( $scope ) && isset( $scope['id'], $scope['target'] ) && $scope['id'] === $scope_id && $scope['target'] === $target->key() ) {
					return $scope;
				}
			}
			return null;
		}

		/**
		 * Resolves the product IDs of a scope now: same post type, not trashed, editable by the user, ID order.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $scope  Scope.
		 * @return int[]
		 */
		public function scope_ids( $target, array $scope ) {
			if ( isset( $scope['mode'] ) && 'ids' === $scope['mode'] ) {
				$ids = isset( $scope['ids'] ) && is_array( $scope['ids'] ) ? $scope['ids'] : array();
			} else {
				$ids = $this->admin()->query_scope_post_ids( $target->integration(), isset( $scope['query'] ) ? (string) $scope['query'] : '' );
			}
			$ids = $this->filter_ids( $target, $ids );
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}

		/**
		 * Keeps the IDs of the target's post type that are not trashed and the user may edit.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $ids    IDs.
		 * @return int[]
		 */
		private function filter_ids( $target, array $ids ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				_prime_post_caches( $chunk, false, false );
			}
			$out = array();
			foreach ( $ids as $post_id ) {
				$post = get_post( $post_id );
				if ( $post instanceof WP_Post && $post->post_type === $target->post_type() && 'trash' !== $post->post_status && current_user_can( 'edit_post', $post_id ) ) {
					$out[] = $post_id;
				}
			}
			return $out;
		}

		/**
		 * Compares every product in scope (read-only, memoized schema, never a request).
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $scope  Scope.
		 * @return array {products: id => row, views: {review, notcompared, nothing}, counts, fields, over, limit}.
		 */
		public function results( $target, array $scope ) {
			IC_AI_Source_Schema::memoize( true );
			try {
				return $this->compute_results( $target, $this->scope_ids( $target, $scope ) );
			} finally {
				IC_AI_Source_Schema::memoize( false );
			}
		}

		/**
		 * Compares the products (results() without the memo switch).
		 *
		 * @param IC_AI_Target $target Target.
		 * @param int[]        $scope  Scope IDs in ID order.
		 * @return array
		 */
		private function compute_results( $target, array $scope ) {
			$admin    = $this->admin();
			$with_pdf = array_flip( $admin->bulk_pdf_post_ids( $target->post_type() ) );
			$ids      = array();
			foreach ( $scope as $post_id ) {
				if ( isset( $with_pdf[ $post_id ] ) ) {
					$ids[] = $post_id;
				}
			}
			$preflight = $admin->bulk_pdf_preflight_limit( $target );
			$limit     = self::limit( $target );
			$over      = count( $ids ) > $preflight;
			$buckets   = IC_AI_Source_Document::bulk_buckets( $target, array_slice( $ids, 0, $preflight ), 0, true );
			$out       = array(
				'products' => array(),
				'views'    => array(
					'review'      => array(),
					'notcompared' => array(),
					'nothing'     => array(),
				),
				'fields'   => array(),
				'over'     => false,
				'limit'    => $limit,
			);
			$checked   = 0;
			$keys      = array();
			foreach ( $buckets as $post_id => $bucket ) {
				if ( 'unusable' === $bucket['bucket'] ) {
					$out['products'][ $post_id ] = $this->unusable_row( $target, $post_id, $bucket['reason'] );
					continue;
				}
				if ( 'saved' !== $bucket['bucket'] || empty( $bucket['local'] ) ) {
					continue; // Not read yet, or only the service keeps its facts: step 2.
				}
				if ( $checked >= $limit ) {
					$over = true;
					continue;
				}
				++$checked;
				$row = $this->product_row( $target, $post_id );
				if ( null === $row ) {
					continue;
				}
				$out['products'][ $post_id ] = $row;
				if ( 'review' === $row['group'] ) {
					foreach ( $row['panel']['sections'] as $section ) {
						foreach ( $section['items'] as $item ) {
							$keys[ $item['key'] ] = $item['label'];
						}
					}
				}
			}
			ksort( $out['products'], SORT_NUMERIC );
			foreach ( $out['products'] as $post_id => $row ) {
				$out['views'][ $row['group'] ][] = $post_id;
			}
			// Field filter options in schema order.
			foreach ( IC_AI_Source_Schema::schema_for( $target ) as $entry ) {
				if ( isset( $keys[ $entry['key'] ] ) ) {
					$out['fields'][ $entry['key'] ] = $keys[ $entry['key'] ];
					unset( $keys[ $entry['key'] ] );
				}
			}
			$out['fields'] += $keys;
			$out['over']    = $over;
			$out['counts']  = array(
				'review'      => count( $out['views']['review'] ),
				'notcompared' => count( $out['views']['notcompared'] ),
				'nothing'     => count( $out['views']['nothing'] ),
				'all'         => count( $out['products'] ),
			);
			return $out;
		}

		/**
		 * Returns the row of a product whose PDF can't be used.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param string       $reason  Reason code.
		 * @return array
		 */
		private function unusable_row( $target, $post_id, $reason ) {
			$entry = IC_AI_Source_Document::entry( $post_id );
			return array(
				'id'       => $post_id,
				'title'    => (string) get_post_field( 'post_title', $post_id ),
				'filename' => is_array( $entry ) && isset( $entry['filename'] ) ? (string) $entry['filename'] : '',
				'group'    => 'notcompared',
				'reason'   => 'unusable',
				'code'     => sanitize_key( (string) $reason ),
				'why'      => $this->admin()->bulk_pdf_reason( (string) $reason ),
				'link'     => self::text( 'edit' ),
				'url'      => (string) get_edit_post_link( $post_id, 'raw' ),
				'kept'     => false,
				'panel'    => null,
			);
		}

		/**
		 * Compares one product with stored facts.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @return array|null
		 */
		public function product_row( $target, $post_id ) {
			$admin   = $this->admin();
			$entry   = IC_AI_Source_Document::entry( $post_id );
			$entry   = is_array( $entry ) ? $entry : array();
			$live    = IC_AI_Source_Document::current_values( $target, $post_id, IC_AI_Source_Document::stored_values( $target, $post_id ) );
			$display = IC_AI_Source_Document::display( $target, $post_id, null, $live );
			$row     = array(
				'id'       => $post_id,
				'title'    => (string) get_post_field( 'post_title', $post_id ),
				'filename' => isset( $entry['filename'] ) ? (string) $entry['filename'] : '',
				'group'    => 'notcompared',
				'reason'   => 'ambiguous',
				'why'      => self::text( 'ambiguous' ),
				'link'     => self::text( 'choose' ),
				'url'      => (string) get_edit_post_link( $post_id, 'raw' ),
				'kept'     => false,
				'panel'    => null,
				'live'     => $live,
			);
			$panel   = is_array( $display ) ? $admin->source_check_panel( $target, $post_id, $display, '' ) : null;
			if ( ! is_array( $panel ) ) {
				return $row;
			}
			if ( 'F' === $panel['kind'] ) {
				$args          = $admin->check_mismatch_args( $target, $entry );
				$row['reason'] = 'mismatch';
				$row['why']    = sprintf( self::text( 'mismatch' ), $args['type'], $args['pdf'], $args['product'] );
				$row['link']   = __( 'Compare identifiers', 'ecommerce-product-catalog' );
				return $row;
			}
			if ( ! in_array( $panel['kind'], array( 'C', 'E' ), true ) ) {
				return $row;
			}
			$result             = isset( $entry['analysis']['result'] ) && is_array( $entry['analysis']['result'] ) ? $entry['analysis']['result'] : array();
			$row['panel']       = $panel;
			$row['reason']      = '';
			$row['why']         = '';
			$row['link']        = '';
			$row['url']         = add_query_arg( 'tab', 'check', $admin->single_review_url( $target->integration(), $post_id ) );
			$row['identity']    = rtrim( $admin->source_check_identity_line( $target, $result, $entry, $display ), '.' );
			$row['basis']       = (string) $panel['basis'];
			$row['fingerprint'] = $this->fingerprint( $panel, $live, $entry );
			$row['summary']     = $this->summary_counts( $target, $post_id, $display );
			$kept               = get_post_meta( $post_id, IC_AI_Source_Document::KEPT_META_KEY, true );
			$row['kept']        = 'C' === $panel['kind'] && is_array( $kept ) && isset( $kept['fp'] ) && is_string( $kept['fp'] ) && hash_equals( $row['fingerprint'], $kept['fp'] );
			$row['group']       = 'C' === $panel['kind'] && ! $row['kept'] ? 'review' : 'nothing';
			return $row;
		}

		/**
		 * Counts the fields that are the same as in the PDF and those not in it.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param array        $display display() result.
		 * @return array {same, missing}.
		 */
		private function summary_counts( $target, $post_id, array $display ) {
			$keys = wp_list_pluck( IC_AI_Source_Schema::schema_for( $target, $post_id ), 'key' );
			return array(
				'same'    => count( array_intersect( isset( $display['matches'] ) && is_array( $display['matches'] ) ? $display['matches'] : array(), $keys ) ),
				'missing' => count( array_intersect( isset( $display['not_found'] ) && is_array( $display['not_found'] ) ? $display['not_found'] : array(), $keys ) ),
			);
		}

		/**
		 * Returns the "Keep as is" fingerprint: the facts bundle, the result time and every compared value.
		 *
		 * @param array $panel Panel.
		 * @param array $live  Current values.
		 * @param array $entry Source entry.
		 * @return string
		 */
		public function fingerprint( array $panel, array $live, array $entry ) {
			$rows = array();
			foreach ( $panel['sections'] as $section ) {
				foreach ( $section['items'] as $item ) {
					$key = (string) $item['key'];
					if ( 'several' === $section['type'] ) {
						$pdf = implode( "\n", wp_list_pluck( $item['options'], 'value' ) );
					} elseif ( 'manual' === $section['type'] ) {
						$pdf = (string) $item['pdf'];
					} else {
						$pdf = (string) $item['value'];
					}
					$rows[] = array( $section['type'], $key, isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? (string) $live[ $key ] : '', $pdf );
				}
			}
			$bundle = isset( $entry['analysis']['bundle']['bundle_id'] ) && is_string( $entry['analysis']['bundle']['bundle_id'] ) ? $entry['analysis']['bundle']['bundle_id'] : '';
			$at     = isset( $entry['analysis']['result']['at'] ) && is_string( $entry['analysis']['result']['at'] ) ? $entry['analysis']['result']['at'] : '';
			return hash( 'sha256', (string) wp_json_encode( array( $bundle, $at, $rows ) ) );
		}

		/**
		 * Resolves the target of a results page request, the scope, and checks access (load- hook).
		 *
		 * @return void
		 */
		public function handle_load() {
			$integration = $this->request_integration();
			if ( ! $integration ) {
				return;
			}
			$target = $integration->target( 'post' );
			if ( ! $target instanceof IC_AI_Target || ! $this->admin()->target_ui_available( $target ) || ! $target->list_enhance_enabled() || ! current_user_can( $target->edit_capability() ) ) {
				wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
			}
			$list = $this->admin()->target_list_url( $integration, $target );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing; the scope ID is matched against the user's stored scopes.
			$scope_id = isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : '';
			if ( ! self::available( $target ) || null === $this->scope( $target, $scope_id ) ) {
				wp_safe_redirect( $list );
				exit;
			}
			if ( ! empty( $this->admin()->resolve_target_active_task( $target ) ) ) {
				wp_safe_redirect( add_query_arg( 'ic_ai_locked', 1, $list ) );
				exit;
			}
			// The page is removed from the menu, so core can't resolve its title.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Setting the admin page title on load- is the core idiom for a screen removed from the menu.
			$GLOBALS['title'] = self::text( 'title' );
		}

		/**
		 * Returns the integration of the current results page request, or false.
		 *
		 * @return IC_AI_Integration|false
		 */
		private function request_integration() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
			$post_type = isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
			$page        = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
			$integration = $post_type ? $this->manager->integration( $post_type ) : false;
			return $integration && self::page_slug( $integration ) === $page ? $integration : false;
		}

		/**
		 * Renders the results page.
		 *
		 * @return void
		 */
		public function render_page() {
			$integration = $this->request_integration();
			$target      = $integration ? $integration->target( 'post' ) : false;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
			$scope_id = isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : '';
			$scope    = $target instanceof IC_AI_Target && self::available( $target ) && current_user_can( $target->edit_capability() ) ? $this->scope( $target, $scope_id ) : null;
			if ( null === $scope ) {
				wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
			$view = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'review';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only field filter.
			$field = isset( $_GET['field'] ) && is_string( $_GET['field'] ) ? sanitize_text_field( wp_unslash( $_GET['field'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
			$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The page markup is escaped while it is built.
			echo $this->page_html( $target, $scope, $view, $field, $paged );
		}

		/**
		 * Builds the results page markup.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $scope  Scope.
		 * @param string       $view   review, notcompared, nothing or all.
		 * @param string       $field  Field key filter ('' for all fields).
		 * @param int          $paged  Page number.
		 * @return string
		 */
		public function page_html( $target, array $scope, $view, $field, $paged ) {
			$integration = $target->integration();
			$results     = $this->results( $target, $scope );
			$view        = in_array( $view, array( 'review', 'notcompared', 'nothing', 'all' ), true ) ? $view : 'review';
			$field       = isset( $results['fields'][ $field ] ) ? $field : '';
			$base        = self::page_url( $integration, $scope['id'] );
			$html        = '<div class="wrap ic-ai-review-screen ic-ai-bulk-check" data-scope="' . esc_attr( $scope['id'] ) . '" data-target-key="' . esc_attr( $target->key() ) . '">';
			$html       .= '<h1>' . esc_html( self::text( 'title' ) ) . '</h1>';
			$html       .= '<p class="ic-ai-bulk-back"><a href="' . esc_url( $this->admin()->target_list_url( $integration, $target ) ) . '">' . esc_html__( 'Back to list', 'ecommerce-product-catalog' ) . '</a></p>';
			$html       .= '<div class="ic-ai-bulk-feedback" aria-live="polite">' . $this->result_boxes_html( $target, $scope['id'] ) . '</div>';
			if ( $results['over'] ) {
				$html .= '<div class="notice notice-info inline ic-ai-bulk-over"><p>' . esc_html( sprintf( self::text( 'over' ), $results['limit'] ) ) . '</p></div>';
			}
			$compared = $results['counts']['review'] + $results['counts']['nothing'];
			if ( 'review' === $view && 0 === $results['counts']['review'] && $compared > 0 ) {
				$html .= '<div class="ic-ai-bulk-msg is-ok"><p class="ic-ai-bulk-msg-h"><span class="ic-ai-bulk-msg-i" aria-hidden="true">✓</span>' . esc_html__( 'Nothing to change', 'ecommerce-product-catalog' ) . '</p><p>' . esc_html( sprintf( self::text( 'all_same', $compared ), $compared ) ) . '</p></div>';
			}
			$html .= $this->filters_html( $base, $results['counts'], $view, $field );
			if ( 0 === $results['counts']['all'] ) {
				return $html . '<p class="ic-ai-bulk-empty">' . esc_html( self::text( 'empty_scope' ) ) . '</p></div>';
			}
			$ids = 'all' === $view ? array_keys( $results['products'] ) : $results['views'][ $view ];
			if ( '' !== $field && in_array( $view, array( 'review', 'all' ), true ) ) {
				$ids = array_values(
					array_filter(
						$ids,
						static function ( $post_id ) use ( $results, $field ) {
							$row = $results['products'][ $post_id ];
							return 'review' === $row['group'] && self::has_field( $row['panel'], $field );
						}
					)
				);
			}
			$total = count( $ids );
			$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
			$paged = min( max( 1, (int) $paged ), $pages );
			$ids   = array_slice( $ids, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );
			if ( empty( $ids ) ) {
				return $html . '</div>';
			}
			$editable = in_array( $view, array( 'review', 'all' ), true );
			if ( $editable ) {
				$html .= '<div class="ic-ai-bulk-bar"><label class="screen-reader-text" for="ic-ai-bulk-field">' . esc_html( self::text( 'field_label' ) ) . '</label><select id="ic-ai-bulk-field" class="ic-ai-bulk-field" data-url="' . esc_url( remove_query_arg( 'field', add_query_arg( 'view', $view, $base ) ) ) . '"><option value="">' . esc_html( self::text( 'all_fields' ) ) . '</option>';
				foreach ( $results['fields'] as $key => $label ) {
					$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $field, $key, false ) . '>' . esc_html( $label ) . '</option>';
				}
				$html .= '</select> <a href="#" class="ic-ai-bulk-tick" data-tick="' . esc_attr( self::text( 'tick' ) ) . '" data-untick="' . esc_attr( self::text( 'untick' ) ) . '" hidden>' . esc_html( self::text( 'tick' ) ) . '</a></div>';
			}
			if ( 'notcompared' === $view ) {
				$html .= $this->not_compared_table( $results, $ids );
			} else {
				$html .= '<table class="ic-ai-check-table ic-ai-bulk-table"><thead><tr><th scope="col" class="ic-ai-bulk-c1">' . esc_html__( 'Field', 'ecommerce-product-catalog' ) . '</th><th scope="col" class="ic-ai-bulk-c2">' . esc_html__( 'This product', 'ecommerce-product-catalog' ) . '</th><th scope="col">' . esc_html__( 'In the PDF', 'ecommerce-product-catalog' ) . '</th><th scope="col" class="ic-ai-bulk-c4"><span class="screen-reader-text">' . esc_html( self::text( 'keep' ) ) . '</span></th></tr></thead>';
				foreach ( $ids as $post_id ) {
					$html .= $this->product_html( $results['products'][ $post_id ], $field, $view );
				}
				$html .= '</table>';
			}
			if ( $editable ) {
				$html .= '<div class="ic-ai-bulk-save"><button type="button" class="button button-primary ic-ai-bulk-apply" disabled>' . esc_html( sprintf( self::text( 'apply' ), sprintf( self::text( 'changes', 0 ), 0 ), sprintf( self::text( 'products', 0 ), 0 ) ) ) . '</button><span class="ic-ai-bulk-free">' . esc_html( self::text( 'free' ) ) . '</span><span class="ic-ai-bulk-count">' . esc_html( sprintf( self::text( 'count', $total ), $total ) ) . '</span></div>';
			}
			if ( $pages > 1 ) {
				$links = paginate_links(
					array(
						'base'    => add_query_arg(
							'paged',
							'%#%',
							remove_query_arg(
								'paged',
								add_query_arg(
									array_filter(
										array(
											'view'  => $view,
											'field' => $field,
										)
									),
									$base
								)
							)
						),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				);
				$html .= '<div class="tablenav ic-ai-bulk-pages"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
			}
			return $html . '</div>';
		}

		/**
		 * Whether a panel has an open row for a field.
		 *
		 * @param array|null $panel Panel.
		 * @param string     $key   Field key.
		 * @return bool
		 */
		private static function has_field( $panel, $key ) {
			foreach ( is_array( $panel ) ? $panel['sections'] : array() as $section ) {
				foreach ( $section['items'] as $item ) {
					if ( $key === $item['key'] ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Renders the filter line.
		 *
		 * @param string $base   Page URL.
		 * @param array  $counts Counts.
		 * @param string $view   Current view.
		 * @param string $field  Field filter.
		 * @return string
		 */
		private function filters_html( $base, array $counts, $view, $field ) {
			$all   = $this->admin()->bulk_pdf_text( 'filter_all' );
			$items = array(
				'review'      => sprintf( self::text( 'view_review' ), $counts['review'] ),
				'notcompared' => sprintf( self::text( 'view_nc' ), $counts['notcompared'] ),
				'nothing'     => sprintf( self::text( 'view_nothing' ), $counts['nothing'] ),
				'all'         => sprintf( $all, $counts['all'] ),
			);
			$parts = array();
			foreach ( $items as $key => $label ) {
				$parts[] = $key === $view ? '<b aria-current="page">' . esc_html( $label ) . '</b>' : '<a href="' . esc_url(
					add_query_arg(
						array_filter(
							array(
								'view'  => $key,
								'field' => $field,
							)
						),
						$base
					)
				) . '">' . esc_html( $label ) . '</a>';
			}
			return '<p class="ic-ai-bulk-filters">' . implode( ' <span class="ic-ai-bulk-sep" aria-hidden="true">|</span> ', $parts ) . '</p>';
		}

		/**
		 * Renders one product of the results table.
		 *
		 * @param array  $row   Product row.
		 * @param string $field Field filter.
		 * @param string $view  Current view.
		 * @return string
		 */
		private function product_html( array $row, $field, $view ) {
			$attrs = ' data-post-id="' . esc_attr( (string) $row['id'] ) . '"';
			if ( null !== $row['panel'] ) {
				$attrs .= ' data-basis="' . esc_attr( $row['basis'] ) . '" data-fingerprint="' . esc_attr( $row['fingerprint'] ) . '"';
			}
			$html  = '<tbody class="ic-ai-bulk-product"' . $attrs . '>';
			$meta  = '<span class="ic-ai-source-tag-sm">' . esc_html__( 'PDF', 'ecommerce-product-catalog' ) . '</span> ' . esc_html( $row['filename'] );
			$meta .= ! empty( $row['identity'] ) ? ' · ' . esc_html( $row['identity'] ) : '';
			$keep  = 'review' === $row['group'] ? '<a href="#" class="ic-ai-bulk-keep">' . esc_html( self::text( 'keep' ) ) . '</a>' : '';
			$html .= '<tr class="ic-ai-bulk-head"><td colspan="4"><a class="ic-ai-bulk-name" href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a><span class="ic-ai-bulk-meta">' . $meta . '</span>' . $keep . '</td></tr>';
			if ( 'notcompared' === $row['group'] ) {
				return $html . '<tr class="ic-ai-bulk-nc"><td colspan="3">' . esc_html( $row['why'] ) . '</td><td><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['link'] ) . '</a></td></tr></tbody>';
			}
			$open = 'review' === $row['group'] || ( 'nothing' === $view && $row['kept'] );
			if ( $open ) {
				$radio = 0;
				foreach ( $row['panel']['sections'] as $section ) {
					foreach ( $section['items'] as $item ) {
						if ( '' !== $field && $field !== $item['key'] ) {
							continue;
						}
						$html .= $this->field_row_html( $row, $section['type'], $item, 'review' === $row['group'] ? 'ic-ai-bulk-' . $row['id'] . '-' . ( ++$radio ) : '' );
					}
				}
			}
			$parts = array();
			foreach ( array( 'same', 'missing' ) as $kind ) {
				if ( $row['summary'][ $kind ] > 0 ) {
					$parts[] = sprintf( self::text( $kind, $row['summary'][ $kind ] ), $row['summary'][ $kind ] );
				}
			}
			if ( ! empty( $parts ) ) {
				$html .= '<tr class="ic-ai-bulk-foot"><td colspan="4">' . esc_html( implode( ' · ', $parts ) ) . '</td></tr>';
			}
			return $html . '</tbody>';
		}

		/**
		 * Renders one field row with the review table's statuses, values, evidence and defaults.
		 *
		 * @param array  $row  Product row.
		 * @param string $type Section type.
		 * @param array  $item Panel item.
		 * @param string $name Radio group name; '' renders the row read-only.
		 * @return string
		 */
		private function field_row_html( array $row, $type, array $item, $name ) {
			$key   = (string) $item['key'];
			$live  = $row['live'];
			$shown = 'manual' === $type ? '' : ' data-shown="' . esc_attr( hash( 'sha256', isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? (string) $live[ $key ] : '' ) ) . '"';
			$cells = $this->admin()->check_row_cells( $type, $item, '' !== $name ? $name : 'ic-ai-bulk-ro-' . $row['id'] );
			$pill  = array(
				'replace' => array( 'd', 'pill_replace' ),
				'fill'    => array( 'e', 'pill_fill' ),
				'several' => array( 's', 'pill_several' ),
				'manual'  => array( 'c', 'pill_manual' ),
			);
			$pill  = isset( $pill[ $type ] ) ? $pill[ $type ] : $pill['manual'];
			if ( '' === $name ) {
				$action = 'manual' === $type ? $cells['action'] : '';
			} else {
				$action = $cells['action'];
				if ( 'replace' === $type && isset( $item['will'] ) ) {
					$action .= '<p class="ic-ai-bulk-will"' . ( ! empty( $item['control']['checked'] ) ? '' : ' hidden' ) . '>' . esc_html( $item['will'] ) . '</p>';
				}
			}
			$html  = '<tr class="ic-ai-check-row" data-key="' . esc_attr( $key ) . '" data-type="' . esc_attr( $type ) . '"' . $shown . '>';
			$html .= '<td data-label="' . esc_attr__( 'Field', 'ecommerce-product-catalog' ) . '"><b>' . esc_html( $item['label'] ) . '</b> <span class="ic-ai-bulk-pill is-' . esc_attr( $pill[0] ) . '">' . esc_html( self::text( $pill[1] ) ) . '</span></td>';
			$html .= '<td data-label="' . esc_attr__( 'This product', 'ecommerce-product-catalog' ) . '">' . esc_html( (string) $item['current'] ) . '</td>';
			$html .= '<td data-label="' . esc_attr__( 'In the PDF', 'ecommerce-product-catalog' ) . '"><b>' . esc_html( $cells['pdf'] ) . '</b>' . $cells['evidence'] . '</td>';
			return $html . '<td class="ic-ai-check-act">' . $action . '</td></tr>';
		}

		/**
		 * Renders the "Not compared" table.
		 *
		 * @param array $results Results.
		 * @param int[] $ids     Products on this page.
		 * @return string
		 */
		private function not_compared_table( array $results, array $ids ) {
			$html = '<table class="ic-ai-check-table ic-ai-bulk-table ic-ai-bulk-nc-table"><thead><tr><th scope="col">' . esc_html( self::text( 'col_product' ) ) . '</th><th scope="col">' . esc_html( self::text( 'col_pdf' ) ) . '</th><th scope="col">' . esc_html( self::text( 'col_why' ) ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html( self::text( 'edit' ) ) . '</span></th></tr></thead><tbody>';
			foreach ( $ids as $post_id ) {
				$row   = $results['products'][ $post_id ];
				$html .= '<tr class="ic-ai-bulk-ncrow" data-post-id="' . esc_attr( (string) $post_id ) . '" data-reason="' . esc_attr( $row['reason'] ) . '"><td><a class="ic-ai-bulk-name" href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a></td><td data-label="' . esc_attr( self::text( 'col_pdf' ) ) . '">' . esc_html( $row['filename'] ) . '</td><td>' . esc_html( $row['why'] ) . '</td><td><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['link'] ) . '</a></td></tr>';
			}
			return $html . '</tbody></table>';
		}

		/**
		 * Plans the check of products with a PDF: which are read, which are read first and what that costs.
		 *
		 * Pure. Products in ID order; read and to-read products count against the limit in that order.
		 * A PDF shared by products with the same fields is read once (the first one holds the reading,
		 * the others reuse its facts for free); facts only the service keeps cost nothing. Products not
		 * classified (above the preflight) count as readings, so the cost is a maximum.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param array        $buckets bulk_buckets( ..., true ) rows, id => row.
		 * @param int          $over    Products with a PDF that were not classified.
		 * @param int|null     $limit   Limit, null for limit().
		 * @return array {read, unusable, toRead, checked, readIn, toReadIn, cost, readings, over, rows, read_ids, to_read_ids, unusable_ids}.
		 */
		public static function plan( $target, array $buckets, $over = 0, $limit = null ) {
			$limit   = null === $limit ? self::limit( $target ) : max( 1, absint( $limit ) );
			$reading = (int) IC_AI_Source_Document::credit_costs()['source_analysis'];
			$out     = array(
				'read'         => 0,
				'unusable'     => 0,
				'toRead'       => 0,
				'checked'      => 0,
				'readIn'       => 0,
				'toReadIn'     => 0,
				'cost'         => 0,
				'readings'     => 0,
				'over'         => 0,
				'rows'         => array(),
				'read_ids'     => array(),
				'to_read_ids'  => array(),
				'unusable_ids' => array(),
			);
			$seen    = array();
			ksort( $buckets, SORT_NUMERIC );
			foreach ( $buckets as $post_id => $row ) {
				$post_id = absint( $post_id );
				$bucket  = isset( $row['bucket'] ) ? (string) $row['bucket'] : 'none';
				if ( 'unusable' === $bucket ) {
					++$out['unusable'];
					$out['unusable_ids'][] = $post_id;
					continue;
				}
				if ( ! in_array( $bucket, array( 'saved', 'read' ), true ) ) {
					continue;
				}
				$local = 'saved' === $bucket && ! empty( $row['local'] );
				++$out[ $local ? 'read' : 'toRead' ];
				if ( $out['checked'] >= $limit ) {
					++$out['over'];
					continue;
				}
				++$out['checked'];
				$group = 'read' === $bucket && isset( $row['group'] ) ? (string) $row['group'] : '';
				$plan  = array(
					'bucket'   => $bucket,
					'cost'     => 0,
					'group'    => $group,
					'holder'   => 0,
					'follower' => 0,
				);
				if ( $local ) {
					++$out['readIn'];
					$out['read_ids'][]       = $post_id;
					$out['rows'][ $post_id ] = $plan;
					continue;
				}
				if ( 'read' === $bucket && '' !== $group && isset( $seen[ $group ] ) ) {
					$plan['follower'] = 1;
				} elseif ( 'read' === $bucket ) {
					$plan['holder'] = 1;
					$plan['cost']   = $reading;
					++$out['readings'];
					$seen[ $group ] = true;
				}
				++$out['toReadIn'];
				$out['cost']            += $plan['cost'];
				$out['to_read_ids'][]    = $post_id;
				$out['rows'][ $post_id ] = $plan;
			}
			$over             = absint( $over );
			$in               = min( $over, max( 0, $limit - $out['checked'] ) );
			$out['toRead']   += $over;
			$out['checked']  += $in;
			$out['toReadIn'] += $in;
			$out['readings'] += $in;
			$out['cost']     += $in * $reading;
			$out['over']     += $over - $in;
			return $out;
		}

		/**
		 * Returns the counts of the list panel line for the current list scope.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param array        $buckets Buckets of the scope's products with a PDF (with local), id => row.
		 * @param int          $over    Products with a PDF above the preflight limit.
		 * @return array plan() without its per-product lists.
		 */
		public static function scope_counts( $target, array $buckets, $over = 0 ) {
			$plan = self::plan( $target, $buckets, $over );
			unset( $plan['rows'], $plan['read_ids'], $plan['to_read_ids'], $plan['unusable_ids'] );
			return $plan;
		}

		/**
		 * Fills the line counts that step 1 callers don't pass.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $counts Counts.
		 * @return array
		 */
		private static function line_counts( $target, array $counts ) {
			$read   = absint( $counts['read'] ?? 0 );
			$limit  = self::limit( $target );
			$counts = array_merge(
				array(
					'read'     => $read,
					'unusable' => 0,
					'toRead'   => 0,
					'checked'  => min( $read, $limit ),
					'readIn'   => min( $read, $limit ),
					'toReadIn' => 0,
					'cost'     => 0,
					'readings' => 0,
					'over'     => max( 0, $read - $limit ),
				),
				$counts
			);
			foreach ( array( 'read', 'unusable', 'toRead', 'checked', 'readIn', 'toReadIn', 'cost', 'readings', 'over' ) as $key ) {
				$counts[ $key ] = absint( $counts[ $key ] );
			}
			return $counts;
		}

		/**
		 * Renders the list panel's second line ('' when the check is not available).
		 *
		 * @param IC_AI_Integration $integration Integration.
		 * @param bool              $locked      Whether a target task runs.
		 * @param array|null        $counts      Scope counts (scope_counts()).
		 * @return string
		 */
		public function render_list_line( $integration, $locked, $counts ) {
			$target = $integration->target( 'post' );
			if ( ! self::available( $target ) || ! is_array( $counts ) ) {
				return '';
			}
			$admin   = $this->admin();
			$counts  = self::line_counts( $target, $counts );
			$task    = $admin->resolve_target_active_task( $target );
			$running = ! empty( $task ) && 'check' === $task['operation'] && ! empty( $task['check'] ) && ! in_array( $task['status'], array( 'completed', 'failed', 'stopped' ), true );
			$summary = '';
			if ( ! $running ) {
				$last    = $admin->list_summary_state( $target );
				$summary = ! empty( $last ) && 'check' === $last['operation'] ? $this->summary_html( $last ) : '';
			}
			if ( $running ) {
				$count = (int) $task['check']['count'];
				$usage = $admin->credit_usage_text( $task['confirmed_total'] );
			} else {
				$count = $counts['checked'];
				$usage = $counts['toReadIn'] > 0 && $counts['cost'] > 0 ? $admin->credit_usage_text( $counts['cost'] ) : __( 'No AI Credit', 'ecommerce-product-catalog' );
			}
			$attrs  = $locked ? ' disabled aria-disabled="true"' : '';
			$hidden = $count < 1 && '' === $summary ? ' hidden' : '';
			$quiet  = $running || '' !== $summary ? ' hidden' : '';
			return '<div class="ic-ai-check-line" data-target-key="' . esc_attr( $target->key() ) . '"' . $hidden . '><span class="ic-ai-check-row-line"><button type="button" class="button ic-ai-check-start"' . $attrs . '>' . esc_html( $this->button_label( $integration, $count ) ) . '</button> <span class="ic-ai-credit-usage ic-ai-check-usage">' . $admin->credit_usage_icon() . esc_html( $usage ) . '</span> <span class="ic-ai-check-progress" aria-live="polite"></span></span>'
				. ( $running ? '' : '<p class="ic-ai-check-detail"' . $quiet . '></p><p class="ic-ai-check-hint" hidden></p><div class="ic-ai-check-warning" hidden></div>' ) . $summary . '</div>';
		}

		/**
		 * Returns the button label for a count.
		 *
		 * @param IC_AI_Integration $integration Integration.
		 * @param int               $count       Products.
		 * @return string
		 */
		private function button_label( $integration, $count ) {
			$labels = $this->admin()->item_labels( $integration );
			return sprintf( self::text( 'button' ), number_format_i18n( $count ), 1 === (int) $count ? $labels['singular'] : $labels['plural'] );
		}

		/**
		 * Returns the list script's check config, or null when unavailable.
		 *
		 * @param IC_AI_Integration $integration  Integration.
		 * @param int               $row_limit    Largest selection on the list page.
		 * @param array|null        $counts       Scope counts, with remaining and buyUrl when known.
		 * @param string            $unusable_url Link to the unusable-PDF list.
		 * @return array|null
		 */
		public function list_client_config( $integration, $row_limit, $counts, $unusable_url ) {
			$target = $integration->target( 'post' );
			if ( ! self::available( $target ) || ! is_array( $counts ) ) {
				return null;
			}
			$admin     = $this->admin();
			$remaining = isset( $counts['remaining'] ) && is_numeric( $counts['remaining'] ) ? (int) $counts['remaining'] : null;
			$buy_url   = isset( $counts['buyUrl'] ) && is_string( $counts['buyUrl'] ) ? $counts['buyUrl'] : '';
			$counts    = self::line_counts( $target, $counts );
			$limit     = self::limit( $target );
			$rows      = max( 1, absint( $row_limit ) );
			$reading   = (int) IC_AI_Source_Document::credit_costs()['source_analysis'];
			$max       = max( $rows, $counts['checked'], 1 );
			$labels    = array();
			foreach ( array_unique( array_merge( range( 1, min( $max, $limit ) ), array( $counts['checked'] ) ) ) as $count ) {
				if ( $count > 0 ) {
					$labels[ (string) $count ] = $this->button_label( $integration, $count );
				}
			}
			$unusable = array();
			$show     = array();
			foreach ( array_unique( array_merge( range( 1, $rows ), array( max( 1, $counts['unusable'] ) ) ) ) as $count ) {
				$unusable[ (string) $count ] = sprintf( self::text( 'unusable', $count ), $count );
				$show[ (string) $count ]     = $admin->bulk_pdf_text( 'show', $count );
			}
			$to_read = array();
			foreach ( array_unique( array_merge( range( 1, $rows ), array( max( 1, $counts['toReadIn'] ) ) ) ) as $count ) {
				$to_read[ (string) $count ] = sprintf( self::text( 'to_read', $count ), '%1$s', sprintf( $admin->bulk_pdf_text( 'cost', $reading ), $reading ) );
			}
			$cost_max = max( $counts['cost'], $rows * $reading );
			$usage    = $admin->credit_usage_label_map( $cost_max );
			$credits  = array();
			for ( $count = 1; $count <= $cost_max; $count++ ) {
				$credits[ (string) $count ] = sprintf( $admin->bulk_pdf_text( 'cost', $count ), $count );
			}
			$only = array();
			foreach ( array_unique( array_merge( range( 1, min( $rows, $limit ) ), array( max( 1, min( $counts['read'], $limit ) ) ) ) ) as $count ) {
				$only[ (string) $count ] = sprintf( self::text( 'only' ), number_format_i18n( $count ) );
			}
			return array(
				'read'        => $counts['read'],
				'unusable'    => $counts['unusable'],
				'toRead'      => $counts['toRead'],
				'checked'     => $counts['checked'],
				'readIn'      => $counts['readIn'],
				'toReadIn'    => $counts['toReadIn'],
				'cost'        => $counts['cost'],
				'readings'    => $counts['readings'],
				'over'        => $counts['over'],
				'limit'       => $limit,
				'costs'       => array( 'reading' => $reading ),
				'remaining'   => $remaining,
				'buyUrl'      => $buy_url,
				'unusableUrl' => (string) $unusable_url,
				'labels'      => array(
					'count' => $labels,
					'usage' => $usage,
					'only'  => $only,
				),
				'strings'     => array(
					'intro'       => self::text( 'intro' ),
					'unusable'    => $unusable,
					'show'        => $show,
					'over'        => sprintf( self::text( 'over' ), $limit ),
					'readLine'    => self::text( 'read_line' ),
					'toRead'      => $to_read,
					'toReadTotal' => self::text( 'to_read_total' ),
					'toReadFree'  => self::text( 'to_read_free' ),
					'credits'     => $credits,
					'hint'        => self::text( 'hint' ),
					'sep'         => "\u{00a0}·\u{00a0}",
					'noCredit'    => __( 'No AI Credit', 'ecommerce-product-catalog' ),
					'lowHead'     => null === $remaining ? '' : sprintf( $admin->bulk_pdf_text( 'low_head', $remaining ), $remaining ),
					'lowBody'     => self::text( 'low_body' ),
					'buy'         => $admin->bulk_pdf_text( 'buy' ),
					'costChanged' => self::text( 'cost_changed' ),
					'running'     => self::text( 'running' ),
				),
			);
		}

		/**
		 * Builds the items of a check run: only the products whose PDF is read first (called by start_list_task()).
		 *
		 * @param IC_AI_Target $target    Target.
		 * @param int[]        $scope_ids Scope post IDs.
		 * @param int          $user_id   Task owner.
		 * @param array        $source    {expected_total, from_task}.
		 * @return array|WP_Error {ids, items, confirmed, check}, or ic_ai_bulk_check_nothing_to_read, or
		 *                        ic_ai_credit_cost_changed when the total is above the clicked one.
		 */
		public function task_items( $target, array $scope_ids, $user_id, array $source ) {
			$admin    = $this->admin();
			$with_pdf = array_flip( $admin->bulk_pdf_post_ids( $target->post_type() ) );
			$ids      = array();
			foreach ( $scope_ids as $post_id ) {
				if ( isset( $with_pdf[ absint( $post_id ) ] ) ) {
					$ids[] = absint( $post_id );
				}
			}
			$ids = array_values( array_unique( $ids ) );
			sort( $ids, SORT_NUMERIC );
			$limit     = self::limit( $target );
			$buckets   = array();
			$checkable = 0;
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				foreach ( IC_AI_Source_Document::bulk_buckets( $target, $chunk, $user_id, true ) as $post_id => $row ) {
					$buckets[ $post_id ] = $row;
					$checkable          += in_array( $row['bucket'], array( 'saved', 'read' ), true ) ? 1 : 0;
				}
				if ( $checkable >= $limit ) {
					break;
				}
			}
			$plan = self::plan( $target, $buckets, 0, $limit );
			$from = array();
			$meta = null;
			if ( ! empty( $source['from_task'] ) ) {
				$from_state = $admin->get_task_state( sanitize_key( (string) $source['from_task'] ) );
				$from_state = empty( $from_state ) ? array() : $admin->normalize_task_state( $from_state );
				if ( ! empty( $from_state ) && absint( $from_state['user_id'] ?? 0 ) === absint( $user_id ) && 'check' === $from_state['operation'] && $from_state['target_key'] === $target->key() ) {
					$from = $from_state['items'];
					$meta = $from_state['check'];
				}
			}
			$first     = array();
			$followers = array();
			$items     = array();
			$confirmed = 0;
			foreach ( $plan['to_read_ids'] as $post_id ) {
				if ( null !== $meta && ! isset( $from[ $post_id ] ) ) {
					continue;
				}
				$row  = $plan['rows'][ $post_id ];
				$cost = isset( $from[ $post_id ] ) ? max( $row['cost'], (int) $from[ $post_id ]['r'] ) : $row['cost'];

				$confirmed        += $cost;
				$items[ $post_id ] = $admin->normalize_task_item(
					array(
						'b'  => $row['bucket'],
						'x'  => $cost,
						'g'  => $row['group'],
						'h'  => $row['holder'],
						'fo' => $row['follower'],
					)
				);
				if ( $row['follower'] ) {
					$followers[] = $post_id;
				} else {
					$first[] = $post_id;
				}
			}
			if ( empty( $items ) ) {
				return new WP_Error( 'ic_ai_bulk_check_nothing_to_read', __( 'No items matched the AI enhance task.', 'ecommerce-product-catalog' ) );
			}
			if ( $confirmed > absint( $source['expected_total'] ?? 0 ) ) {
				$counts = $plan;
				unset( $counts['rows'], $counts['read_ids'], $counts['to_read_ids'], $counts['unusable_ids'] );
				$counts['usageLabel'] = $admin->credit_usage_text( null === $meta ? $plan['cost'] : $confirmed );
				$counts['credits']    = null === $meta ? $plan['cost'] : $confirmed;
				return new WP_Error( 'ic_ai_credit_cost_changed', self::text( 'cost_changed' ), array( 'check' => $counts ) );
			}
			$frozen = self::frozen_ids( $plan );
			return array(
				'ids'       => array_merge( $first, $followers ),
				'items'     => $items,
				'confirmed' => $confirmed,
				'check'     => self::normalize_meta(
					null === $meta ? array(
						'scope'     => substr( bin2hex( random_bytes( 6 ) ), 0, 12 ),
						'ids'       => $frozen,
						'count'     => $plan['checked'],
						'confirmed' => $confirmed,
					) : array_merge( array_diff_key( $meta, array( 'done' => 0 ) ), array( 'confirmed' => $confirmed ) )
				),
			);
		}

		/**
		 * Returns the product IDs a check run's results scope keeps, in ID order.
		 *
		 * Only the unusable IDs are capped (META_IDS_CAP): a read or paid product never falls off the results scope.
		 *
		 * @param array $plan Result of plan().
		 * @return int[]
		 */
		public static function frozen_ids( array $plan ) {
			$checked = array_merge( $plan['read_ids'], $plan['to_read_ids'] );
			$frozen  = array_merge( $checked, array_slice( $plan['unusable_ids'], 0, max( 0, self::META_IDS_CAP - count( $checked ) ) ) );
			sort( $frozen, SORT_NUMERIC );
			return $frozen;
		}

		/**
		 * Normalizes the check meta of a task state.
		 *
		 * @param mixed $meta Stored meta {scope, ids, count, confirmed, done}.
		 * @return array
		 */
		public static function normalize_meta( $meta ) {
			$meta = is_array( $meta ) ? $meta : array();
			// Not sliced here: task_items() caps only the unusable IDs (META_IDS_CAP), the checked ones stay within the limit.
			$ids = isset( $meta['ids'] ) && is_array( $meta['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', $meta['ids'] ) ) ) ) : array();
			$out = array(
				'v'         => 1,
				'scope'     => isset( $meta['scope'] ) && is_string( $meta['scope'] ) && preg_match( '/^[0-9a-f]{12}$/', $meta['scope'] ) ? $meta['scope'] : '',
				'ids'       => $ids,
				'count'     => absint( $meta['count'] ?? 0 ),
				'confirmed' => absint( $meta['confirmed'] ?? 0 ),
			);
			if ( isset( $meta['done'] ) && is_array( $meta['done'] ) ) {
				foreach ( array( 'review', 'nothing', 'nc', 'all', 'un_n' ) as $key ) {
					$out['done'][ $key ] = absint( $meta['done'][ $key ] ?? 0 );
				}
				$out['done']['un'] = array();
				foreach ( isset( $meta['done']['un'] ) && is_array( $meta['done']['un'] ) ? array_slice( $meta['done']['un'], 0, 5, true ) : array() as $post_id => $code ) {
					$out['done']['un'][ absint( $post_id ) ] = sanitize_key( (string) $code );
				}
			}
			return $out;
		}

		/**
		 * Starts reading the PDFs that aren't read yet, then the check (state C).
		 *
		 * The click is the permission to send the PDFs.
		 *
		 * @return void
		 */
		public function ajax_start() {
			check_ajax_referer( 'ic-ai-admin', 'nonce' );
			$target = $this->request_target();
			if ( ! current_user_can( $target->edit_capability() ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$admin       = $this->admin();
			$integration = $target->integration();
			$client      = $this->manager->client();
			$ready       = $client->bulk_readiness( $target );
			if ( is_wp_error( $ready ) ) {
				$payload         = $admin->enhancement_error_payload( $integration, $ready, $client->site_settings(), $target );
				$payload['code'] = $ready->get_error_code();
				wp_send_json_error( $payload, 409 );
			}
			$active = $admin->resolve_target_active_task( $target );
			if ( ! empty( $active ) ) {
				$this->send_locked( $active );
			}
			$mode      = isset( $_POST['mode'] ) && 'ids' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'ids' : 'query';
			$from_task = isset( $_POST['from_task'] ) && is_string( $_POST['from_task'] ) ? sanitize_key( wp_unslash( $_POST['from_task'] ) ) : '';
			$ids       = array();
			$query     = '';
			if ( 'ids' === $mode ) {
				$raw = isset( $_POST['ids'] ) && is_string( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
				$ids = $this->filter_ids( $target, array_slice( array_values( array_unique( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ) ) ) ), 0, self::MAX_SELECTION ) );
			} else {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw list query string is kept as is and sanitized per parameter by query_scope_post_ids().
				$query = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? substr( (string) wp_unslash( $_POST['query'] ), 0, 4000 ) : '';
			}
			if ( '' !== $from_task ) {
				// Summary actions: only products of the current user's own finished check.
				$from_state = $admin->get_task_state( $from_task );
				$from_state = empty( $from_state ) ? array() : $admin->normalize_task_state( $from_state );
				if ( empty( $from_state ) || absint( $from_state['user_id'] ?? 0 ) !== get_current_user_id() || $from_state['target_key'] !== $target->key() || 'check' !== $from_state['operation'] ) {
					wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
				}
				$mode = 'ids';
			}
			$task = $admin->start_list_task(
				$integration,
				'ids' === $mode ? 'selected' : 'query',
				$ids,
				true,
				$query,
				'check',
				$target,
				array(
					'expected_total' => isset( $_POST['expected_total'] ) ? absint( wp_unslash( $_POST['expected_total'] ) ) : 0,
					'from_task'      => $from_task,
				)
			);
			if ( is_wp_error( $task ) ) {
				$data = $task->get_error_data();
				if ( 'ic_ai_credit_cost_changed' === $task->get_error_code() ) {
					wp_send_json_error(
						array(
							'code'    => 'ic_ai_credit_cost_changed',
							'message' => self::text( 'cost_changed' ),
							'check'   => is_array( $data ) && isset( $data['check'] ) ? $data['check'] : array(),
						),
						409
					);
				}
				wp_send_json_error(
					array(
						'code'    => 'ic_ai_bulk_check_nothing_to_read' === $task->get_error_code() ? 'ic_ai_bulk_check_nothing_to_read' : 'ic_ai_no_items',
						'message' => $task->get_error_message(),
					),
					400
				);
			}
			if ( 'check' !== ( $task['operation'] ?? '' ) || empty( $task['check'] ) ) {
				$this->send_locked( $task );
			}
			$this->ensure_scope( $target, $task['check'] );
			wp_send_json_success( array( 'task' => $admin->task_summary( $task ) ) );
		}

		/**
		 * Answers that another run of the target is active (no new task, nothing sent).
		 *
		 * @param array $task Active task state.
		 * @return void
		 */
		private function send_locked( array $task ) {
			wp_send_json_error(
				array(
					'code'    => 'ic_ai_review_locked',
					'message' => __( 'AI bulk processing is active for this target.', 'ecommerce-product-catalog' ),
					'task'    => $this->admin()->task_summary( $task ),
				),
				409
			);
		}

		/**
		 * Stores a run's frozen scope for its owner (current user) when it's missing.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $meta   Normalized check meta.
		 * @return string Scope ID ('' without one).
		 */
		private function ensure_scope( $target, array $meta ) {
			if ( '' === $meta['scope'] || null !== $this->scope( $target, $meta['scope'] ) ) {
				return $meta['scope'];
			}
			$user   = get_current_user_id();
			$stored = get_user_option( self::SCOPES_OPTION, $user );
			$stored = is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
			array_unshift(
				$stored,
				array(
					'id'     => $meta['scope'],
					'target' => $target->key(),
					'mode'   => 'ids',
					'ids'    => $meta['ids'],
					'time'   => time(),
				)
			);
			update_user_option( $user, self::SCOPES_OPTION, wp_slash( array_slice( $stored, 0, self::MAX_SCOPES ) ) );
			return $meta['scope'];
		}

		/**
		 * Sends the reading of one queued product of a check run, as the task owner (queue loop phase 2).
		 *
		 * @param array        $state   Task state (changed in place: item, counters, pending job).
		 * @param int          $post_id Post ID.
		 * @param IC_AI_Target $target  Target.
		 * @return array {flow: next|pending|wait|refused|quota|unavailable, called, retry, message}.
		 */
		public function submit_item( array &$state, $post_id, $target ) {
			$post_id  = absint( $post_id );
			$out      = array(
				'flow'    => 'next',
				'called'  => false,
				'retry'   => 0,
				'message' => '',
			);
			$admin    = $this->admin();
			$owner    = absint( $state['user_id'] );
			$previous = get_current_user_id();
			if ( ! isset( $state['items'][ $post_id ] ) || 'q' !== $state['items'][ $post_id ]['s'] ) {
				return $out;
			}
			wp_set_current_user( $owner );
			try {
				if ( 'trash' === get_post_status( $post_id ) ) {
					$admin->skip_source_item( $state, $post_id );
					return $this->count_item( $state, 'skipped', $out );
				}
				if ( ! user_can( $owner, 'edit_post', $post_id ) ) {
					$state['items'][ $post_id ]['s'] = 'k';
					$state['items'][ $post_id ]['e'] = 'forbidden';
					$admin->release_reading( $state, $post_id );
					return $this->count_item( $state, 'skipped', $out );
				}
				$ready = $this->manager->client()->enhancement_readiness( $target );
				if ( is_wp_error( $ready ) || ! self::available( $target ) ) {
					$out['flow']    = 'unavailable';
					$out['message'] = is_wp_error( $ready ) ? $ready->get_error_message() : __( 'AI target is no longer available.', 'ecommerce-product-catalog' );
					return $out;
				}
				$now = IC_AI_Source_Document::bulk_buckets( $target, array( $post_id ), $owner, true );
				$row = isset( $now[ $post_id ] ) ? $now[ $post_id ] : array( 'bucket' => 'none' );
				if ( 'none' === $row['bucket'] ) {
					// The PDF was removed or the owner can no longer upload files.
					$admin->skip_source_item( $state, $post_id );
					return $this->count_item( $state, 'skipped', $out );
				}
				if ( 'unusable' === $row['bucket'] ) {
					return $this->fail_item( $state, $post_id, (string) $row['reason'], 0, $out );
				}
				if ( 'saved' === $row['bucket'] && ! empty( $row['local'] ) ) {
					// Already read meanwhile (or by the tick that lost its lock): nothing to send.
					$state['items'][ $post_id ]['s'] = 'd';
					$state['items'][ $post_id ]['c'] = 0;
					return $this->count_item( $state, 'previewed', $out );
				}
				$item      = $state['items'][ $post_id ];
				$confirmed = (int) $item['x'];
				if ( ! empty( $item['h'] ) && ( 'read' !== $row['bucket'] || (string) $row['group'] !== $item['g'] ) ) {
					// The PDF or the fields changed: the reading goes on to the next product with the old PDF.
					$admin->release_reading( $state, $post_id );
					$item = $state['items'][ $post_id ];
				}
				if ( $admin->group_reading_pending( $state, $post_id ) ) {
					$out['flow']  = 'wait';
					$out['retry'] = 5;
					return $out;
				}
				$required = IC_AI_Source_Document::check_credits( $target, $post_id );
				if ( $required > (int) $item['x'] ) {
					return $this->wait_item( $state, $post_id, $required, $out, $confirmed );
				}
				$values   = IC_AI_Source_Document::stored_values( $target, $post_id );
				$prepared = IC_AI_Source_Document::prepare_check( $target, $post_id, (int) $item['x'], $values, $values );
				if ( is_wp_error( $prepared ) ) {
					return array_merge( $out, $this->apply_result( $state, $post_id, $prepared, false, $target, $values, '' ) );
				}
				if ( 'extract' === $prepared['operation'] ) {
					IC_AI_Source_Document::record_consent( $post_id, $owner );
				}
				$result        = $this->manager->client()->request_source_check(
					$target,
					array(
						'context' => $prepared['context'],
						'file'    => $prepared['file'],
					)
				);
				$out['called'] = true;
				return array_merge( $out, $this->apply_result( $state, $post_id, $result, false, $target, $values, $prepared['operation'] ) );
			} finally {
				wp_set_current_user( $previous );
			}
		}

		/**
		 * Polls the job of one pending product of a check run, as the task owner (queue loop phase 1).
		 *
		 * @param array        $state   Task state (changed in place).
		 * @param int          $post_id Post ID.
		 * @param string       $job_id  Job ID.
		 * @param IC_AI_Target $target  Target.
		 * @return array {flow: pending|done, retry}.
		 */
		public function poll_item( array &$state, $post_id, $job_id, $target ) {
			$post_id  = absint( $post_id );
			$admin    = $this->admin();
			$owner    = absint( $state['user_id'] );
			$previous = get_current_user_id();
			wp_set_current_user( $owner );
			try {
				$result = '' === (string) $job_id ? new WP_Error( 'ic_ai_source_check_failed', '' ) : $this->manager->client()->request_source_check( $target, array(), (string) $job_id );
				$job    = $this->pending_job( $result );
				if ( null !== $job ) {
					$state['items'][ $post_id ]['s'] = 'p';
					return array(
						'flow'  => 'pending',
						'retry' => $job[1],
					);
				}
				$post = get_post( $post_id );
				if ( ! $post instanceof WP_Post || $post->post_type !== $target->post_type() || 'trash' === $post->post_status ) {
					// Deleted or trashed while read: the job's charge is kept, nothing is stored.
					$admin->skip_source_item( $state, $post_id, is_array( $result ) ? $result : null );
					$this->count_item( $state, 'skipped', array() );
				} elseif ( ! user_can( $owner, 'edit_post', $post_id ) ) {
					$credits                         = is_array( $result ) && isset( $result['source']['credits'] ) && is_array( $result['source']['credits'] ) ? $result['source']['credits'] : array();
					$state['items'][ $post_id ]['s'] = 'k';
					$state['items'][ $post_id ]['e'] = 'forbidden';
					$state['items'][ $post_id ]['c'] = absint( $credits['charged'] ?? 0 );
					if ( 0 === absint( $credits['components']['source_analysis'] ?? 0 ) ) {
						$admin->release_reading( $state, $post_id );
					}
					$this->count_item( $state, 'skipped', array() );
				} else {
					$step = $this->apply_result( $state, $post_id, $result, true, $target, null, '' );
					if ( 'pending' === $step['flow'] ) {
						return $step;
					}
				}
				return array(
					'flow'  => 'done',
					'retry' => 0,
				);
			} finally {
				wp_set_current_user( $previous );
			}
		}

		/**
		 * Returns [job ID, poll delay] of an accepted-but-pending answer, or null.
		 *
		 * @param mixed $result Request result.
		 * @return array|null
		 */
		private function pending_job( $result ) {
			if ( ! is_wp_error( $result ) ) {
				return null;
			}
			$admin = $this->admin();
			$data  = $result->get_error_data();
			$body  = is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
			if ( 'ic_ai_job_pending' === $result->get_error_code() && isset( $body['job_id'] ) && is_scalar( $body['job_id'] ) && '' !== (string) $body['job_id'] ) {
				return array( sanitize_text_field( (string) $body['job_id'] ), max( 2, absint( $body['poll_after'] ?? 5 ) ) );
			}
			if ( $admin->is_queueable_error( $result ) && '' !== $admin->queueable_job_id( $result ) ) {
				return array( $admin->queueable_job_id( $result ), max( 1, $admin->queueable_poll_after( $result ) ) );
			}
			return null;
		}

		/**
		 * Records the answer of one reading (exits 9 to 12, 14, 18 to 20 of the loop).
		 *
		 * @param array          $state     Task state (changed in place).
		 * @param int            $post_id   Post ID.
		 * @param array|WP_Error $result    Request or poll result.
		 * @param bool           $poll      Whether it was a poll.
		 * @param IC_AI_Target   $target    Target.
		 * @param array|null     $values    Stored values sent with the request, null to read them now.
		 * @param string         $operation Sent operation.
		 * @return array {flow, retry, message}.
		 */
		private function apply_result( array &$state, $post_id, $result, $poll, $target, $values, $operation ) {
			$admin = $this->admin();
			$out   = array(
				'flow'    => 'next',
				'retry'   => 0,
				'message' => '',
			);
			$job   = $this->pending_job( $result );
			if ( ! $this->is_refusal( $result, $poll, $job ) && 'check_paused' === $state['notice_code'] ) {
				// Any answer but a refusal ends the pause line (pending, read, failed, waiting).
				$state['notice']      = '';
				$state['notice_code'] = '';
			}
			if ( null !== $job ) {
				$state['items'][ $post_id ]['s']   = 'p';
				$state['pending_jobs'][ $post_id ] = $job[0];
				$state['submit_not_before']        = 0;
				return array_merge(
					$out,
					array(
						'flow'  => 'pending',
						'retry' => $job[1],
					)
				);
			}
			if ( is_wp_error( $result ) ) {
				$code = $admin->source_error_code( $result );
				$code = '' !== $code ? $code : sanitize_key( (string) $result->get_error_code() );
				$data = $result->get_error_data();
				$data = is_array( $data ) ? $data : array();
				$body = isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
				if ( in_array( $code, array( 'ic_ai_source_check_rate_limited', 'ic_ai_source_rate_limited' ), true ) || $admin->is_queueable_error( $result ) ) {
					// Refused for now (free-check budget or queue): the product waits; the run pauses.
					$retry = isset( $body['retry_after_ms'] ) ? (int) ceil( absint( $body['retry_after_ms'] ) / 1000 ) : absint( $body['retry_after'] ?? 0 );
					$retry = max( 5, $retry );
					if ( $poll ) {
						return array_merge(
							$out,
							array(
								'flow'  => 'pending',
								'retry' => $retry,
							)
						);
					}
					$state['submit_not_before'] = time() + $retry;
					if ( ! $admin->is_queueable_error( $result ) ) {
						// The minutes are worked out from submit_not_before each time the status is shown (task_fields()).
						$state['notice']      = self::paused_text( $state['submit_not_before'] );
						$state['notice_code'] = 'check_paused';
					}
					return array_merge(
						$out,
						array(
							'flow'  => 'refused',
							'retry' => $retry,
						)
					);
				}
				if ( ! $poll && ( 'ic_ai_quota_insufficient' === $code || $admin->is_quota_blocked_error( $result ) ) ) {
					$out['flow']    = 'quota';
					$out['message'] = $result->get_error_message();
					return $out;
				}
				if ( in_array( $code, array( 'ic_ai_credit_cost_changed', 'ic_ai_source_extract_required' ), true ) ) {
					$required = isset( $data['required'] ) ? absint( $data['required'] ) : absint( $body['required'] ?? 0 );
					return $this->wait_item( $state, $post_id, $required, $out );
				}
				if ( in_array( $code, self::reason_codes(), true ) ) {
					// Side effects only: a read refusal is kept, a stale entry removed.
					$admin->source_request_error( $target, $post_id, $result, (int) $state['items'][ $post_id ]['x'] );
					return $this->fail_item( $state, $post_id, $code, 0, $out );
				}
				$state['items'][ $post_id ]['m'] = substr( sanitize_text_field( (string) $result->get_error_message() ), 0, 200 );
				return $this->fail_item( $state, $post_id, '' !== $code ? $code : 'ic_ai_source_check_failed', 0, $out );
			}
			if ( ! is_array( $result ) || ! isset( $result['source'] ) || ! is_array( $result['source'] ) ) {
				return $this->fail_item( $state, $post_id, 'ic_ai_source_check_failed', 0, $out );
			}
			$values    = is_array( $values ) ? $values : IC_AI_Source_Document::stored_values( $target, $post_id );
			$operation = isset( $result['operation'] ) && in_array( $result['operation'], array( 'classify', 'extract' ), true ) ? $result['operation'] : ( '' !== $operation ? $operation : 'extract' );
			$credits   = isset( $result['source']['credits'] ) && is_array( $result['source']['credits'] ) ? $result['source']['credits'] : array();
			$charged   = isset( $credits['charged'] ) ? absint( $credits['charged'] ) : (int) $state['items'][ $post_id ]['x'];
			$stored    = IC_AI_Source_Document::store_result( $target, $post_id, $result['source'], IC_AI_Source_Schema::product_identity( $target, $post_id, $values ), IC_AI_Source_Document::current_values( $target, $post_id, $values ), $operation );
			if ( ! $stored ) {
				return $this->fail_item( $state, $post_id, 'ic_ai_source_store_failed', $charged, $out );
			}
			$state['items'][ $post_id ]['s'] = 'd';
			$state['items'][ $post_id ]['c'] = $charged;
			if ( ! empty( $state['items'][ $post_id ]['h'] ) && isset( $credits['components'] ) && is_array( $credits['components'] ) && 0 === absint( $credits['components']['source_analysis'] ?? 0 ) ) {
				$admin->release_reading( $state, $post_id );
			}
			return $this->count_item( $state, 'previewed', $out );
		}

		/**
		 * Whether an answer is a refusal for now (free-check budget or queue) that pauses the run.
		 *
		 * @param mixed      $result Client result.
		 * @param bool       $poll   Whether it answers a poll.
		 * @param array|null $job    Pending job of the answer.
		 * @return bool
		 */
		private function is_refusal( $result, $poll, $job ) {
			if ( $poll || null !== $job || ! is_wp_error( $result ) ) {
				return false;
			}
			$admin = $this->admin();
			$code  = $admin->source_error_code( $result );
			$code  = '' !== $code ? $code : sanitize_key( (string) $result->get_error_code() );
			return in_array( $code, array( 'ic_ai_source_check_rate_limited', 'ic_ai_source_rate_limited' ), true ) || $admin->is_queueable_error( $result );
		}

		/**
		 * Returns the pause line (W21) for the time left until submit_not_before.
		 *
		 * @param int $until Unix time the run continues.
		 * @return string Empty when the time has passed.
		 */
		private static function paused_text( $until ) {
			$left = absint( $until ) - time();
			if ( $left <= 0 ) {
				return '';
			}
			$minutes = max( 1, (int) ceil( $left / 60 ) );
			return sprintf( self::text( 'paused', $minutes ), $minutes );
		}

		/**
		 * Returns the codes of a PDF that can't be read or used (named with their reason, never retried).
		 *
		 * @return string[]
		 */
		private static function reason_codes() {
			return array_merge( IC_AI_Source_Document::READ_ERROR_CODES, array( 'ic_ai_source_file_missing', 'ic_ai_source_attachment_invalid', 'ic_ai_source_attachment_forbidden', 'ic_ai_source_not_pdf', 'ic_ai_source_type_mismatch', 'ic_ai_source_too_large', 'ic_ai_source_body_too_large' ) );
		}

		/**
		 * Ends a product as failed and hands its reading on.
		 *
		 * @param array  $state   Task state (changed in place).
		 * @param int    $post_id Post ID.
		 * @param string $code    Error code.
		 * @param int    $charged Credits charged.
		 * @param array  $out     Result to return.
		 * @return array
		 */
		private function fail_item( array &$state, $post_id, $code, $charged, array $out ) {
			$state['items'][ $post_id ]['s'] = 'f';
			$state['items'][ $post_id ]['e'] = sanitize_key( (string) $code );
			$state['items'][ $post_id ]['c'] = absint( $charged );
			$this->admin()->release_reading( $state, $post_id );
			return $this->count_item( $state, 'failed', $out );
		}

		/**
		 * Lets a product wait for the user's decision because its reading now costs more.
		 *
		 * @param array    $state     Task state (changed in place).
		 * @param int      $post_id   Post ID.
		 * @param int      $required  Credits it now needs.
		 * @param array    $out       Result to return.
		 * @param int|null $confirmed Credits the user confirmed for it (before a release moved its reading on), null for its current amount.
		 * @return array
		 */
		private function wait_item( array &$state, $post_id, $required, array $out, $confirmed = null ) {
			$state['items'][ $post_id ]['o'] = null === $confirmed ? (int) $state['items'][ $post_id ]['x'] : absint( $confirmed );
			$state['items'][ $post_id ]['s'] = 'w';
			$state['items'][ $post_id ]['r'] = max( absint( $required ), (int) IC_AI_Source_Document::credit_costs()['source_analysis'] );
			$state['items'][ $post_id ]['c'] = 0;
			$this->admin()->release_reading( $state, $post_id );
			return $this->count_item( $state, 'waiting', $out );
		}

		/**
		 * Adds one finished product to the run's counters.
		 *
		 * @param array  $state   Task state (changed in place).
		 * @param string $counter previewed|skipped|failed|waiting.
		 * @param array  $out     Result to return.
		 * @return array
		 */
		private function count_item( array &$state, $counter, array $out ) {
			$state[ $counter ]  = absint( $state[ $counter ] ?? 0 ) + 1;
			$state['processed'] = absint( $state['processed'] ) + 1;
			return $out;
		}

		/**
		 * Counts the results of a finished check run once, as its owner, and stores them with the run.
		 *
		 * The same results() as the results page of the run's scope, so both agree at that moment.
		 *
		 * @param array $state Task state (changed in place).
		 * @return void
		 */
		public function finish( array &$state ) {
			$meta     = self::normalize_meta( $state['check'] ?? array() );
			$target   = $this->manager->target( (string) $state['target_key'] );
			$done     = array(
				'review'  => 0,
				'nothing' => 0,
				'nc'      => 0,
				'all'     => 0,
			);
			$previous = get_current_user_id();
			wp_set_current_user( absint( $state['user_id'] ) );
			try {
				if ( $target instanceof IC_AI_Target && self::available( $target ) && ! empty( $meta['ids'] ) ) {
					$results = $this->results(
						$target,
						array(
							'mode' => 'ids',
							'ids'  => $meta['ids'],
						)
					);
					// To review and nothing to change are the results page's totals; "checked" counts only compared
					// products and those whose PDF is for another product or covers several. Unusable, failed,
					// waiting and unread products are named in the other boxes instead.
					$done = array(
						'review'  => $results['counts']['review'],
						'nothing' => $results['counts']['nothing'],
						'nc'      => 0,
						'all'     => $results['counts']['all'],
						'un'      => array(),
						'un_n'    => 0,
					);
					foreach ( $results['views']['notcompared'] as $post_id ) {
						$reason      = $results['products'][ $post_id ]['reason'];
						$done['nc'] += in_array( $reason, array( 'mismatch', 'ambiguous' ), true ) ? 1 : 0;
						// PDFs that can't be used are named in the red box; a product that failed in the run is named there already.
						if ( 'unusable' === $reason && ! isset( $state['items'][ $post_id ] ) ) {
							++$done['un_n'];
							if ( count( $done['un'] ) < 5 ) {
								$done['un'][ $post_id ] = (string) ( $results['products'][ $post_id ]['code'] ?? '' );
							}
						}
					}
				}
			} finally {
				wp_set_current_user( $previous );
			}
			$meta['done']   = $done;
			$state['check'] = $meta;
		}

		/**
		 * Returns the check run's keys of the task summary.
		 *
		 * @param array  $state  Normalized task state.
		 * @param string $status Displayed status.
		 * @return array
		 */
		public function task_fields( array $state, $status ) {
			$target = $this->manager->target( (string) $state['target_key'] );
			if ( ! $target instanceof IC_AI_Target || empty( $state['check'] ) ) {
				return array();
			}
			$out = array(
				'checkLabel' => $this->button_label( $target->integration(), (int) $state['check']['count'] ),
				'checkUsage' => $this->admin()->credit_usage_text( $state['confirmed_total'] ),
			);
			if ( 'check_paused' === $state['notice_code'] ) {
				$out['notice'] = self::paused_text( $state['submit_not_before'] );
			}
			if ( in_array( $status, array( 'completed', 'failed', 'stopped' ), true ) ) {
				$out['autoReload']    = true;
				$out['reloadDelayMs'] = 1200;
				if ( absint( $state['user_id'] ) === get_current_user_id() ) {
					$out['checkSummaryHtml'] = $this->summary_html( $state );
				}
			}
			return $out;
		}

		/**
		 * Returns the finished check summary (state D) for its owner, with the counts stored at its end.
		 *
		 * @param array $state Normalized task state.
		 * @return string
		 */
		public function summary_html( array $state ) {
			$target = $this->manager->target( (string) $state['target_key'] );
			if ( ! $target instanceof IC_AI_Target || 'check' !== $state['operation'] || empty( $state['check'] ) || empty( $state['id'] ) || absint( $state['user_id'] ) !== get_current_user_id() || ! in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) ) {
				return '';
			}
			$admin   = $this->admin();
			$task_id = sanitize_key( $state['id'] );
			$meta    = $state['check'];
			$done    = isset( $meta['done'] ) ? $meta['done'] : null;
			$count   = static function ( $number ) {
				return '<b>' . esc_html( number_format_i18n( (int) $number ) ) . '</b>';
			};
			$head    = static function ( $type, $icon, $text ) {
				return '<div class="ic-ai-source-msg ic-ai-source-msg-' . $type . '"><p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">' . $icon . '</span>' . esc_html( $text ) . '</p>';
			};
			$usage   = function ( $credits ) use ( $admin ) {
				return '<span class="ic-ai-credit-usage">' . $admin->credit_usage_icon() . esc_html( $admin->credit_usage_text( $credits ) ) . '</span>';
			};
			$reading = (int) IC_AI_Source_Document::credit_costs()['source_analysis'];
			$codes   = self::reason_codes();
			$credits = 0;
			$failed  = array();
			$retry   = array();
			$waiting = array();
			$more    = array();
			$unread  = 0;
			foreach ( array_map( 'absint', (array) $state['ids'] ) as $post_id ) {
				if ( ! isset( $state['items'][ $post_id ] ) ) {
					continue;
				}
				$item     = $state['items'][ $post_id ];
				$credits += (int) $item['c'];
				if ( in_array( $item['s'], array( 'f', 'k' ), true ) ) {
					$known    = in_array( $item['e'], $codes, true );
					$failed[] = array( $post_id, 'k' === $item['s'] ? $admin->bulk_pdf_text( 'failed_forbidden' ) : ( $known ? $admin->bulk_pdf_reason( $item['e'] ) : $admin->bulk_pdf_text( 'failed_service' ) ), 0 === (int) $item['c'] );
					if ( 'f' === $item['s'] && ! $known && 'ic_ai_source_store_failed' !== $item['e'] ) {
						$retry[] = $post_id;
					}
				} elseif ( 'w' === $item['s'] ) {
					$waiting[ $post_id ] = max( (int) $item['r'], $reading );
					$more[ $post_id ]    = max( 1, $waiting[ $post_id ] - (int) $item['o'] );
				} elseif ( in_array( $item['s'], array( 'q', 'p' ), true ) ) {
					++$unread;
				}
			}
			$scope   = $this->ensure_scope( $target, $meta );
			$results = null !== $done && $done['all'] > 0 && '' !== $scope ? '<div class="ic-ai-run-summary-actions"><a class="button button-primary ic-ai-check-results" href="' . esc_url( self::page_url( $target->integration(), $scope ) ) . '">' . esc_html( self::text( 'results' ) ) . '</a></div>' : '';
			$tail    = '<p>' . esc_html( sprintf( $admin->bulk_pdf_text( 'credits_used', $credits ), $credits ) ) . ' <a href="#" class="ic-ai-summary-dismiss">' . esc_html( $admin->bulk_pdf_text( 'dismiss' ) ) . '</a></p>' . $results;
			$boxes   = array();
			$checked = null === $done ? 0 : $done['review'] + $done['nothing'] + $done['nc'];
			if ( $checked > 0 ) {
				$lines = array();
				foreach ( array(
					'review'  => 'done_review',
					'nothing' => 'done_nothing',
					'nc'      => 'done_nc',
				) as $key => $text ) {
					if ( $done[ $key ] > 0 ) {
						$lines[] = sprintf( esc_html( self::text( $text ) ), $count( $done[ $key ] ) );
					}
				}
				$boxes[] = $head( 'ok', '&#10003;', sprintf( self::text( 'done_head', $checked ), $checked ) ) . '<ul><li>' . implode( '</li><li>', $lines ) . '</li></ul>' . $tail . '</div>';
				$tail    = '';
			}
			$failed_n = count( $failed );
			if ( null !== $done ) {
				// PDFs that couldn't be used: named with their reason, never charged.
				foreach ( $done['un'] as $post_id => $code ) {
					$failed[] = array( $post_id, $admin->bulk_pdf_reason( $code ), true );
				}
				$failed_n += $done['un_n'];
			}
			if ( ! empty( $failed ) ) {
				$items = array();
				foreach ( array_slice( $failed, 0, 5 ) as $row ) {
					$items[] = esc_html( sprintf( $admin->bulk_pdf_text( 'failed_item' ), wp_strip_all_tags( get_the_title( $row[0] ) ), $row[1] ) . ( $row[2] ? ' ' . $admin->bulk_pdf_text( 'failed_free' ) : '' ) );
				}
				$list = 1 === $failed_n ? '<p>' . $items[0] . '</p>' : '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>';
				if ( $failed_n > count( $items ) ) {
					$list .= '<p>' . esc_html( sprintf( $admin->bulk_pdf_text( 'failed_more' ), $failed_n - count( $items ) ) ) . '</p>';
				}
				$actions = '';
				if ( ! empty( $retry ) ) {
					$again   = self::plan( $target, IC_AI_Source_Document::bulk_buckets( $target, $retry, 0, true ), 0, count( $retry ) )['cost'];
					$actions = '<div class="ic-ai-run-summary-actions"><button type="button" class="button button-secondary ic-ai-check-retry" data-ids="' . esc_attr( implode( ',', $retry ) ) . '" data-credits="' . esc_attr( (string) (int) $again ) . '" data-from-task="' . esc_attr( $task_id ) . '">' . esc_html( $admin->bulk_pdf_text( 'try_again' ) ) . '</button> ' . $usage( $again ) . '</div>';
				}
				$boxes[] = $head( 'error', '!', sprintf( self::text( 'failed_read', $failed_n ), $failed_n ) ) . $list . $actions . $tail . '</div>';
				$tail    = '';
			}
			if ( ! empty( $waiting ) ) {
				$number  = count( $waiting );
				$total   = array_sum( $waiting );
				$extra   = max( $more );
				$names   = array();
				$boxes[] = $head( 'warning', '!', sprintf( $admin->bulk_pdf_text( 'wait_head', $number ), $number ) )
					. '<p>' . esc_html( sprintf( $admin->bulk_pdf_text( 'wait_body', $number ), sprintf( $admin->bulk_pdf_text( 'cost', $extra ), $extra ) ) ) . '</p>';
				foreach ( array_keys( $waiting ) as $post_id ) {
					$names[] = wp_strip_all_tags( get_the_title( $post_id ) );
				}
				$boxes[ count( $boxes ) - 1 ] .= '<p>' . esc_html( implode( ', ', $names ) ) . '</p><div class="ic-ai-run-summary-actions"><button type="button" class="button button-primary ic-ai-check-read-waiting" data-ids="' . esc_attr( implode( ',', array_keys( $waiting ) ) ) . '" data-credits="' . esc_attr( (string) $total ) . '" data-from-task="' . esc_attr( $task_id ) . '">' . esc_html( self::text( 'read_waiting', $number ) ) . '</button> ' . $usage( $total ) . '</div>' . $tail . '</div>';
				$tail                          = '';
			}
			$quota = 'ic_ai_quota_blocked' === $state['terminal_code'];
			if ( $unread > 0 && ( 'stopped' === $state['status'] || $quota ) ) {
				$buy     = $quota && $admin->can_manage_target_settings( $target ) ? ' <a href="' . esc_url( $admin->billing_settings_url( $target->integration(), 'enhancements' ) ) . '">' . esc_html( $admin->bulk_pdf_text( 'buy' ) ) . '</a>' : '';
				$boxes[] = $head( 'warning', '!', sprintf( self::text( $quota ? 'not_quota' : 'not_stopped', $unread ), $unread ) ) . ( '' !== $buy ? '<p>' . $buy . '</p>' : '' ) . $tail . '</div>';
				$tail    = '';
			} elseif ( 'ic_ai_check_unavailable' === $state['terminal_code'] && '' !== (string) $state['last_error'] ) {
				$boxes[] = $head( 'warning', '!', (string) $state['last_error'] ) . $tail . '</div>';
				$tail    = '';
			}
			if ( empty( $boxes ) ) {
				$boxes[] = '<div class="ic-ai-source-msg ic-ai-source-msg-info">' . $tail . '</div>';
			}
			return '<div class="ic-ai-run-summary ic-ai-check-summary" data-task-id="' . esc_attr( $task_id ) . '">' . implode( '', $boxes ) . '</div>';
		}

		/**
		 * Returns the results page script config.
		 *
		 * @param IC_AI_Integration $integration Integration.
		 * @return array
		 */
		public function client_config( $integration ) {
			$target = $integration->target( 'post' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
			$scope   = isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : '';
			$changes = array();
			for ( $count = 0; $count <= 200; $count++ ) {
				$changes[ (string) $count ] = sprintf( self::text( 'changes', $count ), $count );
			}
			$products = array();
			for ( $count = 0; $count <= self::PER_PAGE; $count++ ) {
				$products[ (string) $count ] = sprintf( self::text( 'products', $count ), $count );
			}
			return array(
				'scope'     => $scope,
				'targetKey' => $target instanceof IC_AI_Target ? $target->key() : '',
				'feedback'  => 1,
				'strings'   => array(
					'apply'    => self::text( 'apply' ),
					'changes'  => $changes,
					'products' => $products,
					'tick'     => self::text( 'tick' ),
					'untick'   => self::text( 'untick' ),
				),
			);
		}

		/**
		 * Returns the results page URL after an action, keeping the posted view, field and page.
		 *
		 * @param IC_AI_Target $target   Target.
		 * @param string       $scope_id Scope ID.
		 * @param array        $args     Extra query args.
		 * @return string
		 */
		private function return_url( $target, $scope_id, array $args ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first.
			$view  = isset( $_POST['view'] ) && is_string( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
			$field = isset( $_POST['field'] ) && is_string( $_POST['field'] ) ? sanitize_text_field( wp_unslash( $_POST['field'] ) ) : '';
			$paged = isset( $_POST['paged'] ) ? absint( wp_unslash( $_POST['paged'] ) ) : 0;
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$keep = array_filter(
				array(
					'view'  => in_array( $view, array( 'review', 'notcompared', 'nothing', 'all' ), true ) ? $view : '',
					'field' => $field,
					'paged' => $paged > 1 ? $paged : '',
				)
			);
			return self::page_url( $target->integration(), $scope_id, array_merge( $keep, $args ) );
		}

		/**
		 * Returns the posted scope of the current user, or answers 400.
		 *
		 * @param IC_AI_Target $target Target.
		 * @return array
		 */
		private function request_scope( $target ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first.
			$scope_id = isset( $_POST['scope'] ) && is_string( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
			$scope    = $this->scope( $target, $scope_id );
			if ( null === $scope ) {
				wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
			}
			return $scope;
		}

		/**
		 * Returns the stored per-target state of the current user {batch, notes, undone}.
		 *
		 * @param IC_AI_Target $target Target.
		 * @return array
		 */
		private function user_state( $target ) {
			$stored = get_user_option( self::UNDO_OPTION, get_current_user_id() );
			$state  = is_array( $stored ) && isset( $stored[ $target->key() ] ) && is_array( $stored[ $target->key() ] ) ? $stored[ $target->key() ] : array();
			return array_merge(
				array(
					'batch'  => null,
					'notes'  => null,
					'undone' => null,
				),
				$state
			);
		}

		/**
		 * Stores the per-target state of the current user (never autoloaded: a user option).
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $state  State.
		 * @return void
		 */
		private function save_user_state( $target, array $state ) {
			$user                     = get_current_user_id();
			$stored                   = get_user_option( self::UNDO_OPTION, $user );
			$stored                   = is_array( $stored ) ? $stored : array();
			$stored[ $target->key() ] = $state;
			// User meta is unslashed on write: slash it so stored values stay byte-exact.
			update_user_option( $user, self::UNDO_OPTION, wp_slash( $stored ) );
		}

		/**
		 * Applies the ticked rows of one results page (0 credits, at most PER_PAGE products).
		 *
		 * @return void
		 */
		public function ajax_apply() {
			check_ajax_referer( 'ic-ai-admin', 'nonce' );
			$target = $this->request_target();
			$admin  = $this->admin();
			$admin->reject_locked_review_action( $target );
			if ( ! current_user_can( $target->edit_capability() ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$scope = $this->request_scope( $target );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The JSON is decoded first and every value is sanitized per key below.
			$json  = isset( $_POST['items'] ) && is_string( $_POST['items'] ) ? (string) wp_unslash( $_POST['items'] ) : '';
			$items = strlen( $json ) <= 204800 ? json_decode( $json, true ) : null;
			if ( ! is_array( $items ) || empty( $items ) || count( $items ) > self::PER_PAGE || array_values( $items ) !== $items ) {
				wp_send_json_error( array( 'message' => __( 'Select at least one suggested change to apply.', 'ecommerce-product-catalog' ) ), 400 );
			}
			$products = array();
			$batch    = array();
			$lines    = array();
			$skipped  = array();
			$failed   = array();
			$changes  = 0;
			foreach ( $items as $item ) {
				$item = $this->sanitize_item( $item );
				if ( null === $item || get_post_type( $item['id'] ) !== $target->post_type() ) {
					continue;
				}
				$post_id                       = $item['id'];
				$title                         = (string) get_the_title( $post_id );
				$state                         = $this->apply_product( $target, $item );
				$result                        = $state['result'];
				$products[ (string) $post_id ] = array(
					'state'        => $state['state'],
					'skipped_keys' => isset( $result['skipped_keys'] ) ? array_values( $result['skipped_keys'] ) : array(),
				);
				if ( in_array( $state['state'], array( 'forbidden', 'unavailable' ), true ) ) {
					$failed[] = array( $title, $admin->bulk_pdf_text( 'failed_forbidden' ) );
					continue;
				}
				if ( 'stale' === $state['state'] ) {
					$failed[] = array( $title, self::text( 'failed_stale' ) );
					continue;
				}
				if ( 'empty' === $state['state'] ) {
					continue;
				}
				if ( ! empty( $result['written'] ) ) {
					$parts = array();
					foreach ( $result['written'] as $value ) {
						$old     = isset( $value['old'] ) && is_scalar( $value['old'] ) && '' !== (string) $value['old'] ? (string) $value['old'] : __( 'empty', 'ecommerce-product-catalog' );
						$unit    = isset( $value['unit'] ) && is_scalar( $value['unit'] ) ? (string) $value['unit'] : '';
						$new     = (string) $value['value'] . ( '' !== $unit ? ' ' . $unit : '' );
						$parts[] = sprintf( self::text( 'change' ), $value['label'], $old, $new );
						++$changes;
					}
					$lines[] = sprintf( $admin->bulk_pdf_text( 'failed_item' ), $title, implode( $admin->source_list_separator(), $parts ) );
					$batch[] = array(
						'post_id' => $post_id,
						'title'   => $title,
						'fields'  => $result['undo'],
					);
				}
				if ( ! empty( $result['skipped'] ) ) {
					$skipped[] = array( $title, array_values( $result['skipped'] ) );
				}
				if ( 'error' === $state['state'] && $result['error'] instanceof WP_Error ) {
					$failed[] = array( $title, rtrim( $result['error']->get_error_message(), '.' ) );
				}
			}
			$id         = substr( bin2hex( random_bytes( 6 ) ), 0, 12 );
			$user_state = $this->user_state( $target );
			if ( $changes > 0 ) {
				$entry = array(
					'id'       => $id,
					'scope'    => $scope['id'],
					'time'     => time(),
					'changes'  => $changes,
					'products' => count( $batch ),
					'lines'    => $lines,
					'items'    => $batch,
					'too_big'  => false,
				);
				if ( strlen( maybe_serialize( $entry ) ) > self::MAX_UNDO_BYTES ) {
					// Too large to keep for an undo: the audit rows of each product still record every change.
					$entry['items']   = array();
					$entry['too_big'] = true;
					$entry['lines']   = array_slice( $lines, 0, 5 );
				}
				$user_state['batch'] = $entry;
			}
			$user_state['notes']  = array(
				'id'      => $id,
				'skipped' => $skipped,
				'failed'  => $failed,
			);
			$user_state['undone'] = null;
			$this->save_user_state( $target, $user_state );
			wp_send_json_success(
				array(
					'url'      => $this->return_url( $target, $scope['id'], array( 'applied' => $id ) ),
					'batch'    => $changes > 0 ? $id : '',
					'products' => $products,
				)
			);
		}

		/**
		 * Sanitizes one posted product of an apply request.
		 *
		 * @param mixed $item Decoded item.
		 * @return array|null {id, basis, replace, fill, choice, shown}.
		 */
		private function sanitize_item( $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) || ! is_scalar( $item['id'] ) ) {
				return null;
			}
			$list = static function ( $values ) {
				$values = is_array( $values ) ? array_filter( $values, 'is_string' ) : array();
				return array_values( array_unique( array_map( 'sanitize_text_field', $values ) ) );
			};
			$out  = array(
				'id'      => absint( $item['id'] ),
				'basis'   => isset( $item['basis'] ) && is_string( $item['basis'] ) ? sanitize_text_field( $item['basis'] ) : '',
				'replace' => $list( isset( $item['replace'] ) ? $item['replace'] : array() ),
				'fill'    => $list( isset( $item['fill'] ) ? $item['fill'] : array() ),
				'choice'  => array(),
				'shown'   => array(),
			);
			foreach ( isset( $item['choice'] ) && is_array( $item['choice'] ) ? $item['choice'] : array() as $key => $choice ) {
				if ( is_scalar( $choice ) && 1 === preg_match( '/^[0-9]+$/', (string) $choice ) ) {
					$out['choice'][ sanitize_text_field( (string) $key ) ] = absint( $choice );
				}
			}
			foreach ( isset( $item['shown'] ) && is_array( $item['shown'] ) ? $item['shown'] : array() as $key => $hash ) {
				if ( is_string( $hash ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
					$out['shown'][ sanitize_text_field( (string) $key ) ] = $hash;
				}
			}
			return $out['id'] > 0 ? $out : null;
		}

		/**
		 * Applies one product of an apply request: the attached file is unchanged, then the single check's write.
		 *
		 * @param IC_AI_Target $target Target.
		 * @param array        $item   Sanitized item.
		 * @return array {state, result}.
		 */
		private function apply_product( $target, array $item ) {
			$sources = IC_AI_Source_Document::sources( $item['id'] );
			$file    = IC_AI_Source_Document::file_state( $item['id'] );
			if ( ! $this->admin()->can_edit_target( $target, $item['id'] ) ) {
				return array(
					'state'  => 'forbidden',
					'result' => array(),
				);
			}
			if ( empty( $sources ) || empty( $file['exists'] ) || ! hash_equals( (string) $sources[0]['content_sha256'], (string) $file['content_sha256'] ) ) {
				return array(
					'state'  => 'stale',
					'result' => array(),
				);
			}
			$result = $this->admin()->apply_check_selection(
				$target,
				$item['id'],
				array(
					'replace' => $item['replace'],
					'fill'    => $item['fill'],
					'choice'  => $item['choice'],
				),
				$item['basis'],
				$item['shown'],
				true
			);
			return array(
				'state'  => $result['state'],
				'result' => $result,
			);
		}

		/**
		 * Undoes the last batch this user applied on this target (once).
		 *
		 * @return void
		 */
		public function ajax_undo() {
			check_ajax_referer( 'ic-ai-admin', 'nonce' );
			$target = $this->request_target();
			$admin  = $this->admin();
			$admin->reject_locked_review_action( $target );
			if ( ! current_user_can( $target->edit_capability() ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$scope = $this->request_scope( $target );
			$state = $this->user_state( $target );
			$batch = $state['batch'];
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
			$posted = isset( $_POST['batch'] ) && is_string( $_POST['batch'] ) ? sanitize_key( wp_unslash( $_POST['batch'] ) ) : '';
			if ( ! is_array( $batch ) || ! isset( $batch['id'] ) || '' === $posted || ! hash_equals( (string) $batch['id'], $posted ) || ! empty( $batch['too_big'] ) || empty( $batch['items'] ) ) {
				wp_send_json_error( array( 'message' => self::text( 'undo_refused' ) ), 409 );
			}
			$restored = 0;
			$skipped  = array();
			$other    = array();
			$failed   = array();
			$user     = get_current_user_id();
			$time     = gmdate( 'c' );
			foreach ( $batch['items'] as $item ) {
				$post_id = isset( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
				$title   = (string) get_the_title( $post_id );
				if ( ! $post_id || get_post_type( $post_id ) !== $target->post_type() || ! $admin->can_edit_target( $target, $post_id ) ) {
					$failed[] = array( '' !== $title ? $title : (string) ( isset( $item['title'] ) ? $item['title'] : '' ), $admin->bulk_pdf_text( 'failed_forbidden' ) );
					continue;
				}
				$audit   = array();
				$current = array();
				$changed = array();
				$hooked  = array();
				$admin->start_managed_write( $post_id );
				foreach ( isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array() as $field ) {
					if ( isset( $field['restorable'] ) && false === $field['restorable'] ) {
						$hooked[] = (string) $field['label'];
						continue;
					}
					$meta_key = (string) $field['meta_key'];
					$now      = get_post_meta( $post_id, $meta_key, true );
					if ( metadata_exists( 'post', $post_id, $meta_key ) !== true || maybe_serialize( $now ) !== maybe_serialize( $field['after'] ) ) {
						// Edited since the apply: the newer value stays.
						$changed[] = (string) $field['label'];
						continue;
					}
					if ( ! empty( $field['had'] ) ) {
						update_post_meta( $post_id, $meta_key, wp_slash( $field['before'] ) );
					} else {
						delete_post_meta( $post_id, $meta_key );
					}
					$audit[]   = array(
						'target'    => (string) $field['key'],
						'old'       => is_scalar( $field['after'] ) ? (string) $field['after'] : '',
						'new'       => is_scalar( $field['before'] ) && ! empty( $field['had'] ) ? (string) $field['before'] : '',
						'bundle_id' => (string) $field['bundle_id'],
						'loc'       => isset( $field['loc'] ) && is_array( $field['loc'] ) ? $field['loc'] : null,
						'user'      => $user,
						'time'      => $time,
						'stage'     => 'undo',
					);
					$current[] = array(
						'key'   => (string) $field['key'],
						'value' => ! empty( $field['had'] ) && is_scalar( $field['before'] ) ? (string) $field['before'] : '',
					);
					++$restored;
				}
				$admin->refresh_post_read_caches( $post_id );
				$admin->finish_managed_write( $post_id );
				IC_AI_Source_Document::record_applied( $post_id, $audit );
				IC_AI_Source_Document::mark_applied_current( $target, $post_id, $current );
				if ( ! empty( $changed ) ) {
					$skipped[] = array( $title, $changed );
				}
				if ( ! empty( $hooked ) ) {
					$other[] = array( $title, $hooked );
				}
			}
			$id              = (string) $batch['id'];
			$state['batch']  = null;
			$state['notes']  = null;
			$state['undone'] = array(
				'id'       => $id,
				'scope'    => $scope['id'],
				'restored' => $restored,
				'skipped'  => $skipped,
				'other'    => $other,
				'failed'   => $failed,
			);
			$this->save_user_state( $target, $state );
			wp_send_json_success( array( 'url' => $this->return_url( $target, $scope['id'], array( 'undone' => $id ) ) ) );
		}

		/**
		 * Marks one product's open rows as kept, bound to its fingerprint (for every user).
		 *
		 * @return void
		 */
		public function ajax_keep() {
			check_ajax_referer( 'ic-ai-admin', 'nonce' );
			$target = $this->request_target();
			$admin  = $this->admin();
			$admin->reject_locked_review_action( $target );
			$scope = $this->request_scope( $target );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
			$post_id     = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
			$fingerprint = isset( $_POST['fingerprint'] ) && is_string( $_POST['fingerprint'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			if ( ! $post_id || ! $admin->can_edit_target( $target, $post_id ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$row = $this->product_row( $target, $post_id );
			if ( ! is_array( $row ) || ! is_array( $row['panel'] ) || 'C' !== $row['panel']['kind'] || 1 !== preg_match( '/^[0-9a-f]{64}$/', $fingerprint ) || ! hash_equals( $row['fingerprint'], $fingerprint ) ) {
				// The facts or a compared field changed since the page was shown: the page reloads.
				wp_send_json_error( array( 'url' => $this->return_url( $target, $scope['id'], array() ) ), 409 );
			}
			update_post_meta(
				$post_id,
				IC_AI_Source_Document::KEPT_META_KEY,
				array(
					'v'    => 1,
					'fp'   => $row['fingerprint'],
					'user' => get_current_user_id(),
					'time' => gmdate( 'c' ),
				)
			);
			wp_send_json_success( array( 'url' => $this->return_url( $target, $scope['id'], array() ) ) );
		}

		/**
		 * Renders the result boxes of the last apply or undo on this scope.
		 *
		 * The success box with "Undo these changes" stays until it is undone or replaced; the
		 * warnings show right after the apply (URL applied=<id>), the undo result after the undo.
		 *
		 * @param IC_AI_Target $target   Target.
		 * @param string       $scope_id Scope ID.
		 * @return string
		 */
		private function result_boxes_html( $target, $scope_id ) {
			$state = $this->user_state( $target );
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of the user's own stored result.
			$applied = isset( $_GET['applied'] ) && is_string( $_GET['applied'] ) ? sanitize_key( wp_unslash( $_GET['applied'] ) ) : '';
			$undone  = isset( $_GET['undone'] ) && is_string( $_GET['undone'] ) ? sanitize_key( wp_unslash( $_GET['undone'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			$sep   = $this->admin()->source_list_separator();
			$html  = '';
			$batch = $state['batch'];
			if ( is_array( $batch ) && isset( $batch['scope'] ) && $batch['scope'] === $scope_id ) {
				$head  = sprintf( self::text( 'applied' ), sprintf( self::text( 'changes', $batch['changes'] ), $batch['changes'] ), sprintf( self::text( 'products', $batch['products'] ), $batch['products'] ) );
				$lines = array_slice( $batch['lines'], 0, 5 );
				$more  = (int) $batch['products'] - count( $lines );
				$text  = implode( ' ', $lines ) . ( $more > 0 ? ' ' . sprintf( self::text( 'more', $more ), $more ) : '' );
				$undo  = empty( $batch['too_big'] ) ? '<a href="#" class="ic-ai-bulk-undo" data-batch="' . esc_attr( $batch['id'] ) . '">' . esc_html( self::text( 'undo' ) ) . '</a>' : esc_html( self::text( 'undo_too_big' ) );
				$html .= $this->box_html( 'ok', $head, array( $text ), '<p class="ic-ai-bulk-undo-line">' . $undo . '</p>' );
			}
			$notes = $state['notes'];
			if ( '' !== $applied && is_array( $notes ) && isset( $notes['id'] ) && $notes['id'] === $applied ) {
				$html .= $this->list_box_html( 'skipped_head', 'skipped_one', 'skipped_many', $notes['skipped'], $sep );
				$html .= $this->failed_box_html( $notes['failed'] );
			}
			$done = $state['undone'];
			if ( '' !== $undone && is_array( $done ) && isset( $done['id'], $done['scope'] ) && $done['id'] === $undone && $done['scope'] === $scope_id ) {
				if ( $done['restored'] > 0 ) {
					$html .= $this->box_html( 'ok', sprintf( self::text( 'undone_head', $done['restored'] ), $done['restored'] ), array() );
				}
				$html .= $this->list_box_html( 'restore_head', 'restore_one', 'restore_many', $done['skipped'], $sep, $done['other'] );
				$html .= $this->failed_box_html( $done['failed'] );
			}
			return '' !== $html ? '<div class="ic-ai-bulk-results">' . $html . '</div>' : '';
		}

		/**
		 * Renders one message box.
		 *
		 * @param string   $kind  ok or warning.
		 * @param string   $head  Head text.
		 * @param string[] $lines Plain text lines.
		 * @param string   $extra Escaped HTML after the lines.
		 * @return string
		 */
		private function box_html( $kind, $head, array $lines, $extra = '' ) {
			$html = '<div class="ic-ai-bulk-msg is-' . esc_attr( $kind ) . '"><p class="ic-ai-bulk-msg-h"><span class="ic-ai-bulk-msg-i" aria-hidden="true">' . ( 'ok' === $kind ? '✓' : '!' ) . '</span>' . esc_html( $head ) . '</p>';
			foreach ( $lines as $line ) {
				$html .= '<p>' . esc_html( $line ) . '</p>';
			}
			return $html . $extra . '</div>';
		}

		/**
		 * Renders the warning box of fields that were skipped ("<Product>: <Fields> was edited ...").
		 *
		 * @param string $head_key Head text key (plural pair by field count).
		 * @param string $one_key  Line for one field.
		 * @param string $many_key Line for several fields.
		 * @param array  $groups   List of [product title, field labels].
		 * @param string $sep      List separator.
		 * @param array  $other    Groups of fields another plugin wrote (restore_other line).
		 * @return string
		 */
		private function list_box_html( $head_key, $one_key, $many_key, array $groups, $sep, array $other = array() ) {
			$count = 0;
			$lines = array();
			foreach ( array( $groups, $other ) as $pass => $list ) {
				foreach ( $list as $group ) {
					$labels  = array_values( (array) $group[1] );
					$count  += count( $labels );
					$key     = 1 === $pass ? 'restore_other' : ( 1 === count( $labels ) ? $one_key : $many_key );
					$lines[] = sprintf( self::text( $key ), $group[0], implode( $sep, $labels ) );
				}
			}
			return $count > 0 ? $this->box_html( 'warning', sprintf( self::text( $head_key, $count ), $count ), $lines ) : '';
		}

		/**
		 * Renders the warning box of products that weren't changed.
		 *
		 * @param array $failed List of [product title, reason].
		 * @return string
		 */
		private function failed_box_html( array $failed ) {
			if ( empty( $failed ) ) {
				return '';
			}
			$lines = array();
			foreach ( $failed as $row ) {
				$lines[] = sprintf( $this->admin()->bulk_pdf_text( 'failed_item' ), $row[0], $row[1] );
			}
			return $this->box_html( 'warning', sprintf( self::text( 'failed_head', count( $failed ) ), count( $failed ) ), $lines );
		}

		/**
		 * Returns the post target of the current AJAX request after the availability checks.
		 *
		 * @return IC_AI_Target
		 */
		private function request_target() {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first.
			$key    = isset( $_POST['target_key'] ) && is_string( $_POST['target_key'] ) ? sanitize_text_field( wp_unslash( $_POST['target_key'] ) ) : '';
			$target = '' !== $key ? $this->manager->target( $key ) : false;
			if ( ! $target instanceof IC_AI_Target || ! self::available( $target ) ) {
				wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
			}
			return $target;
		}
	}
}
