<?php
/**
 * Relationship class for the Cloudinary plugin.
 *
 * @package Cloudinary
 */

namespace Cloudinary\Relate;

use Cloudinary\Sync;
use Cloudinary\Utils;
use function Cloudinary\get_plugin_instance;

/**
 * Class Relationship
 *
 * @property string|null $post_state
 * @property string|null $public_hash
 * @property string|null $public_id
 * @property string|null $signature
 * @property string|null $transformations
 * @property string|null $text_overlay
 * @property string|null $image_overlay
 * @property string|null $sized_url
 * @property string|null $url_hash
 * @property string|null $media_context
 * @property string|null $format
 */
class Relationship {

	/**
	 * The relationship post id.
	 *
	 * @var int
	 */
	public $post_id;

	/**
	 * Flag to save the relationship on shutdown.
	 *
	 * @var bool
	 */
	protected $save_on_shutdown = false;

	/**
	 * Holds the asset type.
	 *
	 * @var string
	 */
	public $asset_type;

	/**
	 * Holds the media context.
	 *
	 * @var string
	 */
	public $context;

	/**
	 * The constructor.
	 *
	 * @param int $post_id The relationship post id.
	 */
	public function __construct( $post_id ) {
		$this->post_id    = (int) $post_id;
		$this->asset_type = get_plugin_instance()->get_component( 'media' )->get_media_type( $this->post_id );
		$this->context    = Utils::get_media_context( $post_id );
	}

	/**
	 * Get the relationship data.
	 *
	 * @return array|null
	 */
	public function get_data() {
		$key = $this->post_id . $this->context;

		$cache_data = wp_cache_get( $key, Sync::META_KEYS['cloudinary'] );

		if ( $cache_data ) {
			return $cache_data;
		}

		if ( $this->is_own_context() ) {
			$data = $this->get_own_context_data();

			self::set_cache( $this->post_id, $this->context, $data );

			return $data;
		}

		global $wpdb;
		$table_name = Utils::get_relationship_table();
		// method_exists guard handles the case where Utils was autoloaded from the old plugin version during a plugin update request.
		$default_contexts = method_exists( Utils::class, 'get_media_context_things' ) ? Utils::get_media_context_things() : array( 'default' ); // @phpstan-ignore function.alreadyNarrowedType

		// If the context is in the default contexts, we want to query for all of them.
		// This ensures that a media uploaded with a previous default context will still be found, even if the default context has changed since it was uploaded.
		$contexts = in_array( $this->context, $default_contexts, true ) ? $default_contexts : array( $this->context );

		// Create the context query placeholders by filling an array with the correct number of %s placeholders and then imploding it into a string.
		$context_query = implode( ', ', array_fill( 0, count( $contexts ), '%s' ) );

		// Prepare arguments for the SQL query.
		$query_args = array_merge(
			array( $this->post_id ),
			$contexts,
			array( $this->context )
		);

		// phpcs:ignore WordPress.DB
		$sql  = $wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE `post_id` = %d AND `media_context` IN ({$context_query}) ORDER BY FIELD(`media_context`, %s) DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$query_args
		);
		$data = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB

		self::set_cache( $this->post_id, $this->context, $data );

