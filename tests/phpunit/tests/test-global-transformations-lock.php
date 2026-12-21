<?php
/**
 * Tests for the locked transformations of Cloudinary\Media\Global_Transformations.
 *
 * @package Cloudinary
 */

use Cloudinary\Media\Filter;
use Cloudinary\Media\Global_Transformations;

/**
 * Covers the cloudinary_transformations_lock filter in Global_Transformations.
 */
class Test_Global_Transformations_Lock extends WP_UnitTestCase {

	/**
	 * The Global_Transformations instance under test.
	 *
	 * The plugin only creates it once connected to Cloudinary, so the test builds its own. Its hooks
	 * are restored after each test.
	 *
	 * @var Global_Transformations
	 */
	protected $global_transformations;

	/**
	 * The lock filter calls, as [ object type, object ID, subtype, meta keys ].
	 *
	 * @var array
	 */
	protected $lock_calls = array();

	/**
	 * Build the Global_Transformations instance.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->global_transformations = new Global_Transformations( \Cloudinary\get_plugin_instance()->get_component( 'media' ) );
		$this->lock_calls             = array();
	}

	/**
	 * Lock all the transformations.
	 *
	 * @return void
	 */
	protected function lock() {
		add_filter(
			'cloudinary_transformations_lock',
			function ( $lock, $object_type, $object_id, $subtype, $meta_keys ) {
				$this->lock_calls[] = array( $object_type, $object_id, $subtype, $meta_keys );

				return array(
					'url'      => 'https://example.org/original',
					'language' => 'English',
				);
			},
			10,
			5
		);
	}

