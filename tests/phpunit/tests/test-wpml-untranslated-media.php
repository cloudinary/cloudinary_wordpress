<?php
/**
 * Tests for the delivery of WPML attachments without a translation in the current language.
 *
 * When WPML doesn't create translated attachments (e.g. "make new media available in all
 * languages" is off), translated posts keep the original attachment. On those pages, the image
 * must still be delivered from Cloudinary, with the original attachment's relation.
 *
 * WPML isn't installed in the test environment, so its filters are stubbed, and its translations
 * table is created with the columns the media context query uses. The relation lookup refers to
 * the same table more than once, which MySQL doesn't allow for temporary tables, so both tables
 * are real tables for this test class. Their rows are still rolled back after each test.
 *
 * @package Cloudinary
 */

use Cloudinary\Integrations\WPML;
use Cloudinary\Relate;
use Cloudinary\Relate\Relationship;
use Cloudinary\Sync;
use Cloudinary\Utils;

/**
 * Covers WPML::contextualized_post_id(), WPML::add_wpml_context(), WPML::filter_media_context_query()
 * and their use in the delivery.
 */
class Test_WPML_Untranslated_Media extends WP_UnitTestCase {

	/**
	 * The integration under test.
	 *
	 * @var WPML
	 */
	protected $wpml;

	/**
	 * The current WPML language.
	 *
	 * @var string
	 */
	protected $language = 'en';

	/**
	 * The WPML language details, as element ID => [ trid, language code, source language code ].
	 *
	 * @var array
	 */
	protected $elements = array();

	/**
	 * The calls to the wpml_object_id filter.
	 *
	 * @var int
	 */
	protected $object_id_calls = 0;

	/**
	 * The tables created by this test class, to drop afterwards.
	 *
	 * @var string[]
	 */
	protected static $created_tables = array();

	/**
	 * Create the relationship and WPML translations tables.
	 *
	 * @return void
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		global $wpdb;
		$relations    = Utils::get_relationship_table();
		$translations = $wpdb->prefix . 'icl_translations';

		// Other tests create the relationship table as a temporary table, which would hide the real one.
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$relations}" ); // phpcs:ignore WordPress.DB

		// The plugin may have installed the real tables already; those are kept.
		self::$created_tables = array();
		foreach ( array( $relations, $translations ) as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { // phpcs:ignore WordPress.DB
				self::$created_tables[] = $table;
			}
		}

		// Lowercase, so the test suite doesn't turn them into temporary tables.
		$wpdb->query( str_replace( 'CREATE TABLE', 'create table if not exists', Utils::get_table_sql() ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( // phpcs:ignore WordPress.DB
			"create table if not exists {$translations} (
				translation_id bigint(20) NOT NULL AUTO_INCREMENT,
				element_type varchar(60) NOT NULL DEFAULT 'post_post',
				element_id bigint(20) DEFAULT NULL,
				trid bigint(20) NOT NULL,
				language_code varchar(7) NOT NULL,
				source_language_code varchar(7) DEFAULT NULL,
				PRIMARY KEY (translation_id),
				UNIQUE KEY el_type_id (element_type, element_id),
				UNIQUE KEY trid_lang (trid, language_code)
			) ENGINE=InnoDB"
		);
	}

	/**
	 * Drop the tables this test class created.
	 *
	 * @return void
	 */
	public static function tear_down_after_class() {
		global $wpdb;
		foreach ( self::$created_tables as $table ) {
			$wpdb->query( "drop table if exists {$table}" ); // phpcs:ignore WordPress.DB
		}

		parent::tear_down_after_class();
	}

