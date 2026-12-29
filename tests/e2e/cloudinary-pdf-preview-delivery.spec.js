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
const { expectCloudinaryUrl } = require( './utils/delivery' );
const { readSettings, saveSettings } = require( './utils/settings' );
const { wpCli, wpEvalFile } = require( './utils/wizard' );

const FIXTURE_PATH = path.join( __dirname, 'fixtures', 'test-document.pdf' );

/**
 * Posts listed on the test page, all with the PDF as their featured image.
 * WordPress leaves the first images of a page eager
 * (wp_omit_loading_attr_threshold(), 3 by default), so the last ones are
 * lazy loaded.
 *
 * @type {number}
 */
const POST_COUNT = 5;

/**
 * Every setting the spec writes, restored in afterAll.
 *
 * @type {string[]}
 */
const MANAGED_SETTINGS = [ 'use_lazy_load', 'enable_breakpoints' ];

let cloudName;

/** @type {Record<string, string|number>|null} */
let previousSettings = null;

/**
 * Objects created in beforeAll and removed in afterAll.
 *
 * @type {{ attachmentId: number, postIds: number[], pageId: number, categoryId: number, pageLink: string }|null}
 */
let created = null;

/**
 * Fetch a URL and return its content type, without the parameters.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {string}                                       url
 * @return {Promise<string>} The content type, e.g. `image/jpeg`.
 */
async function contentType( request, url ) {
	const response = await request.get( url );
	expect( response.ok(), `${ url } should load` ).toBe( true );

	return ( response.headers()[ 'content-type' ] || '' ).split( ';' )[ 0 ];
}