		return $data;
	}

	/**
	 * Check whether the context of this relationship is the own media context of the post.
	 *
	 * @return bool
	 */
	protected function is_own_context() {
		return self::is_own_media_context( $this->post_id, $this->context );
	}

	/**
	 * Check whether a media context is the own media context of a post.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $context The media context.
	 *
	 * @return bool
	 */
	protected static function is_own_media_context( $post_id, $context ) {
		/**
		 * Filter the own media context of a post.
		 *
		 * The own media context is the same in every request, e.g. the language of an attachment
		 * in a multilingual site, while the media context can depend on the request. When the
		 * relationship is in the own context, its relation can be stored in any context, e.g.
		 * 'default' from before the multilingual plugin, or another language that created it.
		 *
		 * @hook  cloudinary_media_own_context
		 * @since 3.4.1
		 *
		 * @param string|null $own_context The own media context, null when the post has none.
		 * @param int         $post_id     The post ID.
		 *
		 * @return string|null
		 */
		$own_context = apply_filters( 'cloudinary_media_own_context', null, (int) $post_id );

		return is_string( $own_context ) && '' !== $own_context && sanitize_key( $own_context ) === $context;
	}

	/**
	 * Get the relation of a post in its own media context.
	 *
	 * The relation in the own context comes first, then the one in 'default', then the oldest. The
	 * order doesn't depend on the request, as the result is cached by post and context only.
	 *
	 * @return array|null
	 */
	protected function get_own_context_data() {
		global $wpdb;
		$table_name = Utils::get_relationship_table();

		// phpcs:ignore WordPress.DB
		$sql = $wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE `post_id` = %d ORDER BY FIELD(`media_context`, 'default', %s) DESC, `id` ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->post_id,
			$this->context
		);

		return $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Set a relationship data value.
	 *
	 * @param string $key   The key.
	 * @param mixed  $value The value.
	 */
	public function __set( $key, $value ) {
		$data         = $this->get_data();
		$data[ $key ] = $value;
		self::set_cache( $this->post_id, $this->context, $data );
	}

	/**
	 * Get a relationship data value.
	 *
	 * @param string $key The key.
	 *
	 * @return mixed The value.
	 */
	public function __get( $key ) {
		$return     = null;
		$data_cache = $this->get_data();

		if ( isset( $data_cache[ $key ] ) ) {
			$return = $data_cache[ $key ];
		}

		return $return;
	}

	/**
	 * Check the existence of a relationship data value.
	 *
	 * @param string $key The key.
	 *
	 * @return bool
	 */
	public function __isset( $key ) {
		$data_cache = $this->get_data();

		return isset( $data_cache[ $key ] );
	}

	/**
	 * Set the save on shutdown flag.
	 */
	public function save() {
		if ( ! $this->save_on_shutdown ) {
			$this->save_on_shutdown = true;
			add_action( 'shutdown', array( $this, 'do_save' ) );
			add_action( 'shutdown', array( $this, 'flush_cache' ), 100 );
		}
	}

	/**
	 * Save the relationship data.
	 *
	 * @return bool
	 */
	public function do_save() {
		global $wpdb;
		$data   = $this->get_data();
		$update = false;

		if ( ! empty( $data['id'] ) ) {
			$update = $wpdb->update( Utils::get_relationship_table(), $data, array( 'id' => $data['id'] ), array( '%s' ), array( '%d' ) );// phpcs:ignore WordPress.DB

			if ( false !== $update ) {
				$this->delete_other_relations( (int) $data['id'] );
			}
		}

		return $update;
	}

	/**
	 * Delete the other relations of the post, once its relation in its own context is saved.
	 *
	 * In its own context, the relationship can use a relation stored in an older context, and
	 * create_delivery() recreates it in the own context. The older relations would then keep
	 * their public ID and state on the pages that still find them, e.g. after an unsync. They are
	 * only deleted after a successful save, so the data isn't lost when the save fails.
	 *
	 * @param int $relation_id The ID of the saved relation.
	 *
	 * @return void
	 */
	protected function delete_other_relations( $relation_id ) {
		if ( ! $this->is_own_context() ) {
			return;
		}

		// The saved relation came from the cache. Only delete the others when the database selects it
		// too, e.g. not when an older relation was cached by a previous version of the plugin.
		$selected = $this->get_own_context_data();
		if ( empty( $selected['id'] ) || (int) $selected['id'] !== $relation_id ) {
			// The next request reads the relation the database selects.
			wp_cache_delete( $this->post_id . $this->context, Sync::META_KEYS['cloudinary'] );

			return;
		}

		global $wpdb;
		$table_name = Utils::get_relationship_table();

		$contexts = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT `media_context` FROM {$table_name} WHERE `post_id` = %d AND `id` <> %d", $this->post_id, $relation_id ) ); // phpcs:ignore WordPress.DB
		if ( empty( $contexts ) ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE `post_id` = %d AND `id` <> %d", $this->post_id, $relation_id ) ); // phpcs:ignore WordPress.DB

		// The relationships of the post in the other contexts can be cached with the deleted relations.
		foreach ( $contexts as $context ) {
			wp_cache_delete( $this->post_id . $context, Sync::META_KEYS['cloudinary'] );
		}

		// The delivery lookups can be cached with the deleted relations too, under keys made from their SQL.
		// Flush the cache once the other relationships are saved, as their pending changes are only in the cache.
		if ( ! has_action( 'shutdown', array( __CLASS__, 'flush_cache_after_saves' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_cache_after_saves' ), PHP_INT_MAX );
		}
	}

	/**
	 * Flush the caches, once the pending relationship saves are done.
	 *
	 * @return void
	 */
	public static function flush_cache_after_saves() {
		remove_action( 'shutdown', array( __CLASS__, 'flush_cache_after_saves' ), PHP_INT_MAX );

		// A hard flush: without an argument, do_action() passes an empty string, which is a soft flush.
		do_action( 'cloudinary_flush_cache', true );
	}

	/**
	 * Flush the cache.
	 *
	 * @return void
	 */
	public function flush_cache() {
		do_action( 'cloudinary_flush_cache', false );
	}

	/**
	 * Preload bulk relationships.
	 *
	 * @param array $post_ids The post ids.
	 */
	public static function preload( $post_ids ) {
		// Check if the post_ids are objects.
		$maybe_ids = array_column( $post_ids, 'ID' );
		if ( ! empty( $maybe_ids ) ) {
			// If so, make sure to just use the IDs.
			$post_ids = $maybe_ids;
		}
		global $wpdb;
		$table_name = Utils::get_relationship_table();
		// Do the public_ids.
		$list  = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		$where = "post_id IN ( {$list} )";

		$sql   = $wpdb->prepare( "SELECT * FROM {$table_name} WHERE {$where}", $post_ids ); // phpcs:ignore WordPress.DB
		$posts = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB

		$selected = array();
		foreach ( $posts as $post ) {
			$post_id = (int) $post['post_id'];

			if ( ! isset( $selected[ $post_id ] ) ) {
				$media_context        = Utils::get_media_context( $post_id );
				$selected[ $post_id ] = array(
					'context' => $media_context,
					'own'     => self::is_own_media_context( $post_id, $media_context ),
					'data'    => $post,
				);
				continue;
			}

			// In the own context, select the relation get_data() selects. Otherwise the last one, as before.
			if ( ! $selected[ $post_id ]['own'] || self::is_preferred_relation( $post, $selected[ $post_id ]['data'], $selected[ $post_id ]['context'] ) ) {
				$selected[ $post_id ]['data'] = $post;
			}
		}

		foreach ( $selected as $post_id => $relation ) {
			self::set_cache( $post_id, $relation['context'], $relation['data'] );
		}
	}

	/**
	 * Check whether a relation comes before another in the own context order of get_own_context_data():
	 * the own context, then 'default', then the oldest.
	 *
	 * @param array  $relation    The relation.
	 * @param array  $other       The other relation.
	 * @param string $own_context The own context.
	 *
	 * @return bool
	 */
	protected static function is_preferred_relation( $relation, $other, $own_context ) {
		$rank = static function ( $row ) use ( $own_context ) {
			if ( $own_context === $row['media_context'] ) {
				return 2;
			}

			return 'default' === $row['media_context'] ? 1 : 0;
		};

		if ( $rank( $relation ) !== $rank( $other ) ) {
			return $rank( $relation ) > $rank( $other );
		}

		return (int) $relation['id'] < (int) $other['id'];
	}

	/**
	 * Set the relationship data cache.
	 *
	 * @param int    $post_id       The post id.
	 * @param string $media_context The media context.
	 * @param array  $data          The data.
	 */
	public static function set_cache( $post_id, $media_context, $data ) {
		$key = $post_id . $media_context;

		return wp_cache_set( $key, $data, Sync::META_KEYS['cloudinary'] );
	}

	/**
	 * Delete the relationship.
	 */
	public function delete() {
		global $wpdb;
		$table_name = Utils::get_relationship_table();
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$table_name,
			array(
				'post_id'       => $this->post_id,
				'media_context' => $this->context,
			),
			array(
				'%d',
				'%s',
			)
		);
		$this->delete_cache();
	}

	/**
	 * Delete the relationship cache.
	 */
	public function delete_cache() {
		// The cache key is the context of this object, which can differ from the context of the relation found for it.
		$key = $this->post_id . $this->context;

		wp_cache_delete( $key, Sync::META_KEYS['cloudinary'] );
	}

	/**
	 * Get a relationship object.
	 *
	 * @param int $post_id The relationship post id.
	 *
	 * @return Relationship|null The relationship object or null if not found.
	 */
	public static function get_relationship( $post_id ) {

		static $cache = array();
		$key          = (int) $post_id;
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = new self( $post_id );
		}

		return $cache[ $key ];
	}

	/**
	 * Get the attachment IDs by the public ID.
	 *
	 * @param string $public_id The public ID.
	 *
	 * @return array
	 */
	public static function get_ids_by_public_id( $public_id ) {
		global $wpdb;

		$table_name    = Utils::get_relationship_table();
		$media_context = Utils::get_media_context();
		$ids           = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table_name} WHERE public_id = %s AND media_context = %s", $public_id, $media_context ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', $ids );
	}

	/**
	 * Get the relationship in a different context.
	 *
	 * @param string $context The context.
	 *
	 * @return Relationship|null
	 */
	public function get_contextualized_relationship( $context ) {
		$relationship = null;
		if ( ! empty( $this->context ) && $this->context !== $context ) {
			global $wpdb;
			$table_name = Utils::get_relationship_table();

			$sql     = $wpdb->prepare( "SELECT post_id FROM {$table_name} WHERE url_hash = %s AND media_context = %s", $this->url_hash, $context ); // phpcs:ignore WordPress.DB
			$post_id = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB

			if ( $post_id ) {
				$relationship          = self::get_relationship( $post_id );
				$relationship->context = $context;
			}
		}

		return $relationship;
	}
}
