<?php
/**
 * Tests for the code that uses the WordPress 6.3+ core APIs.
 *
 * Covers the HTML API tag parsing in Utils and Delivery, the front end attributes that the content
 * filter adds, and the initial viewport check that keeps above the fold images out of lazy loading.
 *
 * @package Cloudinary
 */

use Cloudinary\Delivery\Lazy_Load;
use Cloudinary\Media\Filter;
use Cloudinary\Utils;

/**
 * Covers the WordPress core API adoption.
 */
class Test_WP_Core_APIs extends WP_UnitTestCase {

	/**
	 * Reset the filters after each test.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_all_filters( 'wp_omit_loading_attr_threshold' );
		remove_all_filters( 'cloudinary_lazy_load_in_initial_viewport' );
		wp_omit_loading_attr_threshold( true );
		parent::tear_down();
	}

	/**
	 * Build a Lazy_Load instance without running its constructor, which needs a connected plugin.
	 *
	 * @return Lazy_Load
	 */
	protected function get_lazy_load() {
		$reflection = new ReflectionClass( Lazy_Load::class );

		return $reflection->newInstanceWithoutConstructor();
	}

	/**
	 * Build an img tag element like Delivery::parse_element() does.
	 *
	 * @param string $original The original tag.
	 * @param array  $atts     The attributes.
	 *
	 * @return array
	 */
	protected function tag_element( $original, array $atts = array() ) {
		return array(
			'tag'      => 'img',
			'original' => $original,
			'atts'     => array_merge( array( 'class' => array() ), $atts ),
		);
	}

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
	 * The replacement cache keeps the backslashes that the HTML API parser now keeps, so a cached
	 * page renders the same tag as an uncached one.
	 *
	 * @return void
	 */
	public function test_replacement_cache_keeps_backslashes() {
		$post_id = self::factory()->post->create();
		$this->go_to( get_permalink( $post_id ) );

		$delivery = new Test_WP_Core_APIs_Delivery( \Cloudinary\get_plugin_instance() );
		$tag      = '<img alt="C:\new" src="https://res.cloudinary.com/test-cloud/a.jpg" />';
		$delivery->update_context_cache( 'https', array( '<img old>' => $tag ) );

		$cache = get_post_meta( $post_id, \Cloudinary\Delivery::META_CACHE_KEY, true );
		$this->assertSame( $tag, $cache['https']['<img old>'] );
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
		$html = Utils::remove_tag_attribute( '<img src="a.jpg" srcset="a.jpg 300w, b.jpg 600w" alt="srcset">', 'srcset' );

		$this->assertSame(
			array(
				'src' => 'a.jpg',
				'alt' => 'srcset',
			),
			Utils::get_tag_attributes( $html )
		);
		$this->assertSame( '<p>no img</p>', Utils::remove_tag_attribute( '<p>no img</p>', 'srcset' ) );
	}