	/**
	 * Set up the WPML stubs and hooks.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->language        = 'en';
		$this->elements        = array();
		$this->object_id_calls = 0;

		// WPML isn't active, so the constructor doesn't register any hook.
		$this->wpml = new WPML( \Cloudinary\get_plugin_instance() );
		add_filter( 'cloudinary_media_context', array( $this->wpml, 'add_wpml_context' ), 10, 2 );
		add_filter( 'cloudinary_media_own_context', array( $this->wpml, 'own_media_context' ), 10, 2 );
		add_filter( 'cloudinary_media_context_query', array( $this->wpml, 'filter_media_context_query' ) );
		add_filter( 'cloudinary_media_context_things', array( $this->wpml, 'filter_media_context_things' ) );
		add_filter( 'cloudinary_contextualized_post_id', array( $this->wpml, 'contextualized_post_id' ) );

		add_filter(
			'wpml_current_language',
			function () {
				return $this->language;
			}
		);
		add_filter( 'wpml_object_id', array( $this, 'object_id' ), 10, 4 );
		add_filter(
			'wpml_element_language_code',
			function ( $language, $args ) {
				return isset( $this->elements[ $args['element_id'] ] ) ? $this->elements[ $args['element_id'] ][1] : null;
			},
			10,
			2
		);
	}

	/**
	 * Stub of WPML's wpml_object_id filter, for attachments.
	 *
	 * @param int         $element_id                 The element ID.
	 * @param string      $element_type               The element type.
	 * @param bool        $return_original_if_missing Whether to return the element itself when there is no translation.
	 * @param string|null $language                   The language, the current language by default.
	 *
	 * @return int|null
	 */
	public function object_id( $element_id, $element_type, $return_original_if_missing = false, $language = null ) {
		++$this->object_id_calls;
		$language = $language ? $language : $this->language;

		if ( isset( $this->elements[ $element_id ] ) ) {
			foreach ( $this->elements as $id => $element ) {
				if ( $element[0] === $this->elements[ $element_id ][0] && $element[1] === $language ) {
					return $id;
				}
			}
		}

		return $return_original_if_missing ? (int) $element_id : null;
	}

	/**
	 * Create an attachment with a public ID.
	 *
	 * @return int
	 */
	protected function create_attachment() {
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->get_media()->update_post_meta( $attachment_id, Sync::META_KEYS['public_id'], 'canola-' . $attachment_id );

		return $attachment_id;
	}

