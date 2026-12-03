<?php
/**
 * Tests for the re-entry guard in Cloudinary\Media::cloudinary_id(), and the cleanup of the errors left by that loop.
 *
 * For an attachment that isn't synced yet, cloudinary_id() prepares its sync, which runs the "delivery" sync type.
 * For a file without dimensions (PDF, SVG, documents, audio), Delivery::create_delivery() has no sized URL and asked
 * for wp_get_attachment_url() instead. In the admin, that goes through Media::attachment_url(), which calls
 * cloudinary_id() again for the same attachment. The "delivery" signature is only saved once create_delivery()
 * returns, so every nested call prepared the sync again, until the loop guard in Sync::validate_sync_type() flagged
 * the attachment with a sync error and it was never synced. See GitHub issue #1397.
 *
 * Two guards now prevent it, each tested on its own: create_delivery() reads the local URL directly, and
 * cloudinary_id() answers a nested call for an attachment whose sync it is preparing with a placeholder.
 *
 * @package Cloudinary
 */

use Cloudinary\Connect;
use Cloudinary\Relate\Relationship;
use Cloudinary\Sync;
use Cloudinary\Utils;

/**
 * Covers Media::cloudinary_id() and Delivery::create_delivery() for attachments without dimensions, and
 * Sync::clear_delivery_loop_errors().
 */
class Test_Media_Cloudinary_Id_Reentry extends WP_UnitTestCase {

	/**
	 * A minimal one-page PDF.
	 *
	 * @var string
	 */
	const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

	/**
	 * The sync types live on the Sync component, which outlives any one test. Rebuild them once the hooks are
	 * restored, so a test's cloudinary_sync_base_struct filter doesn't leak into later tests.
	 *
	 * @return void
	 */
	public function tear_down() {
		parent::tear_down();

		\Cloudinary\get_plugin_instance()->get_component( 'sync' )->register_assets();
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
	 * Fake a connected site, so the sync types are registered and the components are wired, without reaching the
	 * network. Same setup as Test_Sync_Loop_Guard::get_sync().
	 *
	 * @return Sync
	 */
	protected function get_sync() {
		$plugin  = \Cloudinary\get_plugin_instance();
		$connect = $plugin->get_component( 'connect' );

		$plugin->settings->set_param( 'connected', true );
		set_transient( Connect::META_KEYS['usage'], array( 'placeholder' => true ), HOUR_IN_SECONDS );
		$plugin->settings->set_value( 'cloudinary_url', 'cloudinary://123456789012345:abcdefghijklmnopqrstuvwxyzABCDEF@test-cloud' );
		$connect->setup();

		do_action( 'cloudinary_connected', $plugin );

		$plugin->get_component( 'media' )->setup();
		$plugin->get_component( 'sync' )->setup();
		$plugin->get_component( 'delivery' )->setup();

		$sync = $plugin->get_component( 'sync' );
		$sync->register_assets();

		return $sync;
	}

	/**
	 * Create an attachment from a file with the given contents.
	 *
	 * @param string $filename The file name.
	 * @param string $contents The file contents.
	 *
	 * @return int
	 */
	protected function create_attachment( $filename, $contents ) {
		$path = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), $filename );
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$attachment_id = self::factory()->attachment->create_upload_object( $path );
		wp_delete_file( $path );

