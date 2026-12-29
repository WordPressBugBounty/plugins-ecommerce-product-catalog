<?php
/**
 * AI edit-screen UI and AJAX handlers.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Renders the AI metabox and handles preview/apply requests.
 */
class IC_AI_Admin {
	/** Neutral post-field adapter support, including saved-review writes. */
	const POST_FIELD_HOOKS = true;
	/**
	 * Memoized taxonomy review contexts for this request.
	 *
	 * @var array
	 */
	private $taxonomy_review_context_cache = array();

	/**
	 * Returns the memoized taxonomy review context.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 *
	 * @return array
	 */
	private function taxonomy_review_context( $target ) {
		$key = $target instanceof IC_AI_Target ? $target->key() : '';
		if ( isset( $this->taxonomy_review_context_cache[ $key ] ) ) {
			return $this->taxonomy_review_context_cache[ $key ]; }
		$explicit     = $this->requested_review_term_id();
		$edit_answers = $explicit ? 0 : $this->requested_edit_answers_term_id( $target );
		$skipped      = $this->review_skipped_ids( $key );
		$ids          = get_terms(
			array(
				'taxonomy'   => $target->taxonomy(),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$ids          = is_wp_error( $ids ) ? array() : array_map( 'absint', (array) $ids );
		$selected     = $explicit ? $explicit : $edit_answers;
		if ( ! $selected ) {
			foreach ( $ids as $id ) {
				$saved = $this->target_saved_preview( $target, $id );
				if ( ! in_array( $id, $skipped, true ) && empty( $saved['qa_answers'] ) && ( ! empty( $saved['fields'] ) || ! empty( $saved['questions'] ) ) && $this->can_edit_target( $target, $id ) ) {
					$selected = $id;
					break; }
			}
		}
		$saved                                       = $selected ? $this->target_saved_preview( $target, $selected ) : array();
		$context                                     = array(
			'target'            => $target,
			'single_mode'       => $explicit > 0,
			'edit_answers'      => $edit_answers > 0,
			'current_object_id' => $selected,
			'saved_preview'     => $saved,
			'review_count'      => $this->saved_preview_count( $target ),
			'pending_count'     => count( $this->queued_taxonomy_review_ids( $target, $skipped ) ),
			'awaiting_ids'      => $this->awaiting_taxonomy_review_ids( $target ),
			'skipped_ids'       => $skipped,
			'list_url'          => $this->target_list_url( $target->integration(), $target ),
			'review_url'        => $this->review_page_url( $target->integration(), $target ),
			'active_task'       => $this->active_task_summary( $target->integration(), $target ),
		);
		$this->taxonomy_review_context_cache[ $key ] = $context;
		return $context;
	}

	/**
	 * Returns queued taxonomy review term IDs.
	 *
	 * @param IC_AI_Target $target  Taxonomy target.
	 * @param array        $skipped Skipped term IDs.
	 *
	 * @return array
	 */
	private function queued_taxonomy_review_ids( $target, $skipped = array() ) {
		$out = array();
		foreach ( $this->reviewable_saved_preview_post_ids( $target, $skipped ) as $id ) {
			$saved = $this->target_saved_preview( $target, $id );
			if ( empty( $saved['qa_answers'] ) ) {
				$out[] = $id;
			}
		} return $out;
	}
	/**
	 * Returns taxonomy review term IDs awaiting answers.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 *
	 * @return array
	 */
	private function awaiting_taxonomy_review_ids( $target ) {
		$out = array();
		foreach ( $this->reviewable_saved_preview_post_ids( $target ) as $id ) {
			$saved = $this->target_saved_preview( $target, $id );
			if ( ! empty( $saved['qa_answers'] ) ) {
				$out[] = $id;
			}
		} return $out;
	}
	/**
	 * Returns the current taxonomy term ID from the admin screen.
	 *
	 * @param WP_Screen|null $screen Current screen.
	 *
	 * @return int
	 */
	private function current_admin_term_id( $screen = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
		return isset( $_GET['tag_ID'] ) ? absint( wp_unslash( $_GET['tag_ID'] ) ) : 0;
	}

	/**
	 * Determines whether the current user can configure a target's integration.
	 *
	 * @param IC_AI_Target $target Target object.
	 *
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function can_manage_target_settings( $target ) {
		if ( ! $target instanceof IC_AI_Target || ! $target->integration() ) {
			return false;
		}

		return current_user_can( $target->integration()->settings_capability() );
	}

	/**
	 * Determines whether a target's admin UI is available to the current user.
	 *
	 * @param IC_AI_Target $target Target object.
	 *
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function target_ui_available( $target ) {
		return $target instanceof IC_AI_Target
			&& $target->is_valid()
			&& ( $this->manager->client()->is_enabled( $target ) || $this->can_manage_target_settings( $target ) );
	}

	/**
	 * Determines whether a target has list enhancement enabled.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param string            $kind        Target kind.
	 * @param string            $taxonomy    Taxonomy slug.
	 *
	 * @return bool
	 */
	private function target_list_enabled( $integration, $kind = 'post', $taxonomy = '' ) {
		if ( ! is_object( $integration ) || ! method_exists( $integration, 'target' ) ) {
			return false;
		}
		$target = 'taxonomy' === $kind ? $integration->target( 'taxonomy', $taxonomy ) : $integration->target( 'post' );
		return $this->target_ui_available( $target ) && $target->list_enhance_enabled();
	}

	/**
	 * Normalizes a review target argument.
	 *
	 * @param IC_AI_Target|string $target_or_post_type Target or legacy slug.
	 *
	 * @return IC_AI_Target|false
	 */
	private function normalize_review_target( $target_or_post_type ) {
		if ( $target_or_post_type instanceof IC_AI_Target ) {
			return $target_or_post_type;
		}
		$value  = sanitize_text_field( (string) $target_or_post_type );
		$target = $value ? $this->manager->target( $value ) : false;
		if ( $target instanceof IC_AI_Target ) {
			return $target;
		}
		$integration = $value ? $this->manager->integration( $value ) : false;
		return $integration ? $integration->target( 'post' ) : false;
	}
	/**
	 * Resolves the target submitted with the current request.
	 *
	 * @return IC_AI_Target|false
	 */
	private function request_target() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX callers verify the shared nonce in each public handler.
		$key = isset( $_POST['target_key'] ) ? sanitize_text_field( wp_unslash( $_POST['target_key'] ) ) : '';
		return $key ? $this->manager->target( $key ) : false;
	}

	/**
	 * Returns the allowlisted editor type submitted by an authenticated AJAX request.
	 *
	 * @return string
	 */
	private function request_editor_type() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX callers verify the shared nonce before this helper is used.
		$editor_type = isset( $_POST['editor_type'] ) ? sanitize_key( wp_unslash( $_POST['editor_type'] ) ) : '';

		return in_array( $editor_type, array( 'classic', 'block' ), true ) ? $editor_type : '';
	}

	/**
	 * Rejects review mutations while a target-wide bulk task is active.
	 *
	 * @param IC_AI_Target|false $target Target object.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function reject_locked_review_action( $target ) {
		if ( ! $target instanceof IC_AI_Target ) {
			return;
		}
		if ( ! current_user_can( $target->edit_capability() ) ) {
			return;
		}
		$state = $this->resolve_target_active_task( $target );
		if ( empty( $state ) || ( in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) && empty( $state['pending_jobs'] ) ) ) {
			return;
		}
		$list_url = $this->target_list_url( $target->integration(), $target );
		wp_send_json_error(
			array(
				'code'     => 'ic_ai_review_locked',
				'message'  => __( 'AI bulk processing is active for this target.', 'ecommerce-product-catalog' ),
				'list_url' => $list_url,
				'task'     => $this->task_summary( $state ),
			),
			409
		);
	}

	/**
	 * Resolves and validates the object identified by a target-key request.
	 *
	 * @param IC_AI_Target $target    Target object.
	 * @param int          $object_id Object ID.
	 *
	 * @return WP_Post|WP_Term|false
	 */
	private function request_target_object( $target, $object_id ) {
		if ( ! $target instanceof IC_AI_Target || ! $target->is_valid() || ! $object_id ) {
			return false;
		}
		if ( 'post' === $target->kind() ) {
			$post = get_post( $object_id );
			return $post instanceof WP_Post && $post->post_type === $target->post_type() ? $post : false;
		}
		$term = get_term( $object_id, $target->taxonomy() );
		return $term && ! is_wp_error( $term ) ? $term : false;
	}

	/**
	 * Checks the target-specific edit capability.
	 *
	 * @param IC_AI_Target $target    Target object.
	 * @param int          $object_id Object ID.
	 *
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function can_edit_target( $target, $object_id ) {
		$object = $this->request_target_object( $target, $object_id );
		if ( ! $object ) {
			return false;
		}
		if ( 'post' === $target->kind() ) {
			return current_user_can( 'edit_post', $object_id );
		}
		$taxonomy   = get_taxonomy( $target->taxonomy() );
		$capability = $taxonomy && ! empty( $taxonomy->cap->edit_terms ) ? $taxonomy->cap->edit_terms : 'manage_categories';
		return current_user_can( $capability );
	}

	/**
	 * Builds a target field map, including registered extension fields.
	 *
	 * @param IC_AI_Target $target Target object.
	 *
	 * @return array
	 */
	private function target_field_map( $target ) {
		if ( ! $target instanceof IC_AI_Target ) {
			return array();
		}
		return $target->field_map();
	}

	/**
	 * Reads one target object's saved preview from its native meta table.
	 *
	 * @param IC_AI_Target $target    Target object.
	 * @param int          $object_id Object ID.
	 *
	 * @return array
	 */
	private function target_saved_preview( $target, $object_id ) {
		$key = 'taxonomy' === $target->kind() ? get_term_meta( absint( $object_id ), self::SAVED_PREVIEW_META_KEY, true ) : IC_AI_Review_Item::from_post_draft( $object_id )->draft();
		$key = is_array( $key ) ? $key : array();
		if ( ! empty( $key['target_key'] ) && $key['target_key'] !== $target->key() ) {
			return array(); }
		$key['target_key'] = $target->key();
		$key['fields']     = ! empty( $key['fields'] ) && is_array( $key['fields'] ) ? $key['fields'] : array();
		$key['questions']  = ! empty( $key['questions'] ) && is_array( $key['questions'] ) ? $key['questions'] : array();
		return $key;
	}

	/**
	 * Persists one target object's saved preview in its native meta table.
	 *
	 * @param IC_AI_Target $target    Target object.
	 * @param int          $object_id Object ID.
	 * @param array        $response  Preview response.
	 *
	 * @return array
	 */
	private function save_target_preview( $target, $object_id, $response ) {
		$response               = is_array( $response ) ? $response : array();
		$response['target_key'] = $target->key();
		$fields                 = isset( $response['fields'] ) && is_array( $response['fields'] ) ? $response['fields'] : array();
		foreach ( $fields as $field_key => $value ) {
			$field = $this->target_field_map( $target )[ $field_key ] ?? array();
			if ( 'html' === ( $field['value_type'] ?? $field['content_format'] ?? '' ) ) {
				$fields[ $field_key ] = wp_kses_post( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
			}
		}
		$response['fields'] = $fields;
		if ( 'taxonomy' === $target->kind() ) {
			update_term_meta( $object_id, self::SAVED_PREVIEW_META_KEY, wp_slash( $response ) );
		} else {
			update_post_meta( $object_id, self::SAVED_PREVIEW_META_KEY, wp_slash( $response ) );
		}
		return $response;
	}
	/**
	 * Post meta key used for one saved AI preview response.
	 */
	const SAVED_PREVIEW_META_KEY = '_ic_ai_saved_preview';

	/**
	 * Post meta key used to mark one item as AI enhanced.
	 */
	const ENHANCED_META_KEY = '_ic_ai_already_enhanced';

	/**
	 * Post meta key storing the latest enhancement signature.
	 */
	const ENHANCED_SIGNATURE_META_KEY = '_ic_ai_enhanced_signature';

	/**
	 * Cron hook processing shared AI list tasks.
	 */
	const LIST_TASK_HOOK = 'ic_ai_process_list_task';

	/**
	 * Shared list-table bulk action value.
	 */
	const BULK_ACTION = 'ic_ai_bulk_enhance';

	/**
	 * Manager.
	 *
	 * @var IC_AI_Manager
	 */
	private $manager;

	/**
	 * Post IDs currently being written by AI apply logic.
	 *
	 * @var array
	 */
	private $managed_write_post_ids = array();

	/**
	 * Pre-save enhancement signatures captured for the current request.
	 *
	 * @var array
	 */
	private $pre_save_signatures = array();

	/**
	 * Display-only list scope counts memoized for the current request.
	 *
	 * Keyed by target, user, content version and query string. List tasks never
	 * read this cache; start_list_task() always resolves its scope fresh.
	 *
	 * @var array<string, int>
	 */
	private $display_scope_counts = array();

	/**
	 * Per-request memo of query-scope post IDs, keyed like $display_scope_counts.
	 *
	 * @var array<string, int[]>
	 */
	private $display_scope_ids = array();

	/**
	 * Per-request memo of the list panel's attached-PDF state, keyed by scope.
	 *
	 * @var array<string, array|null>
	 */
	private $list_pdf_states = array();

	/**
	 * Per-request memo of the attached-PDF buckets of the visible list rows.
	 *
	 * @var array|null
	 */
	private $list_pdf_row_buckets = null;

	/**
	 * Per-request memo of unusable-PDF product IDs, keyed by target and task.
	 *
	 * @var array<string, array>
	 */
	private $unusable_pdf_ids = array();

	/**
	 * Constructor.
	 *
	 * @param IC_AI_Manager $manager Manager.
	 */
	public function __construct( $manager ) {
		$this->manager = $manager;
		add_action( 'init', array( $this, 'register_list_hooks' ), 100 );
		add_action( 'add_meta_boxes', array( $this, 'register_metaboxes' ) );
		add_action( 'admin_menu', array( $this, 'register_review_pages' ), 99 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'pre_post_update', array( $this, 'capture_pre_save_signature' ), 100, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'clear_saved_preview_on_save' ), 100, 4 );
		add_action( 'wp_ajax_ic_ai_preview_post', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_ic_ai_source_document_attach', array( $this, 'ajax_source_attach' ) );
		add_action( 'wp_ajax_ic_ai_source_document_remove', array( $this, 'ajax_source_remove' ) );
		add_action( 'wp_ajax_ic_ai_source_identity_override', array( $this, 'ajax_source_override' ) );
		add_action( 'wp_ajax_ic_ai_source_check', array( $this, 'ajax_source_check' ) );
		add_action( 'wp_ajax_ic_ai_source_check_apply', array( $this, 'ajax_source_check_apply' ) );
		add_action( 'wp_ajax_ic_ai_source_feedback', array( $this, 'ajax_source_feedback' ) );
		add_action( 'wp_ajax_ic_ai_submit_answers', array( $this, 'ajax_submit_answers' ) );
		add_action( 'wp_ajax_ic_ai_save_review_answers', array( $this, 'ajax_save_review_answers' ) );
		add_action( 'wp_ajax_ic_ai_apply_taxonomy_terms', array( $this, 'ajax_apply_taxonomy_terms' ) );
		add_action( 'wp_ajax_ic_ai_generate_list_preview', array( $this, 'ajax_generate_list_preview' ) );
		add_action( 'wp_ajax_ic_ai_skip_review_post', array( $this, 'ajax_skip_review_post' ) );
		add_action( 'wp_ajax_ic_ai_save_apply_field_preference', array( $this, 'ajax_save_apply_field_preference' ) );
		add_action( 'wp_ajax_ic_ai_apply_saved_preview', array( $this, 'ajax_apply_saved_preview' ) );
		add_action( 'wp_ajax_ic_ai_start_list_task', array( $this, 'ajax_start_list_task' ) );
		add_action( 'wp_ajax_ic_ai_start_refine_task', array( $this, 'ajax_start_refine_task' ) );
		add_action( 'wp_ajax_ic_ai_list_task_status', array( $this, 'ajax_list_task_status' ) );
		add_action( 'wp_ajax_ic_ai_stop_list_task', array( $this, 'ajax_stop_list_task' ) );
		add_action( 'wp_ajax_ic_ai_dismiss_list_summary', array( $this, 'ajax_dismiss_list_summary' ) );
		add_action( 'wp_ajax_ic_ai_resume_accepted_jobs', array( $this, 'ajax_resume_accepted_jobs' ) );
		add_action( self::LIST_TASK_HOOK, array( $this, 'process_list_task' ), 10, 1 );
	}

	/** Requests a durable local stop for one owned list task. */
	public function ajax_stop_list_task() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$task_id = isset( $_POST['task_id'] ) ? sanitize_key( wp_unslash( $_POST['task_id'] ) ) : '';
		$state   = $task_id ? $this->normalize_task_state( $this->get_task_state( $task_id ) ) : array();
		$target  = ! empty( $state['target_key'] ) ? $this->manager->target( $state['target_key'] ) : false;
		if ( empty( $state ) || absint( $state['user_id'] ) !== get_current_user_id() || ! $target instanceof IC_AI_Target || ! $target->list_enhance_enabled() || ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'This task is not available.', 'ecommerce-product-catalog' ) ), 404 );
		}
		if ( in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) || 'quota' === $state['stop_reason'] ) {
			wp_send_json_success( array( 'task' => $this->task_summary( $state ) ) );
		}
		$marker_value = array(
			'requested_at' => gmdate( 'c' ),
			'requested_by' => get_current_user_id(),
		);
		$marker       = get_option( 'ic_ai_list_task_stop_' . $task_id, false );
		if ( false === $marker && ! add_option( 'ic_ai_list_task_stop_' . $task_id, $marker_value, '', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The task could not be stopped.', 'ecommerce-product-catalog' ) ), 500 );
		}
		if ( is_array( $marker ) && ! empty( $marker['requested_at'] ) ) {
			$marker_value = $marker; }
		$state['status']            = 'stopping';
		$state['stop_reason']       = 'user';
		$state['poll_only']         = true;
		$state['submit_not_before'] = 0;
		$state['stop_requested_at'] = $marker_value['requested_at'];
		$state['stop_requested_by'] = absint( $marker_value['requested_by'] ?? get_current_user_id() );
		if ( empty( $state['drain_deadline'] ) ) {
			$state['drain_deadline'] = time() + absint( apply_filters( 'ic_ai_bulk_drain_timeout', HOUR_IN_SECONDS, $target, $state ) ); }
		$state['notice']      = '';
		$state['notice_code'] = '';
		$this->save_task_state( $state );
		$this->schedule_task_event( $task_id, 1 );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron( time() ); }
		wp_send_json_success( array( 'task' => $this->task_summary( $state ) ) );
	}

	/**
	 * Registers shared list-table hooks for enabled integrations.
	 *
	 * @return void
	 */
	public function register_list_hooks() {
		$has_enabled_integrations      = false;
		$has_enabled_post_integrations = false;

		foreach ( $this->manager->integrations() as $integration ) {
			$post_target = $integration->target( 'post' );
			if ( $this->target_ui_available( $post_target ) && $post_target->list_enhance_enabled() ) {
				$has_enabled_integrations      = true;
				$has_enabled_post_integrations = true;
				add_filter( 'manage_edit-' . $integration->post_type() . '_columns', array( $this, 'register_list_column' ) );
				add_action( 'manage_' . $integration->post_type() . '_posts_custom_column', array( $this, 'render_list_column' ), 10, 2 );
				add_filter( 'bulk_actions-edit-' . $integration->post_type(), array( $this, 'register_bulk_action' ) );
				add_filter( 'handle_bulk_actions-edit-' . $integration->post_type(), array( $this, 'handle_bulk_action_fallback' ), 10, 3 );
			}
			foreach ( (array) $integration->taxonomy_targets() as $taxonomy_target ) {
				if ( ! $this->target_ui_available( $taxonomy_target ) || ! $taxonomy_target->list_enhance_enabled() ) {
					continue;
				}
				$has_enabled_integrations = true;
				$taxonomy_name            = $taxonomy_target->taxonomy();
				add_filter( 'manage_edit-' . $taxonomy_name . '_columns', array( $this, 'register_taxonomy_list_column' ) );
				add_filter( 'manage_' . $taxonomy_name . '_custom_column', array( $this, 'render_taxonomy_list_column' ), 10, 3 );
				add_action( $taxonomy_name . '_edit_form_fields', array( $this, 'render_taxonomy_edit_control' ), 10, 1 );
				add_filter( 'bulk_actions-edit-' . $taxonomy_name, array( $this, 'register_bulk_action' ) );
				add_filter( 'handle_bulk_actions-edit-' . $taxonomy_name, array( $this, 'handle_taxonomy_bulk_action' ), 10, 3 );
				add_action( 'after-' . $taxonomy_name . '-table', array( $this, 'render_taxonomy_list_actions_panel' ) );
			}
		}

		if ( $has_enabled_post_integrations ) {
			add_action( 'manage_posts_extra_tablenav', array( $this, 'render_list_actions_tablenav' ) );
			add_action( 'restrict_manage_posts', array( $this, 'render_enhance_status_filter' ) );
			add_action( 'pre_get_posts', array( $this, 'filter_by_enhance_status' ) );
		}
	}

	/**
	 * Registers hidden AI review pages for enabled list integrations.
	 *
	 * @return void
	 */
	public function register_review_pages() {
		foreach ( $this->manager->integrations() as $integration ) {
			$taxonomy_targets = array_filter(
				(array) $integration->taxonomy_targets(),
				function ( $target ) {
					return $this->target_ui_available( $target ) && $target->list_enhance_enabled();
				}
			);
			if ( ! $this->target_list_enabled( $integration ) && empty( $taxonomy_targets ) ) {
				continue;
			}
			$hook_suffix = add_submenu_page(
				$integration->menu_parent(),
				__( 'AI Review', 'ecommerce-product-catalog' ),
				__( 'AI Review', 'ecommerce-product-catalog' ),
				'read',
				$this->review_page_slug( $integration ),
				array( $this, 'render_review_page' )
			);
			if ( $hook_suffix ) {
				add_action( 'load-' . $hook_suffix, array( $this, 'handle_review_page_load' ) );
			}
			remove_submenu_page( $integration->menu_parent(), $this->review_page_slug( $integration ) );
		}
	}

	/**
	 * Registers AI metaboxes on enabled edit screens.
	 *
	 * @return void
	 */
	public function register_metaboxes() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $this->is_new_post_screen( $screen ) ) {
			return;
		}
		foreach ( $this->manager->integrations() as $integration ) {
			$target = $integration->target( 'post' );
			if ( ! $this->target_ui_available( $target ) ) {
				continue;
			}
			add_meta_box(
				'ic-ai-' . $integration->post_type(),
				__( 'impleCode AI', 'ecommerce-product-catalog' ),
				array( $this, 'render_metabox' ),
				$integration->post_type(),
				'side',
				'high',
				array( 'post_type' => $integration->post_type() )
			);
		}
	}

	/**
	 * Renders the AI metabox.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $box  Meta box args.
	 *
	 * @return void
	 */
	public function render_metabox( $post, $box ) {
		$post_type   = ! empty( $box['args']['post_type'] ) ? sanitize_key( $box['args']['post_type'] ) : $post->post_type;
		$integration = $this->manager->integration( $post_type );
		if ( ! $integration ) {
			return;
		}
		$target = $integration->target( 'post' );
		if ( ! $this->target_ui_available( $target ) ) {
			return;
		}
		wp_nonce_field( 'ic_ai_preview_' . ( $target ? $target->key() : $post_type ), 'ic_ai_preview_nonce' );
		$source_view = $target && 'post' === $target->kind() ? $this->source_view( $target, $post->ID ) : null;
		$site_paused = $this->manager->client()->site_address_paused();
		$paused_attr = $site_paused ? ' data-ic-ai-site-paused="1"' : '';
		$paused_box  = $site_paused ? $this->site_address_box_html( $target ) . "\n\t\t\t" : '';
		if ( null !== $source_view ) {
			?>
		<div class="ic-ai-metabox" data-source="1" data-target-key="<?php echo esc_attr( $target->key() ); ?>" data-post-type="<?php echo esc_attr( $post_type ); ?>"<?php echo $paused_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?>>
			<p class="ic-ai-source-lead"><?php echo esc_html( $source_view['lead'] ); ?></p>
			<?php echo $paused_box; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by site_address_box_html(). ?><div class="ic-ai-source-notice" aria-live="polite"></div>
			<div class="ic-ai-source-panel"></div>
			<?php echo null !== $source_view['card'] ? '<div class="ic-ai-source-decision"></div>' . "\n\t\t\t" : ''; ?><div class="ic-ai-source-action">
				<button type="button" class="button button-primary ic-ai-preview-button ic-ai-source-main"<?php echo $site_paused ? ' disabled="disabled"' : ''; ?>><?php echo esc_html( $source_view['button']['label'] ); ?></button>
				<p class="ic-ai-source-cost"><span class="ic-ai-credit-usage"><?php echo $this->credit_usage_icon() . esc_html( $source_view['cost'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static icon markup; text escaped. ?></span></p>
			</div>
			<div class="ic-ai-source-message" aria-live="polite"></div>
			<div class="ic-ai-preview-results" aria-live="polite"></div>
		</div>
			<?php
			return;
		}
		?>
		<div class="ic-ai-metabox" data-target-key="<?php echo esc_attr( $target ? $target->key() : '' ); ?>" data-post-type="<?php echo esc_attr( $post_type ); ?>"<?php echo $paused_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?>>
			<p><?php esc_html_e( 'Improve this product using its current data as context. Review every suggested change before applying it.', 'ecommerce-product-catalog' ); ?></p>
			<?php echo $paused_box; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by site_address_box_html(). ?><p class="ic-ai-action-row"><button type="button" class="button button-primary ic-ai-preview-button"<?php echo $site_paused ? ' disabled="disabled"' : ''; ?>><?php esc_html_e( 'Enhance', 'ecommerce-product-catalog' ); ?></button> <?php echo $this->credit_usage_indicator( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?></p>
			<div class="ic-ai-preview-results" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Enqueues AI edit-screen assets.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$context     = $this->screen_context( $screen );
		$mode        = isset( $context['mode'] ) ? $context['mode'] : '';
		$integration = ! empty( $context['integration'] ) ? $context['integration'] : false;
		if ( ! $integration || '' === $mode ) {
			return;
		}
		$post_id     = 'editor' === $mode ? $this->current_admin_post_id( $screen ) : 0;
		$editor_type = '';
		if ( $post_id && function_exists( 'use_block_editor_for_post' ) ) {
			$editor_post = get_post( $post_id );
			if ( $editor_post instanceof WP_Post ) {
				$editor_type = use_block_editor_for_post( $editor_post ) ? 'block' : 'classic';
			}
		}
		$term_id       = 'taxonomy' === $mode ? $this->current_admin_term_id( $screen ) : 0;
		$saved_preview = $post_id ? $this->saved_preview_response( $post_id, $integration ) : ( $term_id && ! empty( $context['target'] ) ? $this->target_saved_preview( $context['target'], $term_id ) : array() );
		$field_config  = $this->integration_field_config( $integration, 'taxonomy' === $mode && ! empty( $context['target'] ) ? $context['target'] : null );
		$list_config   = null;
		$review_config = null;
		$review_source = null;
		$asset_target  = ! empty( $context['target'] ) && $context['target'] instanceof IC_AI_Target ? $context['target'] : $integration->target( 'post' );
		$settings_url  = $this->manager->settings()->settings_url( $integration, $asset_target );

		if ( 'list' === $mode ) {
			$list_target        = ! empty( $context['target'] ) && $context['target'] instanceof IC_AI_Target ? $context['target'] : $integration->target( 'post' );
			$list_is_taxonomy   = $list_target && 'taxonomy' === $list_target->kind();
			$list_column_hidden = $this->is_ai_list_ui_hidden( $screen );
			$list_scope_count   = $this->display_scope_count( $integration, $list_is_taxonomy ? $list_target : null );
			$list_scope_label   = $list_is_taxonomy ? $list_target->label() : $this->plural_label( $integration );
			$list_item_labels   = $this->item_labels( $integration, $list_is_taxonomy ? $list_target : null );
			$list_row_limit     = $this->selectable_row_limit( $list_scope_count, $list_is_taxonomy ? $list_target : null );
			$list_review_count  = $this->saved_preview_count( $list_target );
			$list_config        = array(
				'postType'          => $integration->post_type(),
				'targetKey'         => $list_target ? $list_target->key() : '',
				'targetKind'        => $list_target ? $list_target->kind() : 'post',
				'selectionSelector' => $list_is_taxonomy ? 'delete_tags[]' : 'post[]',
				'scopeCount'        => $list_scope_count,
				'scopeLabel'        => $list_scope_label,
				'scopeActionLabel'  => $this->build_primary_action_label( $list_scope_count, $list_item_labels ),
				'actionLabels'      => $this->primary_action_label_map( $list_row_limit, $list_item_labels ),
				'scopeUsageLabel'   => $this->credit_usage_text( $list_scope_count ),
				'usageLabels'       => $this->credit_usage_label_map( $list_row_limit ),
				'reviewCount'       => $list_review_count,
				'reviewLabel'       => $this->build_review_action_label( $list_review_count ),
				'reviewUrl'         => $this->review_page_url( $integration, $list_target ),
				'queryString'       => $this->current_list_query_string(),
				'bulkAction'        => self::BULK_ACTION,
				'bulkActionLabel'   => __( 'Enhance', 'ecommerce-product-catalog' ),
				'columnVisible'     => ! $list_column_hidden,
				'activeTask'        => $this->active_task_summary( $integration, $list_target ),
			);
			$list_pdf           = $list_is_taxonomy ? null : $this->list_pdf_client_config( $integration, $list_row_limit );
			if ( null !== $list_pdf ) {
				$list_config['pdf'] = $list_pdf;
			}
			$bulk_check = $list_is_taxonomy ? null : $this->manager->bulk_check();
			if ( null !== $bulk_check ) {
				$pdf_state  = $this->list_pdf_state( $integration );
				$list_check = null === $pdf_state || ! isset( $pdf_state['scope']['check'] ) ? null : $bulk_check->list_client_config(
					$integration,
					$list_row_limit,
					$pdf_state['scope']['check'] + array(
						'remaining' => $pdf_state['remaining'],
						'buyUrl'    => $pdf_state['buyUrl'],
					),
					$pdf_state['unusableUrl']
				);
				if ( null !== $list_check ) {
					$list_config['check'] = $list_check;
				}
			}
			if ( class_exists( 'IC_AI_List_Task_Cleanup', false ) ) {
				// Also removes rows of finished runs left by released versions.
				IC_AI_List_Task_Cleanup::maybe_run();
			}
		} elseif ( 'review' === $mode ) {
			if ( ! empty( $context['target'] ) && $context['target'] instanceof IC_AI_Target && 'taxonomy' === $context['target']->kind() ) {
				$review_config = array(
					'targetKey'     => $context['target']->key(),
					'targetKind'    => 'taxonomy',
					'reviewCount'   => $this->saved_preview_count( $context['target'] ),
					'listUrl'       => $this->target_list_url( $integration, $context['target'] ),
					'currentPostId' => $this->requested_review_term_id(),
					'singleMode'    => true,
				);
				$saved_preview = $this->requested_review_term_id() ? $this->target_saved_preview( $context['target'], $this->requested_review_term_id() ) : array();
			} else {
				$single_post_id = $this->requested_review_post_id();
				$edit_post_id   = $single_post_id ? 0 : $this->requested_edit_answers_post_id( $integration );
				$review_post    = ( $single_post_id || $edit_post_id ) ? null : $this->next_review_post( $integration->post_type() );
				$review_post_id = $single_post_id ? $single_post_id : ( $edit_post_id ? $edit_post_id : ( $review_post instanceof WP_Post ? (int) $review_post->ID : 0 ) );
				$review_config  = array(
					'postType'      => $integration->post_type(),
					'reviewCount'   => $this->saved_preview_count( $integration->post_type() ),
					'listUrl'       => $this->target_list_url( $integration, $context['target'] ?? null ),
					'currentPostId' => $review_post_id,
					'singleMode'    => $single_post_id > 0,
					'editAnswers'   => $edit_post_id > 0,
					'awaitingCount' => count( $this->awaiting_refine_post_ids( $integration->post_type() ) ),
					'activeTask'    => $this->active_task_summary( $integration ),
				);
				if ( $review_post_id && current_user_can( 'edit_post', $review_post_id ) ) {
					$saved_preview = $this->saved_preview_response( $review_post_id, $integration );
					$review_target = $integration->target( 'post' );
					if ( $review_target instanceof IC_AI_Target && $this->source_sidebar_available( $review_target, $review_post_id ) && null !== IC_AI_Source_Document::entry( $review_post_id ) ) {
						$review_source = $this->source_document_config( $review_target, $review_post_id, true, 'review' );
					}
				}
			}
		}
		if ( 'review' === $mode && ! empty( $context['target'] ) && $context['target'] instanceof IC_AI_Target && 'taxonomy' === $context['target']->kind() ) {
			$review_context = $this->taxonomy_review_context( $context['target'] );
			if ( 'review' === $mode ) {
				$saved_preview = $review_context['saved_preview'];
				$review_config = array(
					'targetKey'     => $context['target']->key(),
					'targetKind'    => 'taxonomy',
					'reviewCount'   => $review_context['review_count'],
					'pendingCount'  => $review_context['pending_count'],
					'awaitingCount' => count( $review_context['awaiting_ids'] ),
					'listUrl'       => $review_context['list_url'],
					'reviewUrl'     => $review_context['review_url'],
					'currentPostId' => $review_context['current_object_id'],
					'singleMode'    => $review_context['single_mode'],
					'editAnswers'   => ! empty( $review_context['edit_answers'] ),
					'activeTask'    => $review_context['active_task'],
				);
			}
			wp_localize_script(
				'ic-ai-admin',
				'icAIAdmin',
				array(
					'targetKey'     => $context['target']->key(),
					'objectId'      => ! empty( $review_context ) ? $review_context['current_object_id'] : $this->current_admin_term_id( $screen ),
					'fieldConfig'   => $field_config,
					'reviewContext' => $review_context,
				)
			);
		}

		wp_enqueue_style( 'ic-ai-admin' );
		if ( 'editor' === $mode || ( 'review' === $mode && $asset_target instanceof IC_AI_Target && 'post' === $asset_target->kind() ) ) {
			wp_enqueue_script( 'wp-block-library' );
		}
		wp_enqueue_script( 'ic-ai-admin' );
		$localized_target    = ( ! empty( $context['target'] ) && $context['target'] instanceof IC_AI_Target && 'taxonomy' === $context['target']->kind() ) ? $context['target'] : $integration->target( 'post' );
		$localized_object_id = ( 'review' === $mode && ! empty( $review_context ) ? $review_context['current_object_id'] : ( 'taxonomy' === $mode ? $this->current_admin_term_id( $screen ) : $post_id ) );
		$source_document     = 'editor' === $mode && $post_id ? $this->source_document_config( $integration->target( 'post' ), $post_id, ! empty( $saved_preview ) ) : $review_source;
		$localized           = array(
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'ic-ai-admin' ),
			'screenMode'     => $mode,
			'editorType'     => $editor_type,
			'postType'       => $integration->post_type(),
			'targetKey'      => $localized_target ? $localized_target->key() : '',
			'postId'         => $localized_object_id,
			'fields'         => $field_config,
			'savedPreview'   => ! empty( $saved_preview ) ? $saved_preview : null,
			'listScreen'     => $list_config,
			'reviewScreen'   => $review_config,
			'settingsUrl'    => $settings_url,
			'creditIcon'     => $this->credit_usage_icon(),
			'loadingPalette' => $this->loading_palette(),
			'loadingWords'   => array(
				__( 'Drafting', 'ecommerce-product-catalog' ),
				__( 'Editing', 'ecommerce-product-catalog' ),
				__( 'Revising', 'ecommerce-product-catalog' ),
				__( 'Polishing', 'ecommerce-product-catalog' ),
				__( 'Structuring', 'ecommerce-product-catalog' ),
				__( 'Refining', 'ecommerce-product-catalog' ),
				__( 'Clarifying', 'ecommerce-product-catalog' ),
				__( 'Composing', 'ecommerce-product-catalog' ),
			),
			'taskWords'      => array(
				__( "Assembling the writers' room", 'ecommerce-product-catalog' ),
				__( 'Briefing the copywriters', 'ecommerce-product-catalog' ),
				__( 'Drafting in parallel', 'ecommerce-product-catalog' ),
				__( 'Weaving product stories', 'ecommerce-product-catalog' ),
				__( 'Curating the catalog voice', 'ecommerce-product-catalog' ),
				__( 'Harmonizing the brand tone', 'ecommerce-product-catalog' ),
				__( 'Refining every listing', 'ecommerce-product-catalog' ),
				__( 'Polishing the collection', 'ecommerce-product-catalog' ),
			),
			'messages'       => array(
				'loading'             => __( 'Generating AI suggestions...', 'ecommerce-product-catalog' ),
				'apply'               => __( 'Apply selected changes', 'ecommerce-product-catalog' ),
				'error'               => __( 'The AI service request failed.', 'ecommerce-product-catalog' ),
				'queueTitle'          => __( 'AI request queued in this tab.', 'ecommerce-product-catalog' ),
				'queueClient'         => __( 'Another impleCode AI request from this site is still running.', 'ecommerce-product-catalog' ),
				'queueGlobal'         => __( 'The shared impleCode AI service is busy handling other requests.', 'ecommerce-product-catalog' ),
				'queueWindow'         => __( 'This site reached its AI request limit for the current time window.', 'ecommerce-product-catalog' ),
				'queueRetryingIn'     => __( 'Retrying automatically in', 'ecommerce-product-catalog' ),
				'queueRetryNow'       => __( 'Retry Now', 'ecommerce-product-catalog' ),
				'upgrade'             => __( 'Upgrade now', 'ecommerce-product-catalog' ),
				'upgradePlan'         => __( 'Upgrade Plan', 'ecommerce-product-catalog' ),
				'buyEnhancements'     => __( 'Buy AI Credits', 'ecommerce-product-catalog' ),
				'openSettings'        => __( 'Open AI Settings', 'ecommerce-product-catalog' ),
				'haveKey'             => __( 'I already have AI License Key', 'ecommerce-product-catalog' ),
				'noSuggestions'       => __( 'No suggestions were returned.', 'ecommerce-product-catalog' ),
				'applied'             => __( 'Applied to the editor form. Save the post to persist the changes.', 'ecommerce-product-catalog' ),
				'applySaved'          => __( 'Apply selected changes', 'ecommerce-product-catalog' ),
				'applyingSaved'       => __( 'Applying...', 'ecommerce-product-catalog' ),
				'selected'            => __( 'Selected', 'ecommerce-product-catalog' ),
				'enhanceLabel'        => __( 'Enhance', 'ecommerce-product-catalog' ),
				'enhanceAgainLabel'   => __( 'Enhance Again', 'ecommerce-product-catalog' ),
				'reviewDraftLabel'    => __( 'Review Suggestion', 'ecommerce-product-catalog' ),
				'reviewDraftsLabel'   => __( 'Review Suggestions', 'ecommerce-product-catalog' ),
				'regenerateLabel'     => __( 'Enhance Again', 'ecommerce-product-catalog' ),
				'noneSelected'        => __( 'Select at least one item first.', 'ecommerce-product-catalog' ),
				'taskRunning'         => __( 'AI enhance task running...', 'ecommerce-product-catalog' ),
				'taskQueuedSuffix'    => __( 'queued on AI service', 'ecommerce-product-catalog' ),
				'taskComplete'        => __( 'AI enhance task completed.', 'ecommerce-product-catalog' ),
				'taskFailed'          => __( 'AI enhance task failed.', 'ecommerce-product-catalog' ),
				'taskStopping'        => __( 'Stopping new submissions; accepted jobs are finishing...', 'ecommerce-product-catalog' ),
				'taskStopped'         => __( 'AI enhance task stopped.', 'ecommerce-product-catalog' ),
				'stopTask'            => __( 'Stop', 'ecommerce-product-catalog' ),
				'confirmStopTask'     => __( 'Stop new submissions? Accepted jobs will continue to finish.', 'ecommerce-product-catalog' ),
				'questionsButton'     => __( 'Answer Questions to Refine', 'ecommerce-product-catalog' ),
				'questionSubmit'      => __( 'Enhance with answers', 'ecommerce-product-catalog' ),
				'questionSubmitUsage' => $this->credit_usage_text( 1 ),
				'questionSave'        => __( 'Save answer', 'ecommerce-product-catalog' ),
				'windowWait'          => __( 'Waiting for limit reset...', 'ecommerce-product-catalog' ),
				'windowRateSuffix'    => __( 'to increase this limit and speed up processing.', 'ecommerce-product-catalog' ),
				'questionCustomLabel' => __( 'Your answer', 'ecommerce-product-catalog' ),
				'answersReady'        => __( 'Your answers are ready. Select Enhance with answers to update the suggestion.', 'ecommerce-product-catalog' ),
				'questionsDone'       => __( 'Suggestion updated using your answers.', 'ecommerce-product-catalog' ),
				'answersSaved'        => __( 'Answers saved.', 'ecommerce-product-catalog' ),
				'questionsReopen'     => __( 'Show clarifying questions again', 'ecommerce-product-catalog' ),
				'refineTaskRunning'   => __( 'AI refine task running...', 'ecommerce-product-catalog' ),
				'refineTaskComplete'  => __( 'AI refine task completed.', 'ecommerce-product-catalog' ),
				'refineTaskFailed'    => __( 'AI refine task failed.', 'ecommerce-product-catalog' ),
				/* translators: 1: current question number, 2: total number of questions. */
				'questionProgress'    => __( 'Question %1$d of %2$d', 'ecommerce-product-catalog' ),
				'questionSkip'        => __( 'Skip question', 'ecommerce-product-catalog' ),
				'continueAccepted'    => __( 'Continue checking accepted jobs', 'ecommerce-product-catalog' ),
			),
		);
		if ( 'check' === $mode && null !== $this->manager->bulk_check() ) {
			$localized['bulkCheck'] = $this->manager->bulk_check()->client_config( $integration );
		}
		if ( null !== $source_document ) {
			wp_enqueue_media();
			if ( IC_AI_Source_Document::check_available() ) {
				// The service takes source feedback events (Check against PDF is advertised).
				$source_document['feedback'] = 1;
			}
			$localized['sourceDocument'] = $source_document;
		}
		wp_localize_script( 'ic-ai-admin', 'icAIAdmin', $localized );
	}

	/**
	 * Returns the localized source document sidebar config, or null when unavailable.
	 *
	 * @param IC_AI_Target|false $target  Post target.
	 * @param int                $post_id Post ID.
	 * @param bool               $result  Whether the saved suggestions exist (the read result is shown with them).
	 * @param string             $context '' (edit screen) or review.
	 * @return array|null {view, messages}.
	 */
	private function source_document_config( $target, $post_id, $result, $context = '' ) {
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() ) {
			return null;
		}
		$args = array( 'result' => (bool) $result );
		if ( 'review' === $context ) {
			$args['context'] = 'review';
		}
		$view = $this->source_view( $target, $post_id, $args );
		if ( null === $view ) {
			return null;
		}
		return array(
			'view'     => $view,
			'messages' => array(
				'addTitle'     => __( 'Add product datasheet (PDF)', 'ecommerce-product-catalog' ),
				'badgeReading' => __( 'Reading…', 'ecommerce-product-catalog' ),
				'progress'     => __( 'Reading the PDF and writing suggestions…', 'ecommerce-product-catalog' ),
				'cancel'       => __( 'Cancel', 'ecommerce-product-catalog' ),
				'suggestions'  => __( 'Suggestions', 'ecommerce-product-catalog' ),
			),
		);
	}

	/**
	 * Returns the exact admin list URL for a target.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $target      Optional target.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function target_list_url( $integration, $target = null ) {
		if ( $target instanceof IC_AI_Target && 'taxonomy' === $target->kind() ) {
			return add_query_arg(
				array(
					'taxonomy'  => $target->taxonomy(),
					'post_type' => $target->post_type(),
				),
				admin_url( 'edit-tags.php' )
			);
		}
		return admin_url( 'edit.php?post_type=' . $integration->post_type() );
	}

	/**
	 * Returns the current user's admin color palette for the AI loading state.
	 *
	 * @return array
	 */
	private function loading_palette() {
		global $_wp_admin_css_colors;

		if ( ( ! isset( $_wp_admin_css_colors ) || ! is_array( $_wp_admin_css_colors ) || empty( $_wp_admin_css_colors ) ) && function_exists( 'register_admin_color_schemes' ) ) {
			register_admin_color_schemes();
		}

		$color_scheme = get_user_option( 'admin_color' );
		if ( empty( $color_scheme ) || empty( $_wp_admin_css_colors[ $color_scheme ]->colors ) || ! is_array( $_wp_admin_css_colors[ $color_scheme ]->colors ) ) {
			$color_scheme = 'modern';
		}

		$palette = ! empty( $_wp_admin_css_colors[ $color_scheme ]->colors ) && is_array( $_wp_admin_css_colors[ $color_scheme ]->colors ) ? $_wp_admin_css_colors[ $color_scheme ]->colors : array(
			'#1e1e1e',
			'#3858e9',
			'#7b90ff',
		);

		$loading_palette = array();
		foreach ( $palette as $color ) {
			$sanitized_color = sanitize_hex_color( $color );
			if ( ! empty( $sanitized_color ) ) {
				$loading_palette[] = $sanitized_color;
			}
		}

		if ( empty( $loading_palette ) ) {
			$loading_palette = array(
				'#1e1e1e',
				'#3858e9',
				'#7b90ff',
			);
		}

		return array_values( array_unique( $loading_palette ) );
	}

	/**
	 * Checks whether the screen is a new post screen (post-new.php).
	 *
	 * @param mixed $screen Current screen.
	 *
	 * @return bool
	 */
	private function is_new_post_screen( $screen ) {
		return is_object( $screen ) && isset( $screen->base, $screen->action ) && 'post' === $screen->base && 'add' === $screen->action;
	}

	/**
	 * Returns the current shared AI admin screen context.
	 *
	 * @param mixed $screen Current screen.
	 *
	 * @return array
	 */
	private function screen_context( $screen ) {
		if ( ! is_object( $screen ) ) {
			return array(
				'mode'        => '',
				'integration' => false,
			);
		}
		if ( $this->is_new_post_screen( $screen ) ) {
			return array(
				'mode'        => '',
				'integration' => false,
			);
		}

		$post_type   = ! empty( $screen->post_type ) ? sanitize_key( (string) $screen->post_type ) : '';
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		$page     = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$post_id  = $this->current_admin_post_id( $screen );
		$taxonomy = ! empty( $screen->taxonomy ) ? sanitize_key( (string) $screen->taxonomy ) : '';
		if ( $taxonomy ) {
			foreach ( $this->manager->integrations() as $candidate ) {
				$target = $candidate->target( 'taxonomy', $taxonomy );
				if ( $this->target_ui_available( $target ) && $target->list_enhance_enabled() ) {
					return array(
						'mode'        => $this->current_admin_term_id( $screen ) ? 'taxonomy' : 'list',
						'integration' => $candidate,
						'target'      => $target,
					);
				}
			}
		}

		$post_target = $integration ? $integration->target( 'post' ) : false;
		if ( $integration && $this->target_ui_available( $post_target ) && $post_id && get_post_type( $post_id ) === $post_type ) {
			return array(
				'mode'        => 'editor',
				'integration' => $integration,
			);
		}
		if ( $integration && $this->target_ui_available( $post_target ) && 'post' === $screen->base ) {
			return array(
				'mode'        => 'editor',
				'integration' => $integration,
			);
		}
		if ( $integration && $this->target_list_enabled( $integration ) && 'edit' === $screen->base ) {
			return array(
				'mode'        => 'list',
				'integration' => $integration,
			);
		}

		foreach ( class_exists( 'IC_AI_Bulk_Check', false ) ? $this->manager->integrations() : array() as $registered_integration ) {
			$check_target = $registered_integration->target( 'post' );
			if ( IC_AI_Bulk_Check::page_slug( $registered_integration ) === $page && IC_AI_Bulk_Check::available( $check_target ) ) {
				return array(
					'mode'        => 'check',
					'integration' => $registered_integration,
					'target'      => $check_target,
				);
			}
		}
		foreach ( $this->manager->integrations() as $registered_integration ) {
			if ( $page === $this->review_page_slug( $registered_integration ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only review routing.
				$review_key    = isset( $_GET['target_key'] ) ? sanitize_text_field( wp_unslash( $_GET['target_key'] ) ) : '';
				$review_target = $review_key ? $this->manager->target( $review_key ) : $registered_integration->target( 'post' );
				if ( ! $review_target instanceof IC_AI_Target || $review_target->integration() !== $registered_integration || ! $this->target_ui_available( $review_target ) || ! $review_target->list_enhance_enabled() ) {
					continue;
				}
				return array(
					'mode'        => 'review',
					'integration' => $registered_integration,
					'target'      => $review_target,
				);
			}
		}

		return array(
			'mode'        => '',
			'integration' => false,
		);
	}

	/**
	 * Checks whether the current list screen hides the shared AI column.
	 *
	 * Missing screen or core column helpers fail open so direct calls retain the
	 * existing visible behavior.
	 *
	 * @param mixed $screen Current screen.
	 *
	 * @return bool
	 */
	private function is_ai_list_ui_hidden( $screen = null ) {
		if ( null === $screen && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
		}
		if ( ! is_object( $screen ) || ! function_exists( 'get_hidden_columns' ) ) {
			return false;
		}
		$context = $this->screen_context( $screen );
		if ( 'list' !== ( $context['mode'] ?? '' ) ) {
			return false;
		}

		return in_array( 'ic_ai_enhance', (array) get_hidden_columns( $screen ), true );
	}

	/**
	 * Returns the list-aware field JS config for one integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $target      Optional target.
	 *
	 * @return array
	 */
	private function integration_field_config( $integration, $target = null ) {
		if ( $target instanceof IC_AI_Target ) {
			$field_config = array();
			foreach ( $target->field_map() as $field_key => $field ) {
				if ( 'term_field' === ( $field['type'] ?? '' ) && empty( $field['input_selector'] ) ) {
					$field['input_selector'] = 'description' === ( $field['term_field'] ?? '' ) ? '#description' : '#tag-name';
				}
				$field_config[ $field_key ] = $this->js_field_config( $field, $field_key ); }
			return $field_config;
		}
		$enabled_fields = array_merge(
			$this->manager->client()->enabled_field_map( $integration ),
			$this->manager->client()->custom_meta_field_map( $integration, 'enhance' )
		);
		$field_config   = array();

		foreach ( $enabled_fields as $field_key => $field ) {
			$field_config[ $field_key ] = $this->js_field_config( $field, $field_key );
		}

		return $field_config;
	}

	/**
	 * Registers the shared AI list-table column.
	 *
	 * @param array $columns Existing columns.
	 *
	 * @return array
	 */
	public function register_list_column( $columns ) {
		$columns = is_array( $columns ) ? $columns : array();
		unset( $columns['ic_ai_enhance'] );
		$columns['ic_ai_enhance'] = __( 'impleCode AI', 'ecommerce-product-catalog' );

		return $columns;
	}

	/**
	 * Adds the AI column to registered taxonomy list tables.
	 *
	 * @param array $columns Existing columns.
	 *
	 * @return array
	 */
	public function register_taxonomy_list_column( $columns ) {
		$columns                  = is_array( $columns ) ? $columns : array();
		$columns['ic_ai_enhance'] = __( 'impleCode AI', 'ecommerce-product-catalog' );
		return $columns;
	}

	/**
	 * Renders taxonomy target status and row action.
	 *
	 * @param string $output      Existing output.
	 * @param string $column_name Column name.
	 * @param int    $term_id     Term ID.
	 *
	 * @return string
	 */
	public function render_taxonomy_list_column( $output, $column_name, $term_id ) {
		if ( 'ic_ai_enhance' !== $column_name ) {
			return $output;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is read-only admin routing; every related mutation verifies its action nonce and required edit capability.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core verifies the taxonomy bulk-action nonce before invoking this callback; this value only resolves the edited taxonomy.
		$taxonomy = isset( $_REQUEST['taxonomy'] ) ? sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ) : '';
		$target   = $this->find_taxonomy_target( $taxonomy );
		if ( ! $this->target_ui_available( $target ) || ! $this->can_edit_target( $target, $term_id ) ) {
			return '';
		}
		$preview   = $this->target_saved_preview( $target, $term_id );
		$has_draft = ! empty( $preview['fields'] ) || ! empty( $preview['questions'] );
		$locked    = $this->task_blocks_target_review( $target );
		$state     = $this->enhancement_state( $term_id, $target );
		$label     = $has_draft ? __( 'Review Suggestion', 'ecommerce-product-catalog' ) : ( 'none' === $state ? __( 'Enhance', 'ecommerce-product-catalog' ) : __( 'Enhance Again', 'ecommerce-product-catalog' ) );
		$note      = 'stale' === $state ? ' <span class="ic-ai-enhance-state">' . esc_html__( 'Edited since last enhancement', 'ecommerce-product-catalog' ) . '</span>' : '';
		$action    = $has_draft ? 'review' : 'preview';
		$url       = '#';
		if ( $has_draft ) {
			$url = add_query_arg(
				array(
					'target_key' => $target->key(),
					'object_id'  => absint( $term_id ),
				),
				$this->review_page_url( $target->integration() )
			);
		}
		$disabled = $has_draft && $locked ? ' disabled aria-disabled="true" tabindex="-1"' : '';
		return '<div class="ic-ai-list-cell" data-post-id="' . esc_attr( (string) $term_id ) . '" data-object-id="' . esc_attr( (string) $term_id ) . '" data-target-key="' . esc_attr( $target->key() ) . '"><button type="button" class="button button-secondary ic-ai-list-action' . ( $disabled ? ' disabled' : '' ) . '" data-action="' . esc_attr( $action ) . '" data-target-key="' . esc_attr( $target->key() ) . '" data-object-id="' . esc_attr( (string) $term_id ) . '"' . ( '#' !== $url ? ' data-review-url="' . esc_attr( $url ) . '"' : '' ) . $disabled . '>' . esc_html( $label ) . '</button>' . ( $has_draft ? '' : ' ' . $this->credit_usage_indicator( 1 ) ) . $note . '<div class="ic-ai-list-feedback" aria-live="polite"></div></div>';
	}

	/**
	 * Handles taxonomy bulk enhancement fallback.
	 *
	 * @param string $redirect_url Redirect URL.
	 * @param string $action       Bulk action.
	 * @param array  $term_ids     Selected term IDs.
	 * @return string
	 */
	public function handle_taxonomy_bulk_action( $redirect_url, $action, $term_ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_url;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core verifies the taxonomy bulk-action nonce before invoking this callback; this value only resolves the edited taxonomy.
		$taxonomy = isset( $_REQUEST['taxonomy'] ) ? sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ) : '';
		$target   = $this->find_taxonomy_target( $taxonomy );
		$ids      = is_array( $term_ids ) ? array_values( array_filter( array_map( 'absint', $term_ids ) ) ) : array();
		if ( ! $target || empty( $ids ) || ! current_user_can( $target->edit_capability() ) ) {
			return $redirect_url;
		}
		$task = $this->start_list_task( $target->integration(), 'selected', $ids, true, '', 'preview', $target );
		return is_wp_error( $task ) ? add_query_arg( 'ic_ai_error', rawurlencode( $task->get_error_message() ), $redirect_url ) : add_query_arg( 'ic_ai_task', rawurlencode( $task['id'] ), $redirect_url );
	}

	/**
	 * Renders taxonomy list actions after the terms table.
	 *
	 * @return void
	 */
	public function render_taxonomy_list_actions_panel() {
		$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$taxonomy = $screen && ! empty( $screen->taxonomy ) ? sanitize_key( $screen->taxonomy ) : '';
		$target   = $this->find_taxonomy_target( $taxonomy );
		if ( ! $this->target_ui_available( $target ) || ! $target->list_enhance_enabled() ) {
			return;
		}
		$count        = $this->display_scope_count( $target->integration(), $target );
		$review_count = $this->saved_preview_count( $target );
		$review_url   = $this->review_page_url( $target->integration(), $target );
		$locked       = $this->task_blocks_target_review( $target );
		$review_attrs = $locked ? ' disabled aria-disabled="true" tabindex="-1"' : '';
		$review_class = ( $review_count ? '' : ' disabled' ) . ( $locked ? ' disabled' : '' );
		$hidden_attr  = $this->is_ai_list_ui_hidden( $screen ) ? ' hidden' : '';
		$html         = sprintf( '<div class="ic-ai-list-panel"%13$s data-target-key="%1$s" data-selection-selector="delete_tags[]"><span class="ic-ai-list-panel-label">%2$s</span><span class="ic-ai-list-actions" data-post-type="%3$s" data-target-key="%1$s" data-scope-count="%4$d" data-scope-label="%5$s" data-review-count="%6$d"><a href="#" class="button button-primary ic-ai-list-start">%7$s</a> %12$s <a href="%8$s" class="button button-secondary ic-ai-review-link%9$s"%10$s>%11$s</a><span class="ic-ai-list-progress" aria-live="polite"></span></span></div>', esc_attr( $target->key() ), esc_html__( 'impleCode AI', 'ecommerce-product-catalog' ), esc_attr( $target->post_type() ), $count, esc_attr( $target->label() ), $review_count, esc_html( $this->build_primary_action_label( $count, $this->item_labels( $target->integration(), $target ) ) ), esc_url( $review_url ), $review_class, $review_attrs, esc_html( $this->build_review_action_label( $review_count ) ), $this->credit_usage_indicator( $count ), $hidden_attr );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup is escaped while built.
		echo $html;
	}

	/**
	 * Renders controls only on saved taxonomy edit screens, never Add New.
	 *
	 * @param WP_Term $term Term object.
	 */
	public function render_taxonomy_edit_control( $term ) {
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		$target = $this->find_taxonomy_target( $term->taxonomy );
		if ( ! $this->target_ui_available( $target ) || ! $this->can_edit_target( $target, $term->term_id ) ) {
			return;
		}
		wp_nonce_field( 'ic_ai_target_' . $target->key(), 'ic_ai_target_nonce' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator().
		printf( '<tr class="form-field"><th scope="row"><label>%s</label></th><td><div class="ic-ai-metabox" data-target-key="%s" data-object-id="%d"><p class="ic-ai-action-row"><button type="button" class="button button-secondary ic-ai-preview-button" data-target-key="%s" data-object-id="%d">%s</button> %s</p><div class="ic-ai-preview-results" aria-live="polite"></div><p class="description">%s</p></div></td></tr>', esc_html__( 'impleCode AI', 'ecommerce-product-catalog' ), esc_attr( $target->key() ), absint( $term->term_id ), esc_attr( $target->key() ), absint( $term->term_id ), esc_html__( 'Enhance', 'ecommerce-product-catalog' ), $this->credit_usage_indicator( 1 ), esc_html__( 'Preview AI-generated category changes before applying them.', 'ecommerce-product-catalog' ) );
	}

	/**
	 * Resolves a taxonomy target by its registered taxonomy identity.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return IC_AI_Target|false
	 */
	private function find_taxonomy_target( $taxonomy ) {
		$taxonomy = sanitize_key( (string) $taxonomy );
		foreach ( $this->manager->targets() as $target ) {
			if ( $target instanceof IC_AI_Target && 'taxonomy' === $target->kind() && $taxonomy === $target->taxonomy() ) {
				return $target;
			}
		}
		return false;
	}

	/**
	 * Renders the shared AI list-table column.
	 *
	 * @param string $column_name Column name.
	 * @param int    $post_id     Post ID.
	 *
	 * @return void
	 */
	public function render_list_column( $column_name, $post_id ) {
		if ( 'ic_ai_enhance' !== $column_name ) {
			return;
		}

		$post_type   = get_post_type( $post_id );
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		if ( ! $integration || ! $this->target_list_enabled( $integration ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$saved_preview = $this->saved_preview_response( $post_id, $integration );
		$has_preview   = ! empty( $saved_preview['fields'] ) || ! empty( $saved_preview['questions'] );
		$locked        = $this->task_blocks_target_review( $integration->target( 'post' ) );
		$state         = $this->enhancement_state( $post_id, $integration );
		$button_label  = 'none' === $state ? __( 'Enhance', 'ecommerce-product-catalog' ) : __( 'Enhance Again', 'ecommerce-product-catalog' );
		$pdf_cell      = $this->list_pdf_cell( $integration, (int) $post_id );
		?>
		<div class="ic-ai-list-cell" data-post-id="<?php echo esc_attr( (string) $post_id ); ?>" data-post-type="<?php echo esc_attr( $integration->post_type() ); ?>" data-target-key="<?php echo esc_attr( $integration->target( 'post' ) ? $integration->target( 'post' )->key() : '' ); ?>"<?php echo $pdf_cell['attrs']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes are escaped by list_pdf_cell(). ?>>
			<p class="ic-ai-list-cell-actions">
				<?php if ( $has_preview ) : ?>
					<a class="button button-secondary ic-ai-list-action<?php echo $locked ? ' disabled' : ''; ?>" data-action="review"<?php echo $locked ? ' aria-disabled="true" tabindex="-1"' : ''; ?> data-review-url="<?php echo esc_url( $this->single_review_url( $integration, $post_id ) ); ?>" href="<?php echo esc_url( $this->single_review_url( $integration, $post_id ) ); ?>">
						<?php esc_html_e( 'Review Suggestion', 'ecommerce-product-catalog' ); ?>
					</a>
				<?php else : ?>
					<span class="ic-ai-list-credit-action">
						<button type="button" class="button button-secondary ic-ai-list-action" data-action="preview">
							<?php echo esc_html( $button_label ); ?>
						</button>
						<?php echo $this->credit_usage_indicator( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?>
					</span>
				<?php endif; ?>
				<?php echo $pdf_cell['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Tag and reason are escaped by list_pdf_cell(). ?>
				<?php if ( 'stale' === $state ) : ?>
					<span class="ic-ai-enhance-state"><?php esc_html_e( 'Edited since last enhancement', 'ecommerce-product-catalog' ); ?></span>
				<?php endif; ?>
			</p>
			<div class="ic-ai-list-feedback" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Returns a list row's attached-PDF tag and reason (states B and C), or an empty string.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Post ID.
	 *
	 * @return array {attrs, html}
	 */
	private function list_pdf_cell( $integration, $post_id ) {
		$out    = array(
			'attrs' => '',
			'html'  => '',
		);
		$target = $integration->target( 'post' );
		if ( ! $this->bulk_pdf_available( $target ) ) {
			return $out;
		}
		$rows = $this->list_pdf_rows( $target );
		$row  = isset( $rows[ $post_id ] ) ? $rows[ $post_id ] : null;
		if ( null !== $row && 'none' !== $row['bucket'] ) {
			$out['attrs'] = sprintf( ' data-ic-ai-pdf="%1$s" data-ic-ai-pdf-cost="%2$d" data-ic-ai-pdf-group="%3$s"', esc_attr( $row['bucket'] ), (int) $row['cost'], esc_attr( $row['group'] ) ) . ( ! empty( $row['local'] ) ? ' data-ic-ai-pdf-read="1"' : '' );
			$out['html']  = '<span class="ic-ai-pdf-tag">' . esc_html( $this->bulk_pdf_text( 'tag' ) ) . '</span>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
		$filter = isset( $_GET['ic_ai_pdf'] ) && is_string( $_GET['ic_ai_pdf'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_pdf'] ) ) : '';
		if ( 'unusable' === $filter ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
			$task     = isset( $_GET['ic_ai_pdf_task'] ) && is_string( $_GET['ic_ai_pdf_task'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_pdf_task'] ) ) : '';
			$unusable = $this->unusable_pdf_ids( $target, $task );
			if ( isset( $unusable[ $post_id ] ) ) {
				$out['html'] .= ' <span class="ic-ai-pdf-reason">' . esc_html( $this->bulk_pdf_reason( $unusable[ $post_id ] ) ) . '</span>';
			}
		}

		return $out;
	}

	/**
	 * Renders shared AI list-screen actions inside the top posts tablenav.
	 *
	 * @param string $which Tablenav position.
	 *
	 * @return void
	 */
	public function render_list_actions_tablenav( $which ) {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$context     = $this->screen_context( $screen );
		$integration = ! empty( $context['integration'] ) ? $context['integration'] : false;

		if ( 'top' !== $which || ! $integration || 'list' !== $context['mode'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared AI list actions are escaped while building the HTML string.
		echo $this->render_list_actions_box( $integration );
	}

	/**
	 * Returns shared AI list-screen action markup for one integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return string
	 */
	private function render_list_actions_box( $integration ) {
		$target = $integration->target( 'post' );
		if ( ! $this->target_ui_available( $target ) || ! $target->list_enhance_enabled() ) {
			return '';
		}

		$scope_count  = $this->display_scope_count( $integration );
		$scope_label  = $this->plural_label( $integration );
		$review_count = $this->saved_preview_count( $integration->post_type() );
		$locked       = $target instanceof IC_AI_Target && $this->task_blocks_target_review( $target );
		$review_attrs = $locked ? ' disabled aria-disabled="true" tabindex="-1"' : '';
		$review_class = ( $review_count ? '' : ' disabled' ) . ( $locked ? ' disabled' : '' );
		$hidden_attr  = $this->is_ai_list_ui_hidden() ? ' hidden' : '';
		$pdf_toggle   = $this->render_list_pdf_toggle( $integration, $locked, $locked && $this->task_runs_attached_pdfs( $target ) );
		$pdf_after    = ( '' !== $pdf_toggle ? '<div class="ic-ai-pdf-breakdown" hidden></div><div class="ic-ai-pdf-warning" hidden></div>' : '' ) . $this->render_list_run_summary( $target );
		$bulk_check   = $this->manager->bulk_check();
		if ( null !== $bulk_check ) {
			$pdf_state  = $this->list_pdf_state( $integration );
			$pdf_after .= $bulk_check->render_list_line( $integration, $locked, isset( $pdf_state['scope']['check'] ) ? $pdf_state['scope']['check'] : null );
		}

		return sprintf(
			'<div class="ic-ai-list-panel"%13$s data-target-key="%2$s"><span class="ic-ai-list-panel-label">%1$s</span><span class="ic-ai-list-actions" data-post-type="%3$s" data-target-key="%2$s" data-scope-count="%4$d" data-scope-label="%5$s" data-review-count="%6$d"><a href="#" class="button button-primary ic-ai-list-start">%7$s</a> %12$s <a href="%8$s" class="button button-secondary ic-ai-review-link%9$s"%10$s>%11$s</a> <span class="ic-ai-list-progress" aria-live="polite"></span></span>%14$s</div>',
			esc_html__( 'impleCode AI', 'ecommerce-product-catalog' ),
			esc_attr( $target instanceof IC_AI_Target ? $target->key() : '' ),
			esc_attr( $integration->post_type() ),
			(int) $scope_count,
			esc_attr( $scope_label ),
			(int) $review_count,
			esc_html( $this->build_primary_action_label( $scope_count, $this->item_labels( $integration ) ) ),
			esc_url( $this->review_page_url( $integration ) ),
			$review_class,
			$review_attrs,
			esc_html( $this->build_review_action_label( $review_count ) ),
			$this->credit_usage_indicator( $scope_count ) . $pdf_toggle,
			$hidden_attr,
			$pdf_after
		);
	}

	/**
	 * Renders the AI-enhance status filter dropdown in the list-table tablenav.
	 *
	 * @return void
	 */
	public function render_enhance_status_filter() {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$context     = $this->screen_context( $screen );
		$integration = ! empty( $context['integration'] ) ? $context['integration'] : false;

		if ( ! $integration || 'list' !== $context['mode'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
		$current     = isset( $_GET['ic_ai_status'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_status'] ) ) : '';
		$options     = array(
			''         => __( '&mdash; All impleCode AI statuses &mdash;', 'ecommerce-product-catalog' ),
			'enhanced' => __( 'Suggestions applied', 'ecommerce-product-catalog' ),
			'draft'    => __( 'Suggestions pending review', 'ecommerce-product-catalog' ),
			'none'     => __( 'Not processed', 'ecommerce-product-catalog' ),
		);
		$hidden_attr = $this->is_ai_list_ui_hidden( $screen ) ? ' hidden' : '';
		?>
		<span class="ic-ai-status-filter"<?php echo $hidden_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static boolean attribute. ?>>
			<select name="ic_ai_status">
				<?php foreach ( $options as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</span>
		<?php
	}

	/**
	 * Filters the list-table main query by AI-enhance status.
	 *
	 * @param WP_Query $query Query.
	 *
	 * @return void
	 */
	public function filter_by_enhance_status( $query ) {
		if ( ! is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		if ( ! is_scalar( $post_type ) ) {
			return;
		}
		$post_type   = (string) $post_type;
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		if ( ! $integration || ! $this->target_list_enabled( $integration ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
		$pdf_filter = isset( $_GET['ic_ai_pdf'] ) && is_string( $_GET['ic_ai_pdf'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_pdf'] ) ) : '';
		if ( 'unusable' === $pdf_filter && $this->bulk_pdf_available( $integration->target( 'post' ) ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
			$pdf_task = isset( $_GET['ic_ai_pdf_task'] ) && is_string( $_GET['ic_ai_pdf_task'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_pdf_task'] ) ) : '';
			$unusable = array_keys( $this->unusable_pdf_ids( $integration->target( 'post' ), $pdf_task ) );
			$query->set( 'post__in', empty( $unusable ) ? array( 0 ) : $unusable );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter selection.
		$status     = isset( $_GET['ic_ai_status'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_status'] ) ) : '';
		$meta_query = $this->enhance_status_meta_query( $status );
		if ( empty( $meta_query ) ) {
			return;
		}

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Returns the list-query meta clause for one AI status filter value.
	 *
	 * @param string $status AI status value.
	 *
	 * @return array
	 */
	private function enhance_status_meta_query( $status ) {
		$status = sanitize_key( (string) $status );

		if ( 'enhanced' === $status ) {
			return array(
				array(
					'key'     => self::ENHANCED_META_KEY,
					'compare' => 'EXISTS',
				),
			);
		}
		if ( 'draft' === $status ) {
			return array(
				array(
					'key'     => self::SAVED_PREVIEW_META_KEY,
					'compare' => 'EXISTS',
				),
			);
		}
		if ( 'none' === $status ) {
			return array(
				'relation' => 'AND',
				array(
					'key'     => self::ENHANCED_META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::SAVED_PREVIEW_META_KEY,
					'compare' => 'NOT EXISTS',
				),
			);
		}

		return array();
	}

	/**
	 * Registers the shared AI list-table bulk action.
	 *
	 * @param array $actions Bulk actions.
	 *
	 * @return array
	 */
	public function register_bulk_action( $actions ) {
		if ( $this->is_ai_list_ui_hidden() ) {
			return $actions;
		}

		$actions[ self::BULK_ACTION ] = __( 'Enhance', 'ecommerce-product-catalog' );

		return $actions;
	}

	/**
	 * Provides a non-JS fallback for the shared AI bulk action.
	 *
	 * @param string $redirect_url Redirect URL.
	 * @param string $action       Bulk action.
	 * @param array  $post_ids     Selected post IDs.
	 *
	 * @return string
	 */
	public function handle_bulk_action_fallback( $redirect_url, $action, $post_ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_url;
		}

		$post_ids = is_array( $post_ids ) ? array_map( 'absint', $post_ids ) : array();
		$post_ids = array_values( array_filter( $post_ids ) );
		if ( empty( $post_ids ) ) {
			return $redirect_url;
		}

		$post_type   = get_post_type( $post_ids[0] );
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		if ( ! $integration || ! $this->target_list_enabled( $integration ) ) {
			return $redirect_url;
		}

		$task = $this->start_list_task( $integration, 'selected', $post_ids, true, '' );
		if ( is_wp_error( $task ) ) {
			return add_query_arg( 'ic_ai_error', rawurlencode( $task->get_error_message() ), $redirect_url );
		}

		return add_query_arg( 'ic_ai_task', rawurlencode( $task['id'] ), $redirect_url );
	}

	/**
	 * Processes nonce-protected review-page actions before assets or markup render.
	 *
	 * @return void
	 */
	public function handle_review_page_load() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing values are validated before the reset action is processed.
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing values are validated before the reset action is processed.
		$page        = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		if ( ! $integration || $page !== $this->review_page_slug( $integration ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence is checked before check_admin_referer() validates the action.
		$target_key = isset( $_GET['target_key'] ) ? sanitize_text_field( wp_unslash( $_GET['target_key'] ) ) : '';
		$target     = $target_key ? $this->manager->target( $target_key ) : $integration->target( 'post' );
		if ( ! $target || $target->integration() !== $integration || ! $this->target_ui_available( $target ) || ! $target->list_enhance_enabled() || ! current_user_can( $target->edit_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}
		$active = $this->resolve_target_active_task( $target );
		if ( ! empty( $active ) ) {
			wp_safe_redirect( add_query_arg( 'ic_ai_locked', 1, $this->target_list_url( $integration, $target ) ) );
			exit;
		}
		// register_review_pages() hides this page with remove_submenu_page(), which deletes the entry
		// get_admin_page_title() reads, so core cannot resolve a title. Supplying it here keeps
		// wp-admin/admin-header.php from rendering an empty browser title.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Setting the admin page title on load- is the core idiom for a screen removed from the menu.
		$GLOBALS['title'] = __( 'AI Review', 'ecommerce-product-catalog' );
		if ( empty( $_GET['ic_ai_reset_skips'] ) ) {
			return;
		}

		check_admin_referer( 'ic_ai_reset_skips_' . ( 'taxonomy' === $target->kind() ? $target->key() : $post_type ) );
		$this->clear_review_skips( 'taxonomy' === $target->kind() ? $target->key() : $target->post_type() );
		wp_safe_redirect( $this->review_page_url( $integration, $target ) );
		exit;
	}

	/**
	 * Renders the hidden shared AI review page.
	 *
	 * @return void
	 */
	public function render_review_page() {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$context     = $this->screen_context( $screen );
		$integration = ! empty( $context['integration'] ) ? $context['integration'] : false;

		if ( ! $integration ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}
		// Taxonomy review pages use the same hidden page but route by exact target key.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only review routing.
		$requested_target_key = isset( $_GET['target_key'] ) ? sanitize_text_field( wp_unslash( $_GET['target_key'] ) ) : '';
		$requested_target     = $requested_target_key ? $this->manager->target( $requested_target_key ) : $integration->target( 'post' );
		if ( ! $requested_target instanceof IC_AI_Target || $requested_target->integration() !== $integration || ! $this->target_ui_available( $requested_target ) || ! $requested_target->list_enhance_enabled() || ! current_user_can( $requested_target->edit_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}
		if ( ! empty( $this->resolve_target_active_task( $requested_target ) ) ) {
			wp_safe_redirect( add_query_arg( 'ic_ai_locked', 1, $this->target_list_url( $integration, $requested_target ) ) );
			exit;
		}
		if ( $requested_target instanceof IC_AI_Target && 'taxonomy' === $requested_target->kind() ) {
			$this->render_taxonomy_review_page( $requested_target );
			return;
		}

		$post_type = $integration->post_type();

		$single_post_id = $this->requested_review_post_id();
		if ( $single_post_id ) {
			$this->render_single_review_screen( $integration, $single_post_id );

			return;
		}

		$edit_post_id      = $this->requested_edit_answers_post_id( $integration );
		$list_url          = admin_url( 'edit.php?post_type=' . $post_type );
		$item_count        = $this->ordinary_review_count( $post_type );
		$awaiting_ids      = $this->awaiting_refine_post_ids( $post_type );
		$awaiting_count    = count( $awaiting_ids );
		$all_preview_count = $this->saved_preview_count( $post_type );
		$active_task       = $this->active_task_summary( $integration );
		$refine_active     = $this->is_active_refine_task( $active_task );
		if ( 0 === $all_preview_count ) {
			$this->clear_review_skips( $post_type );
		}
		$post           = $edit_post_id ? get_post( $edit_post_id ) : $this->next_review_post( $post_type );
		$pending_count  = $this->pending_review_count( $post_type );
		$review_filter  = '' !== $this->requested_review_filter() || $all_preview_count > 0 ? $this->review_queue_filter( $post_type ) : null;
		$skipped_count  = max( 0, $item_count - ( null !== $review_filter ? count( $review_filter['all'] ) : $pending_count ) );
		$remaining_text = $this->review_remaining_text( $pending_count, $skipped_count );
		?>
		<div class="wrap ic-ai-review-screen">
			<h1><?php echo esc_html( $this->build_review_action_label( $all_preview_count ) ); ?></h1>
			<p><a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Back to list', 'ecommerce-product-catalog' ); ?></a></p>
			<?php echo null !== $review_filter && ! $edit_post_id ? $this->render_review_filter_line( $integration, $review_filter ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filter line is escaped by render_review_filter_line(). ?><?php if ( 0 === $all_preview_count ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'There are no suggestions pending review right now.', 'ecommerce-product-catalog' ); ?></p></div>
			<?php elseif ( ! $post instanceof WP_Post ) : ?>
				<?php if ( $skipped_count > 0 ) : ?>
					<div class="notice notice-info inline">
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: number of skipped suggestions. */
									_n( 'You skipped %s suggestion.', 'You skipped %s suggestions.', (int) $skipped_count, 'ecommerce-product-catalog' ),
									number_format_i18n( (int) $skipped_count )
								)
							);
							?>
						</p>
						<p><a href="<?php echo esc_url( $this->reset_review_skips_url( $integration ) ); ?>"><?php esc_html_e( 'Show skipped suggestions', 'ecommerce-product-catalog' ); ?></a></p>
					</div>
				<?php endif; ?>
			<?php else : ?>
				<div class="ic-ai-review-card" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>" data-target-key="<?php echo esc_attr( $integration->target( 'post' ) ? $integration->target( 'post' )->key() : '' ); ?>">
					<h2>
						<a href="<?php echo esc_url( get_edit_post_link( $post->ID, 'raw' ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
					</h2>
						<?php echo $this->review_question_box_html( $this->review_source_view( $integration->target( 'post' ), $post->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?>
						<p class="description"><?php echo esc_html( $remaining_text ); ?></p>
					<?php echo $this->render_saved_preview_form( $post->ID, $integration, 'review' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared AI preview form is escaped by helper methods. ?>
					<p class="ic-ai-review-actions">
						<button type="button" class="button button-secondary ic-ai-run-again"><?php esc_html_e( 'Enhance Again', 'ecommerce-product-catalog' ); ?></button>
						<?php echo $this->credit_usage_indicator( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?>
						<button type="button" class="button ic-ai-skip-review"><?php esc_html_e( 'Skip', 'ecommerce-product-catalog' ); ?></button>
					</p>
				</div>
			<?php endif; ?>
			<?php if ( ( 0 === $pending_count && $awaiting_count > 0 ) || ! empty( $active_task ) ) : ?>
				<div class="ic-ai-refine-actions" data-post-type="<?php echo esc_attr( $post_type ); ?>">
					<p>
						<?php if ( 0 === $pending_count && $awaiting_count > 0 && ! $refine_active ) : ?>
							<button type="button" class="button button-primary ic-ai-start-refine">
								<?php
								$awaiting_labels = $this->item_labels( $integration );
								/* translators: 1: formatted item count, 2: registered item label (singular for one item, plural otherwise). */
								echo esc_html( sprintf( __( 'Enhance %1$s %2$s with answers', 'ecommerce-product-catalog' ), number_format_i18n( (int) $awaiting_count ), 1 === (int) $awaiting_count ? $awaiting_labels['singular'] : $awaiting_labels['plural'] ) );
								?>
							</button>
							<?php echo $this->credit_usage_indicator( $awaiting_count ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?>
						<?php endif; ?>
						<span class="ic-ai-list-progress" aria-live="polite"></span>
					</p>
					<?php if ( 0 === $pending_count && $awaiting_count > 0 && ! $refine_active ) : ?>
						<details class="ic-ai-edit-answers">
							<summary><?php esc_html_e( 'Edit answers', 'ecommerce-product-catalog' ); ?></summary>
							<ul>
								<?php foreach ( $awaiting_ids as $awaiting_post_id ) : ?>
									<li><a href="<?php echo esc_url( $this->edit_answers_url( $integration, $awaiting_post_id ) ); ?>"><?php echo esc_html( get_the_title( $awaiting_post_id ) ); ?></a></li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the single-item shared AI review screen.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Requested post ID.
	 *
	 * @return void
	 */
	private function render_single_review_screen( $integration, $post_id ) {
		$post_type = $integration->post_type();
		$list_url  = admin_url( 'edit.php?post_type=' . $post_type );
		$post      = get_post( $post_id );

		if ( ! $post instanceof WP_Post || get_post_type( $post ) !== $post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}

		$saved         = $this->saved_preview_response( $post_id, $integration );
		$source_view   = $this->review_source_view( $integration->target( 'post' ), $post_id );
		$has_preview   = ! empty( $saved['fields'] ) || $this->review_source_has_rows( $source_view );
		$has_questions = ! empty( $saved['questions'] );
		?>
		<div class="wrap ic-ai-review-screen">
			<h1><?php esc_html_e( 'Review Suggestion', 'ecommerce-product-catalog' ); ?></h1>
			<p><a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Back to list', 'ecommerce-product-catalog' ); ?></a></p>
			<div class="ic-ai-review-card" data-post-id="<?php echo esc_attr( (string) $post_id ); ?>" data-target-key="<?php echo esc_attr( $integration->target( 'post' ) ? $integration->target( 'post' )->key() : '' ); ?>">
				<h2>
					<a href="<?php echo esc_url( get_edit_post_link( $post_id, 'raw' ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
				</h2>
				<?php
				// SOURCE-PHASE7B R: with the check available the content below becomes the Suggestions tab; without it nothing changes.
				$review_check = $this->review_check_data( $integration->target( 'post' ), $post_id );
				if ( null !== $review_check ) {
					ob_start();
				}
				if ( ! $has_preview ) :
					?>
					<?php if ( $has_questions ) : ?>
						<?php // Question-only draft: the model asked for clarification without proposing fields. Render the box so it can be answered from the single-review URL. ?>
						<div class="ic-ai-question-box" aria-live="polite"></div>
					<?php else : ?>
						<div class="notice notice-info inline"><p><?php esc_html_e( 'There is no suggestion pending review for this item anymore.', 'ecommerce-product-catalog' ); ?></p></div>
					<?php endif; ?>
					<p class="ic-ai-review-actions">
						<button type="button" class="button button-secondary ic-ai-run-again"><?php esc_html_e( 'Enhance Again', 'ecommerce-product-catalog' ); ?></button>
						<?php echo $this->credit_usage_indicator( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?>
						<a class="button ic-ai-cancel-review" href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Cancel', 'ecommerce-product-catalog' ); ?></a>
					</p>
					<div class="ic-ai-preview-feedback" aria-live="polite"></div>
				<?php else : ?>
					<?php echo $this->review_question_box_html( $source_view ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?>
					<?php echo $this->render_saved_preview_form( $post_id, $integration, 'review' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared AI preview form is escaped by helper methods. ?>
					<p class="ic-ai-review-actions">
						<button type="button" class="button button-secondary ic-ai-run-again"><?php esc_html_e( 'Enhance Again', 'ecommerce-product-catalog' ); ?></button>
						<?php echo $this->credit_usage_indicator( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?>
						<a class="button ic-ai-cancel-review" href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Cancel', 'ecommerce-product-catalog' ); ?></a>
					</p>
				<?php
				endif;
				if ( null !== $review_check ) {
					echo $this->render_review_tabs( $review_check, (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The captured Suggestions markup is escaped above; the tabs and R panel are escaped by their helpers.
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the taxonomy review page.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 */
	private function render_taxonomy_review_page( $target ) {
		$review_context = $this->taxonomy_review_context( $target );
		$explicit_id    = isset( $_GET['object_id'] ) ? absint( wp_unslash( $_GET['object_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only review routing; no state is changed.
		$term_id        = $explicit_id ? $explicit_id : absint( $review_context['current_object_id'] );
		if ( $explicit_id && ( ! $this->request_target_object( $target, $explicit_id ) || ! $this->can_edit_target( $target, $explicit_id ) ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) ); }
		$skipped = $this->review_skipped_ids( $target->key() );
		if ( $term_id && in_array( $term_id, $skipped, true ) ) {
			$term_id = 0;
		}
		if ( ! $term_id ) {
			$term_ids = get_terms(
				array(
					'taxonomy'   => $target->taxonomy(),
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			foreach ( is_wp_error( $term_ids ) ? array() : $term_ids as $candidate ) {
				$saved_candidate = $this->target_saved_preview( $target, $candidate );
				if ( ! in_array( absint( $candidate ), $skipped, true ) && empty( $saved_candidate['qa_answers'] ) && ( ! empty( $saved_candidate['fields'] ) || ! empty( $saved_candidate['questions'] ) ) ) {
					$term_id = absint( $candidate );
					break;
				}
			}
		}
		$term = $term_id ? get_term( $term_id, $target->taxonomy() ) : false;
		if ( ! $term_id ) {
			$reset       = $this->reset_review_skips_url( $target->integration(), $target );
			$awaiting    = $this->awaiting_taxonomy_review_ids( $target );
			$active_task = $review_context['active_task'];
			echo '<div class="wrap ic-ai-review-screen"><h1>' . esc_html__( 'Suggestion Review Complete', 'ecommerce-product-catalog' ) . '</h1><p>' . esc_html__( 'There are no more suggestions to review.', 'ecommerce-product-catalog' ) . '</p>' . ( ! empty( $skipped ) ? '<p><a href="' . esc_url( $reset ) . '">' . esc_html__( 'Show skipped suggestions', 'ecommerce-product-catalog' ) . '</a></p>' : '' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is read-only admin routing; every related mutation verifies its action nonce and required edit capability.
			if ( ( $awaiting || ! empty( $active_task ) ) && empty( $_GET['object_id'] ) ) {
				echo '<div class="ic-ai-refine-actions" data-target-key="' . esc_attr( $target->key() ) . '"><button type="button" class="button button-primary ic-ai-start-refine"' . ( ! empty( $active_task ) ? ' disabled="disabled"' : '' ) . '>' . esc_html( $this->taxonomy_refine_action_label( count( $awaiting ) ) ) . '</button> ' . $this->credit_usage_indicator( count( $awaiting ) ) . '<span class="ic-ai-list-progress" aria-live="polite"></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic fragment is escaped while building the markup.
			}
			echo '</div>';
			return;
		}
		if ( ! $term || is_wp_error( $term ) || ! $this->can_edit_target( $target, $term_id ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}
		$integration = $target->integration();
		$list_url    = $this->target_list_url( $integration, $target );
		$saved       = $this->target_saved_preview( $target, $term_id );
		?>
		<div class="wrap ic-ai-review-screen" data-target-key="<?php echo esc_attr( $target->key() ); ?>">
			<h1><?php esc_html_e( 'Review Suggestion', 'ecommerce-product-catalog' ); ?></h1>
			<p><a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Back to list', 'ecommerce-product-catalog' ); ?></a></p>
			<div class="ic-ai-review-card" data-object-id="<?php echo esc_attr( (string) $term_id ); ?>" data-target-key="<?php echo esc_attr( $target->key() ); ?>">
				<h2><a href="<?php echo esc_url( get_edit_term_link( $term_id, $target->taxonomy() ) ); ?>"><?php echo esc_html( $term->name ); ?></a></h2>
				<div class="ic-ai-question-box" aria-live="polite"></div>
				<?php
				if ( ! empty( $saved['fields'] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML is escaped at this point.
					echo $this->render_target_saved_preview_form( $target, $term_id, 'review' ); }
				?>
				<p class="ic-ai-review-actions"><button type="button" class="button ic-ai-skip-review"><?php esc_html_e( 'Skip', 'ecommerce-product-catalog' ); ?></button></p>
			</div>
			<?php
			$awaiting    = $this->awaiting_taxonomy_review_ids( $target );
			$active_task = $review_context['active_task']; if ( ( $awaiting || ! empty( $active_task ) ) && ! $review_context['single_mode'] ) :
				?>
				<div class="ic-ai-refine-actions" data-target-key="<?php echo esc_attr( $target->key() ); ?>"><button type="button" class="button button-primary ic-ai-start-refine" <?php disabled( ! empty( $active_task ) ); ?>><?php echo esc_html( $this->taxonomy_refine_action_label( count( $awaiting ) ) ); ?></button> <?php echo $this->credit_usage_indicator( count( $awaiting ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Indicator markup is escaped by credit_usage_indicator(). ?><span class="ic-ai-list-progress" aria-live="polite"></span></div><?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders a saved preview form for any target kind.
	 *
	 * @param IC_AI_Target $target    Target object.
	 * @param int          $object_id Object ID.
	 * @param string       $context   Form context.
	 *
	 * @return string
	 */
	private function render_target_saved_preview_form( $target, $object_id, $context ) {
		$saved = $this->target_saved_preview( $target, $object_id );
		if ( ! $this->has_non_empty_suggestion( $saved['fields'] ?? array() ) ) {
			return '<p class="description">' . esc_html__( 'No suggestion is available for this item.', 'ecommerce-product-catalog' ) . '</p>';
		}
		$html        = '<form class="ic-ai-saved-preview-form" data-object-id="' . esc_attr( (string) $object_id ) . '" data-target-key="' . esc_attr( $target->key() ) . '" data-context="' . esc_attr( $context ) . '">';
		$preferences = $this->apply_field_preferences( $target->key() );
		foreach ( $saved['fields'] as $field_key => $value ) {
			$field = isset( $target->field_map()[ $field_key ] ) ? $target->field_map()[ $field_key ] : array();
			if ( empty( $field ) ) {
				continue; }
			if ( $this->is_empty_suggestion( $value ) ) {
				// Kept hidden so the refine snapshot still carries the key; never applicable.
				$html .= '<div class="ic-ai-preview-field ic-ai-hidden" data-field-key="' . esc_attr( $field_key ) . '" data-ic-ai-empty="1"><textarea class="widefat ic-ai-preview-value ic-ai-hidden" rows="4">' . esc_textarea( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ) . '</textarea></div>';
				continue;
			}
			$checked = ! isset( $preferences[ $field_key ] ) || ! empty( $preferences[ $field_key ] );
			$html   .= '<div class="ic-ai-preview-field" data-field-key="' . esc_attr( $field_key ) . '"><label><input type="checkbox" class="ic-ai-apply-toggle"' . ( $checked ? ' checked="checked"' : '' ) . ' /> ' . esc_html( $field['label'] ?? $field_key ) . '</label><textarea class="widefat ic-ai-preview-value" rows="4">' . esc_textarea( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ) . '</textarea></div>';
		}
		$html .= '<p><button type="button" class="button button-primary ic-ai-apply-saved-preview">' . esc_html__( 'Apply selected changes', 'ecommerce-product-catalog' ) . '</button></p></form>';
		return $html;
	}

	/**
	 * Returns the requested single-mode review post ID.
	 *
	 * @return int
	 */
	private function requested_review_post_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		return isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
	}

	/**
	 * Returns the requested single-mode review term ID.
	 *
	 * @return int
	 */
	private function requested_review_term_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		return isset( $_GET['object_id'] ) ? absint( wp_unslash( $_GET['object_id'] ) ) : 0;
	}

	/**
	 * Returns the requested taxonomy draft whose answers are being edited.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 * @return int
	 */
	private function requested_edit_answers_term_id( $target ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only review screen routing.
		$term_id = isset( $_GET['ic_ai_edit_answers'] ) ? absint( wp_unslash( $_GET['ic_ai_edit_answers'] ) ) : 0;
		if ( ! $term_id || ! $target instanceof IC_AI_Target || 'taxonomy' !== $target->kind() || ! $this->request_target_object( $target, $term_id ) ) {
			return 0;
		}
		if ( ! $this->can_edit_target( $target, $term_id ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}
		$saved = $this->target_saved_preview( $target, $term_id );
		return ! empty( $saved['questions'] ) && ! empty( $saved['qa_answers'] ) ? $term_id : 0;
	}

	/**
	 * Returns an eligible answered draft selected for bulk-mode answer editing.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return int
	 */
	private function requested_edit_answers_post_id( $integration ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		$post_id = isset( $_GET['ic_ai_edit_answers'] ) ? absint( wp_unslash( $_GET['ic_ai_edit_answers'] ) ) : 0;
		if ( ! $post_id ) {
			return 0;
		}
		if ( $this->is_active_refine_task( $this->active_task_summary( $integration ) ) ) {
			return 0;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || get_post_type( $post ) !== $integration->post_type() ) {
			return 0;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ecommerce-product-catalog' ) );
		}

		return $this->is_awaiting_refine( $post_id, $integration ) ? $post_id : 0;
	}

	/**
	 * Returns the nonce-protected URL that resets the review skip list.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target      $target      Optional target.
	 *
	 * @return string
	 */
	private function reset_review_skips_url( $integration, $target = null ) {
		$target = $target instanceof IC_AI_Target ? $target : $integration->target( 'post' );
		return wp_nonce_url(
			add_query_arg( 'ic_ai_reset_skips', 1, $this->review_page_url( $integration, $target ) ),
			'ic_ai_reset_skips_' . ( 'taxonomy' === $target->kind() ? $target->key() : $integration->post_type() )
		);
	}

	/**
	 * Returns the next saved-preview post for one post type.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return WP_Post|null
	 */
	private function next_review_post( $post_type ) {
		$post_ids = $this->filtered_review_queue( $post_type );

		return ! empty( $post_ids[0] ) ? get_post( $post_ids[0] ) : null;
	}

	/**
	 * Returns the shared AI review-page slug.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return string
	 */
	private function review_page_slug( $integration ) {
		return 'ic-ai-review-' . sanitize_key( $integration->post_type() );
	}

	/**
	 * Returns the shared AI review page URL.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $target Optional target.
	 *
	 * @return string
	 */
	private function review_page_url( $integration, $target = null ) {
		$url = admin_url(
			add_query_arg(
				array(
					'post_type' => $integration->post_type(),
					'page'      => $this->review_page_slug( $integration ),
				),
				'edit.php'
			)
		);
		if ( $target instanceof IC_AI_Target ) {
			$url = add_query_arg( 'target_key', $target->key(), $url );
		}
		return $url;
	}

	/**
	 * Returns the single-mode shared AI review page URL for one post.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Post ID.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function single_review_url( $integration, $post_id ) {
		return add_query_arg( 'post_id', absint( $post_id ), $this->review_page_url( $integration ) );
	}

	/**
	 * Returns the bulk-mode answer-editing URL for one answered draft.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Post ID.
	 *
	 * @return string
	 */
	private function edit_answers_url( $integration, $post_id ) {
		return add_query_arg( 'ic_ai_edit_answers', absint( $post_id ), $this->review_page_url( $integration ) );
	}

	/**
	 * Returns the plural label for one integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return string
	 */
	private function plural_label( $integration ) {
		$label  = $integration->label();
		$object = get_post_type_object( $integration->post_type() );
		if ( $object && ! empty( $object->labels->name ) ) {
			$label = $object->labels->name;
		}

		return (string) $label;
	}

	/**
	 * Returns the number of items a query-scope list task would process, for display.
	 *
	 * Uses the same capability-filtered resolvers as start_list_task() so the
	 * displayed count matches the items (and AI Credits) the task would use. The
	 * count is memoized per request because the list panel and the localized list
	 * config both need it; the key includes the user, the post/term cache version
	 * and the query string, so content or filter changes resolve again.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $taxonomy    Taxonomy target for term lists, null for post lists.
	 *
	 * @return int
	 */
	private function display_scope_count( $integration, $taxonomy = null ) {
		$query       = $this->current_list_query_string();
		$is_taxonomy = $taxonomy instanceof IC_AI_Target && 'taxonomy' === $taxonomy->kind();
		$key         = implode(
			'|',
			array(
				$is_taxonomy ? $taxonomy->key() : 'post:' . $integration->post_type(),
				get_current_user_id(),
				wp_cache_get_last_changed( $is_taxonomy ? 'terms' : 'posts' ),
				$query,
			)
		);
		if ( ! isset( $this->display_scope_counts[ $key ] ) ) {
			if ( $is_taxonomy ) {
				$this->display_scope_counts[ $key ] = count( $this->query_scope_term_ids( $taxonomy, $query ) );
			} else {
				$this->display_scope_ids[ $key ]    = $this->query_scope_post_ids( $integration, $query );
				$this->display_scope_counts[ $key ] = count( $this->display_scope_ids[ $key ] );
			}
		}

		return $this->display_scope_counts[ $key ];
	}

	/**
	 * Returns the query-scope post IDs behind display_scope_count(), memoized per request.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return int[]
	 */
	private function display_scope_post_ids( $integration ) {
		$key = implode( '|', array( 'post:' . $integration->post_type(), get_current_user_id(), wp_cache_get_last_changed( 'posts' ), $this->current_list_query_string() ) );
		if ( ! isset( $this->display_scope_ids[ $key ] ) ) {
			$this->display_scope_count( $integration );
		}

		return isset( $this->display_scope_ids[ $key ] ) ? $this->display_scope_ids[ $key ] : array();
	}

	/**
	 * Returns the raw current admin list query string.
	 *
	 * @return string
	 */
	private function current_list_query_string() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw query string is preserved and sanitized per parameter by the scope resolvers after parse_str().
		return isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
	}

	/**
	 * Returns the largest checkbox selection size the current list page can produce.
	 *
	 * @param int               $scope_count Query-scope item count.
	 * @param IC_AI_Target|null $taxonomy    Taxonomy target for term lists, null for post lists.
	 *
	 * @return int
	 */
	private function selectable_row_limit( $scope_count, $taxonomy = null ) {
		global $wp_query;

		$scope_count = absint( $scope_count );
		if ( $taxonomy instanceof IC_AI_Target ) {
			$per_page = absint( get_user_option( 'edit_' . $taxonomy->taxonomy() . '_per_page' ) );

			return min( $scope_count, $per_page > 0 ? $per_page : 20 );
		}
		$rows = isset( $wp_query->post_count ) ? absint( $wp_query->post_count ) : 0;

		return $rows > 0 ? $rows : min( $scope_count, 100 );
	}

	/**
	 * Returns the current taxonomy term count.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 * @return int
	 */
	private function taxonomy_scope_count( $target ) {
		if ( ! $target instanceof IC_AI_Target || 'taxonomy' !== $target->kind() ) {
			return 0;
		}
		$count = wp_count_terms(
			array(
				'taxonomy'   => $target->taxonomy(),
				'hide_empty' => false,
			)
		);
		return is_wp_error( $count ) ? 0 : absint( $count );
	}

	/**
	 * Returns the saved-preview count for one post type.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int
	 */
	private function saved_preview_count( $post_type ) {
		if ( $post_type instanceof IC_AI_Target && 'taxonomy' === $post_type->kind() ) {
			$count    = 0;
			$term_ids = get_terms(
				array(
					'taxonomy'   => $post_type->taxonomy(),
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			foreach ( is_wp_error( $term_ids ) ? array() : (array) $term_ids as $term_id ) {
				$saved = $this->target_saved_preview( $post_type, $term_id );
				if ( ! empty( $saved['fields'] ) || ! empty( $saved['questions'] ) ) {
					++$count; }
			}
			return $count;
		}
		if ( $post_type instanceof IC_AI_Target ) {
			$post_type = $post_type->post_type();
		}
		return count( $this->reviewable_saved_preview_post_ids( $post_type ) );
	}

	/**
	 * Returns the ordinary review count, excluding answered drafts.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int
	 */
	private function ordinary_review_count( $post_type ) {
		return count( $this->queued_review_post_ids( $post_type ) );
	}

	/**
	 * Returns the saved-preview count excluding session-skipped posts.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int
	 */
	private function pending_review_count( $post_type ) {
		return count( $this->filtered_review_queue( $post_type ) );
	}

	/**
	 * Returns ordinary review-queue IDs, excluding drafts with saved answers.
	 *
	 * @param string $post_type   Post type.
	 * @param int[]  $skipped_ids Session-skipped IDs to exclude.
	 *
	 * @return int[]
	 */
	private function queued_review_post_ids( $post_type, $skipped_ids = array() ) {
		$integration = $this->manager->integration( $post_type );
		if ( ! $integration ) {
			return array();
		}

		return array_values(
			array_filter(
				$this->reviewable_saved_preview_post_ids( $post_type, $skipped_ids ),
				function ( $post_id ) use ( $integration ) {
					return ! $this->is_awaiting_refine( $post_id, $integration );
				}
			)
		);
	}

	/**
	 * Returns accessible answered-draft IDs eligible for bulk refinement.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int[]
	 */
	private function awaiting_refine_post_ids( $post_type ) {
		$integration = $this->manager->integration( $post_type );
		if ( ! $integration ) {
			return array();
		}

		return array_values(
			array_filter(
				$this->reviewable_saved_preview_post_ids( $post_type ),
				function ( $post_id ) use ( $integration ) {
					return $this->is_awaiting_refine( $post_id, $integration );
				}
			)
		);
	}

	/**
	 * Returns the saved-preview post IDs the current user can review.
	 *
	 * @param string $post_type   Post type.
	 * @param int[]  $skipped_ids Session-skipped IDs to exclude.
	 *
	 * @return int[]
	 */
	private function reviewable_saved_preview_post_ids( $post_type, $skipped_ids = array() ) {
		$target = $this->normalize_review_target( $post_type );
		if ( $target instanceof IC_AI_Target && 'taxonomy' === $target->kind() ) {
			$terms       = get_terms(
				array(
					'taxonomy'   => $target->taxonomy(),
					'hide_empty' => false,
					'fields'     => 'ids',
					'number'     => 0,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- This established query shape is required for the bounded lookup; changing storage, indexes, caching, or result semantics is outside this advisory boundary.
					'meta_query' => array(
						array(
							'key'     => self::SAVED_PREVIEW_META_KEY,
							'compare' => 'EXISTS',
						),
					),
				)
			);
			$ids         = is_wp_error( $terms ) ? array() : array_values( array_map( 'absint', (array) $terms ) );
			$skipped_ids = array_map( 'absint', (array) $skipped_ids );
			return array_values(
				array_filter(
					array_diff( $ids, $skipped_ids ),
					function ( $term_id ) use ( $target ) {
						$saved = $this->target_saved_preview( $target, $term_id );
						return $this->can_edit_target( $target, $term_id ) && ( ! empty( $saved['fields'] ) || ! empty( $saved['questions'] ) );
					}
				)
			);
		}
		$args = array(
			'post_type'           => sanitize_key( (string) $post_type ),
			'post_status'         => array_values( get_post_stati( array( 'show_in_admin_all_list' => true ), 'names' ) ),
			'posts_per_page'      => -1,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'fields'              => 'ids',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Review queue is keyed by the saved-preview meta; EXISTS lookup is required.
			'meta_query'          => array(
				array(
					'key'     => self::SAVED_PREVIEW_META_KEY,
					'compare' => 'EXISTS',
				),
			),
		);
		if ( ! empty( $skipped_ids ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- This established query shape is required for the bounded lookup; changing storage, indexes, caching, or result semantics is outside this advisory boundary.
			$args['post__not_in'] = $skipped_ids;
		}

		return array_values(
			array_filter(
				array_map( 'absint', get_posts( $args ) ),
				function ( $post_id ) use ( $target ) {
					$saved = $this->saved_preview_response( $post_id, $target->integration() );
					return $post_id && current_user_can( 'edit_post', $post_id ) && ( ! empty( $saved['fields'] ) || ! empty( $saved['questions'] ) );
				}
			)
		);
	}

	/**
	 * Returns the transient name storing the current user's review skip list.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return string
	 */
	private function review_skips_transient_name( $post_type ) {
		return 'ic_ai_review_skips_' . sanitize_key( (string) $post_type ) . '_' . get_current_user_id();
	}

	/**
	 * Returns the current user's session-skipped review post IDs.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int[]
	 */
	private function review_skipped_ids( $post_type ) {
		$skips = get_transient( $this->review_skips_transient_name( $post_type ) );
		if ( ! is_array( $skips ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $skips ) ) ) );
	}

	/**
	 * Adds one post to the current user's review skip list.
	 *
	 * @param string $post_type Post type.
	 * @param int    $post_id   Post ID.
	 *
	 * @return void
	 */
	private function add_review_skip( $post_type, $post_id ) {
		$skips   = $this->review_skipped_ids( $post_type );
		$skips[] = absint( $post_id );

		set_transient( $this->review_skips_transient_name( $post_type ), array_values( array_unique( array_filter( $skips ) ) ), HOUR_IN_SECONDS );
	}

	/**
	 * Clears the current user's review skip list.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return void
	 */
	private function clear_review_skips( $post_type ) {
		delete_transient( $this->review_skips_transient_name( $post_type ) );
	}

	/**
	 * Returns one active task summary for the current user and integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $target      Optional target.
	 *
	 * @return array|null
	 */
	private function active_task_summary( $integration, $target = null ) {
		$post_target = $target instanceof IC_AI_Target ? $target : $integration->target( 'post' );
		$target_key  = $post_target ? $post_target->key() : $integration->post_type();
		$state       = $this->resolve_target_active_task( $target_key );
		return ! empty( $state ) ? $this->task_summary( $state ) : null;
	}

	/**
	 * Returns the target-wide active task option name.
	 *
	 * @param string $target_key Target key.
	 *
	 * @return string
	 */
	private function target_active_task_option_name( $target_key ) {
		return 'ic_ai_list_active_target_' . sanitize_key( (string) $target_key );
	}

	/**
	 * Resolves and self-heals the target-wide active task pointer.
	 *
	 * @param IC_AI_Target|string $target_or_key Target object or key.
	 *
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function resolve_target_active_task( $target_or_key ) {
		$target = $this->normalize_review_target( $target_or_key );
		$key    = $target instanceof IC_AI_Target ? $target->key() : sanitize_text_field( (string) $target_or_key );
		if ( '' === $key ) {
			return array();
		}
		$name     = $this->target_active_task_option_name( $key );
		$task_id  = get_option( $name, '' );
		$state    = $task_id ? $this->normalize_task_state( $this->get_task_state( $task_id ) ) : array();
		$terminal = ! empty( $state ) && in_array( (string) ( $state['status'] ?? '' ), array( 'completed', 'failed', 'stopped' ), true );
		if ( empty( $state ) || empty( $state['id'] ) || empty( $state['target_key'] ) || $state['target_key'] !== $key || empty( $state['status'] ) || ( $terminal && empty( $state['pending_jobs'] ) ) ) {
			if ( $task_id && get_option( $name, '' ) === $task_id ) {
				delete_option( $name );
			}
			return array();
		}
		return $state;
	}

	/**
	 * Releases a terminal target pointer using compare-and-delete semantics.
	 *
	 * @param array $state Task state.
	 *
	 * @return bool Whether the pointer was deleted.
	 */
	private function maybe_release_target_active_task( $state ) {
		$state = $this->normalize_task_state( $state );
		if ( empty( $state['target_key'] ) || ! in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) || ! empty( $state['pending_jobs'] ) ) {
			return false;
		}
		$name = $this->target_active_task_option_name( $state['target_key'] );
		if ( get_option( $name, '' ) === $state['id'] ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic compare-and-delete of this private pointer.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $state['id'] ) );
			if ( ! empty( $state['post_type'] ) && ! empty( $state['user_id'] ) ) {
				delete_option( $this->active_task_option_name( $state['post_type'], (int) $state['user_id'] ) );
			}
			if ( false !== $deleted && $deleted > 0 ) {
				wp_cache_delete( $name, 'options' );
			}
			return false !== $deleted && $deleted > 0;
		}
		return false;
	}

	/**
	 * Determines whether a target has a review-blocking task.
	 *
	 * @param IC_AI_Target|false $target Target object.
	 *
	 * @return bool
	 */
	private function task_blocks_target_review( $target ) {
		$state = $this->resolve_target_active_task( $target );
		return ! empty( $state ) && ( ! in_array( (string) ( $state['status'] ?? '' ), array( 'completed', 'failed', 'stopped' ), true ) || ! empty( $state['pending_jobs'] ) );
	}

	/**
	 * Determines whether a target's running (not finished) task uses attached PDFs.
	 *
	 * @param IC_AI_Target|false $target Target object.
	 *
	 * @return bool
	 */
	private function task_runs_attached_pdfs( $target ) {
		$state = $this->resolve_target_active_task( $target );
		return ! empty( $state ) && 'attached' === ( $state['source_mode'] ?? '' ) && ! in_array( (string) ( $state['status'] ?? '' ), array( 'completed', 'failed', 'stopped' ), true );
	}

	/**
	 * Returns true when a public task summary describes an active refine task.
	 *
	 * @param array|null $task Task summary.
	 *
	 * @return bool
	 */
	private function is_active_refine_task( $task ) {
		if ( empty( $task ) || ! is_array( $task ) || empty( $task['operation'] ) || 'refine' !== $task['operation'] ) {
			return false;
		}

		return empty( $task['status'] ) || ! in_array( $task['status'], array( 'completed', 'failed' ), true );
	}

	/**
	 * Builds the primary top-button label.
	 *
	 * @param int   $count    Number of items the action would process.
	 * @param array $labels   Registered item labels with 'singular' and 'plural' keys.
	 * @param bool  $selected Whether the count comes from a checkbox selection.
	 *
	 * @return string
	 */
	private function build_primary_action_label( $count, $labels, $selected = false ) {
		$count = absint( $count );
		$label = 1 === $count ? $labels['singular'] : $labels['plural'];
		if ( $selected ) {
			/* translators: 1: formatted number of selected items, 2: registered item label (singular for one item, plural otherwise). */
			return sprintf( __( 'Enhance %1$s selected %2$s', 'ecommerce-product-catalog' ), number_format_i18n( $count ), $label );
		}

		/* translators: 1: formatted item count, 2: registered item label (singular for one item, plural otherwise). */
		return sprintf( __( 'Enhance %1$s %2$s', 'ecommerce-product-catalog' ), number_format_i18n( $count ), $label );
	}

	/**
	 * Returns complete selected-mode primary action labels keyed by selection count.
	 *
	 * @param int   $max    Largest selection count to prepare.
	 * @param array $labels Registered item labels with 'singular' and 'plural' keys.
	 *
	 * @return array<string, string>
	 */
	private function primary_action_label_map( $max, $labels ) {
		$map = array();
		$max = absint( $max );
		for ( $count = 1; $count <= $max; $count++ ) {
			$map[ (string) $count ] = $this->build_primary_action_label( $count, $labels, true );
		}

		return $map;
	}

	/**
	 * Returns the registered singular and plural item labels for a list target.
	 *
	 * Picks between registered labels; never derives a plural by appending "s".
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param IC_AI_Target|null $taxonomy    Taxonomy target for term lists, null for post lists.
	 *
	 * @return array{singular: string, plural: string}
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function item_labels( $integration, $taxonomy = null ) {
		if ( $taxonomy instanceof IC_AI_Target && 'taxonomy' === $taxonomy->kind() ) {
			$plural   = (string) $taxonomy->label();
			$singular = (string) $taxonomy->singular_label();
		} else {
			$plural   = $this->plural_label( $integration );
			$object   = get_post_type_object( $integration->post_type() );
			$singular = $object && ! empty( $object->labels->singular_name ) ? (string) $object->labels->singular_name : (string) $integration->label();
		}

		return array(
			'singular' => '' !== $singular ? $singular : $plural,
			'plural'   => $plural,
		);
	}

	/**
	 * Builds the review-button label.
	 *
	 * @param int $count Saved-draft count.
	 *
	 * @return string
	 */
	private function build_review_action_label( $count ) {
		$count = absint( $count );

		return sprintf(
			/* translators: %s: formatted number of suggestions awaiting review. */
			_n( 'Review Suggestion (%s)', 'Review Suggestions (%s)', $count, 'ecommerce-product-catalog' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * Builds the answered taxonomy bulk action label.
	 *
	 * @param int $count Number of terms with saved answers.
	 *
	 * @return string
	 */
	private function taxonomy_refine_action_label( $count ) {
		$count = absint( $count );

		return sprintf(
			/* translators: %s: formatted number of categories with saved answers. */
			_n( 'Enhance %s category with answers', 'Enhance %s categories with answers', $count, 'ecommerce-product-catalog' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * Builds the bulk review progress text.
	 *
	 * @param int $pending_count Products still waiting for review.
	 * @param int $skipped_count Products skipped in this review session.
	 *
	 * @return string
	 */
	private function review_remaining_text( $pending_count, $skipped_count ) {
		$pending_count = absint( $pending_count );
		$skipped_count = absint( $skipped_count );
		$text          = sprintf(
			/* translators: %s: formatted number of products whose suggestions still wait for review. */
			_n( '%s product remaining.', '%s products remaining.', $pending_count, 'ecommerce-product-catalog' ),
			number_format_i18n( $pending_count )
		);
		if ( $skipped_count > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %s: formatted number of products skipped during review. */
				_n( '%s product skipped.', '%s products skipped.', $skipped_count, 'ecommerce-product-catalog' ),
				number_format_i18n( $skipped_count )
			);
		}

		return $text;
	}

	/**
	 * Returns the localized AI Credit usage text for one processing action.
	 *
	 * One AI Credit is used for every processed item, so the count equals the
	 * number of items the action submits.
	 *
	 * @param int $count Number of items the action processes.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function credit_usage_text( $count ) {
		$count = absint( $count );

		return sprintf(
			/* translators: %s: formatted number of AI Credits used; one AI Credit is used for each processed item. */
			_n( 'Uses %s AI Credit', 'Uses %s AI Credits', $count, 'ecommerce-product-catalog' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * Returns localized AI Credit usage labels keyed by selection count.
	 *
	 * Lets the list script show an exact, locale-correct label for any checkbox
	 * selection without building plural forms in JavaScript.
	 *
	 * @param int $max Largest selection count to prepare.
	 *
	 * @return array<string, string>
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function credit_usage_label_map( $max ) {
		$labels = array();
		$max    = absint( $max );
		for ( $count = 1; $count <= $max; $count++ ) {
			$labels[ (string) $count ] = $this->credit_usage_text( $count );
		}

		return $labels;
	}

	/**
	 * Returns the decorative single-token AI Credit icon.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function credit_usage_icon() {
		return '<span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span>';
	}

	/**
	 * Returns the non-interactive AI Credit usage indicator shown beside an action.
	 *
	 * @param int $count Number of items the action processes.
	 *
	 * @return string
	 */
	private function credit_usage_indicator( $count ) {
		return '<span class="ic-ai-credit-usage">' . $this->credit_usage_icon() . esc_html( $this->credit_usage_text( $count ) ) . '</span>';
	}

	/**
	 * Renders the saved-preview form HTML for list or review screens.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 * @param string            $context      Render context.
	 *
	 * @return string
	 */
	private function render_saved_preview_form( $post_id, $integration, $context ) {
		$target      = $integration->target( 'post' );
		$saved       = $target instanceof IC_AI_Target ? $this->target_saved_preview( $target, $post_id ) : array();
		$source_view = 'review' === $context ? $this->review_source_view( $target, $post_id ) : null;
		if ( ! $this->has_non_empty_suggestion( $saved['fields'] ?? array() ) && ! $this->review_source_has_rows( $source_view ) ) {
			// The caller leaves the question box out when a PDF panel exists, so keep it here.
			return ( null !== $source_view ? '<div class="ic-ai-question-box" aria-live="polite"></div>' : '' ) . '<p class="description">' . esc_html__( 'No suggestion is available for this item.', 'ecommerce-product-catalog' ) . '</p>';
		}
		$saved['fields'] = ! empty( $saved['fields'] ) ? $saved['fields'] : array();

		$field_preferences = $target instanceof IC_AI_Target ? $this->apply_field_preferences( $target->key() ) : array();

		$post_target = $integration->target( 'post' );
		$html        = '<form class="ic-ai-saved-preview-form" data-post-id="' . esc_attr( (string) $post_id ) . '" data-post-type="' . esc_attr( $integration->post_type() ) . '" data-target-key="' . esc_attr( $post_target ? $post_target->key() : '' ) . '" data-context="' . esc_attr( $context ) . '">';
		if ( null !== $source_view ) {
			$html .= '<div class="ic-ai-source-review" data-target-key="' . esc_attr( $post_target ? $post_target->key() : '' ) . '" data-object-id="' . esc_attr( (string) $post_id ) . '" aria-live="polite"></div>';
			// Datasheet panel on top: with a PDF panel the question box follows it inside the form.
			$html .= '<div class="ic-ai-question-box" aria-live="polite"></div>';
			$html .= $this->render_review_source_rows( $source_view );
		}
		foreach ( $saved['fields'] as $field_key => $value ) {
			$field = $this->preview_field_definition( $integration, $field_key );
			if ( empty( $field ) ) {
				continue;
			}
			if ( $this->is_empty_suggestion( $value ) ) {
				// Kept hidden so the refine snapshot still carries the key; never applicable.
				$html .= '<div class="ic-ai-preview-field ic-ai-hidden" data-field-key="' . esc_attr( $field_key ) . '" data-ic-ai-empty="1"><textarea class="widefat ic-ai-preview-value ic-ai-hidden" rows="4">' . esc_textarea( $this->preview_field_text( $value, $field ) ) . '</textarea></div>';
				continue;
			}

			$checked = ! isset( $field_preferences[ $field_key ] ) || ! empty( $field_preferences[ $field_key ] );

			$is_rich = $this->is_rich_text_signature_field( $field );

			$html .= '<div class="ic-ai-preview-field" data-field-key="' . esc_attr( $field_key ) . '"' . ( $is_rich ? ' data-rich="1"' : '' ) . '>';
			$html .= '<label><input type="checkbox" class="ic-ai-apply-toggle"' . ( $checked ? ' checked="checked"' : '' ) . ' /> ' . esc_html( isset( $field['label'] ) ? $field['label'] : $field_key );
			$html .= ' <button type="button" class="button-link ic-ai-field-edit" aria-label="' . esc_attr__( 'Edit', 'ecommerce-product-catalog' ) . '"><span class="dashicons dashicons-edit"></span></button>';
			$html .= ' <button type="button" class="button-link ic-ai-field-done ic-ai-hidden" aria-label="' . esc_attr__( 'Done editing', 'ecommerce-product-catalog' ) . '"><span class="dashicons dashicons-yes"></span></button></label>';
			$html .= '<div class="ic-ai-preview-display">' . $this->render_preview_field_display( $value, $field ) . '</div>';
			$html .= '<textarea class="widefat ic-ai-preview-value ic-ai-hidden" rows="4">' . esc_textarea( $this->preview_field_text( $value, $field ) ) . '</textarea>';
			$html .= '</div>';
		}
		if ( null !== $source_view && ! empty( $source_view['review']['also'] ) ) {
			$html .= $this->render_review_source_also( $source_view['review']['also'] );
		}
		// One blue button per box: with a decision waiting (R2), Apply is white.
		$apply_class = null !== $source_view && ! empty( $source_view['decision'] ) ? 'button' : 'button button-primary';
		$html       .= '<p><button type="button" class="' . esc_attr( $apply_class ) . ' ic-ai-apply-saved-preview">' . esc_html__( 'Apply selected changes', 'ecommerce-product-catalog' ) . '</button></p>';
		$html       .= '<div class="ic-ai-preview-feedback" aria-live="polite"></div>';
		$html       .= '</form>';

		return $html;
	}

	/**
	 * Returns the review card's question box when no PDF panel is shown; with a panel the box renders inside the form below it.
	 *
	 * @param array|null $source_view Review source view.
	 * @return string
	 */
	private function review_question_box_html( $source_view ) {
		return null === $source_view ? '<div class="ic-ai-question-box" aria-live="polite"></div>' . "\n" : '';
	}

	/**
	 * Whether a review-page source view has PDF rows or a decision to show.
	 *
	 * @param array|null $view Review source view.
	 * @return bool
	 */
	private function review_source_has_rows( $view ) {
		return is_array( $view ) && ( ! empty( $view['fills'] ) || ! empty( $view['choices'] ) || ! empty( $view['decision'] ) );
	}

	/**
	 * Returns the review-page source view of a post with a PDF card (datasheet panel and PDF rows), else null.
	 *
	 * PDF rows belong to a pending suggestion: without a saved draft for the target there are none.
	 *
	 * @param IC_AI_Target|false $target  Post target.
	 * @param int                $post_id Post ID.
	 * @return array|null
	 */
	private function review_source_view( $target, $post_id ) {
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $this->source_sidebar_available( $target, $post_id ) ) {
			return null;
		}
		$item  = IC_AI_Review_Item::from_post_draft( $post_id );
		$draft = $item->draft();
		if ( empty( $draft ) || ( ! empty( $draft['target_key'] ) && $draft['target_key'] !== $target->key() ) ) {
			return null;
		}
		$view = $this->source_view(
			$target,
			$post_id,
			array(
				'result'  => true,
				'context' => 'review',
				'item'    => $item,
			)
		);
		return is_array( $view ) && ! empty( $view['card'] ) ? $view : null;
	}

	/**
	 * Renders the review-page PDF rows: fills (checkbox) then choices (radios, Leave empty preselected).
	 *
	 * @param array $view Source view with fills and choices.
	 * @return string
	 */
	private function render_review_source_rows( array $view ) {
		$html = '';
		foreach ( isset( $view['fills'] ) ? $view['fills'] : array() as $fill ) {
			$html .= '<div class="ic-ai-preview-field ic-ai-source-row" data-source-key="' . esc_attr( $fill['key'] ) . '">';
			$html .= '<label><input type="checkbox" class="ic-ai-apply-toggle" checked="checked" /> ' . esc_html( $fill['label'] ) . ' <span class="ic-ai-source-tag-sm">' . esc_html( $fill['tag'] ) . '</span></label>';
			$html .= '<div class="ic-ai-preview-display">' . esc_html( $fill['display'] ) . '</div>';
			$html .= $this->render_source_evidence( $fill['evidence'], 'p' );
			$html .= '</div>';
		}
		foreach ( isset( $view['choices'] ) ? $view['choices'] : array() as $choice ) {
			$name  = 'ic_ai_source_choice[' . $choice['key'] . ']';
			$html .= '<div class="ic-ai-preview-field ic-ai-source-choice" data-source-key="' . esc_attr( $choice['key'] ) . '" data-ic-ai-choice="' . esc_attr( $choice['key'] ) . '">';
			$html .= '<p class="ic-ai-source-choice-label">' . esc_html( $choice['label'] ) . ' <span class="ic-ai-source-tag-sm">' . esc_html( $choice['tag'] ) . '</span></p>';
			$html .= '<p class="ic-ai-source-evidence">' . esc_html( $choice['line'] ) . '</p>';
			foreach ( $choice['options'] as $index => $option ) {
				$html .= '<label class="ic-ai-source-option"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $index ) . '" /> <span><strong>' . esc_html( $option['display'] ) . '</strong> ' . $this->render_source_evidence( $option['evidence'], 'span' ) . '</span></label>';
			}
			$html .= '<label class="ic-ai-source-option"><input type="radio" name="' . esc_attr( $name ) . '" value="" checked="checked" /> <span>' . esc_html( $choice['leave'] ) . '</span></label>';
			$html .= '</div>';
		}
		return $html;
	}

	/**
	 * Renders the review-page read-only list "Also in the PDF, not filled".
	 *
	 * @param array $also Entries {label, text}.
	 * @return string
	 */
	private function render_review_source_also( array $also ) {
		$html = '<p class="ic-ai-source-section">' . esc_html__( 'Also in the PDF, not filled', 'ecommerce-product-catalog' ) . '</p>';
		foreach ( $also as $entry ) {
			$html .= '<p class="ic-ai-source-ro"><b>' . esc_html( $entry['label'] ) . '</b> ' . esc_html( $entry['text'] ) . '</p>';
		}
		return $html;
	}

	/**
	 * Returns the data of the review page's "Check against the PDF" tab (R), else null.
	 *
	 * Display only (OQ-8): the shared classifier compares the stored, trusted facts with the
	 * product's live stored values; no request and no extract. Applying goes through the same
	 * re-check as every check apply.
	 *
	 * @param IC_AI_Target|false $target  Post target.
	 * @param int                $post_id Post ID.
	 * @return array|null {panel, live, filename}.
	 */
	private function review_check_data( $target, $post_id ) {
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $this->source_sidebar_available( $target, $post_id ) || ! IC_AI_Source_Document::check_available() ) {
			return null;
		}
		$state  = IC_AI_Source_Document::sidebar_state( $target, $post_id );
		$source = isset( $state['source'] ) && is_array( $state['source'] ) ? $state['source'] : null;
		if ( null === $source || empty( $source['bundle_valid'] ) ) {
			return null;
		}
		$live    = IC_AI_Source_Document::current_values( $target, $post_id, IC_AI_Source_Document::stored_values( $target, $post_id ) );
		$display = IC_AI_Source_Document::display( $target, $post_id, null, $live );
		if ( ! is_array( $display ) || empty( $display['trusted'] ) ) {
			return null;
		}
		$panel = $this->source_check_panel( $target, $post_id, $display, '' );
		if ( ! is_array( $panel ) || ! in_array( $panel['kind'], array( 'C', 'E' ), true ) ) {
			return null;
		}
		return array(
			'panel'    => $panel,
			'live'     => $live,
			'filename' => isset( $source['filename'] ) ? (string) $source['filename'] : '',
		);
	}

	/**
	 * Returns the current R panel markup of a post ('' when the tab is not available).
	 *
	 * @param IC_AI_Target $target  Post target.
	 * @param int          $post_id Post ID.
	 * @return string
	 */
	private function review_check_panel_html( $target, $post_id ) {
		$data = $this->review_check_data( $target, $post_id );
		return null === $data ? '' : $this->render_review_check_panel( $data );
	}

	/**
	 * Renders the review page tabs: Suggestions (the captured Phase 5 markup, unchanged) and Check against the PDF (R).
	 *
	 * @param array  $data        review_check_data() result.
	 * @param string $suggestions Captured Suggestions markup.
	 * @return string
	 */
	private function render_review_tabs( array $data, $suggestions ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$check = isset( $_GET['tab'] ) && 'check' === sanitize_key( wp_unslash( $_GET['tab'] ) );
		$count = $this->review_check_different( $data['panel'] );
		$tabs  = array(
			'suggestions' => esc_html__( 'Suggestions', 'ecommerce-product-catalog' ),
			'check'       => esc_html__( 'Check against the PDF', 'ecommerce-product-catalog' ) . $this->review_check_count_html( $count ),
		);
		$html  = '<div class="ic-ai-review-tabs" role="tablist">';
		foreach ( $tabs as $tab => $label ) {
			$on    = ( 'check' === $tab ) === $check;
			$html .= '<button type="button" class="ic-ai-review-tab' . ( $on ? ' is-on' : '' ) . '" role="tab" id="ic-ai-review-tab-' . esc_attr( $tab ) . '" data-tab="' . esc_attr( $tab ) . '" aria-controls="ic-ai-review-panel-' . esc_attr( $tab ) . '" aria-selected="' . ( $on ? 'true' : 'false' ) . '"' . ( $on ? '' : ' tabindex="-1"' ) . '>' . $label . '</button>';
		}
		$html .= '</div>';
		$html .= '<div class="ic-ai-review-panel" data-tab="suggestions" role="tabpanel" id="ic-ai-review-panel-suggestions" aria-labelledby="ic-ai-review-tab-suggestions"' . ( $check ? ' hidden' : '' ) . '>' . $suggestions . '</div>';
		$html .= '<div class="ic-ai-review-panel" data-tab="check" role="tabpanel" id="ic-ai-review-panel-check" aria-labelledby="ic-ai-review-tab-check"' . ( $check ? '' : ' hidden' ) . '>' . $this->render_review_check_panel( $data ) . '</div>';
		return $html;
	}

	/**
	 * Returns the number of "Different in the PDF" rows of a check panel.
	 *
	 * @param array $panel source_check_panel() result.
	 * @return int
	 */
	private function review_check_different( array $panel ) {
		foreach ( isset( $panel['sections'] ) ? $panel['sections'] : array() as $section ) {
			if ( 'replace' === $section['type'] ) {
				return count( $section['items'] );
			}
		}
		return 0;
	}

	/**
	 * Returns the tab's "N different" pill (empty when nothing differs).
	 *
	 * @param int $count Different rows.
	 * @return string
	 */
	private function review_check_count_html( $count ) {
		$text = $this->review_check_count_text( $count );
		return '' === $text ? '' : '<span class="ic-ai-review-tab-count">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Returns the "N different" text ('' when nothing differs).
	 *
	 * @param int $count Different rows.
	 * @return string
	 */
	private function review_check_count_text( $count ) {
		return $count < 1 ? '' : sprintf(
			/* translators: %d: number of fields that differ from the PDF. */
			_n( '%d different', '%d different', $count, 'ecommerce-product-catalog' ),
			$count
		);
	}

	/**
	 * Renders the R panel: the PDF card, the match line, the table, the read-only lists and Apply.
	 *
	 * Selectable rows carry data-shown, the sha256 of the live stored value the row compared
	 * against; the apply re-check skips a row whose value changed since.
	 *
	 * @param array $data review_check_data() result.
	 * @return string
	 */
	private function render_review_check_panel( array $data ) {
		$panel = $data['panel'];
		$live  = $data['live'];
		$html  = '<div class="ic-ai-check-review" data-basis="' . esc_attr( (string) $panel['basis'] ) . '" data-count-label="' . esc_attr( $this->review_check_count_text( $this->review_check_different( $panel ) ) ) . '">';
		$html .= '<div class="ic-ai-source-card ic-ai-check-review-card"><div class="ic-ai-source-card-top"><span class="ic-ai-source-tag" aria-hidden="true">' . esc_html__( 'PDF', 'ecommerce-product-catalog' ) . '</span><span class="ic-ai-source-filename">' . esc_html( $data['filename'] ) . '</span><span class="ic-ai-source-badge ic-ai-source-badge-g">' . esc_html__( 'Used', 'ecommerce-product-catalog' ) . '</span></div></div>';
		if ( 'E' === $panel['kind'] ) {
			$html .= $this->render_review_check_message( $panel['message'] );
		} else {
			$lines = isset( $panel['message']['lines'] ) ? $panel['message']['lines'] : array();
			// The C message lines are [matched?, counts]; R shows only the matched part, then the table.
			$matched = count( $lines ) > 1 ? (string) $lines[0] : '';
			$html   .= '<p class="ic-ai-check-ro">' . esc_html( trim( $matched . ' ' . __( 'Checked without an AI call.', 'ecommerce-product-catalog' ) ) ) . '</p>';
			$html   .= $this->render_review_check_table( $panel, $live );
			foreach ( $panel['lists'] as $list ) {
				$html .= '<p class="ic-ai-check-ro"><b>' . esc_html( $list['title'] . ' (' . $list['count'] . '):' ) . '</b> ' . esc_html( $list['items'] ) . '</p>';
			}
		}
		if ( ! empty( $panel['apply'] ) ) {
			$html .= '<p class="ic-ai-check-btns"><button type="button" class="button button-primary ic-ai-check-apply">' . esc_html( $panel['apply']['label'] ) . '</button> <span class="ic-ai-credit-usage">' . $this->credit_usage_icon() . esc_html( $panel['apply']['cost'] ) . '</span></p>';
		}
		$html .= '<div class="ic-ai-check-feedback" aria-live="polite"></div>';
		return $html . '</div>';
	}

	/**
	 * Renders the R table: one group row per status, then one row per field.
	 *
	 * @param array $panel source_check_panel() result (kind C).
	 * @param array $live  Live stored values keyed by schema key.
	 * @return string
	 */
	private function render_review_check_table( array $panel, array $live ) {
		$labels = $panel['labels'];
		$field  = __( 'Field', 'ecommerce-product-catalog' );
		$html   = '<table class="ic-ai-check-table"><thead><tr><th scope="col">' . esc_html( $field ) . '</th><th scope="col">' . esc_html( $labels['product'] ) . '</th><th scope="col">' . esc_html( $labels['pdf'] ) . '</th><th scope="col"></th></tr></thead><tbody>';
		$radio  = 0;
		foreach ( $panel['sections'] as $section ) {
			$html .= '<tr class="ic-ai-check-grp"><td colspan="4">' . esc_html( $section['title'] . ' (' . $section['count'] . ')' ) . '</td></tr>';
			foreach ( $section['items'] as $item ) {
				$type     = $section['type'];
				$key      = (string) $item['key'];
				$shown    = 'manual' === $type ? '' : ' data-shown="' . esc_attr( hash( 'sha256', isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? (string) $live[ $key ] : '' ) ) . '"';
				$tag      = '' !== (string) $item['tag'] ? ' <span class="ic-ai-source-tag-sm">' . esc_html( $item['tag'] ) . '</span>' : '';
				$cells    = $this->check_row_cells( $type, $item, 'several' === $type ? 'ic-ai-check-choice-' . ( ++$radio ) : '' );
				$pdf      = $cells['pdf'];
				$evidence = $cells['evidence'];
				$action   = $cells['action'];
				$html    .= '<tr class="ic-ai-check-row" data-key="' . esc_attr( $key ) . '" data-type="' . esc_attr( $type ) . '"' . $shown . '>';
				$html    .= '<td data-label="' . esc_attr( $field ) . '"><b>' . esc_html( $item['label'] ) . '</b>' . $tag . '</td>';
				$html    .= '<td data-label="' . esc_attr( $labels['product'] ) . '">' . esc_html( (string) $item['current'] ) . '</td>';
				$html    .= '<td data-label="' . esc_attr( $labels['pdf'] ) . '"><b>' . esc_html( $pdf ) . '</b>' . $evidence . '</td>';
				$html    .= '<td class="ic-ai-check-act">' . $action . '</td></tr>';
			}
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Returns the PDF value, evidence and action cells of one check row (review table and bulk check).
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 *
	 * @param string $type Section type: replace, fill, several or manual.
	 * @param array  $item Panel item.
	 * @param string $name Radio group name of a several-values row.
	 * @return array {pdf: plain text, evidence: HTML, action: HTML}.
	 */
	public function check_row_cells( $type, array $item, $name ) {
		if ( 'several' === $type ) {
			$pdf      = $this->review_check_or_list( wp_list_pluck( $item['options'], 'display' ) );
			$evidence = $this->review_check_evidence( wp_list_pluck( $item['options'], 'evidence' ) );
			$action   = '';
			if ( is_array( $item['keep'] ) ) {
				$action .= '<label class="ic-ai-check-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="keep" checked="checked" /> <span>' . esc_html(
					sprintf(
						/* translators: %s: this product's value. */
						__( 'Keep %s', 'ecommerce-product-catalog' ),
						$item['keep']['value']
					)
				) . '</span></label>';
			} elseif ( null !== $item['leave'] ) {
				$action .= '<label class="ic-ai-check-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="keep" checked="checked" /> <span>' . esc_html( (string) $item['leave'] ) . '</span></label>';
			}
			foreach ( $item['options'] as $index => $option ) {
				if ( ! empty( $option['same'] ) ) {
					// This product's value is one of the PDF values: that option keeps it (value "keep").
					$action .= '<label class="ic-ai-check-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="keep" checked="checked" /> <span>' . esc_html( (string) $option['text'] ) . '</span></label>';
					continue;
				}
				$action .= '<label class="ic-ai-check-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $index ) . '" /> <span>' . esc_html( $option['display'] ) . '</span></label>';
			}
		} else {
			$pdf      = (string) $item['pdf'];
			$evidence = $this->review_check_evidence( array( $item['evidence'] ) );
			if ( 'manual' === $type ) {
				// The review page shows only the reason (mockup R); the sidebar card adds "Check it yourself.".
				$action = '<span class="ic-ai-check-why">' . esc_html( $item['reason'] ) . '</span>';
			} else {
				$action = '<label class="ic-ai-check-opt"><input type="checkbox" class="ic-ai-check-toggle"' . ( ! empty( $item['control']['checked'] ) ? ' checked="checked"' : '' ) . ' /> <span>' . esc_html( $item['control']['label'] ) . '</span></label>';
			}
		}
		return array(
			'pdf'      => $pdf,
			'evidence' => $evidence,
			'action'   => $action,
		);
	}

	/**
	 * Joins the PDF values of a several-values row: "230 V or 120 V".
	 *
	 * @param array $values Display values.
	 * @return string
	 */
	private function review_check_or_list( array $values ) {
		$values = array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) );
		$last   = array_pop( $values );
		return empty( $values ) ? (string) $last : sprintf(
			/* translators: 1: first values of a field in the PDF, 2: last value. */
			_x( '%1$s or %2$s', 'values of one field in the PDF', 'ecommerce-product-catalog' ),
			implode( $this->source_list_separator(), $values ),
			$last
		);
	}

	/**
	 * Renders the evidence of an R row; quotes from the same page share one "PDF page N:" label, joined by " · ".
	 *
	 * @param array $items Evidence entries {label, quote} or null.
	 * @return string
	 */
	private function review_check_evidence( array $items ) {
		$pages = array();
		foreach ( $items as $evidence ) {
			if ( ! is_array( $evidence ) ) {
				continue;
			}
			$pages[ (string) $evidence['label'] ][] = (string) $evidence['quote'];
		}
		$parts = array();
		foreach ( $pages as $label => $quotes ) {
			$quotes  = array_values( array_filter( $quotes, 'strlen' ) );
			$parts[] = trim( ( '' !== $label ? esc_html( $label ) : '' ) . ( ! empty( $quotes ) ? ' <q>' . esc_html( implode( ' · ', $quotes ) ) . '</q>' : '' ) );
		}
		$parts = array_values( array_filter( $parts, 'strlen' ) );
		return empty( $parts ) ? '' : '<span class="ic-ai-check-ev">' . implode( ' · ', $parts ) . '</span>';
	}

	/**
	 * Renders a source message (head and lines) server-side, with the markup of the editor box.
	 *
	 * @param array|null $message source_message() result.
	 * @return string
	 */
	private function render_review_check_message( $message ) {
		if ( ! is_array( $message ) ) {
			return '';
		}
		$kind = in_array( $message['kind'], array( 'ok', 'warning', 'info', 'error' ), true ) ? $message['kind'] : 'warning';
		$html = '<div class="ic-ai-source-msg ic-ai-source-msg-' . esc_attr( $kind ) . '">';
		if ( '' !== (string) $message['head'] ) {
			$html .= '<p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">' . esc_html( $message['icon'] ) . '</span>' . esc_html( $message['head'] ) . '</p>';
		}
		foreach ( $message['lines'] as $line ) {
			$html .= '<p>' . esc_html( $line ) . '</p>';
		}
		return $html . '</div>';
	}

	/**
	 * Renders one evidence line: "PDF page N:" and the quoted snippet.
	 *
	 * @param array|null $evidence Evidence {label, quote}.
	 * @param string     $tag      Wrapper element, p or span.
	 * @return string
	 */
	private function render_source_evidence( $evidence, $tag ) {
		if ( ! is_array( $evidence ) ) {
			return '';
		}
		$tag   = 'span' === $tag ? 'span' : 'p';
		$parts = array();
		if ( '' !== $evidence['label'] ) {
			$parts[] = esc_html( $evidence['label'] );
		}
		if ( '' !== $evidence['quote'] ) {
			$parts[] = '<q>' . esc_html( $evidence['quote'] ) . '</q>';
		}
		return '<' . $tag . ' class="ic-ai-source-evidence">' . implode( ' ', $parts ) . '</' . $tag . '>';
	}

	/**
	 * Renders the formatted read-only preview block for one saved field.
	 *
	 * @param mixed $value Preview value.
	 * @param array $field Field definition.
	 *
	 * @return string
	 */
	private function render_preview_field_display( $value, $field ) {
		if ( $this->is_rich_text_signature_field( $field ) ) {
			return wp_kses_post( (string) $value );
		}
		if ( ! empty( $field['type'] ) && 'taxonomy' === $field['type'] ) {
			$lines = array_filter( array_map( 'trim', explode( "\n", $this->preview_field_text( $value, $field ) ) ) );
			if ( empty( $lines ) ) {
				return '';
			}
			$items = '';
			foreach ( $lines as $line ) {
				$items .= '<li>' . esc_html( $line ) . '</li>';
			}

			return '<ul>' . $items . '</ul>';
		}

		return nl2br( esc_html( $this->preview_field_text( $value, $field ) ) );
	}

	/**
	 * Returns the current user's saved apply-field checkbox preferences.
	 *
	 * Absent field keys default to checked.
	 *
	 * @param string $target_key Target key.
	 *
	 * @return array
	 */
	private function apply_field_preferences( $target_key ) {
		$all = get_user_meta( get_current_user_id(), 'ic_ai_apply_fields', true );
		if ( is_array( $all ) && isset( $all[ $target_key ] ) && is_array( $all[ $target_key ] ) ) {
			return $all[ $target_key ];
		}
		return array();
	}

	/**
	 * Returns the text shown in one preview textarea.
	 *
	 * @param mixed $value Preview value.
	 * @param array $field Field definition.
	 *
	 * @return string
	 */
	private function preview_field_text( $value, $field ) {
		if ( ! empty( $field['type'] ) && 'taxonomy' === $field['type'] ) {
			$lines = array();
			$paths = is_array( $value ) ? $value : array();
			foreach ( $paths as $path ) {
				$lines[] = is_array( $path ) ? implode( ' > ', array_map( 'sanitize_text_field', $path ) ) : sanitize_text_field( (string) $path );
			}

			return implode( "\n", array_filter( $lines ) );
		}
		if ( is_array( $value ) ) {
			return wp_json_encode( $value, JSON_PRETTY_PRINT );
		}

		return (string) $value;
	}

	/**
	 * Records one AI statistics event through the shared safe recorder.
	 *
	 * @param string $event   Allowlisted event key.
	 * @param array  $context Scalar-only, content-free context.
	 *
	 * @return void
	 */
	private function record_stats_event( $event, $context = array() ) {
		if ( function_exists( 'ic_ai_stats_record_event' ) ) {
			ic_ai_stats_record_event( $event, $context ); }
	}

	/**
	 * Handles preview AJAX requests.
	 *
	 * @return void
	 */
	public function ajax_preview() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target      = $this->request_target();
		$object_id   = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $this->request_target_object( $target, $object_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $object_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$site_settings = $this->manager->client()->site_settings();
		$readiness     = $this->manager->client()->enhancement_readiness( $target );
		if ( is_wp_error( $readiness ) ) {
			wp_send_json_error( $this->enhancement_error_payload( $integration, $readiness, $site_settings, $target ), 409 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Query-string payload is parsed and normalized before use.
		$form_data = isset( $_POST['form_data'] ) ? (string) wp_unslash( $_POST['form_data'] ) : '';
		$job_id    = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$parsed    = array();
		wp_parse_str( $form_data, $parsed );
		$payload     = 'taxonomy' === $target->kind() ? $this->collect_target_term_payload( $target, $object_id, $parsed ) : $this->collect_payload( $integration, $object_id, $parsed );
		$context     = 'taxonomy' === $target->kind() ? array_merge( $this->collect_context_payload( $target, $object_id, $parsed ), is_callable( $target->context_callback() ) ? (array) call_user_func( $target->context_callback(), $object_id, $target ) : array() ) : $this->collect_context_payload( $integration, $object_id, $parsed );
		$editor_type = 'post' === $target->kind() ? $this->request_editor_type() : '';
		$source_mode     = isset( $_POST['source_mode'] ) ? sanitize_key( wp_unslash( $_POST['source_mode'] ) ) : '';
		$has_source      = 'post' === $target->kind() && $this->source_sidebar_available( $target, $object_id ) && null !== IC_AI_Source_Document::entry( $object_id );
		$source_run      = '' === $job_id && isset( $_POST['source_expected_credits'] ) && 'skip' !== $source_mode && $has_source;
		$source_expected = 0;
		if ( $source_run ) {
			$intent          = isset( $_POST['source_intent'] ) ? sanitize_key( wp_unslash( $_POST['source_intent'] ) ) : 'enhance';
			$source_expected = isset( $_POST['source_expected_credits'] ) ? absint( wp_unslash( $_POST['source_expected_credits'] ) ) : 0;
			$result          = $this->source_enhancement( $target, $object_id, $payload, $context, $job_id, $editor_type, array(), false, $parsed, 'analyze_again' === $intent ? 'analyze_again' : 'enhance', $source_expected );
		} else {
			$result = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, 1, false, '', array(), false, $editor_type, array(), $object_id );
		}
		if ( is_wp_error( $result ) ) {
			$this->maybe_send_source_request_error( $target, $object_id, $result, $source_run, $has_source && '' !== $job_id, $source_expected );
			$error_payload = $this->enhancement_error_payload( $integration, $result, $site_settings, $target );
			$status        = ! empty( $error_payload['license_flow'] ) ? 409 : 400;
			if ( ! empty( $error_payload['queueable'] ) ) {
				$status = 429;
			}
			if ( $source_run ) {
				$error_payload['source'] = $this->source_view( $target, $object_id );
			}
			wp_send_json_error( $error_payload, $status );
		}
		$source_view = $this->store_source_result( $target, $object_id, $result, $parsed, $has_source );
		unset( $result['source'] );
		$this->save_target_preview( $target, $object_id, $result );
		$this->record_stats_event(
			'ai_preview',
			array(
				'integration' => (string) $target->plugin_slug(),
				'target'      => (string) $target->key(),
				'object'      => 'taxonomy' === $target->kind() ? 'term' : 'post',
				'object_id'   => $object_id,
			)
		);

		$response = array(
			'fields'               => isset( $result['fields'] ) && is_array( $result['fields'] ) ? $result['fields'] : array(),
			'meta'                 => isset( $result['meta'] ) && is_array( $result['meta'] ) ? $result['meta'] : array(),
			'questions'            => isset( $result['questions'] ) && is_array( $result['questions'] ) ? $this->normalize_preview_questions( $result['questions'] ) : array(),
			'plans'                => isset( $result['plans'] ) ? $result['plans'] : array(),
			'quota'                => isset( $result['quota'] ) ? $result['quota'] : array(),
			'active_plan'          => isset( $result['active_plan'] ) ? $result['active_plan'] : array(),
			'upgrade_url'          => isset( $result['upgrade_url'] ) ? $result['upgrade_url'] : '',
			'buy_enhancements_url' => isset( $result['buy_enhancements_url'] ) ? $result['buy_enhancements_url'] : '',
		);
		if ( null !== $source_view ) {
			$response['source'] = $source_view;
		}
		wp_send_json_success( $response );
	}

	/**
	 * Attaches or changes the source document of a post (no remote call).
	 *
	 * @return void
	 */
	public function ajax_source_attach() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		if ( ! $this->can_edit_target( $target, $object_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
		$entry         = IC_AI_Source_Document::attach( $target, $object_id, $attachment_id );
		if ( is_wp_error( $entry ) ) {
			$notice = $this->source_error_view( $entry );
			wp_send_json_error(
				array(
					'source'        => $this->source_view( $target, $object_id, array( 'notice' => $notice ) ),
					'source_notice' => $notice,
				),
				400
			);
		}
		wp_send_json_success( array( 'source' => $this->source_view( $target, $object_id ) ) );
	}

	/**
	 * Removes the source document of a post (no remote call).
	 *
	 * @return void
	 */
	public function ajax_source_remove() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		if ( ! $this->can_edit_target( $target, $object_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( ! $this->source_sidebar_available( $target, $object_id ) ) {
			wp_send_json_error(
				array(
					'source'        => $this->source_view( $target, $object_id ),
					'source_notice' => $this->source_error_view( new WP_Error( 'ic_ai_source_not_in_plan', '' ) ),
				),
				400
			);
		}
		IC_AI_Source_Document::remove( $object_id, $target );
		wp_send_json_success( array( 'source' => $this->source_view( $target, $object_id ) ) );
	}

	/**
	 * Uses the PDF anyway / a picked product (I3 override), or undoes it. No remote call, no credit.
	 *
	 * @return void
	 */
	public function ajax_source_override() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		$context                    = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';
		$context                    = in_array( $context, array( 'review', 'check' ), true ) ? $context : '';
		$action                     = isset( $_POST['override_action'] ) ? sanitize_key( wp_unslash( $_POST['override_action'] ) ) : '';
		$group                      = isset( $_POST['group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['group_id'] ) ) : '';
		$args                       = 'check' === $context ? array( 'check' => 'result' ) : array(
			'result'  => 'review' === $context || ! empty( $this->saved_preview_response( $object_id, $target->integration() ) ),
			'context' => $context,
		);
		if ( ! $this->source_sidebar_available( $target, $object_id ) ) {
			wp_send_json_error(
				array(
					'source'        => $this->source_view( $target, $object_id, $args ),
					'source_notice' => $this->source_error_view( new WP_Error( 'ic_ai_source_not_in_plan', '' ) ),
				),
				400
			);
		}
		if ( ! in_array( $action, array( 'use', 'undo' ), true ) || strlen( $group ) > 128 ) {
			wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id, $args ) ), 400 );
		}
		$stored = 'use' === $action ? IC_AI_Source_Document::set_override( $target, $object_id, $group, get_current_user_id() ) : true;
		if ( 'undo' === $action ) {
			IC_AI_Source_Document::clear_override( $object_id );
		}
		if ( is_wp_error( $stored ) ) {
			wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id, $args ) ), 400 );
		}
		wp_send_json_success( array( 'source' => $this->source_view( $target, $object_id, $args ) ) );
	}

	/**
	 * Checks the product against its PDF: classify with the stored facts (0 credits) or extract (reads the PDF).
	 *
	 * Never retries and never reads the PDF unless the clicked credits cover it.
	 *
	 * @return void
	 */
	public function ajax_source_check() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		if ( ! $this->source_sidebar_available( $target, $object_id ) || ! IC_AI_Source_Document::check_available() ) {
			wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id ) ), 400 );
		}
		$integration   = $target->integration();
		$client        = $this->manager->client();
		$site_settings = $client->site_settings();
		$readiness     = $client->enhancement_readiness( $target );
		if ( is_wp_error( $readiness ) ) {
			wp_send_json_error( $this->enhancement_error_payload( $integration, $readiness, $site_settings, $target ), 409 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Query-string payload is parsed and normalized before use.
		$form_data = isset( $_POST['form_data'] ) ? (string) wp_unslash( $_POST['form_data'] ) : '';
		$job_id    = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$expected  = isset( $_POST['expected_credits'] ) ? absint( wp_unslash( $_POST['expected_credits'] ) ) : 0;
		$parsed    = array();
		wp_parse_str( $form_data, $parsed );
		$values    = $this->source_request_values( $target, $object_id, $parsed );
		$operation = '';
		if ( '' === $job_id ) {
			$prepared = IC_AI_Source_Document::prepare_check( $target, $object_id, $expected, $values, $values );
			if ( is_wp_error( $prepared ) ) {
				$result = $prepared;
			} else {
				$operation = $prepared['operation'];
				if ( 'extract' === $operation ) {
					IC_AI_Source_Document::record_consent( $object_id, get_current_user_id() );
				}
				$result = $client->request_source_check(
					$target,
					array(
						'context' => $prepared['context'],
						'file'    => $prepared['file'],
					)
				);
			}
		} else {
			$result = $client->request_source_check( $target, array(), $job_id );
		}
		if ( is_wp_error( $result ) ) {
			$this->send_source_check_error( $target, $object_id, $result, $expected, $site_settings );
		}
		if ( ! is_array( $result ) || ! isset( $result['source'] ) || ! is_array( $result['source'] ) ) {
			$this->send_source_check_error( $target, $object_id, new WP_Error( 'ic_ai_source_check_failed', __( 'impleCode AI is temporarily unavailable. Please try again in a moment.', 'ecommerce-product-catalog' ) ), $expected, $site_settings );
		}
		if ( isset( $result['operation'] ) && in_array( $result['operation'], array( 'classify', 'extract' ), true ) ) {
			$operation = $result['operation'];
		}
		IC_AI_Source_Document::store_result( $target, $object_id, $result['source'], IC_AI_Source_Schema::product_identity( $target, $object_id, $values ), IC_AI_Source_Document::current_values( $target, $object_id, $values ), $operation );
		wp_send_json_success( array( 'source' => $this->source_view( $target, $object_id, array( 'check' => 'result' ) ) ) );
	}

	/**
	 * Sends one content-free feedback event after a successful Apply click that showed PDF facts.
	 *
	 * A separate request after the apply, so it never blocks it; one attempt, never resent.
	 * The status of each decision comes from the stored facts (display()); the request names
	 * field keys and decisions only, and the event carries enums only (no keys, labels or values).
	 *
	 * @return void
	 */
	public function ajax_source_feedback() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		if ( ! $this->source_sidebar_available( $target, $object_id ) || ! IC_AI_Source_Document::check_available() ) {
			wp_send_json_success( array( 'sent' => false ) );
		}
		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$surface   = isset( $_POST['surface'] ) ? sanitize_key( wp_unslash( $_POST['surface'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys are sanitized and values reduced to enums below.
		$posted = isset( $_POST['decisions'] ) && is_array( $_POST['decisions'] ) ? wp_unslash( $_POST['decisions'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are reduced to enums below.
		$claimed = isset( $_POST['statuses'] ) && is_array( $_POST['statuses'] ) ? wp_unslash( $_POST['statuses'] ) : array();
		$event   = $this->source_feedback_event( $target, $object_id, $operation, $surface, $posted, $claimed );
		if ( null === $event ) {
			wp_send_json_success( array( 'sent' => false ) );
		}
		wp_send_json_success( array( 'sent' => $this->manager->client()->send_source_feedback( $event ) ) );
	}

	/**
	 * Builds the source feedback event of one Apply click, or null when there is nothing to send.
	 *
	 * Status per key: Enhance fills -> fill, choices -> ambiguous; check conflicts -> conflict,
	 * fills -> fill, choices and several values -> ambiguous. A check field that was applied no
	 * longer differs (it now matches), so for an applied key that now matches the status shown
	 * in the panel is taken, limited to the three statuses. Unknown keys are dropped.
	 *
	 * @param IC_AI_Target $target    Target.
	 * @param int          $object_id Post ID.
	 * @param string       $operation enhance|classify.
	 * @param string       $surface   sidebar|review.
	 * @param array        $posted    Key => applied|rejected|kept|skipped.
	 * @param array        $claimed   Key => status shown in the panel (applied check keys only).
	 * @return array|null
	 */
	private function source_feedback_event( $target, $object_id, $operation, $surface, array $posted, array $claimed ) {
		if ( ! in_array( $operation, array( 'enhance', 'classify' ), true ) || ! in_array( $surface, array( 'sidebar', 'review' ), true ) || empty( $posted ) ) {
			return null;
		}
		$current = null;
		if ( 'classify' === $operation && 'review' === $surface ) {
			// The review tab classifies against the stored values (OQ-8).
			$current = IC_AI_Source_Document::current_values( $target, $object_id, IC_AI_Source_Document::stored_values( $target, $object_id ) );
		}
		$display = IC_AI_Source_Document::display( $target, $object_id, null, $current );
		if ( ! is_array( $display ) || empty( $display['trusted'] ) ) {
			return null;
		}
		$result = strtolower( (string) $display['result'] );
		if ( ! in_array( $result, array( 'match', 'mismatch', 'ambiguous', 'insufficient' ), true ) ) {
			return null;
		}
		$lists  = 'classify' === $operation ? array(
			'conflicts' => 'conflict',
			'fills'     => 'fill',
			'choices'   => 'ambiguous',
			'several'   => 'ambiguous',
		) : array(
			'fills'   => 'fill',
			'choices' => 'ambiguous',
		);
		$status = array();
		foreach ( $lists as $list => $kind ) {
			foreach ( isset( $display[ $list ] ) && is_array( $display[ $list ] ) ? $display[ $list ] : array() as $item ) {
				if ( is_array( $item ) && isset( $item['key'] ) && ! isset( $status[ (string) $item['key'] ] ) ) {
					$status[ (string) $item['key'] ] = $kind;
				}
			}
		}
		$matches = 'classify' === $operation && isset( $display['matches'] ) && is_array( $display['matches'] ) ? array_map( 'strval', $display['matches'] ) : array();
		$types   = array();
		foreach ( IC_AI_Source_Schema::schema_for( $target, $object_id ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry['key'], $entry['type'] ) ) {
				$types[ (string) $entry['key'] ] = (string) $entry['type'];
			}
		}
		$decisions = array();
		foreach ( $posted as $key => $decision ) {
			$key      = sanitize_text_field( (string) $key );
			$decision = is_string( $decision ) ? sanitize_key( $decision ) : '';
			if ( ! in_array( $decision, array( 'applied', 'rejected', 'kept', 'skipped' ), true ) || ! isset( $types[ $key ] ) ) {
				continue;
			}
			$kind = isset( $status[ $key ] ) ? $status[ $key ] : '';
			if ( '' === $kind && 'applied' === $decision && in_array( $key, $matches, true ) && isset( $claimed[ $key ] ) && is_string( $claimed[ $key ] ) && in_array( $claimed[ $key ], array( 'conflict', 'fill', 'ambiguous' ), true ) ) {
				$kind = $claimed[ $key ];
			}
			if ( '' === $kind ) {
				continue;
			}
			$decisions[] = array(
				'status'     => $kind,
				'decision'   => $decision,
				'identifier' => in_array( $types[ $key ], array( 'mpn', 'gtin' ), true ) ? '1' : '0',
			);
			if ( count( $decisions ) >= 60 ) {
				break;
			}
		}
		if ( empty( $decisions ) ) {
			return null;
		}
		$basis = isset( $display['identity']['basis'] ) && is_array( $display['identity']['basis'] ) ? array_values( array_intersect( array( 'gtin', 'mpn', 'sku' ), array_map( 'strval', $display['identity']['basis'] ) ) ) : array();

		return array(
			'v'               => 1,
			'operation'       => $operation,
			'surface'         => $surface,
			'identity_result' => $result,
			'identity_basis'  => empty( $basis ) ? 'none' : implode( '+', $basis ),
			'overridden'      => ! empty( $display['overridden'] ) ? '1' : '0',
			'decisions'       => $decisions,
		);
	}

	/**
	 * Applies the ticked "Check against PDF" results (0 credits, no remote call).
	 *
	 * Values come from the stored classification, never from the request. Each field is
	 * re-checked against the value that was shown: the sidebar compares the posted form with
	 * the stored snapshot, the review page the sha256 of the shown value with the stored value.
	 * An edited field is skipped and named. Every applied field gets an audit entry.
	 *
	 * @return void
	 */
	public function ajax_source_check_apply() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		list( $target, $object_id ) = $this->source_request_object();
		$context                    = isset( $_POST['context'] ) && 'review' === sanitize_key( wp_unslash( $_POST['context'] ) ) ? 'review' : 'sidebar';
		if ( 'review' === $context ) {
			$this->reject_locked_review_action( $target );
		}
		if ( ! $this->source_sidebar_available( $target, $object_id ) || ! IC_AI_Source_Document::check_available() ) {
			wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id ) ), 400 );
		}
		$basis     = isset( $_POST['basis'] ) ? sanitize_text_field( wp_unslash( $_POST['basis'] ) ) : '';
		$keys      = static function ( $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; the values are unslashed and sanitized as text.
			$list = isset( $_POST[ $name ] ) && is_array( $_POST[ $name ] ) ? array_map( 'sanitize_text_field', array_filter( wp_unslash( $_POST[ $name ] ), 'is_string' ) ) : array();
			return array_values( array_unique( $list ) );
		};
		$selection = array(
			'replace' => $keys( 'replace' ),
			'fill'    => $keys( 'fill' ),
			'choice'  => array(),
		);
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys and values are sanitized below.
		$choices = isset( $_POST['choice'] ) && is_array( $_POST['choice'] ) ? wp_unslash( $_POST['choice'] ) : array();
		foreach ( $choices as $key => $choice ) {
			if ( is_string( $choice ) && 'keep' !== $choice && '' !== $choice && ctype_digit( $choice ) ) {
				$selection['choice'][ sanitize_text_field( (string) $key ) ] = absint( $choice );
			}
		}
		if ( 'review' === $context ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only 64-character hex values are used.
			$shown  = isset( $_POST['shown'] ) && is_array( $_POST['shown'] ) ? wp_unslash( $_POST['shown'] ) : array();
			$result = $this->apply_check_selection( $target, $object_id, $selection, $basis, $shown );
			switch ( $result['state'] ) {
				case 'forbidden':
					wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
					break;
				case 'unavailable':
					wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id ) ), 400 );
					break;
				case 'stale':
					// The facts changed since the panel was shown: show the current ones, apply nothing.
					wp_send_json_error(
						array(
							'source' => $this->source_view( $target, $object_id, array( 'check' => 'result' ) ),
							'html'   => $this->review_check_panel_html( $target, $object_id ),
						),
						409
					);
					break;
				case 'empty':
					wp_send_json_error( array( 'message' => __( 'Select at least one suggested change to apply.', 'ecommerce-product-catalog' ) ), 400 );
					break;
				case 'error':
					wp_send_json_error( array( 'message' => $result['error']->get_error_message() ), 400 );
					break;
			}
			$panel = $this->source_check_applied_panel( $result['written'], $result['skipped'], 'review' );
			// The re-rendered R panel; the page shows the D message and the skipped lines in it.
			$done = array(
				'html'    => $this->review_check_panel_html( $target, $object_id ),
				'message' => $panel['message'],
				'notes'   => $panel['notes'],
			);
			if ( ! empty( $result['skipped_keys'] ) ) {
				// Field keys of the skipped values, for the feedback event.
				$done['skipped_keys'] = $result['skipped_keys'];
			}
			wp_send_json_success( $done );
		}
		$entry   = IC_AI_Source_Document::entry( $object_id );
		$stored  = isset( $entry['analysis']['result']['at'] ) && is_string( $entry['analysis']['result']['at'] ) ? $entry['analysis']['result']['at'] : '';
		$display = IC_AI_Source_Document::display( $target, $object_id );
		if ( '' === $stored || $basis !== $stored || ! is_array( $display ) || empty( $display['trusted'] ) ) {
			// The facts changed since the panel was shown: show the current ones, apply nothing.
			wp_send_json_error( array( 'source' => $this->source_view( $target, $object_id, array( 'check' => 'result' ) ) ), 409 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Query-string payload is parsed and normalized before use.
		$form_data = isset( $_POST['form_data'] ) ? (string) wp_unslash( $_POST['form_data'] ) : '';
		$parsed    = array();
		wp_parse_str( $form_data, $parsed );
		$raw  = $this->source_request_values( $target, $object_id, $parsed );
		$live = IC_AI_Source_Document::current_values( $target, $object_id, $raw );
		// The sidebar classifies against the check-time snapshot.
		$values = IC_AI_Source_Document::check_values( $target, $object_id, $selection, null );
		if ( empty( $values ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one suggested change to apply.', 'ecommerce-product-catalog' ) ), 400 );
		}
		$snapshot = isset( $display['current'] ) && is_array( $display['current'] ) ? $display['current'] : array();
		$recheck  = $this->source_check_recheck( $target, $object_id, $values, $raw, $live, 'sidebar', $snapshot );
		$written  = $recheck['apply'];
		$skipped  = $recheck['skipped'];
		$sk_keys  = $recheck['skipped_keys'];
		$audit    = array();
		$user     = get_current_user_id();
		$time     = gmdate( 'c' );
		foreach ( $written as $value ) {
			$audit[] = array(
				'target'    => $value['key'],
				'old'       => $value['raw'],
				'new'       => $value['value'],
				'bundle_id' => $value['bundle_id'],
				'loc'       => $value['loc'],
				'user'      => $user,
				'time'      => $time,
				'stage'     => 'form',
			);
		}
		IC_AI_Source_Document::record_applied( $object_id, $audit );
		IC_AI_Source_Document::mark_applied_current( $target, $object_id, $written );
		$panel = $this->source_check_applied_panel( $written, $skipped, 'sidebar' );
		$items = array();
		foreach ( $written as $value ) {
			$items[] = array(
				'key'    => $value['key'],
				'config' => $value['config'],
				'value'  => $value['value'],
			);
		}
		$view = $this->source_view( $target, $object_id );
		if ( is_array( $view ) && isset( $view['check'] ) ) {
			$view['check']['panel'] = $panel;
		}
		$done = array(
			'apply'   => $items,
			'skipped' => $skipped,
			'source'  => $view,
		);
		if ( ! empty( $sk_keys ) ) {
			// Field keys of the skipped values, for the feedback event.
			$done['skipped_keys'] = $sk_keys;
		}
		wp_send_json_success( $done );
	}

	/**
	 * Applies a "Check against PDF" selection to a post: the review page and the bulk check (0 credits).
	 *
	 * Values come from the stored classification, never from the request. Checks in order:
	 * edit_post, the check is available, the stored result time equals $basis and the facts are
	 * trusted, then each field's shown hash against the stored value (an edited field is
	 * skipped). Writes the fields until the first error, then the audit rows and the applied
	 * snapshot (also after an error). Never reads a memoized schema.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 *
	 * @param IC_AI_Target $target       Post target.
	 * @param int          $post_id      Post ID.
	 * @param array        $selection    {replace: string[], fill: string[], choice: {key: int}}.
	 * @param string       $basis        Stored result time the user saw.
	 * @param array        $shown        Field key => sha256 of the value that was shown.
	 * @param bool         $name_dropped Bulk check: also skip and name a picked field that is no longer
	 *                                   a change because it was edited after the check.
	 * @return array {state: forbidden|unavailable|stale|empty|error|applied, written, skipped, skipped_keys, error, undo}.
	 */
	public function apply_check_selection( $target, $post_id, array $selection, $basis, array $shown, $name_dropped = false ) {
		$out = array(
			'state'        => 'applied',
			'written'      => array(),
			'skipped'      => array(),
			'skipped_keys' => array(),
			'error'        => null,
			'undo'         => array(),
		);
		if ( class_exists( 'IC_AI_Source_Schema', false ) ) {
			// A write never reads a memoized schema.
			IC_AI_Source_Schema::memoize( false );
		}
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $this->can_edit_target( $target, $post_id ) ) {
			$out['state'] = 'forbidden';
			return $out;
		}
		if ( ! $this->source_sidebar_available( $target, $post_id ) || ! IC_AI_Source_Document::check_available() ) {
			$out['state'] = 'unavailable';
			return $out;
		}
		$entry   = IC_AI_Source_Document::entry( $post_id );
		$stored  = isset( $entry['analysis']['result']['at'] ) && is_string( $entry['analysis']['result']['at'] ) ? $entry['analysis']['result']['at'] : '';
		$display = IC_AI_Source_Document::display( $target, $post_id );
		if ( '' === $stored || (string) $basis !== $stored || ! is_array( $display ) || empty( $display['trusted'] ) ) {
			$out['state'] = 'stale';
			return $out;
		}
		$raw  = IC_AI_Source_Document::stored_values( $target, $post_id );
		$live = IC_AI_Source_Document::current_values( $target, $post_id, $raw );
		// The review page classifies against the stored values (OQ-8).
		$values  = IC_AI_Source_Document::check_values( $target, $post_id, $selection, $live );
		$dropped = $name_dropped ? $this->source_check_dropped( $target, $post_id, $selection, $values, $live, $shown ) : array(
			'skipped'      => array(),
			'skipped_keys' => array(),
		);
		if ( empty( $values ) && empty( $dropped['skipped_keys'] ) ) {
			$out['state'] = 'empty';
			return $out;
		}
		$recheck             = $this->source_check_recheck( $target, $post_id, $values, $raw, $live, 'review', $shown );
		$apply               = $recheck['apply'];
		$out['skipped']      = array_merge( $recheck['skipped'], $dropped['skipped'] );
		$out['skipped_keys'] = array_merge( $recheck['skipped_keys'], $dropped['skipped_keys'] );
		$written             = array();
		$error               = null;
		$before              = array();
		if ( ! empty( $apply ) ) {
			$post_update = array( 'ID' => $post_id );
			$post_dirty  = false;
			$enhanced    = false;
			$handled     = false;
			$observe     = static function ( $adapted ) use ( &$handled ) {
				// Another plugin wrote the field: the bulk check's undo can't restore it.
				$handled = is_array( $adapted ) && ! empty( $adapted['handled'] );
				return $adapted;
			};
			$this->start_managed_write( $post_id );
			add_filter( 'ic_ai_apply_saved_preview_post_field', $observe, PHP_INT_MAX );
			foreach ( $apply as $value ) {
				$parts   = explode( '.', $value['key'], 2 );
				$name    = isset( $parts[1] ) ? $parts[1] : $parts[0];
				$field   = $this->source_field_definition( $target, $value['key'] );
				$type    = null === $field ? '' : $this->field_type( $field );
				$handled = false;
				if ( 'meta' === $type || 'custom_meta' === $type ) {
					// The stored value before the write, for the bulk check's undo.
					$meta_key                = ! empty( $field['meta_key'] ) ? (string) $field['meta_key'] : $name;
					$before[ $value['key'] ] = array(
						'meta_key' => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Array key of the undo record; no query runs here.
						'had'      => metadata_exists( 'post', $post_id, $meta_key ),
						'before'   => get_post_meta( $post_id, $meta_key, true ),
					);
				}
				$result = null === $field ? null : $this->apply_saved_preview_field_to_post( $post_id, $name, $field, $value['value'], $post_update, $post_dirty, $enhanced );
				if ( is_wp_error( $result ) ) {
					$error = $result;
					break;
				}
				if ( null !== $field ) {
					if ( $handled || ( 'meta' !== $type && 'custom_meta' !== $type ) ) {
						$value['handled'] = true;
					}
					$written[] = $value;
				}
			}
			remove_filter( 'ic_ai_apply_saved_preview_post_field', $observe, PHP_INT_MAX );
			if ( $post_dirty ) {
				wp_update_post( $post_update );
			}
			// The draft is kept and the post is not marked enhanced: these values come from the PDF, not from AI.
			$this->refresh_post_read_caches( $post_id );
			$this->finish_managed_write( $post_id );
		}
		$audit = array();
		$user  = get_current_user_id();
		$time  = gmdate( 'c' );
		foreach ( $written as $value ) {
			$audit[] = array(
				'target'    => $value['key'],
				'old'       => $value['raw'],
				'new'       => $value['value'],
				'bundle_id' => $value['bundle_id'],
				'loc'       => $value['loc'],
				'user'      => $user,
				'time'      => $time,
			);
			if ( ! empty( $value['handled'] ) ) {
				// Written outside one plain meta row: named by the undo, never half restored.
				$out['undo'][] = array(
					'key'        => $value['key'],
					'label'      => $value['label'],
					'restorable' => false,
				);
				continue;
			}
			if ( ! isset( $before[ $value['key'] ] ) ) {
				continue;
			}
			$row   = $before[ $value['key'] ];
			$after = get_post_meta( $post_id, $row['meta_key'], true );
			if ( $row['had'] && maybe_serialize( $row['before'] ) === maybe_serialize( $after ) ) {
				continue; // Nothing changed in the stored row: nothing to undo.
			}
			$out['undo'][] = array(
				'key'       => $value['key'],
				'label'     => $value['label'],
				'meta_key'  => $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Array key of the undo record; no query runs here.
				'had'       => $row['had'],
				'before'    => $row['before'],
				'after'     => $after,
				'old'       => isset( $value['old'] ) && is_scalar( $value['old'] ) ? (string) $value['old'] : '',
				'new'       => $value['value'],
				'unit'      => isset( $value['unit'] ) && is_scalar( $value['unit'] ) ? (string) $value['unit'] : '',
				'bundle_id' => $value['bundle_id'],
				'loc'       => $value['loc'],
			);
		}
		IC_AI_Source_Document::record_applied( $post_id, $audit );
		IC_AI_Source_Document::mark_applied_current( $target, $post_id, $written );
		$out['written'] = $written;
		if ( null !== $error ) {
			$out['state'] = 'error';
			$out['error'] = $error;
		}
		return $out;
	}

	/**
	 * Re-checks each value to apply against the value that was shown.
	 *
	 * The review page compares the sha256 of the shown value with the stored value, the
	 * sidebar the posted form value with the check-time snapshot. An edited field is skipped
	 * and named; a value without a field configuration is dropped.
	 *
	 * @param IC_AI_Target $target  Post target.
	 * @param int          $post_id Post ID.
	 * @param array        $values  check_values() result.
	 * @param array        $raw     Raw current values by key.
	 * @param array        $live    Current values (wire shape) by key.
	 * @param string       $context review or sidebar.
	 * @param array        $shown   Review: key => sha256 of the shown value; sidebar: the check-time snapshot.
	 * @return array {apply, skipped: labels, skipped_keys}.
	 */
	private function source_check_recheck( $target, $post_id, array $values, array $raw, array $live, $context, array $shown ) {
		$labels  = $this->source_schema_labels( $target, $post_id );
		$apply   = array();
		$skipped = array();
		$sk_keys = array();
		foreach ( $values as $value ) {
			$key   = $value['key'];
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
			$now   = isset( $live[ $key ] ) ? (string) $live[ $key ] : '';
			if ( 'review' === $context ) {
				$hash    = isset( $shown[ $key ] ) && is_string( $shown[ $key ] ) ? strtolower( $shown[ $key ] ) : '';
				$changed = 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) || ! hash_equals( $hash, hash( 'sha256', $now ) );
			} else {
				$changed = ( isset( $shown[ $key ] ) && is_scalar( $shown[ $key ] ) ? (string) $shown[ $key ] : '' ) !== $now;
			}
			$config = isset( $labels[ $key ] ) ? $this->source_field_config( $target, $key, $labels[ $key ] ) : null;
			if ( null === $config ) {
				continue;
			}
			if ( $changed ) {
				// Apply re-check: the field was edited after the check, so its value stays.
				$skipped[] = $label;
				$sk_keys[] = $key;
				continue;
			}
			$value['label']  = $label;
			$value['config'] = $config;
			$value['raw']    = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
			$apply[]         = $value;
		}
		return array(
			'apply'        => $apply,
			'skipped'      => $skipped,
			'skipped_keys' => $sk_keys,
		);
	}

	/**
	 * Returns the picked fields that check_values() dropped because they were edited after the check.
	 *
	 * A ticked fill whose field got a value, a replacement whose field was emptied or now equals
	 * the PDF, a choice whose row changed: no longer a change, so nothing is written. The bulk
	 * check names each one whose current value differs from the shown value.
	 *
	 * @param IC_AI_Target $target    Post target.
	 * @param int          $post_id   Post ID.
	 * @param array        $selection {replace, fill, choice}.
	 * @param array        $values    check_values() result.
	 * @param array        $live      Current values (wire shape) by key.
	 * @param array        $shown     Field key => sha256 of the value that was shown.
	 * @return array {skipped: labels, skipped_keys}.
	 */
	private function source_check_dropped( $target, $post_id, array $selection, array $values, array $live, array $shown ) {
		$picked = array();
		foreach ( array( 'replace', 'fill' ) as $kind ) {
			if ( isset( $selection[ $kind ] ) && is_array( $selection[ $kind ] ) ) {
				$picked = array_merge( $picked, array_map( 'strval', $selection[ $kind ] ) );
			}
		}
		if ( isset( $selection['choice'] ) && is_array( $selection['choice'] ) ) {
			$picked = array_merge( $picked, array_map( 'strval', array_keys( $selection['choice'] ) ) );
		}
		$kept = array();
		foreach ( $values as $value ) {
			$kept[ (string) $value['key'] ] = true;
		}
		$labels = $this->source_schema_labels( $target, $post_id );
		$out    = array(
			'skipped'      => array(),
			'skipped_keys' => array(),
		);
		foreach ( array_unique( $picked ) as $key ) {
			if ( isset( $kept[ $key ] ) || ! isset( $labels[ $key ] ) || ! isset( $shown[ $key ] ) || ! is_string( $shown[ $key ] ) ) {
				continue;
			}
			$hash = strtolower( $shown[ $key ] );
			$now  = isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? (string) $live[ $key ] : '';
			if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) || hash_equals( $hash, hash( 'sha256', $now ) ) ) {
				continue;
			}
			$out['skipped'][]      = $labels[ $key ];
			$out['skipped_keys'][] = $key;
		}
		return $out;
	}

	/**
	 * Returns the "Applied" check panel (D): the applied changes and one line per skipped field.
	 *
	 * @param array  $applied List of applied values {label, old, value, unit}.
	 * @param array  $skipped Labels of the skipped fields.
	 * @param string $context sidebar or review (no "Save the post" line).
	 * @return array {kind, message, decision, sections, lists, labels, apply, notes}.
	 */
	private function source_check_applied_panel( array $applied, array $skipped, $context ) {
		$count = count( $applied );
		$parts = array();
		foreach ( $applied as $value ) {
			$new     = $this->source_display_value( $value['value'], $value['unit'] );
			$parts[] = '' !== $value['old'] ? sprintf(
				/* translators: 1: field label, 2: this product's value before, 3: the applied PDF value. */
				__( '%1$s: %2$s → %3$s.', 'ecommerce-product-catalog' ),
				$value['label'],
				$value['old'],
				$new
			) : sprintf(
				/* translators: 1: field label, 2: the applied PDF value. */
				__( '%1$s: %2$s.', 'ecommerce-product-catalog' ),
				$value['label'],
				$new
			);
		}
		$message = null;
		if ( $count > 0 ) {
			$message = $this->source_message(
				'D',
				'',
				'ok',
				sprintf(
					/* translators: %d: number of applied changes. */
					_n( '%d change applied', '%d changes applied', $count, 'ecommerce-product-catalog' ),
					$count
				),
				array(
					implode( ' ', $parts ),
					'sidebar' === $context ? _n( 'Save the post to keep it.', 'Save the post to keep them.', $count, 'ecommerce-product-catalog' ) : '',
				)
			);
		}
		$notes = array();
		foreach ( $skipped as $label ) {
			$notes[] = sprintf(
				/* translators: %s: field label. */
				__( "%s wasn't changed: it was edited after the check.", 'ecommerce-product-catalog' ),
				$label
			);
		}
		return array(
			'kind'     => 'D',
			'message'  => $message,
			'decision' => null,
			'sections' => array(),
			'lists'    => array(),
			'labels'   => array(),
			'apply'    => null,
			'notes'    => $notes,
		);
	}

	/**
	 * Sends the response of a refused or pending check request.
	 *
	 * @param IC_AI_Target $target        Target.
	 * @param int          $post_id       Post ID.
	 * @param WP_Error     $error         Request error.
	 * @param int          $expected      Credits the user clicked.
	 * @param array        $site_settings Site settings before the request.
	 * @return void
	 */
	private function send_source_check_error( $target, $post_id, $error, $expected, $site_settings ) {
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();
		$body = isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
		if ( 'ic_ai_job_pending' === $error->get_error_code() ) {
			wp_send_json_success(
				array(
					'pending'    => true,
					'job_id'     => isset( $body['job_id'] ) && is_scalar( $body['job_id'] ) ? sanitize_text_field( (string) $body['job_id'] ) : '',
					'poll_after' => isset( $body['poll_after'] ) && absint( $body['poll_after'] ) > 0 ? absint( $body['poll_after'] ) : 2,
				)
			);
		}
		$code  = $this->source_error_code( $error );
		$costs = IC_AI_Source_Document::credit_costs();
		$args  = array();
		switch ( $code ) {
			case 'ic_ai_source_extract_required':
				// The stored facts can't be used: offer reading the PDF (A2 cost), never read it automatically.
				IC_AI_Source_Document::drop_bundle( $post_id );
				$required               = (int) $costs['source_analysis'];
				$message                = $this->source_notice_message(
					'ic_ai_credit_cost_changed',
					array(
						'required'        => $required,
						'clicked_reading' => false,
					),
					$costs
				);
				$args['check_required'] = $required;
				break;
			case 'ic_ai_source_check_rate_limited':
				$message                = $this->source_message( 'G', $code, 'error', __( 'Too many checks right now', 'ecommerce-product-catalog' ), array( __( 'Try again in a minute.', 'ecommerce-product-catalog' ) ) );
				$args['check_retry_ms'] = isset( $body['retry_after_ms'] ) ? absint( $body['retry_after_ms'] ) : ( isset( $body['retry_after'] ) ? absint( $body['retry_after'] ) * 1000 : 0 );
				break;
			case 'ic_ai_credit_cost_changed':
				$required               = isset( $data['required'] ) ? absint( $data['required'] ) : ( isset( $body['required'] ) ? absint( $body['required'] ) : 0 );
				$message                = $this->source_notice_message(
					$code,
					array(
						'required'        => $required,
						'clicked_reading' => (int) $expected > 0,
					),
					$costs
				);
				$args['check_required'] = $required;
				break;
			default:
				$mapped  = in_array( $code, array( 'ic_ai_source_not_allowed', 'ic_ai_source_not_in_plan', 'ic_ai_source_context_invalid' ), true ) ? null : $this->source_request_error( $target, $post_id, $error, $expected );
				$message = null;
				if ( null !== $mapped ) {
					$message = $mapped['message'];
					$args    = $mapped['args'];
					unset( $args['required'] );
				}
		}
		if ( ! is_array( $message ) ) {
			// Anything else: today's error payload; the view is recomputed, so a refreshed plan hides the check.
			$integration       = $target->integration();
			$payload           = $this->enhancement_error_payload( $integration, $error, $site_settings, $target );
			$status            = ! empty( $payload['license_flow'] ) ? 409 : 400;
			$payload['source'] = $this->source_view( $target, $post_id );
			wp_send_json_error( $payload, $status );
		}
		$message['code']    = $code;
		$message['actions'] = array_values(
			array_filter(
				$message['actions'],
				static function ( $action ) {
					// The check context has no Enhance-without-the-PDF runs.
					return ! isset( $action['type'] ) || ! in_array( $action['type'], array( 'without', 'withoutPdf' ), true );
				}
			)
		);
		$args[ 'L' === $message['state'] ? 'notice' : 'message' ] = $message;
		wp_send_json_error(
			array(
				'message'      => $message['head'],
				'code'         => $code,
				'source'       => $this->source_view( $target, $post_id, $args ),
				'source_error' => $message,
			),
			400
		);
	}

	/**
	 * Resolves the target and post of a source document request or sends today's errors.
	 *
	 * @return array {0: IC_AI_Target, 1: int}.
	 */
	private function source_request_object() {
		$target = $this->request_target();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify the shared nonce first.
		$object_id = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $target->integration() || ! $this->request_target_object( $target, $object_id ) || ! class_exists( 'IC_AI_Source_Document', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $object_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		return array( $target, $object_id );
	}

	/**
	 * Whether the source document sidebar is available for a post.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @return bool
	 */
	private function source_sidebar_available( $target, $post_id ) {
		return class_exists( 'IC_AI_Source_Document', false ) && IC_AI_Source_Document::available_for( $target, $post_id );
	}

	/**
	 * Returns the privacy details of the source document card (link label, hide label and the detail lines).
	 *
	 * @param bool $check Whether "Check against PDF" is offered (it sends the PDF too).
	 * @return array
	 */
	private function source_privacy_details( $check = false ) {
		return array(
			'label' => __( 'How the PDF is handled', 'ecommerce-product-catalog' ),
			'hide'  => __( 'Hide details', 'ecommerce-product-catalog' ),
			'lines' => array(
				$check ? __( 'Your PDF is processed by the impleCode AI service when you click Enhance with PDF, Check against PDF or Read again. The file is not stored.', 'ecommerce-product-catalog' ) : __( 'Your PDF is processed by the impleCode AI service when you click Enhance with PDF or Read again. The file is not stored.', 'ecommerce-product-catalog' ),
				__( 'Its extracted text is kept encrypted for up to 24 hours for retries, then deleted.', 'ecommerce-product-catalog' ),
				__( 'Only the text is sent to the AI provider, with storage turned off.', 'ecommerce-product-catalog' ),
			),
		);
	}

	/**
	 * Returns the source document view of a post for the sidebar.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $args    View options.
	 * @return array|null Null when the sidebar is unavailable.
	 */
	private function source_view( $target, $post_id, $args = array() ) {
		if ( ! $this->source_sidebar_available( $target, $post_id ) ) {
			return null;
		}
		$args    = is_array( $args ) ? $args : array();
		$state   = IC_AI_Source_Document::sidebar_state( $target, $post_id );
		$costs   = $state['costs'];
		$enhance = (int) $costs['enhance'];
		$reading = (int) $costs['source_analysis'];
		$source  = $state['source'];
		$view    = array(
			'state'     => 'B',
			'lead'      => __( "AI suggests changes from this product's data. You review each one before it's applied.", 'ecommerce-product-catalog' ),
			'drop'      => null,
			'card'      => null,
			'button'    => array(
				'label'     => __( 'Enhance', 'ecommerce-product-catalog' ),
				'predicted' => $enhance,
			),
			'cost'      => $this->credit_usage_text( $enhance ),
			'readAgain' => null,
			'notice'    => isset( $args['notice'] ) && is_array( $args['notice'] ) ? $args['notice'] : null,
			'message'   => null,
			'fills'     => array(),
			'freeText'  => __( 'No AI Credit was used.', 'ecommerce-product-catalog' ),
			'costs'     => $costs,
		);
		if ( null === $source ) {
			$view['drop'] = array(
				'title' => __( 'Add product datasheet (PDF)', 'ecommerce-product-catalog' ),
				'hint'  => __( 'Optional. Specifications are filled from it.', 'ecommerce-product-catalog' ),
			);
			return $view;
		}
		$entry    = IC_AI_Source_Document::entry( $post_id );
		$result   = isset( $entry['analysis']['result'] ) && is_array( $entry['analysis']['result'] ) ? $entry['analysis']['result'] : array();
		$verdict  = is_array( $source['identity'] ) && isset( $source['identity']['result'] ) ? (string) $source['identity']['result'] : '';
		$reason   = is_array( $source['identity'] ) && isset( $source['identity']['reason'] ) ? (string) $source['identity']['reason'] : '';
		$status   = $source['status'];
		$predict  = (int) $state['predicted']['enhance'];
		$badges   = array(
			'not_read'  => array( __( 'Not read yet', 'ecommerce-product-catalog' ), 'n' ),
			'used'      => array( __( 'Used', 'ecommerce-product-catalog' ), 'g' ),
			'not_used'  => array( __( 'Not used', 'ecommerce-product-catalog' ), 'y' ),
			'changed'   => array( __( 'Changed', 'ecommerce-product-catalog' ), 'bl' ),
			'cant_read' => array( __( "Can't read", 'ecommerce-product-catalog' ), 'r' ),
		);
		$badge    = isset( $badges[ $status ] ) ? $badges[ $status ] : $badges['not_read'];
		$links    = array(
			array(
				'action' => 'choose',
				'label'  => __( 'Change', 'ecommerce-product-catalog' ),
			),
			array(
				'action' => 'remove',
				'label'  => __( 'Remove', 'ecommerce-product-catalog' ),
			),
		);
		$hint     = null;
		$valid    = ! empty( $source['bundle_valid'] );
		$override = ! empty( $source['overridden'] );
		$review   = isset( $args['context'] ) && 'review' === $args['context'];
		$check_on = ! $review && IC_AI_Source_Document::check_available();
		$read_one = 'cant_read' !== $status && $valid && ( $override || in_array( $verdict, array( 'MATCH', 'MISMATCH', 'INSUFFICIENT', 'AMBIGUOUS' ), true ) );
		if ( $read_one ) {
			$links[] = array(
				'action' => 'readAgain',
				'label'  => __( 'Read again', 'ecommerce-product-catalog' ),
			);
		}
		if ( 'not_read' === $status ) {
			$view['state'] = 'C';
			$hint          = $check_on ? __( "Sent to impleCode AI only when you click a button. The file isn't stored.", 'ecommerce-product-catalog' ) : __( "Sent to impleCode AI only when you click the button. The file isn't stored.", 'ecommerce-product-catalog' );
		} elseif ( 'changed' === $status ) {
			$view['state'] = 'K';
			$hint          = __( "The file or this product's fields changed since it was read.", 'ecommerce-product-catalog' );
		} elseif ( 'cant_read' === $status ) {
			$view['state'] = 'M';
		} elseif ( 'MISMATCH' === $verdict ) {
			$view['state'] = $override ? 'G2' : 'G';
		} elseif ( 'AMBIGUOUS' === $verdict ) {
			$view['state'] = ( 'contradiction' === $reason ? 'I' : 'H' ) . ( $override ? '2' : '' );
		} elseif ( 'INSUFFICIENT' === $verdict ) {
			$view['state'] = 'J';
		} else {
			$view['state'] = 'E';
		}
		$view['card'] = array(
			'tag'      => __( 'PDF', 'ecommerce-product-catalog' ),
			'filename' => $source['filename'],
			'badge'    => array(
				'text' => $badge[0],
				'tone' => $badge[1],
			),
			'links'    => $links,
			'hint'     => $hint,
			// SOURCE-PHASE6: "How the PDF is handled" while the next click sends the PDF (C, K, M; N and O below), never on the review page.
			'privacy'  => ( ! $review && in_array( $view['state'], array( 'C', 'K', 'M' ), true ) ) ? $this->source_privacy_details( $check_on ) : null,
		);
		$reason_read = sprintf(
			/* translators: %d: AI Credits used to read the PDF. */
			__( '%d to read the PDF', 'ecommerce-product-catalog' ),
			$reading
		);
		$view['button'] = array(
			'label'     => in_array( $view['state'], array( 'C', 'K', 'M' ), true ) ? __( 'Enhance with PDF', 'ecommerce-product-catalog' ) : __( 'Enhance Again', 'ecommerce-product-catalog' ),
			'predicted' => $predict,
		);
		if ( 'M' === $view['state'] && $valid ) {
			// M after a failed read with earlier facts still valid: the next click reads the PDF again.
			$predict                     = (int) $state['predicted']['analyze_again'];
			$view['button']['intent']    = 'analyze_again';
			$view['button']['predicted'] = $predict;
		}
		$view['cost']          = $this->credit_usage_text( $predict );
		$view['button']['why'] = '';
		if ( $predict > $enhance ) {
			$view['button']['why'] = $reason_read;
		} elseif ( ( $valid && ( 'MATCH' === $verdict || $override ) ) || ! empty( $source['facts_reused'] ) ) {
			// Facts saved here, or read from this file on another product and still kept by impleCode AI.
			$view['button']['why'] = __( 'saved facts reused', 'ecommerce-product-catalog' );
		}
		if ( '' !== $view['button']['why'] ) {
			$view['cost'] = $this->source_cost_with_reason( $predict, $view['button']['why'] );
		}
		if ( $read_one ) {
			$again             = (int) $state['predicted']['analyze_again'];
			$view['readAgain'] = array(
				'label'     => __( 'Read PDF Again & Enhance', 'ecommerce-product-catalog' ),
				'predicted' => $again,
				'cost'      => $this->source_cost_with_reason( $again, $reason_read ),
			);
		}
		if ( isset( $args['required'] ) && (int) $args['required'] > $view['button']['predicted'] ) {
			// State N: the saved facts can't be reused, so the next click must cover reading the PDF.
			$required          = (int) $args['required'];
			$view['button']    = array(
				'label'     => __( 'Enhance with PDF', 'ecommerce-product-catalog' ),
				'predicted' => $required,
				'why'       => $required > $enhance ? $reason_read : '',
			);
			$view['cost']      = '' !== $view['button']['why'] ? $this->source_cost_with_reason( $required, $view['button']['why'] ) : $this->credit_usage_text( $required );
			$view['readAgain'] = null;
			if ( ! empty( $source['read_before'] ) ) {
				$view['card']['badge'] = array(
					'text' => $badges['changed'][0],
					'tone' => $badges['changed'][1],
				);
			}
			$view['card']['links']   = array_slice( $links, 0, 2 );
			$view['card']['privacy'] = $review ? null : $this->source_privacy_details( $check_on );
		}
		$view['override']   = $override;
		$view['decision']   = null;
		$view['regenerate'] = $valid && (int) $view['button']['predicted'] === $enhance && ! isset( $view['button']['intent'] ) ? array(
			'intent'   => 'enhance',
			'expected' => $enhance,
		) : null;
		if ( 'M' === $view['state'] ) {
			$error           = isset( $entry['read_error'] ) ? (string) $entry['read_error'] : '';
			$view['message'] = $this->source_notice_message( $error, array( 'max_pages' => $state['limits']['max_pages'] ), $costs );
		} elseif ( ! empty( $args['result'] ) && ! empty( $result ) ) {
			$item            = isset( $args['item'] ) && $args['item'] instanceof IC_AI_Review_Item ? $args['item'] : IC_AI_Review_Item::from_post_draft( $post_id );
			$display         = $item->source( $target );
			$display         = is_array( $display ) ? $display : array();
			$review_display  = $display;
			$view['fills']   = $this->source_view_fills( $target, $post_id, $display );
			$view['choices'] = $this->source_view_choices( $target, $post_id, $display );
			if ( $override ) {
				$view['message'] = $this->source_override_message( $target, $view['state'], $result, $entry, $view['fills'], $display );
			} else {
				$view['message'] = $this->source_result_message( $target, $post_id, $view['state'], $result, $entry, $view['fills'], $view['choices'], $review );
				$differ          = $check_on && is_array( $view['message'] ) && 'E' === $view['message']['state'] && ! empty( $display['conflicts'] ) && is_array( $display['conflicts'] ) ? count( $display['conflicts'] ) : 0;
				if ( $differ > 0 ) {
					// E3: the PDF disagrees with the product; "Check differences" opens C without a request.
					$view['message']['lines'][] = sprintf(
						/* translators: %d: number of product values that differ from the PDF. */
						_n( '%d value differs from the PDF and was left as it is.', '%d values differ from the PDF and were left as they are.', $differ, 'ecommerce-product-catalog' ),
						$differ
					);
					$view['message']['actions'][] = array(
						'type'  => 'checkDiff',
						'label' => __( 'Check differences', 'ecommerce-product-catalog' ),
					);
					$check_diff                   = $this->source_check_panel( $target, $post_id, $display, 'E' );
				}
				if ( $valid && in_array( $view['state'], array( 'G', 'H', 'I' ), true ) && ! isset( $args['required'] ) ) {
					$view['decision'] = $this->source_decision( $target, $post_id, $view['state'], $result, $entry, $costs );
				}
			}
		}
		if ( isset( $args['message'] ) && is_array( $args['message'] ) ) {
			$view['message'] = $args['message'];
		}
		if ( $check_on ) {
			$check_credits = isset( $state['predicted']['check'] ) ? (int) $state['predicted']['check'] : IC_AI_Source_Document::check_credits( $target, $post_id );
			if ( isset( $args['check_required'] ) ) {
				// N for the check: the stored facts can't be used, so the next check reads the PDF.
				$check_credits = (int) $args['check_required'];
			}
			$check_read    = ! $valid || $check_credits > 0;
			$view['check'] = array(
				'label'        => __( 'Check against PDF', 'ecommerce-product-catalog' ),
				'predicted'    => $check_credits,
				'operation'    => $check_read ? 'extract' : 'classify',
				'cost'         => 0 === $check_credits ? __( 'No AI Credit · uses what was already read from the PDF', 'ecommerce-product-catalog' ) : sprintf(
					/* translators: %s: AI Credit usage text, for example "Uses 1 AI Credit". */
					__( '%s · to read the PDF', 'ecommerce-product-catalog' ),
					$this->credit_usage_text( $check_credits )
				),
				'progress'     => __( 'Checking this product against the PDF…', 'ecommerce-product-catalog' ),
				'reading'      => $check_read ? __( 'Reading the PDF first takes up to a minute.', 'ecommerce-product-catalog' ) : '',
				'retryAfterMs' => isset( $args['check_retry_ms'] ) ? absint( $args['check_retry_ms'] ) : 0,
				'panel'        => null,
				'diff'         => isset( $check_diff ) ? $check_diff : null,
			);
			if ( isset( $args['check'] ) && 'result' === $args['check'] ) {
				$checked = IC_AI_Source_Document::display( $target, $post_id );
				if ( is_array( $checked ) ) {
					$view['check']['panel'] = $this->source_check_panel( $target, $post_id, $checked, $view['state'] );
				}
			}
		}
		if ( $review ) {
			$view['card']['links'] = array();
			if ( is_array( $view['message'] ) && ! empty( $view['message']['actions'] ) ) {
				$view['message']['actions'] = array_values(
					array_filter(
						$view['message']['actions'],
						static function ( $action ) {
							// C1-F1: the review page has no handler for 'without'/'withoutPdf'; its own Enhance Again makes that request.
							return ! isset( $action['type'] ) || ! in_array( $action['type'], array( 'goField', 'chooseValue', 'without', 'withoutPdf' ), true );
						}
					)
				);
			}
			// OQ-F: a new PDF is attached and read on the edit screen, so the review page links "Choose another PDF" there.
			$edit_link = (string) get_edit_post_link( $post_id, 'raw' );
			foreach ( array( 'message', 'decision' ) as $part ) {
				if ( empty( $view[ $part ]['actions'] ) || ! is_array( $view[ $part ]['actions'] ) ) {
					continue;
				}
				$actions = array();
				foreach ( $view[ $part ]['actions'] as $action ) {
					if ( isset( $action['type'] ) && 'choose' === $action['type'] ) {
						if ( '' === $edit_link ) {
							continue;
						}
						$action['href'] = esc_url_raw( $edit_link );
					}
					$actions[] = $action;
				}
				$view[ $part ]['actions'] = $actions;
			}
			$view['review'] = array(
				'title' => __( 'Product datasheet', 'ecommerce-product-catalog' ),
				'table' => null,
				'line'  => null,
				'also'  => array(),
			);
			if ( isset( $review_display ) && ! empty( $review_display['trusted'] ) ) {
				$view['review']['also'] = $this->source_review_also( $target, $post_id, $review_display );
				if ( 'E' === $view['state'] && 'MATCH' === $verdict && ! $override ) {
					$view['review'] = array_merge( $view['review'], $this->source_review_match( $target, $post_id, $result, $review_display ) );
					// R1: the panel shows the identifier table and the matched line instead of the sidebar's E message.
					$view['message'] = null;
				}
			}
		}
		return $view;
	}

	/**
	 * Returns the parts of the "different product" line of a stored check: the identifier type label,
	 * the identifiers in the PDF and this product's identifier.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 *
	 * @param IC_AI_Target $target Target.
	 * @param array        $entry  Stored source entry.
	 * @return array {type, pdf, product}.
	 */
	public function check_mismatch_args( $target, array $entry ) {
		$result   = isset( $entry['analysis']['result'] ) && is_array( $entry['analysis']['result'] ) ? $entry['analysis']['result'] : array();
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		$product  = isset( $result['product_identity'] ) && is_array( $result['product_identity'] ) ? $result['product_identity'] : array();
		$compared = isset( $identity['details']['comparable'] ) && is_array( $identity['details']['comparable'] ) ? array_values( $identity['details']['comparable'] ) : array();
		$type     = isset( $compared[0] ) ? (string) $compared[0] : 'mpn';
		return array(
			'type'    => $this->source_type_label( $target, $type ),
			'pdf'     => $this->source_list( $this->source_groups_values( $this->source_entry_groups( $entry ), $type ) ),
			'product' => $this->source_product_value( $product, $type ),
		);
	}

	/**
	 * Returns the "Check against PDF" result panel of a display classification (states C, E, F; H/I use the Phase 5 cards).
	 *
	 * Replacements are never preselected, fills are ticked, several values keep this product's value,
	 * check-yourself items are read-only. Values come from the stored classification only.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $display IC_AI_Source_Document::display() result.
	 * @param string       $state   Sidebar state letter (H or I for several products in the PDF).
	 * @return array|null {kind, message, decision, sections, lists, labels, apply, basis, operation}.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function source_check_panel( $target, $post_id, array $display, $state ) {
		$entry  = IC_AI_Source_Document::entry( $post_id );
		$entry  = is_array( $entry ) ? $entry : array();
		$result = isset( $entry['analysis']['result'] ) && is_array( $entry['analysis']['result'] ) ? $entry['analysis']['result'] : array();
		$costs  = IC_AI_Source_Document::credit_costs();
		$panel  = array(
			'kind'      => 'C',
			'message'   => null,
			'decision'  => null,
			'sections'  => array(),
			'lists'     => array(),
			'labels'    => array(
				'product' => __( 'This product', 'ecommerce-product-catalog' ),
				'pdf'     => __( 'In the PDF', 'ecommerce-product-catalog' ),
				'empty'   => __( 'empty', 'ecommerce-product-catalog' ),
			),
			'apply'     => null,
			'basis'     => isset( $display['basis'] ) ? (string) $display['basis'] : '',
			'operation' => 'classify',
		);
		if ( empty( $display['trusted'] ) ) {
			$verdict = isset( $display['result'] ) ? (string) $display['result'] : '';
			if ( 'MISMATCH' === $verdict ) {
				$args = $this->check_mismatch_args( $target, $entry );
				$text = sprintf(
					/* translators: 1: identifier type, for example MPN, 2: identifiers in the PDF, 3: this product's identifier. */
					__( 'This PDF is for %1$s %2$s; this product is %3$s.', 'ecommerce-product-catalog' ),
					$args['type'],
					$args['pdf'],
					$args['product']
				);
				$decision = $this->source_decision( $target, $post_id, 'G', $result, $entry, $costs );
				$reading  = (int) $costs['source_analysis'];
				foreach ( $decision['actions'] as $index => $action ) {
					if ( 'choose' === $action['type'] ) {
						$decision['actions'][ $index ]['cost'] = sprintf(
							/* translators: %d: AI Credits reading a new PDF uses. */
							_n( 'Reading the new PDF uses %d AI Credit when you click Check against PDF.', 'Reading the new PDF uses %d AI Credits when you click Check against PDF.', $reading, 'ecommerce-product-catalog' ),
							$reading
						);
					} elseif ( 'useAnyway' === $action['type'] ) {
						// The same stored I3 choice as "Use this PDF anyway"; then C is shown without a request.
						$decision['actions'][ $index ] = array(
							'type'  => 'checkAnyway',
							'label' => __( 'Check with this PDF anyway', 'ecommerce-product-catalog' ),
							'cost'  => __( 'No AI Credit', 'ecommerce-product-catalog' ),
						);
					}
				}
				$panel['kind']     = 'F';
				$panel['message']  = $this->source_message( 'F', '', 'warning', __( 'Not checked: different product', 'ecommerce-product-catalog' ), array( $text ) );
				$panel['decision'] = $decision;
				return $panel;
			}
			if ( 'AMBIGUOUS' === $verdict ) {
				$letter                      = 0 === strpos( (string) $state, 'I' ) ? 'I' : 'H';
				$panel['kind']               = $letter;
				$panel['message']            = $this->source_result_message( $target, $post_id, $letter, $result, $entry, array() );
				$panel['decision']           = $this->source_decision( $target, $post_id, $letter, $result, $entry, $costs );
				$panel['decision']['action'] = 'checkPick';
				return $panel;
			}
			return null;
		}

		$labels     = $this->source_schema_labels( $target, $post_id );
		$units      = IC_AI_Source_Schema::store_units( $target, $post_id );
		$tag        = __( 'PDF', 'ecommerce-product-catalog' );
		$sections   = array(
			'replace' => array(),
			'fill'    => array(),
			'several' => array(),
			'manual'  => array(),
		);
		$configured = function ( $key ) use ( $target, $labels ) {
			return isset( $labels[ $key ] ) ? $this->source_field_config( $target, $key, $labels[ $key ] ) : null;
		};
		foreach ( isset( $display['conflicts'] ) && is_array( $display['conflicts'] ) ? $display['conflicts'] : array() as $conflict ) {
			$config = isset( $conflict['key'] ) ? $configured( (string) $conflict['key'] ) : null;
			if ( null === $config ) {
				continue;
			}
			$key                   = (string) $conflict['key'];
			$current               = '' !== (string) $conflict['current'] ? (string) $conflict['current'] : $panel['labels']['empty'];
			$pdf                   = $this->source_display_value( $conflict['value'], $conflict['unit'] );
			$sections['replace'][] = array(
				'type'     => 'replace',
				'key'      => $key,
				'label'    => $labels[ $key ],
				'config'   => $config,
				'tag'      => $tag,
				'current'  => $current,
				'pdf'      => $pdf,
				'value'    => (string) $conflict['value'],
				'evidence' => $this->source_evidence( $conflict['evidence'] ),
				'loc'      => $conflict['loc'],
				'bundleId' => (string) $conflict['bundle_id'],
				'control'  => array(
					'label'   => __( 'Replace with the PDF value', 'ecommerce-product-catalog' ),
					'checked' => false,
				),
				'will'     => sprintf(
					/* translators: 1: this product's value, 2: the PDF value. */
					__( 'Will replace %1$s with %2$s.', 'ecommerce-product-catalog' ),
					$current,
					$pdf
				),
			);
		}
		$bundle_id = isset( $entry['analysis']['bundle']['bundle_id'] ) && is_string( $entry['analysis']['bundle']['bundle_id'] ) ? $entry['analysis']['bundle']['bundle_id'] : '';
		foreach ( isset( $display['fills'] ) && is_array( $display['fills'] ) ? $display['fills'] : array() as $fill ) {
			$config = isset( $fill['key'] ) ? $configured( (string) $fill['key'] ) : null;
			if ( null === $config ) {
				continue;
			}
			$key                = (string) $fill['key'];
			$sections['fill'][] = array(
				'type'     => 'fill',
				'key'      => $key,
				'label'    => $labels[ $key ],
				'config'   => $config,
				'tag'      => $tag,
				'current'  => $panel['labels']['empty'],
				'pdf'      => $this->source_display_value( $fill['value'], isset( $fill['unit'] ) ? $fill['unit'] : '' ),
				'value'    => (string) $fill['value'],
				'evidence' => $this->source_evidence( isset( $fill['evidence'] ) ? $fill['evidence'] : null ),
				'loc'      => isset( $display['locs'][ $key ] ) ? $display['locs'][ $key ] : null,
				'bundleId' => $bundle_id,
				'control'  => array(
					'label'   => __( 'Fill with the PDF value', 'ecommerce-product-catalog' ),
					'checked' => true,
				),
			);
		}
		foreach ( isset( $display['several'] ) && is_array( $display['several'] ) ? $display['several'] : array() as $several ) {
			$config = isset( $several['key'] ) ? $configured( (string) $several['key'] ) : null;
			if ( null === $config || empty( $several['options'] ) || ! is_array( $several['options'] ) ) {
				continue;
			}
			$key     = (string) $several['key'];
			$unit    = isset( $several['unit'] ) ? $several['unit'] : '';
			$current = (string) $several['current'];
			$options = array();
			foreach ( $several['options'] as $option ) {
				$options[] = array(
					'value'    => (string) $option['value'],
					'display'  => $this->source_display_value( $option['value'], $unit ),
					'evidence' => $this->source_evidence( isset( $option['evidence'] ) ? $option['evidence'] : null ),
					'loc'      => isset( $option['loc'] ) ? $option['loc'] : null,
				);
			}
			if ( 1 === count( $options ) ) {
				// One distinct value once converted: it simply differs from this product's value.
				if ( $options[0]['display'] === $current ) {
					continue;
				}
				$sections['replace'][] = array(
					'type'     => 'replace',
					'key'      => $key,
					'label'    => $labels[ $key ],
					'config'   => $config,
					'tag'      => $tag,
					'current'  => $current,
					'pdf'      => $options[0]['display'],
					'value'    => $options[0]['value'],
					'evidence' => $options[0]['evidence'],
					'loc'      => $options[0]['loc'],
					'bundleId' => $bundle_id,
					'control'  => array(
						'label'   => __( 'Replace with the PDF value', 'ecommerce-product-catalog' ),
						'checked' => false,
					),
					'will'     => sprintf(
						/* translators: 1: this product's value, 2: the PDF value. */
						__( 'Will replace %1$s with %2$s.', 'ecommerce-product-catalog' ),
						$current,
						$options[0]['display']
					),
				);
				continue;
			}
			$count = count( $options );
			$same  = isset( $several['same'] ) && is_int( $several['same'] ) && isset( $options[ $several['same'] ] ) ? $several['same'] : null;
			$keep  = array(
				'text'  => sprintf(
					/* translators: %s: this product's value. */
					__( 'Keep %s (this product)', 'ecommerce-product-catalog' ),
					$current
				),
				'value' => $current,
			);
			if ( null !== $same ) {
				// This product's value is one of the PDF values: no separate Keep option; that value is marked and preselected.
				$keep                     = null;
				$options[ $same ]['same'] = true;
				$options[ $same ]['text'] = sprintf(
					/* translators: %s: a PDF value that is this product's value. */
					__( '%s (this product)', 'ecommerce-product-catalog' ),
					$options[ $same ]['display']
				);
			}
			$sections['several'][] = array(
				'type'     => 'several',
				'key'      => $key,
				'label'    => $labels[ $key ],
				'config'   => $config,
				'tag'      => $tag,
				'current'  => $current,
				'line'     => sprintf(
					/* translators: %d: number of different values the PDF lists for the field. */
					__( "The PDF lists %d values. Keep this product's value or choose one.", 'ecommerce-product-catalog' ),
					$count
				),
				'keep'     => $keep,
				'leave'    => null,
				'selected' => null !== $same ? (string) $same : 'keep',
				'bundleId' => $bundle_id,
				'options'  => $options,
			);
		}
		foreach ( $this->source_view_choices( $target, $post_id, $display ) as $choice ) {
			$key = $choice['key'];
			foreach ( $choice['options'] as $index => $option ) {
				$choice['options'][ $index ]['loc'] = isset( $display['option_locs'][ $key ][ $index ] ) ? $display['option_locs'][ $key ][ $index ] : null;
			}
			$sections['several'][] = array(
				'type'     => 'several',
				'key'      => $key,
				'label'    => $choice['label'],
				'config'   => $choice['config'],
				'tag'      => $tag,
				'current'  => $panel['labels']['empty'],
				'line'     => $choice['line'],
				'keep'     => null,
				'leave'    => $choice['leave'],
				'selected' => 'leave',
				'bundleId' => $bundle_id,
				'options'  => $choice['options'],
			);
		}
		foreach ( isset( $display['check_yourself'] ) && is_array( $display['check_yourself'] ) ? $display['check_yourself'] : array() as $manual ) {
			$config = isset( $manual['key'] ) ? $configured( (string) $manual['key'] ) : null;
			if ( null === $config ) {
				continue;
			}
			$key = (string) $manual['key'];
			$why = 'unit' === $manual['reason'] && isset( $units[ $key ] ) ? sprintf(
				/* translators: %s: the field's store unit, for example m/s. */
				__( "Can't be converted to this field's unit (%s).", 'ecommerce-product-catalog' ),
				$units[ $key ]
			) : __( "Can't be compared automatically.", 'ecommerce-product-catalog' );
			$sections['manual'][] = array(
				'type'     => 'manual',
				'key'      => $key,
				'label'    => $labels[ $key ],
				'config'   => $config,
				'tag'      => '',
				'current'  => '' !== (string) $manual['current'] ? (string) $manual['current'] : $panel['labels']['empty'],
				'pdf'      => $this->source_display_value( $manual['value'], $manual['unit'] ),
				'evidence' => $this->source_evidence( $manual['evidence'] ),
				'why'      => $why . ' ' . __( 'Check it yourself.', 'ecommerce-product-catalog' ),
				'reason'   => $why,
			);
		}
		$same    = array();
		$missing = array();
		foreach ( isset( $display['matches'] ) && is_array( $display['matches'] ) ? $display['matches'] : array() as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				$same[] = $labels[ $key ];
			}
		}
		foreach ( isset( $display['not_found'] ) && is_array( $display['not_found'] ) ? $display['not_found'] : array() as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				$missing[] = $labels[ $key ];
			}
		}

		$matched   = $this->source_check_identity_line( $target, $result, $entry, $display );
		$separator = $this->source_list_separator();
		$attention = count( $sections['replace'] ) + count( $sections['fill'] ) + count( $sections['several'] ) + count( $sections['manual'] );
		if ( 0 === $attention ) {
			$count = count( $same );
			$line  = sprintf(
				/* translators: %d: number of fields that are the same as in the PDF. */
				_n( '%d field is the same as in the PDF.', '%d fields are the same as in the PDF.', $count, 'ecommerce-product-catalog' ),
				$count
			);
			$lines   = array( '' !== $matched ? $matched . ' ' . $line : $line );
			$lines[] = empty( $missing ) ? '' : sprintf(
				/* translators: %s: field labels not found in the PDF. */
				__( 'Not in the PDF: %s.', 'ecommerce-product-catalog' ),
				implode( $separator, $missing )
			);
			$panel['kind']    = 'E';
			$panel['message'] = $this->source_message( 'E', '', 'ok', __( 'Nothing to change', 'ecommerce-product-catalog' ), $lines );
			return $panel;
		}

		$parts = array();
		$tally = array(
			/* translators: %d: number of values that differ from the PDF. */
			array( count( $sections['replace'] ), _n_noop( '%d different', '%d different', 'ecommerce-product-catalog' ) ),
			/* translators: %d: number of empty fields the PDF can fill. */
			array( count( $sections['fill'] ), _n_noop( '%d empty here', '%d empty here', 'ecommerce-product-catalog' ) ),
			/* translators: %d: number of fields where the PDF lists several values. */
			array( count( $sections['several'] ), _n_noop( '%d with several values', '%d with several values', 'ecommerce-product-catalog' ) ),
			/* translators: %d: number of fields to check by hand. */
			array( count( $sections['manual'] ), _n_noop( '%d to check yourself', '%d to check yourself', 'ecommerce-product-catalog' ) ),
			/* translators: %d: number of values that match the PDF. */
			array( count( $same ), _n_noop( '%d the same', '%d the same', 'ecommerce-product-catalog' ) ),
		);
		foreach ( $tally as $part ) {
			if ( $part[0] > 0 ) {
				$parts[] = sprintf( translate_nooped_plural( $part[1], $part[0], 'ecommerce-product-catalog' ), $part[0] );
			}
		}
		$panel['message'] = $this->source_message( 'C', '', 'info', __( 'Checked against the PDF', 'ecommerce-product-catalog' ), array( $matched, implode( ' · ', $parts ) . '.' ) );
		$titles           = array(
			'replace' => __( 'Different in the PDF', 'ecommerce-product-catalog' ),
			'fill'    => __( 'Empty here, found in the PDF', 'ecommerce-product-catalog' ),
			'several' => __( 'Several values in the PDF', 'ecommerce-product-catalog' ),
			'manual'  => __( 'Check yourself', 'ecommerce-product-catalog' ),
		);
		foreach ( $sections as $type => $items ) {
			if ( ! empty( $items ) ) {
				$panel['sections'][] = array(
					'type'  => $type,
					'title' => $titles[ $type ],
					'count' => count( $items ),
					'items' => $items,
				);
			}
		}
		if ( ! empty( $same ) ) {
			$panel['lists'][] = array(
				'title' => __( 'Same as in the PDF', 'ecommerce-product-catalog' ),
				'count' => count( $same ),
				'items' => implode( $separator, $same ),
			);
		}
		if ( ! empty( $missing ) ) {
			$panel['lists'][] = array(
				'title' => __( 'Not in the PDF', 'ecommerce-product-catalog' ),
				'count' => count( $missing ),
				'items' => implode( $separator, $missing ),
			);
		}
		if ( count( $sections['replace'] ) + count( $sections['fill'] ) + count( $sections['several'] ) > 0 ) {
			$panel['apply'] = array(
				'label' => __( 'Apply selected changes', 'ecommerce-product-catalog' ),
				'cost'  => __( 'No AI Credit', 'ecommerce-product-catalog' ),
			);
		}
		return $panel;
	}


	/**
	 * Returns the review-page identifier table and line of a matched PDF (R1).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $result  Stored analysis result.
	 * @param array        $display IC_AI_Source_Document::display() result.
	 * @return array {head, table: rows|null, line: string|null}.
	 */
	private function source_review_match( $target, $post_id, array $result, array $display ) {
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		$product  = isset( $result['product_identity'] ) && is_array( $result['product_identity'] ) ? $result['product_identity'] : array();
		$group    = isset( $display['selected']['group'] ) && is_array( $display['selected']['group'] ) ? $display['selected']['group'] : array();
		$rows     = array();
		foreach ( $this->source_strong_types( $target ) as $type ) {
			$mine   = $this->source_product_value( $product, $type );
			$theirs = $this->source_group_values( $group, $type );
			if ( '' === $mine && empty( $theirs ) ) {
				continue;
			}
			$mark   = '' !== $mine && ! empty( $theirs ) ? ( $this->source_value_in( $type, $mine, $theirs ) ? 'same' : 'different' ) : '';
			$rows[] = array(
				'label'    => $this->source_type_label( $target, $type ),
				'product'  => '' !== $mine ? $mine : '—',
				'pdf'      => $this->source_list( $theirs ),
				'mark'     => $mark,
				'markText' => $this->source_mark_text( $mark ),
			);
		}
		$basis = array();
		foreach ( isset( $identity['basis'] ) && is_array( $identity['basis'] ) ? $identity['basis'] : array() as $type ) {
			$value = $this->source_product_value( $product, $type );
			if ( '' !== $value ) {
				$basis[] = $this->source_type_label( $target, $type ) . ' ' . $value;
			}
		}
		$parts = array();
		if ( ! empty( $basis ) ) {
			$parts[] = sprintf(
				/* translators: %s: identifiers the PDF was matched by, for example "MPN XL13". */
				__( 'Matched by %s.', 'ecommerce-product-catalog' ),
				$this->source_list( $basis )
			);
		}
		$labels = $this->source_schema_labels( $target, $post_id );
		$shown  = array();
		foreach ( IC_AI_Source_Schema::identifier_fields( $target ) as $field ) {
			if ( isset( $field['strength'], $field['field'] ) && 'strong' === $field['strength'] ) {
				// Strong identifiers are in the table (and "Matched by"), not in this list.
				$shown[] = (string) $field['field'];
			}
		}
		$same = array();
		foreach ( isset( $display['matches'] ) && is_array( $display['matches'] ) ? $display['matches'] : array() as $key ) {
			if ( is_scalar( $key ) && isset( $labels[ (string) $key ] ) && ! in_array( (string) $key, $shown, true ) ) {
				$same[] = $labels[ (string) $key ];
			}
		}
		if ( ! empty( $same ) ) {
			$parts[] = sprintf(
				/* translators: %s: field labels whose values already equal the PDF, for example "Length, Power". */
				__( 'Already the same as in the PDF: %s.', 'ecommerce-product-catalog' ),
				implode( $this->source_list_separator(), $same )
			);
		}
		return array(
			'head'  => array( '', __( 'This product', 'ecommerce-product-catalog' ), __( 'In the PDF', 'ecommerce-product-catalog' ) ),
			'table' => ! empty( $rows ) ? $rows : null,
			'line'  => ! empty( $parts ) ? implode( ' ', $parts ) : null,
		);
	}

	/**
	 * Returns the identity line of a check result: how the PDF was matched, or the user's override.
	 *
	 * After "Check with this PDF anyway" / "Use this PDF anyway" (no group): "You chose to use this PDF
	 * although its MPN is XL20." After a picked product: "You picked XL15 in the PDF." Otherwise
	 * "Matched by MPN XL13." ('' without a basis).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param array        $result  Stored analysis result.
	 * @param array        $entry   Source entry.
	 * @param array        $display IC_AI_Source_Document::display() result.
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function source_check_identity_line( $target, array $result, array $entry, array $display ) {
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		if ( ! empty( $display['overridden'] ) ) {
			$groups   = $this->source_entry_groups( $entry );
			$override = isset( $display['override'] ) && is_array( $display['override'] ) ? $display['override'] : ( isset( $entry['identity_override'] ) && is_array( $entry['identity_override'] ) ? $entry['identity_override'] : array() );
			$picked   = isset( $override['group_id'] ) && is_string( $override['group_id'] ) ? $override['group_id'] : '';
			$name     = '';
			foreach ( '' !== $picked ? $groups : array() as $group ) {
				if ( isset( $group['group_id'] ) && $group['group_id'] === $picked ) {
					$name = $this->source_group_name( $group );
					break;
				}
			}
			if ( '' !== $name ) {
				return sprintf(
					/* translators: %s: product picked in the PDF, for example XL15. */
					__( 'You picked %s in the PDF.', 'ecommerce-product-catalog' ),
					$name
				);
			}
			$compared = isset( $identity['details']['comparable'] ) && is_array( $identity['details']['comparable'] ) ? array_values( $identity['details']['comparable'] ) : array();
			$type     = isset( $compared[0] ) ? (string) $compared[0] : 'mpn';
			return sprintf(
				/* translators: 1: identifier type, for example MPN, 2: identifiers in the PDF. */
				__( 'You chose to use this PDF although its %1$s is %2$s.', 'ecommerce-product-catalog' ),
				$this->source_type_label( $target, $type ),
				$this->source_list( $this->source_groups_values( $groups, $type ) )
			);
		}
		$product = isset( $result['product_identity'] ) && is_array( $result['product_identity'] ) ? $result['product_identity'] : array();
		$basis   = array();
		foreach ( isset( $identity['basis'] ) && is_array( $identity['basis'] ) ? $identity['basis'] : array() as $type ) {
			$value = $this->source_product_value( $product, $type );
			if ( '' !== $value ) {
				$basis[] = $this->source_type_label( $target, $type ) . ' ' . $value;
			}
		}
		return empty( $basis ) ? '' : sprintf(
			/* translators: %s: identifiers the PDF was matched by, for example "MPN XL13". */
			__( 'Matched by %s.', 'ecommerce-product-catalog' ),
			$this->source_list( $basis )
		);
	}

	/**
	 * Returns the review-page "Also in the PDF, not filled" entries of trusted facts.
	 *
	 * Unmapped facts first, then facts that couldn't be converted to a field's store unit
	 * (facts of a field without a store unit are left out).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $display IC_AI_Source_Document::display() result.
	 * @return array List of {label, text}.
	 */
	private function source_review_also( $target, $post_id, array $display ) {
		$also = array();
		foreach ( isset( $display['unmapped'] ) && is_array( $display['unmapped'] ) ? $display['unmapped'] : array() as $fact ) {
			if ( ! is_array( $fact ) || ! isset( $fact['label'], $fact['value'] ) || ! is_scalar( $fact['label'] ) || ! is_scalar( $fact['value'] ) || '' === trim( (string) $fact['label'] ) ) {
				continue;
			}
			$also[] = array(
				'label' => (string) $fact['label'],
				'text'  => $this->source_display_value( $fact['value'], isset( $fact['unit'] ) ? $fact['unit'] : '' ) . ' · ' . __( 'this product has no field for it.', 'ecommerce-product-catalog' ),
			);
		}
		$labels = $this->source_schema_labels( $target, $post_id );
		$units  = IC_AI_Source_Schema::store_units( $target, $post_id );
		foreach ( isset( $display['uncomparable'] ) && is_array( $display['uncomparable'] ) ? $display['uncomparable'] : array() as $fact ) {
			if ( ! is_array( $fact ) || ! isset( $fact['key'], $fact['value'] ) || ! is_scalar( $fact['value'] ) ) {
				continue;
			}
			$key = (string) $fact['key'];
			if ( ! isset( $labels[ $key ] ) || empty( $units[ $key ] ) || ! is_scalar( $units[ $key ] ) ) {
				continue;
			}
			$also[] = array(
				'label' => $labels[ $key ],
				'text'  => $this->source_display_value( $fact['value'], isset( $fact['unit'] ) ? $fact['unit'] : '' ) . ' · ' . sprintf(
					/* translators: %s: the field's store unit, for example m/s. */
					__( "couldn't be converted to this field's unit (%s).", 'ecommerce-product-catalog' ),
					(string) $units[ $key ]
				),
			);
		}
		return array_values( array_unique( $also, SORT_REGULAR ) );
	}

	/**
	 * Returns the cost line of a source run with its reason.
	 *
	 * @param int    $credits Predicted credits.
	 * @param string $reason  Reason text.
	 * @return string
	 */
	private function source_cost_with_reason( $credits, $reason ) {
		return sprintf(
			/* translators: 1: AI Credit usage text, for example "Uses 2 AI Credits", 2: reason, for example "1 to read the PDF". */
			__( '%1$s · %2$s', 'ecommerce-product-catalog' ),
			$this->credit_usage_text( $credits ),
			$reason
		);
	}

	/**
	 * Builds one sidebar message.
	 *
	 * @param string $state   Mockup state letter.
	 * @param string $code    Error code or ''.
	 * @param string $kind    ok, warning, info or error.
	 * @param string $head    Headline.
	 * @param array  $lines   Paragraphs.
	 * @param bool   $free    Whether "No AI Credit was used." follows.
	 * @param array  $actions Actions {type, label, selector?, url?}.
	 * @return array
	 */
	private function source_message( $state, $code, $kind, $head, array $lines, $free = false, array $actions = array() ) {
		$icons = array(
			'ok'      => '✓',
			'warning' => '!',
			'info'    => 'i',
			'error'   => '×',
		);
		return array(
			'state'   => $state,
			'code'    => $code,
			'kind'    => $kind,
			'icon'    => isset( $icons[ $kind ] ) ? $icons[ $kind ] : '!',
			'head'    => $head,
			'lines'   => array_values( array_filter( $lines, 'strlen' ) ),
			'free'    => (bool) $free,
			'actions' => $actions,
		);
	}

	/**
	 * Returns the message of a refusal or read failure (states L, M, N, O).
	 *
	 * P4 maps error codes to these calls; this method only builds the copy.
	 *
	 * @param string $code  Code: ic_ai_source_too_large, ic_ai_source_not_pdf, ic_ai_source_file_missing,
	 *                      a read error code, ic_ai_source_rate_limited, ic_ai_credit_cost_changed or ic_ai_quota_insufficient.
	 * @param array  $data  Values: filename, size, limit, server (bool), max_pages, required, clicked_reading (bool),
	 *                      available, buy_url, state (overrides the state letter).
	 * @param array  $costs Credit costs {enhance, source_analysis}.
	 * @return array|null Null for an unknown code.
	 */
	private function source_notice_message( $code, array $data = array(), array $costs = array() ) {
		$enhance = isset( $costs['enhance'] ) ? max( 1, (int) $costs['enhance'] ) : 1;
		$server  = ! empty( $data['server'] );
		$choose  = array(
			'type'  => 'choose',
			'label' => __( 'Choose another PDF', 'ecommerce-product-catalog' ),
		);
		$without = array(
			'type'  => 'without',
			'label' => sprintf(
				/* translators: %d: AI Credits used by an Enhance run without the PDF. */
				_n( 'Enhance without it (%d AI Credit)', 'Enhance without it (%d AI Credits)', $enhance, 'ecommerce-product-catalog' ),
				$enhance
			),
		);
		$read    = array(
			'ic_ai_source_image_only'        => array( __( "Can't read this PDF", 'ecommerce-product-catalog' ), __( 'It looks like a scan with no selectable text.', 'ecommerce-product-catalog' ) ),
			'ic_ai_source_encrypted'         => array( __( 'PDF is password-protected', 'ecommerce-product-catalog' ), __( 'Remove the password from the PDF and add it again.', 'ecommerce-product-catalog' ) ),
			'ic_ai_source_malformed'         => array( __( "Can't read this PDF", 'ecommerce-product-catalog' ), __( "The file is damaged or isn't a valid PDF.", 'ecommerce-product-catalog' ) ),
			'ic_ai_source_too_many_pages'    => array(
				__( 'PDF is too long', 'ecommerce-product-catalog' ),
				sprintf(
					/* translators: %d: page limit of the plan. */
					_n( 'Your plan accepts PDFs up to %d page.', 'Your plan accepts PDFs up to %d pages.', isset( $data['max_pages'] ) ? (int) $data['max_pages'] : 0, 'ecommerce-product-catalog' ),
					isset( $data['max_pages'] ) ? (int) $data['max_pages'] : 0
				),
			),
			'ic_ai_source_too_many_tokens'   => array( __( 'PDF is too long', 'ecommerce-product-catalog' ), __( 'It has more text than your plan can read.', 'ecommerce-product-catalog' ) ),
			'ic_ai_source_cost_limit'        => array( __( 'PDF is too long', 'ecommerce-product-catalog' ), __( 'It has more text than your plan can read.', 'ecommerce-product-catalog' ) ),
			'ic_ai_source_extraction_failed' => array( __( "Couldn't read this PDF", 'ecommerce-product-catalog' ), __( 'Reading it failed. Try again.', 'ecommerce-product-catalog' ) ),
		);
		$state   = isset( $data['state'] ) && is_string( $data['state'] ) ? $data['state'] : '';
		if ( isset( $read[ $code ] ) ) {
			return $this->source_message( $state ? $state : 'M', $code, 'error', $read[ $code ][0], array( $read[ $code ][1] ), true, array( $choose, $without ) );
		}
		switch ( $code ) {
			case 'ic_ai_source_too_large':
				$limit = isset( $data['limit'] ) ? absint( $data['limit'] ) : 0;
				$size  = isset( $data['size'] ) ? absint( $data['size'] ) : 0;
				$shown = size_format( $size, 0 );
				$max   = size_format( $limit, 0 );
				if ( $shown === $max ) {
					$shown = size_format( $size, 1 );
					$max   = size_format( $limit, 1 );
				}
				/* translators: 1: file name, 2: file size, 3: plan file size limit. */
				$text = sprintf( __( '%1$s is %2$s. Your plan accepts PDFs up to %3$s.', 'ecommerce-product-catalog' ), isset( $data['filename'] ) ? (string) $data['filename'] : '', (string) $shown, (string) $max );
				if ( $server && ( $size < 1 || $limit < 1 || $size <= $limit ) ) {
					// The web server refused a file the plan accepts: the plan limit sentence would contradict it.
					$text = __( "impleCode AI couldn't accept a file this large. Try a smaller PDF.", 'ecommerce-product-catalog' );
				}
				return $this->source_message( $state ? $state : 'L', $code, 'error', __( 'PDF too large', 'ecommerce-product-catalog' ), array( $text ), $server, array( $choose ) );
			case 'ic_ai_source_not_pdf':
			case 'ic_ai_source_type_mismatch':
				return $this->source_message( $state ? $state : 'L', $code, 'error', __( 'Not a PDF', 'ecommerce-product-catalog' ), array( __( 'Only PDF files can be used.', 'ecommerce-product-catalog' ) ), $server, array( $choose ) );
			case 'ic_ai_source_file_missing':
			case 'ic_ai_source_attachment_invalid':
				return $this->source_message( $state ? $state : 'M', $code, 'error', __( "Can't read this PDF", 'ecommerce-product-catalog' ), array( __( 'The file is no longer in the media library.', 'ecommerce-product-catalog' ) ), false, array( $choose ) );
			case 'ic_ai_source_attachment_forbidden':
				return $this->source_message( $state ? $state : 'M', $code, 'error', __( "Can't read this PDF", 'ecommerce-product-catalog' ), array( __( 'You cannot edit this PDF.', 'ecommerce-product-catalog' ) ), false, array( $choose ) );
			case 'ic_ai_source_rate_limited':
				return $this->source_message( $state ? $state : 'M', $code, 'error', __( 'Too many PDFs being read', 'ecommerce-product-catalog' ), array( __( 'Try again in a few minutes.', 'ecommerce-product-catalog' ) ), true, array( $without ) );
			case 'ic_ai_credit_cost_changed':
				$required = isset( $data['required'] ) ? (int) $data['required'] : 0;
				$head     = sprintf(
					/* translators: %d: AI Credits the run needs now. */
					_n( 'Now %d AI Credit', 'Now %d AI Credits', $required, 'ecommerce-product-catalog' ),
					$required
				);
				$text = ! empty( $data['clicked_reading'] ) ? __( 'Click the button to continue.', 'ecommerce-product-catalog' ) : __( "The saved facts can't be reused, so the PDF must be read again. Click the button to continue.", 'ecommerce-product-catalog' );
				return $this->source_message( $state ? $state : 'N', $code, 'warning', $head, array( $text ), true );
			case 'ic_ai_quota_insufficient':
				$required  = isset( $data['required'] ) ? (int) $data['required'] : 0;
				$available = isset( $data['available'] ) ? (int) $data['available'] : 0;
				$actions   = array();
				if ( $available >= $enhance ) {
					$actions[] = array(
						'type'  => 'withoutPdf',
						'label' => sprintf(
							/* translators: %d: AI Credits used by an Enhance run without the PDF. */
							_n( 'Enhance without the PDF (%d AI Credit)', 'Enhance without the PDF (%d AI Credits)', $enhance, 'ecommerce-product-catalog' ),
							$enhance
						),
					);
				}
				if ( ! empty( $data['buy_url'] ) && is_string( $data['buy_url'] ) ) {
					$actions[] = array(
						'type'  => 'buy',
						'label' => __( 'Buy AI Credits', 'ecommerce-product-catalog' ),
						'url'   => esc_url_raw( $data['buy_url'] ),
					);
				}
				/* translators: 1: AI Credits the run needs, 2: AI Credits left. */
				$text = sprintf( __( 'This needs %1$d; you have %2$d left.', 'ecommerce-product-catalog' ), $required, $available );
				return $this->source_message( $state ? $state : 'O', $code, 'error', __( 'Not enough AI Credits', 'ecommerce-product-catalog' ), array( $text ), true, $actions );
		}
		return null;
	}

	/**
	 * Returns the fill suggestions of the displayed PDF facts.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $display IC_AI_Source_Document::display() result (array() when none).
	 * @return array List of {key, label, value, display, config, tag, evidence: {label, quote}|null}.
	 */
	private function source_view_fills( $target, $post_id, array $display ) {
		$labels = $this->source_schema_labels( $target, $post_id );
		$fills  = array();
		foreach ( isset( $display['fills'] ) && is_array( $display['fills'] ) ? $display['fills'] : array() as $fill ) {
			if ( ! is_array( $fill ) || ! isset( $fill['key'], $fill['value'] ) || ! isset( $labels[ $fill['key'] ] ) ) {
				continue;
			}
			$key    = (string) $fill['key'];
			$config = $this->source_field_config( $target, $key, $labels[ $key ] );
			if ( null === $config ) {
				continue;
			}
			$fills[] = array(
				'key'      => $key,
				'label'    => $labels[ $key ],
				'value'    => (string) $fill['value'],
				'display'  => $this->source_display_value( $fill['value'], isset( $fill['unit'] ) ? $fill['unit'] : '' ),
				'config'   => $config,
				'tag'      => __( 'PDF', 'ecommerce-product-catalog' ),
				'evidence' => $this->source_evidence( isset( $fill['evidence'] ) ? $fill['evidence'] : null ),
			);
		}
		return $fills;
	}

	/**
	 * Returns the choose-one suggestions of the displayed PDF facts.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $display IC_AI_Source_Document::display() result (array() when none).
	 * @return array List of {key, label, config, tag, line, leave, options: [{value, display, evidence}]}.
	 */
	private function source_view_choices( $target, $post_id, array $display ) {
		$labels  = $this->source_schema_labels( $target, $post_id );
		$choices = array();
		foreach ( isset( $display['choices'] ) && is_array( $display['choices'] ) ? $display['choices'] : array() as $choice ) {
			if ( ! is_array( $choice ) || ! isset( $choice['key'] ) || ! isset( $labels[ $choice['key'] ] ) || empty( $choice['options'] ) || ! is_array( $choice['options'] ) ) {
				continue;
			}
			$key    = (string) $choice['key'];
			$config = $this->source_field_config( $target, $key, $labels[ $key ] );
			if ( null === $config ) {
				continue;
			}
			$unit    = isset( $choice['unit'] ) ? $choice['unit'] : '';
			$options = array();
			foreach ( $choice['options'] as $option ) {
				if ( ! is_array( $option ) || ! isset( $option['value'] ) ) {
					continue;
				}
				$options[] = array(
					'value'    => (string) $option['value'],
					'display'  => $this->source_display_value( $option['value'], $unit ),
					'evidence' => $this->source_evidence( isset( $option['evidence'] ) ? $option['evidence'] : null ),
				);
			}
			$count     = count( $options );
			$choices[] = array(
				'key'     => $key,
				'label'   => $labels[ $key ],
				'config'  => $config,
				'tag'     => __( 'PDF', 'ecommerce-product-catalog' ),
				'line'    => sprintf(
					/* translators: %d: number of different values the PDF lists for the field. */
					_n( 'The PDF lists %d value. Choose one or leave it empty.', 'The PDF lists %d values. Choose one or leave it empty.', $count, 'ecommerce-product-catalog' ),
					$count
				),
				'leave'   => __( 'Leave empty', 'ecommerce-product-catalog' ),
				'options' => $options,
			);
		}
		return $choices;
	}

	/**
	 * Returns the editor field config of a source schema key, or null when the field is unknown.
	 *
	 * @param IC_AI_Target $target Target.
	 * @param string       $key    Schema key (field or field.sub).
	 * @param string       $label  Schema label.
	 * @return array|null
	 */
	private function source_field_config( $target, $key, $label ) {
		$field = $this->source_field_definition( $target, $key );
		if ( null === $field ) {
			return null;
		}
		$parts           = explode( '.', $key, 2 );
		$config          = $this->js_field_config( $field, isset( $parts[1] ) ? $parts[1] : $parts[0] );
		$config['key']   = $key;
		$config['label'] = $label;
		return $config;
	}

	/**
	 * Returns the field definition of a source schema key (the group sub-field for field.sub), or null.
	 *
	 * @param IC_AI_Target $target Target.
	 * @param string       $key    Schema key.
	 * @return array|null
	 */
	private function source_field_definition( $target, $key ) {
		$map   = $target->field_map();
		$parts = explode( '.', (string) $key, 2 );
		$field = isset( $map[ $parts[0] ] ) && is_array( $map[ $parts[0] ] ) ? $map[ $parts[0] ] : null;
		if ( null !== $field && isset( $parts[1] ) ) {
			$field = isset( $field['group_fields'][ $parts[1] ] ) && is_array( $field['group_fields'][ $parts[1] ] ) ? $field['group_fields'][ $parts[1] ] : null;
		}
		return $field;
	}

	/**
	 * Returns a PDF value as shown: the store value with its store unit.
	 *
	 * @param mixed  $value Store value.
	 * @param string $unit  Store unit or ''.
	 * @return string
	 */
	private function source_display_value( $value, $unit ) {
		$value = (string) $value;
		$unit  = is_scalar( $unit ) ? (string) $unit : '';
		return '' !== $unit ? $value . ' ' . $unit : $value;
	}

	/**
	 * Returns the evidence line parts of a PDF value: "PDF page N:" and the quote.
	 *
	 * @param mixed $evidence Display evidence {page, snippet}.
	 * @return array|null {label, quote}, null without a page and a quote.
	 */
	private function source_evidence( $evidence ) {
		$page  = is_array( $evidence ) && isset( $evidence['page'] ) && is_int( $evidence['page'] ) ? $evidence['page'] : null;
		$quote = is_array( $evidence ) && isset( $evidence['snippet'] ) && is_scalar( $evidence['snippet'] ) ? (string) $evidence['snippet'] : '';
		// Shown without the spaces around it; the stored facts keep the snippet as read.
		$trimmed = preg_replace( '/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $quote );
		$quote   = null === $trimmed ? trim( $quote ) : $trimmed;
		if ( null === $page && '' === $quote ) {
			return null;
		}
		return array(
			'label' => null === $page ? '' : sprintf(
				/* translators: %d: page number in the PDF. */
				__( 'PDF page %d:', 'ecommerce-product-catalog' ),
				$page
			),
			'quote' => $quote,
		);
	}

	/**
	 * Returns the source schema labels of a post keyed by schema key.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @return array
	 */
	private function source_schema_labels( $target, $post_id ) {
		$labels = array();
		foreach ( IC_AI_Source_Schema::schema_for( $target, $post_id ) as $entry ) {
			$labels[ $entry['key'] ] = '' !== $entry['label'] ? $entry['label'] : $entry['key'];
		}
		return $labels;
	}

	/**
	 * Returns the result message of a read PDF (states E, G, H, I, J).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param string       $state   State letter.
	 * @param array        $result  Stored analysis result.
	 * @param array        $entry   Source entry.
	 * @param array        $fills   View fills.
	 * @param array        $choices View choices.
	 * @param bool         $review  Whether the message is for the review page.
	 * @return array|null
	 */
	private function source_result_message( $target, $post_id, $state, array $result, array $entry, array $fills, array $choices = array(), $review = false ) {
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		$product  = isset( $result['product_identity'] ) && is_array( $result['product_identity'] ) ? $result['product_identity'] : array();
		$groups   = isset( $entry['analysis']['bundle']['item']['identities'] ) && is_array( $entry['analysis']['bundle']['item']['identities'] ) ? array_values( array_filter( $entry['analysis']['bundle']['item']['identities'], 'is_array' ) ) : array();
		$details  = isset( $identity['details'] ) && is_array( $identity['details'] ) ? $identity['details'] : array();
		$compared = isset( $details['comparable'] ) && is_array( $details['comparable'] ) ? array_values( $details['comparable'] ) : array();
		switch ( $state ) {
			case 'E':
				$lines = array();
				if ( ! empty( $fills ) ) {
					$basis = array();
					foreach ( isset( $identity['basis'] ) && is_array( $identity['basis'] ) ? $identity['basis'] : array() as $type ) {
						$value = $this->source_product_value( $product, $type );
						if ( '' !== $value ) {
							$basis[] = $this->source_type_label( $target, $type ) . ' ' . $value;
						}
					}
					$labels  = wp_list_pluck( $fills, 'label' );
					$lines[] = sprintf(
						/* translators: 1: filled field labels, 2: identifiers the PDF was matched by, for example "MPN XL13". */
						__( '%1$s. Matched by %2$s.', 'ecommerce-product-catalog' ),
						implode( $this->source_list_separator(), $labels ),
						$this->source_list( $basis )
					);
				}
				foreach ( $choices as $choice ) {
					$count   = count( $choice['options'] );
					$lines[] = sprintf(
						/* translators: 1: field label, 2: number of different values in the PDF. */
						_n( '%1$s: the PDF lists %2$d value.', '%1$s: the PDF lists %2$d values.', $count, 'ecommerce-product-catalog' ),
						$choice['label'],
						$count
					);
				}
				$actions = array();
				if ( ! empty( $choices ) && ! $review ) {
					$actions[] = array(
						'type'     => 'chooseValue',
						'label'    => __( 'Choose a value', 'ecommerce-product-catalog' ),
						'selector' => '[data-ic-ai-choice="' . $choices[0]['key'] . '"]',
					);
				}
				$count = count( $fills );
				$head  = sprintf(
					/* translators: %d: number of fields filled from the PDF. */
					_n( '%d field filled from the PDF', '%d fields filled from the PDF', $count, 'ecommerce-product-catalog' ),
					$count
				);
				return $this->source_message( 'E', '', 'ok', $head, $lines, false, $actions );
			case 'G':
				$type = isset( $compared[0] ) ? (string) $compared[0] : 'mpn';
				$text = sprintf(
					/* translators: 1: identifier type, for example MPN, 2: identifiers in the PDF, 3: this product's identifier. */
					__( "It's for %1\$s %2\$s; this product is %3\$s.", 'ecommerce-product-catalog' ),
					$this->source_type_label( $target, $type ),
					$this->source_list( $this->source_groups_values( $groups, $type ) ),
					$this->source_product_value( $product, $type )
				);
				$text .= ' ' . __( 'Suggestions were made without it.', 'ecommerce-product-catalog' );
				// Choose another PDF is a decision button (source_decision()), not a message link.
				return $this->source_message( 'G', '', 'warning', __( 'PDF not used: different product', 'ecommerce-product-catalog' ), array( $text ) );
			case 'H':
				$names = array();
				foreach ( $groups as $group ) {
					$name = $this->source_group_name( $group );
					if ( '' !== $name && ! in_array( $name, $names, true ) ) {
						$names[] = $name;
					}
				}
				if ( isset( $identity['reason'] ) && 'identity_truncated' === $identity['reason'] ) {
					$type = isset( $compared[0] ) ? (string) $compared[0] : 'mpn';
					$text = sprintf(
						/* translators: 1: products listed in the PDF, 2: identifier type, for example MPN, 3: this product's identifier. */
						__( "It lists %1\$s; this product's %2\$s %3\$s wasn't found.", 'ecommerce-product-catalog' ),
						$this->source_list( $names ),
						$this->source_type_label( $target, $type ),
						$this->source_product_value( $product, $type )
					);
				} else {
					$type = $this->source_missing_type( $target, $product, $groups );
					$text = sprintf(
						/* translators: %s: products listed in the PDF. */
						__( 'It lists %s.', 'ecommerce-product-catalog' ),
						$this->source_list( $names )
					) . ' ' . sprintf(
						/* translators: %s: identifier type, for example MPN. */
						__( "Add this product's %s so the right one can be picked, or pick it below.", 'ecommerce-product-catalog' ),
						$this->source_type_label( $target, $type )
					);
				}
				return $this->source_message( 'H', '', 'warning', __( 'PDF not used: covers several products', 'ecommerce-product-catalog' ), array( $text ), false, $this->source_go_field( $target, $type ) );
			case 'I':
				return $this->source_contradiction_message( $target, $product, $groups, $compared );
			case 'J':
				$j = $this->source_unverified_message( $target, $product, $groups );
				return $this->source_message( 'J', '', 'info', __( 'PDF used, not verified', 'ecommerce-product-catalog' ), array( $j['text'] ), false, $j['actions'] );
		}
		return null;
	}

	/**
	 * Returns the state J line: what the PDF and the product have, so the user sees what is missing.
	 *
	 * A labelled product/article/order code counts as the PDF's MPN (source_group_values()).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param array        $product Product identity.
	 * @param array        $groups  Identity groups.
	 * @return array {text: string, actions: array}
	 */
	private function source_unverified_message( $target, array $product, array $groups ) {
		$strong = $this->source_strong_types( $target );
		if ( empty( $strong ) ) {
			$strong = array( 'mpn' );
		}
		$pdf_types = array( 'mpn', 'gtin' );
		if ( in_array( 'sku', $strong, true ) ) {
			$pdf_types[] = 'sku';
		}
		$pdf_parts = array();
		$pdf_named = array();
		$taken     = array();
		foreach ( $pdf_types as $type ) {
			$values = array();
			foreach ( $this->source_groups_values( $groups, $type ) as $value ) {
				$key = strtoupper( trim( $value ) );
				if ( isset( $taken[ $key ] ) ) {
					continue;
				}
				$taken[ $key ] = true;
				$values[]      = $value;
			}
			if ( ! empty( $values ) ) {
				$pdf_parts[] = $this->source_type_label( $target, $type ) . ' ' . $this->source_list( $values );
				$pdf_named[] = $type;
			}
		}
		$mine_parts = array();
		foreach ( $strong as $type ) {
			$value = $this->source_product_value( $product, $type );
			if ( '' !== $value ) {
				$mine_parts[] = $this->source_type_label( $target, $type ) . ' ' . $value;
			}
		}
		$types   = $this->source_strong_types_join( $target );
		$actions = array();
		if ( empty( $pdf_parts ) && empty( $mine_parts ) ) {
			$text = sprintf(
				/* translators: %s: identifier types with an article, for example "an MPN or GTIN". */
				__( 'Neither the PDF nor this product has %s to compare.', 'ecommerce-product-catalog' ),
				$this->source_strong_types_text( $target )
			);
		} elseif ( empty( $mine_parts ) ) {
			$text = sprintf(
				/* translators: 1: identifiers in the PDF, for example "MPN 60033512", 2: identifier types, for example "MPN or GTIN". */
				__( 'The PDF is for %1$s, but this product has no %2$s to compare.', 'ecommerce-product-catalog' ),
				$this->source_list( $pdf_parts ),
				$types
			);
			foreach ( $pdf_named as $type ) {
				$actions = $this->source_go_field( $target, $type );
				if ( ! empty( $actions ) ) {
					break;
				}
			}
		} elseif ( empty( $pdf_parts ) ) {
			$text = sprintf(
				/* translators: 1: identifier types, for example "MPN or GTIN", 2: this product's identifiers, for example "MPN XL13". */
				__( "The PDF has no %1\$s to compare with this product's %2\$s.", 'ecommerce-product-catalog' ),
				$types,
				$this->source_list( $mine_parts )
			);
		} else {
			$text = sprintf(
				/* translators: 1: identifiers in the PDF, for example "GTIN 4006381333931", 2: this product's identifiers, for example "MPN XL13". */
				__( "The PDF has %1\$s and this product has %2\$s, so they can't be compared.", 'ecommerce-product-catalog' ),
				$this->source_list( $pdf_parts ),
				$this->source_list( $mine_parts )
			);
		}
		return array(
			'text'    => $text . ' ' . __( 'Check the filled values.', 'ecommerce-product-catalog' ),
			'actions' => $actions,
		);
	}

	/**
	 * Returns the message of a PDF used through an override (states G2, H2, I2).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param string       $state   State letter.
	 * @param array        $result  Stored analysis result.
	 * @param array        $entry   Source entry.
	 * @param array        $fills   View fills.
	 * @param array        $display Display classification under the override.
	 * @return array
	 */
	private function source_override_message( $target, $state, array $result, array $entry, array $fills, array $display ) {
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		$groups   = $this->source_entry_groups( $entry );
		$labels   = implode( $this->source_list_separator(), wp_list_pluck( $fills, 'label' ) );
		$count    = count( $fills );
		if ( 'G2' === $state ) {
			$compared = isset( $identity['details']['comparable'] ) && is_array( $identity['details']['comparable'] ) ? array_values( $identity['details']['comparable'] ) : array();
			$type     = isset( $compared[0] ) ? (string) $compared[0] : 'mpn';
			$line     = sprintf(
				/* translators: 1: filled field labels, 2: identifier type, for example MPN, 3: identifiers in the PDF. */
				__( '%1$s. You chose to use it although its %2$s is %3$s.', 'ecommerce-product-catalog' ),
				$labels,
				$this->source_type_label( $target, $type ),
				$this->source_list( $this->source_groups_values( $groups, $type ) )
			);
		} else {
			$picked = isset( $display['override']['group_id'] ) && is_string( $display['override']['group_id'] ) ? $display['override']['group_id'] : '';
			$name   = '';
			foreach ( $groups as $group ) {
				if ( isset( $group['group_id'] ) && $group['group_id'] === $picked ) {
					$name = $this->source_group_name( $group );
					break;
				}
			}
			$line = sprintf(
				/* translators: 1: filled field labels, 2: product picked in the PDF, for example XL15. */
				__( '%1$s. You picked %2$s in the PDF.', 'ecommerce-product-catalog' ),
				$labels,
				$name
			);
		}
		if ( '' === $labels && 0 === strpos( $line, '. ' ) ) {
			// No field filled: the sentence starts after the empty field list.
			$line = substr( $line, 2 );
		}
		$lines = array( $line );
		if ( empty( $identity['overridden'] ) ) {
			$lines[] = __( 'The descriptions were written without it. Enhance Again to include it.', 'ecommerce-product-catalog' );
		}
		$head = sprintf(
			/* translators: %d: number of fields filled from the PDF. */
			_n( '%d field filled from the PDF', '%d fields filled from the PDF', $count, 'ecommerce-product-catalog' ),
			$count
		);
		return $this->source_message(
			$state,
			'',
			'ok',
			$head,
			$lines,
			false,
			array(
				array(
					'type'  => 'undo',
					'label' => __( 'Undo', 'ecommerce-product-catalog' ),
				),
			)
		);
	}

	/**
	 * Returns the decision of a PDF that wasn't used: compare (G) or pick a product (H, I).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param string       $state   State letter G, H or I.
	 * @param array        $result  Stored analysis result.
	 * @param array        $entry   Source entry.
	 * @param array        $costs   Credit costs {enhance, source_analysis}.
	 * @return array
	 */
	private function source_decision( $target, $post_id, $state, array $result, array $entry, array $costs ) {
		$identity = isset( $result['identity'] ) && is_array( $result['identity'] ) ? $result['identity'] : array();
		$product  = isset( $result['product_identity'] ) && is_array( $result['product_identity'] ) ? $result['product_identity'] : array();
		$details  = isset( $identity['details'] ) && is_array( $identity['details'] ) ? $identity['details'] : array();
		$groups   = $this->source_entry_groups( $entry );
		$types    = $this->source_strong_types( $target );
		if ( 'G' === $state ) {
			$rows  = array();
			$shown = array();
			foreach ( $types as $type ) {
				$mine   = $this->source_product_value( $product, $type );
				$theirs = $this->source_groups_values( $groups, $type );
				if ( '' === $mine && empty( $theirs ) ) {
					continue;
				}
				$shown[] = $type;
				$mark    = '' !== $mine && ! empty( $theirs ) ? ( $this->source_value_in( $type, $mine, $theirs ) ? 'same' : 'different' ) : '';
				$rows[]  = array(
					'label'    => $this->source_type_label( $target, $type ),
					'product'  => '' !== $mine ? $mine : '—',
					'pdf'      => $this->source_list( $theirs ),
					'mark'     => $mark,
					'markText' => $this->source_mark_text( $mark ),
				);
			}
			$compared = isset( $details['comparable'] ) && is_array( $details['comparable'] ) ? array_values( $details['comparable'] ) : array();
			$page     = $this->source_groups_page( $groups, $shown );
			$reading  = (int) $costs['enhance'] + (int) $costs['source_analysis'];
			$fills    = IC_AI_Source_Document::fill_count( $target, $post_id, '' );
			return array(
				'kind'    => 'compare',
				'title'   => __( 'Compare identifiers', 'ecommerce-product-catalog' ),
				'head'    => array( '', __( 'This product', 'ecommerce-product-catalog' ), __( 'In the PDF', 'ecommerce-product-catalog' ) ),
				'rows'    => $rows,
				'foot'    => null === $page ? '' : sprintf(
					/* translators: 1: PDF page number, 2: identifier type, for example MPN. */
					__( 'From page %1$d of the PDF. A different %2$s usually means a different product.', 'ecommerce-product-catalog' ),
					$page,
					$this->source_type_label( $target, isset( $compared[0] ) ? (string) $compared[0] : 'mpn' )
				),
				'actions' => array(
					array(
						'type'  => 'choose',
						'label' => __( 'Choose another PDF', 'ecommerce-product-catalog' ),
						'cost'  => sprintf(
							/* translators: %d: AI Credits an Enhance run with a new PDF uses. */
							_n( 'Reading the new PDF uses %d AI Credit when you click Enhance with PDF.', 'Reading the new PDF uses %d AI Credits when you click Enhance with PDF.', $reading, 'ecommerce-product-catalog' ),
							$reading
						),
					),
					array(
						'type'  => 'useAnyway',
						'label' => __( 'Use this PDF anyway', 'ecommerce-product-catalog' ),
						'cost'  => $fills > 0 ? sprintf(
							/* translators: %d: number of fields filled from the PDF. */
							_n( 'No AI Credit · fills %d field from it', 'No AI Credit · fills %d fields from it', $fills, 'ecommerce-product-catalog' ),
							$fills
						) : __( 'No AI Credit', 'ecommerce-product-catalog' ),
					),
				),
			);
		}
		$agreed = isset( $details['agreed'] ) && is_array( $details['agreed'] ) ? $details['agreed'] : array();
		$picks  = $groups;
		if ( 'I' === $state && ! empty( $agreed ) ) {
			$picks = array_values(
				array_filter(
					$groups,
					static function ( $group ) use ( $agreed ) {
						return isset( $group['group_id'] ) && in_array( (string) $group['group_id'], array_map( 'strval', $agreed ), true );
					}
				)
			);
		}
		$parts = array();
		foreach ( $types as $type ) {
			$mine = $this->source_product_value( $product, $type );
			if ( '' !== $mine ) {
				$parts[] = $this->source_type_label( $target, $type ) . ' ' . $mine;
			}
		}
		$cards = array();
		foreach ( $picks as $group ) {
			if ( ! isset( $group['group_id'] ) || ! is_string( $group['group_id'] ) || '' === $group['group_id'] ) {
				continue;
			}
			$ids = array();
			foreach ( $types as $type ) {
				$values = $this->source_group_values( $group, $type );
				if ( empty( $values ) ) {
					continue;
				}
				$label = $this->source_type_label( $target, $type );
				if ( 'I' !== $state ) {
					foreach ( $values as $value ) {
						$ids[] = array(
							'text'     => $label . ' ' . $value,
							'mark'     => '',
							'markText' => '',
						);
					}
					continue;
				}
				$mine  = $this->source_product_value( $product, $type );
				$mark  = '' !== $mine ? ( $this->source_value_in( $type, $mine, $values ) ? 'same' : 'different' ) : '';
				$ids[] = array(
					'text'     => $label . ' ' . implode( ' · ', $values ),
					'mark'     => $mark,
					'markText' => $this->source_mark_text( $mark ),
				);
			}
			$name    = $this->source_group_name( $group );
			$fills   = IC_AI_Source_Document::fill_count( $target, $post_id, $group['group_id'] );
			$cards[] = array(
				'groupId'  => $group['group_id'],
				'name'     => $name,
				'ids'      => $ids,
				'useLabel' => sprintf(
					/* translators: %s: product picked in the PDF, for example XL15. */
					__( 'Use %s', 'ecommerce-product-catalog' ),
					$name
				),
				'foot'     => ( $fills > 0 ? sprintf(
					/* translators: %d: number of fields filled from the picked product. */
					_n( 'Fills %d field from it.', 'Fills %d fields from it.', $fills, 'ecommerce-product-catalog' ),
					$fills
				) . ' ' : '' ) . __( 'No AI Credit is used.', 'ecommerce-product-catalog' ),
			);
		}
		return array(
			'kind'    => 'pick',
			'title'   => __( 'Which product in the PDF is this?', 'ecommerce-product-catalog' ),
			'product' => sprintf(
				/* translators: %s: this product's identifiers, for example "MPN XL13 · GTIN 4006381333915", or "no MPN or GTIN". */
				__( 'This product: %s', 'ecommerce-product-catalog' ),
				! empty( $parts ) ? implode( ' · ', $parts ) : sprintf(
					/* translators: %s: identifier types, for example "MPN or GTIN". */
					__( 'no %s', 'ecommerce-product-catalog' ),
					$this->source_strong_types_join( $target )
				)
			),
			'lines'   => 'I' === $state,
			'cards'   => $cards,
			'button'  => __( 'Use selected', 'ecommerce-product-catalog' ),
			'foot'    => __( 'No AI Credit is used.', 'ecommerce-product-catalog' ),
		);
	}

	/**
	 * Returns the identity groups of a source entry's stored bundle.
	 *
	 * @param array $entry Source entry.
	 * @return array
	 */
	private function source_entry_groups( array $entry ) {
		return isset( $entry['analysis']['bundle']['item']['identities'] ) && is_array( $entry['analysis']['bundle']['item']['identities'] ) ? array_values( array_filter( $entry['analysis']['bundle']['item']['identities'], 'is_array' ) ) : array();
	}

	/**
	 * Whether a product identifier equals one of the given document values (normalized).
	 *
	 * @param string   $type   Identifier type.
	 * @param string   $value  Product value.
	 * @param string[] $values Document values.
	 * @return bool
	 */
	private function source_value_in( $type, $value, array $values ) {
		$mine = $this->source_normalize( $type, $value );
		foreach ( $values as $candidate ) {
			if ( '' !== $mine && $this->source_normalize( $type, $candidate ) === $mine ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns the words of an identifier comparison mark.
	 *
	 * @param string $mark same, different or ''.
	 * @return string
	 */
	private function source_mark_text( $mark ) {
		if ( 'same' === $mark ) {
			return __( 'same', 'ecommerce-product-catalog' );
		}
		return 'different' === $mark ? __( 'different', 'ecommerce-product-catalog' ) : '';
	}

	/**
	 * Returns the PDF page of the first group that has a value of the shown types, or null.
	 *
	 * @param array    $groups Identity groups.
	 * @param string[] $types  Shown identifier types.
	 * @return int|null
	 */
	private function source_groups_page( array $groups, array $types ) {
		foreach ( $groups as $group ) {
			$has = false;
			foreach ( $types as $type ) {
				if ( array() !== $this->source_group_values( $group, $type ) ) {
					$has = true;
					break;
				}
			}
			if ( ! $has ) {
				continue;
			}
			if ( isset( $group['loc']['kind'], $group['loc']['page'] ) && 'page' === $group['loc']['kind'] && is_numeric( $group['loc']['page'] ) ) {
				return (int) $group['loc']['page'];
			}
			if ( isset( $group['page'] ) && is_numeric( $group['page'] ) ) {
				return (int) $group['page'];
			}
		}
		return null;
	}

	/**
	 * Returns the message of identifiers that disagree (state I).
	 *
	 * @param IC_AI_Target $target   Target.
	 * @param array        $product  Product identity.
	 * @param array        $groups   Bundle identity groups.
	 * @param array        $compared Comparable types.
	 * @return array
	 */
	private function source_contradiction_message( $target, array $product, array $groups, array $compared ) {
		$matches = array();
		foreach ( $compared as $type ) {
			$value = $this->source_product_value( $product, $type );
			if ( '' === $value ) {
				continue;
			}
			foreach ( $groups as $index => $group ) {
				$found = false;
				foreach ( $this->source_group_values( $group, $type ) as $candidate ) {
					if ( $this->source_normalize( $type, $candidate ) === $this->source_normalize( $type, $value ) ) {
						$found = true;
						break;
					}
				}
				if ( $found ) {
					$matches[ $type ] = $index;
					break;
				}
			}
		}
		$types = array_keys( $matches );
		$first = isset( $types[0] ) ? $types[0] : ( isset( $compared[0] ) ? (string) $compared[0] : 'mpn' );
		$label = $this->source_type_label( $target, $first );
		$name  = isset( $matches[ $first ] ) ? $this->source_group_name( $groups[ $matches[ $first ] ] ) : '';
		$other = '';
		foreach ( $types as $type ) {
			if ( $type !== $first && $matches[ $type ] !== $matches[ $first ] ) {
				$other = $type;
				break;
			}
		}
		if ( '' !== $other ) {
			$text = sprintf(
				/* translators: 1: identifier type, 2: product in the PDF, 3: other identifier type, 4: other product in the PDF. */
				__( "This product's %1\$s matches %2\$s in the PDF, but its %3\$s matches %4\$s.", 'ecommerce-product-catalog' ),
				$label,
				$name,
				$this->source_type_label( $target, $other ),
				$this->source_group_name( $groups[ $matches[ $other ] ] )
			);
		} else {
			foreach ( $compared as $type ) {
				if ( $type !== $first && isset( $matches[ $first ] ) && array() !== $this->source_group_values( $groups[ $matches[ $first ] ], $type ) ) {
					$other = (string) $type;
					break;
				}
			}
			if ( '' !== $other ) {
				$text = sprintf(
					/* translators: 1: identifier type, 2: product in the PDF, 3: other identifier type. */
					__( "This product's %1\$s matches %2\$s in the PDF, but its %3\$s doesn't.", 'ecommerce-product-catalog' ),
					$label,
					$name,
					$this->source_type_label( $target, $other )
				);
			}
		}
		if ( '' !== $other ) {
			$text .= ' ' . sprintf(
				/* translators: 1: identifier type, 2: other identifier type. */
				__( 'Check the %1$s and %2$s fields, or pick the right product below.', 'ecommerce-product-catalog' ),
				$label,
				$this->source_type_label( $target, $other )
			);
		} else {
			$text = '' !== $name ? sprintf(
				/* translators: 1: identifier type, 2: product in the PDF. */
				__( "This product's %1\$s matches %2\$s in the PDF.", 'ecommerce-product-catalog' ),
				$label,
				$name
			) . ' ' : '';
			$text .= sprintf(
				/* translators: %s: identifier type. */
				__( 'Check the %s field, or pick the right product below.', 'ecommerce-product-catalog' ),
				$label
			);
		}
		return $this->source_message( 'I', '', 'warning', __( 'PDF not used: identifiers disagree', 'ecommerce-product-catalog' ), array( $text ), false, $this->source_go_field( $target, $first ) );
	}

	/**
	 * Returns the product value of an identifier type.
	 *
	 * @param array  $product Product identity.
	 * @param string $type    Identifier type.
	 * @return string
	 */
	private function source_product_value( array $product, $type ) {
		$value = isset( $product[ $type ] ) ? $product[ $type ] : '';
		if ( is_array( $value ) ) {
			$value = isset( $value['value'] ) ? $value['value'] : '';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Returns the values of one identifier type in an identity group.
	 *
	 * @param array  $group Identity group.
	 * @param string $type  mpn, gtin or sku (codes).
	 * @return string[]
	 */
	private function source_group_values( array $group, $type ) {
		$key    = 'sku' === $type ? 'codes' : $type;
		$values = array();
		foreach ( isset( $group[ $key ] ) && is_array( $group[ $key ] ) ? $group[ $key ] : array() as $item ) {
			$value = is_array( $item ) ? ( isset( $item['value'] ) ? $item['value'] : '' ) : $item;
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$values[] = trim( (string) $value );
			}
		}
		if ( 'mpn' === $type && empty( $values ) ) {
			// D1: a group without an MPN value shows its product/article/order code where the MPN is compared.
			$kinds = class_exists( 'IC_Source_Identity', false ) ? IC_Source_Identity::MPN_CODE_KINDS : array( 'product_code', 'article_number', 'order_code' );
			foreach ( isset( $group['codes'] ) && is_array( $group['codes'] ) ? $group['codes'] : array() as $item ) {
				$value = is_array( $item ) && isset( $item['value'], $item['label_kind'] ) && in_array( $item['label_kind'], $kinds, true ) ? $item['value'] : '';
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$values[] = trim( (string) $value );
				}
			}
		}
		return $values;
	}

	/**
	 * Returns the distinct values of one identifier type over all groups.
	 *
	 * @param array  $groups Identity groups.
	 * @param string $type   Identifier type.
	 * @return string[]
	 */
	private function source_groups_values( array $groups, $type ) {
		$values = array();
		foreach ( $groups as $group ) {
			foreach ( $this->source_group_values( $group, $type ) as $value ) {
				if ( ! in_array( $value, $values, true ) ) {
					$values[] = $value;
				}
			}
		}
		return $values;
	}

	/**
	 * Returns the display name of an identity group (first MPN, else GTIN, else code).
	 *
	 * @param array $group Identity group.
	 * @return string
	 */
	private function source_group_name( array $group ) {
		foreach ( array( 'mpn', 'gtin', 'sku' ) as $type ) {
			$values = $this->source_group_values( $group, $type );
			if ( ! empty( $values ) ) {
				return $values[0];
			}
		}
		return '';
	}

	/**
	 * Normalizes an identifier value for comparison.
	 *
	 * @param string $type  Identifier type.
	 * @param string $value Value.
	 * @return string
	 */
	private function source_normalize( $type, $value ) {
		if ( class_exists( 'IC_Source_Identity', false ) ) {
			return IC_Source_Identity::by_type( 'gtin' === $type ? 'gtin' : 'mpn', (string) $value );
		}
		return strtoupper( (string) $value );
	}

	/**
	 * Returns the label of an identifier type from its registered field.
	 *
	 * @param IC_AI_Target $target Target.
	 * @param string       $type   Identifier type.
	 * @return string
	 */
	private function source_type_label( $target, $type ) {
		$fields = IC_AI_Source_Schema::identifier_fields( $target );
		$map    = $target->field_map();
		$field  = isset( $fields[ $type ]['field'] ) ? $fields[ $type ]['field'] : '';
		$label  = '' !== $field && isset( $map[ $field ]['label'] ) && is_scalar( $map[ $field ]['label'] ) ? trim( wp_strip_all_tags( (string) $map[ $field ]['label'] ) ) : '';
		$label  = trim( rtrim( $label, ':' ) );
		return '' !== $label ? $label : strtoupper( (string) $type );
	}

	/**
	 * Returns the "Go to the field" action of an identifier type.
	 *
	 * @param IC_AI_Target $target Target.
	 * @param string       $type   Identifier type.
	 * @return array List with zero or one action.
	 */
	private function source_go_field( $target, $type ) {
		$fields   = IC_AI_Source_Schema::identifier_fields( $target );
		$map      = $target->field_map();
		$field    = isset( $fields[ $type ]['field'] ) ? $fields[ $type ]['field'] : '';
		$selector = '' !== $field && ! empty( $map[ $field ]['input_selector'] ) && is_string( $map[ $field ]['input_selector'] ) ? $map[ $field ]['input_selector'] : '';
		if ( '' === $selector ) {
			return array();
		}
		return array(
			array(
				'type'     => 'goField',
				'label'    => sprintf(
					/* translators: %s: identifier type, for example MPN. */
					__( 'Go to the %s field', 'ecommerce-product-catalog' ),
					$this->source_type_label( $target, $type )
				),
				'selector' => $selector,
			),
		);
	}

	/**
	 * Returns the strong identifier types of a target in registration order.
	 *
	 * @param IC_AI_Target $target Target.
	 * @return string[]
	 */
	private function source_strong_types( $target ) {
		$types = array();
		foreach ( IC_AI_Source_Schema::identifier_fields( $target ) as $type => $field ) {
			if ( isset( $field['strength'] ) && 'strong' === $field['strength'] ) {
				$types[] = (string) $type;
			}
		}
		return $types;
	}

	/**
	 * Returns the first strong identifier type the product lacks that some group has.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param array        $product Product identity.
	 * @param array        $groups  Identity groups.
	 * @return string
	 */
	private function source_missing_type( $target, array $product, array $groups ) {
		$strong = $this->source_strong_types( $target );
		foreach ( $strong as $type ) {
			if ( '' === $this->source_product_value( $product, $type ) && array() !== $this->source_groups_values( $groups, $type ) ) {
				return $type;
			}
		}
		return isset( $strong[0] ) ? $strong[0] : 'mpn';
	}

	/**
	 * Returns the strong identifier types as "an MPN or GTIN".
	 *
	 * @param IC_AI_Target $target Target.
	 * @return string
	 */
	private function source_strong_types_text( $target ) {
		return sprintf(
			/* translators: %s: identifier types, for example "MPN or GTIN". */
			_x( 'an %s', 'article before identifier types', 'ecommerce-product-catalog' ),
			$this->source_strong_types_join( $target )
		);
	}

	/**
	 * Returns the strong identifier types as "MPN or GTIN".
	 *
	 * @param IC_AI_Target $target Target.
	 * @return string
	 */
	private function source_strong_types_join( $target ) {
		$labels = array();
		foreach ( $this->source_strong_types( $target ) as $type ) {
			$labels[] = $this->source_type_label( $target, $type );
		}
		if ( empty( $labels ) ) {
			$labels[] = $this->source_type_label( $target, 'mpn' );
		}
		$last = array_pop( $labels );
		return empty( $labels ) ? $last : sprintf(
			/* translators: 1: identifier types, 2: last identifier type. */
			_x( '%1$s or %2$s', 'identifier types', 'ecommerce-product-catalog' ),
			implode( $this->source_list_separator(), $labels ),
			$last
		);
	}

	/**
	 * Returns the list item separator.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 *
	 * @return string
	 */
	public function source_list_separator() {
		return function_exists( 'wp_get_list_item_separator' ) ? wp_get_list_item_separator() : ', ';
	}

	/**
	 * Joins list items as "a, b and c"; more than 3 items as "a, b, c and 2 more".
	 *
	 * @param string[] $items Items.
	 * @return string
	 */
	private function source_list( array $items ) {
		$items = array_values( array_filter( array_map( 'strval', $items ), 'strlen' ) );
		$count = count( $items );
		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $items[0];
		}
		if ( $count > 3 ) {
			$rest = $count - 3;
			$head = implode( $this->source_list_separator(), array_slice( $items, 0, 3 ) );
			$last = sprintf(
				/* translators: %d: number of further list items. */
				_n( '%d more', '%d more', $rest, 'ecommerce-product-catalog' ),
				$rest
			);
		} else {
			$last = array_pop( $items );
			$head = implode( $this->source_list_separator(), $items );
		}
		return sprintf(
			/* translators: 1: first list items, 2: last list item. */
			_x( '%1$s and %2$s', 'last two items of a list', 'ecommerce-product-catalog' ),
			$head,
			$last
		);
	}

	/**
	 * Returns the source schema and identifier values of the editor form.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $parsed  Parsed form data.
	 * @return array Schema key or identifier field key => raw value.
	 */
	private function source_request_values( $target, $post_id, $parsed ) {
		$values    = array();
		$field_map = $target->field_map();
		foreach ( $field_map as $field_key => $field ) {
			if ( ! is_array( $field ) || empty( $field['source_fillable'] ) ) {
				continue;
			}
			$field_key          = (string) $field_key;
			$field['target']    = $target;
			$field['field_key'] = $field_key;
			$value              = $this->collect_field_value( $field, $post_id, $parsed );
			if ( isset( $field['type'] ) && 'group' === $field['type'] ) {
				foreach ( is_array( $value ) ? $value : array() as $sub_key => $sub_value ) {
					$values[ $field_key . '.' . $sub_key ] = $sub_value;
				}
				continue;
			}
			$values[ $field_key ] = $this->source_stored_fallback( $field, $post_id, $parsed, $value );
		}
		foreach ( IC_AI_Source_Schema::identifier_fields( $target ) as $identifier ) {
			$field    = isset( $field_map[ $identifier['field'] ] ) && is_array( $field_map[ $identifier['field'] ] ) ? $field_map[ $identifier['field'] ] : array();
			$form_key = ! empty( $field['form_field'] ) ? (string) $field['form_field'] : '';
			if ( '' !== $form_key && isset( $parsed[ $form_key ] ) && is_scalar( $parsed[ $form_key ] ) ) {
				$values[ $identifier['field'] ] = sanitize_text_field( (string) $parsed[ $form_key ] );
			}
		}
		return $values;
	}

	/**
	 * Returns the stored meta value of a field that is missing from the posted form.
	 *
	 * The block editor posts no #post form, so a meta field absent from the form
	 * is read from the product. A posted value, even empty, wins.
	 *
	 * @param array $field     Field definition.
	 * @param int   $post_id   Post ID.
	 * @param array $parsed    Parsed form data.
	 * @param mixed $collected Value collected for the field.
	 * @return mixed
	 */
	private function source_stored_fallback( $field, $post_id, $parsed, $collected ) {
		$type = isset( $field['type'] ) ? $field['type'] : 'meta';
		if ( ! in_array( $type, array( 'meta', 'custom_meta', 'post_meta' ), true ) || empty( $field['meta_key'] ) || ( null !== $collected && '' !== $collected ) ) {
			return $collected;
		}
		$form_key = ! empty( $field['form_field'] ) ? (string) $field['form_field'] : (string) $field['meta_key'];
		if ( array_key_exists( $form_key, $parsed ) ) {
			return $collected;
		}
		$stored = get_post_meta( absint( $post_id ), (string) $field['meta_key'], true );
		$plain  = is_scalar( $stored ) && ! is_bool( $stored );
		if ( ! $plain || '' === (string) $stored ) {
			// Meta the host keeps outside the plain rows (ic_ai_source_stored_meta).
			$kept = IC_AI_Source_Schema::stored_meta( isset( $field['target'] ) ? $field['target'] : null, $post_id, (string) $field['meta_key'] );
			if ( '' !== $kept ) {
				return sanitize_text_field( $kept );
			}
		}
		return $plain ? sanitize_text_field( (string) $stored ) : $collected;
	}

	/**
	 * Runs an editor Enhance request with the source document of a post.
	 *
	 * Sends form (b) when the stored facts bundle is reusable, else form (a)
	 * with the PDF. A form (b) refused for a missing or invalid source context
	 * is sent once more with the PDF at the same expected credits.
	 *
	 * @param IC_AI_Target $target               Target.
	 * @param int          $post_id              Post ID.
	 * @param array        $payload              Enhance payload.
	 * @param array        $context              Context payload.
	 * @param string       $job_id               Job ID (empty for a fresh request).
	 * @param string       $editor_type          Editor type.
	 * @param array        $qa_context           Clarifying-question answers.
	 * @param bool         $questions_suppressed Whether further questions are suppressed.
	 * @param array        $parsed               Parsed form data.
	 * @param string       $intent               enhance, refine or analyze_again.
	 * @param int          $expected             Credits the user clicked.
	 * @param int          $batch_total          Total number of items in the batch.
	 * @param bool         $queue_only           Whether a fresh request should only enqueue.
	 * @param string       $batch_group_id       Same-task batch group identifier.
	 * @param bool         $force_file           Send the file (form a) without the local cost guard.
	 * @return array|WP_Error
	 */
	private function source_enhancement( $target, $post_id, $payload, $context, $job_id, $editor_type, $qa_context, $questions_suppressed, $parsed, $intent, $expected, $batch_total = 1, $queue_only = false, $batch_group_id = '', $force_file = false ) {
		$client   = $this->manager->client();
		$values   = $this->source_request_values( $target, $post_id, $parsed );
		$prepared = IC_AI_Source_Document::prepare( $target, $post_id, $intent, $expected, $values, $values, $force_file );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		if ( null === $prepared['form'] ) {
			return $client->request_enhancement( $target, $payload, $context, $job_id, $batch_total, $queue_only, $batch_group_id, $qa_context, $questions_suppressed, $editor_type, array(), $post_id );
		}
		if ( 'a' === $prepared['form'] ) {
			IC_AI_Source_Document::record_consent( $post_id, get_current_user_id() );
		}
		$result = $client->request_enhancement(
			$target,
			$payload,
			$context,
			$job_id,
			$batch_total,
			$queue_only,
			$batch_group_id,
			$qa_context,
			$questions_suppressed,
			$editor_type,
			array(
				'context' => $prepared['context'],
				'file'    => $prepared['file'],
			),
			$post_id
		);
		if ( 'b' !== $prepared['form'] || ! is_wp_error( $result ) || ! in_array( $this->source_error_code( $result ), array( 'ic_ai_source_document_required', 'ic_ai_source_context_invalid' ), true ) ) {
			return $result;
		}
		IC_AI_Source_Document::drop_bundle( $post_id );
		$prepared = IC_AI_Source_Document::prepare( $target, $post_id, 'refine' === $intent ? 'enhance' : $intent, $expected, $values, $values, true );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		IC_AI_Source_Document::record_consent( $post_id, get_current_user_id() );
		return $client->request_enhancement(
			$target,
			$payload,
			$context,
			$job_id,
			$batch_total,
			$queue_only,
			$batch_group_id,
			$qa_context,
			$questions_suppressed,
			$editor_type,
			array(
				'context' => $prepared['context'],
				'file'    => $prepared['file'],
			),
			$post_id
		);
	}

	/**
	 * Stores the source block of a successful response and returns the sidebar view.
	 *
	 * @param IC_AI_Target $target     Target.
	 * @param int          $post_id    Post ID.
	 * @param mixed        $result     Enhance result.
	 * @param array        $parsed     Parsed form data.
	 * @param bool         $has_source Whether the post has an available source entry.
	 * @return array|null Null when the response has no source block.
	 */
	private function store_source_result( $target, $post_id, $result, $parsed, $has_source ) {
		if ( ! $has_source || ! is_array( $result ) || ! isset( $result['source'] ) || ! is_array( $result['source'] ) ) {
			return null;
		}
		$values = $this->source_request_values( $target, $post_id, $parsed );
		IC_AI_Source_Document::store_result( $target, $post_id, $result['source'], IC_AI_Source_Schema::product_identity( $target, $post_id, $values ), IC_AI_Source_Document::current_values( $target, $post_id, $values ) );
		return $this->source_view( $target, $post_id, array( 'result' => true ) );
	}

	/**
	 * Returns the service error code of a source request error.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function source_error_code( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}
		$code = (string) $error->get_error_code();
		if ( 0 === strpos( $code, 'ic_ai_source_' ) || in_array( $code, array( 'ic_ai_credit_cost_changed', 'ic_ai_quota_insufficient' ), true ) ) {
			return $code;
		}
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) && isset( $data['body']['code'] ) && is_string( $data['body']['code'] ) ) {
			return sanitize_key( $data['body']['code'] );
		}
		return '';
	}

	/**
	 * Maps a refused or failed source Enhance request to its sidebar message (states L, M, N, O).
	 *
	 * Applies the side effect of the code: a read refusal is kept on the source,
	 * a file gone at click time removes the stale entry. Unmapped codes keep
	 * today's error payload.
	 *
	 * @param IC_AI_Target $target   Target.
	 * @param int          $post_id  Post ID.
	 * @param WP_Error     $error    Request error.
	 * @param int          $expected Credits the user clicked.
	 * @return array|null {message, args} (args for source_view()), or null when unmapped.
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function source_request_error( $target, $post_id, $error, $expected ) {
		if ( ! is_wp_error( $error ) || ! class_exists( 'IC_AI_Source_Document', false ) ) {
			return null;
		}
		$code   = $this->source_error_code( $error );
		$data   = $error->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$body   = isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
		$server = isset( $data['status'] );
		$state  = IC_AI_Source_Document::sidebar_state( $target, $post_id );
		$costs  = $state['costs'];
		$entry  = IC_AI_Source_Document::entry( $post_id );
		$args   = array();
		$values = array( 'server' => $server );
		switch ( $code ) {
			case 'ic_ai_source_too_large':
			case 'ic_ai_source_body_too_large':
				$limit              = isset( $body['limit'] ) ? absint( $body['limit'] ) : ( isset( $data['limit'] ) ? absint( $data['limit'] ) : 0 );
				$values['limit']    = $limit > 0 ? $limit : (int) $state['limits']['max_file_size'];
				$values['size']     = isset( $data['size'] ) ? absint( $data['size'] ) : ( isset( $entry['size'] ) ? absint( $entry['size'] ) : 0 );
				$values['filename'] = isset( $data['filename'] ) && is_string( $data['filename'] ) ? $data['filename'] : ( isset( $entry['filename'] ) && is_string( $entry['filename'] ) ? $entry['filename'] : '' );
				$message            = $this->source_notice_message( 'ic_ai_source_too_large', $values, $costs );
				break;
			case 'ic_ai_source_not_pdf':
			case 'ic_ai_source_type_mismatch':
				$message = $this->source_notice_message( $code, $values, $costs );
				break;
			case 'ic_ai_source_file_missing':
			case 'ic_ai_source_attachment_invalid':
				IC_AI_Source_Document::remove( $post_id, $target );
				$message = $this->source_notice_message( $code, $values, $costs );
				break;
			case 'ic_ai_source_rate_limited':
			case 'ic_ai_source_attachment_forbidden':
				$message = $this->source_notice_message( $code, $values, $costs );
				break;
			case 'ic_ai_credit_cost_changed':
				$required                  = isset( $data['required'] ) ? absint( $data['required'] ) : ( isset( $body['required'] ) ? absint( $body['required'] ) : 0 );
				$values['required']        = $required;
				$values['clicked_reading'] = (int) $expected > (int) $costs['enhance'];
				$message                   = $this->source_notice_message( $code, $values, $costs );
				$args['required']          = $required;
				break;
			case 'ic_ai_quota_insufficient':
				$values['required']  = isset( $body['required'] ) ? absint( $body['required'] ) : ( isset( $data['required'] ) ? absint( $data['required'] ) : 0 );
				$values['available'] = isset( $body['available'] ) ? absint( $body['available'] ) : ( isset( $data['available'] ) ? absint( $data['available'] ) : 0 );
				if ( $this->can_manage_target_settings( $target ) ) {
					$actions           = $this->billing_recovery_actions( $target->integration(), $error, $this->manager->client()->site_settings() );
					$values['buy_url'] = ! empty( $actions['buy_enhancements_url'] ) ? $actions['buy_enhancements_url'] : '';
				}
				$message = $this->source_notice_message( $code, $values, $costs );
				break;
			default:
				if ( ! in_array( $code, IC_AI_Source_Document::READ_ERROR_CODES, true ) ) {
					return null;
				}
				IC_AI_Source_Document::mark_read_error( $post_id, $code );
				$message = $this->source_notice_message( $code, array( 'max_pages' => $state['limits']['max_pages'] ), $costs );
		}
		if ( ! is_array( $message ) ) {
			return null;
		}
		$message['code'] = $code;
		$args[ 'L' === $message['state'] ? 'notice' : 'message' ] = $message;
		return array(
			'message' => $message,
			'args'    => $args,
		);
	}

	/**
	 * Sends the sidebar error of a source request when its code is mapped; returns otherwise.
	 *
	 * @param IC_AI_Target $target      Target.
	 * @param int          $post_id     Post ID.
	 * @param WP_Error     $error       Request error.
	 * @param bool         $source_run  Whether the click went through the source path.
	 * @param bool         $source_poll Whether this is a job poll of a post with a source.
	 * @param int          $expected    Credits the user clicked.
	 * @return void
	 */
	private function maybe_send_source_request_error( $target, $post_id, $error, $source_run, $source_poll, $expected ) {
		if ( ! $source_run && ! $source_poll ) {
			return;
		}
		if ( ! $source_run && 0 !== strpos( $this->source_error_code( $error ), 'ic_ai_source_' ) ) {
			return;
		}
		$mapped = $this->source_request_error( $target, $post_id, $error, $expected );
		if ( null !== $mapped ) {
			$this->send_source_request_error( $target, $post_id, $mapped );
		}
	}

	/**
	 * Sends the JSON error of a mapped source request error.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int          $post_id Post ID.
	 * @param array        $mapped  Result of source_request_error().
	 * @return void
	 */
	private function send_source_request_error( $target, $post_id, array $mapped ) {
		wp_send_json_error(
			array(
				'message'      => $mapped['message']['head'],
				'code'         => $mapped['message']['code'],
				'source'       => $this->source_view( $target, $post_id, $mapped['args'] ),
				'source_error' => $mapped['message'],
			),
			400
		);
	}

	/**
	 * Returns the message of a refused source document action (state L).
	 *
	 * @param WP_Error $error Error.
	 * @return array Message {state, code, kind, icon, head, lines, free, actions}.
	 */
	private function source_error_view( $error ) {
		$code = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
		$data = is_wp_error( $error ) ? $error->get_error_data() : array();
		$data = is_array( $data ) ? $data : array();

		$data['state'] = 'L';
		$message       = in_array( $code, array( 'ic_ai_source_too_large', 'ic_ai_source_not_pdf', 'ic_ai_source_file_missing', 'ic_ai_source_attachment_invalid' ), true ) ? $this->source_notice_message( $code, $data ) : null;
		if ( null === $message ) {
			$message = $this->source_message( 'L', $code, 'error', '', array( __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ) );
		}
		return $message;
	}

	/**
	 * Handles the clarifying-question answers submission and runs one refine call.
	 *
	 * @return void
	 */
	public function ajax_submit_answers() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target         = $this->request_target();
		$context_screen = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';
		if ( 'review' === $context_screen ) {
			$this->reject_locked_review_action( $target ); }
		$post_id     = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $this->request_target_object( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$site_settings = $this->manager->client()->site_settings();
		$readiness     = $this->manager->client()->enhancement_readiness( $target );
		if ( is_wp_error( $readiness ) ) {
			wp_send_json_error( $this->enhancement_error_payload( $integration, $readiness, $site_settings, $target ), 409 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Query-string payload is parsed and normalized before use.
		$form_data = isset( $_POST['form_data'] ) ? (string) wp_unslash( $_POST['form_data'] ) : '';
		$job_id    = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$parsed    = array();
		wp_parse_str( $form_data, $parsed );
		$payload = 'taxonomy' === $target->kind() ? $this->collect_target_term_payload( $target, $post_id, $parsed ) : $this->collect_payload( $integration, $post_id, $parsed );
		if ( 'review' === $context_screen && $post_id > 0 ) {
			// On review screens the refine base must be exactly what the reviewer is
			// currently looking at: the saved AI draft PLUS any in-progress edits they
			// made in the review form before refining. The client submits those current
			// field values as review_fields, so prefer them. Fall back to the last saved
			// draft when they are absent, and to the live-post payload only when neither
			// exists (the review flow inits with an empty form_data, so collect_payload()
			// would otherwise regenerate from get_post()/post meta and wipe the draft).
			$review_fields = $this->collect_review_field_values( $target );
			if ( ! empty( $review_fields ) ) {
				$payload = $review_fields;
			} else {
				$saved_draft = 'taxonomy' === $target->kind() ? $this->target_saved_preview( $target, $post_id ) : $this->saved_preview_response( $post_id, $integration );
				if ( ! empty( $saved_draft['fields'] ) && is_array( $saved_draft['fields'] ) ) {
					$payload = $saved_draft['fields'];
				}
			}
		}
		$context    = 'taxonomy' === $target->kind() ? array_merge( $this->collect_context_payload( $target, $post_id, $parsed ), is_callable( $target->context_callback() ) ? (array) call_user_func( $target->context_callback(), $post_id, $target ) : array() ) : $this->collect_context_payload( $integration, $post_id, $parsed );
		$qa_context = $this->collect_submitted_answers();
		if ( empty( $qa_context ) ) {
			wp_send_json_error( array( 'message' => __( 'No answers were provided.', 'ecommerce-product-catalog' ) ), 400 );
		}
		// A queued/202 refine returns a job_id; polling with it resumes the same job the way
		// ajax_preview() does, so a rate-limited refine finishes instead of stalling.
		$editor_type = 'review' !== $context_screen && 'post' === $target->kind() ? $this->request_editor_type() : '';
		$has_source      = 'review' !== $context_screen && 'post' === $target->kind() && $this->source_sidebar_available( $target, $post_id ) && null !== IC_AI_Source_Document::entry( $post_id );
		$source_run      = '' === $job_id && $has_source;
		$source_expected = 0;
		if ( $source_run ) {
			// Re-check the file first so a file replaced since the last run is priced with reading.
			IC_AI_Source_Document::refresh_file( $post_id );
			$source_expected = IC_AI_Source_Document::predicted_credits( $target, $post_id, 'refine' );
			$result          = $this->source_enhancement( $target, $post_id, $payload, $context, $job_id, $editor_type, $qa_context, true, $parsed, 'refine', $source_expected );
		} else {
			$result = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, 1, false, '', $qa_context, true, $editor_type, array(), $post_id );
		}
		if ( is_wp_error( $result ) ) {
			$this->maybe_send_source_request_error( $target, $post_id, $result, $source_run, $has_source && '' !== $job_id, $source_expected );
			$error_payload = $this->enhancement_error_payload( $integration, $result, $site_settings, $target );
			$status        = ! empty( $error_payload['license_flow'] ) ? 409 : 400;
			if ( ! empty( $error_payload['queueable'] ) ) {
				$status = 429;
			}
			if ( $source_run ) {
				$error_payload['source'] = $this->source_view( $target, $post_id );
			}
			wp_send_json_error( $error_payload, $status );
		}
		$source_view = $this->store_source_result( $target, $post_id, $result, $parsed, $has_source );
		unset( $result['source'] );
		if ( 'taxonomy' === $target->kind() ) {
			$saved                = $this->target_saved_preview( $target, $post_id );
			$result['qa_answers'] = array();
			$this->save_target_preview( $target, $post_id, $result );
		} elseif ( $post_id ) {
			$this->save_preview_response( $post_id, $integration, $result );
		}

		$response = array(
			'fields'               => isset( $result['fields'] ) && is_array( $result['fields'] ) ? $result['fields'] : array(),
			'meta'                 => isset( $result['meta'] ) && is_array( $result['meta'] ) ? $result['meta'] : array(),
			'questions'            => isset( $result['questions'] ) && is_array( $result['questions'] ) ? $this->normalize_preview_questions( $result['questions'] ) : array(),
			'plans'                => isset( $result['plans'] ) ? $result['plans'] : array(),
			'quota'                => isset( $result['quota'] ) ? $result['quota'] : array(),
			'active_plan'          => isset( $result['active_plan'] ) ? $result['active_plan'] : array(),
			'upgrade_url'          => isset( $result['upgrade_url'] ) ? $result['upgrade_url'] : '',
			'buy_enhancements_url' => isset( $result['buy_enhancements_url'] ) ? $result['buy_enhancements_url'] : '',
		);
		if ( null !== $source_view ) {
			$response['source'] = $source_view;
		}
		wp_send_json_success( $response );
	}

	/**
	 * Saves review answers for later bulk refinement without contacting AI.
	 *
	 * @return void
	 */
	public function ajax_save_review_answers() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target = $this->request_target();
		$this->reject_locked_review_action( $target );
		$post_id     = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() || ! $this->request_target_object( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->manager->client()->is_enabled( $target ) ) {
			wp_send_json_error(
				array(
					'code'    => 'ic_ai_not_ready',
					'message' => __( 'AI is not enabled for this target.', 'ecommerce-product-catalog' ),
				),
				409
			);
		}
		if ( ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}

		$saved = 'taxonomy' === $target->kind() ? $this->target_saved_preview( $target, $post_id ) : $this->saved_preview_response( $post_id, $integration );
		if ( empty( $saved['questions'] ) || ! is_array( $saved['questions'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This suggestion no longer has questions to answer.', 'ecommerce-product-catalog' ) ), 400 );
		}

		$answers = $this->submitted_answer_map( $saved['questions'] );
		if ( empty( $answers ) ) {
			wp_send_json_error( array( 'message' => __( 'No answers were provided.', 'ecommerce-product-catalog' ) ), 400 );
		}

		$review_fields = $this->collect_review_field_values( $target );
		if ( ! empty( $review_fields ) ) {
			$saved['fields'] = $review_fields;
		}
		$saved['qa_answers'] = $answers;
		if ( 'taxonomy' === $target->kind() ) {
			$this->save_target_preview( $target, $post_id, $saved );
		} else {
			$this->save_preview_response( $post_id, $integration, $saved );
		}
		$post_type = 'taxonomy' === $target->kind() ? $target : $integration->post_type();

		wp_send_json_success(
			array(
				'post_id'        => $post_id,
				'review_count'   => $this->saved_preview_count( $post_type ),
				'pending_count'  => 'taxonomy' === $target->kind() ? count( $this->queued_taxonomy_review_ids( $target ) ) : $this->pending_review_count( $post_type ),
				'awaiting_count' => 'taxonomy' === $target->kind() ? count( $this->awaiting_taxonomy_review_ids( $target ) ) : count( $this->awaiting_refine_post_ids( $post_type ) ),
				'next_url'       => $this->review_page_url( $integration, $target ),
				'message'        => __( 'Answers saved.', 'ecommerce-product-catalog' ),
			)
		);
	}

	/**
	 * Returns valid submitted answers keyed by current saved question ID.
	 *
	 * @param array $questions Current normalized saved questions.
	 *
	 * @return array
	 */
	private function submitted_answer_map( $questions ) {
		$allowed = array();
		foreach ( (array) $questions as $question ) {
			if ( ! empty( $question['id'] ) ) {
				$allowed[ (string) $question['id'] ] = true;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by the calling AJAX handler.
		if ( empty( $_POST['answers'] ) || ! is_array( $_POST['answers'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each answer is validated and sanitized below.
		$raw_answers = wp_unslash( $_POST['answers'] );
		$answers     = array();
		foreach ( $raw_answers as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$id     = isset( $entry['id'] ) ? sanitize_text_field( (string) $entry['id'] ) : '';
			$answer = isset( $entry['answer'] ) ? sanitize_text_field( (string) $entry['answer'] ) : '';
			if ( '' === $id || '' === $answer || empty( $allowed[ $id ] ) ) {
				continue;
			}
			$answers[ $id ] = $answer;
		}

		return $answers;
	}

	/**
	 * Reads the submitted clarifying-question answers into refine qa_context entries.
	 *
	 * @return array
	 */
	private function collect_submitted_answers() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by the calling AJAX handler.
		if ( empty( $_POST['answers'] ) || ! is_array( $_POST['answers'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified by the calling AJAX handler; each element is sanitized with sanitize_text_field() in the loop below.
		$raw_answers = wp_unslash( $_POST['answers'] );
		$qa_context  = array();
		foreach ( $raw_answers as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$answer = isset( $entry['answer'] ) ? sanitize_text_field( (string) $entry['answer'] ) : '';
			if ( '' === $answer ) {
				continue;
			}

			$qa_context[] = array(
				'id'       => isset( $entry['id'] ) ? sanitize_text_field( (string) $entry['id'] ) : '',
				'question' => isset( $entry['question'] ) ? sanitize_text_field( (string) $entry['question'] ) : '',
				'answer'   => $answer,
			);
		}

		return $qa_context;
	}

	/**
	 * Reads the CURRENT review-draft field values submitted with a refine request.
	 *
	 * On review screens the client posts the field values currently shown in the
	 * review draft form (the saved draft plus any unsaved reviewer edits) keyed by
	 * field key. Only keys in the enhance field map are kept, and every value is
	 * sanitized the same way saved-draft field values are, so the refine bases its
	 * payload on exactly what the reviewer sees without trusting raw input.
	 *
	 * @param IC_AI_Target|IC_AI_Integration $target_or_integration Target or integration.
	 *
	 * @return array
	 */
	private function collect_review_field_values( $target_or_integration ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by the calling AJAX handler.
		if ( empty( $_POST['review_fields'] ) || ! is_array( $_POST['review_fields'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified by the calling AJAX handler; each element is sanitized via sanitize_review_field_value()/normalize_preview_value() in the loop below.
		$raw_fields = wp_unslash( $_POST['review_fields'] );
		$target     = $target_or_integration instanceof IC_AI_Target ? $target_or_integration : $target_or_integration->target( 'post' );
		$allowed    = array_merge(
			$this->manager->client()->enabled_field_map( $target ),
			$this->manager->client()->custom_meta_field_map( $target, 'enhance' )
		);
		$fields     = array();
		foreach ( $raw_fields as $field_key => $value ) {
			if ( ! array_key_exists( $field_key, $allowed ) ) {
				continue;
			}

			$fields[ $field_key ] = $this->normalize_preview_value( $this->sanitize_review_field_value( $value ) );
		}

		return $fields;
	}

	/**
	 * Recursively sanitizes one submitted review-draft field value.
	 *
	 * Editor fields may contain post HTML, so scalars pass through wp_kses_post
	 * rather than a flat text sanitizer; group fields arrive as nested arrays.
	 *
	 * @param mixed $value Raw submitted value.
	 *
	 * @return mixed
	 */
	private function sanitize_review_field_value( $value ) {
		if ( is_array( $value ) ) {
			$sanitized = array();
			foreach ( $value as $item_key => $item_value ) {
				$sanitized[ $item_key ] = $this->sanitize_review_field_value( $item_value );
			}

			return $sanitized;
		}

		return wp_kses_post( (string) $value );
	}

	/**
	 * Captures one enhancement signature before a manual post update.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Raw post update data.
	 *
	 * @return void
	 */
	public function capture_pre_save_signature( $post_id, $data = array() ) {
		unset( $data );

		$post_id = absint( $post_id );
		if ( ! $post_id || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || $this->is_managed_write( $post_id ) ) {
			return;
		}

		$post_type   = get_post_type( $post_id );
		$integration = $post_type ? $this->manager->integration( $post_type ) : false;
		if ( ! $integration || ! get_post_meta( $post_id, self::ENHANCED_META_KEY, true ) ) {
			return;
		}

		$this->pre_save_signatures[ $post_id ] = $this->current_enhancement_signature( $post_id, $integration );
	}

	/**
	 * Clears one saved AI preview payload after the post is persisted.
	 *
	 * @param int          $post_id     Post ID.
	 * @param WP_Post      $post        Post object.
	 * @param bool         $update      Whether the post was updated.
	 * @param WP_Post|null $post_before Post object before update.
	 *
	 * @return void
	 */
	public function clear_saved_preview_on_save( $post_id, $post, $update = true, $post_before = null ) {
		unset( $post_before );

		if ( ! $post instanceof WP_Post || empty( $post->post_type ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! $this->manager->integration( $post->post_type ) ) {
			return;
		}
		if ( $this->is_managed_write( $post_id ) ) {
			return;
		}

		$integration = $this->manager->integration( $post->post_type );
		$this->delete_saved_preview_response( $post_id );
		$this->maybe_invalidate_enhanced_state( $post_id, $integration, $update );
	}

	/**
	 * Renders the AI box block shown while AI is paused for a changed site address.
	 *
	 * Users who can manage the AI settings get the settings link (A); others get no link (A2).
	 *
	 * @param IC_AI_Target|false $target Target.
	 *
	 * @return string
	 */
	private function site_address_box_html( $target ) {
		$client  = $this->manager->client();
		$refusal = $client->site_address_refusal();
		$from    = IC_AI_Client::site_address_display( isset( $refusal['registered_url'] ) ? $refusal['registered_url'] : '' );
		$to      = IC_AI_Client::site_address_display( home_url() );
		$manager = $this->can_manage_target_settings( $target );
		$html    = '<div class="ic-ai-site-address"><div class="ic-ai-source-msg ic-ai-source-msg-error">';
		$html   .= '<p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">!</span>' . esc_html__( 'AI is paused on this site', 'ecommerce-product-catalog' ) . '</p>';
		$html   .= '<p>' . sprintf(
			/* translators: 1: previous site address, 2: current site address. */
			esc_html__( "This site's address changed from %1\$s to %2\$s.", 'ecommerce-product-catalog' ),
			'<b>' . esc_html( $from ) . '</b>',
			'<b>' . esc_html( $to ) . '</b>'
		) . '</p>';
		if ( $manager ) {
			$html .= '<p>' . esc_html__( 'No AI Credit was used.', 'ecommerce-product-catalog' ) . '</p>';
			$html .= '<p class="ic-ai-source-acts"><a class="ic-ai-source-link" href="' . esc_url( $this->manager->settings()->settings_url( $target->integration(), $target ) ) . '">' . esc_html__( 'Fix it in AI settings', 'ecommerce-product-catalog' ) . '</a></p>';
		} else {
			$html .= '<p>' . esc_html__( 'Ask an administrator to fix it in impleCode AI settings.', 'ecommerce-product-catalog' ) . '</p>';
		}

		return $html . '</div></div>';
	}

	/**
	 * Builds one editor-facing error payload for failed AI enhancement requests.
	 *
	 * @param IC_AI_Integration $integration   Integration.
	 * @param WP_Error          $error         Request error.
	 * @param array             $site_settings Saved site settings.
	 * @param IC_AI_Target|null $target        Optional target.
	 *
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function enhancement_error_payload( $integration, $error, $site_settings, $target = null ) {
		$target = $target instanceof IC_AI_Target ? $target : ( is_object( $integration ) && method_exists( $integration, 'target' ) ? $integration->target( 'post' ) : false );
		if ( IC_AI_Client::SITE_ADDRESS_CODE === $error->get_error_code() ) {
			return array(
				'message'             => $this->manager->client()->site_address_message(),
				'code'                => IC_AI_Client::SITE_ADDRESS_CODE,
				'site_address_paused' => true,
				'site_address_html'   => $this->site_address_box_html( $target ),
			);
		}
		if ( ! $this->can_manage_target_settings( $target ) ) {
			return array(
				'message' => $error->get_error_message(),
				'code'    => $error->get_error_code(),
				'data'    => $error->get_error_data(),
			);
		}

		$field_error = $this->manager->client()->enhancement_license_key_field_error( $error, $site_settings );

		if ( ! empty( $field_error['field'] ) && ! empty( $field_error['message'] ) ) {
			return array(
				'message'             => $field_error['message'],
				'code'                => ! empty( $field_error['code'] ) ? $field_error['code'] : $error->get_error_code(),
				'license_flow'        => true,
				'recovery_type'       => 'license_key',
				'settings_url'        => $this->manager->settings()->settings_url( $integration, $target ),
				'action_settings_url' => $this->recovery_settings_url( $integration, $field_error, $target ),
				'action_label'        => ! empty( $field_error['action_label'] ) ? $field_error['action_label'] : '',
			);
		}
		$billing_actions = $this->billing_recovery_actions( $integration, $error, $site_settings );
		if ( ! empty( $billing_actions ) ) {
			return array_merge(
				array(
					'message'                => $error->get_error_message(),
					'code'                   => $error->get_error_code(),
					'license_flow'           => true,
					'settings_url'           => $this->manager->settings()->settings_url( $integration, $target ),
					'upgrade_label'          => __( 'Upgrade Plan', 'ecommerce-product-catalog' ),
					'buy_enhancements_label' => __( 'Buy AI Credits', 'ecommerce-product-catalog' ),
				),
				$billing_actions
			);
		}

		$error_data = $error->get_error_data();
		if ( ! empty( $error_data['license_flow'] ) ) {
			return array(
				'message'       => $error->get_error_message(),
				'code'          => $error->get_error_code(),
				'license_flow'  => true,
				'recovery_type' => ! empty( $error_data['recovery_type'] ) ? sanitize_key( $error_data['recovery_type'] ) : '',
				'settings_url'  => $this->manager->settings()->settings_url( $integration, $target ),
				'plans'         => ! empty( $error_data['plans'] ) && is_array( $error_data['plans'] ) ? array_values( $error_data['plans'] ) : array(),
			);
		}
		if ( ! empty( $error_data['status'] ) && 429 === absint( $error_data['status'] ) && ! empty( $error_data['body']['queueable'] ) ) {
			$body             = $error_data['body'];
			$queueable_action = $this->queueable_window_rate_actions( $integration, $body, $site_settings );

			return array(
				'message'              => $error->get_error_message(),
				'code'                 => $error->get_error_code(),
				'queueable'            => true,
				'job_id'               => ! empty( $body['job_id'] ) ? sanitize_text_field( $body['job_id'] ) : '',
				'job_status'           => ! empty( $body['job_status'] ) ? sanitize_key( $body['job_status'] ) : '',
				'retry_after'          => ! empty( $body['retry_after'] ) ? absint( $body['retry_after'] ) : 1,
				'retry_after_ms'       => ! empty( $body['retry_after_ms'] ) ? absint( $body['retry_after_ms'] ) : 1000,
				'limit_kind'           => ! empty( $body['limit_kind'] ) ? sanitize_key( $body['limit_kind'] ) : '',
				'limit_scope'          => ! empty( $body['limit_scope'] ) ? sanitize_key( $body['limit_scope'] ) : '',
				'settings_url'         => $this->manager->settings()->settings_url( $integration ),
				'active_plan'          => ! empty( $body['active_plan'] ) && is_array( $body['active_plan'] ) ? $body['active_plan'] : array(),
				'quota'                => ! empty( $body['quota'] ) && is_array( $body['quota'] ) ? $body['quota'] : array(),
				'plans'                => ! empty( $body['plans'] ) && is_array( $body['plans'] ) ? $body['plans'] : array(),
				'enhancement_packs'    => ! empty( $body['enhancement_packs'] ) && is_array( $body['enhancement_packs'] ) ? $body['enhancement_packs'] : array(),
				'upgrade_url'          => ! empty( $queueable_action['upgrade_url'] ) ? esc_url_raw( $queueable_action['upgrade_url'] ) : '',
				'upgrade_label'        => ! empty( $queueable_action['upgrade_label'] ) ? sanitize_text_field( $queueable_action['upgrade_label'] ) : '',
				'buy_enhancements_url' => '',
			);
		}

		return array(
			'message' => $error->get_error_message(),
			'code'    => $error->get_error_code(),
			'data'    => $error->get_error_data(),
		);
	}

	/**
	 * Builds one recovery AI settings URL for the editor metabox.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param array             $field_error Field-error payload.
	 * @param IC_AI_Target|null $target      Optional target.
	 *
	 * @return string
	 */
	private function recovery_settings_url( $integration, $field_error, $target = null ) {
		if ( empty( $field_error['action_url'] ) ) {
			return '';
		}

		$mode = 'upgrade';
		$url  = wp_parse_url( $field_error['action_url'] );
		if ( ! empty( $url['query'] ) ) {
			parse_str( $url['query'], $query );
			if ( ! empty( $query['ic-ai-billing'] ) ) {
				$requested_mode = sanitize_key( $query['ic-ai-billing'] );
				if ( in_array( $requested_mode, array( 'upgrade', 'enhancements' ), true ) ) {
					$mode = $requested_mode;
				}
			}
		}

		return add_query_arg(
			array(
				'ic_ai_open_billing'   => $mode,
				'ic_ai_billing_public' => 1,
				'ic_ai_source'         => 'editor',
			),
			$this->manager->settings()->settings_url( $integration, $target )
		);
	}

	/**
	 * Returns editor billing recovery actions for over-quota enhancement errors.
	 *
	 * @param IC_AI_Integration $integration   Integration.
	 * @param WP_Error          $error         Enhancement error.
	 * @param array             $site_settings Saved site settings.
	 *
	 * @return array
	 */
	private function billing_recovery_actions( $integration, $error, $site_settings ) {
		if ( ! is_wp_error( $error ) ) {
			return array();
		}

		$error_data = $error->get_error_data();
		$status     = ! empty( $error_data['status'] ) ? absint( $error_data['status'] ) : 0;
		if ( 402 !== $status ) {
			return array();
		}

		$body        = ! empty( $error_data['body'] ) && is_array( $error_data['body'] ) ? $error_data['body'] : array();
		$upgrade_url = ! empty( $body['upgrade_url'] ) ? esc_url_raw( $body['upgrade_url'] ) : '';
		if ( empty( $upgrade_url ) && ! empty( $site_settings['upgrade_url'] ) ) {
			$upgrade_url = esc_url_raw( $site_settings['upgrade_url'] );
		}
		$buy_enhancements_url = ! empty( $body['buy_enhancements_url'] ) ? esc_url_raw( $body['buy_enhancements_url'] ) : '';
		if ( empty( $buy_enhancements_url ) && ! empty( $site_settings['buy_enhancements_url'] ) ) {
			$buy_enhancements_url = esc_url_raw( $site_settings['buy_enhancements_url'] );
		}

		$actions = array();
		if ( ! empty( $upgrade_url ) ) {
			$actions['upgrade_url'] = $this->billing_settings_url( $integration, 'upgrade' );
		}
		if ( ! empty( $buy_enhancements_url ) ) {
			$actions['buy_enhancements_url'] = $this->billing_settings_url( $integration, 'enhancements' );
		}

		return $actions;
	}

	/**
	 * Returns one local upgrade action for request-window queueable errors.
	 *
	 * @param IC_AI_Integration $integration   Integration.
	 * @param array             $body          Queueable error body.
	 * @param array             $site_settings Saved site settings.
	 *
	 * @return array
	 */
	private function queueable_window_rate_actions( $integration, $body, $site_settings = array() ) {
		$body = is_array( $body ) ? $body : array();
		if ( 'window_rate' !== sanitize_key( $body['limit_kind'] ?? '' ) ) {
			return array();
		}

		$upgrade_url = ! empty( $body['upgrade_url'] ) ? esc_url_raw( $body['upgrade_url'] ) : '';
		if ( empty( $upgrade_url ) && ! empty( $site_settings['upgrade_url'] ) ) {
			$upgrade_url = esc_url_raw( $site_settings['upgrade_url'] );
		}
		if ( empty( $upgrade_url ) ) {
			return array();
		}

		return array(
			'upgrade_url'   => $this->billing_settings_url( $integration, 'upgrade' ),
			'upgrade_label' => __( 'Upgrade Plan', 'ecommerce-product-catalog' ),
		);
	}

	/**
	 * Builds one EPC-hosted billing settings URL for the editor metabox.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param string            $mode        Billing mode.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function billing_settings_url( $integration, $mode ) {
		$mode = 'enhancements' === sanitize_key( $mode ) ? 'enhancements' : 'upgrade';

		return add_query_arg(
			array(
				'ic_ai_open_billing'   => $mode,
				'ic_ai_billing_public' => 1,
				'ic_ai_source'         => 'editor',
			),
			$this->manager->settings()->settings_url( $integration )
		);
	}

	/**
	 * Applies taxonomy suggestions by creating or resolving terms.
	 *
	 * @return void
	 */
	public function ajax_apply_taxonomy_terms() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target         = $this->request_target();
		$review_context = ! empty( $_POST['review_context'] );
		if ( $review_context ) {
			$this->reject_locked_review_action( $target ); }
		$post_id = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		if ( ! $target || ! $post_id || ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this item.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$field_key   = isset( $_POST['field_key'] ) ? sanitize_key( wp_unslash( $_POST['field_key'] ) ) : '';
		$integration = $target->integration();
		if ( ! $integration ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		$field = $target instanceof IC_AI_Target ? ( $target->field_map()[ $field_key ] ?? array() ) : array();
		if ( empty( $field['type'] ) || 'taxonomy' !== $field['type'] || empty( $field['taxonomy'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This field is not a taxonomy field.', 'ecommerce-product-catalog' ) ), 400 );
		}
		$taxonomy_access = $this->validate_taxonomy_assignment_capability( $field['taxonomy'] );
		if ( is_wp_error( $taxonomy_access ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to assign terms in this taxonomy.', 'ecommerce-product-catalog' ) ), 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each submitted path segment is sanitized before term resolution.
		$paths = isset( $_POST['paths'] ) && is_array( $_POST['paths'] ) ? wp_unslash( $_POST['paths'] ) : array();
		$terms = array();
		foreach ( $paths as $path ) {
			if ( is_string( $path ) ) {
				$path = array_map( 'trim', explode( '>', $path ) );
			}
			if ( ! is_array( $path ) ) {
				continue;
			}
			$parent = 0;
			$term   = null;
			foreach ( $path as $name ) {
				$name = sanitize_text_field( $name );
				if ( '' === $name ) {
					continue;
				}
				$existing = term_exists( $name, $field['taxonomy'], $parent );
				if ( ! $existing ) {
					$taxonomy_object = get_taxonomy( $field['taxonomy'] );
					if ( ! $taxonomy_object || empty( $taxonomy_object->cap->manage_terms ) || ! current_user_can( $taxonomy_object->cap->manage_terms ) ) {
						continue 2;
					}
					$existing = wp_insert_term( $name, $field['taxonomy'], array( 'parent' => $parent ) );
				}
				if ( is_wp_error( $existing ) ) {
					continue 2;
				}
				$term_id = is_array( $existing ) ? intval( $existing['term_id'] ) : intval( $existing );
				$term    = get_term( $term_id, $field['taxonomy'] );
				$parent  = $term_id;
			}
			if ( ! empty( $term->term_id ) ) {
				$terms[] = array(
					'term_id' => (int) $term->term_id,
					'name'    => $term->name,
				);
			}
		}

		wp_send_json_success( array( 'terms' => $terms ) );
	}

	/**
	 * Validates one taxonomy assignment capability.
	 *
	 * @param string $taxonomy Taxonomy name.
	 *
	 * @return true|WP_Error
	 */
	private function validate_taxonomy_assignment_capability( $taxonomy ) {
		$taxonomy_object = get_taxonomy( $taxonomy );
		if ( ! $taxonomy_object || empty( $taxonomy_object->cap->assign_terms ) || ! current_user_can( $taxonomy_object->cap->assign_terms ) ) {
			return new WP_Error( 'ic_ai_forbidden_taxonomy_assign', __( 'You are not allowed to assign terms in this taxonomy.', 'ecommerce-product-catalog' ) );
		}

		return true;
	}

	/**
	 * Generates one saved preview for a list-table row.
	 *
	 * @return void
	 */
	public function ajax_generate_list_preview() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target = $this->request_target();
		if ( ! empty( $_POST['review_regenerate'] ) ) {
			$this->reject_locked_review_action( $target ); }
		$post_id     = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() || ! $this->request_target_object( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$this->record_stats_event(
			'ai_preview',
			array(
				'integration' => (string) $target->plugin_slug(),
				'target'      => (string) $target->key(),
				'object'      => 'taxonomy' === $target->kind() ? 'term' : 'post',
				'object_id'   => $post_id,
				'surface'     => 'list',
			)
		);

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$ready  = $this->ensure_preview_request_ready( $target );
		if ( is_wp_error( $ready ) ) {
			$error_payload = $this->enhancement_error_payload( $integration, $ready, $this->manager->client()->site_settings(), $target );
			wp_send_json_error( $error_payload, 409 );
		}
		$term_context = 'taxonomy' === $target->kind() ? $this->collect_context_payload( $target, $post_id, array() ) : array();
		if ( 'taxonomy' === $target->kind() && is_callable( $target->context_callback() ) ) {
			$term_context = array_merge( $term_context, (array) call_user_func( $target->context_callback(), $post_id, $target ) );
		}
		// Review page Enhance Again with a reusable PDF: the saved facts are sent (form b, 1 credit, override included).
		$source_entry    = 'post' === $target->kind() && ! empty( $_POST['review_regenerate'] ) && $this->source_sidebar_available( $target, $post_id ) && null !== IC_AI_Source_Document::entry( $post_id );
		$source_run      = false;
		$source_expected = 0;
		if ( $source_entry && '' === $job_id && isset( $_POST['source_expected_credits'] ) ) {
			$sources    = IC_AI_Source_Document::sources( $post_id );
			$source_run = ! empty( $sources ) && IC_AI_Source_Document::bundle_valid( $target, $post_id, $sources[0] );
		}
		$source_poll = $source_entry && '' !== $job_id;
		if ( $source_run ) {
			$source_expected = absint( wp_unslash( $_POST['source_expected_credits'] ) );
			$result          = $this->source_enhancement( $target, $post_id, $this->collect_payload( $integration, $post_id, array() ), $this->collect_context_payload( $integration, $post_id, array() ), '', '', array(), false, array(), 'enhance', $source_expected );
		} elseif ( $source_poll ) {
			$result = $this->manager->client()->request_enhancement( $target, array(), array(), $job_id );
		} else {
			$result = 'taxonomy' === $target->kind() ? $this->manager->client()->request_enhancement( $target, $this->collect_target_term_payload( $target, $post_id ), $term_context, $job_id ) : $this->request_preview_for_post( $post_id, $integration, $job_id );
		}
		if ( ( $source_run || $source_poll ) && ! is_wp_error( $result ) ) {
			$this->store_source_result( $target, $post_id, $result, array(), true );
			unset( $result['source'] );
			$this->save_preview_response( $post_id, $integration, $result );
		}
		if ( 'taxonomy' === $target->kind() && ! is_wp_error( $result ) ) {
			$this->save_target_preview( $target, $post_id, $result );
		}
		if ( is_wp_error( $result ) ) {
			$this->maybe_send_source_request_error( $target, $post_id, $result, $source_run, $source_poll, $source_expected );
			$error_payload = $this->enhancement_error_payload( $integration, $result, $this->manager->client()->site_settings(), $target );
			$status        = ! empty( $error_payload['queueable'] ) ? 429 : ( ! empty( $error_payload['license_flow'] ) ? 409 : 400 );
			wp_send_json_error( $error_payload, $status );
		}

		$review_count = $this->saved_preview_count( $target );

		wp_send_json_success(
			array(
				'post_id'      => $post_id,
				'review_count' => $review_count,
				'review_label' => $this->build_review_action_label( $review_count ),
				'status'       => __( 'Suggestion ready', 'ecommerce-product-catalog' ),
			)
		);
	}

	/**
	 * Skips one saved draft for the current review session.
	 *
	 * @return void
	 */
	public function ajax_skip_review_post() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target = $this->request_target();
		$this->reject_locked_review_action( $target );
		$post_id     = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() || ! $this->request_target_object( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}

		$this->add_review_skip( 'taxonomy' === $target->kind() ? $target->key() : $target->post_type(), $post_id );
		$pending_count = 'taxonomy' === $target->kind()
			? count( $this->queued_taxonomy_review_ids( $target, $this->review_skipped_ids( $target->key() ) ) )
			: $this->pending_review_count( $integration->post_type() );

		wp_send_json_success(
			array(
				'post_id'       => $post_id,
				'review_count'  => $this->saved_preview_count( $target ),
				'pending_count' => $pending_count,
				'next_url'      => $this->review_page_url( $integration, $target ),
			)
		);
	}

	/**
	 * Persists one per-user apply-field checkbox preference.
	 *
	 * @return void
	 */
	public function ajax_save_apply_field_preference() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target      = $this->request_target();
		$field_key   = isset( $_POST['field_key'] ) ? sanitize_text_field( wp_unslash( $_POST['field_key'] ) ) : '';
		$enabled     = ! empty( $_POST['enabled'] ) ? 1 : 0;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $integration ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $target || ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to save AI review preferences.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( '' === $field_key || empty( $this->preview_field_definition( $target, $field_key ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown suggestion field.', 'ecommerce-product-catalog' ) ), 400 );
		}

		$preferences                       = $this->apply_field_preferences( $target->key() );
		$preferences[ $field_key ]         = $enabled;
		$all_preferences                   = get_user_meta( get_current_user_id(), 'ic_ai_apply_fields', true );
		$all_preferences                   = is_array( $all_preferences ) ? $all_preferences : array();
		$all_preferences[ $target->key() ] = $preferences;
		update_user_meta( get_current_user_id(), 'ic_ai_apply_fields', $all_preferences );

		wp_send_json_success(
			array(
				'field_key' => $field_key,
				'enabled'   => $enabled,
			)
		);
	}

	/**
	 * Applies one saved preview to the product record.
	 *
	 * @return void
	 */
	public function ajax_apply_saved_preview() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target = $this->request_target();
		$this->reject_locked_review_action( $target );
		$post_id         = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$post_type       = $post_id ? get_post_type( $post_id ) : '';
		$integration     = $target instanceof IC_AI_Target ? $target->integration() : false;
		$selected_fields = isset( $_POST['selected_fields'] ) && is_array( $_POST['selected_fields'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['selected_fields'] ) ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw values are normalized per field type before persistence.
		$field_values = isset( $_POST['field_values'] ) && is_array( $_POST['field_values'] ) ? wp_unslash( $_POST['field_values'] ) : array();
		if ( ! $target || ! $integration || ! $this->request_target_object( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! $this->can_edit_target( $target, $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( 'taxonomy' === $target->kind() ) {
			$result = $this->apply_saved_preview_to_term( $target, $post_id, $selected_fields, $field_values );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
			}
			$pending_ids  = $this->queued_taxonomy_review_ids( $target, $this->review_skipped_ids( $target->key() ) );
			$review_count = $this->saved_preview_count( $target );
			wp_send_json_success(
				array(
					'object_id'      => $post_id,
					'target_key'     => $target->key(),
					'enhanced'       => ! empty( $result['enhanced'] ),
					'review_count'   => $review_count,
					'review_label'   => $this->build_review_action_label( $review_count ),
					'pending_count'  => count( $pending_ids ),
					'awaiting_count' => count( $this->awaiting_taxonomy_review_ids( $target ) ),
					'next_url'       => $this->review_page_url( $integration, $target ),
					'message'        => __( 'Suggestions applied.', 'ecommerce-product-catalog' ),
				)
			);
		}

		$source_fields  = isset( $_POST['source_fields'] ) && is_array( $_POST['source_fields'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', wp_unslash( $_POST['source_fields'] ) ), 'strlen' ) ) : array();
		$source_choices = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys are sanitized and values are reduced to option indexes below.
		foreach ( isset( $_POST['source_choices'] ) && is_array( $_POST['source_choices'] ) ? wp_unslash( $_POST['source_choices'] ) : array() as $choice_key => $choice_index ) {
			if ( is_scalar( $choice_index ) && preg_match( '/^[0-9]+$/', (string) $choice_index ) ) {
				$source_choices[ sanitize_text_field( (string) $choice_key ) ] = absint( $choice_index );
			}
		}
		$result = $this->apply_review_item(
			IC_AI_Review_Item::from_post_draft( $post_id ),
			array(
				'integration'    => $integration,
				'fields'         => $selected_fields,
				'values'         => $field_values,
				'source_fields'  => $source_fields,
				'source_choices' => $source_choices,
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$review_count = $this->saved_preview_count( $target );
		$response     = array(
			'post_id'      => $post_id,
			'enhanced'     => ! empty( $result['enhanced'] ),
			'review_count' => $review_count,
			'review_label' => $this->build_review_action_label( $review_count ),
			'message'      => __( 'Suggestions applied.', 'ecommerce-product-catalog' ),
		);
		if ( ! empty( $result['skipped'] ) ) {
			$skipped             = array_values( array_map( 'strval', $result['skipped'] ) );
			$response['message'] = sprintf(
				/* translators: %s: field labels, for example "Width" or "Width and Height". */
				_n( "Suggestions applied. %s wasn't changed: it was edited after the suggestion was made.", "Suggestions applied. %s weren't changed: they were edited after the suggestion was made.", count( $skipped ), 'ecommerce-product-catalog' ),
				$this->source_list( $skipped )
			);
			$response['skipped'] = $skipped;
			if ( ! empty( $result['skipped_keys'] ) ) {
				// Field keys of the skipped PDF values, for the feedback event.
				$response['skipped_keys'] = array_values( array_map( 'strval', $result['skipped_keys'] ) );
			}
		}

		wp_send_json_success( $response );
	}

	/**
	 * Starts one shared list enhance task.
	 *
	 * @return void
	 */
	public function ajax_start_list_task() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target_key = isset( $_POST['target_key'] ) ? sanitize_text_field( wp_unslash( $_POST['target_key'] ) ) : '';
		$target     = $target_key ? $this->manager->target( $target_key ) : false;
		$scope      = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'query';
		$post_ids   = isset( $_POST['post_ids'] ) && is_array( $_POST['post_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['post_ids'] ) ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw query string is preserved here and sanitized per parameter after parse_str() when building query scope.
		$query       = isset( $_POST['query'] ) ? (string) wp_unslash( $_POST['query'] ) : '';
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		// Bulk enhance always overrides existing AI drafts regardless of scope.
		$force = true;
		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ( ! $target || ! $this->can_edit_target( $target, $post_ids ? $post_ids[0] : 0 ) ) && 'selected' === $scope ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
		}
		$ready = $this->manager->client()->bulk_readiness( $target );
		if ( is_wp_error( $ready ) ) {
			$payload         = $this->enhancement_error_payload( $integration, $ready, $this->manager->client()->site_settings(), $target );
			$payload['code'] = $ready->get_error_code();
			wp_send_json_error( $payload, 409 );
		}

		$use_pdf        = isset( $_POST['use_pdf'] ) && 1 === absint( wp_unslash( $_POST['use_pdf'] ) );
		$expected_total = isset( $_POST['expected_total'] ) ? absint( wp_unslash( $_POST['expected_total'] ) ) : 0;
		$from_task      = isset( $_POST['from_task'] ) ? sanitize_key( wp_unslash( $_POST['from_task'] ) ) : '';
		if ( '' !== $from_task ) {
			// Summary actions: only products of the current user's own finished run.
			$from_state = $this->get_task_state( $from_task );
			$from_state = empty( $from_state ) ? array() : $this->normalize_task_state( $from_state );
			if ( empty( $from_state ) || absint( $from_state['user_id'] ?? 0 ) !== get_current_user_id() || $from_state['target_key'] !== $target->key() ) {
				wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
			}
			$scope    = 'selected';
			$post_ids = array_values( array_intersect( $post_ids, array_map( 'absint', array_keys( $from_state['items'] ) ) ) );
			if ( empty( $post_ids ) ) {
				wp_send_json_error( array( 'message' => __( 'No items matched the AI enhance task.', 'ecommerce-product-catalog' ) ), 400 );
			}
		}
		if ( $use_pdf ) {
			$task = $this->start_list_task(
				$integration,
				$scope,
				$post_ids,
				$force,
				$query,
				'preview',
				$target,
				array(
					'use_pdf'        => 1,
					'expected_total' => $expected_total,
					'from_task'      => $from_task,
				)
			);
		} else {
			$task = $this->start_list_task( $integration, $scope, $post_ids, $force, $query, 'preview', $target );
		}
		if ( is_wp_error( $task ) && 'ic_ai_credit_cost_changed' === $task->get_error_code() ) {
			$data = $task->get_error_data();
			$pdf  = is_array( $data ) && isset( $data['pdf'] ) && is_array( $data['pdf'] ) ? $data['pdf'] : array();
			unset( $pdf['rows'] );
			if ( isset( $pdf['totalOn'] ) ) {
				$pdf['usageLabel'] = $this->credit_usage_text( $pdf['totalOn'] );
			}
			wp_send_json_error(
				array(
					'code'    => 'ic_ai_credit_cost_changed',
					'message' => $this->bulk_pdf_text( 'cost_changed' ),
					'pdf'     => $pdf,
				),
				409
			);
		}
		if ( is_wp_error( $task ) ) {
			wp_send_json_error( array( 'message' => $task->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'task' => $this->task_summary( $task ),
			)
		);
	}

	/**
	 * Starts one server-selected bulk refinement task for saved answers.
	 *
	 * @return void
	 */
	public function ajax_start_refine_task() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target      = $this->request_target();
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Unknown AI integration.', 'ecommerce-product-catalog' ) ), 400 );
		}
		if ( ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( ! empty( $_POST['review_context'] ) ) {
			$this->reject_locked_review_action( $target ); }

		$task = $this->start_list_task( $integration, 'answered', array(), true, '', 'refine', $target );
		if ( is_wp_error( $task ) ) {
			wp_send_json_error( array( 'message' => $task->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'task' => $this->task_summary( $task ),
			)
		);
	}

	/**
	 * Returns the current status for one shared list enhance task.
	 *
	 * @return void
	 */
	public function ajax_resume_accepted_jobs() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$task_id = isset( $_POST['task_id'] ) ? sanitize_text_field( wp_unslash( $_POST['task_id'] ) ) : '';
		$option  = $this->task_option_name( $task_id );
		$state   = get_option( $option, array() );
		if ( empty( $state ) || ! in_array( (string) ( $state['stop_reason'] ?? '' ), array( 'quota', 'user' ), true ) || empty( $state['pending_jobs'] ) || ( ! empty( $state['user_id'] ) && absint( $state['user_id'] ) !== get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'This task cannot be resumed.', 'ecommerce-product-catalog' ) ), 400 ); }
		$target = $this->normalize_review_target( $state['target_key'] ?? '' );
		if ( ! $target || ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot resume this task.', 'ecommerce-product-catalog' ) ), 403 ); }
		$state['status']         = 'stopping';
		$state['poll_only']      = true;
		$state['drain_deadline'] = 0;
		delete_option( 'ic_ai_list_task_stop_' . $task_id );
		update_option( $option, $state, false );
		wp_schedule_single_event( time(), self::LIST_TASK_HOOK, array( $task_id ) );
		wp_send_json_success( array( 'task_id' => $task_id ) );
	}

	/**
	 * Returns the current list task state.
	 *
	 * @return void
	 */
	public function ajax_list_task_status() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$task_id = isset( $_POST['task_id'] ) ? sanitize_key( wp_unslash( $_POST['task_id'] ) ) : '';
		$state   = $task_id ? $this->get_task_state( $task_id ) : array();
		if ( empty( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'AI task not found.', 'ecommerce-product-catalog' ) ), 404 );
		}
		$marker = get_option( 'ic_ai_list_task_stop_' . $task_id, array() );
		if ( is_array( $marker ) && ! empty( $marker['requested_at'] ) && ! in_array( $state['status'], array( 'stopped', 'completed', 'failed' ), true ) && 'quota' !== $state['stop_reason'] ) {
			$state['status']            = 'stopping';
			$state['stop_reason']       = 'user';
			$state['poll_only']         = true;
			$state['submit_not_before'] = 0;
			$state['stop_requested_at'] = sanitize_text_field( $marker['requested_at'] );
			$state['stop_requested_by'] = absint( $marker['requested_by'] ?? 0 );
			if ( empty( $state['drain_deadline'] ) ) {
				$state['drain_deadline'] = time() + HOUR_IN_SECONDS; }
			$this->save_task_state( $state );
			$this->schedule_task_event( $task_id, 1 );
		}
		$target = $this->normalize_review_target( $state['target_key'] ?? '' );
		if ( ! $target instanceof IC_AI_Target || ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to view this AI task.', 'ecommerce-product-catalog' ) ), 403 );
		}
		if ( ! in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) || ! empty( $state['pending_jobs'] ) ) {
			$delay = ! empty( $state['pending_jobs'] ) ? 5 : max( 1, ! empty( $state['submit_not_before'] ) ? absint( $state['submit_not_before'] ) - time() : 1 );
			$this->schedule_task_event( $task_id, $delay );
		} else {
			$this->clear_task_events( $task_id );
			$this->maybe_release_target_active_task( $state );
		}

		wp_send_json_success(
			array(
				'task' => $this->task_summary( $state ),
			)
		);
	}

	/**
	 * Processes one shared list enhance task batch.
	 *
	 * @param string $task_id Task ID.
	 *
	 * @return void
	 */
	public function process_list_task( $task_id ) {
		$task_id = sanitize_key( (string) $task_id );
		if ( '' === $task_id ) {
			return;
		}
		if ( function_exists( 'ic_ai_stats_scope' ) ) {
			ic_ai_stats_scope( 'bulk' ); }

		$state = $this->get_task_state( $task_id );
		if ( empty( $state ) ) {
			return;
		}
		$state = $this->normalize_task_state( $state );
		if ( empty( $state['poll_only'] ) && 'quota' === $state['stop_reason'] && ! empty( $state['drain_deadline'] ) && time() >= absint( $state['drain_deadline'] ) ) {
			if ( ! empty( $state['pending_jobs'] ) ) {
				$state['poll_only'] = true;
				$state['status']    = 'stopping';
				$this->save_task_state( $state );
				$this->schedule_task_event( $task_id, 5 );
				return;
			}
			$state['status']                  = 'failed';
			$state['terminal_code']           = 'ic_ai_quota_blocked';
			$state['last_error_action_label'] = __( 'Continue checking accepted jobs', 'ecommerce-product-catalog' );
			$state['updated_at']              = gmdate( 'c' );
			$this->maybe_write_list_summary( $state );
			$this->save_task_state( $state );
			$this->clear_task_events( $task_id );
			$this->maybe_release_target_active_task( $state );
			return;
		}

		if ( get_transient( $this->task_lock_name( $task_id ) ) ) {
			$this->schedule_task_retry( $task_id, $state );

			return;
		}

		$lock_token = wp_generate_password( 12, false, false );
		set_transient( $this->task_lock_name( $task_id ), $lock_token, MINUTE_IN_SECONDS * 5 );
		$target      = ! empty( $state['target_key'] ) ? $this->manager->target( $state['target_key'] ) : false;
		$integration = $target instanceof IC_AI_Target ? $target->integration() : false;
		$stop_marker = get_option( 'ic_ai_list_task_stop_' . $task_id, array() );
		if ( is_array( $stop_marker ) && ! empty( $stop_marker['requested_at'] ) && 'quota' !== $state['stop_reason'] ) {
			$state['stop_reason']       = 'user';
			$state['stop_requested_at'] = sanitize_text_field( $stop_marker['requested_at'] );
			$state['stop_requested_by'] = absint( $stop_marker['requested_by'] ?? 0 );
			$state['poll_only']         = true;
			$state['status']            = 'stopping';
			if ( empty( $state['drain_deadline'] ) ) {
				$state['drain_deadline'] = time() + absint( apply_filters( 'ic_ai_bulk_drain_timeout', HOUR_IN_SECONDS, $target, $state ) );
			}
			$this->save_task_state( $state );
		}
		if ( 'user' === $state['stop_reason'] && ! empty( $state['drain_deadline'] ) && time() >= absint( $state['drain_deadline'] ) ) {
			if ( ! empty( $state['pending_jobs'] ) ) {
				$this->schedule_task_event( $task_id, 5 );
				delete_transient( $this->task_lock_name( $task_id ) );
				return;
			}
			$state['status']                  = 'stopped';
			$state['poll_only']               = true;
			$state['last_error_action_label'] = __( 'Continue checking accepted jobs', 'ecommerce-product-catalog' );
			$this->maybe_write_list_summary( $state );
			$this->save_task_state( $state );
			$this->clear_task_events( $task_id );
			$this->maybe_release_target_active_task( $state );
			delete_transient( $this->task_lock_name( $task_id ) );
			return;
		}

		if ( ! $target || ! $integration || ! $target->list_enhance_enabled() ) {
			$state['status']     = 'failed';
			$state['last_error'] = __( 'AI target is no longer available.', 'ecommerce-product-catalog' );
			$this->save_task_state( $state );
			$this->clear_task_events( $task_id );
			delete_transient( $this->task_lock_name( $task_id ) );
			return;
		}
		if ( ! $integration ) {
			$state['status']     = 'failed';
			$state['last_error'] = __( 'AI integration is no longer available.', 'ecommerce-product-catalog' );
			$this->save_task_state( $state );
			$this->clear_task_events( $task_id );
			delete_transient( $this->task_lock_name( $task_id ) );

			return;
		}

		$batch_total = $this->list_task_batch_total( $state, $integration );
		if ( absint( $state['submittable_batch_total'] ) !== $batch_total ) {
			$state['submittable_batch_total'] = $batch_total;
		}
		$started_at         = $this->task_clock();
		$time_budget        = $this->task_time_budget();
		$pending_cap        = $this->task_pending_cap();
		$retry_delay        = 0;
		$pending_poll_delay = 0;
		$refused            = false;
		$calls_made         = 0;
		$bulk_check         = 'check' === $state['operation'] ? $this->manager->bulk_check() : null;

		// Phase 1: poll previously submitted jobs, oldest first (submission order).
		foreach ( $state['pending_jobs'] as $object_id => $job_id ) {
			$object_id = absint( $object_id );
			if ( 'refine' === $state['operation'] && ! $this->refine_task_snapshot_is_current( $object_id, 'taxonomy' === $target->kind() ? $target : $integration, $state ) ) {
				$this->skip_source_item( $state, $object_id );
				$state['skipped']                 = absint( $state['skipped'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				unset( $state['pending_jobs'][ $object_id ] );
				continue;
			}
			if ( $calls_made > 0 && ( $this->task_clock() - $started_at ) >= $time_budget ) {
				break;
			}
			if ( null !== $bulk_check ) {
				$step = $bulk_check->poll_item( $state, $object_id, $job_id, $target );
				++$calls_made;
				if ( ! $this->task_lock_kept( $task_id, $lock_token ) ) {
					return;
				}
				if ( 'pending' === $step['flow'] ) {
					$pending_poll_delay = $pending_poll_delay ? min( $pending_poll_delay, $step['retry'] ) : $step['retry'];
				} else {
					unset( $state['pending_jobs'][ $object_id ] );
				}
				continue;
			}
			if ( ! empty( $state['poll_only'] ) && '' === $job_id ) {
				continue; }
			$source_item = 'taxonomy' !== $target->kind() && isset( $state['items'][ $object_id ] );
			$gone        = 'taxonomy' === $target->kind() ? ! $this->request_target_object( $target, $object_id ) : get_post_type( $object_id ) !== $integration->post_type();
			if ( $gone ) {
				// Deleted (or moved) while its job was pending, ticked or not, product or category:
				// collect the job's answer, write nothing, and let the next product with the same PDF go on.
				$result = $this->poll_skipped_source_job( $object_id, $target, $state, $job_id, $batch_total );
				++$calls_made;
				if ( is_wp_error( $result ) && $this->is_queueable_error( $result ) && '' !== $this->queueable_job_id( $result ) ) {
					$job_retry_delay    = $this->queueable_poll_after( $result );
					$pending_poll_delay = $pending_poll_delay ? min( $pending_poll_delay, $job_retry_delay ) : $job_retry_delay;
					continue;
				}
				$this->skip_source_item( $state, $object_id, $result );
				$state['skipped']   = absint( $state['skipped'] ) + 1;
				$state['processed'] = absint( $state['processed'] ) + 1;
				unset( $state['pending_jobs'][ $object_id ] );
				continue;
			}
			if ( $source_item && in_array( $state['items'][ $object_id ]['b'], array( 'saved', 'read' ), true ) ) {
				$result = $this->request_source_item( $object_id, $target, $state, $job_id, $batch_total, $task_id );
			} else {
				$result = 'taxonomy' === $target->kind() ? $this->request_task_term( $object_id, $target, $state, $job_id, $batch_total ) : $this->request_task_post( $object_id, $integration, $state, $job_id, $batch_total );
			}
			++$calls_made;
			if ( $source_item && 'waiting' === $this->apply_source_item_result( $state, $object_id, $result, true ) ) {
				$state['waiting']   = absint( $state['waiting'] ) + 1;
				$state['processed'] = absint( $state['processed'] ) + 1;
				unset( $state['pending_jobs'][ $object_id ] );
				continue;
			}
			if ( $this->is_refine_changed_error( $result ) ) {
				$this->skip_source_item( $state, $object_id );
				$state['skipped']                 = absint( $state['skipped'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				unset( $state['pending_jobs'][ $object_id ] );
				continue;
			}
			if ( is_wp_error( $result ) && $this->is_queueable_error( $result ) ) {
				$job_id = $this->queueable_job_id( $result );
				if ( '' !== $job_id ) {
					$state['pending_jobs'][ $object_id ] = $job_id;
					$state['last_error']                 = '';
					$state['last_error_action_url']      = '';
					$state['last_error_action_label']    = '';
				}
				$job_retry_delay    = $this->queueable_poll_after( $result );
				$pending_poll_delay = $pending_poll_delay ? min( $pending_poll_delay, $job_retry_delay ) : $job_retry_delay;
				continue;
			}
			if ( is_wp_error( $result ) ) {
				$state['failed']                  = absint( $state['failed'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['last_error']              = $result->get_error_message();
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
			} else {
				if ( 'refine' === $state['operation'] ) {
					$state['refined'] = absint( $state['refined'] ) + 1;
				} else {
					$state['previewed'] = absint( $state['previewed'] ) + 1;
				}
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
			}
			unset( $state['pending_jobs'][ $object_id ] );
		}

		// Phase 2: submit new posts one by one until the service refuses to queue more.
		$ids = ! empty( $state['ids'] ) && is_array( $state['ids'] ) ? array_map( 'absint', $state['ids'] ) : array();
		if ( ! empty( $state['submit_not_before'] ) && time() < absint( $state['submit_not_before'] ) ) {
			$retry_delay = max( 1, absint( $state['submit_not_before'] ) - time() );
		} elseif ( ! empty( $state['submit_not_before'] ) ) {
			$state['submit_not_before'] = 0;
		}
		if ( ! empty( $state['submit_not_before'] ) && time() < absint( $state['submit_not_before'] ) ) {
			$refused = true;
		}
		while ( ! $refused && ! $state['poll_only'] && ! in_array( $state['stop_reason'], array( 'quota', 'unavailable' ), true ) && absint( $state['index'] ) < absint( $state['total'] ) ) {
			if ( $pending_cap && count( $state['pending_jobs'] ) >= $pending_cap ) {
				break;
			}
			$index   = absint( $state['index'] );
			$post_id = ! empty( $ids[ $index ] ) ? absint( $ids[ $index ] ) : 0;

			if ( ! $post_id || ( 'taxonomy' === $target->kind() ? ! $this->request_target_object( $target, $post_id ) : get_post_type( $post_id ) !== $integration->post_type() ) ) {
				$this->skip_source_item( $state, $post_id );
				$state['skipped']   = absint( $state['skipped'] ) + 1;
				$state['processed'] = absint( $state['processed'] ) + 1;
				$state['index']     = $index + 1;
				continue;
			}
			if ( 'refine' === $state['operation'] && ! $this->refine_task_snapshot_is_current( $post_id, 'taxonomy' === $target->kind() ? $target : $integration, $state ) ) {
				$this->skip_source_item( $state, $post_id );
				$state['skipped']                 = absint( $state['skipped'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['index']                   = $index + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				continue;
			}
			if ( 'preview' === $state['operation'] && empty( $state['force'] ) && $this->is_currently_enhanced( $post_id, $integration ) ) {
				$this->skip_source_item( $state, $post_id );
				$state['skipped']   = absint( $state['skipped'] ) + 1;
				$state['processed'] = absint( $state['processed'] ) + 1;
				$state['index']     = $index + 1;
				continue;
			}
			if ( $calls_made > 0 && ( $this->task_clock() - $started_at ) >= $time_budget ) {
				break;
			}

			$stop_marker = get_option( 'ic_ai_list_task_stop_' . $task_id, array() );
			if ( is_array( $stop_marker ) && ! empty( $stop_marker['requested_at'] ) ) {
				$state['stop_reason'] = 'user';
				$state['poll_only']   = true;
				$state['status']      = 'stopping';
				break;
			}
			if ( null !== $bulk_check ) {
				// Bulk check: only the PDF is read; no Enhance request.
				$step = $bulk_check->submit_item( $state, $post_id, $target );
				if ( $step['called'] ) {
					++$calls_made;
					if ( ! $this->task_lock_kept( $task_id, $lock_token ) ) {
						return;
					}
				}
				if ( in_array( $step['flow'], array( 'next', 'pending' ), true ) ) {
					$state['index']     = $index + 1;
					$pending_poll_delay = 'pending' === $step['flow'] ? ( $pending_poll_delay ? min( $pending_poll_delay, $step['retry'] ) : $step['retry'] ) : $pending_poll_delay;
					continue;
				}
				if ( in_array( $step['flow'], array( 'quota', 'unavailable' ), true ) ) {
					$state['stop_reason']    = $step['flow'];
					$state['last_error']     = $step['message'];
					$state['drain_deadline'] = $state['drain_deadline'] ? $state['drain_deadline'] : time() + max( 1, absint( apply_filters( 'ic_ai_bulk_drain_timeout', HOUR_IN_SECONDS, $target, $state ) ) );
					break;
				}
				$refused     = true;
				$retry_delay = max( 1, $step['retry'] );
				break;
			}
			$source_item = 'taxonomy' !== $target->kind() && isset( $state['items'][ $post_id ] );
			$with_pdf    = $source_item && in_array( $state['items'][ $post_id ]['b'], array( 'saved', 'read' ), true );
			if ( $with_pdf && ! user_can( absint( $state['user_id'] ), 'edit_post', $post_id ) ) {
				$state['items'][ $post_id ]['s'] = 'k';
				$state['items'][ $post_id ]['e'] = 'forbidden';
				$this->release_reading( $state, $post_id );
				$state['skipped']   = absint( $state['skipped'] ) + 1;
				$state['processed'] = absint( $state['processed'] ) + 1;
				$state['index']     = $index + 1;
				continue;
			}
			if ( $with_pdf && $this->group_reading_pending( $state, $post_id ) ) {
				// The same PDF is being read for another product: wait for its facts.
				$refused     = true;
				$retry_delay = max( 5, $retry_delay );
				break;
			}
			if ( $with_pdf ) {
				$result = $this->request_source_item( $post_id, $target, $state, '', $batch_total, $task_id );
			} else {
				$result = 'taxonomy' === $target->kind() ? $this->request_task_term( $post_id, $target, $state, '', $batch_total, true, $task_id ) : $this->request_task_post( $post_id, $integration, $state, '', $batch_total, true, $task_id );
			}
			++$calls_made;
			$stop_marker = get_option( 'ic_ai_list_task_stop_' . $task_id, array() );
			if ( is_array( $stop_marker ) && ! empty( $stop_marker['requested_at'] ) && 'quota' !== $state['stop_reason'] ) {
				$state['stop_reason'] = 'user';
				$state['poll_only']   = true;
				$state['status']      = 'stopping';
			}
			if ( $source_item ) {
				$outcome = $this->apply_source_item_result( $state, $post_id, $result, false );
				if ( 'waiting' === $outcome ) {
					$state['waiting']   = absint( $state['waiting'] ) + 1;
					$state['processed'] = absint( $state['processed'] ) + 1;
					$state['index']     = $index + 1;
					continue;
				}
				if ( 'quota' === $outcome && ! $this->is_quota_blocked_error( $result ) ) {
					$result = new WP_Error( 'ic_ai_quota_blocked', $result->get_error_message(), array( 'status' => 402 ) );
				}
			}
			if ( $this->is_refine_changed_error( $result ) ) {
				$this->skip_source_item( $state, $post_id );
				$state['skipped']                 = absint( $state['skipped'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['index']                   = $index + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				continue;
			}
			if ( is_wp_error( $result ) && $this->is_queueable_error( $result ) ) {
				$job_id = $this->queueable_job_id( $result );
				if ( '' !== $job_id ) {
					// Accepted and queued remotely: keep filling the service queue.
					$state['pending_jobs'][ $post_id ] = $job_id;
					$state['index']                    = $index + 1;
					$state['last_error']               = '';
					$state['last_error_action_url']    = '';
					$state['last_error_action_label']  = '';
					$state['submit_not_before']        = 0;
					$state['notice']                   = '';
					$state['notice_code']              = '';
					$state['notice_action_url']        = '';
					$state['notice_action_label']      = '';
					$job_poll                          = $this->queueable_poll_after( $result );
					$pending_poll_delay                = $pending_poll_delay ? min( $pending_poll_delay, $job_poll ) : $job_poll;
					continue;
				}
				// Refused (queue full, request window or scheduler busy): retry this post later.
				$refused                          = true;
				$retry_delay                      = $this->queueable_retry_after( $result );
				$body                             = $this->queueable_error_body( $result );
				$state['submit_not_before']       = time() + $retry_delay;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				$state['notice']                  = '';
				$state['notice_code']             = '';
				if ( 'window_rate' === sanitize_key( $body['limit_kind'] ?? '' ) ) {
					$limit                        = absint( $body['request_limit'] ?? 0 );
					$window                       = absint( $body['request_window_minutes'] ?? 0 );
					$state['notice_code']         = 'window_rate';
					$queueable_action             = $this->queueable_window_rate_actions( $integration, $body, $this->manager->client()->site_settings() );
					$state['notice_action_url']   = $queueable_action['upgrade_url'] ?? '';
					$state['notice_action_label'] = $queueable_action['upgrade_label'] ?? '';
					if ( $state['notice_action_url'] && $limit > 0 && $window > 0 ) {
						/* translators: %d: request count. */
						$request_text = sprintf( _n( '%d request', '%d requests', $limit, 'ecommerce-product-catalog' ), $limit );
						/* translators: %d: window length in minutes. */
						$window_text = sprintf( _n( '%d minute', '%d minutes', $window, 'ecommerce-product-catalog' ), $window );
						/* translators: %d: window length in minutes. */
						$window_duration = sprintf( _n( '%d-minute', '%d-minute', $window, 'ecommerce-product-catalog' ), $window );
						/* translators: 1: request count, 2: window length, 3: window duration. */
						$state['notice'] = sprintf( __( 'Current AI request window: %1$s every %2$s. Accepted items continue processing; new submissions resume automatically when the %3$s window resets.', 'ecommerce-product-catalog' ), $request_text, $window_text, $window_duration );
					} else {
						$state['notice_action_url']   = '';
						$state['notice_action_label'] = '';
					}
				}
				break;
			}
			if ( is_wp_error( $result ) && $this->is_quota_blocked_error( $result ) ) {
				// Out of quota: stop submitting and drain the already queued jobs.
				$state['stop_reason'] = 'quota';
				if ( empty( $state['drain_deadline'] ) ) {
					$drain_target            = $this->normalize_review_target( $state['target_key'] );
					$timeout                 = absint( apply_filters( 'ic_ai_bulk_drain_timeout', HOUR_IN_SECONDS, $drain_target, $state ) );
					$state['drain_deadline'] = time() + max( 1, $timeout );
				}
				$state['terminal_code']           = 'ic_ai_quota_blocked';
				$state['last_error']              = $result->get_error_message();
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
				break;
			}
			if ( is_wp_error( $result ) ) {
				$state['failed']                  = absint( $state['failed'] ) + 1;
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['index']                   = $index + 1;
				$state['last_error']              = $result->get_error_message();
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
			} else {
				if ( 'refine' === $state['operation'] ) {
					$state['refined'] = absint( $state['refined'] ) + 1;
				} else {
					$state['previewed'] = absint( $state['previewed'] ) + 1;
				}
				$state['processed']               = absint( $state['processed'] ) + 1;
				$state['index']                   = $index + 1;
				$state['last_error']              = '';
				$state['last_error_action_url']   = '';
				$state['last_error_action_label'] = '';
			}
		}

		// Phase 3: completion or reschedule.
		$submissions_done = absint( $state['index'] ) >= absint( $state['total'] ) || in_array( $state['stop_reason'], array( 'quota', 'user', 'unavailable' ), true );
		// A check run counts its results when it finishes; a tick without time left leaves that to the next tick.
		$finish_later = null !== $bulk_check && $submissions_done && empty( $state['pending_jobs'] ) && $calls_made > 0 && ( $this->task_clock() - $started_at ) >= $time_budget;
		if ( $finish_later ) {
			$state['status'] = 'user' === $state['stop_reason'] ? 'stopping' : 'running';
			$this->schedule_task_event( $task_id, 1 );
		} elseif ( $submissions_done && empty( $state['pending_jobs'] ) ) {
			$state['status']        = in_array( $state['stop_reason'], array( 'quota', 'unavailable' ), true ) ? 'failed' : ( 'user' === $state['stop_reason'] ? 'stopped' : 'completed' );
			$state['terminal_code'] = 'quota' === $state['stop_reason'] ? 'ic_ai_quota_blocked' : ( 'unavailable' === $state['stop_reason'] ? 'ic_ai_check_unavailable' : '' );
			$this->maybe_write_list_summary( $state );
			$this->maybe_release_target_active_task( $state );
			$this->clear_task_events( $task_id );
			if ( 'user' === $state['stop_reason'] ) {
				delete_option( 'ic_ai_list_task_stop_' . $task_id );
			}
		} else {
			$state['status'] = 'user' === $state['stop_reason'] ? 'stopping' : 'running';
			$this->schedule_task_retry( $task_id, $state, $pending_poll_delay ? $pending_poll_delay : $retry_delay, $refused );
		}

		$state['updated_at'] = gmdate( 'c' );
		$this->save_task_state( $state );
		if ( null === $bulk_check || get_transient( $this->task_lock_name( $task_id ) ) === $lock_token ) {
			delete_transient( $this->task_lock_name( $task_id ) );
		}
		if ( in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) && class_exists( 'IC_AI_List_Task_Cleanup', false ) ) {
			IC_AI_List_Task_Cleanup::maybe_run();
		}
	}

	/**
	 * Whether this tick still holds the task lock (refreshed when it does).
	 *
	 * @param string $task_id Task ID.
	 * @param string $token   This tick's lock token.
	 * @return bool
	 */
	private function task_lock_kept( $task_id, $token ) {
		if ( get_transient( $this->task_lock_name( $task_id ) ) !== $token ) {
			return false;
		}
		set_transient( $this->task_lock_name( $task_id ), $token, MINUTE_IN_SECONDS * 5 );
		return true;
	}

	/**
	 * Starts one shared list enhance task.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param string            $scope       Task scope.
	 * @param array             $post_ids    Selected post IDs.
	 * @param bool              $force       Whether to force enhancement.
	 * @param string            $query       Current list query.
	 * @param string            $operation   Task operation: preview or refine.
	 * @param IC_AI_Target|null $target      Optional target.
	 * @param array             $source      Optional PDF options {use_pdf, expected_total, from_task}.
	 *
	 * @return array|WP_Error
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function start_list_task( $integration, $scope, $post_ids, $force, $query, $operation = 'preview', $target = null, $source = array() ) {
		$target      = $target instanceof IC_AI_Target ? $target : $integration->target( 'post' );
		$user_id     = get_current_user_id();
		$target_key  = $target ? $target->key() : $integration->post_type();
		$active_name = $this->target_active_task_option_name( $target_key );
		$active_task = $this->resolve_target_active_task( $target_key );
		if ( ! empty( $active_task ) ) {
			return $active_task;
		}

		$operation = in_array( sanitize_key( (string) $operation ), array( 'refine', 'check' ), true ) ? sanitize_key( (string) $operation ) : 'preview';
		if ( 'refine' === $operation ) {
			$scope_ids = ( $target instanceof IC_AI_Target && 'taxonomy' === $target->kind() ) ? $this->awaiting_taxonomy_review_ids( $target ) : $this->awaiting_refine_post_ids( $integration->post_type() );
		} elseif ( $target && 'taxonomy' === $target->kind() ) {
			$scope_ids = 'selected' === $scope ? $this->selected_scope_term_ids( $target, $post_ids ) : $this->query_scope_term_ids( $target, $query );
		} else {
			$scope_ids = 'selected' === $scope ? $this->selected_scope_post_ids( $integration, $post_ids ) : $this->query_scope_post_ids( $integration, $query );
		}
		if ( empty( $scope_ids ) ) {
			$message = 'refine' === $operation ? __( 'No saved answers are ready to refine.', 'ecommerce-product-catalog' ) : __( 'No items matched the AI enhance task.', 'ecommerce-product-catalog' );

			return new WP_Error( 'ic_ai_no_items', $message );
		}
		$refine_snapshots = array();
		if ( 'refine' === $operation ) {
			foreach ( $scope_ids as $scope_post_id ) {
				$signature = $this->refine_saved_signature( $scope_post_id, $target );
				if ( '' !== $signature ) {
					$refine_snapshots[ absint( $scope_post_id ) ] = $signature;
				}
			}
			$scope_ids = array_values( array_map( 'absint', array_keys( $refine_snapshots ) ) );
			if ( empty( $scope_ids ) ) {
				return new WP_Error( 'ic_ai_no_items', __( 'No saved answers are ready to refine.', 'ecommerce-product-catalog' ) );
			}
		}

		$check = array();
		if ( 'check' === $operation ) {
			// Bulk check: only the PDFs to read first; the bulk check builds the items.
			$check = null !== $this->manager->bulk_check() ? $this->manager->bulk_check()->task_items( $target, $scope_ids, $user_id, $source ) : new WP_Error( 'ic_ai_no_items', __( 'No items matched the AI enhance task.', 'ecommerce-product-catalog' ) );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$scope_ids = $check['ids'];
		}
		$pdf = array();
		if ( ! empty( $source['use_pdf'] ) && 'preview' === $operation && $this->bulk_pdf_available( $target ) ) {
			$pdf = $this->bulk_pdf_task_items( $target, $scope_ids, $user_id, $source );
			if ( is_wp_error( $pdf ) ) {
				return $pdf;
			}
			if ( ! empty( $pdf ) ) {
				$scope_ids = $pdf['ids'];
			}
		}

		$task_id = 'icai' . strtolower( wp_generate_password( 12, false, false ) );
		$state   = array(
			'id'                      => $task_id,
			'target_key'              => $target ? $target->key() : 'post:' . $integration->post_type(),
			'post_type'               => $integration->post_type(),
			'user_id'                 => $user_id,
			'operation'               => $operation,
			'scope'                   => 'refine' === $operation ? 'answered' : ( 'selected' === $scope ? 'selected' : 'query' ),
			'force'                   => $force ? 1 : 0,
			'status'                  => 'queued',
			'ids'                     => array_values( array_map( 'absint', $scope_ids ) ),
			'index'                   => 0,
			'total'                   => count( $scope_ids ),
			'processed'               => 0,
			'previewed'               => 0,
			'refined'                 => 0,
			'skipped'                 => 0,
			'failed'                  => 0,
			'last_error'              => '',
			'last_error_action_url'   => '',
			'last_error_action_label' => '',
			'pending_jobs'            => array(),
			'drain_deadline'          => 0,
			'terminal_code'           => '',
			'refine_snapshots'        => $refine_snapshots,
			'submittable_batch_total' => 0,
			'poll_only'               => false,
			'submit_not_before'       => 0,
			'notice'                  => '',
			'notice_code'             => '',
			'notice_action_url'       => '',
			'notice_action_label'     => '',
			'stop_reason'             => '',
			'created_at'              => gmdate( 'c' ),
			'updated_at'              => gmdate( 'c' ),
		);
		if ( ! empty( $pdf ) ) {
			$state['source_mode']     = 'attached';
			$state['confirmed_total'] = $pdf['confirmed'];
			$state['waiting']         = 0;
			$state['items']           = $pdf['items'];
		}
		if ( ! empty( $check ) ) {
			$state['force']           = 1;
			$state['source_mode']     = 'check';
			$state['confirmed_total'] = $check['confirmed'];
			$state['waiting']         = 0;
			$state['items']           = $check['items'];
			$state['check']           = $check['check'];
		}

		$this->save_task_state( $state );
		delete_option( $this->list_summary_option_name( $state['target_key'], $user_id ) );
		if ( ! add_option( $active_name, $task_id, '', false ) ) {
			$incumbent = $this->resolve_target_active_task( $target_key );
			if ( empty( $incumbent ) && add_option( $active_name, $task_id, '', false ) ) {
				$incumbent = array();
			} elseif ( ! empty( $incumbent ) ) {
				delete_option( $this->task_option_name( $task_id ) );
				return $incumbent;
			}
			if ( empty( $incumbent ) && get_option( $active_name, '' ) === $task_id ) {
				$this->schedule_task_event( $task_id, 1 );
				return $state;
			}
			delete_option( $this->task_option_name( $task_id ) );
			return new WP_Error( 'ic_ai_task_busy', __( 'Another task is already active for this target.', 'ecommerce-product-catalog' ) );
		}
		$this->schedule_task_event( $task_id, 1 );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}

		return $state;
	}

	/**
	 * Returns the selected-scope post IDs for one integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param array             $post_ids    Submitted post IDs.
	 *
	 * @return int[]
	 */
	private function selected_scope_post_ids( $integration, $post_ids ) {
		$ids = array();

		foreach ( (array) $post_ids as $post_id ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || get_post_type( $post_id ) !== $integration->post_type() || ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$ids[] = $post_id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Normalizes selected taxonomy term IDs for a target.
	 *
	 * @param IC_AI_Target $target   Taxonomy target.
	 * @param array        $term_ids Selected term IDs.
	 *
	 * @return int[]
	 */
	private function selected_scope_term_ids( $target, $term_ids ) {
		$ids = array();
		foreach ( (array) $term_ids as $term_id ) {
			$term_id = absint( $term_id );
			if ( $term_id && $this->can_edit_target( $target, $term_id ) ) {
				$ids[] = $term_id; }
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolves taxonomy term IDs from a list query.
	 *
	 * @param IC_AI_Target $target Taxonomy target.
	 * @param string       $query  Query string.
	 *
	 * @return int[]
	 */
	private function query_scope_term_ids( $target, $query ) {
		$args   = array(
			'taxonomy'   => $target->taxonomy(),
			'hide_empty' => false,
			'fields'     => 'ids',
			'number'     => 0,
		);
		$parsed = array();
		parse_str( (string) $query, $parsed );
		if ( ! empty( $parsed['s'] ) ) {
			$args['search'] = sanitize_text_field( $parsed['s'] ); }
		$terms = get_terms( $args );
		return is_wp_error( $terms ) ? array() : $this->selected_scope_term_ids( $target, $terms );
	}

	/**
	 * Returns the current filtered scope post IDs for one integration.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param string            $query       Raw query string.
	 *
	 * @return int[]
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function query_scope_post_ids( $integration, $query ) {
		$args        = array(
			'post_type'           => $integration->post_type(),
			'post_status'         => array_values( get_post_stati( array( 'show_in_admin_all_list' => true ), 'names' ) ),
			'posts_per_page'      => -1,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'fields'              => 'ids',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
		);
		$raw_args    = array();
		$tax_queries = array();
		$query       = ltrim( (string) $query, '?' );

		if ( '' !== $query ) {
			parse_str( $query, $raw_args );
		}
		if ( ! empty( $raw_args['post_status'] ) ) {
			$args['post_status'] = sanitize_key( (string) $raw_args['post_status'] );
		}
		if ( ! empty( $raw_args['s'] ) && ! is_array( $raw_args['s'] ) ) {
			$args['s'] = sanitize_text_field( wp_unslash( $raw_args['s'] ) );
		}
		if ( ! empty( $raw_args['author'] ) ) {
			$args['author'] = absint( $raw_args['author'] );
		}
		if ( ! empty( $raw_args['m'] ) ) {
			$args['m'] = preg_replace( '/[^0-9]/', '', (string) $raw_args['m'] );
		}
		if ( ! empty( $raw_args['ic_ai_status'] ) ) {
			$meta_query = $this->enhance_status_meta_query( sanitize_key( (string) $raw_args['ic_ai_status'] ) );
			if ( ! empty( $meta_query ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin scope tasks must mirror the visible list-table status filter.
				$args['meta_query'] = $meta_query;
			}
		}

		$post_target = $integration->target( 'post' );
		foreach ( $post_target ? $post_target->field_map() : array() as $field ) {
			if ( empty( $field['type'] ) || 'taxonomy' !== $field['type'] || empty( $field['taxonomy'] ) ) {
				continue;
			}
			$taxonomy = (string) $field['taxonomy'];
			if ( empty( $raw_args[ $taxonomy ] ) || is_array( $raw_args[ $taxonomy ] ) ) {
				continue;
			}

			$tax_query = $this->query_scope_tax_query( $taxonomy, $raw_args[ $taxonomy ] );
			if ( ! empty( $tax_query ) ) {
				$tax_queries[] = $tax_query;
			}
		}

		if ( ! empty( $tax_queries ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Admin scope tasks must mirror the visible list-table taxonomy filters.
			$args['tax_query'] = $tax_queries;
		}
		if ( isset( $raw_args['ic_ai_pdf'] ) && is_string( $raw_args['ic_ai_pdf'] ) && 'unusable' === sanitize_key( $raw_args['ic_ai_pdf'] ) && $this->bulk_pdf_available( $post_target ) ) {
			// The scope equals the visible list filtered to products whose PDF can't be used.
			$unusable         = array_keys( $this->unusable_pdf_ids( $post_target, isset( $raw_args['ic_ai_pdf_task'] ) && is_string( $raw_args['ic_ai_pdf_task'] ) ? $raw_args['ic_ai_pdf_task'] : '' ) );
			$args['post__in'] = empty( $unusable ) ? array( 0 ) : $unusable;
		}

		$post_ids = array_values( array_map( 'absint', get_posts( $args ) ) );
		// Load post rows in batches so the per-item capability check below does not query each post separately.
		foreach ( array_chunk( $post_ids, 500 ) as $post_id_chunk ) {
			_prime_post_caches( $post_id_chunk, false, false );
		}

		return array_values(
			array_filter(
				$post_ids,
				static function ( $post_id ) {
					return $post_id && current_user_can( 'edit_post', $post_id );
				}
			)
		);
	}

	/**
	 * Returns one query-scope taxonomy filter clause from a raw admin query value.
	 *
	 * EPC product-category filters submit slugs, while stock hierarchical list-table
	 * dropdowns for other post types submit term IDs.
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param string $raw_value Raw submitted value.
	 *
	 * @return array
	 */
	private function query_scope_tax_query( $taxonomy, $raw_value ) {
		$taxonomy  = sanitize_key( (string) $taxonomy );
		$raw_value = trim( wp_unslash( (string) $raw_value ) );
		if ( '' === $taxonomy || '' === $raw_value ) {
			return array();
		}

		if ( 0 === strpos( $taxonomy, 'al_product-cat' ) ) {
			return array(
				'taxonomy' => $taxonomy,
				'field'    => 'slug',
				'terms'    => sanitize_title( $raw_value ),
			);
		}
		if ( is_numeric( $raw_value ) ) {
			return array(
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => absint( $raw_value ),
			);
		}

		return array(
			'taxonomy' => $taxonomy,
			'field'    => 'slug',
			'terms'    => sanitize_title( $raw_value ),
		);
	}

	/**
	 * Returns the option name storing one task state.
	 *
	 * @param string $task_id Task ID.
	 *
	 * @return string
	 */
	private function task_option_name( $task_id ) {
		return 'ic_ai_list_task_' . sanitize_key( (string) $task_id );
	}

	/**
	 * Returns the option name storing the active task pointer.
	 *
	 * @param string $post_type Post type.
	 * @param int    $user_id   User ID.
	 *
	 * @return string
	 */
	private function active_task_option_name( $post_type, $user_id ) {
		return 'ic_ai_list_active_' . sanitize_key( (string) $post_type ) . '_' . absint( $user_id );
	}

	/**
	 * Returns the transient name used to lock one task run.
	 *
	 * @param string $task_id Task ID.
	 *
	 * @return string
	 */
	private function task_lock_name( $task_id ) {
		return 'ic_ai_list_task_lock_' . sanitize_key( (string) $task_id );
	}

	/**
	 * Returns one saved task state.
	 *
	 * @param string $task_id Task ID.
	 *
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function get_task_state( $task_id ) {
		$state = get_option( $this->task_option_name( $task_id ), array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Persists one task state.
	 *
	 * @param array $state Task state.
	 *
	 * @return void
	 */
	private function save_task_state( $state ) {
		if ( empty( $state['id'] ) ) {
			return;
		}

		update_option( $this->task_option_name( $state['id'] ), $state, false );
	}

	/**
	 * Clears all scheduled cron events for one task.
	 *
	 * @param string $task_id Task ID.
	 *
	 * @return void
	 */
	private function clear_task_events( $task_id ) {
		$task_id = sanitize_key( (string) $task_id );
		if ( '' === $task_id ) {
			return;
		}

		wp_clear_scheduled_hook( self::LIST_TASK_HOOK, array( $task_id ) );
	}

	/**
	 * Returns the next retry delay for one task, or zero when no retry is needed.
	 *
	 * @param array $state       Task state.
	 * @param int   $retry_delay Suggested retry delay.
	 * @param bool  $refused     Whether the remote service refused new work.
	 *
	 * @return int
	 */
	private function task_retry_delay( $state, $retry_delay = 0, $refused = false ) {
		$state            = $this->normalize_task_state( $state );
		$submissions_done = absint( $state['index'] ) >= absint( $state['total'] ) || 'quota' === $state['stop_reason'];
		if ( in_array( $state['status'], array( 'completed', 'failed' ), true ) || ( $submissions_done && empty( $state['pending_jobs'] ) ) ) {
			return 0;
		}
		if ( $refused ) {
			$deadline_delay = ! empty( $state['submit_not_before'] ) ? max( 1, absint( $state['submit_not_before'] ) - time() ) : 0;
			$poll_delay     = ! empty( $state['pending_jobs'] ) ? max( 1, absint( $retry_delay ) ) : 0;
			if ( $poll_delay && $deadline_delay ) {
				return min( $poll_delay, $deadline_delay ); }
			return max( 1, $deadline_delay ? $deadline_delay : $poll_delay );
		}
		if ( ! empty( $state['pending_jobs'] ) ) {
			return max( 1, $retry_delay ? absint( $retry_delay ) : 5 );
		}

		return 1;
	}

	/**
	 * Schedules or clears the next cron event for one task based on task state.
	 *
	 * @param string $task_id     Task ID.
	 * @param array  $state       Task state.
	 * @param int    $retry_delay Suggested retry delay.
	 * @param bool   $refused     Whether the remote service refused new work.
	 *
	 * @return void
	 */
	private function schedule_task_retry( $task_id, $state, $retry_delay = 0, $refused = false ) {
		$delay = $this->task_retry_delay( $state, $retry_delay, $refused );
		if ( $delay < 1 ) {
			$this->clear_task_events( $task_id );

			return;
		}

		$this->schedule_task_event( $task_id, $delay );
	}

	/**
	 * Schedules the next cron event for one task.
	 *
	 * @param string $task_id     Task ID.
	 * @param int    $delay       Delay in seconds.
	 *
	 * @return void
	 */
	private function schedule_task_event( $task_id, $delay ) {
		$delay      = max( 1, absint( $delay ) );
		$task_id    = sanitize_key( (string) $task_id );
		$target     = time() + $delay;
		$next_event = wp_next_scheduled( self::LIST_TASK_HOOK, array( $task_id ) );
		if ( $next_event ) {
			if ( $next_event <= $target ) {
				return;
			}

			wp_unschedule_event( $next_event, self::LIST_TASK_HOOK, array( $task_id ) );
		}

		wp_schedule_single_event( $target, self::LIST_TASK_HOOK, array( $task_id ) );
	}

	/**
	 * Returns the public task summary used by JS.
	 *
	 * @param array $state Task state.
	 *
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function task_summary( $state ) {
		$state        = $this->normalize_task_state( $state );
		$failed_count = isset( $state['failed'] ) ? absint( $state['failed'] ) : 0;
		$last_error   = ! empty( $state['last_error'] ) ? (string) $state['last_error'] : '';
		$status       = ! empty( $state['status'] ) ? sanitize_key( $state['status'] ) : 'queued';
		if ( get_option( 'ic_ai_list_task_stop_' . ( $state['id'] ?? '' ), false ) && ! in_array( $status, array( 'stopped', 'failed', 'completed' ), true ) ) {
			$status = 'stopping';
		}
		$reload_delay  = $this->task_summary_reload_delay( $status, $failed_count, $last_error );
		$review_target = ! empty( $state['target_key'] ) ? $this->normalize_review_target( $state['target_key'] ) : false;
		$review_count  = $review_target instanceof IC_AI_Target ? $this->saved_preview_count( $review_target ) : 0;

		$summary = array(
			'id'                   => isset( $state['id'] ) ? sanitize_key( $state['id'] ) : '',
			'targetKey'            => ! empty( $state['target_key'] ) ? sanitize_text_field( $state['target_key'] ) : '',
			'postType'             => ! empty( $state['post_type'] ) ? sanitize_key( $state['post_type'] ) : '',
			'operation'            => $state['operation'],
			'status'               => $status,
			'total'                => isset( $state['total'] ) ? absint( $state['total'] ) : 0,
			'processed'            => isset( $state['processed'] ) ? absint( $state['processed'] ) : 0,
			'previewed'            => isset( $state['previewed'] ) ? absint( $state['previewed'] ) : 0,
			'refined'              => isset( $state['refined'] ) ? absint( $state['refined'] ) : 0,
			'skipped'              => isset( $state['skipped'] ) ? absint( $state['skipped'] ) : 0,
			'failed'               => $failed_count,
			'pending'              => ! empty( $state['pending_jobs'] ) && is_array( $state['pending_jobs'] ) ? count( $state['pending_jobs'] ) : 0,
			'drainDeadline'        => ! empty( $state['drain_deadline'] ) ? absint( $state['drain_deadline'] ) : 0,
			'terminalCode'         => ! empty( $state['terminal_code'] ) ? sanitize_key( $state['terminal_code'] ) : '',
			'lastError'            => $last_error,
			'lastErrorActionUrl'   => ! empty( $state['last_error_action_url'] ) ? esc_url_raw( $state['last_error_action_url'] ) : '',
			'lastErrorActionLabel' => ! empty( $state['last_error_action_label'] ) ? sanitize_text_field( (string) $state['last_error_action_label'] ) : '',
			'notice'               => ! empty( $state['notice'] ) ? sanitize_text_field( (string) $state['notice'] ) : '',
			'noticeCode'           => ! empty( $state['notice_code'] ) ? sanitize_key( $state['notice_code'] ) : '',
			'noticeActionUrl'      => ! empty( $state['notice_action_url'] ) ? esc_url_raw( $state['notice_action_url'] ) : '',
			'noticeActionLabel'    => ! empty( $state['notice_action_label'] ) ? sanitize_text_field( (string) $state['notice_action_label'] ) : '',
			'autoReload'           => $reload_delay > 0,
			'reloadDelayMs'        => $reload_delay,
			'stopReason'           => ! empty( $state['stop_reason'] ) ? sanitize_key( $state['stop_reason'] ) : '',
			'remaining'            => max( 0, (int) $state['total'] - (int) $state['processed'] ),
			'reviewCount'          => absint( $review_count ),
			'reviewLabel'          => $this->build_review_action_label( $review_count ),
			'canStop'              => absint( $state['user_id'] ?? 0 ) === get_current_user_id() && ! in_array( $status, array( 'stopped', 'stopping', 'completed', 'failed' ), true ),
			'owner'                => absint( $state['user_id'] ?? 0 ) === get_current_user_id(),
			'sourceMode'           => $state['source_mode'],
		) + $this->task_pdf_run( $state ) + $this->task_pdf_summary( $state, $status );
		// A check run's own keys (they replace the reload keys).
		return 'check' === $state['operation'] && null !== $this->manager->bulk_check() ? array_merge( $summary, $this->manager->bulk_check()->task_fields( $state, $status ) ) : $summary;
	}

	/**
	 * Returns the confirmed cost of a task that uses attached PDFs (state E).
	 *
	 * @param array $state Normalized task state.
	 * @return array {confirmedTotal, confirmedUsageLabel} or an empty array.
	 */
	private function task_pdf_run( array $state ) {
		if ( 'attached' !== $state['source_mode'] ) {
			return array();
		}

		return array(
			'confirmedTotal'      => (int) $state['confirmed_total'],
			'confirmedUsageLabel' => $this->credit_usage_text( $state['confirmed_total'] ),
		);
	}

	/**
	 * Returns the finished-run summary markup of a task that used attached PDFs, for its owner only.
	 *
	 * Other editors polling the status get no summary key (it names products and IDs).
	 *
	 * @param array  $state  Normalized task state.
	 * @param string $status Displayed status.
	 * @return array {pdfSummaryHtml} or an empty array.
	 */
	private function task_pdf_summary( array $state, $status ) {
		if ( 'attached' !== $state['source_mode'] || ! in_array( $status, array( 'stopped', 'failed', 'completed' ), true ) || absint( $state['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return array();
		}

		return array(
			'pdfSummaryHtml' => $this->list_run_summary_html( $state ),
		);
	}

	/**
	 * Returns the stored or saved surrounding batch total for one list task.
	 *
	 * Queue-only list tasks already persist the original scope size in state.
	 * Reuse the cached submit total when present and otherwise fall back to that
	 * saved scope size instead of rescanning posts before the first submit tick.
	 *
	 * @param array             $state       Task state.
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return int
	 */
	private function list_task_batch_total( $state, $integration ) {
		$persisted_total = ! empty( $state['submittable_batch_total'] ) ? absint( $state['submittable_batch_total'] ) : 0;
		if ( $persisted_total > 0 ) {
			return $persisted_total;
		}

		$ids               = ! empty( $state['ids'] ) && is_array( $state['ids'] ) ? array_map( 'absint', $state['ids'] ) : array();
		$submittable_count = count( $ids );
		if ( ! empty( $state['operation'] ) && 'refine' === $state['operation'] ) {
			return max( 1, $submittable_count );
		}
		foreach ( $ids as $id ) {
			$post_id = absint( $id );
			if ( empty( $state['force'] ) && $this->is_currently_enhanced( $post_id, $integration ) ) {
				--$submittable_count;
			}
		}

		return max( 1, $submittable_count );
	}

	/**
	 * Returns the client-side reload delay for one task summary.
	 *
	 * @param string $status       Task status.
	 * @param int    $failed_count Failed item count.
	 * @param string $last_error   Last task error text.
	 *
	 * @return int
	 */
	private function task_summary_reload_delay( $status, $failed_count, $last_error ) {
		if ( 'completed' !== $status ) {
			return 0;
		}

		return ( 0 === absint( $failed_count ) && '' === $last_error ) ? 1200 : 6000;
	}

	/**
	 * Returns true when one error is queueable.
	 *
	 * @param WP_Error $error Error object.
	 *
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function is_queueable_error( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : array();

		return ! empty( $data['status'] ) && 429 === absint( $data['status'] ) && ! empty( $data['body']['queueable'] );
	}

	/**
	 * Returns true when refinement was discarded because its snapshot changed.
	 *
	 * @param mixed $result Request result.
	 *
	 * @return bool
	 */
	private function is_refine_changed_error( $result ) {
		return is_wp_error( $result ) && 'ic_ai_refine_changed' === $result->get_error_code();
	}

	/**
	 * Returns the queueable error body for one request error.
	 *
	 * @param WP_Error $error Error object.
	 *
	 * @return array
	 */
	private function queueable_error_body( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : array();

		return ! empty( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
	}

	/**
	 * Normalizes one saved task state for processing.
	 *
	 * Ensures the target-keyed pending_jobs map and terminal state exist.
	 *
	 * @param array $state Task state.
	 *
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function normalize_task_state( $state ) {
		$pending_jobs = array();
		if ( ! empty( $state['pending_jobs'] ) && is_array( $state['pending_jobs'] ) ) {
			foreach ( $state['pending_jobs'] as $object_id => $job_id ) {
				$object_id = absint( $object_id );
				if ( $object_id ) {
					$pending_jobs[ $object_id ] = sanitize_text_field( (string) $job_id );
				}
			}
		}
		$refine_snapshots = array();
		if ( ! empty( $state['refine_snapshots'] ) && is_array( $state['refine_snapshots'] ) ) {
			foreach ( $state['refine_snapshots'] as $snapshot_post_id => $snapshot_signature ) {
				$snapshot_post_id   = absint( $snapshot_post_id );
				$snapshot_signature = sanitize_text_field( (string) $snapshot_signature );
				if ( $snapshot_post_id && '' !== $snapshot_signature ) {
					$refine_snapshots[ $snapshot_post_id ] = $snapshot_signature;
				}
			}
		}
		$state['pending_jobs']            = $pending_jobs;
		$state['target_key']              = ! empty( $state['target_key'] ) ? sanitize_text_field( (string) $state['target_key'] ) : ( ! empty( $state['post_type'] ) ? 'post:' . sanitize_key( $state['post_type'] ) : '' );
		$state['refine_snapshots']        = $refine_snapshots;
		$state['operation']               = ! empty( $state['operation'] ) && in_array( sanitize_key( $state['operation'] ), array( 'refine', 'check' ), true ) ? sanitize_key( $state['operation'] ) : 'preview';
		$state['refined']                 = ! empty( $state['refined'] ) ? absint( $state['refined'] ) : 0;
		$state['submittable_batch_total'] = ! empty( $state['submittable_batch_total'] ) ? max( 1, absint( $state['submittable_batch_total'] ) ) : 0;
		$state['stop_reason']             = ! empty( $state['stop_reason'] ) ? sanitize_key( $state['stop_reason'] ) : '';
		$state['stop_requested_at']       = ! empty( $state['stop_requested_at'] ) ? sanitize_text_field( $state['stop_requested_at'] ) : '';
		$state['stop_requested_by']       = ! empty( $state['stop_requested_by'] ) ? absint( $state['stop_requested_by'] ) : 0;
		$state['drain_deadline']          = ! empty( $state['drain_deadline'] ) ? absint( $state['drain_deadline'] ) : 0;
		$state['terminal_code']           = ! empty( $state['terminal_code'] ) ? sanitize_key( $state['terminal_code'] ) : '';
		$state['last_error_action_url']   = ! empty( $state['last_error_action_url'] ) ? esc_url_raw( (string) $state['last_error_action_url'] ) : '';
		$state['last_error_action_label'] = ! empty( $state['last_error_action_label'] ) ? sanitize_text_field( (string) $state['last_error_action_label'] ) : '';
		$state['poll_only']               = ! empty( $state['poll_only'] );
		$state['submit_not_before']       = ! empty( $state['submit_not_before'] ) ? absint( $state['submit_not_before'] ) : 0;
		$state['notice']                  = ! empty( $state['notice'] ) ? sanitize_text_field( (string) $state['notice'] ) : '';
		$state['notice_code']             = ! empty( $state['notice_code'] ) ? sanitize_key( (string) $state['notice_code'] ) : '';
		$state['notice_action_url']       = ! empty( $state['notice_action_url'] ) ? esc_url_raw( (string) $state['notice_action_url'] ) : '';
		$state['notice_action_label']     = ! empty( $state['notice_action_label'] ) ? sanitize_text_field( (string) $state['notice_action_label'] ) : '';
		$state['source_mode']             = isset( $state['source_mode'] ) && in_array( $state['source_mode'], array( 'attached', 'check' ), true ) ? $state['source_mode'] : 'none';
		$state['confirmed_total']         = ! empty( $state['confirmed_total'] ) ? absint( $state['confirmed_total'] ) : 0;
		$state['waiting']                 = ! empty( $state['waiting'] ) ? absint( $state['waiting'] ) : 0;
		$items                            = array();
		if ( 'none' !== $state['source_mode'] && ! empty( $state['items'] ) && is_array( $state['items'] ) ) {
			foreach ( $state['items'] as $item_id => $item ) {
				$item_id = absint( $item_id );
				if ( $item_id && is_array( $item ) ) {
					$items[ $item_id ] = $this->normalize_task_item( $item );
				}
			}
		}
		$state['items'] = $items;
		if ( 'check' === $state['source_mode'] ) {
			$state['check'] = class_exists( 'IC_AI_Bulk_Check', false ) ? IC_AI_Bulk_Check::normalize_meta( $state['check'] ?? array() ) : array();
		}

		return $state;
	}

	/**
	 * Returns every user-facing text of bulk Enhance with attached PDFs.
	 *
	 * The one place to change this wording. Plural entries are _n_noop() pairs,
	 * resolved by bulk_pdf_text() with their count.
	 *
	 * @return array
	 */
	private function bulk_pdf_strings() {
		return array(
			/* translators: 1: products with a PDF, 2: products in the run. */
			'toggle'           => __( 'Use attached PDFs (%1$d of %2$d)', 'ecommerce-product-catalog' ),
			'tag'              => __( 'PDF', 'ecommerce-product-catalog' ),
			/* translators: %d: AI Credits. */
			'cost'             => _n_noop( '%d AI Credit', '%d AI Credits', 'ecommerce-product-catalog' ),
			/* translators: 1: product count, 2: cost (per product when several). */
			'line_saved'       => _n_noop( '%1$s with saved facts from its PDF: %2$s', '%1$s with saved facts from their PDF: %2$s each', 'ecommerce-product-catalog' ),
			/* translators: 1: product count, 2: cost (per product when several). */
			'line_read'        => _n_noop( '%1$s with a PDF to read first: %2$s', '%1$s with a PDF to read first: %2$s each', 'ecommerce-product-catalog' ),
			/* translators: 1: product count, 2: cost (per product when several). */
			'line_none'        => _n_noop( '%1$s without a PDF: %2$s', '%1$s without a PDF: %2$s each', 'ecommerce-product-catalog' ),
			/* translators: 1: product count, 2: cost (per product when several). */
			'line_unusable'    => _n_noop( '%1$s with a PDF that can\'t be used, enhanced without it: %2$s.', '%1$s with a PDF that can\'t be used, enhanced without it: %2$s each.', 'ecommerce-product-catalog' ),
			'show'             => _n_noop( 'Show product', 'Show products', 'ecommerce-product-catalog' ),
			'hint'             => __( 'PDFs are sent to impleCode AI only when you click Enhance. The files aren\'t stored.', 'ecommerce-product-catalog' ),
			/* translators: %d: AI Credits left. */
			'low_head'         => _n_noop( 'You have %d AI Credit left', 'You have %d AI Credits left', 'ecommerce-product-catalog' ),
			'low_body'         => __( 'The run stops when they are used up. The remaining products stay unchanged and you can enhance them later.', 'ecommerce-product-catalog' ),
			'buy'              => __( 'Buy AI Credits', 'ecommerce-product-catalog' ),
			'cost_changed'     => __( 'The cost changed. Check the new total and click Enhance again.', 'ecommerce-product-catalog' ),
			/* translators: 1: enhanced products, 2: products in the run. */
			'done_head'        => _n_noop( '%1$d of %2$d product enhanced', '%1$d of %2$d products enhanced', 'ecommerce-product-catalog' ),
			/* translators: %s: product count. */
			'done_facts'       => _n_noop( '%s with facts from its PDF', '%s with facts from their PDF', 'ecommerce-product-catalog' ),
			/* translators: %s: product count. */
			'done_not_used'    => _n_noop( '%s without its PDF, because it seems to be for another product or covers several.', '%s without their PDF, because it seems to be for another product or covers several.', 'ecommerce-product-catalog' ),
			'review_these'     => _n_noop( 'Review it', 'Review these', 'ecommerce-product-catalog' ),
			/* translators: %s: product count. */
			'done_unusable'    => _n_noop( '%s without its PDF, because it can\'t be used.', '%s without their PDF, because it can\'t be used.', 'ecommerce-product-catalog' ),
			/* translators: %s: product count. */
			'done_no_pdf'      => __( '%s without a PDF', 'ecommerce-product-catalog' ),
			/* translators: %d: AI Credits. */
			'credits_used'     => _n_noop( '%d AI Credit used.', '%d AI Credits used.', 'ecommerce-product-catalog' ),
			'dismiss'          => __( 'Dismiss', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'failed_head'      => _n_noop( '%d product wasn\'t enhanced', '%d products weren\'t enhanced', 'ecommerce-product-catalog' ),
			/* translators: 1: product name, 2: reason. */
			'failed_item'      => __( '%1$s: %2$s.', 'ecommerce-product-catalog' ),
			'failed_free'      => __( 'No AI Credit was used.', 'ecommerce-product-catalog' ),
			'failed_service'   => __( 'the AI service request failed', 'ecommerce-product-catalog' ),
			'failed_forbidden' => __( 'you can no longer edit it', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'failed_more'      => __( 'and %d more', 'ecommerce-product-catalog' ),
			'try_again'        => __( 'Try again', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'wait_head'        => _n_noop( '%d product is waiting: its PDF has to be read again', '%d products are waiting: their PDF has to be read again', 'ecommerce-product-catalog' ),
			/* translators: %s: extra AI Credits. */
			'wait_body'        => _n_noop( 'The PDF or the product\'s fields changed after you started, so it now costs %s more. Nothing was charged for it yet.', 'The PDF or the product\'s fields changed after you started, so they now cost %s more each. Nothing was charged for them yet.', 'ecommerce-product-catalog' ),
			'with_pdf'         => __( 'Enhance with PDF', 'ecommerce-product-catalog' ),
			'without_pdf'      => __( 'Enhance without PDF', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'filter_all'       => __( 'All (%d)', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'filter_decision'  => __( 'Need your decision (%d)', 'ecommerce-product-catalog' ),
			/* translators: %d: product count. */
			'filter_ready'     => __( 'Ready (%d)', 'ecommerce-product-catalog' ),
			'reasons'          => array(
				'ic_ai_source_too_many_pages'       => __( 'PDF has too many pages for your plan', 'ecommerce-product-catalog' ),
				'ic_ai_source_too_many_tokens'      => __( 'PDF has more text than your plan can read', 'ecommerce-product-catalog' ),
				'ic_ai_source_cost_limit'           => __( 'PDF has more text than your plan can read', 'ecommerce-product-catalog' ),
				'ic_ai_source_image_only'           => __( 'PDF has no selectable text', 'ecommerce-product-catalog' ),
				'ic_ai_source_encrypted'            => __( 'PDF is password-protected', 'ecommerce-product-catalog' ),
				'ic_ai_source_malformed'            => __( 'PDF can\'t be read', 'ecommerce-product-catalog' ),
				'ic_ai_source_extraction_failed'    => __( 'PDF can\'t be read', 'ecommerce-product-catalog' ),
				'ic_ai_source_file_missing'         => __( 'PDF is no longer in the media library', 'ecommerce-product-catalog' ),
				'ic_ai_source_attachment_invalid'   => __( 'PDF is no longer in the media library', 'ecommerce-product-catalog' ),
				'ic_ai_source_attachment_forbidden' => __( 'PDF is no longer in the media library', 'ecommerce-product-catalog' ),
				'ic_ai_source_too_large'            => __( 'PDF is larger than your plan allows', 'ecommerce-product-catalog' ),
				'ic_ai_source_body_too_large'       => __( 'PDF is larger than your plan allows', 'ecommerce-product-catalog' ),
				'ic_ai_source_not_pdf'              => __( 'Not a PDF', 'ecommerce-product-catalog' ),
				'ic_ai_source_type_mismatch'        => __( 'Not a PDF', 'ecommerce-product-catalog' ),
			),
		);
	}

	/**
	 * Returns one bulk PDF text, resolving plural pairs by count.
	 *
	 * @param string   $key   Text key.
	 * @param int|null $count Count for plural pairs.
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function bulk_pdf_text( $key, $count = null ) {
		$strings = $this->bulk_pdf_strings();
		$text    = isset( $strings[ $key ] ) ? $strings[ $key ] : '';
		if ( is_array( $text ) && isset( $text['singular'] ) ) {
			return translate_nooped_plural( $text, null === $count ? 1 : (int) $count, 'ecommerce-product-catalog' );
		}
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Returns the reason text of an unusable PDF.
	 *
	 * @param string $code Error code.
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function bulk_pdf_reason( $code ) {
		$reasons = $this->bulk_pdf_strings()['reasons'];
		return isset( $reasons[ $code ] ) ? $reasons[ $code ] : $reasons['ic_ai_source_malformed'];
	}

	/**
	 * Whether bulk Enhance may use attached PDFs for a target.
	 *
	 * @param IC_AI_Target|null $target Target.
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function bulk_pdf_available( $target ) {
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $target->list_enhance_enabled() ) {
			return false;
		}
		if ( ! class_exists( 'IC_AI_Source_Document', false ) || ! class_exists( 'IC_AI_Source_Schema', false ) || ! IC_AI_Source_Schema::source_available() ) {
			return false;
		}
		return ! empty( IC_AI_Source_Document::capability()['available'] );
	}

	/**
	 * Returns the estimate totals of classified products.
	 *
	 * @param array $buckets Buckets after the shared rule, keyed by post ID.
	 * @return array {withPdf, total, lines: {saved, read, none, unusable}, totalOn, totalOff, rows}.
	 */
	private function bulk_pdf_totals( array $buckets ) {
		$costs  = IC_AI_Source_Document::credit_costs();
		$totals = array(
			'withPdf'  => 0,
			'total'    => count( $buckets ),
			'lines'    => array(
				'saved'    => 0,
				'read'     => 0,
				'none'     => 0,
				'unusable' => 0,
			),
			'totalOn'  => 0,
			'totalOff' => count( $buckets ) * (int) $costs['enhance'],
			'rows'     => array(),
		);
		foreach ( $buckets as $post_id => $bucket ) {
			$name = isset( $totals['lines'][ $bucket['bucket'] ] ) ? $bucket['bucket'] : 'none';
			++$totals['lines'][ $name ];
			$totals['totalOn'] += (int) $bucket['cost'];
			if ( 'none' !== $name ) {
				++$totals['withPdf'];
			}
			$totals['rows'][ absint( $post_id ) ] = array(
				'bucket' => $name,
				'cost'   => (int) $bucket['cost'],
				'group'  => (string) $bucket['group'],
			);
		}
		return $totals;
	}

	/**
	 * Returns the IDs of a post type's products that have an attached PDF entry, in ID order.
	 *
	 * @param string $post_type Post type.
	 * @return int[]
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function bulk_pdf_post_ids( $post_type ) {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per list screen; the result is memoized by the callers.
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s ORDER BY pm.post_id ASC",
				IC_AI_Source_Document::SOURCES_META_KEY,
				(string) $post_type
			)
		);
		return array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
	}

	/**
	 * Returns the most products with a PDF the list panel classifies for its estimate.
	 *
	 * @param IC_AI_Target $target Target.
	 * @return int
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function bulk_pdf_preflight_limit( $target ) {
		/**
		 * Filters how many products with an attached PDF the list estimate classifies.
		 *
		 * Products above the limit are counted as needing a reading, so the
		 * estimate stays a maximum; starting the run recomputes it exactly.
		 *
		 * @param int          $limit  Products with a PDF. Default 750.
		 * @param IC_AI_Target $target Target.
		 */
		return max( 1, absint( apply_filters( 'ic_ai_bulk_pdf_preflight_limit', 750, $target ) ) );
	}

	/**
	 * Returns the products whose PDF can't be used, with the reason code.
	 *
	 * With a task ID, only that finished run's products enhanced without their
	 * PDF because it couldn't be used (summary F), including a product whose file
	 * vanished during the run. Without one, the products whose stored PDF can't
	 * be used now (state C).
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param string       $task_id Optional task ID of the current user's run.
	 * @return array Post ID => reason code.
	 */
	private function unusable_pdf_ids( $target, $task_id = '' ) {
		if ( ! $target instanceof IC_AI_Target ) {
			return array();
		}
		$task_id = sanitize_key( (string) $task_id );
		$key     = $target->key() . '|' . get_current_user_id() . '|' . $task_id;
		if ( isset( $this->unusable_pdf_ids[ $key ] ) ) {
			return $this->unusable_pdf_ids[ $key ];
		}
		$out = array();
		if ( '' !== $task_id ) {
			$state = $this->get_task_state( $task_id );
			$state = empty( $state ) ? array() : $this->normalize_task_state( $state );
			if ( ! empty( $state ) && 'attached' === $state['source_mode'] && absint( $state['user_id'] ) === get_current_user_id() && $state['target_key'] === $target->key() ) {
				$codes = array();
				foreach ( $state['items'] as $post_id => $item ) {
					if ( 'd' === $item['s'] && ( 'unusable' === $item['b'] || 'unusable' === $item['u'] ) && current_user_can( 'edit_post', $post_id ) ) {
						$codes[ absint( $post_id ) ] = $item['e'];
					}
				}
				$buckets = empty( $codes ) ? array() : IC_AI_Source_Document::bulk_buckets( $target, array_keys( $codes ) );
				foreach ( $codes as $post_id => $code ) {
					$out[ $post_id ] = isset( $buckets[ $post_id ] ) && 'unusable' === $buckets[ $post_id ]['bucket'] ? $buckets[ $post_id ]['reason'] : $code;
				}
			}
		} else {
			$ids = array_slice(
				array_values(
					array_filter(
						$this->bulk_pdf_post_ids( $target->post_type() ),
						static function ( $post_id ) {
							return current_user_can( 'edit_post', $post_id );
						}
					)
				),
				0,
				$this->bulk_pdf_preflight_limit( $target )
			);
			foreach ( empty( $ids ) ? array() : IC_AI_Source_Document::bulk_buckets( $target, $ids ) as $post_id => $bucket ) {
				if ( 'unusable' === $bucket['bucket'] ) {
					$out[ absint( $post_id ) ] = $bucket['reason'];
				}
			}
		}
		$this->unusable_pdf_ids[ $key ] = $out;
		return $out;
	}

	/**
	 * Returns the list panel's attached-PDF state for the current list scope.
	 *
	 * Local only: catalogue costs, stored PDF entries and the cached credit
	 * balance. Null when the target can't use attached PDFs (state A).
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @return array|null {costs, scope, remaining, buyUrl, unusableUrl}.
	 */
	private function list_pdf_state( $integration ) {
		$target = $integration->target( 'post' );
		if ( ! $this->bulk_pdf_available( $target ) ) {
			return null;
		}
		$ids = $this->display_scope_post_ids( $integration );
		$key = $target->key() . '|' . get_current_user_id() . '|' . md5( implode( ',', $ids ) );
		if ( array_key_exists( $key, $this->list_pdf_states ) ) {
			return $this->list_pdf_states[ $key ];
		}
		$costs    = IC_AI_Source_Document::credit_costs();
		$enhance  = (int) $costs['enhance'];
		$reading  = $enhance + (int) $costs['source_analysis'];
		$with_pdf = array_flip( $this->bulk_pdf_post_ids( $target->post_type() ) );
		$limit    = $this->bulk_pdf_preflight_limit( $target );
		$classify = array();
		$over     = array();
		foreach ( $ids as $post_id ) {
			if ( ! isset( $with_pdf[ $post_id ] ) ) {
				continue;
			}
			if ( count( $classify ) < $limit ) {
				$classify[] = $post_id;
			} else {
				$over[ $post_id ] = true;
			}
		}
		$check   = class_exists( 'IC_AI_Bulk_Check', false ) && IC_AI_Bulk_Check::available( $target );
		$buckets = empty( $classify ) ? array() : IC_AI_Source_Document::bulk_buckets( $target, $classify, 0, $check );
		$ordered = array();
		foreach ( $ids as $post_id ) {
			if ( isset( $buckets[ $post_id ] ) ) {
				$ordered[ $post_id ] = $buckets[ $post_id ];
			} elseif ( isset( $over[ $post_id ] ) ) {
				// Not classified: counted as a reading, so the estimate stays a maximum.
				$ordered[ $post_id ] = array(
					'bucket' => 'read',
					'cost'   => $reading,
					'group'  => 'over' . $post_id,
					'reason' => '',
				);
			} else {
				$ordered[ $post_id ] = array(
					'bucket' => 'none',
					'cost'   => $enhance,
					'group'  => '',
					'reason' => '',
				);
			}
		}
		$scope = $this->bulk_pdf_totals( IC_AI_Source_Document::shared_rule( $ids, $ordered ) );
		unset( $scope['rows'] );
		$scope['unclassified'] = count( $over );
		if ( $check ) {
			// The bulk check's line: products with facts stored here, unusable PDFs, the rest to read first (step 2).
			$scope['check'] = IC_AI_Bulk_Check::scope_counts( $target, $buckets, count( $over ) );
		}

		$site_settings = $this->manager->client()->site_settings();
		$quota         = isset( $site_settings['quota'] ) && is_array( $site_settings['quota'] ) ? $site_settings['quota'] : array();
		$remaining     = null;
		foreach ( array( 'included_enhancements_remaining', 'extra_enhancements_remaining' ) as $quota_key ) {
			if ( isset( $quota[ $quota_key ] ) && is_numeric( $quota[ $quota_key ] ) ) {
				$remaining = (int) $remaining + max( 0, (int) $quota[ $quota_key ] );
			}
		}
		$query = $this->current_list_query_string();
		parse_str( ltrim( $query, '?' ), $query_args );
		$query_args = array_merge( is_array( $query_args ) ? $query_args : array(), array( 'post_type' => $integration->post_type() ) );
		unset( $query_args['paged'], $query_args['ic_ai_pdf_task'], $query_args['ic_ai_locked'], $query_args['_wpnonce'], $query_args['_wp_http_referer'], $query_args['action'], $query_args['action2'], $query_args['post'] );
		$query_args['ic_ai_pdf'] = 'unusable';

		$this->list_pdf_states[ $key ] = array(
			'costs'       => array(
				'enhance'        => $enhance,
				'sourceAnalysis' => (int) $costs['source_analysis'],
			),
			'scope'       => $scope,
			'remaining'   => $remaining,
			'buyUrl'      => $this->can_manage_target_settings( $target ) ? $this->billing_settings_url( $integration, 'enhancements' ) : '',
			'unusableUrl' => add_query_arg( urlencode_deep( $query_args ), admin_url( 'edit.php' ) ),
		);
		return $this->list_pdf_states[ $key ];
	}

	/**
	 * Returns the attached-PDF buckets of the visible list rows (before the shared rule).
	 *
	 * @param IC_AI_Target $target Target.
	 * @return array Post ID => bucket.
	 */
	private function list_pdf_rows( $target ) {
		global $wp_query;
		if ( null !== $this->list_pdf_row_buckets ) {
			return $this->list_pdf_row_buckets;
		}
		$ids = array();
		foreach ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ? $wp_query->posts : array() as $post ) {
			$post_id = $post instanceof WP_Post ? (int) $post->ID : absint( $post );
			if ( $post_id && get_post_type( $post_id ) === $target->post_type() ) {
				$ids[] = $post_id;
			}
		}
		$check                      = class_exists( 'IC_AI_Bulk_Check', false ) && IC_AI_Bulk_Check::available( $target );
		$this->list_pdf_row_buckets = empty( $ids ) ? array() : IC_AI_Source_Document::bulk_buckets( $target, $ids, 0, $check );
		return $this->list_pdf_row_buckets;
	}

	/**
	 * Returns the list script's attached-PDF config (localized, server-built texts).
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $row_limit   Largest selection on this page.
	 * @return array|null
	 */
	private function list_pdf_client_config( $integration, $row_limit ) {
		$state = $this->list_pdf_state( $integration );
		if ( null === $state || $state['scope']['withPdf'] < 1 ) {
			return null;
		}
		$enhance  = (int) $state['costs']['enhance'];
		$reading  = $enhance + (int) $state['costs']['sourceAnalysis'];
		$page_max = 0;
		$unusable = 0;
		foreach ( $this->list_pdf_rows( $integration->target( 'post' ) ) as $row ) {
			$page_max += (int) $row['cost'];
			$unusable += 'unusable' === $row['bucket'] ? 1 : 0;
		}
		$page_max = max( $page_max, absint( $row_limit ) * $enhance );
		$counts   = range( 1, max( 1, $unusable ) );
		if ( $state['scope']['lines']['unusable'] > 0 ) {
			$counts[] = (int) $state['scope']['lines']['unusable'];
		}
		$usage = $this->credit_usage_label_map( $page_max );
		foreach ( array( $state['scope']['totalOn'], $state['scope']['totalOff'] ) as $total ) {
			$usage[ (string) $total ] = $this->credit_usage_text( $total );
		}
		$unusable_lines = array();
		$show_labels    = array();
		foreach ( array_unique( $counts ) as $count ) {
			$unusable_lines[ (string) $count ] = sprintf( translate_nooped_plural( $this->bulk_pdf_strings()['line_unusable'], $count, 'ecommerce-product-catalog' ), '%1$s', sprintf( $this->bulk_pdf_text( 'cost', $enhance ), $enhance ) );
			$show_labels[ (string) $count ]    = $this->bulk_pdf_text( 'show', $count );
		}
		$lines      = array();
		$line_costs = array(
			'saved' => $enhance,
			'read'  => $reading,
			'none'  => $enhance,
		);
		foreach ( $line_costs as $bucket => $credits ) {
			$line_counts = range( 1, max( 1, absint( $row_limit ) ) );
			if ( $state['scope']['lines'][ $bucket ] > 0 ) {
				$line_counts[] = (int) $state['scope']['lines'][ $bucket ];
			}
			foreach ( array_unique( $line_counts ) as $count ) {
				$lines[ $bucket ][ (string) $count ] = sprintf( $this->bulk_pdf_text( 'line_' . $bucket, $count ), '%1$s', sprintf( $this->bulk_pdf_text( 'cost', $credits ), $credits ) );
			}
		}
		return array(
			'costs'          => $state['costs'],
			'scope'          => $state['scope'],
			'remaining'      => $state['remaining'],
			'buyUrl'         => $state['buyUrl'],
			'unusableUrl'    => $state['unusableUrl'],
			'rowLimit'       => absint( $row_limit ),
			'usageLabelsPdf' => $usage,
			'strings'        => array(
				'toggle'      => $this->bulk_pdf_text( 'toggle' ),
				'lines'       => $lines,
				'unusable'    => $unusable_lines,
				'show'        => $show_labels,
				'hint'        => $this->bulk_pdf_text( 'hint' ),
				'lowHead'     => null === $state['remaining'] ? '' : sprintf( $this->bulk_pdf_text( 'low_head', $state['remaining'] ), $state['remaining'] ),
				'lowBody'     => $this->bulk_pdf_text( 'low_body' ),
				'buy'         => $this->bulk_pdf_text( 'buy' ),
				'costChanged' => $this->bulk_pdf_text( 'cost_changed' ),
			),
		);
	}

	/**
	 * Returns the list panel's attached-PDF checkbox (states B to G), or an empty string.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param bool              $locked      Whether a task is running.
	 * @param bool              $attached    Whether the running task uses attached PDFs (state E: ticked and locked).
	 * @return string
	 */
	private function render_list_pdf_toggle( $integration, $locked, $attached = false ) {
		$state = $this->list_pdf_state( $integration );
		if ( null === $state || $state['scope']['withPdf'] < 1 ) {
			return '';
		}
		return sprintf(
			' <label class="ic-ai-pdf-toggle"><input type="checkbox" class="ic-ai-use-pdf"%1$s> <span class="ic-ai-pdf-toggle-text">%2$s</span></label>',
			$locked ? ( $attached ? ' checked disabled' : ' disabled' ) : '',
			esc_html( sprintf( $this->bulk_pdf_text( 'toggle' ), (int) $state['scope']['withPdf'], (int) $state['scope']['total'] ) )
		);
	}

	/**
	 * Returns the current user's finished-run summary block for a target (states F and G).
	 *
	 * @param IC_AI_Target $target Target.
	 * @return string
	 */
	private function render_list_run_summary( $target ) {
		$state = $this->list_summary_state( $target );
		return empty( $state ) ? '' : $this->list_run_summary_html( $state );
	}

	/**
	 * Returns the normalized task state of the current user's finished-run summary for a target, or array().
	 *
	 * @param IC_AI_Target $target Target.
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function list_summary_state( $target ) {
		if ( ! $target instanceof IC_AI_Target ) {
			return array();
		}
		$task_id = get_option( $this->list_summary_option_name( $target->key(), get_current_user_id() ), '' );
		$state   = is_string( $task_id ) && '' !== $task_id ? $this->get_task_state( sanitize_key( $task_id ) ) : array();
		$state   = empty( $state ) ? array() : $this->normalize_task_state( $state );
		return ! empty( $state ) && $state['target_key'] === $target->key() ? $state : array();
	}

	/**
	 * Returns the summary markup of a finished run that used attached PDFs (states F and G).
	 *
	 * @param array      $state   Normalized task state.
	 * @param array|null $summary Precomputed list_run_summary(), if any.
	 * @return string
	 */
	private function list_run_summary_html( array $state, $summary = null ) {
		if ( 'attached' !== $state['source_mode'] || ! in_array( $state['status'], array( 'completed', 'failed', 'stopped' ), true ) || absint( $state['user_id'] ) !== get_current_user_id() || empty( $state['id'] ) ) {
			return '';
		}
		$summary = is_array( $summary ) ? $summary : $this->list_run_summary( $state );
		$task_id = sanitize_key( $state['id'] );
		$count   = static function ( $number ) {
			return '<b>' . esc_html( number_format_i18n( (int) $number ) ) . '</b>';
		};
		$head    = static function ( $type, $icon, $text ) {
			return '<div class="ic-ai-source-msg ic-ai-source-msg-' . $type . '"><p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">' . $icon . '</span>' . esc_html( $text ) . '</p>';
		};
		$dismiss = '<a href="#" class="ic-ai-summary-dismiss">' . esc_html( $this->bulk_pdf_text( 'dismiss' ) ) . '</a>';
		// Only the waiting box (G) and nothing charged: Dismiss without "0 AI Credits used.".
		$g_only = 0 === (int) $summary['creditsUsed'] && 0 === (int) $summary['enhanced'] && empty( $summary['failedIds'] ) && ! empty( $summary['waiting']['ids'] );
		$used   = '<p>' . ( $g_only ? '' : esc_html( sprintf( $this->bulk_pdf_text( 'credits_used', $summary['creditsUsed'] ), $summary['creditsUsed'] ) ) . ' ' ) . $dismiss . '</p>';
		$boxes  = array();
		if ( $summary['enhanced'] > 0 ) {
			$lines = array();
			if ( $summary['withFacts'] > 0 ) {
				$lines[] = sprintf( esc_html( $this->bulk_pdf_text( 'done_facts', $summary['withFacts'] ) ), $count( $summary['withFacts'] ) );
			}
			if ( $summary['withoutTheirPdf'] > 0 ) {
				$lines[] = sprintf( esc_html( $this->bulk_pdf_text( 'done_not_used', $summary['withoutTheirPdf'] ) ), $count( $summary['withoutTheirPdf'] ) ) . ' <a href="' . esc_url( $summary['reviewDecisionUrl'] ) . '">' . esc_html( $this->bulk_pdf_text( 'review_these', $summary['withoutTheirPdf'] ) ) . '</a>';
			}
			if ( $summary['unusablePdf'] > 0 ) {
				$lines[] = sprintf( esc_html( $this->bulk_pdf_text( 'done_unusable', $summary['unusablePdf'] ) ), $count( $summary['unusablePdf'] ) ) . ' <a href="' . esc_url( $summary['unusableUrl'] ) . '">' . esc_html( $this->bulk_pdf_text( 'show', $summary['unusablePdf'] ) ) . '</a>';
			}
			if ( $summary['withoutPdf'] > 0 ) {
				$lines[] = sprintf( esc_html( $this->bulk_pdf_text( 'done_no_pdf' ) ), $count( $summary['withoutPdf'] ) );
			}
			$boxes[] = $head( 'ok', '&#10003;', sprintf( $this->bulk_pdf_text( 'done_head', $summary['total'] ), $summary['enhanced'], $summary['total'] ) ) . '<ul><li>' . implode( '</li><li>', $lines ) . '</li></ul>' . $used . '</div>';
			$used    = '';
		}
		if ( ! empty( $summary['failedIds'] ) ) {
			$items = array();
			foreach ( $summary['failed'] as $failed ) {
				$items[] = esc_html( sprintf( $this->bulk_pdf_text( 'failed_item' ), $failed['title'], $failed['reason'] ) . ( $failed['free'] ? ' ' . $this->bulk_pdf_text( 'failed_free' ) : '' ) );
			}
			$failed_count = count( $summary['failedIds'] );
			$list         = 1 === count( $items ) && 0 === $summary['failedMore'] ? '<p>' . $items[0] . '</p>' : '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>';
			if ( $summary['failedMore'] > 0 ) {
				$list .= '<p>' . esc_html( sprintf( $this->bulk_pdf_text( 'failed_more' ), $summary['failedMore'] ) ) . '</p>';
			}
			$boxes[] = $head( 'error', '!', sprintf( $this->bulk_pdf_text( 'failed_head', $failed_count ), $failed_count ) ) . $list
				. '<div class="ic-ai-run-summary-actions"><button type="button" class="button button-secondary ic-ai-summary-retry" data-ids="' . esc_attr( implode( ',', $summary['failedIds'] ) ) . '" data-credits="' . esc_attr( (string) (int) $summary['retryCredits'] ) . '" data-from-task="' . esc_attr( $task_id ) . '">' . esc_html( $this->bulk_pdf_text( 'try_again' ) ) . '</button> '
				. $this->credit_usage_indicator( $summary['retryCredits'] ) . '</div>' . $used . '</div>';
			$used    = '';
		}
		if ( ! empty( $summary['waiting']['ids'] ) ) {
			$waiting = count( $summary['waiting']['ids'] );
			$extra   = max( 1, (int) $summary['waiting']['extra'] );
			$ids     = esc_attr( implode( ',', $summary['waiting']['ids'] ) );
			$boxes[] = $head( 'warning', '!', sprintf( $this->bulk_pdf_text( 'wait_head', $waiting ), $waiting ) )
				. '<p>' . esc_html( sprintf( $this->bulk_pdf_text( 'wait_body', $waiting ), sprintf( $this->bulk_pdf_text( 'cost', $extra ), $extra ) ) ) . '</p>'
				. '<p>' . esc_html( implode( ', ', $summary['waiting']['names'] ) ) . '</p>'
				. '<div class="ic-ai-run-summary-actions">'
				. '<button type="button" class="button button-primary ic-ai-summary-with-pdf" data-ids="' . $ids . '" data-credits="' . esc_attr( (string) (int) $summary['waiting']['withCredits'] ) . '" data-from-task="' . esc_attr( $task_id ) . '">' . esc_html( $this->bulk_pdf_text( 'with_pdf' ) ) . '</button> '
				. $this->credit_usage_indicator( $summary['waiting']['withCredits'] ) . ' '
				. '<button type="button" class="button button-secondary ic-ai-summary-without-pdf" data-ids="' . $ids . '" data-credits="' . esc_attr( (string) (int) $summary['waiting']['withoutCredits'] ) . '" data-from-task="' . esc_attr( $task_id ) . '">' . esc_html( $this->bulk_pdf_text( 'without_pdf' ) ) . '</button> '
				. $this->credit_usage_indicator( $summary['waiting']['withoutCredits'] ) . '</div>' . $used . '</div>';
			$used    = '';
		}
		if ( empty( $boxes ) ) {
			$boxes[] = '<div class="ic-ai-source-msg ic-ai-source-msg-info">' . $used . '</div>';
		}
		return '<div class="ic-ai-run-summary" data-task-id="' . esc_attr( $task_id ) . '">' . implode( '', $boxes ) . '</div>';
	}

	/**
	 * Returns the review page's decision filter (state H): current value and queues.
	 *
	 * @param string $post_type Post type.
	 * @return array {current: ''|decision|ready, all: int[], decision: int[]}.
	 */
	private function review_queue_filter( $post_type ) {
		$all      = $this->queued_review_post_ids( $post_type, $this->review_skipped_ids( $post_type ) );
		$decision = array();
		if ( class_exists( 'IC_AI_Source_Document', false ) ) {
			foreach ( $all as $post_id ) {
				if ( IC_AI_Source_Document::needs_decision( $post_id ) ) {
					$decision[] = $post_id;
				}
			}
		}
		$current = $this->requested_review_filter();
		return array(
			'current'  => empty( $decision ) ? '' : $current,
			'all'      => $all,
			'decision' => $decision,
		);
	}

	/**
	 * Returns the requested review decision filter.
	 *
	 * @return string ''|decision|ready
	 */
	private function requested_review_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only review queue filter.
		$filter = isset( $_GET['ic_ai_review_filter'] ) && is_string( $_GET['ic_ai_review_filter'] ) ? sanitize_key( wp_unslash( $_GET['ic_ai_review_filter'] ) ) : '';
		return in_array( $filter, array( 'decision', 'ready' ), true ) ? $filter : '';
	}

	/**
	 * Returns the unskipped review queue, narrowed by the decision filter when one applies.
	 *
	 * @param string $post_type Post type.
	 * @return int[]
	 */
	private function filtered_review_queue( $post_type ) {
		if ( '' === $this->requested_review_filter() ) {
			return $this->queued_review_post_ids( $post_type, $this->review_skipped_ids( $post_type ) );
		}
		$filter = $this->review_queue_filter( $post_type );
		if ( 'decision' === $filter['current'] ) {
			return $filter['decision'];
		}
		if ( 'ready' === $filter['current'] ) {
			return array_values( array_diff( $filter['all'], $filter['decision'] ) );
		}
		return $filter['all'];
	}

	/**
	 * Returns the review page's filter line (state H), or an empty string.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param array             $filter      review_queue_filter() result.
	 * @return string
	 */
	private function render_review_filter_line( $integration, array $filter ) {
		if ( empty( $filter['decision'] ) ) {
			return '';
		}
		$base  = $this->review_page_url( $integration );
		$links = array(
			''         => array( 'filter_all', count( $filter['all'] ) ),
			'decision' => array( 'filter_decision', count( $filter['decision'] ) ),
			'ready'    => array( 'filter_ready', count( $filter['all'] ) - count( $filter['decision'] ) ),
		);
		$parts = array();
		foreach ( $links as $value => $link ) {
			$text    = sprintf( $this->bulk_pdf_text( $link[0] ), $link[1] );
			$parts[] = $value === $filter['current'] ? '<b>' . esc_html( $text ) . '</b>' : '<a href="' . esc_url( '' === $value ? $base : add_query_arg( 'ic_ai_review_filter', $value, $base ) ) . '">' . esc_html( $text ) . '</a>';
		}
		return '<p class="ic-ai-review-filter">' . implode( ' <span class="ic-ai-review-filter-sep" aria-hidden="true">|</span> ', $parts ) . '</p>';
	}

	/**
	 * Builds the per-product items of a task that uses attached PDFs.
	 *
	 * @param IC_AI_Target $target  Target.
	 * @param int[]        $ids     Scope post IDs in run order.
	 * @param int          $user_id Task owner.
	 * @param array        $source  {use_pdf, expected_total, from_task}.
	 * @return array|WP_Error {ids, items, confirmed}, an empty array when no product uses a PDF,
	 *                        or ic_ai_credit_cost_changed when the total is above the clicked one.
	 */
	private function bulk_pdf_task_items( $target, array $ids, $user_id, array $source ) {
		$ids     = array_values( array_map( 'absint', $ids ) );
		$buckets = IC_AI_Source_Document::shared_rule( $ids, IC_AI_Source_Document::bulk_buckets( $target, $ids, $user_id ) );
		$from    = array();
		if ( ! empty( $source['from_task'] ) ) {
			$from_state = $this->get_task_state( sanitize_key( (string) $source['from_task'] ) );
			if ( ! empty( $from_state ) && absint( $from_state['user_id'] ?? 0 ) === absint( $user_id ) ) {
				$from = $this->normalize_task_state( $from_state )['items'];
			}
		}
		$items     = array();
		$leaders   = array();
		$followers = array();
		$confirmed = 0;
		$with_pdf  = false;
		foreach ( $ids as $post_id ) {
			if ( ! isset( $buckets[ $post_id ] ) ) {
				continue;
			}
			$bucket = $buckets[ $post_id ];
			$cost   = (int) $bucket['cost'];
			if ( isset( $from[ $post_id ] ) ) {
				$cost = max( $cost, (int) $from[ $post_id ]['r'] );
			}
			$buckets[ $post_id ]['cost'] = $cost;
			$confirmed                  += $cost;
			$with_pdf                    = $with_pdf || in_array( $bucket['bucket'], array( 'saved', 'read' ), true );
			$items[ $post_id ]           = $this->normalize_task_item(
				array(
					'b'  => $bucket['bucket'],
					'x'  => $cost,
					'g'  => $bucket['group'],
					'h'  => ! empty( $bucket['holds_reading'] ),
					'fo' => ! empty( $bucket['follower'] ),
				)
			);
			if ( ! empty( $bucket['follower'] ) ) {
				$followers[] = $post_id;
			} else {
				$leaders[] = $post_id;
			}
		}
		if ( ! $with_pdf ) {
			return array();
		}
		if ( $confirmed > absint( $source['expected_total'] ?? 0 ) ) {
			return new WP_Error( 'ic_ai_credit_cost_changed', $this->bulk_pdf_text( 'cost_changed' ), array( 'pdf' => $this->bulk_pdf_totals( $buckets ) ) );
		}
		return array(
			'ids'       => array_merge( $leaders, $followers ),
			'items'     => $items,
			'confirmed' => $confirmed,
		);
	}

	/**
	 * Returns the option holding a user's last finished PDF run for a target.
	 *
	 * @param string $target_key Target key.
	 * @param int    $user_id    User ID.
	 * @return string
	 */
	private function list_summary_option_name( $target_key, $user_id ) {
		return 'ic_ai_list_summary_' . sanitize_key( str_replace( array( ':', '-' ), '_', (string) $target_key ) ) . '_' . absint( $user_id );
	}

	/**
	 * Points the owner's list summary to a finished task that used attached PDFs or read PDFs for the check.
	 *
	 * @param array $state Task state (a check run gets its summary counts, once).
	 * @return void
	 */
	private function maybe_write_list_summary( array &$state ) {
		if ( 'check' === ( $state['source_mode'] ?? '' ) && null !== $this->manager->bulk_check() ) {
			$this->manager->bulk_check()->finish( $state );
		}
		if ( in_array( $state['source_mode'] ?? '', array( 'attached', 'check' ), true ) && ! empty( $state['id'] ) ) {
			update_option( $this->list_summary_option_name( $state['target_key'], absint( $state['user_id'] ?? 0 ) ), sanitize_key( $state['id'] ), false );
		}
	}

	/**
	 * Dismisses the current user's list run summary.
	 *
	 * @return void
	 */
	public function ajax_dismiss_list_summary() {
		check_ajax_referer( 'ic-ai-admin', 'nonce' );
		$target_key = isset( $_POST['target_key'] ) ? sanitize_text_field( wp_unslash( $_POST['target_key'] ) ) : '';
		$target     = $target_key ? $this->manager->target( $target_key ) : false;
		if ( ! $target instanceof IC_AI_Target || ! current_user_can( $target->edit_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run AI enhance here.', 'ecommerce-product-catalog' ) ), 403 );
		}
		delete_option( $this->list_summary_option_name( $target->key(), get_current_user_id() ) );
		if ( class_exists( 'IC_AI_List_Task_Cleanup', false ) ) {
			IC_AI_List_Task_Cleanup::maybe_run();
		}
		wp_send_json_success( array() );
	}

	/**
	 * Records the outcome of one product of a task that uses attached PDFs.
	 *
	 * @param array          $state   Task state (changed in place).
	 * @param int            $post_id Post ID.
	 * @param array|WP_Error $result  Request result.
	 * @param bool           $poll    Whether this was a job poll.
	 * @return string pending|refused|waiting|quota|failed|done
	 */
	private function apply_source_item_result( array &$state, $post_id, $result, $poll ) {
		if ( ! isset( $state['items'][ $post_id ] ) ) {
			return '';
		}
		$costs   = IC_AI_Source_Document::credit_costs();
		$enhance = (int) $costs['enhance'];
		if ( is_wp_error( $result ) && $this->is_queueable_error( $result ) ) {
			if ( '' !== $this->queueable_job_id( $result ) ) {
				$state['items'][ $post_id ]['s'] = 'p';
				return 'pending';
			}
			return 'refused';
		}
		$code = is_wp_error( $result ) ? $this->source_error_code( $result ) : '';
		if ( is_wp_error( $result ) && '' === $code ) {
			$code = sanitize_key( (string) $result->get_error_code() );
		}
		if ( 'ic_ai_credit_cost_changed' === $code ) {
			$data     = $result->get_error_data();
			$data     = is_array( $data ) ? $data : array();
			$required = isset( $data['required'] ) ? absint( $data['required'] ) : ( isset( $data['body']['required'] ) ? absint( $data['body']['required'] ) : 0 );

			$state['items'][ $post_id ]['s'] = 'w';
			$state['items'][ $post_id ]['r'] = $required ? $required : $enhance + (int) $costs['source_analysis'];
			$this->release_reading( $state, $post_id );
			return 'waiting';
		}
		if ( ! $poll && ( 'ic_ai_quota_insufficient' === $code || $this->is_quota_blocked_error( $result ) ) ) {
			return 'quota';
		}
		if ( is_wp_error( $result ) ) {
			$state['items'][ $post_id ]['s'] = 'f';
			$state['items'][ $post_id ]['e'] = $code;
			$state['items'][ $post_id ]['m'] = substr( sanitize_text_field( (string) $result->get_error_message() ), 0, 200 );
			// The service keeps the charge of a request refused for unsafe content.
			$state['items'][ $post_id ]['c'] = 'ic_ai_unsafe_content' === $code ? $enhance : 0;
			$this->release_reading( $state, $post_id );
			return 'failed';
		}
		$item = $state['items'][ $post_id ];

		$state['items'][ $post_id ]['s'] = 'd';
		if ( in_array( $item['b'], array( 'saved', 'read' ), true ) && is_array( $result ) && isset( $result['ic_ai_source_credits'] ) ) {
			$credits = $result['ic_ai_source_credits'];

			$state['items'][ $post_id ]['c'] = isset( $credits['charged'] ) ? absint( $credits['charged'] ) : $item['x'];
			$state['items'][ $post_id ]['u'] = isset( $result['ic_ai_source_used'] ) && 'not_used' === $result['ic_ai_source_used'] ? 'not_used' : 'used';
			if ( ! empty( $item['h'] ) && isset( $credits['components'] ) && is_array( $credits['components'] ) && 0 === absint( $credits['components']['source_analysis'] ?? 0 ) ) {
				$this->release_reading( $state, $post_id );
			}
		} else {
			$state['items'][ $post_id ]['c'] = $enhance;
			$state['items'][ $post_id ]['u'] = 'unusable' === $item['b'] ? 'unusable' : '';
		}
		return 'done';
	}

	/**
	 * Ends a queued or pending product of a task that uses attached PDFs as not run (state n).
	 *
	 * Its reading moves on to the next product with the same PDF unless a collected job
	 * already used it (then that product reuses the facts at the Enhance cost).
	 *
	 * @param array               $state   Task state (changed in place).
	 * @param int                 $post_id Post ID.
	 * @param array|WP_Error|null $result  Collected job result, if any.
	 * @return void
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function skip_source_item( array &$state, $post_id, $result = null ) {
		$post_id = absint( $post_id );
		if ( ! isset( $state['items'][ $post_id ] ) || ! in_array( $state['items'][ $post_id ]['s'], array( 'q', 'p' ), true ) ) {
			return;
		}
		$credits = is_array( $result ) && isset( $result['source']['credits'] ) && is_array( $result['source']['credits'] ) ? $result['source']['credits'] : array();
		$charged = 0;
		if ( isset( $credits['charged'] ) ) {
			$charged = absint( $credits['charged'] );
		} elseif ( is_array( $result ) ) {
			$charged = (int) IC_AI_Source_Document::credit_costs()['enhance'];
		} elseif ( is_wp_error( $result ) && 'ic_ai_unsafe_content' === $this->source_error_code( $result ) ) {
			$charged = (int) IC_AI_Source_Document::credit_costs()['enhance'];
		}
		$state['items'][ $post_id ]['s'] = 'n';
		$state['items'][ $post_id ]['c'] = $charged;
		if ( empty( $credits['components'] ) || ! is_array( $credits['components'] ) || 0 === absint( $credits['components']['source_analysis'] ?? 0 ) ) {
			$this->release_reading( $state, $post_id );
		}
	}

	/**
	 * Polls the pending job of a product that no longer exists, as the task owner, without saving.
	 *
	 * @param int          $post_id     Post ID.
	 * @param IC_AI_Target $target      Target.
	 * @param array        $state       Task state.
	 * @param string       $job_id      Job ID.
	 * @param int          $batch_total Batch total.
	 * @return array|WP_Error|null Null without a job.
	 */
	private function poll_skipped_source_job( $post_id, $target, array $state, $job_id, $batch_total ) {
		$job_id = sanitize_text_field( (string) $job_id );
		if ( '' === $job_id ) {
			return null;
		}
		$previous_user = get_current_user_id();
		wp_set_current_user( absint( $state['user_id'] ) );
		try {
			return $this->manager->client()->request_enhancement( $target, array(), array(), $job_id, $batch_total, false, '', array(), false, '', array(), $post_id );
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Hands an unused PDF reading on to the next queued product with the same PDF.
	 *
	 * The reading credit moves with it, so the sum of expected credits never grows.
	 *
	 * @param array $state   Task state (changed in place).
	 * @param int   $post_id Post ID that held the reading.
	 * @return void
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function release_reading( array &$state, $post_id ) {
		if ( empty( $state['items'][ $post_id ]['h'] ) ) {
			return;
		}
		$reading = (int) IC_AI_Source_Document::credit_costs()['source_analysis'];
		$group   = $state['items'][ $post_id ]['g'];
		$moved   = min( $reading, (int) $state['items'][ $post_id ]['x'] );

		$state['items'][ $post_id ]['h'] = 0;
		$state['items'][ $post_id ]['x'] = (int) $state['items'][ $post_id ]['x'] - $moved;
		if ( '' === $group || $moved < 1 ) {
			return;
		}
		foreach ( array_map( 'absint', (array) $state['ids'] ) as $next_id ) {
			if ( absint( $post_id ) === $next_id || ! isset( $state['items'][ $next_id ] ) ) {
				continue;
			}
			$next = $state['items'][ $next_id ];
			if ( $group === $next['g'] && 'q' === $next['s'] && empty( $next['h'] ) ) {
				$state['items'][ $next_id ]['h']  = 1;
				$state['items'][ $next_id ]['fo'] = 0;
				$state['items'][ $next_id ]['b']  = 'read';
				$state['items'][ $next_id ]['x']  = (int) $next['x'] + $moved;
				return;
			}
		}
	}

	/**
	 * Whether a follower must wait because its PDF is still being read for another product.
	 *
	 * @param array $state   Task state.
	 * @param int   $post_id Post ID.
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function group_reading_pending( array $state, $post_id ) {
		$item = $state['items'][ $post_id ];
		if ( empty( $item['fo'] ) || '' === $item['g'] ) {
			return false;
		}
		foreach ( $state['items'] as $other_id => $other ) {
			if ( absint( $other_id ) !== absint( $post_id ) && $item['g'] === $other['g'] && ! empty( $other['h'] ) && in_array( $other['s'], array( 'q', 'p' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the reading of a group was used by a finished product of this task.
	 *
	 * @param array  $state Task state.
	 * @param string $group Reading group.
	 * @return bool
	 */
	private function group_reading_consumed( array $state, $group ) {
		foreach ( $state['items'] as $item ) {
			if ( '' !== $group && $group === $item['g'] && ! empty( $item['h'] ) && in_array( $item['s'], array( 'd', 'n' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sends or polls one product of a task with its attached PDF, as the task owner.
	 *
	 * Uses the single-product steps (prepare, consent, cost guard) through
	 * source_enhancement(). A PDF that can't be used falls back to Enhance
	 * without it.
	 *
	 * @param int          $post_id     Post ID.
	 * @param IC_AI_Target $target      Target.
	 * @param array        $state       Task state (changed in place).
	 * @param string       $job_id      Job ID to poll, or empty for a fresh request.
	 * @param int          $batch_total Batch total.
	 * @param string       $task_id     Task ID (batch group).
	 * @return array|WP_Error
	 */
	private function request_source_item( $post_id, $target, array &$state, $job_id, $batch_total, $task_id ) {
		$previous_user = get_current_user_id();
		wp_set_current_user( absint( $state['user_id'] ) );
		try {
			$integration = $target->integration();
			$item        = $state['items'][ $post_id ];
			$job_id      = sanitize_text_field( (string) $job_id );
			if ( '' === $job_id ) {
				$force  = ! empty( $item['fo'] ) && $this->group_reading_consumed( $state, $item['g'] );
				$result = $this->source_enhancement( $target, $post_id, $this->collect_payload( $integration, $post_id, array() ), $this->collect_context_payload( $integration, $post_id, array() ), '', '', array(), false, array(), 'enhance', absint( $item['x'] ), $batch_total, true, $task_id, $force );
			} else {
				$result = $this->manager->client()->request_enhancement( $target, array(), array(), $job_id, $batch_total, false, '', array(), false, '', array(), $post_id );
			}
			if ( is_wp_error( $result ) ) {
				$code     = $this->source_error_code( $result );
				$unusable = array( 'ic_ai_source_file_missing', 'ic_ai_source_attachment_invalid', 'ic_ai_source_attachment_forbidden', 'ic_ai_source_not_pdf', 'ic_ai_source_type_mismatch', 'ic_ai_source_too_large', 'ic_ai_source_body_too_large' );
				if ( ! in_array( $code, array_merge( IC_AI_Source_Document::READ_ERROR_CODES, $unusable ), true ) ) {
					return $result;
				}
				// Side effects only: a read refusal is kept, a stale entry removed.
				$this->source_request_error( $target, $post_id, $result, absint( $item['x'] ) );
				$state['items'][ $post_id ]['b'] = 'unusable';
				$state['items'][ $post_id ]['e'] = $code;
				$this->release_reading( $state, $post_id );
				return $this->request_preview_for_post( $post_id, $integration, '', $batch_total, true, $task_id );
			}
			$has_source = is_array( $result ) && isset( $result['source'] ) && is_array( $result['source'] );
			$credits    = $has_source && isset( $result['source']['credits'] ) && is_array( $result['source']['credits'] ) ? $result['source']['credits'] : array();
			$this->store_source_result( $target, $post_id, $result, array(), true );
			unset( $result['source'] );
			$this->save_preview_response( $post_id, $integration, $result );
			$entry   = IC_AI_Source_Document::entry( $post_id );
			$verdict = isset( $entry['analysis']['result']['identity']['result'] ) && is_string( $entry['analysis']['result']['identity']['result'] ) ? $entry['analysis']['result']['identity']['result'] : '';

			$result['ic_ai_source_credits'] = $credits;
			$result['ic_ai_source_used']    = in_array( $verdict, array( 'MISMATCH', 'AMBIGUOUS' ), true ) && empty( $entry['identity_override'] ) ? 'not_used' : 'used';
			return $result;
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Returns the finished-run summary of a task that used attached PDFs (states F and G).
	 *
	 * @param array $state Normalized task state.
	 * @return array
	 */
	private function list_run_summary( array $state ) {
		$costs   = IC_AI_Source_Document::credit_costs();
		$enhance = (int) $costs['enhance'];
		$reading = $enhance + (int) $costs['source_analysis'];
		$summary = array(
			'enhanced'          => 0,
			'total'             => absint( $state['total'] ),
			'withFacts'         => 0,
			'withoutTheirPdf'   => 0,
			'unusablePdf'       => 0,
			'withoutPdf'        => 0,
			'creditsUsed'       => 0,
			'failed'            => array(),
			'failedMore'        => 0,
			'failedIds'         => array(),
			'retryCredits'      => 0,
			'waiting'           => array(
				'ids'            => array(),
				'names'          => array(),
				'withCredits'    => 0,
				'withoutCredits' => 0,
				'extra'          => 0,
			),
			'reviewDecisionUrl' => '',
			'unusableUrl'       => '',
		);
		foreach ( array_map( 'absint', (array) $state['ids'] ) as $post_id ) {
			if ( ! isset( $state['items'][ $post_id ] ) ) {
				continue;
			}
			$item                    = $state['items'][ $post_id ];
			$summary['creditsUsed'] += (int) $item['c'];
			if ( 'd' === $item['s'] ) {
				++$summary['enhanced'];
				if ( 'none' === $item['b'] ) {
					++$summary['withoutPdf'];
				} elseif ( 'unusable' === $item['b'] || 'unusable' === $item['u'] ) {
					++$summary['unusablePdf'];
				} elseif ( 'not_used' === $item['u'] ) {
					++$summary['withoutTheirPdf'];
				} else {
					++$summary['withFacts'];
				}
			} elseif ( in_array( $item['s'], array( 'f', 'k' ), true ) ) {
				$summary['failedIds'][] = $post_id;
				if ( count( $summary['failed'] ) < 5 ) {
					$summary['failed'][] = array(
						'title'  => wp_strip_all_tags( get_the_title( $post_id ) ),
						'reason' => 'k' === $item['s'] ? $this->bulk_pdf_text( 'failed_forbidden' ) : $this->bulk_pdf_text( 'failed_service' ),
						'free'   => 'ic_ai_unsafe_content' !== $item['e'],
					);
				} else {
					++$summary['failedMore'];
				}
			} elseif ( 'w' === $item['s'] ) {
				$summary['waiting']['ids'][]           = $post_id;
				$summary['waiting']['names'][]         = wp_strip_all_tags( get_the_title( $post_id ) );
				$summary['waiting']['withCredits']    += max( (int) $item['r'], $reading );
				$summary['waiting']['withoutCredits'] += $enhance;
				$summary['waiting']['extra']           = max( $summary['waiting']['extra'], max( (int) $item['r'], $reading ) - $enhance );
			}
		}
		$target = $this->normalize_review_target( $state['target_key'] );
		if ( ! empty( $summary['failedIds'] ) && $target instanceof IC_AI_Target ) {
			$buckets                 = IC_AI_Source_Document::shared_rule( $summary['failedIds'], IC_AI_Source_Document::bulk_buckets( $target, $summary['failedIds'], absint( $state['user_id'] ) ) );
			$summary['retryCredits'] = array_sum( wp_list_pluck( $buckets, 'cost' ) );
		}
		if ( $target instanceof IC_AI_Target ) {
			$summary['reviewDecisionUrl'] = add_query_arg( 'ic_ai_review_filter', 'decision', $this->review_page_url( $target->integration(), $target ) );
			$summary['unusableUrl']       = add_query_arg(
				array(
					'ic_ai_pdf'      => 'unusable',
					'ic_ai_pdf_task' => sanitize_key( (string) $state['id'] ),
				),
				$this->target_list_url( $target->integration(), $target )
			);
		}
		return $summary;
	}

	/**
	 * Normalizes one per-product item of a task that uses attached PDFs.
	 *
	 * Short keys keep the task option small:
	 * b bucket (saved|read|none|unusable), x expected credits, g reading group,
	 * h holds the group's reading (0|1), fo follower of the group (0|1),
	 * s status (q queued, p pending, d done, f failed, w waiting for a decision, k no longer editable,
	 * n not run: skipped, deleted or already enhanced; counts neither as enhanced nor as failed),
	 * c credits charged, r credits required when waiting, u PDF verdict (used|not_used|unusable),
	 * e error code, m error message.
	 *
	 * @param array $item Stored item.
	 * @return array
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function normalize_task_item( array $item ) {
		$pick = static function ( $value, array $allowed, $fallback ) {
			return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $fallback;
		};
		return array(
			'b'  => $pick( $item['b'] ?? '', array( 'saved', 'read', 'none', 'unusable' ), 'none' ),
			'x'  => absint( $item['x'] ?? 0 ),
			'g'  => isset( $item['g'] ) && is_string( $item['g'] ) && preg_match( '/^[0-9a-f]{16}$/', $item['g'] ) ? $item['g'] : '',
			'h'  => empty( $item['h'] ) ? 0 : 1,
			'fo' => empty( $item['fo'] ) ? 0 : 1,
			's'  => $pick( $item['s'] ?? '', array( 'q', 'p', 'd', 'f', 'w', 'k', 'n' ), 'q' ),
			'c'  => absint( $item['c'] ?? 0 ),
			'r'  => absint( $item['r'] ?? 0 ),
			'o'  => absint( $item['o'] ?? 0 ),
			'u'  => $pick( $item['u'] ?? '', array( 'used', 'not_used', 'unusable' ), '' ),
			'e'  => isset( $item['e'] ) && is_string( $item['e'] ) ? sanitize_key( $item['e'] ) : '',
			'm'  => isset( $item['m'] ) && is_scalar( $item['m'] ) ? substr( sanitize_text_field( (string) $item['m'] ), 0, 200 ) : '',
		);
	}

	/**
	 * Returns the remote job ID carried by one queueable error.
	 *
	 * An accepted-but-pending response carries a job_id; a queue refusal
	 * (queue full, request window or scheduler busy) does not.
	 *
	 * @param WP_Error $error Error object.
	 *
	 * @return string
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function queueable_job_id( $error ) {
		$body = $this->queueable_error_body( $error );

		return ! empty( $body['job_id'] ) ? sanitize_text_field( $body['job_id'] ) : '';
	}

	/**
	 * Returns the retry delay suggested by one queueable error.
	 *
	 * @param WP_Error $error    Error object.
	 * @param int      $fallback Fallback delay in seconds.
	 *
	 * @return int
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function queueable_retry_after( $error, $fallback = 5 ) {
		$body = $this->queueable_error_body( $error );

		return ! empty( $body['retry_after'] ) ? absint( $body['retry_after'] ) : absint( $fallback );
	}

	/**
	 * Returns the short poll cadence for one accepted-but-pending remote job.
	 *
	 * @param WP_Error $error    Error object.
	 * @param int      $fallback Fallback delay in seconds.
	 *
	 * @return int
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function queueable_poll_after( $error, $fallback = 5 ) {
		$body = $this->queueable_error_body( $error );
		if ( empty( $body['job_id'] ) ) {
			return $this->queueable_retry_after( $error, $fallback );
		}

		return ! empty( $body['poll_after'] ) ? absint( $body['poll_after'] ) : absint( $fallback );
	}

	/**
	 * Returns true when one error reports an exhausted AI quota.
	 *
	 * @param WP_Error $error Error object.
	 *
	 * @return bool
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function is_quota_blocked_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$error_data = $error->get_error_data();

		return 'ic_ai_quota_blocked' === $error->get_error_code() && ( empty( $error_data['status'] ) || in_array( absint( $error_data['status'] ), array( 402, 429 ), true ) );
	}

	/**
	 * Returns the optional cap on simultaneously pending remote list-task jobs.
	 *
	 * @return int Cap on pending jobs; 0 means uncapped (purely reactive fill).
	 */
	private function task_pending_cap() {
		/**
		 * Filters the maximum number of pending remote jobs one list task keeps queued.
		 *
		 * @param int $cap Pending-jobs cap; 0 disables the cap.
		 */
		return max( 0, absint( apply_filters( 'ic_ai_list_task_pending_cap', 0 ) ) );
	}

	/**
	 * Returns a monotonic clock in seconds for the per-tick time budget.
	 *
	 * The wall clock can step back (for example under WSL), which would let a tick overrun its budget.
	 *
	 * @return float Seconds.
	 */
	private function task_clock() {
		return function_exists( 'hrtime' ) ? hrtime( true ) / 1e9 : microtime( true );
	}

	/**
	 * Returns the per-tick time budget for list-task remote calls.
	 *
	 * After the budget elapses the tick stops starting new remote calls; at
	 * least one remote call is always allowed per tick.
	 *
	 * @return int Time budget in seconds.
	 */
	private function task_time_budget() {
		/**
		 * Filters the per-tick time budget for list-task remote calls.
		 *
		 * @param int $budget Time budget in seconds.
		 */
		return max( 5, absint( apply_filters( 'ic_ai_list_task_time_budget', 40 ) ) );
	}

	/**
	 * Requests and stores one saved preview for a post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 * @param string            $job_id       Optional remote job ID.
	 * @param int               $batch_total    Total number of items in the surrounding batch.
	 * @param bool              $queue_only     Whether the fresh submit should only enqueue remotely.
	 * @param string            $batch_group_id Optional same-task batch group identifier for worker-side merging.
	 *
	 * @return array|WP_Error
	 */
	private function request_preview_for_post( $post_id, $integration, $job_id = '', $batch_total = 1, $queue_only = false, $batch_group_id = '' ) {
		$target      = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$integration = $target->integration();
		$ready       = $this->ensure_preview_request_ready( $target );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$job_id  = sanitize_text_field( (string) $job_id );
		$payload = '' === $job_id ? $this->collect_payload( $integration, $post_id, array() ) : array();
		$context = '' === $job_id ? $this->collect_context_payload( $integration, $post_id, array() ) : array();
		$result  = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, $batch_total, $queue_only, $batch_group_id, array(), false, '', array(), $post_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->save_preview_response( $post_id, $integration, $result );

		return $result;
	}

	/**
	 * Runs the request matching one taxonomy task operation.
	 *
	 * @param int          $term_id        Term ID.
	 * @param IC_AI_Target $target         Taxonomy target.
	 * @param array        $state          Normalized task state.
	 * @param string       $job_id         Optional remote job ID.
	 * @param int          $batch_total    Total number of items in the batch.
	 * @param bool         $queue_only     Whether a fresh request should only enqueue.
	 * @param string       $batch_group_id Same-task batch group identifier.
	 *
	 * @return array|WP_Error
	 */
	private function request_task_term( $term_id, $target, $state, $job_id = '', $batch_total = 1, $queue_only = false, $batch_group_id = '' ) {
		if ( 'refine' === ( $state['operation'] ?? '' ) ) {
			$expected = ! empty( $state['refine_snapshots'][ $term_id ] ) ? (string) $state['refine_snapshots'][ $term_id ] : '';
			return $this->request_refine_for_target( $term_id, $target, $job_id, $batch_total, $queue_only, $batch_group_id, $expected );
		}
		$readiness = $this->manager->client()->enhancement_readiness( $target );
		if ( is_wp_error( $readiness ) ) {
			return $readiness;
		}
		$payload = $this->collect_target_term_payload( $target, $term_id );
		$context = array_merge( $this->collect_context_payload( $target, $term_id, array() ), is_callable( $target->context_callback() ) ? (array) call_user_func( $target->context_callback(), $term_id, $target ) : array() );
		$result  = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, $batch_total, $queue_only, $batch_group_id );
		if ( ! is_wp_error( $result ) ) {
			$this->save_target_preview( $target, $term_id, $result ); }
		return $result;
	}

	/**
	 * Requests a refinement for one target object.
	 *
	 * @param int          $object_id         Object ID.
	 * @param IC_AI_Target $target             Target object.
	 * @param string       $job_id             Optional remote job ID.
	 * @param int          $batch_total        Total batch size.
	 * @param bool         $queue_only         Whether to queue only.
	 * @param string       $batch_group_id     Batch group identifier.
	 * @param string       $expected_signature Expected saved-answer signature.
	 *
	 * @return array|WP_Error
	 */
	private function request_refine_for_target( $object_id, $target, $job_id = '', $batch_total = 1, $queue_only = false, $batch_group_id = '', $expected_signature = '' ) {
		$saved      = $this->target_saved_preview( $target, $object_id );
		$qa_context = $this->saved_qa_context( $saved );
		$signature  = ! empty( $qa_context ) ? hash( 'sha256', (string) wp_json_encode( $saved ) ) : '';
		if ( '' === $expected_signature || '' === $signature || ! hash_equals( $expected_signature, $signature ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed after this refine task started.', 'ecommerce-product-catalog' ) ); }
		$payload = ! empty( $saved['fields'] ) && is_array( $saved['fields'] ) ? $saved['fields'] : $this->collect_target_term_payload( $target, $object_id );
		$context = array_merge( $this->collect_context_payload( $target, $object_id, array() ), is_callable( $target->context_callback() ) ? (array) call_user_func( $target->context_callback(), $object_id, $target ) : array() );
		$result  = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, $batch_total, $queue_only, $batch_group_id, $qa_context, true, '', array(), $object_id );
		if ( is_wp_error( $result ) ) {
			return $result; }
		$current_raw = get_term_meta( absint( $object_id ), self::SAVED_PREVIEW_META_KEY, true );
		$current     = is_array( $current_raw ) ? $current_raw : array();
		$current_sig = ! empty( $this->saved_qa_context( $current ) ) ? hash( 'sha256', (string) wp_json_encode( $current ) ) : '';
		if ( '' === $current_sig || ! hash_equals( $expected_signature, $current_sig ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed while this suggestion was being updated.', 'ecommerce-product-catalog' ) ); }
		$result['qa_answers']     = array();
		$normalized               = $this->normalize_preview_response( $target, $result );
		$normalized['target_key'] = $target->key();
		if ( false === update_term_meta( absint( $object_id ), self::SAVED_PREVIEW_META_KEY, wp_slash( $normalized ), $current_raw ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed before the updated suggestion could be stored.', 'ecommerce-product-catalog' ) ); }
		return $result;
	}

	/**
	 * Submits one post task request.
	 *
	 * @param int               $post_id       Post ID.
	 * @param IC_AI_Integration $integration   Integration.
	 * @param array             $state         Task state.
	 * @param string            $job_id        Existing job ID.
	 * @param int               $batch_total   Batch total.
	 * @param bool              $queue_only    Whether to queue only.
	 * @param string            $batch_group_id Batch group ID.
	 *
	 * @return array|WP_Error
	 */
	private function request_task_post( $post_id, $integration, $state, $job_id = '', $batch_total = 1, $queue_only = false, $batch_group_id = '' ) {
		if ( 'refine' === $state['operation'] ) {
			$expected_signature = ! empty( $state['refine_snapshots'][ $post_id ] ) ? (string) $state['refine_snapshots'][ $post_id ] : '';

			return $this->request_refine_for_post( $post_id, $integration, $job_id, $batch_total, $queue_only, $batch_group_id, $expected_signature );
		}

		return $this->request_preview_for_post( $post_id, $integration, $job_id, $batch_total, $queue_only, $batch_group_id );
	}

	/**
	 * Refines one saved answered draft and clears answers only after success.
	 *
	 * @param int               $post_id       Post ID.
	 * @param IC_AI_Integration $integration   Integration.
	 * @param string            $job_id        Optional remote job ID.
	 * @param int               $batch_total   Total number of items in the batch.
	 * @param bool              $queue_only    Whether a fresh request should only enqueue.
	 * @param string            $batch_group_id Same-task batch group identifier.
	 * @param string            $expected_signature Saved-draft signature captured at task start.
	 *
	 * @return array|WP_Error
	 */
	private function request_refine_for_post( $post_id, $integration, $job_id = '', $batch_total = 1, $queue_only = false, $batch_group_id = '', $expected_signature = '' ) {
		$target      = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$integration = $target->integration();
		$ready       = $this->ensure_preview_request_ready( $target );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$saved      = $this->saved_preview_response( $post_id, $integration );
		$qa_context = $this->saved_qa_context( $saved );
		$signature  = ! empty( $qa_context ) ? hash( 'sha256', (string) wp_json_encode( $saved ) ) : '';
		if ( '' === $expected_signature || '' === $signature || ! hash_equals( $expected_signature, $signature ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed after this refine task started.', 'ecommerce-product-catalog' ) );
		}

		$job_id  = sanitize_text_field( (string) $job_id );
		$payload = ! empty( $saved['fields'] ) && is_array( $saved['fields'] )
			? $saved['fields']
			: $this->collect_payload( $integration, $post_id, array() );
		$context = $this->collect_context_payload( $integration, $post_id, array() );
		$result  = $this->manager->client()->request_enhancement( $target, $payload, $context, $job_id, $batch_total, $queue_only, $batch_group_id, $qa_context, true, '', array(), $post_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$current_raw = IC_AI_Review_Item::from_post_draft( $post_id )->draft();
		if ( empty( $current_raw ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed while this suggestion was being updated.', 'ecommerce-product-catalog' ) );
		}
		$current_saved     = $this->normalize_preview_response( $integration, $current_raw );
		$current_signature = ! empty( $this->saved_qa_context( $current_saved ) ) ? hash( 'sha256', (string) wp_json_encode( $current_saved ) ) : '';
		if ( '' === $current_signature || ! hash_equals( $expected_signature, $current_signature ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed while this suggestion was being updated.', 'ecommerce-product-catalog' ) );
		}

		$result['qa_answers'] = array();
		$normalized_result    = $this->normalize_preview_response( $integration, $result );
		if ( false === update_post_meta( $post_id, self::SAVED_PREVIEW_META_KEY, wp_slash( $normalized_result ), $current_raw ) ) {
			return new WP_Error( 'ic_ai_refine_changed', __( 'The saved answers changed before the updated suggestion could be stored.', 'ecommerce-product-catalog' ) );
		}

		return $result;
	}

	/**
	 * Ensures one integration is ready for AI preview requests.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return true|WP_Error
	 */
	private function ensure_preview_request_ready( $integration ) {
		$target = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );

		return $this->manager->client()->enhancement_readiness( $target );
	}

	/**
	 * Applies one saved preview payload to the post.
	 *
	 * @param int               $post_id         Post ID.
	 * @param IC_AI_Integration $integration     Integration.
	 * @param array             $selected_fields Selected field keys.
	 * @param array             $field_values    Submitted field values.
	 *
	 * @return array|WP_Error
	 */
	private function apply_saved_preview_payload( $post_id, $integration, $selected_fields, $field_values ) {
		return $this->apply_review_item(
			IC_AI_Review_Item::from_post_draft( $post_id ),
			array(
				'integration'    => $integration,
				'fields'         => $selected_fields,
				'values'         => $field_values,
				'source_fields'  => array(),
				'source_choices' => array(),
			)
		);
	}

	/**
	 * Applies the selected parts of one review item to its post (the apply engine).
	 *
	 * @param IC_AI_Review_Item $item      Review item.
	 * @param array             $selection Keys: integration, fields (selected AI field keys), values (submitted AI field values), source_fields, source_choices.
	 *
	 * @return array|WP_Error
	 */
	private function apply_review_item( IC_AI_Review_Item $item, array $selection ) {
		$post_id         = $item->target_post_id;
		$integration     = $selection['integration'] ?? null;
		$selected_fields = $selection['fields'] ?? array();
		$field_values    = isset( $selection['values'] ) && is_array( $selection['values'] ) ? $selection['values'] : array();
		$saved           = $this->normalize_preview_response( $integration, $item->draft() );
		$available_keys  = ! empty( $saved['fields'] ) && is_array( $saved['fields'] ) ? array_keys( $saved['fields'] ) : array();
		$selected_fields = array_values( array_intersect( array_map( 'sanitize_text_field', (array) $selected_fields ), $available_keys ) );
		$selected_fields = $this->without_empty_values( $selected_fields, $field_values, $saved['fields'] );
		$source_fields   = isset( $selection['source_fields'] ) && is_array( $selection['source_fields'] ) ? array_values( array_filter( $selection['source_fields'], 'is_string' ) ) : array();
		$source_choices  = isset( $selection['source_choices'] ) && is_array( $selection['source_choices'] ) ? $selection['source_choices'] : array();
		$post_update     = array( 'ID' => $post_id );
		$post_dirty      = false;
		$enhanced        = false;

		$source_values = empty( $source_fields ) && empty( $source_choices ) ? array() : $this->review_source_values( $item, $integration, $source_fields, $source_choices );
		$skipped       = array();
		$skipped_keys  = array();
		foreach ( $source_values as $index => $source_value ) {
			if ( ! empty( $source_value['skipped'] ) ) {
				// Apply re-check: the field was edited after the suggestion was made, so its value stays.
				$skipped[]      = $source_value['label'];
				$skipped_keys[] = $source_value['key'];
				unset( $source_values[ $index ] );
			}
		}

		if ( empty( $selected_fields ) && empty( $source_values ) && empty( $skipped ) ) {
			return new WP_Error( 'ic_ai_no_fields', __( 'Select at least one suggested change to apply.', 'ecommerce-product-catalog' ) );
		}

		$this->start_managed_write( $post_id );

		foreach ( $selected_fields as $field_key ) {
			$field = $this->preview_field_definition( $integration, $field_key );
			if ( empty( $field ) ) {
				continue;
			}

			$value  = array_key_exists( $field_key, $field_values ) ? $field_values[ $field_key ] : $saved['fields'][ $field_key ];
			$result = $this->apply_saved_preview_field_to_post( $post_id, $field_key, $field, $value, $post_update, $post_dirty, $enhanced );
			if ( is_wp_error( $result ) ) {
				$this->finish_managed_write( $post_id );
				return $result;
			}
		}

		foreach ( $source_values as $source_value ) {
			$result = $this->apply_saved_preview_field_to_post( $post_id, $source_value['field_key'], $source_value['field'], $source_value['value'], $post_update, $post_dirty, $enhanced );
			if ( is_wp_error( $result ) ) {
				$this->finish_managed_write( $post_id );
				return $result;
			}
		}

		if ( $post_dirty ) {
			wp_update_post( $post_update );
		}

		$this->refresh_post_read_caches( $post_id );
		$this->delete_saved_preview_response( $post_id );
		if ( $enhanced ) {
			$this->mark_enhanced_state( $post_id, $integration );
		}
		$this->refresh_post_read_caches( $post_id );
		$this->finish_managed_write( $post_id );
		$this->record_stats_event(
			'ai_apply',
			array(
				'integration' => $integration instanceof IC_AI_Integration ? (string) $integration->plugin_slug() : '',
				'object'      => 'post',
				'object_id'   => absint( $post_id ),
				'field_count' => count( $selected_fields ) + count( $source_values ),
				'enhanced'    => $enhanced ? 1 : 0,
			)
		);

		$applied = array(
			'enhanced' => $enhanced,
		);
		if ( ! empty( $skipped ) ) {
			// Labels of the PDF values left out by the re-check; absent otherwise (today's result shape).
			$applied['skipped']      = $skipped;
			$applied['skipped_keys'] = $skipped_keys;
		}
		return $applied;
	}

	/**
	 * Returns the PDF values selected for applying, taken from the review item (never from the request).
	 *
	 * Only for a user who can use source documents on the post and only while the
	 * displayed facts are trusted (identity MATCH or INSUFFICIENT, or an applied override).
	 *
	 * @param IC_AI_Review_Item $item           Review item.
	 * @param mixed             $integration    Integration.
	 * @param array             $source_fields  Selected fill keys.
	 * @param array             $source_choices Choice key => option index.
	 * Each value carries the re-check: `skipped` is true when the field's live stored value no longer
	 * equals the `current` snapshot stored when the suggestion was made.
	 *
	 * @return array List of {key, field_key, field, value, label, skipped}.
	 */
	private function review_source_values( IC_AI_Review_Item $item, $integration, array $source_fields, array $source_choices ) {
		$target = $integration instanceof IC_AI_Integration ? $integration->target( 'post' ) : false;
		if ( ! $target instanceof IC_AI_Target || 'post' !== $target->kind() || ! $this->source_sidebar_available( $target, $item->target_post_id ) ) {
			return array();
		}
		$display = $item->source( $target );
		if ( ! is_array( $display ) || empty( $display['trusted'] ) ) {
			return array();
		}
		$picked = array();
		foreach ( $display['fills'] as $fill ) {
			if ( in_array( $fill['key'], $source_fields, true ) ) {
				$picked[ $fill['key'] ] = $fill['value'];
			}
		}
		foreach ( $display['choices'] as $choice ) {
			if ( isset( $source_choices[ $choice['key'] ] ) && is_int( $source_choices[ $choice['key'] ] ) && isset( $choice['options'][ $source_choices[ $choice['key'] ] ] ) ) {
				$picked[ $choice['key'] ] = $choice['options'][ $source_choices[ $choice['key'] ] ]['value'];
			}
		}
		$values   = array();
		$snapshot = isset( $display['current'] ) && is_array( $display['current'] ) ? $display['current'] : array();
		$live     = empty( $picked ) ? array() : IC_AI_Source_Document::current_values( $target, $item->target_post_id, IC_AI_Source_Document::stored_values( $target, $item->target_post_id ) );
		$labels   = empty( $picked ) ? array() : $this->source_schema_labels( $target, $item->target_post_id );
		foreach ( $picked as $key => $value ) {
			$key   = (string) $key;
			$field = $this->source_field_definition( $target, $key );
			if ( null === $field ) {
				continue;
			}
			$parts    = explode( '.', $key, 2 );
			$now      = isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? (string) $live[ $key ] : '';
			$then     = isset( $snapshot[ $key ] ) && is_scalar( $snapshot[ $key ] ) ? (string) $snapshot[ $key ] : '';
			$values[] = array(
				'key'       => $key,
				'field_key' => isset( $parts[1] ) ? $parts[1] : $parts[0],
				'field'     => $field,
				'value'     => (string) $value,
				'label'     => isset( $labels[ $key ] ) ? $labels[ $key ] : $key,
				'skipped'   => $now !== $then,
			);
		}
		return $values;
	}

	/**
	 * Whether an AI suggestion has no visible content.
	 *
	 * Null, false, a string without visible text once HTML comments and tags,
	 * entities and whitespace are removed, or an array whose values are all
	 * empty. '0' and 0 are not empty.
	 *
	 * @param mixed $value Suggested value.
	 *
	 * @return bool
	 */
	private function is_empty_suggestion( $value ) {
		if ( null === $value || false === $value ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! $this->is_empty_suggestion( $item ) ) {
					return false;
				}
			}
			return true;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$text = preg_replace( '/<!--.*?-->/s', '', $value );
		if ( null === $text ) {
			return false;
		}
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}\x{200B}]+/u', '', $text );

		return '' === $text;
	}

	/**
	 * Whether any saved suggestion field has visible content.
	 *
	 * @param mixed $fields Saved fields.
	 *
	 * @return bool
	 */
	private function has_non_empty_suggestion( $fields ) {
		foreach ( is_array( $fields ) ? $fields : array() as $value ) {
			if ( ! $this->is_empty_suggestion( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Drops selected fields whose value to write is empty.
	 *
	 * @param string[] $selected_fields Selected field keys.
	 * @param array    $field_values    Submitted values.
	 * @param array    $saved_fields    Saved suggestion values.
	 *
	 * @return string[]
	 */
	private function without_empty_values( array $selected_fields, array $field_values, $saved_fields ) {
		$saved_fields = is_array( $saved_fields ) ? $saved_fields : array();
		$kept         = array();
		foreach ( $selected_fields as $field_key ) {
			$value = array_key_exists( $field_key, $field_values ) ? $field_values[ $field_key ] : ( $saved_fields[ $field_key ] ?? null );
			if ( ! $this->is_empty_suggestion( $value ) ) {
				$kept[] = $field_key;
			}
		}
		return $kept;
	}

	/**
	 * Applies a saved preview to a taxonomy term using term fields/meta.
	 *
	 * @param IC_AI_Target $target          Taxonomy target.
	 * @param int          $term_id         Term ID.
	 * @param array        $selected_fields Selected field keys.
	 * @param array        $field_values    Submitted field values.
	 *
	 * @return array|WP_Error
	 */
	private function apply_saved_preview_to_term( $target, $term_id, $selected_fields, $field_values ) {
		$saved           = $this->target_saved_preview( $target, $term_id );
		$available       = isset( $saved['fields'] ) && is_array( $saved['fields'] ) ? array_keys( $saved['fields'] ) : array();
		$selected_fields = array_values( array_intersect( array_map( 'sanitize_key', (array) $selected_fields ), $available ) );
		$selected_fields = $this->without_empty_values( $selected_fields, is_array( $field_values ) ? $field_values : array(), $saved['fields'] ?? array() );
		if ( empty( $selected_fields ) ) {
			return new WP_Error( 'ic_ai_no_fields', __( 'Select at least one suggested change to apply.', 'ecommerce-product-catalog' ) );
		}
		$field_map = $this->target_field_map( $target );
		foreach ( $selected_fields as $field_key ) {
			$field = isset( $field_map[ $field_key ] ) && is_array( $field_map[ $field_key ] ) ? $field_map[ $field_key ] : array();
			$value = array_key_exists( $field_key, $field_values ) ? $field_values[ $field_key ] : $saved['fields'][ $field_key ];
			if ( 'html' === ( $field['value_type'] ?? $field['content_format'] ?? '' ) ) {
				$value = wp_kses_post( (string) $value );
			} else {
				$value = sanitize_text_field( (string) $value );
			}
			if ( ! $this->manager->client()->update_target_field_value( $target, $term_id, $field_key, $value ) ) {
				return new WP_Error( 'ic_ai_term_write_failed', __( 'A taxonomy field could not be saved; the suggestion was retained.', 'ecommerce-product-catalog' ) );
			}
		}
		delete_term_meta( $term_id, self::SAVED_PREVIEW_META_KEY );
		update_term_meta( $term_id, self::ENHANCED_META_KEY, 1 );
		update_term_meta( $term_id, self::ENHANCED_SIGNATURE_META_KEY, $this->target_term_signature( $target, $term_id ) );
		$this->record_stats_event(
			'ai_apply',
			array(
				'integration' => (string) $target->plugin_slug(),
				'target'      => (string) $target->key(),
				'object'      => 'term',
				'object_id'   => absint( $term_id ),
				'field_count' => count( $selected_fields ),
				'enhanced'    => 1,
			)
		);
		return array( 'enhanced' => true );
	}

	/**
	 * Builds a target-keyed taxonomy enhancement signature.
	 *
	 * @param IC_AI_Target $target  Taxonomy target.
	 * @param int          $term_id Term ID.
	 *
	 * @return string
	 */
	private function target_term_signature( $target, $term_id ) {
		$values = array( 'target_key' => $target->key() );
		foreach ( $this->target_field_map( $target ) as $key => $field ) {
			if ( 'term_field' === ( $field['type'] ?? '' ) ) {
				$term           = get_term( $term_id, $target->taxonomy() );
				$values[ $key ] = $term && isset( $field['term_field'] ) ? (string) $term->{ $field['term_field'] } : '';
			} elseif ( 'term_meta' === ( $field['type'] ?? '' ) ) {
				$values[ $key ] = (string) $this->manager->client()->target_field_value( $target, $term_id, $key );
			}
		}
		return hash( 'sha256', (string) wp_json_encode( $values ) );
	}

	/**
	 * Applies one saved preview field to the post record.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $field_key   Field key.
	 * @param array  $field       Field definition.
	 * @param mixed  $value       Preview value.
	 * @param array  $post_update Post update payload.
	 * @param bool   $post_dirty  Whether the post update payload changed.
	 * @param bool   $enhanced    Whether any field was applied.
	 *
	 * @return WP_Error|null
	 */
	private function apply_saved_preview_field_to_post( $post_id, $field_key, $field, $value, &$post_update, &$post_dirty, &$enhanced ) {
		$adapted = apply_filters(
			'ic_ai_apply_saved_preview_post_field',
			array(
				'handled' => false,
				'success' => false,
				'error'   => null,
			),
			$post_id,
			$field_key,
			$field,
			$value,
			$this
		);
		if ( is_array( $adapted ) && ! empty( $adapted['handled'] ) ) {
			if ( is_wp_error( $adapted['error'] ?? null ) ) {
				return $adapted['error'];
			}
			if ( empty( $adapted['success'] ) ) {
				return new WP_Error( 'ic_ai_field_apply_failed', __( 'The AI service request failed.', 'ecommerce-product-catalog' ) );
			}
			$enhanced = true;
			return null;
		}

		$type = $this->field_type( $field );

		if ( 'group' === $type ) {
			if ( is_string( $value ) ) {
				$decoded = json_decode( $value, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$value = $decoded;
				}
			}
			if ( ! is_array( $value ) || empty( $field['group_fields'] ) || ! is_array( $field['group_fields'] ) ) {
				return null;
			}

			foreach ( $field['group_fields'] as $group_key => $group_field ) {
				if ( ! array_key_exists( $group_key, $value ) ) {
					continue;
				}

				$result = $this->apply_saved_preview_field_to_post( $post_id, $group_key, $group_field, $value[ $group_key ], $post_update, $post_dirty, $enhanced );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}

			return null;
		}
		if ( 'taxonomy' === $type && ! empty( $field['taxonomy'] ) ) {
			$taxonomy_access = $this->validate_taxonomy_assignment_capability( $field['taxonomy'] );
			if ( is_wp_error( $taxonomy_access ) ) {
				return $taxonomy_access;
			}

			$this->apply_taxonomy_paths_to_post( $post_id, $field['taxonomy'], $value );
			$enhanced = true;

			return null;
		}
		if ( 'custom_meta' === $type || 'meta' === $type ) {
			$meta_key = ! empty( $field['meta_key'] ) ? (string) $field['meta_key'] : $field_key;
			update_post_meta( $post_id, $meta_key, sanitize_textarea_field( is_array( $value ) ? wp_json_encode( $value ) : (string) $value ) );
			$enhanced = true;

			return null;
		}
		if ( 'post_field' === $type && ! empty( $field['post_field'] ) ) {
			if ( 'post_title' === $field['post_field'] ) {
				$post_update['post_title'] = sanitize_text_field( (string) $value );
			} elseif ( 'post_content' === $field['post_field'] ) {
				$post_update['post_content'] = wp_kses_post( (string) $value );
			} else {
				$post_update[ $field['post_field'] ] = sanitize_textarea_field( (string) $value );
			}
			$post_dirty = true;
			$enhanced   = true;
		}

		return null;
	}

	/**
	 * Applies taxonomy paths to the post record.
	 *
	 * @param int          $post_id  Post ID.
	 * @param string       $taxonomy Taxonomy.
	 * @param string|array $value    Submitted value.
	 *
	 * @return void
	 */
	private function apply_taxonomy_paths_to_post( $post_id, $taxonomy, $value ) {
		$paths    = array();
		$term_ids = array();

		if ( is_string( $value ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', $value );
			foreach ( (array) $lines as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}
				$paths[] = array_map( 'trim', explode( '>', $line ) );
			}
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $path ) {
				$paths[] = is_array( $path ) ? $path : array_map( 'trim', explode( '>', (string) $path ) );
			}
		}

		$term_ids = $this->resolved_term_ids_from_paths( $taxonomy, $paths );
		wp_set_object_terms( $post_id, $term_ids, $taxonomy, false );
	}

	/**
	 * Resolves term IDs for hierarchical term paths.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param array  $paths    Term paths.
	 *
	 * @return int[]
	 */
	private function resolved_term_ids_from_paths( $taxonomy, $paths ) {
		$term_ids = array();

		foreach ( $paths as $path ) {
			$path    = is_array( $path ) ? $path : array();
			$parent  = 0;
			$term_id = 0;
			foreach ( $path as $name ) {
				$name = sanitize_text_field( (string) $name );
				if ( '' === $name ) {
					continue;
				}
				$existing = term_exists( $name, $taxonomy, $parent );
				if ( ! $existing ) {
					$taxonomy_object = get_taxonomy( $taxonomy );
					if ( ! $taxonomy_object || empty( $taxonomy_object->cap->manage_terms ) || ! current_user_can( $taxonomy_object->cap->manage_terms ) ) {
						$term_id = 0;
						break;
					}
					$existing = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
				}
				if ( is_wp_error( $existing ) ) {
					$term_id = 0;
					break;
				}
				$term_id = is_array( $existing ) ? absint( $existing['term_id'] ) : absint( $existing );
				$parent  = $term_id;
			}
			if ( $term_id ) {
				$term_ids[] = $term_id;
			}
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
	}

	/**
	 * Returns one preview-enabled field definition.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param string            $field_key   Field key.
	 *
	 * @return array
	 */
	private function preview_field_definition( $integration, $field_key ) {
		if ( $integration instanceof IC_AI_Target ) {
			$field = $this->target_field_map( $integration )[ $field_key ] ?? array();
			return is_array( $field ) ? $field : array();
		}
		$field_map = array_merge(
			$this->manager->client()->enabled_field_map( $integration ),
			$this->manager->client()->custom_meta_field_map( $integration, 'enhance' )
		);

		return ! empty( $field_map[ $field_key ] ) && is_array( $field_map[ $field_key ] ) ? $field_map[ $field_key ] : array();
	}

	/**
	 * Returns the enhancement state of one object.
	 *
	 * @param int                            $object_id Post ID or term ID.
	 * @param IC_AI_Integration|IC_AI_Target $context   Owning integration, or a taxonomy target for term objects.
	 *
	 * @return string 'none', 'current' or 'stale'.
	 */
	public function enhancement_state( $object_id, $context ) {
		$object_id = absint( $object_id );
		if ( ! $object_id ) {
			return 'none';
		}

		if ( $context instanceof IC_AI_Target && 'taxonomy' === $context->kind() ) {
			$term_flag      = get_term_meta( $object_id, self::ENHANCED_META_KEY, true );
			$term_signature = (string) get_term_meta( $object_id, self::ENHANCED_SIGNATURE_META_KEY, true );
			if ( empty( $term_flag ) ) {
				return 'none';
			}
			if ( '' === $term_signature ) {
				return 'stale';
			}

			return hash_equals( $term_signature, $this->target_term_signature( $context, $object_id ) ) ? 'current' : 'stale';
		}

		$integration = $context instanceof IC_AI_Target ? $context->integration() : $context;

		$flag      = get_post_meta( $object_id, self::ENHANCED_META_KEY, true );
		$signature = get_post_meta( $object_id, self::ENHANCED_SIGNATURE_META_KEY, true );
		if ( empty( $flag ) ) {
			return 'none';
		}
		if ( '' === $signature ) {
			return 'stale';
		}

		$current_signature = $this->current_enhancement_signature( $object_id, $integration );
		$signature         = (string) $signature;
		if ( hash_equals( $signature, $current_signature ) ) {
			return 'current';
		}
		if ( hash_equals( $signature, $this->compatible_enhancement_signature( $object_id, $integration ) ) ) {
			return 'current';
		}

		return hash_equals( $signature, $this->legacy_enhancement_signature( $object_id, $integration ) ) ? 'current' : 'stale';
	}

	/**
	 * Returns true when the post is still considered enhanced.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 *
	 * @return bool
	 */
	private function is_currently_enhanced( $post_id, $integration ) {
		return 'current' === $this->enhancement_state( $post_id, $integration );
	}

	/**
	 * Invalidates stale enhancement state after manual saves.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 * @param bool              $update       Whether the post was updated.
	 *
	 * @return void
	 */
	private function maybe_invalidate_enhanced_state( $post_id, $integration, $update ) {
		$post_id = absint( $post_id );
		if ( ! get_post_meta( $post_id, self::ENHANCED_META_KEY, true ) ) {
			unset( $this->pre_save_signatures[ $post_id ] );
			return;
		}
		if ( ! $update ) {
			unset( $this->pre_save_signatures[ $post_id ] );
			return;
		}

		$before_signature = isset( $this->pre_save_signatures[ $post_id ] ) ? (string) $this->pre_save_signatures[ $post_id ] : '';
		unset( $this->pre_save_signatures[ $post_id ] );
		if ( '' === $before_signature ) {
			return;
		}

		$current_signature = $this->current_enhancement_signature( $post_id, $integration );
		if ( ! hash_equals( $before_signature, $current_signature ) ) {
			delete_post_meta( $post_id, self::ENHANCED_META_KEY );
			delete_post_meta( $post_id, self::ENHANCED_SIGNATURE_META_KEY );
		}
	}

	/**
	 * Marks one post as AI enhanced.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 *
	 * @return void
	 */
	private function mark_enhanced_state( $post_id, $integration ) {
		$signature = $this->current_enhancement_signature( $post_id, $integration );
		if ( '' === $signature ) {
			return;
		}

		update_post_meta( $post_id, self::ENHANCED_META_KEY, 1 );
		update_post_meta( $post_id, self::ENHANCED_SIGNATURE_META_KEY, $signature );
	}

	/**
	 * Returns the current enhancement signature for one post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 *
	 * @return string
	 */
	private function current_enhancement_signature( $post_id, $integration ) {
		return $this->enhancement_signature( $post_id, $integration, 'canonical' );
	}

	/**
	 * Returns the compatibility enhancement signature for one post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 *
	 * @return string
	 */
	private function compatible_enhancement_signature( $post_id, $integration ) {
		return $this->enhancement_signature( $post_id, $integration, 'compatible' );
	}

	/**
	 * Returns the legacy enhancement signature for one post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 *
	 * @return string
	 */
	private function legacy_enhancement_signature( $post_id, $integration ) {
		return $this->enhancement_signature( $post_id, $integration, 'legacy' );
	}

	/**
	 * Returns one enhancement signature for a post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 * @param string            $mode         Signature normalization mode.
	 *
	 * @return string
	 */
	private function enhancement_signature( $post_id, $integration, $mode ) {
		$field_map          = array_merge(
			$this->manager->client()->enabled_field_map( $integration ),
			$this->manager->client()->custom_meta_field_map( $integration, 'enhance' )
		);
		$payload            = array();
		$include_taxonomies = 'canonical' === $mode;

		foreach ( $field_map as $field_key => $field ) {
			$type = $this->field_type( $field );
			if ( 'taxonomy' === $type && ! $include_taxonomies ) {
				continue;
			}

			$value = $this->collect_field_value( $field, $post_id, array() );
			if ( 'canonical' === $mode ) {
				$value = $this->normalize_signature_value( $field, $value );
			} elseif ( 'compatible' === $mode ) {
				$value = $this->compatible_signature_value( $value );
			}
			$payload[ $field_key ] = $value;
		}

		if ( empty( $payload ) ) {
			if ( empty( $field_map ) ) {
				return '';
			}

			$field_keys = array_map( 'sanitize_key', array_keys( $field_map ) );
			sort( $field_keys );

			return md5( wp_json_encode( array( 'taxonomy_only' => $field_keys ) ) );
		}

		ksort( $payload );

		return md5( wp_json_encode( array( 'fields' => $payload ) ) );
	}

	/**
	 * Normalizes one signature value for stable change detection.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Signature value.
	 *
	 * @return mixed
	 */
	private function normalize_signature_value( $field, $value ) {
		if ( is_array( $value ) ) {
			$normalized = array();
			foreach ( $value as $key => $item ) {
				$item_field = array();
				if ( ! empty( $field['group_fields'][ $key ] ) && is_array( $field['group_fields'][ $key ] ) ) {
					$item_field = $field['group_fields'][ $key ];
				}
				$normalized[ $key ] = $this->normalize_signature_value( $item_field, $item );
			}
			if ( $this->is_associative_array( $normalized ) ) {
				ksort( $normalized );
			}

			return $normalized;
		}
		if ( is_string( $value ) ) {
			return $this->normalize_string_signature_value( $field, $value );
		}
		if ( is_scalar( $value ) ) {
			return $value;
		}

		return null;
	}

	/**
	 * Normalizes one signature value using the pre-canonical compatibility rules.
	 *
	 * @param mixed $value Signature value.
	 *
	 * @return mixed
	 */
	private function compatible_signature_value( $value ) {
		if ( is_array( $value ) ) {
			$normalized = array();
			foreach ( $value as $key => $item ) {
				$normalized[ $key ] = $this->compatible_signature_value( $item );
			}
			if ( $this->is_associative_array( $normalized ) ) {
				ksort( $normalized );
			}

			return $normalized;
		}
		if ( is_string( $value ) ) {
			$value = str_replace( array( "\r\n", "\r" ), "\n", $value );

			return trim( $value );
		}
		if ( is_scalar( $value ) ) {
			return $value;
		}

		return null;
	}

	/**
	 * Normalizes one string signature value according to the field type.
	 *
	 * @param array  $field Field definition.
	 * @param string $value Field value.
	 *
	 * @return string
	 */
	private function normalize_string_signature_value( $field, $value ) {
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );

		if ( $this->is_rich_text_signature_field( $field ) ) {
			$value = wp_kses_post( $value );
			$value = preg_replace( '/>\s+</', '><', $value );
			$value = preg_replace( "/[ \t]+\n/", "\n", $value );
			$value = preg_replace( "/\n[ \t]+/", "\n", $value );
		}

		return trim( $value );
	}

	/**
	 * Returns true when the field stores rich-text content that WordPress may
	 * reformat without any user-visible change.
	 *
	 * @param array $field Field definition.
	 *
	 * @return bool
	 */
	private function is_rich_text_signature_field( $field ) {
		if ( empty( $field['type'] ) || 'post_field' !== $field['type'] || empty( $field['post_field'] ) ) {
			return false;
		}

		return in_array( $field['post_field'], array( 'post_content', 'post_excerpt' ), true );
	}

	/**
	 * Returns true when one array uses associative keys.
	 *
	 * @param array $items Array to inspect.
	 *
	 * @return bool
	 */
	private function is_associative_array( $items ) {
		if ( ! is_array( $items ) ) {
			return false;
		}
		if ( array() === $items ) {
			return false;
		}

		return array_keys( $items ) !== range( 0, count( $items ) - 1 );
	}

	/**
	 * Marks a post as being updated by AI apply logic.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function start_managed_write( $post_id ) {
		$this->managed_write_post_ids[ absint( $post_id ) ] = true;
	}

	/**
	 * Removes the managed-write marker for one post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function finish_managed_write( $post_id ) {
		unset( $this->managed_write_post_ids[ absint( $post_id ) ] );
	}

	/**
	 * Clears one post's read caches after managed writes.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 *
	 * @internal Also used by IC_AI_Bulk_Check.
	 */
	public function refresh_post_read_caches( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return;
		}

		clean_post_cache( $post_id );
		update_meta_cache( 'post', array( $post_id ) );
	}

	/**
	 * Returns true when the post is being updated by AI apply logic.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	private function is_managed_write( $post_id ) {
		return ! empty( $this->managed_write_post_ids[ absint( $post_id ) ] );
	}

	/**
	 * Builds the JS config for one field.
	 *
	 * @param array  $field     Field definition.
	 * @param string $field_key Field key.
	 *
	 * @return array
	 */
	private function js_field_config( $field, $field_key ) {
		$config = array(
			'key'   => sanitize_key( $field_key ),
			'type'  => isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'meta',
			'label' => isset( $field['label'] ) ? $field['label'] : $field_key,
		);
		if ( ! empty( $field['input_selector'] ) ) {
			$config['input_selector'] = $field['input_selector'];
		}
		if ( 'post_field' === $config['type'] && ! empty( $field['post_field'] ) ) {
			$config['post_field'] = sanitize_key( $field['post_field'] );
		}
		if ( ! empty( $field['editor'] ) && is_array( $field['editor'] ) ) {
			$config['editor'] = array_intersect_key(
				$field['editor'],
				array_flip( array( 'adapter', 'store', 'action', 'payload', 'meta_key' ) )
			);
		}
		if ( ! empty( $field['taxonomy'] ) ) {
			$config['taxonomy'] = $field['taxonomy'];
		}
		if ( 'group' === $config['type'] && ! empty( $field['group_fields'] ) && is_array( $field['group_fields'] ) ) {
			$config['group_fields'] = $field['group_fields'];
		}

		return $config;
	}

	/**
	 * Returns the current admin-screen post ID, if any.
	 *
	 * @param object|null $screen Current admin screen object.
	 *
	 * @return int
	 */
	private function current_admin_post_id( $screen = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen detection.
		if ( ! empty( $_GET['post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen detection.
			return absint( wp_unslash( $_GET['post'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only admin screen detection during save requests.
		if ( ! empty( $_POST['post_ID'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only admin screen detection during save requests.
			return absint( wp_unslash( $_POST['post_ID'] ) );
		}
		if ( is_object( $screen ) && ( empty( $screen->base ) || 'post' !== $screen->base ) ) {
			return 0;
		}

		$post = get_post();

		return $post instanceof WP_Post ? (int) $post->ID : 0;
	}

	/**
	 * Persists one normalized saved AI preview response for a post.
	 *
	 * @param int               $post_id      Post ID.
	 * @param IC_AI_Integration $integration  Integration.
	 * @param array             $raw_response Raw preview response.
	 *
	 * @return array
	 */
	private function save_preview_response( $post_id, $integration, $raw_response ) {
		$normalized = $this->normalize_preview_response( $integration, $raw_response );
		update_post_meta( $post_id, self::SAVED_PREVIEW_META_KEY, wp_slash( $normalized ) );

		return $normalized;
	}

	/**
	 * Returns one normalized saved AI preview response for a post.
	 *
	 * @param int               $post_id     Post ID.
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return array
	 */
	private function saved_preview_response( $post_id, $integration ) {
		$saved = IC_AI_Review_Item::from_post_draft( $post_id )->draft();
		if ( empty( $saved ) ) {
			return array();
		}

		return $this->normalize_preview_response( $integration, $saved );
	}

	/**
	 * Returns true when a saved draft has an answer matching a current question.
	 *
	 * @param int               $post_id     Post ID.
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return bool
	 */
	private function is_awaiting_refine( $post_id, $integration ) {
		$target = $integration instanceof IC_AI_Target ? $integration : ( is_object( $integration ) ? $integration->target( 'post' ) : false );
		$saved  = $target instanceof IC_AI_Target && 'taxonomy' === $target->kind() ? $this->target_saved_preview( $target, $post_id ) : $this->saved_preview_response( $post_id, $integration );
		return ! empty( $this->saved_qa_context( $saved ) );
	}

	/**
	 * Builds refine context from answers matched to current saved questions.
	 *
	 * @param array $saved Normalized saved preview.
	 *
	 * @return array
	 */
	private function saved_qa_context( $saved ) {
		if ( empty( $saved['questions'] ) || ! is_array( $saved['questions'] ) || empty( $saved['qa_answers'] ) || ! is_array( $saved['qa_answers'] ) ) {
			return array();
		}

		$qa_context = array();
		foreach ( $saved['questions'] as $question ) {
			$id     = ! empty( $question['id'] ) ? (string) $question['id'] : '';
			$answer = $id && isset( $saved['qa_answers'][ $id ] ) ? sanitize_text_field( (string) $saved['qa_answers'][ $id ] ) : '';
			if ( '' === $id || '' === $answer ) {
				continue;
			}
			$qa_context[] = array(
				'id'       => $id,
				'question' => isset( $question['question'] ) ? sanitize_text_field( (string) $question['question'] ) : '',
				'answer'   => $answer,
			);
		}

		return $qa_context;
	}

	/**
	 * Returns a deterministic signature for one currently eligible saved draft.
	 *
	 * @param int               $post_id     Post ID.
	 * @param IC_AI_Integration $integration Integration.
	 *
	 * @return string
	 */
	private function refine_saved_signature( $post_id, $integration ) {
		$target = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$saved  = 'taxonomy' === $target->kind() ? $this->target_saved_preview( $target, $post_id ) : $this->saved_preview_response( $post_id, $integration );
		if ( empty( $this->saved_qa_context( $saved ) ) ) {
			return '';
		}

		return hash( 'sha256', (string) wp_json_encode( $saved ) );
	}

	/**
	 * Returns true when a refine task still owns the saved draft snapshot.
	 *
	 * @param int               $post_id     Post ID.
	 * @param IC_AI_Integration $integration Integration.
	 * @param array             $state       Normalized task state.
	 *
	 * @return bool
	 */
	private function refine_task_snapshot_is_current( $post_id, $integration, $state ) {
		$expected = ! empty( $state['refine_snapshots'][ $post_id ] ) ? (string) $state['refine_snapshots'][ $post_id ] : '';
		$current  = $this->refine_saved_signature( $post_id, $integration );

		return '' !== $expected && '' !== $current && hash_equals( $expected, $current );
	}

	/**
	 * Deletes one saved AI preview response from a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function delete_saved_preview_response( $post_id ) {
		delete_post_meta( $post_id, self::SAVED_PREVIEW_META_KEY );
	}

	/**
	 * Normalizes one preview response to the editor-safe saved shape.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param array             $response    Raw response.
	 *
	 * @return array
	 */
	private function normalize_preview_response( $integration, $response ) {
		$response   = is_array( $response ) ? $response : array();
		$target     = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$allowed    = array_merge(
			$this->manager->client()->enabled_field_map( $target ),
			$this->manager->client()->custom_meta_field_map( $target, 'enhance' )
		);
		$normalized = array(
			'fields'     => array(),
			'meta'       => array(),
			'questions'  => array(),
			'qa_answers' => array(),
		);
		if ( ! empty( $response['fields'] ) && is_array( $response['fields'] ) ) {
			foreach ( $response['fields'] as $field_key => $value ) {
				if ( ! array_key_exists( $field_key, $allowed ) ) {
					continue;
				}

				$normalized['fields'][ $field_key ] = $this->normalize_preview_value( $value );
			}
		}
		if ( ! empty( $response['meta'] ) && is_array( $response['meta'] ) ) {
			$normalized['meta'] = $this->normalize_preview_value( $response['meta'] );
		}
		if ( ! empty( $response['questions'] ) && is_array( $response['questions'] ) ) {
			$normalized['questions'] = $this->normalize_preview_questions( $response['questions'] );
		}
		if ( ! empty( $response['qa_answers'] ) && is_array( $response['qa_answers'] ) ) {
			foreach ( $response['qa_answers'] as $question_id => $answer ) {
				$question_id = sanitize_text_field( (string) $question_id );
				if ( '' === $question_id ) {
					continue;
				}
				$normalized['qa_answers'][ $question_id ] = sanitize_text_field( (string) $answer );
			}
		}

		return $normalized;
	}

	/**
	 * Sanitizes clarifying questions for the saved preview shape.
	 *
	 * @param array $questions Raw questions payload.
	 *
	 * @return array
	 */
	private function normalize_preview_questions( $questions ) {
		if ( ! is_array( $questions ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $questions as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$question = isset( $entry['question'] ) ? sanitize_text_field( (string) $entry['question'] ) : '';
			if ( '' === $question ) {
				continue;
			}
			$id = isset( $entry['id'] ) ? sanitize_text_field( (string) $entry['id'] ) : '';
			if ( '' === $id ) {
				$id = 'q' . ( count( $normalized ) + 1 );
			}
			$suggestions = array();
			if ( ! empty( $entry['suggestions'] ) && is_array( $entry['suggestions'] ) ) {
				foreach ( $entry['suggestions'] as $suggestion ) {
					if ( count( $suggestions ) >= 2 ) {
						break;
					}
					$suggestion = sanitize_text_field( (string) $suggestion );
					if ( '' !== $suggestion ) {
						$suggestions[] = $suggestion;
					}
				}
			}

			$normalized[] = array(
				'id'          => $id,
				'question'    => $question,
				'suggestions' => $suggestions,
			);
		}

		return $normalized;
	}

	/**
	 * Normalizes one preview value recursively without stripping editor HTML.
	 *
	 * @param mixed $value Raw preview value.
	 *
	 * @return array|string
	 */
	private function normalize_preview_value( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			$normalized = array();
			foreach ( $value as $item_key => $item_value ) {
				$normalized[ $item_key ] = $this->normalize_preview_value( $item_value );
			}

			return $normalized;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( null === $value ) {
			return '';
		}

		return (string) $value;
	}

	/**
	 * Collects the outgoing AI payload from the submitted form.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Current post ID.
	 * @param array             $parsed      Parsed form fields.
	 *
	 * @return array
	 */
	private function collect_payload( $integration, $post_id, $parsed ) {
		$target    = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$payload   = array();
		$field_map = array_merge(
			$this->manager->client()->enabled_field_map( $integration ),
			$this->manager->client()->custom_meta_field_map( $integration, 'enhance' )
		);
		foreach ( $field_map as $field_key => $field ) {
			$field['target']    = $target;
			$field['field_key'] = $field_key;
			$value              = $this->collect_field_value( $field, $post_id, $parsed );
			if ( $this->should_include_payload_value( $field, $value ) ) {
				$payload[ $field_key ] = $value;
			}
		}

		return $payload;
	}

	/**
	 * Collects taxonomy target fields from a term and submitted editor values.
	 *
	 * @param IC_AI_Target $target   Taxonomy target.
	 * @param int          $term_id  Term ID.
	 * @param array        $parsed   Parsed form fields.
	 *
	 * @return array
	 */
	private function collect_target_term_payload( $target, $term_id, $parsed = array() ) {
		$term    = $this->request_target_object( $target, $term_id );
		$payload = array();
		if ( ! $term ) {
			return $payload;
		}
		$settings      = $this->manager->client()->target_settings( $target );
		$has_selection = array_key_exists( 'fields', $settings ) || array_key_exists( 'custom_enhance_meta', $settings );
		$selected      = array_unique( array_merge( (array) ( $settings['fields'] ?? array() ), (array) ( $settings['custom_enhance_meta'] ?? array() ) ) );
		$field_map     = array_merge( $this->target_field_map( $target ), (array) $this->manager->client()->custom_meta_field_map( $target, 'enhance' ) );
		foreach ( $field_map as $field_key => $field ) {
			if ( $has_selection && ! in_array( $field_key, $selected, true ) ) {
				continue; }
			$type  = $field['type'] ?? '';
			$value = '';
			if ( 'term_field' === $type ) {
				$field_name = (string) ( $field['term_field'] ?? $field_key );
				$value      = isset( $parsed[ $field_name ] ) ? sanitize_text_field( $parsed[ $field_name ] ) : ( isset( $term->{ $field_name } ) ? $term->{ $field_name } : '' );
				if ( 'description' === $field_name && isset( $parsed['description'] ) ) {
					$value = wp_kses_post( $parsed['description'] );
				}
			} elseif ( in_array( $type, array( 'term_meta', 'extension', 'post_meta' ), true ) ) {
				$value = $this->manager->client()->target_field_value( $target, $term_id, $field_key );
			}
			if ( 'html' === ( $field['value_type'] ?? $field['content_format'] ?? '' ) ) {
				$value = wp_kses_post( (string) $value );
			}
			if ( ( '' !== $value && array() !== $value ) || ( $has_selection && in_array( $field_key, $selected, true ) ) ) {
				$payload[ $field_key ] = $value;
			}
		}
		return $payload;
	}

	/**
	 * Collects the reference-only context payload from preserve-mode fields.
	 *
	 * Only non-empty values are included; context data is never generated.
	 *
	 * @param IC_AI_Integration $integration Integration.
	 * @param int               $post_id     Current post ID.
	 * @param array             $parsed      Parsed form fields.
	 *
	 * @return array
	 */
	private function collect_context_payload( $integration, $post_id, $parsed ) {
		$target    = $integration instanceof IC_AI_Target ? $integration : $integration->target( 'post' );
		$context   = array();
		$field_map = array_merge(
			$this->manager->client()->context_field_map( $integration ),
			$this->manager->client()->custom_meta_field_map( $integration, 'context' )
		);
		$is_post   = $target instanceof IC_AI_Target && 'post' === $target->kind();
		$labels    = null;
		foreach ( $field_map as $field_key => $field ) {
			$field['target']    = $target;
			$field['field_key'] = $field_key;
			$value              = $this->collect_field_value( $field, $post_id, $parsed );
			if ( $is_post ) {
				$value = $this->context_stored_meta_value( $field, $post_id, $value );
			}
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			if ( $is_post ) {
				$value = $this->labelled_context_value( (string) $field_key, $field, $value, $target, $post_id, $labels );
				if ( null === $value || '' === $value || array() === $value ) {
					continue;
				}
			}

			$context[ $field_key ] = $value;
		}

		return $context;
	}

	/**
	 * Returns the stored meta value of a context field the form or the target lookup left empty.
	 *
	 * Bulk runs and the block editor post no form, and the target lookup does not
	 * read plain meta fields (weight, SKU, MPN, price, custom context meta).
	 *
	 * @param array $field   Field definition.
	 * @param int   $post_id Post ID.
	 * @param mixed $value   Collected value.
	 * @return mixed
	 */
	private function context_stored_meta_value( $field, $post_id, $value ) {
		$type = isset( $field['type'] ) ? $field['type'] : 'meta';
		if ( ( null !== $value && '' !== $value ) || ! in_array( $type, array( 'meta', 'custom_meta', 'post_meta' ), true ) || empty( $field['meta_key'] ) || absint( $post_id ) < 1 ) {
			return $value;
		}
		$stored = get_post_meta( absint( $post_id ), (string) $field['meta_key'], true );
		if ( ! is_scalar( $stored ) || is_bool( $stored ) || '' === trim( (string) $stored ) ) {
			return $value;
		}
		return sanitize_text_field( (string) $stored );
	}

	/**
	 * Returns a context value with its label and unit, as the AI should read it.
	 *
	 * A measured value gets its unit ("4.2 kg"). A fillable group without fixed
	 * source labels (product attributes) becomes "Label: value[ unit]" strings.
	 *
	 * @param string       $field_key Field key.
	 * @param array        $field     Field definition.
	 * @param mixed        $value     Collected value.
	 * @param IC_AI_Target $target    Target.
	 * @param int          $post_id   Post ID.
	 * @param array|null   $labels    Schema labels and units of the post (filled on first use).
	 * @return mixed
	 */
	private function labelled_context_value( $field_key, $field, $value, $target, $post_id, &$labels ) {
		$type = isset( $field['type'] ) ? $field['type'] : 'meta';
		if ( 'group' !== $type ) {
			$unit = isset( $field['source_unit'] ) && is_string( $field['source_unit'] ) ? trim( $field['source_unit'] ) : '';
			$kind = isset( $field['source_value_kind'] ) ? $field['source_value_kind'] : '';
			if ( '' !== $unit && in_array( $kind, array( 'measure', 'number' ), true ) && is_scalar( $value ) && ! is_bool( $value ) ) {
				return $this->value_with_unit( (string) $value, $unit );
			}
			return $value;
		}
		if ( empty( $field['source_fillable'] ) || ! empty( $field['source_labels'] ) || ! is_array( $value ) || empty( $field['group_fields'] ) || ! is_array( $field['group_fields'] ) ) {
			return $value;
		}
		if ( null === $labels ) {
			$labels = array(
				'labels' => array(),
				'units'  => array(),
			);
			if ( class_exists( 'IC_AI_Source_Schema', false ) && IC_AI_Source_Schema::source_available() ) {
				foreach ( IC_AI_Source_Schema::schema_for( $target, $post_id ) as $entry ) {
					if ( isset( $entry['key'], $entry['label'] ) && is_string( $entry['label'] ) && '' !== $entry['label'] ) {
						$labels['labels'][ $entry['key'] ] = $entry['label'];
					}
				}
				$labels['units'] = IC_AI_Source_Schema::store_units( $target, $post_id );
			}
		}
		$items = array();
		foreach ( $field['group_fields'] as $sub_key => $sub_field ) {
			if ( ! array_key_exists( $sub_key, $value ) ) {
				continue;
			}
			$sub_value = $value[ $sub_key ];
			if ( is_array( $sub_value ) ) {
				$sub_value = implode( ', ', array_filter( array_map( 'trim', array_map( 'strval', array_filter( $sub_value, 'is_scalar' ) ) ), 'strlen' ) );
			}
			if ( ! is_scalar( $sub_value ) || is_bool( $sub_value ) || '' === trim( (string) $sub_value ) ) {
				continue;
			}
			$sub_value = trim( (string) $sub_value );
			$key       = $field_key . '.' . $sub_key;
			if ( isset( $labels['labels'][ $key ] ) ) {
				$label = $labels['labels'][ $key ];
				if ( isset( $labels['units'][ $key ] ) && is_string( $labels['units'][ $key ] ) && '' !== trim( $labels['units'][ $key ] ) ) {
					$sub_value = $this->value_with_unit( $sub_value, trim( $labels['units'][ $key ] ) );
				}
			} elseif ( is_array( $sub_field ) && isset( $sub_field['label'] ) && is_string( $sub_field['label'] ) && '' !== $sub_field['label'] ) {
				$label = $sub_field['label'];
			} else {
				$label = (string) $sub_key;
			}
			$items[] = $label . ': ' . $sub_value;
		}
		return $items;
	}

	/**
	 * Appends a unit to a plain number that doesn't carry it yet.
	 *
	 * @param string $value Value.
	 * @param string $unit  Unit.
	 * @return string
	 */
	private function value_with_unit( $value, $unit ) {
		$trimmed = trim( $value );
		if ( ! preg_match( '/^-?\d+(?:[.,]\d+)?$/', $trimmed ) ) {
			return $value;
		}
		return $trimmed . ' ' . $unit;
	}

	/**
	 * Collects a single field value.
	 *
	 * @param array $field   Field definition.
	 * @param int   $post_id Post ID.
	 * @param array $parsed  Parsed form data.
	 *
	 * @return mixed
	 */
	private function collect_field_value( $field, $post_id, $parsed ) {
		$adapted = apply_filters(
			'ic_ai_collect_field_value',
			array(
				'handled' => false,
				'value'   => null,
			),
			$field,
			$post_id,
			$parsed,
			$this
		);
		if ( is_array( $adapted ) && ! empty( $adapted['handled'] ) ) {
			return $adapted['value'] ?? null;
		}

		$type = isset( $field['type'] ) ? $field['type'] : 'meta';
		if ( 'post_field' === $type ) {
			$form_key = ! empty( $field['form_field'] ) ? $field['form_field'] : '';
			if ( $form_key && isset( $parsed[ $form_key ] ) ) {
				return is_array( $parsed[ $form_key ] ) ? $parsed[ $form_key ] : wp_kses_post( $parsed[ $form_key ] );
			}
			if ( $post_id ) {
				$post       = get_post( $post_id );
				$post_field = ! empty( $field['post_field'] ) ? (string) $field['post_field'] : '';
				if ( $post instanceof WP_Post && '' !== $post_field && property_exists( $post, $post_field ) ) {
					return $post->{ $post_field };
				}
			}
		} elseif ( in_array( $type, array( 'meta', 'custom_meta', 'post_meta', 'term_meta', 'extension' ), true ) ) {
			$form_key = ! empty( $field['form_field'] ) ? $field['form_field'] : ( ! empty( $field['meta_key'] ) ? $field['meta_key'] : '' );
			if ( $form_key && isset( $parsed[ $form_key ] ) ) {
				return is_array( $parsed[ $form_key ] ) ? $parsed[ $form_key ] : sanitize_text_field( $parsed[ $form_key ] );
			}
			if ( $post_id && ! empty( $field['target'] ) && $field['target'] instanceof IC_AI_Target ) {
				return $this->manager->client()->target_field_value( $field['target'], $post_id, $field['field_key'] ?? '' );
			}
			if ( $post_id && ! empty( $field['meta_key'] ) ) {
				return get_post_meta( $post_id, $field['meta_key'], true );
			}
		} elseif ( 'group' === $type && ! empty( $field['group_fields'] ) && is_array( $field['group_fields'] ) ) {
			$group = array();
			foreach ( $field['group_fields'] as $group_key => $group_field ) {
				$group_value = $this->collect_field_value( $group_field, $post_id, $parsed );
				if ( $this->should_include_payload_value( $group_field, $group_value ) ) {
					$group[ $group_key ] = $group_value;
				}
			}

			return $group;
		} elseif ( 'taxonomy' === $type && ! empty( $field['taxonomy'] ) ) {
			$paths     = array();
			$tax_input = isset( $parsed['tax_input'][ $field['taxonomy'] ] ) ? $parsed['tax_input'][ $field['taxonomy'] ] : array();
			if ( ! is_array( $tax_input ) && is_string( $tax_input ) ) {
				$tax_input = array_map( 'trim', explode( ',', $tax_input ) );
			}
			if ( ! empty( $tax_input ) ) {
				foreach ( $tax_input as $term_id ) {
					$term = get_term( absint( $term_id ), $field['taxonomy'] );
					if ( $term && ! is_wp_error( $term ) ) {
						$paths[] = $this->taxonomy_path( $term );
					}
				}
			} elseif ( $post_id ) {
				$terms = wp_get_object_terms( $post_id, $field['taxonomy'] );
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						$paths[] = $this->taxonomy_path( $term );
					}
				}
			}

			return array_values( array_filter( $paths ) );
		}

		return null;
	}

	/**
	 * Returns whether one collected field value should be sent to the AI request.
	 *
	 * Empty rewriteable fields and taxonomy suggestions are preserved so AI can
	 * generate missing content. Preserve-only factual fields still skip empty values.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Collected value.
	 *
	 * @return bool
	 */
	private function should_include_payload_value( $field, $value ) {
		if ( null === $value ) {
			return false;
		}
		if ( '' !== $value && array() !== $value ) {
			return true;
		}

		return $this->allows_empty_generation( $field );
	}

	/**
	 * Returns whether one field should be sent even when its current value is empty.
	 *
	 * @param array $field Field definition.
	 *
	 * @return bool
	 */
	private function allows_empty_generation( $field ) {
		if ( ! is_array( $field ) ) {
			return false;
		}

		$mode = $this->field_enhancement_mode( $field );
		if ( in_array( $mode, array( 'rewrite', 'suggest_taxonomy' ), true ) ) {
			return true;
		}

		if ( 'group' !== $this->field_type( $field ) || empty( $field['group_fields'] ) || ! is_array( $field['group_fields'] ) ) {
			return false;
		}

		foreach ( $field['group_fields'] as $group_field ) {
			if ( $this->allows_empty_generation( $group_field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolves the normalized enhancement mode for one field.
	 *
	 * Thin wrapper around the shared client-side derivation.
	 *
	 * @param array $field Field definition.
	 *
	 * @return string
	 */
	private function field_enhancement_mode( $field ) {
		return $this->manager->client()->field_enhancement_mode( $field );
	}

	/**
	 * Returns the normalized field type.
	 *
	 * @param array $field Field definition.
	 *
	 * @return string
	 */
	private function field_type( $field ) {
		return ! empty( $field['type'] ) ? sanitize_key( (string) $field['type'] ) : 'meta';
	}

	/**
	 * Returns a hierarchical taxonomy path.
	 *
	 * @param WP_Term $term Term.
	 *
	 * @return array
	 */
	private function taxonomy_path( $term ) {
		$path = array( $term->name );
		while ( ! empty( $term->parent ) ) {
			$term = get_term( $term->parent, $term->taxonomy );
			if ( ! $term || is_wp_error( $term ) ) {
				break;
			}
			array_unshift( $path, $term->name );
		}

		return $path;
	}
}
