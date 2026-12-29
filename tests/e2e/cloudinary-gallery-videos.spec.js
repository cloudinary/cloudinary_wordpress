/**
 * External dependencies
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( './fixtures' );

/**
 * Internal dependencies
 */
const { fakeCloudinaryConnected } = require( './utils/connection' );
const { galleryBlock } = require( './utils/gallery' );
const { wpCli } = require( './utils/wizard' );

const FIXTURES = path.join( __dirname, 'fixtures' );

/**
 * The attachments of the gallery under test, in its order: a video first, then
 * an image, then another video.
 *
 * @type {{ attachmentId: number, publicId: string, mediaType?: string }[]}
 */
const assets = [];

let postId;

/**
 * Whether a URL is the plugin's `image_data` endpoint, with or without pretty permalinks.
 *
 * @param {string} url The URL.
 * @return {boolean} True for the endpoint.
 */
const isImageData = ( url ) =>
	decodeURIComponent( url ).includes( '/cloudinary/v1/image_data' );

/**
 * Get the attachment IDs of the gallery in the editor.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<number[]>} The attachment IDs.
 */
const getGalleryIds = ( page ) =>
	page.evaluate( () =>
		window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( { name } ) => name === 'cloudinary/gallery' )
			.attributes.selectedImages.map( ( { attachmentId } ) =>
				Number( attachmentId )
			)
	);

/**
 * Open the image picker of the gallery, and confirm it without a change.
 *
 * @param {import('@playwright/test').Page}                       page
 * @param {import('@wordpress/e2e-test-utils-playwright').Editor} editor
 */
const confirmImagePicker = async ( page, editor ) => {
	await editor.canvas
		.getByRole( 'button', { name: 'Media Library', exact: true } )
		.click();

	// It opens on "Add to gallery"; the gallery itself is confirmed in "Edit gallery".
	const modal = page.getByRole( 'dialog' );
	await modal.getByRole( 'tab', { name: 'Edit gallery' } ).click();
	await modal.getByRole( 'button', { name: 'Update gallery' } ).click();
};

// @serial: overwrites the connection options, like the analytics specs.
test.describe( 'Cloudinary Gallery block videos', { tag: '@serial' }, () => {
	test.beforeAll( async ( { requestUtils } ) => {
		fakeCloudinaryConnected();

		for ( const [ file, type ] of [
			[ 'test-video.mp4', 'video/mp4' ],
			[ 'test-image.jpg', 'image/jpeg' ],
			[ 'test-video.mp4', 'video/mp4' ],
		] ) {
			const name = `gallery-videos-e2e-${ Date.now() }-${ assets.length }`;
			const media = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/media',
				headers: {
					'Content-Type': type,
					'Content-Disposition': `attachment; filename="${ name }${ path.extname( file ) }"`,
				},
				data: fs.readFileSync( path.join( FIXTURES, file ) ),
			} );
			assets.push( {
				attachmentId: media.id,
				publicId: name,
				...( type.startsWith( 'video/' ) && { mediaType: 'video' } ),
			} );
		}
	} );

	test.beforeEach( async ( { admin, editor, page, requestUtils } ) => {
		const post = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				status: 'draft',
				title: 'Cloudinary gallery videos e2e',
				content: galleryBlock( assets, {
					mode: 'expanded',
					columns: 3,
				} ),
			},
		} );
		postId = post.id;

		await admin.editPost( postId );
		await editor.openDocumentSettingsSidebar();

		// Through the data store, as clicking the block hits the widget in it.
		await page.waitForFunction( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.some( ( { name } ) => name === 'cloudinary/gallery' )
		);
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			const { clientId } = select( 'core/block-editor' )
				.getBlocks()
				.find( ( { name } ) => name === 'cloudinary/gallery' );
			dispatch( 'core/block-editor' ).selectBlock( clientId );
		} );
	} );

	test.afterEach( () => {
		if ( postId ) {
			wpCli( [ 'post', 'delete', String( postId ), '--force' ] );
			postId = null;
		}
	} );

	test.afterAll( () => {
		for ( const { attachmentId } of assets.splice( 0 ) ) {
			try {
				wpCli( [
					'post',
					'delete',
					String( attachmentId ),
					'--force',
				] );
			} catch ( e ) {
				console.warn(
					`Cleanup of attachment ${ attachmentId } failed:`,
					e.message
				);
			}
		}
	} );

	/**
	 * Answer the `image_data` requests in place of the plugin, which would
	 * upload the media to Cloudinary.
	 *
	 * @param {import('@playwright/test').Page} page
	 * @param {Promise<void>}                   [ready] Resolves when to answer.
	 * @return {Promise<void>}
	 */
	const mockImageData = ( page, ready ) =>
		page.route(
			( url ) => isImageData( url.href ),
			async ( route ) => {
				await ready;
				const { images } = route.request().postDataJSON();
				await route.fulfill( {
					json: images.map( ( { id } ) =>
						assets.find(
							( { attachmentId } ) =>
								attachmentId === Number( id )
						)
					),
				} );
			}
		);

	test( 'confirming the image picker without a change keeps the videos in place', async ( {
		editor,
		page,
	} ) => {
		await mockImageData( page );

		const response = page.waitForResponse( ( message ) =>
			isImageData( message.url() )
		);
		await confirmImagePicker( page, editor );
		const loaded = await ( await response ).json();

		// The picker only knows about the image.
		expect( loaded.map( ( { attachmentId } ) => attachmentId ) ).toEqual( [
			assets[ 1 ].attachmentId,
		] );

		await expect(
			editor.canvas.locator( '.components-spinner' )
		).toHaveCount( 0 );
		expect( await getGalleryIds( page ) ).toEqual(
			assets.map( ( { attachmentId } ) => attachmentId )
		);
	} );

	test( 'a video removed while the picked images load stays removed', async ( {
		editor,
		page,
	} ) => {
		let answer;
		await mockImageData(
			page,
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
		);

		const request = page.waitForRequest( ( message ) =>
			isImageData( message.url() )
		);
		await confirmImagePicker( page, editor );
		await request;

		await page
			.getByRole( 'button', { name: /^Remove video:/ } )
			.first()
			.click();

		const response = page.waitForResponse( ( message ) =>
			isImageData( message.url() )
		);
		answer();
		await response;
		await expect(
			editor.canvas.locator( '.components-spinner' )
		).toHaveCount( 0 );

		expect( await getGalleryIds( page ) ).toEqual( [
			assets[ 1 ].attachmentId,
			assets[ 2 ].attachmentId,
		] );
	} );

	test( 'removing videos keeps the keyboard focus and is announced', async ( {
		editor,
		page,
	} ) => {
		const remove = page.getByRole( 'button', { name: /^Remove video:/ } );
		await expect( remove ).toHaveCount( 2 );

		await remove.first().focus();
		await page.keyboard.press( 'Enter' );

		await expect( remove ).toHaveCount( 1 );
		await expect( remove ).toBeFocused();
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
			`Video removed: ${ assets[ 0 ].publicId }`
		);

		await page.keyboard.press( 'Enter' );

		await expect( remove ).toHaveCount( 0 );
		await expect(
			editor.canvas.locator( '[data-type="cloudinary/gallery"]' )
		).toBeFocused();
		expect( await getGalleryIds( page ) ).toEqual( [
			assets[ 1 ].attachmentId,
		] );
	} );
} );
