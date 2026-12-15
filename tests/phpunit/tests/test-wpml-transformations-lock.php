<?php
/**
 * Tests for the translation detection of Cloudinary\Integrations\WPML::transformations_lock().
 *
 * WPML isn't installed in the test environment, so the WPML filters it uses are stubbed.
 *
 * @package Cloudinary
 */

use Cloudinary\Integrations\WPML;
use Cloudinary\Media\Global_Transformations;

/**
 * Covers WPML::transformations_lock() and WPML::get_translation_source().
 */
class Test_WPML_Transformations_Lock extends WP_UnitTestCase {

	/**
	 * The integration under test.
	 *
	 * @var WPML
	 */
	protected $wpml;

	/**
	 * The originals, as WPML element ID => language code.
	 *
	 * @var array
	 */
	protected $originals = array();

	/**
	 * The WPML element ID => original element ID map.
	 *
	 * @var array
	 */
	protected $original_ids = array();

	/**
	 * The WPML translation groups, as trid => language code => record.
	 *
	 * @var array
	 */
	protected $groups = array();

	/**
	 * The WPML field translation modes, as setting => meta key => mode.
	 *
	 * @var array
	 */
	protected $modes = array();

	/**
	 * Set up the WPML stubs.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		// The edit links are only given to users who can edit the original.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// WPML isn't active, so the constructor doesn't register any hook.
		$this->wpml         = new WPML( \Cloudinary\get_plugin_instance() );
		$this->originals    = array();
		$this->original_ids = array();
		$this->groups       = array();
		$this->modes        = array(
			'custom_fields_translation'      => array(
				Global_Transformations::META_FEATURED_IMAGE_KEY => WPML::COPY_CUSTOM_FIELD,
				'cloudinary_transformations_terms'              => WPML::COPY_CUSTOM_FIELD,
				'cloudinary_apply_type_terms'                   => WPML::COPY_CUSTOM_FIELD,
			),
			'custom_term_fields_translation' => array(
				'cloudinary_transformations_image_freeform' => WPML::COPY_CUSTOM_FIELD,
				'cloudinary_transformations_video_freeform' => WPML::COPY_CUSTOM_FIELD,
			),
		);

		add_filter(
			'wpml_original_element_id',
			function ( $value, $element_id ) {
				return isset( $this->original_ids[ $element_id ] ) ? $this->original_ids[ $element_id ] : null;
			},
			10,
			2
		);
		add_filter(
			'wpml_element_language_code',
			function ( $value, $args ) {
				return isset( $this->originals[ $args['element_id'] ] ) ? $this->originals[ $args['element_id'] ] : null;
			},
			10,
			2
		);
		add_filter(
			'wpml_get_element_translations',
			function ( $value, $trid ) {
				return isset( $this->groups[ $trid ] ) ? $this->groups[ $trid ] : array();
			},
			10,
			2
		);
		add_filter(
			'wpml_element_trid',
			function ( $value, $element_id ) {
				foreach ( $this->groups as $trid => $group ) {
					foreach ( $group as $record ) {
						if ( (int) $record->element_id === (int) $element_id ) {
							return $trid;
						}
					}
				}

				return null;
			},
			10,
			2
		);
		add_filter(
			'wpml_sub_setting',
			function ( $value, $key, $sub_key ) {
				return isset( $this->modes[ $sub_key ] ) ? $this->modes[ $sub_key ] : $value;
			},
			10,
			3
		);
	}

	/**
	 * Clean up the request.
	 *
	 * @return void
	 */
	public function tear_down() {
		unset( $_GET['trid'], $_GET['source_lang'], $_POST['icl_trid'], $_POST['icl_translation_of'] );

		parent::tear_down();
	}

	/**
	 * Make a translation pair of posts.
	 *
	 * @return int[] The original and the translation IDs.
	 */
	protected function make_post_pair() {
		$original    = self::factory()->post->create();
		$translation = self::factory()->post->create();

		$this->original_ids[ $original ]    = $original;
		$this->original_ids[ $translation ] = $original;
		$this->originals[ $original ]       = 'en';

		return array( $original, $translation );
	}

	/**
	 * Make a translation pair of categories.
	 *
	 * @return WP_Term[] The original and the translation.
	 */
	protected function make_term_pair() {
		$original    = get_term( self::factory()->category->create(), 'category' );
		$translation = get_term( self::factory()->category->create(), 'category' );

		$this->original_ids[ $original->term_taxonomy_id ]    = $original->term_taxonomy_id;
		$this->original_ids[ $translation->term_taxonomy_id ] = $original->term_taxonomy_id;
		$this->originals[ $original->term_taxonomy_id ]       = 'en';

		return array( $original, $translation );
	}

