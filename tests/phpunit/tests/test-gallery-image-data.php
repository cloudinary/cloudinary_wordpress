<?php
/**
 * Tests for the access checks of the gallery block image data endpoint.
 *
 * The Media and Sync dependencies are stubbed so no Cloudinary account is needed, and uploads are
 * recorded instead of sent.
 *
 * @package Cloudinary
 */

/**
 * Covers Gallery::get_image_data() and the image_data REST endpoint.
 */
class Test_Gallery_Image_Data extends WP_UnitTestCase {

	/**
	 * The administrator user ID.
	 *
	 * @var int
	 */
	protected static $admin_id;

	/**
	 * The author user ID.
	 *
	 * @var int
	 */
	protected static $author_id;

	/**
	 * The contributor user ID.
	 *
	 * @var int
	 */
	protected static $contributor_id;

	/**
	 * The subscriber user ID.
	 *
	 * @var int
	 */
	protected static $subscriber_id;

	/**
	 * The media stub.
	 *
	 * @var Test_Gallery_Image_Data_Media
	 */
	protected $media;

	/**
	 * The upload manager stub.
	 *
	 * @var Test_Gallery_Image_Data_Upload
	 */
	protected $upload;

	/**
	 * The gallery under test.
	 *
	 * @var \Cloudinary\Media\Gallery
	 */
	protected $gallery;

	/**
	 * Create the users.
	 *
	 * @param WP_UnitTest_Factory $factory The test factory.
	 *
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_id       = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$author_id      = $factory->user->create( array( 'role' => 'author' ) );
		self::$contributor_id = $factory->user->create( array( 'role' => 'contributor' ) );
		self::$subscriber_id  = $factory->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * Build the gallery with the stubbed media and sync components.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->upload = new Test_Gallery_Image_Data_Upload();

		$this->media             = ( new ReflectionClass( Test_Gallery_Image_Data_Media::class ) )->newInstanceWithoutConstructor();
		$this->media->public_ids = array();
		$this->media->sync       = (object) array( 'managers' => array( 'upload' => $this->upload ) );
		$this->upload->media     = $this->media;

		$this->gallery        = ( new ReflectionClass( \Cloudinary\Media\Gallery::class ) )->newInstanceWithoutConstructor();
		$this->gallery->media = $this->media;
	}

	/**
	 * Reset the REST server, so the next test registers its routes again.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Send a request to the image_data endpoint, served by the gallery under test.
	 *
	 * @param int    $user_id The user.
	 * @param string $body    The request body.
	 *
	 * @return WP_REST_Response
	 */
	protected function dispatch( $user_id, $body ) {
		global $wp_rest_server;

		remove_all_filters( 'cloudinary_api_rest_endpoints' );
		add_filter( 'cloudinary_api_rest_endpoints', array( $this->gallery, 'rest_endpoints' ) );
		$wp_rest_server = null;

		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/cloudinary/v1/image_data' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Create an image attachment.
	 *
	 * @param int         $parent_id The post the attachment is attached to.
	 * @param string|null $public_id The Cloudinary public ID, or null if the attachment isn't synced.
	 *
	 * @return int
	 */
	protected function create_image( $parent_id = 0, $public_id = null ) {
		$image_id = self::factory()->attachment->create_object(
			'image-' . wp_generate_password( 6, false ) . '.jpg',
			$parent_id,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_author'    => self::$admin_id,
			)
		);

		if ( $public_id ) {
			$this->media->public_ids[ $image_id ] = $public_id;
		}

		return $image_id;
	}

	/**
	 * Create a video attachment.
	 *
	 * @param int         $parent_id The post the attachment is attached to.
	 * @param string|null $public_id The Cloudinary public ID, or null if the attachment isn't synced.
	 *
	 * @return int
	 */
	protected function create_video( $parent_id = 0, $public_id = null ) {
		$video_id = $this->create_image( $parent_id, $public_id );

		wp_update_post(
			array(
				'ID'             => $video_id,
				'post_mime_type' => 'video/mp4',
			)
		);

		return $video_id;
	}

