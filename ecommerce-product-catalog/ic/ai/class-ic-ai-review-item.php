<?php
/**
 * Reviewable AI post suggestion.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_Review_Item', false ) ) {

	/**
	 * One reviewable post suggestion: the saved AI draft plus the PDF facts read for the post.
	 *
	 * Built only through from_post_draft(); the review screen, the sidebar form, refine,
	 * the bulk review counts and the apply engine read the saved draft through it.
	 */
	final class IC_AI_Review_Item {
		/**
		 * Operation.
		 *
		 * @var string
		 */
		public $op = 'update';

		/**
		 * Target key stored with the draft ('' when none).
		 *
		 * @var string
		 */
		public $target_key = '';

		/**
		 * Post the suggestion is for.
		 *
		 * @var int
		 */
		public $target_post_id = 0;

		/**
		 * Candidate post IDs (unused for post drafts).
		 *
		 * @var int[]
		 */
		public $candidate_post_ids = array();

		/**
		 * Source references: content_sha256, item_id, bundle_id per source.
		 *
		 * @var array
		 */
		public $source_refs = array();

		/**
		 * Proposal: AI fields, the source classification, unmapped facts and questions.
		 *
		 * @var array
		 */
		public $proposal = array(
			'fields'            => array(),
			'source_classified' => null,
			'unmapped'          => array(),
			'questions'         => array(),
		);

		/**
		 * Review state.
		 *
		 * @var string
		 */
		public $state = 'pending';

		/**
		 * Apply idempotency key (reserved, always null).
		 *
		 * @var string|null
		 */
		public $apply_idempotency_key = null;

		/**
		 * Source origin key (reserved, always null).
		 *
		 * @var string|null
		 */
		public $source_origin_key = null;

		/**
		 * Batch reference (reserved, always null).
		 *
		 * @var string|null
		 */
		public $batch_ref = null;

		/**
		 * Raw stored draft meta.
		 *
		 * @var array
		 */
		private $draft = array();

		/**
		 * Whether source() already ran.
		 *
		 * @var bool
		 */
		private $source_loaded = false;

		/**
		 * Use from_post_draft().
		 */
		private function __construct() {
		}

		/**
		 * Builds the review item from a post's saved draft. Reads only the draft meta.
		 *
		 * @param int $post_id Post ID.
		 * @return IC_AI_Review_Item
		 */
		public static function from_post_draft( $post_id ) {
			$item                 = new self();
			$item->target_post_id = absint( $post_id );
			$draft                = $item->target_post_id ? get_post_meta( $item->target_post_id, IC_AI_Admin::SAVED_PREVIEW_META_KEY, true ) : array();
			$item->draft          = is_array( $draft ) ? $draft : array();
			if ( isset( $item->draft['fields'] ) && is_array( $item->draft['fields'] ) ) {
				$item->proposal['fields'] = $item->draft['fields'];
			}
			if ( isset( $item->draft['questions'] ) && is_array( $item->draft['questions'] ) ) {
				$item->proposal['questions'] = $item->draft['questions'];
			}
			$item->target_key = isset( $item->draft['target_key'] ) && is_string( $item->draft['target_key'] ) ? $item->draft['target_key'] : '';
			return $item;
		}

		/**
		 * Returns the raw stored draft (array() when missing or not an array).
		 *
		 * @return array
		 */
		public function draft() {
			return $this->draft;
		}

		/**
		 * Returns the display classification of the post's PDF facts, or null.
		 *
		 * @param IC_AI_Target $target Post target.
		 * @return array|null
		 */
		public function source( $target ) {
			if ( $this->source_loaded ) {
				return $this->proposal['source_classified'];
			}
			$this->source_loaded = true;
			if ( ! class_exists( 'IC_AI_Source_Document', false ) ) {
				return null;
			}
			$display = IC_AI_Source_Document::display( $target, $this->target_post_id );
			if ( ! is_array( $display ) ) {
				return null;
			}
			$this->proposal['source_classified'] = $display;
			$this->proposal['unmapped']          = isset( $display['unmapped'] ) && is_array( $display['unmapped'] ) ? $display['unmapped'] : array();
			$entry                               = IC_AI_Source_Document::entry( $this->target_post_id );
			$bundle                              = is_array( $entry ) && isset( $entry['analysis']['bundle'] ) && is_array( $entry['analysis']['bundle'] ) ? $entry['analysis']['bundle'] : array();
			if ( ! empty( $bundle ) ) {
				$this->source_refs = array(
					array(
						'content_sha256' => isset( $bundle['source']['content_sha256'] ) ? (string) $bundle['source']['content_sha256'] : '',
						'item_id'        => isset( $bundle['item']['id'] ) ? (string) $bundle['item']['id'] : '',
						'bundle_id'      => isset( $bundle['bundle_id'] ) ? (string) $bundle['bundle_id'] : '',
					),
				);
			}
			return $display;
		}
	}
}