	/**
	 * Register the WPML language details of an attachment.
	 *
	 * @param int         $attachment_id   The attachment ID.
	 * @param int         $trid            The translation group ID.
	 * @param string      $language        The language code.
	 * @param string|null $source_language The language of the original, null for the original.
	 *
	 * @return void
	 */
	protected function set_language( $attachment_id, $trid, $language, $source_language = null ) {
		global $wpdb;

		$this->elements[ $attachment_id ] = array( $trid, $language, $source_language );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'icl_translations',
			array(
				'element_type'         => 'post_attachment',
				'element_id'           => $attachment_id,
				'trid'                 => $trid,
				'language_code'        => $language,
				'source_language_code' => $source_language,
			)
		);
	}

	/**
	 * Add a relation row.
	 *
	 * @param int    $attachment_id   The attachment ID.
	 * @param string $sized_url       The sized URL.
	 * @param string $media_context   The media context.
	 * @param string $transformations The transformations.
	 * @param string $text_overlay    The text overlay.
	 *
	 * @return void
	 */
	protected function add_relation( $attachment_id, $sized_url, $media_context, $transformations = null, $text_overlay = null ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			Utils::get_relationship_table(),
			array(
				'post_id'         => $attachment_id,
				'public_id'       => 'canola-' . $attachment_id,
				'sized_url'       => $sized_url,
				'media_context'   => $media_context,
				'sync_type'       => 'media',
				'post_state'      => 'inherit',
				'transformations' => $transformations,
				'text_overlay'    => $text_overlay,
				'url_hash'        => md5( $sized_url ),
				'public_hash'     => md5( 'canola-' . $attachment_id ),
			)
		);
	}

	/**
	 * Get the relation rows of an attachment.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return array
	 */
	protected function get_rows( $attachment_id ) {
		global $wpdb;
		$table = Utils::get_relationship_table();

		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $attachment_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Look up the relations of URLs, as the delivery does, and return them as [ post ID, media context ] pairs.
	 *
	 * @param array $urls The sized URLs.
	 *
	 * @return array
	 */
	protected function query_relations( array $urls ) {
		wp_cache_flush();
		$relations = array();
		foreach ( Utils::query_relations( array(), $urls ) as $relation ) {
			$relations[] = array( (int) $relation['post_id'], $relation['media_context'] );
		}
		sort( $relations );

		return $relations;
	}

	/**
	 * Get the Media component.
	 *
	 * @return \Cloudinary\Media
	 */
	protected function get_media() {
		return \Cloudinary\get_plugin_instance()->get_component( 'media' );
	}

	/**
	 * Build a Delivery instance wired to the plugin's Media component and a stubbed Sync.
	 *
	 * @param Test_WPML_Untranslated_Media_Sync $sync The sync stub.
	 *
	 * @return Test_WPML_Untranslated_Media_Delivery
	 */
	protected function get_delivery( $sync ) {
		$delivery = new Test_WPML_Untranslated_Media_Delivery( \Cloudinary\get_plugin_instance() );
		$delivery->set_components( $this->get_media(), $sync );

		return $delivery;
	}

	/**
	 * Get the sized URL of an attachment, as stored in its relation.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return string
	 */
	protected function get_sized_url( $attachment_id ) {
		return Utils::get_path_from_url( wp_get_attachment_url( $attachment_id ), true );
	}

	/**
	 * Without a translation in the current language, the attachment itself is delivered.
	 *
	 * @return void
	 */
	public function test_contextualized_post_id_falls_back_to_the_original() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->language = 'fr';

		$this->assertSame( $original_id, $this->wpml->contextualized_post_id( $original_id ) );
	}

	/**
	 * With a translation in the current language, the translation is delivered.
	 *
	 * @return void
	 */
	public function test_contextualized_post_id_returns_the_translation() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$this->language = 'fr';

		$this->assertSame( $translation_id, $this->wpml->contextualized_post_id( $original_id ) );
	}

	/**
	 * Other post types are left as they are, without asking WPML.
	 *
	 * @return void
	 */
	public function test_contextualized_post_id_leaves_other_post_types() {
		$post_id = self::factory()->post->create();

		$this->assertSame( $post_id, $this->wpml->contextualized_post_id( $post_id ) );
		$this->assertSame( 0, $this->object_id_calls );
	}

	/**
	 * An attachment translated in the current language, or in it, has the current language as context.
	 *
	 * @return void
	 */
	public function test_media_context_is_the_current_language_for_a_translated_attachment() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );

		$this->assertSame( 'en', Utils::get_media_context( $original_id ) );
		$this->language = 'fr';
		$this->assertSame( 'fr', Utils::get_media_context( $original_id ) );
		$this->assertSame( 'fr', Utils::get_media_context( $translation_id ) );
	}

	/**
	 * An attachment without a translation in the current language keeps its own language as context.
	 *
	 * @return void
	 */
	public function test_media_context_is_the_own_language_for_an_untranslated_attachment() {
		$original_id = $this->create_attachment();
		// The original isn't always in the default language.
		$this->set_language( $original_id, 1, 'de' );
		$this->language = 'fr';

		$this->assertSame( 'de', Utils::get_media_context( $original_id ) );
		// The context of the lookups stays the current language.
		$this->assertSame( 'fr', Utils::get_media_context() );
	}

	/**
	 * Without a single current language, or without WPML language details, the context doesn't change.
	 *
	 * @return void
	 */
	public function test_media_context_unchanged_without_language_details() {
		$original_id = $this->create_attachment();
		$unknown_id  = $this->create_attachment();
		$post_id     = self::factory()->post->create();
		$this->set_language( $original_id, 1, 'en' );

		$this->language = 'all';
		$this->assertSame( 'all', Utils::get_media_context( $original_id ) );

		$this->language = 'fr';
		$this->assertSame( 'fr', Utils::get_media_context( $unknown_id ) );
		$this->assertSame( 'default', Utils::get_media_context( $post_id ) );
	}

	/**
	 * On a page in another language, the relation of an untranslated attachment is found, with
	 * its transformations.
	 *
	 * @return void
	 */
	public function test_lookup_finds_the_relation_of_an_untranslated_attachment() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->add_relation( $original_id, 'original.jpg', 'en', 'e_sepia' );
		$this->language = 'fr';

		$this->assertSame( array( array( $original_id, 'en' ) ), $this->query_relations( array( 'original.jpg' ) ) );
		$this->assertSame( 'e_sepia', Relationship::get_relationship( $original_id )->transformations );
		$this->assertSame( 'e_sepia', Relate::get_transformations( $original_id, true ) );
	}

	/**
	 * When the attachment has a translation in the current language, the original's relation isn't
	 * used, even if the translation has no relation yet.
	 *
	 * @return void
	 */
	public function test_lookup_skips_the_original_of_a_translated_attachment() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$this->add_relation( $original_id, 'shared.jpg', 'en' );
		$this->language = 'fr';

		$this->assertSame( array(), $this->query_relations( array( 'shared.jpg' ) ) );

		$this->add_relation( $translation_id, 'shared.jpg', 'fr' );

		$this->assertSame( array( array( $translation_id, 'fr' ) ), $this->query_relations( array( 'shared.jpg' ) ) );
	}

	/**
	 * A relation in the current language always wins over the relation of an untranslated attachment.
	 *
	 * @return void
	 */
	public function test_lookup_prefers_the_relation_of_the_current_language() {
		$original_id = $this->create_attachment();
		$other_id    = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $other_id, 2, 'fr' );
		// E.g. a relation created in the French admin before this fix, or another attachment with the same file.
		$this->add_relation( $other_id, 'shared.jpg', 'fr' );
		$this->add_relation( $original_id, 'shared.jpg', 'en' );
		$this->language = 'fr';

		$this->assertSame( array( array( $other_id, 'fr' ) ), $this->query_relations( array( 'shared.jpg' ) ) );
	}

	/**
	 * When untranslated attachments of a group share a file, the original's relation is used.
	 *
	 * @return void
	 */
	public function test_lookup_prefers_the_original_in_an_untranslated_language() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$this->add_relation( $translation_id, 'shared.jpg', 'fr' );
		$this->add_relation( $original_id, 'shared.jpg', 'en' );
		// A translation with a file of its own.
		$this->add_relation( $translation_id, 'translated.jpg', 'fr' );
		$this->language = 'de';

		$this->assertSame(
			array(
				array( $original_id, 'en' ),
				array( $translation_id, 'fr' ),
			),
			$this->query_relations( array( 'shared.jpg', 'translated.jpg' ) )
		);
	}

	/**
	 * Without a single current language, only the relations of the context are found, as before.
	 *
	 * @return void
	 */
	public function test_lookup_unchanged_without_a_single_language() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->add_relation( $original_id, 'original.jpg', 'en' );
		$this->language = 'all';

		$this->assertSame( 'media_context IN ( %s, %s )', $this->wpml->filter_media_context_query() );
		$this->assertSame( array(), $this->query_relations( array( 'original.jpg' ) ) );
	}

	/**
	 * Delivering an untranslated attachment on a page in another language keeps its single relation
	 * and its transformations, and queues it for sync like any other unknown URL.
	 *
	 * @return void
	 */
	public function test_delivery_of_an_untranslated_attachment_keeps_its_relation() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$sync     = new Test_WPML_Untranslated_Media_Sync();
		$delivery = $this->get_delivery( $sync );

		// Delivered first in its own language.
		$delivery->create_delivery( $original_id );
		Relationship::get_relationship( $original_id )->transformations = 'e_sepia';
		Relationship::get_relationship( $original_id )->do_save();

		$this->language     = 'fr';
		$delivery->unknown  = array( Utils::clean_url( wp_get_attachment_url( $original_id ) ) );
		$delivery->find_attachment_size_urls();
		Relationship::get_relationship( $original_id )->do_save();

		$rows = $this->get_rows( $original_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'en', $rows[0]['media_context'] );
		$this->assertSame( 'e_sepia', $rows[0]['transformations'] );
		$this->assertSame( 'canola-' . $original_id, $rows[0]['public_id'] );
		$this->assertSame( $this->get_sized_url( $original_id ), $rows[0]['sized_url'] );
		$this->assertSame( array( $original_id ), $sync->synced );

		$this->assertSame( array( array( $original_id, 'en' ) ), $this->query_relations( array( $this->get_sized_url( $original_id ) ) ) );
	}

	/**
	 * Without a translation, the attachment isn't skipped on a page in another language any more.
	 *
	 * @return void
	 */
	public function test_delivery_of_an_untranslated_attachment_without_a_relation() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->language = 'fr';
		$sync           = new Test_WPML_Untranslated_Media_Sync();
		$delivery       = $this->get_delivery( $sync );

		$delivery->unknown = array( Utils::clean_url( wp_get_attachment_url( $original_id ) ) );
		$delivery->find_attachment_size_urls();

		$rows = $this->get_rows( $original_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'en', $rows[0]['media_context'] );
		$this->assertSame( array( $original_id ), $sync->synced );
	}

	/**
	 * The relations stored in an older context, for the older context tests: [ 'default' ] for a
	 * relation from before WPML, [ 'fr' ] for a relation created by a request in French.
	 *
	 * @return array
	 */
	public function data_older_contexts() {
		return array(
			'default' => array( 'default' ),
			'fr'      => array( 'fr' ),
		);
	}

	/**
	 * The older contexts, each delivered on a page in another language and in the attachment's own language.
	 *
	 * @return array
	 */
	public function data_older_contexts_and_pages() {
		return array(
			'default on fr' => array( 'default', 'fr' ),
			'fr on fr'      => array( 'fr', 'fr' ),
			'default on en' => array( 'default', 'en' ),
			'fr on en'      => array( 'fr', 'en' ),
		);
	}

	/**
	 * An untranslated attachment whose only relation is in an older context keeps its
	 * transformations and overlays in the languages without a translation.
	 *
	 * @dataProvider data_older_contexts
	 *
	 * @param string $context The context of the relation.
	 *
	 * @return void
	 */
	public function test_older_relation_keeps_its_transformations( $context ) {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$overlay = wp_json_encode( array( 'transformation' => 'l_text:Arial_20:Hello/fl_layer_apply' ) );
		$this->add_relation( $original_id, 'original.jpg', $context, 'e_sepia', $overlay );
		$this->language = 'fr';

		$this->assertSame( 'e_sepia/l_text:Arial_20:Hello/fl_layer_apply', Relate::get_transformations( $original_id, true ) );

		// The same relation in another language without a translation, and in its own language.
		foreach ( array( 'de', 'en' ) as $language ) {
			wp_cache_flush();
			$this->language = $language;
			$relationship   = new Relationship( $original_id );
			$this->assertSame( 'e_sepia', $relationship->transformations, $language );
			$this->assertSame( $overlay, $relationship->text_overlay, $language );
		}
	}

	/**
	 * Delivering an untranslated attachment whose only relation is in an older context replaces
	 * it with a relation in its own language, with the transformations, overlays and public ID, and a
	 * later edit is used in every language.
	 *
	 * @dataProvider data_older_contexts_and_pages
	 *
	 * @param string $context  The context of the relation.
	 * @param string $language The language of the page that delivers the attachment.
	 *
	 * @return void
	 */
	public function test_delivery_of_an_older_relation( $context, $language ) {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$sized_url = $this->get_sized_url( $original_id );
		$overlay   = wp_json_encode( array( 'transformation' => 'l_text:Arial_20:Hello/fl_layer_apply' ) );
		$this->add_relation( $original_id, $sized_url, $context, 'e_sepia', $overlay );
		$this->language = $language;

		$this->get_delivery( new Test_WPML_Untranslated_Media_Sync() )->create_delivery( $original_id );
		Relationship::get_relationship( $original_id )->do_save();

		$rows = array_column( $this->get_rows( $original_id ), null, 'media_context' );
		$this->assertSame( array( 'en' ), array_keys( $rows ) );
		$this->assertSame( 'e_sepia', $rows['en']['transformations'] );
		$this->assertSame( $overlay, $rows['en']['text_overlay'] );
		$this->assertSame( 'canola-' . $original_id, $rows['en']['public_id'] );
		$this->assertSame( 'inherit', $rows['en']['post_state'] );

		// The asset edit page saves the transformations of the relation it gets.
		wp_cache_flush();
		$relationship                  = Relationship::get_relationship( $original_id );
		$relationship->transformations = 'e_grayscale';
		$relationship->do_save();

		foreach ( array( 'fr', 'en' ) as $page ) {
			wp_cache_flush();
			$this->language = $page;
			$this->assertSame( 'e_grayscale', ( new Relationship( $original_id ) )->transformations, $page );
		}

		foreach ( array( 'fr', 'en', 'de' ) as $page ) {
			$this->language = $page;
			$this->assertSame( array( array( $original_id, 'en' ) ), $this->query_relations( array( $sized_url ) ), $page );
		}
	}

	/**
	 * The orders of the requests, with a cold cache before each request or a cache shared by the requests.
	 *
	 * @return array
	 */
	public function data_request_orders() {
		return array(
			'en then fr, cold cache'   => array( array( 'en', 'fr' ), true ),
			'fr then en, cold cache'   => array( array( 'fr', 'en' ), true ),
			'en then fr, shared cache' => array( array( 'en', 'fr' ), false ),
			'fr then en, shared cache' => array( array( 'fr', 'en' ), false ),
		);
	}

	/**
	 * The relation of an untranslated attachment doesn't depend on the language of the request, as
	 * the relationship is cached by post and context only.
	 *
	 * @dataProvider data_request_orders
	 *
	 * @param string[] $languages The languages of the requests, in order.
	 * @param bool     $cold      Whether the cache is flushed before each request.
	 *
	 * @return void
	 */
	public function test_relation_of_an_untranslated_attachment_is_the_same_in_every_language( $languages, $cold ) {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->add_relation( $original_id, 'original.jpg', 'fr', 'e_sepia' );
		$relation_id = $this->get_rows( $original_id )[0]['id'];

		wp_cache_flush();
		foreach ( $languages as $language ) {
			if ( $cold ) {
				wp_cache_flush();
			}
			$this->language = $language;
			$data           = ( new Relationship( $original_id ) )->get_data();

			$this->assertSame( 'en', Utils::get_media_context( $original_id ), $language );
			$this->assertSame( $relation_id, isset( $data['id'] ) ? $data['id'] : null, $language );
		}
	}

	/**
	 * An attachment with a translation in the current language has the current language as
	 * context: its relation in its own language isn't returned, and isn't moved to the current language.
	 *
	 * @return void
	 */
	public function test_relation_of_a_translated_attachment_stays_in_its_language() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$this->add_relation( $original_id, 'shared.jpg', 'en', 'e_sepia' );
		$this->language = 'fr';

		$this->assertSame( 'fr', Utils::get_media_context( $original_id ) );
		$this->assertNull( ( new Relationship( $original_id ) )->get_data() );

		\Cloudinary\Delivery::update_size_relations_public_id( $original_id, 'canola-' . $original_id );
		Relationship::get_relationship( $original_id )->do_save();

		$rows = $this->get_rows( $original_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'en', $rows[0]['media_context'] );
		$this->assertSame( 'e_sepia', $rows[0]['transformations'] );
	}

	/**
	 * Saving the relation of an attachment outside its own context, e.g. an older French relation
	 * of an attachment translated in French, keeps its other relations, as before.
	 *
	 * @return void
	 */
	public function test_saving_outside_the_own_context_keeps_the_other_relations() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$this->add_relation( $original_id, 'shared.jpg', 'en', 'e_sepia' );
		$this->add_relation( $original_id, 'shared.jpg', 'fr', 'e_grayscale' );
		$this->language = 'fr';

		$relationship                  = new Relationship( $original_id );
		$relationship->transformations = 'e_blur';
		$relationship->do_save();

		$rows = array_column( $this->get_rows( $original_id ), 'transformations', 'media_context' );
		$this->assertSame(
			array(
				'en' => 'e_sepia',
				'fr' => 'e_blur',
			),
			$rows
		);
	}

	/**
	 * The languages of the unsync request.
	 *
	 * @return array
	 */
	public function data_unsync_languages() {
		return array(
			'en' => array( 'en' ),
			'fr' => array( 'fr' ),
		);
	}

	/**
	 * After an unsync of an untranslated attachment that has relations in its own language and in an
	 * older context, no language delivers it from Cloudinary any more.
	 *
	 * @dataProvider data_unsync_languages
	 *
	 * @param string $language The language of the unsync request.
	 *
	 * @return void
	 */
	public function test_unsync_disables_the_attachment_in_every_language( $language ) {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$sized_url = $this->get_sized_url( $original_id );
		$this->add_relation( $original_id, $sized_url, 'en', 'e_sepia' );
		$this->add_relation( $original_id, $sized_url, 'fr', 'e_sepia' );
		$this->language = $language;

		$this->get_delivery( new Test_WPML_Untranslated_Media_Sync() )->unsync_size_relationship( $original_id );
		Relationship::get_relationship( $original_id )->do_save();

		foreach ( array( 'en', 'fr', 'de' ) as $page ) {
			$this->language = $page;
			wp_cache_flush();
			$relations = Utils::query_relations( array(), array( $sized_url ) );

			$this->assertNotEmpty( $relations, $page );
			foreach ( $relations as $relation ) {
				$this->assertEmpty( $relation['public_id'], $page );
				$this->assertSame( 'disable', $relation['post_state'], $page );
			}
		}
	}

	/**
	 * The cleanup of an attachment flushes the caches, including the delivery lookups, only after the
	 * other relationship saves, as their pending changes are only in the cache until then.
	 *
	 * @return void
	 */
	public function test_pending_changes_survive_the_cleanup_of_another_attachment() {
		$first_id  = $this->create_attachment();
		$second_id = $this->create_attachment();
		$this->set_language( $first_id, 1, 'en' );
		$this->set_language( $second_id, 2, 'en' );
		$this->add_relation( $first_id, 'first.jpg', 'en', 'e_sepia' );
		$this->add_relation( $first_id, 'first.jpg', 'fr', 'e_sepia' );
		$this->add_relation( $second_id, 'second.jpg', 'en', 'e_sepia' );
		$this->language = 'en';

		// Only the relationship callbacks run on shutdown, with the real cache flush handler.
		remove_all_actions( 'shutdown' );
		remove_all_actions( 'cloudinary_flush_cache' );
		add_action( 'cloudinary_flush_cache', array( $this->get_delivery( new Test_WPML_Untranslated_Media_Sync() ), 'do_clear_cache' ) );

		$first                  = Relationship::get_relationship( $first_id );
		$first->transformations = 'e_grayscale';
		$first->save();
		$second                  = Relationship::get_relationship( $second_id );
		$second->transformations = 'e_blur';
		$second->save();
		wp_cache_add( 'lookup', array( 'deleted relation' ), 'cld_delivery' );

		do_action( 'shutdown' );

		$this->assertSame( array( 'en' => 'e_grayscale' ), array_column( $this->get_rows( $first_id ), 'transformations', 'media_context' ) );
		$this->assertSame( array( 'en' => 'e_blur' ), array_column( $this->get_rows( $second_id ), 'transformations', 'media_context' ) );
		$this->assertFalse( wp_cache_get( 'lookup', 'cld_delivery' ) );
		$this->assertFalse( has_action( 'shutdown', array( Relationship::class, 'flush_cache_after_saves' ) ) );
	}

	/**
	 * The insert orders of a relation in the own language and an older relation.
	 *
	 * @return array
	 */
	public function data_insert_orders() {
		return array(
			'own first'   => array( array( 'en', 'fr' ) ),
			'older first' => array( array( 'fr', 'en' ) ),
		);
	}

	/**
	 * Preloading the relations of an attachment in its own context selects the relation get_data()
	 * selects, whatever the order of the relations.
	 *
	 * @dataProvider data_insert_orders
	 *
	 * @param string[] $contexts The contexts of the relations, in insert order.
	 *
	 * @return void
	 */
	public function test_preload_selects_the_relation_of_the_own_context( $contexts ) {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		foreach ( $contexts as $context ) {
			$this->add_relation( $original_id, 'original.jpg', $context, 'e_' . $context );
		}

		foreach ( array( 'en', 'fr' ) as $language ) {
			wp_cache_flush();
			$this->language = $language;
			Relationship::preload( array( $original_id ) );

			$this->assertSame( 'en', ( new Relationship( $original_id ) )->media_context, $language );
		}
	}

	/**
	 * An older relation in the cache, e.g. from a previous version of the plugin, doesn't make the
	 * cleanup delete the relation of the own context.
	 *
	 * @return void
	 */
	public function test_cleanup_keeps_the_own_relation_when_an_older_one_is_cached() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->add_relation( $original_id, 'original.jpg', 'en', 'e_sepia' );
		$this->add_relation( $original_id, 'original.jpg', 'fr', 'e_grayscale' );
		$rows = array_column( $this->get_rows( $original_id ), null, 'media_context' );
		$this->language = 'en';

		Relationship::set_cache( $original_id, 'en', $rows['fr'] );
		$relationship                  = new Relationship( $original_id );
		$relationship->transformations = 'e_blur';
		$relationship->do_save();

		// The change went to the cached relation, which isn't used; the relation of the own context stays.
		$this->assertSame(
			array(
				'en' => 'e_sepia',
				'fr' => 'e_blur',
			),
			array_column( $this->get_rows( $original_id ), 'transformations', 'media_context' )
		);
		// The next request reads the relation of the own context.
		$this->assertSame( 'en', ( new Relationship( $original_id ) )->media_context );
	}

	/**
	 * Replacing an older relation of an attachment doesn't change the relations of a translation
	 * that shares the file.
	 *
	 * @return void
	 */
	public function test_delivery_keeps_the_relations_of_a_translation() {
		$original_id    = $this->create_attachment();
		$translation_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $translation_id, 1, 'fr', 'en' );
		$sized_url = $this->get_sized_url( $original_id );
		$this->add_relation( $original_id, $sized_url, 'default', 'e_sepia' );
		$this->add_relation( $translation_id, $sized_url, 'fr', 'e_grayscale' );
		$this->add_relation( $translation_id, 'translated.jpg', 'default', 'e_blur' );
		$translation_rows = $this->get_rows( $translation_id );
		$this->language   = 'en';

		$this->get_delivery( new Test_WPML_Untranslated_Media_Sync() )->create_delivery( $original_id );
		Relationship::get_relationship( $original_id )->do_save();

		$this->assertSame( array( 'en' ), array_column( $this->get_rows( $original_id ), 'media_context' ) );
		$this->assertSame( $translation_rows, $this->get_rows( $translation_id ) );
	}

	/**
	 * Without WPML, a relation in another context isn't found or deleted, as before.
	 *
	 * @return void
	 */
	public function test_without_wpml_a_relation_in_another_context_is_not_found() {
		remove_all_filters( 'cloudinary_media_context' );
		remove_all_filters( 'cloudinary_media_own_context' );
		remove_all_filters( 'cloudinary_media_context_things' );
		remove_all_filters( 'cloudinary_media_context_query' );
		remove_all_filters( 'cloudinary_contextualized_post_id' );

		$original_id = $this->create_attachment();
		$this->add_relation( $original_id, 'original.jpg', 'fr', 'e_sepia' );

		$this->assertSame( 'default', Utils::get_media_context( $original_id ) );
		$this->assertNull( ( new Relationship( $original_id ) )->get_data() );
		$this->assertSame( array(), $this->query_relations( array( 'original.jpg' ) ) );

		// Saving the relation in the context keeps the relations of other contexts.
		$this->add_relation( $original_id, 'original.jpg', 'default', 'e_grayscale' );
		wp_cache_flush();
		$relationship                  = new Relationship( $original_id );
		$relationship->transformations = 'e_blur';
		$relationship->do_save();

		$this->assertCount( 2, $this->get_rows( $original_id ) );
	}

	/**
	 * Moving an older relation to the own language can't take the relation of another attachment
	 * that shares the file: the update fails on the unique key, and both relations stay.
	 *
	 * @return void
	 */
	public function test_moving_an_older_relation_keeps_the_relation_of_another_attachment() {
		global $wpdb;

		$original_id = $this->create_attachment();
		$other_id    = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$this->set_language( $other_id, 2, 'en' );
		$this->add_relation( $original_id, 'shared.jpg', 'default', 'e_sepia' );
		$this->add_relation( $other_id, 'shared.jpg', 'en', 'e_grayscale' );
		$this->language = 'fr';

		\Cloudinary\Delivery::update_size_relations_public_id( $original_id, 'canola-' . $original_id );
		$suppress = $wpdb->suppress_errors( true );
		Relationship::get_relationship( $original_id )->do_save();
		$wpdb->suppress_errors( $suppress );

		$this->assertCount( 1, $this->get_rows( $original_id ) );
		$this->assertSame( 'default', $this->get_rows( $original_id )[0]['media_context'] );
		$this->assertSame( 'e_sepia', $this->get_rows( $original_id )[0]['transformations'] );
		$this->assertCount( 1, $this->get_rows( $other_id ) );
		$this->assertSame( 'e_grayscale', $this->get_rows( $other_id )[0]['transformations'] );
	}

	/**
	 * WPML language codes can have uppercase letters, e.g. in custom languages of older versions.
	 * The media context is lowercase.
	 *
	 * @return void
	 */
	public function test_lookup_ignores_the_case_of_the_language_code() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'pt-BR' );
		$this->add_relation( $original_id, 'original.jpg', 'pt-br' );
		$this->language = 'fr';

		$this->assertSame( 'pt-br', Utils::get_media_context( $original_id ) );
		$this->assertSame( array( array( $original_id, 'pt-br' ) ), $this->query_relations( array( 'original.jpg' ) ) );
	}

	/**
	 * The sync signatures of an untranslated attachment are the same in every language, so a synced
	 * original isn't synced again when it's shown in another language.
	 *
	 * @return void
	 */
	public function test_signatures_of_an_untranslated_attachment_do_not_change_with_the_language() {
		$original_id = $this->create_attachment();
		$this->set_language( $original_id, 1, 'en' );
		$delivery = $this->get_delivery( new Test_WPML_Untranslated_Media_Sync() );
		$delivery->create_delivery( $original_id );

		$signature = $delivery->generate_signature( $original_id );
		$context   = Utils::get_media_context( $original_id );

		$this->language = 'fr';

		$this->assertSame( $signature, $delivery->generate_signature( $original_id ) );
		// The context is also sent to Cloudinary with the upload options.
		$this->assertSame( $context, Utils::get_media_context( $original_id ) );
	}
}

/**
 * Delivery with its components settable, as setup() only runs on a connected plugin.
 */
class Test_WPML_Untranslated_Media_Delivery extends \Cloudinary\Delivery {

	/**
	 * Set the Media and Sync components.
	 *
	 * @param \Cloudinary\Media $media The media component.
	 * @param object            $sync  The sync component.
	 *
	 * @return void
	 */
	public function set_components( $media, $sync ) {
		$this->media = $media;
		$this->sync  = $sync;
	}
}

/**
 * Sync stub, as signatures need the sync types a connected plugin registers.
 */
class Test_WPML_Untranslated_Media_Sync {

	/**
	 * The attachments added to the sync.
	 *
	 * @var int[]
	 */
	public $synced = array();

	/**
	 * Stubbed to a no-op.
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $type          The sync type.
	 *
	 * @return void
	 */
	public function set_signature_item( $attachment_id, $type ) {}

	/**
	 * Auto sync is on.
	 *
	 * @return bool
	 */
	public function is_auto_sync_enabled() {
		return true;
	}

	/**
	 * Record the attachment.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return void
	 */
	public function add_to_sync( $attachment_id ) {
		$this->synced[] = (int) $attachment_id;
	}
}