	/**
	 * Without a lock, the term ordering is saved as before: nothing submitted deletes it.
	 *
	 * @return void
	 */
	public function test_ordering_is_saved_without_lock() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'cloudinary_transformations_terms', array( 'category:1' ) );

		$this->global_transformations->save_taxonomy_ordering( $post_id );

		$this->assertSame( '', get_post_meta( $post_id, 'cloudinary_transformations_terms', true ) );
	}

	/**
	 * A locked term ordering is not saved.
	 *
	 * @return void
	 */
	public function test_locked_ordering_is_not_saved() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'cloudinary_transformations_terms', array( 'category:1' ) );
		update_post_meta( $post_id, 'cloudinary_apply_type_terms', 'overwrite' );
		$this->lock();

		$this->global_transformations->save_taxonomy_ordering( $post_id );

		$this->assertSame( array( 'category:1' ), get_post_meta( $post_id, 'cloudinary_transformations_terms', true ) );
		$this->assertSame( 'overwrite', get_post_meta( $post_id, 'cloudinary_apply_type_terms', true ) );
		$this->assertSame( array( array( 'post', $post_id, 'post', Global_Transformations::get_terms_order_meta_keys() ) ), $this->lock_calls );
	}

	/**
	 * Saving a revision of a locked post doesn't change the post: post meta functions write the
	 * meta of a revision to its parent.
	 *
	 * @return void
	 */
	public function test_locked_ordering_is_not_saved_from_revision() {
		$post_id     = self::factory()->post->create();
		$revision_id = wp_save_post_revision( $post_id );
		if ( ! $revision_id ) {
			wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => 'Changed',
				)
			);
			$revision_id = wp_save_post_revision( $post_id );
		}
		$this->assertNotEmpty( $revision_id );
		update_post_meta( $post_id, 'cloudinary_transformations_terms', array( 'category:1' ) );
		$this->lock();

		$this->global_transformations->save_taxonomy_ordering( $revision_id );

		$this->assertSame( array( 'category:1' ), get_post_meta( $post_id, 'cloudinary_transformations_terms', true ) );
		$this->assertSame( array( 'post', $post_id, 'post', Global_Transformations::get_terms_order_meta_keys() ), $this->lock_calls[0] );
	}

	/**
	 * Locked term transformations are not saved, and the lock gets the term and its meta keys.
	 *
	 * @return void
	 */
	public function test_locked_term_meta_is_not_saved() {
		$term_id = self::factory()->category->create();
		update_term_meta( $term_id, 'cloudinary_transformations_image_freeform', 'e_grayscale' );
		$this->lock();

		$this->global_transformations->save_taxonomy_custom_meta( $term_id );

		$this->assertSame( 'e_grayscale', get_term_meta( $term_id, 'cloudinary_transformations_image_freeform', true ) );
		$this->assertSame( 'term', $this->lock_calls[0][0] );
		$this->assertSame( $term_id, $this->lock_calls[0][1] );
		$this->assertSame( 'category', $this->lock_calls[0][2] );
		$this->assertContains( 'cloudinary_transformations_image_freeform', $this->lock_calls[0][3] );
		$this->assertContains( 'cloudinary_transformations_video_freeform', $this->lock_calls[0][3] );
	}

	/**
	 * A locked featured image flag is not saved.
	 *
	 * @return void
	 */
	public function test_locked_featured_overwrite_is_not_saved() {
		$post_id = self::factory()->post->create();
		$this->lock();

		$this->global_transformations->save_overwrite_transformations_featured_image( $post_id );

		$this->assertSame( array( Global_Transformations::META_FEATURED_IMAGE_KEY ), $this->lock_calls[0][3] );
	}

	/**
	 * Without a lock, the ordering metabox is sortable and submitted.
	 *
	 * @return void
	 */
	public function test_ordering_box_without_lock() {
		$post = get_post( self::factory()->post->create() );

		ob_start();
		$this->global_transformations->render_ordering_box( $post );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="cld-tax-items"', $html );
		$this->assertStringContainsString( 'name="cld_tax_order[]"', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
	}

	/**
	 * A locked ordering metabox is read-only, submits nothing, and links to the original.
	 *
	 * @return void
	 */
	public function test_locked_ordering_box_is_read_only() {
		$post = get_post( self::factory()->post->create() );
		$this->lock();

		ob_start();
		$this->global_transformations->render_ordering_box( $post );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'cld-tax-items', $html );
		$this->assertStringNotContainsString( 'cld_tax_order[]', $html );
		$this->assertStringContainsString( "disabled='disabled'", $html );
		$this->assertStringContainsString( 'English', $html );
		$this->assertStringContainsString( 'href="https://example.org/original"', $html );
		$this->assertStringContainsString( 'Uncategorized', $html );
	}

	/**
	 * Without a lock, the classic featured image checkbox is unchanged.
	 *
	 * @return void
	 */
	public function test_classic_featured_checkbox_without_lock() {
		$post_id = self::factory()->post->create();

		$html = $this->global_transformations->classic_overwrite_transformations_featured_image( '', $post_id, 1 );

		$this->assertStringContainsString( 'type="hidden" name="_cloudinary_featured_overwrite" value="0"', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
	}

	/**
	 * A locked classic featured image checkbox is disabled and submits nothing.
	 *
	 * @return void
	 */
	public function test_locked_classic_featured_checkbox_is_disabled() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Global_Transformations::META_FEATURED_IMAGE_KEY, true );
		$this->lock();

		$html = $this->global_transformations->classic_overwrite_transformations_featured_image( '', $post_id, 1 );

		$this->assertStringNotContainsString( 'name=', $html );
		$this->assertStringContainsString( 'disabled="disabled"', $html );
		$this->assertStringContainsString( "checked='checked'", $html );
		$this->assertStringContainsString( 'href="https://example.org/original"', $html );
	}

	/**
	 * Build a REST request that sends the featured image flag and other meta.
	 *
	 * @param bool $value The sent value.
	 *
	 * @return WP_REST_Request
	 */
	protected function rest_request( $value ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/1' );
		$request->set_param(
			'meta',
			array(
				Global_Transformations::META_FEATURED_IMAGE_KEY => $value,
				'other'                                         => 'kept',
			)
		);

		return $request;
	}

	/**
	 * On a locked post, the flag is dropped from the request, so the rest of the post still saves.
	 *
	 * @return void
	 */
	public function test_rest_flag_on_locked_post_is_dropped() {
		$prepared = (object) array( 'ID' => self::factory()->post->create() );
		$request  = $this->rest_request( true );
		$this->lock();

		$this->assertSame( $prepared, $this->global_transformations->rest_lock_featured_overwrite( $prepared, $request ) );
		$this->assertSame( array( 'other' => 'kept' ), $request->get_param( 'meta' ) );
	}

	/**
	 * Without a lock, the flag is kept.
	 *
	 * @return void
	 */
	public function test_rest_flag_without_lock_is_kept() {
		$prepared = (object) array( 'ID' => self::factory()->post->create() );
		$request  = $this->rest_request( true );

		$this->assertSame( $prepared, $this->global_transformations->rest_lock_featured_overwrite( $prepared, $request ) );
		$this->assertTrue( $request->get_param( 'meta' )[ Global_Transformations::META_FEATURED_IMAGE_KEY ] );
	}

	/**
	 * An out of date flag on a locked post doesn't change the stored value, and the post saves.
	 *
	 * The block editor of a translation can hold an old value when the original changed while it
	 * was open.
	 *
	 * @return void
	 */
	public function test_rest_save_of_locked_post_keeps_stored_flag() {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before' ) );
		update_post_meta( $post_id, Global_Transformations::META_FEATURED_IMAGE_KEY, true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->global_transformations->register_rest_lock();
		$this->lock();

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params(
			array(
				'title' => 'After',
				'meta'  => array( Global_Transformations::META_FEATURED_IMAGE_KEY => false ),
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'After', get_post( $post_id )->post_title );
		$this->assertSame( '1', get_post_meta( $post_id, Global_Transformations::META_FEATURED_IMAGE_KEY, true ) );
	}

	/**
	 * A locked post of a type without custom-fields keeps its flag on a REST save.
	 *
	 * Without custom-fields support, the REST API doesn't save meta, so Filter::pre_filter_rest_content()
	 * writes the flag. It must not write it when the lock removed it from the request.
	 *
	 * @return void
	 */
	public function test_rest_save_of_locked_post_without_custom_fields_keeps_stored_flag() {
		register_post_type(
			'cld_lock_test',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'thumbnail' ),
			)
		);
		// Build the REST server again, so it has the routes of the new post type.
		$GLOBALS['wp_rest_server'] = null;
		$filter                    = ( new ReflectionClass( Filter::class ) )->newInstanceWithoutConstructor();
		add_filter( 'rest_prepare_cld_lock_test', array( $filter, 'pre_filter_rest_content' ), 10, 3 );

		$post_id = self::factory()->post->create(
			array(
				'post_type'  => 'cld_lock_test',
				'post_title' => 'Before',
			)
		);
		update_post_meta( $post_id, Global_Transformations::META_FEATURED_IMAGE_KEY, true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->global_transformations->register_rest_lock();
		$this->lock();

		$request = new WP_REST_Request( 'POST', '/wp/v2/cld_lock_test/' . $post_id );
		$request->set_body_params(
			array(
				'title'   => 'After',
				'context' => 'edit',
				'meta'    => array( Global_Transformations::META_FEATURED_IMAGE_KEY => false ),
			)
		);
		$response = rest_get_server()->dispatch( $request );

		unregister_post_type( 'cld_lock_test' );
		$GLOBALS['wp_rest_server'] = null;

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'After', get_post( $post_id )->post_title );
		$this->assertSame( '1', get_post_meta( $post_id, Global_Transformations::META_FEATURED_IMAGE_KEY, true ) );
		// The editor gets the stored value back.
		$this->assertSame( '1', $response->get_data()['meta'][ Global_Transformations::META_FEATURED_IMAGE_KEY ] );
	}

	/**
	 * A REST save without the flag doesn't reset it on a post type without custom-fields.
	 *
	 * @return void
	 */
	public function test_rest_save_without_flag_keeps_stored_flag() {
		$filter  = ( new ReflectionClass( Filter::class ) )->newInstanceWithoutConstructor();
		$post    = get_post( self::factory()->post->create() );
		update_post_meta( $post->ID, Global_Transformations::META_FEATURED_IMAGE_KEY, true );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post->ID );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'meta', array( 'other' => 'value' ) );

		$response = $filter->pre_filter_rest_content( new WP_REST_Response( array() ), $post, $request );

		$this->assertSame( '1', get_post_meta( $post->ID, Global_Transformations::META_FEATURED_IMAGE_KEY, true ) );
		$this->assertSame( '1', $response->get_data()['meta'][ Global_Transformations::META_FEATURED_IMAGE_KEY ] );
	}

	/**
	 * A REST save with the flag still writes it on a post type without custom-fields.
	 *
	 * @return void
	 */
	public function test_rest_save_with_flag_writes_it() {
		$filter  = ( new ReflectionClass( Filter::class ) )->newInstanceWithoutConstructor();
		$post    = get_post( self::factory()->post->create() );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post->ID );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'meta', array( Global_Transformations::META_FEATURED_IMAGE_KEY => true ) );

		$filter->pre_filter_rest_content( new WP_REST_Response( array() ), $post, $request );

		$this->assertSame( '1', get_post_meta( $post->ID, Global_Transformations::META_FEATURED_IMAGE_KEY, true ) );
	}

	/**
	 * A request without the flag isn't checked.
	 *
	 * @return void
	 */
	public function test_rest_request_without_flag_is_not_checked() {
		$prepared = (object) array( 'ID' => self::factory()->post->create() );
		$this->lock();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/1' );
		$request->set_param( 'meta', array( 'other' => true ) );

		$this->assertSame( $prepared, $this->global_transformations->rest_lock_featured_overwrite( $prepared, $request ) );
		$this->assertSame( array(), $this->lock_calls );
	}

	/**
	 * The REST check is registered for post types with thumbnails.
	 *
	 * @return void
	 */
	public function test_rest_lock_is_registered_for_thumbnail_post_types() {
		$this->global_transformations->register_rest_lock();

		$callback = array( $this->global_transformations, 'rest_lock_featured_overwrite' );
		$this->assertNotFalse( has_filter( 'rest_pre_insert_post', $callback ) );
		$this->assertFalse( has_filter( 'rest_pre_insert_wp_block', $callback ) );
	}

	/**
	 * The block editor gets the lock of the featured image flag.
	 *
	 * @return void
	 */
	public function test_block_editor_gets_lock() {
		$GLOBALS['post'] = get_post( self::factory()->post->create() );
		wp_register_script( 'cloudinary-block', 'https://example.org/block-editor.js', array(), '1', true );
		wp_enqueue_script( 'cloudinary-block' );

		$this->global_transformations->block_editor_lock();
		$this->assertFalse( wp_scripts()->get_data( 'cloudinary-block', 'before' ) );

		$this->lock();
		$this->global_transformations->block_editor_lock();
		$before = implode( '', (array) wp_scripts()->get_data( 'cloudinary-block', 'before' ) );

		$this->assertStringContainsString( 'var CLD_TRANSFORMATIONS_LOCK = ', $before );
		$this->assertStringContainsString( 'https:\/\/example.org\/original', $before );

		wp_deregister_script( 'cloudinary-block' );
	}
}
