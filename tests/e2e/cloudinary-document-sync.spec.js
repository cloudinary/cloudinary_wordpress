/**
 * External dependencies
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( './fixtures' );

/**
 * Internal dependencies
 */
const { ensureCloudinaryConnected } = require( './utils/connection' );
const { phpJson, saveSettings } = require( './utils/settings' );
const { wpCli, wpEvalFile } = require( './utils/wizard' );

const FIXTURE_PATH = path.join( __dirname, 'fixtures', 'test-document.pdf' );

/**
 * Settings pinned for the spec, restored in afterAll.
 *
 * @type {Record<string, string>}
 */
const SETTINGS = {
	auto_sync: 'on',
	offload: 'dual_full',
};

/** @type {Record<string, string>|null} */
let previousSettings = null;

/**
 * Attachment IDs the spec creates, removed in afterAll with their
 * Cloudinary assets.
 *
 * @type {number[]}
 */
let attachmentIds = [];

/**
 * Get the sync state of an attachment.
 *
 * @param {number} attachmentId The attachment ID.
 * @return {{ error: string, publicId: string, synced: boolean, url: string }} The sync state.
 */
function getSyncState( attachmentId ) {
	return JSON.parse(
		wpEvalFile( `
			$id     = ${ Number( attachmentId ) };
			$plugin = get_plugin_instance();
			$media  = $plugin->get_component( 'media' );
			echo wp_json_encode(
				array(
					'error'    => (string) get_post_meta( $id, Sync::META_KEYS['sync_error'], true ),
					'publicId' => $media->has_public_id( $id ) ? $media->get_public_id( $id ) : '',
					'synced'   => $plugin->get_component( 'sync' )->is_synced( $id, true ),
					'url'      => (string) $media->cloudinary_url( $id ),
				)
			);
		` )
	);
}

/**
 * Find an attachment by the name of its file.
 *
 * @param {string} filename The file name.
 * @return {number} The attachment ID, or 0 if there is none.
 */
function findAttachmentByFilename( filename ) {
	return Number(
		wpEvalFile( `
			$ids = get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'fields'      => 'ids',
					'meta_query'  => array(
						array(
							'key'     => '_wp_attached_file',
							'value'   => '/' . ${ phpJson( filename ) },
							'compare' => 'LIKE',
						),
					),
				)
			);
			echo $ids ? (int) $ids[0] : 0;
		` )
	);
}

// @serial: needs real credentials in `cloudinary_connect` to sync assets,
// while every analytics spec overwrites that option with fake ones.
test.describe( 'Cloudinary document sync', { tag: '@serial' }, () => {
	test.beforeAll( () => {
		ensureCloudinaryConnected();
		previousSettings = saveSettings( SETTINGS );
	} );

	test.afterAll( () => {
		try {
			if ( previousSettings ) {
				saveSettings( previousSettings );
				previousSettings = null;
			}
		} finally {
			const ids = attachmentIds;
			attachmentIds = [];

			// Remove the assets directly, so a failed test does not leave
			// them in the Cloudinary account.
			if ( ids.length ) {
				try {
					wpEvalFile( `
						$plugin = get_plugin_instance();
						$media  = $plugin->get_component( 'media' );
						$api    = $plugin->get_component( 'connect' )->api;
						foreach ( ${ phpJson( ids ) } as $id ) {
							if ( $media->has_public_id( $id ) ) {
								$api->destroy( $media->get_resource_type( $id ), array( 'public_id' => $media->get_public_id( $id ) ) );
							}
						}
					` );
				} catch ( e ) {
					console.warn(
						'Cleanup of the Cloudinary assets failed:',
						e.message
					);
				}
			}

			for ( const id of ids ) {
				try {
					wpCli( [ 'post', 'delete', String( id ), '--force' ] );
				} catch ( e ) {
					console.warn(
						`Cleanup of post ${ id } failed:`,
						e.message
					);
				}
			}
		}
	} );

	// Uploads through the browser on purpose. A REST upload (`/wp/v2/media`,
	// as the other specs use) skips the sync preparation that runs while the
	// file is uploaded, and the plugin's admin URL filters, so it can't catch
	// a sync loop between the two.
	test( 'a PDF uploaded through the Media Library syncs to Cloudinary', async ( {
		admin,
		page,
	} ) => {
		// A fresh file name, so no asset from an earlier run applies.
		const filename = `document-sync-${ Date.now() }.pdf`;

		await admin.visitAdminPage( 'media-new.php' );
		const input = page.locator( '#plupload-upload-ui input[type="file"]' );
		await expect( input ).toBeAttached();

		const upload = page.waitForResponse(
			( response ) =>
				response.url().includes( '/wp-admin/async-upload.php' ) &&
				'POST' === response.request().method()
		);
		await input.setInputFiles( {
			name: filename,
			mimeType: 'application/pdf',
			buffer: fs.readFileSync( FIXTURE_PATH ),
		} );
		expect( ( await upload ).ok(), 'the upload should succeed' ).toBe(
			true
		);

		const attachmentId = findAttachmentByFilename( filename );
		expect(
			attachmentId,
			'the PDF should be in the Media Library'
		).toBeGreaterThan( 0 );
		attachmentIds.push( attachmentId );

		// The upload request itself prepares the sync, which is where the
		// sync loop flagged the file.
		expect(
			getSyncState( attachmentId ).error,
			'the upload should not flag a sync error'
		).toBe( '' );

		// Run the push sync for only this attachment, which is what the
		// auto-sync queue does, so other media in the test site is not touched.
		wpEvalFile( `
			get_plugin_instance()->get_component( 'sync' )->managers['push']->process_assets( ${ Number( attachmentId ) } );
		` );

		const state = getSyncState( attachmentId );
		expect( state.error, 'the sync should not flag an error' ).toBe( '' );
		expect( state.publicId, 'the PDF should get a public ID' ).toBeTruthy();
		expect( state.synced, 'the PDF should be fully synced' ).toBe( true );
		expect( state.url, 'the PDF should have a Cloudinary URL' ).toContain(
			'res.cloudinary.com'
		);
	} );
} );
