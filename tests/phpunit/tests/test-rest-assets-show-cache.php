<?php
/**
 * Tests for the show_cache REST endpoint.
 *
 * The endpoint receives a cache point path from the admin UI. A path that is
 * not a registered cache point used to reach get_assets() with a null ID,
 * which read properties of a null post and raised PHP warnings, and tracked a
 * cache_items_viewed analytics event for the unknown path.
 *
 * @package Cloudinary
 */

use Cloudinary\Assets\Rest_Assets;
use Cloudinary\Utils;
use function Cloudinary\get_plugin_instance;

/**
 * Covers Rest_Assets::rest_get_caches() and Rest_Assets::get_assets().
 */
class Test_Rest_Assets_Show_Cache extends WP_UnitTestCase {

	/**
	 * The plugin's Assets component.
	 *
	 * @var \Cloudinary\Assets
	 */
	protected $assets;

	/**
	 * The REST handler under test.
	 *
	 * @var Rest_Assets
	 */
	protected $rest;

	/**
	 * The registered cache points before the test.
	 *
	 * @var array|null
	 */
	protected $original_parents;

	/**
	 * Analytics events sent during the test.
	 *
	 * @var array[]
	 */
	protected $sent = array();

	/**
	 * Create the relationship table and capture outgoing analytics events.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb;
		$wpdb->query( str_replace( 'CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', Utils::get_table_sql() ) ); // phpcs:ignore WordPress.DB

		$this->assets           = get_plugin_instance()->get_component( 'assets' );
		$this->rest             = new Rest_Assets( $this->assets );
		$this->original_parents = $this->get_parents_property()->getValue( $this->assets );

		$this->sent = array();
		add_filter( 'pre_http_request', array( $this, 'capture_event' ), 1, 3 );
	}

	/**
	 * Restore the registered cache points and the filters.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'capture_event' ), 1 );
		remove_filter( 'cloudinary_api_rest_endpoints', array( $this->rest, 'rest_endpoints' ) );
		$this->get_parents_property()->setValue( $this->assets, $this->original_parents );

		parent::tear_down();
	}

	/**
	 * Get the Assets property that holds the registered cache points.
	 *
	 * @return ReflectionProperty
	 */
	protected function get_parents_property() {
		$property = new ReflectionProperty( $this->assets, 'asset_parents' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Captures analytics events instead of sending them.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    The request arguments.
	 * @param string      $url     The request URL.
	 *
	 * @return false|array
	 */
	public function capture_event( $preempt, $args, $url ) {
		if ( CLOUDINARY_ENDPOINTS_ANALYTICS !== $url ) {
			return $preempt;
		}
		$this->sent[] = json_decode( $args['body'], true );

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Get the names of the analytics events sent during the test.
	 *
	 * @return string[]
	 */
	protected function sent_event_names() {
		return wp_list_pluck( $this->sent, 'event_name' );
	}

	/**
	 * Build a show_cache request for a cache point path.
	 *
	 * @param string $path The cache point path.
	 *
	 * @return WP_REST_Request
	 */
	protected function show_cache_request( $path ) {
		$request = new WP_REST_Request( 'POST', '/cloudinary/v1/show_cache' );
		$request->set_param( 'ID', $path );

		return $request;
	}

	/**
	 * Register a cache point for a path.
	 *
	 * @param string $path The cache point path.
	 *
	 * @return void
	 */
	protected function register_cache_point( $path ) {
		$path    = $this->assets->clean_path( $path );
		$parent  = self::factory()->post->create_and_get( array( 'post_title' => $path ) );
		$parents = (array) $this->get_parents_property()->getValue( $this->assets );

		$parents[ $path ] = $parent;
		$this->get_parents_property()->setValue( $this->assets, $parents );
	}

	/**
	 * A path that is not a cache point returns an empty result and is not
	 * tracked as viewed.
	 *
	 * @return void
	 */
	public function test_unknown_cache_point_returns_empty_result() {
		$response = $this->rest->rest_get_caches( $this->show_cache_request( 'wp-content/not-a-cache-point/' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 1, $data['total_pages'] );
		$this->assertSame( 1, $data['current_page'] );
		$this->assertNotContains( 'cache_items_viewed', $this->sent_event_names() );
	}

	/**
	 * A registered cache point is still tracked as viewed, which proves the
	 * capture in the test above can see the event.
	 *
	 * @return void
	 */
	public function test_known_cache_point_is_tracked_as_viewed() {
		$this->register_cache_point( 'wp-content/themes/known/' );

		$response = $this->rest->rest_get_caches( $this->show_cache_request( 'wp-content/themes/known/' ) );

		$this->assertSame( 0, $response->get_data()['total'] );
		$this->assertContains( 'cache_items_viewed', $this->sent_event_names() );
	}

	/**
	 * A cache point ID with no post returns an empty result without querying
	 * the relationship table.
	 *
	 * @return void
	 */
	public function test_get_assets_with_missing_post_returns_empty_result() {
		$post_id = self::factory()->post->create();
		wp_delete_post( $post_id, true );

		$data = $this->rest->get_assets( $post_id );

		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['total'] );
	}
}