		return $attachment_id;
	}

	/**
	 * Get a sync type's saved signature for an attachment.
	 *
	 * @param Sync   $sync          The Sync component.
	 * @param int    $attachment_id The attachment ID.
	 * @param string $type          The sync type.
	 *
	 * @return mixed
	 */
	protected function get_signature_item( $sync, $attachment_id, $type ) {
		$signature = $sync->get_signature( $attachment_id, false );

		return isset( $signature[ $type ] ) ? $signature[ $type ] : null;
	}

	/**
	 * Get the Cloudinary ID of an unsynced PDF with the admin's attachment URL filter in place, as when it's uploaded
	 * through the Media Library or first shown on an admin screen. Preparing its sync must save the "delivery"
	 * signature instead of looping until the guard flags it.
	 *
	 * @return void
	 */
	public function test_preparing_the_sync_of_a_pdf_does_not_loop() {
		$sync  = $this->get_sync();
		$media = $this->get_media();
		$media->add_live_url_filters();

		$attachment_id = $this->create_attachment( 'sample.pdf', self::PDF );
		$this->assertEmpty( wp_get_attachment_metadata( $attachment_id )['width'] ?? null, 'The PDF must have no width, so create_delivery() falls back to its URL.' );

		// Each check of the "delivery" sync type is one round of the loop.
		$rounds = 0;
		add_filter(
			'cloudinary_sync_type_retry_limit',
			function ( $limit, $type, $id ) use ( $attachment_id, &$rounds ) {
				if ( 'delivery' === $type && $attachment_id === $id ) {
					++$rounds;
				}

				return $limit;
			},
			10,
			3
		);

		$media->cloudinary_id( $attachment_id );

		$this->assertEmpty( get_post_meta( $attachment_id, Sync::META_KEYS['sync_error'], true ), 'The PDF must not be flagged with a sync loop error.' );
		$this->assertNotNull( $this->get_signature_item( $sync, $attachment_id, 'delivery' ), 'The "delivery" signature must be saved.' );
		$this->assertLessThanOrEqual( 2, $rounds, 'The "delivery" sync type must not be prepared again from within itself.' );
	}

	/**
	 * Within its own sync preparation, the attachment URL must be the local one, even for an attachment that already
	 * has a public ID, which the admin's attachment URL filter would turn into a Cloudinary URL.
	 *
	 * @return void
	 */
	public function test_the_nested_attachment_url_is_the_local_one() {
		$this->get_sync();
		$media = $this->get_media();
		$media->add_live_url_filters();
		// Match an admin request: this frontend-only filter is registered because tests don't run in the admin.
		remove_filter( 'wp_get_attachment_url', array( \Cloudinary\get_plugin_instance()->get_component( 'delivery' ), 'ensure_relation' ) );

		$attachment_id = $this->create_attachment( 'sample.pdf', self::PDF );
		$media->update_post_meta( $attachment_id, Sync::META_KEYS['public_id'], 'sample' );
		$local_url = wp_get_upload_dir()['baseurl'] . '/' . get_post_meta( $attachment_id, '_wp_attached_file', true );

		$nested_urls = array();
		add_filter(
			'wp_get_attachment_url',
			function ( $url, $id ) use ( $attachment_id, &$nested_urls ) {
				if ( $attachment_id === $id ) {
					$nested_urls[] = $url;
				}

				return $url;
			},
			11,
			2
		);

		$media->cloudinary_id( $attachment_id );

		$this->assertNotEmpty( $nested_urls, 'create_delivery() should have asked for the attachment URL.' );
		foreach ( $nested_urls as $url ) {
			$this->assertStringNotContainsString( 'res.cloudinary.com', $url );
			$this->assertSame( $local_url, $url );
		}
	}

	/**
	 * The guard only answers the nested call. Once its sync is prepared, the outer call returns the attachment's real
	 * Cloudinary ID, and later calls get it too, not the placeholder.
	 *
	 * @return void
	 */
	public function test_the_outer_call_still_gets_the_cloudinary_id() {
		// cloudinary_id() returns the real ID once the sync is prepared, unless a sync type required to render the
		// URL is still pending. For a new PDF, the upload ("file") is next, so make no type required for this test.
		add_filter(
			'cloudinary_sync_base_struct',
			function ( $struct ) {
				foreach ( $struct as $type => $structure ) {
					$struct[ $type ]['required'] = false;
				}

				return $struct;
			}
		);
		$this->get_sync();
		$media = $this->get_media();
		$media->add_live_url_filters();

		$attachment_id = $this->create_attachment( 'sample.pdf', self::PDF );
		$media->update_post_meta( $attachment_id, Sync::META_KEYS['public_id'], 'sample' );

		// Count the "delivery" sync type runs, to check this call is the one that prepares the sync.
		$rounds = 0;
		add_filter(
			'cloudinary_sync_type_retry_limit',
			function ( $limit, $type, $id ) use ( $attachment_id, &$rounds ) {
				if ( 'delivery' === $type && $attachment_id === $id ) {
					++$rounds;
				}

				return $limit;
			},
			10,
			3
		);

		$cloudinary_id = $media->cloudinary_id( $attachment_id );

		$this->assertGreaterThan( 0, $rounds, 'The call should have prepared the sync, setting the placeholder.' );
		$this->assertEmpty( get_post_meta( $attachment_id, Sync::META_KEYS['sync_error'], true ) );
		$this->assertNotEmpty( $cloudinary_id, 'The outer call must return the real Cloudinary ID, not the placeholder.' );
		$this->assertSame( $cloudinary_id, $media->cloudinary_id( $attachment_id ), 'Later calls must get the real Cloudinary ID too.' );
	}

	/**
	 * A call to cloudinary_id() for an attachment whose sync it is already preparing must not prepare it again, however
	 * the call is reached.
	 *
	 * @return void
	 */
	public function test_a_nested_call_does_not_prepare_the_sync_again() {
		$this->get_sync();
		$media = $this->get_media();

		$attachment_id = $this->create_attachment( 'sample.pdf', self::PDF );

		// Call cloudinary_id() from within the sync preparation, and track how deep the preparations nest. Stop at 3,
		// so the test ends even without the guard.
		$depth     = 0;
		$max_depth = 0;
		$nested    = array();
		add_filter(
			'cloudinary_sync_type_retry_limit',
			function ( $limit, $type, $id ) use ( $media, $attachment_id, &$depth, &$max_depth, &$nested ) {
				if ( $attachment_id === $id && $depth < 3 ) {
					++$depth;
					$max_depth = max( $max_depth, $depth );
					$nested[]  = $media->cloudinary_id( $id );
					--$depth;
				}

				return $limit;
			},
			10,
			3
		);

		$media->cloudinary_id( $attachment_id );

		$this->assertNotEmpty( $nested, 'The sync preparation should have made the nested call.' );
		$this->assertSame( 1, $max_depth, 'The nested call must not prepare the sync again.' );
		foreach ( $nested as $cloudinary_id ) {
			$this->assertFalse( $cloudinary_id, 'The nested call must get the placeholder, so the local URL is used.' );
		}
	}

	/**
	 * The "delivery" sync type must save the local path of a file without dimensions, even when the attachment URL
	 * filter returns its Cloudinary URL.
	 *
	 * @return void
	 */
	public function test_delivery_saves_the_local_path_of_a_file_without_dimensions() {
		// Let cloudinary_id() return the real ID, as in test_the_outer_call_still_gets_the_cloudinary_id().
		add_filter(
			'cloudinary_sync_base_struct',
			function ( $struct ) {
				foreach ( $struct as $type => $structure ) {
					$struct[ $type ]['required'] = false;
				}

				return $struct;
			}
		);
		$this->get_sync();
		$media    = $this->get_media();
		$delivery = \Cloudinary\get_plugin_instance()->get_component( 'delivery' );
		$media->add_live_url_filters();
		// Match an admin request: this frontend-only filter is registered because tests don't run in the admin.
		remove_filter( 'wp_get_attachment_url', array( $delivery, 'ensure_relation' ) );

		$attachment_id = $this->create_attachment( 'sample.pdf', self::PDF );
		$media->update_post_meta( $attachment_id, Sync::META_KEYS['public_id'], 'sample' );
		$this->assertNotEmpty( $media->cloudinary_id( $attachment_id ) );
		$this->assertStringContainsString( 'res.cloudinary.com', wp_get_attachment_url( $attachment_id ), 'The attachment URL should now be the Cloudinary one.' );

		$delivery->create_delivery( $attachment_id );

		$sized_url = Relationship::get_relationship( $attachment_id )->sized_url;
		$this->assertStringNotContainsString( 'cloudinary.com', $sized_url );
		$this->assertSame( Utils::get_path_from_url( $media->local_url( $attachment_id ), true ), $sized_url );
	}

	/**
	 * Create an attachment flagged with a sync error.
	 *
	 * @param string $error The sync error.
	 *
	 * @return int
	 */
	protected function create_errored_attachment( $error ) {
		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'errored.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		update_post_meta( $attachment_id, Sync::META_KEYS['sync_error'], $error );

		return $attachment_id;
	}

	/**
	 * The first upgrade to a version with the fix clears the "delivery" sync loop error, in English and in the current
	 * language, when the site ran 3.3.9 or a later release without the fix. Every other sync error is kept.
	 *
	 * @return void
	 */
	public function test_upgrade_from_3_3_9_or_later_clears_only_the_delivery_loop_error() {
		$sync    = $this->get_sync();
		$english = 'Sync loop detected: the "delivery" sync state could not be saved.';

		// Pretend the site is in another language, so the translated message differs from the English one.
		add_filter(
			'gettext',
			function ( $translation, $text, $domain ) {
				if ( 'cloudinary' === $domain && 'Sync loop detected: the "%s" sync state could not be saved.' === $text ) {
					return 'Boucle de synchronisation : l’état "%s" n’a pas pu être enregistré.';
				}

				return $translation;
			},
			10,
			3
		);
		$this->assertNotSame( $english, Sync::get_loop_error_message( 'delivery' ) );

		// 3.3.9 introduced the loop. Releases after it without the fix have it too.
		foreach ( array( '3.3.9', '3.3.10', '3.4.0' ) as $old_version ) {
			delete_option( Sync::META_KEYS['loop_errors_cleared'] );
			$english_loop    = $this->create_errored_attachment( $english );
			$translated_loop = $this->create_errored_attachment( Sync::get_loop_error_message( 'delivery' ) );
			$other_loop      = $this->create_errored_attachment( Sync::get_loop_error_message( 'file' ) );
			$other_error     = $this->create_errored_attachment( 'Invalid file type' );

			$sync->clear_delivery_loop_errors( $old_version );

			$this->assertEmpty( get_post_meta( $english_loop, Sync::META_KEYS['sync_error'], true ), "Upgrading from $old_version must clear the English error." );
			$this->assertEmpty( get_post_meta( $translated_loop, Sync::META_KEYS['sync_error'], true ), "Upgrading from $old_version must clear the translated error." );
			$this->assertSame( Sync::get_loop_error_message( 'file' ), get_post_meta( $other_loop, Sync::META_KEYS['sync_error'], true ) );
			$this->assertSame( 'Invalid file type', get_post_meta( $other_error, Sync::META_KEYS['sync_error'], true ) );
		}
	}

	/**
	 * Versions before 3.3.9 didn't have the loop, so after an upgrade from one of them, or a new install, a "delivery"
	 * sync loop error is a genuine one, and must stay visible.
	 *
	 * @return void
	 */
	public function test_upgrade_from_before_3_3_9_keeps_the_delivery_loop_error() {
		$sync          = $this->get_sync();
		$attachment_id = $this->create_errored_attachment( Sync::get_loop_error_message( 'delivery' ) );

		// 2.0.1 is what the upgrade reports on a new install.
		foreach ( array( '3.3.8', '2.0.1' ) as $old_version ) {
			delete_option( Sync::META_KEYS['loop_errors_cleared'] );

			$sync->clear_delivery_loop_errors( $old_version );

			$this->assertSame(
				Sync::get_loop_error_message( 'delivery' ),
				get_post_meta( $attachment_id, Sync::META_KEYS['sync_error'], true ),
				"Upgrading from $old_version must keep the error."
			);
		}
	}

	/**
	 * The cleanup runs only on the first upgrade to a version with the fix. Loops flagged after that are genuine, and
	 * later upgrades must keep them visible, including on sites that installed a version with the fix.
	 *
	 * @return void
	 */
	public function test_the_cleanup_runs_only_once() {
		$sync = $this->get_sync();

		foreach ( array( '3.3.9', '2.0.1' ) as $first_old_version ) {
			delete_option( Sync::META_KEYS['loop_errors_cleared'] );
			$sync->clear_delivery_loop_errors( $first_old_version );

			$attachment_id = $this->create_errored_attachment( Sync::get_loop_error_message( 'delivery' ) );
			$sync->clear_delivery_loop_errors( '3.4.1' );

			$this->assertSame(
				Sync::get_loop_error_message( 'delivery' ),
				get_post_meta( $attachment_id, Sync::META_KEYS['sync_error'], true ),
				"After a first upgrade from $first_old_version, a later upgrade must keep the error."
			);
		}
	}

	/**
	 * The cleanup runs on the plugin's version upgrade.
	 *
	 * @return void
	 */
	public function test_cleanup_is_hooked_to_the_version_upgrade() {
		$sync = \Cloudinary\get_plugin_instance()->get_component( 'sync' );

		$this->assertNotFalse( has_action( 'cloudinary_version_upgrade', array( $sync, 'clear_delivery_loop_errors' ) ) );
	}
}
