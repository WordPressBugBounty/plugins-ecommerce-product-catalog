<?php
/**
 * Source document storage, cost prediction and pre-checks of AI targets.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_Source_Document', false ) ) {
	/**
	 * Reads the cached active plan for source document limits and credit costs,
	 * predicts the credits of an Enhance run with a source document, pre-checks
	 * file sizes and maps HTTP 413 responses.
	 *
	 * Registers no hooks and makes no remote call. Errors carry codes and data
	 * only; the caller owns the wording.
	 */
	class IC_AI_Source_Document {
		/**
		 * Source map meta key.
		 */
		const SOURCES_META_KEY = '_ic_ai_sources';

		/**
		 * Post meta of the read results of files that were removed or replaced on this post,
		 * keyed by content hash, so re-attaching the same file reuses its saved facts.
		 */
		const RETIRED_META_KEY = '_ic_ai_source_retired';

		/**
		 * Number of retired read results kept per post.
		 */
		const RETIRED_LIMIT = 3;

		/**
		 * Post meta of the values applied from "Check against PDF" (an audit list, never shown).
		 */
		const APPLIED_META_KEY = '_ic_ai_source_applied';

		/**
		 * Post meta of a "Keep as is" decision of the bulk check {v, fp, user, time}, bound to a fingerprint.
		 */
		const KEPT_META_KEY = '_ic_ai_source_kept';

		/**
		 * Number of applied-value entries kept per post (the last ones).
		 */
		const APPLIED_LIMIT = 50;

		/**
		 * Known Enhance intents.
		 */
		const INTENTS = array( 'enhance', 'refine', 'analyze_again', 'override_regenerate' );

		/**
		 * Supported source media type.
		 */
		const MEDIA_TYPE = 'application/pdf';

		/**
		 * Prefix of a service-signed facts bundle signature.
		 */
		const SIGNATURE_PREFIX = 'icsf1.';

		/**
		 * Seconds a service facts hint must still be valid to predict the reused cost.
		 */
		const SERVICE_CACHE_MARGIN = 900;

		/**
		 * Longest accepted service facts hint, in seconds from now.
		 */
		const SERVICE_CACHE_MAX_AGE = 604800;

		/**
		 * Prefix of a source ID.
		 */
		const SOURCE_ID_PREFIX = 'src_';

		/**
		 * Bytes searched for the PDF signature.
		 */
		const MAGIC_WINDOW = 1024;

		/**
		 * Maximum bytes of one current value sent to the service.
		 */
		const CURRENT_VALUE_BYTES = 1024;

		/**
		 * Read refusal codes that are kept on the source until it changes.
		 */
		const READ_ERROR_CODES = array( 'ic_ai_source_image_only', 'ic_ai_source_encrypted', 'ic_ai_source_malformed', 'ic_ai_source_too_many_pages', 'ic_ai_source_too_many_tokens', 'ic_ai_source_cost_limit', 'ic_ai_source_extraction_failed' );

		/**
		 * Returns the cached active plan.
		 *
		 * @return array
		 */
		public static function active_plan() {
			if ( ! function_exists( 'ic_ai_manager' ) ) {
				return array();
			}
			$settings = ic_ai_manager()->client()->site_settings();
			return isset( $settings['active_plan'] ) && is_array( $settings['active_plan'] ) ? $settings['active_plan'] : array();
		}

		/**
		 * Returns the credit costs of the plan.
		 *
		 * @param array|null $plan Plan, or null for the cached active plan.
		 * @return array {enhance: int, source_analysis: int|null}.
		 */
		public static function credit_costs( $plan = null ) {
			$plan  = self::plan( $plan );
			$costs = isset( $plan['credit_costs'] ) && is_array( $plan['credit_costs'] ) ? $plan['credit_costs'] : array();

			$enhance         = isset( $costs['enhance'] ) ? self::positive_int( $costs['enhance'] ) : 0;
			$source_analysis = isset( $costs['source_analysis'] ) ? self::positive_int( $costs['source_analysis'] ) : 0;
			return array(
				'enhance'         => $enhance ? $enhance : 1,
				'source_analysis' => $source_analysis ? $source_analysis : null,
			);
		}

		/**
		 * Returns the source document capability of the plan.
		 *
		 * @param array|null $plan Plan, or null for the cached active plan.
		 * @return array {available, reason, max_file_size, max_pages, max_tokens, max_sources, normalizer, facts_version}.
		 */
		public static function capability( $plan = null ) {
			$plan      = self::plan( $plan );
			$documents = isset( $plan['source_documents'] ) && is_array( $plan['source_documents'] ) ? $plan['source_documents'] : array();

			$normalizers = isset( $documents['normalizers'] ) && is_array( $documents['normalizers'] ) ? $documents['normalizers'] : array();
			$media_types = isset( $documents['media_types'] ) && is_array( $documents['media_types'] ) ? $documents['media_types'] : array();
			$operations  = isset( $documents['operations'] ) && is_array( $documents['operations'] ) ? $documents['operations'] : array();

			$capability = array(
				'available'     => false,
				'reason'        => '',
				'max_file_size' => isset( $documents['max_file_size'] ) ? self::positive_int( $documents['max_file_size'] ) : 0,
				'max_pages'     => isset( $documents['max_pages'] ) ? self::positive_int( $documents['max_pages'] ) : 0,
				'max_tokens'    => isset( $documents['max_tokens'] ) ? self::positive_int( $documents['max_tokens'] ) : 0,
				'max_sources'   => isset( $documents['max_sources'] ) ? self::positive_int( $documents['max_sources'] ) : 0,
				'normalizer'    => isset( $normalizers[ self::MEDIA_TYPE ] ) && is_string( $normalizers[ self::MEDIA_TYPE ] ) ? $normalizers[ self::MEDIA_TYPE ] : '',
				'facts_version' => isset( $documents['facts_version'] ) && is_string( $documents['facts_version'] ) ? $documents['facts_version'] : '',
			);

			$costs = self::credit_costs( $plan );
			if ( ! class_exists( 'IC_AI_Source_Schema', false ) || ! IC_AI_Source_Schema::source_available() ) {
				$capability['reason'] = 'source_module_missing';
			} elseif ( null === $costs['source_analysis'] ) {
				$capability['reason'] = 'no_credit_costs';
			} elseif ( empty( $documents ) || ! isset( $documents['enabled'] ) || 1 !== self::positive_int( $documents['enabled'] ) ) {
				$capability['reason'] = 'not_in_plan';
			} elseif (
				$capability['max_file_size'] < 1
				|| $capability['max_sources'] < 1
				|| ! in_array( self::MEDIA_TYPE, $media_types, true )
				|| '' === $capability['normalizer']
				|| '' === $capability['facts_version']
				|| ! in_array( 'enhance', $operations, true )
			) {
				$capability['reason'] = 'unsupported';
			}
			$capability['available'] = '' === $capability['reason'];
			return $capability;
		}

		/**
		 * Whether the plan offers "Check against PDF": documents are available and the
		 * service advertises both classify and extract.
		 *
		 * @param array|null $plan Plan, or null for the cached active plan.
		 * @return bool
		 */
		public static function check_available( $plan = null ) {
			$plan = self::plan( $plan );
			if ( empty( self::capability( $plan )['available'] ) ) {
				return false;
			}
			$operations = isset( $plan['source_documents']['operations'] ) && is_array( $plan['source_documents']['operations'] ) ? $plan['source_documents']['operations'] : array();
			return in_array( 'classify', $operations, true ) && in_array( 'extract', $operations, true );
		}

		/**
		 * Returns the credits a check against the PDF is predicted to use.
		 *
		 * 0 when the stored facts are valid for the current file (classify) or the
		 * service still keeps this file's facts; otherwise the reading cost (extract).
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @return int
		 */
		public static function check_credits( $target, $post_id ) {
			$costs   = self::credit_costs();
			$reading = (int) $costs['source_analysis'];
			$sources = self::sources( $post_id );
			$source  = ! empty( $sources ) ? $sources[0] : null;
			if ( null === $source ) {
				return $reading;
			}
			$capability = self::capability();
			$file       = self::file_state( $post_id );
			if ( empty( $file['exists'] ) || $file['content_sha256'] !== $source['content_sha256'] ) {
				return $reading;
			}
			if ( self::bundle_valid( $target, $post_id, $source, $capability ) || self::service_facts_cached( $target, $post_id, $capability ) ) {
				return 0;
			}
			return $reading;
		}

		/**
		 * Returns the validated sources of a post in map order.
		 *
		 * @param int $post_id Post ID.
		 * @return array Each {source_id, content_sha256, media_type, item_id, reanalyze, bundle}.
		 */
		public static function sources( $post_id ) {
			$post_id = absint( $post_id );
			if ( ! $post_id ) {
				return array();
			}
			$map = get_post_meta( $post_id, self::SOURCES_META_KEY, true );
			if ( ! is_array( $map ) || ! isset( $map['v'] ) || 1 !== (int) $map['v'] || ! isset( $map['order'], $map['sources'] ) || ! is_array( $map['order'] ) || ! is_array( $map['sources'] ) ) {
				return array();
			}
			if ( array_values( $map['order'] ) !== $map['order'] ) {
				return array();
			}
			foreach ( $map['order'] as $source_id ) {
				if ( ! is_string( $source_id ) ) {
					return array();
				}
			}

			$sources = array();
			foreach ( $map['order'] as $source_id ) {
				if ( ! isset( $map['sources'][ $source_id ] ) || ! is_array( $map['sources'][ $source_id ] ) ) {
					continue;
				}
				$source = $map['sources'][ $source_id ];
				$hash   = isset( $source['content_sha256'] ) && is_string( $source['content_sha256'] ) ? $source['content_sha256'] : '';
				if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
					continue;
				}
				$item_id   = isset( $source['item_id'] ) && is_string( $source['item_id'] ) && '' !== $source['item_id'] ? $source['item_id'] : 'whole';
				$bundle    = isset( $source['analysis']['bundle'] ) && is_array( $source['analysis']['bundle'] ) ? $source['analysis']['bundle'] : null;
				$sources[] = array(
					'source_id'      => $source_id,
					'content_sha256' => $hash,
					'media_type'     => isset( $source['media_type'] ) && is_string( $source['media_type'] ) ? $source['media_type'] : '',
					'item_id'        => $item_id,
					'reanalyze'      => ! empty( $source['reanalyze'] ),
					'bundle'         => $bundle,
				);
			}
			return $sources;
		}

		/**
		 * Whether a source's stored facts bundle can be reused without a new analysis.
		 *
		 * Key state and the signature itself are verified by the service.
		 *
		 * @param IC_AI_Target $target     Target.
		 * @param int          $post_id    Post ID.
		 * @param array        $source     Source as returned by sources().
		 * @param array|null   $capability Capability, or null for the active plan's.
		 * @return bool
		 */
		public static function bundle_valid( $target, $post_id, array $source, $capability = null ) {
			$capability = is_array( $capability ) ? $capability : self::capability();
			if ( ! self::bundle_matches( $source, $capability ) ) {
				return false;
			}
			$hash = IC_AI_Source_Schema::schema_hash( $target, $post_id );
			return '' !== $hash && hash_equals( $hash, (string) $source['bundle']['schema_hash'] );
		}

		/**
		 * Whether a source's stored bundle matches the file, the plan and, when given, the schema hash.
		 *
		 * @param array       $source      Source as returned by sources().
		 * @param array       $capability  Capability.
		 * @param string|null $schema_hash Current schema hash, or null to skip that check.
		 * @return bool
		 */
		private static function bundle_matches( array $source, array $capability, $schema_hash = null ) {
			if ( empty( $capability['available'] ) || ! empty( $source['reanalyze'] ) ) {
				return false;
			}
			if ( ! isset( $source['media_type'], $source['content_sha256'], $source['item_id'] ) || self::MEDIA_TYPE !== $source['media_type'] ) {
				return false;
			}
			$bundle = isset( $source['bundle'] ) && is_array( $source['bundle'] ) ? $source['bundle'] : null;
			if ( null === $bundle ) {
				return false;
			}
			if ( ! isset( $bundle['source']['content_sha256'] ) || $bundle['source']['content_sha256'] !== $source['content_sha256'] ) {
				return false;
			}
			if ( ! isset( $bundle['source']['normalizer'] ) || $bundle['source']['normalizer'] !== $capability['normalizer'] ) {
				return false;
			}
			if ( ! isset( $bundle['facts_version'] ) || $bundle['facts_version'] !== $capability['facts_version'] ) {
				return false;
			}
			if ( ! isset( $bundle['item']['id'] ) || $bundle['item']['id'] !== $source['item_id'] ) {
				return false;
			}
			if ( ! isset( $bundle['sig'] ) || ! is_string( $bundle['sig'] ) || 0 !== strpos( $bundle['sig'], self::SIGNATURE_PREFIX ) ) {
				return false;
			}
			if ( ! isset( $bundle['schema_hash'] ) || ! is_scalar( $bundle['schema_hash'] ) ) {
				return false;
			}
			return null === $schema_hash || ( '' !== $schema_hash && hash_equals( (string) $schema_hash, (string) $bundle['schema_hash'] ) );
		}

		/**
		 * Whether an Enhance run needs a new source analysis (stage A).
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param string       $intent  Enhance intent.
		 * @return bool
		 */
		public static function needs_stage_a( $target, $post_id, $intent = 'enhance' ) {
			if ( ! in_array( $intent, self::INTENTS, true ) ) {
				$intent = 'enhance';
			}
			$capability = self::capability();
			if ( empty( $capability['available'] ) || '' === IC_AI_Source_Schema::schema_hash( $target, $post_id ) ) {
				return false;
			}
			$sources = self::sources( $post_id );
			if ( empty( $sources ) ) {
				return false;
			}
			if ( 'analyze_again' === $intent ) {
				return true;
			}
			return ! self::bundle_valid( $target, $post_id, $sources[0], $capability ) && ! self::service_facts_cached( $target, $post_id, $capability );
		}

		/**
		 * Whether the service still keeps facts of this post's PDF read on another product.
		 *
		 * Another product with the same file, the same schema and a service hint
		 * valid for more than SERVICE_CACHE_MARGIN seconds: the next Enhance sends
		 * the file and is predicted without the reading cost. When the service no
		 * longer has the facts it answers with the real cost and charges nothing.
		 *
		 * @param IC_AI_Target $target     Target.
		 * @param int          $post_id    Post ID.
		 * @param array        $capability Capability.
		 * @param int[]|null   $other_ids  Posts indexed with the same content, or null to look them up.
		 * @param string|null  $schema_hash Current schema hash, or null to compute it.
		 * @return bool
		 */
		private static function service_facts_cached( $target, $post_id, array $capability, $other_ids = null, $schema_hash = null ) {
			if ( ! class_exists( 'IC_AI_Source_Index', false ) || empty( $capability['available'] ) ) {
				return false;
			}
			$post_id = absint( $post_id );
			$entry   = self::entry( $post_id );
			if ( null === $entry || ! empty( $entry['read_error'] ) ) {
				return false;
			}
			$hash = isset( $entry['content_sha256'] ) && is_string( $entry['content_sha256'] ) ? $entry['content_sha256'] : '';
			if ( ! preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
				return false;
			}
			$schema_hash = null === $schema_hash ? IC_AI_Source_Schema::schema_hash( $target, $post_id ) : (string) $schema_hash;
			if ( '' === $schema_hash ) {
				return false;
			}
			$item_id = isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) && '' !== $entry['item_id'] ? $entry['item_id'] : 'whole';
			foreach ( is_array( $other_ids ) ? $other_ids : IC_AI_Source_Index::post_ids( $hash, $target->post_type(), 20 ) as $other_id ) {
				if ( $other_id === $post_id ) {
					continue;
				}
				$other  = self::entry( $other_id );
				$bundle = isset( $other['analysis']['bundle'] ) && is_array( $other['analysis']['bundle'] ) ? $other['analysis']['bundle'] : null;
				$until  = isset( $other['analysis']['service_cache_until'] ) && is_string( $other['analysis']['service_cache_until'] ) ? strtotime( $other['analysis']['service_cache_until'] ) : false;
				if (
					null === $bundle
					|| ! isset( $other['content_sha256'], $bundle['source']['content_sha256'], $bundle['source']['normalizer'], $bundle['facts_version'], $bundle['item']['id'], $bundle['schema_hash'], $bundle['sig'] )
					|| $hash !== $other['content_sha256']
					|| $hash !== $bundle['source']['content_sha256']
					|| $capability['normalizer'] !== $bundle['source']['normalizer']
					|| $capability['facts_version'] !== $bundle['facts_version']
					|| $item_id !== $bundle['item']['id']
					|| ! is_scalar( $bundle['schema_hash'] )
					|| ! hash_equals( $schema_hash, (string) $bundle['schema_hash'] )
					|| ! is_string( $bundle['sig'] )
					|| 0 !== strpos( $bundle['sig'], self::SIGNATURE_PREFIX )
				) {
					continue;
				}
				if ( $until && $until - self::SERVICE_CACHE_MARGIN > time() ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Returns the predicted credits of an Enhance run.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param string       $intent  Enhance intent.
		 * @return int
		 */
		public static function predicted_credits( $target, $post_id, $intent = 'enhance' ) {
			$costs = self::credit_costs();
			$total = $costs['enhance'];
			if ( self::needs_stage_a( $target, $post_id, $intent ) ) {
				$total += (int) $costs['source_analysis'];
			}
			return (int) $total;
		}

		/**
		 * Classifies products for a bulk Enhance run that uses their attached PDFs.
		 *
		 * Local and read-only: no file hashing, no network. Buckets:
		 * saved (stored or service-kept facts), read (the PDF is read first),
		 * none (no usable source for this user), unusable (the PDF can't be used).
		 *
		 * @param IC_AI_Target $target     Target.
		 * @param int[]        $post_ids   Post IDs.
		 * @param int          $user_id    User ID; 0 for the current user.
		 * @param bool         $with_local Whether each row also says if the facts are stored on this site (local).
		 * @return array Post ID => {bucket, cost, group, reason, local?}.
		 */
		public static function bulk_buckets( $target, array $post_ids, $user_id = 0, $with_local = false ) {
			$post_ids   = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
			$costs      = self::credit_costs();
			$enhance    = (int) $costs['enhance'];
			$reading    = $enhance + (int) $costs['source_analysis'];
			$capability = self::capability();
			$out        = array();
			if ( empty( $post_ids ) ) {
				return $out;
			}
			foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
				_prime_post_caches( $chunk, false, true );
			}
			$attachments = array();
			$hashes      = array();
			foreach ( $post_ids as $post_id ) {
				$entry = self::entry( $post_id );
				if ( null === $entry ) {
					continue;
				}
				if ( isset( $entry['ref']['attachment_id'] ) && absint( $entry['ref']['attachment_id'] ) ) {
					$attachments[] = absint( $entry['ref']['attachment_id'] );
				}
				if ( isset( $entry['content_sha256'] ) && is_string( $entry['content_sha256'] ) && preg_match( '/^[0-9a-f]{64}$/', $entry['content_sha256'] ) ) {
					$hashes[ $entry['content_sha256'] ] = true;
				}
			}
			foreach ( array_chunk( array_values( array_unique( $attachments ) ), 500 ) as $chunk ) {
				_prime_post_caches( $chunk, false, true );
			}
			$index = self::indexed_post_ids( $target, array_keys( $hashes ) );
			foreach ( $post_ids as $post_id ) {
				$row   = array(
					'bucket' => 'none',
					'cost'   => $enhance,
					'group'  => '',
					'reason' => '',
				);
				if ( $with_local ) {
					$row['local'] = false;
				}
				$entry = self::available_for( $target, $post_id, $user_id ) ? self::entry( $post_id ) : null;
				if ( null === $entry ) {
					$out[ $post_id ] = $row;
					continue;
				}
				$reason        = '';
				$attachment_id = isset( $entry['ref']['attachment_id'] ) ? absint( $entry['ref']['attachment_id'] ) : 0;
				$attachment    = $attachment_id ? get_post( $attachment_id ) : null;
				$file          = $attachment instanceof WP_Post && 'attachment' === $attachment->post_type ? get_attached_file( $attachment_id ) : false;
				if ( isset( $entry['read_error'] ) && in_array( $entry['read_error'], self::READ_ERROR_CODES, true ) ) {
					$reason = $entry['read_error'];
				} elseif ( ! is_string( $file ) || '' === $file || ! is_file( $file ) ) {
					$reason = 'ic_ai_source_file_missing';
				} elseif ( ! isset( $entry['media_type'] ) || self::MEDIA_TYPE !== $entry['media_type'] ) {
					$reason = 'ic_ai_source_not_pdf';
				} elseif ( isset( $entry['size'] ) && absint( $entry['size'] ) > absint( $capability['max_file_size'] ) ) {
					$reason = 'ic_ai_source_too_large';
				}
				if ( '' !== $reason ) {
					$row['bucket']   = 'unusable';
					$row['reason']   = $reason;
					$out[ $post_id ] = $row;
					continue;
				}
				$sources     = self::sources( $post_id );
				$hash        = isset( $entry['content_sha256'] ) && is_string( $entry['content_sha256'] ) ? $entry['content_sha256'] : '';
				$others      = isset( $index[ $hash ] ) ? $index[ $hash ] : array();
				$schema_hash = IC_AI_Source_Schema::schema_hash( $target, $post_id );
				$local       = ! empty( $sources ) && self::bundle_matches( $sources[0], $capability, $schema_hash );
				if ( $local || self::service_facts_cached( $target, $post_id, $capability, $others, $schema_hash ) ) {
					$row['bucket'] = 'saved';
					if ( $with_local ) {
						$row['local'] = $local;
					}
					$out[ $post_id ] = $row;
					continue;
				}
				$item_id         = isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) && '' !== $entry['item_id'] ? $entry['item_id'] : 'whole';
				$row['bucket']   = 'read';
				$row['cost']     = $reading;
				$row['group']    = substr( hash( 'sha256', $hash . '|' . $item_id . '|' . $schema_hash ), 0, 16 );
				$out[ $post_id ] = $row;
			}
			return $out;
		}

		/**
		 * Applies the shared-PDF rule to bulk buckets in run order.
		 *
		 * The first product of each reading group keeps the reading; later products
		 * with the same PDF and the same fields reuse its facts at the Enhance cost.
		 *
		 * @param int[] $ordered_ids Post IDs in run order.
		 * @param array $buckets     Buckets from bulk_buckets().
		 * @return array Adjusted buckets; read items get holds_reading, followers get follower.
		 */
		public static function shared_rule( array $ordered_ids, array $buckets ) {
			$costs = self::credit_costs();
			$seen  = array();
			foreach ( $ordered_ids as $post_id ) {
				$post_id = absint( $post_id );
				if ( ! isset( $buckets[ $post_id ] ) || 'read' !== $buckets[ $post_id ]['bucket'] ) {
					continue;
				}
				$group = $buckets[ $post_id ]['group'];
				if ( ! isset( $seen[ $group ] ) ) {
					$seen[ $group ]                       = true;
					$buckets[ $post_id ]['holds_reading'] = true;
					continue;
				}
				$buckets[ $post_id ]['bucket']   = 'saved';
				$buckets[ $post_id ]['cost']     = (int) $costs['enhance'];
				$buckets[ $post_id ]['follower'] = true;
			}
			return $buckets;
		}

		/**
		 * Whether a product's stored PDF result needs the user's decision on the review page.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function needs_decision( $post_id ) {
			$entry  = self::entry( $post_id );
			$result = isset( $entry['analysis']['result'] ) && is_array( $entry['analysis']['result'] ) ? $entry['analysis']['result'] : null;
			if ( null === $result ) {
				return false;
			}
			$verdict = isset( $result['identity']['result'] ) && is_string( $result['identity']['result'] ) ? $result['identity']['result'] : '';
			if ( in_array( $verdict, array( 'MISMATCH', 'AMBIGUOUS' ), true ) && empty( $entry['identity_override'] ) ) {
				return true;
			}
			return ! empty( $result['ambiguous'] );
		}

		/**
		 * Returns the posts indexed with each content hash (one query per 500 hashes).
		 *
		 * @param IC_AI_Target $target Target.
		 * @param string[]     $hashes Content hashes.
		 * @return array Hash => int[] (ID order, at most 20 each).
		 */
		private static function indexed_post_ids( $target, array $hashes ) {
			global $wpdb;
			$out = array();
			if ( empty( $hashes ) || ! class_exists( 'IC_AI_Source_Index', false ) ) {
				return $out;
			}
			foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
				$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One batched, prepared index lookup for a bulk estimate; the placeholders are generated above.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND pm.meta_value IN ({$placeholders}) ORDER BY pm.post_id ASC", array_merge( array( IC_AI_Source_Index::META_KEY, $target->post_type() ), $chunk ) ) );
				foreach ( (array) $rows as $row ) {
					$hash = (string) $row->meta_value;
					if ( ! isset( $out[ $hash ] ) ) {
						$out[ $hash ] = array();
					}
					if ( count( $out[ $hash ] ) < 20 ) {
						$out[ $hash ][] = absint( $row->post_id );
					}
				}
			}
			foreach ( $hashes as $hash ) {
				if ( ! isset( $out[ $hash ] ) ) {
					$out[ $hash ] = array();
				}
			}
			return $out;
		}

		/**
		 * Checks a file size against the plan before any upload.
		 *
		 * @param int        $bytes File size in bytes.
		 * @param array|null $plan  Plan, or null for the cached active plan.
		 * @return true|WP_Error
		 */
		public static function precheck_file_size( $bytes, $plan = null ) {
			$capability = self::capability( $plan );
			if ( empty( $capability['available'] ) ) {
				return new WP_Error( 'ic_ai_source_not_in_plan', '', array( 'reason' => $capability['reason'] ) );
			}
			$bytes = (int) $bytes;
			if ( $bytes < 1 ) {
				return new WP_Error( 'ic_ai_source_upload_failed', '', array( 'upload_error' => UPLOAD_ERR_NO_FILE ) );
			}
			if ( $bytes > $capability['max_file_size'] ) {
				return new WP_Error(
					'ic_ai_source_too_large',
					'',
					array(
						'limit' => $capability['max_file_size'],
						'size'  => $bytes,
					)
				);
			}
			return true;
		}

		/**
		 * Maps an HTTP 413 response to a source error.
		 *
		 * A server or PHP limit answers 413 with a non-JSON body (or a PHP
		 * warning before the JSON); only a clean JSON body keeps its code.
		 *
		 * @param int|string $status HTTP status.
		 * @param string     $body   Response body.
		 * @return WP_Error|null Null for any other status.
		 */
		public static function transport_error( $status, $body ) {
			if ( 413 !== (int) $status ) {
				return null;
			}
			$data = json_decode( (string) $body, true );
			if ( is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) && '' !== sanitize_key( $data['code'] ) ) {
				return new WP_Error(
					sanitize_key( $data['code'] ),
					'',
					array(
						'status' => 413,
						'body'   => $data,
					)
				);
			}
			return new WP_Error(
				'ic_ai_source_too_large',
				'',
				array(
					'status' => 413,
					'body'   => null,
				)
			);
		}

		/**
		 * Returns the stored source map of a post, or an empty map.
		 *
		 * @param int $post_id Post ID.
		 * @return array {v: 1, order: string[], sources: array}.
		 */
		public static function map( $post_id ) {
			$post_id = absint( $post_id );
			$map     = $post_id ? get_post_meta( $post_id, self::SOURCES_META_KEY, true ) : array();
			if ( is_array( $map ) && isset( $map['v'], $map['order'], $map['sources'] ) && 1 === (int) $map['v'] && is_array( $map['order'] ) && array_values( $map['order'] ) === $map['order'] && is_array( $map['sources'] ) ) {
				return $map;
			}
			return self::empty_map();
		}

		/**
		 * Returns the first source entry of a post (raw stored array), or null.
		 *
		 * @param int $post_id Post ID.
		 * @return array|null
		 */
		public static function entry( $post_id ) {
			$map = self::map( $post_id );
			if ( empty( $map['order'] ) ) {
				return null;
			}
			$source_id = reset( $map['order'] );
			return is_string( $source_id ) && isset( $map['sources'][ $source_id ] ) && is_array( $map['sources'][ $source_id ] ) ? $map['sources'][ $source_id ] : null;
		}

		/**
		 * Stores a source map and keeps the content index current.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $map     Source map.
		 * @return void
		 */
		public static function save_map( $post_id, $map ) {
			$post_id = absint( $post_id );
			if ( ! $post_id ) {
				return;
			}
			$has_sources = is_array( $map ) && ! empty( $map['sources'] );
			if ( $has_sources ) {
				update_post_meta( $post_id, self::SOURCES_META_KEY, wp_slash( $map ) );
			} else {
				delete_post_meta( $post_id, self::SOURCES_META_KEY );
			}
			if ( class_exists( 'IC_AI_Source_Index', false ) ) {
				IC_AI_Source_Index::sync( $post_id, $has_sources ? $map : array() );
			}
		}

		/**
		 * Whether a user may use a source document on a post of a target.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param int          $user_id User ID; 0 for the current user.
		 * @return bool
		 */
		public static function available_for( $target, $post_id, $user_id = 0 ) {
			$post_id = absint( $post_id );
			$user_id = absint( $user_id ) ? absint( $user_id ) : get_current_user_id();
			if ( ! $post_id || ! $user_id || ! $target instanceof IC_AI_Target || ! $target->is_valid() || 'post' !== $target->kind() ) {
				return false;
			}
			$capability = self::capability();
			if ( empty( $capability['available'] ) || get_post_type( $post_id ) !== $target->post_type() ) {
				return false;
			}
			if ( empty( IC_AI_Source_Schema::schema_for( $target, $post_id ) ) ) {
				return false;
			}
			if ( ! user_can( $user_id, 'upload_files' ) || ! user_can( $user_id, 'edit_post', $post_id ) ) {
				return false;
			}

			/**
			 * Filters whether a user may attach and send a source document for a post.
			 *
			 * @param bool         $allowed Whether the source document sidebar is available.
			 * @param IC_AI_Target $target  Target.
			 * @param int          $post_id Post ID.
			 * @param int          $user_id User ID.
			 */
			return (bool) apply_filters( 'ic_ai_can_use_source_document', true, $target, $post_id, $user_id );
		}

		/**
		 * Checks a media library attachment as a source document.
		 *
		 * @param int        $attachment_id Attachment ID.
		 * @param array|null $plan          Plan, or null for the cached active plan.
		 * @return array|WP_Error {path, size, content_sha256, filename, media_type}.
		 */
		public static function check_attachment( $attachment_id, $plan = null ) {
			$attachment_id = absint( $attachment_id );
			$attachment    = $attachment_id ? get_post( $attachment_id ) : null;
			if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
				return new WP_Error( 'ic_ai_source_attachment_invalid', '' );
			}
			if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
				return new WP_Error( 'ic_ai_source_attachment_forbidden', '' );
			}
			$file    = get_attached_file( $attachment_id );
			$path    = is_string( $file ) && '' !== $file ? realpath( $file ) : false;
			$uploads = wp_get_upload_dir();
			$base    = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
			if ( false === $path || false === $base || 0 !== strpos( $path, trailingslashit( $base ) ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				return new WP_Error( 'ic_ai_source_file_missing', '' );
			}
			if ( ! self::is_pdf_file( $path ) ) {
				return new WP_Error( 'ic_ai_source_not_pdf', '' );
			}
			$size  = (int) filesize( $path );
			$check = self::precheck_file_size( $size, $plan );
			if ( is_wp_error( $check ) ) {
				$data = $check->get_error_data();
				$check->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'filename' => wp_basename( $path ) ) ) );
				return $check;
			}
			$hash = hash_file( 'sha256', $path );
			if ( ! is_string( $hash ) ) {
				return new WP_Error( 'ic_ai_source_file_missing', '' );
			}
			return array(
				'path'           => $path,
				'size'           => $size,
				'content_sha256' => $hash,
				'filename'       => wp_basename( $path ),
				'media_type'     => self::MEDIA_TYPE,
			);
		}

		/**
		 * Attaches (or changes) the source document of a post.
		 *
		 * Writes only the source map and its index; never calls the service.
		 *
		 * @param IC_AI_Target $target        Target.
		 * @param int          $post_id       Post ID.
		 * @param int          $attachment_id Attachment ID.
		 * @return array|WP_Error The stored entry.
		 */
		public static function attach( $target, $post_id, $attachment_id ) {
			$post_id = absint( $post_id );
			if ( ! self::available_for( $target, $post_id ) ) {
				return new WP_Error( 'ic_ai_source_not_in_plan', '' );
			}
			$file = self::check_attachment( $attachment_id );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$attachment_id = absint( $attachment_id );
			$map           = self::map( $post_id );
			$entry         = self::entry( $post_id );
			if ( null !== $entry ) {
				$same_ref = isset( $entry['ref']['attachment_id'] ) && absint( $entry['ref']['attachment_id'] ) === $attachment_id;
				if ( $same_ref && isset( $entry['content_sha256'] ) && $entry['content_sha256'] === $file['content_sha256'] ) {
					return $entry;
				}
				self::retire( $post_id, $entry );
				$entry = self::reset_for_new_content( $entry, $file );

				$entry['ref'] = array( 'attachment_id' => $attachment_id );
			} else {
				$entry = array(
					'source_id'      => self::SOURCE_ID_PREFIX . substr( md5( wp_generate_uuid4() ), 0, 12 ),
					'type'           => 'attachment',
					'role'           => 'datasheet',
					'ref'            => array( 'attachment_id' => $attachment_id ),
					'content_sha256' => $file['content_sha256'],
					'media_type'     => $file['media_type'],
					'filename'       => $file['filename'],
					'size'           => $file['size'],
					'item_id'        => 'whole',
					'consent'        => null,
					'reanalyze'      => false,
					'analysis'       => null,
					'previous'       => null,
					'read_at'        => '',
					'read_error'     => '',
				);
			}
			$entry     = self::restore_retired( $post_id, $entry );
			$source_id = isset( $entry['source_id'] ) && is_string( $entry['source_id'] ) ? $entry['source_id'] : self::SOURCE_ID_PREFIX . substr( md5( wp_generate_uuid4() ), 0, 12 );

			$entry['source_id'] = $source_id;
			$map                = array(
				'v'       => 1,
				'order'   => array( $source_id ),
				'sources' => array( $source_id => $entry ),
			);
			self::save_map( $post_id, $map );
			self::prune_retired( $target, $post_id );
			return $entry;
		}

		/**
		 * Removes the source document of a post.
		 *
		 * @param int               $post_id Post ID.
		 * @param IC_AI_Target|null $target  Target; when given, kept read results that can no longer be reused are dropped.
		 * @return void
		 */
		public static function remove( $post_id, $target = null ) {
			$entry = self::entry( $post_id );
			if ( null !== $entry ) {
				self::retire( $post_id, $entry );
			}
			self::save_map( $post_id, self::empty_map() );
			delete_post_meta( $post_id, self::KEPT_META_KEY );
			if ( null !== $target ) {
				self::prune_retired( $target, $post_id );
			}
		}

		/**
		 * Deletes every local source document record of the current site.
		 *
		 * Removes the source map, the content index and the kept read results of
		 * every post. Used on plugin uninstall; products and attachments stay.
		 *
		 * @return void
		 */
		public static function delete_all_local_data() {
			global $wpdb;
			delete_post_meta_by_key( self::SOURCES_META_KEY );
			delete_post_meta_by_key( IC_AI_Source_Index::META_KEY );
			delete_post_meta_by_key( self::RETIRED_META_KEY );
			delete_post_meta_by_key( self::APPLIED_META_KEY );
			delete_post_meta_by_key( self::KEPT_META_KEY );
			if ( class_exists( 'IC_AI_Bulk_Check', false ) ) {
				// The bulk check's per-user scopes and undo batches of this site.
				delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . IC_AI_Bulk_Check::SCOPES_OPTION, '', true );
				delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . IC_AI_Bulk_Check::UNDO_OPTION, '', true );
			}
		}

		/**
		 * Drops the kept read results of removed or replaced files whose facts can no longer be reused.
		 *
		 * A result is dropped when its bundle no longer passes bundle_valid() for the
		 * file it was kept for (other facts version or normalizer, changed schema,
		 * missing signature or item). Nothing is dropped while the plan offers no
		 * source documents: a plan change is not a reason to lose facts.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @return void
		 */
		public static function prune_retired( $target, $post_id ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || '' === get_post_meta( $post_id, self::RETIRED_META_KEY, true ) ) {
				return;
			}
			$capability = self::capability();
			if ( empty( $capability['available'] ) ) {
				return;
			}
			$retired = self::retired( $post_id );
			foreach ( $retired as $hash => $kept ) {
				$bundle = isset( $kept['analysis']['bundle'] ) && is_array( $kept['analysis']['bundle'] ) ? $kept['analysis']['bundle'] : null;
				$item   = isset( $bundle['item']['id'] ) && is_string( $bundle['item']['id'] ) ? $bundle['item']['id'] : '';
				$source = array(
					'media_type'     => self::MEDIA_TYPE,
					'content_sha256' => (string) $hash,
					'item_id'        => $item,
					'reanalyze'      => false,
					'bundle'         => $bundle,
				);
				if ( '' === $item || null === $bundle || ! self::bundle_valid( $target, $post_id, $source, $capability ) ) {
					unset( $retired[ $hash ] );
				}
			}
			if ( empty( $retired ) ) {
				delete_post_meta( $post_id, self::RETIRED_META_KEY );
			} else {
				update_post_meta( $post_id, self::RETIRED_META_KEY, wp_slash( $retired ) );
			}
		}

		/**
		 * Keeps the read result of an entry whose file is removed or replaced.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $entry   Entry.
		 * @return void
		 */
		private static function retire( $post_id, array $entry ) {
			$hash = isset( $entry['content_sha256'] ) && is_string( $entry['content_sha256'] ) ? $entry['content_sha256'] : '';
			if ( '' === $hash || ! isset( $entry['analysis']['bundle'] ) || ! is_array( $entry['analysis']['bundle'] ) ) {
				return;
			}
			$retired = self::retired( $post_id );
			unset( $retired[ $hash ] );
			$retired[ $hash ] = array(
				'analysis' => $entry['analysis'],
				'item_id'  => isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) ? $entry['item_id'] : 'whole',
				'read_at'  => isset( $entry['read_at'] ) && is_string( $entry['read_at'] ) ? $entry['read_at'] : '',
			);
			update_post_meta( absint( $post_id ), self::RETIRED_META_KEY, wp_slash( array_slice( $retired, -self::RETIRED_LIMIT, null, true ) ) );
		}

		/**
		 * Restores the retired read result of an entry's file, if this post kept one.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $entry   Entry without analysis.
		 * @return array Entry.
		 */
		private static function restore_retired( $post_id, array $entry ) {
			$hash    = isset( $entry['content_sha256'] ) && is_string( $entry['content_sha256'] ) ? $entry['content_sha256'] : '';
			$retired = self::retired( $post_id );
			if ( '' === $hash || ! empty( $entry['analysis'] ) || ! isset( $retired[ $hash ]['analysis']['bundle'] ) || ! is_array( $retired[ $hash ]['analysis']['bundle'] ) ) {
				return $entry;
			}
			$entry['analysis']   = $retired[ $hash ]['analysis'];
			$entry['item_id']    = is_string( $retired[ $hash ]['item_id'] ?? null ) ? $retired[ $hash ]['item_id'] : 'whole';
			$entry['read_at']    = is_string( $retired[ $hash ]['read_at'] ?? null ) ? $retired[ $hash ]['read_at'] : '';
			$entry['read_error'] = '';
			unset( $retired[ $hash ] );
			if ( empty( $retired ) ) {
				delete_post_meta( absint( $post_id ), self::RETIRED_META_KEY );
			} else {
				update_post_meta( absint( $post_id ), self::RETIRED_META_KEY, wp_slash( $retired ) );
			}
			return $entry;
		}

		/**
		 * Returns the retired read results of a post keyed by content hash.
		 *
		 * @param int $post_id Post ID.
		 * @return array
		 */
		private static function retired( $post_id ) {
			$retired = get_post_meta( absint( $post_id ), self::RETIRED_META_KEY, true );
			return is_array( $retired ) ? array_filter( $retired, 'is_array' ) : array();
		}

		/**
		 * Returns whether the attached file still exists and its current hash (read-only).
		 *
		 * @param int $post_id Post ID.
		 * @return array {exists: bool, content_sha256: string}.
		 */
		public static function file_state( $post_id ) {
			$entry = self::entry( $post_id );
			$file  = null !== $entry && isset( $entry['ref']['attachment_id'] ) ? self::check_attachment( $entry['ref']['attachment_id'] ) : null;
			if ( ! is_array( $file ) ) {
				return array(
					'exists'         => false,
					'content_sha256' => '',
				);
			}
			return array(
				'exists'         => true,
				'content_sha256' => $file['content_sha256'],
			);
		}

		/**
		 * Re-checks the attached file at click time and resets the entry when its content changed.
		 *
		 * @param int $post_id Post ID.
		 * @return array|WP_Error The current entry, or the file error.
		 */
		public static function refresh_file( $post_id ) {
			$refreshed = self::refreshed( $post_id );
			return is_wp_error( $refreshed ) ? $refreshed : $refreshed['entry'];
		}

		/**
		 * Returns the current product values of the source schema in the wire `current` shape.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param array        $values  Schema key => raw value.
		 * @return array Schema key => string.
		 */
		public static function current_values( $target, $post_id, array $values ) {
			$schema = IC_AI_Source_Schema::schema_for( $target, $post_id );
			$units  = IC_AI_Source_Schema::store_units( $target, $post_id );
			$out    = array();
			foreach ( $schema as $entry ) {
				$key = $entry['key'];
				if ( ! array_key_exists( $key, $values ) || ! is_scalar( $values[ $key ] ) || is_bool( $values[ $key ] ) ) {
					continue;
				}
				$value = trim( (string) $values[ $key ] );
				if ( '' === $value ) {
					continue;
				}
				if ( ( 'number' === $entry['type'] || 'range' === $entry['type'] ) && isset( $units[ $key ] ) ) {
					$value .= ' ' . $units[ $key ];
				}
				if ( strlen( $value ) <= self::CURRENT_VALUE_BYTES ) {
					$out[ $key ] = $value;
				}
			}
			return $out;
		}

		/**
		 * Prepares the source part of an Enhance request at click time.
		 *
		 * @param IC_AI_Target $target          Target.
		 * @param int          $post_id         Post ID.
		 * @param string       $intent          enhance, refine or analyze_again.
		 * @param int          $expected        Credits the user clicked.
		 * @param array        $values          Schema key => raw value.
		 * @param array        $identity_values Identifier field key => raw value.
		 * @param bool         $force_file      Resubmit: send the file (form a) without the local cost guard.
		 * @return array|WP_Error {form: 'a'|'b'|null, context, file: {path, filename}|null, predicted}.
		 */
		public static function prepare( $target, $post_id, $intent, $expected, array $values, array $identity_values, $force_file = false ) {
			$post_id = absint( $post_id );
			if ( ! in_array( $intent, array( 'enhance', 'refine', 'analyze_again' ), true ) ) {
				$intent = 'enhance';
			}
			$none      = array(
				'form'      => null,
				'context'   => array(),
				'file'      => null,
				'predicted' => 0,
			);
			$refreshed = self::refreshed( $post_id );
			if ( is_wp_error( $refreshed ) ) {
				return 'refine' === $intent ? $none : $refreshed;
			}
			$predicted = self::predicted_credits( $target, $post_id, $intent );
			if ( ! $force_file && $predicted > (int) $expected ) {
				$costs = self::credit_costs();
				return new WP_Error(
					'ic_ai_credit_cost_changed',
					'',
					array(
						'required'   => $predicted,
						'components' => array(
							'enhance'         => $costs['enhance'],
							'source_analysis' => $predicted > $costs['enhance'] ? (int) $costs['source_analysis'] : 0,
						),
						'local'      => true,
					)
				);
			}
			if ( 'analyze_again' === $intent ) {
				// Read again: the PDF is read fresh, so a "use anyway" choice ends here.
				self::clear_override( $post_id );
			}
			$sources = self::sources( $post_id );
			$source  = ! empty( $sources ) ? $sources[0] : null;
			$valid   = null !== $source && self::bundle_valid( $target, $post_id, $source );
			if ( $force_file || 'analyze_again' === $intent ) {
				$form = 'a';
			} elseif ( $valid ) {
				$form = 'b';
			} elseif ( 'refine' === $intent ) {
				return array_merge( $none, array( 'predicted' => $predicted ) );
			} else {
				$form = 'a';
			}

			$entry    = $refreshed['entry'];
			$file     = $refreshed['file'];
			$current  = self::current_values( $target, $post_id, $values );
			$identity = IC_AI_Source_Schema::product_identity( $target, $post_id, $identity_values );
			$fresh    = 'analyze_again' === $intent;
			$override = null;
			if ( 'b' === $form && isset( $entry['identity_override'] ) && class_exists( 'IC_Source_Identity', false ) && is_array( $source['bundle'] ) ) {
				// Sent only when it still binds to the bundle in use and to the identity this request sends.
				$applies  = IC_Source_Identity::override_applies( $entry['identity_override'], self::binding( $source['bundle'] ), self::evaluate_bundle( $source['bundle'], $identity ) );
				$override = $applies ? $entry['identity_override'] : null;
			}
			$context = array(
				'v'                 => 1,
				'operation'         => 'enhance',
				'mode'              => 'fill_missing',
				'analysis'          => $fresh ? 'fresh' : 'auto',
				'analysis_nonce'    => $fresh ? wp_generate_password( 32, false ) : '',
				'batch_ref'         => null,
				'sources'           => array(
					array(
						'content_sha256' => (string) $entry['content_sha256'],
						'size'           => (int) $file['size'],
						'media_type'     => self::MEDIA_TYPE,
						'item_id'        => isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) && '' !== $entry['item_id'] ? $entry['item_id'] : 'whole',
						'file_part'      => 'a' === $form ? 'source_document' : null,
						'bundle'         => 'b' === $form ? $source['bundle'] : null,
					),
				),
				'schema_hash'       => IC_AI_Source_Schema::schema_hash( $target, $post_id ),
				'schema'            => IC_AI_Source_Schema::schema_for( $target, $post_id ),
				'current'           => empty( $current ) ? (object) array() : $current,
				'product_identity'  => empty( $identity ) ? (object) array() : $identity,
				'identity_override' => $override,
				'expected_credits'  => (int) $expected,
			);
			return array(
				'form'      => $form,
				'context'   => $context,
				'file'      => 'a' === $form ? array(
					'path'     => $file['path'],
					'filename' => $file['filename'],
				) : null,
				'predicted' => $predicted,
			);
		}

		/**
		 * Prepares the source part of a "Check against PDF" request at click time.
		 *
		 * Valid stored facts: classify with the stored bundle, no file, 0 credits.
		 * Otherwise: extract with the file at the clicked credits.
		 *
		 * @param IC_AI_Target $target          Target.
		 * @param int          $post_id         Post ID.
		 * @param int          $expected        Credits the user clicked.
		 * @param array        $values          Schema key => raw value (the editor form, unsaved edits included).
		 * @param array        $identity_values Identifier field key => raw value.
		 * @return array|WP_Error {operation: classify|extract, context, file: {path, filename}|null, predicted}.
		 */
		public static function prepare_check( $target, $post_id, $expected, array $values, array $identity_values ) {
			$post_id   = absint( $post_id );
			$refreshed = self::refreshed( $post_id );
			if ( is_wp_error( $refreshed ) ) {
				return $refreshed;
			}
			$sources   = self::sources( $post_id );
			$source    = ! empty( $sources ) ? $sources[0] : null;
			$valid     = null !== $source && self::bundle_valid( $target, $post_id, $source );
			$operation = $valid ? 'classify' : 'extract';
			$predicted = $valid ? 0 : self::check_credits( $target, $post_id );
			if ( ! $valid && $predicted > (int) $expected ) {
				return new WP_Error(
					'ic_ai_credit_cost_changed',
					'',
					array(
						'required'   => $predicted,
						'components' => array(
							'enhance'         => 0,
							'source_analysis' => $predicted,
						),
						'local'      => true,
					)
				);
			}
			$entry    = $refreshed['entry'];
			$file     = $refreshed['file'];
			$current  = self::current_values( $target, $post_id, $values );
			$identity = IC_AI_Source_Schema::product_identity( $target, $post_id, $identity_values );
			$override = null;
			if ( $valid && isset( $entry['identity_override'] ) && class_exists( 'IC_Source_Identity', false ) && is_array( $source['bundle'] ) ) {
				// Sent only when it still binds to the bundle in use and to the identity this request sends.
				$applies  = IC_Source_Identity::override_applies( $entry['identity_override'], self::binding( $source['bundle'] ), self::evaluate_bundle( $source['bundle'], $identity ) );
				$override = $applies ? $entry['identity_override'] : null;
			}
			$context = array(
				'v'                 => 1,
				'operation'         => $operation,
				'mode'              => 'check',
				'analysis'          => 'auto',
				'analysis_nonce'    => '',
				'batch_ref'         => null,
				'sources'           => array(
					array(
						'content_sha256' => (string) $entry['content_sha256'],
						'size'           => (int) $file['size'],
						'media_type'     => self::MEDIA_TYPE,
						'item_id'        => isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) && '' !== $entry['item_id'] ? $entry['item_id'] : 'whole',
						'file_part'      => $valid ? null : 'source_document',
						'bundle'         => $valid ? $source['bundle'] : null,
					),
				),
				'schema_hash'       => IC_AI_Source_Schema::schema_hash( $target, $post_id ),
				'schema'            => IC_AI_Source_Schema::schema_for( $target, $post_id ),
				'current'           => empty( $current ) ? (object) array() : $current,
				'product_identity'  => empty( $identity ) ? (object) array() : $identity,
				'identity_override' => $override,
				'expected_credits'  => $valid ? 0 : (int) $expected,
			);
			return array(
				'operation' => $operation,
				'context'   => $context,
				'file'      => $valid ? null : array(
					'path'     => $file['path'],
					'filename' => $file['filename'],
				),
				'predicted' => $predicted,
			);
		}

		/**
		 * Builds the multipart body of a form (a) request.
		 *
		 * @param string $request_json Signed request part bytes.
		 * @param string $file_path    Checked file path.
		 * @param string $filename     File name.
		 * @return array|WP_Error {content_type, body}.
		 */
		public static function multipart_body( $request_json, $file_path, $filename ) {
			$bytes = is_string( $file_path ) && '' !== $file_path && is_file( $file_path ) && is_readable( $file_path ) ? file_get_contents( $file_path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked local media library file.
			if ( ! is_string( $bytes ) || '' === $bytes ) {
				return new WP_Error( 'ic_ai_source_file_missing', '' );
			}
			$boundary = '----icai' . preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 24, false ) );
			$name     = str_replace( array( '"', "'", '\\' ), '', sanitize_file_name( (string) $filename ) );
			$name     = preg_replace( '/[\r\n]+/', '', $name );
			if ( '' === $name || '.pdf' !== strtolower( substr( $name, -4 ) ) ) {
				$name .= '.pdf';
			}
			$eol  = "\r\n";
			$body = '--' . $boundary . $eol
				. 'Content-Disposition: form-data; name="request"; filename="request.json"' . $eol
				. 'Content-Type: application/json' . $eol . $eol
				. $request_json . $eol
				. '--' . $boundary . $eol
				. 'Content-Disposition: form-data; name="source_document"; filename="' . $name . '"' . $eol
				. 'Content-Type: application/pdf' . $eol . $eol
				. $bytes . $eol
				. '--' . $boundary . '--' . $eol;
			return array(
				'content_type' => 'multipart/form-data; boundary=' . $boundary,
				'body'         => $body,
			);
		}

		/**
		 * Stores the source block of a successful Enhance response.
		 *
		 * @param IC_AI_Target $target           Target.
		 * @param int          $post_id          Post ID.
		 * @param array        $block            Response `source` block.
		 * @param array        $product_identity Product identity sent with the request.
		 * @param array|null   $current          Current values sent with the request (schema key => string), kept as the suggestion-time snapshot.
		 * @param string       $operation        Check operation (classify or extract), '' for Enhance (no key stored).
		 * @return bool Whether the facts bundle was stored.
		 */
		public static function store_result( $target, $post_id, array $block, array $product_identity, $current = null, $operation = '' ) {
			$entry = self::entry( $post_id );
			if ( null === $entry ) {
				return false;
			}
			$item_id    = isset( $entry['item_id'] ) && is_string( $entry['item_id'] ) && '' !== $entry['item_id'] ? $entry['item_id'] : 'whole';
			$bundle     = isset( $block['bundles'][0] ) && is_array( $block['bundles'][0] ) ? $block['bundles'][0] : null;
			$storable   = null !== $bundle
				&& isset( $bundle['item']['id'], $bundle['source']['content_sha256'], $bundle['sig'], $entry['content_sha256'] )
				&& $item_id === $bundle['item']['id']
				&& $entry['content_sha256'] === $bundle['source']['content_sha256']
				&& is_string( $bundle['sig'] )
				&& 0 === strpos( $bundle['sig'], self::SIGNATURE_PREFIX );
			$stage      = isset( $block['stage'] ) && is_string( $block['stage'] ) ? sanitize_key( $block['stage'] ) : '';
			$classified = isset( $block['classified'] ) && is_array( $block['classified'] ) ? $block['classified'] : array();
			if ( ! $storable && 'extracted' !== $stage ) {
				return false;
			}
			$result = array(
				'identity'         => self::identity_summary( isset( $block['identity'] ) && is_array( $block['identity'] ) ? $block['identity'] : array() ),
				'product_identity' => $product_identity,
				'fills'            => self::fills( $target, $post_id, $classified ),
				'ambiguous'        => self::ambiguous( $classified ),
				'stage'            => $stage,
				'at'               => gmdate( 'c' ),
			);
			if ( is_array( $current ) ) {
				$snapshot = array();
				foreach ( $current as $key => $value ) {
					if ( is_scalar( $value ) && ! is_bool( $value ) ) {
						$snapshot[ (string) $key ] = (string) $value;
					}
				}
				$result['current'] = $snapshot;
			}
			if ( in_array( $operation, array( 'classify', 'extract' ), true ) ) {
				$result['operation'] = $operation;
			}
			$now = gmdate( 'c' );
			$old = isset( $entry['analysis']['bundle'] ) && is_array( $entry['analysis']['bundle'] ) ? $entry['analysis']['bundle'] : null;
			if ( $storable ) {
				if ( null !== $old && ( ! isset( $old['source']['content_sha256'] ) || $old['source']['content_sha256'] !== $bundle['source']['content_sha256'] ) ) {
					$entry['previous'] = array(
						'bundle'      => $old,
						'replaced_at' => $now,
					);
				}
				$entry['analysis'] = array(
					'bundle'      => $bundle,
					'received_at' => $now,
					'result'      => $result,
				);
				$until             = isset( $block['facts_cached_until'] ) && is_string( $block['facts_cached_until'] ) ? strtotime( $block['facts_cached_until'] ) : false;
				if ( $until && $until > time() && $until <= time() + self::SERVICE_CACHE_MAX_AGE ) {
					// Until when the service keeps these facts: other products with this file can reuse them.
					$entry['analysis']['service_cache_until'] = gmdate( 'c', $until );
				}
				if ( isset( $entry['identity_override']['bundle_id'] ) && ( ! isset( $bundle['bundle_id'] ) || $entry['identity_override']['bundle_id'] !== $bundle['bundle_id'] ) ) {
					// New facts: an override bound to the old bundle no longer applies.
					unset( $entry['identity_override'] );
				}
			} else {
				$entry['analysis'] = array(
					'bundle'      => $old,
					'received_at' => isset( $entry['analysis']['received_at'] ) ? $entry['analysis']['received_at'] : '',
					'result'      => $result,
				);
			}
			$entry['read_at']    = $now;
			$entry['read_error'] = '';
			self::put_entry( $post_id, $entry );
			self::prune_retired( $target, $post_id );
			return $storable;
		}

		/**
		 * Returns the fill values of a classification in the store units, in schema order.
		 *
		 * @param IC_AI_Target $target     Target.
		 * @param int          $post_id    Post ID.
		 * @param array        $classified Classification {by_target, quarantined_by_identity}.
		 * @return array List of {key, value}.
		 */
		public static function fills( $target, $post_id, array $classified ) {
			if ( ! empty( $classified['quarantined_by_identity'] ) || empty( $classified['by_target'] ) || ! is_array( $classified['by_target'] ) || ! class_exists( 'IC_Source_Units', false ) ) {
				return array();
			}
			$units = IC_AI_Source_Schema::store_units( $target, $post_id );
			$fills = array();
			foreach ( IC_AI_Source_Schema::schema_for( $target, $post_id ) as $entry ) {
				$key  = $entry['key'];
				$item = isset( $classified['by_target'][ $key ] ) && is_array( $classified['by_target'][ $key ] ) ? $classified['by_target'][ $key ] : array();
				if ( ! isset( $item['status'] ) || 'fill' !== $item['status'] || ! isset( $item['candidates'][0]['value'] ) || ! is_scalar( $item['candidates'][0]['value'] ) ) {
					continue;
				}
				$value = self::fill_value( $entry, $item['candidates'][0], $units );
				if ( null === $value ) {
					continue;
				}
				$fills[] = array(
					'key'   => $key,
					'value' => $value,
				);
			}
			return $fills;
		}

		/**
		 * Returns the stored product values of the source-fillable fields keyed by schema key.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @return array Schema key => raw string.
		 */
		public static function stored_values( $target, $post_id ) {
			$values = array();
			if ( ! $target instanceof IC_AI_Target ) {
				return $values;
			}
			foreach ( $target->field_map() as $field_key => $field ) {
				if ( ! is_array( $field ) || empty( $field['source_fillable'] ) ) {
					continue;
				}
				$type = isset( $field['type'] ) ? $field['type'] : 'meta';
				if ( 'group' === $type ) {
					foreach ( isset( $field['group_fields'] ) && is_array( $field['group_fields'] ) ? $field['group_fields'] : array() as $sub_key => $sub_field ) {
						if ( is_array( $sub_field ) && ! empty( $sub_field['meta_key'] ) ) {
							$values[ $field_key . '.' . $sub_key ] = IC_AI_Source_Schema::stored_meta( $target, $post_id, $sub_field['meta_key'] );
						}
					}
					continue;
				}
				if ( in_array( $type, array( 'meta', 'custom_meta' ), true ) && ! empty( $field['meta_key'] ) ) {
					$values[ (string) $field_key ] = IC_AI_Source_Schema::stored_meta( $target, $post_id, $field['meta_key'] );
				}
			}
			return $values;
		}

		/**
		 * Returns the display classification of the stored facts of a post (no AI call).
		 *
		 * Mirrors the service's stage B preparation on the stored bundle: evaluate the
		 * stored product identity, apply the override, select the group, classify
		 * against the suggestion-time current values (legacy results: the live values).
		 *
		 * The check lists (SOURCE-PHASE7B) are additive: conflicts, several (ambiguous with a
		 * current value), not_found, check_yourself (fields that can't be compared, with the
		 * current value and the reason), locs (fill locations) and option_locs (choice option
		 * locations, in option order); basis is the time of the stored result.
		 *
		 * @param IC_AI_Target $target    Target.
		 * @param int          $post_id   Post ID.
		 * @param array|null   $selection Override to evaluate instead of the stored one.
		 * @param array|null   $current   Current values to classify against (wire `current` shape), or null for the stored snapshot.
		 * @return array|null {identity, result, reason, overridden, override, trusted, selected, groups, current, legacy, fills, choices, matches, uncomparable, unmapped, conflicts, several, not_found, check_yourself, locs, option_locs, basis}; null without stored facts.
		 */
		public static function display( $target, $post_id, $selection = null, $current = null ) {
			if ( ! class_exists( 'IC_Source_Classifier', false ) || ! class_exists( 'IC_Source_Identity', false ) || ! class_exists( 'IC_Source_Units', false ) ) {
				return null;
			}
			$post_id = absint( $post_id );
			$entry   = self::entry( $post_id );
			if ( null === $entry || ! isset( $entry['analysis']['bundle'], $entry['analysis']['result'] ) || ! is_array( $entry['analysis']['bundle'] ) || ! is_array( $entry['analysis']['result'] ) ) {
				return null;
			}
			$schema = IC_AI_Source_Schema::schema_for( $target, $post_id );
			if ( empty( $schema ) ) {
				return null;
			}
			$bundle     = $entry['analysis']['bundle'];
			$result     = $entry['analysis']['result'];
			$groups     = self::bundle_groups( $bundle );
			$identity   = self::evaluate_bundle( $bundle, isset( $result['product_identity'] ) ? $result['product_identity'] : null );
			$items      = self::bundle_items( $bundle );
			$binding    = self::binding( $bundle );
			$override   = null !== $selection ? $selection : ( isset( $entry['identity_override'] ) ? $entry['identity_override'] : null );
			$overridden = IC_Source_Identity::override_applies( $override, $binding, $identity );
			$selected   = IC_Source_Identity::select_group( $items, $identity, $overridden && is_string( $override['group_id'] ?? null ) ? $override['group_id'] : null );
			$legacy     = ! isset( $result['current'] ) || ! is_array( $result['current'] );
			if ( ! is_array( $current ) ) {
				$current = $legacy ? self::current_values( $target, $post_id, self::stored_values( $target, $post_id ) ) : $result['current'];
			}
			$classified = IC_Source_Classifier::classify(
				array( $bundle ),
				$schema,
				$current,
				$identity + array(
					'overridden'  => $overridden,
					'selected'    => $selected,
					'group_count' => count( $groups ),
				)
			);
			$trusted    = empty( $classified['quarantined_by_identity'] );
			$display    = array(
				'identity'     => $identity,
				'result'       => isset( $identity['result'] ) && is_string( $identity['result'] ) ? $identity['result'] : '',
				'reason'       => isset( $identity['details']['reason'] ) && is_string( $identity['details']['reason'] ) ? $identity['details']['reason'] : '',
				'overridden'   => $overridden,
				'override'     => $overridden && null === $selection ? $override : null,
				'trusted'      => $trusted,
				'selected'     => $selected,
				'groups'       => array_values( array_filter( $groups, 'is_array' ) ),
				'current'      => $current,
				'legacy'       => $legacy,
				'fills'        => array(),
				'choices'      => array(),
				'matches'      => array(),
				'uncomparable' => array(),
				'unmapped'     => array(),
				'conflicts'      => array(),
				'several'        => array(),
				'not_found'      => array(),
				'check_yourself' => array(),
				'locs'           => array(),
				'option_locs'    => array(),
				'basis'          => isset( $result['at'] ) && is_string( $result['at'] ) ? $result['at'] : '',
			);
			if ( ! $trusted ) {
				return $display;
			}
			$units     = IC_AI_Source_Schema::store_units( $target, $post_id );
			$bundle_id = isset( $bundle['bundle_id'] ) && is_string( $bundle['bundle_id'] ) ? $bundle['bundle_id'] : '';
			foreach ( $schema as $schema_entry ) {
				$key  = $schema_entry['key'];
				$row  = isset( $classified['by_target'][ $key ] ) && is_array( $classified['by_target'][ $key ] ) ? $classified['by_target'][ $key ] : array();
				$list = isset( $row['candidates'] ) && is_array( $row['candidates'] ) ? array_values( array_filter( $row['candidates'], 'is_array' ) ) : array();
				$unit = isset( $units[ $key ] ) ? $units[ $key ] : '';
				$now  = isset( $current[ $key ] ) && is_scalar( $current[ $key ] ) ? trim( (string) $current[ $key ] ) : '';
				switch ( isset( $row['status'] ) ? $row['status'] : '' ) {
					case 'fill':
						if ( ! isset( $list[0] ) ) {
							break;
						}
						$value = self::fill_value( $schema_entry, $list[0], $units );
						if ( null === $value ) {
							$display['uncomparable'][]   = self::candidate_fact( $key, $list[0] );
							$display['check_yourself'][] = self::check_yourself( $key, $list[0], $now, $unit );
							break;
						}
						$display['fills'][]      = array(
							'key'      => $key,
							'value'    => $value,
							'unit'     => $unit,
							'evidence' => self::evidence( $list[0] ),
						);
						$display['locs'][ $key ] = isset( $list[0]['loc'] ) ? $list[0]['loc'] : null;
						break;
					case 'ambiguous':
						$options = array();
						$locs    = array();
						$cands   = array();
						$seen    = array();
						$failed  = null;
						foreach ( $list as $candidate ) {
							$value = self::fill_value( $schema_entry, $candidate, $units );
							if ( null === $value ) {
								if ( '' === $now ) {
									$display['uncomparable'][] = self::candidate_fact( $key, $candidate );
								}
								$failed = null === $failed ? $candidate : $failed;
								continue;
							}
							if ( isset( $seen[ $value ] ) ) {
								continue;
							}
							$seen[ $value ] = true;
							$options[]      = array(
								'value'    => $value,
								'evidence' => self::evidence( $candidate ),
							);
							$locs[]         = isset( $candidate['loc'] ) ? $candidate['loc'] : null;
							$cands[]        = $candidate;
						}
						if ( empty( $options ) ) {
							if ( null !== $failed ) {
								$display['check_yourself'][] = self::check_yourself( $key, $failed, $now, $unit );
							}
							break;
						}
						if ( '' === $now ) {
							$display['choices'][]           = array(
								'key'     => $key,
								'unit'    => $unit,
								'options' => $options,
							);
							$display['option_locs'][ $key ] = $locs;
							break;
						}
						$same = null;
						foreach ( $options as $index => $option ) {
							$options[ $index ]['loc'] = $locs[ $index ];
							if ( null === $same && self::same_as_current( $option['value'], $unit, $now ) ) {
								$same = $index;
							}
						}
						if ( null === $same && method_exists( 'IC_Source_Classifier', 'matches' ) ) {
							// The same value in another unit ("0.23 kV" for "230 V"), by the classifier's own comparison.
							$type_units = isset( $schema_entry['units'] ) && is_array( $schema_entry['units'] ) ? $schema_entry['units'] : array();
							foreach ( $cands as $index => $candidate ) {
								if ( IC_Source_Classifier::matches( isset( $schema_entry['type'] ) ? $schema_entry['type'] : '', $candidate, $now, $type_units ) ) {
									$same = $index;
									break;
								}
							}
						}
						// "same": the option equal to the current value (display only; the field stays several values).
						$display['several'][] = array(
							'key'     => $key,
							'current' => $now,
							'unit'    => $unit,
							'options' => $options,
							'same'    => $same,
						);
						break;
					case 'conflict':
						if ( ! isset( $list[0] ) ) {
							break;
						}
						$value = self::fill_value( $schema_entry, $list[0], $units );
						if ( null === $value ) {
							$display['check_yourself'][] = self::check_yourself( $key, $list[0], $now, $unit );
							break;
						}
						$display['conflicts'][] = array(
							'key'       => $key,
							'current'   => $now,
							'value'     => $value,
							'unit'      => $unit,
							'evidence'  => self::evidence( $list[0] ),
							'loc'       => isset( $list[0]['loc'] ) ? $list[0]['loc'] : null,
							'bundle_id' => isset( $list[0]['from']['bundle_id'] ) && is_string( $list[0]['from']['bundle_id'] ) ? $list[0]['from']['bundle_id'] : $bundle_id,
						);
						break;
					case 'match':
						$display['matches'][] = $key;
						break;
					case 'uncomparable':
						if ( isset( $list[0] ) ) {
							$display['uncomparable'][]   = self::candidate_fact( $key, $list[0] );
							$display['check_yourself'][] = self::check_yourself( $key, $list[0], $now, $unit );
						}
						break;
					case 'not_found':
						$display['not_found'][] = $key;
						break;
				}
			}
			foreach ( isset( $bundle['unmapped'] ) && is_array( $bundle['unmapped'] ) ? $bundle['unmapped'] : array() as $fact ) {
				if ( ! is_array( $fact ) ) {
					continue;
				}
				$display['unmapped'][] = array(
					'label' => isset( $fact['label'] ) && is_scalar( $fact['label'] ) ? (string) $fact['label'] : '',
					'value' => isset( $fact['value'] ) && is_scalar( $fact['value'] ) ? (string) $fact['value'] : '',
					'unit'  => isset( $fact['unit'] ) && is_scalar( $fact['unit'] ) ? (string) $fact['unit'] : '',
				);
			}
			return $display;
		}

		/**
		 * Returns the values a "Check against PDF" apply selection resolves to, from the stored facts only.
		 *
		 * Only a trusted display() is used; the request names keys and option indexes, never values.
		 * A several-values field whose options are one value is a replacement (as the panel shows it).
		 *
		 * @param IC_AI_Target $target    Target.
		 * @param int          $post_id   Post ID.
		 * @param array        $selection {replace: keys, fill: keys, choice: {key: option index|'keep'}}.
		 * @param array|null   $current   Current values to classify against (the review page: the stored values), or null for the stored snapshot.
		 * @return array List of {key, status conflict|fill|ambiguous, value, unit, old, loc, bundle_id}, in the panel order.
		 */
		public static function check_values( $target, $post_id, array $selection, $current = null ) {
			$display = self::display( $target, $post_id, null, is_array( $current ) ? $current : null );
			if ( ! is_array( $display ) || empty( $display['trusted'] ) ) {
				return array();
			}
			$keys    = static function ( $items ) {
				return is_array( $items ) ? array_values( array_filter( $items, 'is_string' ) ) : array();
			};
			$replace = $keys( isset( $selection['replace'] ) ? $selection['replace'] : array() );
			$fill    = $keys( isset( $selection['fill'] ) ? $selection['fill'] : array() );
			$choice  = isset( $selection['choice'] ) && is_array( $selection['choice'] ) ? $selection['choice'] : array();
			$current = isset( $display['current'] ) && is_array( $display['current'] ) ? $display['current'] : array();
			$entry   = self::entry( $post_id );
			$bundle  = isset( $entry['analysis']['bundle']['bundle_id'] ) && is_string( $entry['analysis']['bundle']['bundle_id'] ) ? $entry['analysis']['bundle']['bundle_id'] : '';
			$picked  = array(
				'replace' => array(),
				'fill'    => array(),
				'several' => array(),
			);
			$index   = static function ( $key ) use ( $choice ) {
				return isset( $choice[ $key ] ) && is_int( $choice[ $key ] ) ? $choice[ $key ] : null;
			};
			foreach ( $display['conflicts'] as $conflict ) {
				if ( in_array( $conflict['key'], $replace, true ) ) {
					$picked['replace'][ $conflict['key'] ] = array( 'conflict', $conflict['value'], $conflict['unit'], $conflict['loc'], $conflict['bundle_id'] );
				}
			}
			foreach ( $display['several'] as $several ) {
				$key = $several['key'];
				if ( 1 === count( $several['options'] ) ) {
					$option = $several['options'][0];
					$shown  = '' !== (string) $several['unit'] ? $option['value'] . ' ' . $several['unit'] : (string) $option['value'];
					if ( in_array( $key, $replace, true ) && $shown !== (string) $several['current'] ) {
						$picked['replace'][ $key ] = array( 'ambiguous', $option['value'], $several['unit'], $option['loc'], $bundle );
					}
					continue;
				}
				$at = $index( $key );
				if ( null !== $at && isset( $several['options'][ $at ] ) ) {
					$picked['several'][ $key ] = array( 'ambiguous', $several['options'][ $at ]['value'], $several['unit'], $several['options'][ $at ]['loc'], $bundle );
				}
			}
			foreach ( $display['fills'] as $item ) {
				if ( in_array( $item['key'], $fill, true ) ) {
					$picked['fill'][ $item['key'] ] = array( 'fill', $item['value'], $item['unit'], isset( $display['locs'][ $item['key'] ] ) ? $display['locs'][ $item['key'] ] : null, $bundle );
				}
			}
			foreach ( $display['choices'] as $item ) {
				$key = $item['key'];
				$at  = $index( $key );
				if ( null !== $at && isset( $item['options'][ $at ] ) ) {
					$picked['several'][ $key ] = array( 'ambiguous', $item['options'][ $at ]['value'], $item['unit'], isset( $display['option_locs'][ $key ][ $at ] ) ? $display['option_locs'][ $key ][ $at ] : null, $bundle );
				}
			}
			// The order of the check panel: different, empty here, several values.
			$values = array();
			foreach ( $picked['replace'] + $picked['fill'] + $picked['several'] as $key => $item ) {
				$values[] = array(
					'key'       => (string) $key,
					'status'    => $item[0],
					'value'     => (string) $item[1],
					'unit'      => (string) $item[2],
					'old'       => isset( $current[ $key ] ) && is_scalar( $current[ $key ] ) ? (string) $current[ $key ] : '',
					'loc'       => is_array( $item[3] ) ? $item[3] : null,
					'bundle_id' => (string) $item[4],
				);
			}
			return $values;
		}

		/**
		 * Appends applied-value entries to the audit list of a post, keeping the last APPLIED_LIMIT.
		 *
		 * The list is restricted post meta (underscore key, not registered for REST) and is never shown.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $entries List of {target, old, new, bundle_id, loc, user, time, stage?}; stage is 'form' for a sidebar apply, 'undo' for a bulk check undo.
		 * @return void
		 */
		public static function record_applied( $post_id, array $entries ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || empty( $entries ) ) {
				return;
			}
			$list = get_post_meta( $post_id, self::APPLIED_META_KEY, true );
			$list = is_array( $list ) ? array_values( $list ) : array();
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['target'] ) ) {
					continue;
				}
				$row = array(
					'target'    => (string) $entry['target'],
					'old'       => isset( $entry['old'] ) && is_scalar( $entry['old'] ) ? (string) $entry['old'] : '',
					'new'       => isset( $entry['new'] ) && is_scalar( $entry['new'] ) ? (string) $entry['new'] : '',
					'bundle_id' => isset( $entry['bundle_id'] ) && is_string( $entry['bundle_id'] ) ? $entry['bundle_id'] : '',
					'loc'       => isset( $entry['loc'] ) && is_array( $entry['loc'] ) ? $entry['loc'] : null,
					'user'      => isset( $entry['user'] ) ? absint( $entry['user'] ) : 0,
					'time'      => isset( $entry['time'] ) && is_string( $entry['time'] ) ? $entry['time'] : gmdate( 'c' ),
				);
				if ( isset( $entry['stage'] ) && in_array( $entry['stage'], array( 'form', 'undo' ), true ) ) {
					// OQ-7: a sidebar apply is recorded when it reaches the editor form, before the post is saved;
					// an undo of the bulk check restores the value before an apply.
					$row['stage'] = $entry['stage'];
				}
				$list[] = $row;
			}
			// update_metadata() unslashes; the list read back above is raw, so slash all of it to keep every row's backslashes.
			update_post_meta( $post_id, self::APPLIED_META_KEY, wp_slash( array_slice( $list, -self::APPLIED_LIMIT ) ) );
		}

		/**
		 * Marks applied values as the current values of the stored result, so they classify as `match`.
		 *
		 * Only results with a `current` snapshot change; a legacy result classifies against the live values.
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @param array        $applied List of {key, value} (store values).
		 * @return void
		 */
		public static function mark_applied_current( $target, $post_id, array $applied ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! isset( $entry['analysis']['result']['current'] ) || ! is_array( $entry['analysis']['result']['current'] ) || empty( $applied ) ) {
				return;
			}
			foreach ( $applied as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['key'], $item['value'] ) ) {
					continue;
				}
				$key    = (string) $item['key'];
				$values = self::current_values( $target, $post_id, array( $key => $item['value'] ) );
				if ( isset( $values[ $key ] ) ) {
					$entry['analysis']['result']['current'][ $key ] = $values[ $key ];
				} else {
					unset( $entry['analysis']['result']['current'][ $key ] );
				}
			}
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Stores an identity override (I3) for the stored facts of a post: "Use this PDF anyway" / "Use <name>".
		 *
		 * No remote call and no credit: the override only reveals the values already read. Every binding
		 * field is copied from the stored bundle (contract section 3); the service honours it on form (b).
		 *
		 * @param IC_AI_Target $target   Target.
		 * @param int          $post_id  Post ID.
		 * @param string       $group_id Picked group ID ('' = the whole PDF, MISMATCH only).
		 * @param int          $user_id  User who chose it.
		 * @return array|WP_Error Entry, or ic_ai_source_override_invalid.
		 */
		public static function set_override( $target, $post_id, $group_id, $user_id ) {
			$post_id = absint( $post_id );
			$invalid = new WP_Error( 'ic_ai_source_override_invalid', '' );
			$entry   = self::entry( $post_id );
			if ( null === $entry || ! class_exists( 'IC_Source_Identity', false ) || ! isset( $entry['analysis']['bundle'] ) || ! is_array( $entry['analysis']['bundle'] ) ) {
				return $invalid;
			}
			$sources = self::sources( $post_id );
			$source  = ! empty( $sources ) ? $sources[0] : null;
			$file    = self::file_state( $post_id );
			if ( null === $source || empty( $file['exists'] ) || $file['content_sha256'] !== $source['content_sha256'] || ! self::bundle_valid( $target, $post_id, $source ) ) {
				return $invalid;
			}
			$display = self::display( $target, $post_id );
			if ( null === $display ) {
				return $invalid;
			}
			$bundle   = $entry['analysis']['bundle'];
			$binding  = self::binding( $bundle );
			$group_id = is_string( $group_id ) ? $group_id : '';
			$group    = '' === $group_id ? null : $group_id;
			if ( ! in_array( $display['result'], array( 'MISMATCH', 'AMBIGUOUS' ), true ) || ( 'AMBIGUOUS' === $display['result'] && null === $group ) ) {
				return $invalid;
			}
			if ( null !== $group && ! in_array( $group, $binding['group_ids'], true ) ) {
				return $invalid;
			}
			$override = self::override_for( $bundle, $group, $display['result'], $user_id );
			if ( ! IC_Source_Identity::valid_override_shape( $override ) || ! IC_Source_Identity::override_applies( $override, $binding, $display['identity'] ) ) {
				return $invalid;
			}
			$entry['identity_override'] = $override;
			self::put_entry( $post_id, $entry );
			return $entry;
		}

		/**
		 * Removes the identity override of a post (Undo).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function clear_override( $post_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! array_key_exists( 'identity_override', $entry ) ) {
				return;
			}
			unset( $entry['identity_override'] );
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Returns how many fields an override for a group would fill (no AI call).
		 *
		 * @param IC_AI_Target $target   Target.
		 * @param int          $post_id  Post ID.
		 * @param string       $group_id Group ID ('' = the whole PDF).
		 * @return int
		 */
		public static function fill_count( $target, $post_id, $group_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! isset( $entry['analysis']['bundle'] ) || ! is_array( $entry['analysis']['bundle'] ) ) {
				return 0;
			}
			$base = self::display( $target, $post_id );
			if ( null === $base ) {
				return 0;
			}
			$display = self::display( $target, $post_id, self::override_for( $entry['analysis']['bundle'], is_string( $group_id ) && '' !== $group_id ? $group_id : null, $base['result'], get_current_user_id() ) );
			return null === $display ? 0 : count( $display['fills'] );
		}

		/**
		 * Builds an override for a bundle, keys in contract order.
		 *
		 * @param array       $bundle   Facts bundle.
		 * @param string|null $group_id Group ID or null.
		 * @param string      $result   Evaluated identity result.
		 * @param int         $user_id  User ID.
		 * @return array
		 */
		private static function override_for( array $bundle, $group_id, $result, $user_id ) {
			$binding  = self::binding( $bundle );
			$override = array();
			foreach ( IC_Source_Identity::OVERRIDE_KEYS as $key ) {
				switch ( $key ) {
					case 'group_id':
						$override[ $key ] = $group_id;
						break;
					case 'result':
						$override[ $key ] = (string) $result;
						break;
					case 'user_id':
						$override[ $key ] = (int) $user_id;
						break;
					case 'at':
						$override[ $key ] = gmdate( 'c' );
						break;
					default:
						$override[ $key ] = $binding[ $key ];
				}
			}
			return $override;
		}

		/**
		 * Returns the override binding of a bundle {bundle_id, content_sha256, item_id, normalizer, facts_version, schema_hash, group_ids}.
		 *
		 * @param array $bundle Facts bundle.
		 * @return array
		 */
		private static function binding( array $bundle ) {
			$group_ids = array();
			foreach ( self::bundle_groups( $bundle ) as $group ) {
				if ( is_array( $group ) && isset( $group['group_id'] ) && is_string( $group['group_id'] ) ) {
					$group_ids[] = $group['group_id'];
				}
			}
			return array(
				'bundle_id'      => (string) ( $bundle['bundle_id'] ?? '' ),
				'content_sha256' => (string) ( $bundle['source']['content_sha256'] ?? '' ),
				'item_id'        => (string) ( $bundle['item']['id'] ?? '' ),
				'normalizer'     => (string) ( $bundle['source']['normalizer'] ?? '' ),
				'facts_version'  => (string) ( $bundle['facts_version'] ?? '' ),
				'schema_hash'    => (string) ( $bundle['schema_hash'] ?? '' ),
				'group_ids'      => $group_ids,
			);
		}

		/**
		 * Returns the raw identity groups of a bundle's item.
		 *
		 * @param array $bundle Facts bundle.
		 * @return array
		 */
		private static function bundle_groups( array $bundle ) {
			return isset( $bundle['item']['identities'] ) && is_array( $bundle['item']['identities'] ) ? $bundle['item']['identities'] : array();
		}

		/**
		 * Returns the identity items of a bundle as the service builds them.
		 *
		 * @param array $bundle Facts bundle.
		 * @return array
		 */
		private static function bundle_items( array $bundle ) {
			$item = isset( $bundle['item'] ) && is_array( $bundle['item'] ) ? $bundle['item'] : array();
			return array(
				array(
					'item_id'            => (string) ( $item['id'] ?? 'whole' ),
					'identities'         => self::bundle_groups( $bundle ),
					'identity_truncated' => intval( $bundle['truncated']['identity'] ?? 0 ) >= 1,
				),
			);
		}

		/**
		 * Evaluates a wire product identity against a bundle (the service's evaluate step).
		 *
		 * @param array $bundle Facts bundle.
		 * @param mixed $wire   Wire product_identity.
		 * @return array Identity result.
		 */
		private static function evaluate_bundle( array $bundle, $wire ) {
			$parsed = IC_Source_Identity::parse_product_identity( $wire );
			return IC_Source_Identity::evaluate(
				self::bundle_items( $bundle ),
				is_array( $parsed ) && is_array( $parsed['product'] ?? null ) ? $parsed['product'] : array(),
				is_array( $parsed ) && is_array( $parsed['config'] ?? null ) ? $parsed['config'] : array()
			);
		}

		/**
		 * Whether a PDF value (in the store unit) is the current value as written: evidence normalization
		 * of the value, or of the value written with its unit ("230 V", "230V"), as the classifier's text rule.
		 *
		 * @param string $value Option value.
		 * @param string $unit  Store unit ('' when none).
		 * @param string $now   Current value.
		 * @return bool
		 */
		private static function same_as_current( $value, $unit, $now ) {
			$now = IC_Source_Text::evidence( (string) $now );
			if ( '' === $now ) {
				return false;
			}
			$value = (string) $value;
			$unit  = trim( (string) $unit );
			if ( IC_Source_Text::evidence( $value ) === $now ) {
				return true;
			}
			return '' !== $unit && ( IC_Source_Text::evidence( $value . ' ' . $unit ) === $now || IC_Source_Text::evidence( $value . $unit ) === $now );
		}

		/**
		 * Returns one candidate value in the store unit of its schema entry, or null when it can't be converted.
		 *
		 * A text or enum_text field without a store unit gets the verified raw_value as printed in the PDF
		 * ("50/60Hz ±3Hz", "230 V") when it is non-empty; without one it keeps the PDF's unit (with_document_unit()).
		 * Text with a store unit and number/range fields keep the value in the store unit.
		 *
		 * @param array $entry     Schema entry {key, type}.
		 * @param mixed $candidate Candidate {value, unit}.
		 * @param array $units     Store units keyed by schema key.
		 * @return string|null
		 */
		private static function fill_value( array $entry, $candidate, array $units ) {
			if ( ! is_array( $candidate ) || ! isset( $candidate['value'] ) || ! is_scalar( $candidate['value'] ) ) {
				return null;
			}
			$key   = $entry['key'];
			$value = $candidate['value'];
			if ( ! isset( $units[ $key ] ) && in_array( $entry['type'], array( 'text', 'enum_text' ), true ) && isset( $candidate['raw_value'] ) && is_scalar( $candidate['raw_value'] ) && '' !== trim( (string) $candidate['raw_value'] ) ) {
				return (string) $candidate['raw_value'];
			}
			if ( ( 'number' === $entry['type'] || 'range' === $entry['type'] ) && isset( $units[ $key ] ) ) {
				$unit = isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? trim( (string) $candidate['unit'] ) : '';
				if ( '' !== $unit && IC_Source_Units::normalize( $unit ) !== IC_Source_Units::normalize( $units[ $key ] ) ) {
					$value = self::convert_value( $value, $unit, $units[ $key ] );
					if ( null === $value ) {
						return null;
					}
				}
			}
			$value = is_float( $value ) ? self::format_number( $value ) : (string) $value;
			if ( ! isset( $units[ $key ] ) && in_array( $entry['type'], array( 'text', 'enum_text' ), true ) ) {
				$value = self::with_document_unit( $value, $candidate );
			}
			return $value;
		}

		/**
		 * Returns a value of a field without a store unit with the unit the PDF writes ("230" + "V" -> "230 V").
		 *
		 * A bare number in a text field would lose its unit on the product page.
		 *
		 * @param string $value     Candidate value.
		 * @param array  $candidate Candidate {value, unit}.
		 * @return string
		 */
		private static function with_document_unit( $value, array $candidate ) {
			$unit = isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? trim( (string) $candidate['unit'] ) : '';
			$text = rtrim( $value );
			if ( '' === $unit || '' === $text ) {
				return $value;
			}
			if ( strlen( $text ) >= strlen( $unit ) && 0 === substr_compare( $text, $unit, -strlen( $unit ) ) ) {
				return $value;
			}
			return $text . ' ' . $unit;
		}

		/**
		 * Returns the evidence of a candidate: the page from its location and the snippet.
		 *
		 * @param array $candidate Candidate {loc, page?, snippet}.
		 * @return array {page: int|null, snippet: string}.
		 */
		private static function evidence( array $candidate ) {
			$page = null;
			if ( isset( $candidate['loc']['kind'], $candidate['loc']['page'] ) && 'page' === $candidate['loc']['kind'] && is_int( $candidate['loc']['page'] ) ) {
				$page = $candidate['loc']['page'];
			} elseif ( isset( $candidate['page'] ) && is_int( $candidate['page'] ) ) {
				$page = $candidate['page'];
			}
			return array(
				'page'    => $page,
				'snippet' => isset( $candidate['snippet'] ) && is_scalar( $candidate['snippet'] ) ? (string) $candidate['snippet'] : '',
			);
		}

		/**
		 * Returns a candidate as an uncomparable fact {key, value, unit} (value and unit as read).
		 *
		 * @param string $key       Schema key.
		 * @param array  $candidate Candidate.
		 * @return array
		 */
		private static function candidate_fact( $key, array $candidate ) {
			return array(
				'key'   => (string) $key,
				'value' => isset( $candidate['value'] ) && is_scalar( $candidate['value'] ) ? (string) $candidate['value'] : '',
				'unit'  => isset( $candidate['unit'] ) && is_scalar( $candidate['unit'] ) ? (string) $candidate['unit'] : '',
			);
		}

		/**
		 * Returns a fact that can't be compared automatically ("Check yourself").
		 *
		 * The reason is 'unit' when the PDF's unit can't be converted to the store unit, else 'other'.
		 *
		 * @param string $key       Schema key.
		 * @param array  $candidate Candidate.
		 * @param string $current   Current value ('' when empty).
		 * @param string $unit      Store unit or ''.
		 * @return array {key, current, value, unit, reason, evidence, loc}.
		 */
		private static function check_yourself( $key, array $candidate, $current, $unit ) {
			$fact = self::candidate_fact( $key, $candidate );
			$from = trim( $fact['unit'] );
			return array(
				'key'      => $fact['key'],
				'current'  => (string) $current,
				'value'    => $fact['value'],
				'unit'     => $fact['unit'],
				'reason'   => '' !== (string) $unit && '' !== $from && null === IC_Source_Units::convert( 1, $from, $unit ) ? 'unit' : 'other',
				'evidence' => self::evidence( $candidate ),
				'loc'      => isset( $candidate['loc'] ) ? $candidate['loc'] : null,
			);
		}

		/**
		 * Records the consent of the first click that sends the source.
		 *
		 * @param int $post_id Post ID.
		 * @param int $user_id User ID.
		 * @return void
		 */
		public static function record_consent( $post_id, $user_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! empty( $entry['consent'] ) ) {
				return;
			}
			$entry['consent'] = array(
				'user_id' => absint( $user_id ),
				'at'      => gmdate( 'c' ),
			);
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Drops the stored facts bundle (the source then reads as changed).
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function drop_bundle( $post_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry ) {
				return;
			}
			$entry['analysis'] = null;
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Keeps a read refusal code on the source.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $code    Error code.
		 * @return void
		 */
		public static function mark_read_error( $post_id, $code ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! in_array( $code, self::READ_ERROR_CODES, true ) ) {
				return;
			}
			$entry['read_error'] = $code;
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Clears a kept read refusal code.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public static function clear_read_error( $post_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || empty( $entry['read_error'] ) ) {
				return;
			}
			$entry['read_error'] = '';
			self::put_entry( $post_id, $entry );
		}

		/**
		 * Returns the sidebar data of a post (read-only).
		 *
		 * @param IC_AI_Target $target  Target.
		 * @param int          $post_id Post ID.
		 * @return array {available, source, costs, predicted, limits, identifier_fields}.
		 */
		public static function sidebar_state( $target, $post_id ) {
			$post_id    = absint( $post_id );
			$costs      = self::credit_costs();
			$capability = self::capability();
			$state      = array(
				'available'         => self::available_for( $target, $post_id ),
				'source'            => null,
				'costs'             => $costs,
				'predicted'         => array(
					'enhance'       => $costs['enhance'],
					'analyze_again' => $costs['enhance'],
				),
				'limits'            => array(
					'max_file_size' => $capability['max_file_size'],
					'max_pages'     => $capability['max_pages'],
				),
				'identifier_fields' => array(),
			);
			if ( ! $state['available'] ) {
				return $state;
			}
			$state['identifier_fields'] = IC_AI_Source_Schema::identifier_fields( $target );

			$entry = self::entry( $post_id );
			$file  = null !== $entry ? self::file_state( $post_id ) : array( 'exists' => false );
			if ( null === $entry || empty( $file['exists'] ) ) {
				return $state;
			}
			$sources  = self::sources( $post_id );
			$source   = ! empty( $sources ) ? $sources[0] : null;
			$valid    = null !== $source && $file['content_sha256'] === $source['content_sha256'] && self::bundle_valid( $target, $post_id, $source, $capability );
			$reused   = ! $valid && null !== $source && $file['content_sha256'] === $source['content_sha256'] && self::service_facts_cached( $target, $post_id, $capability );
			$identity = isset( $entry['analysis']['result']['identity'] ) && is_array( $entry['analysis']['result']['identity'] ) ? $entry['analysis']['result']['identity'] : null;
			$read_at  = isset( $entry['read_at'] ) && is_string( $entry['read_at'] ) ? $entry['read_at'] : '';
			$error    = isset( $entry['read_error'] ) && in_array( $entry['read_error'], self::READ_ERROR_CODES, true ) ? $entry['read_error'] : '';
			$verdict  = null !== $identity && isset( $identity['result'] ) && is_string( $identity['result'] ) ? $identity['result'] : '';
			$analysis = (int) $costs['source_analysis'];

			$overridden = false;
			if ( '' !== $error ) {
				$status = 'cant_read';
			} elseif ( $valid ) {
				$status = in_array( $verdict, array( 'MISMATCH', 'AMBIGUOUS' ), true ) ? 'not_used' : 'used';
				if ( 'not_used' === $status && isset( $entry['identity_override'] ) ) {
					$display    = self::display( $target, $post_id );
					$overridden = null !== $display && ! empty( $display['overridden'] );
					$status     = $overridden ? 'used' : $status;
				}
			} elseif ( '' !== $read_at ) {
				$status = 'changed';
			} else {
				$status = 'not_read';
			}

			$state['source']    = array(
				'source_id'     => isset( $entry['source_id'] ) ? (string) $entry['source_id'] : '',
				'attachment_id' => absint( $entry['ref']['attachment_id'] ),
				'filename'      => isset( $entry['filename'] ) && is_string( $entry['filename'] ) ? $entry['filename'] : '',
				'size'          => isset( $entry['size'] ) ? absint( $entry['size'] ) : 0,
				'status'        => $status,
				'read_before'   => '' !== $read_at || ( null !== $source && null !== $source['bundle'] ),
				'bundle_valid'  => $valid,
				'file_ok'       => true,
				'identity'      => $identity,
				'has_consent'   => ! empty( $entry['consent'] ),
				'overridden'    => $overridden,
				'facts_reused'  => $reused,
			);
			$state['predicted'] = array(
				'enhance'       => $costs['enhance'] + ( $valid || $reused ? 0 : $analysis ),
				'analyze_again' => $costs['enhance'] + $analysis,
			);
			if ( self::check_available() ) {
				$state['predicted']['check'] = self::check_credits( $target, $post_id );
			}
			return $state;
		}

		/**
		 * Returns an empty source map.
		 *
		 * @return array
		 */
		private static function empty_map() {
			return array(
				'v'       => 1,
				'order'   => array(),
				'sources' => array(),
			);
		}

		/**
		 * Replaces the first source entry and stores the map.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $entry   Entry.
		 * @return void
		 */
		private static function put_entry( $post_id, array $entry ) {
			$map       = self::map( $post_id );
			$source_id = ! empty( $map['order'] ) ? reset( $map['order'] ) : '';
			if ( ! is_string( $source_id ) || '' === $source_id ) {
				return;
			}
			$map['sources'][ $source_id ] = $entry;
			self::save_map( $post_id, $map );
		}

		/**
		 * Resets an entry for new file content, keeping the old bundle as previous.
		 *
		 * @param array $entry Entry.
		 * @param array $file  Checked file.
		 * @return array
		 */
		private static function reset_for_new_content( array $entry, array $file ) {
			if ( isset( $entry['analysis']['bundle'] ) && is_array( $entry['analysis']['bundle'] ) ) {
				$entry['previous'] = array(
					'bundle'      => $entry['analysis']['bundle'],
					'replaced_at' => gmdate( 'c' ),
				);
			}
			unset( $entry['identity_override'] );
			$entry['analysis']       = null;
			$entry['consent']        = null;
			$entry['read_at']        = '';
			$entry['read_error']     = '';
			$entry['reanalyze']      = false;
			$entry['content_sha256'] = $file['content_sha256'];
			$entry['size']           = $file['size'];
			$entry['filename']       = $file['filename'];
			$entry['media_type']     = $file['media_type'];
			return $entry;
		}

		/**
		 * Re-checks the attached file and resets the entry when its content changed.
		 *
		 * @param int $post_id Post ID.
		 * @return array|WP_Error {entry, file}.
		 */
		private static function refreshed( $post_id ) {
			$entry = self::entry( $post_id );
			if ( null === $entry || ! isset( $entry['ref']['attachment_id'] ) ) {
				return new WP_Error( 'ic_ai_source_file_missing', '' );
			}
			$file = self::check_attachment( $entry['ref']['attachment_id'] );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			if ( ! isset( $entry['content_sha256'] ) || $entry['content_sha256'] !== $file['content_sha256'] ) {
				self::retire( $post_id, $entry );
				$entry = self::restore_retired( $post_id, self::reset_for_new_content( $entry, $file ) );
				self::put_entry( $post_id, $entry );
			}
			return array(
				'entry' => $entry,
				'file'  => $file,
			);
		}

		/**
		 * Returns the stored identity summary of a response identity block.
		 *
		 * @param array $identity Response identity {result, item_id, group_id, basis, details}.
		 * @return array {result, reason, basis, item_id, group_id, details: {comparable, agreed, candidates}, overridden}.
		 */
		private static function identity_summary( array $identity ) {
			$details = isset( $identity['details'] ) && is_array( $identity['details'] ) ? $identity['details'] : array();
			$strings = static function ( $items ) {
				return is_array( $items ) ? array_values( array_map( 'strval', array_filter( $items, 'is_scalar' ) ) ) : array();
			};
			return array(
				'result'     => isset( $identity['result'] ) && is_string( $identity['result'] ) ? $identity['result'] : '',
				'reason'     => isset( $details['reason'] ) && is_string( $details['reason'] ) ? $details['reason'] : '',
				'basis'      => $strings( isset( $identity['basis'] ) ? $identity['basis'] : array() ),
				'item_id'    => isset( $identity['item_id'] ) && is_string( $identity['item_id'] ) ? $identity['item_id'] : null,
				'group_id'   => isset( $identity['group_id'] ) && is_string( $identity['group_id'] ) ? $identity['group_id'] : null,
				'details'    => array(
					'comparable' => $strings( isset( $details['comparable'] ) ? $details['comparable'] : array() ),
					'agreed'     => $strings( isset( $details['agreed'] ) ? $details['agreed'] : array() ),
					'candidates' => isset( $details['candidates'] ) ? absint( $details['candidates'] ) : 0,
				),
				'overridden' => ! empty( $identity['overridden'] ),
			);
		}

		/**
		 * Returns the ambiguous targets of a classification.
		 *
		 * @param array $classified Classification.
		 * @return array List of {key, count}.
		 */
		private static function ambiguous( array $classified ) {
			$out = array();
			if ( ! empty( $classified['quarantined_by_identity'] ) || empty( $classified['by_target'] ) || ! is_array( $classified['by_target'] ) ) {
				return $out;
			}
			foreach ( $classified['by_target'] as $key => $item ) {
				if ( is_array( $item ) && isset( $item['status'] ) && 'ambiguous' === $item['status'] ) {
					$out[] = array(
						'key'   => (string) $key,
						'count' => isset( $item['candidates'] ) && is_array( $item['candidates'] ) ? count( $item['candidates'] ) : 0,
					);
				}
			}
			return $out;
		}

		/**
		 * Converts a number or an "a to b" range between units.
		 *
		 * @param mixed  $value Value.
		 * @param string $from  Unit of the value.
		 * @param string $to    Store unit.
		 * @return float|string|null Null when not convertible.
		 */
		private static function convert_value( $value, $from, $to ) {
			if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
				$converted = IC_Source_Units::convert( (float) $value, $from, $to );
				return null === $converted ? null : (float) $converted;
			}
			if ( is_string( $value ) && preg_match( '/^\s*(-?[0-9]+(?:\.[0-9]+)?)\s+to\s+(-?[0-9]+(?:\.[0-9]+)?)\s*$/', $value, $match ) ) {
				$low  = IC_Source_Units::convert( (float) $match[1], $from, $to );
				$high = IC_Source_Units::convert( (float) $match[2], $from, $to );
				return null === $low || null === $high ? null : self::format_number( $low ) . ' to ' . self::format_number( $high );
			}
			return null;
		}

		/**
		 * Formats a converted number without trailing zeros.
		 *
		 * @param float $value Value.
		 * @return string
		 */
		private static function format_number( $value ) {
			return rtrim( rtrim( sprintf( '%.6F', (float) $value ), '0' ), '.' );
		}

		/**
		 * Whether a file is a PDF by its content.
		 *
		 * @param string $path File path.
		 * @return bool
		 */
		private static function is_pdf_file( $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local media library file, first bytes only.
			$head = file_get_contents( $path, false, null, 0, self::MAGIC_WINDOW );
			if ( ! is_string( $head ) || false === strpos( $head, '%PDF-' ) ) {
				return false;
			}
			if ( class_exists( 'finfo' ) ) {
				$finfo = new finfo( FILEINFO_MIME_TYPE );
				return self::MEDIA_TYPE === $finfo->file( $path );
			}
			$type = wp_check_filetype( $path );
			return 'pdf' === $type['ext'];
		}

		/**
		 * Returns the given plan or the cached active plan.
		 *
		 * @param array|null $plan Plan.
		 * @return array
		 */
		private static function plan( $plan ) {
			if ( null === $plan ) {
				return self::active_plan();
			}
			return is_array( $plan ) ? $plan : array();
		}

		/**
		 * Returns a positive integer from an int, a digit-only string or an integral float.
		 *
		 * @param mixed $value Value.
		 * @return int Value > 0, else 0.
		 */
		private static function positive_int( $value ) {
			if ( is_int( $value ) ) {
				return $value > 0 ? $value : 0;
			}
			if ( is_string( $value ) && preg_match( '/^[0-9]+$/', $value ) ) {
				$value = (int) $value;
				return $value > 0 ? $value : 0;
			}
			if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value && $value >= 1 && $value <= PHP_INT_MAX ) {
				return (int) $value;
			}
			return 0;
		}
	}
}
