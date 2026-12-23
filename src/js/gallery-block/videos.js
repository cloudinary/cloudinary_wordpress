/**
 * WordPress dependencies
 */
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
 */
export const VideosPanel = ( { assets, onRemove } ) => {
	const videos = assets.filter( isVideo );

	if ( ! videos.length ) {
		return null;
	}

	return (
		<PanelBody title={ __( 'Videos', 'cloudinary' ) }>
			{ videos.map( ( video, index ) => {
				const name = String( video.publicId ).split( '/' ).pop();

				return (
					<div
						key={ `${ video.attachmentId }-${ index }` }
						className="cld-gallery-video"
					>
						<span className="cld-gallery-video__name">
							{ name }
						</span>
						<Button
							isDestructive
							variant="link"
							onClick={ () => onRemove( video ) }
							aria-label={ sprintf(
								/* translators: %s: video name. */
								__( 'Remove video: %s', 'cloudinary' ),
								name
							) }
						>
							{ __( 'Remove', 'cloudinary' ) }
						</Button>
					</div>
				);
			} ) }
		</PanelBody>
	);
};