	/**
	 * Get the lock of a post.
	 *
	 * @param int      $post_id   The post ID.
	 * @param string[] $meta_keys The meta keys.
	 *
	 * @return array|null
	 */
	protected function post_lock( $post_id, $meta_keys = array( Global_Transformations::META_FEATURED_IMAGE_KEY ) ) {
		return $this->wpml->transformations_lock( null, 'post', $post_id, 'post', $meta_keys );
	}

	/**
	 * Get the lock of a term.
	 *
	 * @param int $term_id The term ID.
	 *
	 * @return array|null
	 */
	protected function term_lock( $term_id ) {
		return $this->wpml->transformations_lock( null, 'term', $term_id, 'category', array( 'cloudinary_transformations_image_freeform', 'cloudinary_transformations_video_freeform' ) );
	}

	/**
	 * An original post is editable.
	 *
	 * @return void
	 */
	public function test_original_post_is_not_locked() {
		list( $original ) = $this->make_post_pair();

		$this->assertNull( $this->post_lock( $original ) );
	}

	/**
	 * A translated post is locked, with a link to the original and its language.
	 *
	 * @return void
	 */
	public function test_translated_post_is_locked() {
		list( $original, $translation ) = $this->make_post_pair();
		add_filter(
			'wpml_get_user_admin_language',
			static function () {
				return 'de';
			}
		);
		add_filter(
			'wpml_translated_language_name',
			static function ( $name, $code, $display_code ) {
				// The name is given in the admin language, not in the language of the edited content.
				return 'en' === $code && 'de' === $display_code ? 'English' : 'Other';
			},
			10,
			3
		);

		$lock = $this->post_lock( $translation );

		$this->assertIsArray( $lock );
		$this->assertSame( 'English', $lock['language'] );
		$this->assertStringContainsString( 'post=' . $original, $lock['url'] );
	}

	/**
	 * The language code is used when WPML doesn't give a language name.
	 *
	 * @return void
	 */
	public function test_lock_falls_back_to_language_code() {
		list( , $translation ) = $this->make_post_pair();

		$this->assertSame( 'en', $this->post_lock( $translation )['language'] );
	}

	/**
	 * A post without WPML language details is editable.
	 *
	 * @return void
	 */
	public function test_post_without_language_details_is_not_locked() {
		$this->assertNull( $this->post_lock( self::factory()->post->create() ) );
	}

	/**
	 * An original term is editable.
	 *
	 * @return void
	 */
	public function test_original_term_is_not_locked() {
		list( $original ) = $this->make_term_pair();

		$this->assertNull( $this->term_lock( $original->term_id ) );
	}

	/**
	 * A translated term is locked. WPML identifies it by term taxonomy ID, and the link uses the
	 * term ID of the original.
	 *
	 * @return void
	 */
	public function test_translated_term_is_locked() {
		list( $original, $translation ) = $this->make_term_pair();
		$element_types                  = array();
		add_filter(
			'wpml_original_element_id',
			static function ( $value, $element_id, $element_type ) use ( &$element_types ) {
				$element_types[] = $element_type;

				return $value;
			},
			20,
			3
		);

		$lock = $this->term_lock( $translation->term_id );

		$this->assertIsArray( $lock );
		$this->assertStringContainsString( 'tag_ID=' . $original->term_id, $lock['url'] );
		$this->assertSame( array( 'tax_category' ), $element_types );
	}

	/**
	 * A new post translation is locked from the trid and source_lang query args.
	 *
	 * @return void
	 */
	public function test_new_post_translation_is_locked_from_query_args() {
		$original               = self::factory()->post->create();
		$new                    = self::factory()->post->create();
		$this->groups[7]        = array(
			'en' => (object) array(
				'element_id'    => $original,
				'language_code' => 'en',
				'original'      => '1',
			),
		);
		$_GET['trid']           = '7';
		$_GET['source_lang']    = 'en';

		$lock = $this->post_lock( $new );

		$this->assertIsArray( $lock );
		$this->assertStringContainsString( 'post=' . $original, $lock['url'] );
		$this->assertSame( 'en', $lock['language'] );
	}

	/**
	 * A new post translation saved by the block editor is locked from the trid query arg alone.
	 *
	 * @return void
	 */
	public function test_new_post_translation_is_locked_from_trid_query_arg() {
		$original        = self::factory()->post->create();
		$new             = self::factory()->post->create();
		$this->groups[6] = array(
			'en' => (object) array(
				'element_id'    => $original,
				'language_code' => 'en',
				'original'      => '1',
			),
		);
		$_GET['trid']    = '6';

		$lock = $this->post_lock( $new );

		$this->assertIsArray( $lock );
		$this->assertStringContainsString( 'post=' . $original, $lock['url'] );
	}

