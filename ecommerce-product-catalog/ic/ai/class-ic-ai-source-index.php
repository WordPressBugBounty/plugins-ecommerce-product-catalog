<?php
/**
 * Source document content index of AI targets.
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_Source_Index', false ) ) {
	/**
	 * Keeps one _ic_ai_source_content meta row per distinct source content hash
	 * of a post's source map, and finds posts by content hash.
	 *
	 * Registers no hooks; the caller runs sync() after writing the source map.
	 */
	class IC_AI_Source_Index {
		/**
		 * Index meta key (multiple rows, one per content hash).
		 */
		const META_KEY = '_ic_ai_source_content';

		/**
		 * Source map meta key.
		 */
		const SOURCES_META_KEY = '_ic_ai_sources';

		/**
		 * Valid content hash pattern.
		 */
		const HASH_PATTERN = '/^[0-9a-f]{64}$/';

		/**
		 * Returns the distinct content hashes of a source map.
		 *
		 * @param mixed $map Source map {sources: {id: {content_sha256, ...}}}.
		 * @return string[] Lower-case hashes, sorted.
		 */
		public static function hashes_from_map( $map ) {
			if ( ! is_array( $map ) || ! isset( $map['sources'] ) || ! is_array( $map['sources'] ) ) {
				return array();
			}
			$values = array();
			foreach ( $map['sources'] as $source ) {
				if ( is_array( $source ) && isset( $source['content_sha256'] ) ) {
					$values[] = $source['content_sha256'];
				}
			}
			return self::valid_hashes( $values );
		}

		/**
		 * Returns the indexed content hashes of a post.
		 *
		 * @param int $post_id Post ID.
		 * @return string[] Lower-case hashes, sorted.
		 */
		public static function hashes( $post_id ) {
			$post_id = absint( $post_id );
			if ( ! $post_id ) {
				return array();
			}
			return self::valid_hashes( get_post_meta( $post_id, self::META_KEY, false ) );
		}

		/**
		 * Rewrites the index rows of a post from its source map.
		 *
		 * @param int        $post_id Post ID.
		 * @param array|null $map     Source map; null reads the stored _ic_ai_sources map.
		 * @return bool False when the post does not exist.
		 */
		public static function sync( $post_id, $map = null ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || null === get_post( $post_id ) ) {
				return false;
			}
			if ( null === $map ) {
				$map = get_post_meta( $post_id, self::SOURCES_META_KEY, true );
			}
			$desired = self::hashes_from_map( $map );

			$stored = array();
			foreach ( get_post_meta( $post_id, self::META_KEY, false ) as $value ) {
				$id = maybe_serialize( $value );
				if ( ! isset( $stored[ $id ] ) ) {
					$stored[ $id ] = array(
						'value' => $value,
						'count' => 0,
					);
				}
				++$stored[ $id ]['count'];
			}

			foreach ( $stored as $row ) {
				$is_desired = is_string( $row['value'] ) && in_array( $row['value'], $desired, true );
				if ( ! $is_desired || 1 !== $row['count'] ) {
					delete_post_meta( $post_id, self::META_KEY, $row['value'] );
				}
			}

			// Re-read: meta value deletes may match case-insensitively and remove a kept row too.
			$remaining = array();
			foreach ( get_post_meta( $post_id, self::META_KEY, false ) as $value ) {
				if ( is_string( $value ) ) {
					$remaining[ $value ] = isset( $remaining[ $value ] ) ? $remaining[ $value ] + 1 : 1;
				}
			}
			foreach ( $desired as $hash ) {
				$count = isset( $remaining[ $hash ] ) ? $remaining[ $hash ] : 0;
				if ( 1 === $count ) {
					continue;
				}
				if ( $count > 1 ) {
					delete_post_meta( $post_id, self::META_KEY, $hash );
				}
				add_post_meta( $post_id, self::META_KEY, $hash );
			}
			return true;
		}

		/**
		 * Returns the IDs of posts indexed with a content hash.
		 *
		 * Post status 'any' excludes trashed posts and auto-drafts.
		 *
		 * @param string $content_sha256 Content hash.
		 * @param string $post_type      Post type.
		 * @param int    $limit          Maximum IDs (1-500).
		 * @return int[] Post IDs in ascending order.
		 */
		public static function post_ids( $content_sha256, $post_type, $limit = 100 ) {
			$hash = is_string( $content_sha256 ) ? strtolower( $content_sha256 ) : '';
			if ( ! preg_match( self::HASH_PATTERN, $hash ) || ! is_string( $post_type ) || '' === sanitize_key( $post_type ) ) {
				return array();
			}
			$ids = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => min( 500, max( 1, absint( $limit ) ) ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Looking up posts by the content index is this helper's purpose.
					'meta_query'     => array(
						array(
							'key'   => self::META_KEY,
							'value' => $hash,
						),
					),
				)
			);
			return array_map( 'absint', $ids );
		}

		/**
		 * Lower-cases, validates, deduplicates and sorts hashes.
		 *
		 * @param mixed $values Values.
		 * @return string[]
		 */
		private static function valid_hashes( $values ) {
			$hashes = array();
			foreach ( (array) $values as $value ) {
				if ( ! is_string( $value ) ) {
					continue;
				}
				$value = strtolower( $value );
				if ( preg_match( self::HASH_PATTERN, $value ) ) {
					$hashes[] = $value;
				}
			}
			$hashes = array_values( array_unique( $hashes ) );
			sort( $hashes, SORT_STRING );
			return $hashes;
		}
	}
}
