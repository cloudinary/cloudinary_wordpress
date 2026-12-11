<?php
/**
 * Tests for Cloudinary\Media\Video::replace_tag_urls().
 *
 * The video block filter swaps the local src and poster URLs for Cloudinary ones when the
 * Cloudinary player is off. The URLs are read decoded through the HTML API, so the swap has to
 * work on attributes, not on the raw HTML, where "&" is still written as "&amp;".
 *
 * @package Cloudinary
 */

use Cloudinary\Media\Video;

/**
 * Covers Video::replace_tag_urls().
 */
class Test_Video_Replace_Urls extends WP_UnitTestCase {

	/**
	 * Build a Video instance without running its constructor, which needs a connected plugin.
	 *
	 * @return Video
	 */
	protected function get_video() {
		return ( new ReflectionClass( Video::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * A src with an entity encoded query string is replaced.
	 *
	 * @return void
	 */
	public function test_entity_encoded_src_is_replaced() {
		$html = '<figure class="wp-block-video"><video controls src="https://example.com/a.mp4?a=1&amp;b=2"></video></figure>';

		$new = $this->get_video()->replace_tag_urls(
			$html,
			array( 'https://example.com/a.mp4?a=1&b=2' => 'https://res.cloudinary.com/demo/video/upload/a.mp4' )
		);

		$this->assertStringContainsString( 'src="https://res.cloudinary.com/demo/video/upload/a.mp4"', $new );
		$this->assertStringNotContainsString( 'example.com', $new );
		$this->assertStringContainsString( '<figure class="wp-block-video">', $new );
	}

	/**
	 * The poster is replaced too, and an attribute with another value is left alone.
	 *
	 * @return void
	 */
	public function test_poster_is_replaced_and_other_attributes_kept() {
		$html = '<video src="https://example.com/a.mp4" poster="https://example.com/p.jpg?x=1&amp;y=2" data-x="https://example.com/a.mp4?keep"></video>';

		$new = $this->get_video()->replace_tag_urls(
			$html,
			array(
				'https://example.com/a.mp4'         => 'https://res.cloudinary.com/demo/a.mp4',
				'https://example.com/p.jpg?x=1&y=2' => 'https://res.cloudinary.com/demo/p.jpg',
			)
		);

		$this->assertStringContainsString( 'src="https://res.cloudinary.com/demo/a.mp4"', $new );
		$this->assertStringContainsString( 'poster="https://res.cloudinary.com/demo/p.jpg"', $new );
		$this->assertStringContainsString( 'data-x="https://example.com/a.mp4?keep"', $new );
	}

	/**
	 * HTML without a video tag is returned as is.
	 *
	 * @return void
	 */
	public function test_html_without_a_video_is_unchanged() {
		$html = '<p>No video</p>';

		$this->assertSame( $html, $this->get_video()->replace_tag_urls( $html, array( 'a' => 'b' ) ) );
	}
}
