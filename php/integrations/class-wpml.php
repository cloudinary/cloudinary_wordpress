<?php
/**
 * WPML integration class for the Cloudinary plugin.
 *
 * @package Cloudinary
 */

namespace Cloudinary\Integrations;

use Cloudinary\Cron;
use Cloudinary\Media\Global_Transformations;
use Cloudinary\Relate\Relationship;
use Cloudinary\Utils;
use WPML\Auryn\InjectionException;
use WPML\FP\Obj;
use WPML\Records\Translations as TranslationRecords;
use function WPML\Container\make;
use function Cloudinary\get_plugin_instance;

/**
 * Class WPML
 */
class WPML extends Integrations {

	/**
	 * The transient key.
	 *
	 * @var string
	 */
	const TRANSIENT_KEY = 'wpml_cloudinary';

	/**
	 * The limit of duplicated assets to sync per cron run.
	 *
	 * @var int
	 */
	const LIMIT = 200;

	/**
	 * The interval of the cron in seconds.
	 *
	 * @var int
	 */
	const INTERVAL = 60;

	/**
	 * The WPML translation mode of a custom field that is copied from the original (WPML_COPY_CUSTOM_FIELD).
	 *
	 * @var int
	 */
	const COPY_CUSTOM_FIELD = 1;

	/**
	 * Check if the integration can be enabled.
	 *
	 * @return bool
	 */
	public function can_enable() {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * Register hooks for the integration.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wpml_media_create_duplicate_attachment', array( $this, 'flag_duplicated_assets' ), 10, 2 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'wp_generate_attachment_metadata' ), 10, 3 );
		add_action( 'cloudinary_ready', array( $this, 'setup_cron' ) );
		add_filter( 'cloudinary_media_context', array( $this, 'add_wpml_context' ), 10, 2 );
		add_filter( 'cloudinary_media_own_context', array( $this, 'own_media_context' ), 10, 2 );
		add_filter( 'cloudinary_media_context_query', array( $this, 'filter_media_context_query' ) );
		add_filter( 'cloudinary_media_context_things', array( $this, 'filter_media_context_things' ) );
		add_filter( 'cloudinary_home_url', array( $this, 'home_url' ) );
		add_filter( 'cloudinary_rest_url', array( $this, 'rest_url' ), 10, 3 );
		add_action( 'cloudinary_edit_asset_permalink', array( $this, 'add_locale' ) );
		add_filter( 'cloudinary_contextualized_post_id', array( $this, 'contextualized_post_id' ) );
		add_filter( 'cloudinary_contextualized_term', array( $this, 'contextualized_term' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'sync_post_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'sync_post_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'sync_post_meta' ), 10, 3 );
		add_filter( 'wpml_admin_language_switcher_items', array( $this, 'language_switcher_items' ) );
		add_filter( 'cloudinary_transformations_lock', array( $this, 'transformations_lock' ), 10, 5 );
	}

	/**
	 * Flag WPML duplicated assets.
	 *
	 * @param int $original_attachment_id   The original attachment ID.
	 * @param int $duplicated_attachment_id The duplicated attachment ID.
	 *
	 * @return void
	 */
	public function flag_duplicated_assets( $original_attachment_id, $duplicated_attachment_id ) {
		$data                              = array_filter( (array) get_transient( self::TRANSIENT_KEY ) );
		$data[ $original_attachment_id ][] = $duplicated_attachment_id;

		set_transient( self::TRANSIENT_KEY, $data );
	}

	/**
	 * Restore WPML duplicated assets metadata.
	 *
	 * @param array  $metadata      The attachment metadata.
	 * @param int    $attachment_id The attachment ID.
	 * @param string $context       The context.
	 *
	 * @return array
	 * @throws InjectionException When the WPML_Model_Attachments service is not available.
	 */
	public function wp_generate_attachment_metadata( $metadata, $attachment_id, $context ) {

		if ( 'create' !== $context ) {
			return $metadata;
		}

		$original_attachment_id = $attachment_id;
		$data                   = get_transient( self::TRANSIENT_KEY );
		// Cast to array to avoid string-offset fatals on PHP 8.x when the
		// transient holds an unexpected scalar.
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		// This is a duplicated attachment. Let's restore the metadata via WPML.
		if ( ! empty( $data[ $original_attachment_id ] ) ) {
			foreach ( $data[ $original_attachment_id ] as $key => $duplicated_attachment_id ) {
				make( 'WPML_Model_Attachments' )->duplicate_post_meta_data( $original_attachment_id, $duplicated_attachment_id );

				// Prepare clean up data.
				unset( $data[ $original_attachment_id ][ $key ] );
			}

			if ( empty( $data[ $original_attachment_id ] ) && isset( $data[ $original_attachment_id ] ) ) {
				unset( $data[ $original_attachment_id ] );
			}

			// Do clean up data.
			if ( ! empty( $data ) ) {
				set_transient( self::TRANSIENT_KEY, $data );
			} else {
				delete_transient( self::TRANSIENT_KEY );
			}
		}

		return $metadata;
	}