	/**
	 * Create a draft owned by the given user.
	 *
	 * @param int $author_id The author.
	 *
	 * @return int
	 */
	protected function create_draft( $author_id ) {
		return self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $author_id,
			)
		);
	}

	/**
	 * Get the image data as the given user, with the access checks of the block editor endpoint.
	 *
	 * @param int   $user_id The user.
	 * @param array $images  The images.
	 *
	 * @return int[] The returned attachment IDs.
	 */
	protected function get_image_ids( $user_id, array $images ) {
		wp_set_current_user( $user_id );

		return array_map( 'intval', wp_list_pluck( $this->gallery->get_image_data( $images, true ), 'attachmentId' ) );
	}

	/**
	 * A contributor gets no data for an image attached to another user's draft.
	 *
	 * @return void
	 */
	public function test_contributor_cannot_get_image_attached_to_other_users_draft() {
		$image_id = $this->create_image( $this->create_draft( self::$admin_id ), 'private-draft-image' );

		$this->assertSame( array(), $this->get_image_ids( self::$contributor_id, array( array( 'id' => $image_id ) ) ) );
	}

	/**
	 * A contributor still gets the data of a synced image they can read.
	 *
	 * @return void
	 */
	public function test_contributor_can_get_readable_image() {
		$image_id = $this->create_image( 0, 'unattached' );

		wp_set_current_user( self::$contributor_id );

		$this->assertSame(
			array(
				array(
					'attachmentId' => $image_id,
					'publicId'     => 'unattached',
				),
			),
			$this->gallery->get_image_data( array( array( 'id' => $image_id ) ), true )
		);
	}

	/**
	 * A contributor can't trigger an upload to Cloudinary, even for an image they can read.
	 *
	 * @return void
	 */
	public function test_contributor_cannot_upload_unsynced_image() {
		$image_id = $this->create_image();

		$this->assertSame( array(), $this->get_image_ids( self::$contributor_id, array( array( 'id' => $image_id ) ) ) );
		$this->assertSame( array(), $this->upload->uploaded );
	}

	/**
	 * An author gets the data of any image the Media Library shows them, including one attached to another
	 * user's draft, which they can't read.
	 *
	 * @return void
	 */
	public function test_author_can_get_image_attached_to_other_users_draft() {
		$image_id = $this->create_image( $this->create_draft( self::$admin_id ), 'admin-draft-image' );

		$this->assertSame( array( $image_id ), $this->get_image_ids( self::$author_id, array( array( 'id' => $image_id ) ) ) );
	}

	/**
	 * An author can still get an unsynced image, which is uploaded on demand.
	 *
	 * @return void
	 */
	public function test_author_uploads_unsynced_image() {
		$image_id = $this->create_image();

		wp_set_current_user( self::$author_id );
		$data = $this->gallery->get_image_data( array( array( 'id' => $image_id ) ), true );

		$this->assertSame( array( $image_id ), $this->upload->uploaded );
		$this->assertSame(
			array(
				array(
					'attachmentId' => $image_id,
					'publicId'     => 'uploaded-' . $image_id,
				),
			),
			$data
		);
	}

	/**
	 * A video is returned in place among the images, with the media type the gallery widget needs to play it.
	 *
	 * @return void
	 */
	public function test_video_is_returned_with_its_media_type() {
		$image_id = $this->create_image( 0, 'image' );
		$video_id = $this->create_video( 0, 'video' );

		wp_set_current_user( self::$author_id );

		$this->assertSame(
			array(
				array(
					'attachmentId' => $video_id,
					'publicId'     => 'video',
					'mediaType'    => 'video',
				),
				array(
					'attachmentId' => $image_id,
					'publicId'     => 'image',
				),
			),
			$this->gallery->get_image_data( array( array( 'id' => $video_id ), array( 'id' => $image_id ) ), true )
		);
	}

	/**
	 * 3D models are returned with their media type, so that the gallery widget doesn't treat them as images.
	 *
	 * @return void
	 */
	public function test_3d_model_is_returned_with_its_media_type() {
		$model_id = $this->create_image( 0, 'model' );
		wp_update_post(
			array(
				'ID'             => $model_id,
				'post_mime_type' => \Cloudinary\Media\Gallery::GALLERY_GLB_MIME_TYPE,
			)
		);

		wp_set_current_user( self::$author_id );

		$this->assertSame(
			array(
				array(
					'attachmentId' => $model_id,
					'publicId'     => 'model',
					'mediaType'    => '3d',
				),
			),
			$this->gallery->get_image_data( array( array( 'id' => $model_id ) ), true )
		);
	}

	/**
	 * Videos get the same access checks as images.
	 *
	 * @return void
	 */
	public function test_contributor_video_access() {
		$private_id  = $this->create_video( $this->create_draft( self::$admin_id ), 'private-draft-video' );
		$readable_id = $this->create_video( 0, 'unattached-video' );
		$unsynced_id = $this->create_video();

		$this->assertSame( array( $readable_id ), $this->get_image_ids( self::$contributor_id, array( $private_id, $readable_id, $unsynced_id ) ) );
		$this->assertSame( array(), $this->upload->uploaded );
	}

	/**
	 * IDs that aren't image or video attachments, or aren't IDs, are skipped without errors. Integer strings are accepted.
	 *
	 * @return void
	 */
	public function test_invalid_ids_are_skipped() {
		$image_id = $this->create_image( 0, 'valid' );
		$post_id  = self::factory()->post->create();
		$pdf_id   = self::factory()->attachment->create_object( 'document.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );

		$this->media->public_ids[ $pdf_id ] = 'document';

		$images = array(
			array( 'id' => $post_id ),
			array( 'id' => $pdf_id ),
			$image_id . 'e0',
			$image_id . '.5',
			array( 'url' => 'https://example.org/image.jpg' ),
			array( 'id' => array( $image_id ) ),
			'not-an-id',
			true,
			array( 'id' => true ),
			(float) $image_id,
			null,
			0,
			-1 * $image_id,
			PHP_INT_MAX,
			(string) $image_id,
			$image_id,
		);

		$this->assertSame( array( $image_id, $image_id ), $this->get_image_ids( self::$admin_id, $images ) );
		$this->assertSame( array(), $this->upload->uploaded );
	}

	/**
	 * Without access checks, as on WooCommerce product pages, any visitor gets every image, and unsynced
	 * ones are uploaded on demand.
	 *
	 * @return void
	 */
	public function test_without_access_checks_logged_out_visitor_gets_all_images() {
		$synced_id   = $this->create_image( $this->create_draft( self::$admin_id ), 'product-image' );
		$unsynced_id = $this->create_image();

		wp_set_current_user( 0 );
		$data = $this->gallery->get_image_data( array( $synced_id, $unsynced_id ) );

		$this->assertSame( array( $synced_id, $unsynced_id ), array_map( 'intval', wp_list_pluck( $data, 'attachmentId' ) ) );
		$this->assertSame( array( $unsynced_id ), $this->upload->uploaded );
	}

	/**
	 * The endpoint applies the access checks.
	 *
	 * @return void
	 */
	public function test_endpoint_checks_access() {
		$image_id = $this->create_image( $this->create_draft( self::$admin_id ), 'private-draft-image' );
		$body     = wp_json_encode( array( 'images' => array( array( 'id' => $image_id ) ) ) );

		$response = $this->dispatch( self::$contributor_id, $body );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );

		$response = $this->dispatch( self::$author_id, $body );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $image_id ), wp_list_pluck( $response->get_data(), 'attachmentId' ) );
	}

	/**
	 * A user who can't edit posts can't use the endpoint.
	 *
	 * @return void
	 */
	public function test_endpoint_forbidden_for_subscriber() {
		$image_id = $this->create_image( 0, 'unattached' );
		$response = $this->dispatch( self::$subscriber_id, wp_json_encode( array( 'images' => array( $image_id ) ) ) );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * The endpoint rejects a request without a list of images, with a 400 status.
	 *
	 * @dataProvider data_invalid_request_bodies
	 *
	 * @param string $body The request body.
	 *
	 * @return void
	 */
	public function test_endpoint_rejects_invalid_images( $body ) {
		$response = $this->dispatch( self::$admin_id, $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'cloudinary_invalid_images', $response->get_data()['code'] );
	}

	/**
	 * Invalid request bodies.
	 *
	 * @return array
	 */
	public function data_invalid_request_bodies() {
		return array(
			'no body'      => array( '' ),
			'no images'    => array( '{}' ),
			'empty images' => array( '{"images":[]}' ),
			'string'       => array( '{"images":"1"}' ),
			'number'       => array( '{"images":1}' ),
		);
	}
}

