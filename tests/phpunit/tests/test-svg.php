<?php
/**
 * Tests for Cloudinary\SVG::validate_svg_file().
 *
 * @package Cloudinary
 */

use Cloudinary\SVG;

/**
 * Covers SVG file validation in php/class-svg.php.
 */
class Test_SVG extends WP_UnitTestCase {

	/**
	 * Temporary files created during a test.
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Remove any temporary files created during the test.
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->temp_files as $path ) {
			if ( file_exists( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->temp_files = array();
		parent::tear_down();
	}

	/**
	 * Create a temporary file with the given contents.
	 *
	 * @param string $contents File contents.
	 *
	 * @return string
	 */
	private function create_temp_file( $contents ) {
		$path = tempnam( sys_get_temp_dir(), 'cld-svg-' );
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->temp_files[] = $path;

		return $path;
	}

	/**
	 * Instantiate SVG without triggering WordPress hooks.
	 *
	 * @return SVG
	 */
	private function create_svg() {
		return ( new ReflectionClass( SVG::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Malformed XML returns false instead of throwing a fatal Error.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_false_for_invalid_xml() {
		$svg      = $this->create_svg();
		$file     = $this->create_temp_file( 'not valid xml <svg' );
		$previous = libxml_use_internal_errors();

		$this->assertFalse( $svg->validate_svg_file( $file, 'broken.svg' ) );
		$this->assertSame( $previous, libxml_use_internal_errors() );
	}

	/**
	 * Empty SVG file returns false without throwing.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_false_for_empty_file() {
		$svg  = $this->create_svg();
		$file = $this->create_temp_file( '' );

		$this->assertFalse( $svg->validate_svg_file( $file, 'empty.svg' ) );
	}

	/**
	 * Valid XML with a non-svg root element returns false.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_false_for_non_svg_xml() {
		$svg  = $this->create_svg();
		$file = $this->create_temp_file( '<html><body>not an svg</body></html>' );

		$this->assertFalse( $svg->validate_svg_file( $file, 'fake.svg' ) );
	}

	/**
	 * Valid SVG with width and height attributes returns true.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_true_for_valid_svg_with_dimensions() {
		$svg  = $this->create_svg();
		$file = $this->create_temp_file( '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"></svg>' );

		$this->assertTrue( $svg->validate_svg_file( $file, 'valid.svg' ) );
	}

	/**
	 * Valid SVG with a viewBox attribute returns true.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_true_for_valid_svg_with_viewbox() {
		$svg  = $this->create_svg();
		$file = $this->create_temp_file( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"></svg>' );

		$this->assertTrue( $svg->validate_svg_file( $file, 'viewbox.svg' ) );
	}

	/**
	 * Non-SVG extension returns false without parsing.
	 *
	 * @return void
	 */
	public function test_validate_svg_file_returns_false_for_non_svg_extension() {
		$svg  = $this->create_svg();
		$file = $this->create_temp_file( '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"></svg>' );

		$this->assertFalse( $svg->validate_svg_file( $file, 'image.png' ) );
	}
}
