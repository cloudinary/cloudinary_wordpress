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

const FIXTURES_DIR = path.join( __dirname, 'fixtures' );

/**
 * The files to upload, one per kind of asset the plugin syncs.
 *
 * Most have no width and height, which is what sent files into a sync loop on
 * upload. The image and the video check that files with dimensions still sync.
 * Between them they cover Cloudinary's image, video and raw resource types.
 *
 * @type {string[]}
 */
const FILES = [
	'test-document.pdf',
	'svg-valid.svg',
	'test-document.docx',
	'test-sheet.xlsx',
	'test-data.csv',
	'test-archive.zip',
	'test-audio.mp3',
	'test-image.jpg',
	'test-video.mp4',
];

/**
 * Settings pinned for the spec, restored in afterAll.
 *
 * @type {Record<string, string>}
 */
const SETTINGS = {
	auto_sync: 'on',
	offload: 'dual_full',
	svg_support: 'on',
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
 * Get the sync state of the attachments with the given file names.
 *
 * Reads them all in one call, as each call boots WordPress.
 *
 * @param {string[]} filenames The file names.
 * @return {Record<string, { id: number, error: string, publicId: string, synced: boolean, url: string }|null>} The sync state by file name, or null when there is no such attachment.
 */
function getSyncStates( filenames ) {
	return JSON.parse(
		wpEvalFile( `
			$plugin = get_plugin_instance();
			$media  = $plugin->get_component( 'media' );
			$sync   = $plugin->get_component( 'sync' );
			$states = array();
			foreach ( ${ phpJson( filenames ) } as $filename ) {
				$ids = get_posts(
					array(
						'post_type'   => 'attachment',
						'post_status' => 'inherit',
						'fields'      => 'ids',
						'meta_query'  => array(
							array(
								'key'     => '_wp_attached_file',
								'value'   => '/' . $filename,
								'compare' => 'LIKE',
							),
						),
					)
				);
				$id                  = $ids ? (int) $ids[0] : 0;
				$states[ $filename ] = $id ? array(
					'id'       => $id,
					'error'    => (string) get_post_meta( $id, Sync::META_KEYS['sync_error'], true ),
					'publicId' => $media->has_public_id( $id ) ? $media->get_public_id( $id ) : '',
					'synced'   => $sync->is_synced( $id, true ),
					'url'      => (string) $media->cloudinary_url( $id ),
				) : null;
			}
			echo wp_json_encode( $states );
		` )
	);
}

// @serial: needs real credentials in `cloudinary_connect` to sync assets,
// while every analytics spec overwrites that option with fake ones.
test.describe( 'Cloudinary upload sync', { tag: '@serial' }, () => {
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
	test( 'files uploaded through the Media Library sync to Cloudinary', async ( {
		admin,
		page,
	} ) => {
		// Above the default 60s: the sync poll alone may take up to 90s.
		test.setTimeout( 150_000 );

		// Fresh file names, so no asset from an earlier run applies.
		const stamp = Date.now();
		const filenames = FILES.map( ( file ) => {
			const { name, ext } = path.parse( file );
			return `upload-sync-${ name }-${ stamp }${ ext }`;
		} );

		await admin.visitAdminPage( 'media-new.php' );
		const input = page.locator( '#plupload-upload-ui input[type="file"]' );
		await expect( input ).toBeAttached();

		// The uploader sends one request per file.
		const responses = [];
		const uploaded = new Promise( ( resolve ) => {
			page.on( 'response', ( response ) => {
				if (
					response.url().includes( '/wp-admin/async-upload.php' ) &&
					'POST' === response.request().method()
				) {
					responses.push( response );
					if ( responses.length === filenames.length ) {
						resolve();
					}
				}
			} );
		} );
		await input.setInputFiles(
			FILES.map( ( file, i ) => ( {
				name: filenames[ i ],
				mimeType: 'application/octet-stream',
				buffer: fs.readFileSync( path.join( FIXTURES_DIR, file ) ),
			} ) )
		);
		await uploaded;
		for ( const response of responses ) {
			expect( response.ok(), 'the upload should succeed' ).toBe( true );
		}

		let states = getSyncStates( filenames );
		for ( const filename of filenames ) {
			if ( states[ filename ] ) {
				attachmentIds.push( states[ filename ].id );
			}
		}

		// Let the auto-sync queue push the files, as it does on a live site.
		// Syncing them from the test as well would race with the queue.
		await expect
			.poll(
				() => {
					states = getSyncStates( filenames );
					return filenames.filter(
						( filename ) =>
							states[ filename ] &&
							! states[ filename ].synced &&
							! states[ filename ].error
					);
				},
				{
					message: 'every file should finish syncing',
					timeout: 90000,
					intervals: [ 1000 ],
				}
			)
			.toEqual( [] );

		for ( const filename of filenames ) {
			const state = states[ filename ];
			expect
				.soft( state, `${ filename } should be in the Media Library` )
				.toBeTruthy();
			expect
				.soft(
					state?.error,
					`${ filename } should not have a sync error`
				)
				.toBe( '' );
			expect
				.soft( state?.publicId, `${ filename } should get a public ID` )
				.toBeTruthy();
			expect
				.soft( state?.synced, `${ filename } should be fully synced` )
				.toBe( true );
			expect
				.soft(
					state?.url,
					`${ filename } should have a Cloudinary URL`
				)
				.toContain( 'res.cloudinary.com' );
		}
	} );
} );
