<?php
/**
 * Tests for Cloudinary\Cache\Cache_Point::get_all_meta().
 *
 * Cache items keep their meta as JSON in post_content, and Cache_Point's get_post_metadata filter
 * serves it back, so get_post_meta( $id ) on one returns flat values instead of core's
 * list-of-values per key. get_all_meta() is the typed equivalent the cache code reads through;
 * these confirm it matches what that filter returns, and that it doesn't pick up other posts.
 *
 * @package Cloudinary
 */

use Cloudinary\Cache;
use Cloudinary\Cache\Cache_Point;

/**
 * Covers Cache_Point::get_all_meta().
 */
class Test_Cache_Point_All_Meta extends WP_UnitTestCase {

	/**
	 * A Cache_Point built for the test. The plugin only creates its cache component once connected,
	 * which it isn't in the test environment; get_all_meta() doesn't touch it, so a stub will do.
	 *
	 * @var Cache_Point
	 */
	protected $cache_point;

	/**
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->cache_point = new Cache_Point( $this->getMockBuilder( Cache::class )->disableOriginalConstructor()->getMock() );
	}

	/**
	 * Unhook the test's Cache_Point and drop the post type it registered.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'update_post_metadata', array( $this->cache_point, 'update_meta' ), 10 );
		remove_filter( 'get_post_metadata', array( $this->cache_point, 'get_meta' ), 10 );
		remove_filter( 'delete_post_metadata', array( $this->cache_point, 'delete_meta' ), 10 );
		remove_action( 'shutdown', array( $this->cache_point, 'meta_updates' ) );
		remove_filter( 'wp_resource_hints', array( $this->cache_point, 'dns_prefetch' ), 10 );
		unregister_post_type( Cache_Point::POST_TYPE_SLUG );
		parent::tear_down();
	}

	/**
	 * A cache item's meta comes back keyed by meta key with flat values, same as get_post_meta().
	 *
	 * @return void
	 */
	public function test_returns_flat_meta_for_cache_item() {
		$meta = array(
			Cache_Point::META_KEYS['base_url']     => 'https://example.org/wp-content/themes/demo/style.css',
			Cache_Point::META_KEYS['src_file']     => '/var/www/html/wp-content/themes/demo/style.css',
			Cache_Point::META_KEYS['last_updated'] => 1700000000,
			Cache_Point::META_KEYS['cached_urls']  => array(
				'https://example.org/wp-content/themes/demo/style.css' => 'https://example.org/wp-content/themes/demo/style.css',
			),
		);
		$id   = self::factory()->post->create(
			array(
				'post_type'    => Cache_Point::POST_TYPE_SLUG,
				'post_status'  => 'enabled',
				'post_content' => wp_json_encode( $meta ),
			)
		);

		$all_meta = $this->cache_point->get_all_meta( $id );

		$this->assertSame( $meta, $all_meta );
		$this->assertSame( get_post_meta( $id ), $all_meta );
	}

	/**
	 * Other post types get nothing back, rather than their post_content parsed as meta.
	 *
	 * @return void
	 */
	public function test_returns_empty_array_for_other_post_types() {
		$id = self::factory()->post->create( array( 'post_content' => '{"base_url":"nope"}' ) );
		update_post_meta( $id, 'base_url', 'https://example.org/' );

		$this->assertSame( array(), $this->cache_point->get_all_meta( $id ) );
	}
}