// @serial: needs real credentials in `cloudinary_connect` for `wp cloudinary
// sync`, while every analytics spec overwrites that option with fake ones.
test.describe( 'Cloudinary PDF preview delivery', { tag: '@serial' }, () => {
	test.beforeAll( async ( { requestUtils } ) => {
		( { cloudName } = ensureCloudinaryConnected() );
		previousSettings = readSettings( MANAGED_SETTINGS );

		// A timestamped filename gives every run a fresh public ID, so
		// no CDN cache from an earlier run can interfere. The upload
		// runs in the WordPress container, which has Imagick and
		// Ghostscript, so WordPress generates the PDF's image previews.
		const media = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/media',
			headers: {
				'Content-Type': 'application/pdf',
				'Content-Disposition': `attachment; filename="pdf-preview-${ Date.now() }.pdf"`,
			},
			data: fs.readFileSync( FIXTURE_PATH ),
		} );

		const sizes = JSON.parse(
			wpEvalFile( `
					$meta = wp_get_attachment_metadata( ${ Number( media.id ) } );
					echo wp_json_encode( array_keys( $meta['sizes'] ?? array() ) );
				` )
		);
		expect(
			sizes,
			'WordPress should generate image previews for the PDF'
		).toContain( 'medium' );

		const category = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: `PDF previews e2e ${ Date.now() }` },
		} );

		const postIds = [];
		for ( let i = 0; i < POST_COUNT; i++ ) {
			const post = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/posts',
				data: {
					status: 'publish',
					title: `Cloudinary PDF preview e2e ${ i }`,
					content:
						'<!-- wp:paragraph --><p>PDF</p><!-- /wp:paragraph -->',
					categories: [ category.id ],
					featured_media: media.id,
				},
			} );
			postIds.push( post.id );
		}

		// A Query Loop of the posts' featured images, in the page content so
		// the test doesn't depend on the theme's templates. The Post
		// Featured Image block outputs each with wp_get_attachment_image().
		const page = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: {
				status: 'publish',
				title: `Cloudinary PDF previews e2e ${ Date.now() }`,
				content:
					`<!-- wp:query {"query":{"perPage":${ POST_COUNT },"postType":"post","taxQuery":{"category":[${ category.id }]},"inherit":false}} -->` +
					'<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-featured-image /--><!-- /wp:post-template --></div>' +
					'<!-- /wp:query -->',
			},
		} );

		created = {
			attachmentId: media.id,
			postIds,
			pageId: page.id,
			categoryId: category.id,
			pageLink: page.link,
		};

		// Same reason as the image delivery spec: sync synchronously
		// instead of waiting for the auto-sync queue.
		wpCli( [ 'cloudinary', 'sync' ] );
	} );

	test.afterAll( () => {
		if ( previousSettings ) {
			saveSettings( previousSettings );
			previousSettings = null;
		}
		if ( ! created ) {
			return;
		}
		const { attachmentId, postIds, pageId, categoryId } = created;
		created = null;

		// WP-CLI rather than REST for the same reason as the image
		// delivery spec: `force=true` on a `?rest_route=` URL is fragile.
		const commands = [
			...[ ...postIds, pageId, attachmentId ].map( ( id ) => [
				'post',
				'delete',
				String( id ),
				'--force',
			] ),
			[ 'term', 'delete', 'category', String( categoryId ) ],
		];
		for ( const command of commands ) {
			try {
				wpCli( command );
			} catch ( e ) {
				console.warn(
					`Cleanup "${ command.join( ' ' ) }" failed:`,
					e.message
				);
			}
		}
	} );

	test( 'lazy loaded PDF previews are delivered as images', async ( {
		browser,
		baseURL,
		page,
		request,
	} ) => {
		saveSettings( { use_lazy_load: 'on', enable_breakpoints: 'on' } );

		const selector = `img.wp-image-${ created.attachmentId }`;

		// The server markup, before the lazy-load script rewrites it.
		const context = await browser.newContext( {
			baseURL,
			javaScriptEnabled: false,
		} );
		try {
			const serverPage = await context.newPage();
			const lazy = serverPage.locator(
				`${ selector }[data-cloudinary="lazy"]`
			);
			// The first views after the sync can still render the local
			// previews while the plugin prepares the asset's delivery.
			await expect( async () => {
				await serverPage.goto( created.pageLink );
				expect(
					await lazy.count(),
					'the PDF previews below the fold should be lazy loaded'
				).toBeGreaterThan( 0 );
			} ).toPass( { timeout: 30_000 } );
			for ( const img of await lazy.all() ) {
				await expect( img ).toHaveAttribute( 'data-format', 'jpg' );
				await expect( img ).toHaveAttribute(
					'data-public-id',
					/\.jpg$/
				);
			}
		} finally {
			await context.close();
		}

		// Every image Cloudinary sends the page must be an image, never
		// the PDF itself, whatever size or density the script asks for.
		const pdfResponses = [];
		page.on( 'response', ( response ) => {
			if (
				response.url().startsWith( 'https://res.cloudinary.com/' ) &&
				'application/pdf' === response.headers()[ 'content-type' ]
			) {
				pdfResponses.push( response.url() );
			}
		} );

		await page.goto( created.pageLink );
		const images = page.locator( selector );
		await expect( images ).toHaveCount( POST_COUNT );

		for ( const img of await images.all() ) {
			await img.scrollIntoViewIfNeeded();
			await expect( img ).toHaveAttribute(
				'src',
				/^https:\/\/res\.cloudinary\.com\//
			);
			const src = await img.getAttribute( 'src' );
			expectCloudinaryUrl( src, cloudName );

			// A blocked response would leave the browser's broken image. Cloudinary derives each preview size on
			// its first request, which can be slow for a fresh upload.
			await expect
				.poll(
					() =>
						img.evaluate(
							( el ) => el.complete && el.naturalWidth
						),
					{
						message: `${ src } should load as an image`,
						timeout: 30_000,
					}
				)
				.toBeGreaterThan( 0 );
			expect(
				await contentType( request, src ),
				`content type of ${ src }`
			).toMatch( /^image\// );
		}

		expect(
			pdfResponses,
			'no PDF should be requested for a preview'
		).toEqual( [] );
	} );

	test( 'the PDF file URL still serves the PDF', async ( { request } ) => {
		// The URL the plugin gives wp_get_attachment_url() and links.
		const url = wpEvalFile( `
				echo get_plugin_instance()->get_component( 'media' )->cloudinary_url( ${ Number(
					created.attachmentId
				) } );
			` );

		expectCloudinaryUrl( url, cloudName );
		expect( await contentType( request, url ) ).toBe( 'application/pdf' );
	} );
} );
