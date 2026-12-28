<?php
/**
 * Tests for the URLs Cloudinary\Media::cloudinary_url() builds for preview only types (PDF, PSD).
 *
 * WordPress generates image previews for PDFs, so themes show them with wp_get_attachment_image(). A sized URL of
 * such a file is its image preview: it must be delivered in an image format, with the same default format and
 * quality transformations as other images. The file URL itself has no size, and must keep serving the file.
 *
 * The Cloudinary ID is passed to cloudinary_url() directly, so no sync or Cloudinary account is needed.
 *
 * @package Cloudinary
 */

use Cloudinary\Connect;
use Cloudinary\Relate\Relationship;
use Cloudinary\Utils;

/**
 * Covers Media::cloudinary_url() for preview only types.
 */
class Test_Media_Preview_Only_Url extends WP_UnitTestCase {

	/**
	 * Fake a connected site, so the Media component is wired, without reaching the network. Same setup as
	 * Test_Sync_Loop_Guard::get_sync().
	 *
	 * @return \Cloudinary\Media
	 */
	protected function get_media() {
		$plugin  = \Cloudinary\get_plugin_instance();
		$connect = $plugin->get_component( 'connect' );

		$plugin->settings->set_param( 'connected', true );
		set_transient( Connect::META_KEYS['usage'], array( 'placeholder' => true ), HOUR_IN_SECONDS );
		$plugin->settings->set_value( 'cloudinary_url', 'cloudinary://123456789012345:abcdefghijklmnopqrstuvwxyzABCDEF@test-cloud' );
		$connect->setup();

		do_action( 'cloudinary_connected', $plugin );

		$media = $plugin->get_component( 'media' );
		$media->setup();

		$plugin->settings->get_setting( 'image_optimization' )->set_value( 'on' );
		$plugin->settings->get_setting( 'image_format' )->set_value( 'auto' );
		$plugin->settings->get_setting( 'image_quality' )->set_value( 'auto' );

		return $media;
	}

