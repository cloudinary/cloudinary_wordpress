/* global CLD_GALLERY_CONFIG CLD_GALLERY_DELIVERY CLD_REST_ENDPOINT */

/**
 * External dependencies
 */
import Dot from 'dot-object';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Spinner } from '@wordpress/components';
import '@wordpress/components/build-style/style.css';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import {
	InspectorControls,
	MediaPlaceholder,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import '../../css/gallery.scss';
import Controls from './controls';
import { ALLOWED_MEDIA_TYPES } from './options';
import {
	addAssets,
	generateId,
	isVideo,
	keepVideos,
	parseCustomSettings,
	setupAttributesForRendering,
	showNotice,
} from './utils';
import { AddVideoButton, VideosPanel } from './videos';

const dot = new Dot( '_' );

const PLACEHOLDER_TEXT = __(
	'Drag images, upload new ones or select files from your library.',
	'cloudinary'
);

const galleryWidgetConfig = ( config, container ) => ( {
	...config,
	container: '.' + container,
	zoom: false,
} );

/**
 * Get the Product Gallery widget factory of a given window.
 *
 * @param {Window} win The window to look the widget up in.
 * @return {((config: Object) => Object)|undefined} The `galleryWidget` factory, if loaded.
 */
const getGalleryWidget = ( win ) => win?.cloudinary?.galleryWidget;

/**
 * Get the delivery settings of the connected Cloudinary account.
 *
 * The front end always applies them over the block attributes when it
 * renders a gallery, so the preview does too. Blocks may have no cloud name
 * saved (e.g. created outside the editor) or a stale one, and the custom
 * domain settings are not block attributes at all.
 *
 * `CLD_GALLERY_DELIVERY` is built by the same PHP method the front end uses
 * (`Gallery::get_delivery_config()`), so both render with the same values.
 *
 * @return {Object} The cloud name and custom domain settings.
 */
const getDeliveryConfig = () =>
	'undefined' === typeof CLD_GALLERY_DELIVERY ? {} : CLD_GALLERY_DELIVERY;

/**
 * Log that the gallery library is missing from the frame holding the
 * preview, which otherwise leaves the block blank without any message.
 */
const warnLibraryMissing = () => {
	console.warn(
		'Cloudinary Gallery: the gallery library is not loaded in the editor canvas.'
	);
};

// Prefix for the generated gallery container class. A literal prefix keeps
// the value a valid, unique CSS selector. Prior to the Block API v2 upgrade
// the block's `className` prop was used, but that prop is no longer passed to
// `Edit` in API v2, which produced containers named "undefined<id>".
const CONTAINER_PREFIX = 'cld-gallery-';

const Edit = ( { setAttributes, attributes, isSelected, clientId } ) => {
	const [ errorMessage, setErrorMessage ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const containerRef = useRef( null );
	const blockRef = useRef( null );
	const { getBlockAttributes } = useSelect( blockEditorStore );
	const { __unstableMarkLastChangeAsPersistent: markAsUndoLevel } =
		useDispatch( blockEditorStore );

	const preparedAttributes = useMemo( () => {
		// Do not override block settings with defaults on existing ones.
		if ( 0 !== attributes.selectedImages.length ) {
			return attributes;
		}

		const defaultAttrs = {};

		const { container, ...flattenedAttrs } = dot.dot( CLD_GALLERY_CONFIG );

		Object.keys( flattenedAttrs ).forEach( ( attr ) => {
			if ( ! attributes[ attr ] ) {
				defaultAttrs[ attr ] = flattenedAttrs[ attr ];
			}
		} );

		return { ...attributes, ...defaultAttrs };
	}, [ attributes ] );

	// The image picker only handles images; the videos are kept in onSelect.
	const imageIds = useMemo(
		() =>
			attributes.selectedImages
				.filter( ( asset ) => ! isVideo( asset ) )
				.map( ( { attachmentId } ) => ( { id: attachmentId } ) ),
		[ attributes ]
	);

	/**
	 * Update the gallery assets, as an undo level of its own.
	 *
	 * The editor merges consecutive changes of the same attribute, so undoing
	 * the last one would otherwise undo them all.
	 *
	 * @param {Object[]} selectedImages The new gallery assets.
	 */
	const updateAssets = ( selectedImages ) => {
		setAttributes( { selectedImages } );
		markAsUndoLevel?.();
	};

	/**
	 * Load the gallery assets of the picked media, and update the gallery.
	 *
	 * Loading can take a while, as unsynced media is uploaded to Cloudinary, and
	 * the gallery can change meanwhile. So the update gets the assets the gallery
	 * has once the media is loaded, not the ones it had when it was picked.
	 *
	 * @param {Object[]}                                          media  The picked media.
	 * @param {(current: Object[], assets: Object[]) => Object[]} update Returns the new gallery assets from the current and the loaded ones.
	 */
	const loadAssets = async ( media, update ) => {
		setLoading( true );

		try {
			const assets = await apiFetch( {
				path: CLD_REST_ENDPOINT + '/image_data',
				method: 'POST',
				data: { images: media.map( ( { id } ) => ( { id } ) ) },
			} );

			const current = getBlockAttributes( clientId )?.selectedImages;

			// The block was removed meanwhile.
			if ( ! current ) {
				return;
			}

			const updated = update( current, assets );

			// Without a change the preview doesn't render again, which ends the loading.
			if ( updated === current ) {
				setLoading( false );
				return;
			}

			updateAssets( updated );
		} catch {
			setLoading( false );

			setErrorMessage(
				__(
					'Could not load selected images. Please try again.',
					'cloudinary'
				)
			);
		}
	};

	const onSelect = ( images ) => loadAssets( images, keepVideos );

	const onSelectVideos = ( videos ) => {
		const added = videos.filter(
			( { id } ) =>
				! attributes.selectedImages.some(
					( { attachmentId } ) =>
						Number( attachmentId ) === Number( id )
				)
		);

		if ( added.length ) {
			loadAssets( added, ( current, assets ) => {
				// None of them could be loaded, e.g. their upload to Cloudinary failed.
				if ( ! assets.length ) {
					throw new Error( 'No gallery assets' );
				}

				return addAssets( current, assets );
			} );
		}
	};

	const onRemoveVideo = ( video ) =>
		updateAssets(
			attributes.selectedImages.filter( ( asset ) => asset !== video )
		);

	useEffect( () => {
		if ( errorMessage ) {
			showNotice( { status: 'error', message: errorMessage } );
			setErrorMessage( null );
		}

		const container = containerRef.current;

		if ( ! attributes.selectedImages.length || ! container ) {
			return;
		}

		// In the iframed block editor the container lives in the editor
		// canvas iframe, so the widget of that frame has to be used: it looks
		// the container up in its own document and validates its config with
		// checks bound to its own frame.
		const win = container.ownerDocument.defaultView || window;

		// Recreate the config in the target frame, so that its objects pass
		// the widget's validation there.
		const toFrame = ( config ) =>
			win === window
				? config
				: win.JSON.parse( JSON.stringify( config ) );

		const { customSettings, ...attributesConfig } =
			setupAttributesForRendering( attributes );
		const config = { ...attributesConfig, ...getDeliveryConfig() };
		const custom = parseCustomSettings( customSettings );

		let gallery;
		let cancelled = false;

		const render = () => {
			if ( cancelled ) {
				return;
			}

			const galleryWidget = getGalleryWidget( win );

			// The library failed to load in this frame.
			if ( ! galleryWidget ) {
				warnLibraryMissing();
				setLoading( false );
				return;
			}

			try {
				// Shallow merge, matching how the front end applies Custom
				// Settings over the block attributes. Fall back to the config
				// without them if the widget rejects the merged one.
				try {
					gallery = galleryWidget(
						toFrame(
							galleryWidgetConfig(
								{ ...config, ...custom },
								attributes.container
							)
						)
					);
				} catch {
					gallery = galleryWidget(
						toFrame(
							galleryWidgetConfig( config, attributes.container )
						)
					);
				}

				gallery.render();
			} catch ( error ) {
				console.error(
					'Cloudinary Gallery: could not render the preview.',
					error
				);
			} finally {
				setLoading( false );
			}
		};

		if ( getGalleryWidget( win ) ) {
			render();
		} else if ( 'complete' !== win.document.readyState ) {
			// The library may still be loading in the editor canvas.
			win.addEventListener( 'load', render, { once: true } );
		} else {
			warnLibraryMissing();
			setLoading( false );
		}

		return () => {
			cancelled = true;
			win.removeEventListener( 'load', render );
			gallery?.destroy();
		};
	}, [ errorMessage, attributes, setAttributes ] );

	const hasImages = !! attributes.selectedImages.length;

	// Persist the generated container id and prepared defaults after render.
	// Calling setAttributes during render triggers a React "Cannot update a
	// component while rendering a different component" warning under React 19
	// (WordPress 7.1).
	useEffect( () => {
		if ( ! attributes.container ) {
			setAttributes( {
				container: `${ CONTAINER_PREFIX }${ generateId( 15 ) }`,
			} );
		}
	}, [ attributes.container, setAttributes ] );

	useEffect( () => {
		setAttributes( preparedAttributes );
	}, [ preparedAttributes, setAttributes ] );

	const blockProps = useBlockProps( { ref: blockRef } );

	return (
		<div { ...blockProps }>
			<>
				<div
					ref={ containerRef }
					className={ attributes.container }
				></div>
				<div className="wp-block-cloudinary-gallery">
					<MediaPlaceholder
						labels={ {
							title:
								! hasImages &&
								__( 'Cloudinary Gallery', 'cloudinary' ),
							instructions: ! hasImages && PLACEHOLDER_TEXT,
						} }
						icon="format-gallery"
						disableMediaButtons={ hasImages && ! isSelected }
						allowedTypes={ ALLOWED_MEDIA_TYPES }
						addToGallery={ !! imageIds.length }
						isAppender={ hasImages }
						onSelect={ ( images ) => onSelect( images ) }
						value={ imageIds }
						multiple
					>
						<AddVideoButton onSelect={ onSelectVideos } />
						{ loading && (
							<div className="loading-spinner-container">
								<Spinner />
							</div>
						) }
					</MediaPlaceholder>
				</div>
			</>
			<InspectorControls>
				<VideosPanel
					assets={ attributes.selectedImages }
					onRemove={ onRemoveVideo }
					onEmpty={ () => blockRef.current?.focus() }
				/>
				<Controls
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
			</InspectorControls>
		</div>
	);
};

export default Edit;