	/**
	 * Setup the cron.
	 *
	 * @return void
	 */
	public function setup_cron() {
		$results = $this->get_unynced();
		$plugin  = get_plugin_instance();
		$cron    = $plugin->get_component( 'cron' );

		// If there aren't items left to sync, we don't need to register the cron.
		if ( ! empty( $results ) && $cron instanceof Cron ) {
			Cron::register_process( 'wpml_unsynced', array( $this, 'load_actions' ), self::INTERVAL );
		}
	}

	/**
	 * Add the WPML context to the media.
	 *
	 * The context is the current language. An attachment without a translation in the current
	 * language is delivered as is (see contextualized_post_id()), so it keeps the context of its
	 * own language: it then uses the same relation, transformations and sync signatures in every
	 * language, instead of a copy of its relation per language.
	 *
	 * @param null|string $context       The context.
	 * @param null|int    $attachment_id The attachment ID.
	 *
	 * @return string|null
	 */
	public function add_wpml_context( $context, $attachment_id ) {
		if ( is_null( $attachment_id ) || 'attachment' === get_post_type( $attachment_id ) ) {
			$context = apply_filters( 'wpml_current_language', null );

			if ( $attachment_id && $this->is_language( $context ) && ! apply_filters( 'wpml_object_id', $attachment_id, 'attachment', false, $context ) ) {
				$language = $this->get_attachment_language( $attachment_id );

				if ( $language ) {
					$context = $language;
				}
			}
		}

		return $context;
	}

	/**
	 * Get the own media context of an attachment: its language.
	 *
	 * The relationship of an attachment in its own language then finds its relation in any context
	 * (see Relationship::get_data()). That relationship is used in its own language, and in the
	 * languages without a translation (see add_wpml_context()).
	 *
	 * @param string|null $own_context The own media context.
	 * @param int         $post_id     The post ID.
	 *
	 * @return string|null
	 */
	public function own_media_context( $own_context, $post_id ) {
		if ( 'attachment' !== get_post_type( $post_id ) ) {
			return $own_context;
		}

		$language = $this->get_attachment_language( $post_id );

		return $language ? $language : $own_context;
	}