	/**
	 * Create a synced attachment for a file that isn't on disk; cloudinary_url() only reads its path, mime type and
	 * relation.
	 *
	 * @param string $file      The attached file.
	 * @param string $mime_type The mime type.
	 *
	 * @return int
	 */
	protected function create_attachment( $file, $mime_type ) {
		$attachment_id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => $mime_type,
			)
		);
		update_post_meta( $attachment_id, '_wp_attached_file', $file );
		// The relation the URL's public ID and extension come from, cached so the table, which the test install
		// doesn't reset, isn't read.
		Relationship::set_cache(
			$attachment_id,
			Utils::get_media_context( $attachment_id ),
			array(
				'post_id'   => $attachment_id,
				'public_id' => pathinfo( $file, PATHINFO_FILENAME ),
				'format'    => pathinfo( $file, PATHINFO_EXTENSION ),
			)
		);

		return $attachment_id;
	}

	/**
	 * Get the path of a URL, the part transformations and the extension are in.
	 *
	 * @param string $url The URL.
	 *
	 * @return string
	 */
	protected function get_path( $url ) {
		return wp_parse_url( $url, PHP_URL_PATH );
	}

	/**
	 * A sized PDF URL is its image preview: an image extension, and the default image format and quality.
	 *
	 * @return void
	 */
	public function test_sized_pdf_url_is_an_optimized_image() {
		$media  = $this->get_media();
		$pdf_id = $this->create_attachment( 'brochure.pdf', 'application/pdf' );

		$path = $this->get_path( $media->cloudinary_url( $pdf_id, array( 212, 299 ), array(), 'brochure' ) );

		$this->assertStringContainsString( 'f_auto', $path );
		$this->assertStringContainsString( 'q_auto', $path );
		$this->assertStringEndsWith( '/brochure/brochure.jpg', $path );
	}

	/**
	 * The PDF's file URL (wp_get_attachment_url()) has no size, and keeps serving the PDF: no format transformation
	 * would turn it into an image.
	 *
	 * @return void
	 */
	public function test_pdf_file_url_serves_the_pdf() {
		$media  = $this->get_media();
		$pdf_id = $this->create_attachment( 'manual.pdf', 'application/pdf' );

		$path = $this->get_path( $media->cloudinary_url( $pdf_id, array(), array(), 'manual' ) );

		$this->assertStringNotContainsString( 'f_auto', $path );
		$this->assertStringNotContainsString( 'q_auto', $path );
		$this->assertStringEndsWith( '/manual/manual.pdf', $path );
	}

	/**
	 * A regular image keeps its default transformations and extension.
	 *
	 * @return void
	 */
	public function test_sized_image_url_is_unchanged() {
		$media    = $this->get_media();
		$image_id = $this->create_attachment( 'photo.png', 'image/png' );

		$path = $this->get_path( $media->cloudinary_url( $image_id, array( 212, 299 ), array(), 'photo' ) );

		$this->assertStringContainsString( 'f_auto', $path );
		$this->assertStringContainsString( 'q_auto', $path );
		$this->assertStringEndsWith( '/photo/photo.png', $path );
	}

	/**
	 * A sized URL of a file that isn't preview only (e.g. a zip) gets no image transformations.
	 *
	 * @return void
	 */
	public function test_sized_url_of_other_files_gets_no_image_defaults() {
		$media  = $this->get_media();
		$zip_id = $this->create_attachment( 'archive.zip', 'application/zip' );

		$path = $this->get_path( $media->cloudinary_url( $zip_id, array( 212, 299 ), array(), 'archive' ) );

		$this->assertStringNotContainsString( 'f_auto', $path );
		$this->assertStringNotContainsString( 'q_auto', $path );
	}

	/**
	 * Get a Media component whose Cloudinary ID is stubbed, so image_downsize() can run without a sync.
	 *
	 * @return Test_Media_Preview_Only_Url_Media
	 */
	protected function get_downsize_media() {
		$real_media = $this->get_media(); // Also fakes the connection.

		$media = new Test_Media_Preview_Only_Url_Media( \Cloudinary\get_plugin_instance() );
		$media->init_settings( $real_media->get_settings() );
		$media->setup();

		return $media;
	}

	/**
	 * Create a PDF attachment with the image previews WordPress generates for it.
	 *
	 * @param array $sizes Preview size name to width and height.
	 *
	 * @return int
	 */
	protected function create_pdf_with_previews( array $sizes ) {
		$pdf_id = $this->create_attachment( 'catalog.pdf', 'application/pdf' );
		$meta   = array( 'sizes' => array() );
		foreach ( $sizes as $name => $size ) {
			$meta['sizes'][ $name ] = array(
				'file'      => "catalog-pdf-{$size[0]}x{$size[1]}.jpg",
				'width'     => $size[0],
				'height'    => $size[1],
				'mime-type' => 'image/jpeg',
			);
		}
		wp_update_attachment_metadata( $pdf_id, $meta );

		return $pdf_id;
	}

	/**
	 * A size the PDF has no preview for, e.g. a theme's post-thumbnail, falls back to the full preview, as in core.
	 * Without dimensions, the lazy loader would ask Cloudinary for a width and height that don't exist.
	 *
	 * @return void
	 */
	public function test_missing_preview_size_falls_back_to_the_full_preview() {
		$media  = $this->get_downsize_media();
		$pdf_id = $this->create_pdf_with_previews(
			array(
				'full'   => array( 1088, 1408 ),
				'medium' => array( 232, 300 ),
			)
		);

		$image = $media->filter_downsize( false, $pdf_id, 'post-thumbnail' );

		$this->assertSame( 1088, $image[1] );
		$this->assertSame( 1408, $image[2] );
		$this->assertStringContainsString( 'f_auto', $image[0] );
		$this->assertStringEndsWith( '.jpg', wp_parse_url( $image[0], PHP_URL_PATH ) );
	}

	/**
	 * A PDF without any preview has no image to show.
	 *
	 * @return void
	 */
	public function test_pdf_without_previews_has_no_image() {
		$media  = $this->get_downsize_media();
		$pdf_id = $this->create_pdf_with_previews( array() );

		$this->assertFalse( $media->filter_downsize( false, $pdf_id, 'post-thumbnail' ) );
	}
}

/**
 * Media with cloudinary_id() stubbed, to avoid the real sync pipeline.
 */
class Test_Media_Preview_Only_Url_Media extends \Cloudinary\Media {

	/**
	 * Stubbed to avoid the real sync pipeline.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return string
	 */
	public function cloudinary_id( $attachment_id ) {
		return 'catalog';
	}
}
