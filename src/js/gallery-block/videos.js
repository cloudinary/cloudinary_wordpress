/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, PanelBody } from '@wordpress/components';
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { isVideo } from './utils';

const VIDEO_TYPES = [ 'video' ];

/**
 * Button to add videos to the gallery.
 *
 * Videos have a picker of their own: WordPress only opens its gallery modal,
 * where images are reordered, for blocks that accept nothing but images.
 *
 * @param {Object}                     props          The component props.
 * @param {(videos: Object[]) => void} props.onSelect Called with the picked videos.
 */
export const AddVideoButton = ( { onSelect } ) => (
	<MediaUploadCheck>
		<MediaUpload
			title={ __( 'Add videos to the gallery', 'cloudinary' ) }
			allowedTypes={ VIDEO_TYPES }
			multiple="add"
			onSelect={ onSelect }
			render={ ( { open } ) => (
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ () => open() }
				>
					{ __( 'Add video', 'cloudinary' ) }
				</Button>
			) }
		/>
	</MediaUploadCheck>
);

/**
 * Sidebar panel listing the gallery's videos, to remove them. The image
 * picker doesn't show videos, so they can't be removed there.
 *
 * @param {Object}                  props          The component props.
 * @param {Object[]}                props.assets   The gallery assets.
 * @param {(video: Object) => void} props.onRemove Called with the asset to remove.
 * @param {() => void}              props.onEmpty  Called once the last video is removed, to move the focus.
 */
export const VideosPanel = ( { assets, onRemove, onEmpty } ) => {
	const videos = assets.filter( isVideo );
	const listRef = useRef( null );
	const removedIndex = useRef( null );

	// The focused button goes away with its video, so move the focus to the
	// button that takes its place, or to the last one.
	useEffect( () => {
		if ( null === removedIndex.current ) {
			return;
		}

		const index = Math.min( removedIndex.current, videos.length - 1 );
		removedIndex.current = null;

		if ( index < 0 ) {
			onEmpty();
		} else {
			listRef.current?.querySelectorAll( 'button' )[ index ]?.focus();
		}
	}, [ videos.length, onEmpty ] );

	const remove = ( video, index, name ) => {
		removedIndex.current = index;
		onRemove( video );
		speak(
			sprintf(
				/* translators: %s: video name. */
				__( 'Video removed: %s', 'cloudinary' ),
				name
			)
		);
	};

	if ( ! videos.length ) {
		return null;
	}

	return (
		<PanelBody title={ __( 'Videos', 'cloudinary' ) }>
			{ /* Safari doesn't expose a list without bullets as one, unless it has the role. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles */ }
			<ul ref={ listRef } role="list" className="cld-gallery-videos">
				{ videos.map( ( video, index ) => {
					const name = String( video.publicId ).split( '/' ).pop();

					return (
						<li
							key={ `${ video.attachmentId }-${ index }` }
							className="cld-gallery-video"
						>
							<span className="cld-gallery-video__name">
								{ name }
							</span>
							<Button
								isDestructive
								variant="link"
								onClick={ () => remove( video, index, name ) }
								aria-label={ sprintf(
									/* translators: %s: video name. */
									__( 'Remove video: %s', 'cloudinary' ),
									name
								) }
							>
								{ __( 'Remove', 'cloudinary' ) }
							</Button>
						</li>
					);
				} ) }
			</ul>
		</PanelBody>
	);
};