	/**
	 * A new term translation is locked from the add-translation query args, before the term exists.
	 *
	 * @return void
	 */
	public function test_new_term_translation_is_locked_from_query_args() {
		$original            = get_term( self::factory()->category->create(), 'category' );
		$this->groups[8]     = array(
			'en' => (object) array(
				'element_id'    => $original->term_taxonomy_id,
				'language_code' => 'en',
				'original'      => '1',
			),
		);
		$_GET['trid']        = '8';
		$_GET['source_lang'] = 'en';

		$lock = $this->term_lock( 0 );

		$this->assertIsArray( $lock );
		$this->assertStringContainsString( 'tag_ID=' . $original->term_id, $lock['url'] );
	}

	/**
	 * A new term translation is locked from the icl_translation_of field of the add term form.
	 *
	 * @return void
	 */
	public function test_new_term_translation_is_locked_from_translation_of() {
		$original                   = get_term( self::factory()->category->create(), 'category' );
		$new                        = get_term( self::factory()->category->create(), 'category' );
		$this->groups[9]            = array(
			'en' => (object) array(
				'element_id'    => $original->term_taxonomy_id,
				'language_code' => 'en',
				'original'      => '1',
			),
		);
		$_POST['icl_translation_of'] = (string) $original->term_taxonomy_id;

		$lock = $this->term_lock( $new->term_id );

		$this->assertIsArray( $lock );
		$this->assertStringContainsString( 'tag_ID=' . $original->term_id, $lock['url'] );
	}

	/**
	 * A new term translation is locked from the icl_trid field of the add term form.
	 *
	 * @return void
	 */
	public function test_new_term_translation_is_locked_from_trid_field() {
		$original          = get_term( self::factory()->category->create(), 'category' );
		$this->groups[10]  = array(
			'en' => (object) array(
				'element_id'    => $original->term_taxonomy_id,
				'language_code' => 'en',
				'original'      => '1',
			),
		);
		$_POST['icl_trid'] = '10';

		$this->assertIsArray( $this->term_lock( 0 ) );
	}

	/**
	 * A new original term (add term form without a translation group) is editable.
	 *
	 * @return void
	 */
	public function test_new_original_term_is_not_locked() {
		$_POST['icl_translation_of'] = 'none';

		$this->assertNull( $this->term_lock( 0 ) );
	}

	/**
	 * The fields are editable when WPML copies them only once.
	 *
	 * @return void
	 */
	public function test_copy_once_is_not_locked() {
		list( , $translation ) = $this->make_post_pair();
		$this->modes['custom_fields_translation'][ Global_Transformations::META_FEATURED_IMAGE_KEY ] = 3;

		$this->assertNull( $this->post_lock( $translation ) );
	}

	/**
	 * A group is locked when one of its fields is copied.
	 *
	 * @return void
	 */
	public function test_group_is_locked_when_one_field_is_copied() {
		list( , $translation ) = $this->make_post_pair();
		$this->modes['custom_fields_translation']['cloudinary_transformations_terms'] = 3;

		$this->assertIsArray( $this->post_lock( $translation, Global_Transformations::get_terms_order_meta_keys() ) );
	}

	/**
	 * Term fields follow the term field modes.
	 *
	 * @return void
	 */
	public function test_term_copy_once_is_not_locked() {
		list( , $translation ) = $this->make_term_pair();
		$this->modes['custom_term_fields_translation'] = array(
			'cloudinary_transformations_image_freeform' => 3,
			'cloudinary_transformations_video_freeform' => 2,
		);

		$this->assertNull( $this->term_lock( $translation->term_id ) );
	}

	/**
	 * The opt-out filter unlocks a translation.
	 *
	 * @return void
	 */
	public function test_opt_out_filter_unlocks() {
		list( , $translation ) = $this->make_post_pair();
		add_filter( 'cloudinary_wpml_lock_transformations', '__return_false' );

		$this->assertNull( $this->post_lock( $translation ) );
	}

	/**
	 * A lock from another integration is kept.
	 *
	 * @return void
	 */
	public function test_existing_lock_is_kept() {
		$lock = array(
			'url'      => 'https://example.org',
			'language' => 'Other',
		);

		$this->assertSame( $lock, $this->wpml->transformations_lock( $lock, 'post', self::factory()->post->create(), 'post', array() ) );
	}
}
