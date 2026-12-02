<?php
/**
 * Tests for the code that uses the WordPress 6.3+ core APIs.
 *
 * Covers the HTML API tag parsing in Utils and Delivery, and the front end attributes that the
 * content filter adds.
 *
 * @package Cloudinary
 */

use Cloudinary\Media\Filter;
use Cloudinary\Utils;

/**
 * Covers the WordPress core API adoption.
 */
class Test_WP_Core_APIs extends WP_UnitTestCase {

	/**
	 * The HTML API parser decodes values, keeps boolean attributes, and reads the tag name.
	 *
	 * @return void
	 */
	public function test_parse_html_tag_reads_tag_and_attributes() {
		$parsed = Utils::parse_html_tag( '<IMG SRC="https://example.com/a.jpg?a=1&amp;b=2" alt="Tom &quot;Jr&quot; > ok" data-x=\'1\' hidden />' );

		$this->assertSame( 'img', $parsed['tag'] );
		$this->assertSame( 'https://example.com/a.jpg?a=1&b=2', $parsed['atts']['src'] );
		$this->assertSame( 'Tom "Jr" > ok', $parsed['atts']['alt'] );
		$this->assertSame( '1', $parsed['atts']['data-x'] );
		$this->assertContains( 'hidden', $parsed['atts'] );
	}

	/**
	 * Values are not unslashed, which shortcode_parse_atts() did through stripcslashes().
	 *
	 * @return void
	 */
	public function test_parse_html_tag_keeps_backslashes() {
		$parsed = Utils::parse_html_tag( '<img src="https://example.com/a.jpg" alt="C:\new\table" />' );

		$this->assertSame( 'C:\new\table', $parsed['atts']['alt'] );
	}

	/**
	 * Invalid HTML gives an empty result.
	 *
	 * @return void
	 */
	public function test_parse_html_tag_without_a_tag_is_empty() {
		$this->assertSame(
			array(
				'tag'  => '',
				'atts' => array(),
			),
			Utils::parse_html_tag( 'no tag here' )
		);
	}

	/**
	 * Boolean attributes keep the "true" value that get_tag_attributes() always returned.
	 *
	 * @return void
	 */
	public function test_get_tag_attributes_flags_boolean_attributes() {
		$attributes = Utils::get_tag_attributes( '<video src="https://example.com/a.mp4" controls autoplay></video>' );

		$this->assertSame( 'https://example.com/a.mp4', $attributes['src'] );
		$this->assertSame( 'true', $attributes['controls'] );
		$this->assertSame( 'true', $attributes['autoplay'] );
	}

	/**
	 * The old srcset is removed before core adds the Cloudinary one, so the tag never has two.
	 *
	 * @return void
	 */
	public function test_remove_tag_attribute_drops_only_that_attribute() {
		$html = \Cloudinary\Delivery::remove_tag_attribute( '<img src="a.jpg" srcset="a.jpg 300w, b.jpg 600w" alt="srcset">', 'srcset' );

		$this->assertSame( '<img src="a.jpg"  alt="srcset">', $html );
		$this->assertSame( '<p>no img</p>', \Cloudinary\Delivery::remove_tag_attribute( '<p>no img</p>', 'srcset' ) );
	}

	/**
	 * A class is added to a tag without one, and the tag stays valid without a self closing slash.
	 *
	 * @return void
	 */
	public function test_front_end_attributes_add_the_class_without_a_closing_slash() {
		$filter = ( new ReflectionClass( Filter::class ) )->newInstanceWithoutConstructor();
		$tag    = $filter->add_front_end_attributes( '<img src="https://example.com/a.jpg">', 12 );

		$this->assertSame( 'wp-image-12', Utils::get_tag_attributes( $tag )['class'] );
		$this->assertStringNotContainsString( 'loading=', $tag );
	}

	/**
	 * An existing class is kept.
	 *
	 * @return void
	 */
	public function test_front_end_attributes_keep_an_existing_class() {
		$filter = ( new ReflectionClass( Filter::class ) )->newInstanceWithoutConstructor();
		$tag    = $filter->add_front_end_attributes( '<img class="hero" src="https://example.com/a.jpg" />', 12 );

		$this->assertSame( 'hero', Utils::get_tag_attributes( $tag )['class'] );
	}
}