/**
 * Media stub with in-memory public IDs and no transformations.
 */
class Test_Gallery_Image_Data_Media extends \Cloudinary\Media {

	/**
	 * Map of attachment ID => public ID.
	 *
	 * @var array
	 */
	public $public_ids = array();

	/**
	 * Check if the attachment has a public ID.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return bool
	 */
	public function has_public_id( $attachment_id ) {
		return isset( $this->public_ids[ $attachment_id ] );
	}

	/**
	 * Get the public ID.
	 *
	 * @param int  $attachment_id The attachment ID.
	 * @param bool $suffixed      Unused.
	 *
	 * @return string|null
	 */
	public function get_public_id( $attachment_id, $suffixed = false ) {
		return isset( $this->public_ids[ $attachment_id ] ) ? $this->public_ids[ $attachment_id ] : null;
	}

	/**
	 * No transformations.
	 *
	 * @param int   $attachment_id             The attachment ID.
	 * @param array $transformations           Unused.
	 * @param bool  $overwrite_transformations Unused.
	 *
	 * @return array
	 */
	public function get_transformations( $attachment_id, $transformations = array(), $overwrite_transformations = false ) {
		return array();
	}
}

/**
 * Upload manager stub that records uploads instead of sending them.
 */
class Test_Gallery_Image_Data_Upload {

	/**
	 * The media stub, to store the public ID of uploaded images.
	 *
	 * @var Test_Gallery_Image_Data_Media
	 */
	public $media;

	/**
	 * The uploaded attachment IDs.
	 *
	 * @var int[]
	 */
	public $uploaded = array();

	/**
	 * Record the upload and give the attachment a public ID.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return array
	 */
	public function upload_asset( $attachment_id ) {
		$this->uploaded[]                        = $attachment_id;
		$this->media->public_ids[ $attachment_id ] = 'uploaded-' . $attachment_id;

		return array( 'public_id' => 'uploaded-' . $attachment_id );
	}
}
