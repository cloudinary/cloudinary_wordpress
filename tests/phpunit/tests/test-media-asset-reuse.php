<?php
/**
 * Tests for finding the attachment already imported for a Cloudinary asset.
 *
 * An asset inserted twice with the same transformations must reuse the first attachment instead of
 * creating a second one. Attachments created by earlier versions have the transformations in their
 * key twice, and must be found as well.
 *
 * @package Cloudinary
 */

use Cloudinary\Media;
use Cloudinary\Sync;

/**
 * Covers Media::create_attachment() and Media::get_id_from_asset().
 */
class Test_Media_Asset_Reuse extends WP_UnitTestCase {

	/**
	 * The public ID of the imported asset.
	 */
	const PUBLIC_ID = 'folder/sample';

	/**
	 * The base URL of the media component before the test.
	 *
	 * @var string|null
	 */
	protected $previous_base_url;

	/**
	 * Set the base URL, which is only known once an account is connected.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->previous_base_url     = $this->get_media()->base_url;
		$this->get_media()->base_url = 'https://res.cloudinary.com';
	}

	/**
	 * Restore the base URL, and remove the filter create_attachment() leaves on.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->get_media()->base_url = $this->previous_base_url;
		remove_filter( 'cloudinary_upload_sync_enabled', '__return_false' );

		parent::tear_down();
	}

	/**
	 * Get the plugin's media component.
	 *
	 * @return Media
	 */
	protected function get_media() {
		return \Cloudinary\get_plugin_instance()->get_component( 'media' );
	}

	/**
	 * Call a non-public method of the media component.
	 *
	 * @param string $method  The method name.
	 * @param mixed  ...$args The arguments.
	 *
	 * @return mixed
	 */
	protected function call_media( $method, ...$args ) {
		$reflection = new ReflectionMethod( Media::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $this->get_media(), ...$args );
	}

	/**
	 * Build an asset the way get_asset_payload() does.
	 *
	 * @param string $transformation   The transformation string, if any.
	 * @param string $converted_format The format the asset was converted to, if any.
	 *
	 * @return array
	 */
	protected function get_asset( $transformation = '', $converted_format = '' ) {
		$extension       = $converted_format ? $converted_format : 'jpg';
		$url             = 'https://res.cloudinary.com/demo/image/upload/' . ( $transformation ? $transformation . '/' : '' ) . 'v1/' . self::PUBLIC_ID . '.' . $extension;
		$transformations = $this->get_media()->get_transformations_from_string( $url );
		$sync_key        = self::PUBLIC_ID;
		if ( ! empty( $transformations ) ) {
			$sync_key .= wp_json_encode( $transformations );
		}

		return array(
			'version'         => 1,
			'public_id'       => self::PUBLIC_ID,
			'type'            => 'upload',
			'format'          => $extension,
			'src'             => $url,
			'url'             => $url,
			'transformations' => $transformations,
			'meta'            => array(),
			'sync_key'        => $sync_key . $converted_format,
		);
	}

	/**
	 * Create an attachment whose key has the transformations twice, as earlier versions did.
	 *
	 * @param array $asset The asset.
	 *
	 * @return int
	 */
	protected function create_legacy_attachment( $asset ) {
		$attachment_id = $this->call_media( 'create_attachment', $asset, $asset['public_id'] );
		delete_post_meta( $attachment_id, '_' . md5( $asset['sync_key'] ) );
		update_post_meta( $attachment_id, '_' . md5( $asset['sync_key'] . wp_json_encode( $asset['transformations'] ) ), true );

		return $attachment_id;
	}

	/**
	 * Assets with and without transformations and a converted format.
	 *
	 * @return array
	 */
	public function data_assets() {
		return array(
			'no transformations'                   => array( '', '' ),
			'converted format'                     => array( '', 'png' ),
			'transformations'                      => array( 'c_limit,w_2000', '' ),
			'chained transformations'              => array( 'c_fill,h_400,w_600/e_sepia', '' ),
			'transformations and converted format' => array( 'c_limit,w_2000', 'png' ),
		);
	}

	/**
	 * An imported asset is found again.
	 *
	 * @dataProvider data_assets
	 *
	 * @param string $transformation   The transformation string.
	 * @param string $converted_format The converted format.
	 *
	 * @return void
	 */
	public function test_finds_the_imported_asset( $transformation, $converted_format ) {
		$asset = $this->get_asset( $transformation, $converted_format );
		$this->assertSame( ! empty( $transformation ), ! empty( $asset['transformations'] ) );
		$this->assertSame( 0, $this->call_media( 'get_id_from_asset', $asset ) );

		$attachment_id = $this->call_media( 'create_attachment', $asset, $asset['public_id'] );

		$this->assertSame( $attachment_id, $this->call_media( 'get_id_from_asset', $asset ) );
	}

	/**
	 * The same asset with other transformations is a different attachment.
	 *
	 * @return void
	 */
	public function test_other_transformations_are_not_reused() {
		$asset = $this->get_asset( 'c_limit,w_2000' );
		$this->call_media( 'create_attachment', $asset, $asset['public_id'] );

		$this->assertSame( 0, $this->call_media( 'get_id_from_asset', $this->get_asset( 'c_limit,w_1000' ) ) );
		$this->assertSame( 0, $this->call_media( 'get_id_from_asset', $this->get_asset() ) );
	}

	/**
	 * A transformed asset is found by its URL.
	 *
	 * @return void
	 */
	public function test_finds_a_transformed_asset_by_url() {
		$asset         = $this->get_asset( 'c_limit,w_2000' );
		$attachment_id = $this->call_media( 'create_attachment', $asset, $asset['public_id'] );
		$sync_key      = $this->get_media()->get_public_id_from_url( $asset['url'], true );

		$this->assertSame( $attachment_id, $this->get_media()->get_id_from_sync_key( $sync_key ) );
	}

	/**
	 * An attachment saved by an earlier version is found.
	 *
	 * @dataProvider data_legacy_assets
	 *
	 * @param string $transformation   The transformation string.
	 * @param string $converted_format The converted format.
	 *
	 * @return void
	 */
	public function test_finds_an_attachment_with_the_legacy_key( $transformation, $converted_format ) {
		$asset         = $this->get_asset( $transformation, $converted_format );
		$attachment_id = $this->create_legacy_attachment( $asset );

		$this->assertSame( $attachment_id, $this->call_media( 'get_id_from_asset', $asset ) );
	}

	/**
	 * Assets earlier versions saved with the transformations twice.
	 *
	 * @return array
	 */
	public function data_legacy_assets() {
		return array(
			'transformations'                      => array( 'c_limit,w_2000', '' ),
			'transformations and converted format' => array( 'c_limit,w_2000', 'png' ),
		);
	}

	/**
	 * An unsynced attachment keeps its legacy key, but is no longer linked to the asset.
	 *
	 * @return void
	 */
	public function test_ignores_an_unlinked_attachment_with_the_legacy_key() {
		$asset         = $this->get_asset( 'c_limit,w_2000' );
		$attachment_id = $this->create_legacy_attachment( $asset );
		$this->get_media()->delete_post_meta( $attachment_id, Sync::META_KEYS['public_id'] );

		$this->assertSame( 0, $this->call_media( 'get_id_from_asset', $asset ) );
	}
}