	/**
	 * Core adds "auto" to the sizes of a lazy loaded image that Delivery rebuilt, and skips eager ones.
	 *
	 * @return void
	 */
	public function test_core_auto_sizes_on_a_rebuilt_tag() {
		if ( ! function_exists( 'wp_img_tag_add_auto_sizes' ) ) {
			$this->markTestSkipped( 'wp_img_tag_add_auto_sizes() needs WordPress 6.7 or higher.' );
		}

		$lazy  = \Cloudinary\UI\Component\HTML::build_tag(
			'img',
			array(
				'src'     => 'https://res.cloudinary.com/test-cloud/a.jpg',
				'width'   => '300',
				'loading' => 'lazy',
				'srcset'  => 'https://res.cloudinary.com/test-cloud/a.jpg 300w',
				'sizes'   => '(max-width: 300px) 100vw, 300px',
			)
		);
		$eager = str_replace( 'loading="lazy"', 'fetchpriority="high"', $lazy );

		$this->assertSame( 'auto, (max-width: 300px) 100vw, 300px', Utils::get_tag_attributes( wp_img_tag_add_auto_sizes( $lazy ) )['sizes'] );
		$this->assertSame( $eager, wp_img_tag_add_auto_sizes( $eager ) );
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

	/**
	 * The first images up to the core threshold are in the initial viewport.
	 *
	 * @return void
	 */
	public function test_initial_viewport_follows_the_core_threshold() {
		add_filter(
			'wp_omit_loading_attr_threshold',
			static function () {
				return 2;
			}
		);
		wp_omit_loading_attr_threshold( true );

		$lazy = $this->get_lazy_load();

		$this->assertTrue( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="1.jpg">' ) ) );
		$this->assertTrue( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="2.jpg">' ) ) );
		$this->assertFalse( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="3.jpg">' ) ) );
		// The same tag gives the same result.
		$this->assertTrue( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="1.jpg">' ) ) );
	}

	/**
	 * The core loading hints decide first, and do not count towards the threshold.
	 *
	 * @return void
	 */
	public function test_initial_viewport_follows_the_core_hints() {
		add_filter(
			'wp_omit_loading_attr_threshold',
			static function () {
				return 1;
			}
		);
		wp_omit_loading_attr_threshold( true );

		$lazy = $this->get_lazy_load();

		$this->assertFalse( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="lazy.jpg">', array( 'loading' => 'lazy' ) ) ) );
		$this->assertFalse( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="low.jpg">', array( 'fetchpriority' => 'low' ) ) ) );
		$this->assertTrue( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="high.jpg">', array( 'fetchpriority' => 'high' ) ) ) );
		$this->assertTrue( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="first.jpg">' ) ) );
		$this->assertFalse( $lazy->is_in_initial_viewport( $this->tag_element( '<img src="second.jpg">' ) ) );
	}

	/**
	 * Only img tags are checked.
	 *
	 * @return void
	 */
	public function test_initial_viewport_ignores_other_tags() {
		$element        = $this->tag_element( '<source srcset="a.jpg">' );
		$element['tag'] = 'source';

		$this->assertFalse( $this->get_lazy_load()->is_in_initial_viewport( $element ) );
	}

	/**
	 * The result can be filtered.
	 *
	 * @return void
	 */
	public function test_initial_viewport_is_filterable() {
		add_filter( 'cloudinary_lazy_load_in_initial_viewport', '__return_false' );

		$this->assertFalse( $this->get_lazy_load()->is_in_initial_viewport( $this->tag_element( '<img src="1.jpg">', array( 'fetchpriority' => 'high' ) ) ) );
	}

	/**
	 * Images with a bypass class do not use up the eager places of the threshold.
	 *
	 * @return void
	 */
	public function test_bypass_class_images_do_not_count_towards_the_threshold() {
		add_filter(
			'wp_omit_loading_attr_threshold',
			static function () {
				return 1;
			}
		);
		wp_omit_loading_attr_threshold( true );

		$lazy = $this->get_lazy_load();

		$skipped = $this->tag_element( '<img src="logo.jpg">', array( 'class' => array( 'cld-bypass-lazy' ) ) );
		$this->assertTrue( $lazy->bypass_lazy_load( false, $skipped ) );
		$this->assertTrue( $lazy->bypass_lazy_load( false, $this->tag_element( '<img src="hero.jpg">' ) ) );
		$this->assertFalse( $lazy->bypass_lazy_load( false, $this->tag_element( '<img src="below.jpg">' ) ) );
	}

	/**
	 * A plugin update clears the replacement cache, so pages are rebuilt with the new markup.
	 *
	 * @return void
	 */
	public function test_version_upgrade_clears_the_replacement_cache() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, \Cloudinary\Delivery::META_CACHE_KEY, array( 'https' => array( 'a' => 'b' ) ) );

		$delivery = new \Cloudinary\Delivery( \Cloudinary\get_plugin_instance() );
		$delivery->clear_replacement_cache();

		$this->assertSame( '', get_post_meta( $post_id, \Cloudinary\Delivery::META_CACHE_KEY, true ) );
		$this->assertNotFalse( has_action( 'cloudinary_version_upgrade', array( $delivery, 'clear_replacement_cache' ) ) );
	}

	/**
	 * Above the fold images bypass the Cloudinary lazy load.
	 *
	 * @return void
	 */
	public function test_bypass_lazy_load_for_the_lcp_candidate() {
		$lazy = $this->get_lazy_load();

		$this->assertTrue( $lazy->bypass_lazy_load( false, $this->tag_element( '<img src="hero.jpg">', array( 'fetchpriority' => 'high' ) ) ) );
		$this->assertFalse( $lazy->bypass_lazy_load( false, $this->tag_element( '<img src="below.jpg">', array( 'loading' => 'lazy' ) ) ) );
	}
}

/**
 * Delivery with the cache write made public for the test.
 */
class Test_WP_Core_APIs_Delivery extends \Cloudinary\Delivery {

	/**
	 * Save the replacements to the post meta cache.
	 *
	 * @param string $type         The cache type.
	 * @param array  $replacements The replacements.
	 *
	 * @return void
	 */
	public function update_context_cache( $type, $replacements ) {
		parent::update_context_cache( $type, $replacements );
	}
}