	/**
	 * Get the WPML language of an attachment.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return string|null The language code, or null when the attachment has no language.
	 */
	protected function get_attachment_language( $attachment_id ) {
		$language = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $attachment_id,
				'element_type' => 'attachment',
			)
		);

		return is_string( $language ) && '' !== $language ? $language : null;
	}

	/**
	 * Filter the media context query.
	 *
	 * Besides the relations of the current language, match the relation of an attachment that has
	 * no translation in the current language, stored in the attachment's own language (see
	 * add_wpml_context()). That relation is only used when the URL has no relation in the current
	 * language. When several attachments of a translation group share the URL, the original's
	 * relation is used.
	 *
	 * @return string
	 */
	public function filter_media_context_query() {
		$query    = 'media_context IN ( %s, %s )';
		$language = apply_filters( 'wpml_current_language', null );

		if ( ! $this->is_language( $language ) ) {
			return $query;
		}

		global $wpdb;
		$relations    = Utils::get_relationship_table();
		$translations = $wpdb->prefix . 'icl_translations';
		$contexts     = Utils::get_media_context_things();
		$in_contexts  = implode( ', ', array_fill( 0, count( $contexts ), '%s' ) );

		// The WPML table can have another collation than the relationship table, so the language codes are compared in one collation. It also ignores the case, as the media context is lowercase.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table names can't be placeholders; the contexts placeholders are built above.
		$untranslated = $wpdb->prepare(
			"NOT EXISTS (
				SELECT 1 FROM {$relations} AS current_relation
				WHERE current_relation.url_hash = {$relations}.url_hash
				AND current_relation.media_context IN ( {$in_contexts} )
			)
			AND EXISTS (
				SELECT 1 FROM {$translations} AS attachment_language
				WHERE attachment_language.element_type = 'post_attachment'
				AND attachment_language.element_id = {$relations}.post_id
				AND CONVERT( attachment_language.language_code USING utf8mb4 ) = CONVERT( {$relations}.media_context USING utf8mb4 )
				AND NOT EXISTS (
					SELECT 1 FROM {$translations} AS translation
					WHERE translation.trid = attachment_language.trid
					AND translation.language_code = %s
				)
				AND (
					attachment_language.source_language_code IS NULL
					OR NOT EXISTS (
						SELECT 1 FROM {$translations} AS original_language
						INNER JOIN {$relations} AS original_relation
						ON original_relation.post_id = original_language.element_id
						AND CONVERT( original_relation.media_context USING utf8mb4 ) = CONVERT( original_language.language_code USING utf8mb4 )
						WHERE original_language.trid = attachment_language.trid
						AND original_language.source_language_code IS NULL
						AND original_relation.url_hash = {$relations}.url_hash
					)
				)
			)",
			array_merge( $contexts, array( $language ) )
		);
		// phpcs:enable

		return "( {$query} OR ( {$untranslated} ) )";
	}

	/**
	 * Check whether a WPML language code is a single language, and not e.g. "all" in the admin.
	 *
	 * @param mixed $language The language code.
	 *
	 * @return bool
	 */
	protected function is_language( $language ) {
		return is_string( $language ) && '' !== $language && 'all' !== $language;
	}

	/**
	 * Filter the media context things to query.
	 *
	 * @param array $things The things to query for.
	 *
	 * @return array
	 */
	public function filter_media_context_things( $things ) {
		$things[] = Utils::get_media_context();

		return $things;
	}

	/**
	 * Get the home URL.
	 * Typically WPML will return the home URL with the current language as subdirectory.
	 * For dealing with static assets, we need the home URL without the language subdirectory.
	 *
	 * @return string
	 */
	public function home_url() {
		return get_option( 'home' );
	}

	/**
	 * Rebuild the REST URL so it carries the current language correctly in every WPML
	 * negotiation mode.
	 *
	 * WPML's `home_url` filter corrupts REST URLs for a non-default language (e.g.
	 * `/wp-json/?lang=fr/cloudinary/v1/queue`), so `remove_global_hooks()` strips it before
	 * rebuilding the URL, then `wpml_permalink` re-applies the language correctly - a no-op in
	 * directory/domain mode, and required in parameter mode, which has no other way to do it.
	 *
	 * @param string      $rest_url The REST url, already corrupted by WPML's `home_url` filter.
	 * @param string      $path     The REST path that was requested.
	 * @param string|null $scheme   The scheme used for the REST url.
	 *
	 * @return string
	 */
	public function rest_url( $rest_url, $path, $scheme ) {
		if ( ! class_exists( 'WPML_URL_Filters' ) || ! function_exists( 'WPML\Container\make' ) ) {
			return $rest_url;
		}

		$url_filters = make( 'WPML_URL_Filters' );
		if ( ! method_exists( $url_filters, 'remove_global_hooks' ) || ! method_exists( $url_filters, 'add_global_hooks' ) ) {
			return $rest_url;
		}

		$url_filters->remove_global_hooks();
		try {
			$clean_rest_url = rest_url( $path, $scheme );
		} finally {
			$url_filters->add_global_hooks();
		}

		return apply_filters( 'wpml_permalink', $clean_rest_url, apply_filters( 'wpml_current_language', null ) );
	}

	/**
	 * Add the locale to the edit asset link.
	 * This will ensure that the asset is edited in the correct language.
	 *
	 * @param string $permalink The permalink.
	 *
	 * @return string
	 */
	public function add_locale( $permalink ) {
		return add_query_arg( 'lang', apply_filters( 'wpml_current_language', null ), $permalink );
	}

	/**
	 * Get the contextualized post id.
	 *
	 * This is the translation of the attachment in the current language. An attachment without a
	 * translation in the current language is delivered as is, like WordPress shows it.
	 *
	 * @param int $post_id The attachment id.
	 *
	 * @return int
	 */
	public function contextualized_post_id( $post_id ) {
		if ( 'attachment' !== get_post_type( $post_id ) ) {
			return $post_id;
		}

		return apply_filters( 'wpml_object_id', $post_id, 'attachment', true );
	}

	/**
	 * Get the translation of a term in the language of a post.
	 *
	 * The post's term transformations ordering is copied to its translations as is, so it holds
	 * the terms of the original post's language.
	 *
	 * @param \WP_Term $term    The term.
	 * @param int      $post_id The post ID.
	 *
	 * @return \WP_Term
	 */
	public function contextualized_term( $term, $post_id ) {
		$language = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $post_id,
				'element_type' => get_post_type( $post_id ),
			)
		);

		if ( empty( $language ) ) {
			return $term;
		}

		$term_id = (int) apply_filters( 'wpml_object_id', $term->term_id, $term->taxonomy, true, $language );
		if ( $term_id === $term->term_id ) {
			return $term;
		}

		$translated_term = get_term( $term_id, $term->taxonomy );

		return $translated_term instanceof \WP_Term ? $translated_term : $term;
	}

	/**
	 * Copy the featured image transformations overwrite flag to the translations of a post.
	 *
	 * The flag is copied to translations through wpml-config.xml, but WPML only copies the post
	 * meta that changed before its own save_post handler runs. The block editor saves the flag
	 * through the REST API after that, so WPML would never copy it. Syncing it when it changes on
	 * an original post covers every way it is saved.
	 *
	 * @param int|int[] $meta_id  The meta ID, or the meta IDs on deletion. Unused.
	 * @param int       $post_id  The post ID.
	 * @param string    $meta_key The meta key.
	 *
	 * @return void
	 */
	public function sync_post_meta( $meta_id, $post_id, $meta_key ) {
		static $syncing = false;

		// WPML writes the meta of the translations while syncing; don't sync again from those writes.
		if ( $syncing || Global_Transformations::META_FEATURED_IMAGE_KEY !== $meta_key ) {
			return;
		}

		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return;
		}

		// Translations get the value of their original, so only changes on an original are synced.
		$original_id = (int) apply_filters( 'wpml_original_element_id', null, $post_id, 'post_' . $post_type );
		if ( $original_id !== (int) $post_id ) {
			return;
		}

		$syncing = true;
		try {
			do_action( 'wpml_sync_custom_field', $post_id, $meta_key );
		} finally {
			$syncing = false;
		}
	}

	/**
	 * Lock the Cloudinary transformations of a translation that WPML copies from its original.
	 *
	 * WPML overwrites the copied fields of a translation with the values of its original, so
	 * changes on a translation would be lost. Only fields in WPML's "Copy" mode are locked: "Copy
	 * once", "Translate" and "Don't translate" keep them editable, e.g. for per-language category
	 * transformations.
	 *
	 * @param array|null $lock        The lock, null when the transformations are editable.
	 * @param string     $object_type The object type, 'post' or 'term'.
	 * @param int        $object_id   The post ID or the term ID. 0 when the term isn't created yet.
	 * @param string     $subtype     The post type or the taxonomy.
	 * @param string[]   $meta_keys   The meta keys of the transformations.
	 *
	 * @return array|null
	 */
	public function transformations_lock( $lock, $object_type, $object_id, $subtype, $meta_keys ) {
		if ( is_array( $lock ) || empty( $subtype ) ) {
			return $lock;
		}

		if ( ! $this->has_copied_field( $object_type, (array) $meta_keys ) ) {
			return $lock;
		}

		$source = $this->get_translation_source( $object_type, (int) $object_id, $subtype );
		if ( ! $source ) {
			return $lock;
		}

		if ( 'term' === $object_type ) {
			$url = get_edit_term_link( $source['id'], $subtype );
		} else {
			$url = get_edit_post_link( $source['id'], 'raw' );
		}

		$language = '';
		if ( ! empty( $source['language'] ) ) {
			// Name the language in the admin language, not in the language of the content being edited.
			$admin_language = apply_filters( 'wpml_get_user_admin_language', null, get_current_user_id() );
			$language       = apply_filters( 'wpml_translated_language_name', null, $source['language'], $admin_language );
			$language       = is_string( $language ) && '' !== $language ? $language : $source['language'];
		}

		return array(
			'url'      => $url ? $url : '',
			'language' => $language,
		);
	}

	/**
	 * Get the original of a translated post or term.
	 *
	 * @param string $object_type The object type, 'post' or 'term'.
	 * @param int    $object_id   The post ID or the term ID. 0 when the term isn't created yet.
	 * @param string $subtype     The post type or the taxonomy.
	 *
	 * @return array{id: int, language: string}|null The ID and the language of the original, or null when it isn't a translation.
	 */
	public function get_translation_source( $object_type, $object_id, $subtype ) {
		$is_term      = 'term' === $object_type;
		$element_type = ( $is_term ? 'tax_' : 'post_' ) . $subtype;
		$element_id   = $object_id;

		if ( $is_term && $object_id ) {
			// WPML identifies terms by their term taxonomy ID.
			$term       = \WP_Term::get_instance( $object_id, $subtype );
			$element_id = $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
		}

		$original = null;
		if ( $element_id ) {
			$original_id = (int) apply_filters( 'wpml_original_element_id', null, $element_id, $element_type );
			if ( $original_id === $element_id ) {
				return null;
			}
			if ( $original_id ) {
				$original = (object) array(
					'element_id'    => $original_id,
					'language_code' => apply_filters(
						'wpml_element_language_code',
						null,
						array(
							'element_id'   => $original_id,
							'element_type' => $subtype,
						)
					),
				);
			}
		}

		// A new translation doesn't have its WPML language details yet.
		if ( ! $original ) {
			$original = $this->get_requested_source( $element_type, $is_term );
		}

		// The request can also point to the element itself, e.g. the edit form of an original term.
		if ( ! $original || empty( $original->element_id ) || (int) $original->element_id === $element_id ) {
			return null;
		}

		$id = (int) $original->element_id;
		if ( $is_term ) {
			$term = get_term_by( 'term_taxonomy_id', $id, $subtype );
			if ( ! $term instanceof \WP_Term ) {
				return null;
			}
			$id = (int) $term->term_id;
		}

		return array(
			'id'       => $id,
			'language' => is_string( $original->language_code ) ? $original->language_code : '',
		);
	}

	/**
	 * Get the original of a new translation from the request.
	 *
	 * WPML opens new translations with the trid and source_lang query args (post-new.php and
	 * edit-tags.php), the block editor saves them with the trid query arg, and the add term form
	 * posts icl_trid and icl_translation_of.
	 *
	 * @param string $element_type The WPML element type.
	 * @param bool   $is_term      Whether the element is a term.
	 *
	 * @return object|null The WPML translation record of the original, with element_id and language_code.
	 */
	protected function get_requested_source( $element_type, $is_term ) {
		// phpcs:disable WordPress.Security.NonceVerification -- Read only, to find the original of the translation.
		$trid        = isset( $_GET['trid'] ) ? absint( wp_unslash( $_GET['trid'] ) ) : 0;
		$source_lang = isset( $_GET['source_lang'] ) ? sanitize_key( wp_unslash( $_GET['source_lang'] ) ) : '';

		// The block editor saves a new translation through the REST API with the trid, but without source_lang.
		if ( $trid ) {
			return $this->get_trid_original( $trid, $element_type, $source_lang );
		}

		if ( ! $is_term ) {
			return null;
		}

		$translation_of = isset( $_POST['icl_translation_of'] ) ? absint( wp_unslash( $_POST['icl_translation_of'] ) ) : 0;
		$trid           = isset( $_POST['icl_trid'] ) ? absint( wp_unslash( $_POST['icl_trid'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification

		if ( $translation_of ) {
			$trid = (int) apply_filters( 'wpml_element_trid', null, $translation_of, $element_type );
		}

		return $trid ? $this->get_trid_original( $trid, $element_type ) : null;
	}

	/**
	 * Get the original of a WPML translation group.
	 *
	 * @param int    $trid         The translation group ID.
	 * @param string $element_type The WPML element type.
	 * @param string $source_lang  The language of the source, if known.
	 *
	 * @return object|null The WPML translation record, with element_id and language_code.
	 */
	protected function get_trid_original( $trid, $element_type, $source_lang = '' ) {
		$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );
		if ( empty( $translations ) || ! is_array( $translations ) ) {
			return null;
		}

		if ( $source_lang && isset( $translations[ $source_lang ] ) && is_object( $translations[ $source_lang ] ) ) {
			return $translations[ $source_lang ];
		}

		foreach ( $translations as $translation ) {
			if ( is_object( $translation ) && ! empty( $translation->original ) ) {
				return $translation;
			}
		}

		return null;
	}

	/**
	 * Check whether WPML copies one of the fields to translations.
	 *
	 * @param string   $object_type The object type, 'post' or 'term'.
	 * @param string[] $meta_keys   The meta keys.
	 *
	 * @return bool
	 */
	public function has_copied_field( $object_type, array $meta_keys ) {
		$setting = 'term' === $object_type ? 'custom_term_fields_translation' : 'custom_fields_translation';
		$modes   = apply_filters( 'wpml_sub_setting', null, 'translation-management', $setting );

		if ( ! is_array( $modes ) ) {
			return false;
		}

		foreach ( $meta_keys as $meta_key ) {
			if ( isset( $modes[ $meta_key ] ) && self::COPY_CUSTOM_FIELD === (int) $modes[ $meta_key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Update the link for the Cloudinary Assets item on the admin bar language switcher.
	 *
	 * @param array $languages_links The language switcher items.
	 *
	 * @return array
	 */
	public function language_switcher_items( $languages_links ) {
		foreach ( $languages_links as $language => &$link ) {
			$args       = array();
			$query_args = wp_parse_url( $link['url'], PHP_URL_QUERY );
			parse_str( $query_args, $args );

			// Check if we are in the context of editing an asset.
			if (
				empty( $args['page'] )
				|| 'cloudinary' !== $args['page']
				|| empty( $args['section'] )
				|| 'edit-asset' !== $args['section']
				|| empty( $args['asset'] )
			) {
				break;
			}

			$relationship            = new Relationship( (int) $args['asset'] );
			$contextual_relationship = $relationship->get_contextualized_relationship( $language );

			if ( ! empty( $contextual_relationship ) ) {
				$link['url'] = add_query_arg( 'asset', $contextual_relationship->post_id, $link['url'] );
			}
		}

		return $languages_links;
	}

	/**
	 * Register the cron action at a late stage to ensure that WPML is loaded.
	 *
	 * @return void
	 */
	public function load_actions() {
		add_action( 'shutdown', array( $this, 'maybe_sync_media' ) );
	}

	/**
	 * Sync the pending media.
	 *
	 * @return void
	 * @throws InjectionException When the WPML_Model_Attachments service is not available.
	 */
	public function maybe_sync_media() {
		$results = $this->get_unynced();

		// If there isn't any item left to sync, we don't need to keep the cron.
		if ( empty( $results ) ) {
			$plugin = get_plugin_instance();
			$cron   = $plugin->get_component( 'cron' );

			if ( $cron instanceof Cron ) {
				$cron->unregister_schedule( 'wpml_unsynced' );
			}

			return;
		}

		foreach ( $results as $duplicated_attachment_id ) {
			// The TRID of the duplicated attachment, as it acts as the canonical source the asset, so we can get the original attachment ID.
			$trid                   = apply_filters( 'wpml_element_trid', null, $duplicated_attachment_id, 'post_attachment' );
			$original_attachment_id = Obj::prop( 'element_id', TranslationRecords::getSourceByTrid( $trid ) );

			// Use WPML internals to update the metadata.
			make( 'WPML_Model_Attachments' )->duplicate_post_meta_data( $original_attachment_id, $duplicated_attachment_id );

			// Flag the attachment as synced.
			update_post_meta( $duplicated_attachment_id, '_wpml_cld', 1 );
		}
	}

	/**
	 * Get the unsynced media.
	 *
	 * @return array|null
	 */
	protected function get_unynced() {
		static $results = null;

		if ( is_array( $results ) ) {
			return $results;
		}

		global $wpdb;

		$sql = "SELECT post_id
			FROM {$wpdb->postmeta}
			WHERE (
				(
					meta_key = '_wp_attachment_metadata' AND meta_value = ''
				)
				OR (
					meta_key = '_wp_attached_file' AND meta_value = ''
				)
			)
			AND post_id NOT IN (
				SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wpml_cld'
			)
			LIMIT %d";

		$query   = $wpdb->prepare( $sql, self::LIMIT ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$results = array_map( 'intval', $wpdb->get_col( $query ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $results;
	}
}
