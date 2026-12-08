<?php
/**
 * Tests for the cache point search query.
 *
 * @package Cloudinary
 */

use Cloudinary\Assets\Rest_Assets;
use Cloudinary\Utils;

/**
 * Covers Rest_Assets::get_assets() search handling.
 */
class Test_Rest_Assets_Search extends WP_UnitTestCase {

	/**
	 * The cache point path, stored as the cache point post title.
	 *
	 * @var string
	 */
	const PARENT_PATH = 'https://example.org/wp-content/themes/demo/';

	/**
	 * The REST assets handler under test.
	 *
	 * @var Rest_Assets
	 */
	protected $rest_assets;

	/**
	 * The cache point post ID.
	 *
	 * @var int
	 */
	protected $cache_point_id;

	/**
	 * Creates the relationship table, a cache point and its assets.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;

		$wpdb->query( preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', Utils::get_table_sql() ) ); // phpcs:ignore WordPress.DB

		// Pass items through as-is, so the test only covers the query.
		$assets = new class() {
			/**
			 * Returns the raw row.
			 *
			 * @param array $item The row.
			 *
			 * @return array
			 */
			public function build_item( $item ) {
				return $item;
			}
		};

		remove_all_filters( 'cloudinary_api_rest_endpoints' );
		$this->rest_assets    = new Rest_Assets( $assets );
		$this->cache_point_id = self::factory()->post->create( array( 'post_title' => self::PARENT_PATH ) );

		$this->insert_asset( 101, self::PARENT_PATH . 'images/logo.png' );
		$this->insert_asset( 102, self::PARENT_PATH . 'images/banner.jpg' );
		$this->insert_asset( 103, self::PARENT_PATH . 'images/100%off.png' );
		$this->insert_asset( 104, self::PARENT_PATH . 'images/100-off.png' );
		$this->insert_asset( 105, self::PARENT_PATH . 'images/a_b.png' );
		$this->insert_asset( 106, self::PARENT_PATH . 'images/axb.png' );
		$this->insert_asset( 107, self::PARENT_PATH . "images/o'brien.png" );
		$this->insert_asset( 201, 'https://example.org/wp-content/themes/other/images/logo.png', 'https://example.org/wp-content/themes/other/' );
	}

	/**
	 * Inserts a cached asset row.
	 *
	 * @param int    $post_id     The post ID.
	 * @param string $sized_url   The asset URL.
	 * @param string $parent_path The cache point path.
	 *
	 * @return void
	 */
	protected function insert_asset( $post_id, $sized_url, $parent_path = self::PARENT_PATH ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Utils::get_relationship_table(),
			array(
				'post_id'     => $post_id,
				'public_id'   => 'demo/' . $post_id,
				'parent_path' => $parent_path,
				'sized_url'   => $sized_url,
				'sync_type'   => 'asset',
				'post_state'  => 'enable',
				'url_hash'    => md5( $sized_url ),
			)
		);
	}

	/**
	 * Runs a search and returns the matched post IDs.
	 *
	 * @param string $search The search term.
	 *
	 * @return int[]
	 */
	protected function search( $search ) {
		global $wpdb;

		// get_assets() caches by cache point ID only, so flush between calls.
		wp_cache_flush();
		$result = $this->rest_assets->get_assets( $this->cache_point_id, $search );

		$this->assertSame( '', $wpdb->last_error, 'The search query caused a SQL error.' );

		$ids = array_map( 'intval', wp_list_pluck( $result['items'], 'post_id' ) );
		sort( $ids );
		$this->assertSame( count( $ids ), $result['total'], 'The total does not match the returned items.' );

		return $ids;
	}

	/**
	 * A plain substring matches only assets in the cache point.
	 *
	 * @return void
	 */
	public function test_substring_search_matches_sized_url() {
		$this->assertSame( array( 101 ), $this->search( 'logo' ) );
		$this->assertSame( array( 102 ), $this->search( 'banner' ) );
	}

	/**
	 * No search returns every asset in the cache point.
	 *
	 * @return void
	 */
	public function test_empty_search_returns_all_cache_point_assets() {
		$this->assertSame( array( 101, 102, 103, 104, 105, 106, 107 ), $this->search( '' ) );
	}

	/**
	 * A numeric search matches the post ID.
	 *
	 * @return void
	 */
	public function test_numeric_search_matches_post_id() {
		$this->assertSame( array( 102 ), $this->search( '102' ) );
		$this->assertSame( array(), $this->search( '201' ) );
	}

	/**
	 * A quote is literal text and cannot change the query.
	 *
	 * @return void
	 */
	public function test_quote_is_literal() {
		$this->assertSame( array( 107 ), $this->search( "o'brien" ) );
		$this->assertSame( array(), $this->search( "x' OR 1=1 OR 'a'='b" ) );
	}

	/**
	 * A percent sign is literal text, not a LIKE wildcard.
	 *
	 * @return void
	 */
	public function test_percent_is_literal() {
		$this->assertSame( array( 103 ), $this->search( '0%o' ) );
	}

	/**
	 * An underscore is literal text, not a LIKE wildcard.
	 *
	 * @return void
	 */
	public function test_underscore_is_literal() {
		$this->assertSame( array( 105 ), $this->search( 'a_b' ) );
	}
}
